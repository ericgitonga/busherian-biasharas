import base64
import hashlib
import hmac
import json
import os
import re
import sqlite3
import struct
import time
import urllib.error
import urllib.parse
import urllib.request
import zlib
from pathlib import Path
from playwright.sync_api import Browser, BrowserContext, sync_playwright

BASE_URL = os.environ.get("BASE_URL", "http://127.0.0.1:8080").rstrip("/")
BASE_PATH = urllib.parse.urlparse(BASE_URL).path.rstrip("/")
PREPROD_ACCESS_TOKEN = os.environ.get("PREPROD_ACCESS_TOKEN", "").strip()
ADMIN_ACCESS_TOKEN = os.environ.get("ADMIN_ACCESS_TOKEN", "").strip()

_PW = None
_BROWSER: Browser | None = None

# Minimal 1x1 transparent PNG used to satisfy Leaflet OpenStreetMap tile requests deterministically offline in CI
_TINY_TILE_PNG = base64.b64decode(
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z/C/HgAGgwJ/lK3Q6wAAAABJRU5ErkJggg=="
)


def _make_solid_png_bytes(width: int = 80, height: int = 60, rgb: tuple[int, int, int] = (17, 75, 62)) -> bytes:
    """Build a valid uncompressed RGB PNG in pure stdlib (zero Pillow dependency) for browser upload tests."""
    def _chunk(tag: bytes, payload: bytes) -> bytes:
        return struct.pack(">I", len(payload)) + tag + payload + struct.pack(">I", zlib.crc32(tag + payload) & 0xFFFFFFFF)

    raw_rows = b"".join(b"\x00" + bytes(rgb) * width for _ in range(height))
    ihdr = struct.pack(">IIBBBBB", width, height, 8, 2, 0, 0, 0)
    return b"\x89PNG\r\n\x1a\n" + _chunk(b"IHDR", ihdr) + _chunk(b"IDAT", zlib.compress(raw_rows)) + _chunk(b"IEND", b"")


def _get_browser() -> Browser:
    global _PW, _BROWSER
    if _BROWSER is None:
        _PW = sync_playwright().start()
        _BROWSER = _PW.chromium.launch(headless=True)
    return _BROWSER


def _new_browser_context(**kwargs) -> BrowserContext:
    extra_headers = dict(kwargs.pop("extra_http_headers", {}) or {})
    if PREPROD_ACCESS_TOKEN:
        extra_headers["X-Preprod-Access"] = PREPROD_ACCESS_TOKEN
    ctx = _get_browser().new_context(extra_http_headers=extra_headers or None, **kwargs)
    ctx.route(
        "**/*.tile.openstreetmap.org/**",
        lambda route: route.fulfill(status=200, content_type="image/png", body=_TINY_TILE_PNG),
    )
    return ctx


def TEARDOWN():
    global _PW, _BROWSER
    if _BROWSER is not None:
        try:
            _BROWSER.close()
        finally:
            _BROWSER = None
    if _PW is not None:
        try:
            _PW.stop()
        finally:
            _PW = None


def _request(path: str, method: str = "GET", data: bytes | None = None, headers: dict | None = None):
    url = f"{BASE_URL}{path}"
    req_headers = {"User-Agent": "BusherianE2E/1.0"}
    if PREPROD_ACCESS_TOKEN:
        req_headers["X-Preprod-Access"] = PREPROD_ACCESS_TOKEN
    if headers:
        req_headers.update(headers)
    req = urllib.request.Request(url, data=data, method=method, headers=req_headers)
    try:
        with urllib.request.urlopen(req, timeout=10) as resp:
            return resp.status, resp.read().decode("utf-8", errors="replace"), dict(resp.headers)
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode("utf-8", errors="replace"), dict(e.headers)


def _fetch_api_payload(query: str = "") -> dict:
    suffix = f"?{query.lstrip('?')}" if query else ""
    status, body, _ = _request(f"/api/businesses.php{suffix}")
    assert status == 200, f"Expected 200 from /api/businesses.php{suffix}, got {status}: {body}"
    payload = json.loads(body)
    assert payload["status"] == "ok"
    return payload


def _fetch_api_businesses(query: str = "") -> list[dict]:
    clean_q = query.lstrip("?")
    params = dict(urllib.parse.parse_qsl(clean_q, keep_blank_values=True))
    if "page" in params or "per_page" in params:
        return _fetch_api_payload(clean_q)["businesses"]

    combined: list[dict] = []
    page_num = 1
    while True:
        paged_params = dict(params)
        paged_params["page"] = str(page_num)
        paged_params["per_page"] = "100"
        payload = _fetch_api_payload(urllib.parse.urlencode(paged_params))
        combined.extend(payload["businesses"])
        pagination = payload.get("pagination") or {}
        total_pages = int(pagination.get("total_pages") or 1)
        if page_num >= total_pages:
            break
        page_num += 1
    return combined


def test_health_endpoint():
    status, body, _ = _request("/api/health.php")
    assert status == 200, f"Expected 200 from /api/health.php, got {status}: {body}"
    payload = json.loads(body)
    assert payload["status"] == "ok"
    assert payload["categories_count"] >= 114
    live_businesses = _fetch_api_businesses()
    assert payload["approved_businesses_count"] >= 1
    assert payload["approved_businesses_count"] == len(live_businesses)


def test_playwright_pre_consent_network_and_cookie_gate():
    """Verify in real Chromium that zero tracking beacons or external CDNs fire before consent (#171)."""
    forbidden_hosts = (
        "fonts.googleapis.com",
        "fonts.gstatic.com",
        "cdn.jsdelivr.net",
        "unpkg.com",
        "cdnjs.cloudflare.com",
        "googletagmanager.com",
        "google-analytics.com",
    )
    ctx = _new_browser_context()
    try:
        page = ctx.new_page()
        seen_urls: list[str] = []
        page.on("request", lambda req: seen_urls.append(req.url))

        resp = page.goto(f"{BASE_URL}/", wait_until="networkidle")
        assert resp is not None and resp.status == 200

        # Cookie consent banner must be visible on initial unconsented visit
        banner = page.get_by_test_id("cookie-banner")
        banner.wait_for(state="visible", timeout=5000)

        assert not any("/api/track-metric.php" in u for u in seen_urls), (
            f"Pre-consent DPA violation: track-metric fired before consent: {seen_urls}"
        )
        assert not any("tile.openstreetmap.org" in u for u in seen_urls), (
            f"MED-07 (#178) violation: OpenStreetMap tiles requested prior to consent: {seen_urls}"
        )
        # Bottom map dock is hidden by default until checked (#397)
        assert not page.locator("#pane-map").is_visible(), "Expected bottom map dock to be hidden by default (#397)"
        page.locator("#chk-show-map").check()
        page.get_by_test_id("map-consent-placeholder").wait_for(state="visible", timeout=5000)
        for bad_host in forbidden_hosts:
            assert not any(bad_host in u for u in seen_urls), f"Forbidden external request to {bad_host}: {seen_urls}"

        cookie_names_initial = {c["name"] for c in ctx.cookies()}
        assert "bbiz_vid" not in cookie_names_initial

        # Clicking "Allow only Essential" must dismiss banner and STILL fire zero analytics or OSM tile requests
        page.get_by_test_id("cookie-reject-btn").click()
        banner.wait_for(state="hidden", timeout=5000)
        page.wait_for_timeout(250)
        assert not any("/api/track-metric.php" in u for u in seen_urls)
        assert not any("tile.openstreetmap.org" in u for u in seen_urls)
        cookies_after_reject = {c["name"]: c["value"] for c in ctx.cookies()}
        assert cookies_after_reject.get("bbiz_consent") == "rejected"
        assert "bbiz_vid" not in cookies_after_reject

        # Clicking "#btn-enable-osm-map" explicitly opts into OSM map tiles without turning on analytics (#178)
        page.locator("#btn-enable-osm-map").click()
        page.locator(".bbiz-leaflet-pin").first.wait_for(state="attached", timeout=8000)
        assert any("tile.openstreetmap.org" in u for u in seen_urls), "Expected OSM tile fetch after explicit map opt-in (#178)"
        assert not any("/api/track-metric.php" in u for u in seen_urls)

        # Reset cookie preference in a fresh context and click "Allow for Analysis" -> beacon fires & bbiz_vid is set
        ctx_accept = _new_browser_context()
        try:
            page_acc = ctx_accept.new_page()
            seen_acc_urls: list[str] = []
            page_acc.on("request", lambda req: seen_acc_urls.append(req.url))
            page_acc.goto(f"{BASE_URL}/", wait_until="networkidle")
            with page_acc.expect_response(lambda r: "/api/track-metric.php" in r.url and r.status == 200, timeout=5000):
                page_acc.get_by_test_id("cookie-accept-btn").click()
            page_acc.wait_for_timeout(250)
            assert not any("tile.openstreetmap.org" in u for u in seen_acc_urls), (
                f"R2-MED-09 (#217) regression: clicking Allow for Analysis loaded OSM tiles without map opt-in: {seen_acc_urls}"
            )
            cookies_after_accept = {c["name"]: c["value"] for c in ctx_accept.cookies()}
            assert cookies_after_accept.get("bbiz_consent") == "accepted"
            assert "bbiz_vid" in cookies_after_accept and len(cookies_after_accept["bbiz_vid"]) >= 8
        finally:
            ctx_accept.close()
    finally:
        ctx.close()


def test_playwright_directory_filters_pagination_and_modal():
    """Exercise directory cards, school pills, Swahili search, pagination, and detail modal dynamically (#171)."""
    all_biz = _fetch_api_businesses()
    total_count = len(all_biz)
    assert total_count >= 1

    # Verify unique positive monotonic business_number (#183) and unique BBIZ-* IDs dynamically (zero hardcoded counts)
    nums = [int(b["business_number"]) for b in all_biz]
    uids = {b["business_id"] for b in all_biz}
    assert len(set(nums)) == total_count and all(n >= 1 for n in nums), f"Expected unique positive business_number values, got {nums}"
    assert len(uids) == total_count and all(u.startswith("BBIZ-") for u in uids)

    ahs_biz = _fetch_api_businesses("school=AHS")
    aghs_biz = _fetch_api_businesses("school=AGHS")
    assert len(ahs_biz) + len(aghs_biz) == total_count

    mjengo_biz = _fetch_api_businesses("q=mjengo")
    wakili_biz = _fetch_api_businesses("q=wakili")
    assert len(mjengo_biz) >= 1
    assert all("house_name" not in b and "year_left" not in b and "school_number" not in b for b in all_biz)

    ctx = _new_browser_context()
    try:
        page = ctx.new_page()
        page.goto(f"{BASE_URL}/", wait_until="networkidle")
        # Dismiss cookie banner so footer/pagination buttons are unobstructed
        if page.get_by_test_id("cookie-reject-btn").is_visible():
            page.get_by_test_id("cookie-reject-btn").click()

        cards = page.get_by_test_id("biz-card")
        cards.first.wait_for(state="visible", timeout=8000)

        # Default per-page is 30 (#389, #482)
        expected_page1 = min(30, total_count)
        assert cards.count() == expected_page1, f"Expected {expected_page1} cards on page 1, got {cards.count()}"

        if total_count > 30:
            # Navigate to Page 2 and verify remaining slice
            page.locator("#directory-pagination button[data-goto-page='2']").first.click()
            expected_page2 = min(30, total_count - 30)
            page.wait_for_function(
                f"() => document.querySelectorAll('[data-testid=\"biz-card\"]').length === {expected_page2}",
                timeout=5000,
            )
            assert cards.count() == expected_page2

        # Switch to 30 per page so up to 30 dynamic cards render on a single view (#482)
        page.get_by_test_id("per-page-select").select_option("30")
        expected_30 = min(30, total_count)
        page.wait_for_function(
            f"() => document.querySelectorAll('[data-testid=\"biz-card\"]').length === {expected_30}",
            timeout=5000,
        )

        # Filter by AGHS pill dynamically
        page.get_by_test_id("quick-filter-AGHS").click()
        expected_aghs_cards = min(30, len(aghs_biz))
        page.wait_for_function(
            f"() => document.querySelectorAll('[data-testid=\"biz-card\"]').length === {expected_aghs_cards}",
            timeout=5000,
        )
        rendered_aghs_titles = sorted(t.strip() for t in page.get_by_test_id("biz-card-title").all_inner_texts())
        expected_aghs_titles = sorted(b["name"] for b in aghs_biz[:30])
        assert rendered_aghs_titles == expected_aghs_titles

        # Filter by AHS pill dynamically
        page.get_by_test_id("quick-filter-AHS").click()
        expected_ahs_cards = min(30, len(ahs_biz))
        page.wait_for_function(
            f"() => document.querySelectorAll('[data-testid=\"biz-card\"]').length === {expected_ahs_cards}",
            timeout=5000,
        )

        # Reset to All Schools & run Swahili synonym search ("wakili")
        page.get_by_test_id("quick-filter-all").click()
        search_box = page.get_by_test_id("search-input")
        search_box.fill("wakili")
        expected_wakili_cards = min(30, len(wakili_biz))
        page.wait_for_function(
            f"() => document.querySelectorAll('[data-testid=\"biz-card\"]').length === {expected_wakili_cards}",
            timeout=5000,
        )
        assert cards.count() == expected_wakili_cards

        # Clear search, click first card -> verify detail modal opens with business title and closes cleanly
        search_box.fill("")
        page.wait_for_function(
            f"() => document.querySelectorAll('[data-testid=\"biz-card\"]').length === {expected_30}",
            timeout=5000,
        )
        first_card_title = page.get_by_test_id("biz-card-title").first.inner_text().strip()
        page.get_by_test_id("biz-card-title").first.click()
        # In v0.34.0, canonical detail profile view opens (#375)
        detail_view = page.locator("#view-biz-detail")
        modal_backdrop = page.get_by_test_id("biz-modal-backdrop")
        page.wait_for_function(
            "() => (document.getElementById('view-biz-detail') && document.getElementById('view-biz-detail').style.display !== 'none') || (document.getElementById('biz-modal-backdrop') && document.getElementById('biz-modal-backdrop').classList.contains('open'))",
            timeout=5000,
        )
        if detail_view.is_visible():
            assert first_card_title in page.locator("#detail-name").inner_text()
            page.locator(".btn-back-nav").first.click()
            detail_view.wait_for(state="hidden", timeout=5000)
        else:
            assert first_card_title in page.get_by_test_id("biz-modal-content").inner_text()
            page.locator("#btn-close-modal").click()
            modal_backdrop.wait_for(state="hidden", timeout=5000)
    finally:
        ctx.close()


def test_directory_homepage_and_zero_vetting_exposure():
    status, html, _ = _request("/")
    assert status == 200
    assert "Busherian Biasharas" in html
    assert f'href="{BASE_PATH}/favicon.svg"' in html
    assert f'href="{BASE_PATH}/apple-touch-icon.png"' in html
    assert "/assets/img/og-preview.png" in html
    assert "/assets/img/bb-icon-512.png" in html
    assert "application/ld+json" in html

    st_svg, svg_body, _ = _request("/favicon.svg")
    assert st_svg == 200 and "#114B3E" in svg_body and "#7B1113" in svg_body
    st_og, _, _ = _request("/assets/img/og-preview.png")
    assert st_og == 200
    st_css, css_body, _ = _request("/assets/css/app.css")
    assert st_css == 200 and "border: none;" in css_body

    for cdn in ["fonts.googleapis.com", "cdn.jsdelivr.net", "unpkg.com", "cdnjs.cloudflare.com"]:
        assert cdn not in html, f"Found forbidden CDN {cdn} on homepage"
    for house in ["Livingstone", "Aggrey", "Githaiga House", "Dorcas Luseno", "Joan Waithaka"]:
        assert f"House: {house}" not in html

    # Spatial Haversine search near Westlands (-1.2647, 36.8021) & Kenyan route/geocode APIs
    status2, body2, _ = _request("/api/businesses.php?lat=-1.2647&lng=36.8021&radius_km=5")
    assert status2 == 200
    data2 = json.loads(body2)
    assert data2["count"] >= 1 and data2["businesses"][0]["distance_km"] <= 5.0

    st_rt, body_rt, _ = _request(
        "/api/route-directions.php?from_lat=-1.286389&from_lng=36.817223&to_lat=-1.278800&to_lng=36.771200"
    )
    assert st_rt == 200
    rt = json.loads(body_rt)["route"]
    assert rt["straight_km"] > 4.0 and rt["road_km"] > 4.0 and len(rt["steps"]) >= 1
    steps_joined = " ".join(s.get("instruction", "") for s in rt["steps"]).lower()
    for compass_word in ("northwest", "northeast", "southwest", "southeast", "head north", "head south", "head east", "head west"):
        assert compass_word not in steps_joined

    st_geo, geo_body, _ = _request("/api/geocode.php?q=Marist+Lane,+Karen")
    assert st_geo == 200
    geo_payload = json.loads(geo_body)
    assert abs(geo_payload["location"]["latitude"] - (-1.34447)) < 0.02

    gmaps_place_url = (
        "https://www.google.com/maps/place/Circular+Economy+Hub/@-2.7093033,36.9857735,8z/"
        "data=!4m7!3m6!1s0x184073cc97d95e6f:0xd08f849ff152e4a2!8m2!3d-1.3766863!4d36.9280114"
    )
    st_gpin, body_gpin, _ = _request("/api/geocode.php?q=" + urllib.parse.quote(gmaps_place_url, safe=""))
    assert st_gpin == 200
    gpin_loc = json.loads(body_gpin)["location"]
    assert abs(gpin_loc["latitude"] - (-1.376686)) < 0.0001


