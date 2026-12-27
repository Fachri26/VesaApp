# Panduan Deploy VPS VesaApp

Panduan ini untuk VPS Ubuntu/Debian LTS tanpa Docker. Skrip `deploy/provision.sh` idempoten dan dapat dijalankan ulang setelah deploy artefak baru atau setelah migrasi yang menambah tabel.

## 1. Prasyarat

- VPS Ubuntu 24.04 LTS atau Debian dengan PHP 8.5 dari repositori Ondrej/Sury (skrip menambahkan repositori yang sesuai).
- Domain mengarah ke IP VPS dan port 22, 80, 443 terbuka di firewall penyedia.
- Akses SSH memakai kunci publik. Skrip akan mematikan login root dan login password.
- Artefak build dari CI sudah diekstrak ke `/var/www/vesa` (berisi `artisan`, `vendor/`, `public/build/`). **Jangan menjalankan `composer install` di VPS.**
- PostgreSQL 17 (skrip memasang PostgreSQL 17.12 dari repositori PGDG; versi klien dan server harus 17 atau lebih baru).

## 2. Siapkan konfigurasi deploy rahasia

Buat `/etc/vesa/deploy.env` dengan izin `600` milik root. Ganti semua nilai placeholder; jangan pernah commit berkas ini.

```bash
sudo install -d -m 700 /etc/vesa
sudo install -m 600 /dev/null /etc/vesa/deploy.env
sudo editor /etc/vesa/deploy.env
```

Isi:

```bash
VESA_DB_NAME=vesa
VESA_DB_MIGRATOR_PASSWORD='<password-panjang-migrator>'
VESA_DB_APP_PASSWORD='<password-panjang-aplikasi>'
VESA_APP_DIR=/var/www/vesa
VESA_SERVER_NAME=vesa.example.id
VESA_PHP_VERSION=8.5
VESA_TELEGRAM_MODE=webhook
VESA_SWAP_SIZE=2G
```

`VESA_TELEGRAM_MODE=polling` menyalakan proses `telegram:poll` di Supervisor; mode `webhook` membiarkannya mati.

## 3. Siapkan `.env` aplikasi

`.env` server hanya berisi rahasia runtime dan berizin `600` milik pengguna layanan `vesa`:

```bash
sudo install -m 600 -o vesa -g vesa /dev/null /var/www/vesa/.env
sudo -u vesa editor /var/www/vesa/.env
```

Minimal:

```dotenv
APP_NAME=VesaApp
APP_ENV=production
APP_KEY=<hasil php artisan key:generate --show>
APP_DEBUG=false
APP_URL=https://vesa.example.id
APP_TIMEZONE=Asia/Jakarta

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=vesa
DB_USERNAME=vesa_app
DB_PASSWORD=<password-aplikasi-yang-sama-dengan-deploy.env>

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database
LOG_CHANNEL=stack
LOG_LEVEL=warning

GOOGLE_CLIENT_ID=<client-id-oauth-produksi>
GOOGLE_CLIENT_SECRET=<client-secret-oauth-produksi>
GOOGLE_REDIRECT_URI=https://vesa.example.id/auth/google/callback
```

Jangan menaruh token bot, kunci AI, atau secret webhook di repositori atau di dalam bundle klien. Hanya variabel `VITE_*` publik yang boleh ada saat build CI.

### Login Google OAuth (produksi)

