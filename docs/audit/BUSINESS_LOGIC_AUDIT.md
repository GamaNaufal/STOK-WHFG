# STOK-WHFG Business Logic Audit

**Audit logika bisnis PT Yamatogomu Indonesia • 21 Desember 2026**

Acuan kerja `Export-plan` pada `77a137b6d5441e991e453f96b5324d995ad36017` beserta perubahan lokal yang belum dikomit. Pemeriksaan statis, tanpa menjalankan Laravel, mengakses basis data, atau mengubah implementasi.

## 1. Ringkasan eksekutif

**Penilaian — Tunda persetujuan rilis untuk jalur pengeluaran lokal sampai kontrol P0 diverifikasi.** Sesi picking normal memeriksa seluruh part, jumlah, kelayakan box dan lokasi sebelum memotong stok. Namun ada jalur konfirmasi langsung yang masih terdaftar. Jalur itu bisa mengeluarkan stok tanpa DO, mengeluarkan sebagian item, atau mengulang pengeluaran saat respons hilang. Koreksi berbasis sesi tidak menjangkau seluruh transaksi tersebut. Temuan tersebut menunjukkan risiko. Audit ini tidak mengukur selisih aktual di gudang.

**28 temuan** pada jalur lokal, ekspor dan fungsi bersama. Satu skenario dapat melibatkan beberapa temuan yang saling bergantung.

| Keparahan | Jumlah | ID temuan |
|---|---:|---|
| CRITICAL | 4 | 001, 002, 003, 005 |
| HIGH | 21 | 004, 006, 007, 008, 009, 010, 011, 012, 013, 014, 015, 016, 017, 018, 019, 021, 023, 024, 026, 027, 028 |
| MEDIUM | 2 | 020, 022 |
| LOW | 1 | 025 |

Sebanyak 25 temuan menjelaskan perilaku yang dapat ditelusuri langsung dari kode. Dua risiko konkurensi memerlukan pembuktian dengan dua koneksi dan satu kewenangan perubahan kuantitas memerlukan keputusan bisnis. Tidak ada temuan yang dinyatakan terkonfirmasi melalui eksekusi tes.

**Urutan risiko untuk operasi**

1. Cocokkan setiap pengeluaran tanpa sesi dengan bukti serah terima, pengguna, batch dan DO. Prioritaskan batch berulang serta DO terhapus dengan pemenuhan positif. Jangan otomatis membalik stok sebelum fisik diverifikasi.
2. Kendalikan perubahan jumlah sesudah PPC, pemulihan hasil split dan pelepasan box yang sudah diambil. Sistem bisa menyatakan stok bebas saat barang masih di area persiapan.
3. Lindungi riwayat penerimaan dari koreksi dan penghapusan relasi. Opname membuktikan keberadaan label yang dipindai. Kekurangan di dalam box dan selisih lokasi memerlukan pemeriksaan lain.
4. Pisahkan stok fisik, layak kirim, bebas dan terikat per lingkup. Contoh dampak pelaporan adalah permintaan 100 PCS yang tampak hanya 40 setelah split, serta box milik A yang muncul pada filter stok B karena dialokasikan ke B.

**Kontrol yang perlu dipertahankan** Nomor box memiliki siklus pemakaian lintas gudang. Lokasi memiliki batas unik. Penyelesaian picking normal bersifat atomik. Ekspor memakai revisi, token, penguncian, validasi pemilik dan pemeriksaan isi pallet. Opname menyimpan acuan awal dan jejak scan. Kontrol ini membantu rekonstruksi tetapi belum membentuk buku mutasi PCS yang lengkap.

## 2. Inventaris proses bisnis

Status “ada” berarti ditemukan jalur implementasi. “Terbatas” menunjukkan kemampuan parsial. “Tidak ditemukan” berlaku untuk checkout ini. Nomor dalam kolom terakhir merujuk ke BL pada bagian 5.

| Modul | Proses | Aktor utama bawaan | Status | Temuan |
|---|---|---|---|---|
| Autentikasi, profil dan akses | Login aktif, profil, hak per peran, cabut akses | Semua, Admin | Ada | 18, 27 |
| Master Part bersama | Nomor, alias dokumen, kapasitas, arsip | Admin Warehouse, Admin | Ada | 10, 12, 13 |
| Customer | Teks DO lokal, master ekspor, alias, alamat, tautan, arsip dan pulih | Admin, pengguna ekspor | Ada | 17, 22 |
| Lokasi dan pallet | Master per lingkup, okupansi, nomor, label, kapasitas | Warehouse, Ekspor | Ada | 21, 26 |
| Penerimaan lokal | Draft sesi, simpan, input langsung saat assign | Warehouse | Ada | 10, 11, 26 |
| Penerimaan ekspor | Draft batch, terima, antrean, penempatan | Operator Ekspor | Ada | 17, 22 |
| Inventaris dan relokasi | Detail part, box, pallet, pindah, gabung, pindah massal | Warehouse, Ekspor, Admin | Ada | 9, 21 |
| Order dan jadwal lokal | Buat, koreksi, persetujuan PPC, split, restore, hapus | Sales, PPC, Admin Warehouse, Admin | Ada | 3, 5–8, 15–16, 23, 28 |
| Alokasi lokal | Reservasi manual dan simulasi FIFO | Warehouse | Ada | 4, 6, 8–9, 16 |
| Picking dan barcode | Verifikasi awal, daftar ambil, scan final | Warehouse | Ada | 1, 4, 6, 24 |
| Ketidaksesuaian dan penahanan | Blokir sesi lokal, masalah dan pengembalian ekspor | Operator, Admin Warehouse | Terbatas | 18, 24–25 |
| Pengeluaran lokal | Selesai per sesi, jalur langsung, Redo | Warehouse, Admin Warehouse | Ada | 1–5, 24 |
| Box Not Full | Pelengkap/tambahan lokal, eksternal/pecah ekspor | Warehouse, Supervisi | Ada | 8, 12, 16–17 |
| Delivery ekspor | Impor, susun dan finalisasi pallet, reservasi, revisi, batal, siap dan selesai | Operator Ekspor, pengelola berizin | Ada | 17–18, 22 |
| Stok milik customer | Reservasi, pengecualian, peninjauan data lama | Admin atau pemberian khusus | Ada, internal | 17, 22 |
| Kedaluwarsa, QA, packing | Peringatan, tahan, tolak, ganti identitas, penerimaan bertahap | Admin Warehouse, Supervisi | Ada | 9, 11, 13 |
| Kerusakan | Penggantian box ekspor terikat, koreksi/hapus stok lainnya | Pengelola stok | Terbatas | 12, 14 |
| Penyesuaian stok | Edit, hapus satu/batch/pallet dan audit | Admin Warehouse, Supervisi sesuai hak | Terbatas | 12–14, 20 |
| Opname | Sesi per lingkup, scan bersama, rekonsiliasi, Excel | Operator, Admin Warehouse | Ada | 19–20 |
| Audit mingguan | Dapat memulai opname manual | Penanggung jawab belum ditetapkan | Jadwal dan persetujuan khusus tidak ditemukan | 19 |
| ROP | Perhitungan dan notifikasi pengadaan | Belum ditetapkan | Tidak ditemukan | §6 |
| Akses pelanggan | Tampilan eksternal per akun pelanggan | Tidak ada peran customer | Tidak ditemukan | §6, 22 |
| Pengumuman | Pesan per delivery/box, sasaran, kuota dan sinkronisasi | Admin Warehouse, Supervisi | Ada | §9 |
| Analitik dan laporan | Stok, aktivitas, pemenuhan, pengiriman, masalah, unduhan | Sesuai hak | Ada | 7, 13, 21–23, 25 |
| Jejak audit | Riwayat, pencarian, rincian dan ekspor | Supervisi, Admin | Ada | 13–15, 24 |
| Impor dan cetak | Excel rencana ekspor, laporan Excel, PDF picklist, label dan cetak browser | Sesuai fitur | Ada | §9–10 |

### Matriks tanggung jawab

**A** Admin Utama (padanan Admin IT), **W** Warehouse Operator, **G** Admin Warehouse, **S** Supervisi, **J** Sales, **P** PPC, **E** Operator Ekspor. ✓ berarti hak dasar, ~ berarti sebagian atau bersyarat, – tidak diberikan secara bawaan. QA dan packing adalah pihak fisik yang hasilnya dicatat akun internal. Customer bukan akun aplikasi.

| Tindakan | A | W | G | S | J | P | E |
|---|---|---|---|---|---|---|---|
| User, konfigurasi akses dan dashboard | ✓ | – | – | – | – | – | – |
| Master part, lokasi lokal | ✓ | – | ✓ | – | – | – | – |
| Lokasi ekspor | ✓ | – | – | – | – | – | ✓ |
| Lihat master customer ekspor | ✓ | – | ✓ | ✓ | – | – | ✓ |
| Kelola customer, reservasi khusus, pengecualian | ✓ | – | – | – | – | – | – |
| Buat DO dan revisi saat correction | ✓ | – | – | – | ~ | – | – |
| Setujui, tolak, kembalikan DO | ✓ | – | – | – | – | ✓ | – |
| Lihat jadwal lokal | ✓ | ✓ | ✓ | – | – | ✓ | – |
| Split, restore, Redo | ✓ | – | ✓ | – | – | – | – |
| Hapus jadwal lokal, hentikan paksa sesi | ✓ | – | – | – | – | – | – |
| Input, assign, ambil, scan, batal sesi sendiri, selesaikan lokal | ✓ | ✓ | ✓ | – | – | – | – |
| Ajukan Not Full lokal / siapkan ekspor | ✓ | ~ lokal | ✓ | – | – | – | – |
| Setujui/tolak Not Full | ✓ | – | – | ✓ | – | – | – |
| Putuskan masalah scan kedua lingkup | ✓ | – | ✓ | – | – | – | – |
| Lihat stok lokal / ekspor | ✓ | ~ lokal | ✓ | ✓ | – | ~ lokal | ~ ekspor |
| Edit box lokal / hapus lokal | ✓ | – | ✓ | ~ hapus | – | – | – |
| Koreksi dan hapus stok ekspor, QA kedua lingkup | ✓ | – | ✓ | ✓ | – | – | – |
| Pindah batch box dalam satu lingkup | ✓ | – | – | – | – | – | – |
| Rencana, penerimaan, persiapan, pengiriman ekspor | ✓ | – | – | – | – | – | ✓ |
| Jalankan opname | ✓ | ~ lokal | ✓ | ~ baca | – | – | ~ ekspor |
| Laporan / audit trail | ✓ | – | ~ laporan | ✓ | – | – | – |

Dasar matriks di `config/feature_access.php:3–61,81–163`, `config/feature_actions.php:5–82`, `app/Services/FeatureAccessService.php:12–126`, `routes/web.php:21–45`. Mode lokal/pengujian menambah hak debug. Menu, aksi anak, prasyarat, pembatasan peran eksplisit dan pengecekan pemilik berlaku bersama. Periksa pemberian aktual di `role_feature_access` sebelum menafsirkan tabel sebagai daftar personel yang berwenang. Pembatalan seluruh rencana ekspor memerlukan hak pembatalan dan penghapusan serta peran yang diperbolehkan. Hak pengelolaan stok saja tidak cukup. Admin dapat menjalankan tindakan lintas fungsi. Tidak ditemukan pemeriksaan umum agar pembuat dan pemberi persetujuan selalu berbeda orang.

## 3. Pemetaan proses yang berjalan

Setiap baris mengikuti urutan pemicu, validasi, hasil tersimpan dan jalur pemulihan. Aktor mengacu pada matriks. Nama kelas dalam teks dapat ditemukan di `app/Http/Controllers`, `app/Services` atau `app/Models` sesuai sufiks. Istilah transaksi di bawah berarti transaksi basis data. Gerakan barang di lantai gudang tetap membutuhkan konfirmasi fisik.

### 3.1 Identitas, master dan penerimaan

| Proses dan pemicu | Prasyarat, data dan keputusan | Hasil serta dampak | Gagal, alternatif dan pemulihan |
|---|---|---|---|
| Pengguna masuk atau keluar | Kredensial dan is_active, regenerasi sesi. Middleware auth, active dan features memeriksa rute. Profil milik sendiri | Sesi dan akses, tanpa mutasi PCS | Akun nonaktif ditolak. Admin mengganti role dan izin. Periksa sesi kerja yang belum diserahterimakan |
| Admin mengatur peran | Pilih role, fitur, aksi dan mode dashboard. Hak anak mengikuti prasyarat | Simpan pengaturan dan audit, efektif pada permintaan berikut | Tindakan tanpa izin ditolak. Pulihkan pengaturan dari audit |
| G membuat/mengubah part | Nomor unik bersama, PCS per box positif, nomor dokumen sebagai referensi. Periksa pemakaian sebelum ganti nomor atau arsip | part_settings dan part_document_numbers. Tidak mengalikan ulang stok lama | Part terpakai dilindungi, draft ekspor juga membatasi kapasitas. Arsip menjaga histori. Tidak ditemukan rute restore part setara customer |
| Pengelola menyimpan customer ekspor | Nama, kode, alias yang dinormalisasi, alamat, revisi. Pemilihan aktif atau nama umum yang dikonfirmasi | Master, alias dan tautan ke rencana. Nama rencana tersimpan. DO lokal memakai teks bebas | Benturan atau revisi lama ditolak. Arsip diblokir pemilik stok, draft terpilih, rencana dan pengecualian aktif. Restore mengaktifkan kembali |
| G/E mengelola lokasi | Kode sesuai lingkup. Periksa okupansi, relasi dan histori pallet ekspor | Lokasi master, penunjuk okupansi, audit. Belum ada PCS masuk | Pindahkan barang dahulu. Tidak ditemukan tahap penonaktifan sementara untuk pemeliharaan |
| W/G menerima lokal | Pilih pallet lama atau buat baru, ID 8 digit lalu part tepat, kuantitas standar, lokasi master. Simpan setelah tinjau | Sesi scan menjadi box, pivot pallet, ringkasan, lokasi, stock_inputs dan stock_input_boxes. Label dapat dicetak | Tolak ID aktif tersimpan, duplikat draft, part asing, konflik lokasi dan jumlah berbeda. Bersihkan draft atau ulangi setelah cek histori. Tidak ada pembatalan satu dokumen setelah posting |
| E menerima ekspor | Mulai draft sendiri, scan bertoken, part dan customer opsional untuk kepemilikan, validasi revisi dan tanggal. Proses batch atau terima satu | Box received, pada tahap terpisah konfirmasi pallet/lokasi menjadi stored, catat pergerakan. Rekomendasi mengikuti kebutuhan dan stok | Hapus baris atau buang draft. Master berubah saat proses batch meminta pindai ulang. Konflik token, kapasitas, reservasi, issue atau tujuan membatalkan tahap bersangkutan |
| W/G/E relokasi atau gabung | Pilih sumber, tujuan, cek isi, proses aktif dan lokasi. Ekspor memeriksa kapasitas, rencana dan revisi. Admin dapat meninjau dan memindah batch box | Ubah pivot atau current_pallet_id, sinkronkan asal/tujuan, lepaskan lokasi kosong dan catat histori. PCS bersih nol | Muat ulang jika sumber berubah. Kembalikan lewat perpindahan yang sah setelah verifikasi fisik |
| G/S koreksi, kerusakan, hapus | Lokal edit aktif dengan alasan, hapus satu/batch/pallet sesuai hak. Ekspor periksa revisi atau sidik isi pallet, alasan dan konfirmasi | Ubah saldo atau arsip. Box ekspor rusak terikat dapat melepas komitmen dan membuka kebutuhan pengganti part/PCS sama | Blokir bila terikat sesuai jalur. Tinjau kandidat FIFO dan ikat pengganti. Tidak ada pemulihan universal atau persetujuan selisih opname |

Bukti utama di AuthController 25–39, UserController 120–172, FeatureAccessController 51–98, PartSettingController 57–121, PartRetirementService 17–76, ExportCustomerService 33–125, ExportCustomerController 47–102, MasterLocationController 55–121, StockInputController 161–336 dan 817–978, ExportReceivingBatchService 28–118, ExportStockReceivingService 40–95 dan 120–306, MergePalletController 490 dst., MovePalletController 120 dst., StockBoxMoveBatch 46–84, ExportStockAdminService 127–317 dan ExportDamagedBoxService 23–169.

```mermaid
flowchart TD
    A[Identifikasi box dan part] --> B{Lingkup}
    B -->|Lokal| C[Draft sesi dan pallet]
    C --> D{Siklus ID dan lokasi valid}
    D -->|Tidak| E[Periksa ulang draft dan fisik]
    D -->|Ya| F[Simpan box dan bukti masuk]
    B -->|Ekspor| G[Draft batch atau satu box]
    G --> H{Token dan master valid}
    H -->|Tidak| E
    H -->|Ya| I[Received tanpa lokasi akhir]
    I --> J[Konfirmasi penempatan]
    J --> K[Stored pada pallet]
    F --> L[Stok fisik]
    K --> L
    L --> M{Layak dan bebas}
    M -->|Ya| N[Kandidat alokasi]
    M -->|Tidak| O[Reservasi, proses aktif atau QA]
```

### 3.2 Permintaan dan pengeluaran lokal