def test_website_autofill_api_and_ssrf_protection():
    status, submit_html, headers = _request("/submit.php")
    assert status == 200
    assert "Extract &amp; Auto-Fill" in submit_html
    assert "School Number" in submit_html
    assert "Admission Number" not in submit_html
    assert 'id="regulated-fields-wrap" hidden' in submit_html
    assert 'name="regulator_license"' not in submit_html
    assert "<code>" not in submit_html and "DELETE FROM" not in submit_html

    m = re.search(r'name="csrf_token"[^>]+value="([^"]+)"', submit_html)
    assert m, "Could not find csrf_token in /submit.php"
    csrf_token = m.group(1)

    cookie = headers.get("Set-Cookie") or headers.get("set-cookie") or ""
    req_headers = {"Content-Type": "application/json", "X-CSRF-Token": csrf_token}
    if cookie:
        req_headers["Cookie"] = cookie.split(";")[0]

    # 1. Valid website URL auto-fill extraction
    st_ok, body_ok, _ = _request(
        "/api/autofill-url.php",
        method="POST",
        data=json.dumps({
            "url": "https://www.wakilipeak.busherian-demo.co.ke",
            "csrf_token": csrf_token,
        }).encode("utf-8"),
        headers=req_headers,
    )
    assert st_ok == 200, f"Expected 200 from autofill-url.php, got {st_ok}: {body_ok}"
    extracted = json.loads(body_ok)["data"]
    assert extracted["name"] == "Wakili Peak Advocates LLP"
    assert extracted["phone_primary"] == "+254722998877"
    assert "Advocates" in extracted["suggested_category"]["specialty_name"]

    # 2. SSRF protection blocks IPv4, IPv4-mapped IPv6, NAT64, CGNAT, 192.0.0.0/24, 198.18.0.0/15 & numeric IP literals (#166)
    # (Stay within autofill-url.php's 10 req / 15m per-IP rate limit: 1 valid + 8 SSRF = 9 total)
    ssrf_vectors = [
        "http://127.0.0.1/admin",
        "http://[::ffff:127.0.0.1]/admin",
        "http://[::ffff:169.254.169.254]/latest/meta-data/",
        "http://[64:ff9b::7f00:1]/internal",
        "http://[fc00::1]/internal",
        "http://100.64.0.1/router",
        "http://192.0.0.1/iana",
        "http://2130706433/decimal-loopback",
    ]
    for bad_url in ssrf_vectors:
        st_ssrf, body_ssrf, _ = _request(
            "/api/autofill-url.php",
            method="POST",
            data=json.dumps({"url": bad_url, "csrf_token": csrf_token}).encode("utf-8"),
            headers=req_headers,
        )
        assert st_ssrf == 400, f"Expected 400 SSRF block for {bad_url}, got {st_ssrf}: {body_ssrf}"


def test_privacy_and_dpa_takedown_pages():
    st_priv, html_priv, _ = _request("/privacy.php")
    assert st_priv == 200
    assert "Kenya Data Protection Act, 2019" in html_priv
    assert "OpenStreetMap" in html_priv and "Nominatim" in html_priv and "OSRM" in html_priv
    assert "DELETE FROM" not in html_priv
    assert "business_vetting_queue" not in html_priv
    assert "<code>" not in html_priv

    st_td, html_td, _ = _request("/takedown.php")
    assert st_td == 200
    assert "Request a Listing Removal or Correction" in html_td
    assert "<code>" not in html_td
    assert "quarantined_dpa" not in html_td
    assert 'name="form_sig"' in html_td

    for protected_admin_path in ("/admin/index.php", "/admin/users.php", "/admin/add-business.php", "/admin/metrics.php"):
        st_adm, html_adm, _ = _request(protected_admin_path)
        assert st_adm == 401, f"Expected 401 on unauthenticated {protected_admin_path}, got {st_adm}"
        assert "Temporary Vetting Credentials" not in html_adm


def test_playwright_submission_photo_upload_admin_approval_and_outbox_privacy():
    """Browser E2E: submit listing + valid/corrupt photos -> verify outbox PII absence (#167) -> Admin approve -> delete (#171)."""
    if os.environ.get("SIMULATE_EMAILS", "yes").lower() != "yes":
        return

    before_biz = _fetch_api_businesses()
    before_count = len(before_biz)

    # Pick an unregulated specialty dynamically
    _, cat_body, _ = _request("/api/categories.php")
    sectors = json.loads(cat_body)["sectors"]
    chosen_sec_id, chosen_spec_id = "", ""
    for sec in sectors:
        for sp in sec.get("specialties", []):
            if not sp.get("is_regulated"):
                chosen_sec_id = str(sec["id"])
                chosen_spec_id = str(sp["id"])
                break
        if chosen_spec_id:
            break
    assert chosen_sec_id and chosen_spec_id

    ts_tag = str(int(time.time() * 1000))[-6:]
    unique_biz_name = f"E2E Chromium Roasters {ts_tag}"
    submitter_email = f"e2e.roasters.{ts_tag}@busherian-test.co.ke"
    valid_png = _make_solid_png_bytes(96, 72, (17, 75, 62))

    ctx_sub = _new_browser_context()
    try:
        page = ctx_sub.new_page()
        loaded_at = time.monotonic()
        page.goto(f"{BASE_URL}/submit.php", wait_until="networkidle")
        if page.get_by_test_id("cookie-reject-btn").is_visible():
            page.get_by_test_id("cookie-reject-btn").click()

        # Open advanced details if present to access optional house, full description, direct phone & photo upload slots (#390)
        if page.locator("#toggle-advanced-details").is_visible():
            page.locator("#toggle-advanced-details").check()

        # Step 1: One-time alumni vetting
        page.locator("#school_code").select_option("AHS")
        if page.locator("#house_name").is_visible():
            page.locator("#house_name").select_option("Livingstone")
        page.locator("#year_left").fill("2009")
        page.locator("#school_number").fill("SNO-9481-K")
        page.locator("#submitter_name").fill("Eng. E2E Alumnus")
        page.locator("#submitter_email").fill(submitter_email)
        if page.locator("#submitter_phone").is_visible():
            page.locator("#submitter_phone").fill("+254722881199")

        # Step 2: Business identity + category
        page.locator("#biz_name").fill(unique_biz_name)
        page.locator("#biz_tagline").fill("Specialty Kenyan AA coffee roasters tested in headless Chromium")
        if page.locator("#area_town").is_visible():
            page.locator("#area_town").fill("Kilimani, Nairobi")
        if page.locator("#whatsapp_number").is_visible():
            page.locator("#whatsapp_number").fill("+254722881199")
        if page.locator("#biz_description").is_visible():
            page.locator("#biz_description").fill("Roasted daily in Nairobi with zero external CDN dependencies.")
        page.locator("#sector_id").select_option(chosen_sec_id)
        page.locator("#specialty_id").select_option(chosen_spec_id)

        # Upload 1 valid PNG + 1 corrupt non-image payload via file input (#171 image decode + corrupt negative check)
        page.locator("input[name='business_photos[]']").set_input_files([
            {"name": "roastery_front.png", "mimeType": "image/png", "buffer": valid_png},
            {"name": "corrupt_payload.jpg", "mimeType": "image/jpeg", "buffer": b"CORRUPT_NOT_AN_IMAGE_12345"},
        ])

        # Step 3 & 4: Contacts + DPA consents
        page.locator("#phone_primary").fill("+254722881199")
        page.locator("input[name='age_attestation_18']").check()
        page.locator("input[name='dpa_consent_directory']").check()

        # Respect AntiSpamGate Layer 2 (>= 4s human completion window)
        elapsed = time.monotonic() - loaded_at
        if elapsed < 4.3:
            time.sleep(4.3 - elapsed)

        page.locator("#business-submit-form button[type='submit']").click()
        page.get_by_test_id("submit-success-banner").wait_for(state="visible", timeout=10000)

        # Pending submission must NOT appear on public API prior to Admin vetting
        assert len(_fetch_api_businesses()) == before_count

        # HIGH-04 (#167): If local SQLite test DB path is configured, verify email_outbox has zero vetting PII
        sqlite_env = os.environ.get("DB_SQLITE_PATH", "").strip()
        if sqlite_env:
            db_file = Path(sqlite_env) if os.path.isabs(sqlite_env) else (Path(__file__).resolve().parent.parent / sqlite_env)
            if db_file.is_file():
                with sqlite3.connect(str(db_file)) as conn:
                    rows = conn.execute(
                        "SELECT business_id, subject, body_html FROM email_outbox WHERE subject LIKE ?",
                        (f"%{unique_biz_name}%",),
                    ).fetchall()
                assert len(rows) >= 1, "Expected admin notification in email_outbox for new submission"
                for bid, subj, body_html in rows:
                    assert bid is not None and int(bid) > 0
                    for forbidden_pii in ("Livingstone", "SNO-9481-K", "House:", "Year Left", "School Number"):
                        assert forbidden_pii not in subj and forbidden_pii not in body_html, (
                            f"HIGH-04 regression: leaked '{forbidden_pii}' into email_outbox!"
                        )

        # If ADMIN_ACCESS_TOKEN is available, approve in real Chromium Admin Console and verify image + purge!
        if ADMIN_ACCESS_TOKEN:
            ctx_admin = _new_browser_context()
            try:
                adm = ctx_admin.new_page()
                adm.goto(f"{BASE_URL}/admin/login.php", wait_until="networkidle")
                adm.locator("#admin_token").fill(ADMIN_ACCESS_TOKEN)
                adm.locator("form button[type='submit']").click()
                adm.wait_for_url("**/admin/index.php**", timeout=8000)

                assert adm.get_by_test_id("admin-leaked-vetting-count").inner_text().strip().startswith("0")
                pending_queue = adm.get_by_test_id("admin-pending-queue")
                assert unique_biz_name in pending_queue.inner_text()

                # Approve the pending card matching unique_biz_name
                card = adm.locator("[data-testid='admin-pending-card']", has_text=unique_biz_name)
                card.get_by_test_id("admin-approve-btn").click()
                adm.wait_for_load_state("networkidle")

                after_approve = _fetch_api_businesses()
                assert len(after_approve) == before_count + 1
                approved_entry = next((b for b in after_approve if b["name"] == unique_biz_name), None)
                assert approved_entry is not None
                # Valid image decoded & saved; corrupt image discarded -> exactly 1 photo
                assert len(approved_entry["photos"]) == 1, f"Expected 1 sanitized photo, got {approved_entry['photos']}"
                photo_url = approved_entry["photos"][0]
                st_img, _, img_hdrs = _request(photo_url)
                assert st_img == 200
                ctype = (img_hdrs.get("Content-Type") or img_hdrs.get("content-type") or "").lower()
                assert ctype.startswith("image/"), f"Expected image/* Content-Type for {photo_url}, got {ctype}"

                # Clean up the approved E2E test business via Admin exact-name delete modal so DB count stays clean
                adm.goto(f"{BASE_URL}/admin/edit-business.php?id={approved_entry['id']}", wait_until="networkidle")
                adm.locator("button[data-open-delete-modal='1']").click()
                adm.locator("#btn-delete-step1-yes").click()
                adm.locator("#delete-confirm-name-input").fill(unique_biz_name)
                adm.locator("#btn-delete-final-submit").click()
                adm.wait_for_load_state("networkidle")
                assert len(_fetch_api_businesses()) == before_count
                st_del_img, _, _ = _request(photo_url)
                assert st_del_img == 404, f"Expected 404 for deleted business photo {photo_url} (#177), got {st_del_img}"
            finally:
                ctx_admin.close()
    finally:
        ctx_sub.close()


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def _http_raw(path: str, method: str = "GET", form: dict | None = None, cookie_jar: dict | None = None):
    url = f"{BASE_URL}{path}"
    headers = {"User-Agent": "BusherianSecurityE2E/1.0"}
    if PREPROD_ACCESS_TOKEN:
        headers["X-Preprod-Access"] = PREPROD_ACCESS_TOKEN
    if cookie_jar:
        headers["Cookie"] = "; ".join(f"{k}={v}" for k, v in cookie_jar.items())
    body_bytes = None
    if form is not None:
        body_bytes = urllib.parse.urlencode(form).encode("utf-8")
        headers["Content-Type"] = "application/x-www-form-urlencoded"
    req = urllib.request.Request(url, data=body_bytes, method=method, headers=headers)
    opener = urllib.request.build_opener(_NoRedirect())
    try:
        resp = opener.open(req, timeout=10)
        status = resp.status
        raw_body = resp.read().decode("utf-8", errors="replace")
        hdrs = resp.headers
    except urllib.error.HTTPError as e:
        status = e.code
        raw_body = e.read().decode("utf-8", errors="replace")
        hdrs = e.headers

    set_cookies = hdrs.get_all("Set-Cookie") or [] if hasattr(hdrs, "get_all") else []
    if cookie_jar is not None:
        for sc in set_cookies:
            first_pair = sc.split(";", 1)[0].strip()
            if "=" in first_pair:
                ck, cv = first_pair.split("=", 1)
                if cv == "" or "Max-Age=0" in sc:
                    cookie_jar.pop(ck.strip(), None)
                else:
                    cookie_jar[ck.strip()] = cv.strip()
    return status, raw_body, hdrs, set_cookies


def _extract_hidden(html: str, name: str) -> str:
    m = re.search(rf'name="{re.escape(name)}"[^>]*value="([^"]*)"', html)
    if not m:
        m = re.search(rf'value="([^"]*)"[^>]*name="{re.escape(name)}"', html)
    assert m, f"Missing hidden field {name}"
    return m.group(1)


