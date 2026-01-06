<?php
require_once 'config.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$db = new Database();
$accion = $_GET['accion'] ?? $_POST['accion'] ?? '';

switch ($accion) {
    case 'listar':
        listarAlertas($db);
        break;
        
    case 'obtener':
        obtenerAlerta($db);
        break;
        
    case 'atender':
        atenderAlerta($db);
        break;
        
    case 'estadisticas':
        estadisticasAlertas($db);
        break;
        
    default:
        respuestaJSON(false, [], 'Acción no válida');
}

function listarAlertas($db) {
    verificarSesion();
    
    $usuario = obtenerUsuarioActual();
    $rol = $usuario['rol'];
    $estado = $_GET['estado'] ?? 'todas';
    $limite = intval($_GET['limite'] ?? 50);
    
    $where_clauses = [];
    $params = [];
    
    // Filtrar por rol
    if ($rol === 'empresa') {
        $where_clauses[] = "v.empresa_id = ?";
        $params[] = $usuario['empresa_id'];
    } elseif ($rol === 'propietario') {
        $where_clauses[] = "v.propietario_id = ?";
        $params[] = $usuario['id'];
    } elseif ($rol === 'conductor') {
        $where_clauses[] = "v.conductor_id = ?";
        $params[] = $usuario['id'];
    }
    
    // Filtrar por estado
    if ($estado !== 'todas') {
        $where_clauses[] = "a.estado = ?";
        $params[] = $estado;
    }
    
    $where_sql = !empty($where_clauses) ? 'WHERE ' . implode(' AND ', $where_clauses) : '';
    
    $sql = "SELECT 
                a.*,
                v.placa,
                v.marca,
                v.modelo,
                u.nombre as atendida_por_nombre
            FROM alertas a
            JOIN vehiculos v ON a.vehiculo_id = v.id
            LEFT JOIN usuarios u ON a.atendida_por = u.id
            $where_sql
            ORDER BY 
                CASE a.severidad
                    WHEN 'critica' THEN 1
                    WHEN 'alta' THEN 2
                    WHEN 'media' THEN 3
                    WHEN 'baja' THEN 4
                END,
                a.fecha_alerta DESC
            LIMIT ?";
    
    $params[] = $limite;
    $alertas = $db->fetchAll($sql, $params);
    
    respuestaJSON(true, $alertas);
}

function obtenerAlerta($db) {
    verificarSesion();
    
    $id = intval($_GET['id'] ?? 0);
    
    if (!$id) {
        respuestaJSON(false, [], 'ID de alerta requerido');
    }
    
    $sql = "SELECT 
                a.*,
                v.placa,
                v.marca,
                v.modelo,
                v.dispositivo_id,
                u_prop.nombre as propietario_nombre,
                u_prop.telefono as propietario_telefono,
                u_cond.nombre as conductor_nombre,
                u_cond.telefono as conductor_telefono
            FROM alertas a
            JOIN vehiculos v ON a.vehiculo_id = v.id
            LEFT JOIN usuarios u_prop ON v.propietario_id = u_prop.id
            LEFT JOIN usuarios u_cond ON v.conductor_id = u_cond.id
            WHERE a.id = ?";
    
    $alerta = $db->fetchOne($sql, [$id]);
    
    if ($alerta) {
        respuestaJSON(true, $alerta);
    } else {
        respuestaJSON(false, [], 'Alerta no encontrada');
    }
}

function atenderAlerta($db) {
    verificarRol(['empresa', 'propietario']);
    
    $id = intval($_POST['id'] ?? 0);
    $nuevo_estado = sanitizar($_POST['estado'] ?? 'atendida');
    $notas = sanitizar($_POST['notas'] ?? '');
    
    if (!$id) {
        respuestaJSON(false, [], 'ID de alerta requerido');
    }
    
    if (!in_array($nuevo_estado, ['atendida', 'cerrada'])) {
        respuestaJSON(false, [], 'Estado no válido');
    }
    
    $usuario = obtenerUsuarioActual();
    
    $sql = "UPDATE alertas 
            SET estado = ?, 
                fecha_atencion = NOW(),
                atendida_por = ?
            WHERE id = ?";
    
    $resultado = $db->query($sql, [$nuevo_estado, $usuario['id'], $id]);
    
    if ($resultado) {
        // Registrar nota si existe
        if (!empty($notas)) {
            // Aquí podrías crear una tabla de notas de alertas
            // Por ahora solo actualizamos la descripción
            $db->query(
                "UPDATE alertas SET descripcion = CONCAT(descripcion, '\n[Nota: ', ?, ']') WHERE id = ?",
                [$notas, $id]
            );
        }
        
        respuestaJSON(true, [], 'Alerta actualizada exitosamente');
    } else {
        respuestaJSON(false, [], 'Error al actualizar alerta');
    }
}

