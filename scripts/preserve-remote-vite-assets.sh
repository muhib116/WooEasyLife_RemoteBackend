#!/usr/bin/env bash
# Merge the currently live Vite fingerprinted assets into the local build folder
# before FTP sync. SamKirkland/FTP-Deploy-Action deletes remote files that are
# missing locally; without this merge, every deploy 404s the previous hashes and
# Semrush flags "Broken internal JavaScript and CSS files" on cached/crawled HTML.
#
# The live manifest is read over HTTP first. If the site does not answer with
# JSON (for example the host's bot protection challenges the CI runner), the
# same files are read over FTP with PRESERVE_FTP_SERVER / PRESERVE_FTP_USERNAME /
# PRESERVE_FTP_PASSWORD, where PRESERVE_FTP_BUILD_DIR is the build folder as the
# FTP account sees it. If neither works, the deploy stops as before.
set -euo pipefail

BASE_URL="${VITE_ASSET_PRESERVE_URL:-https://app.wpsalehub.com}"
BUILD_DIR="${1:-public/build}"
ASSETS_DIR="${BUILD_DIR}/assets"

mkdir -p "${ASSETS_DIR}"

TMP="$(mktemp)"
trap 'rm -f "${TMP}"' EXIT

if ! curl -fsSL --max-time 90 -A 'WooEasyLife-DeployPreserve/1.0' \
  "${BASE_URL}/build/manifest.json" -o "${TMP}"; then
  echo "preserve-vite: WARN could not fetch ${BASE_URL}/build/manifest.json over HTTP"
  : > "${TMP}"
fi

python3 - "${TMP}" "${ASSETS_DIR}" "${BASE_URL}" <<'PY'
import ftplib
import io
import json
import os
import sys
import urllib.error
import urllib.request

manifest_path, assets_dir, base = sys.argv[1:4]
base = base.rstrip("/")
ua = "WooEasyLife-DeployPreserve/1.0"
allow_skip = os.environ.get("ALLOW_PRESERVE_SKIP") == "1"

ftp_server = os.environ.get("PRESERVE_FTP_SERVER", "").strip()
ftp_user = os.environ.get("PRESERVE_FTP_USERNAME", "").strip()
ftp_pass = os.environ.get("PRESERVE_FTP_PASSWORD", "")
ftp_build = os.environ.get("PRESERVE_FTP_BUILD_DIR", "public/build").strip().strip("/")
ftp_port = int(os.environ.get("PRESERVE_FTP_PORT", "21") or "21")


def stop(message: str) -> None:
    if allow_skip:
        print(f"preserve-vite: WARN {message} — ALLOW_PRESERVE_SKIP=1, continuing")
        sys.exit(0)
    print(f"preserve-vite: ERROR {message}")
    print("preserve-vite: refusing FTP sync that would delete prior hashed assets")
    print("preserve-vite: set ALLOW_PRESERVE_SKIP=1 only for first-time empty deploys")
    sys.exit(1)


def parse(raw: bytes):
    try:
        data = json.loads(raw.decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError):
        return None
    return data if isinstance(data, dict) and data else None


with open(manifest_path, "rb") as handle:
    http_raw = handle.read()

data = parse(http_raw)
ftp = None

if data is not None:
    mode = "http"
else:
    preview = http_raw[:120].decode("utf-8", "replace").replace("\n", " ")
    print(f"preserve-vite: WARN live manifest over HTTP was not JSON ({len(http_raw)} bytes): {preview!r}")
    if not (ftp_server and ftp_user and ftp_pass):
        stop("no usable live manifest over HTTP and no FTP credentials to read it instead")
    try:
        ftp = ftplib.FTP(timeout=60)
        ftp.connect(ftp_server, ftp_port)
        ftp.login(ftp_user, ftp_pass)
        ftp.set_pasv(True)
        buffer = io.BytesIO()
        ftp.retrbinary(f"RETR {ftp_build}/manifest.json", buffer.write)
    except ftplib.all_errors as exc:
        stop(f"could not read {ftp_build}/manifest.json over FTP: {exc}")
    data = parse(buffer.getvalue())
    if data is None:
        stop(f"{ftp_build}/manifest.json over FTP is not a JSON manifest")
    mode = "ftp"
    print("preserve-vite: read the live manifest over FTP")

files: set[str] = set()
for entry in data.values():
    if not isinstance(entry, dict):
        continue
    file_name = entry.get("file")
    if isinstance(file_name, str) and file_name:
        files.add(file_name)
    for css in entry.get("css") or []:
        if isinstance(css, str) and css:
            files.add(css)
    for asset in entry.get("assets") or []:
        if isinstance(asset, str) and asset:
            files.add(asset)

for entry in data.values():
    if not isinstance(entry, dict):
        continue
    for key in ("imports", "dynamicImports"):
        for import_key in entry.get(key) or []:
            imported = data.get(import_key)
            if isinstance(imported, dict):
                file_name = imported.get("file")
                if isinstance(file_name, str) and file_name:
                    files.add(file_name)
                for css in imported.get("css") or []:
                    if isinstance(css, str) and css:
                        files.add(css)

downloaded = skipped = failed = 0
for rel in sorted(files):
    name = os.path.basename(rel)
    dest = os.path.join(assets_dir, name)
    if os.path.isfile(dest):
        skipped += 1
        continue
    rel_path = rel if rel.startswith("assets/") else f"assets/{name}"
    try:
        if mode == "http":
            url = f"{base}/build/{rel_path}"
            request = urllib.request.Request(url, headers={"User-Agent": ua})
            with urllib.request.urlopen(request, timeout=60) as response:
                payload = response.read()
        else:
            url = f"ftp:{ftp_build}/{rel_path}"
            buffer = io.BytesIO()
            ftp.retrbinary(f"RETR {ftp_build}/{rel_path}", buffer.write)
            payload = buffer.getvalue()
        with open(dest, "wb") as out:
            out.write(payload)
        downloaded += 1
    except (urllib.error.URLError, OSError, *ftplib.all_errors) as exc:
        failed += 1
        if os.path.exists(dest):
            os.remove(dest)
        print(f"preserve-vite: warn {url}: {exc}")

if ftp is not None:
    try:
        ftp.quit()
    except ftplib.all_errors:
        pass

print(
    f"preserve-vite: mode={mode} downloaded={downloaded} skipped_existing={skipped} "
    f"failed={failed} remote_files={len(files)}"
)

if failed > 0 and not allow_skip:
    print(
        "preserve-vite: ERROR partial download — refusing FTP sync that would "
        "delete still-live hashes. Set ALLOW_PRESERVE_SKIP=1 to override."
    )
    sys.exit(1)
PY
