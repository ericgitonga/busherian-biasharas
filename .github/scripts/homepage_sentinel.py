#!/usr/bin/env python3
"""Homepage integrity and anti-cloaking sentinel (#563).

Verifies a live Busherian Biasharas deployment using both a standard browser
User-Agent and Googlebot/2.1, plus /sitemap.xml validation:
- Rejects unexpected off-origin or non-HTTPS redirects.
- Rejects leading UTF-8 BOM (even after whitespace), unexpected Content-Encoding,
  undersized/oversized bodies, and malformed/empty sitemaps.
- Parses HTML (case-insensitive, quote-agnostic) to assert root <html lang="en">
  and expected <title> starting with "Busherian Biasharas", rejecting lang="ja"
  and spam markers.
- Retries transient transport errors up to 3 times; fails IMMEDIATELY on any
  positive integrity/cloaking violation so a retry cannot suppress an alert.
"""

from __future__ import annotations

import argparse
import gzip
import hashlib
from html.parser import HTMLParser
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
import zlib

BROWSER_UA = (
    "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 "
    "(KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36"
)
GOOGLEBOT_UA = "Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)"

MAX_BODY_BYTES = 5 * 1024 * 1024
MIN_HOMEPAGE_BYTES = 20000
EXPECTED_TITLE_PREFIX = "busherian biasharas"
SPAM_SITEMAP_MARKERS = ("/goods/", "kalyanelectric", "furinaraw")


class SentinelIntegrityError(ValueError):
    """Positive integrity or cloaking failure (MUST NOT be retried)."""


class _HtmlMetaParser(HTMLParser):
    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.html_lang: str | None = None
        self._in_title = False
        self._title_parts: list[str] = []

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        tag_l = tag.lower()
        if tag_l == "html" and self.html_lang is None:
            for k, v in attrs:
                if k.lower() == "lang" and v is not None:
                    self.html_lang = v.strip().lower()
                    break
        elif tag_l == "title":
            self._in_title = True

    def handle_endtag(self, tag: str) -> None:
        if tag.lower() == "title":
            self._in_title = False

    def handle_data(self, data: str) -> None:
        if self._in_title:
            self._title_parts.append(data)

    @property
    def title(self) -> str:
        return " ".join("".join(self._title_parts).split())


class _StrictRedirectHandler(urllib.request.HTTPRedirectHandler):
    def __init__(self, allowed_host: str, allow_http: bool = False) -> None:
        super().__init__()
        self.allowed_host = allowed_host.lower()
        self.allow_http = allow_http

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        abs_url = urllib.parse.urljoin(req.full_url, newurl)
        parsed = urllib.parse.urlparse(abs_url)
        allowed_schemes = ("https", "http") if self.allow_http else ("https",)
        if parsed.scheme.lower() not in allowed_schemes:
            raise SentinelIntegrityError(f"Unexpected redirect scheme to {abs_url!r}")
        if (parsed.hostname or "").lower() != self.allowed_host:
            raise SentinelIntegrityError(f"Unexpected cross-host redirect to {abs_url!r}")
        return super().redirect_request(req, fp, code, msg, headers, abs_url)


def _decode_body(raw: bytes, content_encoding: str) -> bytes:
    enc = (content_encoding or "").strip().lower()
    if enc in ("", "identity"):
        return raw
    if enc == "gzip":
        try:
            return gzip.decompress(raw)
        except Exception as exc:
            raise SentinelIntegrityError(f"Corrupt gzip payload: {exc}") from exc
    if enc == "deflate":
        try:
            return zlib.decompress(raw)
        except Exception as exc:
            raise SentinelIntegrityError(f"Corrupt deflate payload: {exc}") from exc
    raise SentinelIntegrityError(f"Unsupported Content-Encoding: {enc!r}")


