#!/usr/bin/env python3
"""Editing editorial workflow dates over HTTP: submission dates, decision dates,
submission/revision file dates, and review history/due dates. Run from the OJS root,
after tools/dev/seed.php:

    OJS_BASE=http://localhost/index.php python3 plugins/generic/mcpOjs/tests/ci/dates_test.py

OJS_PHP is the command of PHP (e.g. "docker exec -w /var/www/html ojs php").
"""
import base64
import json
import os
import subprocess
import sys
import time
import urllib.request

BASE = os.environ.get('OJS_BASE', 'http://localhost/index.php').rstrip('/')
PHP = os.environ.get('OJS_PHP', 'php').split()
J = 'journala'
fails = passed = 0


def token(*flags):
    out = subprocess.run([*PHP, 'plugins/generic/mcpOjs/tests/ci/setup.php', 'credential', 'manager', 'CI dates', J, 'all', *flags], capture_output=True, text=True)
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
article = {'sectionId': journal['sections'][0]['sectionId'], 'title': {'en': 'Dates editing test'}, 'abstract': {'en': '<p>Testing date edits.</p>'}}

# --- 1. Submission dates ---
draft = do('author_create_submission', 'author', submit=False, files=[{'fileName': 'draft.txt', 'contentBase64': b64('Draft.')}], **article)['submissionId']
refused('not_submitted', 'update_submission_dates', submissionId=draft, dateSubmitted='2025-01-10')
do('delete_draft_submission', submissionId=draft)

sid = do('author_create_submission', 'author', submit=True, files=[{'fileName': 'paper.txt', 'contentBase64': b64('Paper.')}], **article)['submissionId']
other = do('author_create_submission', 'author', submit=True, files=[{'fileName': 'other.txt', 'contentBase64': b64('Other.')}], **article)['submissionId']

# Assign section editor to verify they are still refused (manager-only).
editor_user = next(u for u in do('search_users', search='editor')['items'] if u['username'] == 'editor')
editor_group = next(g['userGroupId'] for g in journal['userGroups'] if g['role'] == 'section_editor')
do('assign_participant', submissionId=sid, userId=editor_user['userId'], userGroupId=editor_group)

orig_sub = do('get_submission', submissionId=sid)
orig_time = orig_sub['dateSubmitted'][11:19]
orig_activity = orig_sub['dateLastActivity']

refused('role_required', 'update_submission_dates', 'editor', submissionId=sid, dateSubmitted='2025-01-10')
refused('role_required', 'update_submission_dates', 'author', submissionId=sid, dateSubmitted='2025-01-10')
refused('future_date', 'update_submission_dates', submissionId=sid, dateSubmitted='2099-01-01')
refused('invalid_date', 'update_submission_dates', submissionId=sid, dateSubmitted='2025-02-30')
preview('update_submission_dates', submissionId=sid, dateSubmitted='2025-01-10')
check('preview leaves dateSubmitted unchanged', do('get_submission', submissionId=sid)['dateSubmitted'] == orig_sub['dateSubmitted'])

res = do('update_submission_dates', submissionId=sid, dateSubmitted='2025-01-10')
check('date-only keeps existing time', res['dateSubmitted'] == f'2025-01-10 {orig_time}', res)
check('dateLastActivity is preserved when omitted', res['dateLastActivity'] == orig_activity, res)

res = do('update_submission_dates', submissionId=sid, dateSubmitted='2024-02-29 09:15:30', dateLastActivity='2024-03-01 10:20:30', logEvent=True)
sub_after = do('get_submission', submissionId=sid)
check('explicit datetime updates dateSubmitted and dateLastActivity',
      sub_after['dateSubmitted'] == '2024-02-29 09:15:30' and sub_after['dateLastActivity'] == '2024-03-01 10:20:30', sub_after)
