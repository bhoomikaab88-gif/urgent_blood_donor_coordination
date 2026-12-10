<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/seed_demo.php';

function current_user(bool $refresh = false): ?array
{
    static $cached = null;
    static $loaded = false;

    start_app_session();

    try {
        $pdo = db();
        ensure_demo_seed($pdo);
    } catch (Throwable) {
        return null;
    }

    if ($loaded && !$refresh) {
        return $cached;
    }

    $userId = (int) ($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        $cached = null;
        $loaded = true;
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT u.*, dp.blood_group, dp.city, dp.state, dp.pincode,
                dp.verification_status, dp.verification_notes, dp.verified_at,
                dp.availability_status, dp.last_donation_date, dp.next_eligible_date
         FROM users u
         LEFT JOIN donor_profiles dp ON dp.user_id = u.id
         WHERE u.id = ?
         LIMIT 1'
    );
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    if (!$user || $user['deleted_at'] !== null || $user['account_status'] !== 'active') {
        unset($_SESSION['user_id']);
        $cached = null;
        $loaded = true;
        return null;
    }

    $cached = $user;
    $loaded = true;
    return $cached;
}

function require_auth(?array $allowedRoles = null, bool $json = false): array
{
    $user = current_user();
    if (!$user) {
        if ($json) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Authentication required']);
            exit;
        }
        set_flash('warning', 'Please sign in to continue.');
        redirect('/login.php');
    }

    if ($allowedRoles !== null && !in_array($user['role'], $allowedRoles, true)) {
        if ($json) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Forbidden for your role']);
            exit;
        }
        set_flash('error', 'You do not have permission to access that action.');
        redirect('/dashboard.php');
    }

    return $user;
}

function donor_effective_state(array $user): string
{
    if (!empty($user['deleted_at'])) {
        return 'deleted';
    }
    $verification = (string) ($user['verification_status'] ?? 'unverified');
    if ($verification === 'unverified') {
        return 'unverified';
    }
    if ($verification === 'rejected') {
        return 'rejected';
    }
    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
    if (!empty($user['next_eligible_date']) && $user['next_eligible_date'] > $today) {
        return 'cooldown';
    }
    return ((string) ($user['availability_status'] ?? 'unavailable')) === 'available'
        ? 'available'
        : 'unavailable';
}

function login_user(string $email, string $password): array
{
    start_app_session();
    $pdo = db();
    ensure_demo_seed($pdo);

    $email = strtolower(trim($email));
    if ($email === '' || $password === '') {
        return ['ok' => false, 'error' => 'Email and password are required.'];
    }

    $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        return ['ok' => false, 'error' => 'Invalid email or password.'];
    }
    if ($user['deleted_at'] !== null) {
        return ['ok' => false, 'error' => 'This account has been deactivated. Contact an administrator.'];
    }
    if ($user['account_status'] !== 'active') {
        return ['ok' => false, 'error' => 'This account is suspended. Contact an administrator.'];
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    log_audit($pdo, (int) $user['id'], 'user', (int) $user['id'], 'login');

    return ['ok' => true, 'user' => $user];
}

function register_user(array $input): array
{
    $pdo = db();
    ensure_demo_seed($pdo);

    $fullName = trim((string) ($input['full_name'] ?? ''));
    $email = strtolower(trim((string) ($input['email'] ?? '')));
    $phone = trim((string) ($input['phone'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    $role = (string) ($input['role'] ?? 'requester');

    if (!in_array($role, ['donor', 'requester'], true)) {
        return ['ok' => false, 'error' => 'Invalid account role selected.'];
    }
    if (mb_strlen($fullName) < 2) {
        return ['ok' => false, 'error' => 'Full name must be at least 2 characters.'];
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Please provide a valid email address.'];
    }
    if (mb_strlen($phone) < 7) {
        return ['ok' => false, 'error' => 'Please provide a valid phone number.'];
    }
    if (strlen($password) < 8) {
        return ['ok' => false, 'error' => 'Password must be at least 8 characters long.'];
    }

    $bloodGroup = (string) ($input['blood_group'] ?? '');
    $city = trim((string) ($input['city'] ?? ''));
    $state = trim((string) ($input['state'] ?? ''));
    $pincode = trim((string) ($input['pincode'] ?? ''));

    if ($role === 'donor') {
        if (!in_array($bloodGroup, BLOOD_GROUPS, true)) {
            return ['ok' => false, 'error' => 'Please select a valid blood group.'];
        }
        if ($city === '' || $state === '') {
            return ['ok' => false, 'error' => 'City and State are required for donor matching.'];
        }
    }

    $exists = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $exists->execute([$email]);
    if ($exists->fetch()) {
        return ['ok' => false, 'error' => 'An account with this email already exists.'];
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO users (full_name, email, phone, password_hash, role) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $fullName,
            $email,
            $phone,
            password_hash($password, PASSWORD_DEFAULT),
            $role,
        ]);
        $userId = (int) $pdo->lastInsertId();

        if ($role === 'donor') {
            $dp = $pdo->prepare(
                'INSERT INTO donor_profiles (user_id, blood_group, city, state, pincode, verification_status, availability_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $dp->execute([
                $userId,
                $bloodGroup,
                $city,
                $state,
                $pincode !== '' ? $pincode : null,
                'unverified',
                'available',
            ]);
        }

        log_audit($pdo, $userId, 'user', $userId, 'registered', ['role' => $role]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'Registration failed. Please try again.'];
    }

    start_app_session();
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    return ['ok' => true, 'user_id' => $userId];
}
