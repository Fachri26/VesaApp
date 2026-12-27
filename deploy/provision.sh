#!/usr/bin/env bash
# Provision VPS Ubuntu/Debian LTS untuk VesaApp secara idempoten.
# Jalankan sebagai root setelah artefak build dari CI diekstrak ke VESA_APP_DIR.
# Rahasia hanya dibaca dari /etc/vesa/deploy.env (mode 600) dan tidak pernah dicetak.

set -euo pipefail
umask 027

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DEPLOY_ENV_FILE="${VESA_DEPLOY_ENV:-/etc/vesa/deploy.env}"

if [[ ! -f "$DEPLOY_ENV_FILE" ]]; then
    echo "Berkas konfigurasi $DEPLOY_ENV_FILE tidak ditemukan. Lihat deploy/DEPLOY.md." >&2
    exit 1
fi

# shellcheck disable=SC1090
source "$DEPLOY_ENV_FILE"

: "${VESA_DB_NAME:?VESA_DB_NAME wajib diisi di $DEPLOY_ENV_FILE}"
: "${VESA_DB_MIGRATOR_PASSWORD:?VESA_DB_MIGRATOR_PASSWORD wajib diisi di $DEPLOY_ENV_FILE}"
: "${VESA_DB_APP_PASSWORD:?VESA_DB_APP_PASSWORD wajib diisi di $DEPLOY_ENV_FILE}"

APP_USER="${VESA_APP_USER:-vesa}"
APP_DIR="${VESA_APP_DIR:-/var/www/vesa}"
SERVER_NAME="${VESA_SERVER_NAME:-vesa.local}"
PHP_VERSION="${VESA_PHP_VERSION:-8.5}"
TELEGRAM_MODE="${VESA_TELEGRAM_MODE:-webhook}"
SWAP_SIZE="${VESA_SWAP_SIZE:-2G}"

if [[ $EUID -ne 0 ]]; then
    echo "Jalankan deploy/provision.sh sebagai root." >&2
    exit 1
fi

if [[ ! -r /etc/os-release ]]; then
    echo "/etc/os-release tidak ditemukan; skrip ini untuk Ubuntu/Debian." >&2
    exit 1
fi

# shellcheck disable=SC1091
source /etc/os-release
OS_ID="${ID:-}"
OS_CODENAME="${VERSION_CODENAME:-}"

if [[ "$OS_ID" != "ubuntu" && "$OS_ID" != "debian" ]]; then
    echo "Distribusi $OS_ID tidak didukung; gunakan Ubuntu atau Debian LTS." >&2
    exit 1
fi

export DEBIAN_FRONTEND=noninteractive

LAST_CHANGED=0

write_if_changed() {
    local dest="$1" mode="$2" owner="$3" group="$4"
    local tmp
    tmp="$(mktemp)"
    cat > "$tmp"

    LAST_CHANGED=0
    if [[ ! -f "$dest" ]] || ! cmp -s "$tmp" "$dest"; then
        install -D -m "$mode" -o "$owner" -g "$group" "$tmp" "$dest"
        LAST_CHANGED=1
    fi

    rm -f "$tmp"
}

render_template() {
    local src="$1" dest="$2" mode="$3" owner="$4" group="$5"
    shift 5
    local tmp
    tmp="$(mktemp)"
    sed "$@" "$src" > "$tmp"

    LAST_CHANGED=0
    if [[ ! -f "$dest" ]] || ! cmp -s "$tmp" "$dest"; then
        install -D -m "$mode" -o "$owner" -g "$group" "$tmp" "$dest"
        LAST_CHANGED=1
    fi

    rm -f "$tmp"
}

echo "==> Memasang paket dasar"
apt-get update -qq
apt-get install -y -qq \
    ca-certificates curl gnupg lsb-release software-properties-common openssl \
    ufw fail2ban unattended-upgrades supervisor cron nginx \
    acl sudo rsync iproute2 logrotate age >/dev/null

