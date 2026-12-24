import importlib.util
import socket
import ssl
import subprocess
import threading
from pathlib import Path
import pytest

ROOT = Path(__file__).resolve().parent.parent


def _load_ftps_deploy_module():
    script_path = ROOT / ".github" / "scripts" / "ftps_deploy.py"
    spec = importlib.util.spec_from_file_location("ftps_deploy", script_path)
    assert spec is not None and spec.loader is not None
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def test_php_unit_suite():
    res = subprocess.run(
        ["php", str(ROOT / "tests" / "run_unit_tests.php")],
        capture_output=True,
        text=True,
        check=False,
    )
    assert res.returncode == 0, f"PHP unit tests failed:\nSTDOUT:\n{res.stdout}\nSTDERR:\n{res.stderr}"
    assert "All " in res.stdout and "passed!" in res.stdout


def test_schema_has_no_vetting_fields_on_businesses_table():
    schema_sql = (ROOT / "src" / "schema.sql").read_text()
    businesses_block = schema_sql.split("CREATE TABLE IF NOT EXISTS businesses")[1].split("CREATE TABLE IF NOT EXISTS business_vetting_queue")[0]
    assert "house_name" not in businesses_block
    assert "year_left" not in businesses_block
    assert "school_number" not in businesses_block
    assert "admission_number" not in schema_sql.lower()


def test_business_ai_index_table_schema():
    schema_sql = (ROOT / "src" / "schema.sql").read_text()
    assert "CREATE TABLE IF NOT EXISTS business_ai_index" in schema_sql
    ai_block = schema_sql.split("CREATE TABLE IF NOT EXISTS business_ai_index")[1].split("ENGINE=InnoDB")[0]
    assert "capability_digest" in ai_block
    assert "keywords_norm" in ai_block
    assert "content_hash" in ai_block
    assert "REFERENCES businesses(id) ON DELETE CASCADE" in ai_block


def test_concierge_retriever_and_need_graph_services():
    need_graph_php = (ROOT / "src" / "Services" / "NeedGraph.php").read_text()
    assert "class NeedGraph" in need_graph_php
    assert "ECOSYSTEM_CLUSTERS" in need_graph_php
    assert "ADJACENCY_MAP" in need_graph_php
    assert "explainAdjacency" in need_graph_php

    retriever_php = (ROOT / "src" / "Services" / "ConciergeRetriever.php").read_text()
    assert "class ConciergeRetriever" in retriever_php
    assert "retrieveCandidates" in retriever_php
    assert "applyPeerFairnessRotation" in retriever_php
    assert "unmet_ecosystem_specialties" in retriever_php


def test_concierge_service_and_query_scrubber():
    scrubber_php = (ROOT / "src" / "Services" / "QueryScrubber.php").read_text()
    assert "class QueryScrubber" in scrubber_php
    assert "EMAIL_PATTERN" in scrubber_php
    assert "PHONE_PATTERN" in scrubber_php
    assert "redacted_types" in scrubber_php

    service_php = (ROOT / "src" / "Services" / "ConciergeService.php").read_text()
    assert "class ConciergeService" in service_php
    assert "callGeminiInference" in service_php
    assert "verifyAndHydrateGrounding" in service_php
    assert "synthesizeLocalSmartMode" in service_php

    api_php = (ROOT / "public" / "api" / "concierge.php").read_text()
    assert "QueryScrubber::scrub" in api_php
    assert "ConciergeRetriever::retrieveCandidates" in api_php
    assert "ConciergeService::synthesizeRecommendations" in api_php
    assert "consent_required" in api_php


def test_zero_external_cdn_links_in_public_pages():
    forbidden_cdns = [
        "fonts.googleapis.com",
        "fonts.gstatic.com",
        "cdn.jsdelivr.net",
        "unpkg.com",
        "cdnjs.cloudflare.com",
        "cdn.tailwindcss.com",
    ]
    for php_file in (ROOT / "public").rglob("*.php"):
        content = php_file.read_text()
        for cdn in forbidden_cdns:
            assert cdn not in content, f"External CDN {cdn} found in {php_file} (violates L2 DPA pre-consent IP leak rule)"


def _generate_self_signed_cert(tmp_path: Path, cn: str, san_dns: str) -> tuple[Path, Path]:
    cert_pem = tmp_path / f"{cn}.crt"
    key_pem = tmp_path / f"{cn}.key"
    subprocess.run(
        [
            "openssl",
            "req",
            "-x509",
            "-newkey",
            "rsa:2048",
            "-nodes",
            "-keyout",
            str(key_pem),
            "-out",
            str(cert_pem),
            "-days",
            "2",
            "-subj",
            f"/CN={cn}",
            "-addext",
            f"subjectAltName=DNS:{san_dns}",
        ],
        check=True,
        capture_output=True,
    )
    return cert_pem, key_pem


