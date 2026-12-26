<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use BusherianBiasharas\Config\Database;
use BusherianBiasharas\Services\AdminAuth;
use BusherianBiasharas\Services\AntiSpamGate;
use BusherianBiasharas\Services\OwnerAuth;
use BusherianBiasharas\Services\VettingPurger;

bbiz_send_security_headers(false);
AdminAuth::requireAdmin();

$pdo = Database::getConnection();
VettingPurger::enforceRetentionCeilings($pdo, 30);

$flashMsg = '';
$flashErr = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = trim((string)($_POST['csrf_token'] ?? ''));
    $adminAction = trim((string)($_POST['admin_action'] ?? ''));

    if (!AntiSpamGate::verifyCsrfToken($csrf)) {
        $flashErr = 'Invalid security token (CSRF). Please try again.';
    } elseif ($adminAction === 'revoke_all_admin_sessions') {
        AdminAuth::revokeAllAdminSessions($pdo);
        AdminAuth::logout($pdo);
        header('Location: /admin/login.php?revoked_all=1');
        exit;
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
    }
}

$tokens = AntiSpamGate::generateFormTokens();

// Top-level page switcher totals
$totalBusinessesCount = (int)$pdo->query("SELECT COUNT(*) FROM businesses")->fetchColumn();

// Registered Owners & User Accounts Directory (#485)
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

$buildUserPageUrl = static function (int $targetPage) use ($userSearch, $userAuthFilter, $usersPerPage): string {
    $qp = [
        'user_page' => $targetPage,
        'user_per_page' => $usersPerPage,
    ];
    if ($userSearch !== '') $qp['user_q'] = $userSearch;
    if ($userAuthFilter !== '') $qp['user_auth'] = $userAuthFilter;
    return '/admin/users.php?' . http_build_query($qp);
};

$buildUserFilterUrl = static function (string $targetAuth) use ($userSearch, $usersPerPage): string {
    $qp = [];
    if ($userSearch !== '') $qp['user_q'] = $userSearch;
    if ($targetAuth !== '') $qp['user_auth'] = $targetAuth;
    if ($usersPerPage !== 30) $qp['user_per_page'] = $usersPerPage;
    return '/admin/users.php' . ($qp ? ('?' . http_build_query($qp)) : '');
};

$currentUsersActionUrl = $buildUserPageUrl($userCurrentPage);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Registered Users &amp; Owner Accounts — Busherian Biasharas Admin</title>
<?= bbiz_head_meta_tags('Registered Users — Busherian Biasharas Admin', 'Busherian Biasharas — Verified Alumni Business Directory of the Alliances (AHS & AGHS).', '/admin/users.php') ?>
  <link rel="stylesheet" href="/assets/css/app.css?v=<?= urlencode(bbiz_app_version()) ?>">
</head>
<body>
<?php if (\BusherianBiasharas\Services\PreprodSandbox::isPreprod()): ?>
  <div style="background:#FEF3C7;border-bottom:1px solid #F59E0B;color:#92400E;text-align:center;padding:0.45rem 1rem;font-size:0.84rem;font-weight:700;">
    🧪 PREVIEW ENVIRONMENT (preview.busherianbiasharas.com) &bull; Isolated SQLite &bull; Outbound Emails Simulated &bull; <a href="https://www.busherianbiasharas.com/admin/users.php" style="color:#92400E;text-decoration:underline;">Switch to Live Production &rarr;</a>
  </div>
