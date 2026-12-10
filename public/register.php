<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/layout.php';

if (current_user()) {
    redirect('/dashboard.php');
}

$requestedRole = (string) ($_GET['role'] ?? 'donor');
if (!in_array($requestedRole, ['donor', 'requester'], true)) {
    $requestedRole = 'donor';
}

$error = '';
$form = [
    'full_name' => '',
    'email' => '',
    'phone' => '',
    'role' => $requestedRole,
    'blood_group' => 'O+',
    'city' => 'Pune',
    'state' => 'Maharashtra',
    'pincode' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_or_abort();
    foreach ($form as $k => $_) {
        $form[$k] = trim((string) ($_POST[$k] ?? $form[$k]));
    }

    $res = register_user($_POST);
    if ($res['ok']) {
        $msg = $form['role'] === 'donor'
            ? 'Account created! Your donor profile starts as unverified until an admin approves it.'
            : 'Account created! You can now submit an urgent blood request.';
        set_flash('success', $msg);
        redirect('/dashboard.php');
    }
    $error = $res['error'];
}

render_header('Register', null);
?>

<div class="auth-wrap">
    <div class="page-header">
        <div>
            <h1>Create an account</h1>
            <p class="page-subtitle">Register as a blood donor or as a requester submitting urgent hospital needs.</p>
        </div>
    </div>

    <?php if ($error !== ''): ?>
        <div class="alert alert-error" style="margin-bottom: 1rem;"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" class="panel">
        <?= csrf_field() ?>
        <div class="form-grid">
            <div class="field full">
                <label for="register-role">Account Role</label>
                <select id="register-role" name="role" required>
                    <option value="donor" <?= $form['role'] === 'donor' ? 'selected' : '' ?>>Blood Donor (receive urgent match alerts)</option>
                    <option value="requester" <?= $form['role'] === 'requester' ? 'selected' : '' ?>>Requester (submit &amp; manage blood requests)</option>
                </select>
            </div>

            <div class="field full">
                <label for="full_name">Full Name</label>
                <input id="full_name" name="full_name" type="text" required minlength="2" value="<?= e($form['full_name']) ?>">
            </div>

            <div class="field">
                <label for="email">Email</label>
                <input id="email" name="email" type="email" required value="<?= e($form['email']) ?>">
            </div>

            <div class="field">
                <label for="phone">Phone Number</label>
                <input id="phone" name="phone" type="tel" required minlength="7" value="<?= e($form['phone']) ?>" placeholder="+91-98000-00000">
            </div>

            <div class="field full">
                <label for="password">Password (min 8 characters)</label>
                <input id="password" name="password" type="password" required minlength="8">
            </div>

            <div id="donor-fields" class="field full">
                <div class="panel-muted">
                    <h3>Donor Matching Profile</h3>
                    <div class="form-grid" style="margin-top: 0.75rem;">
                        <div class="field">
                            <label for="blood_group">Blood Group</label>
                            <select id="blood_group" name="blood_group" data-required-for-donor="1">
                                <?php foreach (BLOOD_GROUPS as $bg): ?>
                                    <option value="<?= e($bg) ?>" <?= $form['blood_group'] === $bg ? 'selected' : '' ?>><?= e($bg) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="pincode">Pincode / ZIP (optional)</label>
                            <input id="pincode" name="pincode" type="text" value="<?= e($form['pincode']) ?>">
                        </div>
                        <div class="field">
                            <label for="city">City</label>
                            <input id="city" name="city" type="text" data-required-for-donor="1" value="<?= e($form['city']) ?>">
                        </div>
                        <div class="field">
                            <label for="state">State</label>
                            <input id="state" name="state" type="text" data-required-for-donor="1" value="<?= e($form['state']) ?>">
                        </div>
                    </div>
                </div>
            </div>

            <div class="field full">
                <button type="submit" class="btn btn-primary" data-loading-text="Creating account...">Create Account</button>
            </div>
        </div>
    </form>
</div>

<?php render_footer(); ?>
