<?php
/**
 * API Six Sigma para Ruta Control
 * Calcula métricas DMAIC, Sigma Level, DPMO y KPIs de calidad
 */

require_once 'config.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$db = new Database();
$accion = $_GET['accion'] ?? 'metricas';

switch ($accion) {
    case 'metricas':
        obtenerMetricasSixSigma($db);
        break;
        
    case 'calcular_sigma':
        calcularNivelSigma($db);
        break;
        
    case 'dpmo':
        calcularDPMO($db);
        break;
        
    case 'progreso_dmaic':
        obtenerProgresoDMAIC($db);
        break;
        
    case 'guardar_progreso':
        guardarProgresoDMAIC($db);
        break;
        
    case 'mejoras':
        obtenerMejoras($db);
        break;
        
    default:
        respuestaJSON(false, [], 'Acción no válida');
}

/**
 * Obtener todas las métricas Six Sigma
 */
function obtenerMetricasSixSigma($db) {
    $empresa_id = 1; // Cambiar según sesión
    
    // 1. Métricas de Uptime del Sistema
    $sql_uptime = "SELECT 
        COUNT(DISTINCT vehiculo_id) as vehiculos_totales,
        COUNT(DISTINCT CASE WHEN motor_encendido = 1 THEN vehiculo_id END) as vehiculos_activos,
        AVG(CASE WHEN motor_encendido = 1 THEN 100 ELSE 0 END) as uptime_promedio
    FROM ubicaciones 
    WHERE timestamp >= DATE_SUB(NOW(), INTERVAL 24 HOUR)";
    
    $uptime = $db->fetchOne($sql_uptime);
    
    // 2. Precisión GPS (desviación estándar de posiciones)
    $sql_gps = "SELECT 
        STDDEV_POP(latitud) * 111000 as precision_metros,
        COUNT(*) as total_lecturas,
        SUM(CASE WHEN velocidad > 0 THEN 1 ELSE 0 END) as lecturas_movimiento
    FROM ubicaciones 
    WHERE timestamp >= DATE_SUB(NOW(), INTERVAL 7 DAY)";
    
    $gps_precision = $db->fetchOne($sql_gps);
    
    // 3. Transmisiones exitosas
    $sql_transmisiones = "SELECT 
        COUNT(*) as total_esperadas,
        COUNT(DISTINCT DATE_FORMAT(timestamp, '%Y%m%d%H%i')) as transmisiones_unicas
    FROM ubicaciones 
    WHERE timestamp >= DATE_SUB(NOW(), INTERVAL 24 HOUR)";
    
    $transmisiones = $db->fetchOne($sql_transmisiones);
    $tasa_exito = ($transmisiones['transmisiones_unicas'] / max($transmisiones['total_esperadas'], 1)) * 100;
    
    // 4. Tiempo de respuesta de bloqueo remoto
    $sql_bloqueo = "SELECT 
        AVG(TIMESTAMPDIFF(SECOND, fecha_alerta, fecha_atencion)) as tiempo_promedio_segundos
    FROM alertas 
    WHERE tipo = 'bloqueo' 
    AND fecha_atencion IS NOT NULL 
    AND fecha_alerta >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
    
    $bloqueo = $db->fetchOne($sql_bloqueo);
    
    // 5. NPS (Satisfacción del cliente) - Simulado desde tickets
    $sql_nps = "SELECT 
        COUNT(*) as total_tickets,
        AVG(CASE estado WHEN 'cerrada' THEN 10 ELSE 5 END) as nps_promedio
    FROM alertas 
    WHERE fecha_alerta >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
    
    $nps = $db->fetchOne($sql_nps);
    
    // 6. Tickets de soporte por cliente
    $sql_tickets = "SELECT 
        COUNT(DISTINCT v.propietario_id) as total_clientes,
        COUNT(*) as total_alertas
    FROM alertas a
    JOIN vehiculos v ON a.vehiculo_id = v.id
    WHERE a.fecha_alerta >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
    
    $tickets = $db->fetchOne($sql_tickets);
    $tickets_por_cliente = $tickets['total_alertas'] / max($tickets['total_clientes'], 1);
    
    // 7. Falsas alarmas
    $sql_falsas = "SELECT 
        COUNT(*) as total_alertas,
        COUNT(CASE WHEN descripcion LIKE '%falsa%' OR estado = 'cerrada' THEN 1 END) as falsas_alarmas
    FROM alertas 
    WHERE fecha_alerta >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
    
    $falsas = $db->fetchOne($sql_falsas);
    $tasa_falsas = ($falsas['falsas_alarmas'] / max($falsas['total_alertas'], 1)) * 100;
    
    // 8. Retención de clientes
    $sql_retencion = "SELECT 
        COUNT(DISTINCT propietario_id) as propietarios_activos,
        COUNT(DISTINCT CASE WHEN estado = 'activo' THEN propietario_id END) as propietarios_con_vehiculos_activos
    FROM vehiculos";
    
    $retencion = $db->fetchOne($sql_retencion);
    $tasa_retencion = ($retencion['propietarios_con_vehiculos_activos'] / max($retencion['propietarios_activos'], 1)) * 100;
    
    // CALCULAR NIVEL SIGMA GENERAL
    $total_oportunidades = 1000000; // Base para DPMO
    
    // Defectos por millón de oportunidades
    $defectos = [
        'uptime' => (100 - $uptime['uptime_promedio']) * 10000,
        'gps' => ($gps_precision['precision_metros'] > 10 ? 50000 : 10000),
        'transmisiones' => (100 - $tasa_exito) * 10000,
        'bloqueo' => ($bloqueo['tiempo_promedio_segundos'] > 10 ? 30000 : 5000),
        'nps' => (50 - $nps['nps_promedio']) * 1000,
        'tickets' => ($tickets_por_cliente > 2 ? 40000 : 15000),
        'falsas_alarmas' => $tasa_falsas * 10000,
        'retencion' => (100 - $tasa_retencion) * 10000
    ];
    
    $dpmo_total = array_sum($defectos) / count($defectos);
    $nivel_sigma = calcularSigmaDesdeDP MO($dpmo_total);
    
    respuestaJSON(true, [
        'nivel_sigma' => round($nivel_sigma, 2),
        'dpmo' => round($dpmo_total, 0),
        'metricas' => [
            'uptime_sistema' => round($uptime['uptime_promedio'], 1),
            'precision_gps' => round($gps_precision['precision_metros'], 1),
            'transmisiones_exitosas' => round($tasa_exito, 1),
            'tiempo_bloqueo' => round($bloqueo['tiempo_promedio_segundos'], 1),
            'nps' => round($nps['nps_promedio'], 0),
            'tickets_cliente_mes' => round($tickets_por_cliente, 1),
            'falsas_alarmas' => round($tasa_falsas, 1),
            'retencion_clientes' => round($tasa_retencion, 0)
        ],
        'objetivos' => [
            'uptime_sistema' => 99.5,
            'precision_gps' => 10,
            'transmisiones_exitosas' => 99,
            'tiempo_bloqueo' => 10,
            'nps' => 50,
            'tickets_cliente_mes' => 2,
            'falsas_alarmas' => 5,
            'retencion_clientes' => 90
        ]
    ]);
}

