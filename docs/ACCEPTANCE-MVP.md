# Uji Penerimaan MVP VesaApp (T-055)

Dokumen ini adalah matriks kriteria penerimaan MVP (PRD §12) terhadap suite `tests/Acceptance/` dan daftar cek manual. Status di dokumen ini hanya ditulis **lulus** bila perintah atau butir tersebut benar-benar sudah dijalankan dan hasilnya ada. Butir yang belum dijalankan atau belum dapat diuji ditandai **belum teruji** / **belum dijalankan**.

## 1. Lingkungan dan hasil nyata

- Tanggal verifikasi otomatis: **2026-12-27** (waktu lokal pengembang).
- Kode yang diuji: commit `2f5fe11` (job CI `acceptance` sudah ada; dokumen ini dan uji mutasi dijalankan setelahnya tanpa mengubah kode aplikasi).
- Lingkungan lokal: PHP 8.5.5, PostgreSQL 17.12 (server dan klien), `age` 1.4.0, Windows.
- Perintah acceptance:
  - `php -d memory_limit=1G vendor/bin/phpunit -c phpunit.acceptance.xml --testdox` → **54 tes, 1962 asersi, 3 incomplete, 56,918 detik**.
  - `php -d memory_limit=1G artisan test --group=acceptance` → **51 lulus, 3 incomplete, 1962 asersi, 65,14 detik**.
- Tiga tes *incomplete* (memang ditandai belum teruji, bukan lulus):
  1. `BrowserBoundaryAcceptanceTest::test_portal_belum_ada_ditandai_belum_teruji` — portal klien T-058 belum ada.
  2. `ConflictAcceptanceTest::test_k4_belum_teruji` — K4 (tabrakan jadwal) belum diuji khusus di kelas acceptance ini.
  3. `ReminderAcceptanceTest::test_pengingat_30_menit_susulan_30_belum_teruji_sampai_t057` — pengingat 30 menit T-057 belum ada.
- Job CI `acceptance` di `.github/workflows/ci.yml` memakai layanan `postgres:16`, klien PostgreSQL 16, dan `age`, dengan `php artisan test --group=acceptance` dan batas waktu 15 menit. **Job ini belum dijalankan di GitHub Actions** karena branch belum di-push; verifikasi di atas memakai PostgreSQL 17.12 lokal. Job lama tidak diubah.

## 2. Matriks kriteria penerimaan PRD §12

