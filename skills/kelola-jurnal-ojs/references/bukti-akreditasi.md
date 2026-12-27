# Menyiapkan bukti proses untuk akreditasi

Asesor menilai bukti bahwa naskah benar-benar ditelaah: ulasan yang substantif, siapa yang menelaah, dan urutan prosesnya. Yang dibutuhkan adalah catatan yang lengkap dan bisa ditelusuri, bukan riwayat yang tampak rapi. Kalau pengguna minta "siapkan bukti akreditasi" atau "riwayat naskah", kerjakan langkah di bawah. Tujuannya menunjukkan apa yang **benar-benar** terjadi, termasuk yang berlangsung di luar OJS.

## 1. Kumpulkan, tanpa mengubah apa pun

Untuk tiap naskah yang diminta (atau semua yang terbit di periode itu: `list_submissions` dengan `view`, `status`, dan `issueIds`):

| Tool | Yang diambil |
|---|---|
| `get_submission_workflow` | keputusan beserta tanggalnya, putaran review, tahap sekarang |
| `list_reviews` | tiap reviewer: tanggal ditugaskan, menjawab, selesai, rekomendasi |
| `get_review` | isi ulasan: apakah komentarnya substantif atau hanya soal tata letak |
| `list_submission_files` | naskah, revisi, dan berkas ulasan |
| `get_submission_history` | log aktivitas, termasuk catatan koreksi tanggal dan catatan lain |

## 2. Periksa kelengkapan, per naskah

| Pemeriksaan | Kalau belum |
|---|---|
| Ada paling sedikit 2 ulasan yang selesai (atau jumlah yang diminta jurnal) | Sebutkan kurangnya; jangan menambah yang tidak ada |
| Tiap ulasan punya isi, bukan hanya rekomendasi | Minta isi aslinya dari pengguna atau reviewer |
| Ada keputusan, dengan tanggal, setelah ulasan | Kalau keputusan diambil di luar OJS, minta tanggal dan buktinya |
| Revisi penulis ada, dan ditanggapi sebelum diterima | Tampilkan; jangan menyimpulkan sendiri |
| Urutan tanggal masuk akal: diterima, dikirim ke reviewer, menjawab, selesai, keputusan | Selisih yang aneh ditanyakan ke pengguna |
| Kejadian di luar OJS punya tanggal asli, jalur, dan keterangan | Lihat bagian 3 |

Laporkan juga yang **ganjil**: ulasan seluruhnya satu kalimat, keputusan sebelum ulasan, atau reviewer satu institusi dengan penulis. Asesor melihatnya juga, dan lebih baik pengelola yang tahu lebih dulu.

## 3. Kejadian di luar OJS

Untuk yang berlangsung lewat email atau WhatsApp:

1. **Tanggal asli** dibetulkan dengan `correct_date`, dan kejadian tanpa tempat di OJS dicatat dengan `add_history_note`. Lihat `proses-di-luar-ojs.md`. Syaratnya tanggal yang sebenarnya, dengan alasan dari pengguna.
2. **Isi** ulasan dimasukkan dengan `reviewer_submit_review`, dengan kata-kata reviewer apa adanya.
3. **Bukti asli** (ekspor chat, email) disimpan oleh jurnal di arsipnya sendiri, dan ditunjuk dari catatan: `add_history_note` dengan isi seperti "Ulasan reviewer 1 diterima lewat WhatsApp 15 Oktober; ekspor chat tersimpan di arsip jurnal, folder Bukti/2026/naskah-7". Tanyakan lokasinya ke pengguna; jangan mengarang.
4. Untuk ulasan yang sedang dimasukkan, lampirkan bukti aslinya dulu dengan `reviewer_upload_attachment` (`viewable: false`, supaya hanya editor yang melihat), **sebelum** `reviewer_submit_review`. Setelah ulasan terkirim, lampiran tidak bisa ditambah. Isi dan nama berkas tidak boleh memuat nama reviewer kalau terlihat penulis.

Jangan mengunggah bukti ke tahap editorial lain (`final`, `production_ready`): berkas di sana ikut ke penyuntingan dan produksi.

## 4. Laporan riwayat

Buat satu laporan per naskah, atau satu tabel untuk semua naskah, yang bisa pengguna lampirkan. Bagian yang terjadi di luar OJS ditandai terbuka, dengan tanggal dimasukkan ke OJS di kolom sendiri:

```
Naskah #7 "Judul" (penulis tidak disebut kalau laporan untuk reviewer)

| Kejadian | Tanggal kejadian | Lewat | Dimasukkan ke OJS | Keterangan |
|---|---|---|---|---|
| Naskah diterima | 24 Sep 2026 | Email | 27 Des 2026 | koreksi tercatat di log |
| Dikirim ke reviewer | 1 Okt 2026 | WhatsApp | 27 Des 2026 | |
| Ulasan reviewer 1 | 15 Okt 2026 | WhatsApp | 27 Des 2026 | rekomendasi: revisi |
| Keputusan | 22 Okt 2026 | OJS | 22 Okt 2026 | revisi |

Kelengkapan: 2 ulasan, keduanya berisi; keputusan sesudah ulasan.
Yang perlu diperhatikan: (kalau ada)
Bukti asli: lokasi arsip jurnal.
```

- **Kolom "Dimasukkan ke OJS" selalu diisi** dari log aktivitas. Itu yang membuat laporannya bisa dipercaya: selisih antara kejadian dan pencatatan terlihat dan ada penjelasannya.
- **Nama reviewer** tidak ditulis di laporan yang bisa dibaca penulis. Untuk asesor, ikuti kebijakan jurnal; tanyakan kalau belum jelas.
- Isi laporan hanya yang ada di OJS atau yang diberikan pengguna. Yang tidak ada ditulis "belum ada", bukan diisi perkiraan.
- Kolom yang kosong atau naskah yang kurang dilaporkan apa adanya; pengguna yang memutuskan langkah berikutnya.

## Yang tidak dilakukan

- **Mengubah atau menghapus isi log aktivitas.** Tidak ada tool-nya, dan tidak dibuat: log itu yang membuat seluruh riwayat bisa dipercaya. Kalau pengguna memintanya, jelaskan bahwa tanggal asli sudah bisa dicatat di data naskah dan log menjelaskan bedanya, lalu tawarkan laporan di atas.
- **Membuat tanggal, ulasan, atau keterangan yang tidak ada.** Kalau prosesnya memang belum ditelaah, katakan, dan tawarkan menjalankan prosesnya sekarang.
- **Menggeser tanggal supaya proses tampak lebih lama atau lebih rapi.**
