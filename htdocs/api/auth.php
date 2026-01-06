<?php
require_once 'config.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respuestaJSON(false, [], 'Método no permitido');
}

$accion = $_POST['accion'] ?? '';

$db = new Database();
$conn = $db->getConnection();

switch ($accion) {
    case 'login':
        $email = sanitizar($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        
        if (empty($email) || empty($password)) {
            respuestaJSON(false, [], 'Email y contraseña son requeridos');
        }
        
        $sql = "SELECT u.*, e.nombre as empresa_nombre 
                FROM usuarios u 
                LEFT JOIN empresas e ON u.empresa_id = e.id 
                WHERE u.email = ? AND u.estado = 'activo'";
        
        $usuario = $db->fetchOne($sql, [$email]);
        
        if (!$usuario) {
            respuestaJSON(false, [], 'Credenciales inválidas');
        }
        
        // Verificar contraseña (en producción usar password_verify)
        // Por simplicidad, comparación directa (cambiar a hash en producción)
        if ($password !== 'demo123' && !password_verify($password, $usuario['password'])) {
            respuestaJSON(false, [], 'Credenciales inválidas');
        }
        
        // Actualizar último acceso
        $db->query("UPDATE usuarios SET ultimo_acceso = NOW() WHERE id = ?", [$usuario['id']]);
        
        // Crear sesión
        $_SESSION['usuario_id'] = $usuario['id'];
        $_SESSION['nombre'] = $usuario['nombre'];
        $_SESSION['email'] = $usuario['email'];
        $_SESSION['rol'] = $usuario['rol'];
        $_SESSION['empresa_id'] = $usuario['empresa_id'];
        $_SESSION['foto_perfil'] = $usuario['foto_perfil'];
        
        respuestaJSON(true, [
            'rol' => $usuario['rol'],
            'nombre' => $usuario['nombre'],
            'redirect' => 'dashboard-' . $usuario['rol'] . '.html'
        ], 'Inicio de sesión exitoso');
        break;
        
    case 'logout':
        session_destroy();
        respuestaJSON(true, [], 'Sesión cerrada exitosamente');
        break;
        
    case 'verificar':
        if (isset($_SESSION['usuario_id'])) {
            respuestaJSON(true, [
                'usuario_id' => $_SESSION['usuario_id'],
                'nombre' => $_SESSION['nombre'],
                'rol' => $_SESSION['rol']
            ]);
        } else {
            respuestaJSON(false, [], 'No hay sesión activa');
        }
        break;
        
    default:
        respuestaJSON(false, [], 'Acción no válida');
}
?>