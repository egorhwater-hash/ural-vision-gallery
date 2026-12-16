<?php
// lib/domain.php: общие функции: даты и статусы, slug, уведомления, проекты, файлы
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/helpers.php';

const EXH_SELECT = 'SELECT e.*, c.name AS category FROM exhibitions e LEFT JOIN categories c ON c.id = e.category_id';

// Тело запроса: для multipart (загрузка файлов) берём $_POST, иначе JSON
function input(): array
{
    $ct = (string)($_SERVER['CONTENT_TYPE'] ?? '');
    if (strpos($ct, 'multipart/form-data') !== false) {
        return $_POST ?: [];
    }
    return body();
}

function is_valid_date(string $d): bool
{
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt !== false && $dt->format('Y-m-d') === $d;
}

// soon: ещё не открылась, current: идёт, archive: завершилась (дата из today() в config.php)
function date_state(string $start, string $end): string
{
    $today = today();
    if ($today < $start) {
        return 'soon';
    }
    return $today > $end ? 'archive' : 'current';
}

function slugify(string $text): string
{
    $map = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e',
        'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm',
        'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
        'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch',
        'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
    ];
    $text = strtr(mb_strtolower(trim($text), 'UTF-8'), $map);
    $text = trim((string)preg_replace('/[^a-z0-9]+/', '-', $text), '-');
    return $text !== '' ? substr($text, 0, 100) : 'project';
}

function unique_slug(PDO $db, string $base, int $ignoreId = 0): string
{
    $st = $db->prepare('SELECT id FROM exhibitions WHERE slug = ?');
    $slug = $base;
    $n = 2;
    while (true) {
        $st->execute([$slug]);
        $row = $st->fetch();
        if (!$row || (int)$row['id'] === $ignoreId) {
            return $slug;
        }
        $slug = $base . '-' . $n;
        $n++;
    }
}

// Поиск проекта по id или slug. Черновики видны только администратору
function load_exhibition(PDO $db, array $src, bool $allowDraft): ?array
{
    $id   = (int)($src['id'] ?? 0);
    $slug = clean($src['slug'] ?? '', 120);
    if ($id > 0) {
        $st = $db->prepare(EXH_SELECT . ' WHERE e.id = ?');
        $st->execute([$id]);
    } elseif ($slug !== '') {
        $st = $db->prepare(EXH_SELECT . ' WHERE e.slug = ?');
        $st->execute([$slug]);
    } else {
        return null;
    }
    $row = $st->fetch();
    if (!$row || (!$allowDraft && $row['status'] !== 'published')) {
        return null;
    }
    return $row;
}

// Проект в формате для фронтенда. full = true добавляет лонгрид и фото
function exhibition_out(PDO $db, array $e, bool $full = false): array
{
    $st = $db->prepare('SELECT a.name FROM artists a
                        JOIN exhibition_artists ea ON ea.artist_id = a.id
                        WHERE ea.exhibition_id = ? ORDER BY a.name');
    $st->execute([(int)$e['id']]);

    $out = [
        'id'                => (int)$e['id'],
        'title'             => $e['title'],
        'slug'              => $e['slug'],
        'category'          => $e['category'],
        'category_id'       => $e['category_id'] !== null ? (int)$e['category_id'] : null,
        'poster'            => $e['poster'],
        'short_description' => $e['short_description'],
        'date_start'        => $e['date_start'],
        'date_end'          => $e['date_end'],
        'location'          => $e['location'],
        'ticket_url'        => $e['ticket_url'],
        'publish_status'    => $e['status'],
        'state'             => date_state($e['date_start'], $e['date_end']),
        'artists'           => array_column($st->fetchAll(), 'name'),
    ];

    if ($full) {
        $out['longread'] = $e['longread'];
        $ph = $db->prepare('SELECT id, file_path, caption FROM exhibition_photos
                            WHERE exhibition_id = ? ORDER BY sort_order, id');
        $ph->execute([(int)$e['id']]);
        $out['photos'] = $ph->fetchAll();
    }
    return $out;
}

// Список художников из массива или строки через запятую / точку с запятой / перенос строки
function artists_from_input($raw): array
{
    if (is_string($raw)) {
        $raw = preg_split('/[,;\n]+/u', $raw) ?: [];
    }
    if (!is_array($raw)) {
        return [];
    }
    $names = [];
    foreach ($raw as $n) {
        $n = clean((string)$n, 100);
        if ($n !== '' && !in_array($n, $names, true)) {
            $names[] = $n;
        }
    }
    return array_slice($names, 0, 30);
}

function sync_artists(PDO $db, int $exhibitionId, array $names): void
{
    $db->prepare('DELETE FROM exhibition_artists WHERE exhibition_id = ?')->execute([$exhibitionId]);
    $ins  = $db->prepare('INSERT OR IGNORE INTO artists (name) VALUES (?)');
    $sel  = $db->prepare('SELECT id FROM artists WHERE name = ?');
    $link = $db->prepare('INSERT OR IGNORE INTO exhibition_artists (exhibition_id, artist_id) VALUES (?, ?)');
    foreach ($names as $name) {
        $ins->execute([$name]);
        $sel->execute([$name]);
        $link->execute([$exhibitionId, (int)$sel->fetchColumn()]);
    }
}

// Уведомления
function notify_user(PDO $db, int $userId, string $type, string $message): void
{
    $db->prepare('INSERT INTO notifications (user_id, type, message) VALUES (?, ?, ?)')
       ->execute([$userId, $type, $message]);
}

function notify_admins(PDO $db, string $type, string $message): void
{
    $ids = $db->query('SELECT id FROM admins')->fetchAll(PDO::FETCH_COLUMN);
    $st  = $db->prepare('INSERT INTO notifications (admin_id, type, message) VALUES (?, ?, ?)');
    foreach ($ids as $id) {
        $st->execute([(int)$id, $type, $message]);
    }
}

// Имитация рассылки: письма не отправляются, строки пишутся в data/mail.log
function mail_log(string $line): void
{
    file_put_contents(
        dirname(DB_PATH) . '/mail.log',
        '[' . date('Y-m-d H:i:s') . '] ' . $line . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

// Удаление загруженного файла. Чужие пути (например, images/...) не трогаем
function remove_upload(string $path): void
{
    if ($path === '' || strpos($path, 'uploads/') !== 0 || strpos($path, '..') !== false) {
        return;
    }
    $full = __DIR__ . '/../' . $path;
    if (is_file($full)) {
        @unlink($full);
    }
}