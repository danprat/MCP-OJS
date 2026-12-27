#!/usr/bin/env python3
"""Correcting mistakes over HTTP: files and drafts, contributors, galleys before and after publication,
issues, and the reviewer's name in a file name. Run from the OJS root, after tools/dev/seed.php:

    OJS_BASE=http://localhost/index.php python3 plugins/generic/mcpOjs/tests/ci/corrections_test.py

OJS_PHP is the command of PHP (e.g. "docker exec -w /var/www/html ojs php").
"""
import base64
import json
import os
import re
import subprocess
import sys
import time
import urllib.request

BASE = os.environ.get('OJS_BASE', 'http://localhost/index.php').rstrip('/')
PHP = os.environ.get('OJS_PHP', 'php').split()
J = 'journala'
fails = passed = 0


def token(*flags):
    out = subprocess.run([*PHP, 'plugins/generic/mcpOjs/tests/ci/setup.php', 'credential', 'manager', 'CI corrections', J, 'all', *flags], capture_output=True, text=True)
    lines = [l for l in out.stdout.splitlines() if l.startswith('{')]
    if out.returncode != 0 or not lines:
        raise SystemExit(f'setup.php failed\n{out.stdout}\n{out.stderr}')
    return json.loads(lines[-1])['token']


T = token('noconfirm', 'impersonate')
C = token('impersonate')


def call(name, who=None, credential=None, **args):
    body = {'jsonrpc': '2.0', 'id': 1, 'method': 'tools/call', 'params': {'name': name, 'arguments': {'journal': J, **({'actAs': who} if who else {}), **args}}}
    req = urllib.request.Request(f'{BASE}/index/api/v1/mcp', json.dumps(body).encode(),
                                 {'Content-Type': 'application/json', 'Accept': 'application/json', 'Authorization': 'Bearer ' + (credential or T)})
    with urllib.request.urlopen(req, timeout=60) as r:
        return json.loads(r.read())['result']


def do(name, who=None, **args):
    r = call(name, who, **args)
    if r['isError']:
        raise SystemExit(f'{name} failed: {r["structuredContent"]}')
    return r['structuredContent']


def check(label, cond, detail=''):
    global fails, passed
    passed += bool(cond)
    fails += not cond
    print(('ok   ' if cond else 'FAIL ') + label + ('' if cond else f'\n     -> {str(detail)[:600]}'))


def refused(error, name, who=None, **args):
    r = call(name, who, **args)
    check(f'{name} is refused: {error}', r['isError'] and r['structuredContent'].get('error') == error, r['structuredContent'])


def preview(name, **args):
    r = call(name, credential=C, **args)['structuredContent']
    check(f'{name} shows a preview first', r.get('preview') is True and r.get('applied') is False, r)


b64 = lambda text: base64.b64encode(text.encode()).decode()
journal = do('get_journal')
article = {'sectionId': journal['sections'][0]['sectionId'], 'title': {'en': 'Corrections test'}, 'abstract': {'en': '<p>Corrections.</p>'}}
files = lambda s: {f['name']: f['fileId'] for f in do('list_submission_files', submissionId=s)['files']}

# Drafts
sid = do('author_create_submission', 'author', submit=False, files=[{'fileName': 'wrong.txt', 'contentBase64': b64('Wrong.')}], **article)['submissionId']
do('author_upload_submission_file', 'author', submissionId=sid, fileName='right.txt', contentBase64=b64('Right.'))
wrong = files(sid)['wrong.txt']
preview('delete_submission_file', submissionId=sid, fileId=wrong)
refused('role_required', 'delete_submission_file', 'author', submissionId=sid, fileId=wrong)
do('delete_submission_file', submissionId=sid, fileId=wrong)
check('the wrong file is out of the draft', list(files(sid)) == ['right.txt'], files(sid))
do('author_submit_submission', 'author', submissionId=sid)
refused('already_submitted', 'delete_draft_submission', submissionId=sid)
draft = do('author_create_submission', 'author', submit=False, **article)['submissionId']
refused('not_found', 'delete_submission_file', submissionId=draft, fileId=files(sid)['right.txt'])
preview('delete_draft_submission', submissionId=draft)
do('delete_draft_submission', submissionId=draft)
refused('not_found', 'get_submission', submissionId=draft)

