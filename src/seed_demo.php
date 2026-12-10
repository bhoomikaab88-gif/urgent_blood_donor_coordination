<?php

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

function ensure_demo_seed(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    $count = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($count > 0) {
        $checked = true;
        return;
    }

    $lock = $pdo->query("SELECT GET_LOCK('blood_registry_seed', 5)")->fetchColumn();
    if ((int) $lock !== 1) {
        return;
    }

    try {
        $countAgain = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($countAgain > 0) {
            $checked = true;
            return;
        }

        $demoHash = password_hash('Demo@1234', PASSWORD_DEFAULT);

        $pdo->beginTransaction();

        $insUser = $pdo->prepare(
            'INSERT INTO users (full_name, email, phone, password_hash, role, account_status)
             VALUES (?, ?, ?, ?, ?, ?)'
        );

        // 1. Admin
        $insUser->execute(['Dr. Meera Nair (Admin)', 'admin@bloodregistry.local', '+91-98000-10001', $demoHash, 'admin', 'active']);
        $adminId = (int) $pdo->lastInsertId();

        // 2. Requester
        $insUser->execute(['Aarav Kulkarni', 'requester@bloodregistry.local', '+91-98000-10002', $demoHash, 'requester', 'active']);
        $requesterId = (int) $pdo->lastInsertId();

        // 3. Verified Available Donor (O-)
        $insUser->execute(['Priya Deshmukh', 'donor.one@bloodregistry.local', '+91-98000-10003', $demoHash, 'donor', 'active']);
        $donor1 = (int) $pdo->lastInsertId();

        // 4. Verified Available Donor (A+)
        $insUser->execute(['Rohan Sharma', 'donor.two@bloodregistry.local', '+91-98000-10004', $demoHash, 'donor', 'active']);
        $donor2 = (int) $pdo->lastInsertId();

        // 5. Verified Unavailable Donor (B+)
        $insUser->execute(['Neha Joshi', 'donor.three@bloodregistry.local', '+91-98000-10005', $demoHash, 'donor', 'active']);
        $donor3 = (int) $pdo->lastInsertId();

        // 6. Unverified Donor (O+)
        $insUser->execute(['Kabir Verma', 'donor.new@bloodregistry.local', '+91-98000-10006', $demoHash, 'donor', 'active']);
        $donor4 = (int) $pdo->lastInsertId();

        $insProfile = $pdo->prepare(
            'INSERT INTO donor_profiles
             (user_id, blood_group, city, state, pincode, verification_status, verified_by, verified_at, availability_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $now = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        $insProfile->execute([$donor1, 'O-', 'Pune', 'Maharashtra', '411001', 'verified', $adminId, $now, 'available']);
        $insProfile->execute([$donor2, 'A+', 'Pune', 'Maharashtra', '411004', 'verified', $adminId, $now, 'available']);
        $insProfile->execute([$donor3, 'B+', 'Pune', 'Maharashtra', '411038', 'verified', $adminId, $now, 'unavailable']);
        $insProfile->execute([$donor4, 'O+', 'Pune', 'Maharashtra', '411014', 'unverified', null, null, 'available']);

        // Initial active request needing A+ in Pune (matches A+ donor2 rank 1 and O- donor1 rank 2)
        $insReq = $pdo->prepare(
            "INSERT INTO blood_requests
             (request_token, requester_id, patient_name, blood_group, units_needed, urgency, hospital_name, city, state, notes, status, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'notified', ?)"
        );
        $insReq->execute([
            uuid_v4(),
            $requesterId,
            'Suresh Kulkarni',
            'A+',
            2,
            'urgent',
            'Ruby Hall Clinic',
            'Pune',
            'Maharashtra',
            'Scheduled surgery tomorrow morning; cross-match desk open 24x7.',
            urgency_expiry_datetime('urgent'),
        ]);
        $reqId = (int) $pdo->lastInsertId();

        $insNotif = $pdo->prepare(
            "INSERT INTO request_notifications (request_id, donor_id, match_rank, status) VALUES (?, ?, ?, 'pending')"
        );
        $insNotif->execute([$reqId, $donor2, 1]);
        $insNotif->execute([$reqId, $donor1, 2]);

        log_audit($pdo, $adminId, 'system', 1, 'demo_seeded');
        $pdo->commit();
        $checked = true;
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('blood_registry_seed')");
    }
}
