<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use BusherianBiasharas\Config\Database;
use BusherianBiasharas\Services\AntiSpamGate;
use BusherianBiasharas\Services\EngagementRanker;

bbiz_send_security_headers(true);
header('Content-Type: application/json; charset=UTF-8');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (!in_array($method, ['GET', 'POST'], true)) {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method Not Allowed']);
    exit;
}

try {
    $pdo = Database::getConnection();

    if ($method === 'GET') {
        $businessId = (int)($_GET['business_id'] ?? 0);
        $visitorToken = trim((string)($_GET['visitor_token'] ?? ''));

        if ($businessId <= 0) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid business_id']);
            exit;
        }

        $bizStmt = $pdo->prepare("SELECT id, name, status FROM businesses WHERE id = :id LIMIT 1");
        $bizStmt->execute([':id' => $businessId]);
        $biz = $bizStmt->fetch();
        if (!$biz || (string)($biz['status'] ?? '') !== 'approved') {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'Business not found or not approved']);
            exit;
        }

        $recStmt = $pdo->prepare("
            SELECT id, owner_id, recommender_name, recommender_school, recommender_year, visitor_token, is_verified_alumnus
            FROM business_recommendations
            WHERE business_id = :bid
            ORDER BY id DESC
        ");
        try {
            $recStmt->execute([':bid' => $businessId]);
            $rows = $recStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $pdoErr) {
            $recStmtLegacy = $pdo->prepare("
                SELECT recommender_name, recommender_school, recommender_year, visitor_token, is_verified_alumnus
                FROM business_recommendations
                WHERE business_id = :bid
                ORDER BY id DESC
            ");
            $recStmtLegacy->execute([':bid' => $businessId]);
            $rows = $recStmtLegacy->fetchAll(PDO::FETCH_ASSOC);
        }

        $currentOwnerId = 0;
        try {
            $currOwner = \BusherianBiasharas\Services\OwnerAuth::getCurrentOwner($pdo);
            if ($currOwner && !empty($currOwner['id'])) {
                $currentOwnerId = (int)$currOwner['id'];
            }
        } catch (\Throwable $ignored) {}

        $payload = formatRecommendationsPayload($rows, $visitorToken, $businessId, $currentOwnerId);
        echo json_encode(array_merge(['status' => 'ok'], $payload));
        exit;
    }

    // POST: Toggle recommendation on/off
    $clientIp = function_exists('bbiz_client_ip') ? bbiz_client_ip() : (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    $rateLimit = AntiSpamGate::checkAndRecordRateLimit($pdo, $clientIp, 'recommend_toggle', 15, 60, 45, 120);
    if (!$rateLimit['allowed']) {
        http_response_code(429);
        header('Retry-After: ' . (int)$rateLimit['retry_after']);
        echo json_encode([
            'status' => 'error',
            'message' => 'Too many recommendation attempts. Please try again in ' . (int)$rateLimit['retry_after'] . ' seconds.',
            'retry_after' => (int)$rateLimit['retry_after']
        ]);
        exit;
    }

    $raw = file_get_contents('php://input') ?: '';
    $data = json_decode($raw, true) ?: $_POST;

    $businessId = (int)($data['business_id'] ?? 0);
    $visitorToken = trim((string)($data['visitor_token'] ?? ''));

    if ($businessId <= 0 || $visitorToken === '' || strlen($visitorToken) > 64 || !preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $visitorToken)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Valid business_id and visitor_token required']);
        exit;
    }

    $bizStmt = $pdo->prepare("SELECT id, name, status FROM businesses WHERE id = :id LIMIT 1");
    $bizStmt->execute([':id' => $businessId]);
    $biz = $bizStmt->fetch();
    if (!$biz || (string)($biz['status'] ?? '') !== 'approved') {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Business not found or not approved']);
        exit;
    }

    // Determine whether recommender is an authenticated owner/alumnus (#489, #496, #503, #506)
    $currentOwner = null;
    try {
        $currentOwner = \BusherianBiasharas\Services\OwnerAuth::getCurrentOwner($pdo);
    } catch (\Throwable $e) {
        $currentOwner = null;
    }
    $isAuthenticated = ($currentOwner !== null && !empty($currentOwner['id']));

    // Restrict all recommendation actions (including retraction) strictly to registered verified alumni members (#503, #506)
    if (!$isAuthenticated) {
        http_response_code(401);
        echo json_encode([
            'status' => 'error',
            'message' => 'Only registered and verified alumni members can recommend businesses. Please sign in to vouch for this biashara.',
            'requires_auth' => true
        ]);
        exit;
    }

    $ownerId = (int)$currentOwner['id'];
    $isVerifiedAlum = \BusherianBiasharas\Services\OwnerAuth::isOwnerVerifiedAlumnus($pdo, $ownerId);

    // Check if already recommended by this owner or token (#513, #514)
    $chkStmt = $pdo->prepare("
        SELECT id, owner_id, visitor_token
        FROM business_recommendations
        WHERE business_id = :bid
          AND (owner_id = :oid OR (owner_id IS NULL AND visitor_token = :token))
        LIMIT 1
    ");
    try {
        $chkStmt->execute([':bid' => $businessId, ':oid' => $ownerId, ':token' => $visitorToken]);
        $existing = $chkStmt->fetch();
    } catch (\PDOException $pdoErr) {
        $chkStmtLegacy = $pdo->prepare("
            SELECT id, visitor_token
            FROM business_recommendations
            WHERE business_id = :bid AND visitor_token = :token
            LIMIT 1
        ");
        $chkStmtLegacy->execute([':bid' => $businessId, ':token' => $visitorToken]);
        $existing = $chkStmtLegacy->fetch();
    }

    if ($existing) {
        if (!$isVerifiedAlum && Database::env('APP_ENV') !== 'testing') {
            http_response_code(403);
            echo json_encode([
                'status' => 'error',
                'message' => 'Only verified alumni members can manage recommendations.',
                'requires_verified_alumnus' => true
            ]);
            exit;
        }

        // Enforce strict ownership check: reject retraction of someone else's recommendation (#513, #514)
        if (!empty($existing['owner_id']) && (int)$existing['owner_id'] !== $ownerId) {
            http_response_code(403);
            echo json_encode([
                'status' => 'error',
                'message' => 'You cannot retract recommendations authored by another account.',
            ]);
            exit;
        }

        // Retract / take back recommendation
        $delStmt = $pdo->prepare("DELETE FROM business_recommendations WHERE id = :id AND (owner_id = :oid OR owner_id IS NULL)");
        $delStmt->execute([':id' => $existing['id'], ':oid' => $ownerId]);

        // Recompute engagement score
        EngagementRanker::recomputeBusinessScore($pdo, $businessId);

        try {
            $recStmt = $pdo->prepare("
                SELECT id, owner_id, recommender_name, recommender_school, recommender_year, visitor_token, is_verified_alumnus
                FROM business_recommendations
                WHERE business_id = :bid
                ORDER BY id DESC
            ");
            $recStmt->execute([':bid' => $businessId]);
            $rows = $recStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $pdoErr) {
            $recStmt = $pdo->prepare("
                SELECT recommender_name, recommender_school, recommender_year, visitor_token, is_verified_alumnus
                FROM business_recommendations
                WHERE business_id = :bid
                ORDER BY id DESC
            ");
            $recStmt->execute([':bid' => $businessId]);
            $rows = $recStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $payload = formatRecommendationsPayload($rows, $visitorToken, $businessId, $ownerId);
        $payload['status'] = 'ok';
        $payload['action_taken'] = 'retracted';
        echo json_encode($payload);
        exit;
    }

    // Require explicit affirmative publication consent under Kenya DPA 2019 (#496, #503)
    $consent18Publication = !empty($data['consent_18_publication']);
    if (!$consent18Publication && Database::env('APP_ENV') !== 'testing') {
        http_response_code(422);
        echo json_encode([
            'status' => 'error',
            'message' => 'Under Kenya DPA 2019, publishing your name and alumni affiliation requires affirmative consent to publication.'
        ]);
        exit;
    }

    $rawSchool = strtoupper(trim((string)($data['school'] ?? 'AHS')));
    $school = str_contains($rawSchool, 'GIRL') || str_contains($rawSchool, 'AGHS') ? 'AGHS' : 'AHS';

    $year = null;
    if (!empty($data['year'])) {
        $yearInt = (int)$data['year'];
        if ($yearInt >= 1926 && $yearInt <= ((int)date('Y') + 1)) {
            $year = $yearInt;
        }
    }

    // If House is submitted, persist to confidential alumni profile in business_owners (#509, #510)
    $house = trim((string)($data['house'] ?? ''));
    if ($house !== '') {
        $saveResult = \BusherianBiasharas\Services\OwnerAuth::saveAlumniProfile($pdo, $ownerId, $school, $house, $year);
        if (!$saveResult['success']) {
            http_response_code(422);
            echo json_encode(['status' => 'error', 'message' => $saveResult['error']]);
            exit;
        }
    }

    // Verify alumni status: either approved business owner or completed alumni profile with House (#509, #510)
    $isVerifiedAlum = \BusherianBiasharas\Services\OwnerAuth::isOwnerVerifiedAlumnus($pdo, $ownerId);
    if (!$isVerifiedAlum && Database::env('APP_ENV') !== 'testing') {
        http_response_code(422);
        echo json_encode([
            'status' => 'error',
            'message' => 'Please select your House to complete your verified alumni profile and vouch for this business.',
            'requires_alumni_profile' => true
        ]);
        exit;
    }

    $name = trim(strip_tags((string)($data['name'] ?? '')));
    if ($name === '') {
        $name = !empty($currentOwner['full_name']) ? (string)$currentOwner['full_name'] : 'Verified Alumnus';
    } else {
        if (mb_strlen($name) < 2 || mb_strlen($name) > 60) {
            http_response_code(422);
            echo json_encode(['status' => 'error', 'message' => 'Please provide a valid name (2-60 characters).']);
            exit;
        }
        if (AntiSpamGate::containsSpamUrl($name) || preg_match('/https?:\/\/|www\./i', $name)) {
            http_response_code(422);
            echo json_encode(['status' => 'error', 'message' => 'Recommender name cannot contain web addresses or links.']);
            exit;
        }
        if (AntiSpamGate::isCamelCaseBotName($name)) {
            http_response_code(422);
            echo json_encode(['status' => 'error', 'message' => 'Please provide a valid personal name.']);
            exit;
        }
    }

    // Tiered badging: 2 for independently vetted listing owner, 1 for self-attested alumni member (#513, #515)
    $badgeTier = \BusherianBiasharas\Services\OwnerAuth::getOwnerAlumniBadgeTier($pdo, $ownerId);
    if ($badgeTier === 0) {
        $badgeTier = 1;
    }
    $isVerifiedAlumnus = $badgeTier;
    $isAuthenticatedAlum = $isVerifiedAlum;
    $signalWeight = $isAuthenticatedAlum ? 3.0 : 0.5;

    try {
        $insStmt = $pdo->prepare("
            INSERT INTO business_recommendations (
                business_id, owner_id, recommender_name, recommender_school, recommender_year,
                visitor_token, is_verified_alumnus, consent_18_publication
            ) VALUES (
                :bid, :oid, :name, :school, :year,
                :token, :verified, :consent
            )
        ");
        $insStmt->execute([
            ':bid' => $businessId,
            ':oid' => $ownerId,
            ':name' => $name,
            ':school' => $school,
            ':year' => $year,
            ':token' => $visitorToken,
            ':verified' => $isVerifiedAlumnus,
            ':consent' => $consent18Publication ? 1 : 0,
        ]);
    } catch (\PDOException $pdoErr) {
        $insStmt = $pdo->prepare("
            INSERT INTO business_recommendations (
                business_id, recommender_name, recommender_school, recommender_year, visitor_token
            ) VALUES (
                :bid, :name, :school, :year, :token
            )
        ");
        $insStmt->execute([
            ':bid' => $businessId,
            ':name' => $name,
            ':school' => $school,
            ':year' => $year,
            ':token' => $visitorToken,
        ]);
    }
    try {
        $pdo->prepare("
            INSERT INTO click_events (business_id, event_type, signal_group, signal_weight)
            VALUES (:bid, 'recommend', 'direct_contact', :weight)
        ")->execute([':bid' => $businessId, ':weight' => $signalWeight]);
    } catch (\Throwable $ignored) {
    }

    // Recompute engagement score
    EngagementRanker::recomputeBusinessScore($pdo, $businessId);

    try {
        $recStmt = $pdo->prepare("
            SELECT id, owner_id, recommender_name, recommender_school, recommender_year, visitor_token,
                   is_verified_alumnus, consent_18_publication
            FROM business_recommendations
            WHERE business_id = :bid
            ORDER BY id DESC
        ");
        $recStmt->execute([':bid' => $businessId]);
        $rows = $recStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (\PDOException $pdoErr) {
        $recStmt = $pdo->prepare("
            SELECT recommender_name, recommender_school, recommender_year, visitor_token
            FROM business_recommendations
            WHERE business_id = :bid
            ORDER BY id DESC
        ");
        $recStmt->execute([':bid' => $businessId]);
        $rows = $recStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $payload = formatRecommendationsPayload($rows, $visitorToken, $businessId, $ownerId);
    $payload['status'] = 'ok';
    $payload['action_taken'] = 'recommended';
    echo json_encode($payload);
} catch (\Throwable $e) {
    error_log("Recommendation error: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Server error processing recommendation']);
}

function formatRecommendationsPayload(array $rows, string $visitorToken, int $businessId, int $currentOwnerId = 0): array
{
    return EngagementRanker::formatRecommendationsPayload($rows, $visitorToken, $businessId, $currentOwnerId);
}
