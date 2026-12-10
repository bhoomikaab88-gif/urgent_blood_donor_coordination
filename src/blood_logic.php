<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

/**
 * RBC compatibility matrix ordered with exact match first so rare O- supply
 * is preserved whenever a group-specific donor is available.
 */
function compatible_donor_groups(string $recipientGroup): array
{
    return match ($recipientGroup) {
        'O-'  => ['O-'],
        'O+'  => ['O+', 'O-'],
        'A-'  => ['A-', 'O-'],
        'A+'  => ['A+', 'A-', 'O+', 'O-'],
        'B-'  => ['B-', 'O-'],
        'B+'  => ['B+', 'B-', 'O+', 'O-'],
        'AB-' => ['AB-', 'A-', 'B-', 'O-'],
        'AB+' => ['AB+', 'AB-', 'A+', 'A-', 'B+', 'B-', 'O+', 'O-'],
        default => [],
    };
}

function expire_stale_requests(PDO $pdo): int
{
    $stmt = $pdo->query(
        "SELECT id FROM blood_requests
         WHERE status IN ('pending', 'notified') AND expires_at <= NOW()"
    );
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) {
        return 0;
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    $pdo->beginTransaction();
    try {
        $updReq = $pdo->prepare(
            "UPDATE blood_requests SET status = 'expired'
             WHERE id IN ($placeholders) AND status IN ('pending', 'notified')"
        );
        $updReq->execute($ids);

        $updNotif = $pdo->prepare(
            "UPDATE request_notifications SET status = 'expired', responded_at = NOW()
             WHERE request_id IN ($placeholders) AND status = 'pending'"
        );
        $updNotif->execute($ids);

        foreach ($ids as $id) {
            log_audit($pdo, null, 'blood_request', (int) $id, 'expired_auto');
        }
        $pdo->commit();
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return 0;
    }

    return count($ids);
}

function run_matching_for_request(PDO $pdo, int $requestId, int $limit = MATCH_BATCH_SIZE): array
{
    $reqStmt = $pdo->prepare('SELECT * FROM blood_requests WHERE id = ? LIMIT 1');
    $reqStmt->execute([$requestId]);
    $req = $reqStmt->fetch();

    if (!$req || !in_array($req['status'], ['pending', 'notified'], true)) {
        return ['matched' => 0, 'status' => $req['status'] ?? 'unknown'];
    }

    $groups = compatible_donor_groups($req['blood_group']);
    if (!$groups) {
        return ['matched' => 0, 'status' => $req['status']];
    }

    $groupPlaceholders = implode(',', array_fill(0, count($groups), '?'));
    $locationFilter = $req['search_scope'] === 'state'
        ? 'LOWER(dp.state) = LOWER(?)'
        : 'LOWER(dp.city) = LOWER(?)';
    $locationValue = $req['search_scope'] === 'state' ? $req['state'] : $req['city'];

    $sql = "
        SELECT u.id AS donor_id, dp.blood_group, dp.city, dp.last_donation_date
        FROM users u
        INNER JOIN donor_profiles dp ON dp.user_id = u.id
        LEFT JOIN request_notifications rn
            ON rn.request_id = ? AND rn.donor_id = u.id
        WHERE u.deleted_at IS NULL
          AND u.account_status = 'active'
          AND u.role = 'donor'
          AND u.id != ?
          AND dp.verification_status = 'verified'
          AND dp.availability_status = 'available'
          AND (dp.next_eligible_date IS NULL OR dp.next_eligible_date <= CURDATE())
          AND dp.blood_group IN ($groupPlaceholders)
          AND $locationFilter
          AND rn.id IS NULL
        ORDER BY
          CASE WHEN dp.blood_group = ? THEN 0 ELSE 1 END ASC,
          CASE WHEN LOWER(dp.city) = LOWER(?) THEN 0 ELSE 1 END ASC,
          CASE WHEN dp.last_donation_date IS NULL THEN 0 ELSE 1 END ASC,
          dp.last_donation_date ASC,
          u.id ASC
        LIMIT " . max(1, min(100, (int) $limit)) . "
    ";

    $params = array_merge(
        [$requestId, (int) $req['requester_id']],
        $groups,
        [$locationValue, $req['blood_group'], $req['city']]
    );

    $donorStmt = $pdo->prepare($sql);
    $donorStmt->execute($params);
    $matches = $donorStmt->fetchAll();

    if (!$matches) {
        return ['matched' => 0, 'status' => $req['status']];
    }

    $insertNotif = $pdo->prepare(
        'INSERT INTO request_notifications (request_id, donor_id, match_rank, status)
         VALUES (?, ?, ?, ?)'
    );

    $rank = 1;
    foreach ($matches as $m) {
        $insertNotif->execute([$requestId, (int) $m['donor_id'], $rank++, 'pending']);
    }

    if ($req['status'] === 'pending') {
        $upd = $pdo->prepare("UPDATE blood_requests SET status = 'notified' WHERE id = ? AND status = 'pending'");
        $upd->execute([$requestId]);
    }

    log_audit($pdo, null, 'blood_request', $requestId, 'matched_donors', [
        'newly_notified' => count($matches),
        'scope' => $req['search_scope'],
    ]);

    return ['matched' => count($matches), 'status' => 'notified'];
}

