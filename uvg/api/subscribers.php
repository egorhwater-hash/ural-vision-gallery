<?php
// api/subscribers.php: подписка и отписка от рассылки, список подписчиков
declare(strict_types=1);

require_once __DIR__ . '/../lib/domain.php';
require_once __DIR__ . '/../lib/auth.php';

start_session();
$db     = db();
$action = (string)($_GET['action'] ?? '');

switch ($action) {

    case 'subscribe':
        require_method('POST');
        csrf_check();
        $b     = input();
        $email = mb_strtolower(clean($b['email'] ?? '', 150), 'UTF-8');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_error('Некорректный email');
        }

        $user = current_user();
        $uid  = $user ? (int)$user['id'] : null;

        // Два запроса вместо ON CONFLICT: работает со старыми версиями SQLite
        $db->prepare('INSERT OR IGNORE INTO subscribers (email, user_id, is_active) VALUES (?, ?, 1)')
           ->execute([$email, $uid]);
        $db->prepare('UPDATE subscribers SET is_active = 1, user_id = COALESCE(user_id, ?) WHERE email = ?')
           ->execute([$uid, $email]);
        if ($uid !== null) {
            $db->prepare('UPDATE users SET subscribed = 1 WHERE id = ?')->execute([$uid]);
        }
        json_ok(['message' => 'Вы подписаны на рассылку']);

    case 'unsubscribe':
        require_method('POST');
        csrf_check();
        $b     = input();
        $email = mb_strtolower(clean($b['email'] ?? '', 150), 'UTF-8');
        $db->prepare('UPDATE subscribers SET is_active = 0 WHERE email = ?')->execute([$email]);
        $db->prepare('UPDATE users SET subscribed = 0 WHERE email = ?')->execute([$email]);
        json_ok(['message' => 'Вы отписаны от рассылки']);

    case 'list':
        require_method('GET');
        require_admin();
        $items = $db->query('SELECT s.id, s.email, s.user_id, s.is_active, s.created_at, u.name
                             FROM subscribers s LEFT JOIN users u ON u.id = s.user_id
                             ORDER BY s.created_at DESC')->fetchAll();
        $active = (int)$db->query('SELECT COUNT(*) FROM subscribers WHERE is_active = 1')->fetchColumn();
        json_ok(['items' => $items, 'active' => $active]);

    default:
        json_error('Неизвестное действие', 404);
}