echo "==> Menyiapkan repositori PostgreSQL 17 (PGDG)"
install -d -m 755 /etc/apt/keyrings
if [[ ! -s /etc/apt/keyrings/pgdg.asc ]]; then
    curl -fsSL https://www.postgresql.org/media/keys/ACCC4CF8.asc -o /etc/apt/keyrings/pgdg.asc
    chmod 644 /etc/apt/keyrings/pgdg.asc
fi
PGDG_LIST="/etc/apt/sources.list.d/pgdg.list"
PGDG_LINE="deb [signed-by=/etc/apt/keyrings/pgdg.asc] https://apt.postgresql.org/pub/repos/apt ${OS_CODENAME}-pgdg main"
if [[ ! -f "$PGDG_LIST" ]] || ! grep -Fqx "$PGDG_LINE" "$PGDG_LIST"; then
    echo "$PGDG_LINE" > "$PGDG_LIST"
fi
apt-get update -qq
apt-get install -y -qq postgresql-17 postgresql-client-17 >/dev/null

echo "==> Menyiapkan repositori PHP ${PHP_VERSION}"
if [[ "$OS_ID" == "ubuntu" ]]; then
    if ! grep -Rqs 'ondrej/php' /etc/apt/sources.list /etc/apt/sources.list.d/ 2>/dev/null; then
        add-apt-repository -y ppa:ondrej/php >/dev/null
    fi
else
    if [[ ! -s /etc/apt/keyrings/sury-php.gpg ]]; then
        install -d -m 755 /etc/apt/keyrings
        curl -fsSL https://packages.sury.org/php/apt.gpg -o /etc/apt/keyrings/sury-php.gpg
        chmod 644 /etc/apt/keyrings/sury-php.gpg
    fi
    SURYS_LIST="/etc/apt/sources.list.d/sury-php.list"
    SURYS_LINE="deb [signed-by=/etc/apt/keyrings/sury-php.gpg] https://packages.sury.org/php/ ${OS_CODENAME} main"
    if [[ ! -f "$SURYS_LIST" ]] || ! grep -Fqx "$SURYS_LINE" "$SURYS_LIST"; then
        echo "$SURYS_LINE" > "$SURYS_LIST"
    fi
fi

apt-get update -qq

if ! apt-cache show "php${PHP_VERSION}-fpm" >/dev/null 2>&1; then
    echo "Paket php${PHP_VERSION}-fpm tidak tersedia untuk ${OS_ID} ${OS_CODENAME}." >&2
    exit 1
fi

apt-get install -y -qq \
    "php${PHP_VERSION}-fpm" "php${PHP_VERSION}-cli" "php${PHP_VERSION}-pgsql" \
    "php${PHP_VERSION}-mbstring" "php${PHP_VERSION}-intl" "php${PHP_VERSION}-xml" \
    "php${PHP_VERSION}-curl" "php${PHP_VERSION}-zip" "php${PHP_VERSION}-bcmath" \
    "php${PHP_VERSION}-opcache" >/dev/null

PHP_BIN="/usr/bin/php${PHP_VERSION}"
if [[ ! -x "$PHP_BIN" ]]; then
    echo "Biner PHP $PHP_BIN tidak ditemukan setelah instalasi." >&2
    exit 1
fi

PG_VERSION="$(psql --version | awk '{print $3}')"
PG_MAJOR="${PG_VERSION%%.*}"
if [[ -z "$PG_MAJOR" || "$PG_MAJOR" -lt 17 ]]; then
    echo "PostgreSQL 17 atau lebih baru wajib; terdeteksi: ${PG_VERSION:-tidak ada}." >&2
    exit 1
fi

echo "==> Menyiapkan zona waktu server UTC dan swap"
if command -v timedatectl >/dev/null 2>&1; then
    timedatectl set-timezone UTC || true
fi

SWAP_MB=2048
case "$SWAP_SIZE" in
    *G|*g) SWAP_MB=$(( ${SWAP_SIZE%[Gg]} * 1024 )) ;;
    *M|*m) SWAP_MB="${SWAP_SIZE%[Mm]}" ;;
esac