class _MockExplicitFtpsServer:
    """Minimal Explicit FTPS server speaking 220 -> AUTH TLS -> 234 -> TLS wrap to test client verification (#170)."""

    def __init__(self, cert_pem: Path, key_pem: Path):
        self.server_ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        self.server_ctx.load_cert_chain(certfile=str(cert_pem), keyfile=str(key_pem))
        self.sock = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        self.sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
        self.sock.bind(("127.0.0.1", 0))
        self.sock.listen(5)
        self.port = self.sock.getsockname()[1]
        self.received_cleartext: list[bytes] = []
        self.received_tls_post_handshake: list[bytes] = []
        self._thread = threading.Thread(target=self._serve_once, daemon=True)

    def start(self):
        self._thread.start()

    def _serve_once(self):
        self.sock.settimeout(5.0)
        try:
            conn, _ = self.sock.accept()
        except OSError:
            return
        with conn:
            conn.settimeout(5.0)
            try:
                conn.sendall(b"220 Mock FTPS Server Ready\r\n")
                line = conn.recv(1024)
                self.received_cleartext.append(line)
                if line.upper().startswith(b"AUTH TLS"):
                    conn.sendall(b"234 Proceed with negotiation\r\n")
                    with self.server_ctx.wrap_socket(conn, server_side=True) as tls_conn:
                        tls_conn.settimeout(2.0)
                        try:
                            post = tls_conn.recv(1024)
                            if post:
                                self.received_tls_post_handshake.append(post)
                        except OSError:
                            pass
            except OSError:
                pass
            finally:
                try:
                    self.sock.close()
                except OSError:
                    pass

    def join(self):
        self._thread.join(timeout=5.0)


def test_ftps_deploy_tls_context_and_path_safety():
    ftps_mod = _load_ftps_deploy_module()
    ctx = ftps_mod.build_verified_tls_context()
    assert ctx.verify_mode == ssl.CERT_REQUIRED
    assert ctx.check_hostname is True
    assert ctx.minimum_version >= ssl.TLSVersion.TLSv1_2

    assert (
        ftps_mod.map_remote_path("public/index.php", "/busherianbiasharas.com/www", "prod")
        == "/busherianbiasharas.com/www/html/index.php"
    )
    assert (
        ftps_mod.map_remote_path("src/bootstrap.php", "/busherianbiasharas.com/www", "prod")
        == "/busherianbiasharas.com/www/src/bootstrap.php"
    )
    assert (
        ftps_mod.map_remote_path("public/index.php", "/busherianbiasharas.com/www", "preprod")
        == "/busherianbiasharas.com/www/html/admin/preprod/index.php"
    )
    assert (
        ftps_mod.map_remote_path("src/bootstrap.php", "/busherianbiasharas.com/www", "preprod")
        == "/busherianbiasharas.com/www/preprod_app/src/bootstrap.php"
    )

    for forbidden in (".env", ".env.production", "storage/busherian_biasharas.sqlite", "public/uploads/a.jpg", "../etc/passwd"):
        with pytest.raises(ValueError):
            ftps_mod.validate_relative_deploy_path(forbidden)

    for wf_name in ("deploy-ftp.yml", "deploy-preview.yml"):
        wf_src = (ROOT / ".github" / "workflows" / wf_name).read_text()
        assert "ftps_deploy.py" in wf_src
        assert "ftplib.FTP_TLS()" not in wf_src


def test_ftps_deploy_aborts_before_login_on_untrusted_or_mismatched_tls_cert(tmp_path: Path):
    ftps_mod = _load_ftps_deploy_module()
    secret_pw = "SuperSecretHostingPass#170"

    # 1. Self-signed untrusted CA certificate MUST abort during AUTH TLS before USER/PASS
    cert_untrusted, key_untrusted = _generate_self_signed_cert(tmp_path, "localhost", "localhost")
    srv1 = _MockExplicitFtpsServer(cert_untrusted, key_untrusted)
    srv1.start()
    with pytest.raises(ssl.SSLError):
        ftps_mod.connect_verified_ftps(
            host="localhost",
            user="deploy_user",
            password=secret_pw,
            port=srv1.port,
            timeout=5,
        )
    srv1.join()
    combined_1 = b"".join(srv1.received_cleartext + srv1.received_tls_post_handshake)
    assert secret_pw.encode("utf-8") not in combined_1
    assert b"PASS " not in combined_1

    # 2. Trusted CA certificate with mismatched hostname MUST abort during AUTH TLS before USER/PASS
    cert_wrong_host, key_wrong_host = _generate_self_signed_cert(
        tmp_path, "wrong-host.example.invalid", "wrong-host.example.invalid"
    )
    srv2 = _MockExplicitFtpsServer(cert_wrong_host, key_wrong_host)
    srv2.start()
    with pytest.raises(ssl.SSLCertVerificationError):
        ftps_mod.connect_verified_ftps(
            host="localhost",
            user="deploy_user",
            password=secret_pw,
            port=srv2.port,
            timeout=5,
            cafile=str(cert_wrong_host),
        )
    srv2.join()
    combined_2 = b"".join(srv2.received_cleartext + srv2.received_tls_post_handshake)
    assert secret_pw.encode("utf-8") not in combined_2
    assert b"PASS " not in combined_2


