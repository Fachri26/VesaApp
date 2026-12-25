# Korpus Percakapan Fase 0 (T-012)

Korpus target: 30-50 percakapan asli teknisi. Korpus asli tidak pernah masuk repositori; hanya
salinan yang dianonimkan penuh yang boleh disimpan sebagai fixture.

## Pemisahan set

| Set | Tujuan | Lokasi | Aturan |
|---|---|---|---|
| Set contoh (few-shot) | Contoh sintetis/teranonimkan penuh untuk prompt | `resources/prompts/parser/few_shot.json` (T-015) | Tidak boleh beririsan dengan set uji |
| Set uji | Evaluasi akurasi parser | `tests/Fixtures/parser/eval/` (T-026) | Tidak pernah dipakai menyetel prompt |
| Fixture perangkat | Mengunci format header Android/iPhone | `tests/Fixtures/parser/real/*.txt` | Hanya data fiktif/teranonimkan penuh |

## Prosedur anonimisasi

1. Ganti nama orang, nama usaha, alamat, nomor telepon, rekening, dan nominal unik dengan data fiktif.
2. Pertahankan format header, tanggal, jam, dan struktur baris agar tetap menguji parser.
3. Periksa ulang tidak ada data pelanggan asli yang tersisa sebelum commit.
4. Catat jumlah sampel dan sumber perangkat (Android/iPhone) tanpa identitas pribadi.