| # | Kriteria §12 | Bukti otomatis / manual | Status | Tanggal / bukti |
| --- | --- | --- | --- | --- |
| 1 | Parser: "Rabu, abis zuhur" diganti "abis ashar" → Rabu terdekat setelah Ashar; jam 1–6 tanpa keterangan → sore; percakapan tanpa kesepakatan tidak membuat jadwal | `ParserAcceptanceTest::test_prayer_times_and_setengah_2_are_resolved_to_wib`, `ParserAcceptanceTest::test_small_talk_and_no_agreement_create_no_entry` | Lulus | 2026-12-27, run acceptance di §1 |
| 2 | Parser: tempelan obrolan santai tanpa jadwal/uang tidak membuat entri dan bot memberi tahu tidak ada yang terdeteksi | `ParserAcceptanceTest::test_small_talk_and_no_agreement_create_no_entry` | Lulus | 2026-12-27, run acceptance di §1 |
| 3 | Parser: "setengah 2" → 13.30, "250rb" dan "1,5jt" dinormalkan, "siang" tanpa jam → jadwal tentatif | `ParserAcceptanceTest::test_prayer_times_and_setengah_2_are_resolved_to_wib`, `ParserAcceptanceTest::test_250rb_and_1_5jt_are_integers_and_siang_is_tentative` | Lulus | 2026-12-27, run acceptance di §1 |
| 4 | Header `[bulan/hari, jam] Nama: isi` tanpa tahun terbaca benar, termasuk tahun dan urutan hari-bulan | `ParserAcceptanceTest::test_header_formats_are_parsed_across_whatsapp_devices` | Lulus | 2026-12-27, run acceptance di §1 |
| 5 | Idempotensi: update Telegram sama dikirim dua kali, termasuk hampir bersamaan, menghasilkan satu entri | `BotFlowAcceptanceTest::test_duplicate_update_sequentially_stores_one_message_and_one_schedule`, `BotFlowAcceptanceTest::test_concurrent_duplicate_update_stores_one_message_and_creates_one_schedule`; tempelan ganda K7: `BotFlowAcceptanceTest::test_duplicate_paste_k7_replies_already_recorded_with_schedule_code` | Lulus | 2026-12-27, run acceptance di §1 |
| 6 | Penerimaan: webhook tanpa secret token benar ditolak; akun tidak terdaftar diabaikan | `AccessAcceptanceTest::test_webhook_tanpa_secret_atau_secret_salah_ditolak`, `AccessAcceptanceTest::test_pengirim_tak_terdaftar_diabaikan_dan_dicatat_ringkas`, `BotFlowAcceptanceTest::test_webhook_rejects_missing_secret_and_ignores_unregistered_sender` | Lulus | 2026-12-27, run acceptance di §1 |
| 7 | Pesan panjang melewati ambang memicu peringatan dan konfirmasi sebelum disimpan | `AccessAcceptanceTest::test_pesan_panjang_wajib_konfirmasi_sebelum_disimpan`, `BotFlowAcceptanceTest::test_long_message_warns_and_waits_for_confirmation_before_saving` | Lulus | 2026-12-27, run acceptance di §1 |
| 8 | Konfirmasi tidak dijawab 12 jam muncul di web berstatus "Menunggu konfirmasi" dan tidak hilang | `BotFlowAcceptanceTest::test_unanswered_confirmation_expires_to_menunggu_konfirmasi_and_is_excluded_from_cash_and_receivables` | Lulus | 2026-12-27, run acceptance di §1 |
| 9 | Uang: total invoice, pembayaran sebagian, umur piutang cocok hitungan manual; nominal selalu bilangan bulat | `DocumentMoneyAcceptanceTest::test_dp_pelunasan_dan_kwitansi_pelunasan_menghitung_pemasukan_sekali`, `DocumentMoneyAcceptanceTest::test_umur_piutang_kelompok_nol_tujuh_delapan_tiga_puluh_dan_lebih_tiga_puluh` | Lulus | 2026-12-27, run acceptance di §1 |
| 10 | Uang: invoice Rp 575.000, DP Rp 200.000, pelunasan Rp 375.000, kwitansi pelunasan → pemasukan Rp 575.000, bukan Rp 950.000 | `DocumentMoneyAcceptanceTest::test_dp_pelunasan_dan_kwitansi_pelunasan_menghitung_pemasukan_sekali`, `MvpJourneyAcceptanceTest::test_jalur_mvp_dari_bot_hingga_dokumen_pembayaran_dan_laporan` | Lulus | 2026-12-27, run acceptance di §1 |
| 11 | Finalkan: unduhan berulang invoice terkirim menghasilkan PDF identik; pembuatan PDF gagal → tetap Draft dan tidak ada nomor terpakai | `DocumentMoneyAcceptanceTest::test_unduhan_berulang_pdf_final_identik`, `DocumentMoneyAcceptanceTest::test_kegagalan_pdf_mempertahankan_draft_tanpa_memakai_nomor` | Lulus | 2026-12-27, run acceptance di §1 |
| 12 | Penguncian: UPDATE langsung kolom isi invoice Terkirim ditolak database; perubahan status lewat fungsi sah berhasil dan tercatat | `DocumentLockAcceptanceTest::test_update_langsung_invoice_terkirim_ditolak_dan_transisi_sah_lewat_fungsi_tercatat` | Lulus | 2026-12-27, run acceptance di §1 |
| 13 | Dokumen: nomor tidak ganda, terbilang benar pada contoh angka, stempel dan tanda tangan tidak menimpa teks | `DocumentMoneyAcceptanceTest::test_dua_puluh_finalisasi_paralel_menghasilkan_dua_puluh_nomor_unik`, `DocumentMoneyAcceptanceTest::test_terbilang_contoh_angka`, `DocumentMoneyAcceptanceTest::test_stempel_dan_tanda_tangan_berada_di_area_gambar_terpisah_dari_teks`; perbandingan visual PDF = butir manual M1 | Otomatis lulus; visual **belum dijalankan** | 2026-12-27 (otomatis); M1 belum ada bukti |
| 14 | Portal: token klien A tidak dapat membuka data klien B, halaman tidak memuat biaya modal/laba, token dicabut ditolak | Portal klien belum diimplementasikan (T-058); `BrowserBoundaryAcceptanceTest::test_portal_belum_ada_ditandai_belum_teruji` | **Belum teruji** (incomplete, menunggu T-058) | 2026-12-27, incomplete di run §1 |
| 15 | Akses: akun Google tidak terdaftar tidak dapat membaca data apa pun | `AccessAcceptanceTest::test_akun_google_tak_terdaftar_ditolak_dan_semua_route_admin_tertutup`, `AccessAcceptanceTest::test_pengguna_terdaftar_non_admin_ditolak_403_di_semua_route_admin` | Lulus (otomatis); login Google nyata = butir manual M3 | 2026-12-27 (otomatis); M3 belum dijalankan |
| 16 | Proses ulang: pesan sama → versi baru entri yang sama; entri hasil edit manual tidak tertimpa tanpa perbandingan (K2) | `ReplayAcceptanceTest::test_k_proses_ulang_pesan_sama_membuat_versi_baru_pada_entri_yang_sama`, `ReplayAcceptanceTest::test_k_entri_edit_manual_membuka_k2_dan_tidak_tertimpa_tanpa_perbandingan`, `ConflictAcceptanceTest::test_k2_entri_hasil_edit_manual_tidak_tertimpa_dan_kasus_tercatat_di_audit` | Lulus | 2026-12-27, run acceptance di §1 |
| 17 | Pengingat: eksekusi ganda menit sama → satu pengingat; server mati 30 menit lalu menyala mengirim tertunda < 3 jam, bukan yang lebih lama; jadwal tentatif tidak mendapat pengingat 30 menit | Pengingat pagi: `ReminderAcceptanceTest::test_pengingat_pagi_eksekusi_ganda_menit_sama_hanya_satu_pengingat`, `test_pengingat_pagi_terlambat_30_menit_tetap_terkirim`, `test_pengingat_pagi_terlambat_lebih_dari_3_jam_dilewati`. Pengingat 30 menit (`susulan_30`): `ReminderAcceptanceTest::test_pengingat_30_menit_susulan_30_belum_teruji_sampai_t057` | Pengingat pagi lulus; **pengingat 30 menit belum teruji** (incomplete, menunggu T-057) | 2026-12-27, incomplete di run §1 |
| 18 | Bentrok: tiap kasus K1–K9 opsi default berperilaku sesuai spesifikasi dan tercatat di audit; K3 menolak versi lama; K5 menggabungkan klien duplikat tanpa kehilangan jadwal, dokumen, pembayaran | `ConflictAcceptanceTest` K1, K2, K3, K5, K6, K7, K8, K9, K11; `ConflictAcceptanceTest::test_k4_belum_teruji` | K1–K3, K5–K9, K11 lulus; **K4 belum teruji** (incomplete) | 2026-12-27, incomplete di run §1 |
| 19 | Ekspor dan backup: hasil ekspor dan dump terenkripsi dapat dipulihkan ke server/database kosong tanpa kehilangan data (uji bulanan) | Otomatis: `BackupExportAcceptanceTest::test_n_ekspor_terenkripsi_dapat_dipulihkan_ke_database_dan_storage_kosong`; uji restore bulanan ke server lain = butir manual M5 | Otomatis lulus; **uji bulanan ke server lain belum dijalankan** | 2026-12-27 (otomatis); M5 belum ada bukti |