# Contributors
people = lambda publication=None: do('get_submission', submissionId=sid, **({'publicationId': publication} if publication else {}))['publication']['authors']
names = lambda: [a['fullName'] for a in people()]
first = people()[0]
ani = {'submissionId': sid, 'givenName': {'en': 'Ani'}, 'familyName': {'en': 'Hartati'}, 'email': 'ani@example.org'}
preview('add_contributor', **ani)
check('the preview adds nobody', names() == [first['fullName']], names())
added = do('add_contributor', affiliations=[{'en': 'Universitas Satu'}], **ani)
last = people()[-1]
check('the co-author comes last, with the affiliation and no made-up country', last['fullName'] == 'Ani Hartati' and last.get('affiliation') == 'Universitas Satu' and not last.get('country') and not last['primaryContact'], last)
refused('already_contributor', 'add_contributor', **ani)
refused('invalid_contributor', 'add_contributor', **{**ani, 'email': 'x@example.org', 'country': 'Indonesia'})
do('add_contributor', submissionId=sid, givenName={'en': 'Budi'}, email='budi@example.org', position=1)
check('position places the new one', names() == ['Budi', first['fullName'], 'Ani Hartati'], names())
do('update_contributor', submissionId=sid, contributorId=added['contributorId'], position=1, primaryContact=True)
check('and moves one there is', names() == ['Ani Hartati', 'Budi', first['fullName']] and people()[0]['primaryContact'], people())
refused('primary_contact', 'remove_contributor', submissionId=sid, contributorId=added['contributorId'])
budi = next(a['contributorId'] for a in people() if a['fullName'] == 'Budi')
do('remove_contributor', submissionId=sid, contributorId=budi)
check('the removed one is gone, the order stays', names() == ['Ani Hartati', first['fullName']], names())

# The reviewer's name in a file name
do('record_decision', submissionId=sid, decision='send_to_review')
reviewer = next(u for u in do('search_reviewers', search='reviewer')['items'] if u['username'] == 'reviewer')
family = reviewer['fullName'].split()[-1]
review = do('assign_reviewer', submissionId=sid, reviewerId=reviewer['userId'], reviewMethod='double_anonymous', sendEmail=False)['reviewAssignmentId']
do('reviewer_respond_request', 'reviewer', reviewAssignmentId=review, decision='accept')
note = {'reviewAssignmentId': review, 'contentBase64': b64('Notes.')}
for name in (f'notes-{family.lower()}.txt', f'Review {reviewer["fullName"]}.txt', reviewer['fullName'].replace(' ', '') + '1.txt'):
    refused('reviewer_name_in_file_name', 'reviewer_upload_attachment', 'reviewer', fileName=name, **note)
check('the same name goes to the editor only', do('reviewer_upload_attachment', 'reviewer', fileName=f'notes-{family.lower()}.txt', viewable=False, **note)['applied'])
check('a neutral name is fine', do('reviewer_upload_attachment', 'reviewer', fileName='review-notes.txt', **note)['applied'])

# Galleys and issues
do('record_decision', submissionId=sid, decision='accept')
do('record_decision', submissionId=sid, decision='send_to_production')
galleys = lambda publication=None: do('get_submission', submissionId=sid, **({'publicationId': publication} if publication else {}))['publication']['galleys']
do('create_galley', submissionId=sid, label='PDF', fileName='first.pdf', contentBase64=b64('%PDF-1.4 first'))
do('create_galley', submissionId=sid, label='EXTRA', fileName='extra.pdf', contentBase64=b64('%PDF-1.4 extra'))
extra = next(g['galleyId'] for g in galleys() if g['label'] == 'EXTRA')
preview('delete_galley', submissionId=sid, galleyId=extra)
refused('galley_file', 'delete_submission_file', submissionId=sid, fileId=files(sid)['extra.pdf'])
do('delete_galley', submissionId=sid, galleyId=extra)
check('the extra galley and its file are gone', [g['label'] for g in galleys()] == ['PDF'] and 'extra.pdf' not in files(sid), galleys())

