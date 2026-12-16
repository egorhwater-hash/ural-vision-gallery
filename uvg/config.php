<?php
// config.php: основные настройки проекта
declare(strict_types=1);

// Пути и лимиты
const DB_PATH    = __DIR__ . '/data/uvg.sqlite';
const UPLOAD_DIR = __DIR__ . '/uploads';
const UPLOAD_MAX = 5 * 1024 * 1024; // 5 МБ

// Демо-данные создаются только при пустой базе
const SEED_DEMO = true;

// Первый администратор (создаётся один раз при инициализации базы)
const ADMIN_EMAIL    = 'admin@ural.test';
const ADMIN_PASSWORD = 'admin12345';

// Демонстрационный пользователь
const DEMO_USER_NAME     = 'Пользователь Демо';
const DEMO_USER_EMAIL    = 'user@ural.test';
const DEMO_USER_PASSWORD = 'user12345';

// Часовой пояс галереи
date_default_timezone_set('Asia/Yekaterinburg');

// Ошибки не должны попадать в JSON-ответы API
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Текущая дата в формате YYYY-MM-DD
function today(): string
{
    return date('Y-m-d');
}
