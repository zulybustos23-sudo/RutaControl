<?php
require_once 'config.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$db = new Database();
$accion = $_GET['accion'] ?? 'resumen';

switch ($accion) {
    case 'resumen':
        obtenerResumen($db);
        break;
        
    case 'consumo_combustible':
        reporteConsumoCombustible($db);
        break;
        
    case 'rutas':
        reporteRutas($db);
        break;
        
    case 'conductores':
        reporteConductores($db);
        break;
        
    case 'mantenimientos':
        reporteMantenimientos($db);
        break;
        
    case 'exportar':
        exportarReporte($db);
        break;
        
    default:
        respuestaJSON(false, [], 'Acción no válida');
}

function obtenerResumen($db) {
    verificarSesion();
    
    $usuario = obtenerUsuarioActual();
    $empresa_id = $usuario['empresa_id'] ?? 1;
    
    // Total de vehículos
    $total_vehiculos = $db->fetchOne(
        "SELECT COUNT(*) as total FROM vehiculos WHERE empresa_id = ?",
        [$empresa_id]
    );
    
    // Vehículos activos ahora
    $vehiculos_activos = $db->fetchOne(
        "SELECT COUNT(DISTINCT v.id) as activos
         FROM vehiculos v
         JOIN ubicaciones u ON v.id = u.vehiculo_id
         WHERE v.empresa_id = ?
         AND u.motor_encendido = 1
         AND u.timestamp >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)",
        [$empresa_id]
    );
    
    // Alertas pendientes
    $alertas_pendientes = $db->fetchOne(
        "SELECT COUNT(*) as total
         FROM alertas a
         JOIN vehiculos v ON a.vehiculo_id = v.id
         WHERE v.empresa_id = ?
         AND a.estado = 'pendiente'",
        [$empresa_id]
    );
    
    // Consumo de combustible hoy
    $consumo_hoy = $db->fetchOne(
        "SELECT SUM(litros_consumidos) as total_litros, SUM(costo_total) as total_costo
         FROM consumo_combustible cc
         JOIN vehiculos v ON cc.vehiculo_id = v.id
         WHERE v.empresa_id = ?
         AND cc.fecha = CURDATE()",
        [$empresa_id]
    );
    
    // Kilometraje total del mes
    $km_mes = $db->fetchOne(
        "SELECT SUM(distancia_km) as total_km
         FROM rutas r
         JOIN vehiculos v ON r.vehiculo_id = v.id
         WHERE v.empresa_id = ?
         AND MONTH(r.fecha_inicio) = MONTH(CURDATE())
         AND YEAR(r.fecha_inicio) = YEAR(CURDATE())",
        [$empresa_id]
    );
    
    // Tendencia de alertas (últimos 7 días)
    $tendencia_alertas = $db->fetchAll(
        "SELECT DATE(a.fecha_alerta) as fecha, COUNT(*) as total
         FROM alertas a
         JOIN vehiculos v ON a.vehiculo_id = v.id
         WHERE v.empresa_id = ?
         AND a.fecha_alerta >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
         GROUP BY DATE(a.fecha_alerta)
         ORDER BY fecha",
        [$empresa_id]
    );
    
    respuestaJSON(true, [
        'total_vehiculos' => $total_vehiculos['total'],
        'vehiculos_activos' => $vehiculos_activos['activos'],
        'alertas_pendientes' => $alertas_pendientes['total'],
        'consumo_combustible' => [
            'litros' => round($consumo_hoy['total_litros'] ?? 0, 2),
            'costo' => round($consumo_hoy['total_costo'] ?? 0, 2)
        ],
        'kilometraje_mes' => round($km_mes['total_km'] ?? 0, 2),
        'tendencia_alertas' => $tendencia_alertas
    ]);
}

