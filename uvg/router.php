<?php
// router.php: маршрутизатор для встроенного сервера PHP.
// Закрывает служебные папки и файлы, остальное отдаёт как обычно.
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = is_string($path) ? $path : '/';

$blocked = str_contains($path, '..')
    || preg_match('#^/(?:data|lib)(?:/|$)#i', $path)
    || preg_match('#^/(?:config|db|router)\.php$#i', $path)
    || preg_match('#^/uploads/.*\.php$#i', $path);

if ($blocked) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    return true;
}

return false;
