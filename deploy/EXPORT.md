# Ekspor Data Terenkripsi dan Uji Pemulihan VesaApp

Fitur ekspor membuat satu arsip terenkripsi berisi seluruh data aplikasi: dump PostgreSQL, salinan CSV/JSON per tabel, PDF final, aset profil usaha, dan manifest checksum. Arsip ditulis di luar web root (`storage/app/private/exports/`), diunduh admin lewat route terautentikasi, lalu disimpan di komputer pribadi.

Arsip memuat data pribadi (INV-10). Meskipun terenkripsi, jangan pernah mengunggah arsip ke CI, issue, repositori, atau kanal publik.

## 1. Isi arsip

Satu berkas `vesa-export-YYYYMMDD-HHMMSS.tar.age` (atau `.tar.gpg`) berisi:

| Path | Isi |
| --- | --- |
| `database.dump` | `pg_dump --format=custom --no-owner --no-privileges --snapshot=<id>` |
| `data/<tabel>.csv` | Semua tabel `public` (UTF-8, header, nilai mentah, urutan stabil) |
| `data/document_snapshots.json` | Snapshot dokumen dengan `data` sebagai JSON terstruktur |
| `data/business_profile.json` | Profil usaha tanpa path biner (path aset ada di manifest/dump) |
| `data/settings.json` | Pengaturan aplikasi |
| `data/prayer_times.json` | Jadwal waktu salat ringkas |
| `documents/final/**` | Semua PDF final yang dirujuk `document_snapshots.pdf_path` |
| `business-assets/**` | Semua aset profil usaha (termasuk versi lama yang masih dirujuk snapshot) |
| `manifest.json` | `format_version`, `created_at` UTC, migrasi terakhir, `trigger`, jumlah baris per tabel, daftar berkas dengan `sha256` dan ukuran, total ukuran, ID snapshot PostgreSQL |

Dump dan seluruh CSV/JSON diambil dari satu snapshot PostgreSQL (`REPEATABLE READ READ ONLY` + `pg_export_snapshot()`), sehingga tidak ada baris yang hanya muncul di salah satu artefak. Tidak ada `.env`, token bot, kunci Gemini, secret OAuth, atau kunci privat di arsip; rahasia hanya ada di `.env` server.

## 2. Kunci enkripsi

Ekspor memakai kunci publik yang sama dengan backup T-004. Kunci privat **tidak pernah** ada di VPS.

Siapkan kunci di komputer pribadi (lihat `deploy/BACKUP.md` bagian 1 untuk langkah lengkap):

```bash
age-keygen -o ~/vesa-backup-identity.txt
chmod 600 ~/vesa-backup-identity.txt
age-keygen -y ~/vesa-backup-identity.txt   # age1...
```

Isi `/etc/vesa/backup.env` (mode `600`, milik pengguna `vesa`) atau `.env` aplikasi dengan kunci publik:

```dotenv
VESA_BACKUP_ENCRYPTION=age
VESA_BACKUP_AGE_RECIPIENT=age1<kunci-publik-anda>
# atau:
# VESA_BACKUP_ENCRYPTION=gpg
# VESA_BACKUP_GPG_RECIPIENT=<fingerprint-atau-email>
```

Bila kunci publik belum dikonfigurasi, ekspor ditolak dengan pesan jelas dan tidak ada berkas plaintext atau terenkripsi yang tertinggal. Bila `VESA_BACKUP_AGE_IDENTITY` atau `VESA_BACKUP_GPG_PRIVATE_KEY` terdeteksi di server, ekspor juga ditolak.

## 3. Pemicu dan retensi

- **Manual**: Pengaturan → Ekspor data → "Buat ekspor sekarang" (hanya admin, dengan dialog konfirmasi). Route: `POST /pengaturan/ekspor`, unduh `GET /pengaturan/ekspor/{nama}/unduh`, hapus `DELETE /pengaturan/ekspor/{nama}`.
- **Terjadwal**: Scheduler Laravel menjalankan `data:export --actor=system` setiap tanggal 1 pukul 02.00 WIB (`withoutOverlapping`). Pastikan cron `schedule:run` aktif di VPS.
- **Retensi**: salinan di VPS disimpan maksimal 30 hari atau 3 ekspor terakhir (`VESA_EXPORT_RETENTION_DAYS`, `VESA_EXPORT_KEEP_LATEST` di `config/vesa.php`), dibersihkan `cleanupOld()`. Retensi hanya menghapus arsip ekspor; PDF final, aset, dan data dokumen tidak pernah disentuh.
- **Anggaran disk**: sebelum mulai, ekspor memperkirakan ukuran (database + berkas privat + 10% margin) dan menolak bila ruang kosong kurang dari 2× perkiraan.
- **Audit**: `data_export_created` (id, trigger, aktor, jumlah baris per tabel, ukuran, sha256 arsip terenkripsi — bukan isi), `data_export_downloaded`, `data_export_deleted`.