function reporteConsumoCombustible($db) {
    verificarRol(['empresa']);
    
    $empresa_id = $_SESSION['empresa_id'] ?? 1;
    $fecha_inicio = $_GET['fecha_inicio'] ?? date('Y-m-01');
    $fecha_fin = $_GET['fecha_fin'] ?? date('Y-m-d');
    
    // Consumo por vehículo
    $sql = "SELECT 
                v.placa,
                v.marca,
                v.modelo,
                SUM(cc.litros_consumidos) as total_litros,
                SUM(cc.costo_total) as total_costo,
                SUM(cc.kilometros_recorridos) as total_km,
                AVG(cc.rendimiento_km_litro) as rendimiento_promedio
            FROM consumo_combustible cc
            JOIN vehiculos v ON cc.vehiculo_id = v.id
            WHERE v.empresa_id = ?
            AND cc.fecha BETWEEN ? AND ?
            GROUP BY v.id
            ORDER BY total_litros DESC";
    
    $consumo_por_vehiculo = $db->fetchAll($sql, [$empresa_id, $fecha_inicio, $fecha_fin]);
    
    // Consumo diario
    $sql_diario = "SELECT 
                    cc.fecha,
                    SUM(cc.litros_consumidos) as litros,
                    SUM(cc.costo_total) as costo
                   FROM consumo_combustible cc
                   JOIN vehiculos v ON cc.vehiculo_id = v.id
                   WHERE v.empresa_id = ?
                   AND cc.fecha BETWEEN ? AND ?
                   GROUP BY cc.fecha
                   ORDER BY cc.fecha";
    
    $consumo_diario = $db->fetchAll($sql_diario, [$empresa_id, $fecha_inicio, $fecha_fin]);
    
    respuestaJSON(true, [
        'por_vehiculo' => $consumo_por_vehiculo,
        'consumo_diario' => $consumo_diario,
        'total_general' => [
            'litros' => array_sum(array_column($consumo_por_vehiculo, 'total_litros')),
            'costo' => array_sum(array_column($consumo_por_vehiculo, 'total_costo')),
            'km' => array_sum(array_column($consumo_por_vehiculo, 'total_km'))
        ]
    ]);
}

function reporteRutas($db) {
    verificarSesion();
    
    $usuario = obtenerUsuarioActual();
    $vehiculo_id = $_GET['vehiculo_id'] ?? null;
    $fecha_inicio = $_GET['fecha_inicio'] ?? date('Y-m-d');
    $fecha_fin = $_GET['fecha_fin'] ?? date('Y-m-d');
    
    $where_clauses = [];
    $params = [];
    
    if ($usuario['rol'] === 'empresa') {
        $where_clauses[] = "v.empresa_id = ?";
        $params[] = $usuario['empresa_id'];
    } elseif ($usuario['rol'] === 'propietario') {
        $where_clauses[] = "v.propietario_id = ?";
        $params[] = $usuario['id'];
    } elseif ($usuario['rol'] === 'conductor') {
        $where_clauses[] = "r.conductor_id = ?";
        $params[] = $usuario['id'];
    }
    
    if ($vehiculo_id) {
        $where_clauses[] = "r.vehiculo_id = ?";
        $params[] = $vehiculo_id;
    }
    
    $where_clauses[] = "DATE(r.fecha_inicio) BETWEEN ? AND ?";
    $params[] = $fecha_inicio;
    $params[] = $fecha_fin;
    
    $where_sql = 'WHERE ' . implode(' AND ', $where_clauses);
    
    $sql = "SELECT 
                r.*,
                v.placa,
                u.nombre as conductor_nombre,
                TIMESTAMPDIFF(MINUTE, r.fecha_inicio, r.fecha_fin) as duracion_minutos
            FROM rutas r
            JOIN vehiculos v ON r.vehiculo_id = v.id
            JOIN usuarios u ON r.conductor_id = u.id
            $where_sql
            ORDER BY r.fecha_inicio DESC
            LIMIT 100";
    
    $rutas = $db->fetchAll($sql, $params);
    
    respuestaJSON(true, $rutas);
}

function reporteConductores($db) {
    verificarRol(['empresa']);
    
    $empresa_id = $_SESSION['empresa_id'] ?? 1;
    
    $sql = "SELECT 
                u.id,
                u.nombre,
                u.email,
                u.telefono,
                v.placa as vehiculo_asignado,
                COUNT(DISTINCT r.id) as total_viajes,
                SUM(r.distancia_km) as km_totales,
                AVG(r.distancia_km) as km_promedio_viaje,
                COUNT(DISTINCT a.id) as total_alertas,
                SUM(CASE WHEN a.severidad = 'critica' THEN 1 ELSE 0 END) as alertas_criticas
            FROM usuarios u
            LEFT JOIN vehiculos v ON u.id = v.conductor_id
            LEFT JOIN rutas r ON u.id = r.conductor_id AND r.fecha_inicio >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
            LEFT JOIN alertas a ON v.id = a.vehiculo_id AND a.fecha_alerta >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
            WHERE u.rol = 'conductor'
            AND u.empresa_id = ?
            GROUP BY u.id
            ORDER BY km_totales DESC";
    
    $conductores = $db->fetchAll($sql, [$empresa_id]);
    
    respuestaJSON(true, $conductores);
}

