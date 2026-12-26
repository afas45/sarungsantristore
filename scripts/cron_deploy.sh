#!/bin/bash
# =====================================================================
# Sarung Santri Store - Auto Pull & Deploy via cPanel Cron Job
#
# Alur:
#   1. Lock proses (cegah cron tumpang tindih)
#   2. Fetch branch target dari GitHub (`origin/main`)
#   3. Jika ada commit baru ATAU HEAD belum pernah di-deploy:
#      - Pull perubahan terbaru ke repository cPanel (`uapi` / `git pull`)
#      - Deploy ke domain (`uapi VersionControlDeployment create`,
#        dengan fallback salin file + auto_migrate.php jika uapi dibatasi)
#
# Cara pakai di cPanel -> Cron Jobs (mis. setiap 5 menit: */5 * * * *):
#   /bin/bash /home/USERNAME/repositories/sarungsantristore/scripts/cron_deploy.sh >> /home/USERNAME/cron_deploy.log 2>&1
#
# Ganti USERNAME dan nama folder repository sesuai path di cPanel Anda.
# Opsi env:
#   BRANCH=main                 (default: main)
#   DEPLOYPATH=$HOME/public_html (default: $HOME/public_html)
#   FORCE_DEPLOY=1              (paksa deploy walau commit sama)
# =====================================================================

set -euo pipefail

# Pastikan path cron cPanel lengkap
export PATH="/usr/local/cpanel/bin:/usr/local/bin:/usr/bin:/bin:${PATH:-}"

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
BRANCH="${BRANCH:-main}"
DEPLOYPATH="${DEPLOYPATH:-$HOME/public_html}"
STATE_FILE="${REPO_DIR}/.git/last_cron_deployed_sha"
LOCK_FILE="/tmp/sarungsantri_cron_deploy.lock"
FORCE_DEPLOY="${FORCE_DEPLOY:-0}"

log() {
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*"
}

# Cegah eksekusi ganda bersamaan
if command -v flock >/dev/null 2>&1; then
    exec 9>"$LOCK_FILE"
    if ! flock -n 9; then
        log "[SKIP] Proses deploy sebelumnya masih berjalan."
        exit 0
    fi
fi

if [ ! -d "$REPO_DIR/.git" ]; then
    log "[ERR] Direktori bukan Git repository: $REPO_DIR"
    exit 1
fi

cd "$REPO_DIR"

OLD_HEAD="$(git rev-parse HEAD 2>/dev/null || echo '')"
LAST_DEPLOYED=""
if [ -f "$STATE_FILE" ]; then
    LAST_DEPLOYED="$(cat "$STATE_FILE" 2>/dev/null || echo '')"
fi

# 1. Tarik update terbaru dari GitHub
UAPI_BIN="$(command -v uapi || true)"
if [ -n "$UAPI_BIN" ] && [ -x "$UAPI_BIN" ]; then
    # Gunakan UAPI agar sinkron dengan tampilan cPanel Git Version Control
    if ! "$UAPI_BIN" VersionControl update repository_root="$REPO_DIR" branch="$BRANCH" >/tmp/cpanel_vc_update.out 2>&1; then
        log "[WARN] uapi VersionControl update gagal, fallback ke git fetch/pull."
        cat /tmp/cpanel_vc_update.out || true
        git fetch origin "$BRANCH"
        git pull --ff-only origin "$BRANCH"
    fi
    rm -f /tmp/cpanel_vc_update.out || true
else
    git fetch origin "$BRANCH"
    git pull --ff-only origin "$BRANCH"
fi

NEW_HEAD="$(git rev-parse HEAD)"

# 2. Lewati deploy jika commit tidak berubah dan sudah pernah ter-deploy
if [ "$FORCE_DEPLOY" != "1" ] && [ "$NEW_HEAD" = "$OLD_HEAD" ] && [ "$NEW_HEAD" = "$LAST_DEPLOYED" ]; then
    exit 0
fi

log "[DEPLOY] Commit baru terdeteksi: ${OLD_HEAD:0:7} -> ${NEW_HEAD:0:7} (branch: $BRANCH)"

# 3. Deploy ke domain ($DEPLOYPATH)
DEPLOYED_OK=0
if [ -n "$UAPI_BIN" ] && [ -x "$UAPI_BIN" ]; then
    if "$UAPI_BIN" VersionControlDeployment create repository_root="$REPO_DIR" >/tmp/cpanel_vc_deploy.out 2>&1; then
        if grep -qE '"status"[[:space:]]*:[[:space:]]*1|status:[[:space:]]*1' /tmp/cpanel_vc_deploy.out 2>/dev/null; then
            DEPLOYED_OK=1
            log "[OK] Deploy dipicu via cPanel VersionControlDeployment (.cpanel.yml)."
        else
            log "[WARN] Response uapi VersionControlDeployment tidak status=1, mencoba fallback langsung."
            cat /tmp/cpanel_vc_deploy.out || true
        fi
    else
        log "[WARN] uapi VersionControlDeployment gagal, mencoba fallback langsung."
        cat /tmp/cpanel_vc_deploy.out || true
    fi
    rm -f /tmp/cpanel_vc_deploy.out || true
fi

# Fallback langsung jika uapi tidak tersedia atau dibatasi hosting
if [ "$DEPLOYED_OK" != "1" ]; then
    /bin/mkdir -p "$DEPLOYPATH/uploads/categories" "$DEPLOYPATH/uploads/products" "$DEPLOYPATH/uploads/settings" "$DEPLOYPATH/uploads/variants"
    /bin/cp -Rf "$REPO_DIR/admin" "$REPO_DIR/api" "$REPO_DIR/assets" "$REPO_DIR/config" "$REPO_DIR/includes" "$REPO_DIR/pos" "$REPO_DIR/shop" "$DEPLOYPATH/"
    if [ -d "$REPO_DIR/uploads/categories" ]; then
        /bin/cp -Rf "$REPO_DIR/uploads/categories/." "$DEPLOYPATH/uploads/categories/"
    fi
    if [ -d "$REPO_DIR/uploads/settings" ]; then
        /bin/cp -Rf "$REPO_DIR/uploads/settings/." "$DEPLOYPATH/uploads/settings/"
    fi
    /bin/cp -f "$REPO_DIR"/*.php "$DEPLOYPATH/"
    if [ -f "$REPO_DIR/uploads/.htaccess" ]; then
        /bin/cp -f "$REPO_DIR/uploads/.htaccess" "$DEPLOYPATH/uploads/.htaccess"
    fi

    PHPBIN="$(command -v php || ls /usr/local/bin/php /opt/cpanel/ea-php8*/root/usr/bin/php 2>/dev/null | head -n 1 || true)"
    if [ -n "$PHPBIN" ] && [ -x "$PHPBIN" ] && [ -f "$REPO_DIR/scripts/auto_migrate.php" ]; then
        "$PHPBIN" "$REPO_DIR/scripts/auto_migrate.php" "$DEPLOYPATH/config/database.php" "$DEPLOYPATH/config/schema_snapshot.json"
    else
        log "[WARN] PHP CLI tidak ditemukan, jalankan migrasi lewat admin/db_sync.php"
    fi
    log "[OK] Deploy fallback langsung selesai ke $DEPLOYPATH."
fi

echo "$NEW_HEAD" > "$STATE_FILE"
log "[DONE] Selesai deploy commit ${NEW_HEAD:0:7}."
