<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/blood_logic.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/dashboard.php');
}

verify_csrf_or_abort();
$user = require_auth(['donor']);
$pdo = db();

$action = (string) ($_POST['action'] ?? '');
$requestId = (int) ($_POST['request_id'] ?? 0);

switch ($action) {
    case 'toggle_availability':
        $target = (string) ($_POST['availability_status'] ?? '');
        $res = toggle_donor_availability($pdo, $user, $target);
        if ($res['ok']) {
            $extra = ($res['matched_open_requests'] ?? 0) > 0
                ? ' Matched you to ' . $res['matched_open_requests'] . ' open request(s)!'
                : '';
            set_flash('success', 'Availability updated to ' . $target . '.' . $extra);
        } else {
            set_flash('error', $res['error']);
        }
        break;

    case 'accept':
        $res = accept_blood_request($pdo, $requestId, (int) $user['id']);
        if ($res['ok']) {
            set_flash('success', 'Request accepted! Requester contact details are now unlocked below.');
        } else {
            set_flash('error', $res['error']);
        }
        break;

    case 'decline':
        $res = decline_notification($pdo, $requestId, (int) $user['id']);
        set_flash($res['ok'] ? 'info' : 'error', $res['ok'] ? 'Notification declined.' : $res['error']);
        break;

    case 'release':
        $reason = (string) ($_POST['reason'] ?? 'Released by donor');
        $res = release_acceptance($pdo, $requestId, $user, $reason);
        set_flash($res['ok'] ? 'info' : 'error', $res['ok'] ? 'Acceptance released; request re-opened to other donors.' : $res['error']);
        break;

    default:
        set_flash('error', 'Unsupported donor action.');
}

redirect('/dashboard.php');