| Pemicu | Urutan dan validasi | Hasil | Pengecualian dan pemulihan |
|---|---|---|---|
| J mengajukan DO | Customer, tanggal, part unik dan PCS positif, cocok master. PPC meninjau dampak lalu memilih approve dengan catatan, reject atau correction | Header dan item pending. Keputusan mengubah status dan catatan tanpa mengurangi stok | Pemilik atau Admin mengganti item saat correction lalu pending. Rejected tidak memiliki kirim ulang langsung |
| G memecah DO | Induk approved/partial, tanpa sesi operasional, assignment atau Not Full pending. Jumlah tiap part lebih kecil dari baris asal | Kurangi induk, buat anak approved. Jumlah gabungan tetap | Restore menambahkan baris anak ke induk dan mengarsipkan anak. Periksa BL-005 sebelum memulihkan |
| W/G menyiapkan stok | Jadwal mengurutkan tenggat dan mensimulasikan stok. Pilih box tersimpan atau input baru untuk approved. Part dan cakupan diperiksa ulang | Assignment pada box, sesi pending, input baru menambah stok, konfirmasi kelebihan menaikkan DO | Sebagian pilihan dapat dilewati. Periksa daftar yang benar-benar tersimpan. Reservasi manual berbeda dari simulasi |
| W/G meminta Not Full | ID, part, PCS di bawah standar, DO, tipe dan tujuan. S atau Admin memeriksa kembali order, kapasitas, pallet dan identitas | Approve menciptakan box baru, penerimaan dan assignment. Supplement mengisi sisa, additional menambah kebutuhan. Reject tidak menambah stok | Pending menahan proses. Tolak dan ajukan ulang jika tidak cocok. Bukan pemecahan box lokal |
| W/G mulai mengambil | Kunci operasi, DO dan sesi. Ambil assignment sendiri lalu FIFO bebas. Buat ulang item pending dengan jumlah tepat per part | Satu sesi aktif global untuk Lokal, item per box. Verifikasi awal menyimpan daftar ID unik. Picklist PDF/print menurut akses | Kurang atau sesi lain aktif menggagalkan start. Tidak ada perubahan PCS. Batal atau tunggu kedaluwarsa verifikasi yang memenuhi syarat |
| W/G scan akhir | Cocokkan box dengan item sesi. Kesalahan awal hanya NG. Kesalahan final membuat issue dan memblokir sesi | Scan valid menjadi scanned. G/Admin menyetujui pembukaan kembali, operator tetap harus memindai yang benar | Scan final kedua konflik. Tidak ada keputusan tolak issue lokal tersendiri yang ditemukan. Admin dapat menghentikan sesi |
| W/G menyelesaikan | Seluruh item final dipindai, tak ada issue pending. Validasi sisa per part, box, assignment dan lokasi valid | Pemenuhan, withdrawal per box, tanda keluar, ringkasan, audit, sesi dan DO completed | Gagal validasi tidak memotong stok. Ulangi setelah cek hasil. Jalur langsung memiliki syarat lain |
| G/Admin Redo | Sesi selesai, sekali dalam lima hari, identitas dan lokasi konsolidasi tersedia | Kembalikan box ke satu pallet, reverse withdrawal, kurangi fulfilled, reset assignment terkait dan batalkan permintaan terkait, DO processing | Konflik lokasi atau penggunaan ID memerlukan pemeriksaan. Tidak ditemukan proses retur setelah jendela berakhir |
| Admin menghapus jadwal | Cek induk/anak dan histori sesi. Lepas assignment, hapus detail sesi dan issue pending, tutup sesi dan arsipkan DO | Stok belum keluar tidak bertambah, ketersediaan dapat berubah | Setelah completion normal gunakan Redo. Periksa fisik, permintaan pending dan pengeluaran langsung |

```mermaid
flowchart TD
    A[Sales membuat DO] --> B[PPC menilai pending]
    B -->|Koreksi| C[Sales mengganti rincian]
    C --> B
    B -->|Tolak| D[Rejected]
    B -->|Setuju| E[Jadwal tanpa reservasi otomatis]
    E --> F[Opsional split, assign atau Not Full]
    F --> G{Sesi bebas dan kombinasi tepat}
    G -->|Tidak| H[Tunggu atau hitung ulang]
    G -->|Ya| I[Sesi scanning]
    I --> J[Verifikasi awal]
    I --> K[Scan final]
    J --> K
    K -->|Salah| L[Blocked dan issue]
    L -->|Persetujuan buka| K
    K -->|Semua sesuai| M[Validasi ulang dan withdrawal]
    M --> N[Completed]
    N -->|Redo yang memenuhi syarat| O[Processing dan stok kembali]
    O --> G
    I -->|Batal| P[Lepas kunci sesi]
    E -.-> Q[Konfirmasi langsung per part]
    R[Permintaan tanpa DO] -.-> Q
    Q --> S[Withdrawal tanpa sesi]
```

Dasar di DeliveryOrderController 223–415, 473–663 dan 818–1053, DeliveryAssignController 1023–1495, NotFullBoxRequestController 160–475, DeliveryPickController 413–644, 766–1373 dan 1379–1517, StockWithdrawalController 419–625. Garis putus-putus menunjukkan rute terpisah. Verifikasi awal dan scan akhir memiliki bukti berbeda.

### 3.3 Siklus ekspor

| Pemicu dan aktor | Kondisi serta alur | Perubahan dan hasil | Kegagalan atau pemulihan |
|---|---|---|---|
| E menyusun delivery | Input atau pratinjau Excel satu kode, maksimal 500 baris terisi, kosong/nol diberi peringatan, part berbeda, tentukan customer, sumber stok, tenggat, PCS dan standar | Rencana draft, snapshot komposisi dan revisi. Token melindungi pengulangan. Impor sendiri belum memindahkan stok | Koreksi baris, nama ambigu atau kode ganda. Konfirmasi duplikasi sesuai pemeriksaan saat simpan |
| E menyusun pallet | Alokasikan komposisi part/PCS ke pallet dan lokasi. Finalisasi sesuai revisi dan kebutuhan | Plan final, reservasi lokasi serta rekomendasi. Header delivery masih dapat berstatus draft | Buka kembali atau batalkan perencanaan bila komitmen mengizinkan. Finalisasi berbeda dari persetujuan PPC lokal |
| Sistem dan E menyiapkan | Periksa tenggat, ID, komposisi, pemilik, sumber umum, kebutuhan pengganti dan pallet tertahan. Jalur otomatis mencari pallet yang lengkap. Rekomendasi lain terkait notice | Komitmen export_fulfillment_boxes. Simpan posisi fisik terpisah dari target. Pemberitahuan dan tahap persiapan menentukan scan wajib | Stok kurang tetap menunggu. Pengecualian khusus untuk box, siklus, item dan delivery memerlukan izin dan alasan |
| G menyiapkan Not Full, S memutuskan | Gunakan yang sudah ada atau siapkan external/split. Periksa ulang revisi, sumber, tujuan dan konfirmasi fisik | Eksternal menambah PCS, split membagi sumber. Buat komitmen dan tempatkan dalam transaksi | Jika sudah terisi gunakan stok yang ada. Bila ditolak kebutuhan tetap ada. Bila sumber berubah siapkan ulang |
| E mencari, memindai dan menempatkan | Pencarian hanya petunjuk. Scan wajib sesuai kondisi sumber. Periksa token, revisi dan posisi. Konfirmasi penempatan menulis movement | Salah scan menahan pekerjaan. G/Admin memutuskan salah input tanpa fisik atau mengarahkan pengembalian | Pelapor mengonfirmasi kembali ke lokasi. Box asing dapat diregistrasi saat pengembalian setelah validasi master dan keputusan |
| E merevisi atau menyiapkan kirim | Tinjau dampak revisi, tahan pallet terkait, konfirmasi pengembalian bila perlu. Periksa isi fisik terhadap komitmen dan lokasi | Revisi membuka ulang kesiapan terdampak. Ready dapat memindahkan pallet dan mengunci isi. Reopen belum mengubah PCS | Batalkan usulan atau hitung ulang bila revisi berubah. Pembatalan rencana memeriksa sidik isi, hak dan pengembalian |
| E menutup pengiriman | Semua pallet siap, pemeriksaan isi ulang, tidak ada issue pemblokir atau revisi terkait | Box shipped dan diarsipkan, pallet pensiun, lokasi bebas, pengecualian dikonsumsi, rencana completed dan diarsipkan | Token sama mengulang hasil. Tidak ditemukan Redo ekspor setelah completed. Pembatalan sebelum kirim tidak dihitung sebagai shipment |

```mermaid
flowchart LR
    A[Rencana ekspor] --> B[Pallet final dan lokasi]
    B --> C[Alokasi sesuai sumber]
    D[Stok dan kepemilikan] --> C
    C --> E{Butuh pecahan}
    E -->|Ya| F[Siapkan dan setujui Not Full]
    F --> G[Penempatan]
    E -->|Tidak| H[Persiapan dan scan bila wajib]
    H -->|Salah| I[Issue dan tindak lanjut]
    I --> H
    H -->|Sesuai| G
    G --> J[Siap]
    J -->|Buka ulang| G
    J -->|Lengkap| K[Shipped dan arsip]
    G -->|Revisi atau batal| L[Konfirmasi kembali dan lepas komitmen]
    L --> M[Revisi aktif atau arsip batal]
```

Bukti di ExportDeliveryPlanImportService 188–243, ExportDeliveryPlanService 75–316, ExportBoxRequirements 10–58, ExportPalletPlanningService 70–217, ExportStockAllocationService 23–145 dan 166–272, ExportPickingService 77–295, ExportPickingIssueService 24–153, ExportDeliveryAdjustmentService 146–211, ExportDeliveryPlanDeletionService 46–153 dan ExportFulfillmentCompletionService 32–345.

### 3.4 QA, penghitungan dan pemantauan

```mermaid
flowchart TD
    A[Sinkronisasi umur] --> B[Peringatan pada 9 bulan]
    B --> C[Kedaluwarsa pada 12 bulan atau batas reaktivasi]
    C --> D{Bebas dari proses penghalang}
    D -->|Ya| E[Serah QA dan simpan asal]
    D -->|Tidak| F[Selesaikan keterikatan]
    E -->|Ditolak| G[Keluarkan sumber dan simpan jejak]
    E -->|Lulus| H[Serah packing]
    H --> I[Terima ID baru dan cocokkan PCS]
    I --> J[Aktif satu bulan dengan umur asal]
    J --> C
```

```mermaid
flowchart LR
    A[Mulai per lingkup] --> B[Acuan awal]
    B --> C[Scan bersama]
    C --> D[OK, duplikat atau NG]
    D --> E[Perbarui terhadap stok berjalan]
    E --> C
    E --> F[Konfirmasi selesai]
    F --> G[Ringkasan tetap dan Excel]
    G -.-> H[Tindak lanjut selisih belum terhubung]
```

Petugas QA internal mencatat hasil per anggota. Sumber lokal yang ditolak dihapus permanen setelah menyalin riwayat, sedangkan ekspor menggunakan arsip. Penerimaan hasil dapat bertahap dengan referensi transaksi, identitas dan jumlah. Peringatan masih layak. Penghitungan umur, status tersimpan dan batas reaktivasi perlu dibedakan. Rujukan di ExpiredBoxService 26–73, ExpiredBoxHandlingService 24–214, ExpiredBoxPackingReceiptService 88–98, ExportExpiredBoxHandlingService 20–130.

Operator opname memulai dengan token dan lingkup. Sesi aktif yang sama dipakai bersama. Pindai ID box, perbarui acuan, lalu konfirmasi selesai. Sesi gagal dapat dilanjutkan. Tidak ada perubahan saldo dari start, scan, refresh, finish maupun Excel. Pengumuman delivery menyesuaikan sasaran dan kuota saat status berubah, sedangkan laporan membaca transaksi dan audit. Detail pelaporan ada di §9. Rujukan di StockOpnameService 19–204 dan DeliveryAnnouncementService 33–165.

## 4. Analisis siklus persediaan

### 4.1 Sumber kebenaran dan satuan

| Konsep | Lokal | Ekspor | Batas interpretasi |
|---|---|---|---|
| Fisik sebenarnya | Hitung di lapangan | Hitung di lapangan | Tidak dapat ditentukan dari DB saja |
| Fisik menurut sistem | boxes belum keluar/hapus, termasuk expired. Opname memasukkan QA aktif | export_stock_boxes received/stored dan handling aktif untuk opname | Barang dalam penguasaan QA terpisah dari stok rak |
| Stok layak | Box::active, status, batas reaktivasi dan lokasi untuk pengambilan | ExportStockBox::eligible berbasis tanggal/reaktivasi dan state | Peringatan masih masuk. Kelayakan tidak sama dengan bebas |
| Tersedia bagi order | Unik per box layak berlokasi, kurangi assignment lain dan kunci aktif, masukkan reservasi sendiri sekali | Cocok part, PCS, pemilik/pengecualian, posisi, komitmen, issue, revisi dan aturan sumber | Total PCS belum membuktikan kombinasi box tepat |
| Reservasi | boxes.assigned_delivery_order_id | export_box_customer_reservations untuk pemilik dan export_fulfillment_boxes untuk komitmen | Persetujuan PPC dan urutan jadwal tidak mengikat box |
| Alokasi dan ambil | delivery_pick_items pada sesi aktif | Item pallet, notice, picking_started_at, scan dan movement | Lokasi fisik setelah ambil lokal belum direpresentasikan sebagai area transit |
| Verifikasi | verification_box_ids dan item scanned terpisah | picking_verified_at, revisi, pallet sumber dan scan | Cari box bukan bukti scan. Verifikasi belum memotong saldo |
| Penahanan / kerusakan | Sesi blocked, expired_status, QA. Tidak ada saldo rusak lokal tersendiri yang ditemukan | Issue terbuka, revisi tertahan, handling, penggantian rusak | Issue lokal tidak mengarantina seluruh box salah yang dipindai |
| Keluar | is_withdrawn dan stock_withdrawals completed | state shipped, arsip, plan.completed_at dan komitmen | Pemenuhan ditempatkan belum berarti sudah keluar |
| Kembali / koreksi | Redo menjadi reversed, edit dan hapus memengaruhi saldo langsung | Kembali saat revisi, koreksi stok, pergantian QA dan rusak | Tidak ada satu jurnal penyesuaian disetujui yang mencakup semuanya |
| Pecahan | pcs_quantity aktual dan is_not_full. Request menghasilkan penerimaan baru | Komposisi, source_box_id, receipt_pcs_quantity dan is_not_full | Gunakan jumlah aktual, jangan kalikan jumlah box dengan standar terbaru |

**Relasi inti.** Akun dan hak → aksi pengguna. Master part bersama → nomor teks pada box/item lokal dan ID beserta snapshot pada ekspor. Pallet lokal ↔ box melalui pallet_boxes, lokasi lewat stock_locations → master_locations. Pallet_items adalah ringkasan atau sumber lama bila tidak ada riwayat box. Stock_input_boxes mengikat penerimaan ke box. DO → item, anak, sesi → item scan, issue, withdrawal. Delivery ekspor → tautan customer, rincian → plan pallet → pallet rencana → item → komitmen → box → pallet fisik. Lokasi reservasi berbeda dari lokasi fisik. Header penanganan → detail → ID sumber dan pengganti. Sesi opname → item serta percobaan scan. Audit_logs menghubungkan jenis, model, ID, aktor dan waktu. Nomor label tanpa ID internal dan siklus tidak cukup untuk menyambung histori.

**Perhitungan.** Saldo per part dan lingkup seharusnya dapat dijelaskan sebagai saldo awal + penerimaan eksternal + retur fisik + koreksi naik − pengiriman bersih − afkir − koreksi turun. Pilih satu cara menghitung pembalikan agar Redo tidak ditambahkan dua kali. Perpindahan mengurangi asal dan menambah tujuan dengan delta total nol. Untuk stok di bawah tanggung jawab perusahaan, serah QA memindahkan tempat penguasaan, penggantian ID tidak menambah penerimaan eksternal, dan afkir memerlukan bukti pelepasan. Cocokkan kebijakan kepemilikan saat QA dengan manajemen.

**Konservasi pecahan.** Ekspor dengan kapasitas 100 dan kebutuhan 230 menghasilkan 2 × 100 + 1 × 30 sebelum revisi. Split satu sumber 100 menghasilkan 70 pada ID lama dan 30 pada ID baru, penerimaan anak 0. Dua permintaan yang menunjuk sumber sama tidak dapat sama-sama membelahnya setelah revisi dan perubahan status penuh. Sisa 70 bisa cocok untuk komitmen 70 tetapi tidak lagi kandidat sumber penuh. Pembatalan melepaskan/mengembalikan box, tidak otomatis menyatukan isi. Lokal, supplement 30 menambah 30 ke stok dan additional 30 juga menambah 30 ke DO. Jika fisiknya berasal dari 100 yang sudah tercatat, sistem akan menunjukkan 130 untuk fisik 100. Tidak ditemukan tindakan pemecahan lokal berpasangan.

**Saldo negatif dan duplikasi.** Jalur normal mengeluarkan box utuh sekali dan membandingkan PCS positif. Tidak ditemukan pengurangan normal yang langsung menghasilkan PCS box negatif. Nilai sisa yang dibatasi dengan max(0, …) tidak mendeteksi kelebihan fisik, duplikasi dokumen atau salah part. Unik per siklus mencegah dua pemilik aktif dalam jalur model, tetapi penggunaan ulang setelah keluar adalah desain. Dua label berbeda untuk barang fisik yang sama tetap memerlukan kontrol asal. Satu box pada dua relasi pallet tidak boleh dijumlah dua kali.

### 4.2 Uji skenario penerimaan secara statis

| Kejadian | Respons aktual, inventaris dan jejak | Pemulihan atau risiko |
|---|---|---|
| Scan ID sama dua kali | Sesi memeriksa daftar dan lokasi, ID sudah aktif tersimpan ditolak. Draft belum menambah stok | Hapus draft atau cek transaksi yang sudah berhasil |
| Dua staf memasukkan ID baru | Snapshot siklus, kunci registry dan pemeriksaan pemilik. Hanya klaim sah yang diharapkan tersimpan | Perlu uji dua koneksi MySQL. Pengecualian box lama tanpa lokasi di BL-026 |
| Part tidak ada, PCS nol, kurang atau lebih | Validasi part tepat dan kapasitas. Tolak tanpa mutasi. Kurang diarahkan ke Not Full | Koreksi master atau gunakan permintaan sah |
| ID baru dengan part valid tetapi salah fisik | Scan ID dan part berurutan tanpa referensi produksi pengikat. Untuk box yang ada, QR gabungan diperiksa terhadap ID, part dan PCS (StockInputController 354–407), lalu isi diperiksa kembali saat penyimpanan | Salah label baru bisa masuk dan tampil di part keliru. Cocokkan bukti produksi, bukan sekadar master |
| Lokasi salah / sibuk | Master lingkup lokal dan layanan lokasi, pemeriksaan pallet dan okupansi. Gagal membatalkan simpan | Pilih tujuan kosong. Draft/pallet sementara mungkin sudah dibuat |
| Gangguan sebelum simpan | Draft lokal dalam sesi, pallet kosong dapat sudah tercipta. Draft ekspor tersimpan | Muat ulang status. Sesi kedaluwarsa dapat membutuhkan scan ulang |
| Respons hilang saat simpan | Sebelum commit kegagalan DB dapat membatalkan tahap. Sesudah commit data tetap ada. Lokal membersihkan draft sebelum commit | Periksa ID dan histori sebelum scan baru. Ekspor menggunakan token dan batch processed |
| Koreksi sesudah terpakai | Lokal menolak withdrawn, assignment dan picking aktif. Ekspor membatasi box terikat | Redo bila memenuhi syarat. Tidak ada edit langsung shipment normal |
| Batal setelah penerimaan | Bersihkan sesi atau discard hanya untuk draft. Penghapusan stok merupakan aksi tersendiri | Cocokkan bukti masuk, pemakaian, alasan dan fisik. Tidak ada void end-to-end |
| Master berubah | Stok lama menyimpan PCS. Draft lokal dapat memakai standar lama, batch ekspor memeriksa ulang | BL-010. Verifikasi konversi ulang saat akan mengambil |
| ID sudah pernah dikirim | Boleh siklus baru bila pemilik lama sudah lepas dan proses lain tidak memblokir. Histori lama tetap terpisah | Periksa siklus sebelum Redo, jangan menimpa histori atau menganggap scan baru sebagai retur |