# Updating only dateSubmitted with logEvent=True must not let Repo::eventLog()->add() stamp dateLastActivity back to now().
res_only_sub = do('update_submission_dates', submissionId=sid, dateSubmitted='2024-02-28', logEvent=True)
check('updating only dateSubmitted keeps past dateLastActivity intact',
      res_only_sub['dateSubmitted'] == '2024-02-28 09:15:30' and res_only_sub['dateLastActivity'] == '2024-03-01 10:20:30', res_only_sub)
hist = [h['message'] for h in do('get_submission_history', submissionId=sid)['items']]
check('submission date change is logged in activity history', any('Submission dates changed:' in m and '2024-02-29 09:15:30' in m for m in hist), hist)

# --- 2. Decision dates ---
do('record_decision', submissionId=sid, decision='send_to_review')
do('record_decision', submissionId=other, decision='send_to_review')
other_decision = do('get_submission_workflow', submissionId=other)['decisions'][0]['decisionId']

reviewer = next(u for u in do('search_reviewers', search='reviewer')['items'] if u['username'] == 'reviewer')
review_id = do('assign_reviewer', submissionId=sid, reviewerId=reviewer['userId'], reviewMethod='double_anonymous', sendEmail=False)['reviewAssignmentId']
do('reviewer_respond_request', 'reviewer', reviewAssignmentId=review_id, decision='accept')
do('reviewer_submit_review', 'reviewer', reviewAssignmentId=review_id, recommendation='revisions_required', commentsForAuthor='Please revise.')
do('confirm_review', submissionId=sid, reviewAssignmentId=review_id)
do('record_decision', submissionId=sid, decision='request_revisions')

# --- 3. Revision file dates (upload revision before accept) ---
do('author_upload_revision', 'author', submissionId=sid, fileName='paper-rev1.txt', contentBase64=b64('Revised.'))
rev_file = next(f for f in do('list_submission_files', submissionId=sid, fileStages=['review_revision'])['files'] if f['name'] == 'paper-rev1.txt')
other_file = do('list_submission_files', submissionId=other)['files'][0]

do('record_decision', submissionId=sid, decision='accept')
wf = do('get_submission_workflow', submissionId=sid)
by_dec = {d['decision']: d['decisionId'] for d in wf['decisions']}

refused('role_required', 'update_decision_date', 'editor', submissionId=sid, decisionId=by_dec['accept'], dateDecided='2025-04-01')
refused('not_found', 'update_decision_date', submissionId=sid, decisionId=other_decision, dateDecided='2025-04-01')
refused('future_date', 'update_decision_date', submissionId=sid, decisionId=by_dec['accept'], dateDecided='2099-01-01')
preview('update_decision_date', submissionId=sid, decisionId=by_dec['send_to_review'], dateDecided='2024-03-05 11:00:00')
do('update_decision_date', submissionId=sid, decisionId=by_dec['send_to_review'], dateDecided='2024-03-05 11:00:00')
do('update_decision_date', submissionId=sid, decisionId=by_dec['request_revisions'], dateDecided='2024-04-10 14:00:00')
do('update_decision_date', submissionId=sid, decisionId=by_dec['accept'], dateDecided='2024-05-01 16:00:00', logEvent=True)
wf_after = {d['decision']: d['dateDecided'] for d in do('get_submission_workflow', submissionId=sid)['decisions']}
check('all decision dates updated',
      wf_after['send_to_review'] == '2024-03-05 11:00:00' and wf_after['request_revisions'] == '2024-04-10 14:00:00' and wf_after['accept'] == '2024-05-01 16:00:00', wf_after)
hist = [h['message'] for h in do('get_submission_history', submissionId=sid)['items']]
check('decision date change is logged in activity history', any('date changed:' in m and '2024-05-01 16:00:00' in m for m in hist), hist)