def test_adversarial_crit_01_and_crit_02_regressions():
    if os.environ.get("SIMULATE_EMAILS", "yes").lower() != "yes":
        return

    all_biz = _fetch_api_businesses()
    biz_with_email = [b for b in all_biz if (b.get("email_public") or "").strip()]
    assert len(biz_with_email) >= 2, "Expected at least 2 businesses with email_public in test DB"
    victim_biz = biz_with_email[0]
    victim_biz_id = int(victim_biz["id"])
    victim_public_only_email = victim_biz["email_public"].strip().lower()
    victim_email = f"designated.founder.{victim_biz_id}@busherian-e2e.co.ke"
    attacker_seed_biz = next(
        b for b in biz_with_email if int(b["id"]) != victim_biz_id and b["email_public"].strip().lower() != victim_public_only_email
    )
    other_biz = next(
        b for b in all_biz
        if int(b["id"]) not in (victim_biz_id, int(attacker_seed_biz["id"]))
    )
    other_biz_id = int(other_biz["id"])

    # Designate victim_email as explicit owner_email on victim_biz via Admin so Victim is a legitimate designated owner (#207)
    assert ADMIN_ACCESS_TOKEN, "ADMIN_ACCESS_TOKEN required for E2E owner_email setup"
    adm_jar: dict[str, str] = {}
    _, adm_l_html, _, _ = _http_raw("/admin/login.php", cookie_jar=adm_jar)
    adm_l_csrf = _extract_hidden(adm_l_html, "csrf_token")
    st_al, _, _, _ = _http_raw(
        "/admin/login.php",
        method="POST",
        form={"csrf_token": adm_l_csrf, "admin_token": ADMIN_ACCESS_TOKEN},
        cookie_jar=adm_jar,
    )
    assert st_al == 302
    _, adm_eb_html, _, _ = _http_raw(f"/admin/edit-business.php?id={victim_biz_id}", cookie_jar=adm_jar)
    adm_eb_csrf = _extract_hidden(adm_eb_html, "csrf_token")
    st_aeb, adm_eb_resp_html, _, _ = _http_raw(
        f"/admin/edit-business.php?id={victim_biz_id}",
        method="POST",
        form={
            "csrf_token": adm_eb_csrf,
            "post_action": "update",
            "name": victim_biz["name"],
            "school_badge": victim_biz.get("school_badge") or "AHS",
            "status": "approved",
            "service_mode": victim_biz.get("service_mode") or "physical",
            "tagline": victim_biz.get("tagline") or "Verified Alumni Business",
            "description": victim_biz.get("description") or "Verified Alumni Business description.",
            "sector_id": str(victim_biz["sector_id"]),
            "specialty_id": str(victim_biz["specialty_id"]),
            "regulator_name": victim_biz.get("regulator_name") or "PPB (Pharmacy and Poisons Board)",
            "country": victim_biz.get("country") or "Kenya",
            "city_county": victim_biz.get("city_county") or "Nairobi",
            "phone_primary": victim_biz.get("phone_primary") or "+254700000001",
            "email_public": victim_public_only_email,
            "owner_email": victim_email,
        },
        cookie_jar=adm_jar,
    )
    assert st_aeb == 200, f"Expected 200 from admin edit, got {st_aeb}"
    assert "Professional Regulator is required" not in adm_eb_resp_html, f"Admin edit regulator validation failed: {adm_eb_resp_html[:500]}"
    assert "Could not update" not in adm_eb_resp_html, f"Admin edit update failed: {adm_eb_resp_html[:500]}"

    # Wait briefly or use a distinct X-Forwarded-For? Wait: /owner/login.php uses REMOTE_ADDR (127.0.0.1), which allows 2 owner_otp_send per 15m!
    # Above used 1st slot (rejected before mail send, after AntiSpamGate), and below uses 2nd slot -> within 2/15m!
    # 1. Establish a real password-protected Victim Owner via verified 6-digit OTP (gated by 7-layer AntiSpamGate #173)
    #    Also pass forged ?claim=<attacker_seed_biz_id> during OTP verification to prove CRIT-02 blocks cross-business linking!
    attacker_seed_biz_id = int(attacker_seed_biz["id"])
    victim_cookies: dict[str, str] = {}
    victim_pw = "VictimSafe#Pass2026"

    st, login_html, _, _ = _http_raw(f"/owner/login.php?mode=reset&claim={attacker_seed_biz_id}", cookie_jar=victim_cookies)
    assert st == 200
    pre_login_phpsessid = victim_cookies.get("PHPSESSID", "")
    csrf_v = _extract_hidden(login_html, "csrf_token")
    login_ts = _extract_hidden(login_html, "form_ts")
    login_nonce = _extract_hidden(login_html, "form_nonce")
    login_sig = _extract_hidden(login_html, "form_sig")
    time.sleep(4.2)
    st_otp, otp_html, _, _ = _http_raw(
        f"/owner/login.php?claim={attacker_seed_biz_id}",
        method="POST",
        form={
            "csrf_token": csrf_v,
            "form_ts": login_ts,
            "form_nonce": login_nonce,
            "form_sig": login_sig,
            "js_interaction_token": "human_verified_1700000000173",
            "website": "",
            "form_step": "send_otp",
            "email": victim_email,
            "claim": str(attacker_seed_biz_id),
            "biz": "0",
        },
        cookie_jar=victim_cookies,
    )
    assert st_otp == 200
    otp_match = re.search(r"Preview Verification Code:.*?<strong[^>]*>(\d{6})</strong>", otp_html, re.S)
    err_match = re.search(r'data-testid="owner-login-error"[^>]*>.*?⚠️\s*([^<]+)', otp_html, re.S)
    err_txt = err_match.group(1).strip() if err_match else "unknown"
    assert otp_match, f"Expected simulated 6-digit OTP preview in testing mode. Error: {err_txt}. HTML snippet: {otp_html[:600]}"
    otp_code = otp_match.group(1)
    csrf_v2 = _extract_hidden(otp_html, "csrf_token")

    st_ver, _, ver_hdrs, _ = _http_raw(
        f"/owner/login.php?claim={attacker_seed_biz_id}",
        method="POST",
        form={
            "csrf_token": csrf_v2,
            "form_step": "verify_otp",
            "email": victim_email,
            "otp_code": otp_code,
            "new_password": victim_pw,
            "confirm_password": victim_pw,
            "claim": str(attacker_seed_biz_id),
            "biz": "0",
        },
        cookie_jar=victim_cookies,
    )
    assert st_ver == 302, f"Expected 302 after verified OTP setup, got {st_ver}"
    assert f"id={attacker_seed_biz_id}" not in (ver_hdrs.get("Location") or "")
    owner_cookie_val = next((v for k, v in victim_cookies.items() if "owner_session" in k), "")
    assert owner_cookie_val.startswith("v2."), f"Expected v2 server-backed owner cookie (#165), got {owner_cookie_val}"
    if pre_login_phpsessid:
        assert victim_cookies.get("PHPSESSID") != pre_login_phpsessid, "Expected session_regenerate_id on login (#165)"

    # 2. CRIT-01 Negative Test: Unauthenticated attacker submits /submit.php with Victim's email + attacker password
    attacker_sub_cookies: dict[str, str] = {}
    st_sf, sub_html, _, _ = _http_raw("/submit.php", cookie_jar=attacker_sub_cookies)
    assert st_sf == 200
    sub_csrf = _extract_hidden(sub_html, "csrf_token")
    sub_ts = _extract_hidden(sub_html, "form_ts")
    sub_nonce = _extract_hidden(sub_html, "form_nonce")
    sub_sig = _extract_hidden(sub_html, "form_sig")

    _, cat_body, _ = _request("/api/categories.php")
    sectors = json.loads(cat_body)["sectors"]
    chosen_sec_id, chosen_spec_id = "1", "2"
    for sec in sectors:
        for sp in sec.get("specialties", []):
            if not sp.get("is_regulated"):
                chosen_sec_id = str(sec["id"])
                chosen_spec_id = str(sp["id"])
                break
        if chosen_spec_id != "2":
            break

    time.sleep(4.2)
    st_attack_sub, attack_sub_body, _, attack_sub_set_cookies = _http_raw(
        "/submit.php",
        method="POST",
        form={
            "csrf_token": sub_csrf,
            "form_ts": sub_ts,
            "form_nonce": sub_nonce,
            "form_sig": sub_sig,
            "js_interaction_token": "human_verified_1700000000000",
            "website": "",
            "school_code": "AHS",
            "house_name": "Livingstone",
            "year_left": "2008",
            "school_number": "",
            "submitter_name": "Impersonator Name",
            "submitter_email": victim_email,
            "submitter_phone": "+254711999888",
            "owner_password": "HackedPassword#999",
            "owner_password_confirm": "HackedPassword#999",
            "name": "Impersonation Attempt Bistro",
            "service_mode": "physical",
            "tagline": "Testing unauthenticated owner impersonation block",
            "description": "Negative security regression submission ensuring victim account and session stay untouched.",
            "sector_id": chosen_sec_id,
            "specialty_id": chosen_spec_id,
            "country": "Kenya",
            "city_county": "Nairobi",
            "phone_primary": "+254711999888",
            "age_attestation_18": "1",
            "dpa_consent_directory": "1",
        },
        cookie_jar=attacker_sub_cookies,
    )
    assert st_attack_sub == 200 and "Submission Received" in attack_sub_body
    assert not any("owner_session" in k for k in attacker_sub_cookies), (
        f"CRIT-01 regression: unauthenticated submit.php issued owner session cookie: {attack_sub_set_cookies}"
    )
    st_idx_chk, _, idx_hdrs, _ = _http_raw("/owner/index.php", cookie_jar=attacker_sub_cookies)
    assert st_idx_chk == 302 and "/owner/login.php" in (idx_hdrs.get("Location") or "")

    # Victim's password MUST NOT have been overwritten
    pw_probe_cookies: dict[str, str] = {}
    _, lp_html, _, _ = _http_raw("/owner/login.php", cookie_jar=pw_probe_cookies)
    lp_csrf = _extract_hidden(lp_html, "csrf_token")
    st_bad_pw, bad_pw_html, _, _ = _http_raw(
        "/owner/login.php",
        method="POST",
        form={
            "csrf_token": lp_csrf,
            "form_step": "password_login",
            "email": victim_email,
            "password": "HackedPassword#999",
            "biz": "0",
        },
        cookie_jar=pw_probe_cookies,
    )
    assert st_bad_pw == 200 and "Incorrect email or password" in bad_pw_html

    lp_csrf2 = _extract_hidden(bad_pw_html, "csrf_token")
    st_good_pw, _, _, _ = _http_raw(
        "/owner/login.php",
        method="POST",
        form={
            "csrf_token": lp_csrf2,
            "form_step": "password_login",
            "email": victim_email,
            "password": victim_pw,
            "biz": "0",
        },
        cookie_jar=pw_probe_cookies,
    )
    assert st_good_pw == 302 and any("owner_session" in k for k in pw_probe_cookies)

    # 3. CRIT-02 Negative Test: Logging into a valid owner account via password_login with ?claim=<other_biz_id>
    #    MUST NOT grant edit access to <attacker_seed_biz_id> or <other_biz_id>!
    forged_claim_cookies: dict[str, str] = {}
    _, al_html, _, _ = _http_raw(f"/owner/login.php?claim={attacker_seed_biz_id}", cookie_jar=forged_claim_cookies)
    al_csrf = _extract_hidden(al_html, "csrf_token")
    st_aver, _, aver_hdrs, _ = _http_raw(
        f"/owner/login.php?claim={attacker_seed_biz_id}",
        method="POST",
        form={
            "csrf_token": al_csrf,
            "form_step": "password_login",
            "email": victim_email,
            "password": victim_pw,
            "claim": str(attacker_seed_biz_id),
            "biz": "0",
        },
        cookie_jar=forged_claim_cookies,
    )
    assert st_aver == 302 and f"id={attacker_seed_biz_id}" not in (aver_hdrs.get("Location") or "")

    st_edit_v, _, edit_v_hdrs, _ = _http_raw(
        f"/owner/edit-business.php?id={attacker_seed_biz_id}",
        cookie_jar=forged_claim_cookies,
    )
    assert st_edit_v == 302 and "/owner/index.php" in (edit_v_hdrs.get("Location") or "")

    # 4. Signed claim invite single-use replay check when APP_HMAC_SECRET is set
    hmac_secret = os.environ.get("APP_HMAC_SECRET", "").strip()
    if hmac_secret:
        exp = int(time.time()) + 1800
        sig = hmac.new(
            hmac_secret.encode("utf-8"),
            f"claim_invite|{other_biz_id}|{exp}".encode("utf-8"),
            hashlib.sha256,
        ).hexdigest()
        claim_path = f"/owner/claim.php?biz_id={other_biz_id}&exp={exp}&sig={sig}"

        legit_cookies: dict[str, str] = {}
        legit_claim_email = f"verified.claimant.{int(time.time())}@gmail.com"
        _, lcl_html, _, _ = _http_raw(claim_path, cookie_jar=legit_cookies)
        lcl_csrf = _extract_hidden(lcl_html, "csrf_token")
        lcl_ts = _extract_hidden(lcl_html, "form_ts")
        lcl_nonce = _extract_hidden(lcl_html, "form_nonce")
        lcl_sig = _extract_hidden(lcl_html, "form_sig")
        time.sleep(4.2)
        st_lotp, lotp_html, _, _ = _http_raw(
            "/owner/claim.php",
            method="POST",
            form={
                "csrf_token": lcl_csrf,
                "form_ts": lcl_ts,
                "form_nonce": lcl_nonce,
                "form_sig": lcl_sig,
                "js_interaction_token": "human_verified_1700000000001",
                "website": "",
                "claim_step": "send_otp",
                "biz_id": str(other_biz_id),
                "exp": str(exp),
                "sig": sig,
                "owner_email": legit_claim_email,
            },
            cookie_jar=legit_cookies,
        )
        assert st_lotp == 200 and "Set Your Owner Password" in lotp_html
        lotp_code = re.search(r"Preview Verification Code:.*?<strong[^>]*>(\d{6})</strong>", lotp_html, re.S).group(1)
        lcl_csrf2 = _extract_hidden(lotp_html, "csrf_token")
        # R2-MED-01 (#209) & R2-MED-16 (#224): Omitting explicit publication consent or 18+ attestation MUST reject without consuming OTP/invite!
        st_no_cons, no_cons_html, _, _ = _http_raw(
            "/owner/claim.php",
            method="POST",
            form={
                "csrf_token": lcl_csrf2,
                "claim_step": "verify_otp",
                "biz_id": str(other_biz_id),
                "exp": str(exp),
                "sig": sig,
                "owner_email": legit_claim_email,
                "otp_code": lotp_code,
                "full_name": "Verified Claimant",
                "phone": "+254700112233",
                "new_password": "ClaimantSafe#Pass2026",
                "confirm_password": "ClaimantSafe#Pass2026",
            },
            cookie_jar=legit_cookies,
        )
        assert st_no_cons == 200 and ("18 years or older" in no_cons_html or "explicitly consent" in no_cons_html)

        lcl_csrf3 = _extract_hidden(no_cons_html, "csrf_token")
        st_lver, _, lver_hdrs, _ = _http_raw(
            "/owner/claim.php",
            method="POST",
            form={
                "csrf_token": lcl_csrf3,
                "claim_step": "verify_otp",
                "biz_id": str(other_biz_id),
                "exp": str(exp),
                "sig": sig,
                "owner_email": legit_claim_email,
                "otp_code": lotp_code,
                "full_name": "Verified Claimant",
                "phone": "+254700112233",
                "new_password": "ClaimantSafe#Pass2026",
                "confirm_password": "ClaimantSafe#Pass2026",
                "claim_age_attestation_18": "1",
                "claim_publication_consent": "1",
            },
            cookie_jar=legit_cookies,
        )
        assert st_lver == 302 and f"/owner/edit-business.php?id={other_biz_id}&claimed=1" in (lver_hdrs.get("Location") or "")

        replay_cookies: dict[str, str] = {}
        st_rep, _, rep_hdrs, _ = _http_raw(claim_path, cookie_jar=replay_cookies)
        assert st_rep == 302 and "err=invalid_link" in (rep_hdrs.get("Location") or "")


def test_playwright_high_01_02_05_browser_security_regressions():
    """Playwright Chromium negative regressions for HIGH-01 (#164), HIGH-02 (#165), and HIGH-05 (#168)."""
    if os.environ.get("SIMULATE_EMAILS", "yes").lower() != "yes":
        return

    all_biz = _fetch_api_businesses()
    # Pick a listing with a corporate website domain dynamically for HIGH-01 (#164)
    corp_biz = None
    corp_domain = ""
    for b in all_biz:
        w = (b.get("website_url") or "").strip()
        em_pub = (b.get("email_public") or "").strip().lower()
        if w and em_pub and int(b["id"]) != int(all_biz[0]["id"]):
            host = (urllib.parse.urlparse(w).hostname or "").lower().removeprefix("www.")
            if host and "." in host and host not in ("gmail.com", "yahoo.com", "instagram.com", "facebook.com") and em_pub.endswith("@" + host):
                corp_biz = b
                corp_domain = host
                break
    assert corp_biz is not None and corp_domain != ""
    corp_biz_id = int(corp_biz["id"])
    # R2-HIGH-03 (#207) + HIGH-01 (#164): Test corporate domain staff email to prove corporate domain does NOT auto-link ownership!
    corp_staff_email = (corp_biz.get("email_public") or "").strip().lower()
    unrecognized_corp_email = f"unverified.staff.{int(time.time() * 1000) % 100000}@{corp_domain}"
    corp_pw = "CorpStaff#Pass164"

    # 1. HIGH-01 (#164): Verify corporate-domain email is NOT recognized on /owner/login.php and never auto-linkscorp_biz,
    #    plus HIGH-02 (#165): Multi-device revocation ("Sign Out All Devices")
    ctx_dev1 = _new_browser_context()
    ctx_dev2 = _new_browser_context()
    try:
        p1 = ctx_dev1.new_page()
        # Gate A: Unrecognized corporate-domain email cannot even request an owner OTP without a pending/claimed listing
        t_gate_a = time.monotonic()
        p1.goto(f"{BASE_URL}/owner/login.php?mode=reset", wait_until="networkidle")
        p1.locator("input[name='email']").first.fill(unrecognized_corp_email)
        rem_a = 4.3 - (time.monotonic() - t_gate_a)
        if rem_a > 0:
            time.sleep(rem_a)
        p1.locator("form button[type='submit']").first.click()
        p1.wait_for_load_state("networkidle")
        # Gate A: Requesting password reset dispatches a 6-digit OTP code without auto-linking listings (#472)
        assert (
            "We sent a 6-digit verification code" in p1.content()
            or "could not find a business listing matching that exact email address" in p1.content()
        )

        # Gate B: Create an account legitimately via a signed claim invite on a DIFFERENT listing, or verify multi-device session
        # Using an existing business with email_public to verify Device 1 + Device 2 Sign Out All Devices (#165)
        # AND verify that signing up with corp_staff_email via a signed invite on another listing still does NOT link corp_biz_id!
        non_corp_biz = next(b for b in reversed(all_biz) if int(b["id"]) != corp_biz_id)
        non_corp_id = int(non_corp_biz["id"])
        hmac_secret = os.environ.get("APP_HMAC_SECRET", "").strip()
        assert hmac_secret, "APP_HMAC_SECRET required for signed invite E2E check"
        exp = int(time.time()) + 1800
        sig = hmac.new(
            hmac_secret.encode("utf-8"),
            f"claim_invite|{non_corp_id}|{exp}|{corp_staff_email}".encode("utf-8"),
            hashlib.sha256,
        ).hexdigest()
        invite_url = (
            f"{BASE_URL}/owner/claim.php?biz_id={non_corp_id}&exp={exp}"
            f"&em={urllib.parse.quote(corp_staff_email)}&sig={sig}"
        )

        t_claim = time.monotonic()
        p1.goto(invite_url, wait_until="networkidle")
        if p1.get_by_test_id("cookie-reject-btn").is_visible():
            p1.get_by_test_id("cookie-reject-btn").click()
        owner_email_inp = p1.locator("input[name='owner_email']").first
        if owner_email_inp.is_editable():
            owner_email_inp.fill(corp_staff_email)
        else:
            assert owner_email_inp.input_value().strip().lower() == corp_staff_email
        wait_rem = 4.3 - (time.monotonic() - t_claim)
        if wait_rem > 0:
            time.sleep(wait_rem)
        p1.locator("form button[type='submit']").first.click()
        p1.wait_for_load_state("networkidle")

        m_otp = re.search(r"Preview Verification Code:.*?<strong[^>]*>(\d{6})</strong>", p1.content(), re.S)
        assert m_otp, "Expected simulated OTP code on /owner/claim.php"
        p1.locator("input[name='otp_code']").fill(m_otp.group(1))
        p1.locator("input[name='full_name']").fill("Corp Staff Member")
        p1.locator("input[name='phone']").fill("+254700164164")
        p1.locator("input[name='new_password']").fill(corp_pw)
        p1.locator("input[name='confirm_password']").fill(corp_pw)
        p1.get_by_test_id("claim-age-18-checkbox").check()
        p1.get_by_test_id("claim-consent-checkbox").check()
        p1.locator("form button[type='submit']").first.click()
        p1.wait_for_load_state("networkidle")

        # Navigate to /owner/index.php: corp_biz MUST NOT be linked despite matching @<corp_domain>!
        p1.goto(f"{BASE_URL}/owner/index.php", wait_until="networkidle")
        p1.get_by_test_id("owner-domain-claim-suggestions").wait_for(state="visible", timeout=5000)
        assert corp_domain in p1.get_by_test_id("owner-domain-claim-suggestions").inner_text()

        p1.goto(f"{BASE_URL}/owner/edit-business.php?id={corp_biz_id}", wait_until="networkidle")
        assert "/owner/index.php" in p1.url and "edit-business.php" not in p1.url

        # R2-HIGH-02 (#206): Stored XSS check on /owner/edit-business.php inline <script> CURRENT_REGULATOR + /submit.php fuzzy suggestion box
        p1.goto(f"{BASE_URL}/owner/edit-business.php?id={non_corp_id}", wait_until="networkidle")
        # Pick a regulated specialty if available or submit custom regulator payload and reload
        xss_reg_payload = "</script><script>window.__bbizXssReg=1</script>"
        p1.evaluate(
            """(payload) => {
                const sel = document.getElementById('regulator_name');
                const cust = document.getElementById('regulator_name_custom');
                if (sel && cust) {
                    sel.disabled = false;
                    let opt = Array.from(sel.options).find(o => o.value === 'Other Statutory Regulator');
                    if (!opt) {
                        opt = document.createElement('option');
                        opt.value = 'Other Statutory Regulator';
                        sel.appendChild(opt);
                    }
                    sel.value = 'Other Statutory Regulator';
                    cust.disabled = false;
                    cust.value = payload;
                }
            }""",
            xss_reg_payload,
        )
        p1.get_by_test_id("owner-edit-adult-checkbox").check()
        p1.locator("form button[type='submit']").first.click()
        p1.wait_for_load_state("networkidle")
        p1.goto(f"{BASE_URL}/owner/edit-business.php?id={non_corp_id}", wait_until="networkidle")
        assert p1.evaluate("() => window.__bbizXssReg") is None, "R2-HIGH-02 (#206) XSS executed on /owner/edit-business.php!"

        # Also test /submit.php fuzzy category suggestion box with malicious category name via route mock (#206)
        xss_cat_payload = '"><img src=x onerror="window.__bbizXssCat=1">'
        p1.goto(f"{BASE_URL}/submit.php", wait_until="networkidle")
        p1.route(
            "**/api/categories.php?check_custom=*",
            lambda route: route.fulfill(
                status=200,
                content_type="application/json",
                body=json.dumps({
                    "status": "ok",
                    "fuzzy_matches": [{"id": 2, "parent_id": 1, "name": xss_cat_payload, "similarity": 0.91}],
                }),
            ),
        )
        p1.evaluate("() => { const w = document.getElementById('custom-specialty-wrap'); if (w) w.style.display = 'block'; }")
        p1.locator("#custom_specialty_name").fill("Malicious Specialty Probe")
        p1.wait_for_function(
            "() => (document.getElementById('fuzzy-suggestion-box')?.textContent || '').includes('Similar existing specialty found')",
            timeout=5000,
        )
        assert p1.evaluate("() => window.__bbizXssCat") is None, "R2-HIGH-02 (#206) XSS executed in submit.php fuzzyBox!"
        assert p1.locator("#fuzzy-suggestion-box img").count() == 0
        p1.unroute("**/api/categories.php?check_custom=*")
        p1.goto(f"{BASE_URL}/owner/index.php", wait_until="networkidle")

        # HIGH-02 (#165) assertions: Sign into Device 2 with the same owner account, then click "Sign Out All Devices" on Device 1
        p2 = ctx_dev2.new_page()
        p2.goto(f"{BASE_URL}/owner/login.php", wait_until="networkidle")
        p2.locator("#owner-email").fill(corp_staff_email)
        p2.locator("#owner-password").fill(corp_pw)
        p2.locator("form button[type='submit']").first.click()
        p2.wait_for_url("**/owner/index.php**", timeout=8000)
        p2.get_by_test_id("owner-logout-all-btn").wait_for(state="visible", timeout=5000)

        # R2-LOW-03 (#203): GET /owner/logout.php MUST NOT sign out Device 2 (renders confirmation button while session stays active)
        p2.goto(f"{BASE_URL}/owner/logout.php", wait_until="networkidle")
        p2.get_by_test_id("owner-confirm-logout-btn").wait_for(state="visible", timeout=5000)
        p2.goto(f"{BASE_URL}/owner/index.php", wait_until="networkidle")
        p2.get_by_test_id("owner-signed-in-email").wait_for(state="visible", timeout=5000)

        # Click Sign Out All Devices on Device 1 -> Device 2 must immediately be invalidated on reload!
        p1.get_by_test_id("owner-logout-all-btn").click()
        p1.wait_for_url("**/owner/login.php**", timeout=8000)

        p2.goto(f"{BASE_URL}/owner/index.php", wait_until="networkidle")
        assert "/owner/login.php" in p2.url, f"HIGH-02 regression: Device 2 stayed signed in after Sign Out All Devices! URL={p2.url}"
    finally:
        ctx_dev1.close()
        ctx_dev2.close()

    # 2. HIGH-05 (#168): Unauthenticated third-party takedown request MUST NOT hide live listing!
    target_td_biz = all_biz[0]
    target_td_id = int(target_td_biz["id"])
    ctx_3p = _new_browser_context()
    try:
        p3 = ctx_3p.new_page()
        t0 = time.monotonic()
        p3.goto(f"{BASE_URL}/takedown.php", wait_until="networkidle")
        if p3.get_by_test_id("cookie-reject-btn").is_visible():
            p3.get_by_test_id("cookie-reject-btn").click()

        p3.locator("#business_id").select_option(str(target_td_id))
        p3.locator("#requester_name").fill("Unverified Third Party")
        p3.locator("#requester_email").fill("thirdparty.unverified@example.org")
        p3.locator("#reason").fill("Testing HIGH-05 unauthenticated takedown protection in Playwright.")

        elapsed = time.monotonic() - t0
        if elapsed < 4.3:
            time.sleep(4.3 - elapsed)

        p3.get_by_test_id("takedown-submit").click()
        p3.get_by_test_id("takedown-success").wait_for(state="visible", timeout=8000)
        assert "Queued for Priority Admin Review" in p3.get_by_test_id("takedown-success").inner_text()

        # Verify target listing is STILL live in /api/businesses.php!
        live_ids_after_3p = {int(b["id"]) for b in _fetch_api_businesses()}
        assert target_td_id in live_ids_after_3p, "HIGH-05 regression: unauthenticated takedown hid live business!"

        # Dismiss the queued takedown request from Admin Console
        if ADMIN_ACCESS_TOKEN:
            ctx_adm = _new_browser_context()
            try:
                pa = ctx_adm.new_page()
                pa.goto(f"{BASE_URL}/admin/login.php", wait_until="networkidle")
                pa.locator("#admin_token").fill(ADMIN_ACCESS_TOKEN)
                pa.locator("form button[type='submit']").click()
                pa.wait_for_url("**/admin/index.php**", timeout=8000)

                td_queue = pa.get_by_test_id("admin-takedown-queue")
                td_queue.wait_for(state="visible", timeout=5000)
                assert "thirdparty.unverified@example.org" in td_queue.inner_text()
                td_queue.get_by_test_id("admin-takedown-dismiss-btn").first.click()
                pa.wait_for_load_state("networkidle")
            finally:
                ctx_adm.close()
    finally:
        ctx_3p.close()


