<?php

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

function render_header(string $title, ?array $user = null): void
{
    $flashes = consume_flashes();
    $currentPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> — Blood Donor Registry</title>
    <link rel="stylesheet" href="/assets/app.css">
    <link rel="stylesheet" href="/assets/shatter.css">
</head>
<body>
<div class="page-blood-bg" aria-hidden="true">
    <picture class="blood-bg-media">
        <source srcset="/assets/img/blood-bg.webp" type="image/webp">
        <img src="/assets/img/blood-bg.jpg" alt="" width="1376" height="768" decoding="async" fetchpriority="high">
    </picture>
    <div class="blood-bg-scrim"></div>
</div>
<div id="app-shell">
<header class="topbar">
    <div class="container topbar-inner">
        <a href="/" class="brand" data-transition="shatter">
            <svg class="brand-mark" width="22" height="22" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path d="M12 2.5C12 2.5 5.5 10.2 5.5 14.8C5.5 18.5 8.4 21.5 12 21.5C15.6 21.5 18.5 18.5 18.5 14.8C18.5 10.2 12 2.5 12 2.5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/>
                <path d="M12 11.5V16.5M9.5 14H14.5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
            </svg>
            <span>Blood Donor Registry</span>
        </a>

        <nav class="nav" aria-label="Primary navigation">
            <a href="/" class="nav-link <?= $currentPath === '/' || $currentPath === '/index.php' ? 'is-active' : '' ?>" data-transition="shatter">Overview</a>
            <?php if ($user): ?>
                <a href="/dashboard.php" class="nav-link <?= $currentPath === '/dashboard.php' ? 'is-active' : '' ?>" data-transition="shatter">Dashboard</a>
                <?php if ($user['role'] === 'requester'): ?>
                    <a href="/request_create.php" class="nav-link <?= $currentPath === '/request_create.php' ? 'is-active' : '' ?>" data-transition="shatter">New Request</a>
                <?php endif; ?>
                <span class="nav-user">
                    <span class="user-name"><?= e($user['full_name']) ?></span>
                    <span class="badge badge-neutral"><?= e(ucfirst($user['role'])) ?></span>
                </span>
                <form action="/logout.php" method="post" class="inline-form">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-ghost btn-sm">Sign out</button>
                </form>
            <?php else: ?>
                <a href="/login.php" class="nav-link <?= $currentPath === '/login.php' ? 'is-active' : '' ?>" data-transition="shatter">Sign in</a>
                <a href="/register.php" class="btn btn-primary btn-sm" data-transition="shatter">Register</a>
            <?php endif; ?>
        </nav>
    </div>
</header>

<main id="main-content" class="container page-main" tabindex="-1">
    <?php if ($flashes): ?>
        <div class="flash-stack" aria-live="polite">
            <?php foreach ($flashes as $f): ?>
                <div class="alert alert-<?= e($f['type']) ?>" role="status">
                    <?= e($f['message']) ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php
}

function render_footer(): void
{
    ?>
</main>
<footer class="site-footer">
    <div class="container footer-inner">
        <span>Blood Donor Registry · PHP, MySQL &amp; Session-Backed State Machine</span>
        <span>Server-enforced auth, compatibility matching &amp; atomic locks</span>
    </div>
</footer>
</div>
<script src="/assets/app.js" defer></script>
<script src="/assets/shatter.js" defer></script>
</body>
</html>
    <?php
}
