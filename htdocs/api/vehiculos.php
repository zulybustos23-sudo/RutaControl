<?php
require_once 'config.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE');

$db = new Database();
$conn = $db->getConnection();

$accion = $_GET['accion'] ?? $_POST['accion'] ?? '';
$metodo = $_SERVER['REQUEST_METHOD'];

switch ($accion) {
    case 'listar':
        listarVehiculos($db);
        break;
        
    case 'obtener':
        obtenerVehiculo($db);
        break;
        
    case 'crear':
        crearVehiculo($db);
        break;
        
    case 'actualizar':
        actualizarVehiculo($db);
        break;
        
    case 'eliminar':
        eliminarVehiculo($db);
        break;
        
    case 'ubicacion':
        obtenerUbicacion($db);
        break;
        
    case 'actualizar_ubicacion':
        actualizarUbicacion($db);
        break;
        
    case 'bloquear':
        bloquearVehiculo($db);
        break;
        
    default:
        respuestaJSON(false, [], 'Acción no válida');
}

function listarVehiculos($db) {
    verificarSesion();
    
    $usuario = obtenerUsuarioActual();
    $empresa_id = $usuario['empresa_id'];
    
    $sql = "SELECT 
                v.*,
                u_prop.nombre as propietario_nombre,
                u_cond.nombre as conductor_nombre,
                e.nombre as empresa_nombre,
                (SELECT latitud FROM ubicaciones WHERE vehiculo_id = v.id ORDER BY timestamp DESC LIMIT 1) as ultima_lat,
                (SELECT longitud FROM ubicaciones WHERE vehiculo_id = v.id ORDER BY timestamp DESC LIMIT 1) as ultima_lng,
                (SELECT velocidad FROM ubicaciones WHERE vehiculo_id = v.id ORDER BY timestamp DESC LIMIT 1) as velocidad_actual,
                (SELECT nivel_combustible FROM ubicaciones WHERE vehiculo_id = v.id ORDER BY timestamp DESC LIMIT 1) as combustible_actual,
                (SELECT motor_encendido FROM ubicaciones WHERE vehiculo_id = v.id ORDER BY timestamp DESC LIMIT 1) as motor_encendido
            FROM vehiculos v
            LEFT JOIN usuarios u_prop ON v.propietario_id = u_prop.id
            LEFT JOIN usuarios u_cond ON v.conductor_id = u_cond.id
            LEFT JOIN empresas e ON v.empresa_id = e.id
            WHERE v.empresa_id = ?
            ORDER BY v.estado, v.placa";
    
    $vehiculos = $db->fetchAll($sql, [$empresa_id]);
    
    // Enriquecer datos
    foreach ($vehiculos as &$v) {
        $v['ubicacion'] = isset($v['ultima_lat']) && isset($v['ultima_lng']) 
            ? "Lat: {$v['ultima_lat']}, Lng: {$v['ultima_lng']}" 
            : 'Desconocida';
        
        $v['velocidad'] = $v['velocidad_actual'] ?? 0;
        $v['combustible'] = $v['combustible_actual'] ?? 0;
        $v['conductor'] = $v['conductor_nombre'] ?? 'Sin asignar';
    }
    
    respuestaJSON(true, $vehiculos);
}

function obtenerVehiculo($db) {
    verificarSesion();
    
    $id = $_GET['id'] ?? 0;
    
    if (!$id) {
        respuestaJSON(false, [], 'ID de vehículo requerido');
    }
    
    $sql = "SELECT 
                v.*,
                u_prop.nombre as propietario_nombre,
                u_prop.email as propietario_email,
                u_cond.nombre as conductor_nombre,
                u_cond.email as conductor_email,
                e.nombre as empresa_nombre
            FROM vehiculos v
            LEFT JOIN usuarios u_prop ON v.propietario_id = u_prop.id
            LEFT JOIN usuarios u_cond ON v.conductor_id = u_cond.id
            LEFT JOIN empresas e ON v.empresa_id = e.id
            WHERE v.id = ?";
    
    $vehiculo = $db->fetchOne($sql, [$id]);
    
    if ($vehiculo) {
        // Obtener última ubicación
        $sql_ubicacion = "SELECT * FROM ubicaciones WHERE vehiculo_id = ? ORDER BY timestamp DESC LIMIT 1";
        $ubicacion = $db->fetchOne($sql_ubicacion, [$id]);
        $vehiculo['ubicacion_actual'] = $ubicacion;
        
        // Obtener alertas recientes
        $sql_alertas = "SELECT * FROM alertas WHERE vehiculo_id = ? AND estado = 'pendiente' ORDER BY fecha_alerta DESC LIMIT 5";
        $alertas = $db->fetchAll($sql_alertas, [$id]);
        $vehiculo['alertas'] = $alertas;
        
        respuestaJSON(true, $vehiculo);
    } else {
        respuestaJSON(false, [], 'Vehículo no encontrado');
    }
}