def test_ftps_deploy_cli_clean_error_and_geny_intermediates_non_root(tmp_path: Path, monkeypatch, capsys):
    ftps_mod = _load_ftps_deploy_module()
    assert ftps_mod.DEFAULT_INTERMEDIATES_PEM.is_file()

    # Verify bundled Let's Encrypt Gen-Y intermediates contain ZERO self-signed root certificates
    pem_text = ftps_mod.DEFAULT_INTERMEDIATES_PEM.read_text(encoding="utf-8")
    import re
    certs = re.findall(r"-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----", pem_text, re.S)
    assert len(certs) >= 6
    for cert_pem in certs:
        res = subprocess.run(
            ["openssl", "x509", "-noout", "-subject", "-issuer"],
            input=cert_pem,
            capture_output=True,
            text=True,
            check=True,
        )
        lines = [ln.strip() for ln in res.stdout.strip().splitlines() if ln.strip()]
        assert len(lines) == 2
        subj = lines[0].removeprefix("subject=")
        iss = lines[1].removeprefix("issuer=")
        assert subj != iss, f"Bundled intermediate must not be a self-signed root: {subj}"

    # Verify main() catches SSL/FTPS failures cleanly without TypeError on ftplib.all_errors (#192)
    cert_untrusted, key_untrusted = _generate_self_signed_cert(tmp_path, "localhost", "localhost")
    srv = _MockExplicitFtpsServer(cert_untrusted, key_untrusted)
    srv.start()

    monkeypatch.chdir(tmp_path)
    staged_file = tmp_path / "VERSION"
    staged_file.write_text("0.14.1\n", encoding="utf-8")
    files_list = tmp_path / "changed.txt"
    files_list.write_text("VERSION\n", encoding="utf-8")

    monkeypatch.setenv("FTP_SERVER", "localhost")
    monkeypatch.setenv("FTP_USERNAME", "deploy_user")
    monkeypatch.setenv("FTP_PASSWORD", "SecretPass#192")
    monkeypatch.setenv("FTP_APP_ROOT", "/busherianbiasharas.com/www")

    rc = ftps_mod.main(["--mode", "prod", "--files-list", str(files_list), "--port", str(srv.port)])
    srv.join()
    captured = capsys.readouterr()
    assert rc == 1
    assert "CRITICAL FTPS DEPLOY ERROR:" in captured.err

    # Verify --tls-servername still rejects certificates whose SAN does not match tls_servername
    cert_shared, key_shared = _generate_self_signed_cert(
        tmp_path, "angryhosting.com", "angryhosting.com"
    )
    srv_mismatch = _MockExplicitFtpsServer(cert_shared, key_shared)
    srv_mismatch.start()
    with pytest.raises(ssl.SSLCertVerificationError):
        ftps_mod.connect_verified_ftps(
            host="127.0.0.1",
            user="deploy_user",
            password="SecretPass#192",
            port=srv_mismatch.port,
            timeout=5,
            cafile=str(cert_shared),
            tls_servername="attacker-host.example.invalid",
        )
    srv_mismatch.join()


