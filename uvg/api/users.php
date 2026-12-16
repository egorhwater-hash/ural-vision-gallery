<?php
// api/users.php: пользователи (администратор), блокировка, смена пароля администратора
declare(strict_types=1);

require_once __DIR__ . '/../lib/domain.php';
require_once __DIR__ . '/../lib/auth.php';

start_session();
$db     = db();
$action = (string)($_GET['action'] ?? '');

switch ($action) {

    case 'list':
        require_method('GET');
        require_admin();
        json_ok(['items' => $db->query(
            'SELECT u.id, u.name, u.email, u.subscribed, u.is_blocked, u.created_at,
                    (SELECT COUNT(*) FROM reviews r WHERE r.user_id = u.id) AS reviews_count,
                    (SELECT COUNT(*) FROM ticket_claims t WHERE t.user_id = u.id) AS claims_count
             FROM users u ORDER BY u.created_at DESC, u.id DESC'
        )->fetchAll()]);

    case 'detail':
        require_method('GET');
        require_admin();
        $id = (int)($_GET['id'] ?? 0);

        $st = $db->prepare('SELECT id, name, email, subscribed, is_blocked, created_at FROM users WHERE id = ?');
        $st->execute([$id]);
        $user = $st->fetch();
        if (!$user) {
            json_error('Пользователь не найден', 404);
        }

        $rv = $db->prepare('SELECT r.id, r.rating, r.text, r.status, r.created_at, e.title
                            FROM reviews r JOIN exhibitions e ON e.id = r.exhibition_id
                            WHERE r.user_id = ? ORDER BY r.created_at DESC');
        $rv->execute([$id]);

        $tc = $db->prepare('SELECT t.created_at, e.title
                            FROM ticket_claims t JOIN exhibitions e ON e.id = t.exhibition_id
                            WHERE t.user_id = ? ORDER BY t.created_at DESC');
        $tc->execute([$id]);

        json_ok(['user' => $user, 'reviews' => $rv->fetchAll(), 'claims' => $tc->fetchAll()]);

    case 'block':
        require_method('POST');
        require_admin();
        csrf_check();
        $b       = input();
        $id      = (int)($b['id'] ?? 0);
        $blocked = !empty($b['blocked']) ? 1 : 0;
        $db->prepare('UPDATE users SET is_blocked = ? WHERE id = ?')->execute([$blocked, $id]);
        json_ok();

    case 'admin_password':
        require_method('POST');
        $admin = require_admin();
        csrf_check();
        $b       = input();
        $current = (string)($b['current'] ?? '');
        $new     = (string)($b['password'] ?? '');

        $st = $db->prepare('SELECT password_hash FROM admins WHERE id = ?');
        $st->execute([(int)$admin['id']]);
        $hash = (string)$st->fetchColumn();
        if (!password_verify($current, $hash)) {
            json_error('Текущий пароль неверный', 403);
        }
        if (strlen($new) < 8) {
            json_error('Новый пароль должен быть не короче 8 символов');
        }
        $db->prepare('UPDATE admins SET password_hash = ? WHERE id = ?')
           ->execute([password_hash($new, PASSWORD_DEFAULT), (int)$admin['id']]);
        json_ok();

    default:
        json_error('Неизвестное действие', 404);
}