function crearVehiculo($db) {
    verificarRol(['empresa']);
    
    $placa = sanitizar($_POST['placa'] ?? '');
    $marca = sanitizar($_POST['marca'] ?? '');
    $modelo = sanitizar($_POST['modelo'] ?? '');
    $año = intval($_POST['año'] ?? 0);
    $color = sanitizar($_POST['color'] ?? '');
    $tipo = sanitizar($_POST['tipo'] ?? 'sedan');
    $propietario_id = intval($_POST['propietario_id'] ?? 0);
    $dispositivo_id = sanitizar($_POST['dispositivo_id'] ?? '');
    $capacidad_combustible = floatval($_POST['capacidad_combustible'] ?? 50);
    
    $usuario = obtenerUsuarioActual();
    $empresa_id = $usuario['empresa_id'];
    
    if (empty($placa) || !$propietario_id) {
        respuestaJSON(false, [], 'Placa y propietario son requeridos');
    }
    
    // Verificar si la placa ya existe
    $existe = $db->fetchOne("SELECT id FROM vehiculos WHERE placa = ?", [$placa]);
    if ($existe) {
        respuestaJSON(false, [], 'La placa ya está registrada');
    }
    
    $sql = "INSERT INTO vehiculos (placa, marca, modelo, año, color, tipo, empresa_id, propietario_id, dispositivo_id, capacidad_combustible)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    
    $resultado = $db->query($sql, [
        $placa, $marca, $modelo, $año, $color, $tipo, 
        $empresa_id, $propietario_id, $dispositivo_id, $capacidad_combustible
    ]);
    
    if ($resultado) {
        respuestaJSON(true, ['id' => $db->lastInsertId()], 'Vehículo creado exitosamente');
    } else {
        respuestaJSON(false, [], 'Error al crear vehículo');
    }
}

function actualizarVehiculo($db) {
    verificarRol(['empresa', 'propietario']);
    
    $id = intval($_POST['id'] ?? 0);
    $conductor_id = $_POST['conductor_id'] ?? null;
    $estado = sanitizar($_POST['estado'] ?? '');
    $kilometraje_actual = floatval($_POST['kilometraje_actual'] ?? 0);
    
    if (!$id) {
        respuestaJSON(false, [], 'ID de vehículo requerido');
    }
    
    $campos = [];
    $valores = [];
    
    if ($conductor_id !== null) {
        $campos[] = "conductor_id = ?";
        $valores[] = $conductor_id;
    }
    
    if (!empty($estado)) {
        $campos[] = "estado = ?";
        $valores[] = $estado;
    }
    
    if ($kilometraje_actual > 0) {
        $campos[] = "kilometraje_actual = ?";
        $valores[] = $kilometraje_actual;
    }
    
    if (empty($campos)) {
        respuestaJSON(false, [], 'No hay campos para actualizar');
    }
    
    $valores[] = $id;
    $sql = "UPDATE vehiculos SET " . implode(', ', $campos) . " WHERE id = ?";
    
    $resultado = $db->query($sql, $valores);
    
    if ($resultado) {
        respuestaJSON(true, [], 'Vehículo actualizado exitosamente');
    } else {
        respuestaJSON(false, [], 'Error al actualizar vehículo');
    }
}

function eliminarVehiculo($db) {
    verificarRol(['empresa']);
    
    $id = intval($_POST['id'] ?? $_GET['id'] ?? 0);
    
    if (!$id) {
        respuestaJSON(false, [], 'ID de vehículo requerido');
    }
    
    $sql = "DELETE FROM vehiculos WHERE id = ?";
    $resultado = $db->query($sql, [$id]);
    
    if ($resultado) {
        respuestaJSON(true, [], 'Vehículo eliminado exitosamente');
    } else {
        respuestaJSON(false, [], 'Error al eliminar vehículo');
    }
}

function obtenerUbicacion($db) {
    verificarSesion();
    
    $vehiculo_id = intval($_GET['vehiculo_id'] ?? 0);
    
    if (!$vehiculo_id) {
        respuestaJSON(false, [], 'ID de vehículo requerido');
    }
    
    $sql = "SELECT * FROM ubicaciones WHERE vehiculo_id = ? ORDER BY timestamp DESC LIMIT 1";
    $ubicacion = $db->fetchOne($sql, [$vehiculo_id]);
    
    if ($ubicacion) {
        respuestaJSON(true, $ubicacion);
    } else {
        respuestaJSON(false, [], 'No hay datos de ubicación disponibles');
    }
}

