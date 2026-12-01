<?php

function conectarDb(): PDO {
    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $port = getenv('DB_PORT') ?: '3306';
    $db   = getenv('DB_NAME') ?: 'proservis';
    $user = getenv('DB_USER') ?: 'root';
    $pass = getenv('DB_PASS') ?: '';
    $dsn = "mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4";

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];

    if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
    }

    define('AMBITO_SESIONES_PROSERVIS', substr(hash('sha256', __DIR__ . '|' . $dsn), 0, 16));
    try {
        return new PDO($dsn, $user, $pass, $options);
    } catch (PDOException $e) {
        die("Error de conexión con la base de datos: " . htmlspecialchars($e->getMessage()));
    }
}

function opcionesCookieSesion(int $expira): array {
    $directorio = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\') . '/';
    $https = strtolower($_SERVER['HTTPS'] ?? '') === 'on'
        || ($_SERVER['HTTPS'] ?? '') === '1'
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';

    return [
        'expires' => $expira,
        'path' => $directorio,
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

if (session_status() === PHP_SESSION_NONE) {
    $cookie = opcionesCookieSesion(0);
    session_name('proservis_sesion');
    session_start([
        'use_only_cookies' => 1,
        'use_strict_mode' => 1,
        'cookie_lifetime' => 0,
        'cookie_path' => $cookie['path'],
        'cookie_secure' => $cookie['secure'],
        'cookie_httponly' => $cookie['httponly'],
        'cookie_samesite' => $cookie['samesite'],
    ]);
}

function archivoVersionSesion(int $usuarioId): string {
    // Usa el mismo almacenamiento que las sesiones de PHP.
    $partes = explode(';', (string)session_save_path());
    $directorio = end($partes) ?: sys_get_temp_dir();
    $archivo = 'proservis-' . AMBITO_SESIONES_PROSERVIS . '-' . $usuarioId . '.version';
    return rtrim($directorio, '/\\') . DIRECTORY_SEPARATOR . $archivo;
}

function leerVersionSesion(int $usuarioId): ?string {
    $version = @file_get_contents(archivoVersionSesion($usuarioId));
    return is_string($version) && preg_match('/\A[a-f0-9]{32}\z/', $version) ? $version : null;
}

function cambiarVersionSesion(int $usuarioId): string {
    $archivo = archivoVersionSesion($usuarioId);
    $version = bin2hex(random_bytes(16));
    $temporal = @tempnam(dirname($archivo), 'prs');
    if ($temporal === false) {
        throw new RuntimeException('El almacenamiento de sesiones no está disponible.');
    }

    try {
        if (@file_put_contents($temporal, $version) !== strlen($version) || !@rename($temporal, $archivo)) {
            throw new RuntimeException('El almacenamiento de sesiones no está disponible.');
        }
    } finally {
        if (is_file($temporal)) {
            unlink($temporal);
        }
    }

    return $version;
}

function usuarioAutenticado(PDO $pdo): ?array {
    $usuarioId = (int)($_SESSION['usuario_id'] ?? 0);
    $version = $_SESSION['version_sesion'] ?? null;
    if ($usuarioId <= 0 || !is_string($version)) {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT id, nombre, correo, rol FROM usuarios WHERE id = ? AND activo = 1'
    );
    $stmt->execute([$usuarioId]);
    $usuario = $stmt->fetch();
    if (!$usuario || !hash_equals($version, leerVersionSesion($usuarioId) ?? '')) {
        $_SESSION = [];
        return null;
    }
    return $usuario;
}

function abrirSesion(PDO $pdo, int $usuarioId): bool {
    $pdo->beginTransaction();
    try {
        // El alta de una sesión y su revocación usan el mismo bloqueo de usuario.
        $stmt = $pdo->prepare('SELECT activo FROM usuarios WHERE id = ? FOR UPDATE');
        $stmt->execute([$usuarioId]);
        if ((int)$stmt->fetchColumn() !== 1) {
            $pdo->rollBack();
            return false;
        }
        $version = leerVersionSesion($usuarioId) ?? cambiarVersionSesion($usuarioId);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }

    if (!session_regenerate_id(true)) {
        throw new RuntimeException('No se pudo iniciar la sesión.');
    }
    $_SESSION = ['usuario_id' => $usuarioId, 'version_sesion' => $version];
    return true;
}

function limpiarSesionLocal(): void {
    setcookie(session_name(), '', opcionesCookieSesion(1));
    $_SESSION = [];
    session_destroy();
}

function e(string $valor): string {
    return htmlspecialchars($valor, ENT_QUOTES, 'UTF-8');
}

function badgeClass(string $estado): string {
    return match ($estado) {
        'Recibida', 'En espera de repuesto' => 'badge-amber',
        'Asignada', 'En reparación'         => 'badge-blue',
        'Lista para entrega', 'Entregada'   => 'badge-green',
        'Cancelada'                         => 'badge-red',
        default                             => 'badge-blue',
    };
}

const ESTADOS_ORDEN_ABIERTA = ['Recibida', 'Asignada', 'En espera de repuesto', 'En reparación', 'Lista para entrega'];
const ESTADOS_INTERVENCION = ['En reparación', 'En espera de repuesto', 'Lista para entrega'];

function ordenEstaCerrada(string $estado): bool {
    return in_array($estado, ['Entregada', 'Cancelada'], true);
}

function registrarBitacora(PDO $pdo, int $ordenId, int $usuarioId, string $accion, string $detalle): void {
    $stmt = $pdo->prepare("INSERT INTO bitacora_orden (orden_id, usuario_id, accion, detalle) VALUES (?, ?, ?, ?)");
    $stmt->execute([$ordenId, $usuarioId, $accion, $detalle]);
}