## 3. Matriks skenario wajib T-055 (a)–(q)

| Skenario | Kelas / bukti | Status |
| --- | --- | --- |
| (a) Parser waktu, nominal, tentatif, header lintas format | `ParserAcceptanceTest` (4 tes) | Lulus |
| (b) Obrolan santai / tanpa kesepakatan | `ParserAcceptanceTest::test_small_talk_and_no_agreement_create_no_entry` | Lulus |
| (c) Idempotensi update berurutan/bersamaan, tempelan ganda K7 | `BotFlowAcceptanceTest` (3 tes terkait) | Lulus |
| (d) Webhook tanpa secret, akun asing, pesan panjang | `AccessAcceptanceTest`, `BotFlowAcceptanceTest` | Lulus |
| (e) Konfirmasi tak dijawab 12 jam | `BotFlowAcceptanceTest::test_unanswered_confirmation_expires_to_menunggu_konfirmasi_and_is_excluded_from_cash_and_receivables` | Lulus |
| (f) Uang invoice/DP/pelunasan/kwitansi, integer, umur piutang | `DocumentMoneyAcceptanceTest` (2 tes) | Lulus |
| (g) Finalkan: unduhan berulang, gagal PDF, 20 finalisasi paralel | `DocumentMoneyAcceptanceTest` (3 tes) | Lulus |
| (h) Penguncian trigger dan transisi sah | `DocumentLockAcceptanceTest` | Lulus |
| (i) Terbilang, posisi stempel/tanda tangan; cek visual manual | `DocumentMoneyAcceptanceTest` (2 tes); manual M1 | Otomatis lulus; visual belum dijalankan |
| (j) Akses Google tak terdaftar dan semua route admin | `AccessAcceptanceTest` | Lulus |
| (k) Proses ulang versi baru, edit manual K2 | `ReplayAcceptanceTest` (2 tes), `ConflictAcceptanceTest` K2 | Lulus |
| (l) Pengingat ganda, susul 30 menit/>3 jam, tentatif tanpa `susulan_30` | `ReminderAcceptanceTest` pengingat pagi lulus; pengingat 30 menit incomplete (T-057) | Sebagian; **belum lengkap** |
| (m) Bentrok K1–K9, K3, K5, K8/K9/K11 lewat web | `ConflictAcceptanceTest`; K4 incomplete | Sebagian; **K4 belum teruji** |
| (n) Ekspor terenkripsi + restore DB/storage kosong; restore bulanan manual | `BackupExportAcceptanceTest`; manual M5 | Otomatis lulus; manual belum dijalankan |
| (o) Batas browser admin, header keamanan, HSTS, pengecualian margin T-052; portal | `BrowserBoundaryAcceptanceTest` (2 lulus, 1 incomplete portal) | Admin lulus; **portal belum teruji** |
| (p) Outbox retry/403, callback `c:`, tombol `j:`/`p:` | `OutboxAcceptanceTest` (4 tes) | Lulus |
| (q) AI `nomor_mentah`/telepon ditolak, pratinjau basi/kedaluwarsa ditolak | `ReplayAcceptanceTest` (3 tes) | Lulus |

