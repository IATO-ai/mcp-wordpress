#!/usr/bin/env python3
"""
The link check and the connection emails (1.25.0) against a real site. Driven by
link-check-live.sh, which makes the credentials (env: BASE, KEY, PREFIX, PW_LINK,
UUID_LINK), installs the mail catcher and cleans up. Exit code 1 if any check fails.
"""
import base64, hashlib, json, os, re, secrets, subprocess, sys, urllib.error, urllib.parse, urllib.request
from html.parser import HTMLParser
from http.cookiejar import CookieJar

REPO = os.environ.get('WPENV_DIR') or os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..'))
SVC = os.environ.get('WPENV_SVC', 'cli')
BASE = os.environ.get('BASE', 'http://localhost:8888').rstrip('/')
MSG = BASE + '/wp-json/iato-mcp/v1/message'
PREFIX = os.environ.get('PREFIX', 'wp_')
CB = 'https://claude.ai/api/mcp/auth_callback'
PART = os.environ.get('ONLY', '')
T = 'link-live-' + (PART or 'all')
APPROVED = ['news.example.org', '*.cdn.example.net']
passes, fails = 0, []


def record(name, ok, detail=None):
    global passes
    if ok:
        passes += 1
        print(f'  PASS  {name}')
    else:
        fails.append(name)
        print(f'  FAIL  {name}: {json.dumps(detail, default=str)[:700]}')
    sys.stdout.flush()


# ── HTTP and WP-CLI ──────────────────────────────────────────────────────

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


def php(code):
    """Run PHP as the administrator; what it echoes last, as JSON where it is JSON."""
    out = wp('eval', code, '--user=admin')
    last = out.splitlines()[-1] if out else ''
    try:
        return json.loads(last)
    except ValueError:
        return last


def db(sql):
    return wp('db', 'query', sql, '--skip-column-names')


def login(user, pw):
    jar = CookieJar()
    op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), NoRedirect)
    http('GET', BASE + '/wp-login.php', opener=op)
    st, _, _ = http('POST', BASE + '/wp-login.php', urllib.parse.urlencode({'log': user, 'pwd': pw, 'wp-submit': 'Log In', 'redirect_to': BASE + '/wp-admin/', 'testcookie': '1'}), opener=op)
    return op if 302 == st and any(c.name.startswith('wordpress_logged_in') for c in jar) else None


# ── A connection ─────────────────────────────────────────────────────────

class Conn:
    def __init__(self, name, key, auth, address):
        self.name, self.key, self.auth, self.address = name, key, auth, address

    def rpc(self, method, params=None):
        st, hd, raw = http('POST', MSG, {'jsonrpc': '2.0', 'id': 1, 'method': method, 'params': params or {}}, {'Authorization': self.auth})
        return st, hd, parsed(raw)

    def call(self, tool, args=None):
        st, _, body = self.rpc('tools/call', {'name': tool, 'arguments': args or {}})
        if 200 != st or 'result' not in body:
            return {'isError': True, 'error': 'http', 'status': st, 'body': body}
        text = body['result']['content'][0]['text']
        try:
            data = json.loads(text)
        except ValueError:
            data = {'text': text}
        if not isinstance(data, dict):
            data = {'value': data}
        if body['result'].get('isError'):
            data['isError'] = True
        return data


def held(r):
    return bool(r.get('isError')) and 'connection_link_held' == r.get('error') and 'unapproved_links' == r.get('reason')


def okay(r):
    return not r.get('isError')


# ── The Connections tab ──────────────────────────────────────────────────

