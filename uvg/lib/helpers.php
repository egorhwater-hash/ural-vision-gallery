<?php
// lib/helpers.php: ответы API, чтение запроса, очистка строк
declare(strict_types=1);

// Успешный JSON-ответ
function json_ok(array $data = []): never
{
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Ошибка в формате JSON
function json_error(string $message, int $status = 400): never
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Тело запроса: JSON или обычная форма
function body(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return $cached = [];
    }

    $data = json_decode($raw, true);
    if (is_array($data)) {
        return $cached = $data;
    }

    parse_str($raw, $data);
    return $cached = is_array($data) ? $data : [];
}

// Строка без лишних пробелов, обрезанная по длине (для хранения в БД)
function clean(mixed $value, int $max = 255): string
{
    if (!is_scalar($value)) {
        return '';
    }
    $s = trim((string)$value);
    $s = str_replace("\0", '', $s);
    if (mb_strlen($s, 'UTF-8') > $max) {
        $s = mb_substr($s, 0, $max, 'UTF-8');
    }
    return $s;
}

// Проверка HTTP-метода
function require_method(string $method): void
{
    $actual = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($actual !== strtoupper($method)) {
        json_error('Метод не поддерживается', 405);
    }
}
