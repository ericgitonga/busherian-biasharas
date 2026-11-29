<?php
declare(strict_types=1);

namespace BusherianBiasharas\Config;

use PDO;
use PDOException;
use RuntimeException;

final class Database
{
    public const SCHEMA_INIT_VERSION = '2026-11-v45-recommendation-unique-owner';
    private static ?PDO $pdo = null;
    private static bool $envLoaded = false;
    private static string $activeDriver = 'sqlite';

    public static function loadEnv(?string $envPath = null): void
    {
        if (self::$envLoaded) {
            return;
        }
        self::$envLoaded = true;

        $path = $envPath;
        if ($path === null) {
            $appRoot = dirname(__DIR__, 2);
            $candidates = [
                $appRoot . '/.env',
                dirname($appRoot) . '/www/.env',
                dirname($appRoot) . '/public_html/.env',
                dirname($appRoot) . '/.env',
                dirname($appRoot, 2) . '/www/.env',
                dirname($appRoot, 2) . '/.env',
            ];
            foreach ($candidates as $cand) {
                if (is_file($cand) && is_readable($cand)) {
                    $path = $cand;
                    break;
                }
            }
            $path ??= $appRoot . '/.env';
        }
        if (is_file($path) && is_readable($path)) {
            $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($lines)) {
                $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
                $appEnvRaw = strtolower((string)(getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? '')));
                $isPreview = str_starts_with($host, 'preview.') || in_array($appEnvRaw, ['preview', 'preprod', 'staging'], true);
                foreach ($lines as $line) {
                    $trimmed = trim($line);
                    if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
                        continue;
                    }
                    [$key, $val] = explode('=', $trimmed, 2);
                    $key = trim($key);
                    $val = trim($val);
                    if ((str_starts_with($val, "'") && str_ends_with($val, "'")) ||
                        (str_starts_with($val, '"') && str_ends_with($val, '"'))) {
                        $val = substr($val, 1, -1);
                    }
                    if ($isPreview) {
                        if ($key === 'APP_ENV' && strtolower($val) === 'production') {
                            $val = 'preview';
                        }
                        if ($key === 'DB_DRIVER' && strtolower($val) === 'mysql') {
                            $val = 'sqlite';
                        }
                        if ($key === 'SIMULATE_EMAILS') {
                            $val = 'yes';
                        }
                    }
                    if (getenv($key) === false) {
                        putenv("{$key}={$val}");
                        $_ENV[$key] = $val;
                    }
                }
            }
        }
    }

    public static function env(string $key, string $default = ''): string
    {
        self::loadEnv();
        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return (string)$val;
        }
        return $_ENV[$key] ?? $default;
    }

    public static function isProduction(): bool
    {
        if (self::isPreview()) {
            return false;
        }
        return strtolower(self::env('APP_ENV', 'production')) === 'production';
    }

    public static function isPreview(): bool
    {
        $env = strtolower(self::env('APP_ENV', ''));
        if (in_array($env, ['preview', 'preprod', 'staging'], true)) {
            return true;
        }
        if ($env === 'production') {
            return false;
        }
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        return str_starts_with($host, 'preview.');
    }

    /**
     * L1 Security Gate: Fail closed in production if cryptographic secrets are missing or left at placeholder defaults.
     */
    public static function validateProductionSecrets(): void
    {
        $appEnv = strtolower(self::env('APP_ENV', 'production'));
        $hmac = self::env('APP_HMAC_SECRET', '');
        $ipSalt = self::env('IP_HASH_SECRET', '');
        $csrf = self::env('CSRF_SECRET', '');

        $placeholders = [
            '',
            'replace_with_64_char_random_hex_secret_for_signed_tokens',
            'replace_with_64_char_random_hex_secret_for_dpa_ip_hashing',
            'replace_with_64_char_random_hex_secret_for_csrf_protection',
            'changeme',
            'default',
        ];

        if ($appEnv === 'production' && !self::isPreview()) {
            if (in_array($hmac, $placeholders, true) || strlen($hmac) < 32 ||
                in_array($ipSalt, $placeholders, true) || strlen($ipSalt) < 32 ||
                in_array($csrf, $placeholders, true) || strlen($csrf) < 32) {
                throw new RuntimeException('FATAL: Production cryptographic secrets (APP_HMAC_SECRET, IP_HASH_SECRET, CSRF_SECRET) must be configured with high-entropy values.');
            }
            if (!\BusherianBiasharas\Services\PreprodSandbox::isPreprod()) {
                $simEmails = strtolower(trim(self::env('SIMULATE_EMAILS', 'no')));
                if (in_array($simEmails, ['yes', 'true', '1'], true)) {
                    throw new RuntimeException('FATAL: SIMULATE_EMAILS cannot be enabled when APP_ENV=production (#205).');
                }
            }
        }
    }

    public static function getConnection(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        self::loadEnv();
        self::validateProductionSecrets();

        $defaultDriver = self::isPreview() ? 'sqlite' : 'mysql';
        $driver = strtolower(self::env('DB_DRIVER', $defaultDriver));
        $fallback = strtolower(self::env('DB_DRIVER_FALLBACK', 'none'));
        $appEnv = strtolower(self::env('APP_ENV', 'development'));

        if ($driver === 'mysql') {
            $host = self::env('DB_HOST', '127.0.0.1');
            $port = self::env('DB_PORT', '3306');
            $db   = self::env('DB_NAME', 'busherian_biasharas');
            $user = self::env('DB_USER', 'db_user');
            $pass = self::env('DB_PASS', '');

            try {
                if (!extension_loaded('pdo_mysql')) {
                    throw new PDOException('pdo_mysql extension not loaded');
                }
                $hostsToTry = array_values(array_unique([$host, 'localhost', '127.0.0.1']));
                $lastErr = null;
                foreach ($hostsToTry as $candidateHost) {
                    try {
                        $dsn = ($candidateHost === 'localhost')
                            ? "mysql:host=localhost;dbname={$db};charset=utf8mb4"
                            : "mysql:host={$candidateHost};port={$port};dbname={$db};charset=utf8mb4";
                        self::$pdo = new PDO($dsn, $user, $pass, [
                            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                            PDO::ATTR_EMULATE_PREPARES => false,
                        ]);
                        $lastErr = null;
                        break;
                    } catch (PDOException $connEx) {
                        $lastErr = $connEx;
                    }
                }
                if ($lastErr !== null || self::$pdo === null) {
                    throw $lastErr ?? new PDOException('MySQL connection failed');
                }
                self::$activeDriver = 'mysql';
                self::ensureInitialized(self::$pdo, 'mysql');
                return self::$pdo;
            } catch (PDOException $e) {
                error_log(sprintf(
                    '[Database] MySQL connection failure (env=%s, host=%s, db=%s): %s',
                    $appEnv,
                    $host,
                    $db,
                    $e->getMessage()
                ));
                // Fail closed in production (never fall back to local SQLite regardless of DB_DRIVER_FALLBACK) (#169)
                if ($appEnv === 'production' || $fallback !== 'sqlite') {
                    throw new DatabaseUnavailableException('Service temporarily unavailable due to database maintenance.');
                }
                // Explicit non-production fallback (only when APP_ENV != production and DB_DRIVER_FALLBACK=sqlite)
            }
        }

        $sqliteRel = self::env('DB_SQLITE_PATH', 'storage/busherian_biasharas.sqlite');
        $sqlitePath = str_starts_with($sqliteRel, '/')
            ? $sqliteRel
            : dirname(__DIR__, 2) . '/' . $sqliteRel;

        $dir = dirname($sqlitePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        self::$pdo = new PDO("sqlite:{$sqlitePath}", null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        self::$pdo->exec('PRAGMA foreign_keys = ON;');
        self::$pdo->exec('PRAGMA journal_mode = WAL;');
        self::$pdo->exec('PRAGMA busy_timeout = 15000;');
        self::registerSqliteMathFunctions(self::$pdo);
        self::$activeDriver = 'sqlite';
        self::ensureInitialized(self::$pdo, 'sqlite');

        return self::$pdo;
    }

    public static function resetConnection(): void
    {
        self::$pdo = null;
        self::$envLoaded = false;
    }

    public static function getActiveDriver(): string
    {
        return self::$activeDriver;
    }

    /**
     * Inspect active schema version and required tables for deployment readiness gating (#251 M-11).
     *
     * @return array{schema_version:string, expected_schema_version:string, schema_ready:bool, missing_tables:list<string>}
     */
    public static function getSchemaReadiness(PDO $pdo): array
    {
        $driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $recorded = '';
        try {
            $stmt = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'schema_init_version' LIMIT 1");
            $stmt->execute();
            $recorded = trim((string)($stmt->fetchColumn() ?: ''));
        } catch (\Throwable $e) {
            $recorded = '';
        }

        $requiredTables = [
            'categories',
            'businesses',
            'business_vetting_queue',
            'used_nonces',
            'rate_limits',
            'email_outbox',
            'click_events',
            'usage_metrics',
            'analytics_consents',
            'business_owners',
            'business_owner_links',
            'owner_sessions',
            'owner_auth_tokens',
            'admin_remember_tokens',
            'takedown_requests',
            'moderation_audit_log',
            'business_sequences',
            'pending_media_deletions',
            'engagement_dedup_24h',
            'business_ai_index',
            'business_recommendations',
            'app_settings',
        ];
        $existing = [];
        try {
            if ($driver === 'sqlite') {
                $rows = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll();
                foreach ($rows as $r) {
                    $existing[strtolower((string)($r['name'] ?? ''))] = true;
                }
            } else {
                $rows = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_NUM);
                foreach ($rows as $r) {
                    $existing[strtolower((string)($r[0] ?? ''))] = true;
                }
            }
        } catch (\Throwable $e) {
        }

        $missing = [];
        foreach ($requiredTables as $tbl) {
            if (empty($existing[$tbl])) {
                $missing[] = $tbl;
            }
        }

        return [
            'schema_version' => $recorded,
            'expected_schema_version' => self::SCHEMA_INIT_VERSION,
            'schema_ready' => ($recorded === self::SCHEMA_INIT_VERSION && $missing === []),
            'missing_tables' => $missing,
        ];
    }

    private static function registerSqliteMathFunctions(PDO $pdo): void
    {
        if (method_exists($pdo, 'sqliteCreateFunction')) {
            $pdo->sqliteCreateFunction('SIN', static fn($x) => sin((float)$x), 1);
            $pdo->sqliteCreateFunction('COS', static fn($x) => cos((float)$x), 1);
            $pdo->sqliteCreateFunction('ACOS', static fn($x) => acos(max(-1.0, min(1.0, (float)$x))), 1);
            $pdo->sqliteCreateFunction('RADIANS', static fn($x) => deg2rad((float)$x), 1);
        }
    }

    private static function ensureInitialized(PDO $pdo, string $driver): void
    {
        // Fast-path (#183): skip DDL/taxonomy/pin checks on normal web requests once schema_init_version matches
        try {
            $verStmt = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'schema_init_version' LIMIT 1");
            $verStmt->execute();
            $currentVer = trim((string)($verStmt->fetchColumn() ?: ''));
            if ($currentVer === self::SCHEMA_INIT_VERSION) {
                return;
            }
        } catch (\Throwable $e) {
            // Uninitialized database -> proceed with idempotent local schema initialization
        }

        if (strtolower(self::env('BBIZ_DISABLE_WEB_AUTO_MIGRATE', 'false')) === 'true' && PHP_SAPI !== 'cli') {
            $deployKeyFile = dirname(__DIR__, 2) . '/.deploy_probe_key';
            $expectedKey = is_file($deployKeyFile) ? trim((string)@file_get_contents($deployKeyFile)) : '';
            $providedKey = (string)($_SERVER['HTTP_X_DEPLOY_TOKEN'] ?? $_GET['deploy_key'] ?? '');
            $hasValidDeployProbe = $expectedKey !== '' && $providedKey !== '' && hash_equals($expectedKey, $providedKey);
            $allowDeployProbeMigrate = !empty($_GET['verify_schema'])
                && ($hasValidDeployProbe || is_file(dirname(__DIR__, 2) . '/.deploy_manifest.json'));
            if (!$allowDeployProbeMigrate) {
                throw new DatabaseUnavailableException('Database schema migration is pending; run php bin/migrate-and-seed.php.');
            }
        }

        self::migrateAndSeed($pdo, false);
    }

    /**
     * Explicit idempotent schema migration, taxonomy sync, sequence initialization,
     * and optional external coordinate backfill (#183).
     *
     * @return array{driver: string, schema_version: string, categories_count: int, next_business_seq: int, backfill: ?array}
     */
    public static function migrateAndSeed(PDO $pdo, bool $runExternalPinBackfill = false): array
    {
        $driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $mysqlLockHeld = false;
        if ($driver === 'mysql') {
            $lockStmt = $pdo->query("SELECT GET_LOCK('bbiz_schema_migrate', 15)");
            $gotLock = $lockStmt ? $lockStmt->fetchColumn() : 0;
            if ((int)$gotLock !== 1) {
                throw new DatabaseUnavailableException('Database schema migration lock is currently busy; retry shortly.');
            }
            $mysqlLockHeld = true;
            if (!$runExternalPinBackfill) {
                try {
                    $vCheck = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'schema_init_version' LIMIT 1");
                    $vCheck->execute();
                    if (trim((string)($vCheck->fetchColumn() ?: '')) === self::SCHEMA_INIT_VERSION) {
                        $pdo->query("SELECT RELEASE_LOCK('bbiz_schema_migrate')");
                        $catCountFast = (int)$pdo->query("SELECT COUNT(*) FROM categories")->fetchColumn();
                        $seqStmtFast = $pdo->prepare("SELECT current_val FROM business_sequences WHERE seq_key = 'business_number' LIMIT 1");
                        $seqStmtFast->execute();
                        return [
                            'driver' => $driver,
                            'schema_version' => self::SCHEMA_INIT_VERSION,
                            'categories_count' => $catCountFast,
                            'next_business_seq' => (int)($seqStmtFast->fetchColumn() ?: 0),
                            'backfill' => null,
                        ];
                    }
                } catch (\Throwable $ignoredPreInit) {
                }
            }
        }
        try {
        if ($driver === 'mysql') {
            $hasCat = $pdo->query("SHOW TABLES LIKE 'categories'")->fetchColumn();
            if (!$hasCat) {
                $schemaFile = dirname(__DIR__) . '/schema.sql';
                if (is_file($schemaFile)) {
                    $rawSql = (string)file_get_contents($schemaFile);
                    // Strip full-line SQL comments before splitting by ';'
                    $cleanLines = array_filter(
                        explode("\n", $rawSql),
                        static fn(string $line): bool => !str_starts_with(ltrim($line), '--')
                    );
                    foreach (explode(';', implode("\n", $cleanLines)) as $stmtSql) {
                        $trimmed = trim($stmtSql);
                        if ($trimmed !== '') {
                            $pdo->exec($trimmed);
                        }
                    }
                }
            }
        } elseif ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS categories (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    parent_id INTEGER NULL REFERENCES categories(id) ON DELETE CASCADE,
                    name TEXT NOT NULL,
                    slug TEXT NOT NULL UNIQUE,
                    icon TEXT NULL,
                    status TEXT NOT NULL DEFAULT 'approved',
                    submitted_by_email TEXT NULL,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS businesses (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    business_id TEXT NULL UNIQUE,
                    business_number INTEGER NOT NULL DEFAULT 1,
                    name TEXT NOT NULL,
                    slug TEXT NOT NULL UNIQUE,
                    tagline TEXT NOT NULL,
                    description TEXT NOT NULL,
                    school_badge TEXT NOT NULL DEFAULT 'AHS',
                    founder_role TEXT NOT NULL DEFAULT 'none',
                    founder_name TEXT NULL,
                    founder_school TEXT NULL,
                    founder_year TEXT NULL,
                    sector_id INTEGER NOT NULL REFERENCES categories(id),
                    specialty_id INTEGER NOT NULL REFERENCES categories(id),
                    secondary_sector_id INTEGER NULL REFERENCES categories(id) ON DELETE SET NULL,
                    secondary_specialty_id INTEGER NULL REFERENCES categories(id) ON DELETE SET NULL,
                    service_mode TEXT NOT NULL DEFAULT 'physical',
                    alumni_perk TEXT NULL,
                    b2b_ready INTEGER NOT NULL DEFAULT 0,
                    accepts_lpo INTEGER NOT NULL DEFAULT 0,
                    regulator_name TEXT NULL,
                    regulator_license TEXT NULL,
                    branch_name TEXT NULL,
                    building_name TEXT NULL,
                    floor_suite TEXT NULL,
                    street_road TEXT NULL,
                    area_neighborhood TEXT NULL,
                    country TEXT NOT NULL DEFAULT 'Kenya',
                    city_county TEXT NOT NULL DEFAULT 'Nairobi',
                    landmark_directions TEXT NULL,
                    plus_code TEXT NULL,
                    latitude REAL NULL,
                    longitude REAL NULL,
                    google_maps_url TEXT NULL,
                    operating_hours_json TEXT NOT NULL,
                    phone_primary TEXT NOT NULL,
                    whatsapp_number TEXT NULL,
                    email_public TEXT NULL,
                    owner_email TEXT NULL,
                    website_url TEXT NULL,
                    booking_enabled INTEGER NOT NULL DEFAULT 0,
                    booking_url TEXT NULL,
                    social_instagram TEXT NULL,
                    social_linkedin TEXT NULL,
                    social_x TEXT NULL,
                    social_facebook TEXT NULL,
                    social_tiktok TEXT NULL,
                    social_youtube TEXT NULL,
                    logo_path TEXT NULL,
                    photos_json TEXT NULL,
                    status TEXT NOT NULL DEFAULT 'pending',
                    engagement_score REAL NOT NULL DEFAULT 0.0,
                    reference_count_90d INTEGER NOT NULL DEFAULT 0,
                    verified_at TEXT NULL,
                    last_confirmed_at TEXT NULL,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS business_vetting_queue (
                    business_id INTEGER PRIMARY KEY REFERENCES businesses(id) ON DELETE CASCADE,
                    school_code TEXT NOT NULL,
                    house_name TEXT NOT NULL,
                    year_left INTEGER NOT NULL,
                    school_number TEXT NULL,
                    submitter_name TEXT NOT NULL,
                    submitter_email TEXT NOT NULL,
                    submitter_phone TEXT NOT NULL,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS used_nonces (
                    nonce_hash TEXT PRIMARY KEY,
                    expires_at INTEGER NOT NULL
                );
                CREATE TABLE IF NOT EXISTS rate_limits (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    ip_hmac TEXT NOT NULL,
                    action_type TEXT NOT NULL,
                    created_at INTEGER NOT NULL
                );
                CREATE TABLE IF NOT EXISTS email_outbox (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    recipient_email TEXT NOT NULL,
                    subject TEXT NOT NULL,
                    body_html TEXT NOT NULL,
                    status TEXT NOT NULL DEFAULT 'queued',
                    attempts INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                    sent_at TEXT NULL
                );
                CREATE TABLE IF NOT EXISTS click_events (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    business_id INTEGER NOT NULL,
                    event_type TEXT NOT NULL,
                    signal_group TEXT NULL,
                    signal_weight REAL NOT NULL DEFAULT 1.0,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS engagement_dedup_24h (
                    dedup_hash TEXT PRIMARY KEY,
                    expires_at INTEGER NOT NULL
                );
                CREATE TABLE IF NOT EXISTS usage_metrics (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    event_type TEXT NOT NULL,
                    visitor_hash TEXT NOT NULL,
                    page_path TEXT NULL,
                    business_id INTEGER NULL,
                    meta_label TEXT NULL,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS admin_remember_tokens (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    selector TEXT NOT NULL UNIQUE,
                    validator_hash TEXT NOT NULL,
                    user_agent_hash TEXT NULL,
                    auth_version INTEGER NOT NULL DEFAULT 1,
                    expires_at INTEGER NOT NULL,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    last_used_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_admin_rem_sel ON admin_remember_tokens (selector);
                CREATE INDEX IF NOT EXISTS idx_admin_rem_exp ON admin_remember_tokens (expires_at);
            ");
        }

        // Ensure business_id and business_number columns exist on pre-existing databases
        self::ensureBusinessIdentityAndNumberColumns($pdo, $driver);
        self::ensureFounderAttributionColumns($pdo, $driver);
        self::ensureOwnerTables($pdo, $driver);
        self::ensureBusinessRecommendationsTable($pdo, $driver);
        self::ensureUsageMetricsTable($pdo, $driver);
        self::ensureOutboxAndTakedownTables($pdo, $driver);
        self::ensureProvenanceAuditAndSequenceTables($pdo, $driver);
        self::ensureEngagementRankingSchema($pdo, $driver);
        self::ensureAiIndexSchema($pdo, $driver);

        // Seed default taxonomy if empty; NEVER seed sample businesses in production (#169)
        $appEnv = strtolower(self::env('APP_ENV', 'development'));
        $count = (int)$pdo->query("SELECT COUNT(*) FROM categories")->fetchColumn();
        if ($count === 0) {
            \BusherianBiasharas\Services\CategoryMatcher::seedDefaultTaxonomy($pdo);
            if ($appEnv !== 'production' && self::env('BBIZ_SKIP_SAMPLE_SEED', '0') !== '1') {
                \BusherianBiasharas\Services\CategoryMatcher::seedSampleBusinesses($pdo);
            }
        } else {
            \BusherianBiasharas\Services\CategoryMatcher::ensureTaxonomyUpToDate($pdo);
        }

        // One-time idempotent security & privacy migrations (#164 corporate domain link audit, #167 outbox PII scrub)
        if (self::getSetting($pdo, 'purged_corp_domain_links_v1') !== 'done') {
            try {
                \BusherianBiasharas\Services\OwnerAuth::revokeUnverifiedCorporateDomainLinks($pdo);
                self::setSetting($pdo, 'purged_corp_domain_links_v1', 'done');
            } catch (\Throwable $migErr) {
                error_log('[Database::ensureInitialized] purged_corp_domain_links_v1 failed: ' . $migErr->getMessage());
            }
        }
        if (self::getSetting($pdo, 'purged_public_email_links_v1') !== 'done') {
            try {
                \BusherianBiasharas\Services\OwnerAuth::revokeUnverifiedPublicEmailAutoLinks($pdo);
                self::setSetting($pdo, 'purged_public_email_links_v1', 'done');
            } catch (\Throwable $migErr) {
                error_log('[Database::ensureInitialized] purged_public_email_links_v1 failed: ' . $migErr->getMessage());
            }
        }
        if (self::getSetting($pdo, 'scrubbed_outbox_vetting_pii_v1') !== 'done') {
            try {
                \BusherianBiasharas\Services\Mailer::scrubLegacyVettingPiiFromOutbox($pdo);
                self::setSetting($pdo, 'scrubbed_outbox_vetting_pii_v1', 'done');
            } catch (\Throwable $migErr) {
                error_log('[Database::ensureInitialized] scrubbed_outbox_vetting_pii_v1 failed: ' . $migErr->getMessage());
            }
        }
        if (self::getSetting($pdo, 'kenya_phone_normalization_v1') !== 'done') {
            try {
                \BusherianBiasharas\Services\PhoneNormalizer::remediateStoredPhoneNumbers($pdo);
                self::setSetting($pdo, 'kenya_phone_normalization_v1', 'done');
            } catch (\Throwable $migErr) {
                error_log('[Database::ensureInitialized] kenya_phone_normalization_v1 failed: ' . $migErr->getMessage());
            }
        }
        if (self::isPreview() && self::getSetting($pdo, 'naishola_sample_photos_v2') !== 'done') {
            try {
                $naisholaPhotos = json_encode([
                    '/assets/photos/naishola_1.webp',
                    '/assets/photos/naishola_2.webp',
                    '/assets/photos/naishola_3.webp',
                    '/assets/photos/naishola_4.webp',
                    '/assets/photos/naishola_5.webp',
                ], JSON_UNESCAPED_SLASHES);
                $upd = $pdo->prepare("UPDATE businesses SET photos_json = :photos WHERE slug = 'naishola-gardens' OR name LIKE '%Naishola%'");
                $upd->execute([':photos' => $naisholaPhotos]);
                self::setSetting($pdo, 'naishola_sample_photos_v2', 'done');
            } catch (\Throwable $photoErr) {
                error_log('[Database::ensureInitialized] naishola_sample_photos_v2 failed: ' . $photoErr->getMessage());
            }
        }
        if (self::isPreview() && self::getSetting($pdo, 'preview_card_sample_photos_v1') !== 'done') {
            try {
                $lodgePhotos = json_encode([
                    '/assets/photos/naishola_2.webp',
                    '/assets/photos/naishola_3.webp',
                    '/assets/photos/naishola_4.webp',
                ], JSON_UNESCAPED_SLASHES);
                $upd = $pdo->prepare("UPDATE businesses SET photos_json = :photos WHERE slug = 'the-last-village-lodge' OR name LIKE '%Last Village%'");
                $upd->execute([':photos' => $lodgePhotos]);

                $tumainiPhotos = json_encode([
                    '/assets/photos/naishola_4.webp',
                    '/assets/photos/naishola_5.webp',
                ], JSON_UNESCAPED_SLASHES);
                $upd2 = $pdo->prepare("UPDATE businesses SET photos_json = :photos WHERE slug = 'tumaini-gardens-resort-isinya' OR name LIKE '%Tumaini%'");
                $upd2->execute([':photos' => $tumainiPhotos]);

                self::setSetting($pdo, 'preview_card_sample_photos_v1', 'done');
            } catch (\Throwable $photoErr) {
                error_log('[Database::ensureInitialized] preview_card_sample_photos_v1 failed: ' . $photoErr->getMessage());
            }
        }
        if (self::getSetting($pdo, 'akili_logo_v1') !== 'done') {
            try {
                $upd = $pdo->prepare("UPDATE businesses SET logo_path = :logo WHERE (slug = 'akili-ai' OR name LIKE '%Akili AI%') AND (logo_path IS NULL OR logo_path = '')");
                $upd->execute([':logo' => '/assets/img/logos/akili_ai_logo.png']);
                self::setSetting($pdo, 'akili_logo_v1', 'done');
            } catch (\Throwable $logoErr) {
                error_log('[Database::ensureInitialized] akili_logo_v1 failed: ' . $logoErr->getMessage());
            }
        }
        if (self::getSetting($pdo, 'business_logos_v2') !== 'done') {
            try {
                $logosMap = [
                    ['/assets/img/logos/branfoot_logo.png', 'Branfoot Enterprises Limited', 'branfoot-enterprises'],
                    ['/assets/img/logos/bustani_bistro_logo.png', 'Bustani Bistro', 'bustani-bistro'],
                    ['/assets/img/logos/harriets_botanicals_logo.png', "Harriet's Botanicals", 'harriets-botanicals'],
                    ['/assets/img/logos/impel_web_studio_logo.png', 'Impel Web Studio', 'impel-web-studio%'],
                    ['/assets/img/logos/nifty_payroll_logo.png', 'Nifty Payroll', 'nifty-payroll%'],
                    ['/assets/img/logos/sasa_signal_logo.png', 'SasaSignal', 'sasasignal'],
                    ['/assets/img/logos/tag_creative_logo.png', 'TAG Creative', 'tag-creative%'],
                    ['/assets/img/logos/ujuzi_software_logo.jpg', '%Ujuzi Software Solutions%', 'ujuzi-software-solutions%'],
                ];
                $upd = $pdo->prepare("UPDATE businesses SET logo_path = :logo WHERE (name = :name_exact OR name LIKE :name_like OR slug = :slug_exact OR slug LIKE :slug_like) AND (logo_path IS NULL OR logo_path = '')");
                foreach ($logosMap as [$logoPath, $nameMatch, $slugMatch]) {
                    $upd->execute([
                        ':logo' => $logoPath,
                        ':name_exact' => $nameMatch,
                        ':name_like' => $nameMatch,
                        ':slug_exact' => $slugMatch,
                        ':slug_like' => $slugMatch,
                    ]);
                }
                self::setSetting($pdo, 'business_logos_v2', 'done');
            } catch (\Throwable $logoErr) {
                error_log('[Database::ensureInitialized] business_logos_v2 failed: ' . $logoErr->getMessage());
            }
        }


        // One-time idempotent backfill of missing latitude/longitude (#138, #141, #183)
        // Web fallback NEVER makes external HTTP geocoding calls ($runExternalPinBackfill === false); CLI can opt in.
        $bfSummary = null;
        $backfillState = self::getSetting($pdo, 'coords_pin_backfill_v1');
        if ($backfillState !== 'done') {
            $attempts = ctype_digit($backfillState) ? (int)$backfillState : 0;
            if ($attempts < 3) {
                try {
                    $allowExt = $runExternalPinBackfill && (getenv('BBIZ_OFFLINE_ROUTING') !== '1');
                    $bfSummary = \BusherianBiasharas\Services\VettingPurger::backfillMissingCoordinatesFromPins($pdo, $allowExt);
                    if (($bfSummary['network_errors'] ?? 0) === 0 && empty($bfSummary['item_errors'])) {
                        self::setSetting($pdo, 'coords_pin_backfill_v1', 'done');
                    } elseif ($runExternalPinBackfill) {
                        self::setSetting($pdo, 'coords_pin_backfill_v1', (string)($attempts + 1));
                    }
                } catch (\Throwable $bfErr) {
                    error_log('[Database::migrateAndSeed] coords_pin_backfill_v1 failed: ' . $bfErr->getMessage());
                }
            }
        }

        self::syncBusinessSequenceFloor($pdo, $driver);
        if (self::getSetting($pdo, 'engagement_scores_backfill_v1') !== 'done') {
            try {
                \BusherianBiasharas\Services\EngagementRanker::recomputeAllApprovedScores($pdo);
                self::setSetting($pdo, 'engagement_scores_backfill_v1', 'done');
            } catch (\Throwable $engErr) {
                error_log('[Database::migrateAndSeed] engagement_scores_backfill_v1 failed: ' . $engErr->getMessage());
            }
        }
        try {
            \BusherianBiasharas\Services\AiListingIndexer::rebuildAllApproved($pdo);
            self::setSetting($pdo, 'ai_index_backfill_v1', 'done');
        } catch (\Throwable $aiErr) {
            error_log('[Database::migrateAndSeed] ai_index_backfill_v1 failed: ' . $aiErr->getMessage());
        }
        self::setSetting($pdo, 'schema_init_version', self::SCHEMA_INIT_VERSION);

        $catCount = (int)$pdo->query("SELECT COUNT(*) FROM categories")->fetchColumn();
        $seqStmt = $pdo->prepare("SELECT current_val FROM business_sequences WHERE seq_key = 'business_number' LIMIT 1");
        $seqStmt->execute();
        $seqVal = (int)($seqStmt->fetchColumn() ?: 0);

        return [
            'driver' => $driver,
            'schema_version' => self::SCHEMA_INIT_VERSION,
            'categories_count' => $catCount,
            'next_business_seq' => $seqVal,
            'backfill' => $bfSummary,
        ];
        } finally {
            if ($mysqlLockHeld) {
                try {
                    $pdo->query("SELECT RELEASE_LOCK('bbiz_schema_migrate')");
                } catch (\Throwable $ignoredUnlock) {
                }
            }
        }
    }

    public static function syncBusinessSequenceFloor(PDO $pdo, ?string $driver = null): void
    {
        $drv = $driver ?? strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $maxNum = (int)$pdo->query("SELECT COALESCE(MAX(business_number), 0) FROM businesses")->fetchColumn();
        if ($drv === 'sqlite') {
            $pdo->exec("INSERT OR IGNORE INTO business_sequences (seq_key, current_val) VALUES ('rate_limit_mutex', 0)");
            $pdo->prepare("INSERT OR IGNORE INTO business_sequences (seq_key, current_val) VALUES ('business_number', :v)")
                ->execute([':v' => $maxNum]);
            $pdo->prepare("UPDATE business_sequences SET current_val = :v1, updated_at = CURRENT_TIMESTAMP WHERE seq_key = 'business_number' AND current_val < :v2")
                ->execute([':v1' => $maxNum, ':v2' => $maxNum]);
        } else {
            $pdo->exec("INSERT IGNORE INTO business_sequences (seq_key, current_val) VALUES ('rate_limit_mutex', 0)");
            $pdo->prepare("INSERT IGNORE INTO business_sequences (seq_key, current_val) VALUES ('business_number', :v)")
                ->execute([':v' => $maxNum]);
            $pdo->prepare("UPDATE business_sequences SET current_val = :v1 WHERE seq_key = 'business_number' AND current_val < :v2")
                ->execute([':v1' => $maxNum, ':v2' => $maxNum]);
        }
    }

    private static function ensureProvenanceAuditAndSequenceTables(PDO $pdo, string $driver): void
    {
        if ($driver === 'sqlite') {
            $bizCols = [];
            foreach ($pdo->query("PRAGMA table_info(businesses)")->fetchAll() as $c) {
                $bizCols[(string)($c['name'] ?? '')] = true;
            }
            if (!isset($bizCols['consent_recorded_at'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN consent_recorded_at TEXT NULL");
            }
            if (!isset($bizCols['privacy_notice_version'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN privacy_notice_version TEXT NULL");
            }
            if (!isset($bizCols['age_attested_at'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN age_attested_at TEXT NULL");
            }
            if (!isset($bizCols['listing_provenance'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN listing_provenance TEXT NOT NULL DEFAULT 'admin_curated'");
            }
            if (!isset($bizCols['admin_provenance_note'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN admin_provenance_note TEXT NULL");
            }
            if (!isset($bizCols['secondary_sector_id'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN secondary_sector_id INTEGER NULL REFERENCES categories(id) ON DELETE SET NULL");
            }
            if (!isset($bizCols['secondary_specialty_id'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN secondary_specialty_id INTEGER NULL REFERENCES categories(id) ON DELETE SET NULL");
            }
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_status_sec_sector_spec ON businesses (status, secondary_sector_id, secondary_specialty_id)");
            if (!isset($bizCols['booking_enabled'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN booking_enabled INTEGER NOT NULL DEFAULT 0");
            }
            if (!isset($bizCols['booking_url'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN booking_url TEXT NULL");
            }
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_status_booking ON businesses (status, booking_enabled)");

            $tokCols = [];
            foreach ($pdo->query("PRAGMA table_info(owner_auth_tokens)")->fetchAll() as $tc) {
                $tokCols[(string)($tc['name'] ?? '')] = true;
            }
            if (!isset($tokCols['failed_attempts'])) {
                $pdo->exec("ALTER TABLE owner_auth_tokens ADD COLUMN failed_attempts INTEGER NOT NULL DEFAULT 0");
            }

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS moderation_audit_log (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    business_id INTEGER NOT NULL,
                    action TEXT NOT NULL,
                    channel TEXT NOT NULL,
                    actor_identifier TEXT NOT NULL,
                    previous_status TEXT NULL,
                    new_status TEXT NOT NULL,
                    reason_note TEXT NULL,
                    ip_hash TEXT NULL,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_mod_audit_biz ON moderation_audit_log (business_id, created_at);
                CREATE TABLE IF NOT EXISTS business_sequences (
                    seq_key TEXT PRIMARY KEY,
                    current_val INTEGER NOT NULL DEFAULT 0,
                    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS pending_media_deletions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    business_id INTEGER NOT NULL,
                    photos_json TEXT NULL,
                    attempts INTEGER NOT NULL DEFAULT 0,
                    last_error TEXT NULL,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
            ");
        } else {
            $bizCols = [];
            foreach ($pdo->query("SHOW COLUMNS FROM businesses")->fetchAll() as $c) {
                $bizCols[(string)($c['Field'] ?? '')] = true;
            }
            if (!isset($bizCols['consent_recorded_at'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN consent_recorded_at DATETIME NULL AFTER quarantine_prev_status");
            }
            if (!isset($bizCols['privacy_notice_version'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN privacy_notice_version VARCHAR(32) NULL AFTER consent_recorded_at");
            }
            if (!isset($bizCols['age_attested_at'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN age_attested_at DATETIME NULL AFTER privacy_notice_version");
            }
            if (!isset($bizCols['listing_provenance'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN listing_provenance VARCHAR(32) NOT NULL DEFAULT 'admin_curated' AFTER age_attested_at");
            }
            if (!isset($bizCols['admin_provenance_note'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN admin_provenance_note VARCHAR(255) NULL AFTER listing_provenance");
            }
            if (!isset($bizCols['secondary_sector_id'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN secondary_sector_id INT UNSIGNED NULL DEFAULT NULL AFTER specialty_id");
            }
            if (!isset($bizCols['secondary_specialty_id'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN secondary_specialty_id INT UNSIGNED NULL DEFAULT NULL AFTER secondary_sector_id");
            }
            $idxRows = $pdo->query("SHOW INDEX FROM businesses WHERE Key_name = 'idx_status_sec_sector_spec'")->fetchAll();
            if ($idxRows === []) {
                $pdo->exec("ALTER TABLE businesses ADD INDEX idx_status_sec_sector_spec (status, secondary_sector_id, secondary_specialty_id)");
            }
            if (!isset($bizCols['booking_enabled'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN booking_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER website_url");
            }
            if (!isset($bizCols['booking_url'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN booking_url VARCHAR(350) NULL DEFAULT NULL AFTER booking_enabled");
            }
            $idxBookRows = $pdo->query("SHOW INDEX FROM businesses WHERE Key_name = 'idx_status_booking'")->fetchAll();
            if ($idxBookRows === []) {
                $pdo->exec("ALTER TABLE businesses ADD INDEX idx_status_booking (status, booking_enabled)");
            }

            $tokCols = [];
            foreach ($pdo->query("SHOW COLUMNS FROM owner_auth_tokens")->fetchAll() as $tc) {
                $tokCols[(string)($tc['Field'] ?? '')] = true;
            }
            if (!isset($tokCols['failed_attempts'])) {
                $pdo->exec("ALTER TABLE owner_auth_tokens ADD COLUMN failed_attempts INT UNSIGNED NOT NULL DEFAULT 0 AFTER used_at");
            }

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS moderation_audit_log (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    business_id INT UNSIGNED NOT NULL,
                    action VARCHAR(32) NOT NULL,
                    channel VARCHAR(40) NOT NULL,
                    actor_identifier VARCHAR(190) NOT NULL,
                    previous_status VARCHAR(24) DEFAULT NULL,
                    new_status VARCHAR(24) NOT NULL,
                    reason_note VARCHAR(255) DEFAULT NULL,
                    ip_hash CHAR(64) DEFAULT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_mod_audit_biz (business_id, created_at),
                    INDEX idx_mod_audit_action (action, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS business_sequences (
                    seq_key VARCHAR(40) NOT NULL PRIMARY KEY,
                    current_val INT UNSIGNED NOT NULL DEFAULT 0,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS pending_media_deletions (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    business_id INT UNSIGNED NOT NULL,
                    photos_json TEXT DEFAULT NULL,
                    attempts INT UNSIGNED NOT NULL DEFAULT 0,
                    last_error VARCHAR(255) DEFAULT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_pending_media_created (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS admin_remember_tokens (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    selector VARCHAR(32) NOT NULL UNIQUE,
                    validator_hash CHAR(64) NOT NULL,
                    user_agent_hash CHAR(64) NULL,
                    auth_version INT UNSIGNED NOT NULL DEFAULT 1,
                    expires_at INT UNSIGNED NOT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    last_used_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    INDEX idx_admin_rem_sel (selector),
                    INDEX idx_admin_rem_exp (expires_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        }
    }

    private static function ensureEngagementRankingSchema(PDO $pdo, string $driver): void
    {
        if ($driver === 'sqlite') {
            $bizCols = [];
            foreach ($pdo->query("PRAGMA table_info(businesses)")->fetchAll() as $c) {
                $bizCols[(string)($c['name'] ?? '')] = true;
            }
            if (!isset($bizCols['engagement_score'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN engagement_score REAL NOT NULL DEFAULT 0.0");
            }
            if (!isset($bizCols['reference_count_90d'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN reference_count_90d INTEGER NOT NULL DEFAULT 0");
            }
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_biz_status_engagement ON businesses (status, engagement_score DESC, id DESC)");

            $clickCols = [];
            foreach ($pdo->query("PRAGMA table_info(click_events)")->fetchAll() as $cc) {
                $clickCols[(string)($cc['name'] ?? '')] = true;
            }
            if (!isset($clickCols['signal_group'])) {
                $pdo->exec("ALTER TABLE click_events ADD COLUMN signal_group TEXT NULL");
            }
            if (!isset($clickCols['signal_weight'])) {
                $pdo->exec("ALTER TABLE click_events ADD COLUMN signal_weight REAL NOT NULL DEFAULT 1.0");
            }
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_click_biz_created ON click_events (business_id, created_at)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS engagement_dedup_24h (
                    dedup_hash TEXT PRIMARY KEY,
                    expires_at INTEGER NOT NULL
                );
                CREATE INDEX IF NOT EXISTS idx_eng_dedup_exp ON engagement_dedup_24h (expires_at);
            ");
        } else {
            $bizCols = [];
            foreach ($pdo->query("SHOW COLUMNS FROM businesses")->fetchAll() as $c) {
                $bizCols[(string)($c['Field'] ?? '')] = true;
            }
            if (!isset($bizCols['engagement_score'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN engagement_score DECIMAL(10,4) NOT NULL DEFAULT 0.0000 AFTER status");
            }
            if (!isset($bizCols['reference_count_90d'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN reference_count_90d INT UNSIGNED NOT NULL DEFAULT 0 AFTER engagement_score");
            }
            $idxEngRows = $pdo->query("SHOW INDEX FROM businesses WHERE Key_name = 'idx_biz_status_engagement'")->fetchAll();
            if ($idxEngRows === []) {
                $pdo->exec("ALTER TABLE businesses ADD INDEX idx_biz_status_engagement (status, engagement_score DESC, id DESC)");
            }

            $clickCols = [];
            foreach ($pdo->query("SHOW COLUMNS FROM click_events")->fetchAll() as $cc) {
                $clickCols[(string)($cc['Field'] ?? '')] = true;
            }
            if (!isset($clickCols['signal_group'])) {
                $pdo->exec("ALTER TABLE click_events ADD COLUMN signal_group VARCHAR(32) NULL AFTER event_type");
            }
            if (!isset($clickCols['signal_weight'])) {
                $pdo->exec("ALTER TABLE click_events ADD COLUMN signal_weight DECIMAL(5,2) NOT NULL DEFAULT 1.00 AFTER signal_group");
            }
            $idxClickRows = $pdo->query("SHOW INDEX FROM click_events WHERE Key_name = 'idx_click_biz_created'")->fetchAll();
            if ($idxClickRows === []) {
                $pdo->exec("ALTER TABLE click_events ADD INDEX idx_click_biz_created (business_id, created_at)");
            }

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS engagement_dedup_24h (
                    dedup_hash CHAR(64) PRIMARY KEY,
                    expires_at INT UNSIGNED NOT NULL,
                    INDEX idx_eng_dedup_exp (expires_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        }

        // Backfill legacy click_events rows lacking signal_group / signal_weight (#305)
        $pdo->exec("
            UPDATE click_events
            SET signal_group = CASE
                    WHEN event_type IN ('profile_checkout', 'modal_open') THEN 'profile_checkout'
                    WHEN event_type IN ('website', 'social') THEN 'external_link'
                    WHEN event_type IN ('map_pin', 'directions', 'plus_code') THEN 'directions_ref'
                    WHEN event_type IN ('concierge', 'concierge_ref') THEN 'concierge_ref'
                    WHEN event_type IN ('call', 'whatsapp', 'email', 'booking', 'share') THEN 'direct_contact'
                    ELSE 'other'
                END,
                signal_weight = CASE
                    WHEN event_type IN ('profile_checkout', 'modal_open') THEN 1.00
                    WHEN event_type IN ('website', 'social') THEN 2.00
                    WHEN event_type IN ('map_pin', 'directions', 'plus_code') THEN 2.50
                    WHEN event_type IN ('concierge', 'concierge_ref') THEN 3.00
                    WHEN event_type IN ('call', 'whatsapp', 'email', 'booking', 'share') THEN 4.00
                    ELSE 0.00
                END
            WHERE signal_group IS NULL
        ");
    }

    private static function ensureAiIndexSchema(PDO $pdo, string $driver): void
    {
        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS business_ai_index (
                    business_id INTEGER PRIMARY KEY,
                    capability_digest TEXT NOT NULL,
                    keywords_norm TEXT NOT NULL,
                    embedding_json TEXT NULL,
                    content_hash TEXT NOT NULL,
                    indexed_at INTEGER NOT NULL,
                    updated_at INTEGER NOT NULL,
                    FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE
                );
                CREATE INDEX IF NOT EXISTS idx_ai_content_hash ON business_ai_index (content_hash);
                CREATE INDEX IF NOT EXISTS idx_ai_updated_at ON business_ai_index (updated_at);
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS business_ai_index (
                    business_id INT UNSIGNED NOT NULL PRIMARY KEY,
                    capability_digest TEXT NOT NULL,
                    keywords_norm VARCHAR(500) NOT NULL,
                    embedding_json MEDIUMTEXT NULL,
                    content_hash CHAR(64) NOT NULL,
                    indexed_at INT UNSIGNED NOT NULL,
                    updated_at INT UNSIGNED NOT NULL,
                    INDEX idx_ai_content_hash (content_hash),
                    INDEX idx_ai_updated_at (updated_at),
                    CONSTRAINT fk_ai_index_business FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        }
    }

    private static function ensureBusinessRecommendationsTable(PDO $pdo, string $driver): void
    {
        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS business_recommendations (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    business_id INTEGER NOT NULL,
                    owner_id INTEGER NULL REFERENCES business_owners(id) ON DELETE SET NULL,
                    click_event_id INTEGER NULL,
                    recommender_name TEXT NOT NULL,
                    recommender_school TEXT NOT NULL,
                    recommender_year INTEGER NULL,
                    visitor_token TEXT NOT NULL,
                    is_verified_alumnus INTEGER NOT NULL DEFAULT 0,
                    consent_18_publication INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_recs_biz ON business_recommendations(business_id);
                CREATE INDEX IF NOT EXISTS idx_recs_token ON business_recommendations(visitor_token);
            ");
        } elseif ($driver === 'mysql') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS business_recommendations (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    business_id INT UNSIGNED NOT NULL,
                    owner_id INT UNSIGNED NULL,
                    click_event_id INT UNSIGNED NULL,
                    recommender_name VARCHAR(120) NOT NULL,
                    recommender_school VARCHAR(32) NOT NULL,
                    recommender_year SMALLINT UNSIGNED NULL,
                    visitor_token VARCHAR(64) NOT NULL,
                    is_verified_alumnus TINYINT(1) NOT NULL DEFAULT 0,
                    consent_18_publication TINYINT(1) NOT NULL DEFAULT 0,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_recs_biz (business_id),
                    INDEX idx_recs_token (visitor_token),
                    INDEX idx_recs_owner (owner_id),
                    CONSTRAINT fk_recs_owner FOREIGN KEY (owner_id) REFERENCES business_owners(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        }
        self::ensureRecommendationConsentColumns($pdo, $driver);
    }

    public static function ensureRecommendationConsentColumns(PDO $pdo, string $driver): void
    {
        $cols = [];
        if ($driver === 'sqlite') {
            $stmt = $pdo->query("PRAGMA table_info(business_recommendations)");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $cols[strtolower($row['name'])] = true;
            }
            if (!isset($cols['owner_id'])) {
                $pdo->exec("ALTER TABLE business_recommendations ADD COLUMN owner_id INTEGER NULL REFERENCES business_owners(id) ON DELETE SET NULL");
            }
            if (!isset($cols['click_event_id'])) {
                $pdo->exec("ALTER TABLE business_recommendations ADD COLUMN click_event_id INTEGER NULL");
            }
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_recs_owner ON business_recommendations(owner_id)");

            $pdo->exec("
                DELETE FROM business_recommendations
                WHERE id NOT IN (
                    SELECT MAX(id)
                    FROM business_recommendations
                    GROUP BY business_id, CASE WHEN owner_id IS NULL THEN -id ELSE owner_id END
                )
                AND owner_id IS NOT NULL
            ");
            $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_recs_biz_owner ON business_recommendations(business_id, owner_id) WHERE owner_id IS NOT NULL");
            if (!isset($cols['is_verified_alumnus'])) {
                $pdo->exec("ALTER TABLE business_recommendations ADD COLUMN is_verified_alumnus INTEGER NOT NULL DEFAULT 0");
            }
            if (!isset($cols['consent_18_publication'])) {
                $pdo->exec("ALTER TABLE business_recommendations ADD COLUMN consent_18_publication INTEGER NOT NULL DEFAULT 0");
            }
        } elseif ($driver === 'mysql') {
            $stmt = $pdo->query("SHOW COLUMNS FROM business_recommendations");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $cols[strtolower($row['Field'])] = true;
            }
            if (!isset($cols['owner_id'])) {
                $pdo->exec("ALTER TABLE business_recommendations ADD COLUMN owner_id INT UNSIGNED NULL AFTER business_id");
                $pdo->exec("ALTER TABLE business_recommendations ADD INDEX idx_recs_owner (owner_id)");
            }
            if (!isset($cols['click_event_id'])) {
                $pdo->exec("ALTER TABLE business_recommendations ADD COLUMN click_event_id INT UNSIGNED NULL AFTER owner_id");
            }

            // Drop legacy visitor token unique constraint if present
            try {
                $visIdxStmt = $pdo->query("SHOW INDEX FROM business_recommendations WHERE Key_name = 'uniq_biz_visitor'");
                if ($visIdxStmt && $visIdxStmt->fetch()) {
                    $pdo->exec("ALTER TABLE business_recommendations DROP INDEX uniq_biz_visitor");
                }
            } catch (\Throwable $ignored) {}

            $idxStmt = $pdo->query("SHOW INDEX FROM business_recommendations WHERE Key_name = 'uniq_biz_owner'");
            if (!$idxStmt->fetch()) {
                $pdo->exec("
                    DELETE r1 FROM business_recommendations r1
                    INNER JOIN business_recommendations r2
                    ON r1.business_id = r2.business_id
                       AND r1.owner_id = r2.owner_id
                       AND r1.id < r2.id
                    WHERE r1.owner_id IS NOT NULL
                ");
                $pdo->exec("ALTER TABLE business_recommendations ADD UNIQUE KEY uniq_biz_owner (business_id, owner_id)");
            }
            if (!isset($cols['is_verified_alumnus'])) {
                $pdo->exec("ALTER TABLE business_recommendations ADD COLUMN is_verified_alumnus TINYINT(1) NOT NULL DEFAULT 0 AFTER visitor_token");
            }
            if (!isset($cols['consent_18_publication'])) {
                $pdo->exec("ALTER TABLE business_recommendations ADD COLUMN consent_18_publication TINYINT(1) NOT NULL DEFAULT 0 AFTER is_verified_alumnus");
            }
        }
    }

    private static function ensureFounderAttributionColumns(PDO $pdo, string $driver): void
    {
        $cols = [];
        if ($driver === 'sqlite') {
            $stmt = $pdo->query("PRAGMA table_info(businesses)");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $cols[strtolower($row['name'])] = true;
            }
            if (!isset($cols['founder_role'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN founder_role TEXT NOT NULL DEFAULT 'none'");
            }
            if (!isset($cols['founder_name'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN founder_name TEXT NULL");
            }
            if (!isset($cols['founder_school'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN founder_school TEXT NULL");
            }
            if (!isset($cols['founder_year'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN founder_year TEXT NULL");
            }
        } elseif ($driver === 'mysql') {
            $stmt = $pdo->query("SHOW COLUMNS FROM businesses");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $cols[strtolower($row['Field'])] = true;
            }
            if (!isset($cols['founder_role'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN founder_role ENUM('none', 'founder', 'co_founder') NOT NULL DEFAULT 'none' AFTER description");
            }
            if (!isset($cols['founder_name'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN founder_name VARCHAR(120) NULL AFTER founder_role");
            }
            if (!isset($cols['founder_school'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN founder_school VARCHAR(10) NULL AFTER founder_name");
            }
            if (!isset($cols['founder_year'])) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN founder_year VARCHAR(10) NULL AFTER founder_school");
            }
        }
    }

    private static function ensureBusinessIdentityAndNumberColumns(PDO $pdo, string $driver): void
    {
        $hasBizId = false;
        $hasBizNum = false;
        $hasCountry = false;
        if ($driver === 'sqlite') {
            $cols = $pdo->query("PRAGMA table_info(businesses)")->fetchAll();
            foreach ($cols as $col) {
                if (($col['name'] ?? '') === 'business_id') $hasBizId = true;
                if (($col['name'] ?? '') === 'business_number') $hasBizNum = true;
                if (($col['name'] ?? '') === 'country') $hasCountry = true;
            }
            if (!$hasBizId) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN business_id TEXT NULL");
            }
            if (!$hasBizNum) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN business_number INTEGER NOT NULL DEFAULT 1");
            }
            if (!$hasCountry) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN country TEXT NOT NULL DEFAULT 'Kenya'");
            }
        } else {
            $cols = $pdo->query("SHOW COLUMNS FROM businesses")->fetchAll();
            foreach ($cols as $col) {
                if (($col['Field'] ?? '') === 'business_id') $hasBizId = true;
                if (($col['Field'] ?? '') === 'business_number') $hasBizNum = true;
                if (($col['Field'] ?? '') === 'country') $hasCountry = true;
            }
            if (!$hasBizId) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN business_id VARCHAR(32) NULL UNIQUE AFTER id");
            }
            if (!$hasBizNum) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN business_number INT UNSIGNED NOT NULL DEFAULT 1 AFTER business_id");
            }
            if (!$hasCountry) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN country VARCHAR(80) NOT NULL DEFAULT 'Kenya' AFTER area_neighborhood");
            }
        }

        if (!$hasBizId || !$hasBizNum) {
            \BusherianBiasharas\Services\VettingPurger::renumberBusinesses($pdo);
        }
    }

    private static function ensureUsageMetricsTable(PDO $pdo, string $driver): void
    {
        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS usage_metrics (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    event_type TEXT NOT NULL,
                    visitor_hash TEXT NOT NULL,
                    page_path TEXT NULL,
                    business_id INTEGER NULL,
                    meta_label TEXT NULL,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP
                )
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS usage_metrics (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    event_type VARCHAR(40) NOT NULL,
                    visitor_hash CHAR(64) NOT NULL,
                    page_path VARCHAR(160) NULL,
                    business_id INT UNSIGNED NULL,
                    meta_label VARCHAR(120) NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_metric_type_time (event_type, created_at),
                    INDEX idx_metric_visitor (visitor_hash, created_at),
                    INDEX idx_metric_biz (business_id, event_type)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        }
        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS analytics_consents (
                    visitor_hash TEXT PRIMARY KEY,
                    consent_status TEXT NOT NULL,
                    policy_version TEXT NOT NULL,
                    granted_at TEXT NOT NULL,
                    expires_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                );
                CREATE INDEX IF NOT EXISTS idx_consent_expires ON analytics_consents (expires_at);
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS analytics_consents (
                    visitor_hash CHAR(64) PRIMARY KEY,
                    consent_status VARCHAR(16) NOT NULL,
                    policy_version VARCHAR(32) NOT NULL,
                    granted_at DATETIME NOT NULL,
                    expires_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    INDEX idx_consent_expires (expires_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        }
    }

    public static function getSetting(PDO $pdo, string $key, string $default = ''): string
    {
        try {
            $stmt = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = :k LIMIT 1");
            $stmt->execute([':k' => $key]);
            $val = $stmt->fetchColumn();
            if ($val !== false && trim((string)$val) !== '') {
                return trim((string)$val);
            }
        } catch (\Throwable $e) {
        }
        $envVal = self::env($key, '');
        if ($envVal !== '') {
            return $envVal;
        }
        return $default;
    }

    public static function setSetting(PDO $pdo, string $key, string $value): void
    {
        $trimmedVal = trim($value);
        if ($trimmedVal === '') {
            $del = $pdo->prepare("DELETE FROM app_settings WHERE setting_key = :k");
            $del->execute([':k' => $key]);
            return;
        }

        $driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if ($driver === 'mysql') {
            $stmt = $pdo->prepare("
                INSERT INTO app_settings (setting_key, setting_value, updated_at)
                VALUES (:k, :v, CURRENT_TIMESTAMP)
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = CURRENT_TIMESTAMP
            ");
            $stmt->execute([':k' => $key, ':v' => $trimmedVal]);
        } else {
            $stmt = $pdo->prepare("
                INSERT OR REPLACE INTO app_settings (setting_key, setting_value, updated_at)
                VALUES (:k, :v, CURRENT_TIMESTAMP)
            ");
            $stmt->execute([':k' => $key, ':v' => $trimmedVal]);
        }
    }

    private static function ensureOwnerTables(PDO $pdo, string $driver): void
    {
        $hasOwnerEmail = false;
        if ($driver === 'sqlite') {
            $cols = $pdo->query("PRAGMA table_info(businesses)")->fetchAll();
            foreach ($cols as $col) {
                if (($col['name'] ?? '') === 'owner_email') {
                    $hasOwnerEmail = true;
                }
            }
            $hasPhotosJson = false;
            foreach ($cols as $col) {
                if (($col['name'] ?? '') === 'photos_json') {
                    $hasPhotosJson = true;
                }
            }
            if (!$hasOwnerEmail) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN owner_email TEXT NULL");
            }
            if (!$hasPhotosJson) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN photos_json TEXT NULL");
            }
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS business_owners (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    email TEXT NOT NULL UNIQUE,
                    full_name TEXT NULL,
                    phone TEXT NULL,
                    google_sub TEXT NULL,
                    password_hash TEXT NULL,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                    last_login_at TEXT DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS business_owner_links (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    owner_id INTEGER NOT NULL REFERENCES business_owners(id) ON DELETE CASCADE,
                    business_id INTEGER NOT NULL REFERENCES businesses(id) ON DELETE CASCADE,
                    linked_via TEXT NOT NULL DEFAULT 'auto_match',
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE(owner_id, business_id)
                );
                CREATE TABLE IF NOT EXISTS app_settings (
                    setting_key TEXT PRIMARY KEY,
                    setting_value TEXT NOT NULL,
                    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
                );
                CREATE TABLE IF NOT EXISTS owner_auth_tokens (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    email TEXT NOT NULL,
                    token_hash TEXT NOT NULL UNIQUE,
                    claim_business_id INTEGER NULL,
                    expires_at INTEGER NOT NULL,
                    used_at INTEGER NULL,
                    created_at TEXT DEFAULT CURRENT_TIMESTAMP
                );
            ");
            $ownerCols = $pdo->query("PRAGMA table_info(business_owners)")->fetchAll();
            $hasPwHash = false;
            $hasAuthVer = false;
            $hasAgeAttested = false;
            foreach ($ownerCols as $oc) {
                if (($oc['name'] ?? '') === 'password_hash') {
                    $hasPwHash = true;
                }
                if (($oc['name'] ?? '') === 'auth_version') {
                    $hasAuthVer = true;
                }
                if (($oc['name'] ?? '') === 'age_attested_at') {
                    $hasAgeAttested = true;
                }
            }
            if (!$hasPwHash) {
                $pdo->exec("ALTER TABLE business_owners ADD COLUMN password_hash TEXT NULL");
            }
            if (!$hasAuthVer) {
                $pdo->exec("ALTER TABLE business_owners ADD COLUMN auth_version INTEGER NOT NULL DEFAULT 1");
            }
            if (!$hasAgeAttested) {
                $pdo->exec("ALTER TABLE business_owners ADD COLUMN age_attested_at TEXT NULL");
            }
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS owner_sessions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    owner_id INTEGER NOT NULL REFERENCES business_owners(id) ON DELETE CASCADE,
                    selector TEXT NOT NULL UNIQUE,
                    validator_hash TEXT NOT NULL,
                    auth_version INTEGER NOT NULL DEFAULT 1,
                    ip_hmac TEXT NULL,
                    user_agent_summary TEXT NULL,
                    expires_at TEXT NOT NULL,
                    revoked_at TEXT NULL,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    last_seen_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_owner_sess_owner ON owner_sessions (owner_id, revoked_at);
                CREATE INDEX IF NOT EXISTS idx_owner_sess_exp ON owner_sessions (expires_at);
            ");
        } else {
            $cols = $pdo->query("SHOW COLUMNS FROM businesses")->fetchAll();
            foreach ($cols as $col) {
                if (($col['Field'] ?? '') === 'owner_email') {
                    $hasOwnerEmail = true;
                }
            }
            $hasPhotosJson = false;
            foreach ($cols as $col) {
                if (($col['Field'] ?? '') === 'photos_json') {
                    $hasPhotosJson = true;
                }
            }
            if (!$hasOwnerEmail) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN owner_email VARCHAR(190) NULL AFTER email_public");
            }
            if (!$hasPhotosJson) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN photos_json TEXT NULL AFTER logo_path");
            }
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS business_owners (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    email VARCHAR(190) NOT NULL UNIQUE,
                    full_name VARCHAR(150) NULL,
                    phone VARCHAR(40) NULL,
                    google_sub VARCHAR(120) NULL,
                    password_hash VARCHAR(255) NULL,
                    auth_version INT UNSIGNED NOT NULL DEFAULT 1,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    last_login_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    INDEX idx_owner_google (google_sub)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $ownerColsMysql = $pdo->query("SHOW COLUMNS FROM business_owners")->fetchAll();
            $hasPwHashMysql = false;
            $hasAuthVerMysql = false;
            $hasAgeAttestedMysql = false;
            foreach ($ownerColsMysql as $ocm) {
                if (($ocm['Field'] ?? '') === 'password_hash') {
                    $hasPwHashMysql = true;
                }
                if (($ocm['Field'] ?? '') === 'auth_version') {
                    $hasAuthVerMysql = true;
                }
                if (($ocm['Field'] ?? '') === 'age_attested_at') {
                    $hasAgeAttestedMysql = true;
                }
            }
            if (!$hasPwHashMysql) {
                $pdo->exec("ALTER TABLE business_owners ADD COLUMN password_hash VARCHAR(255) NULL AFTER google_sub");
            }
            if (!$hasAuthVerMysql) {
                $pdo->exec("ALTER TABLE business_owners ADD COLUMN auth_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER password_hash");
            }
            if (!$hasAgeAttestedMysql) {
                $pdo->exec("ALTER TABLE business_owners ADD COLUMN age_attested_at TIMESTAMP NULL AFTER auth_version");
            }
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS owner_sessions (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    owner_id INT UNSIGNED NOT NULL,
                    selector VARCHAR(32) NOT NULL UNIQUE,
                    validator_hash CHAR(64) NOT NULL,
                    auth_version INT UNSIGNED NOT NULL DEFAULT 1,
                    ip_hmac CHAR(64) NULL,
                    user_agent_summary VARCHAR(255) NULL,
                    expires_at DATETIME NOT NULL,
                    revoked_at DATETIME NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_owner_sess_owner (owner_id, revoked_at),
                    INDEX idx_owner_sess_exp (expires_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS business_owner_links (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    owner_id INT UNSIGNED NOT NULL,
                    business_id INT UNSIGNED NOT NULL,
                    linked_via VARCHAR(40) NOT NULL DEFAULT 'auto_match',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uq_owner_business (owner_id, business_id),
                    INDEX idx_link_business (business_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS app_settings (
                    setting_key VARCHAR(80) PRIMARY KEY,
                    setting_value TEXT NOT NULL,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS owner_auth_tokens (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    email VARCHAR(190) NOT NULL,
                    token_hash CHAR(64) NOT NULL UNIQUE,
                    claim_business_id INT UNSIGNED NULL,
                    expires_at INT UNSIGNED NOT NULL,
                    used_at INT UNSIGNED NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_token_expires (expires_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        }
        self::ensureAlumniProfileColumns($pdo, $driver);
    }

    public static function ensureAlumniProfileColumns(PDO $pdo, string $driver): void
    {
        $cols = [];
        if ($driver === 'sqlite') {
            $stmt = $pdo->query("PRAGMA table_info(business_owners)");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $cols[strtolower($row['name'])] = true;
            }
            if (!isset($cols['alumni_school'])) {
                $pdo->exec("ALTER TABLE business_owners ADD COLUMN alumni_school TEXT NULL");
            }
            if (!isset($cols['alumni_house'])) {
                $pdo->exec("ALTER TABLE business_owners ADD COLUMN alumni_house TEXT NULL");
            }
            if (!isset($cols['alumni_year'])) {
                $pdo->exec("ALTER TABLE business_owners ADD COLUMN alumni_year INTEGER NULL");
            }
            if (!isset($cols['alumni_profile_completed_at'])) {
                $pdo->exec("ALTER TABLE business_owners ADD COLUMN alumni_profile_completed_at TEXT NULL");
            }
        } elseif ($driver === 'mysql') {
            $stmt = $pdo->query("SHOW COLUMNS FROM business_owners");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $cols[strtolower($row['Field'])] = true;
            }
            if (!isset($cols['alumni_school'])) {
                $pdo->exec("ALTER TABLE business_owners ADD COLUMN alumni_school VARCHAR(32) NULL AFTER age_attested_at");
            }
            if (!isset($cols['alumni_house'])) {
                $pdo->exec("ALTER TABLE business_owners ADD COLUMN alumni_house VARCHAR(64) NULL AFTER alumni_school");
            }
            if (!isset($cols['alumni_year'])) {
                $pdo->exec("ALTER TABLE business_owners ADD COLUMN alumni_year SMALLINT UNSIGNED NULL AFTER alumni_house");
            }
            if (!isset($cols['alumni_profile_completed_at'])) {
                $pdo->exec("ALTER TABLE business_owners ADD COLUMN alumni_profile_completed_at DATETIME NULL AFTER alumni_year");
            }
        }
    }

    private static function ensureOutboxAndTakedownTables(PDO $pdo, string $driver): void
    {
        if ($driver === 'sqlite') {
            $bizCols = $pdo->query("PRAGMA table_info(businesses)")->fetchAll();
            $hasPrevStatus = false;
            foreach ($bizCols as $c) {
                if (($c['name'] ?? '') === 'quarantine_prev_status') {
                    $hasPrevStatus = true;
                }
            }
            if (!$hasPrevStatus) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN quarantine_prev_status TEXT NULL");
            }

            $outboxCols = $pdo->query("PRAGMA table_info(email_outbox)")->fetchAll();
            $hasOutboxBizId = false;
            $hasOutboxReplyTo = false;
            foreach ($outboxCols as $oc) {
                if (($oc['name'] ?? '') === 'business_id') {
                    $hasOutboxBizId = true;
                }
                if (($oc['name'] ?? '') === 'reply_to') {
                    $hasOutboxReplyTo = true;
                }
            }
            if (!$hasOutboxBizId) {
                $pdo->exec("ALTER TABLE email_outbox ADD COLUMN business_id INTEGER NULL");
            }
            if (!$hasOutboxReplyTo) {
                $pdo->exec("ALTER TABLE email_outbox ADD COLUMN reply_to TEXT NULL");
            }
            $outboxColNames = array_map(static fn(array $r): string => (string)($r['name'] ?? ''), $outboxCols);
            if (!in_array('lease_until', $outboxColNames, true)) {
                $pdo->exec("ALTER TABLE email_outbox ADD COLUMN lease_until INTEGER NULL");
            }
            if (!in_array('lease_token', $outboxColNames, true)) {
                $pdo->exec("ALTER TABLE email_outbox ADD COLUMN lease_token TEXT NULL");
            }
            if (!in_array('next_retry_at', $outboxColNames, true)) {
                $pdo->exec("ALTER TABLE email_outbox ADD COLUMN next_retry_at INTEGER NULL");
            }
            if (!in_array('expires_at', $outboxColNames, true)) {
                $pdo->exec("ALTER TABLE email_outbox ADD COLUMN expires_at INTEGER NULL");
            }
            $pdo->exec("CREATE INDEX IF NOT EXISTS idx_outbox_business ON email_outbox (business_id)");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS takedown_requests (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    business_id INTEGER NOT NULL REFERENCES businesses(id) ON DELETE CASCADE,
                    requester_name TEXT NOT NULL,
                    requester_email TEXT NOT NULL,
                    reason TEXT NOT NULL,
                    verification_token_hash TEXT NULL,
                    token_expires_at TEXT NULL,
                    verified_at TEXT NULL,
                    status TEXT NOT NULL DEFAULT 'pending_review',
                    ip_hmac TEXT NULL,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    resolved_at TEXT NULL
                );
                CREATE INDEX IF NOT EXISTS idx_takedown_biz_status ON takedown_requests (business_id, status);
                CREATE INDEX IF NOT EXISTS idx_takedown_token ON takedown_requests (verification_token_hash);
            ");
        } else {
            $bizCols = $pdo->query("SHOW COLUMNS FROM businesses")->fetchAll();
            $hasPrevStatus = false;
            foreach ($bizCols as $c) {
                if (($c['Field'] ?? '') === 'quarantine_prev_status') {
                    $hasPrevStatus = true;
                }
            }
            if (!$hasPrevStatus) {
                $pdo->exec("ALTER TABLE businesses ADD COLUMN quarantine_prev_status VARCHAR(24) NULL AFTER status");
            }

            $outboxCols = $pdo->query("SHOW COLUMNS FROM email_outbox")->fetchAll();
            $hasOutboxBizId = false;
            $hasOutboxReplyTo = false;
            foreach ($outboxCols as $oc) {
                if (($oc['Field'] ?? '') === 'business_id') {
                    $hasOutboxBizId = true;
                }
                if (($oc['Field'] ?? '') === 'reply_to') {
                    $hasOutboxReplyTo = true;
                }
            }
            if (!$hasOutboxBizId) {
                $pdo->exec("ALTER TABLE email_outbox ADD COLUMN business_id INT UNSIGNED NULL AFTER id, ADD INDEX idx_outbox_business (business_id)");
            }
            if (!$hasOutboxReplyTo) {
                $pdo->exec("ALTER TABLE email_outbox ADD COLUMN reply_to VARCHAR(190) NULL AFTER recipient_email");
            }
            $pdo->exec("ALTER TABLE businesses MODIFY COLUMN regulator_name VARCHAR(120) NULL, MODIFY COLUMN regulator_license VARCHAR(120) NULL");
            $pdo->exec("ALTER TABLE email_outbox MODIFY COLUMN status ENUM('queued', 'sending', 'sent', 'simulated', 'failed', 'expired') NOT NULL DEFAULT 'queued'");
            $mysqlOutboxColNames = array_map(static fn(array $r): string => (string)($r['Field'] ?? ''), $outboxCols);
            if (!in_array('lease_until', $mysqlOutboxColNames, true)) {
                $pdo->exec("ALTER TABLE email_outbox ADD COLUMN lease_until INT UNSIGNED NULL AFTER attempts");
            }
            if (!in_array('lease_token', $mysqlOutboxColNames, true)) {
                $pdo->exec("ALTER TABLE email_outbox ADD COLUMN lease_token VARCHAR(36) NULL AFTER lease_until");
            }
            if (!in_array('next_retry_at', $mysqlOutboxColNames, true)) {
                $pdo->exec("ALTER TABLE email_outbox ADD COLUMN next_retry_at INT UNSIGNED NULL AFTER lease_until");
            }
            if (!in_array('expires_at', $mysqlOutboxColNames, true)) {
                $pdo->exec("ALTER TABLE email_outbox ADD COLUMN expires_at INT UNSIGNED NULL AFTER next_retry_at");
            }

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS takedown_requests (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    business_id INT UNSIGNED NOT NULL,
                    requester_name VARCHAR(140) NOT NULL,
                    requester_email VARCHAR(190) NOT NULL,
                    reason TEXT NOT NULL,
                    verification_token_hash CHAR(64) NULL,
                    token_expires_at DATETIME NULL,
                    verified_at DATETIME NULL,
                    status VARCHAR(32) NOT NULL DEFAULT 'pending_review',
                    ip_hmac CHAR(64) NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    resolved_at DATETIME NULL,
                    INDEX idx_takedown_biz_status (business_id, status),
                    INDEX idx_takedown_token (verification_token_hash)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        }
    }
}