Salin arsip dari VPS ke komputer pribadi lewat unduhan admin atau `rsync`/`scp` terenkripsi, lalu hapus salinan server bila perlu. Jangan menyimpan arsip di repositori git.

## 4. Versi PostgreSQL

VesaApp menargetkan **PostgreSQL 17** (produksi dan lokal disarankan 17.12). Aturan versi:

- Biner `pg_dump`/`pg_restore` harus **sama atau lebih baru** dari versi server sumber.
- Server tujuan restore harus **sama atau lebih baru** major-nya dari server sumber (restore ke major lebih lama tidak didukung).
- CI memakai layanan `postgres:17` dan klien PostgreSQL 17; `deploy/provision.sh` memasang PostgreSQL 17 dari repositori PGDG.

## 5. Uji pemulihan

Backup atau ekspor tanpa uji restore dianggap gagal. Lakukan minimal **sebulan sekali** dan setelah perubahan skema, di mesin terpisah dengan kunci privat.

### Prasyarat mesin uji

- PostgreSQL 17 (server dan klien), peran `vesa_migrator` dengan hak `CREATEDB` atau database uji kosong yang sudah dibuat, peran `vesa_app`.
- `age` (atau `gpg`), `tar`, `php` CLI, `sha256sum`.
- Direktori storage kosong, mis. `/var/lib/vesa-restore/private`.
- Salinan arsip ekspor dan kunci privat (hapus kunci privat dari mesin uji setelah selesai).

Siapkan `/etc/vesa/restore.env` mode `600`:

```dotenv
VESA_RESTORE_DB_HOST=127.0.0.1
VESA_RESTORE_DB_PORT=5432
VESA_RESTORE_DB_USER=vesa_migrator
VESA_RESTORE_DB_PASSWORD=<password-vesa_migrator>
VESA_RESTORE_AGE_IDENTITY=/home/uji/vesa-backup-identity.txt
# Opsional untuk smoke check HTTP route dokumen final:
# VESA_RESTORE_SMOKE_URL=https://vesa-uji.example.id/dokumen/12/pdf
# VESA_RESTORE_SMOKE_COOKIE=vesa_session=...
# VESA_RESTORE_SMOKE_PDF_SHA256=<sha256 PDF dari manifest>
```

Buat database uji kosong bernama pola `vesa_*test*` (mis. `vesa_restore_test`), lalu jalankan:

```bash
deploy/restore-export-test.sh \
    /path/vesa-export-20261227-020000.tar.age \
    vesa_restore_test \
    /var/lib/vesa-restore/private
```

Skrip akan:

1. menolak target yang bukan database uji kosong (pola nama `vesa_*test*`, 0 tabel);
2. memastikan arsip tidak dapat didekripsi tanpa kunci;
3. mendekripsi dan mengekstrak ke direktori sementara mode `0700`;
4. memverifikasi `manifest.json`: `sha256` dan ukuran setiap berkas;
5. menjalankan `pg_restore --no-owner --no-privileges --exit-on-error` ke database uji;
6. memverifikasi jumlah baris setiap tabel dan jumlah/versi migrasi terakhir;
7. menyalin `documents/final/**` dan `business-assets/**` ke direktori storage tujuan dan memverifikasi `sha256`;
8. menjalankan smoke check HTTP opsional bila `VESA_RESTORE_SMOKE_URL` diisi.

Di aplikasi hasil restore, arahkan `storage/app/private` ke direktori storage tujuan dan verifikasi route dokumen final mengembalikan PDF dengan byte (sha256) identik dengan manifest.

Uji otomatis `tests/Feature/Export/RestoreExportTest.php` menjalankan siklus penuh (ekspor → dekripsi dengan kunci uji sementara → restore ke database kosong → perbandingan jumlah baris, sha256 PDF/aset, dan respons PDF route final) pada PostgreSQL CI dengan kunci uji yang dibuat saat tes, bukan kunci produksi.