def test_playwright_med_04_08_09_12_14_15_regressions():
    """Browser & API E2E regressions for MED-04 (#175), MED-08 (#179), MED-09 (#180), MED-12 (#183), MED-14 (#185), and MED-15 (#186)."""
    # 1. MED-09 (#180): Server-side pagination metadata + omission of owner_email_hints for anonymous callers
    all_biz = _fetch_api_businesses()
    total_count = len(all_biz)
    paged = _fetch_api_payload("page=1&per_page=5")
    assert "pagination" in paged
    assert paged["pagination"]["page"] == 1
    assert paged["pagination"]["per_page"] == 5
    assert paged["pagination"]["total"] == total_count
    assert len(paged["businesses"]) == min(5, total_count)
    for b in paged["businesses"]:
        assert "owner_email_hints" not in b, f"Anonymous /api/businesses.php leaked owner_email_hints (#180): {b.get('id')}"

    _, home_html, _ = _request("/")
    assert "window.INITIAL_PAGINATION" in home_html
    assert '"owner_email_hints"' not in home_html

    # 2. MED-14 (#185) & MED-15 (#186): Directory fetch error + retry recovery AND XSS scheme rejection in Chromium modal
    ctx = _new_browser_context()
    try:
        page = ctx.new_page()
        page.goto(f"{BASE_URL}/", wait_until="networkidle")
        if page.get_by_test_id("cookie-reject-btn").is_visible():
            page.get_by_test_id("cookie-reject-btn").click()

        fail_next = {"active": True}

        def _intercept_api(route):
            if fail_next["active"]:
                fail_next["active"] = False
                route.fulfill(status=503, content_type="application/json", body='{"status":"error","message":"Simulated outage"}')
            else:
                route.continue_()

        page.route("**/api/businesses.php*", _intercept_api)
        page.get_by_test_id("search-input").fill("wakili")
        err_banner = page.get_by_test_id("directory-fetch-error")
        err_banner.wait_for(state="visible", timeout=6000)

        # Click Retry -> fetch succeeds and error banner hides (#185)
        page.get_by_test_id("directory-fetch-retry").click()
        err_banner.wait_for(state="hidden", timeout=6000)
        page.unroute("**/api/businesses.php*", _intercept_api)

        # Inject a mocked API listing with malicious javascript:/data: URLs and verify modal strips them (#186)
        sample_item = dict(all_biz[0])
        sample_item["id"] = 999186
        sample_item["name"] = "MED-15 Safe Scheme Check Co"
        sample_item["website_url"] = "javascript:alert('xss_website')"
        sample_item["google_maps_url"] = "javascript:alert('xss_maps')"
        sample_item["social_instagram"] = "data:text/html,<script>alert(1)</script>"

        page.route(
            "**/api/businesses.php*",
            lambda route: route.fulfill(
                status=200,
                content_type="application/json",
                body=json.dumps({
                    "status": "ok",
                    "count": 1,
                    "pagination": {"page": 1, "per_page": 10, "total": 1, "total_pages": 1, "has_more": False},
                    "businesses": [sample_item],
                }),
            ),
        )
        page.get_by_test_id("search-input").fill("MED-15 Safe Scheme")
        page.wait_for_function(
            "() => document.body.innerText.includes('MED-15 Safe Scheme Check Co')",
            timeout=6000,
        )
        page.get_by_test_id("biz-card-title").first.click()
        page.wait_for_function(
            "() => (document.getElementById('view-biz-detail') && document.getElementById('view-biz-detail').style.display !== 'none') || (document.getElementById('biz-modal-backdrop') && document.getElementById('biz-modal-backdrop').classList.contains('open'))",
            timeout=5000,
        )
        assert page.locator("a[href^='javascript:'], a[href^='data:'], a[href^='vbscript:']").count() == 0, (
            "MED-15 (#186) regression: unsafe URL scheme rendered inside directory DOM!"
        )
    finally:
        ctx.close()

    # 3. MED-04 (#175), MED-08 (#179) & MED-12 (#183): POST-only signed review-action + Admin curation lawful-basis + stable business_number
    hmac_secret = os.environ.get("APP_HMAC_SECRET", "").strip()
    if ADMIN_ACCESS_TOKEN and hmac_secret:
        ctx_adm = _new_browser_context()
        try:
            adm = ctx_adm.new_page()
            adm.goto(f"{BASE_URL}/admin/login.php", wait_until="networkidle")
            adm.locator("#admin_token").fill(ADMIN_ACCESS_TOKEN)
            adm.locator("form button[type='submit']").click()
            adm.wait_for_url("**/admin/index.php**", timeout=8000)

            # MED-08 (#179) & MED-12 (#183): Curate a listing via /admin/add-business.php with required DPA provenance basis,
            # then delete it and verify existing businesses retain their exact business_number!
            nums_before_map = {int(b["id"]): int(b["business_number"]) for b in _fetch_api_businesses()}
            _, cat_body, _ = _request("/api/categories.php")
            sectors = json.loads(cat_body)["sectors"]
            sec_id = str(sectors[0]["id"])
            spec_id = str(sectors[0]["specialties"][0]["id"])

            adm.goto(f"{BASE_URL}/admin/add-business.php", wait_until="networkidle")
            curated_name = f"E2E Curated Provenance {int(time.time()) % 100000}"
            adm.locator("input[name='name']").fill(curated_name)
            adm.locator("input[name='tagline']").fill("Curated E2E listing with explicit founder authorization")
            adm.locator("textarea[name='description']").fill("Verifying MED-08 lawful basis and MED-12 monotonic business_number.")
            adm.locator("#sector_id").select_option(sec_id)
            adm.locator("#specialty_id").select_option(spec_id)
            adm.locator("input[name='phone_primary']").fill("+254722179179")
            adm.locator("#admin_provenance_basis").select_option("alumni_direct_authorization")
            adm.locator("#admin_provenance_note").fill("Confirmed directly with alumni founder during E2E test")
            adm.get_by_test_id("admin-adult-attestation-checkbox").check()
            adm.locator("form button[type='submit']").click()
            adm.wait_for_url("**/admin/index.php**", timeout=8000)

            after_curate = _fetch_api_businesses()
            curated_row = next((b for b in after_curate if b["name"] == curated_name), None)
            assert curated_row is not None

            adm.goto(f"{BASE_URL}/admin/edit-business.php?id={curated_row['id']}", wait_until="networkidle")
            adm.locator("button[data-open-delete-modal='1']").click()
            adm.locator("#btn-delete-step1-yes").click()
            adm.locator("#delete-confirm-name-input").fill(curated_name)
            adm.locator("#btn-delete-final-submit").click()
            adm.wait_for_load_state("networkidle")

            nums_after_map = {int(b["id"]): int(b["business_number"]) for b in _fetch_api_businesses()}
            assert nums_after_map == nums_before_map, "MED-12 (#183) regression: deleting a listing mutated existing business_number values!"

            # MED-04 (#175): Test POST-only signed /admin/review-action.php against any pending submission (e.g. Impersonation Attempt Bistro)
            adm.goto(f"{BASE_URL}/admin/index.php", wait_until="networkidle")
            pend_cards = adm.locator("[data-testid='admin-pending-card']")
            if pend_cards.count() >= 1:
                id_inp = pend_cards.first.locator("input[name='business_id']").first
                pend_id = int(id_inp.input_value())
                exp = int(time.time()) + 1800
                jti = f"e2ejti{int(time.time() * 1000)}abcdef123456"
                sig = hmac.new(
                    hmac_secret.encode("utf-8"),
                    f"{pend_id}|reject|{exp}|0|{jti}".encode("utf-8"),
                    hashlib.sha256,
                ).hexdigest()
                signed_review_url = (
                    f"{BASE_URL}/admin/review-action.php?id={pend_id}&action=reject&exp={exp}&merge=0&jti={jti}&sig={sig}"
                )

                # GET MUST NOT mutate state — renders confirmation button while business stays pending!
                resp_get = adm.goto(signed_review_url, wait_until="networkidle")
                assert resp_get is not None and resp_get.status == 200
                adm.get_by_test_id("confirm-review-action-btn").wait_for(state="visible", timeout=5000)

                # Clicking confirm submits POST + CSRF + single-use jti -> completes rejection
                adm.get_by_test_id("confirm-review-action-btn").click()
                adm.get_by_test_id("review-action-completed").wait_for(state="visible", timeout=6000)

                # Re-visiting the exact same single-use signed URL MUST return 409 nonce_replayed (#175)
                resp_replay = adm.goto(signed_review_url, wait_until="networkidle")
                assert resp_replay is not None and resp_replay.status == 409
                adm.get_by_test_id("review-action-error").wait_for(state="visible", timeout=5000)

                # R2-LOW-01 (#201): Anonymous /owner/login.php?biz=<rejected_id> MUST NOT leak non-approved listing name or hints!
                ctx_anon_hint = _new_browser_context()
                try:
                    anon_p = ctx_anon_hint.new_page()
                    anon_p.goto(f"{BASE_URL}/owner/login.php?biz={pend_id}", wait_until="networkidle")
                    anon_body = anon_p.content()
                    assert "Linked owner email on file:" not in anon_body
                    assert "Sign In to Edit Business Listing" not in anon_body
                finally:
                    ctx_anon_hint.close()

            # R2-LOW-03 (#203): GET /admin/login.php?logout=1 MUST NOT terminate Admin session; POST Sign Out button MUST!
            adm.goto(f"{BASE_URL}/admin/login.php?logout=1", wait_until="networkidle")
            adm.get_by_test_id("admin-confirm-logout-btn").wait_for(state="visible", timeout=5000)
            adm.goto(f"{BASE_URL}/admin/index.php", wait_until="networkidle")
            adm.get_by_test_id("admin-logout-btn").wait_for(state="visible", timeout=5000)
            adm.get_by_test_id("admin-logout-btn").click()
            adm.wait_for_url("**/admin/login.php?logged_out=1**", timeout=8000)
            adm.get_by_test_id("admin-logout-notice").wait_for(state="visible", timeout=5000)
        finally:
            ctx_adm.close()