Dasar terutama StockInputController 37–53, 161–336, 584–707, 775–978, BoxIdentity 18–97, ClaimsGlobalBoxIdentity, Box 33–55 dan 149–176, ExportStockBox 14–35 dan 76–101, ExportStockReceivingService 40–83, StockOpnameInventory 29–90. **Rekonsiliasi penuh belum dapat dijamin** dari laporan masuk dikurangi keluar. Gunakan histori siklus, snapshot QA, Redo, mutasi, edit dan penghapusan. Tandai selisih tanpa jejak lengkap untuk verifikasi terhadap dokumen sumber dan hitungan fisik.

## 5. Temuan terperinci

Tingkat keparahan mengikuti skala permintaan. **CRITICAL** mencakup potensi salah kirim besar atau kerusakan saldo, **HIGH** selisih signifikan atau keputusan salah, **MEDIUM** gangguan bersyarat yang dapat dipulihkan, **LOW** dampak terbatas. Kode keyakinan asli dipertahankan untuk penelusuran. Perilaku yang dipastikan dari kode tetap dibedakan dari kejadian di produksi. Kolom hasil aktual menjelaskan konsekuensi menurut cabang kode dengan kondisi contoh terpenuhi. Tidak ada klaim hasil uji runtime.

### BL-001 — Pengeluaran dapat melewati seluruh sesi picking

| Atribut | Rincian |
|---|---|
| Keparahan | CRITICAL |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Integritas persediaan |
| Modul terdampak | Pengeluaran lokal |
| Aktor terdampak | W, G, Admin |
| File terdampak | (1) `routes/web.php`<br>(2) `config/feature_actions.php`<br>(3) `app/Http/Controllers/StockWithdrawalController.php`<br>(4) `resources/views/operator/delivery/fulfill.blade.php`<br>(5) `tests/Feature/ExpiredPalletLocationRetentionTest.php` |
| Baris relevan | (1) 232–238 · (2) 32–35 · (3) 419–499, 530–598 · (4) 33–37, 178–194 · (5) 125–131 |
| Deskripsi | Tidak semua barang keluar memiliki bukti picking. |
| Logika bisnis saat ini | Konfirmasi menerima referensi DO dan item opsional. Jika keduanya kosong, validasi order dilewati. UI utama mengarahkan ke sesi. Tes retensi pallet memang mengharapkan pengeluaran tanpa DO berhasil. |
| Logika bisnis yang diharapkan | Wajibkan dokumen asal, otorisasi dan bukti fisik untuk setiap pengeluaran. |
| Skenario bisnis | Stok dua box 100, permintaan langsung 100 tanpa DO. |
| Hasil aktual | Satu box withdrawn, batch completed, tanpa sesi atau item DO. |
| Hasil yang diharapkan | Tidak ada pengeluaran tanpa referensi yang diizinkan. |
| Dampak persediaan | Saldo turun 100 meski tidak ada verifikasi pengiriman. |
| Dampak operasional | Sulit membuktikan penerima, tujuan dan koreksi. |
| Akar penyebab | Rute lama berbagi izin penyelesaian dengan alur sesi. |
| Solusi yang disarankan | Inventarisasi pemakai rute. Wajibkan layanan completion yang sama atau jenis pengeluaran non-DO beralasan dan disetujui terpisah. |
| Uji regresi yang disarankan | Konfirmasi tanpa dokumen dan sebelum semua scan harus meninggalkan saldo, batch dan pemenuhan tetap. |
| Klarifikasi bisnis | Apakah sampel, scrap atau transfer boleh keluar tanpa DO? |

### BL-002 — Respons hilang dapat menghasilkan dua pengeluaran

| Atribut | Rincian |
|---|---|
| Keparahan | CRITICAL |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Konsistensi transaksi |
| Modul terdampak | Konfirmasi langsung |
| Aktor terdampak | W, G |
| File terdampak | (1) `app/Http/Controllers/StockWithdrawalController.php`<br>(2) `routes/web.php` |
| Baris relevan | (1) 423–451, 480–505, 530–569 · (2) 234 |
| Deskripsi | Pengulangan satu maksud bisnis bisa diproses sebagai perintah baru. |
| Logika bisnis saat ini | UUID batch dibuat di server setiap kali. Perhitungan memakai sisa saat itu. |
| Logika bisnis yang diharapkan | Satu maksud konfirmasi hanya boleh menghasilkan satu batch. |
| Skenario bisnis | DO 200, dua box 100. Minta 100, commit berhasil, respons hilang, lalu kirim ulang. |
| Hasil aktual | Permintaan kedua masih muat dalam sisa dan dapat mengambil box kedua. DO selesai. |
| Hasil yang diharapkan | Respons kedua merujuk batch pertama. |
| Dampak persediaan | Sistem mengurangi 200 untuk satu pengambilan fisik 100. |
| Dampak operasional | Selisih 100 dan status kirim berlebih. |
| Akar penyebab | Tidak ada token permintaan yang dipertahankan lintas percobaan. |
| Solusi yang disarankan | Simpan token unik bersama aktor, dokumen, rincian dan hasil dalam transaksi. Tolak token sama dengan data berbeda. |
| Uji regresi yang disarankan | Dua submit berurutan dan serentak pada koneksi terpisah menghasilkan satu batch. |
| Klarifikasi bisnis | Berapa lama perangkat menyimpan permintaan yang belum dikonfirmasi? |

### BL-003 — DO dengan pengeluaran parsial dapat diarsipkan tanpa koreksi

| Atribut | Rincian |
|---|---|
| Keparahan | CRITICAL |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Pemulihan tidak lengkap |
| Modul terdampak | DO dan riwayat pengiriman |
| Aktor terdampak | G, Admin, W |
| File terdampak | (1) `app/Http/Controllers/StockWithdrawalController.php`<br>(2) `app/Http/Controllers/DeliveryOrderController.php`<br>(3) `app/Services/ShipmentReportService.php`<br>(4) `routes/web.php`<br>(5) `tests/Feature/SystemIntegrityRegressionTest.php` |
| Baris relevan | (1) 480–499, 530–542, 566–602, 800–821 · (2) 990–1052 · (3) 57–110 · (4) 232–238, 358–359 · (5) 223–265 |
| Deskripsi | Pengeluaran langsung mengizinkan sebagian sisa dan tidak terhubung ke sesi. |
| Logika bisnis saat ini | Batas hanya melarang jumlah di atas sisa. Penghapusan menelusuri withdrawal melalui sesi atau status selesai. |
| Logika bisnis yang diharapkan | Setiap pemakaian mengunci penghapusan sampai pembalikan sah. |
| Skenario bisnis | DO 200 tanpa anak, keluarkan 100 langsung lalu hapus schedule processing. |
| Hasil aktual | DO deleted, withdrawal completed tetap ada. Audit batch mencantumkan DO tetapi baris withdrawal tidak membawa hubungan tersebut. |
| Hasil yang diharapkan | Penghapusan ditolak, atau ada pembalikan terdokumentasi dahulu. |
| Dampak persediaan | 100 tetap keluar tanpa DO aktif yang mencerminkan sisa. |
| Dampak operasional | Laporan legacy dapat kehilangan konteks pelanggan. Redo memerlukan sesi dan metode undo tidak terdaftar pada rute yang ditinjau. |
| Akar penyebab | Definisi exact hanya terhadap permintaan, histori diperiksa melalui satu jalur. |
| Solusi yang disarankan | Hubungkan withdrawal ke DO/item secara eksplisit, lindungi destroy dan rekonsiliasi batch lama memakai audit serta dokumen fisik. |
| Uji regresi yang disarankan | Setelah pengeluaran sebagian, hapus dan restore split harus ditolak sampai semua mutasi terselesaikan. |
| Klarifikasi bisnis | Apakah split satu-satunya cara pengiriman sebagian? |

### BL-004 — Alokasi bisa berubah sesudah pemilihan langsung

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | POTENTIAL RISK |
| Kategori | Konkurensi |
| Modul terdampak | FIFO dan assignment |
| Aktor terdampak | W, G |
| File terdampak | (1) `app/Http/Controllers/StockWithdrawalController.php`<br>(2) `app/Http/Controllers/DeliveryPickController.php`<br>(3) `app/Http/Controllers/DeliveryAssignController.php` |
| Baris relevan | (1) 123–183, 499–530 · (2) 475–501, 2423–2450 · (3) 1269–1326 |
| Deskripsi | Kandidat yang dibaca belum tentu masih bebas saat diperbarui. |
| Logika bisnis saat ini | Pemilihan awal memakai get tanpa kunci box. Setelah lock, konfirmasi mengecek keluar, expiry dan lokasi, tanpa memeriksa ulang assignment, part asal dan sesi aktif lain. |
| Logika bisnis yang diharapkan | Semua syarat harus benar saat kunci diperoleh. |
| Skenario bisnis | A membaca box X bebas. B mengikat X untuk DO lain dan commit sebelum A mengunci X. |
| Hasil aktual | Jika urutan ini terjadi, X masih bisa ditandai keluar oleh A. |
| Hasil yang diharapkan | Salah satu operasi gagal bersih dan menghitung ulang. |
| Dampak persediaan | Box terikat dapat hilang dari persediaan DO B. |
| Dampak operasional | Picklist B harus dibatalkan atau disusun ulang. |
| Akar penyebab | Filter pemilihan berada di luar validasi terakhir. |
| Solusi yang disarankan | Gunakan urutan kunci konsisten, baca ulang kepemilikan, sesi, part dan PCS setelah lock. Gunakan pilihan per ID dan versi. |
| Uji regresi yang disarankan | Gunakan penghalang dua koneksi antara pemilihan dan lock, uji juga edit part dengan PCS sama. |
| Klarifikasi bisnis | Tentukan prioritas antara permintaan langsung dan assignment yang belum selesai. |

### BL-005 — Restore split dapat menggandakan kebutuhan yang telah dikirim

| Atribut | Rincian |
|---|---|
| Keparahan | CRITICAL |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Pengelolaan status |
| Modul terdampak | Split lokal |
| Aktor terdampak | G, Admin |
| File terdampak | (1) `app/Http/Controllers/DeliveryOrderController.php`<br>(2) `app/Http/Controllers/StockWithdrawalController.php`<br>(3) `app/Http/Controllers/DeliveryPickController.php` |
| Baris relevan | (1) 598–662 · (2) 566–594 · (3) 490–494, 1348–1354 |
| Deskripsi | Restore memindahkan seluruh jumlah anak tanpa menghitung apa yang sudah dipenuhi. |
| Logika bisnis saat ini | Anak processing tanpa assignment/sesi aktif dapat lolos. Status dan sesi induk tidak diuji sebelum penambahan. |
| Logika bisnis yang diharapkan | Pulihkan hanya kebutuhan yang belum mempunyai riwayat pemenuhan dan lindungi induk terminal. |
| Skenario bisnis | Induk 60, anak 40. Keluarkan 20 langsung dari stok bebas untuk anak, lalu restore. |
| Hasil aktual | Anak diarsip, induk menjadi 100 tanpa kredit 20. Bahkan induk completed dapat dibuka lagi oleh restore anak yang belum diproses. |
| Hasil yang diharapkan | Tolak restore ketika salah satu sisi sudah dikirim atau sedang diproses. |
| Dampak persediaan | Total potensial 120 keluar untuk permintaan asal 100. |
| Dampak operasional | Pengiriman ganda atau sesi induk gagal ketika jumlah berubah. |
| Akar penyebab | Pemeriksaan hanya sebagian status anak dan assignment. |
| Solusi yang disarankan | Kunci kedua sisi, periksa seluruh histori, fulfilled dan revisi. Gunakan revisi sisa terotorisasi untuk kasus parsial. |
| Uji regresi yang disarankan | Uji anak processing 20, induk selesai, induk scanning dan restore normal tanpa aktivitas. |
| Klarifikasi bisnis | Bolehkah sisa anak dikembalikan sesudah induk dikirim? |

### BL-006 — Jadwal, verifikasi dan pemilihan menghitung kesiapan berbeda

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Logika bisnis tidak selaras |
| Modul terdampak | Jadwal dan FIFO |
| Aktor terdampak | W, G, PPC |
| File terdampak | (1) `app/Http/Controllers/DeliveryOrderController.php`<br>(2) `app/Http/Controllers/DeliveryPickController.php` |
| Baris relevan | (1) 67–122, 288–362 · (2) 293–354, 413–456, 2423–2468 |
| Deskripsi | Ketersediaan pada layar tidak menjamin sesi bisa dimulai. |
| Logika bisnis saat ini | Jadwal menerima pecahan lebih besar dari sisa, memakai quantity bruto dan stok legacy. Verifikasi menguji keberadaan pecahan. Start memilih box utuh yang muat terhadap sisa bersih. |
| Logika bisnis yang diharapkan | Satu hasil perhitungan harus menjelaskan kombinasi dan kekurangan untuk semua layar. |
| Skenario bisnis | Standar 100, butuh 30, hanya ada Not Full 70 bebas. Contoh lain, urutan 40, 30, 30 untuk 60. |
| Hasil aktual | Contoh pertama tampak cukup tetapi start gagal. Contoh kedua memilih 40 dulu lalu gagal meski 30+30 ada. |
| Hasil yang diharapkan | Nyatakan tidak cocok untuk 70. Gunakan 30+30 bila kebijakan FIFO memperbolehkan. |
| Dampak persediaan | Tidak ada pengurangan saat gagal. Stok simulasi order berikut dapat terdistorsi. |
| Dampak operasional | Operator mencari box yang sebenarnya tidak dapat diambil. |
| Akar penyebab | Tiga algoritme, tanpa pencarian ulang kombinasi dan tanpa pemecah seri waktu lokal yang konsisten. |
| Solusi yang disarankan | Satukan simulasi dan eksekusi berdasarkan ID, sisa, lokasi dan waktu lalu ID. Jelaskan bila aturan FIFO mengalahkan kombinasi alternatif. |
| Uji regresi yang disarankan | Uji kedua contoh, legacy tanpa box, sisa setelah fulfilled, waktu sama dan dua pecahan yang tepat. |
| Klarifikasi bisnis | Bolehkah melewati box tertua untuk memenuhi jumlah tepat? |

### BL-007 — Dashboard menghilangkan sisa pada induk split

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Ketidakkonsistenan laporan |
| Modul terdampak | Analitik dan Excel |
| Aktor terdampak | G, S, Admin |
| File terdampak | (1) `app/Http/Controllers/DeliveryOrderController.php`<br>(2) `app/Services/OperationalDashboardSources.php`<br>(3) `app/Services/OperationalDashboardService.php`<br>(4) `app/Services/WarehouseReportService.php`<br>(5) `tests/Feature/OperationalDashboardScopeTest.php` |
| Baris relevan | (1) 540–580 · (2) 182–194 · (3) 120–132, 163–183 · (4) 126–135 · (5) 470–484 |
| Deskripsi | Induk memiliki permintaan nyata tetapi selalu dikeluarkan selama ada anak aktif di basis data. |
| Logika bisnis saat ini | Split mengurangi jumlah induk. Analitik menganggap induk hanya wadah. Laporan fulfillment per DO tetap memuatnya. |
| Logika bisnis yang diharapkan | Hitung kuantitas seluruh baris aktual tepat sekali dan bedakan angka dokumen dari layanan pelanggan. |
| Skenario bisnis | 100 dipisah menjadi induk 60 dan anak 40. Anak selesai, induk belum. |
| Hasil aktual | Analitik dapat menampilkan 40/40 dan seluruh order dalam contoh terpenuhi. |
| Hasil yang diharapkan | Tampilkan 40/100 PCS dan sisa 60. Definisikan terpisah rasio order. |
| Dampak persediaan | Tidak mengubah saldo, menyembunyikan 60 kebutuhan. |
| Dampak operasional | Prioritas produksi dan pengiriman bisa salah. |
| Akar penyebab | Asumsi pengujian analitik tidak memakai hasil split sebenarnya. |
| Solusi yang disarankan | Gunakan data hasil split aktual. Gabungkan per akar bila KPI per order atau tampilkan kedua dokumen untuk KPI per pengiriman. |
| Uji regresi yang disarankan | Jalankan split melalui controller, kirim anak, bandingkan dashboard, rincian, Excel dan total semua DO. |
| Klarifikasi bisnis | Apakah KPI menilai dokumen, pelanggan atau PCS? |

### BL-008 — Permintaan Not Full dan sesi pending dapat saling menahan

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Alur tidak lengkap |
| Modul terdampak | Not Full dan assignment lokal |
| Aktor terdampak | W, G, S |
| File terdampak | (1) `app/Http/Controllers/NotFullBoxRequestController.php`<br>(2) `app/Http/Controllers/DeliveryAssignController.php`<br>(3) `app/Http/Controllers/DeliveryPickController.php`<br>(4) `app/Http/Controllers/DeliveryOrderController.php`<br>(5) `app/Support/BoxIdentity.php`<br>(6) `app/Services/PalletDeliveryLockService.php` |
| Baris relevan | (1) 27–53, 196–250, 288–312, 457–475 · (2) 1258–1315 · (3) 181–199, 494–496 · (4) 1018–1052 · (5) 18–23 · (6) 9 |
| Deskripsi | Kedua dokumen dapat dibuat tetapi tidak dapat diteruskan bersama. |
| Logika bisnis saat ini | Assignment memeriksa sesi aktif dan membuat pending. Approval Not Full juga melarang sesi pending. Start melarang request pending. Hapus DO tidak menutup request. |
| Logika bisnis yang diharapkan | Tentukan urutan tunggal dan tutup semua kewajiban saat batal. |
| Skenario bisnis | Request supplement 30 untuk DO 130, lalu assign box 100. Alternatif, hapus DO saat request masih pending. |
| Hasil aktual | Approval dan start saling menunggu. Setelah hapus DO, persetujuan gagal dan nomor tetap tertahan sampai ditolak. |
| Hasil yang diharapkan | Assignment kompatibel dapat dilanjutkan atau ditolak sebelum dibuat, pembatalan melepas ID. |
| Dampak persediaan | Stok assigned tertahan, belum ada tambahan 30. |
| Dampak operasional | Perlu penolakan manual meski permintaan benar. |
| Akar penyebab | Definisi aktif berbeda. Validasi store mendahului transaksi pembuatan request. |
| Solusi yang disarankan | Serialisasi melalui kunci DO, periksa pending di kedua sisi, batalkan request terkait beserta alasan ketika DO ditutup. |
| Uji regresi yang disarankan | Uji kedua urutan, hapus DO, dua submit paralel dan cek ketersediaan ID. |
| Klarifikasi bisnis | Bolehkah supplement disiapkan setelah assign sebagian? |

