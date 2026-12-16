<?php
// lib/auth.php: сессии, вход, роли и CSRF-защита
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/helpers.php';

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    session_name('uvg_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

function csrf_token(): string
{
    start_session();
    return (string)$_SESSION['csrf'];
}

function csrf_check(): void
{
    start_session();

    $token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
    if ($token === '') {
        $data  = body();
        $token = is_string($data['csrf_token'] ?? null) ? $data['csrf_token'] : '';
    }

    $expected = (string)($_SESSION['csrf'] ?? '');
    if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
        json_error('Ошибка безопасности: обновите страницу и попробуйте снова', 403);
    }
}

function current_admin(): ?array
{
    static $loaded = false;
    static $admin  = null;
    if ($loaded) {
        return $admin;
    }
    $loaded = true;

    start_session();
    $id = (int)($_SESSION['admin_id'] ?? 0);
    if ($id <= 0) {
        return null;
    }

    $st = db()->prepare('SELECT id, login, created_at FROM admins WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) {
        unset($_SESSION['admin_id']);
        return null;
    }

    return $admin = $row;
}

function current_user(): ?array
{
    static $loaded = false;
    static $user   = null;
    if ($loaded) {
        return $user;
    }
    $loaded = true;

    start_session();
    $id = (int)($_SESSION['user_id'] ?? 0);
    if ($id <= 0) {
        return null;
    }

    $st = db()->prepare('SELECT id, name, email, subscribed, is_blocked, created_at
                         FROM users WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row || (int)$row['is_blocked'] === 1) {
        unset($_SESSION['user_id']);
        return null;
    }

    return $user = $row;
}

function require_admin(): array
{
    $admin = current_admin();
    if (!$admin) {
        json_error('Требуется вход администратора', 401);
    }
    return $admin;
}

function require_user(): array
{
    $user = current_user();
    if (!$user) {
        json_error('Требуется вход пользователя', 401);
    }
    return $user;
}
