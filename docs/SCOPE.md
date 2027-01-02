# Batas Lingkup VesaApp

Dokumen ini mencatat fitur yang secara eksplisit **di luar lingkup** MVP VesaApp. Batas ini adalah pagar scope, bukan larangan permanen: fitur hanya boleh diaktifkan setelah keputusan pemilik, pembaruan dokumen ini, dan migrasi/tes pagar yang disetujui dalam satu perubahan.

## Di luar lingkup: foto unit dan voice note

Foto unit, lampiran media, dan voice note berada di luar lingkup MVP (FR-OP-02, FR-OP-05, FR-UN-04, §5 Ruang lingkup, §9 Privasi, §17, §15.1, INV-10).

Alasan:

- **Ruang VPS 25 GB**: ruang disk dipakai untuk PDF final dan backup terenkripsi; §17 menyatakan tidak ada penyimpanan foto dan ruang disk harus dipantau. Health check `/up` menghitung persentase pemakaian disk dan memberi peringatan pada ambang (bawaan 80%).
- **Privasi**: foto unit dan voice note dapat memuat data pribadi klien, lokasi, atau metadata perangkat; §9 dan INV-10 membatasi data yang boleh disimpan dan dikirim ke browser.
- **Syarat FR-OP-05**: tidak ada jalur unggah atau penyimpanan berkas media tanpa rencana penyimpanan yang disetujui pemilik (batas ruang, kompresi, pembuangan metadata lokasi, retensi).
- **Skema IMG-1..6** tidak memiliki tabel, kolom path/URL berkas, atau `file_id` media; `unit_notes.body` hanya teks dan `pesan_masuk` hanya teks/`callback_data`.

Perilaku bot saat ini: pesan Telegram bertipe `photo`, `voice`, `video`, `audio`, `document`, `sticker`, `video_note`, dan `animation` tidak diunduh (`getFile` tidak dipanggil), tidak ditulis ke disk, tidak memanggil penyedia AI, dan dicatat di `pesan_masuk` dengan status `dilewati` serta `last_error='media_tidak_didukung'` tanpa `file_id`, URL, caption, atau isi media. Bot membalas satu pesan standar per update.

**Syarat pengaktifan kembali**: keputusan pemilik baru, rencana penyimpanan yang disetujui (batas ruang, kompresi, pembuangan metadata lokasi, retensi) sesuai FR-OP-05, pembaruan `docs/SCOPE.md`, migrasi baru, dan penyesuaian tes pagar `NoMediaScopeTest`/`NoOutOfScopeSchemaTest` dalam satu perubahan.

## Di luar lingkup: jual-beli laptop bekas

Jual-beli laptop bekas, trade-in, dan laporan margin barang bekas berada di luar lingkup (FR-OP-04, §5 Ruang lingkup, §15.1, INV-10).

- Tidak ada modul, tabel, kategori dokumen, atau laporan margin barang bekas (`trade_in*`, `used_laptop*`).
- Penjualan sparepart dan penjualan langsung tetap jalur MVP biasa: item `sparepart`, pengeluaran tertaut `document_item_id` dengan margin per item (T-052), dan kwitansi langsung (T-050).

**Syarat pengaktifan kembali**: keputusan pemilik baru, pembaruan `docs/SCOPE.md`, migrasi skema, dan penyesuaian tes pagar.

## Di luar lingkup: multi-tenant

Multi-tenant, multi-usaha, atau resolver tenant/subdomain berada di luar lingkup (FR-UN-06, §5 Ruang lingkup, §15.1, INV-10).

- Satu instalasi = satu usaha. `business_profile` tetap satu baris (`id = 1`).
- Tidak ada `tenant_id`, `organization_id`, atau `workspace_id` di tabel mana pun; `users` tanpa kolom tenant; tidak ada resolver subdomain/tenant pada route atau middleware.
- Semua data milik satu usaha.

**Syarat pengaktifan kembali**: keputusan pemilik baru, pembaruan `docs/SCOPE.md`, migrasi skema dan isolasi data, serta penyesuaian tes pagar.

## Di luar lingkup: pembayaran online

Payment gateway, QRIS otomatis, webhook pembayaran, dan rekonsiliasi bank berada di luar lingkup (FR-PK-03, §5 Ruang lingkup, §15.1, INV-10).

- Semua `payments` dicatat manual admin (T-049) atau dibuat oleh kwitansi langsung (T-050); `method` hanya teks bebas.
- Tidak ada route callback gateway, kolom transaksi eksternal (`gateway_*`), tabel `payment_transactions`, atau dependensi SDK pembayaran di `composer.json`/`package.json`.
- QRIS untuk pembayaran hosting manual di luar aplikasi bukan fitur aplikasi.

**Syarat pengaktifan kembali**: keputusan pemilik baru, pembaruan `docs/SCOPE.md`, desain integrasi/keamanan webhook, migrasi, dan penyesuaian tes pagar.

## Di luar lingkup: persetujuan klien lewat portal

Persetujuan estimasi klien melalui portal berada di luar lingkup (FR-OP-03, §5 Ruang lingkup, §15.1, INV-10).

- Portal klien T-058 bersifat baca-saja: tidak ada route POST/PUT/PATCH/DELETE di bawah `/portal` atau `/s/`, dan token `access_tokens` tidak memiliki kolom ability/scope/peran.
- Persetujuan estimasi hanya dicatat manual oleh teknisi/admin (T-056: `unit_status_logs` dengan `approved_amount`, `channel`, `actor`).
- Tombol "Sudah"/"Akan ke sana"/"Batal" pada pengingat T-057 adalah untuk teknisi terdaftar lewat bot, bukan klien lewat portal.

**Syarat pengaktifan kembali**: keputusan pemilik baru, pembaruan `docs/SCOPE.md`, desain autentikasi/izin tulis portal, migrasi, dan penyesuaian tes pagar.

## Fitur MVP terkait tetap berjalan

Pagar scope ini tidak menghapus atau menonaktifkan fitur MVP yang mirip:

- Persetujuan estimasi manual oleh teknisi/admin (T-056).
- Kredit kelebihan bayar (K8, T-049).
- Penjualan langsung/barang/jasa dan kwitansi langsung (T-049/T-050).
- Portal klien baca-saja bertoken (T-058), yaitu portal baca-saja tanpa aksi tulis.
- Margin internal per item pada dokumen (T-052).
- Kategori pengeluaran `lain-lain` dan `sparepart`.