function match_open_requests_for_donor(PDO $pdo, int $donorId): int
{
    $donorStmt = $pdo->prepare(
        "SELECT u.id, u.account_status, u.deleted_at, dp.*
         FROM users u
         INNER JOIN donor_profiles dp ON dp.user_id = u.id
         WHERE u.id = ? LIMIT 1"
    );
    $donorStmt->execute([$donorId]);
    $donor = $donorStmt->fetch();

    if (
        !$donor ||
        $donor['deleted_at'] !== null ||
        $donor['account_status'] !== 'active' ||
        $donor['verification_status'] !== 'verified' ||
        $donor['availability_status'] !== 'available'
    ) {
        return 0;
    }

    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
    if (!empty($donor['next_eligible_date']) && $donor['next_eligible_date'] > $today) {
        return 0;
    }

    $reqStmt = $pdo->prepare(
        "SELECT id, blood_group, city, state, search_scope, requester_id, status
         FROM blood_requests
         WHERE status IN ('pending', 'notified')
           AND expires_at > NOW()
           AND requester_id != ?"
    );
    $reqStmt->execute([$donorId]);
    $requests = $reqStmt->fetchAll();

    $notifiedCount = 0;
    foreach ($requests as $req) {
        if (!in_array($donor['blood_group'], compatible_donor_groups($req['blood_group']), true)) {
            continue;
        }
        $cityMatch = strcasecmp($donor['city'], $req['city']) === 0;
        $stateMatch = strcasecmp($donor['state'], $req['state']) === 0;
        if (($req['search_scope'] === 'city' && !$cityMatch) || ($req['search_scope'] === 'state' && !$stateMatch)) {
            continue;
        }

        $check = $pdo->prepare('SELECT id FROM request_notifications WHERE request_id = ? AND donor_id = ? LIMIT 1');
        $check->execute([(int) $req['id'], $donorId]);
        if ($check->fetch()) {
            continue;
        }

        $ins = $pdo->prepare(
            "INSERT INTO request_notifications (request_id, donor_id, match_rank, status) VALUES (?, ?, 99, 'pending')"
        );
        $ins->execute([(int) $req['id'], $donorId]);

        if ($req['status'] === 'pending') {
            $pdo->prepare("UPDATE blood_requests SET status = 'notified' WHERE id = ? AND status = 'pending'")
                ->execute([(int) $req['id']]);
        }
        $notifiedCount++;
    }

    return $notifiedCount;
}