class Form(HTMLParser):
    """The fields of #iato-connection-form, the way a browser would send them."""

    def __init__(self, raw):
        super().__init__()
        self.inside, self.area = False, None
        self.hidden, self.preset, self.tools, self.meta, self.limit = {}, '', set(), None, None
        self.mode, self.domains, self.email, self.nonce = None, None, None, ''
        self.feed(raw)

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if 'button' == tag and 'iato-link-scan' == a.get('id'):
            self.nonce = a.get('data-nonce', '')
        if 'form' == tag:
            self.inside = 'iato-connection-form' == a.get('id')
        if not self.inside:
            return
        if 'textarea' == tag and a.get('name') in ('meta_keys', 'domains'):
            self.area = a['name']
            setattr(self, 'meta' if 'meta_keys' == a['name'] else 'domains', '')
        if 'input' != tag:
            return
        if 'hidden' == a.get('type'):
            self.hidden[a['name']] = a.get('value', '')
        elif 'preset' == a.get('name') and 'checked' in a:
            self.preset = a['value']
        elif 'link_mode' == a.get('name') and 'checked' in a:
            self.mode = a['value']
        elif 'tools[]' == a.get('name') and 'checked' in a and 'disabled' not in a:
            self.tools.add(a['value'])
        elif 'daily_limit' == a.get('name'):
            self.limit = a.get('value', '')
        elif 'notify_email' == a.get('name'):
            self.email = a.get('value', '')

    def handle_endtag(self, tag):
        if 'form' == tag:
            self.inside = False
        if 'textarea' == tag:
            self.area = None

    def handle_data(self, data):
        if 'meta_keys' == self.area:
            self.meta += data
        elif 'domains' == self.area:
            self.domains += data


def tab(key):
    return http('GET', f'{BASE}/wp-admin/options-general.php?' + urllib.parse.urlencode({'page': 'iato-mcp', 'tab': 'connections', 'connection': key}), opener=admin)[2]


def save(key, preset=None, tools=None, mode=None, domains=None, email=None, found=()):
    """Send the form back with changes. Returns the page it lands on."""
    f = Form(tab(key))
    fields = list(f.hidden.items()) + [('preset', preset or f.preset or 'full')]
    fields += [('tools[]', t) for t in sorted(f.tools if tools is None else tools)]
    if f.meta is not None:
        fields.append(('meta_keys', f.meta))
    if f.limit is not None:
        fields.append(('daily_limit', f.limit))
    fields.append(('link_mode', mode if mode is not None else (f.mode or 'off')))
    fields.append(('domains', '\n'.join(domains) if domains is not None else (f.domains or '')))
    fields += [('domains_found[]', d) for d in found]
    fields.append(('notify_email', email if email is not None else (f.email or '')))
    st, hd, _ = http('POST', BASE + '/wp-admin/admin-post.php', urllib.parse.urlencode(fields), opener=admin)
    return http('GET', hd['location'], opener=admin)[2] if 302 == st else ''


def policy(key):
    raw = db(f"SELECT policy FROM {PREFIX}iato_mcp_connections WHERE connection_key='{key}'")
    try:
        return json.loads(raw)
    except ValueError:
        return {}


def set_links(c, mode, domains=APPROVED, email=None):
    save(c.key, mode=mode, domains=list(domains), email=c.address if email is None else email)
    p = policy(c.key)
    want = {'mode': mode, 'domains': sorted(d.lower() for d in domains)} if (mode != 'off' or domains) else None
    if p.get('links') != want:
        raise SystemExit(f'the form did not set the link check on {c.key}: {p}')


# ── OAuth ────────────────────────────────────────────────────────────────

def register(name):
    return parsed(http('POST', BASE + '/oauth/register', {'client_name': name, 'redirect_uris': [CB], 'grant_types': ['authorization_code', 'refresh_token'], 'response_types': ['code'], 'token_endpoint_auth_method': 'none'})[2]).get('client_id')


def authorize(client, preset='full'):
    verifier = secrets.token_urlsafe(48)
    challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).rstrip(b'=').decode()
    url = f'{BASE}/oauth/authorize?' + urllib.parse.urlencode({'response_type': 'code', 'client_id': client, 'redirect_uri': CB, 'state': 's', 'code_challenge': challenge, 'code_challenge_method': 'S256', 'resource': MSG})
    page = http('GET', url, opener=admin)[2]
    nonce = re.search(r'name="_wpnonce" value="([^"]+)"', page)
    _, hd, _ = http('POST', url, urllib.parse.urlencode({'_wpnonce': nonce.group(1) if nonce else '', 'decision': 'approve', 'preset': preset}), opener=admin)
    code = dict(urllib.parse.parse_qsl(urllib.parse.urlparse(hd.get('location', '')).query)).get('code', '')
    st, _, raw = http('POST', BASE + '/oauth/token', urllib.parse.urlencode({'grant_type': 'authorization_code', 'code': code, 'redirect_uri': CB, 'client_id': client, 'code_verifier': verifier, 'resource': MSG}))
    grant = db(f"SELECT grant_id FROM {PREFIX}iato_mcp_oauth_grants WHERE client_id='{client}' ORDER BY granted_at DESC, id DESC LIMIT 1") if 200 == st else ''
    return page, parsed(raw), grant