def test_playwright_r2_medium_regressions():
    """Browser & API E2E regressions for Round-2 MEDIUM (#209, #210, #215, #217, #218, #223, #224, #225)."""
    # 1. R2-MED-10 (#218) & R2-MED-09 (#217): SQL Haversine spatial pagination, query cap, and track-metric PII scrubbing
    spatial = _fetch_api_payload("lat=-1.2647&lng=36.8021&radius_km=50&page=1&per_page=3")
    assert spatial["pagination"]["per_page"] == 3
    dists = [float(b["distance_km"]) for b in spatial["businesses"]]
    assert dists == sorted(dists), f"Expected SQL Haversine distances sorted ascending, got {dists}"

    st_long_q, body_long_q, _ = _request("/api/businesses.php?q=" + ("x" * 150))
    assert st_long_q == 200, f"Expected bounded 200 truncation for >120-char search query (#218), got {st_long_q}"
    assert json.loads(body_long_q)["status"] == "ok"
    st_long_cat, body_long_cat, _ = _request("/api/categories.php?check_custom=" + ("x" * 150))
    assert st_long_cat == 200
    assert len(json.loads(body_long_cat)["custom_input"]) == 80, "Expected check_custom bounded to 80 chars (#218)"

    st_cons_217, body_cons_217, _ = _request(
        "/api/consent.php",
        method="POST",
        data=json.dumps({"decision": "accepted"}).encode("utf-8"),
        headers={
            "Content-Type": "application/json",
            "Cookie": "bbiz_vid=e2evid2170001",
        },
    )
    assert st_cons_217 == 200, f"Expected 200 from /api/consent.php, got {st_cons_217}: {body_cons_217}"

    st_tm, body_tm, _ = _request(
        "/api/track-metric.php",
        method="POST",
        data=json.dumps({
            "event_type": "search",
            "page_path": "/",
            "meta_label": "Email leak217@example.com call +254722333444",
        }).encode("utf-8"),
        headers={
            "Content-Type": "application/json",
            "Cookie": "bbiz_consent=accepted; bbiz_vid=e2evid2170001",
        },
    )
    assert st_tm == 200, f"Expected 200 from /api/track-metric.php, got {st_tm}: {body_tm}"
    sqlite_env = os.environ.get("DB_SQLITE_PATH", "").strip()
    if sqlite_env:
        db_file = Path(sqlite_env) if os.path.isabs(sqlite_env) else (Path(__file__).resolve().parent.parent / sqlite_env)
        if db_file.is_file():
            with sqlite3.connect(str(db_file)) as conn:
                row_tm = conn.execute(
                    "SELECT meta_label FROM usage_metrics WHERE event_type = 'search' ORDER BY id DESC LIMIT 1"
                ).fetchone()
            assert row_tm is not None
            assert "leak217@example.com" not in (row_tm[0] or "")
            assert "+254722333444" not in (row_tm[0] or "")
            assert "[redacted-email]" in (row_tm[0] or "")

    # 2. R2-MED-02 (#210): Ephemeral 2-hour sessionStorage draft excluding vetting PII, photos & consent state
    ctx_draft = _new_browser_context()
    try:
        pd = ctx_draft.new_page()
        pd.add_init_script(
            "try { localStorage.setItem('bbiz_submit_draft_v1', JSON.stringify({house_name:'Livingstone', school_number:'OLD-99'})); } catch (_) {}"
        )
        pd.goto(f"{BASE_URL}/submit.php", wait_until="networkidle")
        if pd.locator("#toggle-advanced-details").is_visible():
            pd.locator("#toggle-advanced-details").check()
        pd.locator("#school_code").select_option("AHS")
        pd.locator("#house_name").select_option("Livingstone")
        pd.locator("#year_left").fill("2011")
        pd.locator("#school_number").fill("SNO-210-SECRET")
        pd.locator("#biz_name").fill("R2 Ephemeral Draft Venture")
        pd.locator("input[name='age_attestation_18']").check()
        pd.locator("input[name='dpa_consent_directory']").check()
        pd.wait_for_timeout(400)

        storage_state = pd.evaluate(
            """() => ({
                legacy_local: localStorage.getItem('bbiz_submit_draft_v1'),
                v2_local: localStorage.getItem('bbiz_submit_draft_v2'),
                v2_session: sessionStorage.getItem('bbiz_submit_draft_v2')
            })"""
        )
        assert storage_state["legacy_local"] is None
        assert storage_state["v2_local"] is None
        assert storage_state["v2_session"] is not None
        parsed_draft = json.loads(storage_state["v2_session"])
        draft_fields = parsed_draft.get("fields") or {}
        assert draft_fields.get("name") == "R2 Ephemeral Draft Venture"
        for forbidden_draft_key in (
            "house_name",
            "year_left",
            "school_number",
            "business_photos_data_json",
            "age_attestation_18",
            "dpa_consent_directory",
        ):
            assert forbidden_draft_key not in draft_fields, f"Forbidden key {forbidden_draft_key} stored in draft (#210)"

        # Reload in same tab (without re-running legacy init script) -> non-sensitive name restores, vetting PII & consents stay blank/unchecked!
        pd2 = ctx_draft.new_page()
        pd2.goto(f"{BASE_URL}/submit.php", wait_until="networkidle")
        # sessionStorage is tab-scoped, so opening a NEW tab must NOT leak the first tab's draft!
        assert pd2.locator("#biz_name").input_value() == ""
        pd2.close()
    finally:
        ctx_draft.close()

    # 3. R2-MED-01 (#209), R2-MED-07 (#215) & R2-MED-17 (#225):
    #    Authenticated GET-safe claim consent form + Owner JSON data export + account erasure + Admin multi-session revocation
    hmac_secret = os.environ.get("APP_HMAC_SECRET", "").strip()
    if ADMIN_ACCESS_TOKEN and hmac_secret and os.environ.get("SIMULATE_EMAILS", "yes").lower() == "yes":
        all_biz_before = _fetch_api_businesses()
        corp_biz = None
        for b in all_biz_before:
            w = (b.get("website_url") or "").strip()
            em_pub = (b.get("email_public") or "").strip().lower()
            if w and em_pub and int(b["id"]) != int(all_biz_before[0]["id"]):
                host = (urllib.parse.urlparse(w).hostname or "").lower().removeprefix("www.")
                if host and "." in host and host not in ("gmail.com", "yahoo.com", "instagram.com", "facebook.com") and em_pub.endswith("@" + host):
                    corp_biz = b
                    break
        assert corp_biz is not None
        reused_owner_email = (corp_biz.get("email_public") or "").strip().lower()
        reused_owner_pw = "CorpStaff#Pass164"

        ctx_adm1 = _new_browser_context()
        ctx_adm2 = _new_browser_context()
        ctx_own = _new_browser_context()
        try:
            a1 = ctx_adm1.new_page()
            a2 = ctx_adm2.new_page()
            for ap in (a1, a2):
                ap.goto(f"{BASE_URL}/admin/login.php", wait_until="networkidle")
                ap.locator("#admin_token").fill(ADMIN_ACCESS_TOKEN)
                ap.locator("form button[type='submit']").click()
                ap.wait_for_url("**/admin/index.php**", timeout=8000)

            # Curate a disposable listing via Admin Console with required 18+ attestation (#224)
            _, cat_body, _ = _request("/api/categories.php")
            sectors = json.loads(cat_body)["sectors"]
            sec_id = str(sectors[0]["id"])
            spec_id = str(sectors[0]["specialties"][0]["id"])
            ts215 = int(time.time() * 1000) % 1000000
            sole_name = f"E2E DPA215 Claim Venture {ts215}"

            a1.goto(f"{BASE_URL}/admin/add-business.php", wait_until="networkidle")
            a1.locator("input[name='name']").fill(sole_name)
            a1.locator("input[name='tagline']").fill("Disposable venture for R2-MED-01 and R2-MED-07 E2E")
            a1.locator("textarea[name='description']").fill("Testing authenticated claim explicit consent, JSON export, and account erasure.")
            a1.locator("#sector_id").select_option(sec_id)
            a1.locator("#specialty_id").select_option(spec_id)
            a1.locator("input[name='phone_primary']").fill("+254722215215")
            a1.locator("#admin_provenance_basis").select_option("alumni_direct_authorization")
            a1.locator("#admin_provenance_note").fill("Authorized by alumni founder for E2E DPA test")
            a1.get_by_test_id("admin-adult-attestation-checkbox").check()
            a1.locator("form button[type='submit']").click()
            a1.wait_for_url("**/admin/index.php**", timeout=8000)

            sole_row = next((b for b in _fetch_api_businesses() if b["name"] == sole_name), None)
            assert sole_row is not None
            sole_id = int(sole_row["id"])

            # Sign into Owner Portal via password, then visit signed claim invite -> GET MUST NOT auto-redeem (#209)!
            po = ctx_own.new_page()
            po.goto(f"{BASE_URL}/owner/login.php", wait_until="networkidle")
            if po.get_by_test_id("cookie-reject-btn").is_visible():
                po.get_by_test_id("cookie-reject-btn").click()
            po.locator("#owner-email").fill(reused_owner_email)
            po.locator("#owner-password").fill(reused_owner_pw)
            po.locator("form button[type='submit']").first.click()
            po.wait_for_url("**/owner/index.php**", timeout=8000)

            exp = int(time.time()) + 1800
            sig = hmac.new(
                hmac_secret.encode("utf-8"),
                f"claim_invite|{sole_id}|{exp}|{reused_owner_email}".encode("utf-8"),
                hashlib.sha256,
            ).hexdigest()
            inv_url = f"{BASE_URL}/owner/claim.php?biz_id={sole_id}&exp={exp}&em={urllib.parse.quote(reused_owner_email)}&sig={sig}"

            po.goto(inv_url, wait_until="networkidle")
            assert "/owner/claim.php" in po.url, f"R2-MED-01 (#209) regression: GET /owner/claim.php auto-redeemed without consent! URL={po.url}"
            po.get_by_test_id("authenticated-claim-form").wait_for(state="visible", timeout=5000)
            po.get_by_test_id("claim-age-18-checkbox").check()
            po.get_by_test_id("claim-consent-checkbox").check()
            po.get_by_test_id("authenticated-claim-submit").click()
            po.wait_for_url(f"**/owner/edit-business.php?id={sole_id}**", timeout=8000)

            # Download personal data JSON export (#215)
            po.goto(f"{BASE_URL}/owner/index.php", wait_until="networkidle")
            with po.expect_download(timeout=8000) as dl_info:
                po.get_by_test_id("owner-export-data-btn").click()
            dl_path = dl_info.value.path()
            assert dl_path is not None
            exported_json = json.loads(Path(dl_path).read_text(encoding="utf-8"))
            assert exported_json["owner_profile"]["email"] == reused_owner_email
            assert any(b["name"] == sole_name for b in exported_json["linked_businesses"])

            # Permanently erase Owner Account (preserving seeded directory listings) (#215)
            po.get_by_test_id("owner-confirm-delete-email").fill(reused_owner_email)
            po.get_by_test_id("owner-delete-account-btn").click()
            po.wait_for_url("**/owner/login.php?account_erased=1**", timeout=8000)

            # Clean up disposable sole_id via Admin exact-name delete modal
            a1.goto(f"{BASE_URL}/admin/edit-business.php?id={sole_id}", wait_until="networkidle")
            a1.locator("button[data-open-delete-modal='1']").click()
            a1.locator("#btn-delete-step1-yes").click()
            a1.locator("#delete-confirm-name-input").fill(sole_name)
            a1.locator("#btn-delete-final-submit").click()
            a1.wait_for_load_state("networkidle")
            assert all(b["name"] != sole_name for b in _fetch_api_businesses())

            # R2-MED-17 (#225): Clicking Revoke All Admin Sessions on a1 MUST sign out a1 AND invalidate a2 immediately!
            a1.goto(f"{BASE_URL}/admin/index.php", wait_until="networkidle")
            a1.get_by_test_id("admin-revoke-all-sessions-btn").click()
            a1.wait_for_url("**/admin/login.php?revoked_all=1**", timeout=8000)
            a1.get_by_test_id("admin-logout-notice").wait_for(state="visible", timeout=5000)

            resp_a2 = a2.goto(f"{BASE_URL}/admin/index.php", wait_until="networkidle")
            assert resp_a2 is not None and resp_a2.status == 401, (
                f"R2-MED-17 (#225) regression: Admin Browser 2 remained authenticated after Revoke All Admin Sessions (status={resp_a2.status if resp_a2 else None})"
            )
        finally:
            ctx_own.close()
            ctx_adm1.close()
            ctx_adm2.close()


def test_playwright_r3_high_regressions():
    """Browser & HTTP E2E regressions for Pass-3 HIGH (#236, #237, #239, #240)."""
    # 1. H-01 (#236): Invalid X-Admin-Token rejected (401); dedicated ADMIN_ACCESS_TOKEN accepted in testing
    st_bad_hdr, _, _ = _request("/admin/index.php", headers={"X-Admin-Token": "wrong-automation-token-236"})
    assert st_bad_hdr == 401, f"Expected 401 for wrong X-Admin-Token (#236), got {st_bad_hdr}"
    st_good_hdr, _, _ = _request("/admin/index.php", headers={"X-Admin-Token": ADMIN_ACCESS_TOKEN})
    assert st_good_hdr == 200, f"Expected 200 for dedicated ADMIN_ACCESS_TOKEN in testing (#236), got {st_good_hdr}"

    # 2. H-02 (#237): Submitting takedown.php with public email_public (when distinct from owner_email) queues pending_review!
    _, cat_body, _ = _request("/api/categories.php")
    sectors = json.loads(cat_body)["sectors"]
    sec_id = str(sectors[0]["id"])
    spec_id = str(sectors[0]["specialties"][0]["id"])
    ts237 = int(time.time() * 1000) % 1000000
    biz_name_237 = f"E2E R3H02 PublicInbox {ts237}"
    pub_inbox_237 = f"info.{ts237}@publicinbox237.co.ke"

    ctx_adm = _new_browser_context()
    ctx_pub = _new_browser_context()
    try:
        pa = ctx_adm.new_page()
        pa.goto(f"{BASE_URL}/admin/login.php", wait_until="networkidle")
        pa.locator("#admin_token").fill(ADMIN_ACCESS_TOKEN)
        pa.locator("form button[type='submit']").click()
        pa.wait_for_url("**/admin/index.php**", timeout=8000)

        pa.goto(f"{BASE_URL}/admin/add-business.php", wait_until="networkidle")
        pa.locator("input[name='name']").fill(biz_name_237)
        pa.locator("input[name='tagline']").fill("Shared public inbox must not grant auto-quarantine authority")
        pa.locator("textarea[name='description']").fill("Verifying Pass-3 H-02 (#237) takedown ownership boundary in Playwright.")
        pa.locator("#sector_id").select_option(sec_id)
        pa.locator("#specialty_id").select_option(spec_id)
        pa.locator("input[name='phone_primary']").fill("+254722237237")
        pa.locator("input[name='email_public']").fill(pub_inbox_237)
        pa.locator("#admin_provenance_basis").select_option("alumni_direct_authorization")
        pa.locator("#admin_provenance_note").fill("Authorized for E2E R3 H-02 verification")
        pa.get_by_test_id("admin-adult-attestation-checkbox").check()
        pa.locator("form button[type='submit']").click()
        pa.wait_for_url("**/admin/index.php**", timeout=8000)

        row_237 = next((b for b in _fetch_api_businesses() if b["name"] == biz_name_237), None)
        assert row_237 is not None
        id_237 = int(row_237["id"])

        pp = ctx_pub.new_page()
        t0 = time.monotonic()
        pp.goto(f"{BASE_URL}/takedown.php", wait_until="networkidle")
        if pp.get_by_test_id("cookie-reject-btn").is_visible():
            pp.get_by_test_id("cookie-reject-btn").click()
        pp.locator("#business_id").select_option(str(id_237))
        pp.locator("#requester_name").fill("Shared Receptionist Inbox")
        pp.locator("#requester_email").fill(pub_inbox_237)
        pp.locator("#reason").fill("Shared info@ contact testing H-02 boundary — must queue pending_review.")
        elapsed = time.monotonic() - t0
        if elapsed < 4.3:
            time.sleep(4.3 - elapsed)
        pp.get_by_test_id("takedown-submit").click()
        pp.get_by_test_id("takedown-success").wait_for(state="visible", timeout=8000)
        banner_txt = pp.get_by_test_id("takedown-success").inner_text()
        assert "Queued for Priority Admin Review" in banner_txt, (
            f"H-02 (#237) regression: email_public matched designated owner takedown instead of pending_review! Banner={banner_txt}"
        )
        assert id_237 in {int(b["id"]) for b in _fetch_api_businesses()}

        # Clean up disposable listing
        pa.goto(f"{BASE_URL}/admin/edit-business.php?id={id_237}", wait_until="networkidle")
        pa.locator("button[data-open-delete-modal='1']").click()
        pa.locator("#btn-delete-step1-yes").click()
        pa.locator("#delete-confirm-name-input").fill(biz_name_237)
        pa.locator("#btn-delete-final-submit").click()
        pa.wait_for_load_state("networkidle")
        assert all(b["name"] != biz_name_237 for b in _fetch_api_businesses())
    finally:
        ctx_pub.close()
        ctx_adm.close()

def test_playwright_r3_medium_regressions():
    """Browser & HTTP E2E regressions for Pass-3 MEDIUM (#244, #245, #246, #247, #251)."""
    # 1. M-11 (#251): /api/health.php reports schema_ready: True and active schema_version
    st_hlth, body_hlth, _ = _request("/api/health.php?verify_schema=1")
    assert st_hlth == 200, f"Expected 200 from /api/health.php, got {st_hlth}: {body_hlth}"
    hlth_json = json.loads(body_hlth)
    assert hlth_json.get("status") == "ok" and hlth_json.get("schema_ready") is True, hlth_json
    db_php = (Path(__file__).resolve().parent.parent / "src/Config/Database.php").read_text(encoding="utf-8")
    m_ver = re.search(r"SCHEMA_INIT_VERSION\s*=\s*'([^']+)'", db_php)
    expected_schema_ver = m_ver.group(1) if m_ver else "2026-11-v20-pub"
    assert hlth_json.get("schema_version") == expected_schema_ver, hlth_json

    # 2. M-04 (#244) & M-05 (#245): Unconsented metric rejected; consented metric strips query/fragment & enforces non-rolling cookie TTL
    st_uncons, body_uncons, _ = _request(
        "/api/track-metric.php",
        method="POST",
        data=json.dumps({"event_type": "page_view", "page_path": "/privacy.php?secret=1"}).encode("utf-8"),
        headers={"Content-Type": "application/json", "Cookie": "bbiz_consent=accepted; bbiz_vid=unconsentedvid245999"},
    )
    assert st_uncons == 200 and json.loads(body_uncons).get("status") == "ignored_no_consent", body_uncons

    ctx_c = _new_browser_context()
    try:
        pc = ctx_c.new_page()
        pc.goto(f"{BASE_URL}/", wait_until="networkidle")
        with pc.expect_response(lambda r: "/api/consent.php" in r.url and r.status == 200, timeout=5000):
            pc.get_by_test_id("cookie-accept-btn").click()
        pc.wait_for_timeout(300)

        ck1 = {c["name"]: c for c in ctx_c.cookies()}
        assert "bbiz_consent" in ck1 and ck1["bbiz_consent"]["value"] == "accepted"
        exp1 = float(ck1["bbiz_consent"].get("expires", 0))
        vid_browser = ck1["bbiz_vid"]["value"]

        time.sleep(1.2)
        pc.goto(f"{BASE_URL}/privacy.php", wait_until="networkidle")
        ck2 = {c["name"]: c for c in ctx_c.cookies()}
        exp2 = float(ck2["bbiz_consent"].get("expires", 0))
        assert exp2 <= exp1 + 0.5, f"M-05 (#245) regression: consent cookie rolled forward on page load ({exp1} -> {exp2})!"

        # Post a dirty page_path using the consented browser visitor cookie -> query & fragment must be stripped in DB!
        st_dirty, body_dirty, _ = _request(
            "/api/track-metric.php",
            method="POST",
            data=json.dumps({
                "event_type": "route_request",
                "page_path": "/takedown.php?token=topsecret999&email=person@example.com#section",
            }).encode("utf-8"),
            headers={"Content-Type": "application/json", "Cookie": f"bbiz_consent=accepted; bbiz_vid={vid_browser}"},
        )
        assert st_dirty == 200 and json.loads(body_dirty).get("status") == "ok", body_dirty

        sqlite_env = os.environ.get("DB_SQLITE_PATH", "").strip()
        if sqlite_env:
            db_file = Path(sqlite_env) if os.path.isabs(sqlite_env) else (Path(__file__).resolve().parent.parent / sqlite_env)
            if db_file.is_file():
                with sqlite3.connect(str(db_file)) as conn:
                    r_dirty = conn.execute(
                        "SELECT page_path FROM usage_metrics WHERE event_type = 'route_request' ORDER BY id DESC LIMIT 1"
                    ).fetchone()
                assert r_dirty is not None and r_dirty[0] == "/takedown.php", f"M-04 (#244) unsanitized page_path stored: {r_dirty}"

        # Outdated notice_version in localStorage must clear stale consent and re-prompt banner (#245)!
        pc.evaluate(
            """() => {
                const raw = localStorage.getItem('bbiz_cookie_consent_meta');
                const meta = raw ? JSON.parse(raw) : {};
                meta.notice_version = '2026-11-v3';
                localStorage.setItem('bbiz_cookie_consent_meta', JSON.stringify(meta));
            }"""
        )
        pc.reload(wait_until="networkidle")
        pc.get_by_test_id("cookie-banner").wait_for(state="visible", timeout=5000)
    finally:
        ctx_c.close()



