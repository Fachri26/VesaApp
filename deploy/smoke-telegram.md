# Smoke Test Bot Telegram Asli (T-055)

Prosedur ini adalah butir manual M2 di `docs/ACCEPTANCE-MVP.md`. Tujuannya membuktikan bot Telegram asli bekerja dari HP teknisi: webhook/polling menerima pesan, balasan masuk, notifikasi aktif, dan entri tersimpan di web.

**Status pelaksanaan: BELUM DIJALANKAN.** Isi bagian bukti hanya setelah prosedur benar-benar dijalankan di VPS/perangkat nyata. Jangan menandai lulus berdasarkan tes palsu di CI.

## 1. Prasyarat (butuh VPS)

- VPS dengan aplikasi ter-deploy (`deploy/DEPLOY.md`), HTTPS aktif, dan worker antrean + scheduler berjalan (`deploy/supervisor`, `deploy/cron`).
- Bot Telegram baru khusus uji atau bot produksi; token hanya di `/var/www/vesa/.env` server (jangan pernah ditempel ke repositori, chat, atau log).
- ID Telegram teknisi uji dimasukkan ke tabel `telegram_users` dengan `started_at` terisi dan `revoked_at` NULL. Gunakan akun/HP teknisi uji, bukan akun asing.
- Data uji fiktif (nama klien, nomor, nominal fiktif). Jangan memakai data pelanggan asli untuk smoke test.
- Akses admin web untuk memeriksa hasil.

## 2. Konfigurasi server

1. Pastikan `.env` server memuat `TELEGRAM_BOT_TOKEN`, mode webhook atau polling sesuai `VESA_TELEGRAM_MODE`, dan `TELEGRAM_WEBHOOK_SECRET` acak panjang. Jangan mencetak nilai rahasia ke terminal bersama atau menyimpannya di repositori.
2. Untuk mode webhook, daftarkan URL webhook ke Telegram dengan secret token yang sama, lalu pastikan `getWebhookInfo` tidak melaporkan error.
3. Untuk mode polling, pastikan layanan `telegram:poll` aktif di Supervisor dan tidak ada webhook aktif yang bentrok.
4. Pastikan `php artisan queue:work`/Supervisor dan cron `schedule:run` aktif.
5. Minta teknisi uji mengirim `/start` ke bot dari HP dan pastikan baris `telegram_users.started_at` terisi (bukan NULL) serta `revoked_at` NULL.
6. Pastikan notifikasi Telegram untuk chat bot aktif di HP teknisi (bukan dibisukan).

## 3. Langkah uji dari HP teknisi

Catat hasil setiap langkah di bagian 5. Gunakan teks fiktif berikut atau variasi fiktif lain.

1. **Jadwal**: kirim `[27/12, 09:00] Teknisi: besok jam 10 servis laptop Bu Contoh`.
   - Bot membalas dengan ringkasan jadwal dan kode `J-<n>`.
   - Notifikasi masuk ke HP; buka `/jadwal` di web dan pastikan jadwal tersimpan dengan klien dan waktu benar.
2. **Pengeluaran**: kirim `beli RAM 8GB 250rb`.
   - Bot membalas konfirmasi/entri pengeluaran; buka `/pengeluaran` dan pastikan nominal integer Rp 250.000.
3. **Obrolan santai**: kirim `halo, apa kabar?`.
   - Tidak ada entri baru di jadwal/pengeluaran; bot memberi tahu tidak ada yang terdeteksi.
4. **Pesan panjang**: kirim tempelan panjang melewati ambang (±4.000 karakter) berisi satu jadwal fiktif.
   - Bot mengirim peringatan dan tombol konfirmasi; belum ada jadwal tersimpan sebelum tombol ditekan.
   - Tekan tombol konfirmasi di HP; jadwal tersimpan satu kali dan tidak dobel bila tombol ditekan lagi.
5. **Kirim ulang update yang sama** (jika memungkinkan dari log/webhook) atau tempel teks yang sama dua kali:
   - Hanya satu entri yang dibuat; tempelan ganda dibalas "Sudah tercatat sebagai J-<n>".
6. **Pengingat pagi**: pastikan jadwal hari ini berstatus terjadwal dan `reminder_enabled` aktif; tunggu jadwal `reminders:dispatch` (atau jalankan sekali di server untuk uji terkontrol) dan pastikan pesan pengingat masuk ke HP.
7. **Kegagalan kirim**: bila ada pesan gagal di `outbound_messages`, pastikan entri tetap tersimpan dan tidak digandakan saat worker mencoba ulang; 403 permanen ditandai gagal tanpa retry.

## 4. Pemeriksaan keamanan dan privasi

- Pastikan token bot, secret webhook, dan isi pesan pribadi tidak muncul di log aplikasi, log Nginx, screenshot, atau dokumen bukti.
- Jangan mengunggah tangkapan layar yang memuat nomor telepon asli, nama pelanggan asli, atau token.
- Setelah selesai, hapus data uji fiktif bila perlu dan cabut akses akun uji bila tidak dipakai lagi.

## 5. Bukti pelaksanaan (isi setelah dijalankan)

| Butir | Hasil | Tanggal | Pelaksana | Bukti (tautan berkas/tiket) |
| --- | --- | --- | --- | --- |
| Bot menerima pesan dan membalas dari HP teknisi | Belum dijalankan | | | |
| Notifikasi Telegram aktif | Belum dijalankan | | | |
| Jadwal tersimpan benar | Belum dijalankan | | | |
| Pengeluaran tersimpan benar | Belum dijalankan | | | |
| Obrolan santai tidak membuat entri | Belum dijalankan | | | |
| Pesan panjang menunggu konfirmasi lalu tersimpan sekali | Belum dijalankan | | | |
| Tempelan ganda dibalas sudah tercatat | Belum dijalankan | | | |
| Pengingat pagi masuk ke HP | Belum dijalankan | | | |
| Tidak ada rahasia/data pribadi di bukti | Belum dijalankan | | | |

Tanda tangan pemilik/teknisi: ____________________  Tanggal: ____________