def test_ftps_deploy_atomic_staging_manifest_and_deleted_files(tmp_path: Path, monkeypatch):
    ftps_mod = _load_ftps_deploy_module()
    import ftplib
    import json

    # 1. Protected paths MUST be blocked from deletion even if passed to validate_deletable_deploy_path
    for protected_rel in [".env", ".env.production", "storage/app.sqlite", "public/uploads/photo.jpg", "public/uploads/.htaccess"]:
        with pytest.raises(ValueError):
            ftps_mod.validate_deletable_deploy_path(protected_rel)
    assert ftps_mod.validate_deletable_deploy_path("public/retired-endpoint.php") == "public/retired-endpoint.php"

    # 2. Mock VerifiedFTPTLS session verifying STOR .bbiz_stage_* -> SIZE -> RNFR/RNTO + retired file deletion + .deploy_manifest.json
    class _FakeFtpClient:
        def __init__(self, fail_size_mismatch: bool = False):
            self.cwd_dir = "/"
            self.files: dict[str, bytes] = {
                "/busherianbiasharas.com/www/html/index.php": b"OLD_LIVE_INDEX",
                "/busherianbiasharas.com/www/html/old-legacy.php": b"LEGACY_TO_DELETE",
            }
            self.dirs: set[str] = {"/", "/busherianbiasharas.com", "/busherianbiasharas.com/www", "/busherianbiasharas.com/www/html"}
            self.ops: list[tuple[str, str]] = []
            self.fail_size_mismatch = fail_size_mismatch

        def voidcmd(self, cmd: str) -> str:
            self.ops.append(("VOID", cmd))
            return "200 OK"

        def cwd(self, d: str) -> None:
            if d not in self.dirs:
                raise ftplib.error_perm("550 Directory not found")
            self.cwd_dir = d

        def mkd(self, d: str) -> str:
            self.dirs.add(d)
            return d

        def storbinary(self, cmd: str, fp) -> str:
            assert cmd.startswith("STOR ")
            fname = cmd[5:]
            assert fname.startswith(".bbiz_stage_"), f"Direct non-staged overwrite attempted: {fname}"
            full = f"{self.cwd_dir.rstrip('/')}/{fname}"
            self.files[full] = fp.read()
            self.ops.append(("STOR", full))
            return "226 Transfer complete"

        def size(self, fname: str) -> int:
            full = f"{self.cwd_dir.rstrip('/')}/{fname}"
            actual = len(self.files[full])
            return actual - 1 if self.fail_size_mismatch else actual

        def rename(self, src_name: str, dst_name: str) -> str:
            src_full = f"{self.cwd_dir.rstrip('/')}/{src_name}"
            dst_full = f"{self.cwd_dir.rstrip('/')}/{dst_name}"
            self.files[dst_full] = self.files.pop(src_full)
            self.ops.append(("RENAME", f"{src_full} -> {dst_full}"))
            return "250 Renamed"

        def delete(self, path_or_name: str) -> str:
            full = path_or_name if path_or_name.startswith("/") else f"{self.cwd_dir.rstrip('/')}/{path_or_name}"
            if full not in self.files:
                raise ftplib.error_perm("550 No such file")
            del self.files[full]
            self.ops.append(("DELE", full))
            return "250 Deleted"

        def quit(self) -> str:
            return "221 Goodbye"

        def close(self) -> None:
            pass

    local_index = tmp_path / "index.php"
    local_index.write_bytes(b"<?php echo 'NEW_ATOMIC_V15';\n")

    # 2a. Size mismatch during upload MUST delete staged temp file and leave live index.php untouched!
    bad_ftp = _FakeFtpClient(fail_size_mismatch=True)
    monkeypatch.setattr(ftps_mod, "connect_verified_ftps", lambda *a, **kw: bad_ftp)
    with pytest.raises(ValueError, match="size mismatch"):
        ftps_mod.deploy_items(
            [(local_index, "public/index.php")],
            host="ftp.example.test",
            user="u",
            password="p",
            app_root="/busherianbiasharas.com/www",
            mode="prod",
            release_sha="deadbeef181",
        )
    assert bad_ftp.files["/busherianbiasharas.com/www/html/index.php"] == b"OLD_LIVE_INDEX"
    assert not any(".bbiz_stage_" in k for k in bad_ftp.files)

    # 2b. Healthy atomic promotion + retired file deletion (including idempotent missing file) + .deploy_manifest.json
    good_ftp = _FakeFtpClient(fail_size_mismatch=False)
    monkeypatch.setattr(ftps_mod, "connect_verified_ftps", lambda *a, **kw: good_ftp)
    promoted = ftps_mod.deploy_items(
        [(local_index, "public/index.php")],
        deleted_rel_paths=["public/old-legacy.php", "public/already-gone.php"],
        host="ftp.example.test",
        user="u",
        password="p",
        app_root="/busherianbiasharas.com/www",
        mode="prod",
        release_sha="cafebabe181",
    )
    assert promoted == 1
    assert good_ftp.files["/busherianbiasharas.com/www/html/index.php"] == b"<?php echo 'NEW_ATOMIC_V15';\n"
    assert "/busherianbiasharas.com/www/html/old-legacy.php" not in good_ftp.files
    manifest_bytes = good_ftp.files.get("/busherianbiasharas.com/www/.deploy_manifest.json")
    assert manifest_bytes is not None
    manifest = json.loads(manifest_bytes.decode("utf-8"))
    assert manifest["release_sha"] == "cafebabe181"
    assert manifest["uploaded_count"] == 1
    assert manifest["deleted_count"] == 1



