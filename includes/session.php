<?php
if (session_status() === PHP_SESSION_NONE) {
    // Detecta HTTPS directo o detrás de un proxy/balanceador que termina TLS.
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_name('blue_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

function isLoggedIn(): bool {
    if (!isset($_SESSION['user_id'])) return false;
    return sesionSigueVigente();
}

/**
 * Relee al usuario de la sesión en la base (una vez por petición).
 * El rol y el estado guardados al iniciar sesión pueden haber cambiado: si un admin lo
 * desactivó o lo borró, la sesión se destruye; si le cambió el rol, se aplica ya.
 * Sin esto, quitarle el acceso a alguien solo regía para su próximo inicio de sesión.
 */
function sesionSigueVigente(): bool {
    static $vigente = null;
    if ($vigente !== null) return $vigente;

    require_once __DIR__ . '/../config/db.php';
    $stmt = getDB()->prepare('SELECT name, email, role, active FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([(int)$_SESSION['user_id']]);
    $usuario = $stmt->fetch();

    if (!$usuario || (int)$usuario['active'] !== 1) {
        session_unset();
        session_destroy();
        return $vigente = false;
    }
    $_SESSION['user']['role']  = $usuario['role'];
    $_SESSION['user']['name']  = $usuario['name'];
    $_SESSION['user']['email'] = $usuario['email'];
    return $vigente = true;
}

function currentUser(): ?array {
    return $_SESSION['user'] ?? null;
}

function hasRole(string $role): bool {
    return isLoggedIn() && ($_SESSION['user']['role'] ?? '') === $role;
}

function requireLogin(string $redirect = '/Blue/login.php'): void {
    if (!isLoggedIn()) {
        header('Location: ' . $redirect);
        exit;
    }
}

function requireRole(string $role, string $redirect = '/Blue/login.php'): void {
    requireLogin($redirect);
    if (!hasRole($role)) {
        header('Location: /Blue/index.php');
        exit;
    }
}

function setFlash(string $type, string $message): void {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function getFlash(): ?array {
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $flash;
}
