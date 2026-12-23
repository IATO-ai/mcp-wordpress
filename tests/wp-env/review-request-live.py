#!/usr/bin/env python3
"""
The review request (1.26.0) against a real site. Driven by review-request-live.sh,
which makes the users (env: BASE, KEY, PREFIX, STAMP), installs the test mu-plugin
and cleans up. Exit code 1 if any check fails.
"""
import base64, hashlib, html, json, os, re, secrets, subprocess, sys, threading, time, urllib.error, urllib.parse, urllib.request
from http.cookiejar import CookieJar

REPO = os.environ.get('WPENV_DIR') or os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..'))
SVC = os.environ.get('WPENV_SVC', 'cli')
BASE = os.environ.get('BASE', 'http://localhost:8888').rstrip('/')
MSG = BASE + '/wp-json/iato-mcp/v1/message'
REST_ROLLBACK = BASE + '/wp-json/iato-mcp/v1/rollback'
PREFIX = os.environ.get('PREFIX', 'wp_')
STAMP = os.environ.get('STAMP', '0')
KEY = os.environ.get('KEY', '')
CB = 'https://claude.ai/api/mcp/auth_callback'
REVIEW_URL = 'https://wordpress.org/support/plugin/iato-mcp/reviews/#new-post'
HELP_URL = 'https://wordpress.org/support/plugin/iato-mcp/'
MARK = 'iato-mcp-review-request'
NEVER_TOLD = ['review on wordpress.org', 'wordpress.org/support/plugin/iato-mcp', 'write a review', "don't ask again", 'iato_mcp_review', 'iato_mcp_show_review_request', 'review request']
DAY = 86400
passes, fails = 0, []
SEEN = []  # every answer an AI client got


def record(name, ok, detail=None):
    global passes
    if ok:
        passes += 1
        print(f'  PASS  {name}')
    else:
        fails.append(name)
        print(f'  FAIL  {name}: {json.dumps(detail, default=str)[:700]}')
    sys.stdout.flush()


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


def http(method, url, body=None, headers=None, opener=None):
    h = dict(headers or {})
    data = None
    if isinstance(body, (dict, list)):
        data = json.dumps(body).encode()
        h.setdefault('Content-Type', 'application/json')
    elif isinstance(body, str):
        data = body.encode()
        h.setdefault('Content-Type', 'application/x-www-form-urlencoded')
    req = urllib.request.Request(url, data=data, method=method, headers=h)
    try:
        r = (opener or urllib.request.build_opener(NoRedirect)).open(req, timeout=120)
        return r.status, {k.lower(): v for k, v in r.headers.items()}, r.read().decode(errors='replace')
    except urllib.error.HTTPError as e:
        return e.code, {k.lower(): v for k, v in e.headers.items()}, e.read().decode(errors='replace')


def parsed(raw):
    try:
        return json.loads(raw)
    except ValueError:
        return {'_raw': raw[:300]}


def wp(*args):
    r = subprocess.run(['npx', '@wordpress/env', 'run', SVC, 'wp', *args], cwd=REPO, capture_output=True, text=True, stdin=subprocess.DEVNULL)
    return '\n'.join(l.strip('\r') for l in r.stdout.splitlines() if l and not l.startswith(('ℹ', '✔'))).strip()


def db(sql):
    return wp('db', 'query', sql, '--skip-column-names')


def login(user, pw):
    jar = CookieJar()
    op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), NoRedirect)
    http('GET', BASE + '/wp-login.php', opener=op)
    st, _, _ = http('POST', BASE + '/wp-login.php', urllib.parse.urlencode({'log': user, 'pwd': pw, 'wp-submit': 'Log In', 'redirect_to': BASE + '/wp-admin/', 'testcookie': '1'}), opener=op)
    return op if 302 == st and any(c.name.startswith('wordpress_logged_in') for c in jar) else None


# ── The review request's options ─────────────────────────────────────────

def state():
    out = {}
    for line in db(f"SELECT option_name, option_value FROM {PREFIX}options WHERE option_name LIKE 'iato\\_mcp\\_review\\_%'").splitlines():
        name, _, value = line.partition('\t')
        out[name.replace('iato_mcp_review_', '')] = value
    done = out.get('done', '')
    if done:
        a = re.search(r's:6:"answer";s:\d+:"(\w+)"', done)
        u = re.search(r's:7:"user_id";i:(\d+)', done)
        out['answer'] = a.group(1) if a else '?'
        out['answered_by'] = int(u.group(1)) if u else -1
    return out