## 4. Uji mutasi (2026-12-27)

Semua mutasi dijalankan hanya terhadap database tes `vesa_test` dan kode kerja sementara; setiap mutasi dikembalikan setelah tes gagal. Sesudahnya `git diff app/ database/` kosong.

| Mutasi | Perubahan sementara | Perintah dan hasil | Status |
| --- | --- | --- | --- |
| 1. Matikan trigger `documents_guard` | Migrasi `000034` diubah sementara agar trigger `documents_guard` dibuat dalam keadaan `DISABLE TRIGGER` di database tes | `php -d memory_limit=1G vendor/bin/phpunit -c phpunit.acceptance.xml tests/Acceptance/DocumentLockAcceptanceTest.php` → **GAGAL** 1 tes, 5 asersi: "Penulisan langsung dokumen Terkirim seharusnya ditolak DB." | Terbukti gagal, lalu dikembalikan |
| 2. Ubah rumus status turunan | Fungsi `fn_document_finalize`/relock di migrasi `000035` diubah sementara: `v_net <= 0` menjadi `v_net < 0` | `php -d memory_limit=1G vendor/bin/phpunit -c phpunit.acceptance.xml --filter test_dp_pelunasan_dan_kwitansi_pelunasan_menghitung_pemasukan_sekali tests/Acceptance/DocumentMoneyAcceptanceTest.php` → **GAGAL** 1 tes, 5 asersi: expected `Terkirim`, actual `Dibayar sebagian` | Terbukti gagal, lalu dikembalikan |
| 3. Hapus cek akses ekspor | `Gate::authorize` di `DataExportController` dihapus dan middleware admin dikecualikan untuk path `pengaturan/ekspor` (sementara) | `php -d memory_limit=1G vendor/bin/phpunit -c phpunit.acceptance.xml --filter test_pengguna_terdaftar_non_admin_ditolak_403_di_semua_route_admin tests/Acceptance/AccessAcceptanceTest.php` → **GAGAL** 1 tes, 79 asersi: expected 403, received 302 | Terbukti gagal setelah kedua lapis cek akses dihapus, lalu dikembalikan |