<?php endif; ?>
  <header class="site-header">
    <div class="header-inner">
      <a href="/admin/index.php" class="brand-group">
        <div class="brand-crest">BB</div>
        <div>
          <h1 class="brand-title">Busherian Biasharas — Admin Management Console</h1>
          <p class="brand-subtitle">Registered Users, Owner Accounts &amp; Session Controls</p>
        </div>
      </a>
      <nav class="header-actions">
        <a href="/admin/add-business.php" class="btn btn-gold">+ Direct Add Business</a>
        <?php if (\BusherianBiasharas\Services\PreprodSandbox::isPreprod()): ?>
          <a href="/admin/sandbox.php" class="btn btn-outline-light">🛠️ Sandbox &amp; Outbox</a>
        <?php else: ?>
          <a href="<?= htmlspecialchars(\BusherianBiasharas\Services\PreprodSandbox::generateProdToPreprodHandoffUrl('/admin/users.php'), ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline-light" target="_blank" rel="noopener">🧪 Preview Environment</a>
        <?php endif; ?>
        <a href="/admin/metrics.php" class="btn btn-outline-light">📊 Usage Metrics</a>
        <form method="POST" action="/admin/users.php" style="margin:0;display:inline;">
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

    <!-- TOP PAGE SWITCHER: REGISTERED USERS (LEFT) / REGISTERED BUSINESSES (RIGHT) -->
    <nav class="admin-page-switcher" aria-label="Admin Console Pages" data-testid="admin-page-switcher">
      <a href="/admin/users.php"
         data-testid="admin-nav-users"
         class="admin-page-switch-btn admin-page-switch-btn--users is-active"
         aria-current="page">
        <span class="admin-page-switch-title">
          <span>👥 Registered Users</span>
          <span class="admin-page-switch-count"><?= $totalOwnersCount ?></span>
        </span>
        <span class="admin-page-switch-sub">Owner accounts, auth methods, linked biasharas &amp; sessions</span>
      </a>
      <a href="/admin/index.php"
         data-testid="admin-nav-businesses"
         class="admin-page-switch-btn admin-page-switch-btn--businesses">
        <span class="admin-page-switch-title">
          <span>🏢 Registered Businesses</span>
          <span class="admin-page-switch-count"><?= $totalBusinessesCount ?></span>
        </span>
        <span class="admin-page-switch-sub">Vetting queue, takedowns, direct-add &amp; business directory records</span>
      </a>
    </nav>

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

    <!-- REGISTERED USERS & BUSINESS OWNERS DIRECTORY (#485) -->
    <section id="registered-users" data-testid="admin-registered-users-section" style="margin-bottom:2.5rem;">
      <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:1rem;margin-bottom:0.85rem;">
        <div>
          <h2 style="color:#1D4ED8;margin:0;display:flex;align-items:center;gap:0.5rem;">
            👥 Registered Owners &amp; User Accounts (<?= $totalMatchingOwners ?>)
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
      <form method="GET" action="/admin/users.php" style="background:#fff;border:1px solid #E5E7EB;border-radius:10px;padding:0.75rem 1rem;display:flex;gap:0.6rem;flex-wrap:wrap;align-items:center;margin-bottom:1rem;">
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
          <select name="user_per_page" class="select-control" style="width:auto;margin:0;" onchange="this.form.submit()">
            <?php foreach ($allowedUserPerPage as $ps): ?>
              <option value="<?= $ps ?>" <?= $usersPerPage === $ps ? 'selected' : '' ?>><?= $ps ?> / page</option>
            <?php endforeach; ?>
          </select>
        </div>

        <button type="submit" class="btn btn-outline" style="padding:0.45rem 0.85rem;font-size:0.82rem;">Filter</button>
        <?php if ($userSearch !== '' || $userAuthFilter !== '' || $usersPerPage !== 30): ?>
          <a href="/admin/users.php" class="btn btn-outline" style="padding:0.45rem 0.85rem;font-size:0.82rem;color:#6B7280;">Reset</a>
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
                        <div style="margin-top:0.2rem;">
                          <a href="/admin/index.php?owner_id=<?= $oid ?>#manage-businesses" data-testid="admin-user-view-businesses" style="font-size:0.76rem;color:#114B3E;font-weight:700;text-decoration:underline;">
                            View all <?= count($ownerLinks) ?> listing<?= count($ownerLinks) === 1 ? '' : 's' ?> &rarr;
                          </a>
                        </div>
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
                    <form method="POST" action="<?= htmlspecialchars($currentUsersActionUrl, ENT_QUOTES, 'UTF-8') ?>" style="margin:0;display:inline;" onsubmit="return confirm('Revoke all active login sessions for <?= htmlspecialchars(addslashes($oEmail), ENT_QUOTES, 'UTF-8') ?>?');">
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
  </main>
</body>
</html>
