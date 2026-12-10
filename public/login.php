<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/layout.php';

if ($existing = current_user()) {
    redirect('/dashboard.php');
}

$error = '';
$emailValue = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_or_abort();
    $emailValue = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    $result = login_user($emailValue, $password);
    if ($result['ok']) {
        set_flash('success', 'Signed in as ' . $result['user']['full_name'] . '.');
        redirect('/dashboard.php');
    }
    $error = $result['error'];
}

render_header('Sign In', null);
?>

<div class="auth-wrap">
    <div class="page-header">
        <div>
            <h1>Sign in to your account</h1>
            <p class="page-subtitle">Your role and verification state determine which actions are enabled.</p>
        </div>
    </div>

    <?php if ($error !== ''): ?>
        <div class="alert alert-error" style="margin-bottom: 1rem;"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" class="panel" novalidate>
        <?= csrf_field() ?>
        <div class="form-grid">
            <div class="field full">
                <label for="login-email">Email address</label>
                <input id="login-email" name="email" type="email" required value="<?= e($emailValue) ?>" placeholder="you@example.com">
            </div>
            <div class="field full">
                <label for="login-password">Password</label>
                <input id="login-password" name="password" type="password" required placeholder="••••••••">
            </div>
            <div class="field full">
                <button type="submit" class="btn btn-primary" data-loading-text="Signing in...">Sign in</button>
            </div>
        </div>
    </form>

    <section class="panel" style="margin-top: 1.25rem;">
        <h3>Demo Accounts (Password: <code>Demo@1234</code>)</h3>
        <p class="meta-text">Click any role below to fill the login form and test every state transition.</p>
        <div class="demo-list">
            <button type="button" class="btn btn-secondary demo-btn" data-demo-email="requester@bloodregistry.local">
                <span><strong>Requester</strong> — Aarav Kulkarni (submit &amp; manage requests)</span>
                <span class="badge badge-neutral">requester</span>
            </button>
            <button type="button" class="btn btn-secondary demo-btn" data-demo-email="donor.two@bloodregistry.local">
                <span><strong>Verified Donor (A+)</strong> — Rohan Sharma (matched to sample request)</span>
                <span class="badge badge-success">available</span>
            </button>
            <button type="button" class="btn btn-secondary demo-btn" data-demo-email="donor.one@bloodregistry.local">
                <span><strong>Verified Donor (O-)</strong> — Priya Deshmukh (universal donor)</span>
                <span class="badge badge-success">available</span>
            </button>
            <button type="button" class="btn btn-secondary demo-btn" data-demo-email="donor.new@bloodregistry.local">
                <span><strong>Unverified Donor (O+)</strong> — Kabir Verma (awaiting admin approval)</span>
                <span class="badge badge-neutral">unverified</span>
            </button>
            <button type="button" class="btn btn-secondary demo-btn" data-demo-email="admin@bloodregistry.local">
                <span><strong>Administrator</strong> — Dr. Meera Nair (verify donors &amp; audit)</span>
                <span class="badge badge-warning">admin</span>
            </button>
        </div>
    </section>

    <p class="meta-text" style="margin-top: 1rem; text-align: center;">
        Need a new account? <a href="/register.php" data-transition="shatter">Register as a Donor or Requester</a>
    </p>
</div>

<?php render_footer(); ?>