function reporteMantenimientos($db) {
    verificarSesion();
    
    $usuario = obtenerUsuarioActual();
    $vehiculo_id = $_GET['vehiculo_id'] ?? null;
    
    $where_clauses = [];
    $params = [];
    
    if ($usuario['rol'] === 'empresa') {
        $where_clauses[] = "v.empresa_id = ?";
        $params[] = $usuario['empresa_id'];
    } elseif ($usuario['rol'] === 'propietario') {
        $where_clauses[] = "v.propietario_id = ?";
        $params[] = $usuario['id'];
    }
    
    if ($vehiculo_id) {
        $where_clauses[] = "m.vehiculo_id = ?";
        $params[] = $vehiculo_id;
    }
    
    $where_sql = !empty($where_clauses) ? 'WHERE ' . implode(' AND ', $where_clauses) : '';
    
    // Mantenimientos realizados
    $sql = "SELECT 
                m.*,
                v.placa,
                v.marca,
                v.modelo,
                v.kilometraje_actual
            FROM mantenimientos m
            JOIN vehiculos v ON m.vehiculo_id = v.id
            $where_sql
            ORDER BY m.fecha_mantenimiento DESC
            LIMIT 50";
    
    $mantenimientos = $db->fetchAll($sql, $params);
    
    // Mantenimientos próximos
    $sql_proximos = "SELECT 
                        v.id,
                        v.placa,
                        v.marca,
                        v.modelo,
                        v.kilometraje_actual,
                        m.proximo_mantenimiento_km,
                        m.fecha_proximo,
                        (m.proximo_mantenimiento_km - v.kilometraje_actual) as km_restantes
                     FROM vehiculos v
                     LEFT JOIN mantenimientos m ON v.id = m.vehiculo_id AND m.estado = 'completado'
                     $where_sql
                     HAVING km_restantes IS NOT NULL AND km_restantes < 5000
                     ORDER BY km_restantes ASC";
    
    $proximos = $db->fetchAll($sql_proximos, $params);
    
    respuestaJSON(true, [
        'realizados' => $mantenimientos,
        'proximos' => $proximos
    ]);
}

function exportarReporte($db) {
    verificarRol(['empresa']);
    
    $tipo = $_GET['tipo'] ?? 'resumen';
    $formato = $_GET['formato'] ?? 'csv';
    
    // Por simplicidad, solo CSV
    if ($formato !== 'csv') {
        respuestaJSON(false, [], 'Solo se soporta CSV por ahora');
    }
    
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="reporte_' . $tipo . '_' . date('Y-m-d') . '.csv"');
    
    $output = fopen('php://output', 'w');
    
    switch ($tipo) {
        case 'vehiculos':
            $vehiculos = $db->fetchAll(
                "SELECT placa, marca, modelo, año, estado, kilometraje_actual 
                 FROM vehiculos WHERE empresa_id = ?",
                [$_SESSION['empresa_id']]
            );
            
            fputcsv($output, ['Placa', 'Marca', 'Modelo', 'Año', 'Estado', 'Kilometraje']);
            foreach ($vehiculos as $v) {
                fputcsv($output, $v);
            }
            break;
            
        case 'alertas':
            $alertas = $db->fetchAll(
                "SELECT a.fecha_alerta, v.placa, a.tipo, a.descripcion, a.severidad, a.estado
                 FROM alertas a
                 JOIN vehiculos v ON a.vehiculo_id = v.id
                 WHERE v.empresa_id = ?
                 ORDER BY a.fecha_alerta DESC
                 LIMIT 1000",
                [$_SESSION['empresa_id']]
            );
            
            fputcsv($output, ['Fecha', 'Vehículo', 'Tipo', 'Descripción', 'Severidad', 'Estado']);
            foreach ($alertas as $a) {
                fputcsv($output, $a);
            }
            break;
    }
    
    fclose($output);
    exit();
}
?>