#!/usr/bin/env bash
# Backup harian terenkripsi VesaApp.
# Dump PostgreSQL (pg_dump -Fc) dan storage/app/private dienkripsi dengan kunci
# publik age atau GPG sebelum keluar VPS. Kunci privat tidak pernah ada di VPS.
set -euo pipefail
umask 077

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENV_FILE="${VESA_BACKUP_ENV:-/etc/vesa/backup.env}"

if [[ -f "$ENV_FILE" ]]; then
    # shellcheck disable=SC1090
    source "$ENV_FILE"
fi

APP_DIR="${VESA_APP_DIR:-$(cd "$SCRIPT_DIR/.." && pwd)}"
BACKUP_DIR="${VESA_BACKUP_DIR:-/var/backups/vesa}"
DB_HOST="${VESA_DB_HOST:-127.0.0.1}"
DB_PORT="${VESA_DB_PORT:-5432}"
DB_NAME="${VESA_DB_NAME:-vesa}"
DB_USER="${VESA_DB_USER:-vesa_app}"
PRIVATE_DIR="${VESA_PRIVATE_DIR:-$APP_DIR/storage/app/private}"
RETENTION_DAYS="${VESA_BACKUP_RETENTION_DAYS:-30}"
ENCRYPTION="${VESA_BACKUP_ENCRYPTION:-age}"
AGE_RECIPIENT="${VESA_BACKUP_AGE_RECIPIENT:-}"
GPG_RECIPIENT="${VESA_BACKUP_GPG_RECIPIENT:-}"
DAY="${VESA_BACKUP_DAY:-$(date -u +%Y-%m-%d)}"
CORE_TABLES=(
    users
    telegram_users
    settings
    clients
    contacts
    schedules
    pengingat_log
    pesan_masuk
    parse_results
    entry_versions
    audit_logs
    outbound_messages
)

if [[ -n "${VESA_BACKUP_AGE_IDENTITY:-}" || -n "${VESA_BACKUP_GPG_PRIVATE_KEY:-}" ]]; then
    echo "Kunci privat backup tidak boleh berada atau dipakai di VPS." >&2
    exit 1
fi

if [[ -z "${VESA_DB_PASSWORD:-${PGPASSWORD:-}}" ]]; then
    echo "VESA_DB_PASSWORD wajib diisi di $ENV_FILE." >&2
    exit 1
fi
export PGPASSWORD="${VESA_DB_PASSWORD:-${PGPASSWORD:-}}"

if ! command -v pg_dump >/dev/null 2>&1; then
    echo "pg_dump tidak ditemukan." >&2
    exit 1
fi
if ! command -v psql >/dev/null 2>&1; then
    echo "psql tidak ditemukan." >&2
    exit 1
fi
if ! command -v tar >/dev/null 2>&1; then
    echo "tar tidak ditemukan." >&2
    exit 1
fi

case "$ENCRYPTION" in
    age)
        if ! command -v age >/dev/null 2>&1; then
            echo "Perintah age tidak ditemukan." >&2
            exit 1
        fi
        if [[ -z "$AGE_RECIPIENT" ]]; then
            echo "VESA_BACKUP_AGE_RECIPIENT (kunci publik age) wajib diisi." >&2
            exit 1
        fi
        EXT="age"
        ;;
    gpg)
        if ! command -v gpg >/dev/null 2>&1; then
            echo "Perintah gpg tidak ditemukan." >&2
            exit 1
        fi
        if [[ -z "$GPG_RECIPIENT" ]]; then
            echo "VESA_BACKUP_GPG_RECIPIENT (kunci publik GPG) wajib diisi." >&2
            exit 1
        fi
        if gpg --batch --list-secret-keys --with-colons 2>/dev/null | grep -q '^sec:'; then
            echo "Kunci privat GPG terdeteksi di VPS; hapus sebelum menjalankan backup." >&2
            exit 1
        fi
        EXT="gpg"
        ;;
    *)
        echo "VESA_BACKUP_ENCRYPTION harus age atau gpg." >&2
        exit 1
        ;;
