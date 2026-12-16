<?php
declare(strict_types=1);

namespace BusherianBiasharas\Services;

use BusherianBiasharas\Config\Database;
use PDO;

final class OwnerAuth
{
    public const MAX_OTP_FAILED_ATTEMPTS = 5;
    private const COOKIE_NAME = 'bbiz_owner_session';

    public static function sessionCookieName(): string
    {
        return Database::isPreview() ? 'bbiz_prev_sess' : 'bbiz_sess';
    }

    public static function cookieName(): string
    {
        return Database::isPreview() ? 'bbiz_prev_owner_session' : self::COOKIE_NAME;
    }

    private static function cookiePath(): string
    {
        return '/';
    }

    private static function isHttpsRequest(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    }

    /**
     * Compute shared cookie domain across apex and www subdomains (#468):
     * Ensures session cookies (PHPSESSID and bbiz_owner_session) survive across
     * busherianbiasharas.com and www.busherianbiasharas.com seamlessly.
     */
    public static function cookieDomain(): string
    {
        $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
        if ($host !== '') {
            $hostOnly = explode(':', $host)[0];
            if ($hostOnly === 'busherianbiasharas.com' || $hostOnly === 'www.busherianbiasharas.com') {
                return '.busherianbiasharas.com';
            }
        }
        return '';
    }

    /**
     * Centralized secure PHP session bootstrap (#165, #468):
     * Enforces session.use_strict_mode=1, session.use_only_cookies=1, HttpOnly, SameSite=Lax,
     * Secure flag under HTTPS/reverse-proxy TLS, and unified apex/www cookie domain.
     */
    public static function startSecureSession(): void
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            $savePath = session_save_path();
                if ($savePath === '' || !@is_writable($savePath)) {
                    @session_save_path(sys_get_temp_dir());
                }
                @ini_set('session.use_strict_mode', '1');
                @ini_set('session.use_only_cookies', '1');
                @ini_set('session.gc_maxlifetime', '7200'); // 2 hours to match client-side draft persistence (#480)

                session_name(self::sessionCookieName());

                $cookieParams = [
                    'lifetime' => 0,
                    'path' => '/',
                    'secure' => self::isHttpsRequest(),
                    'httponly' => true,
                    'samesite' => 'Lax',
                ];
                $domain = self::cookieDomain();
                if ($domain !== '') {
                    $cookieParams['domain'] = $domain;
                }

