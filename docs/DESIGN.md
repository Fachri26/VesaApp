Name

VesaApp

Description

Aplikasi pencatatan usaha servis dan instalasi: lapang, lembut, kartu membulat, biru tua dengan aksen biru muda dan sedikit kuning.

Version

alpha

colors.background

#eef1f6

colors.panel

#f6f8fb

colors.surface

#ffffff

colors.text

#131a2b

colors.text-muted

#566074

colors.text-faint

#646e82

colors.outline

#e1e6ee

colors.outline-input

#7d879a

colors.primary

#1e3a8a

colors.primary-deep

#172554

colors.on-primary

#ffffff

colors.accent-soft

#e6f4fd

colors.accent

#7cc7f0

colors.accent-strong

#075985

colors.yellow

#facc15

colors.on-yellow

#172554

colors.red

#b91c1c

colors.success.bg

#dcfce7

colors.success.fg

#166534

colors.warning.bg

#fef9c3

colors.warning.fg

#854d0e

colors.danger.bg

#fee2e2

colors.danger.fg

#991b1b

colors.info.bg

#dbeafe

colors.info.fg

#1e40af

colors.neutral.bg

#f3f4f6

colors.neutral.fg

#374151

typography.fontFamily

'Plus Jakarta Sans Variable', 'Plus Jakarta Sans', ui-sans-serif, system-ui, sans-serif (di-host lokal lewat paket @fontsource-variable/plus-jakarta-sans, tanpa CDN)

typography.fontMono

ui-monospace, Menlo, Consolas, monospace

typography.page-title.size

1.75rem

typography.page-title.mobile

1.625rem

typography.page-title.weight

600

typography.page-title.letterSpacing

-0.035em

typography.card-title.size

1.125rem

typography.card-title.weight

500

typography.card-title.letterSpacing

-0.02em

typography.stat.size

1.75rem

typography.stat.weight

600

typography.stat.letterSpacing

-0.03em

typography.body.size

0.9375rem

typography.body.mobile-input

1rem

typography.body.lineHeight

1.45

rounded.input

12px

rounded.row

14px

rounded.card

20px

rounded.dialog

22px

rounded.panel

26px

rounded.pill

9999px

spacing.sm

8px

spacing.md

12px

spacing.lg

16px

spacing.xl

20px

spacing.2xl

24px

shadow.card

0 1px 2px rgb(19 26 43 / .04), 0 8px 24px -12px rgb(19 26 43 / .10)

shadow.pop

0 0 0 1px #e1e6ee, 0 24px 60px -20px rgb(19 26 43 / .35)

layout.sidebar-width

252px

layout.shell-gap

14px

layout.touch-target

44px

layout.breakpoint-desktop

1024px

Gambaran

VesaApp dipakai untuk bekerja: mencatat jadwal dan pengeluaran, membuat dokumen, dan menagih. Gayanya lapang dan tenang, tetapi isi dan angka tetap yang utama. Pengguna web utama adalah admin; klien hanya membuka portal status.

Gaya visual terinspirasi dari dashboard Fernly (Code and Chill). Hanya gayanya yang ditiru: jangan menyalin kode, logo, teks, atau fitur template itu. PRD berlaku bila berbeda dengan dokumen ini. Untuk PDF, lihat docs/contohDokumen/.

Stack: Inertia, React, Tailwind. Hanya mode terang.

Warna

Komposisi: putih, abu kebiruan, dan blok biru berimbang; biru tua sebagai warna utama, biru muda untuk bidang pilihan dan header, kuning sekitar 5%.

