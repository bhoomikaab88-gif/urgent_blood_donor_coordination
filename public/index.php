<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/blood_logic.php';
require_once __DIR__ . '/../src/layout.php';

$user = current_user();
$pdo = db();
expire_stale_requests($pdo);

$stats = [
    'verified_available' => (int) $pdo->query(
        "SELECT COUNT(*) FROM users u
         INNER JOIN donor_profiles dp ON dp.user_id = u.id
         WHERE u.deleted_at IS NULL AND u.account_status = 'active'
           AND dp.verification_status = 'verified' AND dp.availability_status = 'available'
           AND (dp.next_eligible_date IS NULL OR dp.next_eligible_date <= CURDATE())"
    )->fetchColumn(),
    'open_requests' => (int) $pdo->query(
        "SELECT COUNT(*) FROM blood_requests WHERE status IN ('pending', 'notified')"
    )->fetchColumn(),
    'accepted_active' => (int) $pdo->query(
        "SELECT COUNT(*) FROM blood_requests WHERE status = 'accepted'"
    )->fetchColumn(),
    'completed_total' => (int) $pdo->query(
        "SELECT COUNT(*) FROM blood_requests WHERE status = 'completed'"
    )->fetchColumn(),
];

$groupRows = $pdo->query(
    "SELECT dp.blood_group, COUNT(*) AS ready_count
     FROM users u
     INNER JOIN donor_profiles dp ON dp.user_id = u.id
     WHERE u.deleted_at IS NULL AND u.account_status = 'active'
       AND dp.verification_status = 'verified' AND dp.availability_status = 'available'
       AND (dp.next_eligible_date IS NULL OR dp.next_eligible_date <= CURDATE())
     GROUP BY dp.blood_group"
)->fetchAll();

$groupCounts = array_fill_keys(BLOOD_GROUPS, 0);
foreach ($groupRows as $row) {
    $groupCounts[$row['blood_group']] = (int) $row['ready_count'];
}

$openRequests = $pdo->query(
    "SELECT id, blood_group, units_needed, urgency, hospital_name, city, state, status, expires_at, created_at
     FROM blood_requests
     WHERE status IN ('pending', 'notified', 'accepted')
     ORDER BY FIELD(urgency, 'critical', 'urgent', 'normal'), created_at DESC
     LIMIT 8"
)->fetchAll();

render_header('Overview', $user);
?>

<section class="hero-backdrop" aria-label="Registry overview">
    <picture class="blood-bg-media" aria-hidden="true">
        <source srcset="/assets/img/blood-bg.webp" type="image/webp">
        <img src="/assets/img/blood-bg.jpg" alt="" width="1376" height="768" decoding="async" fetchpriority="high">
    </picture>
    <div class="blood-bg-scrim" aria-hidden="true"></div>
    <div class="page-header">
        <div>
            <h1>Urgent Blood Donor Coordination</h1>
            <p class="page-subtitle">
                Connects verified, available, compatible donors with urgent hospital requests through atomic state transitions and privacy-gated contact handoff.
            </p>
        </div>
        <div class="inline-form">
            <?php if ($user): ?>
                <a href="/dashboard.php" class="btn btn-primary" data-transition="shatter">Open My Dashboard</a>
                <?php if ($user['role'] === 'requester'): ?>
                    <a href="/request_create.php" class="btn btn-secondary" data-transition="shatter">Request Blood</a>
                <?php endif; ?>
            <?php else: ?>
                <a href="/register.php?role=donor" class="btn btn-primary" data-transition="shatter">Become a Donor</a>
                <a href="/register.php?role=requester" class="btn btn-secondary" data-transition="shatter">Request Blood</a>
                <a href="/login.php" class="btn btn-secondary" data-transition="shatter">Sign in</a>
            <?php endif; ?>
        </div>
    </div>
</section>

<div class="flow-strip" aria-label="Request lifecycle">
    <span>Requester Submits</span>
    <span class="flow-arrow">&rarr;</span>
    <span>System Matches Compatible Verified Donors</span>
    <span class="flow-arrow">&rarr;</span>
    <span>Notified</span>
    <span class="flow-arrow">&rarr;</span>
    <span>First Donor Accepts (Atomic Lock)</span>
    <span class="flow-arrow">&rarr;</span>
    <span>Fulfilled &amp; 90-Day Cooldown</span>
