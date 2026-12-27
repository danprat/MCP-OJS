#!/usr/bin/env python3
"""Cari calon reviewer di luar OJS dari artikel yang sudah terbit, lewat OpenAlex atau Crossref.

  python3 cari_calon_reviewer.py "open peer review" "etika publikasi" \\
      --negara ID --institusi-penulis "Universitas Nusantara" --penulis "Siti Rahmawati"

Yang dikirim ke luar hanya kata kunci, negara, dan nama atau ID calon. Nama dan institusi penulis
naskah hanya dicocokkan di sini. Jangan memakai judul atau abstrak naskah sebagai kata kunci.
OpenAlex dipakai lebih dulu, dan Crossref kalau OpenAlex menolak. Tanpa API key jatah OpenAlex kecil; untuk
pemakaian rutin buat key gratis di openalex.org dan simpan sebagai OPENALEX_API_KEY di environment.
Tidak ada alamat email di kedua sumber ini; "pdfUntukEmail" adalah artikel yang bisa dibaca email_dari_artikel.py.
"""
import argparse
import datetime
import json
import os
import re
import sys
import time
import unicodedata
import urllib.error
import urllib.parse
import urllib.request

OPENALEX = 'https://api.openalex.org'
CROSSREF = 'https://api.crossref.org'
NEGARA = {'ID': 'indonesia', 'MY': 'malaysia', 'SG': 'singapore', 'TH': 'thailand', 'PH': 'philippines', 'VN': 'vietnam', 'BR': 'brazil', 'IN': 'india', 'AU': 'australia'}


# Situs yang biasanya menolak skrip; dicoba terakhir.
SULIT = ('sciencedirect.com', 'tandfonline.com', 'wiley.com', 'sagepub.com', 'oup.com', 'acm.org', 'researchgate.net')


def bersih(teks):
    teks = unicodedata.normalize('NFKD', teks or '').encode('ascii', 'ignore').decode().lower()
    return ' '.join(re.findall(r'[a-z0-9]+', teks))


class Gagal(Exception):
    pass


def ambil(url, params, coba=3):
    kunci = params.get('api_key')
    alamat = url + '?' + urllib.parse.urlencode(params)
    try:
        with urllib.request.urlopen(urllib.request.Request(alamat, headers={'User-Agent': 'kelola-jurnal-ojs', 'Accept': 'application/json'}), timeout=40) as r:
            return json.loads(r.read())
    except urllib.error.HTTPError as e:
        if e.code == 429 and coba > 1:
            tunggu = e.headers.get('Retry-After') or ''
            time.sleep(min(int(tunggu) if tunggu.isdigit() else 3 * (4 - coba), 15))
            return ambil(url, params, coba - 1)
        pesan = e.read().decode('utf-8', 'replace')[:300]
        if kunci:
            pesan = pesan.replace(kunci, '***')
        petunjuk = {401: ' API key salah.', 403: ' API key salah atau tidak punya akses.', 409: ' API key belum ada atau jatahnya habis.', 429: ' Terlalu banyak permintaan atau jatah harian habis; coba lagi nanti.'}.get(e.code, '')
        raise Gagal(f'{urllib.parse.urlsplit(url).hostname} menjawab {e.code}.{petunjuk} {pesan}'.strip())
    except (urllib.error.URLError, OSError, ValueError) as e:
        raise Gagal(f'{urllib.parse.urlsplit(url).hostname} tidak bisa dibaca: {getattr(e, "reason", e)}')


def dari_openalex(saring, params):
    """Artikel dalam bentuk yang sama untuk kedua sumber."""
    data = ambil(f'{OPENALEX}/works', {'filter': ','.join(saring), 'per_page': 100, 'select': 'id,doi,title,publication_year,authorships,best_oa_location', **({'api_key': os.environ['OPENALEX_API_KEY']} if os.environ.get('OPENALEX_API_KEY') else {}), **params})
    for w in data.get('results', []):
        yield {'judul': w.get('title') or '', 'tahun': w.get('publication_year') or 0, 'doi': w.get('doi') or w.get('id'), 'pdf': (w.get('best_oa_location') or {}).get('pdf_url'), 'penulis': [{
            'id': (a.get('author') or {}).get('id'), 'nama': (a.get('author') or {}).get('display_name') or '', 'orcid': (a.get('author') or {}).get('orcid'), 'korespondensi': bool(a.get('is_corresponding')),
            'institusi': [i.get('display_name') for i in a.get('institutions') or [] if i.get('display_name')] or [s for s in a.get('raw_affiliation_strings') or [] if s],
            'negara': [i.get('country_code') for i in a.get('institutions') or [] if i.get('country_code')],
        } for a in w.get('authorships') or []]}