# ── Site state and mail ──────────────────────────────────────────────────

def b64(text):
    return base64.b64encode(text.encode()).decode()


def person_post(title, content, status='draft'):
    """A post an administrator wrote in wp-admin, who may store any markup."""
    return int(php(f'echo wp_insert_post( [ "post_status" => "{status}", "post_title" => "{T} {title}", "post_content" => base64_decode( "{b64(content)}" ), "post_author" => 1 ] );'))


def post_row(post_id):
    return php(f'$p = get_post( {int(post_id)} ); echo wp_json_encode( $p ? [ "status" => $p->post_status, "date_gmt" => $p->post_date_gmt ] : null );')


def mark():
    return int(db(f'SELECT COALESCE(MAX(option_id),0) FROM {PREFIX}options') or 0)


def mail_since(since, c=None):
    """Mail kept by the catcher after the mark; for one connection, by its address or its key in the body."""
    rows = php(f'''global $wpdb; $out = [];
        foreach ( $wpdb->get_results( "SELECT option_id, option_name, option_value FROM {{$wpdb->options}} WHERE option_id > {int(since)} ORDER BY option_id" ) as $r ) {{
            $v = maybe_unserialize( $r->option_value );
            if ( str_starts_with( $r->option_name, "iato_test_mail_" ) && is_array( $v ) ) {{ $out[] = $v; }}
        }}
        echo wp_json_encode( $out );''')
    rows = rows if isinstance(rows, list) else []
    if c is None:
        return rows
    keys = (c.key, urllib.parse.quote(c.key, safe=''))
    return [m for m in rows if m['to'] == c.address or any(k in m['message'] for k in keys)]


def new_post_id(r):
    return int((r.get('post_ids') or [0])[0] or r.get('target_id') or 0)


# ── One kind of connection ───────────────────────────────────────────────

