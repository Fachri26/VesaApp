# Backup Terenkripsi dan Uji Restore VesaApp

Backup harian mencakup database PostgreSQL (`pg_dump -Fc`) dan `storage/app/private` (PDF final, profil usaha, dan berkas privat lain). Keduanya diarsipkan, diberi checksum, lalu dienkripsi dengan **kunci publik** sebelum meninggalkan VPS. Kunci privat tidak pernah disimpan di VPS.

Dump berisi data pribadi (INV-10): jangan pernah commit, mengunggah ke CI, atau mengirim ke kanal publik.

## 1. Siapkan kunci di komputer pribadi

Pilih salah satu: `age` (disarankan) atau GPG.

### age

Di komputer pribadi (bukan VPS):

```bash
age-keygen -o ~/vesa-backup-identity.txt
chmod 600 ~/vesa-backup-identity.txt
age-keygen -y ~/vesa-backup-identity.txt   # kunci publik "age1..."
```

Simpan `vesa-backup-identity.txt` hanya di komputer pribadi/penyimpanan terenkripsi. Salin kunci publik `age1...` ke `/etc/vesa/backup.env` di VPS.

### GPG

Di komputer pribadi:

```bash
gpg --full-generate-key   # tanpa passphrase atau dengan passphrase yang aman
gpg --armor --export <email-atau-fingerprint> > vesa-backup-public.asc
```

Impor kunci publik ke keyring pengguna layanan `vesa` di VPS dan pastikan tidak ada kunci privat di sana:

```bash
sudo -u vesa gpg --import vesa-backup-public.asc
sudo -u vesa gpg --list-secret-keys   # harus kosong
```

Skrip `deploy/backup.sh` menolak berjalan bila mendeteksi kunci privat GPG di VPS.

## 2. Konfigurasi backup di VPS

Buat `/etc/vesa/backup.env` mode `600` milik pengguna layanan `vesa` agar unit systemd non-root dapat membacanya:

```bash
sudo install -m 600 -o vesa -g vesa /dev/null /etc/vesa/backup.env
sudo -u vesa editor /etc/vesa/backup.env
```

Contoh isi (pilih salah satu mode enkripsi):

```dotenv
VESA_APP_DIR=/var/www/vesa
VESA_BACKUP_DIR=/var/backups/vesa
VESA_BACKUP_RETENTION_DAYS=30
VESA_DB_HOST=127.0.0.1
VESA_DB_PORT=5432
VESA_DB_NAME=vesa
VESA_DB_USER=vesa_app
VESA_DB_PASSWORD=<password-aplikasi-yang-sama-dengan-deploy.env>

VESA_BACKUP_ENCRYPTION=age
VESA_BACKUP_AGE_RECIPIENT=age1<kunci-publik-anda>
# atau:
# VESA_BACKUP_ENCRYPTION=gpg
# VESA_BACKUP_GPG_RECIPIENT=<fingerprint-atau-email>
```

Jangan pernah menaruh kunci privat (`VESA_BACKUP_AGE_IDENTITY`, `VESA_BACKUP_GPG_PRIVATE_KEY`, atau berkas kunci) di VPS.

Jalankan manual untuk memverifikasi:

```bash
sudo systemctl start vesa-backup.service
sudo journalctl -u vesa-backup.service -n 50 --no-pager
sudo ls -lh /var/backups/vesa
```

Hasil yang diharapkan: satu berkas `vesa-backup-YYYY-MM-DD.tar.age` (atau `.tar.gpg`) per hari, mode `600`, berisi dump terenkripsi dan arsip berkas privat. Menjalankan ulang pada hari yang sama menimpa berkas hari itu secara atomik, bukan menambah berkas baru.

## 3. Jadwal harian (systemd timer)

Unit tersedia di `deploy/systemd/vesa-backup.service` dan `deploy/systemd/vesa-backup.timer` dan dipasang oleh `deploy/provision.sh`. Timer berjalan pukul 02:30 UTC (09:30 WIB) setiap hari dengan `Persistent=true`.

Pasang manual bila perlu:

