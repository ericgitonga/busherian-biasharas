<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use BusherianBiasharas\Config\Database;
use BusherianBiasharas\Services\AdminAuth;
use BusherianBiasharas\Services\AntiSpamGate;
use BusherianBiasharas\Services\CategoryMatcher;
use BusherianBiasharas\Services\EngagementRanker;
use BusherianBiasharas\Services\HoursEngine;
use BusherianBiasharas\Services\LocationEngine;
use BusherianBiasharas\Services\OwnerAuth;
use BusherianBiasharas\Services\PhoneNormalizer;
use BusherianBiasharas\Services\PhotoUploader;

bbiz_send_security_headers(true);

try {
    $pdo = Database::getConnection();
    $clientIp = bbiz_client_ip();
    $isTesting = (getenv('APP_ENV') === 'testing');
    $ipLimit15m = $isTesting ? 2000 : 120;
    $ipLimit24h = $isTesting ? 10000 : 1200;
    $apiBudget = AntiSpamGate::checkAuthAttemptAllowed($pdo, $clientIp, 'api_businesses_read', '', $ipLimit15m, $ipLimit24h, $ipLimit15m, $ipLimit24h);
    if (!$apiBudget['allowed']) {
        http_response_code(429);
        header('Retry-After: 60');
        echo json_encode(['status' => 'error', 'message' => 'Too many directory queries from this network. Please wait a moment and try again.']);
        exit;
    }

    $currentOwner = OwnerAuth::getCurrentOwner($pdo);
    $isAdminVisitor = AdminAuth::isAuthenticated();
    $isAuthenticatedViewer = ($currentOwner !== null || $isAdminVisitor);

    $q           = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 120);
    $filterBizId = isset($_GET['id']) && $_GET['id'] !== '' ? (int)$_GET['id'] : null;
    $filterSlug  = mb_substr(trim((string)($_GET['slug'] ?? '')), 0, 120);
    $isSingleBizQuery = ($filterBizId !== null && $filterBizId > 0) || ($filterSlug !== '');
    // Explicit reveal is restricted to single-business lookups to prevent anonymous bulk scraping (#495)
    $isExplicitReveal = (!empty($_GET['reveal']) || !empty($_REQUEST['reveal_token'])) && $isSingleBizQuery;
    $shouldRevealContacts = $isSingleBizQuery || $isAuthenticatedViewer;
    $rawSort     = mb_substr(trim((string)($_GET['sort'] ?? '')), 0, 40);
    $sectorId   = isset($_GET['sector_id']) && $_GET['sector_id'] !== '' ? (int)$_GET['sector_id'] : null;
    $specId     = isset($_GET['specialty_id']) && $_GET['specialty_id'] !== '' ? (int)$_GET['specialty_id'] : null;
    $country    = mb_substr(trim((string)($_GET['country'] ?? '')), 0, 80);
    $cityCounty = mb_substr(trim((string)($_GET['city_county'] ?? '')), 0, 100);
    $founder    = mb_substr(trim((string)($_GET['founder'] ?? '')), 0, 120);
    $school     = strtoupper(trim((string)($_GET['school'] ?? '')));
    $mode       = strtolower(trim((string)($_GET['service_mode'] ?? '')));
    $openNow    = !empty($_GET['open_now']) && $_GET['open_now'] !== '0' && $_GET['open_now'] !== 'false';
    $hasPerk    = !empty($_GET['has_perk']) && $_GET['has_perk'] !== '0' && $_GET['has_perk'] !== 'false';
    $b2bReady   = !empty($_GET['b2b_ready']) && $_GET['b2b_ready'] !== '0' && $_GET['b2b_ready'] !== 'false';
    $bookable   = !empty($_GET['bookable']) && $_GET['bookable'] !== '0' && $_GET['bookable'] !== 'false';
    $userLat    = isset($_GET['lat']) && $_GET['lat'] !== '' ? (float)$_GET['lat'] : null;
    $userLng    = isset($_GET['lng']) && $_GET['lng'] !== '' ? (float)$_GET['lng'] : null;
    $radiusKm   = isset($_GET['radius_km']) && $_GET['radius_km'] !== '' ? max(0.0, min(20000.0, (float)$_GET['radius_km'])) : null;
    if ($userLat !== null && (!is_finite($userLat) || $userLat < -90.0 || $userLat > 90.0)) {
        $userLat = null;
    }
    if ($userLng !== null && (!is_finite($userLng) || $userLng < -180.0 || $userLng > 180.0)) {
        $userLng = null;
    }

    $page    = isset($_GET['page']) ? min(250, max(1, (int)$_GET['page'])) : 1;
    $perPage = isset($_GET['per_page']) ? max(1, min(120, (int)$_GET['per_page'])) : 30;

    // STRICT PRIVACY GUARANTEE: Explicit column whitelist from `businesses` and `categories` ONLY.
    // `business_vetting_queue` is NEVER joined or queried in public APIs.
    $fromWhereSql = "
        FROM businesses b
        INNER JOIN categories sec ON sec.id = b.sector_id
        INNER JOIN categories spec ON spec.id = b.specialty_id
        LEFT JOIN categories sec2 ON sec2.id = b.secondary_sector_id AND sec2.status = 'approved'
        LEFT JOIN categories spec2 ON spec2.id = b.secondary_specialty_id AND spec2.status = 'approved'
        WHERE b.status = 'approved'
    ";

    $params = [];

    if ($filterBizId !== null && $filterBizId > 0) {
        $fromWhereSql .= " AND b.id = :filter_biz_id";
        $params[':filter_biz_id'] = $filterBizId;
    }
    if ($filterSlug !== '') {
        $fromWhereSql .= " AND b.slug = :filter_slug";
        $params[':filter_slug'] = $filterSlug;
    }

    if ($sectorId !== null && $sectorId > 0) {
        // Distinct named placeholders for MySQL 8.0 native prepared statements (PDO::ATTR_EMULATE_PREPARES => false)
        $fromWhereSql .= " AND (b.sector_id = :sector_id_1 OR (b.secondary_sector_id = :sector_id_2 AND sec2.id IS NOT NULL))";
        $params[':sector_id_1'] = $sectorId;
        $params[':sector_id_2'] = $sectorId;
    }
    if ($specId !== null && $specId > 0) {
        $fromWhereSql .= " AND (b.specialty_id = :specialty_id_1 OR (b.secondary_specialty_id = :specialty_id_2 AND spec2.id IS NOT NULL))";
        $params[':specialty_id_1'] = $specId;
        $params[':specialty_id_2'] = $specId;
    }
    if ($country !== '') {
        $fromWhereSql .= " AND LOWER(b.country) = LOWER(:country)";
        $params[':country'] = $country;
    }
    if ($cityCounty !== '') {
        $fromWhereSql .= " AND LOWER(b.city_county) = LOWER(:city_county)";
        $params[':city_county'] = $cityCounty;
    }
    if ($founder !== '') {
        // Strict Kenya DPA 2019 opt-in boundary: filter ONLY opted-in public founder attributions (never join business_owners)
        $fromWhereSql .= " AND b.founder_role IN ('founder', 'co_founder') AND b.founder_name IS NOT NULL AND LOWER(TRIM(b.founder_name)) = LOWER(:founder_name)";
        $params[':founder_name'] = $founder;
    }
    if (in_array($school, ['AHS', 'AGHS'], true)) {
        $fromWhereSql .= " AND (b.school_badge = :school OR b.school_badge = 'BOTH')";
        $params[':school'] = $school;
    }
    if (in_array($mode, ['physical', 'hybrid', 'online'], true)) {
        $fromWhereSql .= " AND b.service_mode = :mode";
        $params[':mode'] = $mode;
    }
    if ($hasPerk) {
        $fromWhereSql .= " AND b.alumni_perk IS NOT NULL AND b.alumni_perk != ''";
    }
    if ($b2bReady) {
        $fromWhereSql .= " AND b.b2b_ready = 1";
    }
    if ($bookable) {
        $fromWhereSql .= " AND (b.booking_enabled = 1 OR (b.booking_url IS NOT NULL AND b.booking_url != ''))";
    }

    $hasCoordsQuery = ($userLat !== null && $userLng !== null);
    if ($hasCoordsQuery && $radiusKm !== null && $radiusKm > 0) {
        $bbox = LocationEngine::boundingBox($userLat, $userLng, $radiusKm);
        $fromWhereSql .= " AND b.latitude IS NOT NULL AND b.longitude IS NOT NULL"
            . " AND b.latitude BETWEEN :min_lat AND :max_lat AND b.longitude BETWEEN :min_lng AND :max_lng";
        $params[':min_lat'] = $bbox['minLat'];
        $params[':max_lat'] = $bbox['maxLat'];
        $params[':min_lng'] = $bbox['minLng'];
        $params[':max_lng'] = $bbox['maxLng'];
    }

    if ($q !== '') {
        $expandedTerms = CategoryMatcher::expandSearchTerms($q);
        $orClauses = [];
        $colsToSearch = ['b.name', 'b.tagline', 'b.description', 'sec.name', 'spec.name', "COALESCE(sec2.name, '')", "COALESCE(spec2.name, '')", "CASE WHEN b.founder_role IN ('founder', 'co_founder') THEN COALESCE(b.founder_name, '') ELSE '' END", 'b.area_neighborhood', 'b.country', 'b.city_county', 'b.street_road'];
        foreach ($expandedTerms as $idx => $term) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $term);
            $val = '%' . $escaped . '%';
            $colParts = [];
            foreach ($colsToSearch as $cIdx => $colName) {
                $pk = ":q_{$idx}_{$cIdx}";
                $colParts[] = "{$colName} LIKE {$pk}";
                $params[$pk] = $val;
            }
            $orClauses[] = '(' . implode(' OR ', $colParts) . ')';
        }
        if ($orClauses) {
            $fromWhereSql .= " AND (" . implode(' OR ', $orClauses) . ")";
        }
    }

    $selectCols = "
        SELECT
            b.id, b.business_id, b.business_number, b.name, b.slug, b.tagline, b.description,
            b.school_badge, b.founder_role, b.founder_name, b.founder_school, b.founder_year,
            b.sector_id, b.specialty_id,
            b.secondary_sector_id, b.secondary_specialty_id,
            sec.name AS sector_name, sec.slug AS sector_slug,
            spec.name AS specialty_name, spec.slug AS specialty_slug,
            sec2.name AS secondary_sector_name, sec2.slug AS secondary_sector_slug,
            spec2.name AS secondary_specialty_name, spec2.slug AS secondary_specialty_slug,
            b.service_mode, b.alumni_perk, b.b2b_ready, b.accepts_lpo,
            b.regulator_name, b.regulator_license,
            b.branch_name, b.building_name, b.floor_suite, b.street_road,
            b.area_neighborhood, b.country, b.city_county, b.landmark_directions,
            b.plus_code, b.latitude, b.longitude, b.google_maps_url,
            b.operating_hours_json, b.photos_json,
            b.phone_primary, b.whatsapp_number, b.email_public, b.website_url,
            b.booking_enabled, b.booking_url,
            CASE WHEN (b.email_public IS NOT NULL AND b.email_public != '') OR (b.owner_email IS NOT NULL AND b.owner_email != '') THEN 1 ELSE 0 END AS has_booking_email,
            b.social_instagram, b.social_linkedin, b.social_x,
            b.social_facebook, b.social_tiktok, b.social_youtube,
            b.logo_path, b.verified_at, b.created_at, b.engagement_score, b.reference_count_90d
    ";

    // SQL Haversine helper using distinct named parameters for MySQL 8.0 native prepared-statement compatibility (#218 M-10)
    $buildHaversineExpr = static function (string $prefix, array &$bindTarget) use ($userLat, $userLng): string {
        $bindTarget[":{$prefix}_lat1"] = $userLat;
        $bindTarget[":{$prefix}_lng1"] = $userLng;
        $bindTarget[":{$prefix}_lat2"] = $userLat;
        $bindTarget[":{$prefix}_lat3"] = $userLat;
        $bindTarget[":{$prefix}_lng2"] = $userLng;
        $bindTarget[":{$prefix}_lat4"] = $userLat;
        $bindTarget[":{$prefix}_lat5"] = $userLat;
        $bindTarget[":{$prefix}_lng3"] = $userLng;
        $bindTarget[":{$prefix}_lat6"] = $userLat;
        $c1 = "(COS(RADIANS(:{$prefix}_lat1)) * COS(RADIANS(b.latitude)) * COS(RADIANS(b.longitude) - RADIANS(:{$prefix}_lng1)) + SIN(RADIANS(:{$prefix}_lat2)) * SIN(RADIANS(b.latitude)))";
        $c2 = "(COS(RADIANS(:{$prefix}_lat3)) * COS(RADIANS(b.latitude)) * COS(RADIANS(b.longitude) - RADIANS(:{$prefix}_lng2)) + SIN(RADIANS(:{$prefix}_lat4)) * SIN(RADIANS(b.latitude)))";
        $c3 = "(COS(RADIANS(:{$prefix}_lat5)) * COS(RADIANS(b.latitude)) * COS(RADIANS(b.longitude) - RADIANS(:{$prefix}_lng3)) + SIN(RADIANS(:{$prefix}_lat6)) * SIN(RADIANS(b.latitude)))";
        return "(6371.0 * ACOS(CASE WHEN {$c1} > 1.0 THEN 1.0 WHEN {$c2} < -1.0 THEN -1.0 ELSE {$c3} END))";
    };

    if ($hasCoordsQuery && $radiusKm !== null && $radiusKm > 0) {
        $whereHavExpr = $buildHaversineExpr('wh', $params);
        $fromWhereSql .= " AND {$whereHavExpr} <= :exact_radius_km";
        $params[':exact_radius_km'] = $radiusKm;
    }

    $activeSort = EngagementRanker::normalizeSortMode($rawSort, $hasCoordsQuery);

    if (!$openNow) {
        // Pure SQL pagination, engagement band ranking & distance sorting (#218 M-10, #310): zero full-table fetch into PHP memory
        $cntStmt = $pdo->prepare("SELECT COUNT(*) " . $fromWhereSql);
        $cntStmt->execute($params);
        $totalCount = (int)$cntStmt->fetchColumn();
        $totalPages = max(1, (int)ceil($totalCount / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;

        $pageParams = $params;
        if ($hasCoordsQuery) {
            $selHavExpr = $buildHaversineExpr('sh', $pageParams);
            $orderBySql = EngagementRanker::buildDirectoryOrderBySql($activeSort, $pageParams, 'sp', true);
            $pageSql = $selectCols . ", CASE WHEN b.latitude IS NOT NULL AND b.longitude IS NOT NULL THEN ROUND({$selHavExpr}, 2) ELSE NULL END AS _sql_dist "
                . $fromWhereSql
                . " ORDER BY {$orderBySql}"
                . " LIMIT " . (int)$perPage . " OFFSET " . (int)$offset;
        } else {
            $orderBySql = EngagementRanker::buildDirectoryOrderBySql($activeSort, $pageParams, 'sp', false);
            $pageSql = $selectCols . $fromWhereSql . " ORDER BY {$orderBySql} LIMIT " . (int)$perPage . " OFFSET " . (int)$offset;
        }
        $stmt = $pdo->prepare($pageSql);
        $stmt->execute($pageParams);
        $pagedRows = $stmt->fetchAll();
        foreach ($pagedRows as &$pRow) {
            if (array_key_exists('_sql_dist', $pRow)) {
                $pRow['_eval_dist'] = $pRow['_sql_dist'] !== null ? (float)$pRow['_sql_dist'] : null;
            }
        }
        unset($pRow);
    } else {
        // Complete Batched Open-Now evaluation (#243 M-03, #310): scan lightweight schedule chunks of 250 without truncating at 500
        $batchSize = 250;
        $batchOffset = 0;
        $matchedOpenMeta = [];
        while (true) {
            $openParams = $params;
            if ($hasCoordsQuery) {
                $openHavExpr = $buildHaversineExpr('oh', $openParams);
                $openOrderSql = EngagementRanker::buildDirectoryOrderBySql($activeSort, $openParams, 'so', true);
                $openSql = "SELECT b.id, b.operating_hours_json, b.country, b.city_county, CASE WHEN b.latitude IS NOT NULL AND b.longitude IS NOT NULL THEN ROUND({$openHavExpr}, 2) ELSE NULL END AS _sql_dist "
                    . $fromWhereSql
                    . " ORDER BY {$openOrderSql}"
                    . " LIMIT 250 OFFSET " . (int)$batchOffset;
            } else {
                $openOrderSql = EngagementRanker::buildDirectoryOrderBySql($activeSort, $openParams, 'so', false);
                $openSql = "SELECT b.id, b.operating_hours_json, b.country, b.city_county "
                    . $fromWhereSql
                    . " ORDER BY {$openOrderSql}"
                    . " LIMIT 250 OFFSET " . (int)$batchOffset;
            }
            $stmt = $pdo->prepare($openSql);
            $stmt->execute($openParams);
            $candidateBatch = $stmt->fetchAll();
            if ($candidateBatch === []) {
                break;
            }
            foreach ($candidateBatch as $cRow) {
                $cTz = LocationEngine::getTimezoneForCountry($cRow['country'] ?? null, $cRow['city_county'] ?? null);
                $hoursStatus = HoursEngine::evaluateStatus((string)$cRow['operating_hours_json'], null, $cTz);
                if (!$hoursStatus['is_open']) {
                    continue;
                }
                $distanceKm = isset($cRow['_sql_dist']) && $cRow['_sql_dist'] !== null ? (float)$cRow['_sql_dist'] : null;
                $matchedOpenMeta[] = [
                    'id' => (int)$cRow['id'],
                    '_eval_hours' => $hoursStatus,
                    '_eval_dist' => $distanceKm,
                ];
            }
            if (count($candidateBatch) < $batchSize) {
                break;
            }
            $batchOffset += $batchSize;
        }

        $totalCount = count($matchedOpenMeta);
        $totalPages = max(1, (int)ceil($totalCount / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;
        $pageSliceMeta = array_slice($matchedOpenMeta, $offset, $perPage);
        $pagedRows = [];
        if ($pageSliceMeta !== []) {
            $winIds = array_map(static fn(array $m): int => (int)$m['id'], $pageSliceMeta);
            $inPlaceholders = implode(',', array_fill(0, count($winIds), '?'));
            $hydStmt = $pdo->prepare(
                $selectCols
                . " FROM businesses b"
                . " INNER JOIN categories sec ON sec.id = b.sector_id"
                . " INNER JOIN categories spec ON spec.id = b.specialty_id"
                . " LEFT JOIN categories sec2 ON sec2.id = b.secondary_sector_id AND sec2.status = 'approved'"
                . " LEFT JOIN categories spec2 ON spec2.id = b.secondary_specialty_id AND spec2.status = 'approved'"
                . " WHERE b.id IN ({$inPlaceholders})"
            );
            $hydStmt->execute($winIds);
            $byId = [];
            foreach ($hydStmt->fetchAll() as $fullRow) {
                $byId[(int)$fullRow['id']] = $fullRow;
            }
            foreach ($pageSliceMeta as $m) {
                $wid = (int)$m['id'];
                if (!isset($byId[$wid])) {
                    continue;
                }
                $fullRow = $byId[$wid];
                $fullRow['_eval_hours'] = $m['_eval_hours'];
                $fullRow['_eval_dist'] = $m['_eval_dist'];
                $pagedRows[] = $fullRow;
            }
        }
    }

    // Batch ownership check in a SINGLE query (#180: zero N+1 queries)
    $pageBizIds = array_map(static fn(array $r): int => (int)$r['id'], $pagedRows);
    $editableBizIds = ($currentOwner !== null && $pageBizIds !== [])
        ? OwnerAuth::getEditableBusinessIdsForOwner($pdo, (int)$currentOwner['id'], $pageBizIds)
        : [];
    $batchedOwnerHints = ($isAuthenticatedViewer && $pageBizIds !== [])
        ? OwnerAuth::getMaskedOwnerEmailHintsForBusinesses($pdo, $pageBizIds)
        : [];

    $batchedRecs = [];
    if (!empty($pageBizIds)) {
        try {
            $inQ = implode(',', array_fill(0, count($pageBizIds), '?'));
            $rStmt = $pdo->prepare("
                SELECT business_id, recommender_name, recommender_school, recommender_year, visitor_token
                FROM business_recommendations
                WHERE business_id IN ($inQ)
                ORDER BY id DESC
            ");
            $rStmt->execute($pageBizIds);
            while ($rRow = $rStmt->fetch(PDO::FETCH_ASSOC)) {
                $bId = (int)$rRow['business_id'];
                if (!isset($batchedRecs[$bId])) {
                    $batchedRecs[$bId] = ['count' => 0, 'alumni' => [], 'tokens' => []];
                }
                $batchedRecs[$bId]['count']++;
                $batchedRecs[$bId]['tokens'][] = (string)$rRow['visitor_token'];
                if (count($batchedRecs[$bId]['alumni']) < 5) {
                    $yr = !empty($rRow['recommender_year']) ? (" '" . substr((string)$rRow['recommender_year'], -2)) : '';
                    $batchedRecs[$bId]['alumni'][] = htmlspecialchars($rRow['recommender_name'], ENT_QUOTES, 'UTF-8') . ', ' .
                                                     htmlspecialchars($rRow['recommender_school'], ENT_QUOTES, 'UTF-8') . $yr;
                }
            }
        } catch (\Throwable $ignoredRecErr) {
        }
    }

    $momentumCtx = EngagementRanker::computeMomentumContext($pdo);

    $results = [];
    foreach ($pagedRows as $row) {
        $bizId = (int)$row['id'];
        $bizTz = LocationEngine::getTimezoneForCountry($row['country'] ?? null, $row['city_county'] ?? null);
        $hoursStatus = $row['_eval_hours'] ?? HoursEngine::evaluateStatus((string)$row['operating_hours_json'], null, $bizTz);
        $distanceKm = array_key_exists('_eval_dist', $row) ? $row['_eval_dist'] : null;

        $canOwnerEdit = !empty($editableBizIds[$bizId]);
        $canEdit = $canOwnerEdit || $isAdminVisitor;
        $editUrl = $canOwnerEdit
            ? ('/owner/edit-business.php?id=' . $bizId)
            : ($isAdminVisitor ? ('/admin/edit-business.php?id=' . $bizId) : null);

        $rawLat = $row['latitude'] !== null ? (float)$row['latitude'] : null;
        $rawLng = $row['longitude'] !== null ? (float)$row['longitude'] : null;
        $rawPhone = $row['phone_primary'];
        $rawWa = $row['whatsapp_number'];

        if ($shouldRevealContacts) {
            $phonePrimary = $rawPhone;
            $whatsappNumber = $rawWa;
            $latitude = $rawLat;
            $longitude = $rawLng;
            $phoneObfuscated = false;
            $coordsFuzzed = false;
        } else {
            $phonePrimary = PhoneNormalizer::maskPhoneNumber($rawPhone);
            $whatsappNumber = PhoneNormalizer::maskPhoneNumber($rawWa);
            // Bound coordinates to 3 decimal places (~110m) for bulk list privacy protection (Kenya DPA s. 25, 41 #436)
            $latitude = $rawLat !== null ? round($rawLat, 3) : null;
            $longitude = $rawLng !== null ? round($rawLng, 3) : null;
            $phoneObfuscated = true;
            $coordsFuzzed = true;
        }

        $item = [
            'id' => $bizId,
            'can_edit' => $canEdit,
            'edit_url' => $editUrl,
            'business_id' => $row['business_id'],
            'business_number' => (int)$row['business_number'],
            'name' => $row['name'],
            'slug' => $row['slug'],
            'tagline' => $row['tagline'],
            'description' => $row['description'],
            'school_badge' => $row['school_badge'],
            'logo_path' => !empty($row['logo_path']) ? (string)$row['logo_path'] : null,
            'founder_role' => in_array($row['founder_role'] ?? 'none', ['founder', 'co_founder'], true) ? $row['founder_role'] : 'none',
            'founder_name' => in_array($row['founder_role'] ?? 'none', ['founder', 'co_founder'], true) ? ($row['founder_name'] ?? null) : null,
            'founder_school' => in_array($row['founder_role'] ?? 'none', ['founder', 'co_founder'], true) ? ($row['founder_school'] ?? null) : null,
            'founder_year' => in_array($row['founder_role'] ?? 'none', ['founder', 'co_founder'], true) ? ($row['founder_year'] ?? null) : null,
            'sector_id' => (int)$row['sector_id'],
            'sector_name' => $row['sector_name'],
            'specialty_id' => (int)$row['specialty_id'],
            'specialty_name' => $row['specialty_name'],
            'secondary_sector_id' => (!empty($row['secondary_sector_id']) && !empty($row['secondary_sector_name'])) ? (int)$row['secondary_sector_id'] : null,
            'secondary_sector_name' => !empty($row['secondary_sector_name']) ? $row['secondary_sector_name'] : null,
            'secondary_specialty_id' => (!empty($row['secondary_specialty_id']) && !empty($row['secondary_specialty_name'])) ? (int)$row['secondary_specialty_id'] : null,
            'secondary_specialty_name' => !empty($row['secondary_specialty_name']) ? $row['secondary_specialty_name'] : null,
            'service_mode' => $row['service_mode'],
            'alumni_perk' => $row['alumni_perk'],
            'b2b_ready' => (bool)$row['b2b_ready'],
            'accepts_lpo' => (bool)$row['accepts_lpo'],
            'regulator_name' => $row['regulator_name'],
            'regulator_license' => $row['regulator_license'],
            'branch_name' => $row['branch_name'],
            'building_name' => $row['building_name'],
            'floor_suite' => $row['floor_suite'],
            'street_road' => $row['street_road'],
            'area_neighborhood' => $row['area_neighborhood'],
            'country' => $row['country'] ?? 'Kenya',
            'city_county' => $row['city_county'],
            'timezone' => $bizTz,
            'landmark_directions' => $row['landmark_directions'],
            'plus_code' => $row['plus_code'],
            'latitude' => $latitude,
            'longitude' => $longitude,
            'coords_fuzzed' => $coordsFuzzed,
            'google_maps_url' => $row['google_maps_url'],
            'distance_km' => $distanceKm,
            'hours_status' => $hoursStatus,
            // Dignified boolean cue only (#315): raw engagement_score / reference_count_90d are never exposed publicly
            'momentum_badge' => EngagementRanker::resolveMomentumBadge($row, $momentumCtx),
            'photos' => PhotoUploader::decodePhotosJson(isset($row['photos_json']) ? (string)$row['photos_json'] : null),
            'phone_primary' => $phonePrimary,
            'whatsapp_number' => $whatsappNumber,
            'phone_obfuscated' => $phoneObfuscated,
            'email_public' => $row['email_public'],
            'website_url' => $row['website_url'],
            'booking_enabled' => (bool)$row['booking_enabled'],
            'booking_url' => !empty($row['booking_url']) ? $row['booking_url'] : null,
            'has_booking_email' => (bool)$row['has_booking_email'],
            'is_bookable' => ((int)$row['booking_enabled'] === 1 || !empty($row['booking_url'])),
            'socials' => array_filter([
                'instagram' => $row['social_instagram'],
                'linkedin'  => $row['social_linkedin'],
                'x'         => $row['social_x'],
                'facebook'  => $row['social_facebook'],
                'tiktok'    => $row['social_tiktok'],
                'youtube'   => $row['social_youtube'],
            ]),
        ];

        $bRec = $batchedRecs[$bizId] ?? ['count' => 0, 'alumni' => [], 'tokens' => []];
        $recCount = (int)$bRec['count'];
        $summaryHtml = '';
        if ($recCount === 0) {
            $summaryHtml = '<span class="note">No recommendations yet. Be the first.</span>';
        } elseif ($recCount === 1) {
            $summaryHtml = '<strong>1 alumnus recommends this business.</strong> <span class="recs-names">' . $bRec['alumni'][0] . '</span>';
        } elseif ($recCount === 2) {
            $summaryHtml = '<strong>2 alumni recommend this business.</strong> <span class="recs-names">' . implode('; ', array_slice($bRec['alumni'], 0, 2)) . '</span>';
        } else {
            $summaryHtml = '<strong>' . $recCount . ' alumni recommend this business.</strong> <span class="recs-names">' . implode('; ', array_slice($bRec['alumni'], 0, 2)) . '; and others</span>';
        }
        $item['recommendations'] = [
            'count' => $recCount,
            'alumni' => $bRec['alumni'],
            'summary_html' => $summaryHtml,
        ];

        // Privacy (#180): Omit owner_email_hints from unauthenticated public directory feeds
        if ($isAuthenticatedViewer) {
            $item['owner_email_hints'] = $batchedOwnerHints[$bizId] ?? [];
        }

        $results[] = $item;
    }

    // Kenya DPA 2019 s. 40: Handle specific single-listing requests when listing was quarantined, rejected, or deleted
    if (($filterBizId !== null || $filterSlug !== '') && count($results) === 0) {
        $checkStmt = $pdo->prepare($filterBizId !== null
            ? "SELECT id, status, updated_at FROM businesses WHERE id = :target_id LIMIT 1"
            : "SELECT id, status, updated_at FROM businesses WHERE slug = :target_slug LIMIT 1"
        );
        $checkStmt->execute($filterBizId !== null ? [':target_id' => $filterBizId] : [':target_slug' => $filterSlug]);
        $existingRow = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if ($existingRow && in_array($existingRow['status'] ?? '', ['quarantined_dpa', 'rejected'], true)) {
            http_response_code(410); // 410 Gone (Kenya DPA 2019 s. 40 Takedown/Quarantine)
            if (!headers_sent()) {
                header('X-BBiz-Listing-Status: quarantined');
                header('X-BBiz-Tombstone: 1');
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                header('Pragma: no-cache');
            }
            echo json_encode([
                'status' => 'error',
                'code' => 'quarantined',
                'tombstone' => true,
                'business_id' => (int)$existingRow['id'],
                'message' => 'This business listing is currently unavailable (withdrawn or quarantined under Kenya DPA 2019).'
            ], JSON_UNESCAPED_SLASHES);
            exit;
        }

        http_response_code(404);
        if (!headers_sent()) {
            header('X-BBiz-Listing-Status: not_found');
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
        }
        echo json_encode([
            'status' => 'error',
            'code' => 'not_found',
            'message' => 'Listing not found.'
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    $tombstoneIds = [];
    if ($filterBizId === null && $filterSlug === '') {
        try {
            $tombstonesStmt = $pdo->query("
                SELECT DISTINCT business_id FROM (
                    SELECT id AS business_id FROM businesses WHERE status IN ('quarantined_dpa', 'rejected')
                    UNION
                    SELECT business_id FROM moderation_audit_log WHERE action IN ('quarantine', 'delete')
                ) t LIMIT 100
            ");
            $tombstoneIds = array_map('intval', $tombstonesStmt ? $tombstonesStmt->fetchAll(PDO::FETCH_COLUMN) : []);
        } catch (\Throwable $e) {
            $tombstoneIds = [];
        }
    }

    if (!headers_sent()) {
        if ($isAuthenticatedViewer) {
            header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
        } else {
            header('Cache-Control: public, max-age=180, stale-while-revalidate=300, must-revalidate');
            header('X-BBiz-Public-Cacheable: 1');
            header('X-BBiz-Directory-Version: ' . bbiz_app_version());
            if ($tombstoneIds !== []) {
                header('X-BBiz-Tombstones: ' . implode(',', $tombstoneIds));
            }
        }
    }

    $payload = [
        'status' => 'ok',
        'sort' => $activeSort,
        'count' => count($results),
        'total_count' => $totalCount,
        'pagination' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $totalCount,
            'total_pages' => $totalPages,
            'sort' => $activeSort,
        ],
        'businesses' => $results,
    ];
    if ($tombstoneIds !== []) {
        $payload['tombstones'] = $tombstoneIds;
    }

    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Failed to query businesses.']);
}
