# PROGRESS.md

Catatan progres aktual berdasarkan kode dan commit, bukan kolom `Status:` di `docs/TASKS.md` (kolom tersebut saat ini menandai hampir semua task `verified` meski kode belum ada).

## Sudah dikerjakan (53 task)

- T-001 s.d. T-038
- T-039 s.d. T-050
- T-051
- T-052
- T-053

Catatan:
- T-031 dan T-032 sudah selesai (`37e6bf2`, `54fafda`); `EntryMessagePipeline` sudah terpasang, `NullMessagePipeline` tidak dipakai.
- T-035 dan T-036 sudah selesai.
- T-037 selesai di branch `feat/T-037-perlu-ditinjau`: halaman `/perlu-ditinjau` dengan empat tab, badge `nav.reviewCount` dihitung ulang per request, aksi Konfirmasi/Ubah/Hapus/Proses ulang/Abaikan, perbandingan bentrok (K2 memakai `ReplayComparison`), hitung mundur retensi pesan gagal, audit + `expectedVersion`, dan tes fitur/JS. Verifikasi: PHPUnit penuh 589 tes/8099 asersi lulus, `npm test` 73 tes lulus, `npm run build` lulus, `pint --test` lulus. Catatan lingkungan: ekstensi `pdo_pgsql`/`pgsql`/`gd` perlu diaktifkan lewat scan ini lokal agar proses anak tes konkurensi dan render PDF ikut memuatnya. Tindak lanjut tes: `ReviewTest.php` kini membekukan waktu eksplisit dengan `Carbon::setTestNow` pada tes sisa hari dan memastikan permintaan Proses ulang setelah Abaikan ditolak tanpa membuat entri; 10 tes/239 asersi lulus dan `pint --test` lulus.
- T-038 selesai di branch `feat/T-038-pengingat-pagi`: perintah `reminders:dispatch` terjadwal tiap menit dengan `withoutOverlapping()`, klaim atomik `pengingat_log` (`schedule_id` NULL, `kind='pagi'`, tanggal WIB), jendela susul 3 jam dengan `skipped_at`, isi pesan pagi dari `MorningReminderBuilder` (terjadwal/tentatif/selesai, urut jam), pengiriman lewat outbox `ReminderSender` dengan pembaruan `sent_at`/`failed_at`, migrasi kolom `skipped_at`, prop `bot.health.warning` lewat middleware `ShareBotHealth`, dan `BotHealthBanner` di `AppLayout` dengan tautan ke Pengaturan. Verifikasi: PHPUnit penuh 599 tes/8232 asersi lulus, `npm test` 75 tes lulus, `npm run build` lulus, `pint --test` lulus. Tes `MorningReminderTest.php` mencakup 10 tes/90 asersi untuk keempat kriteria penerimaan, toggle global, isi status, dan penerima belum `/start`.
- T-053 selesai: halaman `/rekap-kas` dengan pemilih bulan WIB, kartu uang masuk/keluar/laba bersih kas, grafik batang harian SVG, tabel rincian pengeluaran per kategori (persentase 1 desimal half-up), ringkasan sumber uang masuk, catatan `PendingEntriesCounter` dengan tautan `/perlu-ditinjau`, serta ekspor CSV (BOM UTF-8, delimiter `;`, netralisasi formula) dan XLSX (lembar "Rekap" dan "Rincian", nominal sel numerik `#,##0`, header beku, autofilter) dari `CashReportService` yang sama; `CashReportPolicy` hanya admin dan audit `cash_report_exported`; tautan "Rekap kas" di `AppLayout` aktif. Verifikasi: PHPUnit penuh 608 tes/8375 asersi lulus, `npm test` 75 tes lulus, `npm run build` lulus (peringatan ukuran chunk >500 kB), `pint --test` lulus. Kriteria penerimaan: (1) `CashReportTest::test_rekap_desember_2026_menghitung_kas_masuk_keluar_laba_dan_entri_belum_dihitung`; (2) `CashReportTest::test_pembalik_januari_tidak_mengubah_desember_dan_pengeluaran_soft_delete_keluar_dari_hitungan`; (3) `CashReportExportTest::test_csv_desember_memuat_bom_header_nominal_polos_pembalik_negatif_dan_netralisasi_formula`, `CashReportExportTest::test_xlsx_memiliki_lembar_rekap_dan_rincian_dengan_sel_nominal_numerik`, `CashReportExportTest::test_bulan_tidak_valid_ditolak_422_dan_bulan_kosong_csv_hanya_header_dan_ringkasan_nol`, dan `CashReportPolicyTest::test_non_admin_ditolak_403_untuk_halaman_dan_semua_ekspor`.
- T-051 selesai: layanan baca-saja `ReceivableService`/`ReceivableRow` (satu query agregat `payments`, umur dari `issued_on` WIB, kelompok `0-7`/`8-30`/`>30`, sisa/kredit integer sebagai string digit, rantai klien ter-merge), halaman `/piutang` dengan kartu ringkasan, filter kelompok umur/status/klien, pencarian nomor/nama/perihal, paginasi, dan baris membuka detail invoice; `DashboardController` + Beranda dengan jadwal hari ini urut jam, jumlah Perlu ditinjau, tagihan lewat jatuh tempo, utang pemasok (`paid_on IS NULL`, tidak terhapus), dan banner bot dari layout; tab Piutang klien memakai `forClient`; policy admin-only `ReceivablePolicy::viewAny` dan `DashboardPolicy::view`; tautan menu Piutang aktif. Verifikasi: `php artisan test tests/Feature/Reports/{ReceivableTest,ReceivablePolicyTest,DashboardPolicyTest}.php` 10 tes/144 asersi lulus; seluruh 618 tes PHPUnit lulus dalam tiga bagian berurutan (443 tes/4656 asersi, 174 tes/3863 asersi, 1 tes/1 asersi) karena `php artisan test` sekali jalan berhenti dengan `Fatal error: Premature end of PHP process` pada tes PhpSpreadsheet/Dompdf setelah ±500 tes di PHP 8.5.5 Windows (ekstensi `gd` diaktifkan lokal di `php.ini`); `npm test` 79 tes lulus; `npm run build` lulus (peringatan ukuran chunk >500 kB); `pint --test` lulus. Kriteria penerimaan: (1) `ReceivableTest::test_piutang_desember_menghitung_sisa_umur_kelompok_dan_mengecualikan_lunas_draft_dibatalkan`; (2) `ReceivableTest::test_batas_umur_tujuh_tiga_puluh_dan_tiga_puluh_satu_hari`; (3) `ReceivableTest::test_beranda_menampilkan_perlu_ditinjau_jadwal_lewat_jatuh_tempo_dan_utang_pemasok`, `ReceivableTest::test_tab_piutang_klien_ter_merge_menampilkan_invoice_terkunci_duplikat`, `ReceivablePolicyTest::test_non_admin_ditolak_403_untuk_piutang`, dan `DashboardPolicyTest::test_non_admin_ditolak_403_untuk_beranda`; tambahan `ReceivableTest::test_filter_kelompok_status_klien_pencarian_dan_paginasi` dan `ReceivableTest::test_tanggal_invoice_di_masa_depan_dianggap_kelompok_nol_sampai_tujuh`.

## Belum dikerjakan (7 task)

- T-054 - Ekspor seluruh data terenkripsi dan uji pemulihan
- T-055 - Uji penerimaan MVP ujung ke ujung
- T-056 - Unit dibawa pulang
- T-057 - Pengingat 30 menit setelah jam janji
- T-058 - Portal klien baca-saja bertoken
- T-059 - Pagar scope: foto unit dan voice note
- T-060 - Pagar scope: jual-beli bekas, multi-tenant, pembayaran online, persetujuan klien lewat portal

## Urutan pengerjaan yang disarankan

1. Bisa sekarang: T-054, T-059, T-060
2. Setelah T-051, T-053, T-054: T-055
3. Setelah T-055: T-056 dan T-057
4. Setelah T-056: T-058 (verifikasi ulang T-060 setelah portal ada)