def count():
    v = db(f"SELECT option_value FROM {PREFIX}options WHERE option_name = 'iato_mcp_review_changes'")
    return int(v) if v.strip().lstrip('-').isdigit() else None


def set_option(name, value):
    db(f"INSERT INTO {PREFIX}options (option_name, option_value, autoload) VALUES ('{name}', '{value}', 'yes') ON DUPLICATE KEY UPDATE option_value = '{value}'")


def set_ago(name, seconds):
    db(f"UPDATE {PREFIX}options SET option_value = UNIX_TIMESTAMP() - {int(seconds)} WHERE option_name = '{name}'")


def forget(*names):
    db(f"DELETE FROM {PREFIX}options WHERE option_name IN ({', '.join(repr(n) for n in names)})")


def user_id(login_name):
    return int(db(f"SELECT ID FROM {PREFIX}users WHERE user_login = '{login_name}'") or 0)


# ── MCP ──────────────────────────────────────────────────────────────────

class Conn:
    def __init__(self, auth):
        self.auth = auth

    def rpc(self, method, params=None):
        st, hd, raw = http('POST', MSG, {'jsonrpc': '2.0', 'id': 1, 'method': method, 'params': params or {}}, {'Authorization': self.auth})
        SEEN.append(raw)
        return st, parsed(raw)

    def call(self, tool, args=None):
        st, body = self.rpc('tools/call', {'name': tool, 'arguments': args or {}})
        if 200 != st or 'result' not in body:
            return {'isError': True, 'error': 'http', 'status': st, 'body': body}
        text = body['result']['content'][0]['text']
        data = parsed(text)
        if not isinstance(data, dict):
            data = {'value': data}
        if body['result'].get('isError'):
            data['isError'] = True
        return data


def receipts(r):
    out = list(r.get('change_receipts') or [])
    if r.get('change_receipt'):
        out.append(r['change_receipt'])
    return out


def receipt_for(r, field):
    for rc in receipts(r):
        if rc.get('field') == field:
            return rc.get('change_id')
    return None


def rest_rollback(change_id, dry_run=False):
    before = db(f"SELECT IFNULL(before_value, '__null__') FROM {PREFIX}iato_change_receipts WHERE change_id = '{change_id}'")
    body = {'change_id': change_id, 'before_value': None if '__null__' == before else before}
    if dry_run:
        body['dry_run'] = True
    st, _, raw = http('POST', REST_ROLLBACK, body, {'Authorization': 'Bearer ' + KEY})
    SEEN.append(raw)
    return st, parsed(raw)


def oauth_connection(approver):
    st, _, raw = http('POST', BASE + '/oauth/register', {'client_name': 'review-live-' + STAMP, 'redirect_uris': [CB], 'grant_types': ['authorization_code', 'refresh_token'], 'response_types': ['code'], 'token_endpoint_auth_method': 'none'})
    client = parsed(raw).get('client_id', '')
    verifier = secrets.token_urlsafe(48)
    challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).rstrip(b'=').decode()
    url = f'{BASE}/oauth/authorize?' + urllib.parse.urlencode({'response_type': 'code', 'client_id': client, 'redirect_uri': CB, 'state': 's', 'code_challenge': challenge, 'code_challenge_method': 'S256', 'resource': MSG})
    page = http('GET', url, opener=approver)[2]
    nonce = re.search(r'name="_wpnonce" value="([^"]+)"', page)
    _, hd, _ = http('POST', url, urllib.parse.urlencode({'_wpnonce': nonce.group(1) if nonce else '', 'decision': 'approve', 'preset': 'full'}), opener=approver)
    code = dict(urllib.parse.parse_qsl(urllib.parse.urlparse(hd.get('location', '')).query)).get('code', '')
    st, _, raw = http('POST', BASE + '/oauth/token', urllib.parse.urlencode({'grant_type': 'authorization_code', 'code': code, 'redirect_uri': CB, 'client_id': client, 'code_verifier': verifier, 'resource': MSG}))
    token = parsed(raw).get('access_token', '')
    grant = db(f"SELECT grant_id FROM {PREFIX}iato_mcp_oauth_grants WHERE client_id='{client}' ORDER BY granted_at DESC, id DESC LIMIT 1")
    return Conn('Bearer ' + token) if token else None, grant


