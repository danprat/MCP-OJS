#!/usr/bin/env python3
"""Kirim berkas ke OJS lewat MCP tanpa menyalin isinya ke percakapan.

  OJS_MCP_URL=https://jurnal.example.org/index.php/index/api/v1/mcp OJS_MCP_TOKEN=... \\
  python3 kirim_berkas.py <tool> <berkas> --arg journal=JURNAL --arg submissionId=12 [--arg k=v ...] [--confirm]

Tool: create_galley, update_galley (ganti berkas), upload_submission_file, author_upload_submission_file (draf), author_upload_revision,
reviewer_upload_attachment.
Tanpa --confirm tidak ada yang berubah: hasilnya preview, atau penolakan kalau tokennya tanpa konfirmasi.
Token hanya dibaca dari environment, supaya tidak tercatat di riwayat perintah.
"""
import argparse
import base64
import http.client
import json
import os
import socket
import sys
import urllib.error
import urllib.request

TOOLS = ('create_galley', 'update_galley', 'upload_submission_file', 'author_upload_submission_file', 'author_upload_revision', 'reviewer_upload_attachment')


class NoRedirect(urllib.request.HTTPRedirectHandler):
    """urllib meneruskan header Authorization ke alamat tujuan redirect, juga kalau host-nya lain."""

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        sys.exit(f'OJS mengalihkan ke {newurl.split("?")[0]}. Berhenti supaya token tidak terkirim ke sana. '
                 'Belum ada yang berubah. Betulkan OJS_MCP_URL (sering karena http/https atau www).')


def call(url, token, method, params=None, writes=False):
    """Hasil (result) dari satu panggilan MCP; berhenti dengan pesan yang jelas kalau gagal."""
    body = {'jsonrpc': '2.0', 'id': 1, 'method': method, 'params': params or {}}
    request = urllib.request.Request(url, data=json.dumps(body).encode(), method='POST', headers={
        'Content-Type': 'application/json', 'Accept': 'application/json, text/event-stream', 'Authorization': f'Bearer {token}'})
    unsure = ' Berkas mungkin sudah masuk: periksa di OJS sebelum mengulang.' if writes else ' Belum ada yang berubah.'
    try:
        with urllib.request.build_opener(NoRedirect).open(request, timeout=120) as r:
            text = r.read().decode('utf-8', 'replace')
            stream = 'text/event-stream' in (r.headers.get('Content-Type') or '')
    except urllib.error.HTTPError as e:
        hint = {401: ' Token salah, dicabut, atau kedaluwarsa.', 413: ' Berkas melebihi batas server web.'}.get(e.code, '')
        sys.exit(f'HTTP {e.code}.{hint} {e.read().decode("utf-8", "replace")[:300]}' + (unsure if e.code >= 500 else ''))
    except (urllib.error.URLError, http.client.HTTPException, OSError) as e:
        refused = isinstance(getattr(e, 'reason', None), (ConnectionRefusedError, socket.gaierror))
        sys.exit(f'Koneksi ke OJS gagal ({getattr(e, "reason", None) or e}).' + (' Belum ada yang berubah.' if refused else unsure))
    try:
        if stream:
            events = [json.loads(line[5:]) for line in text.splitlines() if line.startswith('data:')]
            answer = next(e for e in reversed(events) if 'id' in e)
        else:
            answer = json.loads(text)
        if 'error' in answer:
            sys.exit(f'OJS menolak permintaan: {json.dumps(answer["error"], ensure_ascii=False)}')
        return answer['result']
    except (ValueError, KeyError, TypeError, StopIteration):
        sys.exit(f'Jawaban bukan dari server MCP; periksa OJS_MCP_URL.{unsure} Awal jawaban: {text[:120]!r}')


def needs_confirm(url, token, name):
    """Parameter "confirm" selalu ada; hanya deskripsi tool yang membedakan. Ragu berarti dianggap tanpa preview."""
    tools = call(url, token, 'tools/list').get('tools', [])
    tool = next((t for t in tools if t['name'] == name), None)
    if tool is None:
        sys.exit(f'Token ini tidak punya tool {name}. Buat token baru dengan tool itu di Settings > MCP OJS.')
    return 'first call returns a preview' in tool.get('description', '')


def main():
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument('tool', choices=TOOLS)
    p.add_argument('berkas')
    p.add_argument('--arg', action='append', default=[], metavar='K=V', help='argumen tool, mis. submissionId=12')
    p.add_argument('--nama', help='nama berkas di OJS (bawaan: nama aslinya)')
    p.add_argument('--confirm', action='store_true', help='jalankan; tanpa ini hanya preview')
    o = p.parse_args()

    url, token = os.environ.get('OJS_MCP_URL'), os.environ.get('OJS_MCP_TOKEN')
    if not url or not token:
        sys.exit('OJS_MCP_URL dan OJS_MCP_TOKEN belum diatur di environment.')

    args = {}
    for item in o.arg:
        key, sep, value = item.partition('=')
        if not sep:
            sys.exit(f'--arg harus berbentuk K=V: {item}')
        if key.endswith('Id'):
            if not value.isdigit():
                sys.exit(f'{key} harus berupa angka: {value}')
            args[key] = int(value)
        else:
            args[key] = {'true': True, 'false': False}.get(value, value)
    try:
        with open(o.berkas, 'rb') as f:
            content = f.read()
    except OSError as e:
        sys.exit(f'Berkas tidak bisa dibaca: {o.berkas} ({e.strerror})')
    if not content:
        sys.exit(f'Berkas kosong: {o.berkas}')
    args['contentBase64'] = base64.b64encode(content).decode()
    args['fileName'] = o.nama or os.path.basename(o.berkas)

    # Selalu diperiksa: sekaligus memastikan alamat, token, dan tool-nya benar sebelum mengirim berkas.
    preview = needs_confirm(url, token, o.tool)
    if not o.confirm and not preview:
        sys.exit('Token ini tanpa konfirmasi, jadi tidak ada preview. Belum ada yang dikirim. '
                 'Pastikan berkas dan naskahnya benar, lalu ulangi dengan --confirm.')
    if o.confirm:
        args['confirm'] = True

    result = call(url, token, 'tools/call', {'name': o.tool, 'arguments': args}, writes=o.confirm)
    data = result.get('structuredContent') or {}
    print(json.dumps(data, ensure_ascii=False, indent=1))
    if result.get('isError'):
        sys.exit(1)
    if data.get('preview'):
        print('PREVIEW: belum ada yang berubah. Tambahkan --confirm untuk menjalankan.', file=sys.stderr)
    elif data.get('applied') is not True:
        sys.exit('OJS tidak menyatakan berkas tersimpan. Periksa di OJS sebelum mengulang.')


if __name__ == '__main__':
    main()