Catatan jujur untuk mutasi 3: menghapus `Gate::authorize` di controller **saja** tidak membuat `AccessAcceptanceTest` gagal karena middleware `admin` pada rute masih menolak non-admin (403). Tes baru gagal setelah middleware admin untuk rute ekspor juga dilewati. Kedua lapis adalah pertahanan berlapis; untuk membuka akses ekspor keduanya harus hilang. Tidak ada perubahan kode aplikasi yang dipertahankan.

## 5. Daftar cek manual (belum dijalankan)

Semua butir manual di bawah ini **belum dijalankan** dan belum boleh ditandai lulus sampai ada tanggal, pelaksana, dan bukti. Tanda **butuh VPS** berarti pelaksanaan yang sah membutuhkan server/VPS (atau server lain) sesuai lingkungan produksi.

| ID | Butir manual | Butuh VPS? | Prosedur ringkas | Status | Tanggal / pelaksana / bukti |
| --- | --- | --- | --- | --- | --- |
| M1 | Perbandingan visual PDF hasil render dengan tiga contoh PDF `[VERIFY-IMG]` (stempel/tanda tangan tidak menimpa teks, tata letak sesuai) | Tidak (lokal dengan data fiktif) | Render invoice, kwitansi, dan penawaran dari data fiktif; bandingkan berdampingan dengan tiga contoh PDF di `docs/contohDokumen/`; periksa kotak gambar vs teks secara visual | **Belum dijalankan** | |
| M2 | Uji bot Telegram asli dari HP teknisi (notifikasi aktif) | **Ya** (VPS + bot token asli + HP teknisi) | Ikuti `deploy/smoke-telegram.md`; kirim jadwal, pengeluaran, tempelan panjang, konfirmasi tombol, dan cek notifikasi di HP | **Belum dijalankan** | |
| M3 | Login Google OAuth akun terdaftar dan tak terdaftar | **Ya** (VPS/domain dengan HTTPS dan OAuth client produksi) | Buka `/login`, coba akun yang ada di tabel `users` (masuk) dan akun yang tidak terdaftar (403, tidak ada sesi/data) | **Belum dijalankan** | |
| M4 | Salin tempelan WhatsApp dari Android dan iPhone | Tidak (perangkat Android dan iPhone) | Salin percakapan nyata/fiktif dari kedua perangkat, kirim ke bot, pastikan header `[bulan/hari, jam] Nama: isi` terbaca benar | **Belum dijalankan** | |
| M5 | Bukti restore bulanan ke server lain | **Ya** (server/VPS lain + kunci privat) | Jalankan `deploy/restore-export-test.sh` terhadap arsip ekspor bulanan di server uji terpisah; simpan log, sha256, dan hasil cek jumlah baris/migrasi | **Belum dijalankan** | |

## 6. Kesimpulan gerbang

- Suite acceptance otomatis: **51 lulus, 3 incomplete, 1962 asersi** pada PostgreSQL 17.12 lokal; job CI PostgreSQL 16 sudah ditambahkan tetapi **belum dijalankan di GitHub Actions**.
- Butir yang belum teruji otomatis: portal klien (T-058), K4, dan pengingat 30 menit (T-057).
- Seluruh butir manual (M1–M5) **belum dijalankan**.
- Karena itu Fase 3b **belum dapat dinyatakan selesai** hanya dari dokumen ini; butuh penyelesaian butir manual bertanda tangan, verifikasi job CI `acceptance` di GitHub Actions, serta keputusan pemilik untuk butir yang memang menunggu task lanjutan (T-057/T-058).