def test_ftps_deploy_two_phase_staging_rename_retire_and_strict_size(tmp_path: Path, monkeypatch):
    """R2-MED-11 (#219): Whole-release 2-phase staging, .maintenance_deploy.json gate, R* rename retirement, and strict SIZE check."""
    ftps_mod = _load_ftps_deploy_module()
    import ftplib

    # 1. git diff -M --name-status parser retires both D and R* source paths while ignoring uploads/
    diff_sample = (
        "M\tpublic/index.php\n"
        "D\tpublic/legacy-old.php\n"
        "R100\tpublic/old-handler.php\tpublic/new-handler.php\n"
        "R092\tpublic/uploads/biz1/a.jpg\tpublic/uploads/biz1/b.jpg\n"
    )
    retired = ftps_mod.extract_retired_paths_from_name_status(diff_sample)
    assert retired == ["public/legacy-old.php", "public/old-handler.php"]

    # 2. Multi-file Phase 1 failure on file #2 MUST leave live file #1 untouched and remove file #1's .bbiz_stage_*
    class _PhaseFtpClient:
        def __init__(self, fail_second_size: bool = False, size_unsupported: bool = False):
            self.cwd_dir = "/"
            self.files: dict[str, bytes] = {
                "/busherianbiasharas.com/www/html/first.php": b"LIVE_FIRST_V1",
                "/busherianbiasharas.com/www/html/second.php": b"LIVE_SECOND_V1",
            }
            self.dirs: set[str] = {
                "/",
                "/busherianbiasharas.com",
                "/busherianbiasharas.com/www",
                "/busherianbiasharas.com/www/html",
            }
            self.saw_maintenance_gate = False
            self.fail_second_size = fail_second_size
            self.size_unsupported = size_unsupported

        def voidcmd(self, cmd: str) -> str:
            return "200 OK"

        def cwd(self, d: str) -> None:
            if d not in self.dirs:
                raise ftplib.error_perm("550 Directory not found")
            self.cwd_dir = d

        def mkd(self, d: str) -> str:
            self.dirs.add(d)
            return d

        def storbinary(self, cmd: str, fp) -> str:
            fname = cmd[5:]
            full = f"{self.cwd_dir.rstrip('/')}/{fname}"
            self.files[full] = fp.read()
            return "226 OK"

        def size(self, fname: str) -> int:
            if self.size_unsupported:
                raise ftplib.error_perm("502 Command SIZE not implemented")
            full = f"{self.cwd_dir.rstrip('/')}/{fname}"
            actual = len(self.files[full])
            if self.fail_second_size and fname.endswith("_second.php"):
                return actual + 99
            return actual

        def rename(self, src_name: str, dst_name: str) -> str:
            src_full = f"{self.cwd_dir.rstrip('/')}/{src_name}"
            dst_full = f"{self.cwd_dir.rstrip('/')}/{dst_name}"
            if src_full not in self.files:
                raise ftplib.error_perm("550 Missing source")
            if dst_name == ".maintenance_deploy.json":
                self.saw_maintenance_gate = True
            self.files[dst_full] = self.files.pop(src_full)
            return "250 Renamed"

        def delete(self, path_or_name: str) -> str:
            full = path_or_name if path_or_name.startswith("/") else f"{self.cwd_dir.rstrip('/')}/{path_or_name}"
            if full not in self.files:
                raise ftplib.error_perm("550 No such file")
            del self.files[full]
            return "250 Deleted"

        def quit(self) -> str:
            return "221 Bye"

        def close(self) -> None:
            pass

    f1 = tmp_path / "first.php"
    f2 = tmp_path / "second.php"
    f1.write_bytes(b"<?php echo 'FIRST_V2';\n")
    f2.write_bytes(b"<?php echo 'SECOND_V2';\n")

    ftp_phase1_fail = _PhaseFtpClient(fail_second_size=True)
    monkeypatch.setattr(ftps_mod, "connect_verified_ftps", lambda *a, **kw: ftp_phase1_fail)
    with pytest.raises(ValueError, match="size mismatch"):
        ftps_mod.deploy_items(
            [(f1, "public/first.php"), (f2, "public/second.php")],
            host="ftp.example.test",
            user="u",
            password="p",
            app_root="/busherianbiasharas.com/www",
            mode="prod",
            release_sha="sha219fail",
        )
    assert ftp_phase1_fail.files["/busherianbiasharas.com/www/html/first.php"] == b"LIVE_FIRST_V1"
    assert ftp_phase1_fail.files["/busherianbiasharas.com/www/html/second.php"] == b"LIVE_SECOND_V1"
    assert not any(".bbiz_stage_" in k for k in ftp_phase1_fail.files)

    # 3. Unverified SIZE (502) refuses promotion by default, and succeeds only with allow_unverified_size=True
    ftp_nosize_strict = _PhaseFtpClient(size_unsupported=True)
    monkeypatch.setattr(ftps_mod, "connect_verified_ftps", lambda *a, **kw: ftp_nosize_strict)
    with pytest.raises(ValueError, match="refusing unverified promotion"):
        ftps_mod.deploy_items(
            [(f1, "public/first.php")],
            host="ftp.example.test",
            user="u",
            password="p",
            app_root="/busherianbiasharas.com/www",
            mode="prod",
            release_sha="sha219strict",
        )

    ftp_good = _PhaseFtpClient(size_unsupported=True)
    monkeypatch.setattr(ftps_mod, "connect_verified_ftps", lambda *a, **kw: ftp_good)
    count = ftps_mod.deploy_items(
        [(f1, "public/first.php"), (f2, "public/second.php")],
        host="ftp.example.test",
        user="u",
        password="p",
        app_root="/busherianbiasharas.com/www",
        mode="prod",
        release_sha="sha219ok",
        allow_unverified_size=True,
    )
    assert count == 2
    assert ftp_good.saw_maintenance_gate is True
    assert "/busherianbiasharas.com/www/.maintenance_deploy.json" not in ftp_good.files
    assert not any(".bbiz_prev_" in k for k in ftp_good.files)