function create_blood_request(PDO $pdo, int $requesterId, array $input): array
{
    expire_stale_requests($pdo);

    $patientName = trim((string) ($input['patient_name'] ?? ''));
    $bloodGroup = (string) ($input['blood_group'] ?? '');
    $units = (int) ($input['units_needed'] ?? 1);
    $urgency = (string) ($input['urgency'] ?? 'urgent');
    $hospital = trim((string) ($input['hospital_name'] ?? ''));
    $city = trim((string) ($input['city'] ?? ''));
    $state = trim((string) ($input['state'] ?? ''));
    $notes = trim((string) ($input['notes'] ?? ''));
    $token = trim((string) ($input['request_token'] ?? ''));

    if ($token === '') {
        $token = uuid_v4();
    }

    if (mb_strlen($patientName) < 2) {
        return ['ok' => false, 'error' => 'Patient name is required.'];
    }
    if (!in_array($bloodGroup, BLOOD_GROUPS, true)) {
        return ['ok' => false, 'error' => 'Select a valid blood group.'];
    }
    if ($units < 1 || $units > 6) {
        return ['ok' => false, 'error' => 'Units needed must be between 1 and 6.'];
    }
    if (!in_array($urgency, URGENCY_LEVELS, true)) {
        return ['ok' => false, 'error' => 'Select a valid urgency level.'];
    }
    if ($hospital === '' || $city === '' || $state === '') {
        return ['ok' => false, 'error' => 'Hospital name, city, and state are required.'];
    }

    // Idempotency guard against double submits
    $dupStmt = $pdo->prepare('SELECT id FROM blood_requests WHERE request_token = ? LIMIT 1');
    $dupStmt->execute([$token]);
    if ($existing = $dupStmt->fetch()) {
        return ['ok' => true, 'request_id' => (int) $existing['id'], 'matched' => 0, 'duplicate' => true];
    }

    // Active-request spam cap
    $openStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM blood_requests WHERE requester_id = ? AND status IN ('pending', 'notified', 'accepted')"
    );
    $openStmt->execute([$requesterId]);
    if ((int) $openStmt->fetchColumn() >= MAX_OPEN_REQUESTS_PER_USER) {
        return ['ok' => false, 'error' => 'You already have ' . MAX_OPEN_REQUESTS_PER_USER . ' open requests. Complete or cancel one before submitting another.'];
    }

    $expiresAt = urgency_expiry_datetime($urgency);

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO blood_requests
             (request_token, requester_id, patient_name, blood_group, units_needed, urgency, hospital_name, city, state, notes, status, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)"
        );
        $stmt->execute([
            $token,
            $requesterId,
            $patientName,
            $bloodGroup,
            $units,
            $urgency,
            $hospital,
            $city,
            $state,
            $notes !== '' ? $notes : null,
            $expiresAt,
        ]);
        $requestId = (int) $pdo->lastInsertId();
        log_audit($pdo, $requesterId, 'blood_request', $requestId, 'created', [
            'blood_group' => $bloodGroup,
            'city' => $city,
            'urgency' => $urgency,
        ]);
        $pdo->commit();
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'Could not save blood request.'];
    }

    $matchResult = run_matching_for_request($pdo, $requestId);

    return [
        'ok' => true,
        'request_id' => $requestId,
        'matched' => $matchResult['matched'],
        'status' => $matchResult['status'],
    ];
}