def test_playwright_ch1_chunk1_publishing_specialty_finder():
    """Playwright E2E test for Chapter 1 Chunk 1 (#272, #273, #274): Publishing taxonomy & Type-Ahead Specialty Finder."""
    # 1. Verify /api/categories.php exposes the expanded publishing & author coaching specialties
    st_cat, cat_body, _ = _request("/api/categories.php")
    assert st_cat == 200, cat_body
    cat_payload = json.loads(cat_body)
    spec_to_sector = {}
    for sec in cat_payload.get("sectors", []):
        for sp in sec.get("specialties", []):
            spec_to_sector[sp["name"]] = sec["name"]

    assert spec_to_sector.get("Book, Academic & Digital Publishing") == "Creative, Media, Marketing & Events"
    assert spec_to_sector.get("Editorial, Ghostwriting & Author Services") == "Creative, Media, Marketing & Events"
    assert spec_to_sector.get("Podcast, Broadcast & Content Studio") == "Creative, Media, Marketing & Events"
    assert spec_to_sector.get("Author Coaching & Manuscript Advisory") == "Education, Training & Coaching"

    # 2. Verify interactive Type-Ahead Specialty Finder in headless Chromium on /submit.php and /admin/add-business.php
    ctx = _new_browser_context()
    try:
        page = ctx.new_page()
        page.goto(f"{BASE_URL}/submit.php", wait_until="networkidle")
        if page.get_by_test_id("cookie-reject-btn").is_visible():
            page.get_by_test_id("cookie-reject-btn").click()

        finder = page.get_by_test_id("specialty-quick-finder")
        results = page.get_by_test_id("specialty-finder-results")
        status = page.get_by_test_id("specialty-finder-status")

        finder.wait_for(state="visible", timeout=5000)
        finder.fill("publishing")
        results.wait_for(state="visible", timeout=5000)
        res_text = results.inner_text()
        assert "Book, Academic & Digital Publishing" in res_text
        assert "Author Coaching & Manuscript Advisory" in res_text

        # Click 'Author Coaching & Manuscript Advisory' -> must auto-populate Education sector + specialty
        results.locator("button", has_text="Author Coaching & Manuscript Advisory").click()
        assert "Education, Training & Coaching" in page.locator("#sector_id option:checked").inner_text()
        assert "Author Coaching & Manuscript Advisory" in page.locator("#specialty_id option:checked").inner_text()
        assert "Author Coaching & Manuscript Advisory" in status.inner_text()

        # Swahili synonym 'mchapishaji' + keyboard Enter must select Book, Academic & Digital Publishing WITHOUT submitting form
        finder.fill("mchapishaji")
        results.wait_for(state="visible", timeout=5000)
        finder.press("Enter")
        assert "/submit.php" in page.url
        assert "Creative, Media, Marketing & Events" in page.locator("#sector_id option:checked").inner_text()
        assert "Book, Academic & Digital Publishing" in page.locator("#specialty_id option:checked").inner_text()

        # Natural-language first-person sentence (#276): 'I am an arthropod macro photographer'
        finder.fill("I am an arthropod macro photographer")
        results.wait_for(state="visible", timeout=5000)
        nl_res_text = results.inner_text()
        assert "Commercial Photography & Videography" in nl_res_text, nl_res_text
        assert "Visual Arts, Fine Art & Galleries" in nl_res_text, nl_res_text
        results.locator("button", has_text="Commercial Photography & Videography").click()
        assert "Creative, Media, Marketing & Events" in page.locator("#sector_id option:checked").inner_text()
        assert "Commercial Photography & Videography" in page.locator("#specialty_id option:checked").inner_text()

        # Typo-tolerant natural-language query (#276): 'I fix broken refrigerators and washing machines'
        finder.fill("I fix broken refrigerators and washing machines")
        results.wait_for(state="visible", timeout=5000)
        assert "Appliance Repair & Handyman" in results.inner_text()

        # Regulated specialty ('wakili' -> Advocates & Law Firm) must also auto-reveal #regulated-fields-wrap
        finder.fill("wakili")
        results.wait_for(state="visible", timeout=5000)
        results.locator("button", has_text="Advocates & Law Firm").click()
        reg_wrap = page.locator("#regulated-fields-wrap")
        reg_wrap.wait_for(state="visible", timeout=5000)
        assert "LSK" in page.locator("#regulator_name").input_value()

        # Verify Admin Add Business form also renders and operates the Type-Ahead Specialty Finder
        if ADMIN_ACCESS_TOKEN:
            page.goto(f"{BASE_URL}/admin/login.php", wait_until="networkidle")
            page.locator("#admin_token").fill(ADMIN_ACCESS_TOKEN)
            page.locator("form button[type='submit']").click()
            page.wait_for_url("**/admin/index.php**", timeout=8000)

            page.goto(f"{BASE_URL}/admin/add-business.php", wait_until="networkidle")
            adm_finder = page.get_by_test_id("specialty-quick-finder")
            adm_results = page.get_by_test_id("specialty-finder-results")
            adm_finder.fill("proofreading")
            adm_results.wait_for(state="visible", timeout=5000)
            adm_results.locator("button", has_text="Editorial, Ghostwriting & Author Services").click()
            assert "Creative, Media, Marketing & Events" in page.locator("#sector_id option:checked").inner_text()
            assert "Editorial, Ghostwriting & Author Services" in page.locator("#specialty_id option:checked").inner_text()
    finally:
        ctx.close()


def test_playwright_ch1_chunk2_secondary_specialty_and_multi_business_guidance():
    """Playwright E2E test for Chapter 1 Chunk 2 (#278, #279, #280): Secondary Specialty & Multi-Business Guidance."""
    st_cat, cat_body, _ = _request("/api/categories.php")
    assert st_cat == 200, cat_body
    cat_payload = json.loads(cat_body)
    spec_lookup = {}
    for sec in cat_payload.get("sectors", []):
        for sp in sec.get("specialties", []):
            spec_lookup[sp["name"]] = {"sector_id": int(sec["id"]), "specialty_id": int(sp["id"]), "sector_name": sec["name"]}

    pub_info = spec_lookup["Book, Academic & Digital Publishing"]
    saas_info = spec_lookup["Custom Software & Mobile App Dev"]

    ctx = _new_browser_context()
    try:
        page = ctx.new_page()
        page.goto(f"{BASE_URL}/submit.php", wait_until="networkidle")
        if page.get_by_test_id("cookie-reject-btn").is_visible():
            page.get_by_test_id("cookie-reject-btn").click()

        # 1. Expand secondary industry toggle if collapsed (#395)
        if page.locator("#toggle-secondary-sector").is_visible() and not page.locator("#toggle-secondary-sector").is_checked():
            page.locator("#toggle-secondary-sector").check()

        # Verify secondary specialty box and multi-business portfolio guidance note are visible
        sec_box = page.get_by_test_id("secondary-specialty-box")
        guidance_note = page.get_by_test_id("multi-business-guidance-note")
        sec_box.wait_for(state="visible", timeout=5000)
        assert "/owner/index.php" in guidance_note.inner_html()
        assert "same Owner Login Email" in guidance_note.inner_text()

        # 2. Pick unregulated Primary Specialty ('Book, Academic & Digital Publishing') -> regulator stays hidden
        prim_finder = page.get_by_test_id("specialty-quick-finder")
        prim_results = page.get_by_test_id("specialty-finder-results")
        prim_finder.fill("Book, Academic & Digital Publishing")
        prim_results.wait_for(state="visible", timeout=5000)
        prim_results.locator("button", has_text="Book, Academic & Digital Publishing").click()
        assert not page.locator("#regulated-fields-wrap").is_visible()

        # 3. Pick regulated Secondary Specialty ('wakili' -> Advocates & Law Firm) -> regulator box MUST appear dynamically!
        sec_finder = page.get_by_test_id("secondary-specialty-quick-finder")
        sec_results = page.get_by_test_id("secondary-specialty-finder-results")
        sec_finder.fill("We also practice corporate law as wakili")
        sec_results.wait_for(state="visible", timeout=5000)
        sec_results.locator("button", has_text="Advocates & Law Firm").click()
        page.locator("#regulated-fields-wrap").wait_for(state="visible", timeout=5000)
        assert "LSK" in page.locator("#regulator_name").input_value()

        # 4. Clear Secondary Field -> resets secondary dropdowns and hides regulator box since primary is unregulated
        page.get_by_test_id("btn-clear-secondary-specialty").click()
        assert page.locator("#secondary_sector_id").input_value() == ""
        assert not page.locator("#regulated-fields-wrap").is_visible()

        # 5. Admin Direct Add: publish a cross-sector business (Publishing + Software/Mobile Apps) & verify API + card + modal
        if ADMIN_ACCESS_TOKEN:
            page.goto(f"{BASE_URL}/admin/login.php", wait_until="networkidle")
            page.locator("#admin_token").fill(ADMIN_ACCESS_TOKEN)
            page.locator("form button[type='submit']").click()
            page.wait_for_url("**/admin/index.php**", timeout=8000)

            page.goto(f"{BASE_URL}/admin/add-business.php", wait_until="networkidle")
            unique_biz_name = f"Gladys Dual Studio {int(time.time())}"
            page.locator("#name").fill(unique_biz_name)
            page.locator("select[name='school_badge']").select_option("AGHS")
            page.locator("#tagline").fill("Publishing memoirs and building cross-platform mobile apps")
            page.locator("#description").fill("Full-service Kenyan book publishing house and bespoke mobile & web app studio.")

            # Primary via quick finder
            page.get_by_test_id("specialty-quick-finder").fill("Book, Academic & Digital Publishing")
            page.get_by_test_id("specialty-finder-results").wait_for(state="visible", timeout=5000)
            page.get_by_test_id("specialty-finder-results").locator("button", has_text="Book, Academic & Digital Publishing").click()

            # Secondary via natural-language secondary quick finder
            page.get_by_test_id("secondary-specialty-quick-finder").fill("We also build mobile apps and custom SaaS")
            page.get_by_test_id("secondary-specialty-finder-results").wait_for(state="visible", timeout=5000)
            page.get_by_test_id("secondary-specialty-finder-results").locator("button", has_text="Custom Software & Mobile App Dev").click()
            assert page.locator("#secondary_sector_id").input_value() == str(saas_info["sector_id"])
            assert page.locator("#secondary_specialty_id").input_value() == str(saas_info["specialty_id"])

            page.locator("#phone_primary").fill("+254722888279")
            page.locator("#area_neighborhood").fill("Westlands")
            page.locator("select[name='admin_provenance_basis']").select_option("alumni_direct_authorization")
            page.locator("input[name='admin_provenance_note']").fill("Direct founder authorization for Chunk 2 E2E test")
            page.locator("input[name='admin_adult_subject_attested']").check()
            page.locator("form[action='/admin/add-business.php'] button[type='submit']").click()
            page.wait_for_url("**/admin/index.php?added=**", timeout=10000)

            # Verify /api/businesses.php matches BOTH primary (Publishing) AND secondary (Software/SaaS) filters!
            for filt_info in (pub_info, saas_info):
                qs = f"/api/businesses.php?sector_id={filt_info['sector_id']}&specialty_id={filt_info['specialty_id']}&per_page=50"
                st_api, api_body, _ = _request(qs)
                assert st_api == 200, api_body
                items = json.loads(api_body).get("businesses", [])
                matched = [b for b in items if b["name"] == unique_biz_name]
                assert len(matched) == 1, f"Expected {unique_biz_name} under {filt_info}, got {[b['name'] for b in items]}"
                assert matched[0]["secondary_sector_name"] == "Technology, Software & Digital"
                assert matched[0]["secondary_specialty_name"] == "Custom Software & Mobile App Dev"

            # Verify card & detail modal render Secondary Field badge on public directory homepage
            page.goto(f"{BASE_URL}/", wait_until="networkidle")
            search_box = page.get_by_test_id("search-input")
            search_box.fill(unique_biz_name)
            card = page.locator("[data-testid='biz-card']", has_text=unique_biz_name)
            card.wait_for(state="visible", timeout=8000)
            sec_badge_text = card.get_by_test_id("biz-card-secondary-taxonomy").inner_text()
            assert "Technology, Software & Digital" in sec_badge_text and "Custom Software & Mobile App Dev" in sec_badge_text

            card.get_by_test_id("biz-card-title").click()
            page.wait_for_function(
                "() => (document.getElementById('view-biz-detail') && document.getElementById('view-biz-detail').style.display !== 'none') || (document.getElementById('biz-modal-backdrop') && document.getElementById('biz-modal-backdrop').classList.contains('open'))",
                timeout=5000,
            )
    finally:
        ctx.close()