def test_ftps_deploy_mid_promotion_failure_restores_backup_and_rollback_failure_keeps_gate(tmp_path: Path, monkeypatch):
    """R3-HIGH-03 (#238): Failure on stg->dst AFTER dst->backup restores live dst, and failed rollback retains locked maintenance gate."""
    ftps_mod = _load_ftps_deploy_module()
    import ftplib
    import json

    class _FaultInjectFtpClient:
        def __init__(self, fail_promote_target: str | None = None, fail_rollback_restore: bool = False):
            self.cwd_dir = "/"
            self.files: dict[str, bytes] = {
                "/busherianbiasharas.com/www/html/index.php": b"LIVE_INDEX_ORIGINAL",
                "/busherianbiasharas.com/www/html/submit.php": b"LIVE_SUBMIT_ORIGINAL",
            }
            self.dirs: set[str] = {
                "/",
                "/busherianbiasharas.com",
                "/busherianbiasharas.com/www",
                "/busherianbiasharas.com/www/html",
            }
            self.fail_promote_target = fail_promote_target
            self.fail_rollback_restore = fail_rollback_restore

        def voidcmd(self, cmd: str) -> str:
            return "200 OK"

        def cwd(self, d: str) -> None:
            if d not in self.dirs:
                raise ftplib.error_perm("550 Directory not found")
            self.cwd_dir = d

        def mkd(self, d: str) -> str:
            self.dirs.add(d)
            return d

        def storbinary(self, cmd: str, fp) -> str:
            fname = cmd[5:]
            full = f"{self.cwd_dir.rstrip('/')}/{fname}"
            self.files[full] = fp.read()
            return "226 OK"

        def size(self, fname: str) -> int:
            full = f"{self.cwd_dir.rstrip('/')}/{fname}"
            return len(self.files[full])

        def rename(self, src_name: str, dst_name: str) -> str:
            # Simulate failure right AFTER dst->.bbiz_prev_* succeeded, when promoting .bbiz_stage_* -> dst_name!
            if (
                self.fail_promote_target is not None
                and src_name.startswith(".bbiz_stage_")
                and dst_name == self.fail_promote_target
            ):
                raise ftplib.error_temp("451 Simulated mid-promotion drop after backup rename")
            # Simulate catastrophic rollback failure when restoring .bbiz_prev_* -> dst_name
            if self.fail_rollback_restore and src_name.startswith(".bbiz_prev_"):
                raise ftplib.error_temp("451 Simulated rollback restore failure")

            src_full = f"{self.cwd_dir.rstrip('/')}/{src_name}"
            dst_full = f"{self.cwd_dir.rstrip('/')}/{dst_name}"
            if src_full not in self.files:
                raise ftplib.error_perm("550 Missing source")
            self.files[dst_full] = self.files.pop(src_full)
            return "250 Renamed"

        def delete(self, path_or_name: str) -> str:
            full = path_or_name if path_or_name.startswith("/") else f"{self.cwd_dir.rstrip('/')}/{path_or_name}"
            if full not in self.files:
                raise ftplib.error_perm("550 No such file")
            del self.files[full]
            return "250 Deleted"

        def quit(self) -> str:
            return "221 Bye"

        def close(self) -> None:
            pass

    f_idx = tmp_path / "index.php"
    f_sub = tmp_path / "submit.php"
    f_idx.write_bytes(b"<?php echo 'INDEX_NEW_V18';\n")
    f_sub.write_bytes(b"<?php echo 'SUBMIT_NEW_V18';\n")

    # Case A: index.php promotes, then submit.php fails AFTER submit.php -> .bbiz_prev_* succeeded.
    # BOTH index.php AND submit.php MUST be restored to original bytes, with zero leftover .bbiz_prev_* or .bbiz_stage_*!
    ftp_recover = _FaultInjectFtpClient(fail_promote_target="submit.php", fail_rollback_restore=False)
    monkeypatch.setattr(ftps_mod, "connect_verified_ftps", lambda *a, **kw: ftp_recover)
    with pytest.raises(ftplib.error_temp, match="mid-promotion drop"):
        ftps_mod.deploy_items(
            [(f_idx, "public/index.php"), (f_sub, "public/submit.php")],
            host="ftp.example.test",
            user="u",
            password="p",
            app_root="/busherianbiasharas.com/www",
            mode="prod",
            release_sha="sha238recover",
        )
    assert ftp_recover.files.get("/busherianbiasharas.com/www/html/index.php") == b"LIVE_INDEX_ORIGINAL"
    assert ftp_recover.files.get("/busherianbiasharas.com/www/html/submit.php") == b"LIVE_SUBMIT_ORIGINAL"
    assert not any(".bbiz_prev_" in k or ".bbiz_stage_" in k for k in ftp_recover.files)
    assert "/busherianbiasharas.com/www/.maintenance_deploy.json" not in ftp_recover.files

    # Case B: Rollback itself fails -> .maintenance_deploy.json MUST be retained with rollback_failed=True!
    ftp_unrecov = _FaultInjectFtpClient(fail_promote_target="submit.php", fail_rollback_restore=True)
    monkeypatch.setattr(ftps_mod, "connect_verified_ftps", lambda *a, **kw: ftp_unrecov)
    with pytest.raises(ftplib.error_temp, match="mid-promotion drop"):
        ftps_mod.deploy_items(
            [(f_idx, "public/index.php"), (f_sub, "public/submit.php")],
            host="ftp.example.test",
            user="u",
            password="p",
            app_root="/busherianbiasharas.com/www",
            mode="prod",
            release_sha="sha238wedged",
        )
    gate_raw = ftp_unrecov.files.get("/busherianbiasharas.com/www/.maintenance_deploy.json")
    assert gate_raw is not None, "Maintenance gate must remain active when rollback restoration fails"
    gate_obj = json.loads(gate_raw.decode("utf-8"))
    assert gate_obj.get("rollback_failed") is True


