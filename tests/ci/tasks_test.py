#!/usr/bin/env python3
"""get_my_tasks along the life of a submission: every task appears for the people it waits for and
goes away when it is done. Runs on the journals of tools/dev/seed.php, from the OJS folder:

    OJS_BASE=http://localhost/index.php python3 plugins/generic/mcpOjs/tests/ci/tasks_test.py
"""
import base64, datetime, json, os, subprocess, sys, time, urllib.request

BASE = os.environ.get('OJS_BASE', 'http://localhost/index.php').rstrip('/')
PHP = os.environ.get('OJS_PHP', 'php').split()
SETUP = 'plugins/generic/mcpOjs/tests/ci/setup.php'
J = 'journala'
fails = passed = 0


def setup(*args):
    proc = subprocess.run([*PHP, SETUP, *map(str, args)], capture_output=True, text=True)
    lines = [l for l in proc.stdout.splitlines() if l.startswith('{')]
    if proc.returncode != 0 or not lines:
        raise SystemExit(f'setup.php {args[0]} failed\n{proc.stdout}\n{proc.stderr}')
    return json.loads(lines[-1])


def rpc(token, method, params):
    req = urllib.request.Request(f'{BASE}/index/api/v1/mcp', json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': method, 'params': params}).encode(),
                                 {'Content-Type': 'application/json', 'Accept': 'application/json', 'Authorization': 'Bearer ' + token})
    with urllib.request.urlopen(req, timeout=60) as r:
        return json.loads(r.read())['result']


def do(name, who=None, **args):
    """Call a tool that must work, as the manager or as someone else (actAs)."""
    r = rpc(T, 'tools/call', {'name': name, 'arguments': {'journal': J, **({'actAs': who} if who else {}), **args}})
    if r['isError']:
        raise SystemExit(f'{name} failed: {r["structuredContent"]}')
    return r['structuredContent']


def refused(name, error, token=None, **args):
    """Call a tool as the author that must be refused with this error; returns the answer."""
    r = rpc(token or T, 'tools/call', {'name': name, 'arguments': {'journal': J, 'actAs': 'author', **args}})
    data = r['structuredContent']
    check(f'{name} is refused: {error}', r['isError'] and data.get('error') == error, data)
    return data


def tasks(who=None):
    """The tasks of a person about the submission under test: {task: item + priority and nextTools}."""
    return {g['task']: {**g, **i} for g in do('get_my_tasks', who, limit=50)['tasks'] for i in g['items'] if i['submissionId'] == sid}


def check(label, cond, detail=''):
    global fails, passed
    passed += bool(cond)
    fails += not cond
    print(('ok   ' if cond else 'FAIL ') + label + ('' if cond else f'\n     -> {str(detail)[:600]}'))


def has(label, who, *expected):
    found = tasks(who)
    check(label, sorted(found) == sorted(expected), sorted(found))
    return found


day = lambda n: (datetime.date.today() + datetime.timedelta(days=n)).isoformat()
b64 = lambda text: base64.b64encode(text.encode()).decode()
T = setup('credential', 'manager', 'CI tasks', J, 'all', 'noconfirm', 'impersonate')['token']
journal = do('get_journal')

article = {'sectionId': journal['sections'][0]['sectionId'], 'title': {'en': 'Tasks test'}, 'abstract': {'en': '<p>Tasks.</p>'},
           'files': [{'fileName': 'm.txt', 'contentBase64': b64('Manuscript.')}]}
sid = do('author_create_submission', 'author', submit=False, **article)['submissionId']
has('a draft waits for its author', 'author', 'drafts_to_finish')
has('a draft is nothing to the manager', None)
refused('author_upload_revision', 'not_in_review', submissionId=sid, fileName='v2.txt', contentBase64=b64('x'))