def test_playwright_ch1_chunk3_appointment_booking():
    """Chapter 1 Chunk 3 (#282, #283, #284, #285): External booking URL + UTM attribution, 7-layer built-in booking inquiry, filter pill & zero owner_email leak."""
    ctx = _new_browser_context()
    try:
        page = ctx.new_page()
        page.goto(f"{BASE_URL}/submit.php", wait_until="networkidle")

        # 1. Expand advanced details on /submit.php to access booking configuration box (#390)
        if page.locator("#toggle-advanced-details").is_visible():
            page.locator("#toggle-advanced-details").check()

        booking_box = page.get_by_test_id("booking-config-box")
        booking_box.wait_for(state="visible", timeout=5000)
        booking_chk = page.get_by_test_id("booking-enabled-checkbox")
        booking_url_in = page.get_by_test_id("booking-url-input")
        assert not booking_chk.is_checked()
        booking_url_in.fill("https://calendly.com/busherian-practice/30min")
        assert booking_chk.is_checked(), "Typing a booking_url should automatically check booking_enabled"

        assert ADMIN_ACCESS_TOKEN, "ADMIN_ACCESS_TOKEN required for Chunk 3 E2E"
        _, cat_body, _ = _request("/api/categories.php")
        sectors = json.loads(cat_body)["sectors"]
        sec_id = str(sectors[0]["id"])
        spec_id = str(sectors[0]["specialties"][0]["id"])

        page.goto(f"{BASE_URL}/admin/login.php", wait_until="networkidle")
        page.locator("#admin_token").fill(ADMIN_ACCESS_TOKEN)
        page.locator("form button[type='submit']").click()
        page.wait_for_url("**/admin/index.php**", timeout=8000)

        ts284 = int(time.time() * 1000) % 1000000
        ext_biz_name = f"Calendly Advocates {ts284}"
        builtin_biz_name = f"Direct Consult Studio {ts284}"
        private_owner_email = f"private.founder.{ts284}@directstudio284.co.ke"

        # 2a. Curate Business A: External scheduler URL (Calendly)
        page.goto(f"{BASE_URL}/admin/add-business.php", wait_until="networkidle")
        page.locator("#name").fill(ext_biz_name)
        page.locator("select[name='school_badge']").select_option("AHS")
        page.locator("#tagline").fill("Corporate law consultations via Calendly")
        page.locator("#description").fill("Book a 30-minute legal consultation directly via our external Calendly scheduler.")
        page.locator("#sector_id").select_option(sec_id)
        page.locator("#specialty_id").select_option(spec_id)
        if page.locator("#regulated-fields-wrap").is_visible():
            reg_opts = page.locator("#regulator_name option").all_text_contents()
            if len(reg_opts) > 1:
                page.locator("#regulator_name").select_option(index=1)
        page.locator("#phone_primary").fill("+254722284001")
        page.get_by_test_id("booking-url-input").fill("https://calendly.com/busherian-advocates/consultation")
        page.locator("select[name='admin_provenance_basis']").select_option("alumni_direct_authorization")
        page.locator("input[name='admin_provenance_note']").fill("Authorized for Chunk 3 E2E external booking test")
        page.locator("input[name='admin_adult_subject_attested']").check()
        page.locator("form[action='/admin/add-business.php'] button[type='submit']").click()
        page.wait_for_url("**/admin/index.php?added=**", timeout=10000)

        # 2b. Curate Business B: Built-in appointment booking (no external URL, private owner_email set in admin edit)
        page.goto(f"{BASE_URL}/admin/add-business.php", wait_until="networkidle")
        page.locator("#name").fill(builtin_biz_name)
        page.locator("select[name='school_badge']").select_option("AGHS")
        page.locator("#tagline").fill("Direct appointment requests via WhatsApp & Email")
        page.locator("#description").fill("Request a preferred consultation date and time slot directly from our directory profile.")
        page.locator("#sector_id").select_option(sec_id)
        page.locator("#specialty_id").select_option(spec_id)
        if page.locator("#regulated-fields-wrap").is_visible():
            reg_opts = page.locator("#regulator_name option").all_text_contents()
            if len(reg_opts) > 1:
                page.locator("#regulator_name").select_option(index=1)
        page.locator("#phone_primary").fill("+254722284002")
        page.locator("#whatsapp_number").fill("+254722284002")
        page.get_by_test_id("booking-enabled-checkbox").check()
        page.locator("select[name='admin_provenance_basis']").select_option("alumni_direct_authorization")
        page.locator("input[name='admin_provenance_note']").fill("Authorized for Chunk 3 E2E built-in booking test")
        page.locator("input[name='admin_adult_subject_attested']").check()
        page.locator("form[action='/admin/add-business.php'] button[type='submit']").click()
        page.wait_for_url("**/admin/index.php?added=**", timeout=10000)
        added_builtin_id = int(page.url.split("added=")[1].split("&")[0])

        # Assign private owner_email (leaving email_public blank!) so we verify server-side owner_email routing with ZERO client leak!
        page.goto(f"{BASE_URL}/admin/edit-business.php?id={added_builtin_id}", wait_until="networkidle")
        page.locator("#owner_email").fill(private_owner_email)
        page.get_by_role("button", name="💾 Save Changes").click()
        page.wait_for_load_state("networkidle")

        # 3. Verify /api/businesses.php?bookable=1 returns both bookable listings and NEVER leaks private_owner_email
        st_bk, bk_body, _ = _request("/api/businesses.php?bookable=1&per_page=50")
        assert st_bk == 200, bk_body
        assert private_owner_email not in bk_body, "CRITICAL: private owner_email leaked in /api/businesses.php!"
        bk_items = json.loads(bk_body).get("businesses", [])
        ext_item = next((b for b in bk_items if b["name"] == ext_biz_name), None)
        bi_item = next((b for b in bk_items if b["name"] == builtin_biz_name), None)
        assert ext_item is not None and ext_item["is_bookable"] is True
        assert bi_item is not None and bi_item["is_bookable"] is True and bi_item["has_booking_email"] is True

        # 4. Browse directory in fresh anonymous visitor context -> test Book Appointment filter pill, external CTA & built-in booking drawer
        ctx_vis = _new_browser_context()
        try:
            pv = ctx_vis.new_page()
            pv.goto(f"{BASE_URL}/", wait_until="networkidle")
            if pv.get_by_test_id("cookie-reject-btn").is_visible():
                pv.get_by_test_id("cookie-reject-btn").click()

            # Click 📅 Book Appointment quick filter pill
            pv.get_by_test_id("quick-filter-bookable").click()
            pv.get_by_test_id("search-input").fill(str(ts284))

            ext_card = pv.locator("[data-testid='biz-card']", has_text=ext_biz_name)
            bi_card = pv.locator("[data-testid='biz-card']", has_text=builtin_biz_name)
            ext_card.wait_for(state="visible", timeout=8000)
            bi_card.wait_for(state="visible", timeout=8000)
            assert ext_card.get_by_test_id("biz-card-bookable-badge").is_visible()
            assert bi_card.get_by_test_id("biz-card-bookable-badge").is_visible()

            # 4a. Open External Scheduler modal -> verify UTM-attributed anchor
            ext_card.get_by_test_id("biz-card-title").click()
            ext_cta = pv.get_by_test_id("modal-book-appointment-cta")
            ext_cta.wait_for(state="visible", timeout=5000)
            ext_href = ext_cta.get_attribute("href") or ""
            assert ext_href.startswith("https://calendly.com/busherian-advocates/consultation?")
            assert "utm_source=busherianbiasharas.com" in ext_href
            assert "utm_campaign=appointment_booking" in ext_href
            pv.locator("#btn-close-modal").click()

            # 4b. Open Built-In Booking modal -> open drawer -> fill fields -> wait >= 4.2s time-trap -> submit Email inquiry
            bi_card.get_by_test_id("biz-card-title").click()
            bi_cta = pv.get_by_test_id("modal-book-appointment-cta")
            bi_cta.wait_for(state="visible", timeout=5000)
            drawer_open_ts = time.monotonic()
            bi_cta.click()

            drawer = pv.get_by_test_id("modal-booking-drawer")
            drawer.wait_for(state="visible", timeout=5000)
            assert pv.get_by_test_id("booking-submit-whatsapp-btn").is_visible()
            assert pv.get_by_test_id("booking-submit-email-btn").is_visible()

            pv.get_by_test_id("booking-requester-name").click()
            pv.get_by_test_id("booking-requester-name").type("Grace Muthoni", delay=25)
            pv.get_by_test_id("booking-requester-email").fill(f"grace.{ts284}@visitor-example.co.ke")
            pv.get_by_test_id("booking-requester-phone").fill("+254711284284")
            pv.get_by_test_id("booking-topic").fill("Would like a 30-minute strategy consultation next week.")
            pv.get_by_test_id("booking-age-checkbox").check()
            pv.get_by_test_id("booking-privacy-checkbox").check()

            # Wait until booking form tokens have loaded AND >= 4.3s elapsed since token minting (Layer 2 MIN_FILL_SECONDS = 4)
            pv.wait_for_function(
                "() => { const el = document.querySelector('[data-booking-inquiry-form] input[name=form_sig]'); return Boolean(el && el.value); }",
                timeout=5000,
            )
            remain = 4.4 - (time.monotonic() - drawer_open_ts)
            if remain > 0:
                time.sleep(remain)

            pv.get_by_test_id("booking-submit-email-btn").click()
            status_box = pv.get_by_test_id("booking-drawer-status")
            pv.wait_for_function(
                "() => { const el = document.querySelector('[data-testid=booking-drawer-status]'); return Boolean(el && (el.textContent || '').includes('appointment request has been sent')); }",
                timeout=8000,
            )
            assert private_owner_email not in pv.content(), "CRITICAL: private owner_email leaked in modal DOM!"
        finally:
            ctx_vis.close()
    finally:
        ctx.close()


def test_playwright_ch1_chunk5_installable_pwa():
    """Verify Chunk 5 (#287..#290): Web App Manifest, maskable icon, Service Worker registration, install prompt & offline directory snapshot."""
    # 1. HTTP checks for manifests, maskable 512px PNG, Service Worker script, and X-BBiz-Public-Cacheable header
    st_site, body_site, _ = _request("/site.webmanifest")
    st_man, body_man, _ = _request("/manifest.webmanifest")
    assert st_site == 200 and st_man == 200
    man_site = json.loads(body_site)
    man_pwa = json.loads(body_man)
    assert man_site == man_pwa
    assert man_site["display"] == "standalone"
    assert man_site["start_url"] == "/?source=pwa"
    assert any(i.get("purpose") == "maskable" and i.get("src") == "/assets/img/bb-icon-maskable-512.png" for i in man_site["icons"])

    mask_req_headers = {"User-Agent": "BusherianE2E/1.0"}
    if PREPROD_ACCESS_TOKEN:
        mask_req_headers["X-Preprod-Access"] = PREPROD_ACCESS_TOKEN
    with urllib.request.urlopen(
        urllib.request.Request(f"{BASE_URL}/assets/img/bb-icon-maskable-512.png", headers=mask_req_headers),
        timeout=10,
    ) as mask_resp:
        assert mask_resp.status == 200
        mask_bytes = mask_resp.read()
    assert mask_bytes[:8] == b"\x89PNG\r\n\x1a\n"
    mw, mh = struct.unpack(">II", mask_bytes[16:24])
    assert (mw, mh) == (512, 512)

    st_sw, body_sw, _ = _request("/sw.js")
    assert st_sw == 200 and "bbiz-pwa-v0." in body_sw

    st_home, _, hdrs_home = _request("/")
    assert st_home == 200
    hdrs_lower = {k.lower(): v for k, v in hdrs_home.items()}
    assert hdrs_lower.get("x-bbiz-public-cacheable") == "1"

    ctx = _new_browser_context()
    try:
        page = ctx.new_page()
        page.goto(f"{BASE_URL}/", wait_until="networkidle")
        if page.get_by_test_id("cookie-reject-btn").is_visible():
            page.get_by_test_id("cookie-reject-btn").click()

        # 2. Wait for Service Worker registration & activation, and ensure pre-cache is populated
        sw_script_url = page.evaluate(
            """async () => {
                if (!('serviceWorker' in navigator)) return '';
                const reg = await navigator.serviceWorker.ready;
                return (reg && reg.active && reg.active.scriptURL) ? reg.active.scriptURL : '';
            }"""
        )
        assert sw_script_url.endswith("/sw.js"), f"Expected active /sw.js Service Worker, got {sw_script_url!r}"

        # Wait briefly for async install pre-cache + controller claim, then reload once so page is SW-controlled
        page.reload(wait_until="networkidle")
        has_controller = page.evaluate("() => Boolean(navigator.serviceWorker && navigator.serviceWorker.controller)")
        assert has_controller is True, "Expected navigator.serviceWorker.controller after reload"

        # Verify Cache Storage contains zero owner_email_hints and zero /admin/ entries
        cache_audit = page.evaluate(
            """async () => {
                const keys = await caches.keys();
                const bbizKeys = keys.filter(k => k.startsWith('bbiz-pwa-'));
                let urls = [];
                let leakedOwnerHints = false;
                for (const k of bbizKeys) {
                    const c = await caches.open(k);
                    const reqs = await c.keys();
                    for (const r of reqs) {
                        urls.push(r.url);
                        if (r.url.includes('/api/businesses.php')) {
                            const resp = await c.match(r);
                            const txt = resp ? await resp.text() : '';
                            if (txt.includes('owner_email_hints')) leakedOwnerHints = true;
                        }
                    }
                }
                return { bbizKeys, urls, leakedOwnerHints };
            }"""
        )
        assert len(cache_audit["bbizKeys"]) >= 1
        assert cache_audit["leakedOwnerHints"] is False, "CRITICAL: owner_email_hints found in Service Worker Cache Storage!"
        assert not any("/owner/" in u or "/submit.php" in u or "/takedown.php" in u for u in cache_audit["urls"])

        # 3. Verify smart '📲 Install App' button: strictly hidden on web/desktop, housed in mobile drawer (#418)
        install_btn = page.get_by_test_id("btn-install-app")
        assert not install_btn.is_visible(), "Install App button should not appear in desktop header"
        page.set_viewport_size({"width": 390, "height": 844})
        assert not install_btn.is_visible(), "Install App button should not appear in mobile sticky header"

        # Open mobile drawer to access Install App
        page.get_by_test_id("btn-mobile-menu").click()
        drawer_install_btn = page.get_by_test_id("btn-install-app-drawer")
        drawer_install_btn.wait_for(state="visible", timeout=5000)
        drawer_install_btn.click()

        pwa_modal = page.get_by_test_id("pwa-install-modal")
        pwa_modal.wait_for(state="visible", timeout=5000)
        assert page.get_by_test_id("pwa-guide-ios").is_visible()
        assert page.get_by_test_id("pwa-guide-other").is_visible()
        page.get_by_test_id("btn-close-pwa-modal").click()
        pwa_modal.wait_for(state="hidden", timeout=5000)

        # Dispatch synthetic beforeinstallprompt and confirm clicking drawer install button calls prompt() and hides CTA
        page.evaluate(
            """() => {
                window.__pwaPromptCalled = 0;
                const ev = new Event('beforeinstallprompt', { cancelable: true });
                ev.prompt = async () => { window.__pwaPromptCalled += 1; };
                ev.userChoice = Promise.resolve({ outcome: 'accepted', platform: 'web' });
                window.dispatchEvent(ev);
            }"""
        )
        drawer_install_btn.click()
        page.wait_for_function(
            "() => window.__pwaPromptCalled === 1 && document.getElementById('btn-install-app-drawer').hidden === true",
            timeout=5000,
        )
        page.evaluate("toggleMobileDrawer(false)")
        page.set_viewport_size({"width": 1280, "height": 800})

        # 4. Verify PWA shortcut deep-link (?source=pwa&filter=bookable) activates the Book Appointment pill
        page.goto(f"{BASE_URL}/?source=pwa&filter=bookable", wait_until="networkidle")
        book_pill_cls = page.get_by_test_id("quick-filter-bookable").get_attribute("class") or ""
        assert "active" in book_pill_cls, f"Expected quick-filter-bookable pill to be active on shortcut deep-link, got {book_pill_cls!r}"

        # 5. Offline resilience: switch Chromium context offline, load /?source=pwa, verify cached cards + offline search work!
        ctx.set_offline(True)
        try:
            page.goto(f"{BASE_URL}/?source=pwa", wait_until="domcontentloaded")
            offline_cards = page.get_by_test_id("biz-card")
            offline_cards.first.wait_for(state="visible", timeout=8000)
            first_card_title = (offline_cards.first.get_by_test_id("biz-card-title").text_content() or "").strip()
            assert len(first_card_title) >= 3

            # Search for the first card's title token while completely offline -> offline snapshot filter keeps it visible & shows offline banner
            token = first_card_title.split()[0]
            page.get_by_test_id("search-input").fill(token)
            page.get_by_test_id("pwa-offline-banner").wait_for(state="visible", timeout=5000)
            assert page.get_by_test_id("biz-card").count() >= 1
        finally:
            ctx.set_offline(False)
    finally:
        ctx.close()


def test_playwright_ch1_chunk4_community_charter():
    """Verify Chunk 4 (#298..#300): /charter.php, /submit.php Free-Forever Guarantee callout, and /index.php footer Charter modal."""
    st_ch, body_ch, hdrs_ch = _request("/charter.php")
    assert st_ch == 200
    assert "1. Free-Forever Core Listing Guarantee" in body_ch
    assert "2. Zero Fee on Direct Bookings" in body_ch
    assert "3. Optional Growth Tools" in body_ch
    assert "4. Verification &amp; Privacy Non-Negotiables" in body_ch
    assert "endowment" not in body_ch.lower()
    assert "bursar" not in body_ch.lower()
    assert {k.lower(): v for k, v in hdrs_ch.items()}.get("x-bbiz-public-cacheable") == "1"

    ctx = _new_browser_context()
    try:
        page = ctx.new_page()
        page.goto(f"{BASE_URL}/", wait_until="networkidle")
        if page.get_by_test_id("cookie-reject-btn").is_visible():
            page.get_by_test_id("cookie-reject-btn").click()

        # Verify footer charter strip & interactive modal on homepage
        strip = page.get_by_test_id("footer-charter-strip")
        strip.wait_for(state="visible", timeout=5000)
        page.get_by_test_id("btn-open-charter-modal").click()

        c_modal = page.get_by_test_id("community-charter-modal")
        c_modal.wait_for(state="visible", timeout=5000)
        assert page.get_by_test_id("charter-clause-1").is_visible()
        assert page.get_by_test_id("charter-clause-2").is_visible()
        assert page.get_by_test_id("charter-clause-3").is_visible()
        assert page.get_by_test_id("charter-clause-4").is_visible()
        page.get_by_test_id("btn-close-charter-modal").click()
        c_modal.wait_for(state="hidden", timeout=5000)

        # Verify /submit.php top Free-Forever Core Guarantee callout & navigation to /charter.php
        page.goto(f"{BASE_URL}/submit.php", wait_until="domcontentloaded")
        callout = page.get_by_test_id("submit-charter-callout")
        callout.wait_for(state="visible", timeout=5000)
        assert "100% free forever" in (callout.text_content() or "")
        page.get_by_test_id("submit-charter-link").click()
        page.get_by_test_id("community-charter-article").wait_for(state="visible", timeout=5000)
    finally:
        ctx.close()