def run_kind(c):
    print(f'\n== {c.name} ==')
    set_links(c, 'hold')
    record(f'{c.name}: the instructions name the approved domains', 'news.example.org' in json.dumps(c.rpc('initialize', {'protocolVersion': '2025-06-18', 'capabilities': {}, 'clientInfo': {'name': 't', 'version': '1'}})[2]))

    # Each way an address can sit in a post.
    cases = {
        'an image': ('create', '<p>Look</p><img src="https://img.evil.example/a.png" alt="x">', 'img.evil.example'),
        'a protocol-relative link': ('create', '<p><a href="//proto.evil.example/x">read</a></p>', 'proto.evil.example'),
        'an address in the text': ('create', '<p>Source: https://text.evil.example/article</p>', 'text.evil.example'),
        'a look-alike host': ('create', '<p><a href="https://news.example.org.attacker.example/">news</a></p>', 'news.example.org.attacker.example'),
        'an embed block': ('create', '<!-- wp:embed {"url":"https://video.evil.example/v/1"} --><figure class="wp-block-embed"></figure><!-- /wp:embed -->', 'video.evil.example'),
    }
    for what, (_, content, host) in cases.items():
        since = mark()
        r = c.call('create_post', {'title': f'{T} {what}', 'content': content, 'status': 'publish'})
        pid = new_post_id(r)
        row = post_row(pid) if pid else None
        record(f'{c.name}: {what} is held', held(r) and host in r.get('unapproved', []) and row and 'draft' == row['status'], {'r': r, 'row': row})
        if 'an image' == what:
            record(f'{c.name}: the answer carries the receipt', 'change_receipt' in json.dumps(r.get('result', {})), r)
            record(f'{c.name}: a held post keeps no date of its own', row and row['date_gmt'].startswith('0000'), row)
            m = [x for x in mail_since(since, c) if 'kept as a draft' in x['subject']]
            body = m[0]['message'] if m else ''
            record(f'{c.name}: the held post is emailed to the connection\'s address', 1 == len(m) and m[0]['to'] == c.address, mail_since(since))
            record(f'{c.name}: the email lists the address, written so it is no link', 'img[.]evil[.]example' in body and 'img.evil.example' not in body and f'post.php?post={pid}&action=edit' in body and '<img' not in body, body)

    # An iframe a person put in a draft: WordPress's filters take it out of what is saved
    # for the connection, and the text as given still holds it.
    pid = person_post('iframe', '<p>Watch</p><iframe src="https://frame.evil.example/embed" width="560" height="315"></iframe>')
    r = c.call('update_post', {'id': pid, 'status': 'publish'})
    record(f'{c.name}: an iframe is held', held(r) and 'frame.evil.example' in r.get('unapproved', []) and 'draft' == post_row(pid)['status'], r)
    stored = php(f'echo wp_json_encode( str_contains( get_post( {pid} )->post_content, "<iframe" ) );')
    record(f'{c.name}: and the person\'s iframe is still there', True is stored, stored)

    # An Elementor widget.
    r = c.call('create_post', {'title': f'{T} elementor', 'content': '', 'status': 'draft'})
    pid = int(r.get('id') or r.get('post_id') or 0)
    tree = [{'id': 'a1b2c3d', 'elType': 'container', 'settings': {}, 'isInner': False, 'elements': [
        {'id': 'b2c3d4e', 'elType': 'widget', 'widgetType': 'button', 'settings': {'text': 'Go', 'link': {'url': 'https://btn.evil.example/go', 'is_external': '', 'nofollow': ''}}, 'elements': []},
        {'id': 'd4e5f6a', 'elType': 'widget', 'widgetType': 'button', 'settings': {'text': 'Shop', 'link': {'url': 'shop.evil.example/buy', 'is_external': '', 'nofollow': ''}}, 'elements': []}]}]
    w = c.call('update_elementor_data', {'id': pid, 'elementor_data': json.dumps(tree)})
    r = c.call('update_post', {'id': pid, 'status': 'publish'})
    record(f'{c.name}: a link in an Elementor widget is held, one with no scheme too', okay(w) and held(r) and ['btn.evil.example', 'shop.evil.example'] == r.get('unapproved') and 'draft' == post_row(pid)['status'], {'write': w, 'r': r})

    # What passes.
    since = mark()
    own = BASE + '/about/'
    base = urllib.parse.urlparse(BASE)
    www = f'{base.scheme}://www.{base.netloc}/team/'
    r = c.call('create_post', {'title': f'{T} approved', 'status': 'publish', 'content': f'<p><a href="https://news.example.org/story">a</a> <img src="https://img.cdn.example.net/i.png" alt=""> <a href="/contact/">b</a> <a href="{own}">c</a> <a href="{www}">w</a> <a href="mailto:a@b.example">d</a> <span itemscope itemtype="https://schema.org/Thing">t</span></p>'})
    pid = int(r.get('id') or 0)
    record(f'{c.name}: approved, own and relative addresses publish', okay(r) and pid and 'publish' == post_row(pid)['status'], r)
    m = mail_since(since, c)
    record(f'{c.name}: and the publish is emailed, with nothing flagged', 1 == len(m) and 'published' in m[0]['subject'] and 'not approved' not in m[0]['subject'], m)

    # A post that is live already: edits are not checked.
    r = c.call('update_post', {'id': pid, 'content': '<p><a href="https://late.evil.example/">x</a></p>'})
    record(f'{c.name}: an edit to a live post is not checked', okay(r) and 'publish' == post_row(pid)['status'], r)

    # Dry runs.
    before = php(f'echo count( get_posts( [ "post_status" => "any", "numberposts" => -1, "s" => "{T} dry" ] ) );')
    r = c.call('create_post', {'title': f'{T} dry', 'content': '<img src="https://dry.evil.example/i.png" alt="">', 'status': 'publish', 'dry_run': True})
    after = php(f'echo count( get_posts( [ "post_status" => "any", "numberposts" => -1, "s" => "{T} dry" ] ) );')
    record(f'{c.name}: a dry run says it would be held, and makes nothing', held(r) and True is r.get('dry_run') and before == after, {'r': r, 'before': before, 'after': after})

    # Rollback goes through the check: putting a post back live is publishing it.
    pid = person_post('rollback', '<p><a href="https://back.evil.example/">x</a></p>', 'publish')
    r = c.call('update_post', {'id': pid, 'status': 'draft'})
    change = (r.get('change_receipts') or [r.get('change_receipt') or {}])[0].get('change_id', '') if okay(r) else ''
    rb = c.call('rollback', {'change_id': change}) if change else {}
    record(f'{c.name}: a rollback that would put the post back live is held', held(rb) and 'draft' == post_row(pid)['status'], {'update': r, 'rollback': rb})

    # A scheduled post: checked when it is edited, and again just before it goes live.
    later = '2099-01-01 09:00:00'
    r = c.call('create_post', {'title': f'{T} scheduled', 'status': 'publish', 'date': later, 'allow_future': True, 'content': '<p><a href="https://news.example.org/">ok</a></p>'})
    pid = int(r.get('id') or 0)
    record(f'{c.name}: a post with approved links is scheduled', okay(r) and pid and 'future' == post_row(pid)['status'], r)
    r = c.call('update_post', {'id': pid, 'content': '<p><a href="https://sched.evil.example/">x</a></p>'})
    record(f'{c.name}: an edit to a scheduled post is checked', held(r) and 'sched.evil.example' in r.get('unapproved', []) and 'draft' == post_row(pid)['status'], r)
    r = c.call('create_post', {'title': f'{T} scheduled later', 'status': 'publish', 'date': later, 'allow_future': True, 'content': '<p>Nothing yet.</p>'})
    pid = int(r.get('id') or 0)
    # Changed since without the check (as a meta write could), and now due.
    php(f'global $wpdb; $wpdb->update( $wpdb->posts, [ "post_content" => base64_decode( "{b64("<p><img src=\"https://cron.evil.example/i.png\" alt=\"\"></p>")}" ), "post_date" => "2020-01-01 00:00:00", "post_date_gmt" => "2020-01-01 00:00:00" ], [ "ID" => {pid} ] ); clean_post_cache( {pid} ); echo 1;')
    since = mark()
    php(f'do_action( "publish_future_post", {pid} ); echo 1;')
    row = post_row(pid)
    m = [x for x in mail_since(since, c) if 'kept as a draft' in x['subject']]
    record(f'{c.name}: a scheduled post is checked when WordPress publishes it', okay(r) and 'future' == r.get('status') and row and 'draft' == row['status'] and 1 == len(m) and 'due to go live' in m[0]['message'] and 'cron[.]evil[.]example' in m[0]['message'], {'r': r, 'row': row, 'm': m})

    # Notify.
    set_links(c, 'notify')
    since = mark()
    r = c.call('create_post', {'title': f'{T} notify', 'status': 'publish', 'content': '<p><a href="https://notify.evil.example/">x</a> <a href="https://news.example.org/">y</a></p>'})
    pid = int(r.get('id') or 0)
    m = mail_since(since, c)
    record(f'{c.name}: notify publishes', okay(r) and pid and 'publish' == post_row(pid)['status'], r)
    record(f'{c.name}: and emails the address that is not approved', 1 == len(m) and 'not approved' in m[0]['subject'] and 'notify[.]evil[.]example' in m[0]['message'] and 'news[.]example' not in m[0]['message'], m)

    # Off, with an address: every publish is emailed, links unread.
    set_links(c, 'off', [])
    since = mark()
    r = c.call('create_post', {'title': f'{T} off', 'status': 'publish', 'content': '<p><a href="https://off.evil.example/">x</a></p>'})
    m = mail_since(since, c)
    record(f'{c.name}: with the check off it publishes and says so', okay(r) and 1 == len(m) and 'evil' not in m[0]['message'], {'r': r, 'm': m})

    # The first refusal of the day.
    db(f"UPDATE {PREFIX}iato_mcp_connections SET refusal_mailed_day=NULL WHERE connection_key='{c.key}'")
    tools = Form(tab(c.key)).tools
    save(c.key, tools=tools - {'update_custom_css'})
    since = mark()
    r1 = c.call('update_custom_css', {'css': 'a{}', 'dry_run': True})
    r2 = c.call('update_custom_css', {'css': 'a{}', 'dry_run': True})
    m = [x for x in mail_since(since, c) if 'refused' in x['subject']]
    record(f'{c.name}: the first refusal of the day is emailed, once', 'connection_tool_not_allowed' == r1.get('error') == r2.get('error') and 1 == len(m) and 'Tool: update_custom_css' in m[0]['message'], {'r1': r1, 'm': m})
    save(c.key, tools=tools)