### BL-009 — Box yang kedaluwarsa setelah assignment bisa tertahan tanpa jalur lepas

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Pemulihan tidak lengkap |
| Modul terdampak | Expiry dan reservasi lokal |
| Aktor terdampak | G, S, W |
| File terdampak | (1) `app/Services/ExpiredBoxService.php`<br>(2) `app/Services/ExpiredBoxHandlingService.php`<br>(3) `app/Http/Controllers/DeliveryPickController.php`<br>(4) `app/Http/Controllers/DeliveryOrderController.php`<br>(5) `app/Http/Controllers/StockViewController.php` |
| Baris relevan | (1) 34–56 · (2) 205–216 · (3) 766–807, 2165–2188, 2395–2420, 1233–1354 · (4) 1007–1023 · (5) 147–160 |
| Deskripsi | Box yang tidak lagi layak tetap terikat ke DO. |
| Logika bisnis saat ini | Sinkronisasi expiry tidak melepas assignment. FIFO melewati box itu, QA menolak yang assigned. Pembatalan sesi hanya melepas item, Redo mereset box sesi terkait. |
| Logika bisnis yang diharapkan | Reservasi tidak layak perlu antrean pelepasan dan pengganti. |
| Skenario bisnis | Box A assigned menjadi expired, stok bebas B memenuhi seluruh DO dan dikirim. |
| Hasil aktual | A tidak dipilih, masih assigned ke DO completed dan tidak dapat masuk QA melalui jalur biasa. |
| Hasil yang diharapkan | A pindah ke antrean QA dengan riwayat pelepasan. |
| Dampak persediaan | PCS fisik tertahan tanpa jalan kembali yang jelas. |
| Dampak operasional | Jadwal QA dan kapasitas lokasi terganggu. |
| Akar penyebab | Tidak ditemukan aksi unassign khusus untuk sisa assignment tersebut. |
| Solusi yang disarankan | Periksa semua assignment DO saat selesai dan saat expiry. Buat pelepasan terkunci dengan pemeriksaan fisik dan catatan pengganti. |
| Uji regresi yang disarankan | Lewati batas umur setelah assign, selesaikan dengan B, pastikan A dapat diserahkan QA tanpa membatalkan shipment. |
| Klarifikasi bisnis | Siapa mengonfirmasi pengganti dan posisi box tertahan? |

### BL-010 — Standar PCS lokal dapat kedaluwarsa antara scan dan simpan

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Integritas data |
| Modul terdampak | Penerimaan lokal |
| Aktor terdampak | W, G |
| File terdampak | (1) `app/Http/Controllers/StockInputController.php`<br>(2) `app/Models/Box.php`<br>(3) `app/Http/Controllers/PartSettingController.php`<br>(4) `app/Services/ExportStockReceivingService.php` |
| Baris relevan | (1) 277–336, 627–688 · (2) 33–41 · (3) 83–100 · (4) 66–70 |
| Deskripsi | Pengesahan akhir masih memakai salinan kapasitas di sesi. |
| Logika bisnis saat ini | Part dikunci saat create untuk memeriksa arsip, namun PCS box baru dibandingkan dengan qty_box draft. |
| Logika bisnis yang diharapkan | Validasi ulang part aktif dan standar yang berlaku ketika posting. |
| Skenario bisnis | Scan 100, master berubah ke 80 tanpa rencana ekspor aktif, kemudian simpan. |
| Hasil aktual | Box 100 dapat dibuat dengan standar tersimpan 100 ketika master bernilai 80. |
| Hasil yang diharapkan | Tolak atau minta pengesahan standar lama yang berlaku untuk lot ini. |
| Dampak persediaan | Selisih terhadap standar 20. Selisih fisik bergantung isi sebenarnya. |
| Dampak operasional | Jumlah box yang direkomendasikan dapat berubah. |
| Akar penyebab | Tidak ada pembandingan master seperti pada batch ekspor. |
| Solusi yang disarankan | Kunci part dan cocokkan versi sebelum membuat box lokal dan pada input langsung assignment. |
| Uji regresi yang disarankan | Ubah standar dan arsipkan part di antara dua langkah. Tidak boleh terbentuk transaksi setengah jadi. |
| Klarifikasi bisnis | Standar mengikuti tanggal produksi, tanggal masuk atau saat posting? |

### BL-011 — Tanggal masuk lokal dapat menggeser FIFO dan membuka jendela kirim kedaluwarsa

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Risiko operasional |
| Modul terdampak | Penerimaan, umur dan FIFO |
| Aktor terdampak | W, G |
| File terdampak | (1) `app/Http/Controllers/StockInputController.php`<br>(2) `app/Http/Controllers/StockViewController.php`<br>(3) `app/Models/Box.php`<br>(4) `app/Services/ExpiredBoxService.php`<br>(5) `app/Http/Controllers/DeliveryPickController.php`<br>(6) `routes/console.php` |
| Baris relevan | (1) 607–614, 897–913 · (2) 1090–1097, 1218–1222 · (3) 149–172 · (4) 34–73 · (5) 1236–1246, 2423–2445 · (6) 16–22 |
| Deskripsi | Tanggal dan status kelayakan tidak dihitung sebagai satu keputusan. |
| Logika bisnis saat ini | Tanggal lokal tidak dibatasi hari ini. Input dapat menulis ulang tanggal pallet existing. Filter normal memakai status tersimpan dan batas reaktivasi, tanpa uji umur 12 bulan langsung. |
| Logika bisnis yang diharapkan | Terapkan batas umur setiap kali memilih dan mengirim serta pisahkan waktu pallet dari penerimaan baru. |
| Skenario bisnis | Terima box bertanggal 13 bulan lalu sebelum sinkronisasi, atau masukkan tanggal masa depan. |
| Hasil aktual | Selama status masih aktif dan tidak ada batas reaktivasi, box yang terlalu tua bisa lolos filter. Tanggal masa depan menunda umur. |
| Hasil yang diharapkan | Blokir yang sudah kedaluwarsa sejak posting. Tolak tanggal masa depan. |
| Dampak persediaan | Kelayakan kirim dan urutan dapat keliru walau PCS tetap. |
| Dampak operasional | Risiko kualitas jika scheduler terlambat atau mati. |
| Akar penyebab | Kebenaran umur lokal bergantung pada pekerjaan periodik. |
| Solusi yang disarankan | Pakai pemeriksaan umur konsisten saat simpan, alokasi, scan dan completion. Pisahkan tanggal pencatatan dari asal FIFO. |
| Uji regresi yang disarankan | Matikan sinkronisasi di lingkungan uji, periksa batas 9 dan 12 bulan, tanggal besok dan tambah box ke pallet lama. |
| Klarifikasi bisnis | Batas umur dihitung dari produksi atau penerimaan pertama? |

### BL-012 — Edit stok dapat membuat pecahan tanpa approval Not Full

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Alur persetujuan |
| Modul terdampak | Koreksi stok lokal |
| Aktor terdampak | G, Admin, S |
| File terdampak | (1) `app/Http/Controllers/StockViewController.php`<br>(2) `app/Http/Controllers/StockInputController.php`<br>(3) `app/Services/ExportStockAdminService.php`<br>(4) `tests/Feature/StockViewBoxEditAuditTest.php` |
| Baris relevan | (1) 1072–1097, 1131–1157, 1209–1239, 1650–1744 · (2) 285–301 · (3) 127–145 · (4) 239–301, 338–356 |
| Deskripsi | Koreksi lokal mampu mengubah saldo dan klasifikasi box secara langsung. |
| Logika bisnis saat ini | Edit menerima 1 sampai standar, menghitung is_not_full dan mencatat alasan. Hapus pallet mengambil seluruh isi saat eksekusi tanpa sidik isi atau alasan wajib pada metode tersebut. Dua tes edit secara eksplisit menerima perubahan ini. |
| Logika bisnis yang diharapkan | Pisahkan koreksi salah input, pecah fisik, afkir dan kehilangan dengan otorisasi sesuai jenis. |
| Skenario bisnis | G mengganti 100 menjadi 30 dengan alasan koreksi. |
| Hasil aktual | Stok turun 70 dan box menjadi Not Full tanpa request atau bukti tujuan 70. |
| Hasil yang diharapkan | Jelaskan selisih lewat mutasi sah dan persetujuan yang diperlukan. |
| Dampak persediaan | Potensi kekurangan atau kelebihan yang tidak terkait dokumen asal. |
| Dampak operasional | Sulit membedakan pembetulan dari pengeluaran fisik. |
| Akar penyebab | Kebijakan Not Full hanya diterapkan pada jalur tertentu. |
| Solusi yang disarankan | Gunakan dokumen koreksi berdelta, alasan terstruktur, pembanding versi, bukti dan pemeriksa independen untuk perubahan fisik. |
| Uji regresi yang disarankan | Uji pengurangan, penambahan kembali, perubahan part serta hapus pallet yang isinya berubah setelah tinjauan. |
| Klarifikasi bisnis | Koreksi mana yang boleh langsung dibukukan oleh G? |

### BL-013 — Riwayat penerimaan berubah setelah koreksi atau penolakan QA

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Ketidakkonsistenan laporan |
| Modul terdampak | Riwayat masuk lokal |
| Aktor terdampak | G, S, auditor |
| File terdampak | (1) `app/Http/Controllers/StockViewController.php`<br>(2) `app/Services/ExpiredBoxHandlingService.php`<br>(3) `database/migrations/2026_03_11_000001_create_stock_input_boxes_table.php`<br>(4) `app/Http/Controllers/ReportController.php`<br>(5) `app/Services/OperationalDashboardSources.php` |
| Baris relevan | (1) 163–192, 1219–1223 · (2) 73–90 · (3) 12–17 · (4) 146–207 · (5) 84–111 |
| Deskripsi | Laporan penerimaan tidak selalu merepresentasikan nilai saat masuk. |
| Logika bisnis saat ini | Edit menghitung ulang header memakai isi dan tanggal box sekarang. QA ditolak menyalin histori lalu forceDelete, relasi input ikut terhapus. |
| Logika bisnis yang diharapkan | Pisahkan penerimaan asli dari koreksi dan afkir bertanggal. |
| Skenario bisnis | Terima A100 dan B50 dalam satu dokumen. Tolak A saat QA. Edit B menjadi 40. |
| Hasil aktual | Rincian normal kehilangan A. Perhitungan ulang header dapat tinggal B40. Snapshot QA memerlukan penelusuran terpisah. |
| Hasil yang diharapkan | Penerimaan 150, afkir 100 dan koreksi turun 10, saldo 40. |
| Dampak persediaan | Saldo akhir mungkin benar, riwayat bruto berbeda 110. |
| Dampak operasional | Rekonsiliasi bulanan dan filter part tidak stabil. |
| Akar penyebab | Detail transaksi bergantung pada relasi yang dapat hilang. |
| Solusi yang disarankan | Simpan baris penerimaan independen per ID dan siklus, pertahankan snapshot, tampilkan koreksi terpisah. |
| Uji regresi yang disarankan | Bandingkan laporan masuk dan Excel sebelum dan sesudah edit, afkir satu anggota dan penggantian ID. |
| Klarifikasi bisnis | Apakah periode yang sudah ditutup boleh disajikan ulang? |

### BL-014 — Kegagalan audit tidak selalu membatalkan mutasi

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Konsistensi transaksi |
| Modul terdampak | Audit trail |
| Aktor terdampak | Warehouse, Admin, auditor |
| File terdampak | (1) `app/Services/AuditService.php`<br>(2) `app/Http/Controllers/StockInputController.php`<br>(3) `app/Http/Controllers/DeliveryAssignController.php`<br>(4) `app/Http/Controllers/StockViewController.php` |
| Baris relevan | (1) 13–34, 48–74, 80–112 · (2) 929–942 · (3) 1458–1484 · (4) 1231–1239, 1728–1744 |
| Deskripsi | Mutasi bisa berhasil tanpa bukti perubahan yang diharapkan. |
| Logika bisnis saat ini | record meneruskan error, log menangkap exception dan hanya menulis log aplikasi. Audit assignment dipanggil sesudah transaksi selesai. |
| Logika bisnis yang diharapkan | Mutasi wajib memiliki bukti persisten atau dibatalkan bersama. |
| Skenario bisnis | Audit assignment gagal setelah kenaikan jumlah DO tersimpan. |
| Hasil aktual | Assignment tetap berlaku. Detail kenaikan dapat tidak ada di audit_logs. |
| Hasil yang diharapkan | Satu perubahan dan satu jejak lengkap, atau tidak terjadi keduanya. |
| Dampak persediaan | Saldo dan reservasi dapat berubah tanpa nilai pembanding. |
| Dampak operasional | Sulit mengidentifikasi pemberi keputusan dan alasan. |
| Akar penyebab | Dua kontrak pencatatan dan batas transaksi yang berbeda. |
| Solusi yang disarankan | Gunakan pencatatan ketat dalam transaksi untuk perubahan stok, sebelum/sesudah, ID siklus dan referensi. Pisahkan notifikasi nonkritis. |
| Uji regresi yang disarankan | Suntikkan kegagalan tulis audit pada input, assign dan hapus pallet di lingkungan uji. Verifikasi rollback seluruh efek. |
| Klarifikasi bisnis | Peristiwa apa yang wajib menghentikan proses bila jejak gagal? |

### BL-015 — Keputusan PPC tidak terikat versi yang ditinjau

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Alur persetujuan |
| Modul terdampak | Sales dan PPC |
| Aktor terdampak | J, P, Admin |
| File terdampak | (1) `app/Http/Controllers/DeliveryOrderController.php`<br>(2) `database/migrations/2026_01_25_130000_create_delivery_orders_system.php`<br>(3) `resources/views/operator/delivery/approvals.blade.php` |
| Baris relevan | (1) 818–876, 935–969, 982–1053 · (2) 12–39 · (3) 590–632 |
| Deskripsi | Status pending dapat muncul kembali dengan isi berbeda. |
| Logika bisnis saat ini | Update memeriksa status terkunci, tetapi tidak menerima versi yang dilihat PPC. Koreksi mengganti item, mengosongkan notes. Tidak terlihat penyimpanan identitas pemutus dan rangkaian keputusan di metode ini. |
| Logika bisnis yang diharapkan | Keputusan mengikat snapshot dan pengguna pemeriksa. |
| Skenario bisnis | PPC A melihat 500. PPC B meminta koreksi. Sales mengirim ulang 700. A menyetujui dari tab lama. |
| Hasil aktual | Status kembali pending sehingga 700 dapat disetujui dengan keputusan yang dimaksudkan untuk 500. |
| Hasil yang diharapkan | Tolak keputusan lama dan tampilkan perubahan. |
| Dampak persediaan | 200 tambahan dapat menjadi permintaan sah tanpa tinjauan baru. |
| Dampak operasional | Riwayat catatan lama tidak lengkap. |
| Akar penyebab | Kunci melindungi transaksi saat ini, tidak melindungi waktu baca pengguna. |
| Solusi yang disarankan | Gunakan revisi monoton serta histori keputusan berisi aktor, waktu, alasan, jumlah dan referensi revisi. |
| Uji regresi yang disarankan | Uji dua tab dengan siklus pending, correction, pending dan dua keputusan serentak. |
| Klarifikasi bisnis | Apakah koreksi dan penolakan wajib mencantumkan alasan? |

### BL-016 — Jumlah yang disetujui PPC dapat dinaikkan di gudang

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | REQUIRES BUSINESS CLARIFICATION |
| Kategori | Aturan bisnis perlu keputusan |
| Modul terdampak | Assignment dan tambahan lokal |
| Aktor terdampak | W, G, S, P, J |
| File terdampak | (1) `app/Http/Controllers/DeliveryAssignController.php`<br>(2) `app/Http/Controllers/NotFullBoxRequestController.php`<br>(3) `app/Http/Controllers/DeliveryOrderController.php`<br>(4) `public/js/pages/delivery-assign.js` |
| Baris relevan | (1) 243–305, 1215–1231, 1281–1299, 1471–1483 · (2) 368–406 · (3) 935–969 · (4) 1281–1362 |
| Deskripsi | Perubahan komersial setelah persetujuan dapat dilakukan melalui jalur operasional. |
| Logika bisnis saat ini | Konfirmasi overage menaikkan quantity, sedangkan additional dapat menambah part atau PCS dengan persetujuan Not Full. Tidak terjadi pengembalian otomatis ke PPC. |
| Logika bisnis yang diharapkan | Bedakan izin penanganan box dan mandat mengubah pesanan. |
| Skenario bisnis | PPC setuju 500. Gudang memilih 700 dan mengonfirmasi kelebihan. |
| Hasil aktual | DO tetap approved dengan kebutuhan 700. Pemeriksaan exact selanjutnya memakai 700. |
| Hasil yang diharapkan | Terapkan batas toleransi resmi, selebihnya memerlukan revisi sah. |
| Dampak persediaan | Potensi 200 ekstra dikirim, bukan pengurangan otomatis saat assign. |
| Dampak operasional | Risiko perbedaan dokumen pelanggan dan rencana produksi. |
| Akar penyebab | Tidak ada nilai baseline persetujuan terpisah dari jumlah operasional. |
| Solusi yang disarankan | Simpan jumlah disetujui dan otorisasi selisih. Ikat konfirmasi ke jumlah final serta versi yang ditinjau. |
| Uji regresi yang disarankan | Uji kenaikan 500 ke 700 melalui dua jalur dan perubahan sisa saat dialog terbuka. |
| Klarifikasi bisnis | Apakah mandat ini memang didelegasikan, berapa toleransinya dan siapa yang menyetujui part baru? |

### BL-017 — Not Full eksternal ekspor dapat gagal untuk customer terpetakan

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Alur tidak lengkap |
| Modul terdampak | Not Full ekspor |
| Aktor terdampak | G, S, E |
| File terdampak | (1) `app/Services/ExportNotFullService.php`<br>(2) `app/Models/ExportStockBox.php`<br>(3) `app/Models/ExportFulfillmentBox.php`<br>(4) `app/Services/ExportCustomerStockPolicy.php`<br>(5) `tests/Feature/ExportNotFullWorkflowTest.php`<br>(6) `resources/views/export/not-full/show.blade.php` |
| Baris relevan | (1) 213–224, 243–279 · (2) 14–21 · (3) 11–22 · (4) 50–70 · (5) 65–75, 183–200 · (6) 30–46 |
| Deskripsi | Pembuatan box eksternal belum membawa identitas pemilik yang diperlukan saat reservasi. |
| Logika bisnis saat ini | Hanya box bersumber yang mewarisi pemilik. Komitmen baru memeriksa pemilik, pengecualian atau penanda alokasi umum otomatis. |
| Logika bisnis yang diharapkan | Tetapkan sumber yang diizinkan sebelum petugas mengonfirmasi penempatan. |
| Skenario bisnis | Skema customer aktif, delivery terhubung A, butuh 30, belum ada pecahan yang sesuai, mode external. |
| Hasil aktual | Box baru umum, komitmen tidak ditandai otomatis dan tidak memiliki pengecualian. Pemeriksaan menolak, transaksi rollback, request tetap prepared. |
| Hasil yang diharapkan | Terima dengan pemilik benar atau tolak pilihan di awal dengan jalur alternatif. |
| Dampak persediaan | Sistem tidak menambah 30 walau operator sudah diminta mengonfirmasi fisik. |
| Dampak operasional | Barang perlu dipisahkan dan diverifikasi ulang. Split sumber milik A dapat dipakai bila tersedia. |
| Akar penyebab | Konteks customer hilang antara pembuatan dan komitmen. |
| Solusi yang disarankan | Tetapkan pemilik secara eksplisit berdasar bukti asal atau keputusan penggunaan umum. Periksa kebijakan sebelum konfirmasi fisik. |
| Uji regresi yang disarankan | Bedakan customer bernama saja, customer_id terhubung, umum, sumber milik A dan sumber berbeda. |
| Klarifikasi bisnis | Siapa pemilik pecahan yang diterima dari luar? |