# Check revision file date edits
refused('role_required', 'update_submission_file_dates', 'editor', submissionId=sid, fileId=rev_file['fileId'], date='2024-04-20')
refused('not_found', 'update_submission_file_dates', submissionId=sid, fileId=other_file['fileId'], date='2024-04-20')
refused('future_date', 'update_submission_file_dates', submissionId=sid, fileId=rev_file['fileId'], date='2099-01-01')
refused('invalid_date_order', 'update_submission_file_dates', submissionId=sid, fileId=rev_file['fileId'], createdAt='2024-04-25 10:00:00', updatedAt='2024-04-20 10:00:00')
preview('update_submission_file_dates', submissionId=sid, fileId=rev_file['fileId'], date='2024-04-20')
do('update_submission_file_dates', submissionId=sid, fileId=rev_file['fileId'], date='2024-04-20')
rf1 = next(f for f in do('list_submission_files', submissionId=sid, fileStages=['review_revision'])['files'] if f['fileId'] == rev_file['fileId'])
check('file date shorthand updates both createdAt and updatedAt', rf1['createdAt'].startswith('2024-04-20') and rf1['updatedAt'].startswith('2024-04-20'), rf1)

do('update_submission_file_dates', submissionId=sid, fileId=rev_file['fileId'], createdAt='2024-04-18 08:00:00', updatedAt='2024-04-20 09:30:00', logEvent=True)
rf2 = next(f for f in do('list_submission_files', submissionId=sid, fileStages=['review_revision'])['files'] if f['fileId'] == rev_file['fileId'])
check('explicit file createdAt and updatedAt persisted', rf2['createdAt'] == '2024-04-18 08:00:00' and rf2['updatedAt'] == '2024-04-20 09:30:00', rf2)
hist = [h['message'] for h in do('get_submission_history', submissionId=sid)['items']]
check('file date change is logged in activity history', any(f'Submission file #{rev_file["fileId"]}' in m and '2024-04-18 08:00:00' in m for m in hist), hist)

# --- 4. Review history & due dates ---
refused('role_required', 'update_review_dates', 'editor', submissionId=sid, reviewAssignmentId=review_id, dateAssigned='2024-03-06')
refused('not_found', 'update_review_dates', submissionId=other, reviewAssignmentId=review_id, dateAssigned='2024-03-06')
refused('date_not_set', 'update_review_dates', submissionId=sid, reviewAssignmentId=review_id, dateCancelled='2024-03-10')
refused('future_date', 'update_review_dates', submissionId=sid, reviewAssignmentId=review_id, dateCompleted='2099-01-01')
preview('update_review_dates', submissionId=sid, reviewAssignmentId=review_id, dateAssigned='2024-03-06 09:00:00')

r_upd = do(
    'update_review_dates',
    submissionId=sid,
    reviewAssignmentId=review_id,
    dateAssigned='2024-03-06 09:00:00',
    dateConfirmed='2024-03-08 10:00:00',
    dateCompleted='2024-03-25 15:00:00',
    dateConsidered='2024-03-26 11:00:00',
    dateDue='2099-12-31 23:59:59',
    logEvent=True,
)
ra = do('list_reviews', submissionId=sid)['rounds'][0]['assignments'][0]
check('review history and future due date updated',
      ra['dateAssigned'] == '2024-03-06 09:00:00'
      and ra['dateConfirmed'] == '2024-03-08 10:00:00'
      and ra['dateCompleted'] == '2024-03-25 15:00:00'
      and ra['dateConsidered'] == '2024-03-26 11:00:00'
      and ra['dateDue'] == '2099-12-31 23:59:59', ra)
hist = [h['message'] for h in do('get_submission_history', submissionId=sid)['items']]
review_log = [m for m in hist if f'Review assignment #{review_id}' in m and 'dates changed:' in m]
check('review date change is logged without reviewer name',
      bool(review_log) and reviewer['fullName'] not in review_log[0] and reviewer['fullName'].split()[-1] not in review_log[0],
      {'log': review_log, 'reviewer': reviewer['fullName']})

