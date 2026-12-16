<?php
// api/reviews.php: отзывы: публикация пользователем, модерация и правка администратором
declare(strict_types=1);

require_once __DIR__ . '/../lib/domain.php';
require_once __DIR__ . '/../lib/auth.php';

start_session();
$db     = db();
$action = (string)($_GET['action'] ?? '');

// Отзыв вместе с названием выставки
function review_row(PDO $db, int $id): ?array
{
    $st = $db->prepare('SELECT r.*, e.title FROM reviews r
                        JOIN exhibitions e ON e.id = r.exhibition_id WHERE r.id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ?: null;
}

switch ($action) {

    case 'list':
        // Публично: только одобренные отзывы проекта
        require_method('GET');
        $ex = load_exhibition($db, $_GET, false);
        if (!$ex) {
            json_error('Проект не найден', 404);
        }
        $st = $db->prepare("SELECT r.id, r.rating, r.text, r.created_at, u.name
                            FROM reviews r JOIN users u ON u.id = r.user_id
                            WHERE r.exhibition_id = ? AND r.status = 'approved'
                            ORDER BY r.created_at DESC, r.id DESC");
        $st->execute([(int)$ex['id']]);
        $items = array_map(function ($r) {
            $r['id'] = (int)$r['id'];
            $r['rating'] = (int)$r['rating'];
            return $r;
        }, $st->fetchAll());
        $count = count($items);
        $avg   = $count ? round(array_sum(array_column($items, 'rating')) / $count, 1) : null;
        json_ok(['items' => $items, 'count' => $count, 'average' => $avg]);

    case 'create':
        require_method('POST');
        $user = require_user();
        csrf_check();
        $b      = input();
        $rating = (int)($b['rating'] ?? 0);
        $text   = clean($b['text'] ?? '', 2000);

        if ($rating < 1 || $rating > 5) {
            json_error('Поставьте оценку от 1 до 5');
        }
        if (mb_strlen($text, 'UTF-8') < 10) {
            json_error('Отзыв должен быть не короче 10 символов');
        }

        $ex = load_exhibition($db, [
            'id'   => $b['exhibition_id'] ?? 0,
            'slug' => $b['slug'] ?? '',
        ], false);
        if (!$ex) {
            json_error('Проект не найден', 404);
        }
        if (date_state($ex['date_start'], $ex['date_end']) === 'soon') {
            json_error('Отзывы появятся после открытия выставки');
        }

        $st = $db->prepare('SELECT id FROM reviews WHERE exhibition_id = ? AND user_id = ?');
        $st->execute([(int)$ex['id'], (int)$user['id']]);
        if ($st->fetch()) {
            json_error('Вы уже оставили отзыв на этот проект', 409);
        }

        $db->prepare("INSERT INTO reviews (exhibition_id, user_id, rating, text, status)
                      VALUES (?, ?, ?, ?, 'pending')")
           ->execute([(int)$ex['id'], (int)$user['id'], $rating, $text]);

        notify_admins($db, 'review_new', 'Новый отзыв на «' . $ex['title'] . '»: оценка ' . $rating);
        json_ok(['status' => 'pending']);

    case 'mine':
        require_method('GET');
        $user = require_user();
        $st = $db->prepare('SELECT r.id, r.rating, r.text, r.status, r.moderator_note, r.created_at,
                                   e.title, e.slug
                            FROM reviews r JOIN exhibitions e ON e.id = r.exhibition_id
                            WHERE r.user_id = ? ORDER BY r.created_at DESC');
        $st->execute([(int)$user['id']]);
        json_ok(['items' => $st->fetchAll()]);

    case 'moderation':
        require_method('GET');
        require_admin();
        $status = (string)($_GET['status'] ?? 'pending');
        if (!in_array($status, ['pending', 'approved', 'rejected', 'all'], true)) {
            $status = 'pending';
        }
        $sql = 'SELECT r.id, r.rating, r.text, r.status, r.moderator_note, r.created_at, r.moderated_at,
                       u.name AS user_name, u.email AS user_email,
                       e.title AS exhibition_title, e.slug AS exhibition_slug
                FROM reviews r
                JOIN users u ON u.id = r.user_id
                JOIN exhibitions e ON e.id = r.exhibition_id';
        if ($status === 'all') {
            $st = $db->query($sql . ' ORDER BY r.created_at DESC');
        } else {
            $st = $db->prepare($sql . ' WHERE r.status = ? ORDER BY r.created_at DESC');
            $st->execute([$status]);
        }
        json_ok(['items' => $st->fetchAll()]);

    case 'moderate':
        require_method('POST');
        require_admin();
        csrf_check();
        $b      = input();
        $id     = (int)($b['id'] ?? 0);
        $status = (string)($b['status'] ?? '');
        $note   = clean($b['note'] ?? '', 500);

        if (!in_array($status, ['approved', 'rejected'], true)) {
            json_error('Неверный статус');
        }
        $row = review_row($db, $id);
        if (!$row) {
            json_error('Отзыв не найден', 404);
        }

        $admin = current_admin();
        $db->prepare("UPDATE reviews SET status = ?, moderator_note = ?, moderated_by = ?,
                      moderated_at = datetime('now') WHERE id = ?")
           ->execute([$status, $note !== '' ? $note : null, (int)$admin['id'], $id]);

        if ($status === 'approved') {
            notify_user($db, (int)$row['user_id'], 'review_approved',
                'Ваш отзыв на «' . $row['title'] . '» опубликован');
        } else {
            notify_user($db, (int)$row['user_id'], 'review_rejected',
                'Ваш отзыв на «' . $row['title'] . '» отклонён' . ($note !== '' ? ': ' . $note : '.'));
        }
        json_ok();

    case 'edit':
        // Администратор может править текст любого отзыва
        require_method('POST');
        $admin = require_admin();
        csrf_check();
        $b      = input();
        $id     = (int)($b['id'] ?? 0);
        $text   = clean($b['text'] ?? '', 2000);
        $rating = (int)($b['rating'] ?? 0);

        if (mb_strlen($text, 'UTF-8') < 10) {
            json_error('Текст отзыва не короче 10 символов');
        }
        if ($rating < 1 || $rating > 5) {
            json_error('Оценка от 1 до 5');
        }
        $row = review_row($db, $id);
        if (!$row) {
            json_error('Отзыв не найден', 404);
        }

        $db->prepare("UPDATE reviews SET text = ?, rating = ?, moderated_by = ?,
                      moderated_at = datetime('now') WHERE id = ?")
           ->execute([$text, $rating, (int)$admin['id'], $id]);
        notify_user($db, (int)$row['user_id'], 'review_edited',
            'Модератор изменил ваш отзыв на «' . $row['title'] . '»');
        json_ok();

    case 'delete':
        require_method('POST');
        require_admin();
        csrf_check();
        $b   = input();
        $id  = (int)($b['id'] ?? 0);
        $row = review_row($db, $id);
        if (!$row) {
            json_error('Отзыв не найден', 404);
        }
        $db->prepare('DELETE FROM reviews WHERE id = ?')->execute([$id]);
        notify_user($db, (int)$row['user_id'], 'review_deleted',
            'Ваш отзыв на «' . $row['title'] . '» удалён модератором');
        json_ok();

    default:
        json_error('Неизвестное действие', 404);
}