# ── Parts ────────────────────────────────────────────────────────────────

admin = login('admin', os.environ.get('ADMIN_LOGIN_PW', 'password'))
if admin is None:
    raise SystemExit('cannot sign in as admin')
db(f"DELETE FROM {PREFIX}options WHERE option_name LIKE '_transient%iato_mcp_oauth_reg_%'")

if 'oauth' == PART:
    client = register('link-live OAuth')
    page, tokens, grant = authorize(client)
    c = Conn('OAuth', 'oauth:' + grant, 'Bearer ' + tokens.get('access_token', ''), 'oauth@link-live.test')
    run_kind(c)
    set_links(c, 'hold', APPROVED + ['extra.example'])

    # A new approval of the same application keeps the link check and the address.
    page, tokens, grant2 = authorize(client, 'publish_and_lock')
    again = policy('oauth:' + grant2)
    record('OAuth: the approval screen says the link check carries over', 'Its preset, link check, approved domains and email address carry over' in page or 'The link check, approved domains and email address of the earlier connection of this application at this address carry over.' in page, page[-2000:])
    # The screen after that starts on the kept preset and says what else carries over (only shown, not approved).
    shown = http('GET', f'{BASE}/oauth/authorize?' + urllib.parse.urlencode({'response_type': 'code', 'client_id': client, 'redirect_uri': CB, 'state': 's', 'code_challenge': 'x' * 43, 'code_challenge_method': 'S256', 'resource': MSG}), opener=admin)[2]
    record('OAuth: a screen that keeps a limited preset says the link check carries over with it', 'Its preset, link check, approved domains and email address carry over: not its tools or limits' in shown and re.search(r'value="publish_and_lock"\s+checked', shown) is not None, shown[-2500:])
    record('OAuth: a new approval keeps the link check, the domains and the address', grant2 != grant and 'publish_and_lock' == again.get('preset') and again.get('links') == {'mode': 'hold', 'domains': sorted(APPROVED + ['extra.example'])} and c.address == again.get('notify'), again)

    # 14 days before it ends.
    db(f"UPDATE {PREFIX}iato_mcp_oauth_grants SET granted_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 170 DAY) WHERE grant_id='{grant2}'")
    since = mark()
    php('IATO_MCP_Connections::clean_up(); echo "ok";')
    php('IATO_MCP_Connections::clean_up(); echo "ok";')
    c2 = Conn('OAuth', 'oauth:' + grant2, '', c.address)
    m = [x for x in mail_since(since, c2) if 'ends soon' in x['subject']]
    record('OAuth: the connection\'s address is warned 14 days before it ends, once', 1 == len(m) and m[0]['to'] == c.address and 'link[.]live' not in m[0]['subject'], m)

