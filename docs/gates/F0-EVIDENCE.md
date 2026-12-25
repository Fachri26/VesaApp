# Bukti Gerbang Fase 0 (T-012)

Templat ini wajib diisi dengan bukti manusia dan keluaran perintah nyata. Jangan menandai butir
lulus tanpa tanggal, pelaku, dan keluaran mentah. Data pribadi harus dianonimkan penuh sebelum
ditempel ke dokumen ini (INV-10).

| Butir | Kriteria | Status | Tanggal | Pelaku | Bukti/keluaran mentah |
|---|---|---|---|---|---|
| (a) | Salinan gelembung dari HP teknisi terbaca (Android dan iPhone) | BELUM DIISI | - | - | - |
| (b) | Parser header benar pada minimal 20 tempelan nyata | BELUM DIISI | - | - | - |
| (c) | Nama teknisi sendiri teridentifikasi di header | BELUM DIISI | - | - | - |
| (d) | Update ganda menghasilkan satu baris `pesan_masuk` | BELUM DIISI | - | - | - |
| (e) | VPS dapat menjangkau `api.telegram.org` dan API Gemini | BELUM DIISI | - | - | - |
| (f) | Batas panjang dan perilaku pemecahan pesan Telegram diketahui | BELUM DIISI | - | - | - |
| (g) | Uji adopsi bot tiruan 1-2 minggu oleh teknisi | BELUM DIISI | - | - | - |
| (h) | `pg_dump` dan restore berhasil ke server lain | BELUM DIISI | - | - | - |

## Catatan pelaksanaan

- Jalankan bot tiruan dengan `php artisan gate:echo --technician="<nama teknisi>"`.
- Jalankan pembersihan retensi selama mode gate dengan `php artisan gate:purge` (jadwalkan harian).
- Hasil (a) dan (b) wajib memuat tempelan Android dan iPhone yang sudah dianonimkan penuh.
- Bila (a) atau (b) gagal, jalur utama pindah ke ketikan ringkas §6.2 dan rencana Fase 1 ditinjau.
- Bila (g) gagal, saluran ditinjau ulang.
