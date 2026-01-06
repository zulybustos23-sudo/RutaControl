<?php
/**
 * Simulador de datos GPS para pruebas
 * Este script genera datos aleatorios de ubicación y sensores para los vehículos
 * 
 * INSTALACIÓN:
 * 1. Sube este archivo a /api/simulator.php
 * 2. Configura un cron job en InfinityFree para ejecutarlo cada 1-5 minutos
 * 3. URL del cron: https://tudominio.rf.gd/api/simulator.php?key=TU_CLAVE_SECRETA
 */

require_once 'config.php';

// Clave de seguridad para evitar ejecuciones no autorizadas
define('SIMULATOR_KEY', 'ruta_control_2025_secret');

// Verificar clave de acceso
$key = $_GET['key'] ?? '';
if ($key !== SIMULATOR_KEY) {
    die('Acceso no autorizado');
}

$db = new Database();

echo "<h2>🚗 Simulador de Datos GPS - Ruta Control</h2>";
echo "<p>Ejecutado: " . date('Y-m-d H:i:s') . "</p>";
echo "<hr>";

// Obtener todos los vehículos activos
$vehiculos = $db->fetchAll("SELECT * FROM vehiculos WHERE estado = 'activo'");

if (empty($vehiculos)) {
    echo "<p style='color: orange;'>⚠️ No hay vehículos activos en el sistema.</p>";
    exit;
}

echo "<p>✅ Encontrados " . count($vehiculos) . " vehículos activos</p>";

foreach ($vehiculos as $vehiculo) {
    // Obtener última ubicación para generar datos cercanos
    $ultima_ubicacion = $db->fetchOne(
        "SELECT * FROM ubicaciones WHERE vehiculo_id = ? ORDER BY timestamp DESC LIMIT 1",
        [$vehiculo['id']]
    );
    
    // Coordenadas base (Quito, Ecuador) si no hay ubicación previa
    $lat_base = $ultima_ubicacion ? $ultima_ubicacion['latitud'] : -0.1807;
    $lng_base = $ultima_ubicacion ? $ultima_ubicacion['longitud'] : -78.4678;
    
    // Generar variación aleatoria (simular movimiento)
    // 0.001 grados ≈ 111 metros
    $variacion_lat = (rand(-50, 50) / 100000); // ±50 metros aprox
    $variacion_lng = (rand(-50, 50) / 100000);
    
    $nueva_lat = $lat_base + $variacion_lat;
    $nueva_lng = $lng_base + $variacion_lng;
    
    // Generar datos de sensores aleatorios pero realistas
    $velocidad = rand(0, 120); // 0-120 km/h
    $nivel_combustible = $ultima_ubicacion ? max(10, $ultima_ubicacion['nivel_combustible'] - rand(0, 3)) : rand(20, 100);
    $motor_encendido = $velocidad > 0 ? 1 : rand(0, 1);
    $temperatura_motor = $motor_encendido ? rand(80, 105) : rand(20, 40);
    $voltaje_bateria = rand(120, 145) / 10; // 12.0 - 14.5V
    
    // Insertar nueva ubicación
    $sql = "INSERT INTO ubicaciones (
        vehiculo_id, latitud, longitud, velocidad, 
        nivel_combustible, motor_encendido
    ) VALUES (?, ?, ?, ?, ?, ?)";
    
    $resultado = $db->query($sql, [
        $vehiculo['id'],
        $nueva_lat,
        $nueva_lng,
        $velocidad,
        $nivel_combustible,
        $motor_encendido
    ]);
    
    if ($resultado) {
        echo "<div style='background: #d4edda; padding: 10px; margin: 10px 0; border-radius: 5px; border-left: 4px solid #28a745;'>";
        echo "<strong>✅ {$vehiculo['placa']}</strong><br>";
        echo "📍 Ubicación: {$nueva_lat}, {$nueva_lng}<br>";
        echo "🚗 Velocidad: {$velocidad} km/h<br>";
        echo "⛽ Combustible: {$nivel_combustible}%<br>";
        echo "🔋 Motor: " . ($motor_encendido ? 'Encendido' : 'Apagado');
        echo "</div>";
        
        // Generar alertas automáticas
        generarAlertas($db, $vehiculo, $velocidad, $nivel_combustible, $nueva_lat, $nueva_lng);
        
    } else {
        echo "<div style='background: #f8d7da; padding: 10px; margin: 10px 0; border-radius: 5px; border-left: 4px solid #dc3545;'>";
        echo "<strong>❌ Error actualizando {$vehiculo['placa']}</strong>";
        echo "</div>";
    }
    
    // Actualizar kilometraje del vehículo (simular)
    if ($velocidad > 0 && rand(1, 10) > 7) {
        $nuevo_km = $vehiculo['kilometraje_actual'] + ($velocidad * 0.05); // aprox 5% del recorrido
        $db->query(
            "UPDATE vehiculos SET kilometraje_actual = ? WHERE id = ?",
            [$nuevo_km, $vehiculo['id']]
        );
    }
}