# --- 5. Activity log (event_log) & email log (email_log) dates ---
other_wf = do('get_submission_workflow', submissionId=other)
do('record_decision', submissionId=other, decision='decline')
assistant_group = next(g['userGroupId'] for g in journal['userGroups'] if g['role'] == 'assistant')
assistant_name = f'assistant{int(time.time())}'
assistant_user = do('create_user', email=f'{assistant_name}@example.org', username=assistant_name, givenName={'en': 'Test'}, familyName={'en': 'Assistant'}, userGroupIds=[assistant_group], sendEmail=False)
do('assign_participant', submissionId=sid, userId=assistant_user['userId'], userGroupId=assistant_group)
refused('role_required', 'get_submission_history', assistant_name, submissionId=sid, includeEmails=True)
hist_full = do('get_submission_history', submissionId=sid, includeEmails=True, count=100)
other_hist = do('get_submission_history', submissionId=other, includeEmails=True, count=100)
check('get_submission_history exposes logId on items', all(isinstance(i.get('logId'), int) for i in hist_full['items']), hist_full['items'][:2])

target_ev = hist_full['items'][0]
other_ev = other_hist['items'][0]
orig_ev_date = target_ev['date']
orig_ev_time = orig_ev_date[11:19]
orig_count = hist_full['itemsMax']

refused('role_required', 'update_event_log_date', 'editor', submissionId=sid, logId=target_ev['logId'], dateLogged='2024-03-07')
refused('role_required', 'update_event_log_date', 'author', submissionId=sid, logId=target_ev['logId'], dateLogged='2024-03-07')
refused('not_found', 'update_event_log_date', submissionId=sid, logId=other_ev['logId'], dateLogged='2024-03-07')
refused('future_date', 'update_event_log_date', submissionId=sid, logId=target_ev['logId'], dateLogged='2099-01-01')
preview('update_event_log_date', submissionId=sid, logId=target_ev['logId'], dateLogged='2024-03-07')
ev_check_preview = next(i for i in do('get_submission_history', submissionId=sid, count=100)['items'] if i['logId'] == target_ev['logId'])
check('event log preview leaves date unchanged', ev_check_preview['date'] == orig_ev_date, ev_check_preview)

r_ev1 = do('update_event_log_date', submissionId=sid, logId=target_ev['logId'], dateLogged='2024-03-07')
check('event log date-only keeps existing time', r_ev1['dateLogged'] == f'2024-03-07 {orig_ev_time}', r_ev1)
do('update_event_log_date', submissionId=sid, logId=target_ev['logId'], dateLogged='2024-03-08 07:08:09')
hist_after_ev = do('get_submission_history', submissionId=sid, count=100)
ev_after = next(i for i in hist_after_ev['items'] if i['logId'] == target_ev['logId'])
check('event log explicit datetime updated without adding a new log row',
      ev_after['date'] == '2024-03-08 07:08:09' and hist_after_ev['itemsMax'] == orig_count,
      {'entry': ev_after, 'beforeMax': orig_count, 'afterMax': hist_after_ev['itemsMax']})

check('get_submission_history includeEmails returns emailLogs with logId',
      bool(hist_full.get('emailLogs')) and isinstance(hist_full['emailLogs'][0].get('logId'), int),
      hist_full.get('emailLogs', [])[:2])