function actualizarUbicacion($db) {
    // Esta función sería llamada por el dispositivo GPS
    // Se debe implementar autenticación con token del dispositivo
    
    $dispositivo_id = sanitizar($_POST['dispositivo_id'] ?? '');
    $latitud = floatval($_POST['latitud'] ?? 0);
    $longitud = floatval($_POST['longitud'] ?? 0);
    $velocidad = floatval($_POST['velocidad'] ?? 0);
    $nivel_combustible = floatval($_POST['nivel_combustible'] ?? 0);
    $motor_encendido = intval($_POST['motor_encendido'] ?? 0);
    
    if (empty($dispositivo_id) || !$latitud || !$longitud) {
        respuestaJSON(false, [], 'Datos incompletos');
    }
    
    // Obtener vehículo por dispositivo_id
    $vehiculo = $db->fetchOne("SELECT id FROM vehiculos WHERE dispositivo_id = ?", [$dispositivo_id]);
    
    if (!$vehiculo) {
        respuestaJSON(false, [], 'Dispositivo no registrado');
    }
    
    $sql = "INSERT INTO ubicaciones (vehiculo_id, latitud, longitud, velocidad, nivel_combustible, motor_encendido)
            VALUES (?, ?, ?, ?, ?, ?)";
    
    $resultado = $db->query($sql, [
        $vehiculo['id'], $latitud, $longitud, $velocidad, $nivel_combustible, $motor_encendido
    ]);
    
    if ($resultado) {
        // Verificar si se debe generar alguna alerta
        verificarAlertas($db, $vehiculo['id'], $velocidad, $nivel_combustible);
        respuestaJSON(true, [], 'Ubicación actualizada');
    } else {
        respuestaJSON(false, [], 'Error al actualizar ubicación');
    }
}

function bloquearVehiculo($db) {
    verificarRol(['empresa', 'propietario']);
    
    $vehiculo_id = intval($_POST['vehiculo_id'] ?? 0);
    $accion = sanitizar($_POST['accion_bloqueo'] ?? 'bloquear'); // bloquear o desbloquear
    
    if (!$vehiculo_id) {
        respuestaJSON(false, [], 'ID de vehículo requerido');
    }
    
    // Aquí se enviaría el comando al dispositivo IoT
    // Por ahora solo registramos la acción
    
    $sql = "INSERT INTO alertas (vehiculo_id, tipo, descripcion, severidad, estado)
            VALUES (?, 'bloqueo', ?, 'alta', 'atendida')";
    
    $descripcion = ($accion === 'bloquear') 
        ? 'Motor bloqueado remotamente' 
        : 'Motor desbloqueado remotamente';
    
    $resultado = $db->query($sql, [$vehiculo_id, $descripcion]);
    
    if ($resultado) {
        respuestaJSON(true, [], 'Comando enviado al vehículo');
    } else {
        respuestaJSON(false, [], 'Error al enviar comando');
    }
}

function verificarAlertas($db, $vehiculo_id, $velocidad, $nivel_combustible) {
    // Obtener configuración de la empresa del vehículo
    $config = $db->fetchOne(
        "SELECT c.* FROM configuraciones c
         JOIN vehiculos v ON c.empresa_id = v.empresa_id
         WHERE v.id = ?", 
        [$vehiculo_id]
    );
    
    if (!$config) return;
    
    // Alerta de velocidad
    if ($velocidad > $config['velocidad_maxima']) {
        $existe = $db->fetchOne(
            "SELECT id FROM alertas 
             WHERE vehiculo_id = ? AND tipo = 'velocidad' AND estado = 'pendiente' 
             AND DATE(fecha_alerta) = CURDATE()", 
            [$vehiculo_id]
        );
        
        if (!$existe) {
            $db->query(
                "INSERT INTO alertas (vehiculo_id, tipo, descripcion, severidad)
                 VALUES (?, 'velocidad', ?, 'media')",
                [$vehiculo_id, "Velocidad excedida: {$velocidad} km/h"]
            );
        }
    }
    
    // Alerta de combustible bajo
    if ($nivel_combustible < $config['alerta_combustible_bajo']) {
        $existe = $db->fetchOne(
            "SELECT id FROM alertas 
             WHERE vehiculo_id = ? AND tipo = 'combustible' AND estado = 'pendiente'
             AND DATE(fecha_alerta) = CURDATE()",
            [$vehiculo_id]
        );
        
        if (!$existe) {
            $db->query(
                "INSERT INTO alertas (vehiculo_id, tipo, descripcion, severidad)
                 VALUES (?, 'combustible', ?, 'alta')",
                [$vehiculo_id, "Nivel de combustible bajo: {$nivel_combustible}%"]
            );
        }
    }
}
?>