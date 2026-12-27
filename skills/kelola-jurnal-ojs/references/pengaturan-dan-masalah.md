# DOI, pengaturan, statistik, dan masalah

## DOI

1. `list_dois` menunjukkan awalan (prefix), agen pendaftaran, dan keadaan tiap DOI.
2. `assign_dois` membuat nomornya. Belum terdaftar di mana pun.
3. `deposit_dois` mengirim ke agen pendaftaran (Crossref, DataCite). Hanya untuk naskah yang sudah terbit, dan berjalan di antrean: `submitted` berarti terkirim, belum tentu diterima. Cek lagi sampai `registered` atau `error`.
4. `mark_dois` hanya mengubah catatan di OJS. Menandai `registered` tanpa pendaftaran sungguhan membuat tautan DOI mati.

`dois_not_configured` dan `no_registration_agency` diselesaikan manusia di **Distribution › DOIs**. Kata sandi agen pendaftaran tidak bisa diisi lewat MCP.

## Pengaturan jurnal

`get_journal_settings` dulu, supaya nilai lama bisa ditunjukkan berdampingan dengan yang baru. `update_journal_settings` hanya mengubah kunci yang dikirim. Teks multibahasa berbentuk `{"id": "...", "en": "..."}` dan bahasa yang tidak dikirim tidak berubah. `disableSubmissions: true` menutup penerimaan naskah.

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
| `cannot_publish` | Ada syarat terbit yang kurang, disebut di pesannya |
| `published` | Versi terbit terkunci. Pakai `create_publication_version` |
| `revisions_not_requested` | Editor belum meminta revisi di putaran ini |
| `email_exists` | Sudah punya akun. Pakai `assign_user_roles` |

Kalau panggilan yang mengubah data terputus tanpa jawaban, baca keadaannya dulu sebelum mengulang. Email bisa saja sudah terkirim.
