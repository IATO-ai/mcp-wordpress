#!/usr/bin/env python3
"""
Per-connection permissions against a real site. Driven by connection-policy-live.sh,
which makes the credentials (env: BASE, KEY, PREFIX, PW_*, UUIDS, OTHER_BASIC) and
cleans up. Exit code 1 if any check fails.
"""
import base64, fcntl, hashlib, json, os, random, re, secrets, struct, subprocess, sys, tempfile, threading, urllib.error, urllib.parse, urllib.request, zlib
from html.parser import HTMLParser
from http.cookiejar import CookieJar

REPO = os.environ.get('WPENV_DIR') or os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..'))
SVC = os.environ.get('WPENV_SVC', 'cli')
BASE = os.environ.get('BASE', 'http://localhost:8888').rstrip('/')
MSG = BASE + '/wp-json/iato-mcp/v1/message'
PREFIX = os.environ.get('PREFIX', 'wp_')
CB = 'https://claude.ai/api/mcp/auth_callback'
PART = os.environ.get('ONLY', '')
T = 'connection-live' + ('-' + PART if PART else '')  # Parts can run side by side.
SECRET = 'SECRET' + secrets.token_hex(6)  # In every refused write; must never reach a log.
UUIDS = {n.split('-')[2]: u for n, u in (pair.split(',') for pair in os.environ['UUIDS'].split())}
DRAFT_TOOLS = {
    'get_site_info', 'get_posts', 'get_post', 'search_posts', 'get_page_builder', 'get_terms', 'get_media', 'get_seo_data',
    'create_post', 'update_post', 'update_post_content_patch', 'update_seo_data', 'assign_term', 'update_taxonomy', 'set_featured_image',
    'update_alt_text', 'create_media', 'media_upload_start', 'media_upload_chunk', 'media_upload_finish',
}
passes, fails = 0, []
random.seed(1230)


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


def basic(user, password):
    return 'Basic ' + base64.b64encode(f'{user}:{password}'.encode()).decode()


def login(user, pw):
    jar = CookieJar()
    op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), NoRedirect)
    http('GET', BASE + '/wp-login.php', opener=op)
    # One at a time: WordPress keeps a user's sessions in one value, and two sign-ins at once lose one.
    with open(os.path.join(tempfile.gettempdir(), 'iato-connection-live.lock'), 'w') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        st, _, _ = http('POST', BASE + '/wp-login.php', urllib.parse.urlencode({'log': user, 'pwd': pw, 'wp-submit': 'Log In', 'redirect_to': BASE + '/wp-admin/', 'testcookie': '1'}), opener=op)
    return op if 302 == st and any(c.name.startswith('wordpress_logged_in') for c in jar) else None


# ── A connection ─────────────────────────────────────────────────────────

class Conn:
    def __init__(self, name, key, auth, url=MSG):
        self.name, self.key, self.auth, self.url = name, key, auth, url

    def rpc(self, method, params=None, url=None):
        st, hd, raw = http('POST', url or self.url, {'jsonrpc': '2.0', 'id': 1, 'method': method, 'params': params or {}}, {'Authorization': self.auth})
        return st, hd, parsed(raw)

    def tools(self):
        return {t['name'] for t in self.rpc('tools/list')[2].get('result', {}).get('tools', [])}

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
        data['_text'] = text
        if body['result'].get('isError'):
            data['isError'] = True
        return data


def refused(r, code, reason=None):
    return bool(r.get('isError')) and r.get('error') == code and (reason is None or r.get('reason') == reason)


def okay(r):
    return not r.get('isError')


# ── The Connections tab ──────────────────────────────────────────────────

class PolicyForm(HTMLParser):
    """The fields of #iato-connection-form, the way a browser would send them."""

    def __init__(self, raw):
        super().__init__()
        self.inside = self.area = False
        self.hidden, self.preset, self.tools, self.off, self.meta, self.limit = {}, '', set(), set(), None, None
        self.feed(raw)

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if 'form' == tag:
            self.inside = 'iato-connection-form' == a.get('id')
        if not self.inside:
            return
        if 'textarea' == tag and 'meta_keys' == a.get('name'):
            self.area, self.meta = True, ''
        if 'input' != tag:
            return
        if 'hidden' == a.get('type'):
            self.hidden[a['name']] = a.get('value', '')
        elif 'preset' == a.get('name') and 'checked' in a:
            self.preset = a['value']
        elif 'tools[]' == a.get('name'):
            if 'disabled' in a:
                self.off.add(a['value'])
            elif 'checked' in a:
                self.tools.add(a['value'])
        elif 'daily_limit' == a.get('name'):
            self.limit = a.get('value', '')

    def handle_endtag(self, tag):
        if 'form' == tag:
            self.inside = False
        if 'textarea' == tag:
            self.area = False

    def handle_data(self, data):
        if self.area:
            self.meta += data


def tab(key=None):
    q = {'page': 'iato-mcp', 'tab': 'connections'}
    if key:
        q['connection'] = key
    return http('GET', f'{BASE}/wp-admin/options-general.php?' + urllib.parse.urlencode(q), opener=admin)[2]


def save(key, form, preset=None, tools=None, meta=None, limit=None):
    """Send the form back, with changes, and only the fields it has: a browser sends no others."""
    fields = list(form.hidden.items()) + [('preset', preset or form.preset)] + [('tools[]', t) for t in sorted(form.tools if tools is None else tools)]
    if form.meta is not None:
        fields.append(('meta_keys', form.meta if meta is None else meta))
    if form.limit is not None:
        fields.append(('daily_limit', str(form.limit if limit is None else limit)))
    st, hd, _ = http('POST', BASE + '/wp-admin/admin-post.php', urllib.parse.urlencode(fields), opener=admin)
    return st, http('GET', hd['location'], opener=admin)[2] if 302 == st else ''


def set_policy(conn, preset, add=(), remove=(), meta=None, limit=None):
    """Choose a preset with its own tools, then change them, as an administrator would."""
    form = PolicyForm(tab(conn.key))
    if form.preset == preset:
        save(conn.key, form, 'read_only' if 'read_only' != preset else 'full')
        form = PolicyForm(tab(conn.key))
    save(conn.key, form, preset)
    form = PolicyForm(tab(conn.key))
    if add or remove or meta is not None or limit is not None:
        save(conn.key, form, None, (form.tools | set(add)) - set(remove), None if meta is None else '\n'.join(meta), limit)
        form = PolicyForm(tab(conn.key))
    if form.preset != preset:
        raise SystemExit(f'the form did not set {preset} on {conn.key}')
    return form


def set_limit(conn, limit):
    save(conn.key, PolicyForm(tab(conn.key)), limit=limit)


def act(conn, what):
    """Pause or resume, with the form's own nonce."""
    raw = tab(conn.key)
    found = re.search(r'<input type="hidden" name="action" value="iato_mcp_connection_' + what + r'">.*?name="_wpnonce" value="([^"]+)"', raw, re.S)
    if not found:
        return False
    st, _, _ = http('POST', BASE + '/wp-admin/admin-post.php', urllib.parse.urlencode({'action': 'iato_mcp_connection_' + what, 'connection': conn.key, '_wpnonce': found.group(1)}), opener=admin)
    return 302 == st


# ── OAuth ────────────────────────────────────────────────────────────────

def register(name, cb=CB):
    return parsed(http('POST', BASE + '/oauth/register', {'client_name': name, 'redirect_uris': [cb], 'grant_types': ['authorization_code', 'refresh_token'], 'response_types': ['code'], 'token_endpoint_auth_method': 'none'})[2]).get('client_id')


