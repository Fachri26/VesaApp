#!/usr/bin/env bash
# Uji restore arsip ekspor terenkripsi VesaApp ke database kosong dan direktori storage kosong.
# Jalankan di komputer/server uji dengan kunci privat; JANGAN menyimpan kunci privat di VPS.
# Pemakaian:
#   deploy/restore-export-test.sh <arsip> <db_kosong> <dir_storage>
# Contoh:
#   deploy/restore-export-test.sh vesa-export-20261227-020000.tar.age vesa_restore_test /var/lib/vesa-restore/private
set -euo pipefail
umask 077

usage() {
    echo "Pemakaian: $0 <berkas.tar.age|berkas.tar.gpg> <db_kosong_uji> <dir_storage>" >&2
}

if [[ $# -ne 3 ]]; then
    usage
    exit 2
fi

ARCHIVE="$1"
DB_NAME="$2"
STORAGE_DIR="$3"
ENV_FILE="${VESA_RESTORE_ENV:-/etc/vesa/restore.env}"

if [[ -f "$ENV_FILE" ]]; then
    # shellcheck disable=SC1090
    source "$ENV_FILE"
fi

DB_HOST="${VESA_RESTORE_DB_HOST:-127.0.0.1}"
DB_PORT="${VESA_RESTORE_DB_PORT:-5432}"
DB_USER="${VESA_RESTORE_DB_USER:-vesa_migrator}"
AGE_IDENTITY="${VESA_RESTORE_AGE_IDENTITY:-}"
GPG_HOME="${VESA_RESTORE_GNUPGHOME:-${GNUPGHOME:-}}"
SMOKE_URL="${VESA_RESTORE_SMOKE_URL:-}"
SMOKE_PDF_SHA256="${VESA_RESTORE_SMOKE_PDF_SHA256:-}"

if [[ ! -f "$ARCHIVE" ]]; then
    echo "Arsip ekspor tidak ditemukan: $ARCHIVE" >&2
    exit 1
fi

if [[ ! "$DB_NAME" =~ ^vesa_[a-z0-9_]*test[a-z0-9_]*$ ]]; then
    echo "Nama database tujuan harus database uji berpola vesa_*test*; ditolak: $DB_NAME" >&2
    exit 1
fi

if [[ -z "${VESA_RESTORE_DB_PASSWORD:-${PGPASSWORD:-}}" ]]; then
    echo "VESA_RESTORE_DB_PASSWORD wajib diisi di $ENV_FILE." >&2
    exit 1
fi
export PGPASSWORD="${VESA_RESTORE_DB_PASSWORD:-${PGPASSWORD:-}}"

for cmd in psql pg_restore tar sha256sum php; do
    if ! command -v "$cmd" >/dev/null 2>&1; then
        echo "Perintah $cmd tidak ditemukan." >&2
        exit 1
    fi
done

case "$ARCHIVE" in
    *.tar.age) ENCRYPTION="age" ;;
    *.tar.gpg) ENCRYPTION="gpg" ;;
    *)
        echo "Ekstensi arsip harus .tar.age atau .tar.gpg." >&2
        exit 1
        ;;
esac

WORK_DIR="$(mktemp -d "${TMPDIR:-/tmp}/vesa-restore-export.XXXXXX")"
cleanup() {
    rm -rf "$WORK_DIR"
}
trap cleanup EXIT
chmod 700 "$WORK_DIR"

echo "==> Memastikan arsip tidak dapat didekripsi tanpa kunci"
EMPTY_HOME="$WORK_DIR/no-key-home"
mkdir -p "$EMPTY_HOME"
chmod 700 "$EMPTY_HOME"

if [[ "$ENCRYPTION" == "age" ]]; then
    if ! command -v age >/dev/null 2>&1; then
        echo "Perintah age tidak ditemukan." >&2
        exit 1
    fi
    if env -u AGE_IDENTITY HOME="$EMPTY_HOME" XDG_CONFIG_HOME="$EMPTY_HOME/.config" \
        age -d -o /dev/null "$ARCHIVE" >/dev/null 2>&1; then
        echo "Arsip dapat didekripsi tanpa kunci; enkripsi tidak sah." >&2
        exit 1
    fi
else
    if ! command -v gpg >/dev/null 2>&1; then
        echo "Perintah gpg tidak ditemukan." >&2
        exit 1
    fi
    if GNUPGHOME="$EMPTY_HOME/gnupg" gpg --batch --quiet --yes \
        --decrypt --output /dev/null "$ARCHIVE" >/dev/null 2>&1; then
        echo "Arsip dapat didekripsi tanpa kunci; enkripsi tidak sah." >&2
        exit 1
    fi
fi

echo "==> Mendekripsi arsip ekspor"
TAR_FILE="$WORK_DIR/archive.tar"
if [[ "$ENCRYPTION" == "age" ]]; then
    if [[ -z "$AGE_IDENTITY" || ! -f "$AGE_IDENTITY" ]]; then
        echo "VESA_RESTORE_AGE_IDENTITY harus menunjuk berkas kunci privat age." >&2
        exit 1
    fi
    age -d -i "$AGE_IDENTITY" -o "$TAR_FILE" "$ARCHIVE"
elif [[ -n "$GPG_HOME" ]]; then
    GNUPGHOME="$GPG_HOME" gpg --batch --quiet --yes --decrypt --output "$TAR_FILE" "$ARCHIVE"
else
    gpg --batch --quiet --yes --decrypt --output "$TAR_FILE" "$ARCHIVE"
fi

EXTRACT_DIR="$WORK_DIR/extract"
mkdir -p "$EXTRACT_DIR"
chmod 700 "$EXTRACT_DIR"
tar -C "$EXTRACT_DIR" -xf "$TAR_FILE"