# ── Pages ────────────────────────────────────────────────────────────────

SCREENS = {
    'dashboard': '/wp-admin/index.php',
    'general': '/wp-admin/options-general.php?page=iato-mcp',
    'connections': '/wp-admin/options-general.php?page=iato-mcp&tab=connections',
    'diagnostics': '/wp-admin/options-general.php?page=iato-mcp&tab=diagnostics',
    'assets': '/wp-admin/options-general.php?page=iato-mcp&tab=assets',
    'posts': '/wp-admin/edit.php',
    'plugins': '/wp-admin/plugins.php',
    'wizard': '/wp-admin/admin.php?page=iato-mcp-setup',
    'front': '/',
}
WHERE = ['dashboard', 'general', 'connections', 'diagnostics', 'assets']


def page(op, path):
    return http('GET', BASE + path, opener=op)[2]


def notice(raw):
    m = re.search(r'<div class="notice notice-info ' + MARK + r'".*?</div>', raw, re.S)
    return m.group(0) if m else ''


def links(block):
    """(href, visible text, every attribute) of each link, as a browser would follow it."""
    out = []
    for attrs, inner in re.findall(r'<a ([^>]*)>(.*?)</a>', block, re.S):
        href = re.search(r'href="([^"]+)"', attrs)
        seen = re.sub(r'<span class="screen-reader-text">.*?</span>', '', inner, flags=re.S)
        out.append((html.unescape(href.group(1)) if href else '', html.unescape(re.sub(r'<[^>]+>', '', seen)).strip(), attrs))
    return out


def text_of(block):
    block = re.sub(r'<span class="screen-reader-text">.*?</span>|<script.*?</script>', '', block, flags=re.S)
    return re.sub(r'\s+', ' ', html.unescape(re.sub(r'<[^>]+>', ' ', block))).strip()


def shown(op, where='dashboard'):
    return MARK in page(op, SCREENS[where])


# ═════════════════════════════════════════════════════════════════════════

site_key = Conn('Bearer ' + KEY)
admin = login('admin', os.environ.get('ADMIN_LOGIN_PW', 'password'))
admin2 = login('rr-admin2', f'pw-rr-admin2-{STAMP}')
admin3 = login('rr-admin3', f'pw-rr-admin3-{STAMP}')
editor = login('rr-editor', f'pw-rr-editor-{STAMP}')
if not (admin and admin2 and admin3 and editor):
    raise SystemExit('could not log in every user')
ADMIN, ADMIN2 = user_id('admin'), user_id('rr-admin2')
print(f'Review request live checks on {BASE}')

print('\n== A fresh site starts at zero')
receipt_rows = int(db(f'SELECT COUNT(*) FROM {PREFIX}iato_change_receipts') or 0)
st0 = state()
record('the site already has receipts from before this version', receipt_rows > 0, receipt_rows)
record('and the request has counted nothing', {} == st0, st0)
dash = page(admin, SCREENS['dashboard'])
wizard_on = db(f"SELECT option_value FROM {PREFIX}options WHERE option_name = 'iato_mcp_show_wizard'") and not db(f"SELECT option_value FROM {PREFIX}options WHERE option_name = 'iato_mcp_wizard_dismissed'")
record('the setup notice shows before any counted change', ('Ready to Connect' in dash) == bool(wizard_on), {'wizard_on': wizard_on})
record('no request', MARK not in dash)

