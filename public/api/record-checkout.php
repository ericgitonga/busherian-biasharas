<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use BusherianBiasharas\Config\Database;
use BusherianBiasharas\Services\AntiSpamGate;
use BusherianBiasharas\Services\EngagementRanker;

// Anonymous JSON endpoint: emits zero Set-Cookie headers and stores zero visitor profiles (Kenya DPA 2019).
bbiz_send_security_headers(true);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method Not Allowed']);
    exit;
}

// Early Request Size Bound (#546): reject oversized bodies (> 2 KB) before JSON decoding
$contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > 2048) {
    http_response_code(413);
    echo json_encode(['status' => 'error', 'code' => 'payload_too_large', 'message' => 'Request payload exceeds 2KB limit.']);
    exit;
}

$raw = file_get_contents('php://input') ?: '';
if (strlen($raw) > 2048) {
    http_response_code(413);
    echo json_encode(['status' => 'error', 'code' => 'payload_too_large', 'message' => 'Request payload exceeds 2KB limit.']);
    exit;
}

$decoded = json_decode($raw, true);
$payload = is_array($decoded) ? $decoded : $_POST;

$businessId = (int)($payload['business_id'] ?? 0);
$signalType = strtolower(trim((string)($payload['signal_type'] ?? $payload['event_type'] ?? '')));
$interactionToken = trim((string)($payload['interaction_token'] ?? $payload['js_interaction_token'] ?? ''));

if ($businessId <= 0 || EngagementRanker::resolveSignal($signalType) === null) {
    http_response_code(422);
    echo json_encode([
        'status' => 'error',
        'message' => 'Invalid business_id or signal_type.',
    ]);
    exit;
}

try {
    $pdo = Database::getConnection();
    $clientIp = bbiz_client_ip();

    // Per-IP & global pre-write rate limiter (#546)
    $isTesting = (strtolower(Database::env('APP_ENV', 'production')) === 'testing');
    $rate = AntiSpamGate::checkAndRecordRateLimit(
        $pdo,
        $clientIp,
        'record_checkout',
        $isTesting ? 500 : 60,
        $isTesting ? 2000 : 300,
        $isTesting ? 5000 : 1000
    );
    if (!$rate['allowed']) {
        http_response_code(429);
        header('Retry-After: ' . (int)($rate['retry_after'] ?? 60));
        echo json_encode([
            'status' => 'error',
            'code' => 'rate_limited',
            'message' => 'Too many engagement requests. Please wait before retrying.',
        ]);
        exit;
    }

    $userAgent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);

    $viewer = EngagementRanker::resolveViewerWithoutStartingAnonymousSession($pdo);
    $result = EngagementRanker::recordCheckout(
        $pdo,
        $businessId,
        $signalType,
        $clientIp,
        $userAgent,
        $interactionToken,
        $viewer['owner_id'],
        $viewer['is_admin']
    );

    // Public anonymized response (M-12): redact internal floating-point engagement scores and counts
    $publicResult = [
        'status' => $result['status'] ?? 'ok',
        'recorded' => !empty($result['recorded']),
        'deduplicated' => !empty($result['deduplicated']),
        'signal_group' => $result['signal_group'] ?? null,
    ];
    if (isset($result['reason'])) {
        $publicResult['reason'] = $result['reason'];
    }

    echo json_encode($publicResult, JSON_UNESCAPED_SLASHES);
} catch (\Throwable $e) {
    error_log('[api/record-checkout.php] Error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Unable to record engagement signal right now.']);
}
