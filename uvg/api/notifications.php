<?php
// api/notifications.php: уведомления администратора или пользователя
declare(strict_types=1);

require_once __DIR__ . '/../lib/domain.php';
require_once __DIR__ . '/../lib/auth.php';

start_session();
$db     = db();
$action = (string)($_GET['action'] ?? '');

// Чьи уведомления показываем: администратора (admin_id) или пользователя (user_id)
function notif_owner(): array
{
    $admin = current_admin();
    if ($admin) {
        return ['admin_id', (int)$admin['id']];
    }
    $user = require_user();
    return ['user_id', (int)$user['id']];
}

switch ($action) {

    case 'list':
        require_method('GET');
        [$col, $id] = notif_owner();

        $st = $db->prepare("SELECT id, type, message, is_read, created_at FROM notifications
                            WHERE $col = ? ORDER BY created_at DESC, id DESC LIMIT 100");
        $st->execute([$id]);
        $items = array_map(function ($n) {
            $n['id'] = (int)$n['id'];
            $n['is_read'] = (int)$n['is_read'] === 1;
            return $n;
        }, $st->fetchAll());

        $cnt = $db->prepare("SELECT COUNT(*) FROM notifications WHERE $col = ? AND is_read = 0");
        $cnt->execute([$id]);
        json_ok(['items' => $items, 'unread' => (int)$cnt->fetchColumn()]);

    case 'read':
        require_method('POST');
        csrf_check();
        [$col, $id] = notif_owner();
        $b = input();

        if (!empty($b['all'])) {
            $db->prepare("UPDATE notifications SET is_read = 1 WHERE $col = ?")->execute([$id]);
        } else {
            $nid = (int)($b['id'] ?? 0);
            $db->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND $col = ?")
               ->execute([$nid, $id]);
        }
        json_ok();

    default:
        json_error('Неизвестное действие', 404);
}