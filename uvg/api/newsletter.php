<?php
// api/newsletter.php: рассылка (имитация: журнал в БД и строки в data/mail.log)
declare(strict_types=1);

require_once __DIR__ . '/../lib/domain.php';
require_once __DIR__ . '/../lib/auth.php';

start_session();
$db     = db();
$action = (string)($_GET['action'] ?? '');

switch ($action) {

    case 'list':
        require_method('GET');
        require_admin();
        json_ok(['items' => $db->query(
            'SELECT n.id, n.subject, n.recipients_count, n.sent_at, a.login AS sent_by
             FROM newsletters n LEFT JOIN admins a ON a.id = n.sent_by
             ORDER BY n.sent_at DESC, n.id DESC'
        )->fetchAll()]);

    case 'send':
        require_method('POST');
        $admin = require_admin();
        csrf_check();
        $b        = input();
        $subject  = clean($b['subject'] ?? '', 200);
        $body     = clean($b['body'] ?? '', 10000);
        $audience = (($b['audience'] ?? '') === 'registered') ? 'registered' : 'all';

        if ($subject === '' || $body === '') {
            json_error('Заполните тему и текст письма');
        }

        $where  = $audience === 'registered' ? ' AND user_id IS NOT NULL' : '';
        $emails = $db->query("SELECT email FROM subscribers WHERE is_active = 1$where")
                     ->fetchAll(PDO::FETCH_COLUMN);

        $db->prepare('INSERT INTO newsletters (subject, body, recipients_count, sent_by) VALUES (?, ?, ?, ?)')
           ->execute([$subject, $body, count($emails), (int)$admin['id']]);

        foreach ($emails as $email) {
            mail_log('TO: ' . $email . ' | SUBJECT: ' . $subject);
        }
        json_ok(['recipients' => count($emails)]);

    default:
        json_error('Неизвестное действие', 404);
}