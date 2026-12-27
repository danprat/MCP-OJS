# Siklus naskah, langkah demi langkah

Isi: [1. Naskah masuk](#1-naskah-masuk) · [2. Mengundang reviewer](#2-mengundang-reviewer) · [3. Selama review](#3-selama-review) · [4. Keputusan](#4-keputusan) · [5. Revisi dan putaran baru](#5-revisi-dan-putaran-baru) · [6. Penyuntingan](#6-penyuntingan) · [7. Produksi dan terbit](#7-produksi-dan-terbit) · [8. Setelah terbit](#8-setelah-terbit)

## 1. Naskah masuk

1. `list_submissions` dengan `view: "needs-editor"`, atau kelompok `submissions_without_editor` dari `get_my_tasks`.
2. Tugaskan editor: `search_users` (`roles: ["section_editor"]`) untuk `userId`, `get_journal` untuk `userGroupId`, lalu `assign_participant`. Nomor grup berbeda di tiap jurnal, jadi selalu ambil dari `get_journal`.
3. Seleksi awal. Baca metadata (`get_submission`) dan berkasnya, jalankan `check_submission_requirements`, lalu bandingkan dengan ruang lingkup dan pedoman jurnal (`get_journal_settings`, `keys: ["about", "authorGuidelines", "submissionChecklist"]`). Yang dilaporkan: kesesuaian lingkup, kelengkapan, identitas penulis yang tertinggal di berkas (merusak review tertutup), dan hal yang tidak wajar.
4. Pilihan: `send_to_review`, `initial_decline` (tolak tanpa review), atau `skip_review` (langsung ke penyuntingan; hanya untuk editorial dan sejenisnya).

Kecocokan plagiarisme tidak bisa diperiksa dari sini. Katakan itu, jangan menyiratkan sudah dicek.

## 2. Mengundang reviewer

1. Buka berkas review dan cocokkan judul serta isinya dengan metadata. Salah unggah sering terjadi, dan setelah undangan terkirim reviewer sudah menerima berkas yang salah.
2. `search_reviewers` dengan `submissionId`, supaya yang sudah bertugas tidak ikut muncul. Hasilnya berisi minat, beban aktif, riwayat, dan rating.
3. Periksa konflik kepentingan: bandingkan afiliasi, nama, dan domain email reviewer dengan **semua** kontributor naskah (`get_submission`). Satu institusi berarti jangan diusulkan; sebutkan alasannya. Kalau reviewer itu disebut sendiri oleh pengguna, tetap tugaskan dan laporkan konfliknya.
4. Pilih menurut kecocokan minat, beban, dan ketepatan waktu. Lihat juga `overdueReviews`, yaitu ulasan yang sedang terlambat di naskah lain. Kalau kolom itu tidak ada (sebelum MCP OJS 5.4.2.0), cek `list_submissions` dengan `view: "reviews-overdue"`. Undangan langsung terkirim lewat email, jadi:
   - **Anda yang mencarikan**, juga kalau pengguna menambahkan "terus undang": ajukan 2–3 nama dengan alasan singkat, sebutkan mana yang paling Anda sarankan dan apa yang meragukan (minat tidak tercatat, sedang terlambat), lalu tunggu.
   - **Pengguna menyebut namanya**: langsung tugaskan.
5. `assign_reviewer` untuk masing-masing. Tanpa tanggal, dipakai tenggat bawaan jurnal. `sendEmail: false` menugaskan tanpa email.
6. Kalau pengguna bilang orangnya sudah setuju ("Bu Lina sudah mau"), terima juga atas namanya dengan `reviewer_respond_request` (`actAs`, `decision: "accept"`), supaya ia bisa langsung mengulas. Jangan mengisi `competingInterests` kecuali ia menyebutkannya.

Orangnya belum punya akun: lihat `peran-dan-akun.md`.

## 3. Selama review

- Terlambat: `remind_reviewer`. Kalau sudah diingatkan dan tetap diam (cek `get_submission_history`), usulkan penggantinya; `unassign_reviewer` dijalankan kalau pengguna meminta mengganti. Perpanjangan waktu lewat `update_review_assignment`.
- Reviewer menolak: segera cari pengganti, karena putaran dengan satu ulasan akan macet.
- Ulasan masuk: `get_review` untuk tiap ulasan. Setelah editor mempertimbangkannya, `confirm_review` (rating dan ucapan terima kasih opsional; rating adalah penilaian editor, jadi isi hanya kalau disebutkan).

## 4. Keputusan

Bandingkan ulasannya dulu, dan sertakan ringkasannya di laporan:

| | Reviewer 1 | Reviewer 2 |
|---|---|---|
| Rekomendasi | | |
| Keberatan utama | | |
| Hal yang diminta | | |

Lalu sebutkan di mana keduanya sepakat, di mana bertentangan, dan catatan khusus editor (tandai sebagai rahasia). Kalau pengguna minta diputuskan, pilih satu, catat, dan jelaskan alasannya. Kalau hanya minta dirangkum, usulkan saja:

| Keputusan | Kapan |
|---|---|
| `request_revisions` | Perbaikan bisa dinilai editor sendiri, tanpa review ulang |
| `resubmit_for_review` | Perubahan besar; reviewer perlu melihat lagi |
| `accept` | Tidak ada keberatan yang tersisa |
| `decline` | Masalah mendasar yang tidak selesai dengan revisi |
| `recommend_*` | Editor yang ditugaskan hanya boleh merekomendasikan |

Kalau ulasan bertentangan, ikuti keberatan yang berdasar, bukan rata-ratanya. Kalau baru ada satu ulasan, tetap jalankan permintaannya dan sebutkan bahwa dasarnya baru satu.

**Email keputusan.** Preview menampilkan langkah email (misalnya `notifyAuthors`, `notifyReviewers`) beserta isinya. Templat jurnal biasanya sudah memuat komentar untuk penulis. Ganti lewat `emails: {"notifyAuthors": {"subject": "...", "body": "<p>...</p>"}}` hanya kalau perlu, dan pastikan tidak ada nama reviewer atau komentar rahasia di dalamnya. Kalau `body` diganti, komentar untuk penulis dari templat ikut hilang, jadi masukkan lagi isinya. Untuk tidak mengirim, `{"send": false}` pada langkah yang boleh dilewati.

**Berkas yang ikut.** Baca `promoteFiles` di preview. Setelah putaran tanpa revisi baru, `accept` tidak membawa berkas apa pun dan copyeditor mendapat tahap kosong. Preview memberi `warning` soal ini; ikuti langkah di bagian 6.

## 5. Revisi dan putaran baru

1. Revisi masuk terlihat sebagai `revisions_to_check`. Ambil berkasnya: `list_submission_files` dengan `fileStages: ["review_revision"]`.
2. Bandingkan dengan permintaan reviewer satu per satu: sudah dipenuhi, sebagian, atau belum. Beri rujukan halaman.
3. Setelah `resubmit_for_review`: `new_review_round` dengan `promoteFileIds` berisi berkas revisi, lalu undang lagi reviewer yang sama. Tanpa `promoteFileIds` yang benar, reviewer bisa menilai versi lama.
4. Setelah `request_revisions`: editor menilai sendiri, lalu `accept` atau minta lagi.

## 6. Penyuntingan

1. Pastikan ada berkas di tahap `final` (`list_submission_files`, `fileStages: ["final"]`). Kalau kosong, unggah naskah terakhir yang disetujui dengan `upload_submission_file`, `fileStage: "final"`.
2. Tugaskan copyeditor lewat `assign_participant` dan bicarakan perbaikan lewat `create_discussion`. Hasil suntingan masuk ke `fileStage: "copyedit"`.
3. Selesai: `send_to_production`.

## 7. Produksi dan terbit

Buka dulu PDF final dan cocokkan judul, penulis, dan jumlah halamannya dengan naskah di OJS, **sebelum** membuat edisi atau mengubah apa pun. Kalau tidak cocok, berhenti dan laporkan: pengguna meminta artikel yang benar.

Setelah itu urutannya penting, karena versi yang sudah terbit tidak bisa diubah:

1. **Tahap**: naskah harus di produksi (`send_to_production` kalau masih di penyuntingan).
2. **Metadata** dengan `update_publication_metadata`: halaman, referensi (`citationsRaw`, satu per baris), abstrak dan kata kunci di semua bahasa jurnal, lisensi. Periksa nama, urutan, dan afiliasi penulis; afiliasi yang kosong diisi dengan `update_contributor`. Isi yang kosong boleh diambil dari PDF, tetapi judul, abstrak, atau penulis yang berbeda dari PDF dibiarkan seperti yang diserahkan dan dilaporkan, karena mana yang benar hanya penulis yang tahu.
3. **Galley** dengan `create_galley` (`label: "PDF"`). Artikel tanpa galley tetap bisa terbit, tetapi pembaca tidak punya apa pun untuk dibuka.
4. **Edisi**: cari dengan `list_issues` (`published: false`) sebelum `create_issue`, supaya tidak ada edisi ganda.
5. **DOI**: `assign_dois` kalau jurnal memakainya.
6. **Jadwalkan** tiap artikel: `publish_publication` dengan `issueId`. Di edisi yang belum terbit, artikelnya baru *terjadwal*, belum tampil. Di edisi yang sudah terbit, artikelnya langsung tampil.
7. **Periksa daftar isi** dengan `get_issue`. Kalau isinya sesuai permintaan, langsung `publish_issue`. Kalau ada artikel terjadwal lain yang tidak disebut pengguna, tanyakan dulu, karena ikut tayang. Semua artikel terjadwal di dalamnya tampil sekaligus, dan edisi itu menjadi edisi terkini.
8. **Buktikan**: `get_issue` menunjukkan `published` dan `current`, dan status naskahnya `published`.

`publish_issue` tidak memberi tahu pembaca. Sebutkan itu; pengumuman dikirim dari OJS.

Kalau `cannot_publish`, pesannya menyebut apa yang kurang. Perbaiki itu, jangan mengulang panggilan yang sama.

## 8. Setelah terbit

- Salah ketik atau salah berkas: `create_publication_version`, perbaiki, lalu terbitkan versi itu. Versi lama tetap tercatat. `unpublish_publication` menarik artikel dari situs, jadi hanya untuk keadaan khusus.
- Metadata berubah setelah DOI didaftarkan: DOI menjadi `stale` dan perlu `deposit_dois` lagi.
