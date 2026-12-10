<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/blood_logic.php';
require_once __DIR__ . '/../src/layout.php';

$user = require_auth();
$pdo = db();
expire_stale_requests($pdo);

// Re-fetch user after expiration in case anything changed
$user = require_auth();
$role = $user['role'];

// Build lightweight state signature for live polling
$sigStmt = $pdo->query(
    'SELECT COALESCE(MAX(updated_at), "0") AS req_ts,
            (SELECT COUNT(*) FROM request_notifications) AS notif_cnt,
            (SELECT COALESCE(MAX(updated_at), "0") FROM donor_profiles) AS dp_ts
     FROM blood_requests'
);
$sigRow = $sigStmt->fetch();
$stateSignature = md5(($sigRow['req_ts'] ?? '') . '|' . ($sigRow['notif_cnt'] ?? '') . '|' . ($sigRow['dp_ts'] ?? ''));

render_header('Dashboard', $user);
?>

<div id="dashboard-state-marker" data-signature="<?= e($stateSignature) ?>" class="hidden"></div>
<div id="live-update-banner" class="alert alert-info hidden" style="margin-bottom: 1rem; display: flex; justify-content: space-between; align-items: center; gap: 1rem;">
    <span>New activity detected in the registry.</span>
    <a href="/dashboard.php" class="btn btn-primary btn-sm" data-transition="shatter">Refresh View</a>
</div>