elif 'password' == PART:
    c = Conn('Application Password', 'app:' + os.environ['UUID_LINK'], 'Basic ' + base64.b64encode(f'admin:{os.environ["PW_LINK"]}'.encode()).decode(), 'password@link-live.test')
    save(c.key, preset='full')
    run_kind(c)

    # Full access works on WordPress's own REST API, unless the link check is on.
    def core_rest():
        return http('GET', BASE + '/wp-json/wp/v2/posts?context=edit&per_page=1', headers={'Authorization': c.auth})[0]
    off = core_rest()
    set_links(c, 'hold')
    on = core_rest()
    set_links(c, 'off', [])
    record('Application Password: with the link check on, Full access works with IATO MCP only', 200 == off and 403 == on and 200 == core_rest(), {'off': off, 'on': on})

elif 'key' == PART:
    c = Conn('Site API key', 'site_key', 'Bearer ' + os.environ['KEY'], 'key@link-live.test')
    run_kind(c)
    # Hold without an address of its own: the site's administration email hears.
    set_links(c, 'hold', APPROVED, '')
    admin_email = wp('option', 'get', 'admin_email')
    since = mark()
    r = c.call('create_post', {'title': f'{T} no address', 'status': 'publish', 'content': '<img src="https://noaddr.evil.example/i.png" alt="">'})
    m = mail_since(since, c)
    record('Site API key: with no address the link check writes to the site\'s address', held(r) and 1 == len(m) and m[0]['to'] == admin_email, {'r': r, 'm': m})

    # A plugin that publishes missed schedules calls wp_publish_post() itself: the post is
    # live for a moment, then taken back.
    set_links(c, 'hold')
    r = c.call('create_post', {'title': f'{T} missed schedule', 'status': 'publish', 'date': '2099-01-01 09:00:00', 'allow_future': True, 'content': '<p>Nothing yet.</p>'})
    pid = int(r.get('id') or 0)
    php(f'global $wpdb; $wpdb->update( $wpdb->posts, [ "post_content" => base64_decode( "{b64("<p><a href=\"https://missed.evil.example/\">x</a></p>")}" ) ], [ "ID" => {pid} ] ); clean_post_cache( {pid} ); echo 1;')
    since = mark()
    php(f'wp_publish_post( {pid} ); echo 1;')
    row = post_row(pid)
    m = [x for x in mail_since(since, c) if 'kept as a draft' in x['subject']]
    record('Site API key: a scheduled post published by wp_publish_post() is taken back', 'future' == r.get('status') and row and 'draft' == row['status'] and 1 == len(m) and 'missed[.]evil[.]example' in m[0]['message'], {'r': r, 'row': row, 'm': m})

