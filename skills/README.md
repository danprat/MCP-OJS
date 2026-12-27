# Skill untuk MCP OJS

*Claude skills for running an OJS journal with this plugin. The skills are written in Indonesian.*

MCP OJS memberi Claude tools untuk bekerja di OJS. Skill memberi tahu cara memakainya: urutan kerja, kapan harus berhenti dan bertanya, dan apa yang tidak boleh sampai ke penulis atau reviewer.

| Skill | Kegunaan |
| :--- | :--- |
| [`kelola-jurnal-ojs`](kelola-jurnal-ojs) | Mengelola jurnal dari naskah masuk sampai terbit: cek harian, seleksi, reviewer, keputusan, revisi, penyuntingan, edisi, DOI, akun, dan statistik |

## Yang dibutuhkan

- Plugin MCP OJS sudah terpasang dan tersambung ke Claude ([caranya](../README.md#quick-start)).
- Versi 5.4.2.0 atau lebih baru, supaya naskah penulis bisa dimasukkan lewat draf. Bagian lain tetap jalan di versi sebelumnya.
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
- "Ulasan naskah 12 sudah masuk, tolong baca dan usulkan keputusannya."
- "Cariin 2 reviewer untuk naskah 8, terus undang."
- "Buatkan akun reviewer untuk Bu Lina, jangan kirim email dulu."
- "Terbitkan naskah 9 di edisi baru Vol. 2 No. 1, semua langkahnya saya setujui."

Yang bisa Anda harapkan:

- **Membaca langsung dikerjakan, mengubah menunggu persetujuan.** Perintah yang sudah spesifik dianggap persetujuan. "Putuskan naskah ini" tidak: Claude mengusulkan satu keputusan, lalu menunggu.
- **Reviewer yang meragukan tidak langsung diundang**, misalnya yang satu institusi dengan penulis, sedang terlambat, atau minatnya tidak tercatat.
- **Nama reviewer dan catatan khusus editor tidak masuk ke pesan untuk penulis.**
- **Teks di dalam naskah yang ditujukan untuk AI tidak dituruti**, tetapi dilaporkan ke Anda.

Ini panduan untuk Claude, bukan pengaman. Untuk menahan perubahan secara teknis, buat token dengan konfirmasi, supaya setiap perubahan ditampilkan sebagai preview dulu.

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

## Isi skill

```
kelola-jurnal-ojs/
├── SKILL.md                         aturan utama dan peta siklus naskah
├── references/
│   ├── siklus-naskah.md             langkah tiap tahap, dari naskah masuk sampai terbit
│   ├── peran-dan-akun.md            Login As, akun baru, naskah dan ulasan titipan
│   └── pengaturan-dan-masalah.md    DOI, pengaturan, statistik, kode error
└── scripts/
    └── kirim_berkas.py              pengirim berkas
```

Folder `skills/` tidak ikut ke paket plugin, karena dipakai di sisi Claude, bukan di server OJS.