if ! swapon --show --noheadings 2>/dev/null | grep -q .; then
    if [[ ! -f /swapfile ]]; then
        if ! fallocate -l "${SWAP_MB}M" /swapfile 2>/dev/null; then
            dd if=/dev/zero of=/swapfile bs=1M count="$SWAP_MB" status=none
        fi
        chmod 600 /swapfile
        mkswap /swapfile >/dev/null
    fi
    swapon /swapfile
    if ! grep -q '^/swapfile ' /etc/fstab; then
        echo '/swapfile none swap sw 0 0' >> /etc/fstab
    fi
fi

echo "==> Mengamankan SSH, firewall, fail2ban, dan update otomatis"
write_if_changed /etc/ssh/sshd_config.d/00-vesa.conf 600 root root <<'EOF'
PermitRootLogin no
PasswordAuthentication no
KbdInteractiveAuthentication no
PubkeyAuthentication yes
UsePAM yes
X11Forwarding no
MaxAuthTries 3
EOF

if [[ "$LAST_CHANGED" -eq 1 ]]; then
    sshd -t
    systemctl reload ssh 2>/dev/null || systemctl reload sshd 2>/dev/null || true
fi

# Aturan SSH dipasang sebelum firewall diaktifkan.
ufw default deny incoming >/dev/null
ufw default allow outgoing >/dev/null
ufw allow 22/tcp comment 'SSH' >/dev/null
ufw allow 80/tcp comment 'HTTP' >/dev/null
ufw allow 443/tcp comment 'HTTPS' >/dev/null
ufw --force enable >/dev/null

write_if_changed /etc/fail2ban/jail.d/vesa.local 644 root root <<'EOF'
[sshd]
enabled = true
port = ssh
maxretry = 5
bantime = 1h
findtime = 10m
EOF

if [[ "$LAST_CHANGED" -eq 1 ]]; then
    systemctl restart fail2ban
fi
systemctl enable --now fail2ban >/dev/null

write_if_changed /etc/apt/apt.conf.d/20auto-upgrades 644 root root <<'EOF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
APT::Periodic::AutocleanInterval "7";
EOF

systemctl enable --now unattended-upgrades >/dev/null

echo "==> Membuat pengguna layanan dan struktur direktori"
if ! id -u "$APP_USER" >/dev/null 2>&1; then
    useradd --system --user-group --create-home --home-dir "$APP_DIR" --shell /usr/sbin/nologin "$APP_USER"
fi

install -d -m 750 -o "$APP_USER" -g "$APP_USER" "$APP_DIR"
for dir in \
    "$APP_DIR/storage/app/private" \
    "$APP_DIR/storage/app/private/business-assets" \
    "$APP_DIR/storage/app/private/exports" \
    "$APP_DIR/storage/app/private/export-tmp" \
    "$APP_DIR/storage/framework/cache/data" \
    "$APP_DIR/storage/framework/sessions" \
    "$APP_DIR/storage/framework/views" \
    "$APP_DIR/storage/logs" \
    "$APP_DIR/bootstrap/cache" \
    /var/log/vesa; do
    install -d -m 750 -o "$APP_USER" -g "$APP_USER" "$dir"
done
install -d -m 700 -o "$APP_USER" -g "$APP_USER" /var/backups/vesa

if [[ ! -f "$APP_DIR/.env" ]]; then
    install -m 600 -o "$APP_USER" -g "$APP_USER" /dev/null "$APP_DIR/.env"
else
    chown "$APP_USER:$APP_USER" "$APP_DIR/.env"
    chmod 600 "$APP_DIR/.env"
fi

echo "==> Menyetel PHP-FPM dan OPcache"
RAM_MB="$(awk '/MemTotal/ {printf "%d", $2/1024}' /proc/meminfo)"
PM_MAX_CHILDREN=$(( (RAM_MB - 768) / 50 ))
if [[ "$PM_MAX_CHILDREN" -lt 2 ]]; then
    PM_MAX_CHILDREN=2
fi
if [[ "$PM_MAX_CHILDREN" -gt 64 ]]; then
    PM_MAX_CHILDREN=64
fi