MANIFEST="$EXTRACT_DIR/manifest.json"
if [[ ! -f "$MANIFEST" ]]; then
    echo "Manifest arsip tidak ditemukan." >&2
    exit 1
fi

echo "==> Memverifikasi manifest: sha256 dan ukuran setiap berkas"
php -r '
$dir = $argv[1];
$manifest = json_decode((string) file_get_contents($dir."/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
if (($manifest["format_version"] ?? null) !== 1) { fwrite(STDERR, "Versi manifest tidak didukung.\n"); exit(1); }
foreach ($manifest["files"] as $file) {
    $path = (string) $file["path"];
    if ($path === "" || str_starts_with($path, "/") || str_contains($path, "..")) {
        fwrite(STDERR, "Path manifest tidak aman: $path\n"); exit(1);
    }
    $full = $dir."/".$path;
    if (!is_file($full)) { fwrite(STDERR, "Berkas hilang: $path\n"); exit(1); }
    if (filesize($full) !== (int) $file["size"]) { fwrite(STDERR, "Ukuran tidak cocok: $path\n"); exit(1); }
    if (hash_file("sha256", $full) !== $file["sha256"]) { fwrite(STDERR, "sha256 tidak cocok: $path\n"); exit(1); }
}
echo "    ".count($manifest["files"])." berkas cocok\n";
' "$EXTRACT_DIR"

php -r '
$manifest = json_decode((string) file_get_contents($argv[1]."/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
echo "migration\t".$manifest["migration"]."\n";
echo "migration_count\t".$manifest["migration_count"]."\n";
foreach ($manifest["tables"] as $table => $count) {
    echo "table\t".$table."\t".$count."\n";
}
foreach ($manifest["files"] as $file) {
    echo "file\t".$file["path"]."\t".$file["sha256"]."\n";
}
' "$EXTRACT_DIR" > "$WORK_DIR/manifest.tsv"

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
    "$EXTRACT_DIR/database.dump"

echo "==> Memeriksa jumlah baris setiap tabel dan jumlah migrasi"
EXPECTED_MIGRATION=""
EXPECTED_MIGRATION_COUNT=""
while IFS=$'\t' read -r kind a b; do
    case "$kind" in
        migration) EXPECTED_MIGRATION="$a" ;;
        migration_count) EXPECTED_MIGRATION_COUNT="$a" ;;
        table)
            actual="$(psql -X -A -t -v ON_ERROR_STOP=1 \
                -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" \
                -c "SELECT count(*) FROM public.\"${a}\"")"
            if [[ "$actual" != "$b" ]]; then
                echo "Jumlah baris $a tidak cocok: manifest=$b restore=$actual" >&2
                exit 1
            fi
            ;;
        file) ;;
    esac
done < "$WORK_DIR/manifest.tsv"

ACTUAL_MIGRATION_COUNT="$(psql -X -A -t -v ON_ERROR_STOP=1 \
    -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" \
    -c "SELECT count(*) FROM public.migrations")"
ACTUAL_MIGRATION="$(psql -X -A -t -v ON_ERROR_STOP=1 \
    -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" \
    -c "SELECT migration FROM public.migrations ORDER BY id DESC LIMIT 1")"

if [[ "$ACTUAL_MIGRATION_COUNT" != "$EXPECTED_MIGRATION_COUNT" || "$ACTUAL_MIGRATION" != "$EXPECTED_MIGRATION" ]]; then
    echo "Migrasi tidak cocok: manifest=$EXPECTED_MIGRATION ($EXPECTED_MIGRATION_COUNT), restore=$ACTUAL_MIGRATION ($ACTUAL_MIGRATION_COUNT)" >&2
    exit 1
fi
echo "    migrasi: $ACTUAL_MIGRATION ($ACTUAL_MIGRATION_COUNT baris)"

echo "==> Menyalin documents/final dan business-assets ke $STORAGE_DIR"
mkdir -p "$STORAGE_DIR"
chmod 700 "$STORAGE_DIR"

while IFS=$'\t' read -r kind path expected; do
    [[ "$kind" == "file" ]] || continue
    case "$path" in
        documents/final/*|business-assets/*) ;;
        *) continue ;;
    esac
    src="$EXTRACT_DIR/$path"
    dest="$STORAGE_DIR/$path"
    mkdir -p "$(dirname "$dest")"
    cp "$src" "$dest"
    actual="$(sha256sum "$dest" | awk '{print $1}')"
    if [[ "$actual" != "$expected" ]]; then
        echo "sha256 berkas hasil salin tidak cocok: $path" >&2
        exit 1
    fi
done < "$WORK_DIR/manifest.tsv"

if [[ -n "$SMOKE_URL" && -n "$SMOKE_PDF_SHA256" ]]; then
    if ! command -v curl >/dev/null 2>&1; then
        echo "Perintah curl tidak ditemukan untuk smoke check." >&2
        exit 1
    fi
    SMOKE_OUT="$WORK_DIR/smoke.pdf"
    curl -fsS -H "Cookie: ${VESA_RESTORE_SMOKE_COOKIE:-}" -o "$SMOKE_OUT" "$SMOKE_URL"
    ACTUAL_SMOKE="$(sha256sum "$SMOKE_OUT" | awk '{print $1}')"
    if [[ "$ACTUAL_SMOKE" != "$SMOKE_PDF_SHA256" ]]; then
        echo "Smoke check PDF tidak cocok: harapan=$SMOKE_PDF_SHA256 aktual=$ACTUAL_SMOKE" >&2
        exit 1
    fi
    echo "    smoke check PDF cocok"
fi

echo "RESTORE EXPORT TEST OK: database $DB_NAME dan storage $STORAGE_DIR cocok dengan manifest arsip ekspor."
