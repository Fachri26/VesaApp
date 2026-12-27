# PROGRESS.md

Catatan progres aktual berdasarkan kode dan commit, bukan kolom `Status:` di `docs/TASKS.md` (kolom tersebut saat ini menandai hampir semua task `verified` meski kode belum ada).

## Sudah dikerjakan (52 task)

- T-001 s.d. T-038
- T-039 s.d. T-050
- T-052
- T-053

Catatan:
- T-031 dan T-032 sudah selesai (`37e6bf2`, `54fafda`); `EntryMessagePipeline` sudah terpasang, `NullMessagePipeline` tidak dipakai.
- T-035 dan T-036 sudah selesai.
- T-037 selesai di branch `feat/T-037-perlu-ditinjau`: halaman `/perlu-ditinjau` dengan empat tab, badge `nav.reviewCount` dihitung ulang per request, aksi Konfirmasi/Ubah/Hapus/Proses ulang/Abaikan, perbandingan bentrok (K2 memakai `ReplayComparison`), hitung mundur retensi pesan gagal, audit + `expectedVersion`, dan tes fitur/JS. Verifikasi: PHPUnit penuh 589 tes/8099 asersi lulus, `npm test` 73 tes lulus, `npm run build` lulus, `pint --test` lulus. Catatan lingkungan: ekstensi `pdo_pgsql`/`pgsql`/`gd` perlu diaktifkan lewat scan ini lokal agar proses anak tes konkurensi dan render PDF ikut memuatnya. Tindak lanjut tes: `ReviewTest.php` kini membekukan waktu eksplisit dengan `Carbon::setTestNow` pada tes sisa hari dan memastikan permintaan Proses ulang setelah Abaikan ditolak tanpa membuat entri; 10 tes/239 asersi lulus dan `pint --test` lulus.
- T-038 selesai di branch `feat/T-038-pengingat-pagi`: perintah `reminders:dispatch` terjadwal tiap menit dengan `withoutOverlapping()`, klaim atomik `pengingat_log` (`schedule_id` NULL, `kind='pagi'`, tanggal WIB), jendela susul 3 jam dengan `skipped_at`, isi pesan pagi dari `MorningReminderBuilder` (terjadwal/tentatif/selesai, urut jam), pengiriman lewat outbox `ReminderSender` dengan pembaruan `sent_at`/`failed_at`, migrasi kolom `skipped_at`, prop `bot.health.warning` lewat middleware `ShareBotHealth`, dan `BotHealthBanner` di `AppLayout` dengan tautan ke Pengaturan. Verifikasi: PHPUnit penuh 599 tes/8232 asersi lulus, `npm test` 75 tes lulus, `npm run build` lulus, `pint --test` lulus. Tes `MorningReminderTest.php` mencakup 10 tes/90 asersi untuk keempat kriteria penerimaan, toggle global, isi status, dan penerima belum `/start`.
- T-053 selesai di branch `feat/T-053-rekap-kas`: halaman `/rekap-kas` dengan pemilih bulan WIB, kartu uang masuk/keluar/laba bersih kas, grafik batang harian SVG, tabel rincian pengeluaran per kategori (persentase 1 desimal half-up), ringkasan sumber uang masuk, catatan `PendingEntriesCounter` dengan tautan `/perlu-ditinjau`, serta ekspor CSV (BOM UTF-8, delimiter `;`, netralisasi formula) dan XLSX (lembar "Rekap" dan "Rincian", nominal sel numerik `#,##0`, header beku, autofilter) dari `CashReportService` yang sama; `CashReportPolicy` hanya admin dan audit `cash_report_exported`; tautan "Rekap kas" di `AppLayout` aktif. Verifikasi: PHPUnit penuh 608 tes/8375 asersi lulus, `npm test` 75 tes lulus, `npm run build` lulus (peringatan ukuran chunk >500 kB), `pint --test` lulus. `composer audit` melaporkan 2 advisory pada `nesbot/carbon` 3.16.1 (sudah ada di `main` sebelum T-053, perbaikan tersedia di 3.17.0, belum dinaikkan karena di luar lingkup task). Kriteria penerimaan: (1) `CashReportTest::test_rekap_desember_2026_menghitung_kas_masuk_keluar_laba_dan_entri_belum_dihitung`; (2) `CashReportTest::test_pembalik_januari_tidak_mengubah_desember_dan_pengeluaran_soft_delete_keluar_dari_hitungan`; (3) `CashReportExportTest::test_csv_desember_memuat_bom_header_nominal_polos_pembalik_negatif_dan_netralisasi_formula`, `CashReportExportTest::test_xlsx_memiliki_lembar_rekap_dan_rincian_dengan_sel_nominal_numerik`, `CashReportExportTest::test_bulan_tidak_valid_ditolak_422_dan_bulan_kosong_csv_hanya_header_dan_ringkasan_nol`, dan `CashReportPolicyTest::test_non_admin_ditolak_403_untuk_halaman_dan_semua_ekspor`.

## Belum dikerjakan (8 task)

- T-051 - Piutang, umur tagihan, dan Beranda
- T-054 - Ekspor seluruh data terenkripsi dan uji pemulihan
- T-055 - Uji penerimaan MVP ujung ke ujung
- T-056 - Unit dibawa pulang
- T-057 - Pengingat 30 menit setelah jam janji
- T-058 - Portal klien baca-saja bertoken
- T-059 - Pagar scope: foto unit dan voice note
- T-060 - Pagar scope: jual-beli bekas, multi-tenant, pembayaran online, persetujuan klien lewat portal

## Urutan pengerjaan yang disarankan

1. Bisa sekarang: T-037, T-038, T-054, T-059, T-060
2. Setelah T-037: T-051
3. Setelah T-051, T-053, T-054: T-055
4. Setelah T-055: T-056 dan T-057
5. Setelah T-056: T-058 (verifikasi ulang T-060 setelah portal ada)