def authorize(client, preset=None, resource=MSG, cb=CB, omit=False):
    """Approve a client on the real screen. Returns the page, the tokens, the connection's key and the preset the
    screen started on. Without a preset it sends the one the screen started on, as a browser would; omit sends none."""
    verifier = secrets.token_urlsafe(48)
    challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).rstrip(b'=').decode()
    url = f'{BASE}/oauth/authorize?' + urllib.parse.urlencode({'response_type': 'code', 'client_id': client, 'redirect_uri': cb, 'state': 's', 'code_challenge': challenge, 'code_challenge_method': 'S256', 'resource': resource})
    page = http('GET', url, opener=admin)[2]
    nonce = re.search(r'name="_wpnonce" value="([^"]+)"', page)
    checked = re.search(r'name="preset" value="([a-z_]+)"[^>]*\schecked', page)
    fields = {'_wpnonce': nonce.group(1) if nonce else '', 'decision': 'approve'}
    if not omit and (preset or checked):
        fields['preset'] = preset or checked.group(1)
    _, hd, _ = http('POST', url, urllib.parse.urlencode(fields), opener=admin)
    code = dict(urllib.parse.parse_qsl(urllib.parse.urlparse(hd.get('location', '')).query)).get('code', '')
    st, _, raw = http('POST', BASE + '/oauth/token', urllib.parse.urlencode({'grant_type': 'authorization_code', 'code': code, 'redirect_uri': cb, 'client_id': client, 'code_verifier': verifier, 'resource': resource}))
    tokens = parsed(raw)
    grant = db(f"SELECT grant_id FROM {PREFIX}iato_mcp_oauth_grants WHERE client_id='{client}' ORDER BY granted_at DESC, id DESC LIMIT 1") if 200 == st else ''
    return page, tokens, 'oauth:' + grant, checked.group(1) if checked else ''


def oauth(name, preset=None, url=MSG, cb=CB):
    page, tokens, key, default = authorize(register(name, cb), preset, url, cb)
    conn = Conn('OAuth', key, 'Bearer ' + tokens.get('access_token', ''), url)
    conn.page, conn.tokens, conn.default = page, tokens, default
    return conn


# ── Site state ───────────────────────────────────────────────────────────

def png(w=40, h=40):
    rows = b''.join(b'\x00' + bytes(random.randrange(256) for _ in range(w * 3)) for _ in range(h))
    chunk = lambda kind, data: struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data))
    return b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', w, h, 8, 2, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(rows, 1)) + chunk(b'IEND', b'')


def media(title, **extra):
    return {'filename': f'{T}-{secrets.token_hex(3)}.png', 'mime_type': 'image/png', 'title': f'{T} {title}', 'source': {'type': 'base64', 'data': base64.b64encode(png()).decode()}, **extra}


def state(post_id):
    """Everything about a post that a write could change, and its featured image. Each part is hashed, so a failure can name it.
    Publishing sets _pingme and _encloseme, and WordPress's cron deletes them at any moment."""
    return php(f'''$p = (array) get_post( {post_id} ); $m = get_post_meta( {post_id} ); unset( $m["_edit_lock"], $m["_elementor_css"], $m["_elementor_element_cache"], $m["_pingme"], $m["_encloseme"] );
        $t = wp_get_object_terms( {post_id}, [ "category", "post_tag" ], [ "fields" => "ids" ] ); $a = (int) get_post_thumbnail_id( {post_id} ); $parts = [];
        foreach ( [ "post" => $p, "meta" => $m, "image" => [ "alt" => get_post_meta( $a, "_wp_attachment_image_alt", true ), "row" => get_post( $a ) ] ] as $group => $values ) {{
            foreach ( $values as $name => $value ) {{ $parts["$group:$name"] = md5( serialize( $value ) ); }}
        }}
        ksort( $parts );
        echo wp_json_encode( [ "status" => $p["post_status"], "title" => $p["post_title"], "terms" => $t, "parts" => $parts ] );''')


def changed(before, after):
    """The parts that differ between two states."""
    a, b = before['parts'], after['parts']
    return [k for k in ('status', 'title', 'terms') if before[k] != after[k]] + sorted(k for k in a.keys() | b.keys() if a.get(k) != b.get(k))


def make_post(title, status='publish', kind='post', content='A person wrote this.'):
    return int(php(f'echo wp_insert_post( [ "post_type" => "{kind}", "post_status" => "{status}", "post_title" => "{T} {title}", "post_content" => "{content}", "post_author" => 1 ] );'))


def live_posts(marker):
    return php(f'echo wp_json_encode( array_map( "intval", get_posts( [ "post_status" => [ "publish", "future", "private" ], "numberposts" => -1, "fields" => "ids", "s" => "{marker}" ] ) ) );')


def both(*calls):
    """Send calls at the same moment."""
    out, gate = [None] * len(calls), threading.Barrier(len(calls))

    def go(i, f):
        gate.wait()
        out[i] = f()
    threads = [threading.Thread(target=go, args=(i, f)) for i, f in enumerate(calls)]
    [t.start() for t in threads]
    [t.join() for t in threads]
    return out


# ── Setup ────────────────────────────────────────────────────────────────

admin = login('admin', os.environ.get('ADMIN_LOGIN_PW', 'password'))
if admin is None:
    raise SystemExit('cannot sign in as admin')
db(f"DELETE FROM {PREFIX}options WHERE option_name LIKE '_transient%iato_mcp_oauth_reg_%' OR option_name LIKE '_transient%iato_mcp_media_%'")
db(f"UPDATE {PREFIX}iato_mcp_connections SET publish_day=NULL, publish_count=0 WHERE connection_key='site_key'")
setup = php(f'''$a = wp_insert_term( "{T} News", "category" ); $b = wp_insert_term( "{T} Guides", "category" ); $g = wp_insert_term( "{T} tag", "post_tag" );
    echo wp_json_encode( [ "news" => $a["term_id"], "guides" => $b["term_id"], "tag" => $g["term_id"], "default" => (int) get_option( "default_category" ), "tz" => wp_timezone_string() ] );''')
if not isinstance(setup, dict):
    raise SystemExit(f'setup returned no JSON: {setup!r}')
NEWS, GUIDES, TAG, DEFAULT = setup['news'], setup['guides'], setup['tag'], setup['default']
PERSON, PERSON_DRAFT, PERSON_PRIVATE = make_post('by a person'), make_post('draft by a person', 'draft'), make_post('private by a person', 'private')
PAGE = make_post('page', 'publish', 'page')
TREE = [{'id': 'a1b2c3d', 'elType': 'section', 'isInner': False, 'settings': {}, 'elements': [{'id': 'b1b2c3d', 'elType': 'column', 'isInner': False, 'settings': {'_column_size': 100}, 'elements': [
    {'id': 'c1b2c3d', 'elType': 'widget', 'widgetType': 'heading', 'settings': {'title': 'Model heading', 'header_size': 'h2'}, 'elements': []},
    {'id': 'd1b2c3d', 'elType': 'widget', 'widgetType': 'text-editor', 'settings': {'editor': '<p>Model text.</p>'}, 'elements': []}]}]}]
MODEL = make_post('Elementor model')
php(f'''update_post_meta( {MODEL}, "_elementor_data", wp_slash( base64_decode( "{base64.b64encode(json.dumps(TREE).encode()).decode()}" ) ) ); update_post_meta( {MODEL}, "_elementor_edit_mode", "builder" );
    update_post_meta( {MODEL}, "_elementor_template_type", "wp-post" ); update_post_meta( {MODEL}, "_elementor_version", ELEMENTOR_VERSION ); echo "done";''')
PRIMARY = '_yoast_wpseo_primary_category'
AUTHOR = int(php('echo get_user_by( "login", "author" )->ID;'))