# A draft without files: say what is missing, add the file, submit
bare = {k: v for k, v in article.items() if k != 'files'}
sid = do('author_create_submission', 'author', submit=False, **bare)['submissionId']
found = has('a draft without files waits too', 'author', 'drafts_to_finish')
check('with the tools that finish it', {'author_upload_submission_file', 'author_submit_submission'} <= set(found['drafts_to_finish']['nextTools']), found)
data = refused('author_submit_submission', 'validation_failed', submissionId=sid)
check('and names the missing file', 'files' in data.get('details', {}), data)
refused('author_upload_submission_file', 'invalid_genre', submissionId=sid, fileName='m.txt', contentBase64=b64('x'), genreId=999999)
C = setup('credential', 'manager', 'CI tasks confirm', J, 'all', 'impersonate')['token']
upload = {'submissionId': sid, 'fileName': 'm.txt', 'contentBase64': b64('Manuscript.')}
files = lambda: [f['name'] for f in do('list_submission_files', submissionId=sid)['files']]
r = rpc(C, 'tools/call', {'name': 'author_upload_submission_file', 'arguments': {'journal': J, 'actAs': 'author', **upload}})['structuredContent']
check('the preview of the upload adds nothing', r.get('preview') is True and files() == [], r)
do('author_upload_submission_file', 'author', **upload)
check('the file is in the draft', files() == ['m.txt'], files())
r = rpc(C, 'tools/call', {'name': 'author_submit_submission', 'arguments': {'journal': J, 'actAs': 'author', 'submissionId': sid}})['structuredContent']
check('the preview of the submission lists the files and submits nothing', r.get('preview') is True and r['plan']['files'] == ['m.txt'] and 'drafts_to_finish' in tasks('author'), r)
r = rpc(T, 'tools/call', {'name': 'author_submit_submission', 'arguments': {'journal': J, 'actAs': 'editor', 'submissionId': sid}})
check('nobody else submits it', r['isError'], r['structuredContent'])
do('author_submit_submission', 'author', submissionId=sid)
has('the submitted draft waits for an editor', None, 'submissions_without_editor')
refused('author_submit_submission', 'already_submitted', submissionId=sid)
refused('author_upload_submission_file', 'already_submitted', **upload)

# What OJS would refuse is refused before the preview, and a preview creates nothing
last = lambda: max(i['submissionId'] for i in do('author_list_submissions', 'author', includeIncomplete=True, count=100)['items'])
before = last()
data = refused('author_create_submission', 'validation_failed', C, submit=True, **bare)
check('the preview names the missing file', 'files' in data.get('details', {}), data)
data = refused('author_create_submission', 'validation_failed', C, submit=True, **{k: v for k, v in article.items() if k != 'abstract'})
check('the preview names the missing abstract, not the file', list(data.get('details', {})) == ['abstract'], data)
refused('author_create_submission', 'invalid_contributor', C, submit=True, contributors=[{'givenName': 'Ani', 'email': 'ani@example.org', 'country': 'Indonesia'}], **article)
r = rpc(C, 'tools/call', {'name': 'author_create_submission', 'arguments': {'journal': J, 'actAs': 'author', 'submit': True, **article}})['structuredContent']
check('a complete submission gets its preview', r.get('preview') is True, r)
check('and none of these created a submission', last() == before, (before, last()))

# The country of a contributor is what was given, never a guess
account = next(u['userId'] for u in do('search_users', search='author@example.org')['items'] if u['email'] == 'author@example.org')
do('update_user', userId=account, country='BR', affiliation={'en': 'University of the account'})
sid = do('author_create_submission', 'author', submit=True, contributors=[
    {'givenName': 'Augusto', 'email': 'Author@example.org'},
    {'givenName': 'Ani', 'email': 'ani@example.org'}, {'givenName': 'Budi', 'email': 'budi@example.org', 'country': 'id', 'affiliations': [{'en': 'Universitas Satu'}, 'Universitas Dua']}], **article)['submissionId']
countries = {a['fullName']: a.get('country') for a in do('get_submission', submissionId=sid)['publication']['authors']}
check('no country is made up; the one of the submitter comes from the account', countries == {'Augusto': 'BR', 'Ani': None, 'Budi': 'ID'}, countries)
people = lambda: {a['fullName']: a for a in do('get_submission', submissionId=sid)['publication']['authors']}
names = lambda: {n: a.get('affiliation') for n, a in people().items()}
check('affiliations are kept; the one of the submitter comes from the account', names() == {'Augusto': 'University of the account', 'Ani': None, 'Budi': 'Universitas Satu; Universitas Dua'}, names())
ani = {'submissionId': sid, 'contributorId': people()['Ani']['contributorId']}
r = rpc(C, 'tools/call', {'name': 'update_contributor', 'arguments': {'journal': J, 'affiliations': [{'en': 'Universitas Tiga'}], **ani}})['structuredContent']
check('the preview shows the affiliation and changes nothing', r.get('preview') is True and r['plan']['changes']['affiliations'] == {'before': [], 'after': ['Universitas Tiga']} and names()['Ani'] is None, r)
do('update_contributor', affiliations=[{'en': 'Universitas Tiga'}], **ani)
do('update_contributor', country='ID', **ani)
check('an affiliation can be added later and stays when something else changes', names()['Ani'] == 'Universitas Tiga', names())
do('update_contributor', affiliations=[], **ani)
check('and removed', names()['Ani'] is None, names())
r = rpc(T, 'tools/call', {'name': 'update_contributor', 'arguments': {'journal': J, 'affiliations': 'Universitas Tiga', **ani}})
check('a text instead of a list is refused', r['isError'] and r['structuredContent'].get('error') == 'invalid_argument', r['structuredContent'])

