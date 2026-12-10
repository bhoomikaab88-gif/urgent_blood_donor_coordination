<?php

declare(strict_types=1);

function e(?string $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

function set_flash(string $type, string $message): void
{
    start_app_session();
    $_SESSION['flashes'][] = [
        'type' => $type,
        'message' => $message,
    ];
}

function consume_flashes(): array
{
    start_app_session();
    $flashes = $_SESSION['flashes'] ?? [];
    unset($_SESSION['flashes']);
    return $flashes;
}

function csrf_token(): string
{
    start_app_session();
    return (string) ($_SESSION['csrf_token'] ?? '');
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf_or_abort(): void
{
    start_app_session();
    $token = (string) ($_POST['csrf_token'] ?? '');
    $sessionToken = (string) ($_SESSION['csrf_token'] ?? '');
    if ($token === '' || $sessionToken === '' || !hash_equals($sessionToken, $token)) {
        http_response_code(403);
        exit('Invalid or missing CSRF token. Please refresh and try again.');
    }
}

function uuid_v4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

function urgency_expiry_datetime(string $urgency): string
{
    $hours = match ($urgency) {
        'critical' => 6,
        'normal' => 72,
        default => 24,
    };
    return (new DateTimeImmutable('now'))->modify("+{$hours} hours")->format('Y-m-d H:i:s');
}

function log_audit(PDO $pdo, ?int $actorId, string $entityType, int $entityId, string $action, array $details = []): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (actor_id, entity_type, entity_id, action, details) VALUES (?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $actorId,
        $entityType,
        $entityId,
        $action,
        $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
    ]);
}

function format_dt(?string $dt): string
{
    if (!$dt) {
        return '—';
    }
    try {
        return (new DateTimeImmutable($dt))->format('M j, Y H:i');
    } catch (Throwable) {
        return $dt;
    }
}

function status_badge_class(string $status): string
{
    return match ($status) {
        'available', 'verified', 'completed', 'accepted' => 'badge-success',
        'notified', 'pending', 'urgent' => 'badge-warning',
        'critical', 'rejected', 'deleted', 'cancelled', 'expired', 'declined' => 'badge-danger',
        'unavailable', 'unverified', 'cooldown', 'superseded', 'normal' => 'badge-neutral',
        default => 'badge-neutral',
    };
}
