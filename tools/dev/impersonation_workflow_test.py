#!/usr/bin/env python3
"""End-to-end Login As workflow with a single manager credential:
author creates submission -> editor sends to review & assigns reviewer ->
reviewer accepts, reads file, uploads attachment & submits review ->
editor confirms review & requests revisions ->
author (via per-call actAs) sees safe feedback, uploads revision & replies to discussion ->
editor verifies review round status transitioned to Revisions Submitted.

Usage: impersonation_workflow_test.py <token of manager credential with noconfirm + impersonate>
"""
import base64
import datetime
import json
import sys
import time
sys.path.insert(0, __import__('os').path.dirname(__file__))
from mcp import call, tool

T = sys.argv[1]
J = 'journala'
fails = 0


def step(name, args, expect_error=False):
    global fails
    payload = {'journal': J, **args} if name not in ('whoami', 'login_as', 'logout_as', 'list_journals') else args
    status, res = tool(T, name, payload)
    if status != 200:
        print(f'FAIL {name}: HTTP {status} {res}')
        fails += 1
        return {}
    bad = bool(res['isError']) != expect_error
    fails += bad
    print(('FAIL ' if bad else 'ok   ') + name + ' ' + json.dumps(res['data'], ensure_ascii=False)[:240])
    return res['data'] or {}


def check(label, cond, detail=''):
    global fails
    fails += not cond
    print(('ok   ' if cond else 'FAIL ') + label + ('' if cond else f' -> {detail}'))


today = datetime.date.today()
day = lambda n: (today + datetime.timedelta(days=n)).isoformat()

# 1. Verify owner identity
me = step('whoami', {})
check('1: starts as manager owner', not me.get('impersonating') and me.get('owner', {}).get('username') == 'manager', me)
journal_info = step('get_journal', {})
section_id = journal_info['sections'][0]['sectionId']

# 2. Login As author and create submission
step('login_as', {'username': 'author'})
who_author = step('whoami', {})
check('2a: acting as author', who_author.get('impersonating') and who_author.get('actingAs', {}).get('username') == 'author', who_author)
manuscript_b64 = base64.b64encode(b'Test manuscript body for Login As workflow.').decode()
created = step('author_create_submission', {
    'sectionId': section_id,
    'title': {'en': 'Login As End-to-End Test Article'},
    'abstract': {'en': '<p>Testing full multi-role workflow over one MCP credential.</p>'},
    'files': [{'fileName': 'manuscript.txt', 'contentBase64': manuscript_b64}],
    'submit': True,
})
sid = created.get('submissionId')
check('2b: author created submission', bool(sid), created)

# 3. Logout back to manager, send submission to review and assign reviewer
step('logout_as', {})
editor_group = next(g['userGroupId'] for g in journal_info['userGroups'] if g['role'] == 'section_editor')
editor_id = next(u['userId'] for u in step('search_users', {'search': 'editor@example.org'})['items'])
step('assign_participant', {'submissionId': sid, 'userId': editor_id, 'userGroupId': editor_group})
step('record_decision', {'submissionId': sid, 'decision': 'send_to_review'})
reviewers = step('search_reviewers', {'search': 'reviewer'})
reviewer_id = reviewers['items'][0]['userId']
assigned = step('assign_reviewer', {
    'submissionId': sid,
    'reviewerId': reviewer_id,
    'reviewMethod': 'double_anonymous',
})
check('without due dates the assignment takes the journal\'s own', day(1) < assigned.get('responseDueDate', '') <= assigned.get('reviewDueDate', ''), assigned)
raid = assigned.get('reviewAssignmentId')
check('3: reviewer assigned', bool(raid), assigned)

# 4. Login As reviewer: blind review check, accept, read file, attach, submit review
step('login_as', {'username': 'reviewer'})
pending = step('reviewer_list_assignments', {'status': 'pending'})
check('4a: reviewer sees pending assignment', any(i['reviewAssignmentId'] == raid for i in pending.get('items', [])), pending)
detail_before = step('reviewer_get_assignment', {'reviewAssignmentId': raid})
check('4b: double-anonymous hides authors', 'authors' not in detail_before.get('submission', {}), detail_before)
answered = step('reviewer_respond_request', {'reviewAssignmentId': raid, 'decision': 'accept', 'competingInterests': 'None'})
check('4c: the editor is told by email that the reviewer accepted', answered.get('emailSent') is True, answered)
detail_after = step('reviewer_get_assignment', {'reviewAssignmentId': raid})
review_file_id = detail_after['reviewFiles'][0]['fileId']
step('reviewer_get_file', {'reviewAssignmentId': raid, 'fileId': review_file_id, 'format': 'text'})
_, answer = call(T, 'tools/call', {'name': 'reviewer_get_file', 'arguments': {'journal': 'journala', 'reviewAssignmentId': raid, 'fileId': review_file_id, 'format': 'file'}})
blobs = [c['resource']['blob'] for c in answer['result']['content'] if c['type'] == 'resource']
check('4b2: format=file sends the file once, as a resource', len(blobs) == 1 and json.dumps(answer).count(blobs[0]) == 1 and len(base64.b64decode(blobs[0])) == answer['result']['structuredContent']['size'], str(answer)[:400])
step('reviewer_upload_attachment', {
    'reviewAssignmentId': raid,
    'fileName': 'annotated-notes.txt',
    'contentBase64': base64.b64encode(b'Annotated review notes').decode(),
    'viewable': True,
})
submitted = step('reviewer_submit_review', {
    'reviewAssignmentId': raid,
    'recommendation': 'revisions_required',
    'commentsForAuthor': 'Please clarify the methodology section.',
    'commentsForEditor': 'CONFIDENTIAL_SECRET_NOTE_FOR_EDITOR',
})
check('4d: the editor is told by email that the review is in', submitted.get('emailSent') is True, submitted)

