# AGENTS.md — Aturan Wajib Agen Coding VesaApp

Baca berkas ini sebelum mengerjakan task apa pun. `docs/TASKS.md` adalah rujukan implementasi utama; PRD ada di `docs/PRD___Sistem_Pencatatan_Usaha_Servis_dan_Instalasi_Keluarga__Draf_v1_0___export_.md`. Bila task, PRD, dan aturan ini bertentangan, berhenti dan tanyakan pemilik.

## 1. Lingkup dan Kejujuran

- Kerjakan satu task kecil per sesi sesuai ID di `docs/TASKS.md`; jangan menambah fitur di luar lingkup atau mendahului task lain tanpa izin.
- Jangan mengarang frontend, buat sesuai dengan referensi figcraft yang sudah dibuat di port 7979.
- Jangan mengklaim fitur, data, tes, bukti, atau hasil yang belum benar-benar ada/dijalankan. Laporkan apa adanya bila ada yang gagal atau belum diverifikasi.
- Jangan memalsukan hasil tes, menyembunyikan kegagalan, atau menandai kriteria penerimaan selesai tanpa bukti.
- Jangan mengubah kriteria penerimaan, tes, atau fixture hanya agar lulus. Perbaiki kode; bila spesifikasi yang salah, eskalasi ke pemilik.
- Jangan menghapus atau melemahkan tes yang ada. Tambah tes regresi untuk setiap perbaikan bug.
- Jangan mengarang keputusan produk. Bila PRD/`TASKS.md` ambigu, ada konflik status/aturan, atau butuh keputusan pemilik, tulis pertanyaan spesifik dan tunggu jawaban.

## 2. Git dan Atribusi

- Dilarang memakai `--no-verify`, `--force`/`--force-with-lease` ke branch bersama, `reset --hard` pada pekerjaan orang lain, atau menulis ulang riwayat yang sudah di-push tanpa izin.
- Jangan menambah trailer atau atribusi AI apa pun (`Co-authored-by`, `Generated-by`, `Claude`, `Codex`, `Copilot`, dan sejenisnya) di commit, PR, komentar, atau dokumen. Commit atas nama pengembang; `Signed-off-by` manusia diperbolehkan.
- Jangan commit `.env`, kunci, token, berkas ekspor, data asli, atau artefak rahasia. Periksa `git status`/diff sebelum commit.
- Lakukan implementasi GIT secara professional dengan branch baru dimerge ke main serta lakukan push rutin setiap beberapa task untuk menjaga keamanan dan dokumentasi kode.
- Pasang hook lokal sekali per klon dengan `composer hooks:install` (mengatur `core.hooksPath=scripts/hooks`). Hook `commit-msg` memanggil `scripts/ci/check-commit-message.sh`; CI memeriksa pesan, author, dan committer setiap commit yang di-push atau ada di PR. Branch protection wajib menolak push yang melewati hook.

## 3. Rahasia, Data, dan Privasi

- Rahasia hanya di `.env` server; jangan pernah menaruhnya di kode, bundle klien, log, fixture, tes, atau pesan error.
- Hanya variabel `VITE_*` bernilai publik yang boleh diekspos ke browser. Build produksi tanpa sourcemap.
- Jangan memakai data asli (nama, telepon, rekening, stempel, tanda tangan, dokumen asli) di repositori, demo, atau tes. Gunakan data fiktif.
- Perlakukan `raw_text`, `masked_text`, nomor telepon, token portal, dan audit sebagai data pribadi: masking/minimalkan, jangan catat ke log, dan patuhi retensi di `TASKS.md`.
- Portal klien hanya menerima data transaksinya sendiri lewat whitelist eksplisit; root/shared props portal terpisah dari admin.

## 4. Batas Browser (INV-11)