### BL-018 — Pengembalian issue ekspor bergantung pada akun pelapor

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Pemulihan tidak lengkap |
| Modul terdampak | Penahanan ekspor |
| Aktor terdampak | E, G, Admin |
| File terdampak | (1) `app/Services/ExportPickingIssueService.php`<br>(2) `app/Services/ExportFulfillmentCompletionService.php`<br>(3) `app/Http/Controllers/UserController.php`<br>(4) `app/Models/ExportPickingIssue.php` |
| Baris relevan | (1) 57–96, 148–153 · (2) 62–72 · (3) 120–172 · (4) 19–20 |
| Deskripsi | Pengembalian nyata dapat tertahan saat operator tidak lagi tersedia. |
| Logika bisnis saat ini | Hanya reported_by boleh mengonfirmasi. Salah input mensyaratkan tidak ada box fisik. Penonaktifan akun tidak memindahkan tugas. |
| Logika bisnis yang diharapkan | Tersedia serah terima resmi yang tetap menyimpan pelapor. |
| Skenario bisnis | Operator mengambil box salah, admin mengarahkan pengembalian, akun pelapor dinonaktifkan. |
| Hasil aktual | Status awaiting_return dapat terus memblokir penyelesaian. Operator lain ditolak. |
| Hasil yang diharapkan | Penanggung jawab pengganti memeriksa tujuan dan merekam kembali fisik. |
| Dampak persediaan | Komitmen dan stok tertahan tanpa perubahan saldo. |
| Dampak operasional | Pengiriman tergantung orang tertentu. Penutupan salah input tidak sah bila ada fisik. |
| Akar penyebab | Pemilik tindakan tetap tanpa mekanisme pengalihan yang ditemukan. |
| Solusi yang disarankan | Cek daftar kerja sebelum deaktivasi, tambahkan alih tugas oleh pengawas dengan alasan dan pemindaian penerima. |
| Uji regresi yang disarankan | Nonaktifkan pelapor setelah approval. Pastikan hanya penerima delegasi yang ditunjuk dapat menyelesaikan. |
| Klarifikasi bisnis | Siapa yang boleh melakukan serah terima pengembalian? |

### BL-019 — Opname selesai belum membuktikan PCS, posisi atau penyelesaian selisih

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Alur tidak lengkap |
| Modul terdampak | Opname kedua lingkup |
| Aktor terdampak | W, E, G, S |
| File terdampak | (1) `app/Http/Controllers/StockOpnameController.php`<br>(2) `app/Services/StockOpnameService.php`<br>(3) `app/Services/StockOpnameInventory.php` |
| Baris relevan | (1) 112–140 · (2) 75–116, 162–173, 189–204 · (3) 42–72 |
| Deskripsi | Scan menyatakan ID ditemukan. Tidak ada input hitungan PCS dan posisi aktual independen di aksi tersebut. |
| Logika bisnis saat ini | Ringkasan menghitung box. Finish memerlukan konfirmasi tetapi tidak mensyaratkan missing dan NG nol atau disposisi selisih. |
| Logika bisnis yang diharapkan | Pisahkan selesai mengumpulkan data dari menyetujui hasil dan memposting selisih. |
| Skenario bisnis | Label 100, isi 80, fisik di B sementara sistem A. Pindai label dan tutup. |
| Hasil aktual | Box dapat dihitung ditemukan dengan data sistem 100 di A. Bahkan sesi dengan missing dapat ditutup. |
| Hasil yang diharapkan | Catat selisih 20 dan salah lokasi untuk investigasi dan hitung ulang. |
| Dampak persediaan | Saldo 100 tetap, kekurangan 20 tidak otomatis tampak. |
| Dampak operasional | Opname bisa diartikan keliru sebagai sertifikasi saldo. |
| Akar penyebab | Acuan dan hasil kuantitas bersumber dari objek yang sama. |
| Solusi yang disarankan | Tambahkan hitung fisik independen untuk sampel atau seluruh box, lokasi hasil scan, daftar selisih, recount dan persetujuan terpisah. |
| Uji regresi yang disarankan | Uji label benar isi salah, lokasi salah, missing, NG dan penolakan adjustment tanpa mutasi. |
| Klarifikasi bisnis | Apakah tujuan opname sekadar keberadaan ID atau pembuktian PCS dan posisi? |

### BL-020 — Box berubah setelah scan tetap dihitung ditemukan

| Atribut | Rincian |
|---|---|
| Keparahan | MEDIUM |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Pengelolaan status |
| Modul terdampak | Opname dan mutasi |
| Aktor terdampak | W, E, G |
| File terdampak | (1) `app/Services/StockOpnameService.php`<br>(2) `app/Http/Controllers/StockViewController.php` |
| Baris relevan | (1) 62–72, 120–159, 189–204 · (2) 1209–1222 |
| Deskripsi | Perubahan setelah pemeriksaan tidak membatalkan bukti scan terdahulu untuk ID internal sama. |
| Logika bisnis saat ini | Rekonsiliasi mempertahankan first_scanned_at bila ID tetap, sambil menandai changed. |
| Logika bisnis yang diharapkan | Pisahkan ditemukan sebelum perubahan dari sudah diperiksa ulang sesudahnya. |
| Skenario bisnis | Scan A100, ubah menjadi 70 dan pindah sebelum finish. |
| Hasil aktual | Ringkasan tetap found, perubahan ada di rincian. Penggantian ID internal justru mereset tanda scan. |
| Hasil yang diharapkan | Tampilkan perlu pemeriksaan ulang atau cocokkan mutasi resmi sesudah waktu scan. |
| Dampak persediaan | 70 menurut sistem belum dibuktikan kembali. |
| Dampak operasional | Pemeriksa dapat melewatkan perubahan pada baris yang sudah ditandai ditemukan. |
| Akar penyebab | Bukti melekat pada identitas, bukan versi isi dan lokasi. |
| Solusi yang disarankan | Simpan versi pengamatan terakhir dan klasifikasikan perubahan material setelah scan. |
| Uji regresi yang disarankan | Bandingkan edit sebelum dan setelah scan, perpindahan, ganti siklus serta perubahan alias saja. |
| Klarifikasi bisnis | Mutasi mana yang memerlukan pindai ulang? |

### BL-021 — Box dengan dua pallet dapat dihitung ganda dan diarahkan ke lokasi berbeda

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Ketidakkonsistenan laporan |
| Modul terdampak | Lokasi dan laporan stok |
| Aktor terdampak | W, G, auditor |
| File terdampak | (1) `app/Services/WarehouseReportService.php`<br>(2) `app/Http/Controllers/WarehouseReportController.php`<br>(3) `app/Http/Controllers/StockViewController.php`<br>(4) `app/Services/OperationalDashboardSources.php`<br>(5) `app/Http/Controllers/DeliveryPickController.php` |
| Baris relevan | (1) 115–123, 151–153 · (2) 27–29 · (3) 519–536, 587–596 · (4) 52–66 · (5) 87–102 |
| Deskripsi | Beberapa pembaca memilih posisi dengan aturan berbeda. |
| Logika bisnis saat ini | DISTINCT mencakup pallet dan lokasi. Stock View memilih MIN ID pallet valid, withdrawal memilih pivot terbaru, dashboard total mengelompokkan per box. |
| Logika bisnis yang diharapkan | Satu saldo per box dan satu posisi yang terverifikasi. |
| Skenario bisnis | Box 100 tertaut ke pallet 1 lalu 2, keduanya berlokasi aktif berbeda. |
| Hasil aktual | Laporan dapat menghasilkan dua baris dan 200 PCS, Stock View menunjuk 1, completion memilih 2. |
| Hasil yang diharapkan | Total 100 dan konflik lokasi ditampilkan untuk investigasi. |
| Dampak persediaan | Saldo utama tidak otomatis ganda, total laporan dapat berlebih 100. |
| Dampak operasional | Petugas menuju rak berbeda. Dampak ini mensyaratkan data multi-relasi. |
| Akar penyebab | Keunikan pasangan pallet dan box tidak menjamin satu lokasi per box. |
| Solusi yang disarankan | Pisahkan tabel anomali dari total, gunakan aturan lokasi bersama dan minta konfirmasi saat ambigu. |
| Uji regresi yang disarankan | Gunakan dua pivot aktif dengan urutan berbeda dari ID pallet. Bandingkan rincian, Excel dan withdrawal. |
| Klarifikasi bisnis | Bolehkah lebih dari satu posisi fisik aktif? |

### BL-022 — Filter customer memiliki dua arti di layar yang berbeda

| Atribut | Rincian |
|---|---|
| Keparahan | MEDIUM |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Ketidakkonsistenan laporan |
| Modul terdampak | Stok ekspor dan analitik |
| Aktor terdampak | E, G, S |
| File terdampak | (1) `app/Services/ExportStockQueryService.php`<br>(2) `app/Services/OperationalDashboardSources.php`<br>(3) `app/Services/ExportCustomerStockPolicy.php` |
| Baris relevan | (1) 100–103, 151–169 · (2) 28–50 · (3) 50–70 |
| Deskripsi | Perbedaan cakupan menyebabkan angka yang sama-sama disebut stok customer tidak setara. |
| Logika bisnis saat ini | Stok ekspor memeriksa pemilik atau penerima komitmen dengan ID. Dashboard stok ekspor memeriksa nama pemilik. |
| Logika bisnis yang diharapkan | Sediakan dimensi pemilik, penerima, dan ketersediaan yang jelas. |
| Skenario bisnis | Box A100 dialokasikan secara sah ke B lewat pengecualian. |
| Hasil aktual | Filter B di Stok Ekspor dapat menampilkan 100, dashboard B tidak memasukkan box itu. Filter A juga dapat memuatnya. |
| Hasil yang diharapkan | Selisih dijelaskan oleh rincian komitmen lintas pemilik. |
| Dampak persediaan | Saldo fisik 100, penjumlahan per customer bisa memberi 200. |
| Dampak operasional | Perencana berisiko menjanjikan stok yang sudah dipakai. |
| Akar penyebab | Filter memakai atribut dan kunci berbeda. |
| Solusi yang disarankan | Gunakan pilihan eksplisit pemilik atau tujuan, ID stabil dan kategori bebas per penerima. Tandai himpunan yang tumpang tindih. |
| Uji regresi yang disarankan | Uji A ke B, umum ke B, pembatalan, ganti nama dan pengiriman. |
| Klarifikasi bisnis | Angka mana yang boleh dibagikan kepada pelanggan? |

### BL-023 — Simulasi PPC membebankan kembali kebutuhan yang sudah direservasi

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Ketidakkonsistenan laporan |
| Modul terdampak | Ketersediaan dan dampak PPC |
| Aktor terdampak | P, W, G |
| File terdampak | (1) `app/Http/Controllers/DeliveryOrderController.php`<br>(2) `public/js/pages/ppc-approval-decision.js` |
| Baris relevan | (1) 129–189, 709–741, 1070–1146 · (2) 104–127 |
| Deskripsi | Peringatan bisa muncul ketika stok bebas sebenarnya masih cukup. |
| Logika bisnis saat ini | Stok bebas sudah mengecualikan assignment. Antrean mengurangi permintaan sebelumnya secara bruto dan hanya menambah reservasi order saat ini. Simulasi dampak hanya memakai stok bebas dan quantity bruto. |
| Logika bisnis yang diharapkan | Bebankan ke pool bersama hanya sisa kebutuhan setelah pemenuhan dan reservasi sah milik masing-masing DO. |
| Skenario bisnis | A approved 100 sudah mempunyai 100 assigned. Sisa bebas 100. B pending membutuhkan 100. |
| Hasil aktual | Jika A lebih awal, antrean dapat memberi B sisa nol. Jika B lebih awal, simulasi dapat menandai A terdampak meski 100 miliknya tetap ada. |
| Hasil yang diharapkan | Keduanya tercakup tanpa menghabiskan unit sama dua kali. |
| Dampak persediaan | Saldo aktual tetap 200, proyeksi kekurangan semu 100. |
| Dampak operasional | PPC dapat menunda pesanan yang sebenarnya siap atau meminta produksi tambahan. |
| Akar penyebab | Basis stok bersih dibandingkan dengan kebutuhan bruto dan urutan berbeda. |
| Solusi yang disarankan | Bagikan satu simulasi kebutuhan bersih, hitung kepemilikan sekali, gunakan prioritas eksplisit dan tunjukkan asal kekurangan. |
| Uji regresi yang disarankan | Uji kedua urutan tenggat, assignment sebagian, sesi terkunci, pemenuhan sebagian dan waktu sama. |
| Klarifikasi bisnis | Bagaimana prioritas dua DO dengan tenggat sama? |

### BL-024 — Batal picking lokal melepas kunci sebelum bukti pengembalian

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Pemulihan tidak lengkap |
| Modul terdampak | Picking dan mismatch lokal |
| Aktor terdampak | W, G, Admin |
| File terdampak | (1) `app/Http/Controllers/DeliveryPickController.php`<br>(2) `app/Services/PickingVerificationActivityService.php`<br>(3) `app/Http/Controllers/DeliveryOrderController.php` |
| Baris relevan | (1) 766–811, 876–925, 1075–1115, 2340–2377 · (2) 11–36 · (3) 1018–1052 |
| Deskripsi | Sistem tidak menunggu pencatatan pengembalian barang yang sudah diambil. |
| Logika bisnis saat ini | Pembatalan, penghentian paksa atau hapus jadwal dapat menghapus item dan issue pending. Audit kejadian tertentu tetap ada. Assignment manual tidak otomatis dilepas oleh batal sesi. |
| Logika bisnis yang diharapkan | Bedakan batal sebelum ambil dari pembatalan yang memerlukan penempatan kembali. |
| Skenario bisnis | Tiga box bebas sudah diambil, satu salah scan, admin menghentikan sesi. |
| Hasil aktual | Kunci dilepas. Tidak ada langkah wajib untuk scan kembali pada lokasi. Issue pending hilang dari tabel operasional. |
| Hasil yang diharapkan | Tahan kandidat yang sudah diambil sampai lokasi kembali dibuktikan. |
| Dampak persediaan | Stok sistem tidak berubah tetapi hingga tiga box belum berada di rak tercatat. |
| Dampak operasional | Staf berikutnya menerima rekomendasi yang tidak dapat ditemukan. |
| Akar penyebab | Tidak ada status penguasaan fisik lokal antara ambil dan keluar. |
| Solusi yang disarankan | Simpan detail batal, tandai perlu kembali, pindai lokasi dan box, tutup issue dengan keputusan alih-alih menghapus. |
| Uji regresi yang disarankan | Uji batal sebelum ambil, sesudah verifikasi, sesudah scan final sebagian, blocked dan timeout. |
| Klarifikasi bisnis | Kapan box resmi meninggalkan rak dan siapa yang menerima kembali? |

### BL-025 — Angka antrean sidebar tertunda dan hanya mencakup sebagian status

| Atribut | Rincian |
|---|---|
| Keparahan | LOW |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Risiko operasional |
| Modul terdampak | Navigasi dan antrean |
| Aktor terdampak | W, G, P |
| File terdampak | (1) `app/Providers/AppServiceProvider.php`<br>(2) `app/Http/Controllers/DeliveryOrderController.php`<br>(3) `app/Models/ExportPickingIssue.php` |
| Baris relevan | (1) 82–109 · (2) 229–233 · (3) 19–20 |
| Deskripsi | Badge dapat berbeda dari daftar sesudah perubahan. |
| Logika bisnis saat ini | Cache 30 detik. Delivery hanya approved, daftar juga processing dan partial. Issue hanya pending, bukan semua yang masih terbuka. |
| Logika bisnis yang diharapkan | Selaraskan label dengan himpunan dan waktu pemutakhiran. |
| Skenario bisnis | Satu order di-Redo menjadi processing, satu issue ekspor menunggu kembali. |
| Hasil aktual | Sesudah cache berakhir, keduanya tetap bisa tidak tercermin dalam angka tersebut. |
| Hasil yang diharapkan | Bedakan menunggu keputusan dari pekerjaan terbuka. |
| Dampak persediaan | Tidak ditemukan pengurangan stok berbasis cache ini. |
| Dampak operasional | Petugas dapat mengira antrean kosong. |
| Akar penyebab | Penghitung terpisah dari query daftar. |
| Solusi yang disarankan | Beri nama khusus per status dan perbarui cache setelah commit transaksi relevan. |
| Uji regresi yang disarankan | Uji sebelum dan sesudah 30 detik serta status awaiting_return. |
| Klarifikasi bisnis | Badge dimaksudkan sebagai jumlah persetujuan atau semua pekerjaan? |

### BL-026 — Box lama tanpa lokasi bisa diterima dua kali pada dua pallet

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | POTENTIAL RISK |
| Kategori | Konkurensi |
| Modul terdampak | Penerimaan lokal |
| Aktor terdampak | W, G |
| File terdampak | (1) `app/Http/Controllers/StockInputController.php`<br>(2) `app/Support/BoxIdentity.php`<br>(3) `database/migrations/2026_03_11_000001_create_stock_input_boxes_table.php` |
| Baris relevan | (1) 183–211, 235–238, 627–707, 775–805, 895–935 · (2) 78–88 · (3) 12–17 |
| Deskripsi | Proteksi ID baru tidak menutup skenario dua draft untuk box lama yang sama. |
| Logika bisnis saat ini | Lokasi diperiksa saat scan. Saat simpan, siklus, ID dan isi diperiksa tetapi lokasi box lama tidak diperiksa ulang sebelum syncWithoutDetaching. |
| Logika bisnis yang diharapkan | Pemulihan box tanpa lokasi harus memindahkan satu identitas sekali dan membedakannya dari penerimaan eksternal. |
| Skenario bisnis | A dan B memindai box lama tanpa lokasi sebelum A menyimpan. Keduanya punya pallet tujuan berbeda. A simpan lalu B. |
| Hasil aktual | Jika kedua draft bertahan, ID dan siklus tetap sama. Dua relasi dan dua dokumen masuk dapat terbentuk, hanya satu box utama. |
| Hasil yang diharapkan | B ditolak dan diminta melihat penempatan A. |
| Dampak persediaan | Potensi 200 masuk tercatat untuk satu box 100 dan posisi ganda. |
| Dampak operasional | Saldo lokasi dan histori penerimaan berbeda dari fisik. |
| Akar penyebab | Lock box tidak diikuti pembacaan ulang keterikatan lokasi. Pivot unik per pasangan. |
| Solusi yang disarankan | Periksa kembali lokasi di bawah lock serta gunakan mutasi pemulihan untuk box yang sudah pernah diterima. |
| Uji regresi yang disarankan | Siapkan satu orphan valid, dua sesi autentikasi dan dua lokasi, simpan bergantian dan serentak. Harapkan satu posisi. |
| Klarifikasi bisnis | Bagaimana mengakui saldo awal orphan yang sudah pernah tercatat? |

