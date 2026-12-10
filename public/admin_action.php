<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/blood_logic.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/dashboard.php');
}

verify_csrf_or_abort();
$admin = require_auth(['admin']);
$pdo = db();

$action = (string) ($_POST['action'] ?? '');

switch ($action) {
    case 'verify_donor':
        $donorId = (int) ($_POST['donor_id'] ?? 0);
        $decision = (string) ($_POST['decision'] ?? '');
        $notes = (string) ($_POST['notes'] ?? '');
        $res = admin_verify_donor($pdo, $donorId, (int) $admin['id'], $decision, $notes);
        if ($res['ok']) {
            $extra = ($res['matched_open_requests'] ?? 0) > 0
                ? ' Automatically matched to ' . $res['matched_open_requests'] . ' open request(s).'
                : '';
            set_flash('success', 'Donor marked ' . $decision . '.' . $extra);
        } else {
            set_flash('error', $res['error']);
        }
        break;

    case 'soft_delete':
        $userId = (int) ($_POST['user_id'] ?? 0);
        $res = admin_set_account_deleted($pdo, $userId, (int) $admin['id'], true);
        set_flash($res['ok'] ? 'info' : 'error', $res['ok'] ? 'User soft-deleted.' : $res['error']);
        break;

    case 'restore_user':
        $userId = (int) ($_POST['user_id'] ?? 0);
        $res = admin_set_account_deleted($pdo, $userId, (int) $admin['id'], false);
        set_flash($res['ok'] ? 'success' : 'error', $res['ok'] ? 'User account restored.' : $res['error']);
        break;

    default:
        set_flash('error', 'Unsupported admin action.');
}

redirect('/dashboard.php');