issue = do('create_issue', volume=94, number='2', year=2026)['issueId']
preview('update_issue', issueId=issue, volume=93)
check('the volume is corrected, the rest stays', '93' in (r := do('update_issue', issueId=issue, volume=93))['identification'] and '2' in r['identification'] and '94' not in r['identification'], r)
do('update_issue', issueId=issue, title={'en': 'Special issue'})
check('a title given for the first time shows', 'Special issue' in do('get_issue', issueId=issue)['identification'], do('get_issue', issueId=issue))
empty = do('create_issue', volume=95, year=2026)['issueId']
preview('delete_issue', issueId=empty)
do('delete_issue', issueId=empty)
refused('not_found', 'get_issue', issueId=empty)
do('publish_publication', submissionId=sid, issueId=issue)
refused('issue_not_empty', 'delete_issue', issueId=issue)
do('publish_issue', issueId=issue)
refused('published', 'delete_issue', issueId=issue)

# A wrong PDF found after publication
version = do('get_submission', submissionId=sid)['publication']['publicationId']
pdf = galleys()[0]['galleyId']
new_file = {'fileName': 'second.pdf', 'contentBase64': b64('%PDF-1.4 second')}
copy = do('create_publication_version', submissionId=sid)['publicationId']
new_pdf = galleys(copy)[0]['galleyId']
preview('update_galley', submissionId=sid, galleyId=new_pdf, **new_file)
do('update_galley', submissionId=sid, galleyId=new_pdf, **new_file)
do('publish_publication', submissionId=sid, publicationId=copy)


def public(path):  # As a reader
    with urllib.request.urlopen(f'{BASE}/{J}/en/article/{path}', timeout=60) as r:
        return r.read()


def readers_see():
    return re.findall(r'obj_galley_link[^>]*?href="([^"]+)"', public(f'view/{sid}').decode())


links = readers_see()
check('readers see one PDF', len(links) == 1, links)
check('with the new file', public(f'download/{sid}/{new_pdf}') == b'%PDF-1.4 second')
check('the first version keeps its own', public(f'download/{sid}/version/{version}/{pdf}') == b'%PDF-1.4 first')

# Or in the published version itself, for a file that was never right
r = call('update_galley', credential=C, submissionId=sid, galleyId=new_pdf, fileName='third.pdf', contentBase64=b64('%PDF-1.4 third'))['structuredContent']
check('the preview warns that readers see it at once', r.get('preview') is True and 'readers' in r['plan'].get('warning', '') and public(f'download/{sid}/{new_pdf}') == b'%PDF-1.4 second', r)
do('update_galley', submissionId=sid, galleyId=new_pdf, fileName='third.pdf', contentBase64=b64('%PDF-1.4 third'))
check('the published file is replaced, still one link', public(f'download/{sid}/{new_pdf}') == b'%PDF-1.4 third' and len(readers_see()) == 1, readers_see())
check('and the first version is untouched', public(f'download/{sid}/version/{version}/{pdf}') == b'%PDF-1.4 first')

