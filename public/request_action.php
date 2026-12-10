<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/blood_logic.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/dashboard.php');
}

verify_csrf_or_abort();
$user = require_auth(['requester', 'admin']);
$pdo = db();

$requestId = (int) ($_POST['request_id'] ?? 0);
$action = (string) ($_POST['action'] ?? '');
$reason = (string) ($_POST['reason'] ?? '');

if ($requestId <= 0) {
    set_flash('error', 'Invalid request ID.');
    redirect('/dashboard.php');
}

$res = match ($action) {
    'complete' => complete_blood_request($pdo, $requestId, $user),
    'cancel' => cancel_blood_request($pdo, $requestId, $user, $reason),
    'release' => release_acceptance($pdo, $requestId, $user, $reason),
    'expand_rematch' => expand_and_rematch_request($pdo, $requestId, $user),
    default => ['ok' => false, 'error' => 'Unsupported request action.'],
};

if ($res['ok']) {
    $msg = match ($action) {
        'complete' => 'Donation marked completed! Donor placed on 90-day cooldown until ' . ($res['cooldown_until'] ?? '') . '.',
        'cancel' => 'Request cancelled.',
        'release' => 'Match released and request re-opened for matching.',
        'expand_rematch' => ($res['matched'] ?? 0) > 0
            ? 'Expanded search and notified ' . $res['matched'] . ' additional donor(s).'
            : 'No additional eligible donors found right now.',
        default => 'Action completed.',
    };
    set_flash(($action === 'expand_rematch' && ($res['matched'] ?? 0) === 0) ? 'warning' : 'success', $msg);
} else {
    set_flash('error', $res['error'] ?? 'Action failed.');
}

redirect('/dashboard.php');