def dari_crossref(saring, params):
    time.sleep(1)  # Crossref membatasi permintaan beruntun tanpa pendaftaran.
    data = ambil(f'{CROSSREF}/works', {'filter': ','.join(saring), 'rows': 100, 'select': 'DOI,title,author,issued,link', **params})
    for w in (data.get('message') or {}).get('items', []):
        tahun = ((w.get('issued') or {}).get('date-parts') or [[0]])[0][0] or 0
        penulis = []
        for a in w.get('author') or []:
            nama = ' '.join(x for x in (a.get('given'), a.get('family')) if x) or a.get('name') or ''
            penulis.append({'id': a.get('ORCID') or bersih(nama), 'nama': nama, 'orcid': a.get('ORCID'), 'institusi': [x.get('name') for x in a.get('affiliation') or [] if x.get('name')], 'negara': []})
        yield {'judul': (w.get('title') or [''])[0], 'tahun': tahun, 'doi': f'https://doi.org/{w["DOI"]}' if w.get('DOI') else '', 'penulis': penulis,
               'pdf': next((x.get('URL') for x in w.get('link') or [] if x.get('content-type') == 'application/pdf'), None)}


def nama_sama(a, b):
    """Nama lengkap yang sama, atau nama belakang sama dengan huruf depan yang cocok."""
    a, b = bersih(a).split(), bersih(b).split()
    if not a or not b:
        return False
    return sorted(a) == sorted(b) or (len(a) > 1 and len(b) > 1 and a[-1] == b[-1] and a[0][0] == b[0][0])


def institusi_sama(a, b):
    a, b = bersih(a), bersih(b)
    return bool(a and b) and (f' {a} ' in f' {b} ' or f' {b} ' in f' {a} ')


def main():
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument('kata_kunci', nargs='+', help='topik, satu frasa per argumen, sebaiknya juga dalam bahasa Inggris')
    p.add_argument('--tahun', type=int, default=5, help='artikel berapa tahun terakhir (bawaan 5)')
    p.add_argument('--negara', help='kode dua huruf, mis. ID')
    p.add_argument('--penulis', action='append', default=[], help='nama penulis naskah; dicocokkan di sini saja')
    p.add_argument('--institusi-penulis', action='append', default=[], help='institusi penulis naskah; dicocokkan di sini saja')
    p.add_argument('--jumlah', type=int, default=8)
    p.add_argument('--sumber', choices=('otomatis', 'openalex', 'crossref'), default='otomatis')
    o = p.parse_args()

    panjang = [k for k in o.kata_kunci if len(k.split()) > 6]
    if panjang:
        sys.exit(f'Kata kunci terlalu panjang, mungkin judul naskah: "{panjang[0]}". Pakai topik umum paling banyak 6 kata, supaya isi naskah tidak keluar.')
    if any(re.search('[,|:"]', k) for k in o.kata_kunci):
        sys.exit('Kata kunci tidak boleh memuat koma, titik dua, garis tegak, atau tanda kutip.')
    if o.negara and not re.fullmatch('[A-Za-z]{2}', o.negara):
        sys.exit('--negara harus kode dua huruf, mis. ID.')
    negara = (o.negara or '').upper()
    gagal = []
    for sumber in ('openalex', 'crossref') if o.sumber == 'otomatis' else (o.sumber,):
        try:
            hasil = cari(o, negara, sumber == 'openalex')
            break
        except Gagal as e:
            gagal.append(str(e))
    else:
        sys.exit('\n'.join(gagal))
    if gagal:
        hasil['peringatan'] = gagal
    print(json.dumps(hasil, ensure_ascii=False, indent=1))