def run_kind(c):
    k = c.name

    # ── Read only ────────────────────────────────────────────────────────
    print(f'# {k}: Read only')
    set_policy(c, 'read_only')
    names = c.tools()
    record(f'{k}: the list holds read tools and no write tool', 'get_post' in names and 'get_elementor_data' in names and not [n for n in names if n not in ('resolve_url',) and not n.startswith(('get_', 'list_', 'find_', 'search_'))], sorted(names))
    before = state(PERSON)
    by_name = c.call('update_post', {'id': PERSON, 'title': SECRET})
    record(f'{k}: update_post by name is refused', refused(by_name, 'connection_tool_not_allowed', 'not_on_list'), by_name)
    record(f'{k}: the refusal tells the agent to stop and report', re.search(r'\bstop\b', by_name.get('message', ''), re.I) and 'report' in by_name.get('message', '').lower(), by_name.get('message'))
    dry = c.call('update_post', {'id': PERSON, 'title': SECRET, 'dry_run': True})
    record(f'{k}: the dry run gives the same refusal', dry['_text'] == by_name['_text'], (dry, by_name))
    for tool, args in (('rollback', {'change_id': 'x'}), ('create_post', {'title': SECRET}), ('update_site_settings', {'title': SECRET}), ('update_elementor_data', {'id': MODEL, 'elementor_data': '[]'})):
        r = c.call(tool, args)
        record(f'{k}: {tool} is refused', refused(r, 'connection_tool_not_allowed', 'not_on_list'), r)
    record(f'{k}: nothing was written', state(PERSON) == before)
    st, _, raw = http('POST', BASE + '/wp-json/iato-mcp/v1/rollback', {'change_id': 'x', 'before_value': SECRET}, {'Authorization': c.auth})
    record(f'{k}: the REST rollback route is refused', 403 == st and 'connection_tool_not_allowed' in raw, (st, raw[:300]))
    r = c.call('get_post', {'id': PERSON_DRAFT})
    record(f'{k}: Read only can read what the user can', okay(r), r)

    # ── Drafts only ──────────────────────────────────────────────────────
    print(f'# {k}: Drafts only')
    form = set_policy(c, 'drafts_only')
    names = c.tools()
    record(f'{k}: the list is the preset\'s own', DRAFT_TOOLS == names, (sorted(DRAFT_TOOLS - names), sorted(names - DRAFT_TOOLS)))
    record(f'{k}: the form disables tools with no single target', {'rollback', 'update_custom_css', 'create_menu', 'update_redirect', 'update_user_profile', 'list_elementor_templates'} <= form.off and 'get_elementor_data' not in form.off, sorted(form.off))
    for status in ('publish', 'private', 'future'):
        r = c.call('create_post', {'title': f'{T} {SECRET}', 'content': SECRET, 'status': status})
        record(f'{k}: create_post with status {status} is refused', refused(r, 'connection_publish_not_allowed'), r)
    record(f'{k}: none of them was created', [] == php(f'echo wp_json_encode( get_posts( [ "post_status" => "any", "numberposts" => -1, "fields" => "ids", "s" => "{SECRET}" ] ) );'))
    draft = c.call('create_post', {'title': f'{T} own draft', 'content': '<p>First version.</p>'})
    own = draft.get('id', 0)
    record(f'{k}: create_post makes a draft', okay(draft) and own and 'draft' == state(own)['status'], draft)
    before = state(own)
    for args in ({'status': 'publish'}, {'status': 'private'}, {'status': 'publish', 'dry_run': True}, {'status': 'future', 'date': '2031-01-01T10:00:00'}):
        r = c.call('update_post', {'id': own, 'title': SECRET, **args})
        record(f'{k}: update_post with {args} is refused', refused(r, 'connection_publish_not_allowed'), r)
    record(f'{k}: the draft did not change', state(own) == before)
    r = c.call('update_post', {'id': own, 'title': f'{T} own draft, edited'})
    record(f'{k}: it can edit its own draft', okay(r) and 'edited' in state(own)['title'], r)
    r = c.call('update_post', {'id': own, 'author': AUTHOR})
    record(f'{k}: it cannot change the author', refused(r, 'connection_tool_not_allowed', 'author'), r)
    for what, target in (('a person\'s post', PERSON), ('a person\'s draft', PERSON_DRAFT), ('a page', PAGE), ('an ID that does not exist', 99999999)):
        r = c.call('update_post', {'id': target, 'title': SECRET})
        record(f'{k}: it cannot edit {what}', refused(r, 'connection_not_owner', 'not_created_here'), r)
    r = c.call('create_post', {'title': SECRET, 'post_type': 'page'})
    record(f'{k}: it cannot create a page', refused(r, 'connection_tool_not_allowed', 'post_type'), r)

    r = c.call('get_post', {'id': PERSON})
    record(f'{k}: it reads published posts', okay(r), r)
    record(f'{k}: and its own draft', okay(c.call('get_post', {'id': own})))
    for what, target in (('draft', PERSON_DRAFT), ('private post', PERSON_PRIVATE)):
        r = c.call('get_post', {'id': target})
        record(f'{k}: not a person\'s {what}', bool(r.get('isError')) and 'by a person' not in r['_text'], r)
    listed = {status: [p['id'] for p in (c.call('get_posts', {'status': status, 'per_page': 100}).get('posts') or [])] for status in ('draft', 'any', 'private')}
    record(f'{k}: lists leave them out and keep its own', own in listed['draft'] and PERSON_DRAFT not in listed['draft'] + listed['any'] and PERSON_PRIVATE not in listed['private'] + listed['any'], listed)
    found = c.call('search_posts', {'query': T, 'per_page': 100})['_text']
    record(f'{k}: search leaves them out', 'draft by a person' not in found and 'private by a person' not in found and 'by a person' in found, found[:400])

    # ── Publish and lock ─────────────────────────────────────────────────
    print(f'# {k}: Publish and lock')
    form = set_policy(c, 'publish_and_lock', add=['get_elementor_data', 'update_elementor_data', 'update_post_meta'], limit=1)
    record(f'{k}: approved meta keys start with the primary category, the limit at 1', [PRIMARY] == form.meta.split() and '1' == form.limit, (form.meta, form.limit))
    post = c.call('create_post', {'title': f'{T} {k} story', 'content': '<p>One paragraph.</p>'}).get('id', 0)
    spare = [c.call('create_post', {'title': f'{T} {k} spare {i}', 'content': '<p>Spare.</p>'}).get('id', 0) for i in range(2)]
    image = c.call('create_media', media('photo'))
    image_id = image.get('id') or image.get('attachment_id') or 0
    steps = {
        'SEO': c.call('update_seo_data', {'id': post, 'title': 'SEO title', 'description': 'SEO description'}),
        'a category': c.call('assign_term', {'post_id': post, 'term_id': NEWS, 'taxonomy': 'category'}),
        'categories without the default one': c.call('update_taxonomy', {'post_id': post, 'taxonomy': 'category', 'terms': [NEWS]}),
        'an image': image,
        'the featured image': c.call('set_featured_image', {'id': post, 'attachment_id': image_id}),
        'alt text': c.call('update_alt_text', {'id': image_id, 'alt': 'A photo'}),
        'the primary category': c.call('update_post_meta', {'id': post, 'key': PRIMARY, 'value': str(NEWS)}),
        'part of the content': c.call('update_post_content_patch', {'id': post, 'ops': [{'op': 'replace', 'find': 'One paragraph.', 'replace': 'One better paragraph.'}]}),
    }
    for what, r in steps.items():
        record(f'{k}: sets {what} on its draft', okay(r), r)
    now = state(post)
    record(f'{k}: the default category is gone', now['terms'] == [NEWS], now)

    # The ownership record and other meta keys.
    for key, args in (('_iato_mcp_connection', {}), ('_iato_mcp_connection', {'force': True}), ('my_field', {}), ('_elementor_page_settings', {'force': True}), (PRIMARY.upper(), {'force': True})):
        r = c.call('update_post_meta', {'id': post, 'key': key, 'value': SECRET, **args})
        record(f'{k}: update_post_meta {key} {args or ""} is refused', refused(r, 'connection_tool_not_allowed', 'meta_key'), r)
    owner = db(f"SELECT connection_key FROM {PREFIX}iato_mcp_connection_objects WHERE object_id={post}")
    record(f'{k}: the ownership record names this connection', owner == c.key, owner)

    r = c.call('update_post', {'id': post, 'status': 'publish', 'date': '2031-01-01T10:00:00', 'allow_future': True})
    record(f'{k}: publishing with a future date is refused', refused(r, 'connection_publish_not_allowed', 'future_date'), r)
    dry = c.call('update_post', {'id': post, 'status': 'publish', 'dry_run': True})
    record(f'{k}: a dry run of publishing publishes nothing', okay(dry) and 'draft' == state(post)['status'], dry)
    r = c.call('update_post', {'id': post, 'status': 'publish'})
    live = state(post)
    record(f'{k}: publishes it', okay(r) and 'publish' == live['status'], r)

    edits = {
        'title': ('update_post', {'id': post, 'title': SECRET}),
        'content': ('update_post', {'id': post, 'content': SECRET}),
        'slug': ('update_post', {'id': post, 'slug': SECRET.lower(), 'confirm_url_break': True}),
        'excerpt': ('update_post', {'id': post, 'excerpt': SECRET}),
        'date': ('update_post', {'id': post, 'date': '2020-01-01T10:00:00'}),
        'status': ('update_post', {'id': post, 'status': 'draft'}),
        'content patch': ('update_post_content_patch', {'id': post, 'ops': [{'op': 'append', 'html': SECRET}]}),
        'SEO': ('update_seo_data', {'id': post, 'title': SECRET}),
        'category': ('assign_term', {'post_id': post, 'term_id': GUIDES, 'taxonomy': 'category'}),
        'category list': ('update_taxonomy', {'post_id': post, 'taxonomy': 'category', 'terms': [GUIDES]}),
        'tags': ('update_taxonomy', {'post_id': post, 'taxonomy': 'post_tag', 'terms': [TAG]}),
        'featured image': ('set_featured_image', {'id': post, 'attachment_id': None}),
        'alt text of its image': ('update_alt_text', {'id': image_id, 'alt': SECRET}),
        'Elementor data': ('update_elementor_data', {'id': post, 'elementor_data': json.dumps(TREE)}),
        'primary category': ('update_post_meta', {'id': post, 'key': PRIMARY, 'value': str(GUIDES)}),
        'attached upload': ('create_media', media(SECRET, attach_to_post=post)),
    }

    def all_locked(when):
        for what, (tool, args) in edits.items():
            for extra in ({}, {'dry_run': True}):
                r = c.call(tool, {**args, **extra})
                if not refused(r, 'connection_post_locked'):
                    record(f'{k}: {when}, changing the {what} {extra or ""} is refused', False, r)
                    return
        record(f'{k}: {when}, all {len(edits)} edits are refused, dry runs too', True)

    all_locked('once published')
    differs = changed(live, state(post))
    record(f'{k}: and nothing about the post changed', not differs, differs)
    php(f'wp_update_post( [ "ID" => {post}, "post_status" => "draft" ] ); echo 1;')
    back = state(post)
    all_locked('back to draft in wp-admin')
    record(f'{k}: still nothing changed', state(post) == back)

    # ── The daily limit ──────────────────────────────────────────────────
    r = c.call('update_post', {'id': spare[0], 'status': 'publish'})
    record(f'{k}: a second post the same day is refused', refused(r, 'connection_daily_limit') and 'draft' == state(spare[0])['status'], r)
    r = c.call('create_post', {'title': f'{T} {SECRET}', 'status': 'publish'})
    record(f'{k}: through create_post too, with nothing created', refused(r, 'connection_daily_limit') and [] == live_posts(SECRET), r)
    r = c.call('update_post', {'id': spare[0], 'status': 'publish', 'dry_run': True})
    record(f'{k}: the dry run gives the same refusal', refused(r, 'connection_daily_limit'), r)
    for turn in range(3):
        pair = [c.call('create_post', {'title': f'{T} {k} pair{turn} {i}', 'content': '<p>x</p>'}).get('id', 0) for i in range(2)] if turn else spare
        set_limit(c, 2 + turn)
        rs = both(*[lambda i=i: c.call('update_post', {'id': i, 'status': 'publish'}) for i in pair])
        statuses = [state(i)['status'] for i in pair]
        record(f'{k}: two publishes at once, one left for the day: one goes live ({turn + 1}/3)', 1 == statuses.count('publish') and 1 == sum(okay(r) for r in rs) and 1 == sum(refused(r, 'connection_daily_limit') for r in rs), (statuses, rs))
    set_limit(c, 5)
    rs = both(*[lambda i=i: c.call('create_post', {'title': f'{T} {k} atonce {i}', 'content': '<p>x</p>', 'status': 'publish'}) for i in range(4)])
    record(f'{k}: four new posts published at once, one left: one goes live', 1 == len(live_posts(f'{T} {k} atonce')) and 3 == sum(refused(r, 'connection_daily_limit') for r in rs), rs)

    # An edit sent with the publish must land before it or be refused.
    set_limit(c, 50)
    late = []
    for turn in range(4):
        racer = c.call('create_post', {'title': f'{T} {k} race {turn}', 'content': '<p>x</p>'}).get('id', 0)
        rs = both(lambda: c.call('update_post', {'id': racer, 'status': 'publish'}), lambda: c.call('update_post', {'id': racer, 'title': f'{T} {k} raced {turn}'}), lambda: c.call('update_seo_data', {'id': racer, 'title': f'raced {turn}'}))
        fields = db(f"SELECT field FROM {PREFIX}iato_change_receipts WHERE post_id={racer} ORDER BY id").split()
        if not okay(rs[0]) or 'status' != (fields or [''])[-1]:
            late.append((fields, rs))
    record(f'{k}: no edit lands after the publish it was sent with', not late, late)
    others = c.call('update_post', {'id': PERSON, 'title': SECRET})
    record(f'{k}: a person\'s published post is not its own', refused(others, 'connection_not_owner'), others)

    # ── A full Elementor run ─────────────────────────────────────────────
    print(f'# {k}: Elementor under Publish and lock')
    builder = c.call('get_page_builder', {'id': MODEL})
    model = c.call('get_elementor_data', {'id': MODEL})
    tree = model.get('elementor_data', model.get('data'))
    tree = json.loads(tree) if isinstance(tree, str) else tree
    record(f'{k}: reads the published model post', 'elementor' in builder['_text'] and tree and 'Model heading' in json.dumps(tree), model['_text'][:400])
    heading = f'Elementor story by {k}'
    data = json.dumps(tree or TREE).replace('Model heading', heading)
    story = c.call('create_post', {'title': f'{T} {k} Elementor story', 'content': ''}).get('id', 0)
    photo = c.call('create_media', media('Elementor photo'))
    photo_id = photo.get('id') or photo.get('attachment_id') or 0
    for what, (tool, args) in {
        'a dry run of the Elementor data': ('update_elementor_data', {'id': story, 'elementor_data': data, 'dry_run': True}),
        'the Elementor data': ('update_elementor_data', {'id': story, 'elementor_data': data}),
        'SEO': ('update_seo_data', {'id': story, 'title': 'Story title', 'description': 'Story description'}),
        'the category': ('update_taxonomy', {'post_id': story, 'taxonomy': 'category', 'terms': [GUIDES]}),
        'the primary category': ('update_post_meta', {'id': story, 'key': PRIMARY, 'value': str(GUIDES)}),
        'the featured image': ('set_featured_image', {'id': story, 'attachment_id': photo_id}),
        'publish': ('update_post', {'id': story, 'status': 'publish'}),
    }.items():
        r = c.call(tool, args)
        record(f'{k}: {what}', okay(r), r)
    url, seo = php(f'echo wp_json_encode( [ get_permalink( {story} ), [ get_post_meta( {story}, "{PRIMARY}", true ), get_post_meta( {story}, "_yoast_wpseo_title", true ), (int) get_post_thumbnail_id( {story} ) ] ] );') or ['', []]
    st, _, page = http('GET', url)
    record(f'{k}: a visitor sees the Elementor page', 200 == st and f'>{heading}<' in page and 'elementor-widget-heading' in page, (st, url))
    record(f'{k}: with its SEO title, primary category and image', [str(GUIDES), 'Story title', photo_id] == seo and '<title>Story title' in page, seo)
    live = state(story)
    for what, (tool, args) in {
        'the Elementor data': ('update_elementor_data', {'id': story, 'elementor_data': data.replace(heading, SECRET)}),
        'settings inherited from the model': ('update_elementor_data', {'id': story, 'elementor_data': data, 'inherit_settings_from': MODEL}),
        'SEO': ('update_seo_data', {'id': story, 'description': SECRET}),
        'the category': ('update_taxonomy', {'post_id': story, 'taxonomy': 'category', 'terms': [NEWS]}),
        'the primary category': ('update_post_meta', {'id': story, 'key': PRIMARY, 'value': str(NEWS)}),
        'the featured image': ('set_featured_image', {'id': story, 'attachment_id': None}),
        'the image\'s alt text': ('update_alt_text', {'id': photo_id, 'alt': SECRET}),
    }.items():
        r = c.call(tool, args)
        record(f'{k}: then {what} is refused', refused(r, 'connection_post_locked'), r)
    record(f'{k}: and the page is unchanged', state(story) == live)

    # ── Pause, in the middle of an upload ────────────────────────────────
    print(f'# {k}: pause and damage')
    blob = png(60, 60)
    parts = [blob[i:i + 3000] for i in range(0, len(blob), 3000)]
    up = c.call('media_upload_start', {'filename': f'{T}-chunks.png', 'mime_type': 'image/png', 'title': f'{T} chunks', 'total_bytes': len(blob), 'sha256': hashlib.sha256(blob).hexdigest()})
    upload = up.get('upload_id', '')
    send = lambda i: c.call('media_upload_chunk', {'upload_id': upload, 'index': i, 'data': base64.b64encode(parts[i]).decode()})
    record(f'{k}: an upload starts', okay(up) and okay(send(0)), up)
    record(f'{k}: Pause works', act(c, 'pause'))
    r = send(1)
    record(f'{k}: paused in the middle of it, the next chunk is refused', refused(r, 'connection_paused'), r)
    record(f'{k}: so is any other call, and the tool list stays', refused(c.call('get_site_info'), 'connection_paused') and 'create_post' in c.tools())
    record(f'{k}: Resume works', act(c, 'resume'))
    sent = [send(i) for i in range(1, len(parts))]
    done = c.call('media_upload_finish', {'upload_id': upload})
    record(f'{k}: the upload finishes after it', all(map(okay, sent)) and okay(done), done)

    # ── A damaged or missing policy ──────────────────────────────────────
    stored = db(f"SELECT TO_BASE64(policy) FROM {PREFIX}iato_mcp_connections WHERE connection_key='{c.key}'").replace('\\n', '').replace('\n', '')
    for what, value in (('cut short', '{"v":1,"preset":"fu'), ('empty', ''), ('an unknown preset', '{"v":1,"preset":"superuser","tools":[]}')):
        db(f"UPDATE {PREFIX}iato_mcp_connections SET policy='{value}' WHERE connection_key='{c.key}'")
        r = c.call('get_site_info')
        record(f'{k}: a policy {what} refuses the call', refused(r, 'connection_policy_invalid') and set() == c.tools(), r)
    record(f'{k}: the tab says so', 'missing or damaged' in tab(c.key), None)
    db(f"DELETE FROM {PREFIX}iato_mcp_connections WHERE connection_key='{c.key}'")
    r = c.call('update_post', {'id': PERSON, 'title': SECRET})
    record(f'{k}: no policy at all refuses it too', refused(r, 'connection_policy_invalid', 'no_preset' if 'Application Password' == k else None), r)
    set_policy(c, 'drafts_only')
    record(f'{k}: choosing a preset again brings it back, with its posts still its own', okay(c.call('update_post', {'id': own, 'title': f'{T} own draft, again'})))

    # ── The refusal log ──────────────────────────────────────────────────
    rows = db(f"SELECT CONCAT_WS('|', created_at, user_id, tool_name, target_id, code, reason) FROM {PREFIX}iato_mcp_refusals WHERE connection_key='{c.key}'")
    codes = {line.split('|')[4] for line in rows.splitlines()}
    record(f'{k}: every refusal code is in the log', {'connection_paused', 'connection_tool_not_allowed', 'connection_not_owner', 'connection_post_locked', 'connection_publish_not_allowed', 'connection_daily_limit', 'connection_policy_invalid'} <= codes, sorted(codes))
    record(f'{k}: with the tool and the target', f'|update_post|{PERSON}|connection_not_owner|not_created_here' in rows, rows[:300])
    log = db(f"SELECT COUNT(*) FROM {PREFIX}iato_mcp_refusals WHERE CONCAT_WS('|', tool_name, code, reason, connection_key) LIKE '%SECRET%'") + db(f"SELECT COUNT(*) FROM {PREFIX}iato_mcp_call_log WHERE request_args LIKE '%{SECRET}%'")
    record(f'{k}: neither log holds what the refused calls tried to write', '00' == log, log)
    record(f'{k}: the tab shows recent refusals', 'connection_post_locked' in tab(c.key) or 'locked' in tab(c.key).lower())
    record(f'{k}: no refused text is anywhere in the site\'s posts', [] == php(f'echo wp_json_encode( get_posts( [ "post_type" => "any", "post_status" => "any", "numberposts" => -1, "fields" => "ids", "s" => "{SECRET}" ] ) );'))