# Metadata and contributors of the published version
future = do('create_issue', volume=96, year=2026)['issueId']
refused('issue_not_published', 'update_publication_metadata', submissionId=sid, issueId=future)
do('delete_issue', issueId=future)
r = call('update_publication_metadata', credential=C, submissionId=sid, title={'en': 'Corrected title'})['structuredContent']
check('the preview of the metadata warns too', r.get('preview') is True and 'readers' in r['plan'].get('warning', ''), r)
do('update_publication_metadata', submissionId=sid, title={'en': 'Corrected title'}, pages='1-9')
do('add_contributor', submissionId=sid, givenName={'en': 'Citra'}, familyName={'en': 'Terbit'}, email='citra@example.org', affiliations=[{'en': 'Universitas Dua'}])
page = public(f'view/{sid}').decode()
check('readers see the title, the new author and the institution', all(t in page for t in ('Corrected title', 'Citra Terbit', 'Universitas Dua')))

# A DOI already deposited needs a new deposit after each of these
settings = do('get_journal_settings', keys=['enableDois', 'doiPrefix'])
do('update_journal_settings', enableDois=True, doiPrefix='10.12345')
do('assign_dois', submissionIds=[sid])
doi = lambda: next(i['publication']['status'] for i in do('list_dois', submissionIds=[sid])['items'])
citra = next(a['contributorId'] for a in people() if a['fullName'] == 'Citra Terbit')
for name, args in (('update_publication_metadata', {'pages': '1-10'}), ('update_contributor', {'contributorId': citra, 'country': 'ID'}),
                   ('add_contributor', {'givenName': {'en': 'Dodi'}, 'email': 'dodi@example.org'}), ('remove_contributor', {'contributorId': citra})):
    do('mark_dois', submissionIds=[sid], status='registered')
    do(name, submissionId=sid, **args)
    check(f'{name} makes the DOI stale', doi() == 'stale', doi())
do('mark_dois', submissionIds=[sid], status='registered')
do('update_galley', submissionId=sid, galleyId=new_pdf, label='Full text')
check('a galley does not: the DOI says nothing of it', doi() == 'registered', doi())
do('update_journal_settings', enableDois=bool(settings.get('enableDois')), doiPrefix=settings.get('doiPrefix') or '10.12345')

r = call('author_update_metadata', 'author', submissionId=sid, title={'en': 'By the author'})
check('an author still cannot change a published article', r['isError'] and 'By the author' not in public(f'view/{sid}').decode(), r['structuredContent'])

# Dates of work done outside OJS
# With credentials of its own: each one has 120 calls a minute.
T = token('noconfirm', 'impersonate')
C = token('impersonate')
year = int(do('get_submission', submissionId=sid)['dateSubmitted'][:4]) - 1
late = do('author_create_submission', 'author', submit=True, files=[{'fileName': 'm.txt', 'contentBase64': b64('x')}], **article)['submissionId']
do('record_decision', submissionId=late, decision='send_to_review')
review = do('assign_reviewer', submissionId=late, reviewerId=reviewer['userId'], sendEmail=False)['reviewAssignmentId']
do('reviewer_respond_request', 'reviewer', reviewAssignmentId=review, decision='accept')
why = {'submissionId': late, 'reason': 'Received by <b>email</b> from the person'}
history = lambda: do('get_submission_history', submissionId=late)['items']
workflow = lambda: do('get_submission_workflow', submissionId=late)
submitted = lambda: do('get_submission', submissionId=late)['dateSubmitted']
row = lambda: next(a for r in do('list_reviews', submissionId=late)['rounds'] for a in r.get('reviews', r.get('assignments', [])))
decisions = lambda: {d['decision']: d for d in workflow()['decisions']}
opening = decisions()['send_to_review']['decisionId']
today, log = submitted(), history()
refused('no_date', 'correct_date', event='review_completed', reviewAssignmentId=review, date=f'{year}-10-20', **why)
do('reviewer_submit_review', 'reviewer', reviewAssignmentId=review, recommendation='revisions_required', commentsForAuthor='Explain.')
do('record_decision', submissionId=late, decision='request_revisions')
time.sleep(1.1)  # OJS compares the revision with the decision by the second.
do('author_upload_revision', 'author', submissionId=late, fileName='r.txt', contentBase64=b64('r'))
state = lambda: (workflow()['stage'], workflow()['status'], [r['status'] for r in workflow()['reviewRounds']], [d['decision'] for d in workflow()['decisions']])
before, log = state(), history()