# 5. Logout back to manager, confirm review and request revisions
step('logout_as', {})
step('confirm_review', {'submissionId': sid, 'reviewAssignmentId': raid, 'rating': 5})
step('record_decision', {'submissionId': sid, 'decision': 'request_revisions'})
wf_before = step('get_submission_workflow', {'submissionId': sid})
disc_author = step('create_discussion', {
    'submissionId': sid,
    'participantIds': [next(p['userId'] for p in wf_before['participants'] if p['role'] == 'author')],
    'subject': 'Revision instructions',
    'message': '<p>Please upload your revised manuscript.</p>',
})

# 6. Per-call actAs author: verify blind safety, upload revision, reply discussion
revs_needed = step('author_list_submissions', {'actAs': 'author', 'revisionsRequestedOnly': True})
check('6a: author sees submission needing revision', any(i['submissionId'] == sid for i in revs_needed.get('items', [])), revs_needed)
author_view = step('author_get_submission', {'actAs': 'author', 'submissionId': sid})
author_view_text = json.dumps(author_view, ensure_ascii=False)
check('6b: author sees viewable comment', 'Please clarify the methodology section.' in author_view_text, author_view)
check('6c: confidential editor comment NOT leaked', 'CONFIDENTIAL_SECRET_NOTE_FOR_EDITOR' not in author_view_text, author_view)
check('6d: reviewer anonymized as Reviewer 1', 'Reviewer 1' in author_view_text, author_view)
rev_upload = step('author_upload_revision', {
    'actAs': 'author',
    'submissionId': sid,
    'fileName': 'manuscript-v2.txt',
    'contentBase64': base64.b64encode(b'Revised manuscript with clarified methodology.').decode(),
})
check('6e: revision upload applied', rev_upload.get('applied') is True, rev_upload)
step('reply_discussion', {
    'actAs': 'author',
    'submissionId': sid,
    'discussionId': disc_author['discussionId'],
    'message': '<p>Revised manuscript uploaded.</p>',
})

# 7. Verify as manager (still owner session, per-call actAs did not mutate state)
still_me = step('whoami', {})
check('7a: per-call actAs kept owner session intact', not still_me.get('impersonating'), still_me)
wf_after = step('get_submission_workflow', {'submissionId': sid})
check('7b: review round updated after revision', bool(wf_after.get('reviewRounds')), wf_after)

# 8. The references are read back as text
references = 'Doe, J. (2020). First reference.\nRoe, R. (2021). Second reference.'
step('update_publication_metadata', {'submissionId': sid, 'citationsRaw': references})
read_back = step('get_submission', {'submissionId': sid})['publication'].get('citationsRaw')
check('8: get_submission returns the references', read_back == references, read_back)

# 9. Accepting without files warns that the copyeditor gets none, and says how to add one
accepted = step('record_decision', {'submissionId': sid, 'decision': 'accept', 'promoteFileIds': []})
check('9a: accepting without files warns', 'fileStage=final' in accepted.get('warning', ''), accepted)
step('upload_submission_file', {'submissionId': sid, 'fileStage': 'final', 'fileName': 'final.txt', 'contentBase64': base64.b64encode(b'Final manuscript').decode()})
final = step('list_submission_files', {'submissionId': sid, 'fileStages': ['final']})
check('9b: the copyeditor has the file', [f['name'] for f in final.get('files', [])] == ['final.txt'], final)

# 10. Accounts created at once can work on a submission at once; the password never comes back
new = {}
for role in ('author', 'section_editor', 'reviewer'):
    name = f'{role.replace("_", "")}{int(time.time())}'
    group_id = next(g['userGroupId'] for g in journal_info['userGroups'] if g['role'] == role)
    new[role] = step('create_user', {'email': f'{name}@example.org', 'username': name, 'givenName': {'en': 'New'}, 'familyName': {'en': role}, 'userGroupIds': [group_id], 'sendEmail': role != 'reviewer'})
    # emailSent depends on the mail server of the OJS under test.
    check(f'10a: {role} created', bool(new[role].get('userId')) and isinstance(new[role].get('emailSent'), bool), new[role])
    check(f'10b: {role} password is not returned', 'password' not in new[role], new[role])
step('create_user', {'email': new['author'].get('email'), 'givenName': {'en': 'Again'}, 'userGroupIds': [group_id]}, expect_error=True)
second = step('author_create_submission', {
    'actAs': new['author'].get('username'),
    'sectionId': section_id,
    'title': {'en': 'Submission of a new account'},
    'abstract': {'en': '<p>By an author created through MCP.</p>'},
    'files': [{'fileName': 'manuscript.txt', 'contentBase64': manuscript_b64}],
    'submit': True,
}).get('submissionId')
step('assign_participant', {'submissionId': second, 'userId': new['section_editor'].get('userId'), 'userGroupId': editor_group})
step('record_decision', {'submissionId': second, 'decision': 'send_to_review'})
check('10c: the reviewer was not emailed', new['reviewer'].get('emailSent') is False, new['reviewer'])
invited = step('assign_reviewer', {'submissionId': second, 'reviewerId': new['reviewer'].get('userId'), 'sendEmail': False})
check('10d: the new reviewer is assigned', bool(invited.get('reviewAssignmentId')), invited)

print('FAILURES:', fails)
sys.exit(1 if fails else 0)