<?php if ($role === 'requester'): ?>
    <?php
    $reqStmt = $pdo->prepare(
        "SELECT br.*,
                d.full_name AS donor_name, d.phone AS donor_phone, d.email AS donor_email, dp.blood_group AS donor_blood_group,
                (SELECT COUNT(*) FROM request_notifications rn WHERE rn.request_id = br.id) AS total_notified,
                (SELECT COUNT(*) FROM request_notifications rn WHERE rn.request_id = br.id AND rn.status = 'pending') AS pending_responses,
                (SELECT COUNT(*) FROM request_notifications rn WHERE rn.request_id = br.id AND rn.status = 'declined') AS declined_responses
         FROM blood_requests br
         LEFT JOIN users d ON d.id = br.accepted_donor_id
         LEFT JOIN donor_profiles dp ON dp.user_id = d.id
         WHERE br.requester_id = ?
         ORDER BY br.created_at DESC"
    );
    $reqStmt->execute([(int) $user['id']]);
    $requests = $reqStmt->fetchAll();
    ?>

    <div class="page-header">
        <div>
            <h1>Requester Dashboard</h1>
            <p class="page-subtitle">Submit urgent blood requests, monitor donor matching, and confirm completed donations.</p>
        </div>
        <a href="/request_create.php" class="btn btn-primary" data-transition="shatter">+ Submit Blood Request</a>
    </div>

    <?php if (!$requests): ?>
        <div class="empty-state">
            <strong>No blood requests submitted yet</strong>
            <p>Create your first urgent request to automatically match and notify compatible verified donors.</p>
            <a href="/request_create.php" class="btn btn-primary" style="margin-top: 0.75rem;" data-transition="shatter">Submit Blood Request</a>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Patient &amp; Blood Need</th>
                        <th>Hospital &amp; Scope</th>
                        <th>Status &amp; Matching</th>
                        <th>Accepted Donor / Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($requests as $r): ?>
                        <tr>
                            <td>
                                <strong><?= e($r['patient_name']) ?></strong>
                                <div style="margin-top: 0.25rem; display: flex; gap: 0.4rem; align-items: center;">
                                    <span class="blood-pill"><?= e($r['blood_group']) ?></span>
                                    <span><?= (int) $r['units_needed'] ?> unit(s)</span>
                                    <span class="badge <?= status_badge_class($r['urgency']) ?>"><?= e($r['urgency']) ?></span>
                                </div>
                                <div class="meta-text" style="margin-top: 0.25rem;">Created <?= e(format_dt($r['created_at'])) ?></div>
                            </td>
                            <td>
                                <strong><?= e($r['hospital_name']) ?></strong>
                                <div class="meta-text"><?= e($r['city']) ?>, <?= e($r['state']) ?></div>
                                <div class="meta-text">Scope: <?= e(ucfirst($r['search_scope'])) ?> · Exp <?= e(format_dt($r['expires_at'])) ?></div>
                            </td>
                            <td>
                                <span class="badge <?= status_badge_class($r['status']) ?>"><?= e($r['status']) ?></span>
                                <div class="meta-text" style="margin-top: 0.35rem;">
                                    Notified: <?= (int) $r['total_notified'] ?> · Pending: <?= (int) $r['pending_responses'] ?> · Declined: <?= (int) $r['declined_responses'] ?>
                                </div>
                                <?php if ($r['status'] === 'pending'): ?>
                                    <div class="meta-text" style="color: var(--warning-text); margin-top: 0.2rem;">
                                        0 eligible donors notified yet in <?= e($r['search_scope']) ?>.
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($r['status'] === 'accepted' && !empty($r['donor_name'])): ?>
                                    <div class="contact-box">
                                        <strong><?= e($r['donor_name']) ?> (<?= e($r['donor_blood_group'] ?? '') ?>)</strong><br>
                                        Phone: <?= e($r['donor_phone']) ?><br>
                                        Email: <?= e($r['donor_email']) ?>
                                    </div>
                                <?php endif; ?>

                                <div class="actions-cell" style="margin-top: 0.5rem;">
                                    <?php if (in_array($r['status'], ['pending', 'notified'], true)): ?>
                                        <form action="/request_action.php" method="post" class="inline-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
                                            <input type="hidden" name="action" value="expand_rematch">
                                            <button type="submit" class="btn btn-secondary btn-sm">
                                                <?= $r['search_scope'] === 'city' ? 'Expand to State & Re-match' : 'Re-run Matching' ?>
                                            </button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if ($r['status'] === 'accepted'): ?>
                                        <form action="/request_action.php" method="post" class="inline-form" data-confirm="Confirm that the blood donation was completed? This places the donor into a 90-day cooldown.">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
                                            <input type="hidden" name="action" value="complete">
                                            <button type="submit" class="btn btn-success btn-sm">Mark Completed</button>
                                        </form>
                                        <form action="/request_action.php" method="post" class="inline-form" data-confirm="Release this donor and re-open matching for other donors?">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
                                            <input type="hidden" name="action" value="release">
                                            <input type="hidden" name="reason" value="Released by requester">
                                            <button type="submit" class="btn btn-secondary btn-sm">Release Match</button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if (in_array($r['status'], ['pending', 'notified', 'accepted'], true)): ?>
                                        <form action="/request_action.php" method="post" class="inline-form" data-confirm="Cancel this blood request?">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
                                            <input type="hidden" name="action" value="cancel">
                                            <input type="hidden" name="reason" value="Cancelled by requester">
                                            <button type="submit" class="btn btn-danger btn-sm">Cancel</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