sid = do('author_create_submission', 'author', submit=True, **article)['submissionId']
found = has('a submission without editor waits for the manager', None, 'submissions_without_editor')
check('and is urgent', found['submissions_without_editor']['priority'] == 'urgent', found)
has('the author waits', 'author')

editors = next(g['userGroupId'] for g in journal['userGroups'] if g['role'] == 'section_editor')
editor = next(u['userId'] for u in do('search_users', search='editor@example.org')['items'])
do('assign_participant', submissionId=sid, userId=editor, userGroupId=editors)
has('with an editor it leaves the list of the manager', None)
has('the editor screens it', 'editor', 'submissions_to_screen')

do('record_decision', submissionId=sid, decision='send_to_review')
has('a round without reviewers waits for the editor', 'editor', 'reviewers_to_invite')
reviewer = do('search_reviewers', search='reviewer')['items'][0]['userId']
review = do('assign_reviewer', submissionId=sid, reviewerId=reviewer, responseDueDate=day(7), reviewDueDate=day(21))['reviewAssignmentId']
has('an invited reviewer is not late', 'editor')
found = has('the reviewer has a request to answer', 'reviewer', 'review_requests_to_answer')
check('not overdue, without the authors', found['review_requests_to_answer']['overdue'] is False and 'Augusto' not in json.dumps(found), found)

setup('review-response-due', review, day(0))
has('due today is still on time', 'editor')
on_time = next(r['overdueReviews'] for r in do('search_reviewers', search='reviewer')['items'] if r['userId'] == reviewer)
setup('review-response-due', review, day(-3))
found = has('a late answer waits for the editor', 'editor', 'overdue_reviews')
late = lambda: next(r['overdueReviews'] for r in do('search_reviewers', search='reviewer')['items'] if r['userId'] == reviewer)
check('search_reviewers counts it', late() == on_time + 1, (on_time, late()))
check('with the reviewer, the date and the reminder tool', found['overdue_reviews']['late'] == 'response' and found['overdue_reviews']['reviewAssignmentId'] == review
      and found['overdue_reviews']['reviewer'] and 'remind_reviewer' in found['overdue_reviews']['nextTools'], found)
found = tasks('reviewer')
check('and is urgent for the reviewer', found['review_requests_to_answer']['overdue'] and found['review_requests_to_answer']['priority'] == 'urgent', found)
has('the manager sees it too', None, 'overdue_reviews')
setup('author-assignment', 'add', 'manager', sid)
has('unless the manager is an author of the submission', None)
r = rpc(T, 'tools/call', {'name': 'list_reviews', 'arguments': {'journal': J, 'submissionId': sid}})
check('list_reviews does not show the reviewers to that author either', r['isError'] and r['structuredContent']['error'] == 'not_found', r)
setup('author-assignment', 'remove', 'manager', sid)

do('reviewer_respond_request', 'reviewer', reviewAssignmentId=review, decision='accept', competingInterests='None')
has('an accepted review is to be written', 'reviewer', 'reviews_to_write')
do('reviewer_submit_review', 'reviewer', reviewAssignmentId=review, recommendation='revisions_required', commentsForAuthor='Clarify.')
has('the reviewer is done', 'reviewer')
has('the review waits for the editor', 'editor', 'reviews_to_confirm')
do('confirm_review', submissionId=sid, reviewAssignmentId=review)
has('every review is in: a decision is due', 'editor', 'decisions_to_take')

do('record_decision', submissionId=sid, decision='request_revisions')
has('the author has a revision to upload', 'author', 'revisions_to_upload')
time.sleep(1.1)  # OJS compares the upload and the decision by the second.
do('author_upload_revision', 'author', submissionId=sid, fileName='v2.txt', contentBase64=b64('Revised.'))
has('the author is done', 'author')
has('the revision waits for the editor', 'editor', 'revisions_to_check')
author = next(p['userId'] for p in do('get_submission_workflow', submissionId=sid)['participants'] if p['role'] == 'author')
do('create_discussion', submissionId=sid, participantIds=[author], subject='Question', message='<p>?</p>')
has('a message waits for the author', 'author', 'discussions_to_answer')

