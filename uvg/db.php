<?php
// db.php: подключение к SQLite, схема и начальные данные
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/seed.php';

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dir = dirname(DB_PATH);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Не удалось создать папку data');
    }

    $pdo = new PDO('sqlite:' . DB_PATH, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');

    init_schema($pdo);
    seed_defaults($pdo);

    return $pdo;
}

function init_schema(PDO $db): void
{
    $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS users (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    name          TEXT    NOT NULL,
    email         TEXT    NOT NULL UNIQUE,
    password_hash TEXT    NOT NULL,
    subscribed    INTEGER NOT NULL DEFAULT 0,
    is_blocked    INTEGER NOT NULL DEFAULT 0,
    created_at    TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS admins (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    login         TEXT    NOT NULL UNIQUE,
    password_hash TEXT    NOT NULL,
    created_at    TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS categories (
    id   INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT    NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS exhibitions (
    id                INTEGER PRIMARY KEY AUTOINCREMENT,
    title             TEXT    NOT NULL,
    slug              TEXT    NOT NULL UNIQUE,
    category_id       INTEGER REFERENCES categories(id) ON DELETE SET NULL,
    poster            TEXT    NOT NULL DEFAULT '',
    short_description TEXT    NOT NULL DEFAULT '',
    longread          TEXT    NOT NULL DEFAULT '',
    date_start        TEXT    NOT NULL,
    date_end          TEXT    NOT NULL,
    location          TEXT    NOT NULL DEFAULT '',
    ticket_url        TEXT,
    status            TEXT    NOT NULL DEFAULT 'published'
                              CHECK (status IN ('published', 'draft')),
    created_by        INTEGER REFERENCES admins(id) ON DELETE SET NULL,
    created_at        TEXT    NOT NULL DEFAULT (datetime('now')),
    updated_at        TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS artists (
    id   INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT    NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS exhibition_artists (
    exhibition_id INTEGER NOT NULL REFERENCES exhibitions(id) ON DELETE CASCADE,
    artist_id     INTEGER NOT NULL REFERENCES artists(id)     ON DELETE CASCADE,
    PRIMARY KEY (exhibition_id, artist_id)
);

CREATE TABLE IF NOT EXISTS exhibition_photos (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    exhibition_id INTEGER NOT NULL REFERENCES exhibitions(id) ON DELETE CASCADE,
    file_path     TEXT    NOT NULL,
    caption       TEXT    NOT NULL DEFAULT '',
    sort_order    INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS reviews (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    exhibition_id  INTEGER NOT NULL REFERENCES exhibitions(id) ON DELETE CASCADE,
    user_id        INTEGER NOT NULL REFERENCES users(id)       ON DELETE CASCADE,
    rating         INTEGER NOT NULL CHECK (rating BETWEEN 1 AND 5),
    text           TEXT    NOT NULL,
    status         TEXT    NOT NULL DEFAULT 'pending'
                           CHECK (status IN ('pending', 'approved', 'rejected')),
    moderator_note TEXT,
    moderated_by   INTEGER REFERENCES admins(id) ON DELETE SET NULL,
    moderated_at   TEXT,
    created_at     TEXT    NOT NULL DEFAULT (datetime('now')),
    UNIQUE (exhibition_id, user_id)
);

CREATE TABLE IF NOT EXISTS ticket_claims (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    exhibition_id INTEGER NOT NULL REFERENCES exhibitions(id) ON DELETE CASCADE,
    user_id       INTEGER REFERENCES users(id) ON DELETE SET NULL,
    created_at    TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS ticket_prices (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    title      TEXT    NOT NULL,
    price      INTEGER NOT NULL DEFAULT 0,
    sort_order INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS subscribers (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    email      TEXT    NOT NULL UNIQUE,
    user_id    INTEGER REFERENCES users(id) ON DELETE SET NULL,
    is_active  INTEGER NOT NULL DEFAULT 1,
    created_at TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS newsletters (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    subject          TEXT    NOT NULL,
    body             TEXT    NOT NULL,
    recipients_count INTEGER NOT NULL DEFAULT 0,
    sent_by          INTEGER REFERENCES admins(id) ON DELETE SET NULL,
    sent_at          TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS notifications (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id    INTEGER REFERENCES users(id)  ON DELETE CASCADE,
    admin_id   INTEGER REFERENCES admins(id) ON DELETE CASCADE,
    type       TEXT    NOT NULL,
    message    TEXT    NOT NULL,
    is_read    INTEGER NOT NULL DEFAULT 0,
    created_at TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_exhibitions_status ON exhibitions(status);
CREATE INDEX IF NOT EXISTS idx_reviews_status ON reviews(status);
CREATE INDEX IF NOT EXISTS idx_notifications_user ON notifications(user_id, is_read);
CREATE INDEX IF NOT EXISTS idx_notifications_admin ON notifications(admin_id, is_read);
SQL);
}

function seed_defaults(PDO $db): void
{
    // Категории
    if ((int)$db->query('SELECT COUNT(*) FROM categories')->fetchColumn() === 0) {
        $st = $db->prepare('INSERT INTO categories (name) VALUES (?)');
        foreach ([
            'Живопись',
            'Графика',
            'Фотография',
            'Медиаарт',
            'Скульптура',
            'Инсталляция',
            'Уличное искусство',
        ] as $name) {
            $st->execute([$name]);
        }
    }

    // Администратор
    if ((int)$db->query('SELECT COUNT(*) FROM admins')->fetchColumn() === 0) {
        $db->prepare('INSERT INTO admins (login, password_hash) VALUES (?, ?)')
           ->execute([ADMIN_EMAIL, password_hash(ADMIN_PASSWORD, PASSWORD_DEFAULT)]);
    }

    // Демо-пользователь
    if ((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) {
        $db->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)')
           ->execute([
               DEMO_USER_NAME,
               DEMO_USER_EMAIL,
               password_hash(DEMO_USER_PASSWORD, PASSWORD_DEFAULT),
           ]);
    }

    // Цены на билеты
    if ((int)$db->query('SELECT COUNT(*) FROM ticket_prices')->fetchColumn() === 0) {
        $st = $db->prepare('INSERT INTO ticket_prices (title, price, sort_order) VALUES (?, ?, ?)');
        $st->execute(['Взрослый билет', 300, 1]);
        $st->execute(['Льготный билет (школьники, студенты, пенсионеры)', 150, 2]);
        $st->execute(['Дети до 7 лет, ветераны, люди с инвалидностью', 0, 3]);
    }

    // Демонстрационные выставки
    seed_exhibitions($db);
}