def shown_checks():
    """What a post shows from elsewhere, what hides behind an ID or a count, and what moves while a file arrives."""
    c = oauth(f'{T} shown', 'publish_and_lock')
    set_policy(c, 'publish_and_lock', add=['get_elementor_data', 'update_elementor_data'], limit=20)
    print('# what is not published stays unknown')
    word = 'withdrawn' + secrets.token_hex(4)
    ids = php(f'''$p = wp_insert_post( [ "post_status" => "publish", "post_title" => "{T} with a revision", "post_content" => "clean one" ] );
        wp_update_post( [ "ID" => $p, "post_content" => "{word}" ] ); wp_update_post( [ "ID" => $p, "post_content" => "clean two" ] );
        $r = 0; foreach ( wp_get_post_revisions( $p ) as $v ) {{ if ( "{word}" === $v->post_content ) {{ $r = $v->ID; }} }}
        $k = wp_insert_post( [ "post_status" => "publish", "post_title" => "{T} with a password", "post_content" => "{word}", "post_password" => "pw" ] );
        $d = wp_insert_post( [ "post_status" => "draft", "post_title" => "{T} planned", "post_name" => "{T}-planned", "post_content" => "{word}" ] );
        echo wp_json_encode( [ $p, $r, $k, $d ] );''')
    edited, revision, locked, planned = ids
    same = lambda r, i: r['_text'].replace(str(i), 'N')
    missing = c.call('get_post', {'id': 99999999})
    record('a post that does not exist', refused(missing, 'connection_not_owner', 'not_published'), missing)
    for what, i in (('an old version of a published post', revision), ('a post with a password', locked), ('a draft', planned)):
        r = c.call('get_post', {'id': i})
        record(f'{what} gets the same answer', i and same(r, i) == same(missing, 99999999), r)
    by_slug = [c.call('get_post', {'slug': s}) for s in (f'{T}-planned', f'{T}-no-such-post')]
    record('by its slug too', by_slug[0]['_text'] == by_slug[1]['_text'] and refused(by_slug[0], 'connection_not_owner'), by_slug)
    record('while the published post is read', okay(c.call('get_post', {'id': edited})))
    r = c.call('search_posts', {'query': word, 'per_page': 50})
    record('a search does not say what is in a post with a password', okay(r) and 0 == r.get('total', len(r.get('posts', r.get('results', [])))) and str(locked) not in r['_text'], r)
    mine = [c.call('create_post', {'title': f'{T} mine {i}', 'content': '<p>x</p>'}).get('id', 0) for i in range(2)]
    r = c.call('get_posts', {'status': 'draft', 'per_page': 1})
    record('a list counts only its own drafts', 2 == r.get('total') == r.get('total_pages') and 'hidden' not in r, r)
    r = c.call('update_post', {'id': mine[0], 'slug': f'{T}-planned'})
    record('a slug somebody else\'s draft has: refused without saying which', r.get('isError') and 'used by another post' in r['_text'] and str(planned) not in r['_text'], r)

    print('# what a post may show')
    body = {
        'every image of no post': '<p>x</p>[gallery id="0"]',
        'the images of a draft': f'[gallery id={planned}]',
        'a draft as a template': f'[elementor-template id="{planned}"]',
    }
    for what, content in body.items():
        for args in ({}, {'dry_run': True}):
            r = c.call('create_post', {'title': f'{T} {SECRET}', 'content': content, 'status': 'publish', **args})
            record(f'publishing {what} {args or ""} is refused', refused(r, 'connection_publish_not_allowed', 'shows_unpublished'), r)
        saved = c.call('update_post', {'id': mine[0], 'content': content})
        r = c.call('update_post', {'id': mine[0], 'status': 'publish'})
        record('a draft may hold it, and cannot be published with it', okay(saved) and refused(r, 'connection_publish_not_allowed', 'shows_unpublished') and 'draft' == state(mine[0])['status'], (saved, r))
    record('nothing was published', [] == live_posts(SECRET))
    story = c.call('create_post', {'title': f'{T} in a widget', 'content': ''}).get('id', 0)
    widget = json.dumps(TREE).replace('<p>Model text.</p>', '[gallery id=0]')
    record('Elementor data may hold it in a draft', okay(c.call('update_elementor_data', {'id': story, 'elementor_data': widget})))
    r = c.call('update_post', {'id': story, 'status': 'publish'})
    record('and cannot be published with it', refused(r, 'connection_publish_not_allowed', 'shows_unpublished') and 'draft' == state(story)['status'], r)
    r = c.call('update_post', {'id': mine[0], 'status': 'publish', 'content': '<p>x</p>[gallery]'})
    record('its own images are fine', okay(r) and 'publish' == state(mine[0])['status'], r)

    print('# while a file arrives')
    late = c.call('create_media', media('late', defer_subsizes=True, alt_text='First'))
    late_id = late.get('id') or late.get('attachment_id') or 0
    fixed = c.call('update_alt_text', {'id': late_id, 'alt': 'Corrected'})
    wp('cron', 'event', 'run', 'iato_mcp_generate_subsizes')
    alt = php(f'echo wp_json_encode( [ get_post_meta( {late_id}, "_wp_attachment_image_alt", true ), is_array( wp_get_attachment_metadata( {late_id} ) ) ] );')
    record('making the sizes later does not bring the first alt text back', okay(late) and okay(fixed) and ['Corrected', True] == alt, (late, fixed, alt))
    file = media('too late', attach_to_post=mine[1])
    files = f'echo count( glob( wp_get_upload_dir()["path"] . "/{file["filename"][:-4]}*" ) ) . "|" . count( get_posts( [ "post_type" => "attachment", "post_status" => "any", "numberposts" => -1, "s" => "{T} too late" ] ) );'
    php(f'update_option( "iato_test_publish_on_upload", [ "{file["filename"][:-4]}", {mine[1]} ] ); echo 1;')
    r = c.call('create_media', file)
    record('a post that goes live while its image is received does not get it', refused(r, 'connection_post_locked', 'published') and 'publish' == state(mine[1])['status'], r)
    left = php(files)
    record('and no file or media item is left', '0|0' == left, left)

    # A person publishes the draft with the gallery of images that belong to no post.
    php(f'wp_publish_post( {story} ); echo 1;')
    r = c.call('create_media', media(SECRET))
    record('with such a gallery live, an image of no post is refused', refused(r, 'connection_post_locked', 'shows_unattached'), r)
    r = c.call('update_alt_text', {'id': late_id, 'alt': SECRET})
    record('and so is new alt text for one it shows', refused(r, 'connection_post_locked', 'image_in_use'), r)
    draft = c.call('create_post', {'title': f'{T} next', 'content': '<p>x</p>'}).get('id', 0)
    r = c.call('create_media', media('for the next post', attach_to_post=draft))
    record('an image for its next draft is fine', okay(r), r)