def test_concierge_ui_and_two_tier_components():
    """Chunk 9 (#343, #344, #345, #346): Verify Concierge UI elements, DPA transparency and CSS."""
    repo_root = Path(__file__).resolve().parent.parent
    index_html = (repo_root / "public" / "index.php").read_text(encoding="utf-8")
    dir_js = (repo_root / "public" / "assets" / "js" / "directory.js").read_text(encoding="utf-8")
    app_css = (repo_root / "public" / "assets" / "css" / "app.css").read_text(encoding="utf-8")

    # 1. Toggle & DPA Modal
    assert "btn-concierge-toggle" in index_html
    assert "concierge-toggle-pill" in index_html
    assert "concierge-consent-modal" in index_html
    assert "btn-concierge-consent-accept" in index_html
    assert "btn-concierge-consent-cancel" in index_html
    assert "starter-prompt-chip" in index_html

    # 2. Directory JS Two-Tier & Unmet Needs
    assert "renderConciergeResults" in dir_js
    assert "runConciergeSearch" in dir_js
    assert "concierge-tier-direct-header" in dir_js
    assert "concierge-tier-ecosystem-header" in dir_js
    assert "badge-underlying-need" in dir_js
    assert "concierge-unmet-card" in dir_js
    assert "btn-whatsapp-invite" in dir_js

    # 3. CSS styling
    assert ".pill-concierge-toggle" in app_css
    assert ".concierge-loading" in app_css
    assert ".biz-card-ecosystem" in app_css
    assert ".btn-whatsapp-invite" in app_css



def test_webcron_endpoint_and_scheduled_workflow_integrity():
    """Verify /api/cron.php exists and .github/workflows/scheduled-cron.yml has valid structure (#458)."""
    repo_root = Path(__file__).resolve().parent.parent
    cron_api = repo_root / "public" / "api" / "cron.php"
    cron_workflow = repo_root / ".github" / "workflows" / "scheduled-cron.yml"

    assert cron_api.is_file(), "public/api/cron.php must exist"
    assert cron_workflow.is_file(), ".github/workflows/scheduled-cron.yml must exist"

    api_content = cron_api.read_text(encoding="utf-8")
    assert "bbiz_send_security_headers" in api_content
    assert "bbiz_acquire_cli_worker_lock" in api_content
    assert "enforceRetentionCeilings" in api_content
    assert "recordCronHeartbeat" in api_content
    assert "processRetryQueue" in api_content
    assert "drainDurableMediaDeletions" in api_content
    assert "CRON_SECRET" in api_content

    workflow_content = cron_workflow.read_text(encoding="utf-8")
    assert "schedule:" in workflow_content
    assert "cron:" in workflow_content
    assert "CRON_SECRET" in workflow_content
    assert "/api/cron.php" in workflow_content


def test_concierge_uses_header_api_key_and_workflows_valid_yaml():
    """Africa x AI P0 (#556, #557): Gemini API key sent via header and all workflow YAML clean."""
    import re
    import yaml

    service_php = (ROOT / "src" / "Services" / "ConciergeService.php").read_text(encoding="utf-8")
    assert not re.search(r"generativelanguage\.googleapis\.com[^\n]*[?&]key=", service_php), (
        "ConciergeService.php must not pass Gemini API key in URL query string"
    )
    assert "x-goog-api-key:" in service_php, "ConciergeService.php must send x-goog-api-key header"

    wf_dir = ROOT / ".github" / "workflows"
    for wf in sorted(wf_dir.glob("*.yml")):
        parsed = yaml.safe_load(wf.read_text(encoding="utf-8"))
        assert isinstance(parsed, dict), f"Workflow {wf.name} did not parse to a mapping"

    preprod_src = (wf_dir / "deploy-preprod.yml").read_text(encoding="utf-8")
    assert "ftps_deploy.py" not in preprod_src, "Retired deploy-preprod.yml must not invoke ftps_deploy.py"


def test_assets_htaccess_blocks_script_execution_without_blocking_static_assets():
    """Security Hardening (#562): raw Apache FilesMatch regex blocks scripts case-insensitively and compound ext."""
    import re

    for rel, extra_blocked, must_allow in [
        (
            "public/assets/.htaccess",
            (),
            ("app.css", "directory.js", "logo.svg", "photo.webp", "icon.png", "pic.jpg", "font.woff2", "index.html"),
        ),
        (
            "public/uploads/.htaccess",
            ("evil.SVG", "x.html.jpg", "x.Js"),
            ("photo.webp", "pic.jpg", "pic.JPG", "logo.png"),
        ),
    ]:
        htaccess = ROOT / rel
        assert htaccess.is_file(), f"{rel} must exist"
        content = htaccess.read_text(encoding="utf-8")
        assert "Options -Indexes" in content
        assert "php_flag engine off" in content
        assert "Require all denied" in content
        m = re.search(r'<FilesMatch\s+"([^"]+)"', content)
        assert m is not None, f"FilesMatch rule missing in {rel}"
        # Compile WITHOUT re.IGNORECASE so the deployed Apache regex itself proves case-insensitivity!
        pattern = re.compile(m.group(1))
        blocked_cases = (
            "shell.php",
            "shell.PHP",
            "drop.PhAr",
            "backdoor.phtml",
            "x.php3",
            "x.php6",
            "x.php8",
            "shell.php.jpg",
            "run.SH",
            "a.cgi",
            "b.PY",
            ".user.ini",
            ".htaccess",
        ) + extra_blocked
        for blocked in blocked_cases:
            assert pattern.search(blocked), f"Expected {blocked} to be blocked by RAW regex in {rel}"
        for allowed in must_allow:
            assert not pattern.search(allowed), f"Static asset {allowed} must NOT be blocked by {rel}"


