# Box Not Full Ekspor

Diverifikasi 23 Desember 2026 pada branch `Export-plan`.

## Pengajuan

1. Buka **Request Box Not Full → Ekspor**. Pilih RD dan tampilkan palletnya.
   Daftar berisi pallet terkonfirmasi milik RD yang masih berjalan dan belum
   dinyatakan siap fisik. Konfirmasi satu pallet pada perencanaan draft sudah
   cukup untuk memilih pallet itu.
2. Pilih pallet, jenis pengajuan, ID Box delapan digit, nomor part, dan PCS
   aktual. Isi alasan. Satu pengajuan berlaku untuk satu box yang sudah
   dikemas. PCS aktual harus di bawah kapasitas standar part yang berlaku.
3. **Pelengkap** memakai slot kosong dari alokasi awal RD pada pallet
   terpilih. Part dan PCS per box wajib sama dengan alokasi tersebut.
   Jumlah RD dan jumlah box pada pallet tetap. Slot yang sudah direservasi,
   sudah ditempatkan, atau sedang diproses melalui penggantian box rusak
   tidak dapat diajukan. Satu pengajuan pending menahan satu slot.
4. **Tambahan Order** menambah satu box dan PCS aktual ke RD dan pallet saat
   disetujui. Kapasitas box dicatat secara eksplisit agar box Not Full
   dengan PCS sama atau berbeda tetap dihitung sesuai kemasan fisik.
5. Admin Warehouse dan Admin Utama membuat pengajuan sesuai izin fitur
   yang ada. Admin Utama atau Supervisi meninjau keputusan. Pengajuan
   pending menahan picking, konfirmasi siap, dan penyelesaian RD terkait.

Contoh RD 100 PCS dengan standar 80 PCS/box memiliki alokasi satu box
80 PCS dan satu Box Not Full 20 PCS. Simpan manual dan impor Excel tetap
menampilkan kebutuhan 20 PCS tersebut. Pengajuan Pelengkap memasukkan
box 20 PCS ke alokasi yang sesuai. Pengajuan Tambahan Order 15 PCS
menjadikan total RD 115 PCS dan tiga box setelah disetujui. Stok yang sesuai
dan sudah ada di gudang tetap dapat direservasi melalui FIFO.

## Keputusan dan riwayat

- Persetujuan mewajibkan konfirmasi ID, PCS, dan penempatan fisik.
  Server memeriksa ulang identitas global, status RD, pallet, lokasi, serta
  kapasitas alokasi. Persetujuan mencatat penerimaan, pemenuhan, dan lokasi
  fisik dalam satu transaksi. Untuk RD dengan customer terhubung, box
  terikat ke customer tujuan. Box tercatat langsung pada pallet RD dan
  dapat dilanjutkan melalui pemenuhan normal.
- Jika tujuan atau kondisi alokasi berubah, pengajuan bisa ditolak dan
  diajukan ulang. Penolakan menyimpan alasan dan melepaskan slot serta ID
  yang menunggu persetujuan. Penutupan RD membatalkan pengajuan pending.
  Riwayat keputusan lama tetap tersedia.
- Pengulangan approval yang sama menjaga jumlah stok dan RD. Jika
  penempatan gagal, perubahan RD, pallet, stok, dan keputusan dibatalkan.

## Penerapan

Migrasi `2026_12_22_000005_manual_export_not_full_requests` menambah tujuan
pallet, tipe pengajuan, ID Box, serta catatan keputusan. Kebutuhan PCS pada
RD dan riwayat stok lama tetap tersimpan. Baris otomatis lama dengan status
`waiting` atau `prepared` menjadi riwayat dibatalkan dengan alasan peralihan.
Ajukan kembali box yang masih diperlukan melalui form baru. Pengajuan dan
riwayat yang sudah diputuskan tetap dapat ditinjau dari menu Ekspor.