function accept_blood_request(PDO $pdo, int $requestId, int $donorId): array
{
    expire_stale_requests($pdo);

    $pdo->beginTransaction();
    try {
        // Lock the request row to eliminate concurrent acceptance race conditions
        $reqStmt = $pdo->prepare('SELECT * FROM blood_requests WHERE id = ? FOR UPDATE');
        $reqStmt->execute([$requestId]);
        $req = $reqStmt->fetch();

        if (!$req) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Request not found.'];
        }
        if ($req['status'] === 'accepted') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'This request was already accepted by another donor.'];
        }
        if ($req['status'] !== 'notified') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'This request is no longer open (current state: ' . $req['status'] . ').'];
        }
        if ($req['expires_at'] <= (new DateTimeImmutable('now'))->format('Y-m-d H:i:s')) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'This request has just expired.'];
        }

        // Verify donor eligibility at acceptance time
        $donorStmt = $pdo->prepare(
            "SELECT u.account_status, u.deleted_at, dp.verification_status, dp.availability_status, dp.next_eligible_date
             FROM users u
             INNER JOIN donor_profiles dp ON dp.user_id = u.id
             WHERE u.id = ? FOR UPDATE"
        );
        $donorStmt->execute([$donorId]);
        $donor = $donorStmt->fetch();

        if (
            !$donor ||
            $donor['deleted_at'] !== null ||
            $donor['account_status'] !== 'active' ||
            $donor['verification_status'] !== 'verified'
        ) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Only active, verified donors can accept requests.'];
        }

        $today = (new DateTimeImmutable('today'))->format('Y-m-d');
        if (!empty($donor['next_eligible_date']) && $donor['next_eligible_date'] > $today) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'You are currently in a post-donation cooldown until ' . $donor['next_eligible_date'] . '.'];
        }

        // Verify donor actually holds a pending notification for this request
        $notifStmt = $pdo->prepare(
            "SELECT id, status FROM request_notifications WHERE request_id = ? AND donor_id = ? FOR UPDATE"
        );
        $notifStmt->execute([$requestId, $donorId]);
        $notif = $notifStmt->fetch();

        if (!$notif || $notif['status'] !== 'pending') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'No active notification found for your account on this request.'];
        }

        $pdo->prepare(
            "UPDATE blood_requests
             SET status = 'accepted', accepted_donor_id = ?, accepted_at = NOW()
             WHERE id = ?"
        )->execute([$donorId, $requestId]);

        $pdo->prepare(
            "UPDATE request_notifications SET status = 'accepted', responded_at = NOW()
             WHERE id = ?"
        )->execute([(int) $notif['id']]);

        $pdo->prepare(
            "UPDATE request_notifications SET status = 'superseded', responded_at = NOW()
             WHERE request_id = ? AND donor_id != ? AND status = 'pending'"
        )->execute([$requestId, $donorId]);

        log_audit($pdo, $donorId, 'blood_request', $requestId, 'accepted');
        $pdo->commit();
        return ['ok' => true];
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'Could not accept request due to a server error.'];
    }
}

function decline_notification(PDO $pdo, int $requestId, int $donorId): array
{
    $stmt = $pdo->prepare(
        "UPDATE request_notifications
         SET status = 'declined', responded_at = NOW()
         WHERE request_id = ? AND donor_id = ? AND status = 'pending'"
    );
    $stmt->execute([$requestId, $donorId]);
    if ($stmt->rowCount() === 0) {
        return ['ok' => false, 'error' => 'Notification could not be declined (may already be closed).'];
    }
    log_audit($pdo, $donorId, 'blood_request', $requestId, 'donor_declined');
    return ['ok' => true];
}

function release_acceptance(PDO $pdo, int $requestId, array $actor, string $reason): array
{
    $pdo->beginTransaction();
    try {
        $reqStmt = $pdo->prepare('SELECT * FROM blood_requests WHERE id = ? FOR UPDATE');
        $reqStmt->execute([$requestId]);
        $req = $reqStmt->fetch();

        if (!$req || $req['status'] !== 'accepted') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Only an accepted request can be released.'];
        }

        $actorId = (int) $actor['id'];
        $isAllowed = $actor['role'] === 'admin'
            || $actorId === (int) $req['requester_id']
            || $actorId === (int) $req['accepted_donor_id'];

        if (!$isAllowed) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'You are not authorized to release this match.'];
        }

        $prevDonorId = (int) $req['accepted_donor_id'];

        // Mark releasing donor's notification as declined so they aren't immediately re-notified
        $pdo->prepare(
            "UPDATE request_notifications SET status = 'declined', responded_at = NOW()
             WHERE request_id = ? AND donor_id = ?"
        )->execute([$requestId, $prevDonorId]);

        // Re-open superseded notifications only for donors who are still eligible
        $pdo->prepare(
            "UPDATE request_notifications rn
             INNER JOIN users u ON u.id = rn.donor_id
             INNER JOIN donor_profiles dp ON dp.user_id = u.id
             SET rn.status = 'pending', rn.responded_at = NULL
             WHERE rn.request_id = ? AND rn.status = 'superseded'
               AND u.deleted_at IS NULL AND u.account_status = 'active'
               AND dp.verification_status = 'verified'
               AND dp.availability_status = 'available'
               AND (dp.next_eligible_date IS NULL OR dp.next_eligible_date <= CURDATE())"
        )->execute([$requestId]);

        $pendingCountStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM request_notifications WHERE request_id = ? AND status = 'pending'"
        );
        $pendingCountStmt->execute([$requestId]);
        $newStatus = ((int) $pendingCountStmt->fetchColumn() > 0) ? 'notified' : 'pending';

        $pdo->prepare(
            "UPDATE blood_requests
             SET status = ?, accepted_donor_id = NULL, accepted_at = NULL
             WHERE id = ?"
        )->execute([$newStatus, $requestId]);

        log_audit($pdo, $actorId, 'blood_request', $requestId, 'acceptance_released', [
            'previous_donor_id' => $prevDonorId,
            'reason' => trim($reason),
        ]);
        $pdo->commit();
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'Failed to release acceptance.'];
    }

    run_matching_for_request($pdo, $requestId);
    return ['ok' => true];
}