refused('role_required', 'correct_date', 'editor', event='submitted', date=f'{year}-09-24', **why)
refused('invalid_date', 'correct_date', event='submitted', date='2025-02-30', **why)
refused('invalid_date', 'correct_date', event='submitted', date=f'{year + 3}-01-01', **why)
refused('nothing_to_change', 'correct_date', event='submitted', date=today[:10], **why)
refused('reason_required', 'correct_date', submissionId=late, event='submitted', date=f'{year}-09-24', reason='<p></p> late')
refused('invalid_argument', 'correct_date', event='published', date=f'{year}-09-24', **why)
refused('not_found', 'correct_date', event='decision', decisionId=999999999, date=f'{year}-09-24', **why)
refused('not_found', 'correct_date', event='review_assigned', reviewAssignmentId=999999999, date=f'{year}-09-24', **why)
refused('out_of_order', 'correct_date', event='review_completed', reviewAssignmentId=review, date=f'{year}-10-20', **why)
refused('out_of_order', 'correct_date', event='decision', decisionId=opening, date=f'{year}-10-01', **why)
preview('correct_date', event='submitted', date=f'{year}-09-24', **why)
check('none of these changed a date or the log', submitted() == today and history() == log, submitted())

do('correct_date', event='submitted', date=f'{year}-09-24', **why)
check('the submission has the day it was received, and its time', submitted() == f'{year}-09-24' + today[10:], submitted())
steps = (('decision', {'decisionId': opening}, '10-01'), ('review_assigned', {'reviewAssignmentId': review}, '10-01'), ('review_answered', {'reviewAssignmentId': review}, '10-03'),
         ('review_completed', {'reviewAssignmentId': review}, '10-20'), ('decision', {'decisionId': decisions()['request_revisions']['decisionId']}, '10-22'))
for event, ident, day in steps:
    do('correct_date', event=event, date=f'{year}-{day}', **ident, **why)
dates = [submitted(), decisions()['send_to_review']['dateDecided'], row()['dateAssigned'], row()['dateCompleted'], decisions()['request_revisions']['dateDecided']]
check('the whole cycle has its real dates, in order', [d[:10] for d in dates] == [f'{year}-{d}' for d in ('09-24', '10-01', '10-01', '10-20', '10-22')] and dates == sorted(dates) and dates[1] < dates[2], dates)
check('the submission is where it was', state() == before, (before, state()))
refused('out_of_order', 'correct_date', event='submitted', date=f'{year}-10-05', **why)
new = [i for i in history() if i not in log]
check('the log has one entry for each, with from, to, who and why', len(new) == 6 and all('corrected from' in i['message'] and 'Received by email from the person' in i['message'] and '<' not in i['message'] and i['user'] for i in new), new)
check('without the name of the reviewer', not any(family in i['message'] for i in new), new)
check('and keeps every entry it had', all(i in history() for i in log), history())

preview('add_history_note', submissionId=late, note='Reminder by phone')
do('add_history_note', submissionId=late, note='Extension agreed by <i>phone</i>', date=f'{year}-10-10')
check('a note says when it happened and is dated now', any(i['message'] == f'Note, {year}-10-10: Extension agreed by phone' and int(i['date'][:4]) > year for i in history()), history()[:2])
refused('invalid_date', 'add_history_note', submissionId=late, note='x', date=f'{year + 3}-01-01')
draft = do('author_create_submission', 'author', submit=False, **article)['submissionId']
refused('not_submitted', 'correct_date', submissionId=draft, event='submitted', date=f'{year}-09-24', reason=why['reason'])
do('delete_draft_submission', submissionId=draft)

print(f'\n{passed} passed, {fails} failed')
sys.exit(1 if fails else 0)