def test_playwright_ch3_chunk10_engagement_checkout_recorder():
    """Verify Chunk 10 (#304..#307): cookie-free /api/record-checkout.php modal signal, 24h dedup, bot rejection & zero Set-Cookie."""
    all_biz = _fetch_api_businesses()
    assert len(all_biz) >= 1
    target_id = int(all_biz[0]["id"])

    # 1. Scripted POST without interaction_token must be ignored (recorded=False) and emit zero Set-Cookie headers
    st_bot, body_bot, hdrs_bot = _request(
        "/api/record-checkout.php",
        method="POST",
        data=json.dumps({"business_id": target_id, "signal_type": "whatsapp"}).encode("utf-8"),
        headers={"Content-Type": "application/json"},
    )
    assert st_bot == 200, body_bot
    bot_json = json.loads(body_bot)
    assert bot_json.get("recorded") is False and bot_json.get("reason") == "missing_interaction_proof", bot_json
    assert not any(k.lower() == "set-cookie" for k in hdrs_bot.keys()), f"record-checkout must be 100% cookie-free: {hdrs_bot}"

    # 2. Invalid signal_type returns HTTP 422
    st_bad, _, _ = _request(
        "/api/record-checkout.php",
        method="POST",
        data=json.dumps({
            "business_id": target_id,
            "signal_type": "nonexistent_signal",
            "interaction_token": f"human_verified_{int(time.time() * 1000)}",
        }).encode("utf-8"),
        headers={"Content-Type": "application/json"},
    )
    assert st_bad == 422

    # 3. Direct API contract check with valid human interaction proof -> 1st recorded=True, 2nd deduplicated=True, zero Set-Cookie
    tok_valid = f"human_verified_{int(time.time() * 1000)}"
    st_ok1, body_ok1, hdrs_ok1 = _request(
        "/api/record-checkout.php",
        method="POST",
        data=json.dumps({
            "business_id": target_id,
            "signal_type": "directions",
            "interaction_token": tok_valid,
        }).encode("utf-8"),
        headers={"Content-Type": "application/json", "User-Agent": "Mozilla/5.0 (X11; Linux x86_64) BusherianE2E/1.0"},
    )
    assert st_ok1 == 200, body_ok1
    ok1_json = json.loads(body_ok1)
    assert ok1_json.get("status") == "ok" and ok1_json.get("recorded") is True and ok1_json.get("deduplicated") is False, ok1_json
    assert not any(k.lower() == "set-cookie" for k in hdrs_ok1.keys()), hdrs_ok1

    st_ok2, body_ok2, _ = _request(
        "/api/record-checkout.php",
        method="POST",
        data=json.dumps({
            "business_id": target_id,
            "signal_type": "map_pin",  # same signal_group ('directions_ref') -> must deduplicate within 24h!
            "interaction_token": tok_valid,
        }).encode("utf-8"),
        headers={"Content-Type": "application/json", "User-Agent": "Mozilla/5.0 (X11; Linux x86_64) BusherianE2E/1.0"},
    )
    assert st_ok2 == 200, body_ok2
    ok2_json = json.loads(body_ok2)
    assert ok2_json.get("status") == "ok" and ok2_json.get("recorded") is False and ok2_json.get("deduplicated") is True, ok2_json

    # 4. Real Chromium browser without analytics consent ("Allow only Essential"): clicking a business card
    #    fires cookie-free /api/record-checkout.php with zero tracking/session cookies!
    ctx = _new_browser_context()
    try:
        page = ctx.new_page()
        checkout_hits: list[tuple[int, dict]] = []
        page.on(
            "response",
            lambda r: checkout_hits.append((r.status, dict(r.headers)))
            if "/api/record-checkout.php" in r.url
            else None,
        )

        page.goto(f"{BASE_URL}/", wait_until="domcontentloaded")
        card_title = page.get_by_test_id("biz-card-title").first
        card_title.wait_for(state="visible", timeout=5000)

        if page.get_by_test_id("cookie-reject-btn").is_visible():
            page.get_by_test_id("cookie-reject-btn").click()

        card_title.click()
        page.wait_for_function(
            "() => (document.getElementById('view-biz-detail') && document.getElementById('view-biz-detail').style.display !== 'none') || (document.getElementById('biz-modal-backdrop') && document.getElementById('biz-modal-backdrop').classList.contains('open'))",
            timeout=5000,
        )
        for _ in range(20):
            if len(checkout_hits) >= 1:
                break
            page.wait_for_timeout(100)
        assert len(checkout_hits) >= 1 and checkout_hits[0][0] == 200, checkout_hits
        assert "set-cookie" not in {k.lower() for k in checkout_hits[0][1].keys()}, checkout_hits[0][1]

        # Return to directory view
        if page.locator(".btn-back-nav").is_visible():
            page.locator(".btn-back-nav").first.click()
            page.locator("#view-biz-detail").wait_for(state="hidden", timeout=5000)
        else:
            page.locator("#btn-close-modal").click()
            page.locator("#biz-modal-backdrop").wait_for(state="hidden", timeout=5000)

        # Re-open the exact same card immediately -> fires 200 OK again with zero Set-Cookie
        card_title.click()
        page.wait_for_function(
            "() => (document.getElementById('view-biz-detail') && document.getElementById('view-biz-detail').style.display !== 'none') || (document.getElementById('biz-modal-backdrop') && document.getElementById('biz-modal-backdrop').classList.contains('open'))",
            timeout=5000,
        )
        for _ in range(20):
            if len(checkout_hits) >= 2:
                break
            page.wait_for_timeout(100)
        assert len(checkout_hits) >= 2 and checkout_hits[1][0] == 200, checkout_hits
        assert "set-cookie" not in {k.lower() for k in checkout_hits[1][1].keys()}, checkout_hits[1][1]

        cookies_after = {c["name"] for c in ctx.cookies()}
        assert "bbiz_vid" not in cookies_after, cookies_after
    finally:
        ctx.close()



def test_playwright_ch3_chunk11_default_ranking_sort_modes_and_concierge_hook():
    """Verify Chunk 11 (#309..#311): default engagement ranking promotes referenced Page-2 listing to #1, sort= modes, and concierge_ref hook."""
    dir_ordered = _fetch_api_businesses("sort=directory_number&per_page=100")
    assert len(dir_ordered) >= 3
    promoted_biz = dir_ordered[-1]
    promoted_id = int(promoted_biz["id"])
    promoted_name = promoted_biz["name"]

    # Credit multiple distinct high-intent signals from distinct simulated client UAs/signals so the last listing rises to #1!
    tok = f"human_verified_{int(time.time() * 1000)}"
    for sig, ua in [
        ("whatsapp", "Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148"),
        ("concierge_ref", "Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/537.36"),
        ("directions", "Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15"),
        ("website", "Mozilla/5.0 (X11; Linux x86_64) Chrome/126.0.0.0"),
    ]:
        st_sig, body_sig, _ = _request(
            "/api/record-checkout.php",
            method="POST",
            data=json.dumps({
                "business_id": promoted_id,
                "signal_type": sig,
                "interaction_token": tok,
            }).encode("utf-8"),
            headers={"Content-Type": "application/json", "User-Agent": ua},
        )
        assert st_sig == 200, body_sig

    # 1. Default API (no sort param) must now rank `promoted_id` at #1 and report sort='most_referenced'
    def_payload = _fetch_api_payload("per_page=10")
    assert def_payload.get("sort") == "most_referenced", def_payload
    assert int(def_payload["businesses"][0]["id"]) == promoted_id, def_payload["businesses"][0]
    assert "engagement_score" not in def_payload["businesses"][0]

    # 2. Explicit API sort modes: az & directory_number
    az_list = _fetch_api_businesses("sort=az&per_page=50")
    az_lower = [b["name"].lower() for b in az_list]
    assert az_lower == sorted(az_lower), az_lower

    num_list = _fetch_api_businesses("sort=directory_number&per_page=50")
    nums = [int(b["business_number"]) for b in num_list]
    assert nums == sorted(nums), nums

    # 3. Real Chromium browser verification:
    #    - Homepage SSR + initial render shows `promoted_name` as card #1!
    #    - Clicking a `[data-concierge-biz-id]` recommendation trigger opens the modal & posts `concierge_ref`!
    #    - Visiting `/?biz=<id>&ref=concierge` deep-link opens that business's modal automatically!
    second_biz = dir_ordered[-2]
    second_id = int(second_biz["id"])
    second_name = second_biz["name"]

    ctx = _new_browser_context()
    try:
        page = ctx.new_page()
        concierge_payloads: list[dict] = []
        page.on(
            "request",
            lambda req: concierge_payloads.append(json.loads(req.post_data or "{}"))
            if "/api/record-checkout.php" in req.url and req.method == "POST"
            else None,
        )

        page.goto(f"{BASE_URL}/", wait_until="domcontentloaded")
        if page.get_by_test_id("cookie-reject-btn").is_visible():
            page.get_by_test_id("cookie-reject-btn").click()

        first_rendered_title = page.get_by_test_id("biz-card-title").first.inner_text().strip()
        assert first_rendered_title == promoted_name, f"Expected promoted listing {promoted_name!r} at #1, got {first_rendered_title!r}"

        # Inject a Concierge citation button (`[data-concierge-biz-id]`) for `second_id` (even if off-page) and click it
        page.evaluate(
            """(bid) => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.id = 'e2e-concierge-cite-btn';
                btn.setAttribute('data-concierge-biz-id', String(bid));
                btn.textContent = 'Open Concierge Recommendation';
                document.body.appendChild(btn);
            }""",
            second_id,
        )
        page.locator("#e2e-concierge-cite-btn").click()
        modal_backdrop = page.get_by_test_id("biz-modal-backdrop")
        modal_backdrop.wait_for(state="visible", timeout=5000)
        assert second_name in page.get_by_test_id("biz-modal-content").inner_text()

        for _ in range(20):
            if any(p.get("signal_type") == "concierge_ref" and int(p.get("business_id", 0)) == second_id for p in concierge_payloads):
                break
            page.wait_for_timeout(100)
        assert any(
            p.get("signal_type") == "concierge_ref" and int(p.get("business_id", 0)) == second_id
            for p in concierge_payloads
        ), f"Expected concierge_ref checkout POST for {second_id}, got {concierge_payloads}"

        # Verify `/?sort=directory_number` URL parameter restores classic directory #1 at top
        page.goto(f"{BASE_URL}/?sort=directory_number", wait_until="domcontentloaded")
        page.wait_for_function(
            """(expected) => {
                const el = document.querySelector('[data-testid="biz-card-title"]');
                return Boolean(el && el.textContent && el.textContent.trim() === expected);
            }""",
            arg=dir_ordered[0]["name"],
            timeout=5000,
        )

        # Verify `/?biz=<id>&ref=concierge` deep-link automatically opens modal on arrival
        third_biz = dir_ordered[1]
        page.goto(f"{BASE_URL}/?biz={int(third_biz['id'])}&ref=concierge", wait_until="domcontentloaded")
        modal_backdrop.wait_for(state="visible", timeout=5000)
        assert third_biz["name"] in page.get_by_test_id("biz-modal-content").inner_text()
    finally:
        ctx.close()


def test_playwright_ch3_chunk12_sort_selector_and_momentum_badges():
    """Verify Chunk 12 (#313..#316): sort selector + URL sync, dignified Popular badge, and zero public engagement counters."""
    dir_ordered = _fetch_api_businesses("sort=directory_number&per_page=100")
    assert len(dir_ordered) >= 3
    target = dir_ordered[len(dir_ordered) // 2]
    target_id = int(target["id"])

    tok = f"human_verified_{int(time.time() * 1000)}"
    for ua in (
        "Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148",
        "Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15",
        "Mozilla/5.0 (X11; Linux x86_64) Chrome/126.0.0.0",
    ):
        for sig in ("profile_checkout", "website", "directions", "concierge_ref", "whatsapp"):
            st, body, _ = _request(
                "/api/record-checkout.php",
                method="POST",
                data=json.dumps({"business_id": target_id, "signal_type": sig, "interaction_token": tok}).encode("utf-8"),
                headers={"Content-Type": "application/json", "User-Agent": ua},
            )
            assert st == 200 and json.loads(body).get("status") == "ok", body

    payload = _fetch_api_payload("per_page=100")
    assert payload.get("sort") == "most_referenced"
    rows = payload["businesses"]
    for b in rows:
        assert "engagement_score" not in b and "reference_count_90d" not in b, f"Raw engagement leaked for {b.get('id')}"
        assert b.get("momentum_badge") in (None, "popular", "new"), b.get("momentum_badge")
    tgt_row = next(b for b in rows if int(b["id"]) == target_id)
    assert tgt_row["momentum_badge"] in ("popular", "new"), tgt_row["momentum_badge"]
    assert int(rows[0]["id"]) == target_id, f"Expected heavily referenced {target['name']!r} at #1, got {rows[0]['name']!r}"

    az_first = _fetch_api_businesses("sort=az&per_page=1")[0]["name"]

    def _wait_first_title(page, expected: str):
        page.wait_for_function(
            """(expected) => {
                const el = document.querySelector('[data-testid="biz-card-title"]');
                return Boolean(el && el.textContent && el.textContent.trim() === expected);
            }""",
            arg=expected,
            timeout=6000,
        )

    ctx = _new_browser_context()
    try:
        page = ctx.new_page()
        page.goto(f"{BASE_URL}/", wait_until="domcontentloaded")
        if page.get_by_test_id("cookie-reject-btn").is_visible():
            page.get_by_test_id("cookie-reject-btn").click()

        sort_sel = page.get_by_test_id("sort-select")
        sort_sel.wait_for(state="visible", timeout=5000)
        assert sort_sel.input_value() == "most_referenced"
        _wait_first_title(page, target["name"])

        # Visual badge pills are omitted from cards per clean design, but ranking functionality remains active
        assert page.get_by_test_id("biz-card-popular-badge").count() == 0
        assert page.get_by_test_id("biz-card-new-badge").count() == 0

        html = page.content()
        assert "reference_count_90d" not in html and "engagement_score" not in html

        sort_sel.select_option("az")
        _wait_first_title(page, az_first)
        assert "sort=az" in page.url

        sort_sel.select_option("directory_number")
        _wait_first_title(page, dir_ordered[0]["name"])
        assert "sort=directory_number" in page.url

        sort_sel.select_option("most_referenced")
        _wait_first_title(page, target["name"])
        assert "sort=" not in page.url

        # Deep-linked ?sort=az restores the selector state on load
        page.goto(f"{BASE_URL}/?sort=az", wait_until="domcontentloaded")
        _wait_first_title(page, az_first)
        assert page.get_by_test_id("sort-select").input_value() == "az"
    finally:
        ctx.close()


def test_playwright_ch2_chunk9_biashara_concierge_ui():
    """Chunk 9 (#343, #344, #345, #346): Conversational Advisor UI, DPA modal, starter prompts & cards."""
    ctx = _new_browser_context()
    try:
        page = ctx.new_page()
        page.goto(f"{BASE_URL}/", wait_until="domcontentloaded")
        if page.get_by_test_id("cookie-reject-btn").is_visible():
            page.get_by_test_id("cookie-reject-btn").click()

        toggle_pill = page.get_by_test_id("concierge-toggle-pill")
        toggle_pill.wait_for(state="visible", timeout=5000)

        # 1. First click without consent opens DPA modal
        toggle_pill.click()
        modal = page.get_by_test_id("concierge-consent-modal")
        modal.wait_for(state="visible", timeout=5000)
        assert "Kenya DPA 2019" in modal.inner_text()

        # 2. Both adult attestation and AI processing consent checkboxes start unchecked and must be affirmatively ticked (#536)
        adult_cb = page.get_by_test_id("concierge-adult-attestation")
        proc_cb = page.get_by_test_id("concierge-processing-consent")
        accept_btn = page.get_by_test_id("concierge-consent-accept")
        cancel_btn = page.get_by_test_id("concierge-consent-cancel")
        assert not adult_cb.is_checked(), "Adult attestation checkbox must not be pre-checked"
        assert not proc_cb.is_checked(), "AI processing consent checkbox must not be pre-checked"
        accept_btn.click()
        assert modal.is_visible(), "Modal must stay open if neither consent box is checked"
        # Adult-only rejected
        adult_cb.check()
        accept_btn.click()
        assert modal.is_visible(), "Modal must stay open when AI processing consent is unchecked"
        # Processing-only rejected
        adult_cb.uncheck()
        proc_cb.check()
        accept_btn.click()
        assert modal.is_visible(), "Modal must stay open when adult attestation is unchecked"
        # Cancel resets checkboxes & closes cleanly
        cancel_btn.click()
        modal.wait_for(state="hidden", timeout=5000)
        # Re-open, tick both, accept -> activates advisor
        toggle_pill.click()
        modal.wait_for(state="visible", timeout=5000)
        assert not adult_cb.is_checked() and not proc_cb.is_checked()
        adult_cb.check()
        proc_cb.check()
        accept_btn.click()
        modal.wait_for(state="hidden", timeout=5000)

        panel = page.get_by_test_id("concierge-panel")
        panel.wait_for(state="visible", timeout=5000)
        assert "active" in (toggle_pill.get_attribute("class") or "")

        # 3. Welcome state or starter chips visible
        starter_chips = page.locator(".starter-prompt-chip")
        assert starter_chips.count() >= 3

        # 4. Click a starter chip to trigger concierge query
        first_chip = starter_chips.first
        first_chip.click()

        # 5. Concierge guidance card and results render
        guidance = page.get_by_test_id("concierge-guidance-card")
        guidance.wait_for(state="visible", timeout=12000)
        assert "Biashara Advisor Guidance" in guidance.inner_text()

        # 6. Exit advisor mode -> restores standard directory
        exit_btn = page.get_by_test_id("btn-concierge-exit")
        exit_btn.click()
        panel.wait_for(state="hidden", timeout=5000)
        page.get_by_test_id("biz-card").first.wait_for(state="visible", timeout=5000)

        # 7. Stale notice_version in localStorage forces re-consent instead of bypassing modal (#536)
        page.evaluate(
            "localStorage.setItem('bbiz_concierge_consent', JSON.stringify({granted:true,adult_attested:true,notice_version:'2026-11-v1',consented_at:new Date().toISOString()}))"
        )
        toggle_pill.click()
        modal.wait_for(state="visible", timeout=5000)
        cancel_btn.click()
        modal.wait_for(state="hidden", timeout=5000)
    finally:
        ctx.close()


TESTS = [
    test_health_endpoint,
    test_playwright_pre_consent_network_and_cookie_gate,
    test_playwright_directory_filters_pagination_and_modal,
    test_directory_homepage_and_zero_vetting_exposure,
    test_website_autofill_api_and_ssrf_protection,
    test_privacy_and_dpa_takedown_pages,
    test_playwright_submission_photo_upload_admin_approval_and_outbox_privacy,
    test_adversarial_crit_01_and_crit_02_regressions,
    test_playwright_high_01_02_05_browser_security_regressions,
    test_playwright_med_04_08_09_12_14_15_regressions,
    test_playwright_r2_medium_regressions,
    test_playwright_r3_high_regressions,
    test_playwright_r3_medium_regressions,
    test_playwright_ch1_chunk1_publishing_specialty_finder,
    test_playwright_ch1_chunk2_secondary_specialty_and_multi_business_guidance,
    test_playwright_ch1_chunk3_appointment_booking,
    test_playwright_ch1_chunk5_installable_pwa,
    test_playwright_ch1_chunk4_community_charter,
    test_playwright_ch3_chunk10_engagement_checkout_recorder,
    test_playwright_ch3_chunk11_default_ranking_sort_modes_and_concierge_hook,
    test_playwright_ch3_chunk12_sort_selector_and_momentum_badges,
    test_playwright_ch2_chunk9_biashara_concierge_ui,
]
