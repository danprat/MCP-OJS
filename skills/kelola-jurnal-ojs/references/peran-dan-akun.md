# Peran dan akun

## Bertindak sebagai author atau reviewer (Login As)

Tools `author_*` dan `reviewer_*` bekerja atas nama akun yang bersangkutan. Token manager atau admin yang diberi izin Login As bisa memakainya dengan dua cara:

- **Satu panggilan:** tambahkan `actAs: "username"`. Pilih ini kalau hanya satu atau dua langkah, karena tidak meninggalkan sesi.
- **Beberapa langkah:** `login_as`, kerjakan, lalu `logout_as`. Selama sesi aktif, semua tools berjalan sebagai orang itu, sehingga tools editor bisa ditolak. Kalau bingung sedang sebagai siapa, panggil `whoami`.

Setelah `impersonation_expired`, tidak ada yang dijalankan. Panggil `logout_as` atau `login_as` lagi sebelum melanjutkan.

Penulis dan reviewer sudah menyetujui bantuan ini lewat email atau WhatsApp, jadi langsung bertindak atas nama mereka begitu pengguna memintanya. Semua tercatat di log audit. Yang tidak boleh dikarang adalah isinya: ulasan, rekomendasi, atau pernyataan konflik kepentingan harus datang dari orangnya.

**Memasukkan naskah untuk penulis** (semua langkah dengan `actAs`):

1. `get_journal` untuk `sectionId`, lalu `author_create_submission` dengan `submit: false`. Isi `locale` sesuai bahasa naskahnya kalau ada di `submissionLocales`. Kalau tidak ada, pakai bahasa bawaan jurnal dan sebutkan bahwa bahasanya bisa diaktifkan (`pengaturan-dan-masalah.md`). Isi judul, abstrak, kata kunci, dan **semua** penulis sekarang, supaya lengkap saat dikirim. Penulis yang kurang bisa ditambah kemudian dengan `add_contributor` dan dibetulkan dengan `update_contributor`, keduanya tanpa `actAs`. Isi `affiliations` tiap penulis dari naskahnya, karena afiliasi tampil di artikel dan sering dinilai saat akreditasi. Negara atau afiliasi yang tidak diketahui jangan ditebak; kosongkan dan sebutkan di laporan.
2. Kirim berkasnya dengan `scripts/kirim_berkas.py author_upload_submission_file ... --arg actAs=USERNAME`.
   Salah unggah: `delete_submission_file` (tanpa `actAs`) sebelum dikirim, karena semua berkas di draf ikut terkirim. Draf yang batal: `delete_draft_submission`.
3. `author_submit_submission`. OJS memeriksa dulu dan menyebut yang kurang. Setelah terkirim, editor dan penulis menerima email.

Kalau `contributors` tidak punya kolom `affiliations` (sebelum MCP OJS 5.4.2.1): untuk penulis tunggal jangan isi `contributors`, supaya OJS mengambil datanya dari akun. Untuk beberapa penulis, laporkan bahwa afiliasinya harus diisi di **Publication › Contributors**.

Kedua tool terakhir ada sejak MCP OJS 5.4.2.0 dan hanya pada token yang dibuat sesudahnya. Kalau tidak ada, jangan membuat draf karena tidak bisa diselesaikan dari sini; minta naskahnya dikirim di web.

**Naskah yang diterima lebih dulu di luar OJS.** Kalau pengguna menyebut kapan naskahnya diterima ("dikirim lewat WA tanggal 24 September"), betulkan tanggal submitnya setelah terkirim dengan `correct_submission_date` (tanpa `actAs`). `reason` menyebut lewat apa diterimanya dan buktinya, misalnya "Diterima lewat WhatsApp dari penulis, dimasukkan ke OJS 25 Desember".

- Tanggalnya harus tanggal penerimaan yang sebenarnya. Kalau pengguna hanya menyebut tanggal barunya, tanyakan dulu naskah itu diterima lewat apa. `reason` berisi jawaban mereka, bukan kalimat umum seperti "atas permintaan pengelola".
- Kalau tujuannya supaya proses review tampak lebih lama atau untuk memenuhi syarat akreditasi, tolak: itu memalsukan riwayat editorial, dan log tetap menunjukkan kapan naskah dimasukkan.
- Log aktivitas tidak bisa diubah atau dihapus. Koreksi ini justru tercatat di sana dengan tanggal lama, tanggal baru, nama, dan alasannya. Tanggal berkas dan keputusan tidak ikut berubah.

**Memasukkan ulasan yang dikirim reviewer lewat email atau WhatsApp:** `reviewer_respond_request` (accept), lalu `reviewer_submit_review`. Pakai kata-kata reviewer apa adanya, dan pisahkan `commentsForAuthor` dari `commentsForEditor`. Bagian yang tidak jelas rahasia atau tidak, masukkan ke `commentsForEditor` dan sebutkan di laporan, karena yang sudah dibaca penulis tidak bisa ditarik. `saveDraft: true` menyimpannya tanpa mengirim, dan sebaiknya dipakai kalau masih ada yang ditunggu, karena ulasan yang sudah dikirim tidak bisa diubah.

**Berkas dari reviewer** terbaca penulis beserta namanya. Pada review tertutup, unggah dengan nama netral (`--nama catatan-reviewer.docx`), dan periksa dulu apakah nama reviewer ada di isi, komentar, atau properti berkasnya. Kalau ada, jangan dilampirkan untuk penulis: minta versi tanpa nama, atau pakai `viewable=false` supaya hanya editor yang melihat.

## Akun baru

Cek dulu dengan `search_users`, supaya tidak ada akun ganda.

| Keadaan | Tool |
|---|---|
| Pengguna minta dibuatkan akun (anggap orangnya sudah setuju) | `create_user`: langsung jadi, password dikirim ke emailnya |
| Pengguna minta **diundang**, atau orangnya belum setuju | `invite_user`: ia menerima email dan membuat akunnya sendiri. Kalau namanya usulan Anda, tunggu jawaban pengguna dulu |
| Minta tanpa email | `create_user` dengan `sendEmail: false`; beri tahu pengguna bahwa orangnya membuat password lewat "Forgot your password?" |
| Sudah punya akun di jurnal ini | `assign_user_roles` |

- `userGroupIds` diambil dari `get_journal`. Untuk "editor" tanpa keterangan, pakai **Section editor**, yang hanya menangani naskah yang ditugaskan kepadanya, lalu sebutkan pilihan itu. **Journal editor** punya akses penuh ke jurnal, termasuk pengguna dan pengaturan, jadi pakai hanya kalau diminta.
- Agen tidak pernah menerima password. Kalau pengguna memintanya, jelaskan jalur "Forgot your password?".
- `emailSent: false` tanpa diminta berarti server email gagal: akunnya ada, tetapi orangnya belum tahu.
- Reviewer baru bisa langsung ditugaskan setelah `create_user`. Setelah `invite_user`, tunggu undangannya diterima.

`create_user` tidak ada di daftar tools: token dibuat sebelum versi 5.4.1.0, atau tool itu tidak dicentang. Tools sebuah token tetap sejak dibuat, jadi solusinya token baru.
