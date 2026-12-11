# Referensi alamat gudang customer

Katalog dibangun pada 10 Desember 2026. File JSON dikelompokkan berdasarkan
negara, wilayah, dan kota untuk pencarian lokal. Aplikasi menyimpan alamat
yang diisi admin. Referensi wilayah membantu pengisian dan cakupannya berbeda
di setiap negara.

| Nama file sumber | Isi dan sumber |
| --- | --- |
| `iso-countries.csv` | Kode ISO 3166-1 alpha-2 dan nama untuk mencocokkan baris World Cities. [Country List](https://github.com/datasets/country-list/blob/main/data.csv) |
| `territories-id.json` | Nama wilayah bahasa Indonesia dari Unicode CLDR, © Unicode, Inc. [Data CLDR](https://github.com/unicode-org/cldr-json/blob/main/cldr-json/cldr-localenames-full/main/id/territories.json) · [Lisensi](UNICODE-LICENSE.txt) |
| `address-rules.java` | Aturan kolom negara dari libaddressinput, © Google Inc., data CC BY 4.0. [Data libaddressinput](https://github.com/google/libaddressinput/blob/master/common/src/main/java/com/google/i18n/addressinput/common/RegionDataConstants.java) |
| `world-cities.csv` | Kota dan wilayah utama dari GeoNames, diolah oleh World Cities, CC BY 4.0. [GeoNames](https://www.geonames.org/export) · [World Cities](https://github.com/datasets/world-cities/blob/main/data/world-cities.csv) |
| `wilayah.sql` | Provinsi, kabupaten/kota, dan kecamatan Indonesia, © 2025 cahya dsn. [Data wilayah](https://github.com/cahyadsn/wilayah/blob/master/db/wilayah.sql) · [Lisensi MIT](WILAYAH-LICENSE.txt) |

[Teks lisensi CC BY 4.0](https://creativecommons.org/licenses/by/4.0/)

Untuk memperbarui katalog, simpan kelima file masukan dengan nama di atas dan
jalankan `python scripts/update_export_address_reference.py <direktori-masukan>`
dari root proyek. Pembangun menyimpan 249 kode ISO dan kode `XK` untuk Kosovo,
mengelompokkan data kota, menerjemahkan label, dan menambahkan kolom kecamatan
untuk Indonesia.
