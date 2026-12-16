<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use BusherianBiasharas\Config\Database;
use BusherianBiasharas\Services\AntiSpamGate;
use BusherianBiasharas\Services\OwnerAuth;

bbiz_send_security_headers(false);
OwnerAuth::startSecureSession();

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$pdo = Database::getConnection();

if ($method === 'POST') {
    $csrf = trim((string)($_POST['csrf_token'] ?? ''));
    if (!AntiSpamGate::verifyCsrfToken($csrf)) {
        header('Location: /owner/login.php?err=invalid_link');
        exit;
    }

    $token = trim((string)($_POST['token'] ?? ''));
    $result = OwnerAuth::verifyAndConsumeMagicLink($pdo, $token);
    if ($result === null) {
        header('Location: /owner/login.php?err=invalid_link');
        exit;
    }

    $owner = $result['owner'];
    OwnerAuth::linkSessionSubmittedPendingBusinesses($pdo, (int)$owner['id'], (string)($owner['email'] ?? ''));
    $claimedBizId = (int)($result['claimed_business_id'] ?? 0);
    $pendingSessionClaim = ($claimedBizId <= 0) ? OwnerAuth::getVerifiedClaimFromSession($pdo) : null;

    OwnerAuth::establishOwnerSession($owner, true, $pdo);
    $targetEditBizId = (int)($_SESSION['bbiz_target_edit_biz_id'] ?? 0);
    unset($_SESSION['bbiz_target_edit_biz_id']);

    if ($pendingSessionClaim !== null) {
        $claimQs = http_build_query([
            'biz_id' => $pendingSessionClaim['biz_id'],
            'exp' => $pendingSessionClaim['exp'],
            'sig' => $pendingSessionClaim['sig'],
            'em' => $pendingSessionClaim['em'],
        ]);
        header("Location: /owner/claim.php?{$claimQs}");
        exit;
    }
    if ($claimedBizId > 0) {
        header("Location: /owner/edit-business.php?id={$claimedBizId}&claimed=1");
    } elseif ($targetEditBizId > 0 && OwnerAuth::canOwnerEditBusiness($pdo, (int)$owner['id'], $targetEditBizId)) {
        header("Location: /owner/edit-business.php?id={$targetEditBizId}");
    } else {
        header('Location: /owner/index.php');
    }
    exit;
}

// GET: non-consuming confirmation screen so email-scanner prefetchers cannot burn single-use magic links (#548)
$token = trim((string)($_GET['token'] ?? ''));
$peek = OwnerAuth::peekValidMagicLink($pdo, $token);
if ($peek === null) {
    header('Location: /owner/login.php?err=invalid_link');
    exit;
}
$csrfToken = AntiSpamGate::generateCsrfToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Confirm Owner Sign-In — Busherian Biasharas</title>
  <link rel="stylesheet" href="/assets/css/app.css?v=<?= urlencode(bbiz_app_version()) ?>">
</head>
<body style="background:#FAF8F4;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem;">
  <main style="max-width:460px;width:100%;background:#FFFFFF;border:2px solid #114B3E;border-radius:14px;padding:1.75rem;box-shadow:0 10px 28px rgba(0,0,0,0.08);text-align:center;">
    <h1 style="margin:0 0 0.5rem 0;font-size:1.3rem;color:#114B3E;">Confirm Owner Sign-In</h1>
    <p style="margin:0 0 1.25rem 0;font-size:0.9rem;color:#4B5563;line-height:1.5;">
      Click below to complete your single-use sign-in to the <strong>Busherian Biasharas</strong> Owner Portal.
    </p>
    <form method="POST" action="/owner/verify-link.php">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
      <button type="submit" data-testid="verify-link-confirm-btn" class="btn btn-green" style="width:100%;font-size:0.95rem;padding:0.75rem 1rem;">
        Continue to Owner Portal
      </button>
    </form>
  </main>
</body>
</html>
