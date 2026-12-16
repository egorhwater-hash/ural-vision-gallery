<?php
// api/stats.php: сводка для панели управления (только администратор)
declare(strict_types=1);

require_once __DIR__ . '/../lib/domain.php';
require_once __DIR__ . '/../lib/auth.php';

start_session();
$db = db();

require_method('GET');
require_admin();

$by = ['current' => 0, 'soon' => 0, 'archive' => 0, 'drafts' => 0];
foreach ($db->query('SELECT date_start, date_end, status FROM exhibitions')->fetchAll() as $e) {
    if ($e['status'] === 'draft') {
        $by['drafts']++;
        continue;
    }
    $by[date_state($e['date_start'], $e['date_end'])]++;
}

json_ok([
    'exhibitions'     => $by,
    'pending_reviews' => (int)$db->query("SELECT COUNT(*) FROM reviews WHERE status = 'pending'")->fetchColumn(),
    'users'           => (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn(),
    'ticket_claims'   => (int)$db->query('SELECT COUNT(*) FROM ticket_claims')->fetchColumn(),
    'subscribers'     => (int)$db->query('SELECT COUNT(*) FROM subscribers WHERE is_active = 1')->fetchColumn(),
    'newsletters'     => (int)$db->query('SELECT COUNT(*) FROM newsletters')->fetchColumn(),
]);