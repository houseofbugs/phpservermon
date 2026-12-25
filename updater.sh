#!/bin/bash
#
# PHP Server Monitor CLI Updater (houseofbugs/phpservermon)
# Non-destructively downloads the latest GitHub release tarball, verifies
# SHA-256 checksum, preserves config.php and custom directories (e.g. vault/),
# and creates a rollback backup in logs/backups/.
#
set -euo pipefail

REPO="houseofbugs/phpservermon"
API_URL="https://api.github.com/repos/${REPO}/releases/latest"

for cmd in curl tar sha256sum php; do
    if ! command -v "$cmd" >/dev/null 2>&1; then
        echo "ERROR: required command '$cmd' is not installed." >&2
        exit 1
    fi
done

if [ ! -f "./src/bootstrap.php" ] || [ ! -f "./config.php" ]; then
    echo "ERROR: run updater.sh from inside your PHP Server Monitor webroot." >&2
    exit 1
fi

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT

echo "Fetching latest release metadata from GitHub (${REPO})..."
RELEASE_JSON="$(curl -fsSL -H "Accept: application/vnd.github+json" "$API_URL")"

TAR_URL="$(printf '%s' "$RELEASE_JSON" | php -r '$d=json_decode(stream_get_contents(STDIN),true); foreach(($d["assets"]??[]) as $a){ if(preg_match("/^phpservermon-.*\.tar\.gz$/i",$a["name"]??"")){ echo $a["browser_download_url"]; break; } }')"
TAR_NAME="$(printf '%s' "$RELEASE_JSON" | php -r '$d=json_decode(stream_get_contents(STDIN),true); foreach(($d["assets"]??[]) as $a){ if(preg_match("/^phpservermon-.*\.tar\.gz$/i",$a["name"]??"")){ echo $a["name"]; break; } }')"
SUM_URL="$(printf '%s' "$RELEASE_JSON" | php -r '$d=json_decode(stream_get_contents(STDIN),true); foreach(($d["assets"]??[]) as $a){ if(($a["name"]??"")==="SHA256SUMS.txt"){ echo $a["browser_download_url"]; break; } }')"
TAG="$(printf '%s' "$RELEASE_JSON" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["tag_name"]??"";')"

if [ -z "$TAR_URL" ] || [ -z "$TAR_NAME" ]; then
    echo "ERROR: no phpservermon-*.tar.gz asset found in release ${TAG}." >&2
    exit 1
fi

echo "Downloading ${TAR_NAME} (${TAG})..."
curl -fsSL -o "${TMP_DIR}/${TAR_NAME}" "$TAR_URL"

if [ -n "$SUM_URL" ]; then
    echo "Verifying SHA-256 checksum..."
    curl -fsSL -o "${TMP_DIR}/SHA256SUMS.txt" "$SUM_URL"
    EXPECTED="$(awk -v f="$TAR_NAME" '$2==f || $2=="*"f {print $1}' "${TMP_DIR}/SHA256SUMS.txt")"
    if [ -z "$EXPECTED" ]; then
        echo "ERROR: ${TAR_NAME} not listed in SHA256SUMS.txt." >&2
        exit 1
    fi
    ACTUAL="$(sha256sum "${TMP_DIR}/${TAR_NAME}" | awk '{print $1}')"
    if [ "$EXPECTED" != "$ACTUAL" ]; then
        echo "ERROR: SHA-256 mismatch! Aborting." >&2
        exit 1
    fi
    echo "SHA-256 verified OK."
else
    echo "ERROR: SHA256SUMS.txt missing from release. Aborting for safety." >&2
    exit 1
fi

mkdir -p ./logs/backups
if [ ! -f ./logs/.htaccess ]; then
    echo "Require all denied" > ./logs/.htaccess
fi

BACKUP_FILE="./logs/backups/pre-update-cli-$(date +%Y%m%d-%H%M%S).tar.gz"
echo "Backing up current app files to ${BACKUP_FILE}..."
tar -czf "$BACKUP_FILE" --exclude='./config.php' --exclude='./logs' --exclude='./.git' index.php public.php install.php .htaccess manifest.json favicon.svg favicon.png favicon.ico phpservermon.png src vendor cron 2>/dev/null || true

STAGE="${TMP_DIR}/stage"
mkdir -p "$STAGE"
tar -xzf "${TMP_DIR}/${TAR_NAME}" -C "$STAGE"
rm -f "${STAGE}/config.php"

echo "Applying update (preserving config.php and custom directories)..."
cp -a "${STAGE}/." ./

echo "Running database schema check..."
php -r 'require "src/bootstrap.php"; (new \psm\Util\Install\Installer($db))->upgrade(psm_get_conf("version"), PSM_VERSION); psm_update_conf("version", PSM_VERSION); echo "Database is now at v" . PSM_VERSION . "\n";'

echo "Update to ${TAG} complete!"