echo "<hr>";
echo "<p style='color: green;'><strong>✅ Simulación completada exitosamente</strong></p>";
echo "<p><small>Próxima ejecución: Configure cron job para ejecutar cada 1-5 minutos</small></p>";

function generarAlertas($db, $vehiculo, $velocidad, $combustible, $lat, $lng) {
    // Obtener configuración de la empresa
    $config = $db->fetchOne(
        "SELECT * FROM configuraciones WHERE empresa_id = ?",
        [$vehiculo['empresa_id']]
    );
    
    if (!$config) {
        // Crear configuración por defecto si no existe
        $db->query(
            "INSERT INTO configuraciones (empresa_id, velocidad_maxima, alerta_combustible_bajo) 
             VALUES (?, 120, 20)",
            [$vehiculo['empresa_id']]
        );
        $config = ['velocidad_maxima' => 120, 'alerta_combustible_bajo' => 20];
    }
    
    // ALERTA: Exceso de velocidad
    if ($velocidad > $config['velocidad_maxima']) {
        // Verificar si ya existe una alerta similar hoy
        $alerta_existe = $db->fetchOne(
            "SELECT id FROM alertas 
             WHERE vehiculo_id = ? 
             AND tipo = 'velocidad' 
             AND estado = 'pendiente' 
             AND DATE(fecha_alerta) = CURDATE()",
            [$vehiculo['id']]
        );
        
        if (!$alerta_existe) {
            $db->query(
                "INSERT INTO alertas (vehiculo_id, tipo, descripcion, severidad, latitud, longitud)
                 VALUES (?, 'velocidad', ?, 'media', ?, ?)",
                [
                    $vehiculo['id'],
                    "Vehículo excediendo velocidad permitida: {$velocidad} km/h (límite: {$config['velocidad_maxima']} km/h)",
                    $lat,
                    $lng
                ]
            );
            echo "<span style='color: orange;'>⚠️ Alerta de velocidad generada</span><br>";
        }
    }
    
    // ALERTA: Combustible bajo
    if ($combustible < $config['alerta_combustible_bajo']) {
        $alerta_existe = $db->fetchOne(
            "SELECT id FROM alertas 
             WHERE vehiculo_id = ? 
             AND tipo = 'combustible' 
             AND estado = 'pendiente'",
            [$vehiculo['id']]
        );
        
        if (!$alerta_existe) {
            $severidad = $combustible < 10 ? 'critica' : 'alta';
            $db->query(
                "INSERT INTO alertas (vehiculo_id, tipo, descripcion, severidad, latitud, longitud)
                 VALUES (?, 'combustible', ?, ?, ?, ?)",
                [
                    $vehiculo['id'],
                    "Nivel de combustible bajo: {$combustible}%",
                    $severidad,
                    $lat,
                    $lng
                ]
            );
            echo "<span style='color: red;'>🚨 Alerta de combustible generada</span><br>";
        }
    }
    
    // ALERTA ALEATORIA: Simular otras alertas ocasionalmente
    if (rand(1, 100) > 95) { // 5% de probabilidad
        $tipos_aleatorios = [
            ['tipo' => 'mantenimiento', 'desc' => 'Recordatorio de mantenimiento preventivo', 'sev' => 'baja'],
            ['tipo' => 'bateria', 'desc' => 'Voltaje de batería bajo detectado', 'sev' => 'media']
        ];
        
        $alerta = $tipos_aleatorios[array_rand($tipos_aleatorios)];
        
        $db->query(
            "INSERT INTO alertas (vehiculo_id, tipo, descripcion, severidad, latitud, longitud)
             VALUES (?, ?, ?, ?, ?, ?)",
            [
                $vehiculo['id'],
                $alerta['tipo'],
                $alerta['desc'],
                $alerta['sev'],
                $lat,
                $lng
            ]
        );
        echo "<span style='color: blue;'>ℹ️ Alerta de {$alerta['tipo']} generada</span><br>";
    }
}

// Limpiar ubicaciones antiguas (mantener solo últimos 7 días)
$db->query("DELETE FROM ubicaciones WHERE timestamp < DATE_SUB(NOW(), INTERVAL 7 DAY)");
echo "<p><small>🗑️ Ubicaciones antiguas limpiadas (>7 días)</small></p>";
?>