check('other submission has an emailLog for cross-submission check', bool(other_hist.get('emailLogs')), other_hist.get('emailLogs'))
if hist_full.get('emailLogs') and other_hist.get('emailLogs'):
    target_em = hist_full['emailLogs'][0]
    other_em = other_hist['emailLogs'][0]
    orig_em_date = target_em['dateSent']
    orig_em_time = orig_em_date[11:19]
    refused('role_required', 'update_email_log_date', 'editor', submissionId=sid, logId=target_em['logId'], dateSent='2024-03-09')
    refused('not_found', 'update_email_log_date', submissionId=sid, logId=other_em['logId'], dateSent='2024-03-09')
    refused('future_date', 'update_email_log_date', submissionId=sid, logId=target_em['logId'], dateSent='2099-01-01')
    preview('update_email_log_date', submissionId=sid, logId=target_em['logId'], dateSent='2024-03-09')
    em_check_preview = next(i for i in do('get_submission_history', submissionId=sid, includeEmails=True, count=100)['emailLogs'] if i['logId'] == target_em['logId'])
    check('email log preview leaves dateSent unchanged', em_check_preview['dateSent'] == orig_em_date, em_check_preview)
    r_em1 = do('update_email_log_date', submissionId=sid, logId=target_em['logId'], dateSent='2024-03-09')
    check('email log date-only keeps existing time', r_em1['dateSent'] == f'2024-03-09 {orig_em_time}', r_em1)
    do('update_email_log_date', submissionId=sid, logId=target_em['logId'], dateSent='2024-03-10 12:13:14')
    em_after = next(i for i in do('get_submission_history', submissionId=sid, includeEmails=True, count=100)['emailLogs'] if i['logId'] == target_em['logId'])
    check('email log explicit datetime updated', em_after['dateSent'] == '2024-03-10 12:13:14', em_after)

# --- 6. Automatic log/comment sync (syncLogs) & clean migration (default logEvent=false) ---
s2 = do('author_create_submission', 'author', submit=True, files=[{'fileName': 'sync.txt', 'contentBase64': b64('Sync test.')}], **article)['submissionId']
# Check submission sync with default logEvent=false
h_s2_before = do('get_submission_history', submissionId=s2, includeEmails=True, count=100)
r_sub_sync = do('update_submission_dates', submissionId=s2, dateSubmitted='2024-01-05 09:00:00')
h_s2_after = do('get_submission_history', submissionId=s2, includeEmails=True, count=100)
check('submission syncLogs aligns submit event_log and email_log',
      r_sub_sync['synced']['eventLog'] >= 1
      and any(i['eventType'] == 0x10000001 and i['date'] == '2024-01-05 09:00:00' for i in h_s2_after['items']),
      {'synced': r_sub_sync['synced'], 'items': h_s2_after['items']})
check('default logEvent=false does not add a new event_log entry', h_s2_after['itemsMax'] == h_s2_before['itemsMax'],
      {'before': h_s2_before['itemsMax'], 'after': h_s2_after['itemsMax']})

# Check syncLogs=false leaves event_log unchanged
r_sub_nosync = do('update_submission_dates', submissionId=s2, dateSubmitted='2024-01-06 09:00:00', syncLogs=False, logEvent=False)
h_s2_nosync = do('get_submission_history', submissionId=s2, count=100)
check('syncLogs=false leaves event_log date untouched',
      r_sub_nosync['synced'] == {'eventLog': 0, 'emailLog': 0, 'reviewComments': 0}
      and any(i['eventType'] == 0x10000001 and i['date'] == '2024-01-05 09:00:00' for i in h_s2_nosync['items']),
      {'synced': r_sub_nosync['synced'], 'items': h_s2_nosync['items']})

# Progress s2 through review, comment, revision, and decisions
do('record_decision', submissionId=s2, decision='send_to_review')
rev2 = do('assign_reviewer', submissionId=s2, reviewerId=reviewer['userId'], reviewMethod='double_anonymous', sendEmail=True)['reviewAssignmentId']
do('reviewer_respond_request', 'reviewer', reviewAssignmentId=rev2, decision='accept')
do('reviewer_submit_review', 'reviewer', reviewAssignmentId=rev2, recommendation='revisions_required', commentsForAuthor='Sync comment test.')
do('confirm_review', submissionId=s2, reviewAssignmentId=rev2, thankReviewer=True)
do('record_decision', submissionId=s2, decision='request_revisions')
do('author_upload_revision', 'author', submissionId=s2, fileName='sync-rev1.txt', contentBase64=b64('Sync revised.'))
rev2_file = next(f for f in do('list_submission_files', submissionId=s2, fileStages=['review_revision'])['files'] if f['name'] == 'sync-rev1.txt')
do('record_decision', submissionId=s2, decision='accept')