print('\n== What counts')
init_st, init = site_key.rpc('initialize', {'protocolVersion': '2025-06-18', 'capabilities': {}, 'clientInfo': {'name': 'review-live', 'version': '1'}})
site_key.rpc('tools/list')
a = site_key.call('create_post', {'title': f'review-live A {STAMP}', 'content': '<p>A</p>', 'excerpt': 'old excerpt', 'status': 'draft'})
post_a = a.get('id') or a.get('post_id')
create_a = receipt_for(a, 'create')
record('create_post counts one', not a.get('isError') and 1 == count(), {'r': a, 'count': count()})
st = state()
record('and stores when, and that it was a change', st.get('first', '').isdigit() and 'change' == st.get('last'), st)
record('the setup notice is gone once a change is counted', 'Ready to Connect' not in page(admin, SCREENS['dashboard']))
two = site_key.call('update_post', {'id': post_a, 'title': f'review-live A2 {STAMP}', 'excerpt': 'new excerpt'})
title_1, excerpt_1 = receipt_for(two, 'title'), receipt_for(two, 'excerpt')
record('one update_post with two fields counts once', title_1 and excerpt_1 and 2 == count(), {'r': two, 'count': count()})
site_key.call('update_post', {'id': post_a, 'title': 'not stored', 'dry_run': True})
site_key.call('update_post', {'id': 999999999, 'title': 'no such post'})
same = site_key.call('update_post', {'id': post_a, 'title': f'review-live A2 {STAMP}'})
site_key.call('get_post', {'id': post_a})
record('a dry run, an error, an unchanged title and a read count nothing', 2 == count() and not receipts(same), {'count': count(), 'same': same})

print('\n== Rollbacks')
r = site_key.call('rollback', {'change_id': title_1})
record('the rollback tool takes one off', not r.get('isError') and 1 == count() and 'rollback' == state().get('last'), {'r': r, 'count': count(), 'state': state()})
st_rest, r = rest_rollback(excerpt_1, dry_run=True)
record('a REST rollback dry run takes nothing off', 200 == st_rest and 1 == count(), {'status': st_rest, 'r': r, 'count': count()})
st_rest, r = rest_rollback(excerpt_1)
record('a REST rollback takes one off', 200 == st_rest and 0 == count(), {'status': st_rest, 'r': r, 'count': count()})
r = site_key.call('rollback', {'change_id': title_1})
record('a rollback that is refused takes nothing off', r.get('isError') and 0 == count(), {'r': r, 'count': count()})
r = site_key.call('rollback', {'change_id': create_a, 'force': True})
record('a rollback at zero stays at zero', not r.get('isError') and 0 == count(), {'r': r, 'count': count()})

b = site_key.call('create_post', {'title': f'review-live B {STAMP}', 'content': '<p>B</p>', 'status': 'draft'})
post_b = b.get('id') or b.get('post_id')
results = []


def write(i):
    results.append(site_key.call('update_post', {'id': post_b, 'title': f'review-live B {i} {STAMP}'}))


threads = [threading.Thread(target=write, args=(i,)) for i in range(20)]
for t in threads:
    t.start()
for t in threads:
    t.join()
ok_writes = sum(1 for x in results if not x.get('isError') and receipts(x))
record('20 writes at the same moment all count', 20 == ok_writes and 21 == count(), {'ok': ok_writes, 'count': count(), 'errors': [x for x in results if x.get('isError')][:2]})

oauth, grant = oauth_connection(admin2)
record('an OAuth connection approved by a second administrator', oauth is not None and bool(grant), grant)
if oauth:
    oauth.rpc('initialize', {'protocolVersion': '2025-06-18', 'capabilities': {}, 'clientInfo': {'name': 'review-live', 'version': '1'}})
    oauth.rpc('tools/list')
    r = oauth.call('update_post', {'id': post_b, 'title': f'review-live B oauth {STAMP}'})
    record('its writes count too', not r.get('isError') and 22 == count(), {'r': r, 'count': count()})
    approved_by = db(f"SELECT approved_by FROM {PREFIX}iato_mcp_oauth_grants WHERE grant_id = '{grant}'")
    record('the grant names that administrator', str(ADMIN2) == approved_by, approved_by)

print('\n== Who sees it, and where')
set_ago('iato_mcp_review_first', 8 * DAY)
users = {'admin (owns the site key)': (admin, True), 'rr-admin2 (approved the OAuth connection)': (admin2, True), 'rr-admin3 (approved nothing)': (admin3, False), 'rr-editor': (editor, False)}
for name, (op, sees) in users.items():
    seen = {where: MARK in page(op, path) for where, path in SCREENS.items()}
    want = {where: sees and where in WHERE for where in SCREENS}
    record(f'{name}: ' + ('the Dashboard and every settings tab, nothing else' if sees else 'nowhere'), seen == want, {k: v for k, v in seen.items() if v != want[k]})