<?php elseif ($role === 'donor'): ?>
    <?php
    $donorState = donor_effective_state($user);

    $notifStmt = $pdo->prepare(
        "SELECT rn.id AS notif_id, rn.status AS notif_status, rn.notified_at, rn.responded_at,
                br.*, u.full_name AS requester_name, u.phone AS requester_phone, u.email AS requester_email
         FROM request_notifications rn
         INNER JOIN blood_requests br ON br.id = rn.request_id
         INNER JOIN users u ON u.id = br.requester_id
         WHERE rn.donor_id = ?
         ORDER BY FIELD(rn.status, 'accepted', 'pending', 'declined', 'superseded', 'expired'), rn.notified_at DESC"
    );
    $notifStmt->execute([(int) $user['id']]);
    $notifications = $notifStmt->fetchAll();

    $donStmt = $pdo->prepare(
        "SELECT d.*, br.patient_name, br.hospital_name, br.city
         FROM donations d
         INNER JOIN blood_requests br ON br.id = d.request_id
         WHERE d.donor_id = ?
         ORDER BY d.donated_at DESC"
    );
    $donStmt->execute([(int) $user['id']]);
    $donations = $donStmt->fetchAll();
    ?>

    <div class="page-header">
        <div>
            <h1>Donor Dashboard</h1>
            <p class="page-subtitle">
                Blood Group <span class="blood-pill"><?= e($user['blood_group']) ?></span> ·
                <?= e($user['city']) ?>, <?= e($user['state']) ?> ·
                Current State: <span class="badge <?= status_badge_class($donorState) ?>"><?= e($donorState) ?></span>
            </p>
        </div>

        <?php if ($user['verification_status'] === 'verified' && $donorState !== 'cooldown'): ?>
            <form action="/donor_action.php" method="post" class="inline-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="toggle_availability">
                <?php if ($donorState === 'available'): ?>
                    <input type="hidden" name="availability_status" value="unavailable">
                    <button type="submit" class="btn btn-secondary">Switch to Unavailable</button>
                <?php else: ?>
                    <input type="hidden" name="availability_status" value="available">
                    <button type="submit" class="btn btn-success">Mark Myself Available</button>
                <?php endif; ?>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($donorState === 'unverified'): ?>
        <div class="alert alert-warning" style="margin-bottom: 1.25rem;">
            Your donor profile is <strong>unverified</strong>. You will not receive or be able to accept urgent blood requests until an administrator verifies your profile.
        </div>
    <?php elseif ($donorState === 'rejected'): ?>
        <div class="alert alert-error" style="margin-bottom: 1.25rem;">
            Your donor verification was rejected<?= !empty($user['verification_notes']) ? ': ' . e($user['verification_notes']) : '.' ?>
        </div>
    <?php elseif ($donorState === 'cooldown'): ?>
        <div class="alert alert-info" style="margin-bottom: 1.25rem;">
            Thank you for donating! You are in a 90-day recovery cooldown until <strong><?= e($user['next_eligible_date']) ?></strong>.
        </div>
    <?php endif; ?>

    <h2>Matched Request Alerts</h2>
    <?php if (!$notifications): ?>
        <div class="empty-state">
            <strong>No matched alerts yet</strong>
            <span>When a hospital request in your area matches your blood group while you are verified and available, it will appear here.</span>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Request</th>
                        <th>Hospital &amp; Urgency</th>
                        <th>Your Notification / Request State</th>
                        <th>Action &amp; Contact Handoff</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($notifications as $n): ?>
                        <tr>
                            <td>
                                <strong><?= e($n['patient_name']) ?></strong>
                                <div style="margin-top: 0.25rem;">
                                    <span class="blood-pill"><?= e($n['blood_group']) ?></span>
                                    <span><?= (int) $n['units_needed'] ?> unit(s)</span>
                                </div>
                                <?php if (!empty($n['notes'])): ?>
                                    <div class="meta-text" style="margin-top: 0.25rem;"><?= e($n['notes']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <strong><?= e($n['hospital_name']) ?></strong>
                                <div class="meta-text"><?= e($n['city']) ?>, <?= e($n['state']) ?></div>
                                <div style="margin-top: 0.25rem;">
                                    <span class="badge <?= status_badge_class($n['urgency']) ?>"><?= e($n['urgency']) ?></span>
                                    <span class="meta-text">Exp <?= e(format_dt($n['expires_at'])) ?></span>
                                </div>
                            </td>
                            <td>
                                <div>Alert: <span class="badge <?= status_badge_class($n['notif_status']) ?>"><?= e($n['notif_status']) ?></span></div>
                                <div style="margin-top: 0.3rem;">Request: <span class="badge <?= status_badge_class($n['status']) ?>"><?= e($n['status']) ?></span></div>
                            </td>
                            <td>
                                <?php if ($n['notif_status'] === 'pending' && $n['status'] === 'notified' && $donorState !== 'cooldown' && $user['verification_status'] === 'verified'): ?>
                                    <div class="actions-cell">
                                        <form action="/donor_action.php" method="post" class="inline-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="accept">
                                            <input type="hidden" name="request_id" value="<?= (int) $n['id'] ?>">
                                            <button type="submit" class="btn btn-success btn-sm" data-loading-text="Locking...">Accept Request</button>
                                        </form>
                                        <form action="/donor_action.php" method="post" class="inline-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="decline">
                                            <input type="hidden" name="request_id" value="<?= (int) $n['id'] ?>">
                                            <button type="submit" class="btn btn-ghost btn-sm">Decline</button>
                                        </form>
                                    </div>
                                <?php elseif ($n['status'] === 'accepted' && (int) $n['accepted_donor_id'] === (int) $user['id']): ?>
                                    <div class="contact-box">
                                        <strong>Requester Contact Unlocked</strong><br>
                                        <?= e($n['requester_name']) ?><br>
                                        Phone: <?= e($n['requester_phone']) ?><br>
                                        Email: <?= e($n['requester_email']) ?>
                                    </div>
                                    <form action="/donor_action.php" method="post" class="inline-form" style="margin-top: 0.5rem;" data-confirm="Can't make it? Releasing will reopen this request to other donors.">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="release">
                                        <input type="hidden" name="request_id" value="<?= (int) $n['id'] ?>">
                                        <input type="hidden" name="reason" value="Donor unable to attend">
                                        <button type="submit" class="btn btn-danger btn-sm">Release Acceptance</button>
                                    </form>
                                <?php else: ?>
                                    <span class="meta-text">No action available</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <h2>Your Completed Donations</h2>
    <?php if (!$donations): ?>
        <div class="panel-muted meta-text">No completed donations recorded yet.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Patient</th>
                        <th>Hospital</th>
                        <th>Units</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($donations as $d): ?>
                        <tr>
                            <td><?= e($d['donated_at']) ?></td>
                            <td><?= e($d['patient_name']) ?></td>
                            <td><?= e($d['hospital_name']) ?>, <?= e($d['city']) ?></td>
                            <td><?= (int) $d['units_donated'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

<?php elseif ($role === 'admin'): ?>
    <?php
    $donors = $pdo->query(
        "SELECT u.id, u.full_name, u.email, u.phone, u.account_status, u.deleted_at,
                dp.blood_group, dp.city, dp.state, dp.verification_status, dp.availability_status, dp.next_eligible_date
         FROM users u
         INNER JOIN donor_profiles dp ON dp.user_id = u.id
         WHERE u.role = 'donor'
         ORDER BY FIELD(dp.verification_status, 'unverified', 'verified', 'rejected'), u.created_at DESC"
    )->fetchAll();

    $allRequests = $pdo->query(
        "SELECT br.*, req.full_name AS requester_name, don.full_name AS accepted_donor_name
         FROM blood_requests br
         INNER JOIN users req ON req.id = br.requester_id
         LEFT JOIN users don ON don.id = br.accepted_donor_id
         ORDER BY br.created_at DESC
         LIMIT 25"
    )->fetchAll();

    $logs = $pdo->query(
        "SELECT al.*, u.full_name AS actor_name
         FROM audit_logs al
         LEFT JOIN users u ON u.id = al.actor_id
         ORDER BY al.id DESC
         LIMIT 20"
    )->fetchAll();
    ?>

    <div class="page-header">
        <div>
            <h1>Administrator Console</h1>
            <p class="page-subtitle">Verify unverified donors, oversee active blood requests, and review immutable audit logs.</p>
        </div>
    </div>

    <h2>Donor Verification &amp; Lifecycle</h2>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Donor</th>
                    <th>Group &amp; Location</th>
                    <th>State</th>
                    <th>Admin Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($donors as $d): ?>
                    <?php $eff = donor_effective_state($d); ?>
                    <tr>
                        <td>
                            <strong><?= e($d['full_name']) ?></strong>
                            <div class="meta-text"><?= e($d['email']) ?> · <?= e($d['phone']) ?></div>
                        </td>
                        <td>
                            <span class="blood-pill"><?= e($d['blood_group']) ?></span>
                            <span class="meta-text"><?= e($d['city']) ?>, <?= e($d['state']) ?></span>
                        </td>
                        <td>
                            <span class="badge <?= status_badge_class($eff) ?>"><?= e($eff) ?></span>
                            <div class="meta-text">Verify: <?= e($d['verification_status']) ?></div>
                        </td>
                        <td>
                            <div class="actions-cell">
                                <?php if ($d['deleted_at'] === null): ?>
                                    <?php if ($d['verification_status'] !== 'verified'): ?>
                                        <form action="/admin_action.php" method="post" class="inline-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="verify_donor">
                                            <input type="hidden" name="donor_id" value="<?= (int) $d['id'] ?>">
                                            <input type="hidden" name="decision" value="verified">
                                            <button type="submit" class="btn btn-success btn-sm">Verify</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($d['verification_status'] !== 'rejected'): ?>
                                        <form action="/admin_action.php" method="post" class="inline-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="verify_donor">
                                            <input type="hidden" name="donor_id" value="<?= (int) $d['id'] ?>">
                                            <input type="hidden" name="decision" value="rejected">
                                            <button type="submit" class="btn btn-secondary btn-sm">Reject</button>
                                        </form>
                                    <?php endif; ?>
                                    <form action="/admin_action.php" method="post" class="inline-form" data-confirm="Soft-delete this donor account?">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="soft_delete">
                                        <input type="hidden" name="user_id" value="<?= (int) $d['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                    </form>
                                <?php else: ?>
                                    <form action="/admin_action.php" method="post" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="restore_user">
                                        <input type="hidden" name="user_id" value="<?= (int) $d['id'] ?>">
                                        <button type="submit" class="btn btn-secondary btn-sm">Restore</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <h2>All Blood Requests</h2>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>ID &amp; Patient</th>
                    <th>Requester</th>
                    <th>Status</th>
                    <th>Accepted Donor</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($allRequests as $r): ?>
                    <tr>
                        <td>
                            <strong>#<?= (int) $r['id'] ?> — <?= e($r['patient_name']) ?></strong>
                            <div><span class="blood-pill"><?= e($r['blood_group']) ?></span> <?= e($r['hospital_name']) ?>, <?= e($r['city']) ?></div>
                        </td>
                        <td><?= e($r['requester_name']) ?></td>
                        <td>
                            <span class="badge <?= status_badge_class($r['status']) ?>"><?= e($r['status']) ?></span>
                            <div class="meta-text"><?= e(format_dt($r['created_at'])) ?></div>
                        </td>
                        <td><?= $r['accepted_donor_name'] ? e($r['accepted_donor_name']) : '<span class="meta-text">—</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <h2>Recent Audit Log</h2>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Time</th>
                    <th>Actor</th>
                    <th>Entity</th>
                    <th>Action</th>
                    <th>Details</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($logs as $l): ?>
                    <tr>
                        <td class="meta-text"><?= e(format_dt($l['created_at'])) ?></td>
                        <td><?= e($l['actor_name'] ?? 'System') ?></td>
                        <td><?= e($l['entity_type']) ?> #<?= (int) $l['entity_id'] ?></td>
                        <td><strong><?= e($l['action']) ?></strong></td>
                        <td class="meta-text"><?= e($l['details'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php render_footer(); ?>
