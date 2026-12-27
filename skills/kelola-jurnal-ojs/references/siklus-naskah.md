# Siklus naskah, langkah demi langkah

Isi: [1. Naskah masuk](#1-naskah-masuk) · [2. Mengundang reviewer](#2-mengundang-reviewer) · [3. Selama review](#3-selama-review) · [4. Keputusan](#4-keputusan) · [5. Revisi dan putaran baru](#5-revisi-dan-putaran-baru) · [6. Penyuntingan](#6-penyuntingan) · [7. Produksi dan terbit](#7-produksi-dan-terbit) · [8. Setelah terbit](#8-setelah-terbit) · [9. Mengoreksi tanggal dan log](#9-mengoreksi-tanggal-dan-log)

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
6. Kalau pengguna bilang orangnya sudah setuju ("Bu Lina sudah mau"), terima juga atas namanya dengan `reviewer_respond_request` (`actAs`, `decision: "accept"`), supaya ia bisa langsung mengulas. Templat undangan meminta orang menerima atau menolak, jadi ganti `message` dengan ucapan terima kasih yang memuat tenggat dan tautannya: `<p>Yth. {$recipientName},</p><p>Terima kasih sudah bersedia mengulas "{$submissionTitle}". Naskahnya ada di <a href="{$reviewAssignmentUrl}">halaman ini</a>, ditunggu paling lambat {$reviewDueDate}.</p>`. Jangan mengisi `competingInterests` kecuali ia menyebutkannya.

Kalau tidak ada yang cocok di hasil itu, katakan begitu dan cari calon di luar: baca `calon-reviewer-luar.md`. Orangnya belum punya akun: lihat `peran-dan-akun.md`.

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

**Email keputusan.** Preview menampilkan langkah email (misalnya `notifyAuthors`, `notifyReviewers`) beserta isinya. Templat jurnal biasanya sudah memuat komentar untuk penulis. Ganti lewat `emails: {"notifyAuthors": {"subject": "...", "body": "<p>...</p>"}}` kalau perlu, dan pastikan tidak ada nama reviewer atau komentar rahasia di dalamnya. Kalau `body` diganti, sertakan `{$allReviewerComments}` supaya komentar untuk penulis tetap ikut.

**Bahasa email.** Templat OJS biasanya berbahasa Inggris. Kalau naskahnya berbahasa Indonesia, tulis `subject` dan `body` dalam bahasa Indonesia, baik untuk keputusan maupun undangan (`message`). Variabel yang bisa dipakai: `{$recipientName}`, `{$submissionTitle}`, `{$contextName}`, dan `{$authorSubmissionUrl}` untuk penulis. Kalau pengguna sudah punya templat sendiri dalam bahasa Indonesia, pakai itu. Untuk tidak mengirim, `{"send": false}` pada langkah yang boleh dilewati.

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

Setelah itu urutannya penting, karena begitu terbit pembaca melihat apa adanya:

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

Artikel yang sudah terbit tetap bisa diubah, dan pembaca langsung melihatnya. Pilih menurut jenis kesalahannya:

| Keadaan | Cara |
|---|---|
| Salah unggah PDF, salah ketik, penulis atau afiliasi kurang, halaman salah | Ubah langsung: `update_galley` untuk mengganti berkas, `update_publication_metadata`, `add_contributor`, `update_contributor` |
| Isi ilmiahnya berubah: data, hasil, simpulan, atau pengguna minta ralat tercatat | `create_publication_version`, ubah versi barunya (`publicationId` dari hasilnya), lalu `publish_publication` versi itu. Versi lama tetap bisa dibuka |
| Artikel tidak boleh terlihat dulu | `unpublish_publication`, betulkan, lalu `publish_publication` lagi |

- **Mengganti PDF** berarti `update_galley` pada galley yang ada. `create_galley` menambah tombol PDF kedua di samping yang lama. Versi baru ikut menyalin galley lama, jadi di sana pun galley-nya diganti, bukan ditambah.
- Cocokkan judul di PDF dengan artikelnya sebelum mengganti.
- DOI yang sudah didaftarkan menjadi `stale` setelah metadata berubah dan perlu `deposit_dois` lagi.
- Edisi salah volume, nomor, atau tahun: `update_issue`, juga untuk yang sudah terbit. Edisi kosong yang terlanjur dibuat: `delete_issue`.

`update_galley`, `delete_galley`, `add_contributor`, `remove_contributor`, `update_issue`, dan `delete_issue` ada sejak MCP OJS 5.4.3.0, pada token yang dibuat sesudahnya. Kalau tidak ada, arahkan ke halaman web dan jangan memakai `create_galley` sebagai pengganti.

## 9. Mengoreksi tanggal dan log

Hanya untuk **Journal Manager** atau **Site Admin**. Jalankan langsung dengan akun manager/admin (jangan memakai `actAs` / Login As).

| Tanggal | Tool |
|---|---|
| Tanggal kirim & aktivitas terakhir (`dateSubmitted`, `dateLastActivity`) | `update_submission_dates` |
| Tanggal keputusan editor (`dateDecided`: kirim review, revisi, terima, tolak, produksi...) | `update_decision_date` (ambil `decisionId` dari `get_submission_workflow`) |
| Tanggal unggah/ubah berkas naskah dan revisi (`createdAt`, `updatedAt`, atau `date`) | `update_submission_file_dates` (ambil `fileId` dari `list_submission_files`) |
| Tanggal riwayat & tenggat review (ditugaskan, disetujui, selesai, dikonfirmasi, diingatkan, tenggat tanpa email) | `update_review_dates` (ambil `reviewAssignmentId` dari `list_reviews`) |
| Tanggal Activity Log (`event_log`) | `update_event_log_date` (ambil `logId` dari `get_submission_history`) |
| Tanggal Email Log (`email_log`) | `update_email_log_date` (ambil `logId` dari `get_submission_history` dengan `includeEmails: true`) |
| **Menghapus** entri Activity Log | `delete_event_log` (`logId` dari `get_submission_history`) |
| **Menghapus** entri Email Log | `delete_email_log` (`logId` dari `get_submission_history` dengan `includeEmails: true`) |
| **Menambah** entri Activity Log (`event_log`) | `create_event_log` (`message`, opsional `dateLogged`, `userId`, `eventType`) |
| **Menambah** entri Email Log (`email_log`) tanpa mengirim email | `create_email_log` (`subject`, `body`, `recipients`, opsional `dateSent`, `from`, `cc`, `bcc`, `senderId`, `recipientUserIds`, `eventType`) |
| Tanggal terbit artikel atau edisi (`datePublished`) | `update_publication_metadata` atau `update_issue` |

**Urutan kerja:**

1. Baca semua keadaan sekarang dulu: `get_submission`, `get_submission_workflow`, `list_submission_files`, `list_reviews`, dan `get_submission_history` dengan `includeEmails: true`.
2. Ubah tanggal data utamanya lebih dulu (`update_submission_dates`, `update_decision_date`, `update_submission_file_dates`, `update_review_dates`, serta `update_publication_metadata` / `update_issue` untuk `datePublished`). Secara bawaan `syncLogs: true` otomatis ikut menyelaraskan tanggal `event_log`, `email_log`, dan komentar review (`submission_comments`) yang cocok, sementara `logEvent: false` menjaga Activity Log naskah tetap bersih tanpa baris `"dates changed"` (kirim `logEvent: true` bila ingin mencatatnya di Activity Log OJS; Audit Log keamanan MCP tetap mencatat setiap panggilan). Catatan: `update_publication_metadata` (`datePublished`) memperbarui `dateLastActivity` ke waktu sekarang, jadi bila `dateLastActivity` juga dibackdate, jalankan `update_submission_dates` (`dateLastActivity`) **setelah** `update_publication_metadata`.
3. Periksa kembali `get_submission_history` dengan `includeEmails: true`; kalau masih ada entri `event_log` atau `email_log` lain yang belum ikut tersinkron (mis. penugasan peserta atau diskusi), rapikan dengan `update_event_log_date` / `update_email_log_date`.
4. Baca kembali keadaannya (`get_submission`, `get_submission_workflow`, `list_reviews`, `list_submission_files`, `get_submission_history` dengan `includeEmails: true`) sebelum melapor selesai.

**Jika pengguna hanya memberi tanggal terbit (hitung mundur):**

- Periksa apakah PDF galley mencantumkan teks *Article History* (*Received / Revised / Accepted*). Bila ada, gunakan tanggal yang tertera di PDF supaya konsisten.
- Jika tidak ada, susun usulan jadwal mundur di hari kerja yang realistis dan menjaga urutan kronologis (mis. ±60 hari sebelum tanggal terbit; variasikan sedikit bila ada beberapa artikel dalam satu edisi).
- **Tampilkan tabel usulan jadwal dulu** untuk disetujui pengguna sebelum menjalankan perubahan. Begitu disetujui, eksekusi seluruh tahap sampai selesai.

**Aturan & jebakan:**

- Format tanggal: `YYYY-MM-DD` (jam lama dipertahankan; jika hari ini, dibatasi ke waktu saat ini) atau `YYYY-MM-DD HH:MM:SS`. Tanggal masa depan ditolak untuk riwayat; hanya `dateResponseDue` dan `dateDue` yang boleh di masa depan.
- Jaga urutan kronologis agar masuk akal: kirim ≤ kirim review ≤ review ≤ minta revisi ≤ unggah revisi (`createdAt` ≤ `updatedAt`, dan `updatedAt` berkas `review_revision` lebih baru daripada `dateDecided` keputusan minta revisi) ≤ terima ≤ terbit.
- `syncLogs` (bawaan `true`) otomatis menyelaraskan entri `event_log`, `email_log`, dan komentar review (`submission_comments`) yang terkait; kirim `syncLogs: false` bila hanya ingin mengubah tanggal entitas utamanya.
- `logEvent` (bawaan `false`): secara bawaan keempat tool tanggal tidak menambah baris `"dates changed"` di Activity Log naskah agar migrasi *back-issue* tetap bersih; kirim `logEvent: true` bila ingin mencatatnya di Activity Log OJS. Audit Log keamanan MCP (**Settings › MCP OJS › Audit log**) tetap mencatat setiap panggilan dan tidak bisa diubah atau dihapus lewat MCP.
- `update_review_dates` **tidak mengirim email** dan tidak mencantumkan nama reviewer di Activity Log (untuk perpanjangan tenggat yang ikut mengabari reviewer, pakai `update_review_assignment`). Tanggal riwayat review yang belum pernah terisi (`date_not_set`) tidak bisa diisi paksa: selesaikan dulu langkah alurnya.
- `update_submission_dates` menolak pengubahan `dateSubmitted` pada draf (`not_submitted`) dan menjaga `dateLastActivity` tetap utuh bila tidak ikut diubah.
- `update_event_log_date` dan `update_email_log_date` tidak menambah baris baru di Activity Log naskah, namun tetap tercatat di Audit Log keamanan MCP.
- `delete_event_log` dan `delete_email_log` menghapus **permanen**, satu entri per panggilan. Hapus hanya entri yang ditunjuk pengguna. Kalau permintaannya umum ("bersihkan log-nya"), tampilkan dulu daftar entri yang akan dihapus (tanggal dan isinya) dan tunggu jawabannya: log adalah bukti proses editorial untuk akreditasi dan sengketa etik.
- Menghapus log tidak membatalkan kejadiannya: keputusan, berkas, dan penugasan tetap ada, dan email yang sudah terkirim tidak tertarik kembali. Kalau `delete_email_log` mengembalikan `warning`, surat keputusan itu hilang dari halaman penulis (atau pesan penolakan reviewer hilang dari halaman review). Sampaikan ke pengguna sebelum menghapus. Token tanpa konfirmasi langsung menghapus dan baru memberi `warning` sesudahnya, jadi periksa dulu `subject` di riwayat.
- `create_event_log` mencatat entri Activity Log baru (mis. aksi editorial offline atau pemulihan riwayat migrasi) dengan teks literal (`message`), tanpa mengubah `dateLastActivity` naskah. `dateLogged` bawaan waktu sekarang (tanggal masa depan ditolak), `userId` bawaan akun aktif, dan `eventType` bawaan `SUBMISSION_LOG_NOTE_POSTED` (`16777216` / `0x01000000`).
- `create_email_log` **tidak mengirim email sungguhan** — hanya mencatat riwayat email yang sudah dikirim di luar OJS atau saat migrasi ke `email_log` (dan `email_log_users` bila `recipientUserIds` diberikan). `dateSent` bawaan waktu sekarang (tanggal masa depan ditolak), `senderId` bawaan akun aktif, dan `from` bawaan email pengirim (atau `contactEmail` jurnal). Jika `eventType` yang dipakai adalah surat keputusan penulis (`EDITOR_NOTIFY_AUTHOR` `0x30000001`, `COPYEDIT_NOTIFY_AUTHOR` `0x50000002`, `PROOFREAD_NOTIFY_AUTHOR` `0x60000001`) atau penolakan reviewer (`REVIEW_DECLINE` `0x40000006`), OJS menampilkan entri tersebut di halaman penulis atau halaman review (hasil dan preview menyertakan `warning`). Sampaikan ke pengguna sebelum menambah entri dengan `eventType` tersebut. Baik `create_event_log` maupun `create_email_log` tetap tercatat di Audit Log keamanan MCP tanpa menyimpan teks pesan, subjek, isi, atau alamat email.

Kedua tool tambah log (`create_event_log`, `create_email_log`) ada sejak MCP OJS **5.5.3.0**, kedua tool hapus log sejak **5.5.2.0**, dan keenam tool koreksi tanggal/log sejak **5.5.1.0**, pada token yang dibuat sesudahnya (dan dicentang saat membuat token). Kalau tidak ada di daftar tools, arahkan pengguna membuat token baru setelah upgrade.
