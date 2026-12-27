# DOI, pengaturan, statistik, dan masalah

## DOI

1. `list_dois` menunjukkan awalan (prefix), agen pendaftaran, dan keadaan tiap DOI.
2. `assign_dois` membuat nomornya. Belum terdaftar di mana pun.
3. `deposit_dois` mengirim ke agen pendaftaran (Crossref, DataCite). Hanya untuk naskah yang sudah terbit, dan berjalan di antrean: `submitted` berarti terkirim, belum tentu diterima. Cek lagi sampai `registered` atau `error`.
4. `mark_dois` hanya mengubah catatan di OJS. Menandai `registered` tanpa pendaftaran sungguhan membuat tautan DOI mati.

`dois_not_configured` dan `no_registration_agency` diselesaikan manusia di **Distribution › DOIs**. Kata sandi agen pendaftaran tidak bisa diisi lewat MCP.

## Pengaturan jurnal

`get_journal_settings` dulu, supaya nilai lama bisa ditunjukkan berdampingan dengan yang baru. `update_journal_settings` hanya mengubah kunci yang dikirim. Teks multibahasa berbentuk `{"id": "...", "en": "..."}` dan bahasa yang tidak dikirim tidak berubah. `disableSubmissions: true` menutup penerimaan naskah.

**Bahasa naskah** ("aktifkan bahasa Indonesia"): `get_journal` menunjukkan `submissionLocales` sekarang. Kirim `submissionLocales` berisi **semua** bahasa yang diinginkan, misalnya `["en", "id"]`; yang tidak disebut ditutup untuk naskah baru. `defaultSubmissionLocale: "id"` menjadikannya bawaan. Setelah aktif, kirim naskah dengan `locale` sesuai bahasa tulisannya, dan isi judul serta abstrak dalam bahasa itu.

- Naskah yang sudah masuk tidak berubah bahasanya.
- Ini tidak mengubah bahasa tampilan OJS. Itu dipasang admin situs di **Administration › Site Settings › Languages**, lalu dicentang di **Settings › Website › Setup › Languages**.
- Kalau `update_journal_settings` tidak punya `submissionLocales` (sebelum MCP OJS 5.4.2.1), arahkan ke tabel **Submission Languages** di halaman yang sama.

Biaya publikasi: `get_payment_settings`, lalu `set_publication_fee_status` per naskah (`paid`, `waived`, `unpaid`). `publication_fee_off` berarti pembayaran, biaya, atau metode bayarnya belum diatur; metode bayar diatur pertama kali di web.

## Statistik

`get_editorial_stats` untuk kinerja redaksi dan `get_publication_stats` untuk pembaca, dengan `dateStart` dan `dateEnd`. Sebut periodenya. Dengan naskah sedikit, angka seperti tingkat penerimaan mudah menyesatkan, jadi sertakan jumlahnya.

## Kode error

Error berisi `error` dan `message`; pesannya biasanya sudah menyebut perbaikannya. Yang sering muncul:

| Kode | Arti dan tindakan |
|---|---|
| `tool_not_allowed` | Tool tidak dicentang saat token dibuat. Perlu token baru dari **Settings › MCP OJS** |
| `role_required` | Akun yang sedang dipakai tidak punya peran yang dibutuhkan. Cek `whoami`: kalau sedang Login As atau memakai `actAs`, yang kurang adalah peran orang yang diperankan, jadi `logout_as` atau hilangkan `actAs`. Kalau tidak, perlu token dari akun dengan peran itu |
| `validation_failed` | OJS menolak isinya; yang kurang ada di `details`. Lengkapi, jangan mengulang panggilan yang sama |
| `already_submitted` | Naskah sudah terkirim. Berkas baru masuk lewat `author_upload_revision` setelah editor meminta revisi |
| `journal_not_allowed` | Jurnal salah eja, plugin nonaktif di jurnal itu, atau di luar token. Cek `list_journals` |
| `not_found` | Naskah tidak ada **atau** tidak terlihat oleh akun ini. Jangan bilang "tidak ada" |
| `rate_limited` | Terlalu banyak panggilan per menit. Tunggu sebentar |
| `no_text` | Teks tidak bisa diambil di server ini. Pakai `format: "file"` |
| `file_too_large` | Lebih besar dari batas plugin. Unggah lewat web |
| `invalid_genre` | Nomor jenis berkas berbeda di tiap jurnal; ambil dari `get_journal`, atau hilangkan |
| `invalid_locale` | Bahasanya belum aktif untuk naskah di jurnal ini, atau kodenya salah (`id`, bukan `id_ID`). Lihat bagian bahasa naskah |
| `cannot_publish` | Ada syarat terbit yang kurang, disebut di pesannya |
| `published` | Edisi yang sudah terbit tidak bisa dihapus; betulkan dengan `update_issue`. Untuk artikel di plugin sebelum 5.4.3.0: versi terbit terkunci, pakai `create_publication_version` |
| `reviewer_name_in_file_name` | Nama berkas memuat nama reviewer. Ganti nama berkasnya (`--nama`) dan periksa isinya |
| `primary_contact` | Pindahkan dulu kontak utama ke penulis lain dengan `update_contributor` (`primaryContact: true`) |
| `revisions_not_requested` | Editor belum meminta revisi di putaran ini |
| `email_exists` | Sudah punya akun. Pakai `assign_user_roles` |
| `invalid_date` | Format atau tanggal kalender tidak valid. Pakai `YYYY-MM-DD` atau `YYYY-MM-DD HH:MM:SS` |
| `future_date` | Tanggal riwayat tidak boleh di masa depan (masa depan hanya boleh untuk `dateResponseDue` dan `dateDue`) |
| `invalid_date_order` | `createdAt` tidak boleh lebih baru daripada `updatedAt` |
| `date_not_set` | Tanggal riwayat review tersebut belum terisi; selesaikan langkah alurnya dulu sebelum mengoreksi |
| `not_submitted` | Naskah masih berstatus draf sehingga `dateSubmitted` belum bisa diubah; kirimkan naskah lebih dulu |

Kalau panggilan yang mengubah data terputus tanpa jawaban, baca keadaannya dulu sebelum mengulang. Email bisa saja sudah terkirim.
