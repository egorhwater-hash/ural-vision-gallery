<?php
// api/tickets.php: цены, отметка «Я взял билет», статистика и редактирование цен
declare(strict_types=1);

require_once __DIR__ . '/../lib/domain.php';
require_once __DIR__ . '/../lib/auth.php';

start_session();
$db     = db();
$action = (string)($_GET['action'] ?? '');

switch ($action) {

    case 'prices':
        require_method('GET');
        json_ok(['items' => $db->query('SELECT id, title, price FROM ticket_prices ORDER BY sort_order, id')->fetchAll()]);

    case 'claim':
        // Гость тоже может отметить; если вошёл пользователь: запись привязывается к нему
        require_method('POST');
        csrf_check();
        $b  = input();
        $ex = load_exhibition($db, [
            'id'   => $b['exhibition_id'] ?? 0,
            'slug' => $b['slug'] ?? '',
        ], false);
        if (!$ex) {
            json_error('Проект не найден', 404);
        }
        if (date_state($ex['date_start'], $ex['date_end']) === 'archive') {
            json_error('Выставка уже завершилась');
        }

        $user = current_user();
        $uid  = $user ? (int)$user['id'] : null;
        $exists = false;
        if ($uid !== null) {
            $st = $db->prepare('SELECT id FROM ticket_claims WHERE exhibition_id = ? AND user_id = ?');
            $st->execute([(int)$ex['id'], $uid]);
            $exists = (bool)$st->fetch();
        }
        if (!$exists) {
            $db->prepare('INSERT INTO ticket_claims (exhibition_id, user_id) VALUES (?, ?)')
               ->execute([(int)$ex['id'], $uid]);
        }
        // ticket_url пока заглушка: до подключения сервиса продажи может быть пустым
        json_ok(['ticket_url' => $ex['ticket_url'], 'message' => 'Отметка сохранена']);

    case 'mine':
        require_method('GET');
        $user = require_user();
        $st = $db->prepare('SELECT t.created_at, e.title, e.slug, e.date_start, e.date_end
                            FROM ticket_claims t JOIN exhibitions e ON e.id = t.exhibition_id
                            WHERE t.user_id = ? ORDER BY t.created_at DESC');
        $st->execute([(int)$user['id']]);
        $items = array_map(function ($r) {
            $r['state'] = date_state($r['date_start'], $r['date_end']);
            return $r;
        }, $st->fetchAll());
        json_ok(['items' => $items]);

    case 'stats':
        require_method('GET');
        require_admin();
        $rows = $db->query('SELECT e.id, e.title, e.date_start, e.date_end, COUNT(t.id) AS claims
                            FROM exhibitions e LEFT JOIN ticket_claims t ON t.exhibition_id = e.id
                            GROUP BY e.id ORDER BY claims DESC, e.title')->fetchAll();
        $items = array_map(function ($r) {
            $r['claims'] = (int)$r['claims'];
            $r['state']  = date_state($r['date_start'], $r['date_end']);
            return $r;
        }, $rows);
        json_ok(['items' => $items]);

    case 'prices_save':
        // Полная замена списка цен. Формат: items = [{title, price}, ...]
        require_method('POST');
        require_admin();
        csrf_check();
        $b    = input();
        $list = is_array($b['items'] ?? null) ? $b['items'] : [];
        $rows = [];
        foreach ($list as $p) {
            if (!is_array($p)) {
                continue;
            }
            $title = clean($p['title'] ?? '', 255);
            $price = (int)($p['price'] ?? -1);
            if ($title === '' || $price < 0) {
                json_error('Проверьте названия и цены');
            }
            $rows[] = [$title, $price, count($rows) + 1];
        }

        try {
            $db->beginTransaction();
            $db->exec('DELETE FROM ticket_prices');
            $ins = $db->prepare('INSERT INTO ticket_prices (title, price, sort_order) VALUES (?, ?, ?)');
            foreach ($rows as $r) {
                $ins->execute($r);
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            json_error('Не удалось сохранить цены', 500);
        }
        json_ok(['count' => count($rows)]);

    default:
        json_error('Неизвестное действие', 404);
}