function complete_blood_request(PDO $pdo, int $requestId, array $actor): array
{
    $pdo->beginTransaction();
    try {
        $reqStmt = $pdo->prepare('SELECT * FROM blood_requests WHERE id = ? FOR UPDATE');
        $reqStmt->execute([$requestId]);
        $req = $reqStmt->fetch();

        if (!$req || $req['status'] !== 'accepted' || empty($req['accepted_donor_id'])) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Only an accepted request can be marked completed.'];
        }

        $actorId = (int) $actor['id'];
        if ($actor['role'] !== 'admin' && $actorId !== (int) $req['requester_id']) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Only the requester or an admin can confirm completion.'];
        }

        $donorId = (int) $req['accepted_donor_id'];
        $today = (new DateTimeImmutable('today'))->format('Y-m-d');
        $nextEligible = (new DateTimeImmutable('today'))->modify('+' . COOLDOWN_DAYS . ' days')->format('Y-m-d');

        $pdo->prepare("UPDATE blood_requests SET status = 'completed', completed_at = NOW() WHERE id = ?")
            ->execute([$requestId]);

        $pdo->prepare(
            'INSERT INTO donations (request_id, donor_id, units_donated, donated_at, confirmed_by)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$requestId, $donorId, (int) $req['units_needed'], $today, $actorId]);

        $pdo->prepare(
            "UPDATE donor_profiles
             SET last_donation_date = ?, next_eligible_date = ?, availability_status = 'unavailable'
             WHERE user_id = ?"
        )->execute([$today, $nextEligible, $donorId]);

        log_audit($pdo, $actorId, 'blood_request', $requestId, 'completed', [
            'donor_id' => $donorId,
            'cooldown_until' => $nextEligible,
        ]);

        $pdo->commit();
        return ['ok' => true, 'cooldown_until' => $nextEligible];
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'Could not complete request.'];
    }
}

function cancel_blood_request(PDO $pdo, int $requestId, array $actor, string $reason): array
{
    $pdo->beginTransaction();
    try {
        $reqStmt = $pdo->prepare('SELECT * FROM blood_requests WHERE id = ? FOR UPDATE');
        $reqStmt->execute([$requestId]);
        $req = $reqStmt->fetch();

        if (!$req || !in_array($req['status'], ['pending', 'notified', 'accepted'], true)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Only active requests can be cancelled.'];
        }

        $actorId = (int) $actor['id'];
        if ($actor['role'] !== 'admin' && $actorId !== (int) $req['requester_id']) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'You cannot cancel someone else\'s request.'];
        }

        $pdo->prepare(
            "UPDATE blood_requests
             SET status = 'cancelled', cancelled_at = NOW(), cancel_reason = ?
             WHERE id = ?"
        )->execute([trim($reason) !== '' ? trim($reason) : 'Cancelled by user', $requestId]);

        $pdo->prepare(
            "UPDATE request_notifications SET status = 'expired', responded_at = NOW()
             WHERE request_id = ? AND status = 'pending'"
        )->execute([$requestId]);

        log_audit($pdo, $actorId, 'blood_request', $requestId, 'cancelled', ['reason' => trim($reason)]);
        $pdo->commit();
        return ['ok' => true];
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'Failed to cancel request.'];
    }
}

