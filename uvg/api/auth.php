<?php
// api/auth.php: регистрация, вход, выход и текущий пользователь
declare(strict_types=1);

require_once __DIR__ . '/../lib/domain.php';
require_once __DIR__ . '/../lib/auth.php';

start_session();
$db     = db();
$action = (string)($_GET['action'] ?? '');

function auth_me_payload(): array
{
    $admin = current_admin();
    $user  = $admin ? null : current_user();

    return [
        'role'  => $admin ? 'admin' : ($user ? 'user' : 'guest'),
        'admin' => $admin ? [
            'id'    => (int)$admin['id'],
            'login' => $admin['login'],
        ] : null,
        'user'  => $user ? [
            'id'         => (int)$user['id'],
            'name'       => $user['name'],
            'email'      => $user['email'],
            'subscribed' => (int)$user['subscribed'] === 1,
        ] : null,
        'csrf'  => csrf_token(),
    ];
}

switch ($action) {

    case 'me':
        require_method('GET');
        json_ok(auth_me_payload());

    case 'login':
        require_method('POST');
        csrf_check();
        $b = input();

        $login = mb_strtolower(clean($b['email'] ?? $b['login'] ?? '', 150), 'UTF-8');
        $pass  = is_string($b['password'] ?? null) ? (string)$b['password'] : '';

        if ($login === '' || $pass === '') {
            json_error('Введите email и пароль');
        }

        // Сначала проверяем администратора
        $st = $db->prepare('SELECT id, login, password_hash FROM admins WHERE lower(login) = ?');
        $st->execute([$login]);
        $admin = $st->fetch();
        if ($admin && password_verify($pass, (string)$admin['password_hash'])) {
            session_regenerate_id(true);
            unset($_SESSION['user_id']);
            $_SESSION['admin_id'] = (int)$admin['id'];
            json_ok(auth_me_payload());
        }

        // Затем обычного пользователя
        $st = $db->prepare('SELECT id, name, email, password_hash, is_blocked FROM users WHERE lower(email) = ?');
        $st->execute([$login]);
        $user = $st->fetch();
        if (!$user || !password_verify($pass, (string)$user['password_hash'])) {
            json_error('Неверный email или пароль', 401);
        }
        if ((int)$user['is_blocked'] === 1) {
            json_error('Аккаунт заблокирован администратором', 403);
        }

        session_regenerate_id(true);
        unset($_SESSION['admin_id']);
        $_SESSION['user_id'] = (int)$user['id'];
        json_ok(auth_me_payload());

    case 'register':
        require_method('POST');
        csrf_check();
        $b = input();

        $name  = clean($b['name'] ?? '', 100);
        $email = mb_strtolower(clean($b['email'] ?? '', 150), 'UTF-8');
        $pass  = is_string($b['password'] ?? null) ? (string)$b['password'] : '';

        if (mb_strlen($name, 'UTF-8') < 2) {
            json_error('Имя должно быть не короче 2 символов');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_error('Некорректный email');
        }
        if (mb_strlen($pass, 'UTF-8') < 6) {
            json_error('Пароль должен быть не короче 6 символов');
        }
        if (empty($b['consent'])) {
            json_error('Нужно согласие на обработку персональных данных');
        }

        $st = $db->prepare('SELECT 1 FROM users WHERE lower(email) = ?');
        $st->execute([$email]);
        if ($st->fetch()) {
            json_error('Пользователь с таким email уже зарегистрирован', 409);
        }

        try {
            $db->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)')
               ->execute([$name, $email, password_hash($pass, PASSWORD_DEFAULT)]);
            $id = (int)$db->lastInsertId();
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                json_error('Пользователь с таким email уже зарегистрирован', 409);
            }
            json_error('Не удалось создать аккаунт', 500);
        }

        if (!empty($b['subscribe'])) {
            $db->prepare('INSERT OR IGNORE INTO subscribers (email, user_id, is_active) VALUES (?, ?, 1)')
               ->execute([$email, $id]);
            $db->prepare('UPDATE users SET subscribed = 1 WHERE id = ?')->execute([$id]);
        }

        notify_user($db, $id, 'welcome', 'Добро пожаловать в Ural Vision Gallery!');

        session_regenerate_id(true);
        unset($_SESSION['admin_id']);
        $_SESSION['user_id'] = $id;
        json_ok(auth_me_payload());

    case 'logout':
        require_method('POST');
        csrf_check();

        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        start_session();

        json_ok(['role' => 'guest', 'csrf' => csrf_token()]);

    default:
        json_error('Неизвестное действие', 404);
}
