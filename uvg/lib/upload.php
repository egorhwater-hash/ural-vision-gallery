<?php
// lib/upload.php: проверка и сохранение загруженных изображений
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/helpers.php';

// Возвращает путь вида uploads/posters/abc123.jpg
function save_upload(string $field, string $subdir): string
{
    $f = $_FILES[$field] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
        if (($f['error'] ?? null) === UPLOAD_ERR_INI_SIZE || ($f['error'] ?? null) === UPLOAD_ERR_FORM_SIZE) {
            json_error('Файл слишком большой для настроек сервера');
        }
        json_error('Файл не загружен');
    }
    if ($f['size'] > UPLOAD_MAX) {
        json_error('Файл больше 5 МБ');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if ($ext === null || @getimagesize($f['tmp_name']) === false) {
        json_error('Допустимы только JPEG, PNG и WebP');
    }

    $dir = UPLOAD_DIR . '/' . $subdir;
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        json_error('Не удалось создать папку для файлов', 500);
    }

    $name = bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
        json_error('Не удалось сохранить файл', 500);
    }
    return 'uploads/' . $subdir . '/' . $name;
}