1. Di Google Cloud Console, buat OAuth client ID bertipe **Web application** khusus produksi (pisahkan dari client lokal). Isi **Authorized JavaScript origins** `https://vesa.example.id` dan **Authorized redirect URI** `https://vesa.example.id/auth/google/callback`; ganti `vesa.example.id` dengan domain sebenarnya. Alamat redirect harus persis sama dengan `GOOGLE_REDIRECT_URI` di `.env`.
2. Di **OAuth consent screen**, tambahkan scope `openid`, `email`, `profile`. Bila status masih **Testing**, daftarkan email admin sebagai test user; bila sudah **In production**, email admin tetap harus ada di tabel `users`.
3. Isi `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, dan `GOOGLE_REDIRECT_URI` di `/var/www/vesa/.env` (mode `600`, milik `vesa`). Jangan menaruh nilainya di repositori, tiket, atau log.
4. Muat ulang konfigurasi dan daftarkan akun admin yang diizinkan:

```bash
sudo -u vesa /usr/bin/php8.5 /var/www/vesa/artisan config:clear
sudo -u vesa /usr/bin/php8.5 /var/www/vesa/artisan users:add admin@contoh.id --role=admin
```

5. Login hanya berjalan lewat HTTPS karena cookie sesi produksi bertanda `secure`. Bila callback gagal, periksa `/var/log/vesa/` dan pastikan redirect URI di Google Console sama persis dengan `APP_URL` + `/auth/google/callback`.

## 4. Jalankan provisioning

```bash
cd /var/www/vesa
sudo bash deploy/provision.sh
```

Skrip:

- memasang Nginx, PHP 8.5 FPM + OPcache, PostgreSQL, Supervisor, cron, UFW, fail2ban, dan unattended-upgrades;
- menghitung `pm.max_children` dari RAM (`(RAM_MB - 768) / 50`, minimal 2) dan membuat swap 1–2 GB;
- mengaktifkan firewall setelah aturan SSH/HTTP/HTTPS terpasang;
- membuat pengguna non-root `vesa`, direktori privat, dan `.env` mode 600;
- membatasi PostgreSQL ke `listen_addresses='localhost'` dan menjalankan `deploy/postgres/roles.sql.tpl` untuk peran `vesa_migrator` dan `vesa_app`;
- memasang konfigurasi Nginx TLS, header keamanan, penolakan dotfile, larangan eksekusi PHP di storage/unggahan, serta redaksi access log untuk `/s/` dan `/portal/`;
- memasang pool PHP-FPM `vesa`, worker Supervisor, dan cron `schedule:run`;
- membuat sertifikat self-signed di `/etc/ssl/vesa/` bila belum ada.

Jalankan sekali lagi untuk memverifikasi idempotensi:

```bash
sudo bash deploy/provision.sh
```

### Sertifikat TLS tepercaya

Sertifikat self-signed hanya untuk bootstrap. Ganti dengan sertifikat Let's Encrypt (mis. `certbot certonly --webroot -w /var/www/letsencrypt -d vesa.example.id`) lalu arahkan `ssl_certificate` dan `ssl_certificate_key` di `/etc/nginx/sites-available/vesa.conf` ke sertifikat tersebut, kemudian:

```bash
sudo nginx -t && sudo systemctl reload nginx
```

## 5. Migrasi dan seed sebagai `vesa_migrator`

Runtime aplikasi memakai `vesa_app` (tanpa DDL). Migrasi dijalankan terpisah dengan `vesa_migrator`:

```bash
sudo install -m 600 -o vesa -g vesa /dev/null /etc/vesa/migrate.env
sudo -u vesa editor /etc/vesa/migrate.env
```

Isi `/etc/vesa/migrate.env`:

```dotenv
DB_USERNAME=vesa_migrator
DB_PASSWORD=<password-migrator-yang-sama-dengan-deploy.env>
```

Jalankan:

```bash
sudo -u vesa bash -c 'set -a; . /etc/vesa/migrate.env; set +a; cd /var/www/vesa && /usr/bin/php8.5 artisan migrate --force'
sudo -u vesa bash -c 'set -a; . /etc/vesa/migrate.env; set +a; cd /var/www/vesa && /usr/bin/php8.5 artisan db:seed --class=SettingsSeeder --force'
```

Setelah setiap migrasi yang menambah tabel (termasuk tabel dokumen/pembayaran T-040/T-041), jalankan ulang `sudo bash deploy/provision.sh` agar `roles.sql.tpl` menerapkan hak minimal ke tabel baru. Skrip idempoten; tidak perlu menjalankan ulang migrasi.

## 6. Verifikasi

```bash
# Hanya 22, 80, 443, dan PostgreSQL di 127.0.0.1:5432
sudo ss -tlnp

# Aturan firewall
sudo ufw status verbose

# Layanan
systemctl status nginx "php8.5-fpm" postgresql supervisor fail2ban

# Cron scheduler tercatat
cat /etc/cron.d/vesa-scheduler

# Header keamanan dan tanpa X-Powered-By
curl -k -I https://vesa.example.id/
curl -k -I https://vesa.example.id/.env
curl -k -I https://vesa.example.id/.git/config
```

Uji hak akses peran aplikasi (gunakan password `vesa_app` dari berkas rahasia):

```bash
PGPASSWORD='<password-aplikasi>' psql -h 127.0.0.1 -U vesa_app -d vesa -c 'CREATE TABLE uji_ddl (id int);'   # harus gagal
PGPASSWORD='<password-aplikasi>' psql -h 127.0.0.1 -U vesa_app -d vesa -c "INSERT INTO audit_logs (actor, action, changes) VALUES ('uji', 'uji', '{}');"
PGPASSWORD='<password-aplikasi>' psql -h 127.0.0.1 -U vesa_app -d vesa -c "UPDATE audit_logs SET actor = 'x' WHERE action = 'uji';" # harus gagal
PGPASSWORD='<password-aplikasi>' psql -h 127.0.0.1 -U vesa_app -d vesa -c "DELETE FROM audit_logs WHERE action = 'uji';"         # harus gagal
```

Cek access log setelah membuka `/s/<token>` dan `/portal/<token>`:

```bash
sudo tail -n 20 /var/log/nginx/vesa.access.log
```

Token tidak boleh muncul; path tersebut tercatat sebagai `/s/[REDACTED]` atau `/portal/[REDACTED]`.

## 7. Scheduler dan zona waktu

Cron hanya memicu `php artisan schedule:run` setiap menit. `routes/console.php` memanggil `Schedule::useTimezone('Asia/Jakarta')`, sehingga jadwal bisnis dihitung dalam WIB. Aplikasi dan database tetap menyimpan waktu dalam UTC; tampilan/logika memakai helper `App\Support\Wib`.

## 8. Catatan keamanan operasional

- Jangan menyalin `.env`, `/etc/vesa/deploy.env`, `/etc/vesa/migrate.env`, atau dump database ke repositori, tiket, atau log.
- `vesa_migrator` hanya untuk migrasi/DDL dan tidak dipakai runtime. `vesa_app` tidak memiliki DDL, kepemilikan tabel, hak `UPDATE`/`DELETE` pada `audit_logs`/`entry_versions`, hak tulis pada `document_edit_grants`, `document_snapshots`, `document_counters`, atau `UPDATE`/`DELETE` pada `payments`.
- Skrip provisioning tidak mencetak nilai rahasia. Pastikan `/etc/vesa/deploy.env` dan `/etc/vesa/migrate.env` tetap mode `600`.
- Backup terenkripsi, salinan luar VPS, dan uji restore dijelaskan di `deploy/BACKUP.md`. Timer `vesa-backup.timer` baru aktif setelah `/etc/vesa/backup.env` berisi kunci publik dan kredensial backup.
- Pemantauan uptime, disk, RAM, dan rotasi log dijelaskan di `deploy/monitoring/README.md`.