                session_set_cookie_params($cookieParams);
            @session_start();
        }
    }

    private const SESSION_TTL_SECONDS = 2592000; // 30 days persistent login
    private const MAGIC_LINK_TTL_SECONDS = 1800; // 30 minutes
    private const CLAIM_LINK_TTL_SECONDS = 2592000; // 30 days for DM claim links

    private const FREEMAIL_DOMAINS = [
        'gmail.com',
        'googlemail.com',
        'yahoo.com',
        'yahoo.co.uk',
        'ymail.com',
        'outlook.com',
        'hotmail.com',
        'hotmail.co.uk',
        'live.com',
        'msn.com',
        'icloud.com',
        'me.com',
        'mac.com',
        'aol.com',
        'protonmail.com',
        'proton.me',
        'zoho.com',
        'mail.com',
        'gmx.com',
    ];

    /**
     * Normalize and extract the domain from an email address.
     */
    public static function extractEmailDomain(string $email): ?string
    {
        $clean = strtolower(trim($email));
        if (!str_contains($clean, '@')) {
            return null;
        }
        [, $domain] = explode('@', $clean, 2);
        $domain = trim($domain, '. ');
        return $domain !== '' ? $domain : null;
    }

    /**
     * Extract normalized host domain (stripping leading www.) from a website URL.
     */
    public static function extractWebsiteDomain(?string $url): ?string
    {
        $raw = trim((string)$url);
        if ($raw === '') {
            return null;
        }
        if (!preg_match('#^https?://#i', $raw)) {
            $raw = 'https://' . $raw;
        }
        $host = strtolower((string)(parse_url($raw, PHP_URL_HOST) ?? ''));
        if ($host === '') {
            return null;
        }
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }
        return $host !== '' ? $host : null;
    }

    public static function isFreemailDomain(string $domain): bool
    {
        return in_array(strtolower(trim($domain)), self::FREEMAIL_DOMAINS, true);
    }

    /**
     * Create or update a persistent business owner profile by verified email.
     * Strictly stores zero alumni vetting fields (no House, Year Left, or School Number).
     */
    public static function upsertOwner(
        PDO $pdo,
        string $email,
        ?string $fullName = null,
        ?string $phone = null,
        ?string $googleSub = null
    ): array {
        $normEmail = strtolower(trim($email));
        if ($normEmail === '' || !filter_var($normEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('A valid owner email address is required.');
        }

        // Prioritize stable google_sub first when provided, matching google-callback.php order (#455 M-08, #494, #502)
        $existing = null;
        $cleanSub = trim((string)($googleSub ?? ''));
        if ($cleanSub !== '') {
            $stmtSub = $pdo->prepare("SELECT * FROM business_owners WHERE google_sub = :sub LIMIT 1");
            $stmtSub->execute([':sub' => $cleanSub]);
            $existing = $stmtSub->fetch() ?: null;
        }
        if (!$existing) {
            $stmt = $pdo->prepare("SELECT * FROM business_owners WHERE LOWER(email) = :em LIMIT 1");
            $stmt->execute([':em' => $normEmail]);
            $existing = $stmt->fetch() ?: null;
        }

        if ($existing) {
            $ownerId = (int)$existing['id'];
            $newName = trim((string)($fullName ?? '')) ?: ($existing['full_name'] ?? null);
            $newPhone = trim((string)($phone ?? '')) ?: ($existing['phone'] ?? null);
            $newSub = $cleanSub !== '' ? $cleanSub : ($existing['google_sub'] ?? null);

            // If matched by google_sub and Google email differs from existing email in DB,
            // update email only if no conflict with another account exists (#502)
            $emailToUpdate = $existing['email'];
            if (strtolower((string)$existing['email']) !== $normEmail) {
                $conflictStmt = $pdo->prepare("SELECT id FROM business_owners WHERE LOWER(email) = :em AND id != :id LIMIT 1");
                $conflictStmt->execute([':em' => $normEmail, ':id' => $ownerId]);
                if (!$conflictStmt->fetch()) {
                    $emailToUpdate = $normEmail;
                }
            }

            $pdo->prepare("
                UPDATE business_owners
                SET email = :em,
                    full_name = :nm,
                    phone = :ph,
                    google_sub = :sub,
                    last_login_at = CURRENT_TIMESTAMP
                WHERE id = :id
            ")->execute([
                ':em' => $emailToUpdate,
                ':nm' => $newName,
                ':ph' => $newPhone,
                ':sub' => $newSub,
                ':id' => $ownerId,
            ]);
        } else {
            $pdo->prepare("
                INSERT INTO business_owners (email, full_name, phone, google_sub, auth_version, created_at, last_login_at)
                VALUES (:em, :nm, :ph, :sub, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
            ")->execute([
                ':em' => $normEmail,
                ':nm' => trim((string)($fullName ?? '')) ?: null,
                ':ph' => trim((string)($phone ?? '')) ?: null,
                ':sub' => $cleanSub !== '' ? $cleanSub : null,
            ]);
            $ownerId = (int)$pdo->lastInsertId();
        }

        // Automatically link only exact-email-matched businesses (#164: never corporate domain alone)
        self::autoLinkMatchingBusinesses($pdo, $ownerId, $normEmail);

        $out = $pdo->prepare("SELECT * FROM business_owners WHERE id = :id");
        $out->execute([':id' => $ownerId]);
        return (array)$out->fetch();
    }

    /**
     * Link an owner to a specific business (idempotent across MySQL & SQLite).
     */
    public static function linkOwnerToBusiness(PDO $pdo, int $ownerId, int $businessId, string $linkedVia = 'auto_match'): void
    {
        if ($ownerId <= 0 || $businessId <= 0) {
            return;
        }
        $chk = $pdo->prepare("SELECT id FROM business_owner_links WHERE owner_id = :oid AND business_id = :bid LIMIT 1");
        $chk->execute([':oid' => $ownerId, ':bid' => $businessId]);
        if ($chk->fetchColumn()) {
            return;
        }
        $ins = $pdo->prepare("
            INSERT INTO business_owner_links (owner_id, business_id, linked_via, created_at)
            VALUES (:oid, :bid, :via, CURRENT_TIMESTAMP)
        ");
        $ins->execute([
            ':oid' => $ownerId,
            ':bid' => $businessId,
            ':via' => $linkedVia,
        ]);

        // Also populate businesses.owner_email if empty
        $ownStmt = $pdo->prepare("SELECT email FROM business_owners WHERE id = :oid");
        $ownStmt->execute([':oid' => $ownerId]);
        $ownerEmail = (string)($ownStmt->fetchColumn() ?: '');
        if ($ownerEmail !== '') {
            $pdo->prepare("
                UPDATE businesses
                SET owner_email = CASE WHEN owner_email IS NULL OR owner_email = '' THEN :em ELSE owner_email END
                WHERE id = :bid
            ")->execute([':em' => $ownerEmail, ':bid' => $businessId]);
        }
    }

    /**
     * Strict environment guard for simulated OTP preview banners (#205):
     * Returns true ONLY outside production AND when SIMULATE_EMAILS is explicitly enabled.
     */
    public static function canRenderDevOtpPreview(): bool
    {
        $appEnv = strtolower(trim(Database::env('APP_ENV', 'production')));
        if ($appEnv === 'production' && !PreprodSandbox::isPreprod()) {
            return false;
        }
        $sim = strtolower(trim(Database::env('SIMULATE_EMAILS', 'no')));
        return $appEnv !== 'production' && in_array($sim, ['yes', 'true', '1'], true);
    }

    /**
     * Post-Registration Auto-Linker (#164, #207):
     * Links a business ONLY when verified mailbox ownership matches the explicit designated owner_email
     * (`LOWER(businesses.owner_email) === LOWER($email)`).
     *
     * Public contact addresses (`email_public` such as `info@`, `sales@`, `bookings@`) and corporate
     * domain similarity NEVER automatically grant write/delete privileges (#207).
     */
    public static function autoLinkMatchingBusinesses(PDO $pdo, int $ownerId, string $email): array
    {
        $normEmail = strtolower(trim($email));
        if ($ownerId <= 0 || $normEmail === '' || !filter_var($normEmail, FILTER_VALIDATE_EMAIL)) {
            return [];
        }

        $stmt = $pdo->prepare("
            SELECT id, owner_email
            FROM businesses
            WHERE status IN ('approved', 'pending', 'quarantined_dpa')
              AND LOWER(owner_email) = :em
        ");
        $stmt->execute([':em' => $normEmail]);

        $linkedIds = [];
        foreach ($stmt->fetchAll() as $row) {
            $bid = (int)$row['id'];
            self::linkOwnerToBusiness($pdo, $ownerId, $bid, 'admin_or_submitter_email');
            $linkedIds[] = $bid;
        }

        return $linkedIds;
    }

    /**
     * Return non-authoritative claim suggestions where a corporate email domain matches a listing's
     * website_url or non-freemail email_public domain, WITHOUT creating business_owner_links (#164).
     *
     * @return list<array<string,mixed>>
     */
    public static function getCorporateDomainClaimSuggestions(PDO $pdo, string $email, int $excludeOwnerId = 0): array
    {
        $normEmail = strtolower(trim($email));
        if ($normEmail === '' || !filter_var($normEmail, FILTER_VALIDATE_EMAIL)) {
            return [];
        }
        $emailDomain = self::extractEmailDomain($normEmail);
        $isCorpDomain = ($emailDomain !== null && !self::isFreemailDomain($emailDomain));

        $alreadyLinked = [];
        if ($excludeOwnerId > 0) {
            $lStmt = $pdo->prepare("SELECT business_id FROM business_owner_links WHERE owner_id = :oid");
            $lStmt->execute([':oid' => $excludeOwnerId]);
            foreach ($lStmt->fetchAll() as $lr) {
                $alreadyLinked[(int)$lr['business_id']] = true;
            }
        }

        $rows = $pdo->query("
            SELECT id, business_number, name, slug, school_badge, email_public, owner_email, website_url
            FROM businesses
            WHERE status IN ('approved', 'pending')
            ORDER BY business_number ASC, id ASC
        ")->fetchAll();

        $suggestions = [];
        foreach ($rows as $row) {
            $bid = (int)$row['id'];
            if (isset($alreadyLinked[$bid])) {
                continue;
            }
            $pubEmail = strtolower(trim((string)($row['email_public'] ?? '')));
            $ownEmail = strtolower(trim((string)($row['owner_email'] ?? '')));
            if ($ownEmail !== '' && $ownEmail === $normEmail) {
                continue;
            }

            $exactPubMatch = ($pubEmail !== '' && $pubEmail === $normEmail);
            $webDomain = $isCorpDomain ? self::extractWebsiteDomain($row['website_url'] ?? null) : null;
            $pubEmailDomain = ($isCorpDomain && $pubEmail !== '') ? self::extractEmailDomain($pubEmail) : null;
            $corpDomainMatch = $isCorpDomain && (
                ($webDomain !== null && $webDomain === $emailDomain) ||
                ($pubEmailDomain !== null && !self::isFreemailDomain($pubEmailDomain) && $pubEmailDomain === $emailDomain)
            );

            if ($exactPubMatch || $corpDomainMatch) {
                $suggestions[] = [
                    'id' => $bid,
                    'business_number' => (int)($row['business_number'] ?? 0),
                    'name' => (string)$row['name'],
                    'slug' => (string)$row['slug'],
                    'school_badge' => (string)($row['school_badge'] ?? 'AHS'),
                    'matched_domain' => $exactPubMatch ? $normEmail : (string)$emailDomain,
                ];
            }
        }

        return $suggestions;
    }

    /**
     * Audit and revoke any pre-existing business_owner_links granted via 'corporate_domain_match' (#164, #207).
     * Preserves links ONLY when the owner email explicitly matches businesses.owner_email.
     */
    public static function revokeUnverifiedCorporateDomainLinks(PDO $pdo): int
    {
        $rows = $pdo->query("
            SELECT
                l.id AS link_id,
                l.owner_id,
                l.business_id,
                o.email AS owner_account_email,
                b.email_public,
                b.owner_email
            FROM business_owner_links l
            LEFT JOIN business_owners o ON o.id = l.owner_id
            LEFT JOIN businesses b ON b.id = l.business_id
            WHERE l.linked_via = 'corporate_domain_match'
        ")->fetchAll();

        $revoked = 0;
        $upgStmt = $pdo->prepare("UPDATE business_owner_links SET linked_via = :via WHERE id = :id");
        $delStmt = $pdo->prepare("DELETE FROM business_owner_links WHERE id = :id");

        foreach ($rows as $r) {
            $linkId = (int)$r['link_id'];
            $acctEmail = strtolower(trim((string)($r['owner_account_email'] ?? '')));
            $ownEmail = strtolower(trim((string)($r['owner_email'] ?? '')));

            if ($acctEmail !== '' && $ownEmail !== '' && $acctEmail === $ownEmail) {
                $upgStmt->execute([':via' => 'admin_or_submitter_email', ':id' => $linkId]);
                continue;
            }

            $delStmt->execute([':id' => $linkId]);
            $revoked++;
        }

        return $revoked;
    }

    /**
     * Audit and revoke legacy auto-links (`public_email_match` / `auto_match`) where the owner account
     * matched only `email_public` rather than an explicit `owner_email` (#207).
     */
    public static function revokeUnverifiedPublicEmailAutoLinks(PDO $pdo): int
    {
        $rows = $pdo->query("
            SELECT
                l.id AS link_id,
                l.business_id,
                o.email AS owner_account_email,
                b.owner_email
            FROM business_owner_links l
            LEFT JOIN business_owners o ON o.id = l.owner_id
            LEFT JOIN businesses b ON b.id = l.business_id
            WHERE l.linked_via IN ('public_email_match', 'auto_match')
        ")->fetchAll();

        $revoked = 0;
        $upgStmt = $pdo->prepare("UPDATE business_owner_links SET linked_via = 'admin_or_submitter_email' WHERE id = :id");
        $delStmt = $pdo->prepare("DELETE FROM business_owner_links WHERE id = :id");

        foreach ($rows as $r) {
            $linkId = (int)$r['link_id'];
            $acctEmail = strtolower(trim((string)($r['owner_account_email'] ?? '')));
            $ownEmail = strtolower(trim((string)($r['owner_email'] ?? '')));

            if ($acctEmail !== '' && $ownEmail !== '' && $acctEmail === $ownEmail) {
                $upgStmt->execute([':id' => $linkId]);
                continue;
            }
            $delStmt->execute([':id' => $linkId]);
            $revoked++;
        }

        return $revoked;
    }

    /**
     * Check whether an owner is authorized to edit a given business.
     */
    public static function canOwnerEditBusiness(PDO $pdo, int $ownerId, int $businessId): bool
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM business_owner_links WHERE owner_id = :oid AND business_id = :bid");
        $stmt->execute([':oid' => $ownerId, ':bid' => $businessId]);
        return (int)$stmt->fetchColumn() > 0;
    }

    /**
     * Batch ownership lookup (`WHERE business_id IN (...)`) to eliminate N+1 queries on directory pages (#180).
     *
     * @param int[] $businessIds
     * @return array<int, bool>
     */
    public static function getEditableBusinessIdsForOwner(PDO $pdo, int $ownerId, array $businessIds): array
    {
        if ($ownerId <= 0 || empty($businessIds)) {
            return [];
        }
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $businessIds), static fn(int $id): bool => $id > 0)));
        if (empty($cleanIds)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
        $stmt = $pdo->prepare("SELECT business_id FROM business_owner_links WHERE owner_id = ? AND business_id IN ({$placeholders})");
        $stmt->execute(array_merge([$ownerId], $cleanIds));
        $editable = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $bid) {
            $editable[(int)$bid] = true;
        }
        return $editable;
    }

    /**
     * Check whether an owner is an independently vetted alumnus (#506, #513, #515):
     * The owner is linked to an approved directory listing that was reviewed and vetted
     * by the directory administration against school records during the vetting queue.
     */
    public static function isOwnerIndependentlyVetted(PDO $pdo, int $ownerId): bool
    {
        if ($ownerId <= 0) {
            return false;
        }
        $stmt = $pdo->prepare("
            SELECT 1
            FROM business_owner_links l
            INNER JOIN businesses b ON b.id = l.business_id
            WHERE l.owner_id = :oid AND b.status = 'approved'
            LIMIT 1
        ");
        $stmt->execute([':oid' => $ownerId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Check whether an owner has completed their self-attested alumni profile (#509, #510, #513):
     * The owner has supplied a valid school and confirmed house combination.
     */
    public static function isOwnerAlumniMember(PDO $pdo, int $ownerId): bool
    {
        if ($ownerId <= 0) {
            return false;
        }
        try {
            $ownerStmt = $pdo->prepare("
                SELECT alumni_school, alumni_house, alumni_profile_completed_at
                FROM business_owners
                WHERE id = :oid
                LIMIT 1
            ");
            $ownerStmt->execute([':oid' => $ownerId]);
            $row = $ownerStmt->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['alumni_school']) && !empty($row['alumni_house'])) {
                return \BusherianBiasharas\Config\Houses::isValidHouse((string)$row['alumni_school'], (string)$row['alumni_house']);
            }
        } catch (\Throwable $e) {
            return false;
        }
        return false;
    }

    /**
     * Check whether an owner qualifies as a verified alumnus eligible to recommend (#506, #509, #513):
     * - Case 1: Owner is linked to an approved directory listing (Independently Vetted).
     * - Case 2: Owner has completed their self-attested alumni profile with valid school and house.
     */
    public static function isOwnerVerifiedAlumnus(PDO $pdo, int $ownerId): bool
    {
        return self::isOwnerIndependentlyVetted($pdo, $ownerId) || self::isOwnerAlumniMember($pdo, $ownerId);
    }

    /**
     * Determine the tiered badging level for an owner (#513, #515):
     * - 2: Verified Alumnus (Independently vetted via approved business listing)
     * - 1: Alumni Member (Self-attested confirmed school and house)
     * - 0: Unverified
     */
    public static function getOwnerAlumniBadgeTier(PDO $pdo, int $ownerId): int
    {
        if (self::isOwnerIndependentlyVetted($pdo, $ownerId)) {
            return 2;
        }
        if (self::isOwnerAlumniMember($pdo, $ownerId)) {
            return 1;
        }
        return 0;
    }

    /**
     * Retrieve the self-attested alumni profile for an owner (#509, #510).
     */
    public static function getAlumniProfile(PDO $pdo, int $ownerId): ?array
    {
        if ($ownerId <= 0) {
            return null;
        }
        try {
            $stmt = $pdo->prepare("
                SELECT alumni_school, alumni_house, alumni_year, alumni_profile_completed_at
                FROM business_owners
                WHERE id = :oid
                LIMIT 1
            ");
            $stmt->execute([':oid' => $ownerId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row || empty($row['alumni_school']) || empty($row['alumni_house'])) {
                return null;
            }
            return [
                'school' => (string)$row['alumni_school'],
                'house' => (string)$row['alumni_house'],
                'year' => !empty($row['alumni_year']) ? (int)$row['alumni_year'] : null,
                'completed_at' => (string)($row['alumni_profile_completed_at'] ?? ''),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Persist an owner's self-attested alumni profile (#509, #510).
     */
    public static function saveAlumniProfile(PDO $pdo, int $ownerId, string $school, string $house, ?int $year): array
    {
        if ($ownerId <= 0) {
            return ['success' => false, 'error' => 'Invalid owner ID.'];
        }

        $schoolClean = strtoupper(trim($school));
        if (!in_array($schoolClean, ['AHS', 'AGHS'], true)) {
            return ['success' => false, 'error' => 'Invalid school. Must be AHS or AGHS.'];
        }

        $houseClean = trim($house);
        if (!\BusherianBiasharas\Config\Houses::isValidHouse($schoolClean, $houseClean)) {
            return ['success' => false, 'error' => 'Invalid house for the selected school.'];
        }

        $currentYear = (int)date('Y');
        if ($year !== null && ($year < 1926 || $year > $currentYear)) {
            return ['success' => false, 'error' => "Graduation year must be between 1926 and {$currentYear}."];
        }

        try {
            $now = date('Y-m-d H:i:s');
            $stmt = $pdo->prepare("
                UPDATE business_owners
                SET alumni_school = :school,
                    alumni_house = :house,
                    alumni_year = :year,
                    alumni_profile_completed_at = COALESCE(alumni_profile_completed_at, :completed_at)
                WHERE id = :oid
            ");
            $stmt->execute([
                ':school' => $schoolClean,
                ':house' => $houseClean,
                ':year' => $year,
                ':completed_at' => $now,
                ':oid' => $ownerId,
            ]);

            return ['success' => true];
        } catch (\Throwable $e) {
            error_log('[OwnerAuth::saveAlumniProfile] Error: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Database error saving alumni profile.'];
        }
    }

    /**
     * Return all businesses linked to a given owner.
     */
    public static function getBusinessesForOwner(PDO $pdo, int $ownerId): array
    {
        $stmt = $pdo->prepare("
            SELECT
                b.*,
                sec.name AS sector_name,
                spec.name AS specialty_name,
                sec2.name AS secondary_sector_name,
                spec2.name AS secondary_specialty_name,
                (SELECT COUNT(*) FROM click_events ce WHERE ce.business_id = b.id AND ce.event_type = 'booking') AS booking_clicks_total,
                l.linked_via,
                l.created_at AS linked_at
            FROM business_owner_links l
            INNER JOIN businesses b ON b.id = l.business_id
            INNER JOIN categories sec ON sec.id = b.sector_id
            INNER JOIN categories spec ON spec.id = b.specialty_id
            LEFT JOIN categories sec2 ON sec2.id = b.secondary_sector_id AND sec2.status = 'approved'
            LEFT JOIN categories spec2 ON spec2.id = b.secondary_specialty_id AND spec2.status = 'approved'
            WHERE l.owner_id = :oid
            ORDER BY b.business_number ASC, b.id ASC
        ");
        $stmt->execute([':oid' => $ownerId]);
        return $stmt->fetchAll();
    }

    /**
     * Return all linked owners for a given business (for Admin console display).
     */
    public static function getOwnersForBusiness(PDO $pdo, int $businessId): array
    {
        $stmt = $pdo->prepare("
            SELECT o.id, o.email, o.full_name, o.phone, l.linked_via, l.created_at AS linked_at
            FROM business_owner_links l
            INNER JOIN business_owners o ON o.id = l.owner_id
            WHERE l.business_id = :bid
            ORDER BY l.id ASC
        ");
        $stmt->execute([':bid' => $businessId]);
        return $stmt->fetchAll();
    }

    /**
     * Generate a signed 1-click DM Claim Link for a pre-populated business.
     */
    public static function generateClaimInviteUrl(
        int $businessId,
        ?int $expiresAt = null,
        ?string $recipientEmail = null
    ): string {
        $exp = $expiresAt ?? (time() + self::CLAIM_LINK_TTL_SECONDS);
        $normRecipient = strtolower(trim((string)($recipientEmail ?? '')));
        if ($normRecipient !== '' && !filter_var($normRecipient, FILTER_VALIDATE_EMAIL)) {
            $normRecipient = '';
        }

        $secret = Database::env('APP_HMAC_SECRET', 'dev_fallback_secret_key_32_bytes_min_len');
        $payload = $normRecipient !== ''
            ? "claim_invite|{$businessId}|{$exp}|{$normRecipient}"
            : "claim_invite|{$businessId}|{$exp}";
        $sig = hash_hmac('sha256', $payload, $secret);

        $params = [
            'biz_id' => $businessId,
            'exp' => $exp,
        ];
        if ($normRecipient !== '') {
            $params['em'] = $normRecipient;
        }
        $params['sig'] = $sig;

        $baseUrl = rtrim(Database::env('APP_URL', 'https://www.busherianbiasharas.com'), '/');
        return "{$baseUrl}/owner/claim.php?" . http_build_query($params);
    }

    public static function verifyClaimInviteSignature(
        int $businessId,
        int $expiresAt,
        string $signature,
        ?string $recipientEmail = null
    ): bool {
        if ($businessId <= 0 || $expiresAt < time() || $signature === '') {
            return false;
        }
        $normRecipient = strtolower(trim((string)($recipientEmail ?? '')));
        $secret = Database::env('APP_HMAC_SECRET', 'dev_fallback_secret_key_32_bytes_min_len');
        $payload = $normRecipient !== ''
            ? "claim_invite|{$businessId}|{$expiresAt}|{$normRecipient}"
            : "claim_invite|{$businessId}|{$expiresAt}";
        $expected = hash_hmac('sha256', $payload, $secret);
        return hash_equals($expected, $signature);
    }

    private static function claimInviteNonceHash(
        int $businessId,
        int $expiresAt,
        string $signature,
        string $recipientEmail = ''
    ): string {
        $normRecipient = strtolower(trim($recipientEmail));
        return hash('sha256', "claim_redeemed|{$businessId}|{$expiresAt}|{$normRecipient}|{$signature}");
    }

    public static function isClaimInviteConsumed(
        PDO $pdo,
        int $businessId,
        int $expiresAt,
        string $signature,
        string $recipientEmail = ''
    ): bool {
        $nh = self::claimInviteNonceHash($businessId, $expiresAt, $signature, $recipientEmail);
        $stmt = $pdo->prepare("SELECT 1 FROM used_nonces WHERE nonce_hash = :nh LIMIT 1");
        $stmt->execute([':nh' => $nh]);
        return (bool)$stmt->fetchColumn();
    }

    public static function consumeClaimInviteOnce(
        PDO $pdo,
        int $businessId,
        int $expiresAt,
        string $signature,
        string $recipientEmail = ''
    ): bool {
        if (!self::verifyClaimInviteSignature($businessId, $expiresAt, $signature, $recipientEmail)) {
            return false;
        }
        $nh = self::claimInviteNonceHash($businessId, $expiresAt, $signature, $recipientEmail);
        try {
            return AntiSpamGate::claimSingleUseNonce($pdo, $nh, max($expiresAt, time() + 60));
        } catch (\Throwable $e) {
            error_log('[OwnerAuth::consumeClaimInviteOnce] Nonce lock skipped/failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Determine whether $email is authorized to redeem a verified claim invitation for $businessId (#162, #163).
     */
    public static function isEmailEligibleForClaim(
        PDO $pdo,
        int $businessId,
        string $email,
        string $invitedEmail = ''
    ): bool {
        $normEmail = strtolower(trim($email));
        if ($businessId <= 0 || $normEmail === '' || !filter_var($normEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $normInvited = strtolower(trim($invitedEmail));
        if ($normInvited !== '' && !hash_equals($normInvited, $normEmail)) {
            return false;
        }

        $bStmt = $pdo->prepare("SELECT id, owner_email, email_public FROM businesses WHERE id = :id LIMIT 1");
        $bStmt->execute([':id' => $businessId]);
        $biz = $bStmt->fetch();
        if (!$biz) {
            return false;
        }

        $designated = [];
        foreach (self::getOwnersForBusiness($pdo, $businessId) as $linked) {
            $lem = strtolower(trim((string)($linked['email'] ?? '')));
            if ($lem !== '' && filter_var($lem, FILTER_VALIDATE_EMAIL)) {
                $designated[$lem] = true;
            }
        }
        $ownEm = strtolower(trim((string)($biz['owner_email'] ?? '')));
        if ($ownEm !== '' && filter_var($ownEm, FILTER_VALIDATE_EMAIL)) {
            $designated[$ownEm] = true;
        }

        if (!empty($designated)) {
            if ($normInvited !== '' && hash_equals($normInvited, $normEmail)) {
                return true;
            }
            return isset($designated[$normEmail]);
        }

        return true;
    }

    public static function storeVerifiedClaimInSession(
        int $businessId,
        int $expiresAt,
        string $signature,
        string $invitedEmail = ''
    ): void {
        if (!self::verifyClaimInviteSignature($businessId, $expiresAt, $signature, $invitedEmail)) {
            return;
        }
        self::startSecureSession();
        unset($_SESSION['bbiz_pending_claim_biz_id']);
        $_SESSION['bbiz_verified_claim'] = [
            'biz_id' => $businessId,
            'exp' => $expiresAt,
            'sig' => $signature,
            'em' => strtolower(trim($invitedEmail)),
        ];
    }

    public static function clearVerifiedClaimSession(): void
    {
        self::startSecureSession();
        unset($_SESSION['bbiz_verified_claim'], $_SESSION['bbiz_pending_claim_biz_id']);
    }

    /**
     * Retrieve and re-verify a signed, unconsumed claim invitation stored in the PHP session (#163).
     *
     * @return array{biz_id:int,exp:int,sig:string,em:string}|null
     */
    public static function getVerifiedClaimFromSession(PDO $pdo): ?array
    {
        self::startSecureSession();
        unset($_SESSION['bbiz_pending_claim_biz_id']);
        $raw = $_SESSION['bbiz_verified_claim'] ?? null;
        if (!is_array($raw)) {
            return null;
        }
        $bizId = (int)($raw['biz_id'] ?? 0);
        $exp = (int)($raw['exp'] ?? 0);
        $sig = trim((string)($raw['sig'] ?? ''));
        $em = strtolower(trim((string)($raw['em'] ?? '')));

        if (!self::verifyClaimInviteSignature($bizId, $exp, $sig, $em) ||
            self::isClaimInviteConsumed($pdo, $bizId, $exp, $sig, $em)) {
            self::clearVerifiedClaimSession();
            return null;
        }

        $bStmt = $pdo->prepare("SELECT id FROM businesses WHERE id = :id LIMIT 1");
        $bStmt->execute([':id' => $bizId]);
        if (!$bStmt->fetchColumn()) {
            self::clearVerifiedClaimSession();
            return null;
        }

        return [
            'biz_id' => $bizId,
            'exp' => $exp,
            'sig' => $sig,
            'em' => $em,
        ];
    }

    /**
     * Atomically verify, consume single-use nonce, and link a claimed business to a verified owner (#162, #163).
     */
    public static function redeemVerifiedClaimInvite(
        PDO $pdo,
        int $ownerId,
        string $ownerEmail,
        int $businessId,
        int $expiresAt,
        string $signature,
        string $invitedEmail = '',
        bool $explicitPublicationConsent = false,
        bool $adultAttested18 = false
    ): bool {
        if ($ownerId <= 0 ||
            !self::verifyClaimInviteSignature($businessId, $expiresAt, $signature, $invitedEmail) ||
            !self::isEmailEligibleForClaim($pdo, $businessId, $ownerEmail, $invitedEmail)) {
            return false;
        }

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            if (!self::consumeClaimInviteOnce($pdo, $businessId, $expiresAt, $signature, $invitedEmail)) {
                if ($ownTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return false;
            }
            self::linkOwnerToBusiness($pdo, $ownerId, $businessId, 'claim_invite_link');
            $nowUtc = gmdate('Y-m-d H:i:s');
            if ($explicitPublicationConsent) {
                $pdo->prepare("
                    UPDATE businesses
                    SET listing_provenance = CASE WHEN listing_provenance = 'admin_curated' THEN 'claimed' ELSE listing_provenance END,
                        consent_recorded_at = :now1,
                        privacy_notice_version = :ver,
                        age_attested_at = CASE WHEN :has_age = 1 THEN COALESCE(age_attested_at, :now2) ELSE age_attested_at END
                    WHERE id = :bid
                ")->execute([
                    ':now1' => $nowUtc,
                    ':ver' => VettingPurger::PRIVACY_NOTICE_VERSION,
                    ':has_age' => $adultAttested18 ? 1 : 0,
                    ':now2' => $nowUtc,
                    ':bid' => $businessId,
                ]);
                $stStmt = $pdo->prepare("SELECT status FROM businesses WHERE id = :id LIMIT 1");
                $stStmt->execute([':id' => $businessId]);
                $curSt = (string)($stStmt->fetchColumn() ?: 'approved');
                VettingPurger::recordModerationAudit(
                    $pdo,
                    $businessId,
                    'claim_consent',
                    'owner_claim',
                    strtolower(trim($ownerEmail)),
                    $curSt,
                    $curSt,
                    'explicit_publication_consent=' . VettingPurger::PRIVACY_NOTICE_VERSION . ';adult_18=' . ($adultAttested18 ? '1' : '0')
                );
            } else {
                // Separate ownership verification from publication consent (#209 M-01):
                // Do NOT manufacture consent_recorded_at or privacy_notice_version when explicit consent was not captured.
                $pdo->prepare("
                    UPDATE businesses
                    SET listing_provenance = CASE WHEN listing_provenance = 'admin_curated' THEN 'claimed' ELSE listing_provenance END
                    WHERE id = :bid
                ")->execute([':bid' => $businessId]);
            }
            if ($ownTx) {
                $pdo->commit();
            }
            self::clearVerifiedClaimSession();
            return true;
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function redeemVerifiedClaimFromSession(PDO $pdo, int $ownerId, string $ownerEmail): ?int
    {
        $claim = self::getVerifiedClaimFromSession($pdo);
        if ($claim === null) {
            return null;
        }
        $ok = self::redeemVerifiedClaimInvite(
            $pdo,
            $ownerId,
            $ownerEmail,
            $claim['biz_id'],
            $claim['exp'],
            $claim['sig'],
            $claim['em']
        );
        if (!$ok) {
            self::clearVerifiedClaimSession();
            return null;
        }
        return $claim['biz_id'];
    }

    /**
     * Issue a single-use passwordless Magic Link token for an owner email.
     */
    public static function createMagicLink(PDO $pdo, string $email, ?int $claimBusinessId = null): array
    {
        $normEmail = strtolower(trim($email));
        if ($normEmail === '' || !filter_var($normEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Please enter a valid email address.');
        }

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = time() + self::MAGIC_LINK_TTL_SECONDS;

        $stmt = $pdo->prepare("
            INSERT INTO owner_auth_tokens (email, token_hash, claim_business_id, expires_at, created_at)
            VALUES (:em, :th, :cbid, :exp, CURRENT_TIMESTAMP)
        ");
        $stmt->execute([
            ':em' => $normEmail,
            ':th' => $tokenHash,
            ':cbid' => ($claimBusinessId !== null && $claimBusinessId > 0) ? $claimBusinessId : null,
            ':exp' => $expiresAt,
        ]);

        $baseUrl = rtrim(Database::env('APP_URL', 'https://www.busherianbiasharas.com'), '/');
        $url = "{$baseUrl}/owner/verify-link.php?token=" . urlencode($rawToken);

        return [
            'raw_token' => $rawToken,
            'url' => $url,
            'expires_at' => $expiresAt,
            'email' => $normEmail,
        ];
    }

    /**
     * Non-consuming check for whether a Magic Link token is currently valid (#548).
     * Used on GET /owner/verify-link.php so email security scanners cannot burn single-use tokens.
     */
    public static function peekValidMagicLink(PDO $pdo, string $rawToken): ?array
    {
        $clean = trim($rawToken);
        if ($clean === '' || strlen($clean) < 32) {
            return null;
        }
        $tokenHash = hash('sha256', $clean);
        $now = time();
        $stmt = $pdo->prepare("
            SELECT id, email, claim_business_id, expires_at
            FROM owner_auth_tokens
            WHERE token_hash = :th
              AND used_at IS NULL
              AND expires_at >= :now
            LIMIT 1
        ");
        $stmt->execute([':th' => $tokenHash, ':now' => $now]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Verify and consume a single-use Magic Link token, returning the authenticated owner record.
     */
    public static function verifyAndConsumeMagicLink(PDO $pdo, string $rawToken): ?array
    {
        $clean = trim($rawToken);
        if ($clean === '' || strlen($clean) < 32) {
            return null;
        }
        $tokenHash = hash('sha256', $clean);
        $now = time();

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare("
                SELECT * FROM owner_auth_tokens
                WHERE token_hash = :th
                  AND used_at IS NULL
                  AND expires_at >= :now
                LIMIT 1
            ");
            $stmt->execute([':th' => $tokenHash, ':now' => $now]);
            $row = $stmt->fetch();
            if (!$row) {
                if ($ownTx) {
                    $pdo->rollBack();
                }
                return null;
            }

            $consume = $pdo->prepare("
                UPDATE owner_auth_tokens
                SET used_at = :now
                WHERE id = :id
                  AND used_at IS NULL
                  AND expires_at >= :now_chk
            ");
            $consume->execute([
                ':now' => $now,
                ':id' => (int)$row['id'],
                ':now_chk' => $now,
            ]);
            if ($consume->rowCount() !== 1) {
                if ($ownTx) {
                    $pdo->rollBack();
                }
                return null;
            }

            $normTokenEmail = strtolower(trim((string)$row['email']));
            $owner = self::upsertOwner($pdo, $normTokenEmail);
            $claimBizId = !empty($row['claim_business_id']) ? (int)$row['claim_business_id'] : 0;
            if ($claimBizId > 0 && self::isEmailEligibleForClaim($pdo, $claimBizId, $normTokenEmail)) {
                self::linkOwnerToBusiness($pdo, (int)$owner['id'], $claimBizId, 'claim_invite_link');
            } else {
                $claimBizId = 0;
            }

            if ($ownTx) {
                $pdo->commit();
            }

            return [
                'owner' => $owner,
                'claimed_business_id' => $claimBizId > 0 ? $claimBizId : null,
            ];
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function setOwnerCookieValue(string $cookieVal, int $expTs): void
    {
        $cName = self::cookieName();
        if (!headers_sent()) {
            $domain = self::cookieDomain();
            $options = [
                'expires' => $expTs,
                'path' => self::cookiePath(),
                'secure' => self::isHttpsRequest(),
                'httponly' => true,
                'samesite' => 'Lax',
            ];
            if ($domain !== '') {
                $options['domain'] = $domain;
            }
            setcookie($cName, $cookieVal, $options);
            if ($cookieVal === '' && $domain !== '') {
                $legacyOptions = $options;
                unset($legacyOptions['domain']);
                setcookie($cName, '', $legacyOptions);
            }
            if ($cookieVal === '' && $cName !== 'bbiz_owner_session') {
                setcookie('bbiz_owner_session', '', $options);
            }
        }
        if ($cookieVal === '' || $expTs < time()) {
            unset($_COOKIE[$cName]);
        } else {
            $_COOKIE[$cName] = $cookieVal;
        }
    }

    /**
     * Start a server-side revocable 30-day persistent session (`owner_sessions`) + regenerated PHP session (#165).
     */
    public static function establishOwnerSession(array $owner, bool $regenerateSessionId = true, ?PDO $pdo = null): void
    {
        self::startSecureSession();
        if ($regenerateSessionId && session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            @session_regenerate_id(true);
        }

        $conn = $pdo ?? Database::getConnection();
        $ownerId = (int)($owner['id'] ?? 0);
        if ($ownerId <= 0) {
            return;
        }

        $avStmt = $conn->prepare("SELECT email, auth_version FROM business_owners WHERE id = :id LIMIT 1");
        $avStmt->execute([':id' => $ownerId]);
        $dbOwner = $avStmt->fetch();
        $email = strtolower(trim((string)($dbOwner['email'] ?? ($owner['email'] ?? ''))));
        $authVersion = max(1, (int)($dbOwner['auth_version'] ?? ($owner['auth_version'] ?? 1)));

        $nowSql = gmdate('Y-m-d H:i:s');
        $prevSelector = trim((string)($_SESSION['bbiz_owner_session_selector'] ?? ''));
        if ($prevSelector !== '') {
            $conn->prepare("UPDATE owner_sessions SET revoked_at = :now WHERE selector = :sel AND revoked_at IS NULL")
                ->execute([':now' => $nowSql, ':sel' => $prevSelector]);
        }

        $selector = bin2hex(random_bytes(12)); // 24 hex chars
        $validator = bin2hex(random_bytes(32)); // 64 hex chars
        $validatorHash = hash('sha256', $validator);
        $expTs = time() + self::SESSION_TTL_SECONDS;
        $expSql = gmdate('Y-m-d H:i:s', $expTs);

        $secret = Database::env('APP_HMAC_SECRET', 'dev_fallback_secret_key_32_bytes_min_len');
        $remoteIp = trim((string)($_SERVER['REMOTE_ADDR'] ?? '')) !== '' ? \bbiz_client_ip() : '';
        $ipHmac = $remoteIp !== '' ? hash_hmac('sha256', 'owner_sess_ip|' . $remoteIp, $secret) : null;
        $uaSummary = mb_substr(trim((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 250) ?: null;

        $conn->prepare("
            INSERT INTO owner_sessions (
                owner_id, selector, validator_hash, auth_version,
                ip_hmac, user_agent_summary, expires_at, revoked_at, created_at, last_seen_at
            ) VALUES (
                :oid, :sel, :vh, :av,
                :iph, :ua, :exp, NULL, :now, :now2
            )
        ")->execute([
            ':oid' => $ownerId,
            ':sel' => $selector,
            ':vh' => $validatorHash,
            ':av' => $authVersion,
            ':iph' => $ipHmac,
            ':ua' => $uaSummary,
            ':exp' => $expSql,
            ':now' => $nowSql,
            ':now2' => $nowSql,
        ]);

        $_SESSION['bbiz_owner_id'] = $ownerId;
        $_SESSION['bbiz_owner_email'] = $email;
        $_SESSION['bbiz_owner_auth_version'] = $authVersion;
        $_SESSION['bbiz_owner_session_selector'] = $selector;

        $cookieVal = "v2.{$selector}.{$validator}";
        self::setOwnerCookieValue($cookieVal, $expTs);
    }

    private static function clearLocalOwnerSessionState(): void
    {
        unset(
            $_SESSION['bbiz_owner_id'],
            $_SESSION['bbiz_owner_email'],
            $_SESSION['bbiz_owner_auth_version'],
            $_SESSION['bbiz_owner_session_selector']
        );
    }

    /**
     * Retrieve the currently authenticated owner, enforcing server-side `owner_sessions` + `auth_version` checks (#165).
     */
    public static function getCurrentOwner(PDO $pdo): ?array
    {
        self::startSecureSession();

        $cName = self::cookieName();
        $nowSql = gmdate('Y-m-d H:i:s');

        // 1. Validate active PHP session against server-side owner_sessions & auth_version
        $sessOwnerId = (int)($_SESSION['bbiz_owner_id'] ?? 0);
        $sessSelector = trim((string)($_SESSION['bbiz_owner_session_selector'] ?? ''));
        $sessAuthVer = (int)($_SESSION['bbiz_owner_auth_version'] ?? 0);

        if ($sessOwnerId > 0) {
            if ($sessSelector === '' || $sessAuthVer <= 0) {
                self::clearLocalOwnerSessionState();
            } else {
                $sStmt = $pdo->prepare("
                    SELECT s.id AS sess_row_id, s.auth_version AS sess_av, o.*
                    FROM owner_sessions s
                    INNER JOIN business_owners o ON o.id = s.owner_id
                    WHERE s.selector = :sel
                      AND s.owner_id = :oid
                      AND s.revoked_at IS NULL
                      AND s.expires_at >= :now
                    LIMIT 1
                ");
                $sStmt->execute([
                    ':sel' => $sessSelector,
                    ':oid' => $sessOwnerId,
                    ':now' => $nowSql,
                ]);
                $joined = $sStmt->fetch();
                $dbAuthVer = $joined ? max(1, (int)($joined['auth_version'] ?? 1)) : 0;

                if ($joined && (int)$joined['sess_av'] === $dbAuthVer && $sessAuthVer === $dbAuthVer) {
                    $pdo->prepare("UPDATE owner_sessions SET last_seen_at = :now WHERE id = :id")
                        ->execute([':now' => $nowSql, ':id' => (int)$joined['sess_row_id']]);
                    unset($joined['sess_row_id'], $joined['sess_av']);
                    self::autoLinkMatchingBusinesses($pdo, (int)$joined['id'], (string)$joined['email']);
                    return (array)$joined;
                }

                // Active PHP session was revoked or password/auth_version changed — purge local state & stale cookie
                self::clearLocalOwnerSessionState();
                if (!empty($_COOKIE[$cName]) && str_starts_with((string)$_COOKIE[$cName], 'v2.' . $sessSelector . '.')) {
                    self::setOwnerCookieValue('', time() - 3600);
                }
            }
        }

        // 2. Validate persistent v2.<selector>.<validator> cookie against server-side owner_sessions
        $rawCookie = trim((string)($_COOKIE[$cName] ?? ''));
        if ($rawCookie === '' && $cName !== 'bbiz_owner_session' && !empty($_COOKIE['bbiz_owner_session'])) {
            $rawCookie = trim((string)$_COOKIE['bbiz_owner_session']);
        }
        if ($rawCookie === '') {
            return null;
        }

        if (!preg_match('/^v2\.([a-f0-9]{24})\.([a-f0-9]{64})$/', $rawCookie, $m)) {
            // Reject legacy stateless cookies immediately (#165)
            self::setOwnerCookieValue('', time() - 3600);
            return null;
        }

        $selector = $m[1];
        $validator = $m[2];

        $cStmt = $pdo->prepare("
            SELECT * FROM owner_sessions
            WHERE selector = :sel
              AND revoked_at IS NULL
              AND expires_at >= :now
            LIMIT 1
        ");
        $cStmt->execute([':sel' => $selector, ':now' => $nowSql]);
        $sessRow = $cStmt->fetch();
        if (!$sessRow) {
            self::setOwnerCookieValue('', time() - 3600);
            return null;
        }

        $calcHash = hash('sha256', $validator);
        if (!hash_equals((string)$sessRow['validator_hash'], $calcHash)) {
            // Possible validator tampering on a known selector — revoke server-side row immediately
            $pdo->prepare("UPDATE owner_sessions SET revoked_at = :now WHERE id = :id")
                ->execute([':now' => $nowSql, ':id' => (int)$sessRow['id']]);
            self::setOwnerCookieValue('', time() - 3600);
            return null;
        }

        $oStmt = $pdo->prepare("SELECT * FROM business_owners WHERE id = :id LIMIT 1");
        $oStmt->execute([':id' => (int)$sessRow['owner_id']]);
        $owner = $oStmt->fetch();
        if (!$owner) {
            self::setOwnerCookieValue('', time() - 3600);
            return null;
        }

        $dbAuthVer = max(1, (int)($owner['auth_version'] ?? 1));
        if ((int)($sessRow['auth_version'] ?? 0) !== $dbAuthVer) {
            $pdo->prepare("UPDATE owner_sessions SET revoked_at = :now WHERE id = :id AND revoked_at IS NULL")
                ->execute([':now' => $nowSql, ':id' => (int)$sessRow['id']]);
            self::setOwnerCookieValue('', time() - 3600);
            return null;
        }

        // Valid persistent session — regenerate PHP session ID on cookie restore and extend rolling 30-day TTL
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            @session_regenerate_id(true);
        }
        $newExpTs = time() + self::SESSION_TTL_SECONDS;
        $newExpSql = gmdate('Y-m-d H:i:s', $newExpTs);
        $pdo->prepare("UPDATE owner_sessions SET expires_at = :exp, last_seen_at = :now WHERE id = :id")
            ->execute([
                ':exp' => $newExpSql,
                ':now' => $nowSql,
                ':id' => (int)$sessRow['id'],
            ]);

        $_SESSION['bbiz_owner_id'] = (int)$owner['id'];
        $_SESSION['bbiz_owner_email'] = strtolower(trim((string)$owner['email']));
        $_SESSION['bbiz_owner_auth_version'] = $dbAuthVer;
        $_SESSION['bbiz_owner_session_selector'] = $selector;
        self::setOwnerCookieValue($rawCookie, $newExpTs);

        self::autoLinkMatchingBusinesses($pdo, (int)$owner['id'], (string)$owner['email']);
        return (array)$owner;
    }

    /**
     * Require an authenticated owner or redirect to /owner/login.php.
     */
    public static function requireOwner(PDO $pdo): array
    {
        $owner = self::getCurrentOwner($pdo);
        if ($owner !== null) {
            return $owner;
        }
        if (!headers_sent()) {
            header('Location: /owner/login.php');
        }
        exit;
    }

    /**
     * Revoke all active server-side sessions for an owner (and optionally bump auth_version) (#165).
     */
    public static function revokeAllOwnerSessions(PDO $pdo, int $ownerId, bool $bumpAuthVersion = true): int
    {
        if ($ownerId <= 0) {
            return 0;
        }
        if ($bumpAuthVersion) {
            $pdo->prepare("UPDATE business_owners SET auth_version = COALESCE(auth_version, 1) + 1 WHERE id = :id")
                ->execute([':id' => $ownerId]);
        }
        $stmt = $pdo->prepare("UPDATE owner_sessions SET revoked_at = :now WHERE owner_id = :oid AND revoked_at IS NULL");
        $stmt->execute([
            ':now' => gmdate('Y-m-d H:i:s'),
            ':oid' => $ownerId,
        ]);
        return $stmt->rowCount();
    }

    /**
     * Sign out the current device session, revoking its server-side `owner_sessions` token and rotating PHP session ID (#165).
     */
    public static function logoutOwner(?PDO $pdo = null): void
    {
        self::startSecureSession();

        $cName = self::cookieName();
        $selector = trim((string)($_SESSION['bbiz_owner_session_selector'] ?? ''));
        $cookieRaw = (string)($_COOKIE[$cName] ?? ($_COOKIE['bbiz_owner_session'] ?? ''));
        if ($selector === '' && $cookieRaw !== '') {
            if (preg_match('/^v2\.([a-f0-9]{24})\.[a-f0-9]{64}$/', $cookieRaw, $m)) {
                $selector = $m[1];
            }
        }

        if ($selector !== '') {
            try {
                $conn = $pdo ?? Database::getConnection();
                $conn->prepare("UPDATE owner_sessions SET revoked_at = :now WHERE selector = :sel AND revoked_at IS NULL")
                    ->execute([':now' => gmdate('Y-m-d H:i:s'), ':sel' => $selector]);
            } catch (\Throwable $e) {
                error_log('[OwnerAuth::logoutOwner] Session revoke skipped: ' . $e->getMessage());
            }
        }

        unset(
            $_SESSION['bbiz_owner_id'],
            $_SESSION['bbiz_owner_email'],
            $_SESSION['bbiz_owner_auth_version'],
            $_SESSION['bbiz_owner_session_selector'],
            $_SESSION['bbiz_pending_claim_biz_id'],
            $_SESSION['bbiz_verified_claim'],
            $_SESSION['bbiz_self_submitted_pending'],
            $_SESSION['csrf_token'],
            $_SESSION['bbiz_google_oauth_states'],
            $_SESSION['bbiz_google_oauth_state'],
            $_SESSION['bbiz_google_oauth_redirect_uri']
        );

        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            @session_regenerate_id(true);
        }
        self::setOwnerCookieValue('', time() - 3600);
    }

    /**
     * Set or update an owner's password, bumping `auth_version` and revoking all prior persistent sessions (#119, #165).
     */
    public static function setOwnerPassword(PDO $pdo, int $ownerId, string $plainPassword): void
    {
        if ($ownerId <= 0) {
            throw new \InvalidArgumentException('Invalid owner account.');
        }
        if (mb_strlen($plainPassword) < 8) {
            throw new \InvalidArgumentException('Password must be at least 8 characters long.');
        }
        $hash = password_hash($plainPassword, PASSWORD_DEFAULT);
        $pdo->prepare("
            UPDATE business_owners
            SET password_hash = :ph,
                auth_version = COALESCE(auth_version, 1) + 1
            WHERE id = :id
        ")->execute([':ph' => $hash, ':id' => $ownerId]);

        $pdo->prepare("UPDATE owner_sessions SET revoked_at = :now WHERE owner_id = :oid AND revoked_at IS NULL")
            ->execute([':now' => gmdate('Y-m-d H:i:s'), ':oid' => $ownerId]);
    }

    /**
     * Privacy-safe email masker (e.g. justinake@yahoo.com -> j•••••••e@yahoo.com) (#152, #154).
     */
    public static function maskEmailAddress(string $email): string
    {
        $clean = strtolower(trim($email));
        if ($clean === '' || !str_contains($clean, '@')) {
            return '';
        }
        [$local, $domain] = explode('@', $clean, 2);
        $len = mb_strlen($local);
        if ($len <= 1) {
            $maskedLocal = $local . '••';
        } elseif ($len === 2) {
            $maskedLocal = mb_substr($local, 0, 1) . '••';
        } else {
            $dots = str_repeat('•', min(8, max(3, $len - 2)));
            $maskedLocal = mb_substr($local, 0, 1) . $dots . mb_substr($local, -1);
        }
        return $maskedLocal . '@' . $domain;
    }

    /**
     * Return deduplicated, privacy-masked email hints that can manage a business (#152, #154, #164).
     * Never advertises wildcard corporate domain (*@domain) hints.
     *
     * @return list<string>
     */
    /**
     * Batch-load privacy-masked owner email hints for multiple businesses in at most 2 SQL queries (#234 R3-LOW-02).
     *
     * @param int[] $businessIds
     * @return array<int, list<string>>
     */
    public static function getMaskedOwnerEmailHintsForBusinesses(PDO $pdo, array $businessIds, bool $requireApproved = false): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $businessIds), static fn(int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
        $bStmt = $pdo->prepare("SELECT id, status, owner_email FROM businesses WHERE id IN ({$placeholders})");
        $bStmt->execute($cleanIds);
        $bizRows = [];
        foreach ($bStmt->fetchAll() as $bRow) {
            $bid = (int)$bRow['id'];
            if ($requireApproved && strtolower(trim((string)($bRow['status'] ?? ''))) !== 'approved') {
                continue;
            }
            $bizRows[$bid] = $bRow;
        }
        if ($bizRows === []) {
            return [];
        }

        $eligibleIds = array_keys($bizRows);
        $elPlaceholders = implode(',', array_fill(0, count($eligibleIds), '?'));
        $lStmt = $pdo->prepare("
            SELECT l.business_id, o.email
            FROM business_owner_links l
            INNER JOIN business_owners o ON o.id = l.owner_id
            WHERE l.business_id IN ({$elPlaceholders})
            ORDER BY l.id ASC
        ");
        $lStmt->execute($eligibleIds);
        $linkedEmailsByBiz = [];
        foreach ($lStmt->fetchAll() as $lr) {
            $bid = (int)$lr['business_id'];
            $em = strtolower(trim((string)($lr['email'] ?? '')));
            if ($em !== '') {
                $linkedEmailsByBiz[$bid][] = $em;
            }
        }

        $out = [];
        foreach ($bizRows as $bid => $bRow) {
            $rawEmails = $linkedEmailsByBiz[$bid] ?? [];
            $ownVal = strtolower(trim((string)($bRow['owner_email'] ?? '')));
            if ($ownVal !== '' && filter_var($ownVal, FILTER_VALIDATE_EMAIL)) {
                $rawEmails[] = $ownVal;
            }
            $seen = [];
            $hints = [];
            foreach ($rawEmails as $em) {
                if (isset($seen[$em])) {
                    continue;
                }
                $seen[$em] = true;
                $masked = self::maskEmailAddress($em);
                if ($masked !== '') {
                    $hints[] = $masked;
                }
            }
            $out[$bid] = $hints;
        }
        return $out;
    }

    public static function getMaskedOwnerEmailHintsForBusiness(PDO $pdo, int $businessId, bool $requireApproved = false): array
    {
        if ($businessId <= 0) {
            return [];
        }
        $batch = self::getMaskedOwnerEmailHintsForBusinesses($pdo, [$businessId], $requireApproved);
        return $batch[$businessId] ?? [];
    }

    /**
     * Look up an existing business_owners record by ID (#152).
     */
    public static function getOwnerById(PDO $pdo, int $ownerId): ?array
    {
        if ($ownerId <= 0) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT * FROM business_owners WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $ownerId]);
        $row = $stmt->fetch();
        return $row ? (array)$row : null;
    }

    public static function findOwnerByEmail(PDO $pdo, string $email): ?array
    {
        $norm = strtolower(trim($email));
        if ($norm === '' || !filter_var($norm, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT * FROM business_owners WHERE LOWER(email) = :em LIMIT 1");
        $stmt->execute([':em' => $norm]);
        $row = $stmt->fetch();
        return $row ? (array)$row : null;
    }

    /**
     * Record adult-only (18+) age attestation timestamp under Kenya DPA 2019 (#455 M-08).
     */
    public static function recordAgeAttestation(PDO $pdo, int $ownerId): void
    {
        if ($ownerId <= 0) {
            return;
        }
        $stmt = $pdo->prepare("UPDATE business_owners SET age_attested_at = CURRENT_TIMESTAMP WHERE id = :id");
        $stmt->execute([':id' => $ownerId]);
    }

    /**
     * Record a pending listing submitted in the current browser session (#162).
     */
    public static function recordSelfSubmittedPendingInSession(int $businessId, string $submitterEmail): void
    {
        $norm = strtolower(trim($submitterEmail));
        if ($businessId <= 0 || $norm === '' || !filter_var($norm, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        self::startSecureSession();
        $items = is_array($_SESSION['bbiz_self_submitted_pending'] ?? null)
            ? $_SESSION['bbiz_self_submitted_pending']
            : [];
        $items[(string)$businessId] = [
            'biz_id' => $businessId,
            'email' => $norm,
            'recorded_at' => time(),
        ];
        $_SESSION['bbiz_self_submitted_pending'] = $items;
    }

    /**
     * Link any pending submissions initiated in this exact browser session once $ownerEmail is authenticated (#162).
     *
     * @return list<int>
     */
    public static function linkSessionSubmittedPendingBusinesses(PDO $pdo, int $ownerId, string $ownerEmail): array
    {
        $normOwner = strtolower(trim($ownerEmail));
        if ($ownerId <= 0 || $normOwner === '' || !filter_var($normOwner, FILTER_VALIDATE_EMAIL)) {
            return [];
        }
        self::startSecureSession();
        $items = $_SESSION['bbiz_self_submitted_pending'] ?? null;
        if (!is_array($items) || empty($items)) {
            return [];
        }

        $linked = [];
        $remaining = [];
        $chkStmt = $pdo->prepare("
            SELECT b.id
            FROM business_vetting_queue v
            INNER JOIN businesses b ON b.id = v.business_id
            WHERE v.business_id = :bid
              AND LOWER(v.submitter_email) = :em
              AND b.status = 'pending'
            LIMIT 1
        ");
        $updEmail = $pdo->prepare("
            UPDATE businesses
            SET owner_email = CASE WHEN owner_email IS NULL OR owner_email = '' THEN :em ELSE owner_email END
            WHERE id = :bid
        ");

        foreach ($items as $key => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $bid = (int)($entry['biz_id'] ?? 0);
            $recEm = strtolower(trim((string)($entry['email'] ?? '')));
            $recAt = (int)($entry['recorded_at'] ?? 0);
            if ($bid <= 0 || $recEm === '' || ($recAt > 0 && (time() - $recAt) > 86400)) {
                continue;
            }
            if (!hash_equals($normOwner, $recEm)) {
                $remaining[(string)$key] = $entry;
                continue;
            }
            $chkStmt->execute([':bid' => $bid, ':em' => $normOwner]);
            if ($chkStmt->fetchColumn()) {
                $updEmail->execute([':em' => $normOwner, ':bid' => $bid]);
                self::linkOwnerToBusiness($pdo, $ownerId, $bid, 'verified_submitter_signin');
                $linked[] = $bid;
            }
        }

        if (empty($remaining)) {
            unset($_SESSION['bbiz_self_submitted_pending']);
        } else {
            $_SESSION['bbiz_self_submitted_pending'] = $remaining;
        }

        return $linked;
    }

    public static function findPendingSubmissionBusinessIdForEmail(PDO $pdo, string $email): ?int
    {
        $norm = strtolower(trim($email));
        if ($norm === '' || !filter_var($norm, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $stmt = $pdo->prepare("
            SELECT v.business_id
            FROM business_vetting_queue v
            INNER JOIN businesses b ON b.id = v.business_id
            WHERE LOWER(v.submitter_email) = :em
              AND b.status = 'pending'
            ORDER BY v.business_id DESC
            LIMIT 1
        ");
        $stmt->execute([':em' => $norm]);
        $bid = (int)($stmt->fetchColumn() ?: 0);
        return $bid > 0 ? $bid : null;
    }

    /**
     * Check if an email belongs to an existing owner OR exactly matches a business's owner_email or email_public (#152, #164).
     * Corporate domain similarity alone does NOT qualify as a recognized owner email.
     */
    public static function isRecognizedOwnerEmail(PDO $pdo, string $email): bool
    {
        $norm = strtolower(trim($email));
        if ($norm === '' || !filter_var($norm, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        if (self::findOwnerByEmail($pdo, $norm) !== null) {
            return true;
        }

        $stmt = $pdo->prepare("
            SELECT 1
            FROM businesses
            WHERE status IN ('approved', 'pending', 'quarantined_dpa')
              AND LOWER(owner_email) = :em
            LIMIT 1
        ");
        $stmt->execute([':em' => $norm]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Issue a single-use 6-digit numeric verification code (15-minute TTL) for setting or resetting an owner password (#152).
     *
     * @return array{code:string,expires_at:int,email:string}
     */
    public static function issuePasswordOtp(PDO $pdo, string $email, ?int $claimBusinessId = null): array
    {
        $normEmail = strtolower(trim($email));
        if ($normEmail === '' || !filter_var($normEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Please enter a valid email address.');
        }

        $code = sprintf('%06d', random_int(100000, 999999));
        $secret = Database::env('APP_HMAC_SECRET', 'dev_fallback_secret_key_32_bytes_min_len');
        $tokenHash = hash_hmac('sha256', "otp6|{$normEmail}|{$code}", $secret);
        $now = time();
        $expiresAt = $now + 900; // 15 minutes

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->prepare("UPDATE owner_auth_tokens SET used_at = :now WHERE LOWER(email) = :em AND used_at IS NULL")
                ->execute([':now' => $now, ':em' => $normEmail]);

            $pdo->prepare("
                INSERT INTO owner_auth_tokens (email, token_hash, claim_business_id, expires_at, failed_attempts, created_at)
                VALUES (:em, :th, :cbid, :exp, 0, CURRENT_TIMESTAMP)
            ")->execute([
                ':em' => $normEmail,
                ':th' => $tokenHash,
                ':cbid' => ($claimBusinessId !== null && $claimBusinessId > 0) ? $claimBusinessId : null,
                ':exp' => $expiresAt,
            ]);

            if ($ownTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'code' => $code,
            'expires_at' => $expiresAt,
            'email' => $normEmail,
        ];
    }

    public static function verifyOtpAndSetPassword(PDO $pdo, string $email, string $submittedCode, string $newPassword): ?array
    {
        $normEmail = strtolower(trim($email));
        $digits = preg_replace('/\D+/', '', $submittedCode) ?? '';
        if ($normEmail === '' || strlen($digits) !== 6) {
            return null;
        }
        if (mb_strlen($newPassword) < 8) {
            throw new \InvalidArgumentException('Password must be at least 8 characters long.');
        }

        $secret = Database::env('APP_HMAC_SECRET', 'dev_fallback_secret_key_32_bytes_min_len');
        $expectedHash = hash_hmac('sha256', "otp6|{$normEmail}|{$digits}", $secret);
        $now = time();

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $activeStmt = $pdo->prepare("
                SELECT * FROM owner_auth_tokens
                WHERE LOWER(email) = :em
                  AND used_at IS NULL
                  AND expires_at >= :now
                ORDER BY id DESC
                LIMIT 1
            ");
            $activeStmt->execute([
                ':em' => $normEmail,
                ':now' => $now,
            ]);
            $row = $activeStmt->fetch();
            if (!$row) {
                if ($ownTx) {
                    $pdo->rollBack();
                }
                return null;
            }

            $tokenId = (int)$row['id'];
            $failedAttempts = (int)($row['failed_attempts'] ?? 0);
            if ($failedAttempts >= self::MAX_OTP_FAILED_ATTEMPTS) {
                $pdo->prepare("UPDATE owner_auth_tokens SET used_at = :now WHERE id = :id AND used_at IS NULL")
                    ->execute([':now' => $now, ':id' => $tokenId]);
                if ($ownTx) {
                    $pdo->commit();
                }
                return null;
            }

            if (!hash_equals((string)$row['token_hash'], $expectedHash)) {
                $nextFailures = $failedAttempts + 1;
                if ($nextFailures >= self::MAX_OTP_FAILED_ATTEMPTS) {
                    $pdo->prepare("
                        UPDATE owner_auth_tokens
                        SET failed_attempts = failed_attempts + 1,
                            used_at = :now
                        WHERE id = :id AND used_at IS NULL
                    ")->execute([':now' => $now, ':id' => $tokenId]);
                } else {
                    $pdo->prepare("
                        UPDATE owner_auth_tokens
                        SET failed_attempts = failed_attempts + 1
                        WHERE id = :id AND used_at IS NULL
                    ")->execute([':id' => $tokenId]);
                }
                if ($ownTx) {
                    $pdo->commit();
                }
                return null;
            }

            $consume = $pdo->prepare("
                UPDATE owner_auth_tokens
                SET used_at = :now
                WHERE id = :id
                  AND used_at IS NULL
                  AND expires_at >= :now_chk
                  AND failed_attempts < :max_att
            ");
            $consume->execute([
                ':now' => $now,
                ':id' => $tokenId,
                ':now_chk' => $now,
                ':max_att' => self::MAX_OTP_FAILED_ATTEMPTS,
            ]);
            if ($consume->rowCount() !== 1) {
                if ($ownTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return null;
            }

            $owner = self::upsertOwner($pdo, $normEmail);
            self::setOwnerPassword($pdo, (int)$owner['id'], $newPassword);

            $claimBizId = !empty($row['claim_business_id']) ? (int)$row['claim_business_id'] : 0;
            if ($claimBizId > 0) {
                $vStmt = $pdo->prepare("SELECT 1 FROM business_vetting_queue WHERE business_id = :bid AND LOWER(submitter_email) = :em LIMIT 1");
                $vStmt->execute([':bid' => $claimBizId, ':em' => $normEmail]);
                $matchesPendingSubmission = (bool)$vStmt->fetchColumn();

                if ($matchesPendingSubmission || self::isEmailEligibleForClaim($pdo, $claimBizId, $normEmail)) {
                    self::linkOwnerToBusiness($pdo, (int)$owner['id'], $claimBizId, 'otp_password_setup');
                }
            }

            if ($ownTx) {
                $pdo->commit();
            }
            return self::getOwnerById($pdo, (int)$owner['id']);
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Authenticate an owner using email and password from any device (#119).
     */
    public static function authenticateWithPassword(PDO $pdo, string $email, string $plainPassword): ?array
    {
        $normEmail = strtolower(trim($email));
        if ($normEmail === '' || $plainPassword === '' || !filter_var($normEmail, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT * FROM business_owners WHERE LOWER(email) = :em LIMIT 1");
        $stmt->execute([':em' => $normEmail]);
        $owner = $stmt->fetch();
        if (!$owner || empty($owner['password_hash'])) {
            return null;
        }
        if (!password_verify($plainPassword, (string)$owner['password_hash'])) {
            return null;
        }
        $pdo->prepare("UPDATE business_owners SET last_login_at = CURRENT_TIMESTAMP WHERE id = :id")
            ->execute([':id' => (int)$owner['id']]);
        self::autoLinkMatchingBusinesses($pdo, (int)$owner['id'], $normEmail);

        $out = $pdo->prepare("SELECT * FROM business_owners WHERE id = :id");
        $out->execute([':id' => (int)$owner['id']]);
        return (array)$out->fetch();
    }

    public static function getGoogleClientId(?PDO $pdo = null): string
    {
        $conn = $pdo ?? Database::getConnection();
        return trim(Database::getSetting($conn, 'GOOGLE_CLIENT_ID', ''));
    }

    public static function getGoogleClientSecret(?PDO $pdo = null): string
    {
        $conn = $pdo ?? Database::getConnection();
        return trim(Database::getSetting($conn, 'GOOGLE_CLIENT_SECRET', ''));
    }

    public static function isGoogleSsoConfigured(?PDO $pdo = null): bool
    {
        $clientId = self::getGoogleClientId($pdo);
        $clientSecret = self::getGoogleClientSecret($pdo);
        return $clientId !== '' && $clientSecret !== '';
    }

    /**
     * Compute canonical Google OAuth redirect URI matching the active request host (#468):
     * Avoids domain-hopping between apex and www (which drops host-only cookies).
     */
    public static function getGoogleRedirectUri(): string
    {
        $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
        if ($host !== '') {
            $hostOnly = explode(':', $host)[0];
            $scheme = self::isHttpsRequest() ? 'https' : 'http';
            return "{$scheme}://{$hostOnly}/owner/google-callback.php";
        }
        $baseUrl = rtrim(Database::env('APP_URL', 'https://www.busherianbiasharas.com'), '/');
        return "{$baseUrl}/owner/google-callback.php";
    }

    public static function getGoogleAuthorizationUrl(string $stateToken, ?PDO $pdo = null, ?string $redirectUri = null): string
    {
        $clientId = self::getGoogleClientId($pdo);
        $resolvedUri = $redirectUri ?: self::getGoogleRedirectUri();

        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $resolvedUri,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $stateToken,
            'access_type' => 'online',
            'prompt' => 'select_account',
        ]);
    }

    public static function exchangeGoogleCodeForProfile(string $code, ?PDO $pdo = null, ?string $redirectUri = null): ?array
    {
        if (!self::isGoogleSsoConfigured($pdo) || !function_exists('curl_init')) {
            return null;
        }
        $clientId = self::getGoogleClientId($pdo);
        $clientSecret = self::getGoogleClientSecret($pdo);
        $resolvedUri = $redirectUri ?: ($_SESSION['bbiz_google_oauth_redirect_uri'] ?? self::getGoogleRedirectUri());

        $ch = curl_init('https://oauth2.googleapis.com/token');
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'code' => $code,
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'redirect_uri' => $resolvedUri,
                'grant_type' => 'authorization_code',
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $rawTokenResp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if (!is_string($rawTokenResp) || $httpCode !== 200) {
            error_log("[GoogleAuth] Token exchange failed: httpCode={$httpCode} curlErr={$curlErr} uri={$resolvedUri} response={$rawTokenResp}");
            return null;
        }
        $tokenData = json_decode($rawTokenResp, true);
        $accessToken = (string)($tokenData['access_token'] ?? '');
        if ($accessToken === '') {
            error_log("[GoogleAuth] Access token missing in token response");
            return null;
        }

        $uch = curl_init('https://openidconnect.googleapis.com/v1/userinfo');
        if ($uch === false) {
            return null;
        }
        curl_setopt_array($uch, [
            CURLOPT_HTTPHEADER => ["Authorization: Bearer {$accessToken}"],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $rawUser = curl_exec($uch);
        $uCode = (int)curl_getinfo($uch, CURLINFO_HTTP_CODE);
        $uErr = curl_error($uch);
        curl_close($uch);

        if (!is_string($rawUser) || $uCode !== 200) {
            error_log("[GoogleAuth] UserInfo request failed: uCode={$uCode} curlErr={$uErr}");
            return null;
        }
        $userData = json_decode($rawUser, true);
        if (!is_array($userData) || empty($userData['email']) || empty($userData['email_verified'])) {
            error_log("[GoogleAuth] User data missing or email not verified");
            return null;
        }

        return [
            'email' => strtolower(trim((string)$userData['email'])),
            'name' => trim((string)($userData['name'] ?? '')),
            'sub' => trim((string)($userData['sub'] ?? '')),
        ];
    }

    /**
     * Build a structured subject-access / data-portability export for a verified Owner Account (Kenya DPA ss. 26, 38; #215 M-07).
     */
    public static function exportOwnerPersonalData(PDO $pdo, int $ownerId): array
    {
        $owner = self::getOwnerById($pdo, $ownerId);
        if ($owner === null) {
            throw new \RuntimeException('Owner account not found.');
        }
        $normEmail = strtolower(trim((string)$owner['email']));

        $sessStmt = $pdo->prepare("
            SELECT selector, auth_version, user_agent_summary, created_at, last_seen_at, expires_at, revoked_at
            FROM owner_sessions
            WHERE owner_id = :oid
            ORDER BY id DESC
        ");
        $sessStmt->execute([':oid' => $ownerId]);
        $sessions = $sessStmt->fetchAll() ?: [];

        $bizStmt = $pdo->prepare("
            SELECT b.*, l.linked_via, l.created_at AS linked_at
            FROM business_owner_links l
            INNER JOIN businesses b ON b.id = l.business_id
            WHERE l.owner_id = :oid
            ORDER BY b.business_number ASC
        ");
        $bizStmt->execute([':oid' => $ownerId]);
        $linkedBusinesses = $bizStmt->fetchAll() ?: [];

        $linkedBizIdsForExport = array_values(array_unique(array_map(
            static fn(array $r): int => (int)($r['id'] ?? 0),
            $linkedBusinesses
        )));
        $adminEmailNorm = strtolower(trim(Database::env('ADMIN_EMAIL', 'admin@busherianbiasharas.com')));
        $redactThirdPartyEmails = static function (?string $text) use ($normEmail, $adminEmailNorm): ?string {
            if ($text === null || $text === '') {
                return $text;
            }
            return (string)preg_replace_callback(
                '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
                static function (array $m) use ($normEmail, $adminEmailNorm): string {
                    $found = strtolower($m[0]);
                    if ($found === $normEmail || $found === $adminEmailNorm) {
                        return $m[0];
                    }
                    return '[redacted-third-party-email]';
                },
                $text
            );
        };

        if ($linkedBizIdsForExport !== []) {
            $inTd = implode(',', array_map('intval', $linkedBizIdsForExport));
            $tdStmt = $pdo->prepare("
                SELECT id, business_id, requester_name, requester_email, reason, status, created_at, resolved_at
                FROM takedown_requests
                WHERE LOWER(requester_email) = :em OR business_id IN ({$inTd})
                ORDER BY id DESC
            ");
        } else {
            $tdStmt = $pdo->prepare("
                SELECT id, business_id, requester_name, requester_email, reason, status, created_at, resolved_at
                FROM takedown_requests
                WHERE LOWER(requester_email) = :em
                ORDER BY id DESC
            ");
        }
        $tdStmt->execute([':em' => $normEmail]);
        $rawTakedowns = $tdStmt->fetchAll() ?: [];
        $takedowns = [];
        foreach ($rawTakedowns as $tdRow) {
            $reqEm = strtolower(trim((string)($tdRow['requester_email'] ?? '')));
            if ($reqEm !== '' && $reqEm !== $normEmail) {
                $tdRow['requester_name'] = '[redacted-third-party]';
                $tdRow['requester_email'] = '[redacted-third-party-email]';
                $tdRow['reason'] = '[third-party report text redacted per Kenya DPA s. 38]';
            }
            $takedowns[] = $tdRow;
        }

        $likePattern = '%' . str_replace(['%', '_'], ['\%', '\_'], $normEmail) . '%';
        if ($linkedBizIdsForExport !== []) {
            $inMail = implode(',', array_map('intval', $linkedBizIdsForExport));
            $mailStmt = $pdo->prepare("
                SELECT id, business_id, recipient_email, reply_to, subject, body_html, status, created_at, sent_at
                FROM email_outbox
                WHERE (
                    LOWER(recipient_email) = :em1
                    OR LOWER(reply_to) = :em2
                    OR business_id IN ({$inMail})
                    OR (LOWER(recipient_email) = :adm AND (LOWER(body_html) LIKE :lk1 OR LOWER(subject) LIKE :lk2))
                )
                AND LOWER(subject) NOT LIKE '%[review required]%'
                AND LOWER(subject) NOT LIKE '%[moderation]%'
                AND LOWER(body_html) NOT LIKE '%review-action.php%'
                ORDER BY id DESC
            ");
            $mailStmt->execute([
                ':em1' => $normEmail,
                ':em2' => $normEmail,
                ':adm' => $adminEmailNorm,
                ':lk1' => $likePattern,
                ':lk2' => $likePattern,
            ]);
        } else {
            $mailStmt = $pdo->prepare("
                SELECT id, business_id, recipient_email, reply_to, subject, body_html, status, created_at, sent_at
                FROM email_outbox
                WHERE (
                    LOWER(recipient_email) = :em1
                    OR LOWER(reply_to) = :em2
                    OR (LOWER(recipient_email) = :adm AND (LOWER(body_html) LIKE :lk1 OR LOWER(subject) LIKE :lk2))
                )
                AND LOWER(subject) NOT LIKE '%[review required]%'
                AND LOWER(subject) NOT LIKE '%[moderation]%'
                AND LOWER(body_html) NOT LIKE '%review-action.php%'
                ORDER BY id DESC
            ");
            $mailStmt->execute([
                ':em1' => $normEmail,
                ':em2' => $normEmail,
                ':adm' => $adminEmailNorm,
                ':lk1' => $likePattern,
                ':lk2' => $likePattern,
            ]);
        }
        $rawCorrespondence = $mailStmt->fetchAll() ?: [];
        $correspondence = [];
        foreach ($rawCorrespondence as $mRow) {
            $mRow['recipient_email'] = $redactThirdPartyEmails((string)($mRow['recipient_email'] ?? ''));
            $mRow['reply_to'] = isset($mRow['reply_to']) ? $redactThirdPartyEmails((string)$mRow['reply_to']) : null;
            $mRow['subject'] = $redactThirdPartyEmails((string)($mRow['subject'] ?? ''));
            $rawReplyTo = strtolower(trim((string)($mRow['reply_to'] ?? '')));
            $bodySanitized = $redactThirdPartyEmails((string)($mRow['body_html'] ?? ''));
            if ($bodySanitized !== null && $bodySanitized !== '') {
                $bodySanitized = (string)preg_replace('/(?:[?&]|&amp;)(?:token|sig|code|jti|nonce|action_token)=[^&"\'\s<>]+/i', '&[redacted-token]', $bodySanitized);
                $bodySanitized = (string)preg_replace('#https?://[^\s"\'<>]+/admin/[^\s"\'<>]*#i', '[redacted-admin-link]', $bodySanitized);
                if ($rawReplyTo !== $normEmail) {
                    $bodySanitized = (string)preg_replace('#<span data-visitor-pii=[\'"]1[\'"]>.*?</span>#is', '[redacted-third-party-inquiry-detail]', $bodySanitized);
                }
            }
            $mRow['body_html'] = $bodySanitized;
            $correspondence[] = $mRow;
        }

        $catStmt = $pdo->prepare("
            SELECT id, name, slug, status, created_at
            FROM categories
            WHERE LOWER(submitted_by_email) = :em
            ORDER BY id DESC
        ");
        $catStmt->execute([':em' => $normEmail]);
        $submittedCategories = $catStmt->fetchAll() ?: [];

        $recStmt = $pdo->prepare("
            SELECT r.id, r.business_id, b.name AS business_name, r.recommender_name, r.recommender_school, r.recommender_year, r.is_verified_alumnus, r.created_at
            FROM business_recommendations r
            LEFT JOIN businesses b ON b.id = r.business_id
            WHERE r.owner_id = :oid
            ORDER BY r.id DESC
        ");
        $recStmt->execute([':oid' => $ownerId]);
        $recommendations = $recStmt->fetchAll() ?: [];

        return [
            'exported_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'privacy_notice_version' => VettingPurger::PRIVACY_NOTICE_VERSION,
            'owner_profile' => [
                'id' => (int)$owner['id'],
                'email' => $normEmail,
                'full_name' => $owner['full_name'] ?? null,
                'phone' => $owner['phone'] ?? null,
                'google_sso_linked' => !empty($owner['google_sub']),
                'password_configured' => !empty($owner['password_hash']),
                'auth_version' => (int)($owner['auth_version'] ?? 1),
                'created_at' => $owner['created_at'] ?? null,
                'last_login_at' => $owner['last_login_at'] ?? null,
            ],
            'linked_businesses' => $linkedBusinesses,
            'sessions' => $sessions,
            'recommendations' => $recommendations,
            'takedown_requests' => $takedowns,
            'correspondence_metadata' => $correspondence,
            'submitted_categories' => $submittedCategories,
        ];
    }

    /**
     * Subject-level Owner Account & Personal Data Erasure (Kenya DPA s. 40; #215 M-07).
     * Preserves co-owned businesses (detaching only this owner), optionally deletes sole-owned listings,
     * scrubs auth tokens, sessions, category submitter email, takedown PII, and outbox correspondence,
     * and verifies complete media removal on disk.
     */
    public static function deleteOwnerAccountAndData(
        PDO $pdo,
        int $ownerId,
        bool $deleteSoleOwnedListings = false,
        ?string $clientIp = null
    ): array {
        $owner = self::getOwnerById($pdo, $ownerId);
        if ($owner === null) {
            throw new \RuntimeException('Owner account not found.');
        }
        $normEmail = strtolower(trim((string)$owner['email']));

        $soleBizIds = [];
        $coOwnedBizIds = [];
        $solePhotosCheck = [];

        $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM business_owner_links WHERE business_id = :bid AND owner_id != :oid");
        $coEmailStmt = $pdo->prepare("
            SELECT o.email
            FROM business_owner_links l
            INNER JOIN business_owners o ON o.id = l.owner_id
            WHERE l.business_id = :bid AND l.owner_id != :oid
            ORDER BY l.id ASC
            LIMIT 1
        ");
        $phStmt = $pdo->prepare("SELECT photos_json FROM businesses WHERE id = :id LIMIT 1");

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Serialize concurrent claim/detach & business edits BEFORE classifying sole-owned vs co-owned (#242 M-02)
            VettingPurger::acquireNamedSequenceLock($pdo, 'owner_erasure_lock');
            $linksStmt = $pdo->prepare("
                SELECT business_id
                FROM business_owner_links
                WHERE owner_id = :oid
                ORDER BY business_id ASC
            ");
            $linksStmt->execute([':oid' => $ownerId]);
            $linkedBizIds = array_values(array_unique(array_map('intval', array_column($linksStmt->fetchAll() ?: [], 'business_id'))));
            sort($linkedBizIds);
            foreach ($linkedBizIds as $bid) {
                VettingPurger::acquireBusinessLifecycleLock($pdo, $bid);
            }
            foreach ($linkedBizIds as $bid) {
                $cntStmt->execute([':bid' => $bid, ':oid' => $ownerId]);
                $otherOwnersCount = (int)$cntStmt->fetchColumn();
                if ($otherOwnersCount > 0) {
                    $coOwnedBizIds[] = $bid;
                } else {
                    $soleBizIds[] = $bid;
                    if ($deleteSoleOwnedListings) {
                        $phStmt->execute([':id' => $bid]);
                        $pRow = $phStmt->fetch();
                        $solePhotosCheck[$bid] = is_array($pRow) && is_string($pRow['photos_json'] ?? null) ? $pRow['photos_json'] : null;
                    }
                }
            }
            // 1. Co-owned businesses: preserve listing & co-owner rights, detach this owner, rotate owner_email if matching
            foreach ($coOwnedBizIds as $coBid) {
                $coEmailStmt->execute([':bid' => $coBid, ':oid' => $ownerId]);
                $replacementOwnerEmail = strtolower(trim((string)($coEmailStmt->fetchColumn() ?: ''))) ?: null;
                $pdo->prepare("
                    UPDATE businesses
                    SET owner_email = CASE WHEN LOWER(owner_email) = :em THEN :rep ELSE owner_email END
                    WHERE id = :bid
                ")->execute([
                    ':em' => $normEmail,
                    ':rep' => $replacementOwnerEmail,
                    ':bid' => $coBid,
                ]);
                $pdo->prepare("DELETE FROM business_owner_links WHERE business_id = :bid AND owner_id = :oid")
                    ->execute([':bid' => $coBid, ':oid' => $ownerId]);
            }

            // 2. Sole-owned businesses: delete completely if requested, otherwise detach & clear personal owner_email
            $deletedSoleIds = [];
            foreach ($soleBizIds as $sBid) {
                if ($deleteSoleOwnedListings) {
                    if (VettingPurger::deleteBusiness($pdo, $sBid, 'owner_account_erasure', 'erased_owner', $clientIp)) {
                        $deletedSoleIds[] = $sBid;
                    }
                } else {
                    $pdo->prepare("
                        UPDATE businesses
                        SET owner_email = CASE WHEN LOWER(owner_email) = :em THEN NULL ELSE owner_email END
                        WHERE id = :bid
                    ")->execute([':em' => $normEmail, ':bid' => $sBid]);
                    $pdo->prepare("DELETE FROM business_owner_links WHERE business_id = :bid AND owner_id = :oid")
                        ->execute([':bid' => $sBid, ':oid' => $ownerId]);
                }
            }

            // Also scrub owner_email on any unlinked businesses pointing to this subject email
            $pdo->prepare("UPDATE businesses SET owner_email = NULL WHERE LOWER(owner_email) = :em")
                ->execute([':em' => $normEmail]);

            // 3. Delete pending vetting rows submitted by this email
            $pdo->prepare("DELETE FROM business_vetting_queue WHERE LOWER(submitter_email) = :em")
                ->execute([':em' => $normEmail]);

            // 4. Delete authentication tokens & sessions
            $delTok = $pdo->prepare("DELETE FROM owner_auth_tokens WHERE LOWER(email) = :em");
            $delTok->execute([':em' => $normEmail]);
            $authTokensDeleted = $delTok->rowCount();

            $delSess = $pdo->prepare("DELETE FROM owner_sessions WHERE owner_id = :oid");
            $delSess->execute([':oid' => $ownerId]);
            $sessionsDeleted = $delSess->rowCount();

            // 5. Scrub category submission attribution
            $updCat = $pdo->prepare("UPDATE categories SET submitted_by_email = NULL WHERE LOWER(submitted_by_email) = :em");
            $updCat->execute([':em' => $normEmail]);
            $categoriesScrubbed = $updCat->rowCount();

            // 6. Redact email_outbox correspondence addressed to/from this subject AND scrub subject PII inside admin-addressed notifications (#241 M-01)
            $updMail = $pdo->prepare("
                UPDATE email_outbox
                SET recipient_email = CASE WHEN LOWER(recipient_email) = :em1 THEN 'erased@subject-erasure.invalid' ELSE recipient_email END,
                    reply_to = CASE WHEN LOWER(reply_to) = :em2 THEN NULL ELSE reply_to END,
                    subject = '[ERASED PER KENYA DPA S.40 REQUEST]',
                    body_html = '[ERASED PER KENYA DPA S.40 SUBJECT ERASURE]'
                WHERE LOWER(recipient_email) = :em3 OR LOWER(reply_to) = :em4
            ");
            $updMail->execute([
                ':em1' => $normEmail,
                ':em2' => $normEmail,
                ':em3' => $normEmail,
                ':em4' => $normEmail,
            ]);
            $outboxScrubbed = $updMail->rowCount();

            $subjectTokens = [$normEmail];
            $ownerFullName = trim((string)($owner['full_name'] ?? ''));
            $ownerPhone = trim((string)($owner['phone'] ?? ''));
            if (mb_strlen($ownerFullName) >= 3) {
                $subjectTokens[] = $ownerFullName;
                $subjectTokens[] = htmlspecialchars($ownerFullName, ENT_QUOTES, 'UTF-8');
            }
            if (strlen($ownerPhone) >= 6) {
                $subjectTokens[] = $ownerPhone;
                $subjectTokens[] = htmlspecialchars($ownerPhone, ENT_QUOTES, 'UTF-8');
            }
            $subjectTokens[] = htmlspecialchars($normEmail, ENT_QUOTES, 'UTF-8');
            $subjectTokens = array_values(array_unique(array_filter($subjectTokens, static fn(string $v): bool => $v !== '')));

            $emLikeScrub = '%' . str_replace(['%', '_'], ['\%', '\_'], $normEmail) . '%';
            $admScanStmt = $pdo->prepare("
                SELECT id, subject, body_html
                FROM email_outbox
                WHERE LOWER(body_html) LIKE :lk1 OR LOWER(subject) LIKE :lk2
            ");
            $admScanStmt->execute([':lk1' => $emLikeScrub, ':lk2' => $emLikeScrub]);
            $admRows = $admScanStmt->fetchAll() ?: [];
            if ($admRows !== []) {
                $admUpdStmt = $pdo->prepare("UPDATE email_outbox SET subject = :subj, body_html = :bhtml WHERE id = :id");
                foreach ($admRows as $ar) {
                    $newSubj = str_ireplace($subjectTokens, '[ERASED-SUBJECT]', (string)($ar['subject'] ?? ''));
                    $newBody = str_ireplace($subjectTokens, '[ERASED-SUBJECT]', (string)($ar['body_html'] ?? ''));
                    $admUpdStmt->execute([
                        ':subj' => mb_substr($newSubj, 0, 255),
                        ':bhtml' => $newBody,
                        ':id' => (int)$ar['id'],
                    ]);
                    $outboxScrubbed++;
                }
            }

            // 7. Redact requester PII on takedown_requests
            $pdo->prepare("
                UPDATE takedown_requests
                SET requester_name = '[ERASED]',
                    requester_email = 'erased@subject-erasure.invalid',
                    reason = '[ERASED PER KENYA DPA S.40 SUBJECT ERASURE]',
                    ip_hmac = NULL,
                    verification_token_hash = NULL
                WHERE LOWER(requester_email) = :em
            ")->execute([':em' => $normEmail]);

            // 8. Scrub personal email in moderation_audit_log while keeping anonymous audit integrity
            $pdo->prepare("
                UPDATE moderation_audit_log
                SET actor_identifier = 'erased_owner_subject',
                    ip_hash = NULL
                WHERE LOWER(actor_identifier) = :em
            ")->execute([':em' => $normEmail]);

            // 9. Scrub/nullify recommendation ownership authored by this subject
            $pdo->prepare("UPDATE business_recommendations SET owner_id = NULL WHERE owner_id = :oid")->execute([':oid' => $ownerId]);

            // 10. Delete remaining links & the business_owners account row itself
            $pdo->prepare("DELETE FROM business_owner_links WHERE owner_id = :oid")->execute([':oid' => $ownerId]);
            $delOwner = $pdo->prepare("DELETE FROM business_owners WHERE id = :oid");
            $delOwner->execute([':oid' => $ownerId]);
            $ownerDeleted = $delOwner->rowCount() > 0;

            if ($ownTx) {
                $pdo->commit();
                VettingPurger::flushDeferredMediaDeletions($pdo);
            }
        } catch (\Throwable $e) {
            VettingPurger::clearDeferredMediaDeletions();
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $drainRes = VettingPurger::drainDurableMediaDeletions($pdo);
        $incompleteMediaBizIds = $drainRes['failed_business_ids'];
        foreach ($deletedSoleIds as $dBid) {
            if (PhotoUploader::hasRemainingBusinessMediaOnDisk($dBid, $solePhotosCheck[$dBid] ?? null)) {
                $incompleteMediaBizIds[] = $dBid;
            }
        }
        $incompleteMediaBizIds = array_values(array_unique($incompleteMediaBizIds));

        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            self::logoutOwner($pdo);
        }

        return [
            'owner_deleted' => $ownerDeleted,
            'sole_listings_deleted' => $deletedSoleIds,
            'co_owned_listings_preserved' => $coOwnedBizIds,
            'auth_tokens_deleted' => $authTokensDeleted,
            'sessions_deleted' => $sessionsDeleted,
            'categories_scrubbed' => $categoriesScrubbed,
            'outbox_rows_scrubbed' => $outboxScrubbed,
            'incomplete_media_biz_ids' => $incompleteMediaBizIds,
            'pending_media_obligations' => $drainRes['remaining'] ?? 0,
        ];
    }
}
