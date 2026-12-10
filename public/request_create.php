<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/blood_logic.php';
require_once __DIR__ . '/../src/layout.php';

$user = require_auth(['requester']);
$pdo = db();

$error = '';
$form = [
    'patient_name' => '',
    'blood_group' => 'A+',
    'units_needed' => '1',
    'urgency' => 'urgent',
    'hospital_name' => '',
    'city' => 'Pune',
    'state' => 'Maharashtra',
    'notes' => '',
    'request_token' => uuid_v4(),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_or_abort();
    foreach ($form as $k => $_) {
        $form[$k] = trim((string) ($_POST[$k] ?? $form[$k]));
    }

    $res = create_blood_request($pdo, (int) $user['id'], $form);
    if ($res['ok']) {
        if (!empty($res['duplicate'])) {
            set_flash('info', 'Request was already submitted.');
        } elseif ($res['matched'] > 0) {
            set_flash('success', 'Request submitted! Matched and notified ' . $res['matched'] . ' compatible verified donor(s).');
        } else {
            set_flash('warning', 'Request saved as pending, but 0 eligible donors were found in ' . $form['city'] . '. Try expanding the search to the entire state from your dashboard.');
        }
        redirect('/dashboard.php');
    }
    $error = $res['error'];
}

render_header('New Blood Request', $user);
?>

<div class="auth-wrap" style="max-width: 680px;">
    <div class="page-header">
        <div>
            <h1>Submit Urgent Blood Request</h1>
            <p class="page-subtitle">Compatible, verified, available donors in the target city are matched immediately.</p>
        </div>
        <a href="/dashboard.php" class="btn btn-secondary" data-transition="shatter">Back to Dashboard</a>
    </div>

    <?php if ($error !== ''): ?>
        <div class="alert alert-error" style="margin-bottom: 1rem;"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" class="panel">
        <?= csrf_field() ?>
        <input type="hidden" name="request_token" value="<?= e($form['request_token']) ?>">

        <div class="form-grid">
            <div class="field">
                <label for="patient_name">Patient Name</label>
                <input id="patient_name" name="patient_name" type="text" required minlength="2" value="<?= e($form['patient_name']) ?>">
            </div>

            <div class="field">
                <label for="blood_group">Required Blood Group</label>
                <select id="blood_group" name="blood_group" required>
                    <?php foreach (BLOOD_GROUPS as $bg): ?>
                        <option value="<?= e($bg) ?>" <?= $form['blood_group'] === $bg ? 'selected' : '' ?>><?= e($bg) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field">
                <label for="units_needed">Units Needed (1–6)</label>
                <input id="units_needed" name="units_needed" type="number" min="1" max="6" required value="<?= e($form['units_needed']) ?>">
            </div>

            <div class="field">
                <label for="urgency">Urgency Window</label>
                <select id="urgency" name="urgency" required>
                    <option value="critical" <?= $form['urgency'] === 'critical' ? 'selected' : '' ?>>Critical (expires in 6 hours)</option>
                    <option value="urgent" <?= $form['urgency'] === 'urgent' ? 'selected' : '' ?>>Urgent (expires in 24 hours)</option>
                    <option value="normal" <?= $form['urgency'] === 'normal' ? 'selected' : '' ?>>Normal (expires in 72 hours)</option>
                </select>
            </div>

            <div class="field full">
                <label for="hospital_name">Hospital / Blood Bank Name</label>
                <input id="hospital_name" name="hospital_name" type="text" required value="<?= e($form['hospital_name']) ?>" placeholder="e.g. Ruby Hall Clinic">
            </div>

            <div class="field">
                <label for="city">City</label>
                <input id="city" name="city" type="text" required value="<?= e($form['city']) ?>">
            </div>

            <div class="field">
                <label for="state">State</label>
                <input id="state" name="state" type="text" required value="<?= e($form['state']) ?>">
            </div>

            <div class="field full">
                <label for="notes">Ward / Coordination Notes (optional)</label>
                <textarea id="notes" name="notes" rows="3" placeholder="Reporting desk, timing, or cross-match notes"><?= e($form['notes']) ?></textarea>
            </div>

            <div class="field full">
                <button type="submit" class="btn btn-primary" data-loading-text="Matching donors...">Submit &amp; Match Donors</button>
            </div>
        </div>
    </form>
</div>

<?php render_footer(); ?>