st = state()
record('showing it starts the 14 days', st.get('shown', '').isdigit() and abs(int(st['shown']) - int(time.time())) < 600, st)
dash = page(admin, SCREENS['dashboard'])
block = notice(dash)
record('the text is the brief\'s, with the count', 'IATO MCP has made 22 changes on this site. If it is saving you time, a short review on WordPress.org helps other people find it.' in text_of(block), text_of(block))
settings = page(admin, SCREENS['general'])
record('on the settings page it is below the tabs', 0 < settings.find('nav-tab-wrapper') < settings.find(MARK) < settings.find('<form method="post" action="options.php"'), [settings.find('nav-tab-wrapper'), settings.find(MARK)])
found = links(block)
record('four links: Write a review, Get help, Don\'t ask again, close', [t for _, t, _ in found] == ['Write a review', 'Get help', "Don't ask again", ''], [t for _, t, _ in found])
record('the two that open a new tab say so to screen readers', 2 == block.count('(opens in a new tab)') and 'Dismiss this notice.' in block)
write_link, help_link, decline_link, close_link = (found + [('', '', '')] * 4)[:4]
record('Write a review opens a new tab through admin-post.php', 'target="_blank"' in write_link[2] and 'noopener' in write_link[2] and 'action=iato_mcp_review_answer&answer=review&_wpnonce=' in write_link[0], write_link)
record('Get help goes straight to the support forum, in a new tab', HELP_URL == help_link[0] and 'target="_blank"' in help_link[2], help_link)
record('close is the notice\'s own button', 'notice-dismiss' in close_link[2] and 'answer=dismiss' in close_link[0], close_link)

print('\n== Never with another IATO MCP notice')
set_option('iato_mcp_oauth_legacy_notice', '1')
dash = page(admin, SCREENS['dashboard'])
record('a setup or problem notice comes first, on the Dashboard', 'connected through OAuth before version 1.13.0' in dash and MARK not in dash)
record('and on the settings page', MARK not in page(admin, SCREENS['general']))
forget('iato_mcp_oauth_legacy_notice')
record('it is back once that notice is gone', shown(admin))
gone = page(admin, '/wp-admin/options-general.php?page=iato-mcp&tab=connections&connection=app:no-such-uuid')
record('a notice inside a tab keeps it away', 'That connection no longer exists.' in gone and MARK not in gone)
saved = page(admin, '/wp-admin/options-general.php?page=iato-mcp&updated=1')
record('so does "Settings saved"', 'Settings saved.' in saved and MARK not in saved)

print('\n== When')
set_ago('iato_mcp_review_first', 6 * DAY)
record('not before 7 days', not shown(admin))
set_ago('iato_mcp_review_first', 8 * DAY)
set_option('iato_mcp_review_changes', '9')
record('not with 9 changes', not shown(admin))
set_option('iato_mcp_review_changes', '22')
set_option('iato_mcp_review_last', 'rollback')
record('not when the last change was a rollback', not shown(admin))
set_option('iato_mcp_review_last', 'change')
set_option('iato_test_review_nag', '1')
record('not with DISABLE_NAG_NOTICES', not shown(admin) and not shown(admin, 'general'))
forget('iato_test_review_nag')
set_option('iato_test_review_filter_off', '1')
record('not when iato_mcp_show_review_request says no', not shown(admin))
forget('iato_test_review_filter_off')
record('and back with all of them right', shown(admin))

print('\n== Answers, without JavaScript')
ref = {'Referer': BASE + SCREENS['dashboard']}
st_bad, _, body_bad = http('GET', decline_link[0][:-4] + 'xxxx', headers=ref, opener=admin)
record('a bad nonce is refused', 403 == st_bad and 'answer' not in state(), st_bad)
nonce = re.search(r'iato-test-nonce:([0-9a-f]+)', page(editor, '/wp-admin/index.php?iato_test_nonce=1'))
st_ed, _, body_ed = http('GET', f'{BASE}/wp-admin/admin-post.php?action=iato_mcp_review_answer&answer=decline&_wpnonce={nonce.group(1) if nonce else ""}', headers=ref, opener=editor)
record('an editor with a nonce of their own is refused', nonce is not None and 403 == st_ed and 'answer' not in state(), [st_ed, body_ed[:120]])
st_no, _, _ = http('GET', write_link[0].replace('answer=review', 'answer=help'), headers=ref, opener=admin)
record('Get help is no answer the handler takes', 403 == st_no or 400 == st_no)
record('viewing pages and Get help do not end it', 'answer' not in state() and shown(admin))