do('record_decision', submissionId=sid, decision='accept')
has('accepted: copyediting for the assigned editor', 'editor', 'copyediting_assigned')
setup('doi-error', sid)
found = has('a failed DOI deposit waits for the manager', None, 'doi_problems')
check('as a problem', found['doi_problems']['priority'] == 'problem', found)
has('and not for the section editor', 'editor')

every = do('get_my_tasks', limit=1)
check('limit cuts the items, not the count', all(len(g['items']) == 1 for g in every['tasks']) and any(g['count'] > 1 for g in every['tasks']), every)
check('total adds the counts, urgent first', every['total'] == sum(g['count'] for g in every['tasks'])
      and [g['priority'] for g in every['tasks']] == sorted((g['priority'] for g in every['tasks']), key=['urgent', 'problem', 'waiting'].index), every)
only = setup('credential', 'manager', 'CI tasks only', J, 'get_my_tasks')['token']
r = rpc(only, 'tools/call', {'name': 'get_my_tasks', 'arguments': {}})
check('a credential without the other tools gets no suggestion', not r['isError'] and all(g['nextTools'] == [] for g in r['structuredContent']['tasks']), r)
check('the instructions tell to start with it', 'get_my_tasks' in rpc(only, 'initialize', {})['instructions'])

# Languages of submissions
# With credentials of its own: each one has 120 calls a minute.
T = setup('credential', 'manager', 'CI languages', J, 'all', 'noconfirm', 'impersonate')['token']
C = setup('credential', 'manager', 'CI languages confirm', J, 'all', 'impersonate')['token']
before = {k: do('get_journal')[k] for k in ('submissionLocales', 'submissionMetadataLocales', 'defaultSubmissionLocale')}
locales = lambda: {k: do('get_journal')[k] for k in before}


def languages_refused(error, token=T, **args):
    r = rpc(token, 'tools/call', {'name': 'update_journal_settings', 'arguments': {'journal': J, **args}})
    check(f'languages are refused: {error}', r['isError'] and r['structuredContent'].get('error') == error and locales() == before, r['structuredContent'])


do('update_journal_settings', submissionLocales=['en'], submissionMetadataLocales=['en'], defaultSubmissionLocale='en')
before = locales()
languages_refused('invalid_locale', submissionLocales=['en', 'xx_XX'])
languages_refused('default_locale_left_out', submissionLocales=['id'])
languages_refused('invalid_argument', submissionLocales=[])
languages_refused('invalid_argument', submissionLocales='id')
r = rpc(C, 'tools/call', {'name': 'update_journal_settings', 'arguments': {'journal': J, 'submissionLocales': ['en', 'id']}})['structuredContent']
check('the preview shows the metadata language that comes along and changes nothing', r.get('preview') is True and locales() == before
      and r['plan']['changes'].get('submissionMetadataLocales') == {'before': ['en'], 'after': ['en', 'id']}, r)
do('update_journal_settings', submissionLocales=['en', 'id'], itemsPerPage=25)
check('Indonesian is open, the default stays', locales() == {'submissionLocales': ['en', 'id'], 'submissionMetadataLocales': ['en', 'id'], 'defaultSubmissionLocale': 'en'}, locales())
indonesian = {'sectionId': article['sectionId'], 'title': {'id': 'Naskah uji', 'en': 'Test manuscript'}, 'abstract': {'id': '<p>Abstrak.</p>'}, 'files': article['files']}
sid = do('author_create_submission', 'author', locale='id', submit=True, **indonesian)['submissionId']
check('an Indonesian manuscript is recorded as such', do('author_get_submission', 'author', submissionId=sid)['locale'] == 'id')
do('update_journal_settings', defaultSubmissionLocale='id')
sid = do('author_create_submission', 'author', submit=True, **indonesian)['submissionId']
check('and is the default once chosen', do('author_get_submission', 'author', submissionId=sid)['locale'] == 'id')
do('update_journal_settings', submissionLocales=['en'], submissionMetadataLocales=['en'], defaultSubmissionLocale='en')
check('the languages go back', locales() == before, locales())
check('without changing the manuscripts there are', do('author_get_submission', 'author', submissionId=sid)['locale'] == 'id')

print(f'\n{passed} passed, {fails} failed')
sys.exit(1 if fails else 0)