### BL-027 — Akun admin terakhir dapat kehilangan akses melalui edit

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Risiko operasional |
| Modul terdampak | User dan otorisasi |
| Aktor terdampak | Admin |
| File terdampak | (1) `app/Http/Controllers/UserController.php`<br>(2) `app/Http/Controllers/AuthController.php`<br>(3) `config/feature_access.php`<br>(4) `app/Http/Controllers/DeliveryPickController.php` |
| Baris relevan | (1) 120–145, 155–172 · (2) 25–39 · (3) 60–61 · (4) 2340–2355 |
| Deskripsi | Perlindungan penonaktifan diri pada destroy tidak setara dengan update. |
| Logika bisnis saat ini | Update menerima role dan is_active tanpa pemeriksaan jumlah admin aktif yang tersisa di metode itu. |
| Logika bisnis yang diharapkan | Pastikan selalu ada penanggung jawab aktif untuk aksi eksklusif. |
| Skenario bisnis | Satu admin aktif mengganti perannya sendiri ketika akun lain bukan admin. |
| Hasil aktual | Jika perubahan disimpan, pengelolaan akses dan penghentian paksa sesi tidak memiliki pelaksana melalui aplikasi. |
| Hasil yang diharapkan | Tolak perubahan sampai ada pengganti aktif. |
| Dampak persediaan | Tidak ada delta langsung. Sesi global yang macet bisa menahan pengiriman. |
| Dampak operasional | Pemulihan mungkin memerlukan dukungan di luar aplikasi. |
| Akar penyebab | Aturan hanya melindungi rute tertentu. |
| Solusi yang disarankan | Gunakan pemeriksaan terkunci untuk perubahan role maupun aktivasi dan audit serah terima. |
| Uji regresi yang disarankan | Dua admin saling menonaktifkan, edit diri dan admin terakhir. Setidaknya satu tetap aktif. |
| Klarifikasi bisnis | Siapa pemegang akses darurat? |

### BL-028 — Pengiriman ulang formulir Sales bisa membuat DO kedua

| Atribut | Rincian |
|---|---|
| Keparahan | HIGH |
| Keyakinan | CONFIRMED BY SOURCE CODE |
| Kategori | Integritas data |
| Modul terdampak | Pembuatan DO lokal |
| Aktor terdampak | J, P |
| File terdampak | (1) `app/Http/Controllers/DeliveryOrderController.php`<br>(2) `database/migrations/2026_01_25_130000_create_delivery_orders_system.php`<br>(3) `app/Services/ExportDeliveryPlanService.php`<br>(4) `public/js/pages/sales-delivery-order.js` |
| Baris relevan | (1) 885–929 · (2) 14–37 · (3) 75–92 · (4) 230 |
| Deskripsi | Tidak ada penanda satu kali simpan untuk membedakan pengulangan dari pesanan baru. |
| Logika bisnis saat ini | Validasi distinct terbatas pada part dalam satu formulir. Setiap submit membuat header dan item baru. |
| Logika bisnis yang diharapkan | Pengulangan transaksi yang sama harus mengembalikan ID semula, pesanan berulang yang disengaja tetap diizinkan. |
| Skenario bisnis | Respons POST hilang dan Sales mengirim ulang data 500. |
| Hasil aktual | Dua pending dapat terbentuk. Masing-masing dapat disetujui terpisah. |
| Hasil yang diharapkan | Satu DO untuk satu maksud pemesanan. |
| Dampak persediaan | Belum memotong stok, namun potensi permintaan dan pengiriman menjadi dua kali. |
| Dampak operasional | PPC harus mengenali duplikasi secara manual. |
| Akar penyebab | Tidak ada token unik maupun referensi bisnis pembanding di store. |
| Solusi yang disarankan | Simpan token formulir unik dan sidik muatan, tampilkan peringatan berdasarkan referensi pelanggan bila ada. |
| Uji regresi yang disarankan | Ulangi POST identik dan paralel, lalu buat pesanan sengaja identik menggunakan token baru. |
| Klarifikasi bisnis | Apakah nomor PO dan baris pelanggan tersedia? |

## 6. Proses bisnis yang tidak ditemukan atau belum lengkap

Ini kebutuhan potensial untuk dibahas, bukan bukti modul wajib yang gagal. Pemeriksaan dilakukan pada rute web/console, model, layanan, skema dan pengujian.

| Kebutuhan | Batas sistem sekarang | Keputusan dan keluaran minimum yang disarankan |
|---|---|---|
| Referensi produksi dan retur penerimaan | ID baru dan part valid bisa saja salah pasangan fisik. Tidak ditemukan dokumen asal wajib atau void penerimaan sesudah simpan | Tautkan lot atau bukti transfer produksi, validasi part dan PCS, larang void atas box terpakai. Catat koreksi terpisah |
| Penahanan lokal dan serah kembali | Blocked milik sesi, tanpa posisi transit atau pengembalian wajib | Catat pengambil, waktu, rak, area muat, disposisi, pengembali dan bukti penempatan |
| Pecah atau gabung isi lokal | Not Full lokal menciptakan penerimaan, merge pallet memindah wadah | Bila pecah internal diizinkan, simpan pasangan sumber/hasil, umur dan kesamaan jumlah sebelum/sesudah |
| Retur setelah pengiriman | Redo lokal terbatas satu kali lima hari. Ekspor memiliki revisi sebelum selesai | Bedakan pembatalan administrasi dan retur fisik pelanggan. Wajibkan referensi kirim, kondisi, otorisasi dan pemeriksaan QA |
| Audit mingguan dan adjustment | Opname manual ada, tidak ditemukan siklus wajib mingguan, penugasan selisih atau persetujuan adjustment | Kalender, cakupan lokasi, toleransi, hitung ulang buta, keputusan setuju/tolak dan jurnal selisih per siklus. Tolak harus mempertahankan saldo |
| Kerusakan lokal dan penghapusan | Ekspor memiliki kasus ganti rusak. Lokal dominan edit/hapus | Karantina per box, identitas lot, bukti rusak, keputusan afkir atau perbaikan dan bukti pemusnahan bila diwajibkan |
| Eskalasi antarshift | Beberapa tugas terikat pembuat atau satu sesi global | Tetapkan pengganti dan tenggat eskalasi tanpa berbagi akun |
| ROP dan akses eksternal | Tidak ditemukan jalur operasional | Tetapkan lingkup dan pemilik lebih dahulu |

### ROP dan tampilan customer

Tidak ditemukan parameter atau mesin **reorder point**, histori permintaan untuk ROP, lead time pengadaan, safety stock, ambang per part, cache perhitungan, pemicu, penghapusan duplikasi notifikasi atau pemulihan setelah stok naik. Peringatan umur dan rekomendasi FIFO melayani tujuan berbeda. Tidak ada dasar menilai ketepatan rumus ROP yang sedang berjalan. Tidak ada bukti dari pemeriksaan ini bahwa implementasinya sudah dijadwalkan.

Bila diinginkan, tentukan bersama PPC apakah permintaan bersumber dari DO sah atau konsumsi bersih. Permintaan batal, pengembalian, hari tanpa konsumsi, histori hilang, lonjakan khusus, hari kerja dan waktu sejak permintaan produksi hingga layak pakai perlu aturan berbeda. Gunakan satuan PCS per part per lingkup dan konversikan ke box pada usulan produksi. Kandidat rumus untuk validasi adalah permintaan selama waktu tunggu ditambah stok pengaman. Tentukan basis pembanding, misalnya stok layak dikurangi komitmen unik ditambah pasokan terkonfirmasi. Hindari mengurangi reservasi dan picking untuk box sama dua kali. Uji data kosong, permintaan nol, nilai ekstrem, histori pendek dan perubahan standar. Simpan versi ambang dan satu peringatan per episode, tutup saat pulih dan buka episode baru saat turun kembali. Ini rancangan pengujian, bukan hasil aplikasi saat ini.

**Tampilan stok customer** yang ada adalah filter internal Ekspor, kepemilikan dan komitmen per delivery. Tidak ditemukan autentikasi customer, batas akses per pelanggan luar, halaman baca-saja eksternal atau SLA kesegaran. Akun internal tertentu dapat mengubah reservasi. Penerimaan dapat menambah stok pemilik sebelum stored, alokasi mengurangi bebas, pengiriman mengeluarkan dari daftar aktif, pembatalan melepaskan komitmen setelah pengembalian. PPC lokal tidak otomatis mengubah stok ekspor. Data ditanya kembali saat permintaan halaman, tidak ada jaminan layar terbuka selalu mutakhir. Untuk portal mendatang, tentukan pemilik versus tujuan, tampilan sisa yang benar-benar dapat dijanjikan, waktu pengambilan data dan akses per akun. Jangan jadikan hasil filter internal sebagai janji pengiriman.

## 7. Aturan yang harus dikonfirmasi

| Pihak | Pertanyaan keputusan |
|---|---|
| Staf Warehouse | Kapan barang pindah ke area muat? Apakah scan awal dan akhir dua pemeriksaan wajib? Siapa mengembalikan box setelah pembatalan atau sesi mati? Bagaimana membuktikan ID baru berasal dari produksi yang benar? |
| Supervisi Warehouse | Apakah koreksi part, tanggal dan PCS membutuhkan persetujuan berbeda orang? Apakah Not Full lokal selalu datang dari luar saldo? Bagaimana menentukan afkir dan menutup selisih opname? Apakah pengambilan fisik wajib dihitung ulang setelah pindah? |
| Sales | Apakah nomor PO pelanggan dan baris unik tersedia? Bolehkah nama pelanggan bebas? Berapa toleransi kelebihan kirim? Kapan pesanan ditolak harus diberi nomor baru? |
| PPC | Apakah approve berarti izin merencanakan atau janji stok? Apakah tenggat lebih dekat mengikat operator? Bolehkah FIFO dilewati agar kombinasi tepat? Siapa mengesahkan perubahan setelah approve? Apa definisi demand dan lead time? |
| Operator dan pengelola ekspor | Siapa pemilik Not Full eksternal? Apakah umum boleh digunakan otomatis? Bagaimana alih tugas pelapor issue? Kapan pengembalian dianggap fisik selesai? |
| Manajemen | Siapa pemegang mandat pengeluaran non-DO dan pembukaan kembali shipment? Apakah target berdasarkan DO, PCS, pallet atau tepat waktu? Berapa umur simpan, batas koreksi periode dan retensi bukti? Apakah ROP serta portal customer masuk lingkup bisnis? |
| Admin IT | Siapa admin cadangan, pemeriksa akses lintas fungsi dan pemilik rekonsiliasi jika scheduler atau pencatatan gagal? Apa versi skema dan izin efektif di setiap instalasi? |

## 8. Analisis transisi status

### 8.1 Lokal

```mermaid
stateDiagram-v2
    [*] --> pending
    pending --> correction : PPC
    correction --> pending : Sales mengajukan ulang
    pending --> rejected : PPC
    pending --> approved : PPC
    approved --> partial : split induk
    partial --> approved : restore anak terakhir
    approved --> processing : pengeluaran langsung sebagian
    partial --> processing : pengeluaran langsung sebagian
    approved --> completed : pemenuhan penuh
    partial --> completed : sisa induk terpenuhi
    processing --> completed : sisa terpenuhi
    completed --> processing : Redo sesi
    completed --> approved : risiko restore anak terakhir
    approved --> deleted : hapus bila lolos pemeriksaan
    processing --> deleted : risiko histori tanpa sesi
    rejected --> deleted : arsip administratif
```

```mermaid
stateDiagram-v2
    [*] --> pending : assignment
    [*] --> scanning : mulai langsung
    pending --> scanning : hitung ulang
    scanning --> scanning : verifikasi atau scan sah
    scanning --> blocked : mismatch final
    blocked --> scanning : issue disetujui
    scanning --> cancelled : batal atau timeout verifikasi
    blocked --> cancelled : intervensi Admin
    scanning --> completed : semua item final dan tepat
    completed --> completed : completion_status menjadi redone
```

| Entitas | Kondisi, aktor dan transisi | Efek, terminal, pembatalan dan pemulihan |
|---|---|---|
| Inbound lokal | Belum ada transaksi → pending_box → scanned_boxes → input tersimpan oleh W/G | Header tidak mempunyai rantai approval. Clear sebelum posting, setelahnya edit/hapus terpisah. Box is_withdrawn false → true → false saat Redo sah |
| DO / jadwal / PPC | Satu status delivery_orders, tidak ada entitas jadwal atau keputusan PPC terpisah. Anak hasil split langsung approved | Partial menandai sisa induk. Rejected tidak otomatis aktif. Hapus administratif dapat berlaku juga pada pending/correction jika lolos guard. Deleted disertai soft delete |
| Sesi picking | Pending, scanning, blocked, completed dan cancelled. Lock aktif utama scanning/blocked. completion_status pending → completed → redone | Approved dan stale ada pada skema. Tidak ditemukan transisi normal baru yang menerbitkannya. Guard pallet juga menganggap approved mengunci. Status lama perlu inventarisasi sebelum migrasi |
| Verifikasi / item | Verifikasi awal menambah ID unik pada sesi. Item pending → scanned oleh scan final | Enum verified/failed ada, tetapi jalur utama memakai daftar verifikasi dan pending/scanned. Completion menolak pending, tidak mensyaratkan kesetaraan daftar awal. Pastikan aturan dua tahap |
| Issue dan hold | Salah verifikasi awal ditolak. Salah scan akhir → pending dan blocked. G/Admin approve → approved dan scanning | Tidak ditemukan rute lokal reject/resolve tersendiri meski enum tersedia. Hapus atau terminate bisa menghapus pending. Persetujuan tidak mengganti box otomatis |
| Withdrawal | Completed → reversed pada Redo atas sesi sah. Cancelled ada pada skema/laporan | Reversal memulihkan kuantitas dan lokasi, bukan menghapus bukti. Confirm langsung tidak membuat sesi. Tidak ditemukan rute undo mandiri |
| Not Full | Pending → approved/rejected. Redo dapat menandai approved/pending sebagai cancelled_by_redo | Approval menciptakan box, reject tidak. Redo mengembalikan box sebagai stok, bukan membatalkan penerimaan awal. Request lama tidak menggantikan pemeriksaan sisa baru |
| Umur dan penanganan | Active → warning → expired → handled. Detail at_qa → rejected atau awaiting_packing → at_packing → completed | Status umur juga dapat dihitung ulang. ID pengganti mendapat tenggat baru. Riwayat legacy dipisahkan. Serah fisik memerlukan validasi proses aktif |
| Opname dan adjustment | Active → completed oleh pengguna berhak setelah confirmed. Hasil scan ok/duplicate/ng, perubahan unchanged/changed/received/received_left/left | Scope aktif dilepas saat selesai. Tidak ditemukan reopen atau batal sesi terpisah, recount terkontrol maupun status draft/approved/rejected adjustment. Edit/hapus langsung berdampak |

Batas proses lama perlu diuji pada data migrasi. Contohnya, item dengan status verified atau failed tidak diproduksi jalur scan utama yang ditemukan. Pemeriksaan completion mencari pending, bukan bukti bahwa semua status secara eksplisit scanned. Pastikan tidak ada item historis dengan status lain pada sesi yang dapat diproses. Pemeriksaan posisi pada DeliveryPickController 1236–1274 memastikan ada lokasi yang valid saat selesai. Item yang dibuat pada 435–469 tidak menyimpan ID lokasi awal sebagai pembanding.

Rujukan skema di migration `2026_01_25_130000_create_delivery_orders_system` baris 14–37, `2026_01_26_000004…000006` baris 14–25, `2026_01_18_175000_create_stock_withdrawals_complete` baris 19–24. Bandingkan DeliveryPickSession 17, PalletDeliveryLockService 9, PickingVerificationActivityService 11–56 dan DeliveryPickController 984–1178.

### 8.2 Ekspor dan lintas lingkup

```mermaid
stateDiagram-v2
    [*] --> Draft
    Draft --> Final : komposisi dan lokasi valid
    Final --> Draft : buka perencanaan bila diizinkan
    Final --> Persiapan : alokasi
    Persiapan --> Tertahan : issue atau revisi
    Tertahan --> Persiapan : penyelesaian atau revisi
    Persiapan --> Siap : isi dan tujuan sesuai
    Siap --> Persiapan : buka ulang
    Siap --> Selesai : semua pallet siap
    Draft --> Batal : arsip rencana
    Final --> Batal : pembatalan sah
    Persiapan --> Batal : pengembalian dikonfirmasi
    Batal --> [*]
    Selesai --> [*]
```

Diagram tersebut adalah gabungan beberapa entitas. Nama tahap persiapan dan siap diturunkan dari cap waktu dan komitmen.

| Entitas | Status atau penanda yang ditulis | Efek dan jalur pemulihan |
|---|---|---|
| Batch penerimaan | draft → discarded atau processed, revision, token scan/terima | Discard tidak menambah saldo. Process berulang mengembalikan batch tersimpan |
| Box fisik | received → stored, handling untuk QA, shipped atau removed dan arsip sesuai jalur | Reservasi tidak mengubah PCS. Pemecahan mengubah PCS sumber. Identitas hasil packing baru menggantikan sumber |
| Delivery dan rencana pallet | Delivery dapat diarsipkan saat draft melalui penghapusan, atau completed/cancelled melalui fulfillment. Plan draft → final → draft/cancelled. Selesai melalui completed_at | Revisi delivery dan plan harus cocok. Pembatalan plan tanpa membatalkan delivery dibedakan dari arsip seluruh permintaan |
| Revisi | pending → applied, superseded atau cancelled | Pallet terkait tertahan, pelepasan/penempatan kembali dan kesiapan diperiksa ulang. Revisi tidak mengganti histori pengiriman selesai |
| Komitmen dan kesiapan | reserved_at → picking_started_at bila disyaratkan → picking_verified_at bila perlu → placed_at → ready_at → completed_at | Reopen mengosongkan ready_at. Scan disandingkan dengan revisi dan pallet sumber. Lepas komitmen saat pengurangan atau pembatalan |
| Issue ekspor | pending → awaiting_return → returned atau tutup input_error bila tidak ada fisik | Buka blokir sesudah penyelesaian. Persetujuan saja belum menutup issue |
| Not Full ekspor | waiting → prepared → approved atau kembali waiting bila kebutuhan belum penuh, rejected dapat disiapkan lagi, cancelled saat kebutuhan hilang | Penempatan sebelumnya dapat memenuhi permintaan tanpa pembuatan box. Revisi lama ditolak |
| Penanggung jawab dan kerusakan | Reservasi customer ada/tidak ada. Pengecualian active ditutup saat dilepas/dipakai. Penggantian rusak menunggu replacement_box_id atau cancelled_at | Pemilik asal tidak berubah karena pengecualian. Pengganti terikat kembali ke kebutuhan |
| Master dan akses | is_active, deleted_at, revision, scope dan hak per role | Nonaktif tidak identik dengan arsip. Kode part historis dan lokasi ekspor terpakai dilindungi. Restore customer memerlukan revisi yang cocok |
| Pengumuman | enabled dan target draft/active/completed/cancelled, kuota eligible/reserved/shipped | Sinkronisasi dan pembalikan kuota merupakan pencatatan pesan, bukan stok fisik |