echo "    RAM ${RAM_MB} MB -> pm.max_children=${PM_MAX_CHILDREN} (768 MB cadangan OS/DB, 50 MB per worker)"

render_template \
    "$SCRIPT_DIR/php-fpm/vesa.conf" \
    "/etc/php/${PHP_VERSION}/fpm/pool.d/vesa.conf" \
    644 root root \
    -e "s/{{PM_MAX_CHILDREN}}/${PM_MAX_CHILDREN}/g" \
    -e "s/{{PHP_VERSION}}/${PHP_VERSION}/g"

if [[ -f "/etc/php/${PHP_VERSION}/fpm/pool.d/www.conf" ]]; then
    mv "/etc/php/${PHP_VERSION}/fpm/pool.d/www.conf" "/etc/php/${PHP_VERSION}/fpm/pool.d/www.conf.disabled"
fi

for ini in "/etc/php/${PHP_VERSION}/fpm/php.ini" "/etc/php/${PHP_VERSION}/cli/php.ini"; do
    if [[ -f "$ini" ]]; then
        if grep -Eq '^[[:space:]]*expose_php[[:space:]]*=' "$ini"; then
            sed -i 's/^[[:space:]]*expose_php[[:space:]]*=.*/expose_php = Off/' "$ini"
        else
            echo 'expose_php = Off' >> "$ini"
        fi
    fi
done

"php-fpm${PHP_VERSION}" -t >/dev/null
systemctl enable --now "php${PHP_VERSION}-fpm" >/dev/null
systemctl restart "php${PHP_VERSION}-fpm"

echo "==> Menyetel PostgreSQL hanya di localhost dan peran terpisah"
PG_VERSION="$(pg_lsclusters -h 2>/dev/null | awk 'NR==1 {print $1}')"
PG_CLUSTER="$(pg_lsclusters -h 2>/dev/null | awk 'NR==1 {print $2}')"
PG_VERSION="${PG_VERSION:-$PG_MAJOR}"
PG_CLUSTER="${PG_CLUSTER:-main}"
PG_CONF_DIR="/etc/postgresql/${PG_VERSION}/${PG_CLUSTER}"

if [[ ! -d "$PG_CONF_DIR" ]]; then
    echo "Direktori konfigurasi PostgreSQL $PG_CONF_DIR tidak ditemukan." >&2
    exit 1
fi

install -d -m 755 "$PG_CONF_DIR/conf.d"
write_if_changed "$PG_CONF_DIR/conf.d/vesa.conf" 644 postgres postgres <<'EOF'
listen_addresses = 'localhost'
port = 5432
password_encryption = scram-sha-256
EOF

if ! grep -Eq "^[[:space:]]*include_dir[[:space:]]*=[[:space:]]*'conf\.d'" "$PG_CONF_DIR/postgresql.conf"; then
    echo "include_dir = 'conf.d'" >> "$PG_CONF_DIR/postgresql.conf"
fi

PG_HBA="$PG_CONF_DIR/pg_hba.conf"
if ! grep -Eq '^host[[:space:]]+all[[:space:]]+all[[:space:]]+127\.0\.0\.1/32[[:space:]]+scram-sha-256' "$PG_HBA"; then
    echo 'host all all 127.0.0.1/32 scram-sha-256' >> "$PG_HBA"
fi
if ! grep -Eq '^host[[:space:]]+all[[:space:]]+all[[:space:]]+::1/128[[:space:]]+scram-sha-256' "$PG_HBA"; then
    echo 'host all all ::1/128 scram-sha-256' >> "$PG_HBA"
fi

systemctl enable --now postgresql >/dev/null
systemctl restart postgresql

export VESA_DB_NAME VESA_DB_MIGRATOR_PASSWORD VESA_DB_APP_PASSWORD
runuser --preserve-environment -u postgres -- \
    psql -X -v ON_ERROR_STOP=1 -f "$SCRIPT_DIR/postgres/roles.sql.tpl" >/dev/null

