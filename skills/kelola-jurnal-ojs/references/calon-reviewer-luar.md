# Mencari calon reviewer di luar OJS

`search_reviewers` hanya berisi orang yang sudah menjadi reviewer di jurnal ini. Pakai cara di bawah kalau tidak ada yang cocok, semuanya sibuk atau berkonflik, atau pengguna memang minta mencari di luar ("cari di OpenAlex", "cari orang baru").

## 1. Pilih kata kunci

Dari judul, abstrak, dan kata kunci naskah, susun 2 sampai 4 **topik umum**, masing-masing paling banyak 6 kata, dalam bahasa Inggris dan kalau perlu juga bahasa Indonesia.

- Naskahnya belum terbit dan bersifat rahasia. Jangan mengirim judul, abstrak, atau nama penulisnya ke situs mana pun, termasuk pencarian web.
- Pilih istilah yang khas bidangnya, seperti "research data management". Istilah metode atau yang serba umum, seperti "peer review" atau "survey", muncul di abstrak bidang apa saja.

## 2. Cari

```bash
python3 scripts/cari_calon_reviewer.py "research data management" "institutional repository" \
  --negara ID --penulis "NAMA PENULIS" --institusi-penulis "NAMA INSTITUSI"
```

- Isi `--penulis` dan `--institusi-penulis` dengan **semua** kontributor naskah, institusinya juga dalam bahasa Inggris ("University of Indonesia"), karena begitu OpenAlex mencatatnya. Keduanya hanya dicocokkan di komputer ini.
- Skrip memakai OpenAlex, dan Crossref kalau OpenAlex menolak. Kalau jatah tanpa key habis, minta pengguna membuat API key gratis di openalex.org dan menyimpannya sebagai `OPENALEX_API_KEY` di environment, bukan di chat.
- Hasil kurang cocok: ganti kata kunci atau hilangkan `--negara`, paling banyak dua atau tiga kali.
- Tanpa shell atau tanpa akses jaringan: pakai pencarian web dengan topik yang sama kalau ada, atau katakan bahwa pencarian luar tidak bisa dilakukan di aplikasi ini.

## 3. Nilai

Baca judul artikelnya dan buang yang bidangnya lain. Untuk yang tersisa, periksa:

- **Konflik:** `dilewati` sudah menyaring penulis sendiri, satu institusi, dan rekan menulis pada kurun itu. Yang tidak terlihat dari sini adalah pembimbing, satu proyek, atau hubungan pribadi.
- **Kepakaran:** beberapa artikel tentang topik itu lebih meyakinkan daripada satu. Mahasiswa yang baru punya satu artikel jarang cocok.
- **Orangnya benar:** nama yang sama bisa tercampur. Buka tautan artikel atau ORCID-nya.
- Cek juga dengan `search_users`, siapa tahu ia sudah punya akun di jurnal ini.

## 4. Usulkan, lalu tunggu

Ajukan 3 sampai 5 nama dengan institusi, alasan, satu atau dua artikel beserta tautannya, dan apa yang belum pasti. Orang-orang ini belum pernah dihubungi, jadi jangan membuat akun atau mengundang sebelum pengguna memilih.

**Email tidak ada di sumber ini.** Jangan menebak alamatnya dari nama atau domain kampus. Alamat penulis korespondensi biasanya tercantum di halaman pertama artikelnya; ambil dari sana, atau minta ke pengguna.

## 5. Setelah pengguna memilih

| Keadaan | Langkah |
|---|---|
| Belum dihubungi | `invite_user` sebagai reviewer. Setelah ia menerima, `assign_reviewer` |
| Pengguna sudah menghubunginya dan ia mau | `create_user` dengan `interests` dari topiknya, `assign_reviewer`, lalu `reviewer_respond_request` |
