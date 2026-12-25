# Pemantauan VesaApp

Pemantauan minimum untuk VPS 2 GB / 25 GB tanpa Docker: uptime eksternal, endpoint kesehatan, ruang disk, RAM, dan rotasi log.

## 1. Endpoint kesehatan `/up`

`GET https://vesa.example.id/up` mengembalikan:

- `200` dengan body `{"status":"ok"}` saat database, disk, dan antrean sehat;
- `503` dengan body `{"status":"unavailable"}` saat salah satunya bermasalah.

Endpoint tidak mengembalikan versi aplikasi, versi PHP, nama host, rahasia, atau detail internal. Endpoint dibatasi laju `60` permintaan/menit per IP (`VESA_HEALTH_RATE_LIMIT` di `.env`), memakai header `Cache-Control: no-store`, dan tetap dapat diakses saat mode pemeliharaan. Pemeriksaan mencakup:

- database: koneksi `SELECT 1`;
- disk: ruang kosong di `VESA_HEALTH_DISK_PATH` (default `storage/`) minimal `VESA_HEALTH_MIN_FREE_BYTES` (default 1 GiB);
- antrean: koneksi antrean default dapat diakses dan ukurannya dapat dibaca (driver `database` memerlukan tabel `jobs`).

Uji manual:

```bash
curl -fsS -i https://vesa.example.id/up
```

## 2. Uptime eksternal

Pasang pemeriksa uptime eksternal (mis. Uptime Kuma di VPS lain, healthchecks.io, atau layanan sejenis) yang memeriksa `https://vesa.example.id/up` setiap 1–5 menit:

- status harus `200`;
- body harus tepat `{"status":"ok"}` (cek kata kunci `"status":"ok"`);
- kirim peringatan ke email/Telegram saat gagal 2–3 kali berturut-turut atau saat sertifikat TLS mendekati kedaluwarsa.

Jangan mengandalkan cron di VPS yang sama untuk mendeteksi VPS mati.

## 3. Ambang disk (peringatan sebelum 25 GB penuh)

VPS 25 GB harus memberi peringatan **sebelum** penuh:

- peringatan dini: pemakaian ≥ 20 GB atau sisa ≤ 5 GB;
- kritis: pemakaian ≥ 23 GB atau sisa ≤ 2 GB;
- `/up` mulai mengembalikan `503` bila sisa ruang di bawah `VESA_HEALTH_MIN_FREE_BYTES` (default 1 GiB).

Contoh pemeriksaan cron lokal (tambahkan ke crontab root, kirim ke kanal peringatan yang Anda pakai):

```bash
*/15 * * * * used_mb=$(df -Pm / | awk 'NR==2 {print $3}'); [ "$used_mb" -ge 20480 ] && logger -t vesa-monitor "PERINGATAN disk / terpakai ${used_mb} MB dari 25 GB"
```

Pantau juga pemakaian inode (`df -i /`) dan ukuran `/var/backups/vesa` serta `/var/log`.

## 4. RAM dan swap

VPS 2 GB memakai swap 1–2 GB sebagai cadangan. Pantau `free -m`, tekanan memori (`/proc/pressure/memory`), dan OOM killer:

```bash
free -m
cat /proc/pressure/memory
journalctl -k --since '24 hours ago' | grep -i -E 'oom|killed process' || true
```

Peringatan dini bila memori tersedia (`MemAvailable`) < 200 MB atau swap terpakai terus-menerus > 50%. Jangan menaikkan `pm.max_children` manual; ubah lewat provisioning agar tetap sesuai RAM.

## 5. Rotasi log

Konfigurasi `deploy/logrotate/vesa` dipasang ke `/etc/logrotate.d/vesa` oleh `deploy/provision.sh`:

- `/var/log/vesa/*.log` (mis. `scheduler.log`): harian, simpan 14 berkas terkompresi, mode `0640 vesa:vesa`;
- `/var/log/nginx/vesa.*.log`: harian, simpan 14 berkas terkompresi, reload Nginx lewat `USR1`.

Uji konfigurasi dan jalankan manual:

```bash
sudo logrotate -d /etc/logrotate.d/vesa
sudo logrotate -f /etc/logrotate.d/vesa
```

Log aplikasi Laravel di `storage/logs` dirotasi oleh Laravel (`LOG_CHANNEL=daily` bila ingin rotasi harian) atau pantau ukurannya; jangan biarkan log memenuhi disk. Jangan pernah mencatat token bot, secret webhook, token portal, atau isi pesan mentah ke log.

## 6. Pemeriksaan berkala

- `systemctl --failed`
- `systemctl status nginx "php8.5-fpm" postgresql supervisor fail2ban vesa-backup.timer`
- `systemctl list-timers vesa-backup.timer`
- `sudo bash deploy/restore-test.sh ...` (uji restore bulanan, lihat `deploy/BACKUP.md`)
