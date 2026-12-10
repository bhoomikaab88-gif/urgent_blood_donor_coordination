<?php

declare(strict_types=1);

require_once __DIR__ . '/../../src/auth.php';
require_once __DIR__ . '/../../src/blood_logic.php';

$user = require_auth(null, true);
$pdo = db();
expire_stale_requests($pdo);

$sigStmt = $pdo->query(
    'SELECT COALESCE(MAX(updated_at), "0") AS req_ts,
            (SELECT COUNT(*) FROM request_notifications) AS notif_cnt,
            (SELECT COALESCE(MAX(updated_at), "0") FROM donor_profiles) AS dp_ts
     FROM blood_requests'
);
$sigRow = $sigStmt->fetch();
$signature = md5(($sigRow['req_ts'] ?? '') . '|' . ($sigRow['notif_cnt'] ?? '') . '|' . ($sigRow['dp_ts'] ?? ''));

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'user_id' => (int) $user['id'],
    'role' => $user['role'],
    'signature' => $signature,
]);
