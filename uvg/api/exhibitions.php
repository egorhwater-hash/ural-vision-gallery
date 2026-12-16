<?php
// api/exhibitions.php: проекты (выставки): список, карточка, сохранение, удаление, афиша, фото, категории
declare(strict_types=1);

require_once __DIR__ . '/../lib/domain.php';
require_once __DIR__ . '/../lib/upload.php';
require_once __DIR__ . '/../lib/auth.php';

start_session();
$db     = db();
$action = (string)($_GET['action'] ?? '');

switch ($action) {

    case 'list':
        // Публично: только опубликованные. Администратор с ?all=1 видит и черновики.
        // Поиск делаем в PHP: LIKE в SQLite не понимает регистр кириллицы.
        require_method('GET');
        $admin = current_admin();
        $all   = $admin && !empty($_GET['all']);
        $q     = mb_strtolower(clean($_GET['q'] ?? '', 100), 'UTF-8');

        $rows  = $db->query(EXH_SELECT . ($all ? '' : " WHERE e.status = 'published'"))->fetchAll();
        $items = [];
        foreach ($rows as $row) {
            $item = exhibition_out($db, $row);
            if ($q !== '') {
                $hay = mb_strtolower($item['title'] . ' ' . $item['short_description'] . ' '
                     . implode(' ', $item['artists']) . ' ' . (string)$row['longread'], 'UTF-8');
                if (mb_strpos($hay, $q, 0, 'UTF-8') === false) {
                    continue;
                }
            }
            $items[] = $item;
        }
        usort($items, function ($a, $b) {
            return strcmp($b['date_start'], $a['date_start']);
        });
        json_ok(['items' => $items]);

    case 'get':
        require_method('GET');
        $row = load_exhibition($db, $_GET, current_admin() !== null);
        if (!$row) {
            json_error('Проект не найден', 404);
        }
        json_ok(['item' => exhibition_out($db, $row, true)]);

    case 'categories':
        require_method('GET');
        json_ok(['items' => $db->query('SELECT id, name FROM categories ORDER BY name')->fetchAll()]);

    case 'save':
        require_method('POST');
        $admin = require_admin();
        csrf_check();
        $b = input();

        $id    = (int)($b['id'] ?? 0);
        $title = clean($b['title'] ?? '', 200);
        $start = clean($b['date_start'] ?? '', 10);
        $end   = clean($b['date_end'] ?? '', 10);

        if ($title === '') {
            json_error('Укажите название');
        }
        if (!is_valid_date($start) || !is_valid_date($end) || $end < $start) {
            json_error('Проверьте даты: окончание не раньше начала');
        }
        $ticket = clean($b['ticket_url'] ?? '', 500);
        if ($ticket !== '' && !filter_var($ticket, FILTER_VALIDATE_URL)) {
            json_error('Некорректная ссылка на билеты');
        }

        $categoryId = (int)($b['category_id'] ?? 0);
        if ($categoryId > 0) {
            $c = $db->prepare('SELECT 1 FROM categories WHERE id = ?');
            $c->execute([$categoryId]);
            if (!$c->fetch()) {
                json_error('Категория не найдена');
            }
        }
        $catParam = $categoryId > 0 ? $categoryId : null;

        $slugSrc = clean($b['slug'] ?? '', 120);
        $slug    = unique_slug($db, slugify($slugSrc !== '' ? $slugSrc : $title), $id);
        $status  = (($b['publish_status'] ?? '') === 'draft') ? 'draft' : 'published';
        $short   = clean($b['short_description'] ?? '', 500);
        $long    = clean($b['longread'] ?? '', 30000);
        $place   = clean($b['location'] ?? '', 200);
        $poster  = clean($b['poster'] ?? '', 255);
        $artists = artists_from_input($b['artists'] ?? []);

        $prev = null;
        if ($id > 0) {
            $st = $db->prepare('SELECT poster FROM exhibitions WHERE id = ?');
            $st->execute([$id]);
            $prev = $st->fetch();
            if (!$prev) {
                json_error('Проект не найден', 404);
            }
            if ($poster === '') {
                $poster = (string)$prev['poster']; // афиша не менялась
            }
        }

        try {
            $db->beginTransaction();
            if ($id > 0) {
                $db->prepare('UPDATE exhibitions SET title = ?, slug = ?, category_id = ?, poster = ?,
                              short_description = ?, longread = ?, date_start = ?, date_end = ?,
                              location = ?, ticket_url = ?, status = ?, updated_at = CURRENT_TIMESTAMP
                              WHERE id = ?')
                   ->execute([$title, $slug, $catParam, $poster, $short, $long, $start, $end,
                              $place, $ticket ?: null, $status, $id]);
            } else {
                $db->prepare('INSERT INTO exhibitions (title, slug, category_id, poster, short_description,
                              longread, date_start, date_end, location, ticket_url, status, created_by)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                   ->execute([$title, $slug, $catParam, $poster, $short, $long, $start, $end,
                              $place, $ticket ?: null, $status, (int)$admin['id']]);
                $id = (int)$db->lastInsertId();
            }
            sync_artists($db, $id, $artists);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            json_error('Не удалось сохранить проект', 500);
        }

        if ($prev && (string)$prev['poster'] !== $poster) {
            remove_upload((string)$prev['poster']);
        }
        json_ok(['id' => $id, 'slug' => $slug]);

    case 'delete':
        require_method('POST');
        require_admin();
        csrf_check();
        $b  = input();
        $id = (int)($b['id'] ?? 0);

        $st = $db->prepare('SELECT poster FROM exhibitions WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) {
            json_error('Проект не найден', 404);
        }

        $ph = $db->prepare('SELECT file_path FROM exhibition_photos WHERE exhibition_id = ?');
        $ph->execute([$id]);
        foreach ($ph->fetchAll(PDO::FETCH_COLUMN) as $path) {
            remove_upload((string)$path);
        }

        $db->prepare('DELETE FROM exhibitions WHERE id = ?')->execute([$id]);
        remove_upload((string)$row['poster']);
        json_ok();

    case 'upload_poster':
        require_method('POST');
        require_admin();
        csrf_check();
        json_ok(['path' => save_upload('file', 'posters')]);

    case 'add_photo':
        require_method('POST');
        require_admin();
        csrf_check();
        $b  = input();
        $id = (int)($b['exhibition_id'] ?? 0);

        $st = $db->prepare('SELECT 1 FROM exhibitions WHERE id = ?');
        $st->execute([$id]);
        if (!$st->fetch()) {
            json_error('Проект не найден', 404);
        }

        $path    = save_upload('file', 'photos');
        $caption = clean($b['caption'] ?? '', 200);
        $ord     = $db->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM exhibition_photos WHERE exhibition_id = ?');
        $ord->execute([$id]);
        $order   = (int)$ord->fetchColumn();

        $db->prepare('INSERT INTO exhibition_photos (exhibition_id, file_path, caption, sort_order) VALUES (?, ?, ?, ?)')
           ->execute([$id, $path, $caption, $order]);
        json_ok(['id' => (int)$db->lastInsertId(), 'path' => $path]);

    case 'delete_photo':
        require_method('POST');
        require_admin();
        csrf_check();
        $b  = input();
        $id = (int)($b['id'] ?? 0);

        $st = $db->prepare('SELECT file_path FROM exhibition_photos WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        if (!$row) {
            json_error('Фото не найдено', 404);
        }
        $db->prepare('DELETE FROM exhibition_photos WHERE id = ?')->execute([$id]);
        remove_upload((string)$row['file_path']);
        json_ok();

    default:
        json_error('Неизвестное действие', 404);
}