def test_deploy_and_cron_workflows_enforce_homepage_anticloaking_sentinel(monkeypatch):
    """Security Hardening (#563): independent sentinel job + behavioral validation of homepage_sentinel.py."""
    import importlib.util
    import urllib.error
    import yaml

    wf_dir = ROOT / ".github" / "workflows"
    deploy_wf = yaml.safe_load((wf_dir / "deploy-ftp.yml").read_text(encoding="utf-8"))
    cron_wf = yaml.safe_load((wf_dir / "scheduled-cron.yml").read_text(encoding="utf-8"))
    assert isinstance(deploy_wf, dict) and isinstance(cron_wf, dict)
    assert "homepage_sentinel.py" in (wf_dir / "deploy-ftp.yml").read_text(encoding="utf-8")
    # Independent job requirement: homepage-sentinel must NOT depend on trigger-cron!
    assert "homepage-sentinel" in cron_wf["jobs"], "scheduled-cron.yml must define independent homepage-sentinel job"
    assert "needs" not in cron_wf["jobs"]["homepage-sentinel"], "homepage-sentinel must run even if trigger-cron fails"
    assert "homepage_sentinel.py" in str(cron_wf["jobs"]["homepage-sentinel"])

    spec = importlib.util.spec_from_file_location("homepage_sentinel", ROOT / ".github" / "scripts" / "homepage_sentinel.py")
    assert spec is not None and spec.loader is not None
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)

    pad = "x" * 21000
    clean_html = f'<!DOCTYPE html><html lang="en"><head><title>Busherian Biasharas — Directory</title></head><body>{pad}</body></html>'.encode("utf-8")
    info = mod.validate_homepage_payload(clean_html, "homepage-browser")
    assert info["lang"] == "en" and info["bytes"] == len(clean_html)

    # 3-byte BOM blank page (exact 24 Dec incident)
    with pytest.raises(mod.SentinelIntegrityError, match="BOM"):
        mod.validate_homepage_payload(b"\xef\xbb\xbf", "homepage-browser")

    # Whitespace-prefixed BOM
    with pytest.raises(mod.SentinelIntegrityError, match="BOM"):
        mod.validate_homepage_payload(b"  \xef\xbb\xbf" + clean_html, "homepage-browser")

    # Single-quoted Japanese cloaker
    ja_html = f"<!doctype html><HTML LANG='ja'><head><title>AW78</title></head><body>{pad}</body></HTML>".encode("utf-8")
    with pytest.raises(mod.SentinelIntegrityError, match="Japanese"):
        mod.validate_homepage_payload(ja_html, "homepage-googlebot")

    # Wrong title even with lang=en
    wrong_title = f'<!DOCTYPE html><html lang="en"><head><title>Other Site</title></head><body>{pad}</body></html>'.encode("utf-8")
    with pytest.raises(mod.SentinelIntegrityError, match="title"):
        mod.validate_homepage_payload(wrong_title, "homepage-browser")

    # Sitemap checks
    with pytest.raises(mod.SentinelIntegrityError, match="Empty"):
        mod.validate_sitemap_payload(b"   ", "www.busherianbiasharas.com")
    with pytest.raises(mod.SentinelIntegrityError, match="/goods/"):
        mod.validate_sitemap_payload(b'<urlset><url><loc>https://www.busherianbiasharas.com/goods/123</loc></url></urlset>', "www.busherianbiasharas.com")
    with pytest.raises(mod.SentinelIntegrityError, match="Malformed"):
        mod.validate_sitemap_payload(b"<urlset><broken", "www.busherianbiasharas.com")
    with pytest.raises(mod.SentinelIntegrityError, match="Foreign host"):
        mod.validate_sitemap_payload(b'<urlset><url><loc>https://evil.example/a</loc></url></urlset>', "www.busherianbiasharas.com")

    valid_xml = b'<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://www.busherianbiasharas.com/</loc></url></urlset>'
    assert mod.validate_sitemap_payload(valid_xml, "www.busherianbiasharas.com")["mode"] == "xml"
    assert mod.validate_sitemap_payload(clean_html, "www.busherianbiasharas.com")["mode"] == "html_fallback_absent"

    # Integrity errors MUST NOT be retried; transient errors ARE retried.
    calls = {"count": 0}
    def fake_fetch_integrity(url, ua, **kw):
        calls["count"] += 1
        return 200, b"\xef\xbb\xbf", "DYNAMIC", url
    monkeypatch.setattr(mod, "_fetch_url", fake_fetch_integrity)
    with pytest.raises(mod.SentinelIntegrityError):
        mod.run_checks("https://www.busherianbiasharas.com", retries=3, retry_delay=0)
    assert calls["count"] == 1, "Integrity failures must fail immediately without retrying"

    calls["count"] = 0
    def fake_fetch_transient(url, ua, **kw):
        calls["count"] += 1
        if calls["count"] == 1:
            raise urllib.error.URLError("temporary reset")
        return 200, clean_html, "DYNAMIC", url
    monkeypatch.setattr(mod, "_fetch_url", fake_fetch_transient)
    results = mod.run_checks("https://www.busherianbiasharas.com", retries=3, retry_delay=0)
    assert len(results) == 3 and results[0]["attempt"] == 2

