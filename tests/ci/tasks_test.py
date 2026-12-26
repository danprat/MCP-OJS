#!/usr/bin/env python3
"""get_my_tasks along the life of a submission: every task appears for the people it waits for and
goes away when it is done. Runs on the journals of tools/dev/seed.php, from the OJS folder:

    OJS_BASE=http://localhost/index.php python3 plugins/generic/lorenzoOjsMcp/tests/ci/tasks_test.py
"""
import base64, datetime, json, os, subprocess, sys, time, urllib.request

BASE = os.environ.get('OJS_BASE', 'http://localhost/index.php').rstrip('/')
PHP = os.environ.get('OJS_PHP', 'php').split()
SETUP = 'plugins/generic/lorenzoOjsMcp/tests/ci/setup.php'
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
setup('review-response-due', review, day(-3))
found = has('a late answer waits for the editor', 'editor', 'overdue_reviews')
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

print(f'\n{passed} passed, {fails} failed')
sys.exit(1 if fails else 0)