esac

if ! [[ "$RETENTION_DAYS" =~ ^[0-9]+$ ]] || [[ "$RETENTION_DAYS" -lt 1 ]]; then
    echo "VESA_BACKUP_RETENTION_DAYS harus bilangan bulat positif." >&2
    exit 1
fi

install -d -m 700 "$BACKUP_DIR"

WORK_DIR="$(mktemp -d "${TMPDIR:-/tmp}/vesa-backup.XXXXXX")"
cleanup() {
    rm -rf "$WORK_DIR"
}
trap cleanup EXIT

STAGE="$WORK_DIR/stage"
EMPTY_DIR="$WORK_DIR/empty"
mkdir -p "$STAGE" "$EMPTY_DIR"
chmod 700 "$WORK_DIR" "$STAGE" "$EMPTY_DIR"

echo "==> Menjalankan pg_dump -Fc"
pg_dump -Fc --no-owner --no-privileges \
    -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" \
    -f "$STAGE/database.pgdump"

echo "==> Mengarsipkan berkas privat"
if [[ -d "$PRIVATE_DIR" ]]; then
    tar -C "$PRIVATE_DIR" -czf "$STAGE/private.tar.gz" .
    (
        cd "$PRIVATE_DIR"
        find . -type f -print0 | LC_ALL=C sort -z | xargs -0 -r sha256sum
    ) > "$STAGE/private-files.sha256"
else
    tar -C "$EMPTY_DIR" -czf "$STAGE/private.tar.gz" .
    : > "$STAGE/private-files.sha256"
fi

echo "==> Mencatat jumlah baris tabel inti"
: > "$STAGE/rowcounts.tsv"
for table in "${CORE_TABLES[@]}"; do
    exists="$(psql -X -A -t -v ON_ERROR_STOP=1 \
        -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" \
        -c "SELECT CASE WHEN to_regclass('public.${table}') IS NULL THEN '0' ELSE '1' END")"
    if [[ "$exists" == "1" ]]; then
        count="$(psql -X -A -t -v ON_ERROR_STOP=1 \
            -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" \
            -c "SELECT count(*) FROM public.${table}")"
        printf '%s\t%s\n' "$table" "$count" >> "$STAGE/rowcounts.tsv"
    fi
done

{
    echo "format=vesa-backup-v1"
    echo "created_at=$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    echo "database=$DB_NAME"
    echo "day=$DAY"
} > "$STAGE/MANIFEST"

(
    cd "$STAGE"
    sha256sum database.pgdump private.tar.gz > checksums.sha256
)

tar -C "$STAGE" -czf "$WORK_DIR/backup.tar.gz" \
    database.pgdump private.tar.gz private-files.sha256 rowcounts.tsv checksums.sha256 MANIFEST

echo "==> Mengenkripsi backup dengan kunci publik"
if [[ "$ENCRYPTION" == "age" ]]; then
    age -r "$AGE_RECIPIENT" -o "$WORK_DIR/backup.enc" "$WORK_DIR/backup.tar.gz"
else
    gpg --batch --yes --trust-model always \
        --recipient "$GPG_RECIPIENT" \
        --output "$WORK_DIR/backup.enc" \
        --encrypt "$WORK_DIR/backup.tar.gz"
fi

OUTPUT="$BACKUP_DIR/vesa-backup-${DAY}.tar.${EXT}"
install -m 600 "$WORK_DIR/backup.enc" "${OUTPUT}.tmp.$$"
mv -f "${OUTPUT}.tmp.$$" "$OUTPUT"

echo "==> Menerapkan retensi ${RETENTION_DAYS} hari"
find "$BACKUP_DIR" -maxdepth 1 -type f \
    \( -name 'vesa-backup-*.tar.age' -o -name 'vesa-backup-*.tar.gpg' \) \
    -mtime +"$RETENTION_DAYS" -delete

echo "Backup selesai: $OUTPUT ($(wc -c < "$OUTPUT") byte)"