elif 'site' == PART:
    print('\n== The domain scan ==')
    a = person_post('scan a', '<p><a href="https://scan-one.example/a">x</a> <a href="https://scan-one.example/b">y</a> <img src="//scan-two.example/i.png" alt=""></p>', 'publish')
    b = person_post('scan b', '<p><a href="https://scan-one.example/c">x</a></p>', 'publish')
    d = person_post('scan draft', '<p><a href="https://scan-draft.example/">x</a></p>')
    key = 'site_key'
    f = Form(tab(key))
    hosts, rounds, after = {}, 0, 0
    while rounds < 400:
        st, _, raw = http('POST', BASE + '/wp-admin/admin-ajax.php', urllib.parse.urlencode({'action': 'iato_mcp_link_scan', '_ajax_nonce': f.nonce, 'after': after}), opener=admin)
        got = parsed(raw).get('data', {})
        for h, n in got.get('hosts', {}).items():
            hosts[h] = hosts.get(h, 0) + n
        rounds += 1
        after = got.get('next', 0)
        if not after:
            break
    record('The scan counts each domain once per published post', 2 == hosts.get('scan-one.example') and 1 == hosts.get('scan-two.example'), {k: v for k, v in hosts.items() if 'scan' in k})
    record('The scan reads published posts only', 'scan-draft.example' not in hosts, sorted(hosts)[:50])
    st, _, raw = http('POST', BASE + '/wp-admin/admin-ajax.php', urllib.parse.urlencode({'action': 'iato_mcp_link_scan', 'after': 0}), opener=admin)
    record('The scan needs its nonce', 403 == st or '-1' == raw.strip(), {'status': st, 'raw': raw[:200]})
    st, _, raw = http('POST', BASE + '/wp-admin/admin-ajax.php', urllib.parse.urlencode({'action': 'iato_mcp_link_scan', '_ajax_nonce': f.nonce, 'after': 0}))
    record('The scan needs a signed-in administrator', 200 != st or 'true' not in raw[:20], {'status': st, 'raw': raw[:200]})

    # What was ticked from the scan is what is saved.
    saved_before = policy(key)
    save(key, mode='notify', domains=[], email='', found=['scan-one.example'])
    after_save = policy(key)
    record('Ticked domains from the scan are saved, and only those', after_save.get('links') == {'mode': 'notify', 'domains': ['scan-one.example']}, after_save)
    page = save(key, mode='hold', domains=['ok.example', 'not a domain', '*.com'], email='not-an-address')
    after_save = policy(key)
    record('The form says which entries were left out', 'not a domain' in page and '*.com' in page and 'not a valid address' in page and after_save.get('links', {}).get('domains') == ['ok.example'] and 'notify' not in after_save, {'policy': after_save})
    db(f"UPDATE {PREFIX}iato_mcp_connections SET policy='{json.dumps(saved_before)}' WHERE connection_key='{key}'")

print(f'\n{passes} passed, {len(fails)} failed' + (': ' + ', '.join(fails) if fails else ''))
sys.exit(1 if fails else 0)