function estadisticasAlertas($db) {
    verificarRol(['empresa']);
    
    $usuario = obtenerUsuarioActual();
    $empresa_id = $usuario['empresa_id'];
    
    // Alertas por tipo
    $sql_tipos = "SELECT 
                    a.tipo,
                    COUNT(*) as total,
                    SUM(CASE WHEN a.estado = 'pendiente' THEN 1 ELSE 0 END) as pendientes
                  FROM alertas a
                  JOIN vehiculos v ON a.vehiculo_id = v.id
                  WHERE v.empresa_id = ?
                  AND DATE(a.fecha_alerta) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
                  GROUP BY a.tipo";
    
    $alertas_por_tipo = $db->fetchAll($sql_tipos, [$empresa_id]);
    
    // Alertas por severidad
    $sql_severidad = "SELECT 
                        a.severidad,
                        COUNT(*) as total
                      FROM alertas a
                      JOIN vehiculos v ON a.vehiculo_id = v.id
                      WHERE v.empresa_id = ?
                      AND DATE(a.fecha_alerta) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
                      GROUP BY a.severidad";
    
    $alertas_por_severidad = $db->fetchAll($sql_severidad, [$empresa_id]);
    
    // Tendencia últimos 7 días
    $sql_tendencia = "SELECT 
                        DATE(a.fecha_alerta) as fecha,
                        COUNT(*) as total
                      FROM alertas a
                      JOIN vehiculos v ON a.vehiculo_id = v.id
                      WHERE v.empresa_id = ?
                      AND DATE(a.fecha_alerta) >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
                      GROUP BY DATE(a.fecha_alerta)
                      ORDER BY fecha";
    
    $tendencia = $db->fetchAll($sql_tendencia, [$empresa_id]);
    
    // Vehículos con más alertas
    $sql_vehiculos = "SELECT 
                        v.placa,
                        v.marca,
                        v.modelo,
                        COUNT(*) as total_alertas
                      FROM alertas a
                      JOIN vehiculos v ON a.vehiculo_id = v.id
                      WHERE v.empresa_id = ?
                      AND DATE(a.fecha_alerta) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
                      GROUP BY v.id
                      ORDER BY total_alertas DESC
                      LIMIT 10";
    
    $top_vehiculos = $db->fetchAll($sql_vehiculos, [$empresa_id]);
    
    // Tiempo promedio de atención
    $sql_tiempo = "SELECT 
                    AVG(TIMESTAMPDIFF(MINUTE, a.fecha_alerta, a.fecha_atencion)) as tiempo_promedio_minutos
                   FROM alertas a
                   JOIN vehiculos v ON a.vehiculo_id = v.id
                   WHERE v.empresa_id = ?
                   AND a.estado != 'pendiente'
                   AND a.fecha_atencion IS NOT NULL
                   AND DATE(a.fecha_alerta) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)";
    
    $tiempo_atencion = $db->fetchOne($sql_tiempo, [$empresa_id]);
    
    respuestaJSON(true, [
        'por_tipo' => $alertas_por_tipo,
        'por_severidad' => $alertas_por_severidad,
        'tendencia_semanal' => $tendencia,
        'top_vehiculos' => $top_vehiculos,
        'tiempo_promedio_atencion' => round($tiempo_atencion['tiempo_promedio_minutos'] ?? 0, 1)
    ]);
}

// Función auxiliar para enviar notificaciones (email, SMS, push)
function enviarNotificacion($db, $alerta_id, $metodo = 'email') {
    // Esta función se implementaría con servicios como:
    // - SendGrid / PHPMailer para emails
    // - Twilio para SMS
    // - Firebase Cloud Messaging para push notifications
    
    $alerta = $db->fetchOne(
        "SELECT a.*, v.placa, u.email, u.telefono, u.nombre
         FROM alertas a
         JOIN vehiculos v ON a.vehiculo_id = v.id
         JOIN usuarios u ON v.propietario_id = u.id
         WHERE a.id = ?",
        [$alerta_id]
    );
    
    if (!$alerta) return false;
    
    // Ejemplo básico de notificación por email
    if ($metodo === 'email' && !empty($alerta['email'])) {
        $asunto = "Alerta Ruta Control: {$alerta['tipo']} - {$alerta['placa']}";
        $mensaje = "
            Hola {$alerta['nombre']},
            
            Se ha generado una alerta para tu vehículo {$alerta['placa']}:
            
            Tipo: {$alerta['tipo']}
            Severidad: {$alerta['severidad']}
            Descripción: {$alerta['descripcion']}
            Fecha: {$alerta['fecha_alerta']}
            
            Por favor, revisa el dashboard para más detalles.
            
            Saludos,
            Equipo Ruta Control
        ";
        
        // En producción, usar PHPMailer o similar
        // mail($alerta['email'], $asunto, $mensaje);
    }
    
    return true;
}
?>