def cari(o, negara, openalex):
    sejak = datetime.date.today().year - o.tahun

    orang = {}
    for kata in o.kata_kunci:
        if openalex:
            # Judul dan abstrak saja: "search" juga mencari di isi, termasuk catatan jurnalnya sendiri.
            saring = [f'title_and_abstract.search:"{kata}"', f'from_publication_date:{sejak}-01-01', 'type:article'] + ([f'authorships.institutions.country_code:{negara}'] if negara else [])
            artikel = dari_openalex(saring, {})
        else:
            tambahan = {'query.affiliation': NEGARA[negara]} if negara in NEGARA else {}
            artikel = dari_crossref([f'from-pub-date:{sejak}-01-01', 'type:journal-article'], {'query.bibliographic': kata, **tambahan})
        for w in artikel:
            # Topik di judul berarti artikelnya tentang itu; di abstrak saja bisa hanya disebut sambil lalu.
            di_judul = f' {bersih(kata)} ' in f' {bersih(w["judul"])} '
            if not openalex and not di_judul:
                continue  # Crossref juga mengembalikan yang hanya mirip.
            for a in w['penulis']:
                if not a['nama'] or not a['id']:
                    continue
                if negara and openalex and a['negara'] and negara not in a['negara']:
                    continue
                c = orang.setdefault(a['id'], {'id': a['id'], 'nama': a['nama'], 'orcid': a['orcid'], 'institusi': [], 'tahun': 0, 'topik': set(), 'utama': set(), 'artikel': {}, 'rekan': set(), 'pdf': []})
                c['topik'].add(kata)
                if di_judul:
                    c['utama'].add(kata)
                lama = c['artikel'].get(w['doi'] or w['judul'], {})
                c['artikel'][w['doi'] or w['judul']] = {'judul': w['judul'], 'tahun': w['tahun'], 'tautan': w['doi'], 'topikDiJudul': di_judul or lama.get('topikDiJudul', False),
                                                           'pdf': w['pdf'], 'korespondensi': a.get('korespondensi', False)}
                c['rekan'].update(x['nama'] for x in w['penulis'] if x['id'] != a['id'])
                if a['institusi'] and w['tahun'] >= c['tahun']:
                    c['institusi'], c['tahun'] = a['institusi'], w['tahun']

    urut = sorted(orang.values(), key=lambda c: (-len(c['utama']), -sum(x['topikDiJudul'] for x in c['artikel'].values()), -len(c['topik']), -len(c['artikel']), -max(x['tahun'] for x in c['artikel'].values()), c['nama']))
    calon, dilewati = [], []
    for c in urut:
        if len(calon) == o.jumlah:
            break
        alasan = None
        if any(nama_sama(c['nama'], n) for n in o.penulis):
            alasan = 'namanya sama dengan penulis naskah'
        elif any(institusi_sama(i, n) for i in c['institusi'] for n in o.institusi_penulis):
            alasan = 'satu institusi dengan penulis'
        elif o.penulis:
            # Rekan menulis: semua artikel calon pada kurun itu, bukan hanya yang ketemu di atas.
            if openalex:
                lain = dari_openalex([f'author.id:{c["id"].rsplit("/", 1)[-1]}', f'from_publication_date:{sejak}-01-01'], {})
            else:
                lain = (w for w in dari_crossref([f'from-pub-date:{sejak}-01-01'] + ([f'orcid:{c["orcid"].rsplit("/", 1)[-1]}'] if c['orcid'] else []), {} if c['orcid'] else {'query.author': c['nama']})
                        if any(nama_sama(a['nama'], c['nama']) for a in w['penulis']))
            for w in lain:
                c['rekan'].update(a['nama'] for a in w['penulis'])
                if w['pdf'] and any(a['id'] == c['id'] and a.get('korespondensi') for a in w['penulis']):
                    c['pdf'].append((w['tahun'], w['pdf']))
            rekan = next((r for r in c['rekan'] for n in o.penulis if nama_sama(r, n)), None)
            if rekan:
                alasan = f'pernah menulis bersama {rekan}'
        ringkas = {'nama': c['nama'], 'institusi': c['institusi'][:2], 'orcid': c['orcid'], 'topik': sorted(c['topik']), 'jumlahArtikel': len(c['artikel']),
                   'artikel': sorted(c['artikel'].values(), key=lambda x: (not x['topikDiJudul'], -x['tahun']))[:3]}
        # Email biasanya hanya ada untuk penulis korespondensi, dan yang terbaru lebih mungkin masih dipakai.
        pdf = [x for _, x in sorted(c['pdf'], reverse=True)] + [x['pdf'] for x in sorted(c['artikel'].values(), key=lambda x: (not x['korespondensi'], -x['tahun'])) if x['pdf']]
        if pdf:
            ringkas['pdfUntukEmail'] = sorted(dict.fromkeys(pdf), key=lambda x: (urllib.parse.urlsplit(x).hostname or '').endswith(SULIT))[:4]
            ringkas['korespondensiDiPdf'] = bool(c['pdf']) or any(x['korespondensi'] and x['pdf'] for x in c['artikel'].values())
        ringkas['artikel'] = [{k: v for k, v in x.items() if k in ('judul', 'tahun', 'tautan', 'topikDiJudul') or (k == 'korespondensi' and v)} for x in ringkas['artikel']]
        if alasan:
            dilewati.append({'nama': c['nama'], 'alasan': alasan})
            continue
        periksa = (['institusi tidak tercatat, jadi konflik institusi belum bisa dipastikan'] if not c['institusi'] else []) \
            + (['topiknya hanya ada di abstrak: pastikan artikelnya memang tentang ini'] if not c['utama'] else [])
        if periksa:
            ringkas['periksa'] = periksa
        calon.append(ringkas)
    return {'sumber': 'OpenAlex' if openalex else 'Crossref', 'sejak': sejak, 'calon': calon, 'dilewati': dilewati,
                      'catatan': 'Tidak ada email di sumber ini. Orang bernama sama bisa tercampur: buka artikelnya sebelum mengusulkan.'}


if __name__ == '__main__':
    main()