def validate_homepage_payload(raw: bytes, label: str) -> dict[str, object]:
    """Validate homepage HTML bytes; raise SentinelIntegrityError on compromise/defacement."""
    if raw.startswith(b"\xef\xbb\xbf") or raw.lstrip().startswith(b"\xef\xbb\xbf"):
        raise SentinelIntegrityError(f"[{label}] Unexpected UTF-8 BOM (efbbbf) detected")
    if len(raw) < MIN_HOMEPAGE_BYTES:
        raise SentinelIntegrityError(f"[{label}] Homepage response too small ({len(raw)}B < {MIN_HOMEPAGE_BYTES}B)")
    try:
        text = raw.decode("utf-8", errors="strict")
    except UnicodeDecodeError as exc:
        raise SentinelIntegrityError(f"[{label}] Homepage is not valid UTF-8: {exc}") from exc

    parser = _HtmlMetaParser()
    parser.feed(text)
    parser.close()

    lang = parser.html_lang or ""
    if lang.startswith("ja"):
        raise SentinelIntegrityError(f"[{label}] Detected Japanese root lang={lang!r} (possible SEO cloaking)")
    if lang != "en" and not lang.startswith("en-"):
        raise SentinelIntegrityError(f"[{label}] Missing or unexpected root <html lang={lang!r}> (expected 'en')")

    norm_title = parser.title
    if not norm_title.lower().startswith(EXPECTED_TITLE_PREFIX):
        raise SentinelIntegrityError(f"[{label}] Unexpected <title>{norm_title!r}</title>")

    digest = hashlib.sha256(raw).hexdigest()
    return {
        "label": label,
        "bytes": len(raw),
        "sha256": digest,
        "lang": lang,
        "title": norm_title,
    }


def validate_sitemap_payload(raw: bytes, expected_host: str, label: str = "sitemap-googlebot") -> dict[str, object]:
    """Validate /sitemap.xml bytes: fail on spam/empty/malformed XML; allow clean homepage HTML fallback."""
    if raw.startswith(b"\xef\xbb\xbf") or raw.lstrip().startswith(b"\xef\xbb\xbf"):
        raise SentinelIntegrityError(f"[{label}] Unexpected UTF-8 BOM (efbbbf) detected")
    if not raw.strip():
        raise SentinelIntegrityError(f"[{label}] Empty /sitemap.xml response")
    try:
        text = raw.decode("utf-8", errors="strict")
    except UnicodeDecodeError as exc:
        raise SentinelIntegrityError(f"[{label}] /sitemap.xml is not valid UTF-8: {exc}") from exc

    lower_text = text.lower()
    for marker in SPAM_SITEMAP_MARKERS:
        if marker in lower_text:
            raise SentinelIntegrityError(f"[{label}] Detected spam marker {marker!r} in /sitemap.xml")

    stripped = text.lstrip()
    if stripped.lower().startswith("<!doctype html") or stripped.lower().startswith("<html"):
        # Shared-host vhost routes unknown paths to index.php when no physical sitemap.xml exists.
        info = validate_homepage_payload(raw, label=f"{label}-fallback")
        info["mode"] = "html_fallback_absent"
        return info

    try:
        root = ET.fromstring(stripped)
    except ET.ParseError as exc:
        raise SentinelIntegrityError(f"[{label}] Malformed /sitemap.xml: {exc}") from exc

    root_tag = root.tag.rsplit("}", 1)[-1].lower()
    if root_tag not in ("urlset", "sitemapindex"):
        raise SentinelIntegrityError(f"[{label}] Unexpected XML root element <{root_tag}>")

    expected_host_l = expected_host.lower()
    loc_count = 0
    for elem in root.iter():
        if elem.tag.rsplit("}", 1)[-1].lower() == "loc" and elem.text:
            loc_url = elem.text.strip()
            parsed = urllib.parse.urlparse(loc_url)
            if (parsed.hostname or "").lower() != expected_host_l:
                raise SentinelIntegrityError(f"[{label}] Foreign host in sitemap <loc>: {loc_url!r}")
            loc_count += 1
    if loc_count == 0:
        raise SentinelIntegrityError(f"[{label}] Valid XML sitemap contains zero <loc> entries")

    return {
        "label": label,
        "bytes": len(raw),
        "sha256": hashlib.sha256(raw).hexdigest(),
        "mode": "xml",
        "loc_count": loc_count,
    }