function expand_and_rematch_request(PDO $pdo, int $requestId, array $actor): array
{
    expire_stale_requests($pdo);
    $stmt = $pdo->prepare('SELECT * FROM blood_requests WHERE id = ? LIMIT 1');
    $stmt->execute([$requestId]);
    $req = $stmt->fetch();

    if (!$req || !in_array($req['status'], ['pending', 'notified'], true)) {
        return ['ok' => false, 'error' => 'Only open pending or notified requests can be re-matched.'];
    }
    if ($actor['role'] !== 'admin' && (int) $actor['id'] !== (int) $req['requester_id']) {
        return ['ok' => false, 'error' => 'Unauthorized action.'];
    }

    if ($req['search_scope'] !== 'state') {
        $pdo->prepare("UPDATE blood_requests SET search_scope = 'state' WHERE id = ?")->execute([$requestId]);
    }

    $result = run_matching_for_request($pdo, $requestId);
    return ['ok' => true, 'matched' => $result['matched'], 'status' => $result['status']];
}

function toggle_donor_availability(PDO $pdo, array $donorUser, string $target): array
{
    if (!in_array($target, ['available', 'unavailable'], true)) {
        return ['ok' => false, 'error' => 'Invalid availability state.'];
    }
    if (($donorUser['verification_status'] ?? 'unverified') !== 'verified') {
        return ['ok' => false, 'error' => 'Your donor profile must be verified by an admin before going available.'];
    }

    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
    if ($target === 'available' && !empty($donorUser['next_eligible_date']) && $donorUser['next_eligible_date'] > $today) {
        return ['ok' => false, 'error' => 'You are in a 90-day post-donation cooldown until ' . $donorUser['next_eligible_date'] . '.'];
    }

    $donorId = (int) $donorUser['id'];
    $pdo->prepare('UPDATE donor_profiles SET availability_status = ? WHERE user_id = ?')
        ->execute([$target, $donorId]);

    log_audit($pdo, $donorId, 'donor_profile', $donorId, 'availability_changed', ['status' => $target]);

    $matched = 0;
    if ($target === 'available') {
        $matched = match_open_requests_for_donor($pdo, $donorId);
    }

    return ['ok' => true, 'matched_open_requests' => $matched];
}

function admin_verify_donor(PDO $pdo, int $donorId, int $adminId, string $decision, string $notes): array
{
    if (!in_array($decision, ['verified', 'rejected', 'unverified'], true)) {
        return ['ok' => false, 'error' => 'Invalid verification decision.'];
    }

    $stmt = $pdo->prepare('SELECT user_id FROM donor_profiles WHERE user_id = ? LIMIT 1');
    $stmt->execute([$donorId]);
    if (!$stmt->fetch()) {
        return ['ok' => false, 'error' => 'Donor profile not found.'];
    }

    $pdo->prepare(
        'UPDATE donor_profiles
         SET verification_status = ?, verification_notes = ?, verified_by = ?, verified_at = NOW()
         WHERE user_id = ?'
    )->execute([$decision, trim($notes) !== '' ? trim($notes) : null, $adminId, $donorId]);

    log_audit($pdo, $adminId, 'donor_profile', $donorId, 'verification_' . $decision, ['notes' => trim($notes)]);

    $matched = 0;
    if ($decision === 'verified') {
        $matched = match_open_requests_for_donor($pdo, $donorId);
    }

    return ['ok' => true, 'matched_open_requests' => $matched];
}

function admin_set_account_deleted(PDO $pdo, int $targetUserId, int $adminId, bool $delete): array
{
    if ($targetUserId === $adminId) {
        return ['ok' => false, 'error' => 'You cannot delete your own active admin session.'];
    }

    if ($delete) {
        $pdo->prepare('UPDATE users SET deleted_at = NOW() WHERE id = ?')->execute([$targetUserId]);
        $pdo->prepare("UPDATE request_notifications SET status = 'expired' WHERE donor_id = ? AND status = 'pending'")
            ->execute([$targetUserId]);
        log_audit($pdo, $adminId, 'user', $targetUserId, 'soft_deleted');
    } else {
        $pdo->prepare('UPDATE users SET deleted_at = NULL WHERE id = ?')->execute([$targetUserId]);
        log_audit($pdo, $adminId, 'user', $targetUserId, 'restored');
    }

    return ['ok' => true];
}