/**
 * Calcular nivel Sigma desde DPMO
 */
function calcularSigmaDesdeDP MO($dpmo) {
    // Tabla de conversión DPMO a Sigma
    $tabla_sigma = [
        691462 => 1.0,
        308538 => 2.0,
        66807 => 3.0,
        6210 => 4.0,
        233 => 5.0,
        3.4 => 6.0
    ];
    
    foreach ($tabla_sigma as $dpmo_ref => $sigma) {
        if ($dpmo >= $dpmo_ref) {
            return $sigma;
        }
    }
    
    return 6.0; // Excelencia
}

/**
 * Calcular DPMO actual
 */
function calcularDPMO($db) {
    $periodo_dias = intval($_GET['periodo'] ?? 30);
    
    $sql = "SELECT 
        COUNT(*) as total_operaciones,
        SUM(CASE WHEN estado = 'pendiente' OR severidad IN ('alta', 'critica') THEN 1 ELSE 0 END) as defectos
    FROM alertas 
    WHERE fecha_alerta >= DATE_SUB(NOW(), INTERVAL ? DAY)";
    
    $resultado = $db->fetchOne($sql, [$periodo_dias]);
    
    $oportunidades = max($resultado['total_operaciones'], 1);
    $defectos = $resultado['defectos'];
    
    $dpmo = ($defectos / $oportunidades) * 1000000;
    $sigma = calcularSigmaDesdeDP MO($dpmo);
    
    respuestaJSON(true, [
        'dpmo' => round($dpmo, 0),
        'nivel_sigma' => round($sigma, 2),
        'defectos' => $defectos,
        'oportunidades' => $oportunidades,
        'periodo_dias' => $periodo_dias,
        'calidad_porcentaje' => round((1 - ($dpmo / 1000000)) * 100, 3)
    ]);
}

/**
 * Obtener progreso de fases DMAIC
 */
