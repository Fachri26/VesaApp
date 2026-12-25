#!/usr/bin/env bash
# Uji restore backup terenkripsi VesaApp ke database dan server kosong.
# Jalankan di komputer/server uji dengan kunci privat; JANGAN menyimpan kunci
# privat di VPS. Pemakaian:
#   deploy/restore-test.sh /path/vesa-backup-YYYY-MM-DD.tar.age
set -euo pipefail
umask 077

usage() {
    echo "Pemakaian: $0 <berkas-backup.tar.age|berkas-backup.tar.gpg>" >&2
}

if [[ $# -ne 1 ]]; then
    usage
    exit 2
fi

BACKUP_FILE="$1"
ENV_FILE="${VESA_RESTORE_ENV:-/etc/vesa/restore.env}"

if [[ -f "$ENV_FILE" ]]; then
    # shellcheck disable=SC1090
    source "$ENV_FILE"
fi

DB_HOST="${VESA_RESTORE_DB_HOST:-127.0.0.1}"
DB_PORT="${VESA_RESTORE_DB_PORT:-5432}"
DB_NAME="${VESA_RESTORE_DB_NAME:-vesa_restore_test}"
DB_USER="${VESA_RESTORE_DB_USER:-vesa_migrator}"
RESTORE_DIR="${VESA_RESTORE_PRIVATE_DIR:-/var/lib/vesa-restore/private}"
AGE_IDENTITY="${VESA_RESTORE_AGE_IDENTITY:-}"
GPG_HOME="${VESA_RESTORE_GNUPGHOME:-${GNUPGHOME:-}}"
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

if [[ ! -f "$BACKUP_FILE" ]]; then
    echo "Berkas backup tidak ditemukan: $BACKUP_FILE" >&2
    exit 1
fi
if [[ -z "${VESA_RESTORE_DB_PASSWORD:-${PGPASSWORD:-}}" ]]; then
    echo "VESA_RESTORE_DB_PASSWORD wajib diisi di $ENV_FILE." >&2
    exit 1
fi
export PGPASSWORD="${VESA_RESTORE_DB_PASSWORD:-${PGPASSWORD:-}}"

for cmd in psql pg_restore tar sha256sum; do
    if ! command -v "$cmd" >/dev/null 2>&1; then
        echo "Perintah $cmd tidak ditemukan." >&2
        exit 1
    fi
done

case "$BACKUP_FILE" in
    *.tar.age) ENCRYPTION="age" ;;
    *.tar.gpg) ENCRYPTION="gpg" ;;
    *)
        echo "Ekstensi backup harus .tar.age atau .tar.gpg." >&2
        exit 1
        ;;
esac

WORK_DIR="$(mktemp -d "${TMPDIR:-/tmp}/vesa-restore.XXXXXX")"
cleanup() {
    rm -rf "$WORK_DIR"
}
trap cleanup EXIT
chmod 700 "$WORK_DIR"

echo "==> Memastikan backup tidak dapat didekripsi tanpa kunci"
EMPTY_HOME="$WORK_DIR/no-key-home"
mkdir -p "$EMPTY_HOME"
chmod 700 "$EMPTY_HOME"

if [[ "$ENCRYPTION" == "age" ]]; then
    if ! command -v age >/dev/null 2>&1; then
        echo "Perintah age tidak ditemukan." >&2
        exit 1
    fi
    if env -u AGE_IDENTITY HOME="$EMPTY_HOME" XDG_CONFIG_HOME="$EMPTY_HOME/.config" \
        age -d -o /dev/null "$BACKUP_FILE" >/dev/null 2>&1; then
        echo "Backup dapat didekripsi tanpa kunci; enkripsi tidak sah." >&2
        exit 1
    fi
else
    if ! command -v gpg >/dev/null 2>&1; then
        echo "Perintah gpg tidak ditemukan." >&2
        exit 1
    fi
    if GNUPGHOME="$EMPTY_HOME/gnupg" gpg --batch --quiet --yes \
        --decrypt --output /dev/null "$BACKUP_FILE" >/dev/null 2>&1; then
        echo "Backup dapat didekripsi tanpa kunci; enkripsi tidak sah." >&2
        exit 1
    fi
fi

echo "==> Mendekripsi backup"
if [[ "$ENCRYPTION" == "age" ]]; then
    if [[ -z "$AGE_IDENTITY" || ! -f "$AGE_IDENTITY" ]]; then
        echo "VESA_RESTORE_AGE_IDENTITY harus menunjuk berkas kunci privat age." >&2
        exit 1
    fi
    age -d -i "$AGE_IDENTITY" -o "$WORK_DIR/backup.tar.gz" "$BACKUP_FILE"
elif [[ -n "$GPG_HOME" ]]; then
    GNUPGHOME="$GPG_HOME" gpg --batch --quiet --yes --decrypt --output "$WORK_DIR/backup.tar.gz" "$BACKUP_FILE"
else
    gpg --batch --quiet --yes --decrypt --output "$WORK_DIR/backup.tar.gz" "$BACKUP_FILE"
fi

EXTRACT_DIR="$WORK_DIR/extract"
mkdir -p "$EXTRACT_DIR"
chmod 700 "$EXTRACT_DIR"
tar -C "$EXTRACT_DIR" -xzf "$WORK_DIR/backup.tar.gz"

for required in database.pgdump private.tar.gz private-files.sha256 rowcounts.tsv checksums.sha256 MANIFEST; do
    if [[ ! -f "$EXTRACT_DIR/$required" ]]; then
        echo "Arsip backup tidak lengkap: $required hilang." >&2
        exit 1
    fi
done

echo "==> Memeriksa checksum arsip"
(
    cd "$EXTRACT_DIR"
    sha256sum -c checksums.sha256
)

echo "==> Memastikan database tujuan kosong"
existing_tables="$(psql -X -A -t -v ON_ERROR_STOP=1 \
    -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" \
    -c "SELECT count(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE'")"
if [[ "$existing_tables" != "0" ]]; then
    echo "Database $DB_NAME tidak kosong ($existing_tables tabel); gunakan database uji kosong." >&2
    exit 1
fi

echo "==> Menjalankan pg_restore"
pg_restore --no-owner --no-privileges --exit-on-error \
    -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" \
    "$EXTRACT_DIR/database.pgdump"

echo "==> Memeriksa jumlah baris tabel inti"
while IFS=$'\t' read -r table expected; do
    [[ -z "$table" ]] && continue
    actual="$(psql -X -A -t -v ON_ERROR_STOP=1 \
        -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" \
        -c "SELECT count(*) FROM public.${table}")"
    if [[ "$actual" != "$expected" ]]; then
        echo "Jumlah baris $table tidak cocok: backup=$expected restore=$actual" >&2
        exit 1
    fi
    echo "    $table: $actual baris"
done < "$EXTRACT_DIR/rowcounts.tsv"

echo "==> Memulihkan dan memeriksa checksum berkas privat"
install -d -m 700 "$RESTORE_DIR"
tar -C "$RESTORE_DIR" -xzf "$EXTRACT_DIR/private.tar.gz"
if [[ -s "$EXTRACT_DIR/private-files.sha256" ]]; then
    (
        cd "$RESTORE_DIR"
        sha256sum -c "$EXTRACT_DIR/private-files.sha256"
    )
fi

echo "RESTORE TEST OK: database $DB_NAME dan berkas privat $RESTORE_DIR cocok dengan backup."