```bash
sudo sed "s|{{APP_DIR}}|/var/www/vesa|g" deploy/systemd/vesa-backup.service \
    | sudo tee /etc/systemd/system/vesa-backup.service >/dev/null
sudo install -m 644 deploy/systemd/vesa-backup.timer /etc/systemd/system/vesa-backup.timer
sudo systemctl daemon-reload
sudo systemctl enable --now vesa-backup.timer
systemctl list-timers vesa-backup.timer
```

Timer hanya diaktifkan provisioning bila `/etc/vesa/backup.env` sudah ada.

## 4. Salinan di luar VPS dan retensi 30 hari

Skrip menyimpan salinan terenkripsi di `/var/backups/vesa` dan menghapus berkas yang lebih tua dari 30 hari. Salinan di luar VPS ditarik ke komputer pribadi (atau penyimpanan privat terenkripsi), bukan ke repositori git:

```bash
# Di komputer pribadi, mis. lewat cron/rsync harian:
rsync -av --delete -e ssh vesa@vesa.example.id:/var/backups/vesa/ ~/vesa-backups/
# Hapus salinan lokal yang lebih tua dari 30 hari:
find ~/vesa-backups -maxdepth 1 -type f -name 'vesa-backup-*.tar.*' -mtime +30 -delete
```

Karena berkas sudah terenkripsi dengan kunci publik, VPS hanya memegang ciphertext. Simpan kunci privat terpisah dari salinan backup. Repositori git tidak cocok untuk retensi 30 hari karena riwayatnya tersimpan selamanya.

## 5. Uji restore bulanan ke server kosong

Backup tanpa uji restore dianggap gagal. Lakukan minimal sebulan sekali dan setelah perubahan skema:

1. Siapkan server uji bersih (atau database kosong di server uji) dengan PostgreSQL 15+, peran `vesa_migrator`/`vesa_app`, dan direktori tujuan berkas privat yang kosong.
2. Salin satu berkas backup terenkripsi dan kunci privat ke server uji (kunci privat hanya untuk pengujian, lalu hapus).
3. Siapkan `/etc/vesa/restore.env` mode `600` di server uji:

```dotenv
VESA_RESTORE_DB_HOST=127.0.0.1
VESA_RESTORE_DB_PORT=5432
VESA_RESTORE_DB_NAME=vesa_restore_test
VESA_RESTORE_DB_USER=vesa_migrator
VESA_RESTORE_DB_PASSWORD=<password-migrator-server-uji>
VESA_RESTORE_PRIVATE_DIR=/var/lib/vesa-restore/private
VESA_RESTORE_AGE_IDENTITY=/root/vesa-backup-identity.txt
# Untuk GPG, gunakan keyring berisi kunci privat:
# VESA_RESTORE_GNUPGHOME=/root/.gnupg
```

4. Jalankan:

```bash
bash deploy/restore-test.sh /path/vesa-backup-YYYY-MM-DD.tar.age
```

Skrip akan:

- membuktikan backup **gagal didekripsi tanpa kunci** (menggunakan home/keyring kosong);
- mendekripsi arsip dan memeriksa checksum `database.pgdump` serta `private.tar.gz`;
- menolak database tujuan yang tidak kosong;
- menjalankan `pg_restore` ke database kosong;
- membandingkan jumlah baris tabel inti (`users`, `telegram_users`, `settings`, `clients`, `contacts`, `schedules`, `pengingat_log`, `pesan_masuk`, `parse_results`, `entry_versions`, `audit_logs`, `outbound_messages`) dengan catatan backup;
- memulihkan berkas privat dan memeriksa checksum setiap berkas.

Keluaran akhir yang diharapkan: `RESTORE TEST OK`.

Catat tanggal, berkas backup, dan hasil uji restore di catatan operasional. Hapus kunci privat dan data uji dari server uji setelah selesai.

## 6. Rotasi dan pencabutan kunci

- Untuk mengganti kunci age/GPG: buat pasangan kunci baru di komputer pribadi, perbarui kunci publik di `/etc/vesa/backup.env`, lalu jalankan backup manual. Backup lama tetap memerlukan kunci lama untuk diuji restore sampai masa retensi 30 hari berakhir.
- Bila kunci privat diduga bocor: buat kunci baru, perbarui konfigurasi, hapus backup lama setelah uji restore, dan pertimbangkan menghapus ciphertext lama di penyimpanan pribadi.