def cross_checks():
    limited = Conn('Application Password', 'app:' + UUIDS['LIMITED'], basic('admin', os.environ['PW_LIMITED']))

    # ── One user, two connections, two addresses ─────────────────────────
    print('# one user, two connections, two addresses')
    agent_url = MSG + '/agent'
    st, hd, _ = http('POST', agent_url, {'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list'})
    found = re.search(r'resource_metadata="([^"]+)"', hd.get('www-authenticate', ''))
    meta = parsed(http('GET', found.group(1))[2]) if found else {}
    record('the labelled address answers 401 and points to its own discovery document', 401 == st and found and found.group(1).endswith('/message/agent') and agent_url == meta.get('resource'), (st, hd.get('www-authenticate'), meta))
    plain = parsed(http('GET', BASE + '/.well-known/oauth-protected-resource')[2])
    record('the plain address keeps its own', MSG == plain.get('resource'), plain)
    full = oauth(f'{T} full', 'full')
    agent = oauth(f'{T} agent', None, agent_url)
    record('a new approval for Claude starts on Full access', 'full' == agent.default and {'rollback', 'update_custom_css', 'create_menu'} <= agent.tools(), agent.default)
    record('the approval screen shows the address', '/message/agent' in agent.page)
    set_policy(agent, 'publish_and_lock')
    record('each connection of the same user has its own tools', {'rollback', 'update_custom_css', 'create_menu'} <= full.tools() and DRAFT_TOOLS == agent.tools())
    record('the agent\'s token does not work at the plain address', 401 == agent.rpc('tools/list', url=MSG)[0])
    record('nor the full access token at the agent\'s', 401 == full.rpc('tools/list', url=agent_url)[0])
    mine = agent.call('create_post', {'title': f'{T} by the agent'}).get('id', 0)
    record('the agent\'s draft is its own', okay(agent.call('update_post', {'id': mine, 'title': f'{T} by the agent, edited'})))
    theirs = full.call('create_post', {'title': f'{T} by the full connection'}).get('id', 0)
    r = agent.call('update_post', {'id': theirs, 'title': SECRET})
    record('a draft by the same user\'s other connection is not', refused(r, 'connection_not_owner'), r)
    record('the refusal names the preset and where to change it', 'publish_and_lock' == r.get('preset') and 'This connection is set to Publish and lock. An administrator can change what it may do in WordPress, under Settings > IATO MCP > Connections.' in r.get('message', '') and 'Stop here and report this' in r.get('message', ''), r)
    told = agent.rpc('initialize', {'protocolVersion': '2025-06-18', 'capabilities': {}, 'clientInfo': {'name': 't', 'version': '1'}})[2].get('result', {}).get('instructions', '')
    record('and so do its instructions', 'An administrator has set this connection to Publish and lock.' in told and "can change this connection's preset in WordPress, under Settings > IATO MCP > Connections." in told and 'Do not look for another tool' in told, told)
    record('the full access connection can correct a locked post', okay(agent.call('update_post', {'id': mine, 'status': 'publish'})) and okay(full.call('update_post', {'id': mine, 'title': f'{T} corrected'})))
    r = agent.call('update_post', {'id': mine, 'title': SECRET})
    record('while the agent still cannot', refused(r, 'connection_post_locked'), r)

    # ── Refreshing, and approving again ──────────────────────────────────
    client = db(f"SELECT client_id FROM {PREFIX}iato_mcp_oauth_grants WHERE grant_id='{agent.key[6:]}'")
    fresh = parsed(http('POST', BASE + '/oauth/token', urllib.parse.urlencode({'grant_type': 'refresh_token', 'refresh_token': agent.tokens['refresh_token'], 'client_id': client}))[2])
    agent.auth = 'Bearer ' + fresh.get('access_token', '')
    r = agent.call('update_post', {'id': mine, 'title': SECRET})
    record('a refreshed token keeps the policy and the locks', DRAFT_TOOLS == agent.tools() and refused(r, 'connection_post_locked'), fresh)
    unlocked = agent.call('create_post', {'title': f'{T} left as a draft'}).get('id', 0)
    page, tokens, key, default = authorize(client, None, agent_url)
    again = Conn('OAuth', key, 'Bearer ' + tokens.get('access_token', ''), agent_url)
    record('approving the client again makes a new connection, which starts on the earlier one\'s limit', key != agent.key and 'publish_and_lock' == default and 'publish_and_lock' == PolicyForm(tab(key)).preset, (key, default))
    record('the screen says why', 'was set to <strong>Publish and lock</strong>, so this one starts on it too' in page)
    r = again.call('update_post', {'id': unlocked, 'title': SECRET})
    record('and it has no claim on the earlier one\'s drafts', refused(r, 'connection_not_owner'), r)

    # ── What the approval screen starts on (1.23.1) ──────────────────────
    print('# what the approval screen starts on')
    # Ten more registrations: start a fresh count, as the setup does, or the limit of 10 per address refuses the last ones.
    db(f"DELETE FROM {PREFIX}options WHERE option_name LIKE '_transient%iato_mcp_oauth_reg_%'")
    started = 'Approve only if you started this connection yourself just now.'
    for host, cb in [('claude.ai', CB), ('claude.com', 'https://claude.com/api/mcp/auth_callback'), ('chatgpt.com', 'https://chatgpt.com/connector_platform_oauth_redirect'), ('chatgpt.com, per app', 'https://chatgpt.com/connector/oauth/live123')]:
        new = oauth(f'{T} new', None, MSG, cb)
        record(f'a new app sending the code to {host} starts on Full access', 'full' == new.default and 'It starts on Full access, so it can change and publish live pages.' in new.page and 'full' == PolicyForm(tab(new.key)).preset, (new.default, new.key))
        record(f'and its screen asks whether you started it ({host})', 1 == new.page.count(started) and 'class="auth-warning"' in new.page, new.page.count(started))
    for what, cb in [('somewhere else', 'https://example.com/api/mcp/auth_callback'), ('to a lookalike host', 'https://claude.ai.example.com/api/mcp/auth_callback'), ('to a subdomain', 'https://www.chatgpt.com/connector_platform_oauth_redirect'), ('to this computer', 'http://localhost:33418/callback')]:
        other = oauth(f'{T} Claude', None, MSG, cb)
        record(f'an app called Claude that sends the code {what} starts on Drafts only', 'drafts_only' == other.default and 'It starts on Drafts only. Choose Full access if it should edit existing pages, menus and SEO.' in other.page and 'drafts_only' == PolicyForm(tab(other.key)).preset, (other.default, other.key))
        local = 'localhost' in cb
        record(f'and its screen has ' + ('the local app warning, which asks once' if local else 'no warning'), (1 == other.page.count(started) and 'runs on this computer' in other.page) if local else (started not in other.page and 'class="auth-warning"' not in other.page), other.page.count(started))
    for what, sent, omit in [('no preset', None, True), ('an unknown preset', 'everything', False)]:
        page, tokens, key, default = authorize(register(f'{T} odd'), sent, MSG, CB, omit)
        record(f'an approval with {what} gets Drafts only, though the screen started on Full access', 'full' == default and 'drafts_only' == PolicyForm(tab(key)).preset, (default, key))

    # An earlier connection whose settings are damaged: Drafts only, even for Claude. One whose row the
    # daily job deleted 90 days after it ended: a new app again, so Claude starts on Full access.
    db(f"DELETE FROM {PREFIX}options WHERE option_name LIKE '_transient%iato_mcp_oauth_reg_%'")
    returning = register(f'{T} again', CB)
    _, _, re_key1, _ = authorize(returning, 'publish_and_lock')
    db(f"UPDATE {PREFIX}iato_mcp_connections SET policy='{{\"v\":1,\"preset\":\"fu' WHERE connection_key='{re_key1}'")
    re_screen, _, re_key2, re_starts = authorize(returning)
    record('an app whose earlier settings are damaged starts on Drafts only, even at claude.ai', 'drafts_only' == re_starts and 'could not be read, so this one starts on Drafts only' in re_screen and started not in re_screen and 'drafts_only' == PolicyForm(tab(re_key2)).preset, (re_starts, re_key2))
    db(f"UPDATE {PREFIX}iato_mcp_oauth_grants SET revoked_at=UTC_TIMESTAMP(), revoked_reason='admin' WHERE grant_id='{re_key2[6:]}'")
    db(f"DELETE FROM {PREFIX}iato_mcp_connections WHERE connection_key='{re_key2}'")
    re_screen, _, re_key3, re_starts = authorize(returning)
    record('once its row is deleted after it ended, it starts as a new app: Full access at claude.ai', 'full' == re_starts and 'It starts on Full access' in re_screen and 1 == re_screen.count(started) and 'full' == PolicyForm(tab(re_key3)).preset, (re_starts, re_key3))

    # ── Application Passwords: what a restricted one still reaches ───────
    print('# Application Passwords')
    everywhere = Conn('full password', 'app:' + UUIDS['FULL'], basic('admin', os.environ['PW_FULL']))
    fresh_pw = Conn('password without a preset', 'app:' + UUIDS['NONE'], basic('admin', os.environ['PW_NONE']))
    start = fresh_pw.rpc('initialize', {'protocolVersion': '2025-06-18', 'capabilities': {}, 'clientInfo': {'name': 't', 'version': '1'}})[2].get('result', {})
    r = fresh_pw.call('get_site_info')
    record('a new password connects, sees no tools and is refused', 'Connections' in start.get('instructions', '') and set() == fresh_pw.tools() and refused(r, 'connection_policy_invalid', 'no_preset') and 'Connections' in r['message'], (start.get('instructions'), r))
    record('the tab lists it as waiting for a preset', UUIDS['NONE'] in tab())
    set_policy(everywhere, 'full')
    xml = lambda auth: http('POST', BASE + '/xmlrpc.php', '<?xml version="1.0"?><methodCall><methodName>wp.getUsersBlogs</methodName><params><param><value><string>admin</string></value></param><param><value><string>' + base64.b64decode(auth[6:]).decode().split(':', 1)[1] + '</string></value></param></params></methodCall>', {'Content-Type': 'text/xml'})[2]
    me, posts = BASE + '/wp-json/wp/v2/users/me?context=edit', BASE + '/wp-json/wp/v2/posts'

    def reach(conn):
        h = {'Authorization': conn.auth}
        batch = {'requests': [{'method': 'POST', 'path': '/wp/v2/posts', 'body': {'title': f'{T} batch', 'status': 'draft'}}]}
        return {
            'REST read': http('GET', me, headers=h)[0], 'REST write': http('POST', posts, {'title': f'{T} core', 'status': 'draft'}, h)[0],
            'REST batch': http('POST', BASE + '/wp-json/batch/v1', batch, h)[0], 'rest_route': http('GET', BASE + '/?rest_route=/wp/v2/users/me', headers=h)[0],
            'public REST': http('GET', posts, headers=h)[0], 'XML-RPC': 403 if 'faultCode' in xml(conn.auth) else 200,
        }
    open_ = {'REST read': 200, 'REST write': 201, 'REST batch': 207, 'rest_route': 200, 'public REST': 200, 'XML-RPC': 200}
    for preset in ('read_only', 'drafts_only', 'publish_and_lock'):
        set_policy(limited, preset)
        got = reach(limited)
        record(f'a {preset} password reaches nothing but this plugin', {403} == set(got.values()) and okay(limited.call('get_site_info')), got)
    record('and works at a labelled address too', DRAFT_TOOLS == {t['name'] for t in limited.rpc('tools/list', url=agent_url)[2]['result']['tools']})
    plain_route = limited.rpc('tools/list', url=BASE + '/?rest_route=/iato-mcp/v1/message')
    record('and through ?rest_route=', 200 == plain_route[0] and plain_route[2]['result']['tools'], plain_route[0])
    secret = lambda conn: base64.b64decode(conn.auth[6:]).decode().split(':', 1)[1]
    token = lambda conn: http('POST', BASE + '/wp-json/iato-test/v1/token', {'username': 'admin', 'password': secret(conn)})
    record('a route that checks the password itself gives it no token', 403 == token(limited)[0] and 'token_for' not in token(limited)[2], token(limited))
    record('and one with Full access gets it', 200 == token(everywhere)[0], token(everywhere))
    php('update_option( "iato_test_rest_answered", 1 ); echo 1;')
    got = reach(limited)
    record('another plugin answering first changes nothing', {403} == set(got.values()) and okay(limited.call('get_site_info')), got)
    record('for Full access either', open_ == reach(everywhere), reach(everywhere))
    php('delete_option( "iato_test_rest_answered" ); echo 1;')
    note = 'Anyone who has the link can see the draft'
    record('the tab says what adding create_preview_link means', note in tab(limited.key) and note not in tab(everywhere.key))
    refused_text = http('GET', me, headers={'Authorization': limited.auth})[2]
    record('the refusal says why', 'iato_mcp_password_restricted' in refused_text, refused_text[:200])
    record('a Full access password reaches what it did before', open_ == reach(everywhere), reach(everywhere))
    record('so does one with no preset yet', open_ == reach(fresh_pw), reach(fresh_pw))
    record('the same user signs in to wp-admin as before', login('admin', os.environ.get('ADMIN_LOGIN_PW', 'password')) is not None)

    other = Conn('other Basic auth', '', basic('other-basic', os.environ['OTHER_BASIC']))
    record('the test plugin\'s Basic auth works on the REST API', 200 == http('GET', me, headers={'Authorization': other.auth})[0])
    r = other.call('get_site_info')
    record('Basic auth from another plugin is refused, with what to do instead', refused(r, 'connection_policy_invalid', 'no_application_password') and 'Application Password' in r['message'], r)
    record('and gets no tools', set() == other.tools())

    # ── A user with fewer rights ─────────────────────────────────────────
    author = Conn('author', 'app:' + UUIDS['AUTHOR'], basic('author', os.environ['PW_AUTHOR']))
    set_policy(author, 'publish_and_lock')
    record('an Author\'s password runs under Publish and lock', okay(author.call('get_site_info')))
    by_author = author.call('create_post', {'title': f'{T} by an author', 'content': '<p>x</p>'}).get('id', 0)
    record('publishes its post', okay(author.call('update_post', {'id': by_author, 'status': 'publish'})) and 'publish' == state(by_author)['status'])
    record('and is locked out of it', refused(author.call('update_post', {'id': by_author, 'title': SECRET}), 'connection_post_locked'))
    set_policy(author, 'full')
    r = author.call('update_post', {'id': PERSON, 'title': SECRET})
    record('Full access gives a user nothing WordPress does not', bool(r.get('isError')) and not str(r.get('error', '')).startswith('connection_') and 'by a person' in state(PERSON)['title'], r)

    # ── Another plugin changes the status ────────────────────────────────
    print('# other cases')
    set_policy(limited, 'drafts_only')
    php(f'update_option( "iato_test_force_publish", "{T} forced" ); echo 1;')
    forced = limited.call('create_post', {'title': f'{T} forced', 'content': '<p>x</p>'}).get('id', 0)
    record('a plugin that publishes every save cannot publish for Drafts only', forced and 'draft' == state(forced)['status'], state(forced))
    php('delete_option( "iato_test_force_publish" ); echo 1;')

    # A person publishes the agent's draft, or trashes it.
    handed = limited.call('create_post', {'title': f'{T} handed over'}).get('id', 0)
    binned = limited.call('create_post', {'title': f'{T} binned'}).get('id', 0)
    php(f'wp_publish_post( {handed} ); wp_trash_post( {binned} ); echo 1;')
    r = limited.call('update_post', {'id': handed, 'title': SECRET})
    record('a draft a person published is locked for Drafts only', refused(r, 'connection_post_locked', 'published'), r)
    r = limited.call('update_post', {'id': binned, 'status': 'draft'})
    record('a draft a person trashed stays in the Trash', refused(r, 'connection_post_locked', 'in_trash'), r)

    # Two passwords of one user do not share an upload.
    blob = png()
    up = limited.call('media_upload_start', {'filename': f'{T}-mine.png', 'mime_type': 'image/png', 'total_bytes': len(blob), 'sha256': hashlib.sha256(blob).hexdigest()}).get('upload_id', '')
    r = everywhere.call('media_upload_chunk', {'upload_id': up, 'index': 0, 'data': base64.b64encode(blob[:3000]).decode()})
    record('an upload belongs to the connection that started it', bool(up) and bool(r.get('isError')), r)

    # ── Keys, revoking and deleting ──────────────────────────────────────
    site = Conn('Site API key', 'site_key', 'Bearer ' + os.environ['KEY'])
    set_policy(site, 'read_only')
    key = php('$k = get_option( "iato_mcp_key" ); IATO_MCP_Auth::rotate_key(); $n = get_option( "iato_mcp_key" ); echo wp_json_encode( [ $k !== $n, $n ] );')
    rotated = Conn('Site API key', 'site_key', 'Bearer ' + key[1])
    record('a regenerated key keeps its policy', key[0] and 401 == site.rpc('tools/list')[0] and 'create_post' not in rotated.tools() and 'get_post' in rotated.tools())
    php(f'update_option( "iato_mcp_key", "{os.environ["KEY"]}" ); echo 1;')
    record('the key is back', 200 == site.rpc('tools/list')[0])

    revoke = re.search(r'name="action" value="iato_mcp_oauth_revoke">.*?name="_wpnonce" value="([^"]+)"', tab(full.key), re.S)
    http('POST', BASE + '/wp-admin/admin-post.php', urllib.parse.urlencode({'action': 'iato_mcp_oauth_revoke', 'return_tab': 'connections', 'grant_id': full.key[6:], '_wpnonce': revoke.group(1) if revoke else ''}), opener=admin)
    record('Revoke on the tab ends the connection, and it leaves the list', 401 == full.rpc('tools/list')[0] and full.key[6:] not in tab() and agent.key[6:] in tab())
    gone = php(f'WP_Application_Passwords::delete_application_password( 1, "{UUIDS["OTHER"]}" ); echo 1;')
    record('a deleted password cannot connect', 401 == Conn('', '', basic('admin', os.environ['PW_OTHER'])).rpc('tools/list')[0], gone)
    php(f'WP_Application_Passwords::delete_application_password( 1, "{UUIDS["LIMITED"]}" ); echo 1;')
    ended = db(f"SELECT ended_at IS NOT NULL FROM {PREFIX}iato_mcp_connections WHERE connection_key='{limited.key}'")
    record('deleting a password ends its connection', '1' == ended and 401 == limited.rpc('tools/list')[0], ended)

    # ── Who may change a policy ──────────────────────────────────────────
    form = PolicyForm(tab(again.key))
    st, _, _ = http('POST', BASE + '/wp-admin/admin-post.php', urllib.parse.urlencode({**form.hidden, '_wpnonce': 'x', 'preset': 'full'}), opener=admin)
    record('saving without the nonce is refused', 403 == st and 'publish_and_lock' == PolicyForm(tab(again.key)).preset, st)
    st, _, _ = http('POST', BASE + '/wp-admin/admin-post.php', urllib.parse.urlencode({**form.hidden, 'preset': 'full'}), {'Authorization': again.auth})
    record('an access token cannot post the form', 'publish_and_lock' == PolicyForm(tab(again.key)).preset, st)
    names = everywhere.tools()
    record('no tool reads or writes a policy', not [n for n in names if 'connection' in n or 'policy' in n or 'permission' in n])


site_key = Conn('Site API key', 'site_key', 'Bearer ' + os.environ['KEY'])
try:
    if PART in ('', 'oauth'):
        run_kind(oauth(f'{T} kinds', 'full'))
    if PART in ('', 'password'):
        run_kind(Conn('Application Password', 'app:' + UUIDS['OTHER'], basic('admin', os.environ['PW_OTHER'])))
    if PART in ('', 'key'):
        run_kind(site_key)
    if PART in ('', 'shown'):
        shown_checks()
    if PART in ('', 'cross'):
        cross_checks()
finally:
    if PART in ('', 'key', 'cross'):
        set_policy(site_key, 'full')
        db(f"UPDATE {PREFIX}iato_mcp_connections SET publish_day=NULL, publish_count=0 WHERE connection_key='site_key'")

print(f'\n{passes} passed, {len(fails)} failed')
for name in fails:
    print('  - ' + name)
sys.exit(1 if fails else 0)