wf2 = {d['decision']: d['decisionId'] for d in do('get_submission_workflow', submissionId=s2)['decisions']}
h_before_clean = do('get_submission_history', submissionId=s2, includeEmails=True, count=100)

r_dec1 = do('update_decision_date', submissionId=s2, decisionId=wf2['send_to_review'], dateDecided='2024-01-10 10:00:00')
r_dec2 = do('update_decision_date', submissionId=s2, decisionId=wf2['request_revisions'], dateDecided='2024-01-25 14:00:00')
r_dec3 = do('update_decision_date', submissionId=s2, decisionId=wf2['accept'], dateDecided='2024-02-05 16:00:00')
check('decision syncLogs aligns event_log and email_log per decision',
      r_dec1['synced']['eventLog'] >= 1 and r_dec2['synced']['eventLog'] >= 1 and r_dec3['synced']['eventLog'] >= 1,
      {'d1': r_dec1['synced'], 'd2': r_dec2['synced'], 'd3': r_dec3['synced']})

r_file_sync = do('update_submission_file_dates', submissionId=s2, fileId=rev2_file['fileId'], date='2024-01-30 13:00:00')
check('revision file syncLogs aligns event_log upload entry', r_file_sync['synced']['eventLog'] >= 1, r_file_sync['synced'])

r_rev_sync = do(
    'update_review_dates',
    submissionId=s2,
    reviewAssignmentId=rev2,
    dateAssigned='2024-01-11 09:00:00',
    dateNotified='2024-01-11 09:05:00',
    dateConfirmed='2024-01-13 11:00:00',
    dateCompleted='2024-01-20 15:00:00',
    dateConsidered='2024-01-22 10:00:00',
    dateAcknowledged='2024-01-22 10:05:00',
)
check('review syncLogs aligns event_log, email_log, and reviewComments',
      r_rev_sync['synced']['eventLog'] >= 3 and r_rev_sync['synced']['emailLog'] >= 2 and r_rev_sync['synced']['reviewComments'] >= 1,
      r_rev_sync['synced'])

h_after_clean = do('get_submission_history', submissionId=s2, includeEmails=True, count=100)
check('default logEvent=false across all 4 tools adds zero new event_log rows',
      h_after_clean['itemsMax'] == h_before_clean['itemsMax']
      and not any('dates changed:' in i['message'] for i in h_after_clean['items']),
      {'beforeMax': h_before_clean['itemsMax'], 'afterMax': h_after_clean['itemsMax']})

# Verify submission_comments.date_posted and email_log timestamps via PHP inside OJS
db_check = subprocess.run([*PHP, '-r', f"""
require 'tools/bootstrap.php';
use Illuminate\\Support\\Facades\\DB;
$comments = DB::table('submission_comments')->where('submission_id', {s2})->where('assoc_id', {rev2})->pluck('date_posted')->all();
$emails = DB::table('email_log')->where('assoc_type', 1048585)->where('assoc_id', {s2})->pluck('date_sent')->all();
$audit = DB::table('mcp_ojs_audit')->where('submission_id', {s2})->where('tool', 'update_submission_dates')->orderByDesc('audit_id')->first();
echo json_encode(['comments' => $comments, 'emails' => $emails, 'audit' => $audit ? json_decode($audit->details, true) : null]) . "\\n";
"""], capture_output=True, text=True)
db_lines = [l for l in db_check.stdout.splitlines() if l.startswith('{')]
db_data = json.loads(db_lines[-1]) if db_lines else {}
check('review comment date_posted synced to dateCompleted',
      db_data.get('comments') == ['2024-01-20 15:00:00'], db_data.get('comments'))
check('review and decision emails synced into 2024-01/02',
      any(d == '2024-01-22 10:05:00' for d in db_data.get('emails', []))
      and any(d == '2024-01-11 09:05:00' for d in db_data.get('emails', [])),
      db_data.get('emails'))