**Transisi yang perlu diblokir atau diputuskan.** Pending langsung dipick dan edit Sales setelah approved ditolak pada jalur biasa. Keputusan PPC dari tab lama dapat lolos setelah correction kembali pending. Completed dapat terbuka kembali lewat restore anak. Processing dengan pengeluaran langsung dapat hilang dari daftar aktif. Cancelled pada sesi tidak identik dengan batal DO. Pending Not Full dapat tertinggal setelah DO diarsipkan. Issue ekspor tetap tertahan ketika pelapor tidak tersedia. BL-003, 005, 008, 009, 015, 018 dan 024 menjelaskan pemulihan masing-masing.

## 9. Ketergantungan lintas modul dan simulasi

### 9.1 Peta dampak perubahan

| Perubahan | Modul yang bergantung dan konsekuensi |
|---|---|
| Kapasitas part atau alias dokumen | Input berikut, rasio box di verifikasi dan komposisi rencana memakai standar. Pengiriman lama memakai PCS aktual. Perubahan alias tidak dianggap mutasi fisik opname, hasil lama dapat memakai referensi master bila snapshot belum ada |
| Customer dan alamat | Bedakan nama bebas lokal, pemilik, penerima dan nama snapshot ekspor. Cetak plan dan label membaca alamat master terkini melalui ExportPlanPrintController 41–45. Cetak ulang bisa berbeda. ExportPlanPrintTest 85–110 memang mengharapkan perilaku ini |
| Perubahan peran atau akun | Pemberian izin, serah terima sesi, kemampuan memutuskan masalah, menerima email dan mengambil pekerjaan berubah bersama |
| Pemindahan dan penggabungan | Mutasi posisi memengaruhi okupansi, ketersediaan, rekomendasi, verifikasi ekspor dan opname. Perpindahan valid seharusnya tidak mengubah umur atau penerimaan bruto |
| Perubahan order, split dan assignment | Pengaruh ke kapasitas pelengkap, kesiapan, daftar picking, status pengumuman dan rasio fulfillment. Persetujuan tanpa reservasi tidak mengurangi saldo |
| Penerimaan ulang dan QA | Registry global memisahkan siklus. Menolak QA bisa melepas pivot histori, penggantian memerlukan identitas, jumlah dan tanggal asal yang dapat dirunut |
| Pengiriman, pengembalian dan Redo | Mengubah saldo, kelayakan lokasi, catatan pengiriman, metrik harian, histori operator dan kuota pengumuman. Pembalikan pada periode lain perlu kebijakan penutupan periode |

### 9.2 Sepuluh simulasi wajib dan kasus tambahan

Analisis mengikuti cabang kode, tanpa memasukkan transaksi. Asumsi umum berupa part valid, lokasi aktif, hak mencukupi, tidak ada perubahan tambahan dan satuan PCS kecuali disebut lain. **DO** berarti order lokal. Rujukan BL menunjuk file serta baris rinci pada §5. Hasil yang bergantung urutan tidak diperlakukan sebagai kejadian produksi.

| No. | Kondisi awal dan rangkaian | Gerakan yang diharapkan | Perilaku aktual, saldo dan status akhir | Selisih, pemulihan dan bukti |
|---|---|---|---|---|
| 1 | 100 bebas berupa 10 × 10. J membuat A80 lalu B50. PPC menyetujui keduanya | Tidak ada pengurangan saat approve. Kebutuhan melebihi stok 30 | Keduanya dapat approved dengan catatan. Stok masih 100, belum ada reservasi otomatis. Bila A diproses dulu sampai selesai, tersisa 20, A completed, start B gagal dan B tetap approved. Bila B dulu sisa 50 | Kekurangan menunggu pasokan atau split sah. Satu box tunggal 100 juga tidak dapat langsung memenuhi 80. DeliveryOrderController 690–741, 885–969 dan DeliveryPickController 413–501 |
| 2 | Terima 10 × 100, ambil tiga bebas, ada kesalahan pada scan akhir dan batalkan | Sebelum pengiriman tetap 1.000, tiga harus kembali secara fisik | Tidak ada hold satu box lokal tersendiri. Issue menahan sesi. Operator tidak dapat membatalkan saat blocked. Setelah Admin terminate, sesi cancelled, DO masih approved bila hanya sesi dihentikan, 1.000 tercatat. Jika 3 tadinya assigned, 300 tetap terikat | Pastikan barang kembali. Hapus DO terpisah melepas assignment bila diizinkan. Detail pending dapat hilang. BL-024 dan DeliveryOrderController 1018–1052 |
| 3 | Sumber 100, Not Full 30 lalu kebutuhan 80 dari stok sama | Setelah pecah tetap 100, sisa bebas 70 dan kekurangan 10 | Ekspor split untuk tujuan final yang sah menghasilkan ID lama 70 dan anak 30 terikat, request approved bila satu kebutuhan. Order 80 tidak bisa memakai 70 sebagai 80. Lokal supplement baru menghasilkan 130 tercatat termasuk sumber 100 | Bila lokal benar-benar menerima 30 eksternal, 130 sah. Bila diambil dari sumber yang sama selisih 30. Tahan dan cocokkan asal. ExportNotFullService 150–161, 243–286, BL-012, 017 |
| 4 | Opname dimulai pada 10 × 100. Dua box dikirim sebelum refresh, hitung fisik 800 | Saldo 800, selisih nol bila delapan sisa ditemukan | Setelah refresh atau finish, baseline 10, present 8, departed 2, found 8 dan missing 0 bila kedelapannya dipindai. Sesi completed setelah konfirmasi. Tidak ada input agregat 800 | Tanpa scan, delapan dapat tetap missing. Jangan posting koreksi turun 200 kedua kali. BL-019–020 dan StockOpnameService 120–204 |
| 5 | PPC menyetujui 500, J mencoba mengedit menjadi 700 lalu picking | Edit setelah persetujuan harus dicegah atau diputuskan ulang | Edit Sales ditolak. DO approved 500, start memilih 500 jika ada kombinasi, saldo belum berubah. Jalur overage 700 atau additional berbeda | Konfirmasi revisi komersial sebelum kerja. Tab lama dan perubahan gudang perlu kontrol terpisah. DeliveryOrderController 841–864, BL-015–016 |
| 6 | Satu verifikasi berhasil, respons hilang, operator mengulang | Satu bukti, saldo tetap | Selama sesi masih aktif, verifikasi yang sama mengembalikan sukses tanpa tambahan ID. Scan final kedua 409, item tetap scanned. Ulang completion yang sudah completed mengembalikan sukses tanpa withdrawal kedua melalui sesi | Muat ulang sesi, periksa batas 10 menit. Confirm langsung berbeda. DeliveryPickController 928–955, 1037–1062, 1145–1148, BL-002 |
| 7 | Contoh hipotetis ambang 100, bebas 90 karena 20 direservasi, DO dibatalkan lalu 20 diikat kembali | Jika ambang memakai bebas, 90 → 110 → 90 dengan dua episode | Hapus DO yang sah melepas assignment. Fisik tetap 110, bebas dapat naik lalu turun. Batal sesi saja belum tentu melepas assignment. Tidak ada status, pemulihan atau notifikasi ROP | Hasil numerik bergantung komponen definisi stok. Periksa manual sampai kebijakan ada. DeliveryOrderController 1018–1052, DeliveryPickController 792–807, routes/console.php 9–69,355 dan §6 |
| 8 | Selesai kirim 5 × 100. G mengubah standar ke 80 tanpa plan ekspor aktif terkait | Histori tetap 5 box, 500 PCS | Perubahan master dapat tersimpan. Withdrawal dan PCS per box historis tetap, status completed, saldo tidak berubah. Jumlah box kebutuhan mendatang memakai 80 | Jangan hitung kembali shipment sebagai 400. Bandingkan snapshot dan laporan. PartSettingController 83–100, DeliveryPickController 1315–1354, ShipmentReportService 90–116 |
| 9 | Dua W mulai dua DO untuk box X yang sama | Satu pemilik, satu pengurangan | Jalur start normal diserialisasi secara global. Sesi kedua ditolak ketika pertama scanning/blocked. X masih ada sampai completion lalu withdrawn sekali. Bila pertama batal tanpa assignment, hitung ulang | Periksa sesi pemilik dan posisi. Tidak ada jaminan yang sama terhadap confirm langsung yang telah memilih kandidat. DeliveryPickController 475–529, BL-004 |
| 10 | Customer ingin melihat stok ketika DO disetujui, diambil dan dikirim | Bedakan fisik, bebas, dialokasikan dan terkirim | Tidak ada akun customer. Secara internal, approve lokal tidak mengurangi stok, assignment/lock mengurangi kandidat bebas, completed mengurangi fisik sistem. Di ekspor, box terikat bisa tampil menurut pemilik dan penerima sampai shipped | Jangan menyimpulkan saldo eksternal dari filter. Muat ulang dan gunakan kategori bebas sesuai lingkup. BL-022, ExportFulfillmentCompletionService 306–344 |
| 11 | DO 100 → split 60/40 → anak mengeluarkan 20 langsung → restore | Sisa keseluruhan 80 | Induk 100, anak deleted, 20 sudah keluar. Potensi total 120 bila induk dipenuhi ulang | Hentikan pemenuhan ulang sampai cocok dengan bukti. BL-003, 005 |
| 12 | A100 telah assigned penuh, B100 pending, stok total 200 | Sisa bebas untuk B tepat 100 | Peringatan kekurangan dapat muncul walau kedua kebutuhan tertutup. Tidak ada delta karena peringatan | Tinjau reservasi per DO dan sisa, BL-023 |
| 13 | A100 dan B50 diterima bersama. A ditolak QA, B dikoreksi 40 | Saldo 40 dengan penerimaan bruto 150 | Pemetaan A hilang dari query normal, dokumen dapat dihitung ulang 40 | Hubungkan snapshot QA dan log perubahan. BL-013–014 |
| 14 | Not Full ekspor 30 eksternal untuk akun master A, belum ada pecahan lain | Barang fisik ditempatkan setelah kepemilikan disepakati | Saat pembuatan komitmen ditolak, transaksi batal, saldo lama dan prepared bertahan | Verifikasi barang yang telah dipindahkan sebelum mengulangi. BL-017 |
| 15 | Dua pengguna mencoba memasukkan box lama tanpa lokasi ke dua pallet | Satu posisi dan satu pengakuan saldo | Jalur potensial dua pivot dan dua input, satu ID utama | Verifikasi lokasi nyata, telusuri kedua input. BL-026 dan 021 |

### 9.3 Kontrol pengeluaran menurut titik kegagalan

| Peristiwa | Efek, validitas dan bukti | Langkah pemulihan |
|---|---|---|
| Stok berubah sebelum PPC atau sebelum start | Keputusan pada pending memeriksa status, tidak menjamin stok. Start membaca ulang dan mensyaratkan tepat. Jadwal bersifat indikatif | Periksa kombinasi terbaru, produksi atau split. Verifikasi kebijakan prioritas |
| Ditolak lalu diajukan kembali | Rejected tidak memesan box. Hanya correction dapat diedit, item lama diganti, catatan dibersihkan | Buat DO baru untuk penolakan atau gunakan correction bila perbaikan memang dimaksudkan. Riwayat putusan BL-015 |
| Mulai sebelum persetujuan | Start dan konfirmasi ber-DO memerlukan approved/processing/partial. Penolakan tidak membuat pick atau mutasi | Tunggu PPC. Pengeluaran tanpa DO dibahas pada BL-001 |
| Jumlah berlebih, manual atau lintas lokasi | FIFO mengambil box utuh dan dapat melintasi pallet. Assignment lain ditolak. Completion membandingkan tepat semua sisa. Assign manual dapat mengubah permintaan | Tinjau kelebihan sebelum konfirmasi. Bila tidak tepat ulangi rencana, bukan pengiriman sebagian |
| Box salah part/customer, duplikat, diganti sesudah verifikasi | Lokal mencocokkan ID item dan snapshot part/PCS serta assignment ketika selesai. Tidak ada pemilik customer lokal terpisah. Ekspor memvalidasi pemilik, komitmen dan revisi. Pergantian barang fisik setelah scan terakhir tanpa mengubah label tidak terdeteksi | Hentikan muat, hitung dan scan ulang. Ekspor gunakan penggantian rusak atau revisi sah |
| Tanpa verifikasi awal / scan akhir kurang | Start-pick langsung tersedia. Daftar awal tidak wajib lengkap di completion. Item final pending memblokir. Tidak ada delta pada kegagalan normal | Konfirmasi apakah dua scan wajib. Jika ya, kontrol server perlu mensyaratkan kedua bukti |
| Order dibatalkan saat picking atau sesudah verifikasi | Batal sesi dan hapus DO berbeda. Jadwal dapat dihapus sebelum histori selesai meski ada sesi, item serta pending issue dapat dihapus | Cocokkan barang yang sudah berpindah dan status reservasi. Bukti sesi mungkin hanya tersisa dalam audit |
| Gangguan saat pengiriman | Sebelum commit, kegagalan yang dilempar keluar transaksi membatalkan penulisan. Sesudah commit, klien dapat belum tahu hasil. Bukti utama sesi, withdrawal dan snapshot | Cari hasil dengan identitas transaksi sebelum mengulang, khususnya jalur BL-002 |
| Selesai perlu koreksi | Redo satu kali dalam batas waktu, cek lokasi dan siklus. Di luar batas itu dan ekspor selesai tidak ditemukan jalur koreksi ekuivalen | Tahan permintaan pengiriman ulang, rekonsiliasi fisik dan minta keputusan retur terdokumentasi |

### 9.4 Transaksi, penguncian dan persaingan pengguna

| Operasi | Jaminan yang terlihat | Batas dan konsekuensi |
|---|---|---|
| ID box global | ClaimsGlobalBoxIdentity 10–38 mengklaim registry dan insert bersama. BoxIdentity 61–97 mengunci nomor, memeriksa pemilik/siklus dan reaktivasi. Migration 2026_11_15_000001 baris 17–34 unik nomor+siklus per tabel dan pending lokal | Unik lintas tabel mengandalkan jalur model. Draft bukan kepemilikan fisik. Uji ID dipakai ulang sesaat sebelum Redo dan persiapan Not Full lintas lingkup |
| Lokasi | Migration 2026_06_19_000004 baris 84–85 unik pallet dan master_location_id. LocationAssignmentService, StockLocationObserver 13–73 dan layanan nomor pallet menjaga perubahan | Tidak mencegah beberapa pivot untuk box. Operasi massal dan sinkronisasi manual perlu pemeriksaan okupansi silang |
| Picking dan withdrawal | Kunci global lalu DO, sesi dan kandidat pada start. Item unik sesi+box, withdrawal unik sesi+box pada migration 2026_02_24_120000 baris 54 | Bukan unik global untuk box di semua sesi. Jalur tanpa sesi tidak memperoleh jaminan itu. Completion mengunci sesi lalu DO, sedangkan penghapusan mulai dari DO lalu sesi. Uji deadlock dan rollback kedua urutan |
| Dua PPC dan browser ganda | Kunci baris DO dan syarat pending mencegah keputusan kedua langsung terhadap status lama | Dua DO berbeda dapat disetujui atas suplai yang sama. Siklus correction dan submit ulang tetap perlu versi dan token |
| Edit stok versus outbound | Cek ulang di bawah lock pada edit dan validasi akhir sesi. Jalur edit lokal tidak membawa revisi awal pengguna seperti ekspor | Dua edit dari tampilan lama dapat saling menimpa secara berurutan. Pengeluaran langsung memiliki celah BL-004. Uji urutan edit, ambil dan hapus |
| Ekspor | ExportInventoryService 9–18 mengunci baris global 1, maksimal tiga percobaan transaksi. Revisi, token dan sidik permintaan pada batch, keputusan dan completion | Kunci global dapat menjadi antrean panjang. Pengembalian fisik tidak dapat di-rollback oleh DB. Uji konflik aktor, tujuan, revisi dan token |
| Opname | Unique active_scope, start_token, pasangan sesi+nomor dan request_token pada migration 2026_11_04_000002 baris 15–17,38,44. Scan dan finish mengunci sesi, beberapa operasi memakai tiga percobaan | Tidak membekukan gerakan. Snapshot saat baca tidak selalu sama dengan keadaan saat commit. Tandai waktu potong dan uji pergerakan selama finish |
| Kegagalan dan pengulangan | Exception yang diteruskan dari DB::transaction menggagalkan operasi, transaksi manual perlu rollback eksplisit. Tidak seluruh jalur memakai retry | Log yang ditangkap, audit sesudah commit dan pembersihan sesi sebelum commit bukan bagian pemulihan atomik. Refresh halaman tidak membalik transaksi |
| Cache, job dan scheduler | Middleware aktif dan hak dimuat per request. Cache sidebar 30 detik. Verifikasi dan expiry tiap menit, ringkasan harian 07.00 Asia/Jakarta. Email langsung melalui Mail::send | Tidak ditemukan cache persisten sebagai sumber saldo atau job antrean khusus mutasi stok. Kegagalan scheduler memperpanjang status lama. Konfigurasi queue saja tidak membuktikan worker berjalan |

### 9.5 Laporan dan keterlacakan