st_d, hd_d, _ = http('GET', decline_link[0], headers=ref, opener=admin)
st = state()
record("Don't ask again ends it and goes back", 302 == st_d and BASE + SCREENS['dashboard'] == hd_d.get('location') and 'decline' == st.get('answer') and ADMIN == st.get('answered_by'), [st_d, hd_d.get('location'), st])
record('for every administrator', not shown(admin) and not shown(admin2) and not shown(admin2, 'general'))
before = count()
site_key.call('update_post', {'id': post_b, 'title': f'review-live B after {STAMP}'})
record('and counting stops', before == count(), [before, count()])

wp('plugin', 'deactivate', 'mcp-wordpress')
wp('plugin', 'activate', 'mcp-wordpress')
db(f"UPDATE {PREFIX}options SET option_value = '1.25.0' WHERE option_name = 'iato_mcp_db_version'")
dash = page(admin, SCREENS['dashboard'])
st = state()
version = db(f"SELECT option_value FROM {PREFIX}options WHERE option_name = 'iato_mcp_db_version'")
record('an update (deactivate, activate, migrations) does not bring it back', '1.26.0' == version and 'decline' == st.get('answer') and MARK not in dash and 'Ready to Connect' not in dash, [version, st.get('answer'), MARK in dash, 'Ready to Connect' in dash])

forget('iato_mcp_review_done', 'iato_mcp_review_shown')
block = notice(page(admin, SCREENS['dashboard']))
write_link = (links(block) + [('', '', '')])[0]
st_w, hd_w, _ = http('GET', write_link[0], headers=ref, opener=admin)
st = state()
record('Write a review ends it and goes to the review form', 302 == st_w and REVIEW_URL == hd_w.get('location') and 'review' == st.get('answer'), [st_w, hd_w.get('location'), st])
record('without sending the admin address along', 'no-referrer' == hd_w.get('referrer-policy'), hd_w.get('referrer-policy'))
st_again, _, _ = http('GET', decline_link[0], headers=ref, opener=admin)
record('the first answer wins', 'review' == state().get('answer'))

forget('iato_mcp_review_done', 'iato_mcp_review_shown')
block = notice(page(admin2, SCREENS['general']))
close_link = (links(block) + [('', '', '')] * 4)[3]
st_c, hd_c, _ = http('GET', close_link[0], headers={'Referer': BASE + SCREENS['general']}, opener=admin2)
st = state()
record('close ends it too, for the administrator who closed it', 302 == st_c and BASE + SCREENS['general'] == hd_c.get('location') and 'dismiss' == st.get('answer') and ADMIN2 == st.get('answered_by'), [st_c, hd_c.get('location'), st])
record('and for the others', not shown(admin))

print('\n== It ends by itself')
forget('iato_mcp_review_done', 'iato_mcp_review_shown')
record('shown again once the answer is gone', shown(admin))
set_ago('iato_mcp_review_shown', 13 * DAY)
record('still there after 13 days', shown(admin))
set_ago('iato_mcp_review_shown', 14 * DAY + 60)
dash = page(admin, SCREENS['dashboard'])
st = state()
record('gone after 14 days, for good', MARK not in dash and 'expired' == st.get('answer') and 0 == st.get('answered_by'), st)

print('\n== Nothing reaches the AI client')
leaks = [n for n in NEVER_TOLD for raw in SEEN if n in raw.lower()]
record(f'{len(SEEN)} answers (initialize, tools/list, tools/call, REST rollback) say nothing about it', not leaks and len(SEEN) >= 35, sorted(set(leaks)))
record('initialize answered', 200 == init_st and 'instructions' in json.dumps(init))

print(f'\n{passes} passed, {len(fails)} failed')
for f in fails:
    print('  - ' + f)
sys.exit(1 if fails else 0)
