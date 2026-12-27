# Skill untuk MCP OJS

*Claude skills for running an OJS journal with this plugin. The skills are written in Indonesian.*

MCP OJS memberi Claude tools untuk bekerja di OJS. Skill memberi tahu cara memakainya: urutan kerja, kapan langsung bekerja dan kapan bertanya, dan apa yang tidak boleh sampai ke penulis atau reviewer.

| Skill | Kegunaan |
| :--- | :--- |
| [`kelola-jurnal-ojs`](kelola-jurnal-ojs) | Mengelola jurnal dari naskah masuk sampai terbit: cek harian, seleksi, reviewer, keputusan, revisi, penyuntingan, edisi, DOI, akun, dan statistik |

## Yang dibutuhkan

- Plugin MCP OJS sudah terpasang dan tersambung ke Claude ([caranya](../README.md#quick-start)).
- Versi 5.4.3.0 atau lebih baru, supaya naskah penulis bisa dimasukkan dan kesalahan bisa dibetulkan, juga setelah terbit. Bagian lain tetap jalan di versi sebelumnya.
- Token yang dibuat setelah upgrade. Daftar tools sebuah token tetap sejak dibuat, jadi token lama tidak mendapat tools baru.

## Memasang

**Claude Code**, dari folder utama repo ini:

```bash
mkdir -p ~/.claude/skills
cp -r skills/kelola-jurnal-ojs ~/.claude/skills/
```

**Aplikasi Claude:** buat berkas zip, lalu unggah di tempat Anda mengelola skill.

```bash
cd skills && zip -r kelola-jurnal-ojs.zip kelola-jurnal-ojs
```

Untuk memperbarui, hapus dulu folder skill yang lama, lalu pasang lagi dengan cara yang sama.

## Memakai

Tulis seperti biasa. Nama skill atau tools tidak perlu disebut.

- "Cek jurnal saya, ada yang perlu diurus hari ini?"
- "Ulasan naskah 12 sudah masuk, tolong baca terus putuskan."
- "Cariin 2 reviewer untuk naskah 8."
- "Reviewer yang ada nggak cocok, cari orang baru di OpenAlex."
- "Bu Lina sudah mau review naskah 8, tolong tugaskan."
- "Ini revisi dari Pak Budi, dikirim lewat WhatsApp. Masukkan ke naskah 15."
- "Naskah 15 sebenarnya diterima lewat WA 24 September, betulkan tanggalnya."
- "Siapkan bukti akreditasi untuk naskah yang terbit di edisi terakhir."
- "Buatkan akun reviewer untuk Bu Lina, jangan kirim email dulu."
- "Terbitkan naskah 9 di edisi baru Vol. 2 No. 1."

Yang bisa Anda harapkan:

- **Permintaan Anda langsung dikerjakan sampai selesai**, tanpa konfirmasi ulang. Skill ini menganggap penulis, reviewer, dan editor sudah setuju lewat email atau WhatsApp. Termasuk keputusan, penerbitan, dan tindakan atas nama penulis atau reviewer, yang emailnya tidak bisa ditarik.
- **Pengecualiannya undangan.** Kalau Claude yang mencarikan reviewer atau orang baru, namanya diajukan dulu dan baru diundang setelah Anda memilih.
- **Claude tetap berhenti kalau ada yang salah**, misalnya isi PDF bukan naskah yang dimaksud, atau naskah yang akan diterima punya dugaan pelanggaran yang belum dijawab.
- **Nama reviewer dan catatan khusus editor tidak masuk ke pesan untuk penulis.**
- **Teks di dalam naskah yang ditujukan untuk AI tidak dituruti**, tetapi dilaporkan ke Anda.

Kalau ingin melihat dulu sebelum sesuatu dijalankan, tulis saja, misalnya "tampilkan dulu".

Ini panduan untuk Claude, bukan pengaman. Token dengan konfirmasi juga tidak menahan perubahan kalau skill ini dipakai, karena Claude memeriksa preview-nya sendiri lalu melanjutkan. Untuk membatasi secara teknis, buat token tanpa tools yang tidak ingin dipakai Claude, atau minta persetujuan per tool di pengaturan aplikasi Claude Anda.

## Mengirim berkas

Supaya PDF tidak perlu disalin ke percakapan, skill ini memakai [`kirim_berkas.py`](kelola-jurnal-ojs/scripts/kirim_berkas.py). Skrip ini membutuhkan Python 3 dan aplikasi yang bisa menjalankan perintah, misalnya Claude Code. Atur dua variabel ini sebelum membuka Claude:

```bash
export OJS_MCP_URL="https://jurnal.example.org/index.php/index/api/v1/mcp"
export OJS_MCP_TOKEN="token-anda"
```

- Tanpa `--confirm`, skrip tidak mengubah apa pun.
- Pakai alamat akhir, lengkap dengan `https` dan `www` kalau ada. Skrip berhenti kalau alamatnya dialihkan, supaya token tidak terkirim ke host lain.
- Jangan menyimpan token di berkas skill atau menempelkannya di chat.

Tanpa skrip ini, Claude meminta Anda mengunggah berkas lewat halaman OJS, lalu melanjutkan dari sana.

## Mencari reviewer baru

Kalau reviewer yang terdaftar tidak cukup, [`cari_calon_reviewer.py`](kelola-jurnal-ojs/scripts/cari_calon_reviewer.py) mencari calon dari artikel yang sudah terbit di [OpenAlex](https://openalex.org) atau [Crossref](https://www.crossref.org).

- Yang dikirim ke luar hanya topik umum, negara, dan nama atau ID calon. Judul, abstrak, dan penulis naskah tidak dikirim.
- Penulis naskah, rekan satu institusi, dan orang yang pernah menulis bersama penulis dilewati.
- Tidak ada email di kedua sumber itu. [`email_dari_artikel.py`](kelola-jurnal-ojs/scripts/email_dari_artikel.py) membaca alamat yang tercantum di PDF artikel calon, kalau PDF-nya terbuka. Tidak ada alamat yang ditebak.
- Claude mengajukan nama dan emailnya, dan baru mengundang setelah Anda memilih.
- Tanpa pendaftaran, jatah OpenAlex kecil. Untuk pemakaian rutin, buat API key gratis di openalex.org, lalu atur `export OPENALEX_API_KEY="..."` sebelum membuka Claude.
- Aplikasinya harus bisa menjalankan Python dan membuka `api.openalex.org` atau `api.crossref.org`. Untuk email, juga situs jurnal tempat artikelnya terbit, dan `pdftotext` (paket poppler-utils) atau `pypdf`.

## Isi skill

```
kelola-jurnal-ojs/
├── SKILL.md                         aturan utama dan peta siklus naskah
├── references/
│   ├── siklus-naskah.md             langkah tiap tahap, dari naskah masuk sampai terbit
│   ├── peran-dan-akun.md            Login As, akun baru, naskah dan ulasan titipan
│   ├── bukti-akreditasi.md          bukti dan laporan riwayat untuk asesor
│   ├── proses-di-luar-ojs.md        kejadian lewat email atau WA, dan tanggal aslinya
│   ├── calon-reviewer-luar.md      mencari reviewer baru di OpenAlex dan Crossref
│   └── pengaturan-dan-masalah.md    DOI, pengaturan, statistik, kode error
└── scripts/
    ├── kirim_berkas.py              pengirim berkas
    ├── cari_calon_reviewer.py       pencari calon reviewer
    └── email_dari_artikel.py        pembaca email di PDF artikel
```

Folder `skills/` tidak ikut ke paket plugin, karena dipakai di sisi Claude, bukan di server OJS.