</div>

<div class="stat-row">
    <div class="stat-cell">
        <div class="stat-label">Verified Available Donors</div>
        <div class="stat-value"><?= $stats['verified_available'] ?></div>
    </div>
    <div class="stat-cell">
        <div class="stat-label">Open Matching Requests</div>
        <div class="stat-value"><?= $stats['open_requests'] ?></div>
    </div>
    <div class="stat-cell">
        <div class="stat-label">In-Progress Accepted</div>
        <div class="stat-value"><?= $stats['accepted_active'] ?></div>
    </div>
    <div class="stat-cell">
        <div class="stat-label">Donations Completed</div>
        <div class="stat-value"><?= $stats['completed_total'] ?></div>
    </div>
</div>

<div class="grid-2">
    <section class="panel">
        <h3>Ready Donors by Blood Group</h3>
        <p class="meta-text">Only verified, active donors past any 90-day cooldown are counted.</p>
        <div class="table-wrap" style="margin-top: 0.75rem;">
            <table>
                <thead>
                    <tr>
                        <th>Blood Group</th>
                        <th>Compatible With Recipient</th>
                        <th>Ready Donors</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (BLOOD_GROUPS as $bg): ?>
                        <tr>
                            <td><span class="blood-pill"><?= e($bg) ?></span></td>
                            <td class="meta-text">Accepts from: <?= e(implode(', ', compatible_donor_groups($bg))) ?></td>
                            <td><strong><?= $groupCounts[$bg] ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <h3>Active Requests Board</h3>
        <p class="meta-text">Personal phone numbers remain hidden until a verified donor accepts.</p>
        <?php if (!$openRequests): ?>
            <div class="empty-state" style="margin-top: 0.75rem;">
                <strong>No active requests right now</strong>
                <span>Sign in as a requester to submit an urgent blood request and trigger donor matching.</span>
            </div>
        <?php else: ?>
            <div class="table-wrap" style="margin-top: 0.75rem;">
                <table>
                    <thead>
                        <tr>
                            <th>Group</th>
                            <th>Location</th>
                            <th>Urgency</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($openRequests as $r): ?>
                            <tr>
                                <td>
                                    <span class="blood-pill"><?= e($r['blood_group']) ?></span>
                                    <div class="meta-text"><?= (int) $r['units_needed'] ?> unit(s)</div>
                                </td>
                                <td>
                                    <strong><?= e($r['hospital_name']) ?></strong>
                                    <div class="meta-text"><?= e($r['city']) ?>, <?= e($r['state']) ?></div>
                                </td>
                                <td><span class="badge <?= status_badge_class($r['urgency']) ?>"><?= e($r['urgency']) ?></span></td>
                                <td>
                                    <span class="badge <?= status_badge_class($r['status']) ?>"><?= e($r['status']) ?></span>
                                    <div class="meta-text">Exp <?= e(format_dt($r['expires_at'])) ?></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<section class="blood-lazy-band" aria-label="Emergency coordination">
    <picture class="blood-bg-media" aria-hidden="true">
        <source srcset="/assets/img/blood-bg.webp" type="image/webp">
        <img src="/assets/img/blood-bg.jpg" alt="" width="1376" height="768" loading="lazy" decoding="async">
    </picture>
    <div class="blood-bg-scrim" aria-hidden="true"></div>
    <div class="blood-lazy-band-inner">
        <div>
            <h3>Ready to respond when every minute counts</h3>
            <p>Verified donors receive instant compatibility alerts; phone numbers stay protected until acceptance.</p>
        </div>
        <div class="inline-form">
            <a href="<?= $user ? '/dashboard.php' : '/register.php?role=donor' ?>" class="btn btn-primary" data-transition="shatter">
                <?= $user ? 'Go to Dashboard' : 'Become a Donor' ?>
            </a>
        </div>
    </div>
</section>

<?php render_footer(); ?>