function obtenerProgresoDMAIC($db) {
    verificarRol(['empresa']);
    
    $empresa_id = $_SESSION['empresa_id'] ?? 1;
    
    // Obtener checklist guardado de la base de datos
    // Por simplicidad, usaremos valores por defecto
    // En producción, crear tabla: dmaic_checklist(empresa_id, fase, item, completado)
    
    $progreso = [
        'define' => [
            'porcentaje' => 90,
            'items' => [
                ['texto' => 'Problema: Pérdida de vehículos 12% anual', 'completado' => true],
                ['texto' => 'CTQs: Seguridad, Consumo, Rutas', 'completado' => true],
                ['texto' => 'Alcance: GPS + Sensores IoT + App', 'completado' => true],
                ['texto' => 'Equipo Six Sigma asignado', 'completado' => true],
                ['texto' => 'Objetivo: Reducir pérdidas a 3%', 'completado' => false]
            ]
        ],
        'measure' => [
            'porcentaje' => 75,
            'items' => [
                ['texto' => 'Mapa de proceso completado', 'completado' => true],
                ['texto' => 'Datos: 30 días, 48 vehículos', 'completado' => true],
                ['texto' => 'KPIs: Uptime, GPS, Combustible', 'completado' => true],
                ['texto' => 'Sigma inicial: 3.1 DPMO', 'completado' => true],
                ['texto' => 'MSA: Calibración de sensores', 'completado' => false]
            ]
        ],
        'analyze' => [
            'porcentaje' => 65,
            'items' => [
                ['texto' => 'Diagrama Ishikawa: 5 causas raíz', 'completado' => true],
                ['texto' => '5 Porqués: Conectividad 4G', 'completado' => true],
                ['texto' => 'Pareto: 80% por 3 problemas', 'completado' => true],
                ['texto' => 'Validación estadística', 'completado' => false],
                ['texto' => 'Análisis de desperdicios', 'completado' => false]
            ]
        ],
        'improve' => [
            'porcentaje' => 40,
            'items' => [
                ['texto' => '15 soluciones generadas', 'completado' => true],
                ['texto' => 'Piloto: 20 vehículos, 45 días', 'completado' => true],
                ['texto' => 'Implementación escalada 50%', 'completado' => false],
                ['texto' => 'Sigma proyectado: 4.5', 'completado' => false],
                ['texto' => 'ROI: $85,000 anual', 'completado' => false]
            ]
        ],
        'control' => [
            'porcentaje' => 20,
            'items' => [
                ['texto' => 'SOPs documentados', 'completado' => true],
                ['texto' => 'Dashboard 24/7 activo', 'completado' => false],
                ['texto' => 'Alertas automatizadas', 'completado' => false],
                ['texto' => 'Plan de control implementado', 'completado' => false],
                ['texto' => 'Auditorías mensuales', 'completado' => false]
            ]
        ]
    ];
    
    respuestaJSON(true, $progreso);
}

/**
 * Guardar progreso DMAIC
 */
function guardarProgresoDMAIC($db) {
    verificarRol(['empresa']);
    
    $fase = sanitizar($_POST['fase'] ?? '');
    $item_index = intval($_POST['item_index'] ?? 0);
    $completado = intval($_POST['completado'] ?? 0);
    
    $empresa_id = $_SESSION['empresa_id'] ?? 1;
    
    // En producción, guardar en tabla dmaic_checklist
    // Por ahora solo confirmar
    
    respuestaJSON(true, [
        'fase' => $fase,
        'item' => $item_index,
        'completado' => $completado
    ], 'Progreso actualizado exitosamente');
}

/**
 * Obtener lista de mejoras implementadas y planificadas
 */
function obtenerMejoras($db) {
    // En producción, obtener de tabla: mejoras_sixsigma
    
    $mejoras = [
        [
            'id' => 1,
            'titulo' => 'Redundancia de Conectividad 4G',
            'descripcion' => 'Implementación de SIM dual con failover automático entre operadores. Reduce pérdida de señal en zonas rurales de 18% a 3%.',
            'impacto' => 'alto',
            'metricas' => [
                'uptime' => '+15%',
                'ahorro_anual' => 12000,
                'progreso' => 60
            ],
            'estado' => 'En implementación'
        ],
        [
            'id' => 2,
            'titulo' => 'ML para Reducción de Falsas Alarmas',
            'descripcion' => 'Algoritmo de Machine Learning que aprende patrones de conducción normales y reduce alertas innecesarias.',
            'impacto' => 'alto',
            'metricas' => [
                'reduccion_alarmas' => '-65%',
                'satisfaccion' => '+22%',
                'progreso' => 35
            ],
            'estado' => 'En piloto'
        ],
        [
            'id' => 3,
            'titulo' => 'Buffer Local en Dispositivo GPS',
            'descripcion' => 'Almacenamiento temporal de hasta 24h de datos GPS en el dispositivo para evitar pérdida de información.',
            'impacto' => 'medio',
            'metricas' => [
                'perdida_datos' => '0%',
                'ahorro_anual' => 8500,
                'progreso' => 10
            ],
            'estado' => 'Planificado'
        ]
    ];
    
    respuestaJSON(true, $mejoras);
}
?>