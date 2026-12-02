<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use BusherianBiasharas\Config\Database;
use BusherianBiasharas\Services\AdminAuth;
use BusherianBiasharas\Services\AntiSpamGate;
use BusherianBiasharas\Services\Mailer;
use BusherianBiasharas\Services\OwnerAuth;
use BusherianBiasharas\Services\VettingPurger;

bbiz_send_security_headers(false);
AdminAuth::requireAdmin();

$pdo = Database::getConnection();
VettingPurger::enforceRetentionCeilings($pdo, 30);

$flashMsg = '';
$flashErr = '';
if (isset($_GET['added']) && (int)$_GET['added'] > 0) {
    $addedId = (int)$_GET['added'];
    $addedRowStmt = $pdo->prepare("SELECT business_number, business_id, name FROM businesses WHERE id = :id");
    $addedRowStmt->execute([':id' => $addedId]);
    $addedRow = $addedRowStmt->fetch();
    if ($addedRow) {
        $flashMsg = "Added '{$addedRow['name']}' as Business #{$addedRow['business_number']} (ID: {$addedRow['business_id']}) and published live.";
    } else {
        $flashMsg = "Business was added directly and published live to the directory.";
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = trim((string)($_POST['csrf_token'] ?? ''));
    $adminAction = trim((string)($_POST['admin_action'] ?? ''));
    $targetId = (int)($_POST['business_id'] ?? 0);

    if (!AntiSpamGate::verifyCsrfToken($csrf)) {
        $flashErr = 'Invalid security token (CSRF). Please try again.';
    } elseif ($adminAction === 'revoke_all_admin_sessions') {
        AdminAuth::revokeAllAdminSessions($pdo);
        AdminAuth::logout($pdo);
        header('Location: /admin/login.php?revoked_all=1');
        exit;
    } elseif ($adminAction === 'save_google_sso') {
        $gClientId = trim((string)($_POST['google_client_id'] ?? ''));
        $gClientSecret = trim((string)($_POST['google_client_secret'] ?? ''));
        Database::setSetting($pdo, 'GOOGLE_CLIENT_ID', $gClientId);
        Database::setSetting($pdo, 'GOOGLE_CLIENT_SECRET', $gClientSecret);
        $flashMsg = $gClientId !== ''
            ? 'Google SSO (OAuth 2.0) credentials saved! The "Continue with Google (SSO)" button is now active on /owner/login.php.'
            : 'Google SSO credentials cleared.';
    } elseif ($adminAction === 'retry_outbox') {
        $retryRes = Mailer::processRetryQueue($pdo, 25, 5, true);
        $parts = [];
        if ($retryRes['delivered'] > 0) {
            $parts[] = "{$retryRes['delivered']} delivered/simulated";
        }
        if (($retryRes['expired'] ?? 0) > 0) {
            $parts[] = "{$retryRes['expired']} expired/cleared";
        }
        if ($retryRes['failed'] > 0) {
            $parts[] = "{$retryRes['failed']} still failing";
        }
        if ($parts === []) {
            $parts[] = "0 delivered/simulated";
        }
        $flashMsg = "Processed {$retryRes['processed']} queued/failed outbox email(s): " . implode(', ', $parts) . '.';
    } elseif ($adminAction === 'test_smtp_relay') {
        $testRecipient = trim((string)($_POST['test_recipient'] ?? ''));
        if ($testRecipient === '' || !filter_var($testRecipient, FILTER_VALIDATE_EMAIL)) {
            $flashErr = 'Please enter a valid recipient email address for the test.';
        } else {
            $testSubject = '[Busherian Biasharas] Outbound SMTP Relay Test Delivery';
            $testBody = "<div style='font-family:sans-serif;max-width:540px;color:#111827;'><h2 style='color:#114B3E;'>✓ SMTP Relay Test Succeeded!</h2><p>Your authenticated SMTP delivery configuration on Busherian Biasharas is verified and working cleanly.</p><p style='font-size:12px;color:#6B7280;'>Timestamp: " . gmdate('Y-m-d H:i:s') . " UTC</p></div>";
            $outboxId = Mailer::enqueueAndSend($pdo, $testRecipient, $testSubject, $testBody);
            $checkStmt = $pdo->prepare("SELECT status FROM email_outbox WHERE id = :id LIMIT 1");
            $checkStmt->execute([':id' => $outboxId]);
            $st = (string)($checkStmt->fetchColumn() ?: '');
            if (in_array($st, ['sent', 'simulated'], true)) {
                $flashMsg = "✓ Test email #{$outboxId} successfully dispatched to {$testRecipient} (Status: {$st})!";
            } else {
                $flashErr = "⚠️ Test email #{$outboxId} failed to deliver (Status: {$st}). Check server error logs or verify SMTP host/credentials.";
            }
        }
    } elseif ($adminAction === 'retry_media_deletions') {
        $drainRes = VettingPurger::drainDurableMediaDeletions($pdo, null);
        $flashMsg = "Processed {$drainRes['processed']} queued media deletion(s): {$drainRes['completed']} completed, {$drainRes['remaining']} remaining.";
    } elseif ($adminAction === 'resolve_takedown') {
        $reqId = (int)($_POST['request_id'] ?? 0);
        $decision = trim((string)($_POST['decision'] ?? ''));
        if ($reqId > 0 && VettingPurger::resolveTakedownRequestByAdmin($pdo, $reqId, $decision)) {
            $flashMsg = $decision === 'quarantine'
                ? "Takedown request #{$reqId} approved — listing moved to quarantined state."
                : "Takedown request #{$reqId} dismissed — listing remains unchanged.";
        } else {
            $flashErr = 'Could not resolve takedown request.';
        }
    } elseif ($adminAction === 'revoke_owner_sessions') {
        $ownerId = (int)($_POST['owner_id'] ?? 0);
        $ownerEmailStmt = $pdo->prepare("SELECT email FROM business_owners WHERE id = :id LIMIT 1");
        $ownerEmailStmt->execute([':id' => $ownerId]);
        $targetOwnerEmail = (string)($ownerEmailStmt->fetchColumn() ?: '');
        if ($ownerId > 0 && $targetOwnerEmail !== '') {
            $revokedCount = OwnerAuth::revokeAllOwnerSessions($pdo, $ownerId, true);
            $flashMsg = "Revoked all active sessions for {$targetOwnerEmail} ({$revokedCount} session token(s) invalidated).";
        } else {
            $flashErr = 'Owner record not found.';
        }
    } elseif ($targetId > 0) {
        if ($adminAction === 'delete') {
            $bizNameStmt = $pdo->prepare("SELECT name, business_number, business_id FROM businesses WHERE id = :id");
            $bizNameStmt->execute([':id' => $targetId]);
            $delInfo = $bizNameStmt->fetch();
            $typedConfirm = trim((string)($_POST['confirm_business_name'] ?? ''));
            if (!$delInfo || $typedConfirm !== trim((string)$delInfo['name'])) {
                $flashErr = 'Deletion cancelled: You must type the exact business name to confirm permanent deletion.';
            } else {
                $adminClientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
                $mediaNote = '';
                try {
                    VettingPurger::deleteBusiness($pdo, $targetId, 'admin_dashboard', 'admin_console', $adminClientIp);
                } catch (\RuntimeException $delMediaEx) {
                    $mediaNote = ' (Note: ' . $delMediaEx->getMessage() . ')';
                }
                $totalNow = (int)$pdo->query("SELECT COUNT(*) FROM businesses")->fetchColumn();
                $flashMsg = "Permanently deleted '{$delInfo['name']}' (#{$delInfo['business_number']}, ID: {$delInfo['business_id']}). {$totalNow} business listing(s) remain active with stable Business Numbers.{$mediaNote}";
            }
        } elseif ($adminAction === 'unpublish') {
            $adminClientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            VettingPurger::quarantineBusinessDpa($pdo, $targetId, 'admin_dashboard', 'admin_console', $adminClientIp);
            $flashMsg = "Business #{$targetId} has been unpublished (moved to reversible quarantine).";
        } elseif ($adminAction === 'restore_quarantined') {
            $adminClientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            $restoredStatus = VettingPurger::restoreQuarantinedBusiness($pdo, $targetId, 'admin_dashboard', 'admin_console', $adminClientIp);
            $flashMsg = "Business #{$targetId} restored from quarantine back to '{$restoredStatus}' status.";
        } elseif ($adminAction === 'approve') {
            $adminClientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            VettingPurger::approveBusiness($pdo, $targetId, null, 'admin_dashboard', 'admin_console', $adminClientIp);
            $flashMsg = "Business #{$targetId} approved and published (vetting credentials purged).";
        } elseif ($adminAction === 'reject') {
            $adminClientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
            VettingPurger::rejectBusiness($pdo, $targetId, 'admin_dashboard', 'admin_console', $adminClientIp);
            $flashMsg = "Business #{$targetId} rejected (vetting credentials purged).";
        }
    }
}

$tokens = AntiSpamGate::generateFormTokens();

// Open takedown / privacy review requests (#168)
$takedownQueueStmt = $pdo->query("
    SELECT
        tr.id, tr.business_id, tr.requester_name, tr.requester_email, tr.reason,
        tr.status, tr.created_at,
        b.business_number, b.name AS business_name, b.status AS business_status
    FROM takedown_requests tr
    INNER JOIN businesses b ON b.id = tr.business_id
    WHERE tr.status IN ('pending_review', 'awaiting_owner_email_confirm')
    ORDER BY tr.id DESC
");
$takedownQueueRows = $takedownQueueStmt->fetchAll();

// Pending businesses with temporary vetting records
$pendingStmt = $pdo->query("
    SELECT
        b.id, b.name, b.tagline, b.school_badge, b.status, b.website_url, b.phone_primary,
        b.whatsapp_number, b.email_public, b.owner_email,
        sec.name AS sector_name,
        spec.id AS specialty_id, spec.name AS specialty_name, spec.status AS specialty_status,
        v.school_code, v.house_name, v.year_left, v.school_number,
        v.submitter_name, v.submitter_email, v.submitter_phone, v.created_at AS submitted_at
    FROM businesses b
    LEFT JOIN categories sec ON sec.id = b.sector_id
    LEFT JOIN categories spec ON spec.id = b.specialty_id
    LEFT JOIN business_vetting_queue v ON v.business_id = b.id
    WHERE b.status = 'pending'
    ORDER BY b.id DESC
");
$pendingRows = $pendingStmt->fetchAll();

// All existing businesses (for Edit / Unpublish / Delete management)
$searchQ = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));

$allowedSortCols = [
    'number'   => 'b.business_number',
    'name'     => 'b.name',
    'category' => 'sec.name, spec.name',
    'location' => 'b.city_county, b.area_neighborhood',
    'status'   => 'b.status',
];
$sortCol = trim((string)($_GET['sort'] ?? 'number'));
if (!array_key_exists($sortCol, $allowedSortCols)) {
    $sortCol = 'number';
}
$sortDir = strtolower(trim((string)($_GET['dir'] ?? $_GET['order'] ?? 'asc')));
if ($sortDir !== 'desc') {
    $sortDir = 'asc';
}

$allSql = "
    SELECT
        b.id, b.business_id, b.business_number, b.name, b.slug, b.tagline, b.school_badge, b.status,
        b.city_county, b.area_neighborhood, b.phone_primary, b.whatsapp_number, b.email_public, b.owner_email, b.website_url,
        sec.name AS sector_name, spec.name AS specialty_name, b.updated_at
    FROM businesses b
    LEFT JOIN categories sec ON sec.id = b.sector_id
    LEFT JOIN categories spec ON spec.id = b.specialty_id
    WHERE 1=1
";
$allParams = [];
if ($searchQ !== '') {
    $allSql .= " AND (b.name LIKE :q1 OR b.website_url LIKE :q2 OR b.city_county LIKE :q3 OR spec.name LIKE :q4 OR b.business_id LIKE :q5)";
    $qVal = '%' . $searchQ . '%';
    $allParams[':q1'] = $qVal;
    $allParams[':q2'] = $qVal;
    $allParams[':q3'] = $qVal;
    $allParams[':q4'] = $qVal;
    $allParams[':q5'] = $qVal;
}
if ($statusFilter === 'unmapped_category') {
    $allSql .= " AND (sec.id IS NULL OR spec.id IS NULL)";
} elseif ($statusFilter !== '' && in_array($statusFilter, ['approved', 'pending', 'quarantined_dpa', 'rejected'], true)) {
    $allSql .= " AND b.status = :st";
    $allParams[':st'] = $statusFilter;
}

$orderSql = match ($sortCol) {
    'name'     => "LOWER(b.name) " . strtoupper($sortDir) . ", b.business_number ASC",
    'category' => "sec.name " . strtoupper($sortDir) . ", spec.name " . strtoupper($sortDir) . ", b.name ASC",
    'location' => "b.city_county " . strtoupper($sortDir) . ", b.area_neighborhood " . strtoupper($sortDir) . ", b.name ASC",
    'status'   => "b.status " . strtoupper($sortDir) . ", b.business_number ASC",
    default    => "b.business_number " . strtoupper($sortDir) . ", b.id ASC",
};
$allSql .= " ORDER BY " . $orderSql;
$allStmt = $pdo->prepare($allSql);
$allStmt->execute($allParams);
$allBusinesses = $allStmt->fetchAll();

$leakedVettingCount = (int)$pdo->query("
    SELECT COUNT(*)
    FROM business_vetting_queue v
    INNER JOIN businesses b ON b.id = v.business_id
    WHERE b.status IN ('approved', 'rejected')
")->fetchColumn();

$approvedCount = (int)$pdo->query("SELECT COUNT(*) FROM businesses WHERE status = 'approved'")->fetchColumn();
$unmappedCategoryCount = (int)$pdo->query("
    SELECT COUNT(*)
    FROM businesses b
    LEFT JOIN categories sec ON sec.id = b.sector_id
    LEFT JOIN categories spec ON spec.id = b.specialty_id
    WHERE b.status = 'approved' AND (sec.id IS NULL OR spec.id IS NULL)
")->fetchColumn();
$cronHealth = VettingPurger::getRetentionCronHealth($pdo, 36);
$smtpHealthStatus = Database::getSetting($pdo, 'SMTP_LAST_HEALTH_STATUS', 'healthy');
$smtpHealthError = Database::getSetting($pdo, 'SMTP_LAST_HEALTH_ERROR', '');
$retryableOutboxCount = (int)$pdo->query("
    SELECT COUNT(*)
    FROM email_outbox
    WHERE status IN ('queued', 'failed')
      AND attempts < 5
      AND body_html NOT LIKE '[REDACTED%'
")->fetchColumn();
$pendingMediaDeletionsCount = 0;
try {
    $pendingMediaDeletionsCount = (int)$pdo->query("SELECT COUNT(*) FROM pending_media_deletions")->fetchColumn();
} catch (\Throwable $e) {
    $pendingMediaDeletionsCount = 0;
}

// Section 3: Registered Owners & User Accounts Directory (#485)
$userSearch = trim((string)($_GET['user_q'] ?? ''));
$userAuthFilter = trim((string)($_GET['user_auth'] ?? ''));
$allowedUserPerPage = [30, 60, 90, 120];
$usersPerPage = isset($_GET['user_per_page']) && in_array((int)$_GET['user_per_page'], $allowedUserPerPage, true)
    ? (int)$_GET['user_per_page']
    : 30;

$userWhere = [];
$userParams = [];

if ($userSearch !== '') {
    $userWhere[] = "(LOWER(o.email) LIKE :uq_em OR LOWER(COALESCE(o.full_name, '')) LIKE :uq_fn OR o.phone LIKE :uq_ph)";
    $userSearchParam = '%' . strtolower($userSearch) . '%';
    $userParams[':uq_em'] = $userSearchParam;
    $userParams[':uq_fn'] = $userSearchParam;
    $userParams[':uq_ph'] = $userSearchParam;
}
if ($userAuthFilter === 'google') {
    $userWhere[] = "(o.google_sub IS NOT NULL AND o.google_sub != '')";
} elseif ($userAuthFilter === 'password') {
    $userWhere[] = "(o.password_hash IS NOT NULL AND o.password_hash != '')";
} elseif ($userAuthFilter === 'unlinked') {
    $userWhere[] = "(NOT EXISTS (SELECT 1 FROM business_owner_links bol WHERE bol.owner_id = o.id))";
} elseif ($userAuthFilter === 'linked') {
    $userWhere[] = "(EXISTS (SELECT 1 FROM business_owner_links bol WHERE bol.owner_id = o.id))";
}

$userWhereSql = $userWhere ? ('WHERE ' . implode(' AND ', $userWhere)) : '';

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM business_owners o $userWhereSql");
$countStmt->execute($userParams);
$totalMatchingOwners = (int)$countStmt->fetchColumn();

$userTotalPages = max(1, (int)ceil($totalMatchingOwners / $usersPerPage));
$userCurrentPage = isset($_GET['user_page']) ? max(1, min($userTotalPages, (int)$_GET['user_page'])) : 1;
$userOffset = ($userCurrentPage - 1) * $usersPerPage;

$ownersStmt = $pdo->prepare("
    SELECT o.*
    FROM business_owners o
    $userWhereSql
    ORDER BY o.created_at DESC, o.id DESC
    LIMIT $usersPerPage OFFSET $userOffset
");
$ownersStmt->execute($userParams);
$pagedOwners = $ownersStmt->fetchAll();

$pagedOwnerIds = array_map(static fn($r) => (int)$r['id'], $pagedOwners);
$linksByOwnerId = [];
if (!empty($pagedOwnerIds)) {
    $inQ = implode(',', array_fill(0, count($pagedOwnerIds), '?'));
    $linkStmt = $pdo->prepare("
        SELECT l.owner_id, b.id, b.business_number, b.name, b.status
        FROM business_owner_links l
        INNER JOIN businesses b ON b.id = l.business_id
        WHERE l.owner_id IN ($inQ)
        ORDER BY b.business_number ASC
    ");
    $linkStmt->execute($pagedOwnerIds);
    foreach ($linkStmt->fetchAll() as $lRow) {
        $linksByOwnerId[(int)$lRow['owner_id']][] = $lRow;
    }
}

$totalOwnersCount = (int)$pdo->query("SELECT COUNT(*) FROM business_owners")->fetchColumn();
$googleOwnersCount = (int)$pdo->query("SELECT COUNT(*) FROM business_owners WHERE google_sub IS NOT NULL AND google_sub != ''")->fetchColumn();
$passwordOwnersCount = (int)$pdo->query("SELECT COUNT(*) FROM business_owners WHERE password_hash IS NOT NULL AND password_hash != ''")->fetchColumn();
$linkedOwnersCount = (int)$pdo->query("SELECT COUNT(DISTINCT owner_id) FROM business_owner_links")->fetchColumn();
$unlinkedOwnersCount = max(0, $totalOwnersCount - $linkedOwnersCount);

$userShowingFrom = $totalMatchingOwners === 0 ? 0 : ($userOffset + 1);
$userShowingTo = min($totalMatchingOwners, $userOffset + count($pagedOwners));

$buildUserPageUrl = static function (int $targetPage) use ($userSearch, $userAuthFilter, $usersPerPage, $searchQ, $statusFilter, $perPage, $sortCol, $sortDir): string {
    $qp = [
        'user_page' => $targetPage,
        'user_per_page' => $usersPerPage,
    ];
    if ($userSearch !== '') $qp['user_q'] = $userSearch;
    if ($userAuthFilter !== '') $qp['user_auth'] = $userAuthFilter;
    if ($searchQ !== '') $qp['q'] = $searchQ;
    if ($statusFilter !== '') $qp['status'] = $statusFilter;
    if ($perPage !== 30) $qp['per_page'] = $perPage;
    if ($sortCol !== 'number' || $sortDir !== 'asc') {
        $qp['sort'] = $sortCol;
        $qp['dir'] = $sortDir;
    }
    return '/admin/index.php?' . http_build_query($qp) . '#registered-users';
};

$buildUserFilterUrl = static function (string $targetAuth) use ($userSearch, $usersPerPage, $searchQ, $statusFilter, $perPage, $sortCol, $sortDir): string {
    $qp = [];
    if ($userSearch !== '') $qp['user_q'] = $userSearch;
    if ($targetAuth !== '') $qp['user_auth'] = $targetAuth;
    if ($usersPerPage !== 30) $qp['user_per_page'] = $usersPerPage;
    if ($searchQ !== '') $qp['q'] = $searchQ;
    if ($statusFilter !== '') $qp['status'] = $statusFilter;
    if ($perPage !== 30) $qp['per_page'] = $perPage;
    if ($sortCol !== 'number' || $sortDir !== 'asc') {
        $qp['sort'] = $sortCol;
        $qp['dir'] = $sortDir;
    }
    return '/admin/index.php' . ($qp ? ('?' . http_build_query($qp)) : '') . '#registered-users';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Admin Business Management &amp; Vetting Triage — Busherian Biasharas</title>
<?= bbiz_head_meta_tags('Admin Console — Busherian Biasharas', 'Busherian Biasharas — Verified Alumni Business Directory of the Alliances (AHS & AGHS).', '/admin/index.php') ?>
  <link rel="stylesheet" href="/assets/css/app.css?v=<?= urlencode(bbiz_app_version()) ?>">
</head>
<body>
<?php if (\BusherianBiasharas\Services\PreprodSandbox::isPreprod()): ?>
  <div style="background:#FEF3C7;border-bottom:1px solid #F59E0B;color:#92400E;text-align:center;padding:0.45rem 1rem;font-size:0.84rem;font-weight:700;">
    🧪 PREVIEW ENVIRONMENT (preview.busherianbiasharas.com) &bull; Isolated SQLite &bull; Outbound Emails Simulated &bull; <a href="https://www.busherianbiasharas.com/admin/" style="color:#92400E;text-decoration:underline;">Switch to Live Production &rarr;</a>
  </div>
<?php endif; ?>
  <header class="site-header">
    <div class="header-inner">
      <a href="/" class="brand-group">
        <div class="brand-crest">BB</div>
        <div>
          <h1 class="brand-title">Busherian Biasharas — Admin Management Console</h1>
          <p class="brand-subtitle">Edit, Unpublish, or Delete Listings &amp; Triage One-Time Vetting Queue</p>
        </div>
      </a>
      <nav class="header-actions">
        <a href="/admin/add-business.php" class="btn btn-gold">+ Direct Add Business</a>
        <?php if (\BusherianBiasharas\Services\PreprodSandbox::isPreprod()): ?>
          <a href="/admin/sandbox.php" class="btn btn-outline-light">🛠️ Sandbox &amp; Outbox</a>
        <?php else: ?>
          <a href="<?= htmlspecialchars(\BusherianBiasharas\Services\PreprodSandbox::generateProdToPreprodHandoffUrl('/admin/'), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline-light" target="_blank" rel="noopener">🧪 Preview Environment</a>
        <?php endif; ?>
        <a href="/admin/metrics.php" class="btn btn-outline-light">📊 Usage Metrics</a>
        <form method="POST" action="/admin/index.php" style="margin:0;display:inline;">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokens['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="admin_action" value="revoke_all_admin_sessions">
          <button type="submit" data-testid="admin-revoke-all-sessions-btn" class="btn btn-outline-light" style="cursor:pointer;" title="Immediately sign out every active Administrator session across all browsers">Revoke All Admin Sessions</button>
        </form>
        <form method="POST" action="/admin/login.php" style="margin:0;display:inline;">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokens['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="action" value="logout">
          <button type="submit" data-testid="admin-logout-btn" class="btn btn-outline-light" style="cursor:pointer;">Sign Out</button>
        </form>
        <a href="/" class="btn btn-outline-light">&larr; Public Directory</a>
      </nav>
    </div>
  </header>

  <main style="max-width:1320px;margin:1.75rem auto;padding:0 1.25rem;">

    <?php if ($flashMsg !== ''): ?>
      <div data-testid="admin-flash-msg" style="background:#ECFDF5;border:2px solid #059669;border-radius:12px;padding:1rem 1.25rem;margin-bottom:1.25rem;color:#065F46;font-weight:600;">
        ✓ <?= htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8') ?>
      </div>
    <?php endif; ?>

    <?php if ($flashErr !== ''): ?>
      <div data-testid="admin-flash-err" style="background:#FEF2F2;border:2px solid #DC2626;border-radius:12px;padding:1rem 1.25rem;margin-bottom:1.25rem;color:#991B1B;font-weight:600;">
        ⚠️ <?= htmlspecialchars($flashErr, ENT_QUOTES, 'UTF-8') ?>
      </div>
    <?php endif; ?>

    <!-- QUICK JUMP NAVIGATION BAR -->
    <div style="display:flex;gap:0.75rem;align-items:center;flex-wrap:wrap;margin-bottom:1.25rem;padding:0.6rem 0.85rem;background:#F9FAFB;border:1px solid #E5E7EB;border-radius:8px;font-size:0.83rem;color:#4B5563;">
      <strong style="color:#114B3E;">Jump to:</strong>
      <a href="#vetting-queue" style="color:#7B1113;text-decoration:none;font-weight:600;">📋 Vetting Queue (<?= count($pendingRows) ?>)</a>
      <span style="color:#D1D5DB;">•</span>
      <a href="#manage-businesses" style="color:#114B3E;text-decoration:none;font-weight:600;">🏢 Business Records (<?= $totalMatchingBusinesses ?>)</a>
      <span style="color:#D1D5DB;">•</span>
      <a href="#registered-users" style="color:#1D4ED8;text-decoration:none;font-weight:600;">👥 Registered Users (<?= $totalOwnersCount ?>)</a>
      <?php if (!empty($takedownQueueRows)): ?>
        <span style="color:#D1D5DB;">•</span>
        <a href="#takedown-queue" style="color:#DC2626;text-decoration:none;font-weight:600;">🔒 Takedowns (<?= count($takedownQueueRows) ?>)</a>
      <?php endif; ?>
    </div>

    <div data-testid="admin-cron-health-banner" style="background:<?= $cronHealth['healthy'] ? '#ECFDF5' : '#FFFBEB' ?>;border:1px solid <?= $cronHealth['healthy'] ? '#A7F3D0' : '#FCD34D' ?>;border-radius:10px;padding:0.75rem 1rem;margin-bottom:1rem;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.75rem;font-size:0.84rem;">
      <div>
        <?php if ($cronHealth['healthy']): ?>
          <strong style="color:#065F46;">✓ Scheduled DPA Retention Cron Healthy:</strong>
          <span style="color:#374151;">Last run <code><?= htmlspecialchars((string)$cronHealth['last_run_utc'], ENT_QUOTES, 'UTF-8') ?> UTC</code> (<?= htmlspecialchars((string)$cronHealth['age_hours'], ENT_QUOTES, 'UTF-8') ?>h ago).</span>
        <?php elseif ($cronHealth['status'] === 'never_run'): ?>
          <strong style="color:#92400E;">⚠️ Scheduled DPA Retention Cron Not Yet Recorded:</strong>
          <span style="color:#78350F;">Schedule <code>php bin/purge-dpa-retention.php</code> daily in cPanel Cron Jobs so automated 30-day storage-limitation sweeps run even when no admin signs in.</span>
        <?php else: ?>
          <strong style="color:#92400E;">⚠️ Scheduled DPA Retention Cron Stale (&gt; <?= (int)$cronHealth['stale_after_hours'] ?>h):</strong>
          <span style="color:#78350F;">Last heartbeat: <code><?= htmlspecialchars((string)($cronHealth['last_run_utc'] ?? 'unknown'), ENT_QUOTES, 'UTF-8') ?> UTC</code>. Verify <code>php bin/purge-dpa-retention.php</code> in cPanel Cron Jobs.</span>
        <?php endif; ?>
        <?php if ($unmappedCategoryCount > 0): ?>
          &nbsp;•&nbsp;<a href="/admin/index.php?status=unmapped_category#manage-businesses" style="color:#B45309;text-decoration:none;"><strong style="color:#B45309;">⚠️ <?= $unmappedCategoryCount ?> approved business(es) have unmapped categories (hidden from directory)</strong></a>
        <?php endif; ?>
        <?php if ($smtpHealthStatus === 'critical'): ?>
          &nbsp;•&nbsp;<a href="#smtp-config" style="color:#DC2626;text-decoration:none;"><strong style="color:#DC2626;">🚨 Outbound SMTP Relay Error: <?= htmlspecialchars($smtpHealthError !== '' ? $smtpHealthError : 'Connection or TLS failure') ?></strong></a>
        <?php endif; ?>
        <?php if ($retryableOutboxCount > 0): ?>
          &nbsp;•&nbsp;<strong style="color:#991B1B;"><?= $retryableOutboxCount ?> queued/failed email(s) awaiting retry</strong> (<code>php bin/process-email-outbox.php</code>)
        <?php endif; ?>
        <?php if ($pendingMediaDeletionsCount > 0): ?>
          &nbsp;•&nbsp;<strong style="color:#991B1B;"><?= $pendingMediaDeletionsCount ?> DPA media erasure obligation(s) queued</strong> (<code>pending_media_deletions</code>)
        <?php endif; ?>
      </div>
      <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
        <?php if ($retryableOutboxCount > 0): ?>
          <form method="POST" action="/admin/index.php" style="margin:0;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokens['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="admin_action" value="retry_outbox">
            <button type="submit" class="btn btn-outline" style="padding:0.35rem 0.75rem;font-size:0.78rem;">🔄 Retry Outbox Now (<?= $retryableOutboxCount ?>)</button>
          </form>
        <?php endif; ?>
        <?php if ($pendingMediaDeletionsCount > 0): ?>
          <form method="POST" action="/admin/index.php" style="margin:0;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokens['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="admin_action" value="retry_media_deletions">
            <button type="submit" class="btn btn-outline" style="padding:0.35rem 0.75rem;font-size:0.78rem;">🧹 Drain Media Erasures (<?= $pendingMediaDeletionsCount ?>)</button>
          </form>
        <?php endif; ?>
      </div>
    </div>

    <div class="vetting-privacy-banner" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;">
      <div>
        <strong style="color:#114B3E;">🔒 Vetting Data Disposal Audit Status:</strong>
        <span>Published Businesses: <strong data-testid="admin-approved-count"><?= $approvedCount ?></strong></span> •
        <span>Retained Vetting Rows for Reviewed Businesses: <strong data-testid="admin-leaked-vetting-count"><?= $leakedVettingCount ?> (Always 0)</strong></span>
      </div>
      <span class="badge-verified">DPA Storage Limitation Enforced</span>
    </div>

    <!-- SMTP RELAY CONFIGURATION & TEST DISPATCH BOX -->
    <?php
      $effectiveSmtpHost = \BusherianBiasharas\Services\Mailer::resolveEffectiveSmtpHost(Database::env('SMTP_HOST', Database::getSetting($pdo, 'SMTP_HOST', '')));
      $configuredSmtpHost = Database::env('SMTP_HOST', Database::getSetting($pdo, 'SMTP_HOST', ''));
      $smtpUser = Database::env('SMTP_USER', Database::env('SMTP_USERNAME', ''));
      $smtpPort = Database::env('SMTP_PORT', '465');
      $adminEmail = Database::env('ADMIN_EMAIL', 'admin@busherianbiasharas.com');
    ?>
    <section id="smtp-config" style="background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:1rem 1.25rem;margin-bottom:1.5rem;">
      <details>
        <summary style="cursor:pointer;font-weight:800;color:#114B3E;font-size:0.92rem;">
          📧 Outbound SMTP Relay &amp; Delivery Diagnostics <span class="badge-verified" style="margin-left:0.5rem;">✓ Active Relay: <?= htmlspecialchars($effectiveSmtpHost, ENT_QUOTES, 'UTF-8') ?>:<?= htmlspecialchars((string)$smtpPort, ENT_QUOTES, 'UTF-8') ?></span>
        </summary>
        <div style="margin-top:0.85rem;font-size:0.82rem;color:#4B5563;">
          <p style="margin:0 0 0.6rem 0;">
            Outbound email is authenticated over encrypted TLS/SSL via <strong><?= htmlspecialchars($effectiveSmtpHost, ENT_QUOTES, 'UTF-8') ?>:<?= htmlspecialchars((string)$smtpPort, ENT_QUOTES, 'UTF-8') ?></strong> (User: <code><?= htmlspecialchars($smtpUser, ENT_QUOTES, 'UTF-8') ?></code>). Send a one-time test email below to verify live delivery into your inbox.
          </p>
          <form method="POST" action="/admin/index.php" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:0.65rem;align-items:end;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokens['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="admin_action" value="test_smtp_relay">
            <div>
              <label style="font-weight:700;display:block;margin-bottom:0.2rem;">Send Live Test Email To:</label>
              <input type="email" name="test_recipient" class="input-control" value="<?= htmlspecialchars($adminEmail, ENT_QUOTES, 'UTF-8') ?>" placeholder="admin@busherianbiasharas.com" required>
            </div>
            <div>
              <button type="submit" class="btn btn-gold" style="width:100%;justify-content:center;">🚀 Dispatch Test Email Now</button>
            </div>
          </form>
        </div>
      </details>
    </section>

    <!-- GOOGLE SSO CONFIGURATION BOX -->
    <?php
      $savedGoogleClientId = OwnerAuth::getGoogleClientId($pdo);
      $savedGoogleSecret = OwnerAuth::getGoogleClientSecret($pdo);
      $callbackUrl = rtrim(Database::env('APP_URL', 'https://www.busherianbiasharas.com'), '/') . '/owner/google-callback.php';
    ?>
    <section id="google-sso-config" style="background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:1rem 1.25rem;margin-bottom:1.5rem;">
      <details>
        <summary style="cursor:pointer;font-weight:800;color:#114B3E;font-size:0.92rem;">
          🌐 Owner Google SSO Configuration <?= $savedGoogleClientId !== '' ? '<span class="badge-verified" style="margin-left:0.5rem;">✓ Active</span>' : '<span style="font-size:0.78rem;color:#6B7280;font-weight:600;margin-left:0.5rem;">(Optional — Click to configure Google OAuth Client ID &amp; Secret)</span>' ?>
        </summary>
        <div style="margin-top:0.85rem;font-size:0.82rem;color:#4B5563;">
          <p style="margin:0 0 0.6rem 0;">
            To enable the <strong>Continue with Google (SSO)</strong> button on <code>/owner/login.php</code>, create a Web Application OAuth Client in <a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener noreferrer" style="color:#7B1113;font-weight:700;">Google Cloud Console &rarr; Credentials</a> with Authorized Redirect URI:
            <code style="background:#F3F4F6;padding:0.15rem 0.4rem;border-radius:4px;user-select:all;"><?= htmlspecialchars($callbackUrl, ENT_QUOTES, 'UTF-8') ?></code>
          </p>
          <form method="POST" action="/admin/index.php" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:0.65rem;align-items:end;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokens['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="admin_action" value="save_google_sso">
            <div>
              <label style="font-weight:700;display:block;margin-bottom:0.2rem;">Google Client ID</label>
              <input type="text" name="google_client_id" class="input-control" value="<?= htmlspecialchars($savedGoogleClientId, ENT_QUOTES, 'UTF-8') ?>" placeholder="xxxx.apps.googleusercontent.com">
            </div>
            <div>
              <label style="font-weight:700;display:block;margin-bottom:0.2rem;">Google Client Secret</label>
              <input type="password" name="google_client_secret" class="input-control" value="<?= htmlspecialchars($savedGoogleSecret, ENT_QUOTES, 'UTF-8') ?>" placeholder="GOCSPX-...">
            </div>
            <div>
              <button type="submit" class="btn btn-green" style="width:100%;justify-content:center;">💾 Save Google SSO Settings</button>
            </div>
          </form>
        </div>
      </details>
    </section>

    <!-- QUICK DIRECT-ADD KNOWN BUSHERIAN BUSINESS FROM URL (BYPASSES VETTING QUEUE) -->
    <section class="autofill-box" style="margin-bottom:2rem;">
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.75rem;margin-bottom:0.5rem;">
        <div>
          <h2 style="margin:0;font-size:1.08rem;color:#7B1113;">⚡ Direct-Add Known Busherian Business (Skip Verification Process)</h2>
          <p style="margin:0.2rem 0 0 0;font-size:0.83rem;color:#4B5563;">
            Already know the business is Busherian? Paste its website URL below to auto-extract its details and publish straight to the directory, or add manually if it has no website.
          </p>
        </div>
        <a href="/admin/add-business.php" class="btn btn-outline" style="font-size:0.82rem;">+ Add Manually (No Website)</a>
      </div>
      <form method="GET" action="/admin/add-business.php" style="display:flex;gap:0.6rem;flex-wrap:wrap;align-items:center;">
        <input type="url" name="url" class="input-control" style="flex:1;min-width:240px;" placeholder="https://www.knownbusherianbusiness.co.ke" required>
        <select name="school" class="select-control" style="width:auto;">
          <option value="AHS">AHS</option>
          <option value="AGHS">AGHS</option>
          <option value="BOTH">AHS &amp; AGHS</option>
        </select>
        <button type="submit" class="btn btn-crimson">✨ Fetch from URL &amp; Review</button>
      </form>
    </section>

    <!-- SECTION 0: TAKEDOWN / PRIVACY REVIEW QUEUE (#168) -->
    <section id="takedown-queue" data-testid="admin-takedown-queue" style="margin-bottom:2rem;">
      <h2 style="color:#991B1B;margin-bottom:0.75rem;">Takedown &amp; Privacy Review Queue (<?= count($takedownQueueRows) ?>)</h2>
      <?php if (empty($takedownQueueRows)): ?>
        <div style="background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:1rem 1.25rem;color:#6B7280;font-size:0.88rem;">
          No unverified takedown or privacy review requests awaiting triage.
        </div>
      <?php else: ?>
        <div style="display:grid;gap:0.85rem;">
          <?php foreach ($takedownQueueRows as $tr):
              $reqId = (int)$tr['id'];
          ?>
            <div data-testid="admin-takedown-row" data-request-id="<?= $reqId ?>" style="background:#FFFBEB;border:1px solid #F59E0B;border-radius:12px;padding:1.1rem 1.25rem;">
              <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:1rem;">
                <div>
                  <div style="font-weight:800;color:#7B1113;font-size:0.98rem;">
                    Request #<?= $reqId ?> — #<?= (int)$tr['business_number'] ?> <?= htmlspecialchars((string)$tr['business_name'], ENT_QUOTES, 'UTF-8') ?>
                    <span style="font-size:0.75rem;background:#FEF3C7;color:#92400E;padding:0.15rem 0.5rem;border-radius:999px;margin-left:0.35rem;">
                      <?= htmlspecialchars((string)$tr['status'], ENT_QUOTES, 'UTF-8') ?>
                    </span>
                  </div>
                  <div style="font-size:0.83rem;color:#374151;margin-top:0.25rem;">
                    Requester: <strong><?= htmlspecialchars((string)$tr['requester_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                    (<?= htmlspecialchars((string)$tr['requester_email'], ENT_QUOTES, 'UTF-8') ?>) • Submitted <?= htmlspecialchars((string)$tr['created_at'], ENT_QUOTES, 'UTF-8') ?>
                  </div>
                  <p style="margin:0.45rem 0 0 0;font-size:0.86rem;color:#111827;background:#fff;border:1px solid #FDE68A;border-radius:8px;padding:0.55rem 0.75rem;">
                    <?= nl2br(htmlspecialchars((string)$tr['reason'], ENT_QUOTES, 'UTF-8')) ?>
                  </p>
                </div>
                <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
                  <form method="POST" action="/admin/index.php" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokens['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="admin_action" value="resolve_takedown">
                    <input type="hidden" name="request_id" value="<?= $reqId ?>">
                    <input type="hidden" name="decision" value="quarantine">
                    <button type="submit" data-testid="admin-takedown-quarantine-btn" class="btn btn-crimson" style="font-size:0.8rem;">⏸️ Quarantine Listing</button>
                  </form>
                  <form method="POST" action="/admin/index.php" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokens['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="admin_action" value="resolve_takedown">
                    <input type="hidden" name="request_id" value="<?= $reqId ?>">
                    <input type="hidden" name="decision" value="dismiss">
                    <button type="submit" data-testid="admin-takedown-dismiss-btn" class="btn btn-outline" style="font-size:0.8rem;">✕ Dismiss Request</button>
                  </form>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <!-- SECTION 1: PENDING VETTING QUEUE -->
    <section id="vetting-queue" data-testid="admin-pending-queue" style="margin-bottom:2.25rem;">
      <h2 style="color:#7B1113;margin-bottom:0.75rem;">1. Pending Vetting Queue (<?= count($pendingRows) ?>)</h2>
      <?php if (empty($pendingRows)): ?>
        <div style="background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:1.25rem;color:#6B7280;font-size:0.9rem;">
          No pending submissions waiting in the vetting queue.
        </div>
      <?php else: ?>
        <div style="display:grid;gap:1rem;">
          <?php foreach ($pendingRows as $row):
              $bizId = (int)$row['id'];
          ?>
            <div data-testid="admin-pending-card" data-business-id="<?= $bizId ?>" style="background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:1.25rem;box-shadow:0 2px 6px rgba(0,0,0,0.04);">
              <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:1rem;">
                <div>
                  <h3 style="margin:0 0 0.25rem 0;"><?= htmlspecialchars((string)$row['name'], ENT_QUOTES, 'UTF-8') ?></h3>
                  <div style="font-size:0.84rem;color:#7B1113;font-weight:700;">
                    <?php if (!empty($row['sector_name']) && !empty($row['specialty_name'])): ?>
                      <?= htmlspecialchars((string)$row['sector_name'], ENT_QUOTES, 'UTF-8') ?> &rarr;
                      <?= htmlspecialchars((string)$row['specialty_name'], ENT_QUOTES, 'UTF-8') ?>
                    <?php else: ?>
                      <span style="color:#DC2626;background:#FEF2F2;border:1px solid #FECACA;border-radius:4px;padding:0.1rem 0.35rem;font-size:0.76rem;">⚠️ Unmapped Category</span>
                    <?php endif; ?>
                  </div>
                  <p style="margin:0.4rem 0;font-size:0.88rem;color:#4B5563;"><?= htmlspecialchars((string)$row['tagline'], ENT_QUOTES, 'UTF-8') ?></p>
                </div>
                <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
                  <a href="/admin/edit-business.php?id=<?= $bizId ?>" class="btn btn-outline">✏️ Edit</a>
                  <form method="POST" action="/admin/index.php" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokens['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="business_id" value="<?= $bizId ?>">
                    <input type="hidden" name="admin_action" value="approve">
                    <button type="submit" data-testid="admin-approve-btn" class="btn btn-green">✓ Approve &amp; Purge Vetting</button>
                  </form>
                  <form method="POST" action="/admin/index.php" style="display:inline;" onsubmit="return confirm('Reject this submission and purge its vetting record?');">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokens['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="business_id" value="<?= $bizId ?>">
                    <input type="hidden" name="admin_action" value="reject">
                    <button type="submit" data-testid="admin-reject-btn" class="btn btn-crimson">✕ Reject &amp; Purge</button>
                  </form>
                </div>
              </div>

              <?php
                $subName = trim((string)($row['submitter_name'] ?? ''));
                $subEmail = trim((string)($row['submitter_email'] ?? '')) ?: trim((string)($row['owner_email'] ?? '')) ?: trim((string)($row['email_public'] ?? ''));
                $subPhone = trim((string)($row['submitter_phone'] ?? '')) ?: trim((string)($row['phone_primary'] ?? '')) ?: trim((string)($row['whatsapp_number'] ?? ''));
                $waDigits = preg_replace('/\D+/', '', $subPhone);
                if (str_starts_with($waDigits, '0') && strlen($waDigits) === 10) {
                    $waDigits = '254' . substr($waDigits, 1);
                }
              ?>
              <div style="margin-top:0.85rem;background:#FFFBEB;border:1px solid #FDE68A;border-radius:8px;padding:0.8rem 0.95rem;font-size:0.85rem;">
                <div style="font-weight:800;color:#92400E;margin-bottom:0.35rem;">
                  👤 Person Requesting Review (Submitter Contact Details):
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:1.1rem;align-items:center;color:#1F2937;">
                  <span>
                    Name: <strong><?= htmlspecialchars($subName !== '' ? $subName : 'Not provided', ENT_QUOTES, 'UTF-8') ?></strong>
                  </span>
                  <span>
                    Email:
                    <?php if ($subEmail !== ''): ?>
                      <a href="mailto:<?= htmlspecialchars($subEmail, ENT_QUOTES, 'UTF-8') ?>" style="color:#7B1113;font-weight:700;text-decoration:underline;">
                        ✉️ <?= htmlspecialchars($subEmail, ENT_QUOTES, 'UTF-8') ?>
                      </a>
                    <?php else: ?>
                      <strong>Not provided</strong>
                    <?php endif; ?>
                  </span>
                  <span>
                    Phone:
                    <?php if ($subPhone !== ''): ?>
                      <a href="tel:<?= htmlspecialchars($subPhone, ENT_QUOTES, 'UTF-8') ?>" style="color:#114B3E;font-weight:700;text-decoration:underline;">
                        📞 <?= htmlspecialchars($subPhone, ENT_QUOTES, 'UTF-8') ?>
                      </a>
                      <?php if ($waDigits !== ''): ?>
                        &nbsp;<a href="https://wa.me/<?= htmlspecialchars($waDigits, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" style="display:inline-block;background:#DCFCE7;color:#065F46;border:1px solid #86EFAC;border-radius:6px;padding:0.1rem 0.45rem;font-size:0.76rem;font-weight:700;text-decoration:none;">💬 WhatsApp</a>
                      <?php endif; ?>
                    <?php else: ?>
                      <strong>Not provided</strong>
                    <?php endif; ?>
                  </span>
                </div>
              </div>

              <div style="margin-top:0.6rem;background:#F0FDF4;border:1px solid #BBF7D0;border-radius:8px;padding:0.75rem 0.95rem;font-size:0.83rem;">
                <strong style="color:#114B3E;">🎓 Temporary Vetting Credentials (Permanently deleted on Approve/Reject):</strong><br>
                School: <strong><?= htmlspecialchars((string)($row['school_code'] ?? $row['school_badge']), ENT_QUOTES, 'UTF-8') ?></strong> |
                House: <strong><?= htmlspecialchars((string)($row['house_name'] ?? 'Purged'), ENT_QUOTES, 'UTF-8') ?></strong> |
                Year Left: <strong><?= htmlspecialchars((string)($row['year_left'] ?? 'Purged'), ENT_QUOTES, 'UTF-8') ?></strong> |
                School Number: <strong><?= htmlspecialchars((string)($row['school_number'] ?: 'Optional / Not provided'), ENT_QUOTES, 'UTF-8') ?></strong>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <!-- SECTION 2: MANAGE EXISTING / PUBLISHED BUSINESSES (EDIT, UNPUBLISH, DELETE) -->
    <?php
      $allowedPerPage = [25, 50, 100];
      $perPage = isset($_GET['per_page']) && in_array((int)$_GET['per_page'], $allowedPerPage, true)
          ? (int)$_GET['per_page']
          : 25;
      $totalMatchingBusinesses = count($allBusinesses);
      $totalPages = max(1, (int)ceil($totalMatchingBusinesses / $perPage));
      $currentPage = isset($_GET['page']) ? max(1, min($totalPages, (int)$_GET['page'])) : 1;
      $pageOffset = ($currentPage - 1) * $perPage;
      $pagedBusinesses = array_slice($allBusinesses, $pageOffset, $perPage);
      $showingFrom = $totalMatchingBusinesses === 0 ? 0 : ($pageOffset + 1);
      $showingTo = min($totalMatchingBusinesses, $pageOffset + count($pagedBusinesses));

      $buildAdminPageUrl = static function (int $targetPage) use ($searchQ, $statusFilter, $perPage, $sortCol, $sortDir): string {
          $qp = ['per_page' => $perPage, 'page' => $targetPage];
          if ($searchQ !== '') {
              $qp['q'] = $searchQ;
          }
          if ($statusFilter !== '') {
              $qp['status'] = $statusFilter;
          }
          if ($sortCol !== 'number' || $sortDir !== 'asc') {
              $qp['sort'] = $sortCol;
              $qp['dir'] = $sortDir;
          }
          return '/admin/index.php?' . http_build_query($qp) . '#manage-businesses';
      };

      $buildSortUrl = static function (string $col, string $dir) use ($searchQ, $statusFilter, $perPage): string {
          $qp = ['per_page' => $perPage, 'page' => 1, 'sort' => $col, 'dir' => $dir];
          if ($searchQ !== '') {
              $qp['q'] = $searchQ;
          }
          if ($statusFilter !== '') {
              $qp['status'] = $statusFilter;
          }
          return '/admin/index.php?' . http_build_query($qp) . '#manage-businesses';
      };

      $renderSortHeader = static function (string $col, string $label, string $align = 'left') use ($sortCol, $sortDir, $buildSortUrl): void {
          $isSorted = ($sortCol === $col);
          $ascActive = $isSorted && $sortDir === 'asc';
          $descActive = $isSorted && $sortDir === 'desc';
          ?>
          <th style="padding:0.65rem 0.7rem;text-align:<?= $align ?>;white-space:nowrap;">
            <div style="display:inline-flex;align-items:center;gap:0.45rem;<?= $align === 'right' ? 'justify-content:flex-end;' : '' ?>">
              <span><?= $label ?></span>
              <span style="display:inline-flex;flex-direction:column;gap:1px;vertical-align:middle;line-height:1;" aria-label="Sort by <?= htmlspecialchars(strip_tags($label), ENT_QUOTES, 'UTF-8') ?>">
                <a href="<?= $buildSortUrl($col, 'asc') ?>" 
                   title="Sort <?= htmlspecialchars(strip_tags($label), ENT_QUOTES, 'UTF-8') ?> ascending"
                   aria-label="Sort <?= htmlspecialchars(strip_tags($label), ENT_QUOTES, 'UTF-8') ?> ascending"
                   data-testid="sort-<?= $col ?>-asc"
                   style="color:<?= $ascActive ? '#114B3E' : '#9CA3AF' ?>;font-size:0.7rem;text-decoration:none;display:block;line-height:0.7;padding:1px 2px;font-weight:<?= $ascActive ? '900' : 'normal' ?>;"
                   onmouseover="this.style.color='#114B3E'"
                   onmouseout="this.style.color='<?= $ascActive ? '#114B3E' : '#9CA3AF' ?>'">&#9650;</a>
                <a href="<?= $buildSortUrl($col, 'desc') ?>" 
                   title="Sort <?= htmlspecialchars(strip_tags($label), ENT_QUOTES, 'UTF-8') ?> descending"
                   aria-label="Sort <?= htmlspecialchars(strip_tags($label), ENT_QUOTES, 'UTF-8') ?> descending"
                   data-testid="sort-<?= $col ?>-desc"
                   style="color:<?= $descActive ? '#114B3E' : '#9CA3AF' ?>;font-size:0.7rem;text-decoration:none;display:block;line-height:0.7;padding:1px 2px;font-weight:<?= $descActive ? '900' : 'normal' ?>;"
                   onmouseover="this.style.color='#114B3E'"
                   onmouseout="this.style.color='<?= $descActive ? '#114B3E' : '#9CA3AF' ?>'">&#9660;</a>
              </span>
            </div>
          </th>
          <?php
      };
    ?>
    <section id="manage-businesses">
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;margin-bottom:0.85rem;">
        <div>
          <h2 style="color:#114B3E;margin:0;">2. Manage Existing Business Records (<?= $totalMatchingBusinesses ?>)</h2>
          <div style="font-size:0.8rem;color:#6B7280;margin-top:0.2rem;">
            Showing <strong><?= $showingFrom ?>&ndash;<?= $showingTo ?></strong> of <strong><?= $totalMatchingBusinesses ?></strong> business <?= $totalMatchingBusinesses === 1 ? 'record' : 'records' ?>
          </div>
        </div>
        <form method="GET" action="/admin/index.php#manage-businesses" style="display:flex;gap:0.5rem;flex-wrap:wrap;align-items:center;">
          <?php if ($sortCol !== 'number' || $sortDir !== 'asc'): ?>
            <input type="hidden" name="sort" value="<?= htmlspecialchars($sortCol, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="dir" value="<?= htmlspecialchars($sortDir, ENT_QUOTES, 'UTF-8') ?>">
          <?php endif; ?>
          <input type="search" name="q" value="<?= htmlspecialchars($searchQ, ENT_QUOTES, 'UTF-8') ?>" class="input-control" style="width:230px;" placeholder="Filter by name, URL, or city...">
          <select name="status" class="select-control" style="width:auto;">
            <option value="">All Statuses</option>
            <option value="approved" <?= $statusFilter === 'approved' ? 'selected' : '' ?>>Approved (Live)</option>
            <?php if ($unmappedCategoryCount > 0): ?>
              <option value="unmapped_category" <?= $statusFilter === 'unmapped_category' ? 'selected' : '' ?> style="color:#DC2626;font-weight:700;">⚠️ Unmapped Category (<?= $unmappedCategoryCount ?>)</option>
            <?php endif; ?>
            <option value="quarantined_dpa" <?= $statusFilter === 'quarantined_dpa' ? 'selected' : '' ?>>Unpublished / Quarantined</option>
            <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
            <option value="rejected" <?= $statusFilter === 'rejected' ? 'selected' : '' ?>>Rejected</option>
          </select>
          <label for="admin-per-page" style="font-size:0.8rem;font-weight:700;color:#374151;">Show:</label>
          <select id="admin-per-page" name="per_page" class="select-control" style="width:auto;" aria-label="Records per page" onchange="this.form.submit()">
            <?php foreach ($allowedPerPage as $sizeOpt): ?>
              <option value="<?= $sizeOpt ?>" <?= $perPage === $sizeOpt ? 'selected' : '' ?>><?= $sizeOpt ?> per page</option>
            <?php endforeach; ?>
          </select>
          <button type="submit" class="btn btn-outline">Filter</button>
        </form>
      </div>

      <div style="background:#fff;border:1px solid #E5E7EB;border-radius:12px;overflow-x:auto;box-shadow:0 2px 6px rgba(0,0,0,0.04);">
        <table class="admin-biz-table">
          <thead>
            <tr style="background:#F9FAFB;border-bottom:1px solid #E5E7EB;text-align:left;">
              <?php $renderSortHeader('number', 'No. / ID'); ?>
              <?php $renderSortHeader('name', 'Business &amp; Website'); ?>
              <?php $renderSortHeader('category', 'Category'); ?>
              <?php $renderSortHeader('location', 'Location'); ?>
              <?php $renderSortHeader('status', 'Status'); ?>
              <th style="padding:0.65rem 0.7rem;text-align:right;white-space:nowrap;">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($pagedBusinesses)): ?>
              <tr>
                <td colspan="6" style="padding:1.5rem;text-align:center;color:#6B7280;">No matching business records found.</td>
              </tr>
            <?php endif; ?>
            <?php foreach ($pagedBusinesses as $b):
                $bid = (int)$b['id'];
                $st = (string)$b['status'];
            ?>
              <tr data-testid="admin-business-row" data-business-id="<?= $bid ?>" style="border-bottom:1px solid #F3F4F6;">
                <td class="admin-biz-id-col">
                  <div style="font-weight:800;color:#114B3E;font-size:0.9rem;">#<?= (int)$b['business_number'] ?></div>
                  <div style="font-family:monospace;font-size:0.7rem;color:#6B7280;" title="Immutable unique business_id"><?= htmlspecialchars((string)($b['business_id'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                </td>
                <td class="admin-biz-name-col">
                  <div style="font-weight:800;color:#111827;"><?= htmlspecialchars((string)$b['name'], ENT_QUOTES, 'UTF-8') ?></div>
                  <?php if (!empty($b['website_url'])): ?>
                    <a href="<?= htmlspecialchars((string)$b['website_url'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" style="font-size:0.76rem;color:#7B1113;overflow-wrap:anywhere;">
                      <?= htmlspecialchars((string)$b['website_url'], ENT_QUOTES, 'UTF-8') ?> &nearr;
                    </a>
                  <?php endif; ?>
                  <?php
                    $linkedOwners = OwnerAuth::getOwnersForBusiness($pdo, $bid);
                    $boundOwnerEmail = !empty($linkedOwners[0]['email'])
                        ? (string)$linkedOwners[0]['email']
                        : (string)($b['owner_email'] ?? '');
                    $claimUrl = OwnerAuth::generateClaimInviteUrl($bid, null, $boundOwnerEmail ?: null);
                  ?>
                  <div style="margin-top:0.2rem;font-size:0.73rem;color:#065F46;overflow-wrap:anywhere;">
                    <?php if (!empty($linkedOwners)): ?>
                      👤 Linked Owner: <strong><?= htmlspecialchars(implode(', ', array_column($linkedOwners, 'email')), ENT_QUOTES, 'UTF-8') ?></strong>
                    <?php elseif (!empty($b['owner_email'])): ?>
                      👤 Pre-Assigned Owner: <strong><?= htmlspecialchars((string)$b['owner_email'], ENT_QUOTES, 'UTF-8') ?></strong>
                    <?php else: ?>
                      <span style="color:#6B7280;">👤 Auto-links on exact listed email login or via DM Claim Link</span>
                    <?php endif; ?>
                  </div>
                </td>
                <td class="admin-biz-cat-col">
                  <?php if (!empty($b['sector_name']) && !empty($b['specialty_name'])): ?>
                    <div style="font-weight:600;color:#114B3E;"><?= htmlspecialchars((string)$b['sector_name'], ENT_QUOTES, 'UTF-8') ?></div>
                    <div style="font-size:0.76rem;color:#6B7280;"><?= htmlspecialchars((string)$b['specialty_name'], ENT_QUOTES, 'UTF-8') ?></div>
                  <?php else: ?>
                    <div style="font-weight:700;color:#DC2626;font-size:0.76rem;background:#FEF2F2;border:1px solid #FECACA;border-radius:6px;padding:0.2rem 0.45rem;display:inline-block;">
                      ⚠️ Unmapped Category
                    </div>
                    <div style="font-size:0.72rem;color:#991B1B;margin-top:0.2rem;">Hidden from directory until assigned</div>
                  <?php endif; ?>
                </td>
                <td class="admin-biz-loc-col">
                  <?= htmlspecialchars(trim($b['area_neighborhood'] . ', ' . $b['city_county'], ', '), ENT_QUOTES, 'UTF-8') ?>
                </td>
                <td class="admin-biz-status-col">
                  <span class="badge-verified" style="background:<?= $st === 'approved' ? '#ECFDF5' : '#FEF2F2' ?>;color:<?= $st === 'approved' ? '#059669' : '#DC2626' ?>;border-color:currentColor;">
                    <?= htmlspecialchars(strtoupper($st), ENT_QUOTES, 'UTF-8') ?>
                  </span>
                </td>
                <td class="admin-actions-cell">
                  <?php
                    $waPhoneDigits = preg_replace('/\D+/', '', (string)($b['whatsapp_number'] ?: ($b['phone_primary'] ?? ''))) ?? '';
                    $waAccessMsg = "Hi! Use this verified Owner Access Link to set your password and edit {$b['name']} on Busherian Biasharas anytime: {$claimUrl}";
                    $waShareHref = $waPhoneDigits !== ''
                        ? ('https://wa.me/' . $waPhoneDigits . '?text=' . rawurlencode($waAccessMsg))
                        : ('https://wa.me/?text=' . rawurlencode($waAccessMsg));
                  ?>
                  <div class="admin-actions-stack">
                    <div class="admin-actions-row">
                      <a href="<?= htmlspecialchars($waShareHref, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline admin-action-btn" style="color:#065F46;border-color:#059669;background:#ECFDF5;" title="Send 1-Click Set-Password &amp; Edit Link via WhatsApp">
                        💬 WhatsApp Link
                      </a>
                      <button type="button" data-copy-claim="<?= htmlspecialchars($claimUrl, ENT_QUOTES, 'UTF-8') ?>" data-biz-name="<?= htmlspecialchars((string)$b['name'], ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline admin-action-btn" style="color:#114B3E;border-color:#114B3E;" title="Copy 1-Click Owner Claim &amp; Password Setup Link">
                        🔗 Claim Link
                      </button>
                    </div>
                    <div class="admin-actions-row">
                      <a href="/admin/edit-business.php?id=<?= $bid ?>" class="btn btn-outline admin-action-btn">
                        ✏️ Edit
                      </a>
                      <?php if ($st === 'approved'): ?>
                        <form method="POST" action="/admin/index.php" onsubmit="return confirm('Unpublish / take down this business from the public directory?');">
                          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokens['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                          <input type="hidden" name="business_id" value="<?= $bid ?>">
                          <input type="hidden" name="admin_action" value="unpublish">
                          <button type="submit" class="btn btn-outline admin-action-btn" style="color:#D97706;border-color:#F59E0B;">
                            ⏸️ Take Down
                          </button>
                        </form>
                      <?php elseif ($st === 'quarantined_dpa'): ?>
                        <form method="POST" action="/admin/index.php">
                          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokens['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                          <input type="hidden" name="business_id" value="<?= $bid ?>">
                          <input type="hidden" name="admin_action" value="restore_quarantined">
                          <button type="submit" data-testid="admin-restore-quarantined-btn" class="btn btn-green admin-action-btn">
                            ✓ Restore
                          </button>
                        </form>
                      <?php else: ?>
                        <form method="POST" action="/admin/index.php">
                          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokens['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                          <input type="hidden" name="business_id" value="<?= $bid ?>">
                          <input type="hidden" name="admin_action" value="approve">
                          <button type="submit" class="btn btn-green admin-action-btn">
                            ✓ Republish
                          </button>
                        </form>
                      <?php endif; ?>

                      <button type="button" class="btn btn-crimson admin-action-btn"
                        title="Delete Listing"
                        aria-label="Delete Listing"
                        data-open-delete-modal="1"
                        data-delete-biz-id="<?= $bid ?>"
                        data-delete-biz-name="<?= htmlspecialchars((string)$b['name'], ENT_QUOTES, 'UTF-8') ?>"
                        data-delete-action-url="/admin/index.php">
                        🗑️ Delete
                      </button>
                    </div>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <nav id="admin-pagination" aria-label="Admin Business Records Pagination" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.75rem;margin-top:0.95rem;background:#fff;border:1px solid #E5E7EB;border-radius:10px;padding:0.65rem 1rem;">
        <div style="font-size:0.82rem;color:#4B5563;">
          Page <strong><?= $currentPage ?></strong> of <strong><?= $totalPages ?></strong>
          <span style="color:#9CA3AF;">•</span>
          Showing <strong><?= $showingFrom ?>&ndash;<?= $showingTo ?></strong> of <strong><?= $totalMatchingBusinesses ?></strong>
        </div>
        <div style="display:flex;gap:0.35rem;align-items:center;flex-wrap:wrap;">
          <?php if ($currentPage > 1): ?>
            <a href="<?= htmlspecialchars($buildAdminPageUrl($currentPage - 1), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline" style="padding:0.3rem 0.65rem;font-size:0.8rem;">&larr; Prev</a>
          <?php else: ?>
            <span class="btn btn-outline" style="padding:0.3rem 0.65rem;font-size:0.8rem;opacity:0.45;pointer-events:none;">&larr; Prev</span>
          <?php endif; ?>

          <?php for ($p = 1; $p <= $totalPages; $p++):
              if ($totalPages > 7 && $p !== 1 && $p !== $totalPages && abs($p - $currentPage) > 2) {
                  if ($p === 2 || $p === $totalPages - 1) {
                      echo '<span style="padding:0 0.25rem;color:#9CA3AF;">&hellip;</span>';
                  }
                  continue;
              }
          ?>
            <?php if ($p === $currentPage): ?>
              <span aria-current="page" class="btn btn-green" style="padding:0.3rem 0.65rem;font-size:0.8rem;"><?= $p ?></span>
            <?php else: ?>
              <a href="<?= htmlspecialchars($buildAdminPageUrl($p), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline" style="padding:0.3rem 0.65rem;font-size:0.8rem;"><?= $p ?></a>
            <?php endif; ?>
          <?php endfor; ?>

          <?php if ($currentPage < $totalPages): ?>
            <a href="<?= htmlspecialchars($buildAdminPageUrl($currentPage + 1), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline" style="padding:0.3rem 0.65rem;font-size:0.8rem;">Next &rarr;</a>
          <?php else: ?>
            <span class="btn btn-outline" style="padding:0.3rem 0.65rem;font-size:0.8rem;opacity:0.45;pointer-events:none;">Next &rarr;</span>
          <?php endif; ?>
        </div>
      </nav>
    </section>

    <!-- SECTION 3: REGISTERED USERS & BUSINESS OWNERS DIRECTORY (#485) -->
    <section id="registered-users" data-testid="admin-registered-users-section" style="margin-top:2.5rem;margin-bottom:2.5rem;">
      <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:1rem;margin-bottom:0.85rem;">
        <div>
          <h2 style="color:#1D4ED8;margin:0;display:flex;align-items:center;gap:0.5rem;">
            👥 3. Registered Owners &amp; User Accounts (<?= $totalMatchingOwners ?>)
          </h2>
          <div style="font-size:0.8rem;color:#6B7280;margin-top:0.25rem;">
            Showing <strong><?= $userShowingFrom ?>&ndash;<?= $userShowingTo ?></strong> of <strong><?= $totalMatchingOwners ?></strong> registered user <?= $totalMatchingOwners === 1 ? 'account' : 'accounts' ?>
            &bull; <?= $totalOwnersCount ?> total in database
          </div>
        </div>

        <div style="display:flex;gap:0.5rem;flex-wrap:wrap;align-items:center;" role="group" aria-label="Filter registered user accounts">
          <a href="<?= htmlspecialchars($buildUserFilterUrl(''), ENT_QUOTES, 'UTF-8') ?>"
             data-testid="admin-user-filter-total"
             class="admin-user-filter-pill admin-user-filter-pill--total<?= $userAuthFilter === '' ? ' is-active' : '' ?>"
             <?= $userAuthFilter === '' ? 'aria-current="true"' : '' ?>
             title="Show all registered user accounts">
            👥 Total: <?= $totalOwnersCount ?>
          </a>
          <a href="<?= htmlspecialchars($buildUserFilterUrl($userAuthFilter === 'linked' ? '' : 'linked'), ENT_QUOTES, 'UTF-8') ?>"
             data-testid="admin-user-filter-linked"
             class="admin-user-filter-pill admin-user-filter-pill--linked<?= $userAuthFilter === 'linked' ? ' is-active' : '' ?>"
             <?= $userAuthFilter === 'linked' ? 'aria-current="true"' : '' ?>
             title="<?= $userAuthFilter === 'linked' ? 'Clear filter (show all accounts)' : 'Filter to accounts linked to a business' ?>">
            🏢 Linked: <?= $linkedOwnersCount ?>
          </a>
          <a href="<?= htmlspecialchars($buildUserFilterUrl($userAuthFilter === 'unlinked' ? '' : 'unlinked'), ENT_QUOTES, 'UTF-8') ?>"
             data-testid="admin-user-filter-unlinked"
             class="admin-user-filter-pill admin-user-filter-pill--unlinked<?= $userAuthFilter === 'unlinked' ? ' is-active' : '' ?>"
             <?= $userAuthFilter === 'unlinked' ? 'aria-current="true"' : '' ?>
             title="<?= $userAuthFilter === 'unlinked' ? 'Clear filter (show all accounts)' : 'Filter to unlinked accounts' ?>">
            ⏳ Unlinked: <?= $unlinkedOwnersCount ?>
          </a>
          <a href="<?= htmlspecialchars($buildUserFilterUrl($userAuthFilter === 'google' ? '' : 'google'), ENT_QUOTES, 'UTF-8') ?>"
             data-testid="admin-user-filter-google"
             class="admin-user-filter-pill admin-user-filter-pill--auth<?= $userAuthFilter === 'google' ? ' is-active' : '' ?>"
             <?= $userAuthFilter === 'google' ? 'aria-current="true"' : '' ?>
             title="<?= $userAuthFilter === 'google' ? 'Clear filter (show all accounts)' : 'Filter to Google SSO accounts' ?>">
            🌐 Google SSO: <?= $googleOwnersCount ?>
          </a>
          <a href="<?= htmlspecialchars($buildUserFilterUrl($userAuthFilter === 'password' ? '' : 'password'), ENT_QUOTES, 'UTF-8') ?>"
             data-testid="admin-user-filter-password"
             class="admin-user-filter-pill admin-user-filter-pill--auth<?= $userAuthFilter === 'password' ? ' is-active' : '' ?>"
             <?= $userAuthFilter === 'password' ? 'aria-current="true"' : '' ?>
             title="<?= $userAuthFilter === 'password' ? 'Clear filter (show all accounts)' : 'Filter to Password-authenticated accounts' ?>">
            🔑 Password: <?= $passwordOwnersCount ?>
          </a>
        </div>
      </div>

      <!-- FILTER / SEARCH TOOLBAR -->
      <form method="GET" action="/admin/index.php#registered-users" style="background:#fff;border:1px solid #E5E7EB;border-radius:10px;padding:0.75rem 1rem;display:flex;gap:0.6rem;flex-wrap:wrap;align-items:center;margin-bottom:1rem;">
        <?php if ($searchQ !== ''): ?><input type="hidden" name="q" value="<?= htmlspecialchars($searchQ, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
        <?php if ($statusFilter !== ''): ?><input type="hidden" name="status" value="<?= htmlspecialchars($statusFilter, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
        <?php if ($perPage !== 30): ?><input type="hidden" name="per_page" value="<?= (int)$perPage ?>"><?php endif; ?>
        <?php if ($sortCol !== 'number' || $sortDir !== 'asc'): ?>
          <input type="hidden" name="sort" value="<?= htmlspecialchars($sortCol, ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="dir" value="<?= htmlspecialchars($sortDir, ENT_QUOTES, 'UTF-8') ?>">
        <?php endif; ?>

        <div style="flex:1;min-width:220px;">
          <input type="search" name="user_q" value="<?= htmlspecialchars($userSearch, ENT_QUOTES, 'UTF-8') ?>" class="input-control" placeholder="Search by email, name, or phone..." style="width:100%;margin:0;">
        </div>

        <div>
          <select name="user_auth" class="select-control" style="width:auto;margin:0;">
            <option value="">All Accounts</option>
            <option value="linked" <?= $userAuthFilter === 'linked' ? 'selected' : '' ?>>🏢 Linked to Biashara (<?= $linkedOwnersCount ?>)</option>
            <option value="unlinked" <?= $userAuthFilter === 'unlinked' ? 'selected' : '' ?>>⏳ Unlinked Accounts (<?= $unlinkedOwnersCount ?>)</option>
            <option value="google" <?= $userAuthFilter === 'google' ? 'selected' : '' ?>>🌐 Google SSO (<?= $googleOwnersCount ?>)</option>
            <option value="password" <?= $userAuthFilter === 'password' ? 'selected' : '' ?>>🔑 Password Auth (<?= $passwordOwnersCount ?>)</option>
          </select>
        </div>

        <div>
          <select name="user_per_page" class="select-control" style="width:auto;margin:0;">
            <?php foreach ($allowedUserPerPage as $ps): ?>
              <option value="<?= $ps ?>" <?= $usersPerPage === $ps ? 'selected' : '' ?>><?= $ps ?> / page</option>
            <?php endforeach; ?>
          </select>
        </div>

        <button type="submit" class="btn btn-outline" style="padding:0.45rem 0.85rem;font-size:0.82rem;">Filter</button>
        <?php if ($userSearch !== '' || $userAuthFilter !== '' || $usersPerPage !== 30): ?>
          <a href="/admin/index.php#registered-users" class="btn btn-outline" style="padding:0.45rem 0.85rem;font-size:0.82rem;color:#6B7280;">Reset</a>
        <?php endif; ?>
      </form>

      <!-- USERS TABLE -->
      <div style="background:#fff;border:1px solid #E5E7EB;border-radius:12px;overflow-x:auto;box-shadow:0 1px 3px rgba(0,0,0,0.05);">
        <table style="width:100%;border-collapse:collapse;font-size:0.84rem;text-align:left;">
          <thead>
            <tr style="background:#F9FAFB;border-bottom:1px solid #E5E7EB;color:#374151;font-weight:700;">
              <th style="padding:0.75rem 1rem;width:60px;">ID</th>
              <th style="padding:0.75rem 1rem;">Owner &amp; Account Details</th>
              <th style="padding:0.75rem 1rem;width:140px;">Auth Method</th>
              <th style="padding:0.75rem 1rem;">Linked Biasharas</th>
              <th style="padding:0.75rem 1rem;width:180px;">Registration &amp; Activity</th>
              <th style="padding:0.75rem 1rem;text-align:right;width:160px;">Admin Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($pagedOwners)): ?>
              <tr>
                <td colspan="6" style="padding:2rem;text-align:center;color:#6B7280;">
                  No registered users match the current filter or search criteria.
                </td>
              </tr>
            <?php else: ?>
              <?php foreach ($pagedOwners as $owner):
                  $oid = (int)$owner['id'];
                  $oEmail = (string)$owner['email'];
                  $oName = trim((string)($owner['full_name'] ?? ''));
                  $oPhone = trim((string)($owner['phone'] ?? ''));
                  $hasGoogle = !empty($owner['google_sub']);
                  $hasPassword = !empty($owner['password_hash']);
                  $ownerLinks = $linksByOwnerId[$oid] ?? [];
                  $ageAttested = !empty($owner['age_attested_at']);
                  $createdAt = !empty($owner['created_at']) ? substr((string)$owner['created_at'], 0, 16) : 'Unknown';
                  $lastLogin = !empty($owner['last_login_at']) ? substr((string)$owner['last_login_at'], 0, 16) : 'Never';
              ?>
                <tr style="border-bottom:1px solid #F3F4F6;" data-testid="admin-owner-row" data-owner-id="<?= $oid ?>">
                  <td style="padding:0.75rem 1rem;color:#9CA3AF;font-family:monospace;font-size:0.8rem;">
                    #<?= $oid ?>
                  </td>
                  <td style="padding:0.75rem 1rem;">
                    <div style="font-weight:700;color:#111827;font-size:0.9rem;">
                      <a href="mailto:<?= htmlspecialchars($oEmail, ENT_QUOTES, 'UTF-8') ?>" style="color:#111827;text-decoration:none;">
                        <?= htmlspecialchars($oEmail, ENT_QUOTES, 'UTF-8') ?>
                      </a>
                    </div>
                    <?php if ($oName !== ''): ?>
                      <div style="color:#4B5563;font-size:0.82rem;margin-top:0.15rem;">
                        👤 <?= htmlspecialchars($oName, ENT_QUOTES, 'UTF-8') ?>
                      </div>
                    <?php endif; ?>
                    <?php if ($oPhone !== ''): ?>
                      <div style="color:#059669;font-size:0.8rem;margin-top:0.15rem;">
                        📞 <?= htmlspecialchars($oPhone, ENT_QUOTES, 'UTF-8') ?>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td style="padding:0.75rem 1rem;">
                    <div style="display:flex;flex-direction:column;gap:0.3rem;align-items:flex-start;">
                      <?php if ($hasGoogle): ?>
                        <span style="font-size:0.74rem;background:#EFF6FF;color:#1E40AF;padding:0.15rem 0.5rem;border-radius:4px;font-weight:700;border:1px solid #BFDBFE;">
                          🌐 Google SSO
                        </span>
                      <?php endif; ?>
                      <?php if ($hasPassword): ?>
                        <span style="font-size:0.74rem;background:#F3F4F6;color:#374151;padding:0.15rem 0.5rem;border-radius:4px;font-weight:700;border:1px solid #E5E7EB;">
                          🔑 Password
                        </span>
                      <?php endif; ?>
                      <?php if (!$hasGoogle && !$hasPassword): ?>
                        <span style="font-size:0.74rem;background:#FEF3C7;color:#92400E;padding:0.15rem 0.5rem;border-radius:4px;font-weight:700;">
                          ✉️ Magic Link Only
                        </span>
                      <?php endif; ?>
                    </div>
                  </td>
                  <td style="padding:0.75rem 1rem;">
                    <?php if (empty($ownerLinks)): ?>
                      <span style="color:#9CA3AF;font-size:0.8rem;font-style:italic;">No linked listings yet</span>
                    <?php else: ?>
                      <div style="display:flex;flex-direction:column;gap:0.35rem;">
                        <?php foreach ($ownerLinks as $lnk):
                            $linkBizId = (int)$lnk['id'];
                            $linkBizNum = (int)$lnk['business_number'];
                            $linkBizName = (string)$lnk['name'];
                            $linkBizStatus = (string)$lnk['status'];
                        ?>
                          <div style="display:inline-flex;align-items:center;gap:0.35rem;font-size:0.82rem;">
                            <a href="/admin/edit-business.php?id=<?= $linkBizId ?>" style="color:#7B1113;font-weight:700;text-decoration:none;" title="Edit this business in admin console">
                              #<?= $linkBizNum ?> <?= htmlspecialchars($linkBizName, ENT_QUOTES, 'UTF-8') ?>
                            </a>
                            <span style="font-size:0.7rem;padding:0.1rem 0.4rem;border-radius:999px;<?= $linkBizStatus === 'approved' ? 'background:#ECFDF5;color:#065F46;' : 'background:#FFFBEB;color:#92400E;' ?>">
                              <?= htmlspecialchars($linkBizStatus, ENT_QUOTES, 'UTF-8') ?>
                            </span>
                          </div>
                        <?php endforeach; ?>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td style="padding:0.75rem 1rem;font-size:0.8rem;color:#4B5563;">
                    <div>Joined: <strong><?= htmlspecialchars($createdAt, ENT_QUOTES, 'UTF-8') ?></strong></div>
                    <div style="margin-top:0.2rem;">Last active: <strong><?= htmlspecialchars($lastLogin, ENT_QUOTES, 'UTF-8') ?></strong></div>
                    <div style="margin-top:0.25rem;">
                      <?php if ($ageAttested): ?>
                        <span style="color:#059669;font-size:0.75rem;">✓ 18+ DPA Attested</span>
                      <?php else: ?>
                        <span style="color:#9CA3AF;font-size:0.75rem;">⏳ Attestation Pending</span>
                      <?php endif; ?>
                    </div>
                  </td>
                  <td style="padding:0.75rem 1rem;text-align:right;">
                    <form method="POST" action="/admin/index.php" style="margin:0;display:inline;" onsubmit="return confirm('Revoke all active login sessions for <?= htmlspecialchars(addslashes($oEmail), ENT_QUOTES, 'UTF-8') ?>?');">
                      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($tokens['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                      <input type="hidden" name="admin_action" value="revoke_owner_sessions">
                      <input type="hidden" name="owner_id" value="<?= $oid ?>">
                      <button type="submit" data-testid="revoke-owner-sessions-btn" class="btn btn-outline" style="padding:0.35rem 0.65rem;font-size:0.78rem;color:#DC2626;border-color:#FCA5A5;" title="Invalidate all active sessions across all devices for this user">
                        🔒 Revoke Sessions
                      </button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>

      <!-- USERS PAGINATION NAV -->
      <nav id="admin-users-pagination" aria-label="Admin Registered Users Pagination" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.75rem;margin-top:0.95rem;background:#fff;border:1px solid #E5E7EB;border-radius:10px;padding:0.65rem 1rem;">
        <div style="font-size:0.82rem;color:#4B5563;">
          Page <strong><?= $userCurrentPage ?></strong> of <strong><?= $userTotalPages ?></strong>
          <span style="color:#9CA3AF;">•</span>
          Showing <strong><?= $userShowingFrom ?>&ndash;<?= $userShowingTo ?></strong> of <strong><?= $totalMatchingOwners ?></strong>
        </div>
        <div style="display:flex;gap:0.35rem;align-items:center;flex-wrap:wrap;">
          <?php if ($userCurrentPage > 1): ?>
            <a href="<?= htmlspecialchars($buildUserPageUrl($userCurrentPage - 1), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline" style="padding:0.3rem 0.65rem;font-size:0.8rem;">&larr; Prev</a>
          <?php else: ?>
            <span class="btn btn-outline" style="padding:0.3rem 0.65rem;font-size:0.8rem;opacity:0.45;pointer-events:none;">&larr; Prev</span>
          <?php endif; ?>

          <?php for ($up = 1; $up <= $userTotalPages; $up++):
              if ($userTotalPages > 7 && $up !== 1 && $up !== $userTotalPages && abs($up - $userCurrentPage) > 2) {
                  if ($up === 2 || $up === $userTotalPages - 1) {
                      echo '<span style="padding:0 0.25rem;color:#9CA3AF;">&hellip;</span>';
                  }
                  continue;
              }
          ?>
            <?php if ($up === $userCurrentPage): ?>
              <span aria-current="page" class="btn btn-green" style="padding:0.3rem 0.65rem;font-size:0.8rem;"><?= $up ?></span>
            <?php else: ?>
              <a href="<?= htmlspecialchars($buildUserPageUrl($up), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline" style="padding:0.3rem 0.65rem;font-size:0.8rem;"><?= $up ?></a>
            <?php endif; ?>
          <?php endfor; ?>

          <?php if ($userCurrentPage < $userTotalPages): ?>
            <a href="<?= htmlspecialchars($buildUserPageUrl($userCurrentPage + 1), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline" style="padding:0.3rem 0.65rem;font-size:0.8rem;">Next &rarr;</a>
          <?php else: ?>
            <span class="btn btn-outline" style="padding:0.3rem 0.65rem;font-size:0.8rem;opacity:0.45;pointer-events:none;">Next &rarr;</span>
          <?php endif; ?>
        </div>
      </nav>
    </section>
    <?= bbiz_render_github_delete_modal($tokens['csrf_token'], '/admin/index.php', 0, '', 'admin_action', 'delete') ?>
  </main>
  <script>
    document.querySelectorAll('[data-copy-claim]').forEach(btn => {
      btn.addEventListener('click', async () => {
        const url = btn.getAttribute('data-copy-claim');
        const name = btn.getAttribute('data-biz-name') || 'Business';
        try {
          await navigator.clipboard.writeText(url);
          const orig = btn.textContent;
          btn.textContent = '✓ Copied Link!';
          setTimeout(() => { btn.textContent = orig; }, 2200);
        } catch (_) {
          window.prompt('Copy 1-Click Owner Claim Link for ' + name + ':', url);
        }
      });
    });
  </script>
</body>
</html>