check('MCP audit log still records calls with logEvent=false and syncLogs=false',
      isinstance(db_data.get('audit'), dict) and db_data['audit'].get('logEvent') is False and db_data['audit'].get('syncLogs') is False,
      db_data.get('audit'))

# --- 7. Deleting log entries ---
full = lambda i: do('get_submission_history', submissionId=i, includeEmails=True, count=100)
ids = lambda items: {i['logId'] for i in items}
before = full(s2)
foreign = full(other)
state = do('get_submission', submissionId=s2)
ev = before['items'][0]
refused('role_required', 'delete_event_log', 'editor', submissionId=s2, logId=ev['logId'])
refused('role_required', 'delete_event_log', 'author', submissionId=s2, logId=ev['logId'])
refused('not_found', 'delete_event_log', submissionId=s2, logId=foreign['items'][0]['logId'])
preview('delete_event_log', submissionId=s2, logId=ev['logId'])
check('event log delete preview deletes nothing', ids(full(s2)['items']) == ids(before['items']))
r_del = do('delete_event_log', submissionId=s2, logId=ev['logId'])
check('delete_event_log returns the deleted entry', r_del['deleted'] and r_del['message'] == ev['message'], r_del)
after = full(s2)
check('delete_event_log removes that entry only', ids(after['items']) == ids(before['items']) - {ev['logId']} and ids(after['emailLogs']) == ids(before['emailLogs']))
refused('not_found', 'delete_event_log', submissionId=s2, logId=ev['logId'])

letter = next((e for e in before['emailLogs'] if e['eventType'] == 0x30000001), None)
other_mail = next((e for e in before['emailLogs'] if e['eventType'] not in (0x30000001, 0x40000006)), None)
check('the submission has a decision letter and another email', bool(letter and other_mail), before['emailLogs'])
if letter and other_mail:
    refused('role_required', 'delete_email_log', 'editor', submissionId=s2, logId=letter['logId'])
    refused('not_found', 'delete_email_log', submissionId=s2, logId=foreign['emailLogs'][0]['logId'])
    preview('delete_email_log', submissionId=s2, logId=letter['logId'])
    check('email log delete preview deletes nothing', ids(full(s2)['emailLogs']) == ids(before['emailLogs']))
    check('deleting another email has no warning', 'warning' not in do('delete_email_log', submissionId=s2, logId=other_mail['logId']))
    check('deleting a decision letter warns about the page of the author', 'author' in do('delete_email_log', submissionId=s2, logId=letter['logId']).get('warning', ''))
    check('delete_email_log removes those entries only', ids(full(s2)['emailLogs']) == ids(before['emailLogs']) - {letter['logId'], other_mail['logId']})
check('deleting log entries leaves the submission as it was', do('get_submission', submissionId=s2) == state)
db_check = subprocess.run([*PHP, '-r', f"""
require 'tools/bootstrap.php';
use Illuminate\\Support\\Facades\\DB;
$rows = DB::table('mcp_ojs_audit')->where('submission_id', {s2})->whereIn('tool', ['delete_event_log', 'delete_email_log'])->where('result', 'success')->pluck('details')->all();
echo json_encode(['orphans' => DB::table('event_log_settings')->where('log_id', {ev['logId']})->count(), 'audit' => array_map(fn ($d) => json_decode($d, true), $rows)]) . "\\n";
"""], capture_output=True, text=True)
db_lines = [l for l in db_check.stdout.splitlines() if l.startswith('{')]
db_data = json.loads(db_lines[-1]) if db_lines else {}
check('the settings of a deleted entry go with it', db_data.get('orphans') == 0, db_data)
check('MCP audit log records each deletion by ID only',
      len(db_data.get('audit', [])) == 3 and all(set(a) == {'journal', 'submissionId', 'logId'} for a in db_data['audit']), db_data)

print(f'\n{passed} passed, {fails} failed')
sys.exit(1 if fails else 0)
