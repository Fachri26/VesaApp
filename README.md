# VesaApp

Aplikasi pencatatan usaha servis: bot Telegram untuk teknisi, web admin, dan portal klien baca-saja (Fase 4).

Acuan implementasi ada di `docs/TASKS.md` dan PRD di `docs/PRD___Sistem_Pencatatan_Usaha_Servis_dan_Instalasi_Keluarga__Draf_v1_0___export_.md`. Aturan wajib pengembang ada di `AGENTS.md`.

## Kebutuhan

- PHP 8.5 dengan ekstensi `pdo_pgsql`, `pgsql`, `intl`, `mbstring`, `openssl`, `fileinfo`, `zip`
- Composer 2
- Node.js 24 LTS (lihat `.nvmrc`)
- PostgreSQL 17 (disarankan 17.12, sama dengan target VPS)

## Pengembangan lokal

1. Salin `.env.example` menjadi `.env`, lalu isi kunci yang diperlukan. `.env` tidak pernah masuk repositori.
2. Isi koneksi PostgreSQL (`DB_CONNECTION=pgsql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`).
3. Jalankan:

```bash
composer install
php artisan key:generate
php artisan migrate
npm ci
npm run build
```

4. Jalankan tes:

```bash
php artisan test
npm test
```

## Catatan keamanan

- Rahasia hanya disimpan di `.env` server dan tidak boleh masuk kode, bundle klien, log, fixture, atau tes.
- Hanya variabel `VITE_*` bernilai publik yang boleh diekspos ke browser.
- Folder `asset/`, `storage/app/business-assets/`, `storage/app/private/`, dump, dan berkas ekspor sudah diabaikan git.
- Build produksi tidak menghasilkan sourcemap.
- Zona waktu aplikasi `UTC` untuk penyimpanan; logika bisnis dan tampilan memakai helper `App\Support\Wib` (`Asia/Jakarta`).