Biru tua (primary): tombol utama, tautan, cincin fokus, pil yang terpilih, hari ini di kalender, batang grafik uang masuk.
Biru muda (accent-soft dengan teks accent-strong): baris atau tanggal terpilih, hover, sorotan pencarian, ikon menu aktif, wadah tab dan filter, header tabel, kolom kanban, serta kartu ringkasan yang tidak memakai gradasi.
Blok gradasi primary ke primary-deep: satu kartu unggulan per halaman (ringkasan total form, kartu persetujuan biaya, ringkasan hari ini di sidebar, kepala kartu login), dengan teks putih atau accent-soft dan aksen bulat accent transparan.
Kuning (yellow): garis penanda di samping menu aktif, angka pada Perlu ditinjau (teks on-yellow), dan sentuhan kecil pada logo. Hanya sebagai isian atau garis; jangan dipakai sebagai warna teks atau ikon di latar terang, dan jangan memberi teks putih di atasnya.
Merah (red) bukan warna aksen. Hanya untuk arti bahaya: tombol Batalkan dan Hapus, status Dibatalkan dan Ditolak, tagihan lewat jatuh tempo, dan peringatan jadwal bertabrakan.
Warna status selalu disertai teks.
Tata letak dan bentuk
Desktop: latar background, di atasnya panel panel berlatar panel (#f6f8fb) bersudut 26px berjarak 14px: sidebar kiri (252px), bilah atas 72px (tanggal, status bot, akun), dan area konten yang bergulir sendiri. Item aktif sidebar memakai accent-soft dengan teks primary-deep dan penanda kuning di tepi kiri; jumlah Perlu ditinjau memakai pil kuning dengan teks on-yellow.
HP dan tablet (di bawah 1024px): bilah menu mengambang di bawah berbentuk pil: Beranda, Jadwal, Tinjau, Lainnya. "Lainnya" membuka lembar berisi menu sisanya. Konten diberi ruang bawah agar tidak tertutup.
Kartu putih, sudut 20px, padding 18 sampai 20px, bayangan card, tanpa garis tebal.
Kepala halaman: judul besar, satu kalimat penjelas, tombol aksi di kanan (di HP selebar layar).
Kartu unggulan memakai gradasi primary ke primary-deep dengan teks putih, maksimal satu per halaman.
Sidebar memiliki kartu ringkasan bergradasi biru tua di bawah menu sebagai penyeimbang visual, dengan label accent-soft, angka putih, dan tombol pil accent-soft.
Halaman tidak boleh bergeser ke samping.

Menu: Beranda, Jadwal, Perlu ditinjau, Pengeluaran, Klien, Dokumen, Piutang, Rekap kas, Unit; kelompok terpisah: Pengaturan.

Gerak

Animasi memakai `motion/react` (dependensi `motion`, ditambahkan untuk transisi terukur; `npm audit` bersih) dengan `MotionConfig reducedMotion="user"` dan fallback CSS `@media (prefers-reduced-motion: reduce)`. Hanya `transform` dan `opacity` yang dianimasikan.

Transisi mikro (hover, tekan tombol, chip) 120 sampai 150ms. Transisi standar (pindah halaman, dialog, toast, sidebar HP) 180 sampai 250ms; halaman masuk dengan fade dan geser 8px. Dialog memakai fade backdrop 150ms dan panel scale 0,96 ke 1 dengan spring tanpa bounce maksimal 280ms. Toast masuk dari kanan 220ms dan keluar 150ms. Penanda menu aktif dan tab berpindah dengan `layoutId` (spring tanpa bounce sekitar 400ms). Kartu ringkasan boleh masuk bertahap maksimal 4 sampai 6 kartu dengan jeda 40 sampai 50ms per kartu, sekali saat halaman dimuat. Grafik batang boleh tumbuh dari bawah sekitar 350ms saat bulan berubah; angka tetap statis.

Tanpa judul beranimasi per huruf, tombol yang mengikuti kursor, angka menghitung naik, animasi berulang dekoratif, stagger untuk baris tabel atau daftar panjang, atau kartu masuk berurutan lebih dari 6 item.

Komponen

Tombol. Berbentuk pil (radius 9999px), tinggi 44 sampai 48px, padding horizontal 20px, teks 15px semibold. Utama: gradasi primary ke primary-deep, hover primary-deep. Sekunder: putih bergaris primary 1,5px dengan teks primary. Emphasis untuk aksi baris (misalnya Konfirmasi): latar accent-soft, garis accent, teks accent-strong. Bahaya: red. Satu tombol utama per halaman atau dialog. Selama proses, tombol nonaktif.

Filter dan tab. Kelompok pil di dalam wadah accent-soft; yang terpilih berlatar primary dengan teks putih; chip filter berpadding horizontal 14px.

Form. Label di atas input, input tinggi 48px bersudut 12px berlatar panel bergaris outline-input. Kesalahan tampil di bawah kolom. Isian tidak hilang saat gagal simpan. Nominal berawalan "Rp".

Kartu ringkasan. Judul kecil, angka besar, satu baris keterangan. Dapat diklik ke daftar terkait.

Tabel. Di dalam kartu, header accent-soft, baris longgar, nominal rata kanan dengan tabular-nums. Di HP menjadi daftar kartu.

Grafik batang. Batang berbentuk pil membulat penuh: uang masuk solid primary, uang keluar berarsir diagonal accent-soft dan accent; track kategori accent-soft membulat.

Badge status. Pil, teks sesuai PRD.

Warna	Status
neutral	Draft, Diterima, Kedaluwarsa
info	Terjadwal, Terkirim, Terbit, Diagnosa, Dikerjakan
warning	Tentatif, Menunggu konfirmasi, Belum sepakat, Menunggu Cair, Dibayar sebagian, Menunggu persetujuan
success	Selesai, Lunas, Disetujui, Diambil
danger	Dibatalkan, Ditolak

Dialog. Sudut 22px, latar digelapkan, fokus terkunci, Esc menutup. Wajib konfirmasi sebelum memfinalkan, membuka kunci, membatalkan, atau menghapus, dengan nomor dokumen, klien, nominal, dan akibatnya.

Data bentrok. Data lama dan baru berdampingan (bertumpuk di HP), perbedaan ditandai, opsi sesuai bagian 7.12 PRD, default berlabel "Disarankan".

Keadaan halaman. Memuat, kosong (dengan tombol aksi), gagal (dengan "Coba lagi"), dan berhasil (notifikasi pil di bawah).

Kalender jadwal
Tahap pertama: Bulan dan Agenda. Minggu dan Hari menyusul.
Desktop: kartu Bulan di kiri (dua pertiga), di kanan kartu agenda tanggal terpilih dan "Berikutnya" (5 jadwal). Di HP bertumpuk: bulan, agenda, berikutnya.
Sel tanggal berupa kotak membulat. Desktop memuat 2 jadwal lalu "+N lainnya"; HP hanya titik warna.
Hari ini: lingkaran primary. Terpilih: garis primary 2px. Minggu dimulai Senin.
Baris agenda: jam mulai dan selesai di kiri, klien dan jenis pekerjaan di kanan, garis warna 4px di tepi kiri.
Warna menunjukkan jenis: laptop dan komputer (biru tua), CCTV (biru langit #0369a1), listrik dan jaringan (amber #b45309), lainnya (abu). Selalu disertai ikon dan teks.
Tentatif dan Menunggu konfirmasi bergaris putus-putus berlabel "belum pasti". Dibatalkan disembunyikan secara default. Jadwal bertabrakan diberi ikon peringatan merah.
Klik jadwal membuka panel detail (di HP halaman penuh) dengan aksi Ubah, Selesai, Batalkan, Salin pesan WhatsApp, dan Buka Maps (bila ada alamat).
Halaman per fitur

Beranda. Jadwal hari ini (daftar urut jam), jumlah Perlu ditinjau, tagihan lewat jatuh tempo, dan utang pemasok. Banner peringatan bila bot belum di-/start atau pengingat gagal terkirim.

Perlu ditinjau. Daftar bertab: Menunggu konfirmasi, Belum sepakat, Bentrok, Pesan gagal. Tiap baris memuat alasan, sumber, waktu, dan aksi Konfirmasi, Ubah, Hapus, atau Proses ulang. Pesan gagal menampilkan sisa hari sebelum pesan asli dihapus.

Pengeluaran. Daftar dengan filter tanggal, kategori, klien, dan status bayar, serta total sesuai filter. Tab: Semua, Belum ditagihkan, Utang pemasok. Form: nominal, kategori, tanggal, nama barang, pemasok, status bayar, klien atau jadwal, catatan.

Klien. Daftar dengan pencarian nama, kontak, atau alias. Detail bertab: Kontak, Pekerjaan, Dokumen, Piutang. Aksi arsipkan, serta gabungkan duplikat dengan pratinjau data yang akan dipindahkan.

Dokumen. Tab Penawaran, Invoice, Kwitansi. Form dengan baris item (tipe, uraian dengan saran, jumlah, satuan, harga), ringkasan total yang dihitung langsung, pratinjau, lalu Finalkan. Detail menampilkan status, riwayat versi, unduh PDF, dan untuk penawaran "Jadikan invoice". Dokumen terkunci memberi ikon gembok dan aksi "Buka kunci".

Pembayaran dan piutang. Daftar tagihan dengan sisa, jatuh tempo, dan kelompok umur (0 sampai 7, 8 sampai 30, di atas 30 hari, dihitung dari tanggal invoice). Dari detail invoice: daftar pembayaran (timeline) dan "Catat pembayaran". Koreksi berupa entri pembalik, bukan hapus. Kelebihan bayar ditolak dengan pilihan "Catat sebagai kelebihan bayar".

Rekap kas. Pemilih bulan; kartu uang masuk (accent-soft), uang keluar (putih), dan laba (gradasi); grafik batang pil solid dan berarsir; rincian per kategori; jumlah entri yang belum dihitung; ekspor CSV atau Excel.

Unit (Fase 4). Papan per tahapan status seperti kanban dengan kolom accent-soft dan kartu bersudut 20px, tanpa geser-lepas; status dipindah lewat tombol dengan konfirmasi. Detail: stepper status, checklist kelengkapan, catatan kondisi berurutan waktu dengan penanda "Internal" atau "Tampil ke klien", kartu persetujuan biaya bergradasi, dan salin tautan status.

Pengaturan. Profil usaha, akun Telegram dan nama teknisi di chat, jam pengingat, ambang konfirmasi, kategori, opsi penanganan bentrok, serta ekspor data.

Login. Satu kartu putih di tengah, lebar 420px dan tidak menyempit (shrink-0), sudut 20px, bayangan card. Kepala setinggi 112px bergradasi primary ke primary-deep dengan aksen bulat accent transparan, berisi nama VesaApp dan satu kalimat penjelas berwarna accent-soft. Isi: label "Akun admin", bantuan akun Google, tombol pil "Masuk dengan Google" selebar kartu, kotak info accent-soft bersudut 12px "Akses terbatas" dengan teks accent-strong, dan catatan kaki text-muted.

Portal klien (Fase 4). Satu kolom tanpa sidebar: stepper status, catatan yang tampil ke klien, dan dokumen milik klien itu. Harga beli, laba, pengeluaran, dan catatan internal tidak pernah tampil.

Proses ulang

Tampilkan "Sebelum" dan "Sesudah" berdampingan dengan kolom yang berubah diberi latar accent-soft. Perubahan baru berlaku setelah dikonfirmasi.

Format

Bahasa Indonesia. Uang Rp 375.000. Tanggal 24 Desember 2026, di tabel 24 Des 2026. Jam 14.30 WIB. Data kosong ditulis -.

Lakukan dan hindari
Gunakan komponen yang sama untuk fungsi yang sama.
Pastikan semua aksi bisa dipakai dengan keyboard dan fokusnya terlihat.
Kontras teks minimal 4,5:1.
Jangan menambah warna merek lain, font dekoratif, efek kaca, atau animasi di luar bagian Gerak.
Jangan menyembunyikan aksi penting hanya di balik hover.