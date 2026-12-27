# Peran dan akun

## Bertindak sebagai author atau reviewer (Login As)

Tools `author_*` dan `reviewer_*` bekerja atas nama akun yang bersangkutan. Token manager atau admin yang diberi izin Login As bisa memakainya dengan dua cara:

- **Satu panggilan:** tambahkan `actAs: "username"`. Pilih ini kalau hanya satu atau dua langkah, karena tidak meninggalkan sesi.
- **Beberapa langkah:** `login_as`, kerjakan, lalu `logout_as`. Selama sesi aktif, semua tools berjalan sebagai orang itu, sehingga tools editor bisa ditolak. Kalau bingung sedang sebagai siapa, panggil `whoami`.

Setelah `impersonation_expired`, tidak ada yang dijalankan. Panggil `logout_as` atau `login_as` lagi sebelum melanjutkan.

Login As dipakai untuk membantu orang yang memintanya, misalnya penulis mengirim revisi lewat email dan editor memasukkannya. Semua tercatat di log audit. Jangan memakainya untuk membuat ulasan, persetujuan, atau pernyataan yang tidak pernah diberikan orangnya.

**Memasukkan naskah untuk penulis** (semua langkah dengan `actAs`):

1. `get_journal` untuk `sectionId`, lalu `author_create_submission` dengan `submit: false`. Isi judul, abstrak, kata kunci, dan **semua** penulis sekarang, karena daftar penulis di draf hanya bisa diubah di web. Negara yang tidak diketahui jangan ditebak; kosongkan.
2. Kirim berkasnya dengan `scripts/kirim_berkas.py author_upload_submission_file ... --arg actAs=USERNAME`.
3. `author_submit_submission`. OJS memeriksa dulu dan menyebut yang kurang. Setelah terkirim, editor dan penulis menerima email.

Kedua tool terakhir ada sejak MCP OJS 5.4.2.0 dan hanya pada token yang dibuat sesudahnya. Kalau tidak ada, jangan membuat draf karena tidak bisa diselesaikan dari sini; minta naskahnya dikirim di web.

**Memasukkan ulasan yang dikirim reviewer lewat email:** `reviewer_respond_request` (accept), lalu `reviewer_submit_review`. Pakai kata-kata reviewer apa adanya, dan pisahkan `commentsForAuthor` dari `commentsForEditor`. Kalau tidak jelas mana yang rahasia, tanyakan. `saveDraft: true` menyimpannya tanpa mengirim.

## Akun baru

Cek dulu dengan `search_users`, supaya tidak ada akun ganda.

| Keadaan | Tool |
|---|---|
| Orangnya belum tahu atau belum setuju | `invite_user`: ia menerima email dan membuat akunnya sendiri |
| Sudah setuju, harus segera dipakai | `create_user`: langsung jadi, password dikirim ke emailnya |
| Sudah setuju, jangan ada email | `create_user` dengan `sendEmail: false`; beri tahu pengguna bahwa orangnya membuat password lewat "Forgot your password?" |
| Sudah punya akun di jurnal ini | `assign_user_roles` |

- `userGroupIds` diambil dari `get_journal`. Untuk "editor", tanyakan yang mana kalau tidak jelas: **Section editor** menangani naskah yang ditugaskan kepadanya, sedangkan **Journal editor** punya akses penuh ke jurnal termasuk pengguna dan pengaturan.
- Agen tidak pernah menerima password. Kalau pengguna memintanya, jelaskan jalur "Forgot your password?".
- `emailSent: false` tanpa diminta berarti server email gagal: akunnya ada, tetapi orangnya belum tahu.
- Reviewer baru bisa langsung ditugaskan setelah `create_user`. Setelah `invite_user`, tunggu undangannya diterima.

`create_user` tidak ada di daftar tools: token dibuat sebelum versi 5.4.1.0, atau tool itu tidak dicentang. Tools sebuah token tetap sejak dibuat, jadi solusinya token baru.
