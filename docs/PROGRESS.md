# PROGRESS.md

Catatan progres aktual berdasarkan kode dan commit, bukan kolom `Status:` di `docs/TASKS.md` (kolom tersebut saat ini menandai hampir semua task `verified` meski kode belum ada).

## Sudah dikerjakan (50 task)

- T-001 s.d. T-037
- T-039 s.d. T-050
- T-052

Catatan:
- T-031 dan T-032 sudah selesai (`37e6bf2`, `54fafda`); `EntryMessagePipeline` sudah terpasang, `NullMessagePipeline` tidak dipakai.
- T-035 dan T-036 sudah selesai.
- T-037 selesai di branch `feat/T-037-perlu-ditinjau`: halaman `/perlu-ditinjau` dengan empat tab, badge `nav.reviewCount` dihitung ulang per request, aksi Konfirmasi/Ubah/Hapus/Proses ulang/Abaikan, perbandingan bentrok (K2 memakai `ReplayComparison`), hitung mundur retensi pesan gagal, audit + `expectedVersion`, dan tes fitur/JS. Verifikasi: PHPUnit penuh 589 tes/8099 asersi lulus, `npm test` 73 tes lulus, `npm run build` lulus, `pint --test` lulus. Catatan lingkungan: ekstensi `pdo_pgsql`/`pgsql`/`gd` perlu diaktifkan lewat scan ini lokal agar proses anak tes konkurensi dan render PDF ikut memuatnya. Tindak lanjut tes: `ReviewTest.php` kini membekukan waktu eksplisit dengan `Carbon::setTestNow` pada tes sisa hari dan memastikan permintaan Proses ulang setelah Abaikan ditolak tanpa membuat entri; 10 tes/239 asersi lulus dan `pint --test` lulus.

## Belum dikerjakan (10 task)

- T-038 - Pengingat pagi 07.00 WIB, susulan, dan banner gagal kirim
- T-051 - Piutang, umur tagihan, dan Beranda
- T-053 - Rekap kas bulanan dan ekspor CSV/Excel
- T-054 - Ekspor seluruh data terenkripsi dan uji pemulihan
- T-055 - Uji penerimaan MVP ujung ke ujung
- T-056 - Unit dibawa pulang
- T-057 - Pengingat 30 menit setelah jam janji
- T-058 - Portal klien baca-saja bertoken
- T-059 - Pagar scope: foto unit dan voice note
- T-060 - Pagar scope: jual-beli bekas, multi-tenant, pembayaran online, persetujuan klien lewat portal

## Urutan pengerjaan yang disarankan

1. Bisa sekarang: T-037, T-038, T-053, T-054, T-059, T-060
2. Setelah T-037: T-051
3. Setelah T-038, T-051, T-053, T-054: T-055
4. Setelah T-055: T-056 dan T-057
5. Setelah T-056: T-058 (verifikasi ulang T-060 setelah portal ada)