echo "==> Menyetel Nginx, TLS, dan header keamanan"
install -d -m 700 -o root -g root /etc/ssl/vesa
if [[ ! -s /etc/ssl/vesa/fullchain.pem || ! -s /etc/ssl/vesa/privkey.pem ]]; then
    CERT_CN="$SERVER_NAME"
    if [[ "$CERT_CN" == "_" || -z "$CERT_CN" ]]; then
        CERT_CN="vesa.local"
    fi
    openssl req -x509 -nodes -newkey rsa:2048 -days 365 \
        -subj "/CN=${CERT_CN}" \
        -keyout /etc/ssl/vesa/privkey.pem \
        -out /etc/ssl/vesa/fullchain.pem >/dev/null 2>&1
    chmod 600 /etc/ssl/vesa/privkey.pem
    chmod 644 /etc/ssl/vesa/fullchain.pem
fi

render_template \
    "$SCRIPT_DIR/nginx/vesa.conf" \
    /etc/nginx/sites-available/vesa.conf \
    644 root root \
    -e "s|{{SERVER_NAME}}|${SERVER_NAME}|g" \
    -e "s|{{APP_DIR}}|${APP_DIR}|g"

ln -sfn /etc/nginx/sites-available/vesa.conf /etc/nginx/sites-enabled/vesa.conf
rm -f /etc/nginx/sites-enabled/default
install -d -m 755 -o www-data -g adm /var/www/letsencrypt

nginx -t >/dev/null
systemctl enable --now nginx >/dev/null
systemctl reload nginx

echo "==> Menyetel Supervisor dan cron scheduler"
POLL_AUTOSTART="false"
if [[ "$TELEGRAM_MODE" == "polling" ]]; then
    POLL_AUTOSTART="true"
fi

render_template \
    "$SCRIPT_DIR/supervisor/vesa-worker.conf" \
    /etc/supervisor/conf.d/vesa-worker.conf \
    644 root root \
    -e "s|{{APP_DIR}}|${APP_DIR}|g" \
    -e "s|{{PHP_VERSION}}|${PHP_VERSION}|g" \
    -e "s|{{POLL_AUTOSTART}}|${POLL_AUTOSTART}|g"

systemctl enable --now supervisor >/dev/null
supervisorctl reread >/dev/null
supervisorctl update >/dev/null

render_template \
    "$SCRIPT_DIR/cron/vesa-scheduler" \
    /etc/cron.d/vesa-scheduler \
    644 root root \
    -e "s|{{APP_DIR}}|${APP_DIR}|g" \
    -e "s|{{PHP_VERSION}}|${PHP_VERSION}|g"

systemctl enable --now cron >/dev/null

echo "==> Menyetel rotasi log dan timer backup"
if [[ -f "$SCRIPT_DIR/logrotate/vesa" ]]; then
    write_if_changed /etc/logrotate.d/vesa 644 root root < "$SCRIPT_DIR/logrotate/vesa"
fi

if [[ -f "$SCRIPT_DIR/systemd/vesa-backup.service" && -f "$SCRIPT_DIR/systemd/vesa-backup.timer" ]]; then
    render_template \
        "$SCRIPT_DIR/systemd/vesa-backup.service" \
        /etc/systemd/system/vesa-backup.service \
        644 root root \
        -e "s|{{APP_DIR}}|${APP_DIR}|g"
    write_if_changed /etc/systemd/system/vesa-backup.timer 644 root root < "$SCRIPT_DIR/systemd/vesa-backup.timer"
    systemctl daemon-reload
    if [[ -f /etc/vesa/backup.env ]]; then
        systemctl enable --now vesa-backup.timer >/dev/null
    else
        echo "    /etc/vesa/backup.env belum ada; timer backup belum diaktifkan (lihat deploy/BACKUP.md)."
    fi
fi

if [[ ! -f "$APP_DIR/artisan" ]]; then
    echo "Peringatan: $APP_DIR/artisan belum ada. Ekstrak artefak build CI lalu jalankan ulang skrip ini." >&2
fi

echo "==> Selesai. Periksa: ss -tlnp; ufw status; systemctl status nginx php${PHP_VERSION}-fpm postgresql supervisor"