| Keluaran | Rumus, tanggal, status dan perbedaan yang perlu dibaca |
|---|---|
| Dashboard analitik dan dashboard role | OperationalDashboardService 15–56,112–132,161–219 dan OperationalDashboardSources 28–81. Stok adalah posisi sekarang, aliran memakai waktu kejadian dan pemenuhan memakai tenggat. Lokal mengecualikan expired/orphan berlokasi tidak valid dari total aktif. Ekspor received/stored tidak identik dengan eligible. Label spare lokal berdasarkan assignment tidak membuktikan bebas dari sesi |
| Stock View dan Excel | StockViewController 519–701,823–841,1763–1804 menampilkan expired dan orphan pada rincian, endpoint agregat menolak expired tetapi tidak mengurangi seluruh komitmen. Unduhan memakai pembentuk item yang sama. Laporan stok warehouse memakai join tersendiri, BL-021. Ekspor membedakan stored, pending, in_progress dan free |
| Penerimaan | ReportController 145–225,253–301. Tanggal stored_at, part dan lokasi memfilter dokumen dan Excel. Kartu memang berlabel seluruh histori. Filter part dapat menyertakan seluruh transaksi campuran, dashboard per part memakai rincian. Ekspor WarehouseReportService 45–55 membatasi origin external, memakai receipt_pcs_quantity jika ada dan tanggal masuk pertama. Part dan waktu dapat mengikuti koreksi |
| Pengiriman dan pembalikan | ReportController 131–133,239–241 meneruskan ke ShipmentReportController. ShipmentReportService 15–27,47–171,209–215,269–273 memisahkan sesi normal, fallback item dan batch legacy, status completed secara default. Reversed/cancelled tidak masuk shipped_pcs. Ekspor memerlukan completed_at. Lihat status campuran sebelum menjumlah dokumen dan PCS |
| Delivery, rencana dan aktual | Tren fulfillment berdasarkan deadline dan jumlah terpenuhi/ditempatkan, bukan tanggal kendaraan berangkat. WarehouseReportService 126–135 memuat DO tidak terhapus termasuk yang belum approved. Gunakan pengiriman aktual untuk barang keluar dan pisahkan PCS lokal dari box ekspor. BL-007, 023 |
| Durasi, beban per jam dan masalah scan | Tinjau timestamp sesi dan proses di OperationalDashboardSources 197 dst. serta OperationalReportService 173–242,293 dst. Durasi kerja tidak setara lead time pemasok atau waktu tiba pelanggan. Sesi tertunda dapat memperpanjang hasil. Issue pending yang dihapus dan kesalahan verifikasi awal tidak seluruhnya dihitung sebagai mismatch |
| Umur dan QA | Umur asli, warning, expired dan masa reaktivasi ditampilkan melalui alur expired dan histori. Tidak ditemukan laporan umur historis per tanggal potong yang merekonstruksi semua perubahan dari jurnal |
| Opname | StockOpnameController 96–140, StockOpnameWorkbookWriter dan StockOpnameSheet. Snapshot, hasil dan percobaan scan. Tidak ditemukan laporan khusus audit mingguan yang disetujui |
| Customer dan ROP | Filter internal sesuai BL-022. Tidak ditemukan laporan eksternal atau ROP. Notifikasi expired bukan peringatan replenishment |
| Excel, PDF dan label | ExportOperationalExcel membedakan dashboard dan sumber laporan lama. WarehouseReportController 22–50 memakai query yang sama untuk daftar dan unduhan umumnya. Picklist PDF/print melalui DeliveryPickController 2230–2289, label dan cetak ekspor melalui ExportPlanPrintController serta ExportPalletPrintService. Dokumen cetak tidak membuktikan shipment. Tidak diuji kesamaan hasil berkas biner |

**Perbedaan yang disengaja.** Kartu penerimaan di `resources/views/operator/reports/partials/stock-input.blade.php:18–36` menyebut seluruh histori. Karena itu perbedaan total global dengan dokumen terfilter tidak dihitung sebagai kesalahan tersendiri. Perbedaan alamat saat cetak ulang juga dipisahkan dari kesalahan kuantitas.

**Jejak bukti.** AuditService 13–34 menyediakan aktor, waktu model, referensi, nilai lama/baru bila diberikan dan deskripsi. Scan sesi dan perubahan status tertentu memakai record. Input lama melalui logStockInput menyimpan agregat tanpa daftar lengkap ID. Untuk keputusan PPC, pembuatan, koreksi, split dan hapus lokal, tidak ditemukan catatan keputusan lengkap di metode yang diperiksa. updated_at tidak mengidentifikasi pemutus. Issue approval memiliki resolved_by dan resolved_at. Not Full memuat pemohon dan pemutus, namun penolakan lokal tidak memuat argumen alasan seperti ekspor. Edit box meminta alasan, penghentian paksa meminta alasan, penghapusan pallet lokal tidak meminta alasan sebanding. Audit QA mempertahankan sumber dan hasil. Detail ekspor memakai token, revisi dan snapshot. Bukti ini perlu dicocokkan dengan dokumen fisik. Tidak ada kesimpulan bahwa log kebal perubahan.

## 10. Kesenjangan pengujian

Tes di bawah dibaca sebagai spesifikasi perilaku yang tertulis. Tidak dieksekusi selama audit. Nama pengujian yang mendukung suatu perilaku tidak otomatis mengesahkan aturan bisnisnya.

| Lapisan | Bukti yang ada | Kesenjangan prioritas |
|---|---|---|
| Unit | tests/Unit mencakup scope box, umur, model DO/lokasi dan rentang laporan | Satu fungsi perhitungan sisa dan kombinasi box. Invarian jumlah per part, konservasi pecahan, batas waktu reaktivasi, siklus berulang, pembulatan dan waktu seri |
| Fitur lokal | SystemIntegrityRegressionTest 28,117,140,188,223,269,486, DeliveryFlowConsistencyTest 27,461,544,696,729,1298,1430,1569, DeliverySalesPpcWorkflowTest 77,250,311,434 | Bedakan jumlah exact request dari sisa DO. Tambahkan BL-001–009, 015–016 dan 023. Uji setelah siklus correction kembali pending |
| Regresi stok | StockInputSessionIntegrityTest 19, StockViewBoxEditAuditTest 239–356, StockTruthRegressionTest 84,151,265, RemainingIntegrityRegressionTest 141,177,229,252,319, PartRetirementTest 18,39 | Dua draft untuk orphan, perubahan standar tanpa arsip, pengiriman pengganti setelah expiry, koreksi periode lalu dan jejak setelah QA |
| Fitur ekspor | ExportNotFullWorkflowTest 168–245,309, ExportCustomerReservationTest 66–71,508, ExportPickingVerificationTest 138, ExportFulfillmentCompletionTest 203–257,285,552,630 | Gabungkan Not Full eksternal dengan customer_id nyata, pergantian pelapor, kepemilikan lintas delivery, kerusakan sesudah verifikasi dan pembatalan saat revisi |
| Opname | StockOpnameTest 71,326–453,468–529, BoxNumberReuseTest 172,310 | Uji perubahan PCS sesudah scan dengan ID tetap, pindah lokasi, sesi tak selesai antarshift, finish ketika ada transaksi baru. Belum ada alur persetujuan adjustment untuk diuji |
| Analitik, cetak dan browser | OperationalDashboardScopeTest 115,283,470–484, ReportFilterMatrixTest 123, ExportPlanPrintTest 85–110, tes JavaScript scan, token, dashboard dan approval | Bentuk data dengan aksi split nyata. Cocokkan total per siklus, filter pemilik dan penerima, batas tengah malam, histori sesudah perubahan alamat dan data lintas halaman Excel |
| Integrasi MySQL | Migration dan tes regresi memeriksa sejumlah constraint. Pemeriksaan health bukan simulasi dua koneksi | Dua transaksi benar-benar tumpang tindih, kegagalan audit sebelum/sesudah commit, deadlock, token sama setelah timeout, kegagalan saat menyimpan tahap kedua. Jangan menyimpulkan dari SQLite saja |
| Uji penerimaan bisnis | Dokumen UAT dan tes end-to-end sebagian | Simulasikan semua baris §9.2 di lingkungan terisolasi dengan dua operator, dua PPC, scanner dan bukti transfer. Minta saksi gudang menghitung PCS serta posisi aktual |

**Kriteria lulus yang disarankan.** Untuk setiap kasus, rekam jumlah per nomor internal dan siklus sebelum/sesudah, jumlah per part, lokasi, saldo bebas, komitmen, pemenuhan DO dan pengiriman bersih. Cocokkan aktor, waktu, alasan dan rujukan yang sama di laporan. Ulangi permintaan setelah respons hilang. Mutasi gagal tidak boleh meninggalkan saldo, hubungan atau penghitung parsial. Pecah, pindah, gabung, ganti label dan pembatalan tanpa pengiriman harus mempunyai delta eksternal nol.

## 11. Peta jalan perbaikan

Prioritas diberikan pada potensi dampak, bukan bukti frekuensi. **P0** segera dikendalikan, **P1** sebelum rilis produksi berikutnya, **P2** perbaikan operasional, **P3** lanjutan. Upaya **S** perubahan terfokus, **M** lintas beberapa komponen, **L** memerlukan desain alur, rekonsiliasi atau penyesuaian data lintas modul. Ini perkiraan relatif, tanpa komitmen waktu.

| ID | Temuan | Keparahan | Prioritas | Upaya | Ketergantungan |
|---|---|---|---|---|---|
| BL-001 | Pengeluaran dapat melewati seluruh sesi picking | CRITICAL | P0 | L | Kebijakan pengeluaran non-DO |
| BL-002 | Respons hilang dapat menghasilkan dua pengeluaran | CRITICAL | P0 | M | BL-001 |
| BL-003 | DO dengan pengeluaran parsial dapat diarsipkan tanpa koreksi | CRITICAL | P0 | L | BL-001 |
| BL-005 | Restore split dapat menggandakan kebutuhan yang telah dikirim | CRITICAL | P0 | M | BL-003 |
| BL-004 | Alokasi bisa berubah sesudah pemilihan langsung | HIGH | P1 | M | BL-001 |
| BL-006 | Jadwal, verifikasi dan pemilihan menghitung kesiapan berbeda | HIGH | P1 | L | Definisi prioritas FIFO |
| BL-007 | Dashboard menghilangkan sisa pada induk split | HIGH | P1 | S | Definisi unit layanan |
| BL-008 | Permintaan Not Full dan sesi pending dapat saling menahan | HIGH | P1 | M | Aturan prioritas |
| BL-009 | Box yang kedaluwarsa setelah assignment bisa tertahan tanpa jalur lepas | HIGH | P1 | M | Kebijakan karantina |
| BL-010 | Standar PCS lokal dapat kedaluwarsa antara scan dan simpan | HIGH | P1 | S | Versi master |
| BL-011 | Tanggal masuk lokal dapat menggeser FIFO dan membuka jendela kirim kedaluwarsa | HIGH | P1 | M | Tanggal acuan umur |
| BL-012 | Edit stok dapat membuat pecahan tanpa approval Not Full | HIGH | P1 | M | Kebijakan koreksi |
| BL-013 | Riwayat penerimaan berubah setelah koreksi atau penolakan QA | HIGH | P1 | L | BL-012 |
| BL-014 | Kegagalan audit tidak selalu membatalkan mutasi | HIGH | P1 | M | Definisi bukti wajib |
| BL-015 | Keputusan PPC tidak terikat versi yang ditinjau | HIGH | P1 | M | Versi DO |
| BL-016 | Jumlah yang disetujui PPC dapat dinaikkan di gudang | HIGH | P1 | M | BL-015 |
| BL-017 | Not Full eksternal ekspor dapat gagal untuk customer terpetakan | HIGH | P1 | M | Aturan pemilik |
| BL-018 | Pengembalian issue ekspor bergantung pada akun pelapor | HIGH | P1 | M | Delegasi antarshift |
| BL-019 | Opname selesai belum membuktikan PCS, posisi atau penyelesaian selisih | HIGH | P1 | L | Definisi audit fisik |
| BL-021 | Box dengan dua pallet dapat dihitung ganda dan diarahkan ke lokasi berbeda | HIGH | P1 | M | Kebijakan posisi kanonis |
| BL-023 | Simulasi PPC membebankan kembali kebutuhan yang sudah direservasi | HIGH | P1 | M | BL-006 |
| BL-024 | Batal picking lokal melepas kunci sebelum bukti pengembalian | HIGH | P1 | M | Prosedur area persiapan |
| BL-026 | Box lama tanpa lokasi bisa diterima dua kali pada dua pallet | HIGH | P1 | M | BL-021 |
| BL-027 | Akun admin terakhir dapat kehilangan akses melalui edit | HIGH | P1 | S | Rencana keberlangsungan operasi |
| BL-028 | Pengiriman ulang formulir Sales bisa membuat DO kedua | HIGH | P1 | M | Referensi order pelanggan |
| BL-020 | Box berubah setelah scan tetap dihitung ditemukan | MEDIUM | P2 | M | BL-019 |
| BL-022 | Filter customer memiliki dua arti di layar yang berbeda | MEDIUM | P2 | S | Definisi kepemilikan |
| BL-025 | Angka antrean sidebar tertunda dan hanya mencakup sebagian status | LOW | P3 | S | Definisi angka antrean |

**Urutan pelaksanaan setelah persetujuan pemilik proyek**

1. Petakan konsumen konfirmasi langsung. Rekonsiliasi pengeluaran tanpa sesi, batch berulang, anak split pernah terpenuhi dan induk pernah selesai. Pisahkan daftar kasus meragukan dari mutasi yang dibuktikan fisik. Tetapkan kontrol sementara untuk pengeluaran dan restore.
2. Tetapkan kontrak pengeluaran, pembatalan, persetujuan perubahan dan pengembalian. Uji BL-001 sampai 005 bersama. Syarat keluar tahap ini berupa satu bukti pengeluaran per maksud, tanpa pengiriman ganda setelah percobaan ulang atau restore.
3. Satukan logika kesiapan, lindungi riwayat dan versi master, tangani keterikatan kedaluwarsa dan alih tugas. Jalankan uji integrasi MySQL serta UAT dua shift. Syarat rilis berupa rekonsiliasi per part dan lingkup tanpa selisih yang tidak dijelaskan.
4. Lengkapi opname dan kontrol laporan. Putuskan lingkup ROP, portal customer dan retur sebagai pekerjaan tersendiri. Prioritas modul yang belum diminta perusahaan tidak diasumsikan.

## 12. Cakupan audit dan keterbatasan

### Daftar periksa cakupan

- [x] Baca memo sistem sebagai acuan, bandingkan keputusan lama dengan implementasi, skema dan tes saat ini.
- [x] Petakan rute, middleware, izin bawaan dan dinamis, akun, profil, master, entitas dan hubungan lokal/ekspor.
- [x] Telusuri penerimaan, lokasi, transfer, assignment, approval, FIFO, picking, mismatch, pengeluaran, split, pembatalan dan Redo.
- [x] Telusuri perencanaan ekspor, pallet, customer, pengecualian, penempatan, revisi, kerusakan, QA, Not Full dan penghentian proses.
- [x] Telusuri opname, koreksi, saldo, dashboard, laporan, cetak, impor, ekspor, audit, scheduler dan cache. Bedakan kebutuhan yang belum ditemukan.
- [x] Tinjau transaksi dan skenario konkurensi secara statis. Petakan sepuluh simulasi wajib dan lima tambahan, status, pemulihan serta gap tes.
- [x] Klasifikasikan temuan dan prioritas. Tidak mengimplementasikan perubahan.

**Metode dan sampel.** Inventaris file mencakup 211 file PHP aplikasi, dua file rute, 74 migration dan 143 file PHP/JavaScript di tests, termasuk pendukung tes. Angka ini ukuran kumpulan file yang ditelusuri, tanpa menyiratkan jumlah tes lulus atau pemeriksaan setiap baris. Pembacaan rinci difokuskan pada titik masuk, pengubah saldo, transisi, laporan, migration, komponen Blade dan JavaScript yang terkait. Pemeriksaan mengacu pada versi kerja, termasuk perubahan yang sudah ada pada ExportCustomerController, ExportWarehouseAddress, memo, JavaScript dan dua view customer beserta tiga tes customer/cetak. Nomor baris berlaku untuk versi ini.

- Titik masuk dan orkestrasi meliputi routes/web.php, routes/console.php, bootstrap/app.php, AppServiceProvider, CheckFeatureAccess, EnsureUserIsActive, FeatureAccessService, konfigurasi fitur, aksi, database dan antrean. Tidak ditemukan lapisan Repository, Form Request, Policy Laravel, event/listener atau job domain khusus yang berdiri sendiri sebagai pengendali utama transaksi. Validasi dominan di controller dan service. Ada kebijakan bisnis seperti ExportCustomerStockPolicy, event model, trait identitas, observer lokasi dan email ringkasan.
- Sampel klien meliputi Blade fulfill, approvals, scan, verify-scan, delivery index, Not Full ekspor, user edit dan laporan input. JavaScript operator-stock-input, delivery-assign, sales-delivery-order, ppc-approval-decision dan picking-verification-session ditinjau untuk draft, konfirmasi, aktivitas dan submit. Potongan JavaScript assignment setelah input dan metode assignFromStockInput tidak dianggap fitur aktif tanpa rute penghubung di web.php. Hal yang sama berlaku untuk StockWithdrawalController::undo dan BoxController yang tidak dipetakan.
- Perbandingan dokumen mencakup AGENT_SYSTEM_MEMO.md, BOX_NUMBER_REUSE.md, OPERATIONAL_DASHBOARD_SCOPES.md, SHIPMENT_REPORTS.md, EXPORT_NOT_FULL_WORKFLOW.md, CUSTOMER_BOX_RESERVATIONS.md dan STOCK_OPNAME_DOCUMENT_PARTS.md. Aturan penggunaan ulang ID menggantikan asumsi unik selamanya. Klaim penghapusan partial withdrawal pada memo tidak menghilangkan perilaku confirm. Aturan semua Not Full melalui persetujuan memiliki pengecualian edit lokal yang bahkan diharapkan oleh tes. Klaim lokasi kanonis terbaru berbeda dengan MIN pada Stock View. Definisi induk split sebagai wadah tidak cocok dengan jumlah yang masih tersimpan pada induk.
- Konfigurasi database mendukung MySQL dengan strict mode dan fallback konfigurasi SQLite bila tidak ditentukan. Tidak membaca kredensial atau memeriksa DB terpasang. Tidak ada verifikasi versi server, tingkat isolasi, trigger, perubahan skema di luar migration, data lama, worker, hak efektif, waktu respons maupun kesehatan scheduler produksi.
- Tidak menjalankan Artisan, migration, seed, PHPUnit, pengujian JavaScript, permintaan HTTP, simulasi dua koneksi nyata, pengiriman email, pencetakan atau ekspor. Tidak menilai perangkat scanner, kesesuaian fisik, SOP internal, bukti serah terima, sistem ERP eksternal, seluruh cabang tampilan atau pustaka pihak ketiga. Tidak ada angka kerugian, selisih aktual atau probabilitas insiden yang dapat disimpulkan dari kode saja.
- Validasi akhir harus memakai skema dan data uji terisolasi, bukti transaksi yang disamarkan serta observasi gudang setelah ada mandat terpisah. Seluruh solusi dalam laporan ini merupakan rekomendasi untuk ditinjau. Hanya laporan ini yang dibuat.