- Semua props Inertia dan data halaman adalah DTO/array eksplisit, bukan `Model::toArray()`.
- Shared props admin hanya `auth.user` (`id`, `name`, `email`, `role`), `nav.reviewCount`, dan `bot.health` bila task menambahkannya.
- Jangan pernah mengirim ke browser: `password`, `remember_token`, token/secret, `api_key`, biaya/margin, `snapshots.data`, `raw_text`/`masked_text`, data klien lain, atau field internal lain.
- Gunakan API Gateway yang proper dengan autentikasi dan rate limiter yang tepat
- Logika bisnis, otorisasi, dan perhitungan uang ada di server. Browser hanya menampilkan dan memformat tampilan.
- Pengecualian: data modal/margin boleh dikirim hanya ke halaman Documents/Show untuk admin (T-052).

## 5. Database dan Uang

- Perubahan skema hanya lewat migrasi Laravel, termasuk trigger SQL. Jangan mengubah DB manual.
- Peran runtime `vesa_app` berhak minimal; DDL dan pembersihan khusus lewat `vesa_migrator`/fungsi SECURITY DEFINER. Jangan memberi hak berlebih ke PUBLIC.
- Jangan menyusun SQL dengan penggabungan string; gunakan query builder/binding. Fungsi SECURITY DEFINER wajib `SET search_path` tetap dan mengutip nama objek.
- Nominal uang selalu integer rupiah; jangan memakai float untuk uang. Tampilan/parsing memakai Asia/Jakarta, penyimpanan waktu UTC.
- Operasi uang/dokumen dan penulisan entri harus transaksional lewat service/`EntryWriter`; jangan menulis langsung dari controller.
- Hormati penguncian dokumen dan append-only `payments`: perubahan dokumen bukan Draft hanya lewat fungsi/izin yang sah; koreksi pembayaran lewat pembalik.
- Alur Finalkan (nomor, snapshot, PDF, status) satu transaksi; kegagalan tidak boleh memakai nomor atau meninggalkan arsip parsial.
- Ekspor/backup harus memakai snapshot DB yang konsisten untuk dump dan CSV/JSON, terenkripsi, dan tidak pernah ditulis ke web root.

## 6. Bot, Antrean, dan AI

- Job antrean idempoten; sumber kebenaran status ada di DB, bukan memori proses. `pesan_masuk` disimpan sebelum membalas dengan `update_id` unik.
- Balasan bot dikirim lewat outbox transaksional (`outbound_messages`); kegagalan kirim setelah commit tidak boleh membatalkan/mengulang entri. 403 permanen, 429 mengikuti `retry_after`, retry di worker bukan adapter.
- Callback `c:` hanya untuk konfirmasi tertunda; tombol pasca-simpan memakai `j:`/`p:` dan divalidasi pemilik, status, serta versi.
- AI tidak punya tool; keluaran wajib divalidasi skema JSON ketat dan disanitasi (tanpa nomor telepon/field asing) sebelum disimpan. Parsing waktu salat dan header percakapan dilakukan kode.
- Proses ulang membuat versi baru tanpa menimpa edit manual tanpa perbandingan; preview basi/kedaluwarsa ditolak.

## 7. Keamanan Aplikasi

- Karena ini akan di jalankan di VPS tanpa docker jadi pastikan pembuatan kode dapat disesuaikan dengan kondisi tersebut agar tidak menimbulkan masalah saat deploy.
- Validasi input lewat Form Request, otorisasi lewat policy, dan batasi laju endpoint mahal/mutasi.
- Pertahankan header keamanan global (CSP, `nosniff`, frame, referrer, permissions, HSTS di HTTPS), sesi dengan batas idle/absolut, dan `APP_DEBUG=false` di produksi.
- Jangan menambah dependensi tanpa alasan tertulis dan audit (`composer audit`, `npm audit`). Pilih satu pustaka Telegram yang dibungkus adapter.
- Redaksi token portal di access log dan URL; jangan memakai URL publik untuk berkas privat.

## 8. Verifikasi Sebelum Selesai

- Jalankan lint, tes relevan (PostgreSQL nyata, bukan SQLite), `npm test`, dan build sesuai task. Laporkan perintah dan hasil sebenarnya.
- Periksa ulang diff, hak akses, kebocoran data ke browser/log, serta pembaruan `docs/TASKS.md` bila status task berubah.
- Bila ada yang tidak dapat diselesaikan atau butuh keputusan pemilik, tuliskan dengan jelas di laporan akhir.
