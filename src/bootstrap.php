<?php
declare(strict_types=1);

// Updated alumni charter terms: founder attribution retention vs school number purge (#386)
date_default_timezone_set('Africa/Nairobi');

spl_autoload_register(static function (string $class): void {
    $prefix = 'BusherianBiasharas\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

\BusherianBiasharas\Services\PreprodSandbox::boot();

if (!function_exists('bbiz_json_for_html_script')) {
    /**
     * Safely encode data for embedding inside an inline HTML <script> block (#206).
     * Escapes <, >, &, ', and " so '</script>' or HTML entities can never break out of script context.
     */
    function bbiz_json_for_html_script(mixed $value): string
    {
        $encoded = json_encode(
            $value,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        return is_string($encoded) ? $encoded : 'null';
    }
}

if (!function_exists('bbiz_render_maintenance_503')) {
    /**
     * Render a clean fail-closed HTTP 503 Maintenance response without leaking credentials or stack traces (#169).
     */
    function bbiz_render_maintenance_503(?string $requestUri = null): string
    {
        $uri = $requestUri ?? (string)($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string)(parse_url($uri, PHP_URL_PATH) ?? '/');
        $isApi = str_contains($path, '/api/')
            || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

        if (!headers_sent()) {
            http_response_code(503);
            header('Retry-After: 60');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('X-Content-Type-Options: nosniff');
            header('Content-Type: ' . ($isApi ? 'application/json; charset=UTF-8' : 'text/html; charset=UTF-8'));
        }

        if ($isApi) {
            return (string)json_encode([
                'status' => 'error',
                'error' => 'Service temporarily unavailable. Please try again shortly.',
            ]);
        }

        return <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Service Temporarily Unavailable — Busherian Biasharas</title>
  <style>
    body { margin:0; font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif; background:#F9FAFB; color:#111827; display:flex; min-height:100vh; align-items:center; justify-content:center; padding:1.5rem; box-sizing:border-box; }
    .card { max-width:520px; width:100%; background:#fff; border:2px solid #114B3E; border-radius:14px; padding:2rem; box-shadow:0 8px 24px rgba(0,0,0,0.08); text-align:center; }
    .crest { display:inline-flex; width:48px; height:48px; border-radius:12px; background:linear-gradient(135deg,#114B3E,#7B1113); color:#fff; font-weight:800; align-items:center; justify-content:center; margin-bottom:0.85rem; }
    h1 { margin:0 0 0.5rem 0; font-size:1.3rem; color:#114B3E; }
    p { margin:0; font-size:0.92rem; color:#4B5563; line-height:1.55; }
  </style>
</head>
<body>
  <main class="card" data-testid="maintenance-503">
    <div class="crest" aria-hidden="true">BB</div>
    <h1>Directory Temporarily Unavailable</h1>
    <p>Busherian Biasharas is undergoing brief database maintenance and will be back online shortly. Please refresh this page in a minute.</p>
  </main>
</body>
</html>
HTML;
    }
}

if (PHP_SAPI !== 'cli') {
    // Release-promotion maintenance gate (Adversarial H-02): fail-closed during active or interrupted deployment.
    // If .maintenance_deploy.json is present, promotion has not finished and the site remains in 503 maintenance
    // until the deployment script completes or explicit administrator recovery.
    $bbizDeployGateFile = dirname(__DIR__) . '/.maintenance_deploy.json';
    if (is_file($bbizDeployGateFile)) {
        $gateRaw = @file_get_contents($bbizDeployGateFile);
        $gateJson = is_string($gateRaw) ? json_decode($gateRaw, true) : null;
        $rollbackFailed = is_array($gateJson) && !empty($gateJson['rollback_failed']);
        if (!headers_sent()) {
            header('Retry-After: ' . ($rollbackFailed ? '60' : '5'));
        }
        echo bbiz_render_maintenance_503();
        exit;
    }

    set_exception_handler(static function (\Throwable $e): void {
        error_log('[Uncaught Web Exception] ' . get_class($e) . ': ' . $e->getMessage());
        if ($e instanceof \BusherianBiasharas\Config\DatabaseUnavailableException) {
            echo bbiz_render_maintenance_503();
            exit;
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=UTF-8');
        }
        echo 'An unexpected server error occurred. Please try again shortly.';
        exit;
    });
}

if (!function_exists('bbiz_send_security_headers')) {
    function bbiz_send_security_headers(bool $isJson = false): void
    {
        if (!$isJson) {
            \BusherianBiasharas\Services\OwnerAuth::startSecureSession();
        }
        if (headers_sent()) {
            return;
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        if ($isJson) {
            header('Content-Type: application/json; charset=UTF-8');
        }
    }
}

if (!function_exists('bbiz_normalize_ip')) {
    function bbiz_normalize_ip(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '') {
            return '';
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return '';
        }
        // Unwrap IPv4-mapped IPv6 addresses (e.g. ::ffff:104.16.1.1 -> 104.16.1.1)
        if (strlen($bin) === 16 && substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
            $v4 = @inet_ntop(substr($bin, 12));
            return $v4 !== false ? $v4 : '';
        }
        $norm = @inet_ntop($bin);
        return $norm !== false ? $norm : '';
    }
}

if (!function_exists('bbiz_ip_in_cidr')) {
    function bbiz_ip_in_cidr(string $ip, string $cidr): bool
    {
        $normIp = bbiz_normalize_ip($ip);
        if ($normIp === '' || !str_contains($cidr, '/')) {
            return false;
        }
        [$subnet, $prefixStr] = explode('/', trim($cidr), 2);
        if ($prefixStr === '' || !ctype_digit($prefixStr)) {
            return false;
        }
        $normSubnet = bbiz_normalize_ip($subnet);
        if ($normSubnet === '') {
            return false;
        }
        $ipBin = @inet_pton($normIp);
        $subnetBin = @inet_pton($normSubnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        $maxBits = strlen($ipBin) * 8;
        $prefix = (int)$prefixStr;
        if ($prefix < 0 || $prefix > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($prefix, 8);
        $remBits = $prefix % 8;
        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }
        if ($remBits > 0) {
            $mask = (0xFF << (8 - $remBits)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
                return false;
            }
        }
        return true;
    }
}

if (!function_exists('bbiz_is_trusted_cloudflare_proxy')) {
    /**
     * Checks whether the direct peer IP belongs to Cloudflare's published proxy CIDRs
     * (https://www.cloudflare.com/ips-v4 and https://www.cloudflare.com/ips-v6, #533).
     */
    function bbiz_is_trusted_cloudflare_proxy(string $ip): bool
    {
        static $cfCidrs = [
            // Cloudflare IPv4
            '173.245.48.0/20',
            '103.21.244.0/22',
            '103.22.200.0/22',
            '103.31.4.0/22',
            '141.101.64.0/18',
            '108.162.192.0/18',
            '190.93.240.0/20',
            '188.114.96.0/20',
            '197.234.240.0/22',
            '198.41.128.0/17',
            '162.158.0.0/15',
            '104.16.0.0/13',
            '104.24.0.0/14',
            '172.64.0.0/13',
            '131.0.72.0/22',
            // Cloudflare IPv6
            '2400:cb00::/32',
            '2606:4700::/32',
            '2803:f800::/32',
            '2405:b500::/32',
            '2405:8100::/32',
            '2a06:98c0::/29',
            '2c0f:f248::/32',
        ];
        foreach ($cfCidrs as $cidr) {
            if (bbiz_ip_in_cidr($ip, $cidr)) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('bbiz_client_ip')) {
    /**
     * Returns the authoritative client IP address.
     * Trusts HTTP_CF_CONNECTING_IP strictly when REMOTE_ADDR belongs to Cloudflare's
     * published proxy CIDRs so spoofed headers from untrusted origins are ignored (#533).
     */
    function bbiz_client_ip(): string
    {
        $remoteRaw = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($remoteRaw === '') {
            return '127.0.0.1';
        }
        $remoteNorm = bbiz_normalize_ip($remoteRaw);
        $remoteAddr = $remoteNorm !== '' ? $remoteNorm : $remoteRaw;
        if (bbiz_is_trusted_cloudflare_proxy($remoteAddr)) {
            $cfIp = bbiz_normalize_ip((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
            if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP) !== false) {
                return $cfIp;
            }
        }
        return $remoteAddr;
    }
}

if (!function_exists('bbiz_app_version')) {
    function bbiz_app_version(): string
    {
        static $ver = null;
        if ($ver === null) {
            $verPath = dirname(__DIR__) . '/VERSION';
            $ver = trim((string)@file_get_contents($verPath) ?: '0.39.1');
        }
        return $ver;
    }
}

if (!function_exists('bbiz_head_meta_tags')) {
    function bbiz_head_meta_tags(
        string $title = 'Busherian Biasharas — Verified Alumni Business Directory (AHS & AGHS)',
        string $description = 'Discover and support verified businesses owned by alumni of Alliance High School (AHS) and Alliance Girls High School (AGHS) — Strong to Serve & Walk in the Light.',
        string $canonicalPath = '/'
    ): string {
        $baseUrl = rtrim((string)(getenv('APP_URL') ?: 'https://www.busherianbiasharas.com'), '/');
        $cleanPath = '/' . ltrim($canonicalPath, '/');
        $fullUrl = $baseUrl . ($cleanPath === '/index.php' ? '/' : $cleanPath);
        $ogImage = $baseUrl . '/assets/img/og-preview.png';
        $squareIcon = $baseUrl . '/assets/img/bb-icon-512.png';

        $t = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $d = htmlspecialchars($description, ENT_QUOTES, 'UTF-8');
        $u = htmlspecialchars($fullUrl, ENT_QUOTES, 'UTF-8');
        $ogImg = htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8');
        $sqImg = htmlspecialchars($squareIcon, ENT_QUOTES, 'UTF-8');

        $jsonLd = json_encode([
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            'name' => 'Busherian Biasharas',
            'alternateName' => 'AHS & AGHS Verified Alumni Business Directory',
            'url' => $baseUrl . '/',
            'publisher' => [
                '@type' => 'Organization',
                'name' => 'Busherian Biasharas',
                'url' => $baseUrl . '/',
                'logo' => [
                    '@type' => 'ImageObject',
                    'url' => $squareIcon,
                    'width' => 512,
                    'height' => 512,
                ],
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);

        return <<<HTML
  <link rel="icon" type="image/svg+xml" href="/favicon.svg">
  <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
  <link rel="icon" type="image/png" sizes="192x192" href="/favicon-192x192.png">
  <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
  <link rel="shortcut icon" href="/favicon.ico">
  <link rel="manifest" href="/site.webmanifest">
  <meta name="theme-color" content="#7B1113">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="apple-mobile-web-app-title" content="Biasharas">
  <link rel="canonical" href="{$u}">
  <meta property="og:type" content="website">
  <meta property="og:site_name" content="Busherian Biasharas">
  <meta property="og:locale" content="en_KE">
  <meta property="og:title" content="{$t}">
  <meta property="og:description" content="{$d}">
  <meta property="og:url" content="{$u}">
  <meta property="og:image" content="{$ogImg}">
  <meta property="og:image:secure_url" content="{$ogImg}">
  <meta property="og:image:type" content="image/png">
  <meta property="og:image:width" content="1200">
  <meta property="og:image:height" content="630">
  <meta property="og:image:alt" content="Busherian Biasharas — Verified Alumni Business Directory of the Alliances (AHS & AGHS)">
  <meta property="og:image" content="{$sqImg}">
  <meta property="og:image:width" content="512">
  <meta property="og:image:height" content="512">
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="{$t}">
  <meta name="twitter:description" content="{$d}">
  <meta name="twitter:image" content="{$ogImg}">
  <script type="application/ld+json">{$jsonLd}</script>
HTML;
    }
}

if (!function_exists('bbiz_render_hours_and_photos_fields')) {
    function bbiz_render_hours_and_photos_fields(?string $hoursJson = null, ?string $photosJson = null, ?string $logoPath = null): string
    {
        $h = \BusherianBiasharas\Services\HoursEngine::extractFormValues($hoursJson);
        $existingPhotos = \BusherianBiasharas\Services\PhotoUploader::decodePhotosJson($photosJson);

        $wkOpen = htmlspecialchars($h['weekday_open'], ENT_QUOTES, 'UTF-8');
        $wkClose = htmlspecialchars($h['weekday_close'], ENT_QUOTES, 'UTF-8');
        $satOpen = htmlspecialchars($h['sat_open'], ENT_QUOTES, 'UTF-8');
        $satClose = htmlspecialchars($h['sat_close'], ENT_QUOTES, 'UTF-8');
        $satClosedAttr = !empty($h['sat_closed']) ? 'checked' : '';
        $satDisabledAttr = !empty($h['sat_closed']) ? 'disabled' : '';
        $sunOpen = htmlspecialchars($h['sun_open'], ENT_QUOTES, 'UTF-8');
        $sunClose = htmlspecialchars($h['sun_close'], ENT_QUOTES, 'UTF-8');
        $sunClosedAttr = !empty($h['sun_closed']) ? 'checked' : '';
        $sunDisabledAttr = !empty($h['sun_closed']) ? 'disabled' : '';

        $existingLogoHtml = '';
        if ($logoPath !== null && trim($logoPath) !== '') {
            $safeLogoUrl = htmlspecialchars(trim($logoPath), ENT_QUOTES, 'UTF-8');
            $existingLogoHtml = <<<LOGO
            <div id="existing-logo-card" style="margin-bottom:0.75rem;display:flex;align-items:center;gap:1rem;background:#fff;border:1px solid #E2E8F0;border-radius:10px;padding:0.65rem 0.9rem;">
              <div style="width:72px;height:54px;display:flex;align-items:center;justify-content:center;background:#F1F5F9;border-radius:6px;border:1px solid #E2E8F0;overflow:hidden;">
                <img src="{$safeLogoUrl}" alt="Current Company Logo" style="max-width:64px;max-height:46px;object-fit:contain;">
              </div>
              <div style="flex:1;">
                <div style="font-size:0.82rem;font-weight:700;color:#1E293B;">Current Logo Active</div>
                <div style="font-size:0.75rem;color:#64748B;">Upload a new image below to replace it, or check the box to remove it.</div>
              </div>
              <label style="font-size:0.78rem;color:#991B1B;font-weight:700;cursor:pointer;display:flex;align-items:center;gap:0.35rem;white-space:nowrap;">
                <input type="checkbox" name="remove_logo" value="1" id="remove_logo" data-testid="remove-logo-checkbox"> Remove Logo
              </label>
            </div>
LOGO;
        }

        $logoSectionHtml = <<<LOGOSEC
        <!-- COMPANY LOGO UPLOAD (OPTIONAL) -->
        <div style="margin-top:1rem;background:#F8FAFC;border:1px solid #CBD5E1;border-radius:12px;padding:1rem;">
          <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.5rem;margin-bottom:0.35rem;">
            <label for="business_logo" style="font-weight:800;font-size:0.88rem;color:#1E293B;">
              🏢 Official Company Logo (Optional)
            </label>
            <span style="font-size:0.76rem;font-weight:700;background:#E2E8F0;color:#334155;padding:0.2rem 0.6rem;border-radius:999px;">
              PNG, WebP, or JPEG • Transparent background recommended
            </span>
          </div>
          <p style="margin:0 0 0.65rem 0;font-size:0.8rem;color:#475569;">
            Your logo is featured on directory cards and profile header banners. If uploaded, it replaces the school-initials abbreviation on your listing card.
          </p>
          {$existingLogoHtml}
          <input type="file" id="business_logo" name="business_logo" accept="image/png,image/jpeg,image/webp" class="input-control" data-testid="business-logo-input" style="background:#fff;padding:0.45rem;">
          <input type="hidden" id="business_logo_data_url" name="business_logo_data_url" value="">
          <div id="business-logo-preview" style="margin-top:0.65rem;"></div>
        </div>
LOGOSEC;

        $existingPhotosHtml = '';
        if (!empty($existingPhotos)) {
            $cards = '';
            foreach ($existingPhotos as $idx => $photoUrl) {
                $safeUrl = htmlspecialchars($photoUrl, ENT_QUOTES, 'UTF-8');
                $num = $idx + 1;
                $cards .= <<<CARD
                <div class="existing-photo-item" style="border:1px solid #D1D5DB;border-radius:10px;padding:0.45rem;background:#fff;width:130px;text-align:center;">
                  <img src="{$safeUrl}" alt="Business Photo {$num}" style="width:100%;height:82px;object-fit:cover;border-radius:6px;display:block;margin-bottom:0.35rem;">
                  <label style="font-size:0.74rem;color:#991B1B;font-weight:700;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:0.25rem;">
                    <input type="checkbox" name="remove_photos[]" value="{$safeUrl}" class="remove-photo-checkbox"> Remove
                  </label>
                </div>
CARD;
            }
            $existingPhotosHtml = <<<WRAP
            <div style="margin-bottom:0.75rem;">
              <div style="font-size:0.78rem;font-weight:700;color:#374151;margin-bottom:0.35rem;">Current Uploaded Photos (Check "Remove" to delete upon saving):</div>
              <div style="display:flex;gap:0.65rem;flex-wrap:wrap;" id="existing-photos-list">{$cards}</div>
            </div>
WRAP;
        }

        return <<<HTML
        <!-- OPERATING HOURS: MON-FRI, SATURDAY & SUNDAY (EAT) -->
        <div style="margin-top:1rem;background:#F9FAFB;border:1px solid #E5E7EB;border-radius:12px;padding:1rem;">
          <div style="font-weight:800;font-size:0.88rem;color:#114B3E;margin-bottom:0.65rem;">
            🕒 Operating Hours (EAT — Monday to Sunday)
          </div>
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(215px,1fr));gap:0.9rem;">
            <!-- Monday to Friday -->
            <div style="background:#fff;border:1px solid #E5E7EB;border-radius:10px;padding:0.75rem;">
              <div style="font-weight:700;font-size:0.82rem;color:#1F2937;margin-bottom:0.45rem;">Monday – Friday</div>
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.5rem;">
                <div>
                  <label for="hours_weekday_open" style="font-size:0.74rem;font-weight:600;color:#4B5563;display:block;margin-bottom:0.15rem;">Open</label>
                  <input type="time" id="hours_weekday_open" name="hours_weekday_open" class="input-control" value="{$wkOpen}">
                </div>
                <div>
                  <label for="hours_weekday_close" style="font-size:0.74rem;font-weight:600;color:#4B5563;display:block;margin-bottom:0.15rem;">Close</label>
                  <input type="time" id="hours_weekday_close" name="hours_weekday_close" class="input-control" value="{$wkClose}">
                </div>
              </div>
            </div>

            <!-- Saturday -->
            <div style="background:#fff;border:1px solid #E5E7EB;border-radius:10px;padding:0.75rem;">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:0.45rem;">
                <span style="font-weight:700;font-size:0.82rem;color:#1F2937;">Saturday</span>
                <label style="font-size:0.75rem;color:#4B5563;display:flex;align-items:center;gap:0.25rem;cursor:pointer;">
                  <input type="checkbox" id="hours_sat_closed" name="hours_sat_closed" value="1" {$satClosedAttr}> Closed
                </label>
              </div>
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.5rem;">
                <div>
                  <label for="hours_sat_open" style="font-size:0.74rem;font-weight:600;color:#4B5563;display:block;margin-bottom:0.15rem;">Open</label>
                  <input type="time" id="hours_sat_open" name="hours_sat_open" class="input-control" value="{$satOpen}" {$satDisabledAttr}>
                </div>
                <div>
                  <label for="hours_sat_close" style="font-size:0.74rem;font-weight:600;color:#4B5563;display:block;margin-bottom:0.15rem;">Close</label>
                  <input type="time" id="hours_sat_close" name="hours_sat_close" class="input-control" value="{$satClose}" {$satDisabledAttr}>
                </div>
              </div>
            </div>

            <!-- Sunday -->
            <div style="background:#fff;border:1px solid #E5E7EB;border-radius:10px;padding:0.75rem;">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:0.45rem;">
                <span style="font-weight:700;font-size:0.82rem;color:#1F2937;">Sunday</span>
                <label style="font-size:0.75rem;color:#4B5563;display:flex;align-items:center;gap:0.25rem;cursor:pointer;">
                  <input type="checkbox" id="hours_sun_closed" name="hours_sun_closed" value="1" {$sunClosedAttr}> Closed
                </label>
              </div>
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.5rem;">
                <div>
                  <label for="hours_sun_open" style="font-size:0.74rem;font-weight:600;color:#4B5563;display:block;margin-bottom:0.15rem;">Open</label>
                  <input type="time" id="hours_sun_open" name="hours_sun_open" class="input-control" value="{$sunOpen}" {$sunDisabledAttr}>
                </div>
                <div>
                  <label for="hours_sun_close" style="font-size:0.74rem;font-weight:600;color:#4B5563;display:block;margin-bottom:0.15rem;">Close</label>
                  <input type="time" id="hours_sun_close" name="hours_sun_close" class="input-control" value="{$sunClose}" {$sunDisabledAttr}>
                </div>
              </div>
            </div>
          </div>
        </div>

        {$logoSectionHtml}

        <!-- BUSINESS PHOTOS UPLOAD (OPTIONAL: 3 TO 10 RECOMMENDED, MAX 10) -->
        <div style="margin-top:1rem;background:#F0FDF4;border:1px solid #A7F3D0;border-radius:12px;padding:1rem;">
          <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.5rem;margin-bottom:0.35rem;">
            <label for="business_photos" style="font-weight:800;font-size:0.88rem;color:#065F46;">
              📸 Business Photos (Optional — 3 to 10 Photos Recommended, Max 10)
            </label>
            <span id="photo-count-badge" style="font-size:0.76rem;font-weight:700;background:#D1FAE5;color:#065F46;padding:0.2rem 0.6rem;border-radius:999px;">
              Up to 10 photos • Automatically resized &amp; location privacy protected
            </span>
          </div>
          <p style="margin:0 0 0.65rem 0;font-size:0.8rem;color:#047857;">
            Showcase your storefront, products, team, or work in action. Large phone photos are automatically resized in your browser for fast upload and any private location details attached by your phone camera are automatically removed.
          </p>
          {$existingPhotosHtml}
          <input type="file" id="business_photos" name="business_photos[]" accept="image/jpeg,image/png,image/webp" multiple class="input-control" style="background:#fff;padding:0.45rem;">
          <input type="hidden" id="business_photos_data_json" name="business_photos_data_json" value="">
          <div id="business-photos-preview" style="display:flex;gap:0.65rem;flex-wrap:wrap;margin-top:0.65rem;"></div>
          <div id="business-photos-status" style="font-size:0.78rem;color:#065F46;margin-top:0.35rem;display:none;"></div>
        </div>
HTML;
    }
}



if (!function_exists('bbiz_render_specialty_finder')) {
    /**
     * Render natural-language-powered Type-Ahead Specialty Finder across all 116 specialties,
     * morphological stems, domain concepts & English/Swahili synonyms (#274, #276).
     */
    function bbiz_render_specialty_finder(array $taxonomyTree): string
    {
        $conceptsMap = \BusherianBiasharas\Services\CategoryMatcher::SPECIALTY_CONCEPT_KEYWORDS;
        $compactTree = [];
        foreach ($taxonomyTree as $sec) {
            $specs = [];
            foreach (($sec['specialties'] ?? []) as $sp) {
                $sName = (string)($sp['name'] ?? '');
                $specs[] = [
                    'id' => (int)($sp['id'] ?? 0),
                    'name' => $sName,
                    'concepts' => (string)($conceptsMap[$sName] ?? ''),
                    'is_regulated' => !empty($sp['is_regulated']),
                    'regulator_default' => $sp['regulator_default'] ?? null,
                    'regulator_options' => $sp['regulator_options'] ?? [],
                ];
            }
            $compactTree[] = [
                'id' => (int)($sec['id'] ?? 0),
                'name' => (string)($sec['name'] ?? ''),
                'specialties' => $specs,
            ];
        }
        $nlConfig = [
            'synonyms' => \BusherianBiasharas\Services\CategoryMatcher::SYNONYM_LEXICON,
            'stems' => \BusherianBiasharas\Services\CategoryMatcher::OCCUPATION_STEM_MAP,
            'stopwords' => \BusherianBiasharas\Services\CategoryMatcher::NL_STOPWORDS,
        ];
        $taxJson = htmlspecialchars(
            (string)json_encode($compactTree, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ENT_QUOTES,
            'UTF-8'
        );
        $nlJson = htmlspecialchars(
            (string)json_encode($nlConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ENT_QUOTES,
            'UTF-8'
        );

        return <<<HTML
        <div class="specialty-finder-box" data-specialty-finder="1" data-testid="specialty-finder-box" data-taxonomy-json="{$taxJson}" data-synonyms-json="{$nlJson}">
          <label for="specialty-quick-finder" class="specialty-finder-label">
            ✨ Not sure which sector fits? Describe what you do in plain language (or type a keyword)
          </label>
          <div class="specialty-finder-input-wrap">
            <input
              type="search"
              id="specialty-quick-finder"
              data-testid="specialty-quick-finder"
              class="input-control specialty-finder-input"
              autocomplete="off"
              spellcheck="false"
              role="combobox"
              aria-autocomplete="list"
              aria-expanded="false"
              aria-controls="specialty-finder-results"
              placeholder="e.g. I am an arthropod macro photographer, We help authors edit &amp; publish books, wakili...">
            <button type="button" id="specialty-finder-clear" class="specialty-finder-clear" aria-label="Clear specialty search" hidden>&times;</button>
            <div id="specialty-finder-results" data-testid="specialty-finder-results" class="specialty-finder-results" role="listbox" aria-label="Matching specialties" hidden></div>
          </div>
          <div id="specialty-finder-status" data-testid="specialty-finder-status" class="specialty-finder-status" aria-live="polite"></div>
        </div>
HTML;
    }
}

if (!function_exists('bbiz_render_secondary_specialty_fields')) {
    /**
     * Render optional Secondary Industry Sector & Specialty selectors (with natural-language quick finder)
     * plus Multi-Business Owner Portfolio guidance across all 4 listing forms (#280).
     */
    function bbiz_render_secondary_specialty_fields(
        array $taxonomyTree,
        ?int $currentSecSectorId = null,
        ?int $currentSecSpecId = null,
        string $savedRegulatorName = ''
    ): string {
        $secIdVal = ($currentSecSectorId !== null && $currentSecSectorId > 0) ? $currentSecSectorId : 0;
        $specIdVal = ($currentSecSpecId !== null && $currentSecSpecId > 0) ? $currentSecSpecId : 0;
        $escSavedReg = htmlspecialchars(trim($savedRegulatorName), ENT_QUOTES, 'UTF-8');

        $sectorOpts = '<option value="">None (Single Industry Sector)</option>';
        foreach ($taxonomyTree as $sec) {
            $sid = (int)($sec['id'] ?? 0);
            $sname = htmlspecialchars((string)($sec['name'] ?? ''), ENT_QUOTES, 'UTF-8');
            $sel = ($secIdVal > 0 && $sid === $secIdVal) ? ' selected' : '';
            $sectorOpts .= "<option value=\"{$sid}\"{$sel}>{$sname}</option>";
        }

        $clearHidden = ($secIdVal > 0 || $specIdVal > 0) ? '' : ' hidden';

        return <<<HTML
        <div class="secondary-specialty-box" data-secondary-specialty-box="1" data-testid="secondary-specialty-box" data-initial-sec-sector-id="{$secIdVal}" data-initial-sec-spec-id="{$specIdVal}" data-saved-regulator="{$escSavedReg}">
          <div class="secondary-specialty-header">
            <div>
              <div class="secondary-specialty-title">
                🔀 Secondary Industry Sector &amp; Specialty <span class="secondary-specialty-optional">(Optional — if this business spans two fields)</span>
              </div>
              <p class="secondary-specialty-hint">
                Offer services across two domains under one business name (e.g. <em>Book Publishing</em> + <em>Mobile App &amp; Web Development</em>)? Add your second field below so visitors find you under both directory filters.
              </p>
            </div>
            <button type="button" id="btn-clear-secondary-specialty" data-testid="btn-clear-secondary-specialty" class="btn btn-outline secondary-specialty-clear-btn"{$clearHidden}>
              ✕ Clear Secondary Field
            </button>
          </div>

          <div class="specialty-finder-input-wrap" style="margin-top:0.55rem;">
            <input
              type="search"
              id="secondary-specialty-quick-finder"
              data-testid="secondary-specialty-quick-finder"
              class="input-control specialty-finder-input"
              autocomplete="off"
              spellcheck="false"
              role="combobox"
              aria-autocomplete="list"
              aria-expanded="false"
              aria-controls="secondary-specialty-finder-results"
              placeholder="Optional quick search for 2nd field (e.g. We also build mobile apps &amp; websites)...">
            <button type="button" id="secondary-specialty-finder-clear" class="specialty-finder-clear" aria-label="Clear secondary specialty search" hidden>&times;</button>
            <div id="secondary-specialty-finder-results" data-testid="secondary-specialty-finder-results" class="specialty-finder-results" role="listbox" aria-label="Matching secondary specialties" hidden></div>
          </div>
          <div id="secondary-specialty-finder-status" data-testid="secondary-specialty-finder-status" class="specialty-finder-status" aria-live="polite"></div>

          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:0.85rem;margin-top:0.65rem;">
            <div>
              <label for="secondary_sector_id" style="font-weight:700;font-size:0.82rem;display:block;margin-bottom:0.25rem;color:#1F2937;">Secondary Industry Sector (Optional)</label>
              <select id="secondary_sector_id" name="secondary_sector_id" data-testid="secondary-sector-select" class="select-control">
                {$sectorOpts}
              </select>
            </div>
            <div>
              <label for="secondary_specialty_id" style="font-weight:700;font-size:0.82rem;display:block;margin-bottom:0.25rem;color:#1F2937;">Secondary Specialty (Optional)</label>
              <select id="secondary_specialty_id" name="secondary_specialty_id" data-testid="secondary-specialty-select" class="select-control">
                <option value="">None — Select Secondary Sector first...</option>
              </select>
            </div>
          </div>

          <div class="multi-business-guidance-note" data-testid="multi-business-guidance-note">
            🏢 <strong>Running completely separate companies?</strong> If your ventures operate under distinct business names, brands, or premises, register each company as its own listing using the <strong>same Owner Login Email</strong> on <a href="/submit.php">Submit a Biashara</a> — you can manage all of your businesses side by side from one <a href="/owner/index.php">My Businesses dashboard</a>.
          </div>
        </div>
HTML;
    }
}

if (!function_exists('bbiz_render_place_fields')) {
    /**
     * Render cascading 2-level Place selectors (Level 1: Country -> Level 2: City / County / State) (#97).
     */
    function bbiz_render_place_fields(string $currentCountry = 'Kenya', string $currentCity = 'Nairobi'): string
    {
        $hierarchy = \BusherianBiasharas\Services\LocationEngine::getPlaceHierarchy();
        $unitLabels = \BusherianBiasharas\Services\LocationEngine::getPlaceUnitLabels();
        $curCountry = trim($currentCountry) !== '' ? trim($currentCountry) : 'Kenya';
        $curCity = trim($currentCity) !== '' ? trim($currentCity) : 'Nairobi';

        $isKnownCountry = array_key_exists($curCountry, $hierarchy);
        $countrySelectVal = $isKnownCountry ? $curCountry : '__custom__';
        $countryCustomVal = $isKnownCountry ? '' : htmlspecialchars($curCountry, ENT_QUOTES, 'UTF-8');
        $countryCustomDisplay = $isKnownCountry ? 'none' : 'block';

        $unitLabel = $isKnownCountry
            ? \BusherianBiasharas\Services\LocationEngine::getUnitLabelForCountry($curCountry)
            : 'County / State / District';
        $escUnitLabel = htmlspecialchars($unitLabel, ENT_QUOTES, 'UTF-8');

        $countryOptionsHtml = '';
        foreach (array_keys($hierarchy) as $cName) {
            $sel = ($countrySelectVal === $cName) ? 'selected' : '';
            $esc = htmlspecialchars($cName, ENT_QUOTES, 'UTF-8');
            $countryOptionsHtml .= "<option value=\"{$esc}\" {$sel}>{$esc}</option>";
        }
        $customCountrySel = ($countrySelectVal === '__custom__') ? 'selected' : '';
        $countryOptionsHtml .= "<option value=\"__custom__\" {$customCountrySel}>+ Other Country (Type Below)</option>";

        $knownCities = $isKnownCountry ? $hierarchy[$curCountry] : [];
        $isKnownCity = in_array($curCity, $knownCities, true);
        $citySelectVal = ($isKnownCountry && $isKnownCity) ? $curCity : '__custom__';
        $cityCustomVal = ($citySelectVal === '__custom__') ? htmlspecialchars($curCity, ENT_QUOTES, 'UTF-8') : '';
        $cityCustomDisplay = ($citySelectVal === '__custom__') ? 'block' : 'none';

        $cityOptionsHtml = '';
        foreach ($knownCities as $plName) {
            $sel = ($citySelectVal === $plName) ? 'selected' : '';
            $esc = htmlspecialchars($plName, ENT_QUOTES, 'UTF-8');
            $cityOptionsHtml .= "<option value=\"{$esc}\" {$sel}>{$esc}</option>";
        }
        $customCitySel = ($citySelectVal === '__custom__') ? 'selected' : '';
        $cityOptionsHtml .= "<option value=\"__custom__\" {$customCitySel}>+ Other {$escUnitLabel} (Type Below)</option>";

        $hierarchyJson = htmlspecialchars((string)json_encode($hierarchy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8');
        $unitLabelsJson = htmlspecialchars((string)json_encode($unitLabels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8');
        $escInitCity = htmlspecialchars($curCity, ENT_QUOTES, 'UTF-8');

        return <<<HTML
          <div data-place-hierarchy="{$hierarchyJson}" data-place-unit-labels="{$unitLabelsJson}" data-initial-city="{$escInitCity}">
            <label for="country" style="font-weight:700;font-size:0.85rem;display:block;margin-bottom:0.3rem;">Country *</label>
            <select id="country" name="country" class="select-control" required>
              {$countryOptionsHtml}
            </select>
            <input type="text" id="country_custom" name="country_custom" class="input-control"
              value="{$countryCustomVal}" placeholder="Enter Country Name..."
              style="margin-top:0.4rem;display:{$countryCustomDisplay};">
          </div>
          <div>
            <label id="city_county_label" for="city_county" style="font-weight:700;font-size:0.85rem;display:block;margin-bottom:0.3rem;">{$escUnitLabel} *</label>
            <select id="city_county" name="city_county" class="select-control" required>
              {$cityOptionsHtml}
            </select>
            <input type="text" id="city_county_custom" name="city_county_custom" class="input-control"
              value="{$cityCustomVal}" placeholder="Enter {$escUnitLabel}..."
              style="margin-top:0.4rem;display:{$cityCustomDisplay};">
          </div>
HTML;
    }
}


if (!function_exists('bbiz_render_github_delete_modal')) {
    /**
     * Render GitHub-style 2-step Delete Listing Confirmation Modal (#126, #127, #128):
     * Step 1: Ask if the user is sure of what they are doing ("Yes, I am sure — Proceed").
     * Step 2: Require typing the exact Business Name to unlock the final Delete submit button.
     */
    function bbiz_render_github_delete_modal(
        string $csrfToken,
        string $defaultActionUrl = '',
        int $defaultBizId = 0,
        string $defaultBizName = '',
        string $actionFieldName = 'post_action',
        string $actionFieldValue = 'delete'
    ): string {
        $escCsrf = htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8');
        $escActionUrl = htmlspecialchars($defaultActionUrl, ENT_QUOTES, 'UTF-8');
        $escBizName = htmlspecialchars($defaultBizName, ENT_QUOTES, 'UTF-8');
        $escActionField = htmlspecialchars($actionFieldName, ENT_QUOTES, 'UTF-8');
        $escActionVal = htmlspecialchars($actionFieldValue, ENT_QUOTES, 'UTF-8');

        return <<<HTML
        <div id="bbiz-github-delete-modal" hidden style="display:none;position:fixed;inset:0;background:rgba(17,24,39,0.68);z-index:9999;align-items:center;justify-content:center;padding:1rem;">
          <div role="dialog" aria-modal="true" aria-labelledby="delete-modal-title" style="background:#ffffff;border:2px solid #DC2626;border-radius:14px;max-width:520px;width:100%;box-shadow:0 20px 45px rgba(0,0,0,0.32);overflow:hidden;">
            <div style="background:#FEF2F2;border-bottom:1px solid #FECACA;padding:1rem 1.25rem;display:flex;justify-content:space-between;align-items:center;">
              <h3 id="delete-modal-title" style="margin:0;font-size:1.05rem;color:#991B1B;font-weight:800;">
                ⚠️ Delete Business Listing
              </h3>
              <button type="button" id="btn-delete-modal-close" aria-label="Close" style="background:none;border:none;font-size:1.25rem;font-weight:800;color:#991B1B;cursor:pointer;line-height:1;">&times;</button>
            </div>

            <div style="padding:1.25rem;">
              <div style="background:#FFFBEB;border:1px solid #F59E0B;border-radius:8px;padding:0.75rem 0.9rem;margin-bottom:1rem;font-size:0.84rem;color:#92400E;">
                <strong>Unexpected bad things will happen if you don't read this!</strong><br>
                This will permanently delete <strong id="delete-modal-biz-label">{$escBizName}</strong>, its uploaded photos, and its directory record. This action cannot be undone.
              </div>

              <!-- STEP 1: Ask if they are sure of what they are doing -->
              <div id="delete-modal-step-1">
                <p style="margin:0 0 1rem 0;font-size:0.92rem;font-weight:700;color:#111827;">
                  Are you sure you know what you are doing and want to permanently delete this business listing?
                </p>
                <div style="display:flex;justify-content:flex-end;gap:0.65rem;flex-wrap:wrap;">
                  <button type="button" id="btn-delete-step1-cancel" class="btn btn-outline">No, Keep Listing</button>
                  <button type="button" id="btn-delete-step1-yes" class="btn btn-crimson">Yes, I am sure — Proceed</button>
                </div>
              </div>

              <!-- STEP 2: Type exact business name to unlock submit button -->
              <form id="delete-modal-step-2" method="POST" action="{$escActionUrl}" style="display:none;margin:0;">
                <input type="hidden" name="csrf_token" value="{$escCsrf}">
                <input type="hidden" name="business_id" id="delete-modal-biz-id" value="{$defaultBizId}">
                <input type="hidden" name="{$escActionField}" id="delete-modal-action-field" value="{$escActionVal}">

                <label for="delete-confirm-name-input" style="display:block;font-size:0.86rem;color:#111827;margin-bottom:0.45rem;">
                  To confirm deletion, type <strong id="delete-modal-expected-name" style="color:#991B1B;user-select:all;">{$escBizName}</strong> in the box below:
                </label>
                <input type="text" id="delete-confirm-name-input" name="confirm_business_name" class="input-control"
                  autocomplete="off" spellcheck="false" placeholder="Type the exact business name..." required
                  style="margin-bottom:0.9rem;border:2px solid #FCA5A5;">

                <div style="display:flex;justify-content:space-between;align-items:center;gap:0.65rem;">
                  <button type="button" id="btn-delete-step2-cancel" class="btn btn-outline">Cancel</button>
                  <button type="submit" id="btn-delete-final-submit" class="btn btn-crimson" disabled
                    style="flex:1;justify-content:center;opacity:0.45;cursor:not-allowed;">
                    🗑️ I understand, delete this listing
                  </button>
                </div>
              </form>
            </div>
          </div>
        </div>

        <script>
          (function () {
            const modal = document.getElementById('bbiz-github-delete-modal');
            const step1 = document.getElementById('delete-modal-step-1');
            const step2Form = document.getElementById('delete-modal-step-2');
            const bizLabel = document.getElementById('delete-modal-biz-label');
            const expectedLabel = document.getElementById('delete-modal-expected-name');
            const bizIdInput = document.getElementById('delete-modal-biz-id');
            const nameInput = document.getElementById('delete-confirm-name-input');
            const finalSubmitBtn = document.getElementById('btn-delete-final-submit');
            const yesBtn = document.getElementById('btn-delete-step1-yes');
            const closeBtns = [
              document.getElementById('btn-delete-modal-close'),
              document.getElementById('btn-delete-step1-cancel'),
              document.getElementById('btn-delete-step2-cancel')
            ];

            if (!modal || !step1 || !step2Form || !nameInput || !finalSubmitBtn || !yesBtn) return;

            let expectedName = expectedLabel ? expectedLabel.textContent.trim() : '';

            function syncSubmitState() {
              const typed = nameInput.value.trim();
              const matches = expectedName !== '' && typed === expectedName;
              finalSubmitBtn.disabled = !matches;
              finalSubmitBtn.style.opacity = matches ? '1' : '0.45';
              finalSubmitBtn.style.cursor = matches ? 'pointer' : 'not-allowed';
            }

            function openDeleteModal(bizName, bizId, actionUrl) {
              expectedName = (bizName || '').trim();
              if (bizLabel) bizLabel.textContent = expectedName;
              if (expectedLabel) expectedLabel.textContent = expectedName;
              if (bizIdInput && bizId) bizIdInput.value = String(bizId);
              if (actionUrl) step2Form.setAttribute('action', actionUrl);

              nameInput.value = '';
              syncSubmitState();
              step1.style.display = 'block';
              step2Form.style.display = 'none';
              modal.hidden = false;
              modal.style.display = 'flex';
            }

            function closeDeleteModal() {
              modal.hidden = true;
              modal.style.display = 'none';
              nameInput.value = '';
              syncSubmitState();
            }

            yesBtn.addEventListener('click', () => {
              step1.style.display = 'none';
              step2Form.style.display = 'block';
              nameInput.focus();
            });

            nameInput.addEventListener('input', syncSubmitState);

            step2Form.addEventListener('submit', (e) => {
              if (nameInput.value.trim() !== expectedName) {
                e.preventDefault();
              }
            });

            closeBtns.forEach(btn => {
              if (btn) btn.addEventListener('click', closeDeleteModal);
            });

            modal.addEventListener('click', (e) => {
              if (e.target === modal) closeDeleteModal();
            });

            document.querySelectorAll('[data-open-delete-modal]').forEach(trigger => {
              trigger.addEventListener('click', () => {
                const bName = trigger.getAttribute('data-delete-biz-name') || expectedName;
                const bId = trigger.getAttribute('data-delete-biz-id') || (bizIdInput ? bizIdInput.value : '');
                const aUrl = trigger.getAttribute('data-delete-action-url') || step2Form.getAttribute('action');
                openDeleteModal(bName, bId, aUrl);
              });
            });
          })();
        </script>
HTML;
    }
}

if (!function_exists('bbiz_render_booking_fields')) {
    /**
     * Render optional Appointment & Consultation Booking configuration across all 4 listing forms (#282, #283).
     */
    function bbiz_render_booking_fields(bool $bookingEnabled = false, string $bookingUrl = ''): string
    {
        $checkedAttr = ($bookingEnabled || trim($bookingUrl) !== '') ? 'checked' : '';
        $safeUrl = htmlspecialchars(trim($bookingUrl), ENT_QUOTES, 'UTF-8');

        return <<<HTML
        <div class="booking-config-box" data-booking-config-box="1" data-testid="booking-config-box">
          <input type="hidden" name="booking_fields_present" value="1">
          <label for="booking_enabled" class="booking-config-toggle-label">
            <input type="checkbox" id="booking_enabled" name="booking_enabled" value="1" data-testid="booking-enabled-checkbox" {$checkedAttr}>
            <span>📅 Enable Direct Appointment / Consultation Booking on This Listing <span class="booking-config-optional">(Optional — Free)</span></span>
          </label>
          <p class="booking-config-hint">
            Turn your listing into a direct client booking channel — ideal for clinics, advocates, consultants, salons, photographers, tutors, and service studios.
          </p>
          <div class="booking-config-url-row">
            <label for="booking_url" style="font-weight:700;font-size:0.82rem;display:block;margin-bottom:0.25rem;color:#114B3E;">
              External Booking Page URL <span style="font-weight:500;color:#6B7280;">(Optional — Calendly, Cal.com, Google Appointments, Booksy, Fresha, or your own booking page)</span>
            </label>
            <input
              type="url"
              id="booking_url"
              name="booking_url"
              maxlength="350"
              data-testid="booking-url-input"
              class="input-control"
              value="{$safeUrl}"
              placeholder="https://calendly.com/your-practice/consultation (or leave blank to receive WhatsApp / Email slot requests)">
            <div style="font-size:0.76rem;color:#4B5563;margin-top:0.3rem;line-height:1.4;">
              If you paste an external scheduler link above, the <strong>📅 Book Appointment</strong> button opens your scheduler directly. If left blank while enabled, visitors can pick a preferred date &amp; time window and send a structured request via WhatsApp or spam-protected Email.
            </div>
          </div>
        </div>
HTML;
    }
}

if (!function_exists('bbiz_render_community_charter_clauses')) {
    /**
     * Render the 4 approved Community Charter & Free-Forever Guarantee clauses (#298, #299, #300).
     */
    function bbiz_render_community_charter_clauses(): string
    {
        return <<<'HTML'
        <div class="charter-clauses-grid" data-testid="charter-clauses-grid">
          <section class="charter-clause-card" data-testid="charter-clause-1">
            <div class="charter-clause-badge">1. Free-Forever Core Listing Guarantee</div>
            <p class="charter-clause-body">
              Standard listings for verified <strong>AHS &amp; AGHS</strong> alumni businesses are <strong>100% free forever</strong> &mdash; including up to 10 photos, Primary + Secondary specialties, live map pin &amp; turn-by-turn directions, and direct Call, WhatsApp, Email, and Website buttons.
            </p>
          </section>

          <section class="charter-clause-card" data-testid="charter-clause-2">
            <div class="charter-clause-badge">2. Zero Fee on Direct Bookings &amp; Self-Served B2B Leads</div>
            <p class="charter-clause-body">
              Linking your own booking page (Calendly, Cal.com, Google, or your website) or receiving built-in WhatsApp/Email appointment requests and B2B shortlist inquiries is <strong>100% free with zero platform commission</strong>.
            </p>
          </section>

          <section class="charter-clause-card" data-testid="charter-clause-3">
            <div class="charter-clause-badge">3. Optional Growth Tools &amp; Fair Placement Cap</div>
            <p class="charter-clause-body">
              To fund secure hosting, verification, and ongoing engineering without ever charging at the front door, we may offer strictly optional <strong>Biashara Pro</strong> upgrades (such as automated SMS reminders, extended galleries/brochures, or priority spotlights capped at <strong>at most 2 clearly badged spots per category</strong>) and <strong>1 clearly labeled Corporate Sponsor per sector</strong>.
            </p>
          </section>

          <section class="charter-clause-card" data-testid="charter-clause-4">
            <div class="charter-clause-badge">4. Verification &amp; Privacy Non-Negotiables</div>
            <p class="charter-clause-body">
              No non-alumni business can ever buy an alumni listing. School vetting details are used strictly to verify alumni affiliation, with School Number permanently deleted immediately upon verification. Founder personal attribution is 100% voluntary and opt-in under Kenya DPA 2019, keeping founder personal names confidential by default and revocable at any time via the Owner Portal. The directory runs <strong>zero third-party ad-tech trackers</strong>.
            </p>
          </section>
        </div>
HTML;
    }
}

/**
 * Non-blocking CLI process overlap guard using OS flock() (#235 R3-LOW-03).
 * Returns the open file handle (caller MUST keep variable in scope until exit), or null if another instance holds the lock.
 *
 * @return resource|null
 */
function bbiz_acquire_cli_worker_lock(string $lockName)
{
    $safeName = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $lockName) ?: 'worker';
    $lockDir = trim((string)(getenv('BBIZ_CLI_LOCK_DIR') ?: ''));
    if ($lockDir === '') {
        $lockDir = dirname(__DIR__) . '/storage/locks';
    }
    if (!is_dir($lockDir)) {
        @mkdir($lockDir, 0770, true);
    }
    $lockFile = rtrim($lockDir, '/') . '/' . $safeName . '.lock';
    $fp = @fopen($lockFile, 'c+');
    if ($fp === false) {
        throw new \RuntimeException("Unable to open CLI lockfile: {$lockFile}");
    }
    if (!@flock($fp, LOCK_EX | LOCK_NB)) {
        @fclose($fp);
        return null;
    }
    @ftruncate($fp, 0);
    @fwrite($fp, (string)getmypid() . ' ' . gmdate('c') . PHP_EOL);
    @fflush($fp);
    $holdMs = (int)(getenv('BBIZ_CLI_TEST_HOLD_MS') ?: 0);
    if ($holdMs > 0 && strtolower((string)(getenv('APP_ENV') ?: '')) === 'testing') {
        usleep(min(3000, $holdMs) * 1000);
    }
    return $fp;
}