def _fetch_url(
    url: str,
    user_agent: str,
    *,
    expected_host: str,
    timeout: float = 20.0,
    allow_http: bool = False,
) -> tuple[int, bytes, str, str]:
    opener = urllib.request.build_opener(_StrictRedirectHandler(expected_host, allow_http=allow_http))
    req = urllib.request.Request(
        url,
        headers={
            "User-Agent": user_agent,
            "Cache-Control": "no-cache",
            "Accept-Encoding": "identity",
        },
    )
    with opener.open(req, timeout=timeout) as resp:
        final_url = resp.geturl()
        parsed_final = urllib.parse.urlparse(final_url)
        allowed_schemes = ("https", "http") if allow_http else ("https",)
        if parsed_final.scheme.lower() not in allowed_schemes or (parsed_final.hostname or "").lower() != expected_host.lower():
            raise SentinelIntegrityError(f"Unexpected final URL after redirects: {final_url!r}")
        if resp.status != 200:
            raise SentinelIntegrityError(f"Unexpected HTTP {resp.status} for {url}")
        raw_chunk = resp.read(MAX_BODY_BYTES + 1)
        if len(raw_chunk) > MAX_BODY_BYTES:
            raise SentinelIntegrityError(f"Response exceeded max allowed size ({MAX_BODY_BYTES}B) for {url}")
        decoded = _decode_body(raw_chunk, resp.headers.get("Content-Encoding", ""))
        cf_cache = resp.headers.get("CF-Cache-Status", "n/a")
        return resp.status, decoded, cf_cache, final_url


def run_checks(base_url: str, *, retries: int = 3, retry_delay: float = 2.0, timeout: float = 20.0, allow_http: bool = False) -> list[dict[str, object]]:
    parsed_base = urllib.parse.urlparse(base_url)
    expected_host = parsed_base.hostname or ""
    if not expected_host:
        raise ValueError(f"Invalid base URL: {base_url!r}")
    root = base_url.rstrip("/")

    targets = [
        (f"{root}/", BROWSER_UA, "homepage-browser", "homepage"),
        (f"{root}/", GOOGLEBOT_UA, "homepage-googlebot", "homepage"),
        (f"{root}/sitemap.xml", GOOGLEBOT_UA, "sitemap-googlebot", "sitemap"),
    ]

    results: list[dict[str, object]] = []
    for url, ua, label, kind in targets:
        last_transient: Exception | None = None
        for attempt in range(1, retries + 1):
            try:
                status, payload, cf_cache, final_url = _fetch_url(
                    url, ua, expected_host=expected_host, timeout=timeout, allow_http=allow_http
                )
            except SentinelIntegrityError:
                raise
            except (urllib.error.URLError, TimeoutError, OSError) as exc:
                last_transient = exc
                if attempt < retries:
                    time.sleep(retry_delay)
                continue
            else:
                if kind == "homepage":
                    info = validate_homepage_payload(payload, label=label)
                else:
                    info = validate_sitemap_payload(payload, expected_host=expected_host, label=label)
                info["status"] = status
                info["cf_cache_status"] = cf_cache
                info["final_url"] = final_url
                info["attempt"] = attempt
                results.append(info)
                break
        else:
            raise RuntimeError(f"[{label}] Transient transport failure after {retries} attempts: {last_transient}")

    return results


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Verify homepage integrity and detect SEO cloaking.")
    parser.add_argument("--base-url", default="https://www.busherianbiasharas.com", help="Canonical site origin URL")
    parser.add_argument("--retries", type=int, default=3, help="Max attempts for transient transport errors")
    parser.add_argument("--timeout", type=float, default=20.0, help="Per-request timeout in seconds")
    args = parser.parse_args(argv)

    try:
        results = run_checks(args.base_url, retries=args.retries, timeout=args.timeout)
    except SentinelIntegrityError as exc:
        print(f"::error::Anti-Cloaking Sentinel INTEGRITY FAILURE: {exc}", file=sys.stderr)
        return 1
    except Exception as exc:
        print(f"::error::Anti-Cloaking Sentinel ERROR: {exc}", file=sys.stderr)
        return 1

    for r in results:
        print(
            f"Sentinel OK [{r['label']}] status={r['status']} bytes={r['bytes']} "
            f"cf_cache={r['cf_cache_status']} sha256={str(r['sha256'])[:16]} "
            f"attempt={r['attempt']}"
            + (f" mode={r['mode']}" if "mode" in r else "")
        )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
