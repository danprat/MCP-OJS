# Proses yang berlangsung lewat email atau WhatsApp

Banyak jurnal menerima naskah, ulasan, dan keputusan di luar OJS, lalu memasukkannya belakangan. OJS mencatat kapan data **dimasukkan**, bukan kapan kejadiannya. Dengan `correct_date`, tanggalnya dibetulkan ke kejadian yang sebenarnya.

## Yang bisa dibetulkan

| `event` | Kejadian | Butuh |
|---|---|---|
| `submitted` | Naskah diterima jurnal | |
| `decision` | Keputusan editor, termasuk "kirim ke review" | `decisionId` dari `get_submission_workflow` |
| `review_assigned` | Reviewer diminta mengulas | `reviewAssignmentId` dari `list_reviews` |
| `review_answered` | Reviewer menyatakan mau atau menolak | sama |
| `review_completed` | Ulasan diterima | sama |

Tanggal terbit artikel lewat `update_publication_metadata` (`datePublished`), tanggal edisi lewat `update_issue`.

Kejadian lain yang tidak punya tempat di OJS, seperti pengingat lewat telepon atau perpanjangan yang disepakati di WA: `add_history_note` dengan `date`. Kalau hanya sebagian proses yang diketahui tanggalnya, cukup betulkan yang diketahui dan catat sisanya.

## Cara mengerjakannya

1. Masukkan dulu datanya: naskah, reviewer, ulasan, keputusan. Tanggal hanya bisa dibetulkan untuk yang sudah ada di OJS.
2. Kumpulkan tanggal dan jalurnya dari pengguna. Satu pesan mereka biasanya sudah memuat beberapa. Yang belum jelas ditanyakan sekaligus dalam satu pesan.
3. Betulkan **dari yang paling awal**: `submitted`, keputusan `send_to_review`, `review_assigned`, `review_answered`, `review_completed`, lalu keputusan berikutnya. OJS menentukan status dari urutan tanggal, jadi yang melangkahi urutan ditolak (`out_of_order`).
4. Baca kembali dengan `get_submission_workflow` dan `list_reviews`, lalu laporkan tanggal lama dan barunya dalam satu tabel.

Kalau pengguna sudah menyebut tanggal dan jalurnya, itu persetujuannya: langsung kerjakan semuanya. Untuk bukti akreditasinya, lanjut ke `bukti-akreditasi.md`.

## Alasan

`reason` masuk ke log aktivitas. Isinya keterangan pengguna: lewat apa kejadiannya dan apa buktinya, misalnya "Ulasan diterima lewat WhatsApp, dimasukkan ke OJS 25 Desember". Bukan kalimat umum seperti "atas permintaan pengelola". Kalau pengguna hanya memberi tanggal baru, tanyakan sekali. Sarankan menyimpan email atau chat aslinya.

## Batasnya

- **Tanggalnya harus yang sebenarnya.** Kalau tujuannya supaya proses tampak lebih lama, lebih rapi, atau memenuhi syarat akreditasi, atau kejadiannya tidak pernah ada, tolak dan jelaskan: itu memalsukan riwayat editorial. Tawarkan membetulkan yang memang terjadi di luar OJS.
- **Log aktivitas hanya bertambah.** Tidak ada tool untuk mengubah atau menghapus isinya, dan tidak akan dibuat. Untuk akreditasi, buat laporan riwayat (`bukti-akreditasi.md`). Tiap koreksi muncul di sana dengan tanggal lama, tanggal baru, nama pengubah, dan alasannya.
- Tanggal berkas diunggah, email terkirim, dan diskusi ditulis tidak bisa diubah.
- Statistik editorial, seperti hari sampai keputusan, dihitung dari tanggal yang baru.

`correct_date` dan `add_history_note` ada sejak MCP OJS 5.5.1.0, pada token yang dibuat sesudahnya. Sebelum itu, tuliskan tanggal aslinya di diskusi editor.
