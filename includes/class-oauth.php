<?php
/**
 * OAuth 2.1 authorization server for MCP clients (Claude.ai, Claude Desktop,
 * Claude Code, Cursor, ...). Follows the MCP authorization specification,
 * revision 2026-07-28: Protected Resource Metadata (RFC 9728), Authorization
 * Server Metadata (RFC 8414), PKCE S256 (required), Resource Indicators
 * (RFC 8707), the `iss` response parameter (RFC 9207), Dynamic Client
 * Registration (RFC 7591, kept for compatibility: Claude registers this way)
 * and Token Revocation (RFC 7009).
 *
 * Credentials (since 1.13.0; before that every step handed out the site key):
 *   - authorization code: random, single use, 5 minutes, bound to the client,
 *     redirect URI, PKCE challenge, approving administrator and the user the
 *     connection acts as;
 *   - access token: random, per grant, 1 hour, prefixed `iato_at_`;
 *   - refresh token: random, rotating, 30-day sliding expiry, `iato_rt_`;
 *   - absolute grant lifetime 180 days (filter `iato_mcp_oauth_grant_lifetime`).
 * All of them are stored as SHA-256 hashes in the tables owned by
 * IATO_MCP_OAuth_Store. A token acts as the WordPress user the administrator
 * chose when approving it, by default that administrator (1.24.0);
 * IATO_MCP_Auth re-checks both users on every request
 * (IATO_MCP_Auth::oauth_users_state()). The site key is never
 * involved and keeps working unchanged on the Bearer path.
 *
 * Endpoints (served from the `init` hook, so they work on any permalink
 * setting): /.well-known/oauth-protected-resource[/...], /.well-known/
 * oauth-authorization-server, /oauth/register, /oauth/authorize, /oauth/token,
 * /oauth/revoke. The request wrappers (handle_*) read the request and exit;
 * the *_response() / validate_* / approve() / deny() methods take plain
 * arrays and a clock and return plain arrays, so the protocol logic is
 * unit-tested without WordPress.
 *
 * @package IATO_MCP
 */

defined( 'ABSPATH' ) || exit;

class IATO_MCP_OAuth {

	/** Authorization code lifetime, seconds. */
	public const CODE_TTL = 300;
	/** Access token lifetime, seconds. */
	public const ACCESS_TTL = 3600;
	/** Refresh token lifetime, seconds (sliding: each rotation issues a fresh one). */
	public const REFRESH_TTL = 30 * 86400;
	/** Absolute grant lifetime from consent, seconds. Filter: iato_mcp_oauth_grant_lifetime. */
	public const GRANT_LIFETIME = 180 * 86400;
	/** Registered clients that never completed an authorization are pruned after this. */
	public const CLIENT_PENDING_TTL = 86400;
	/** Authorized clients with no live grant for this long are pruned. */
	public const CLIENT_IDLE_TTL = 30 * 86400;
	/** Expired / consumed / revoked token rows are kept this long (replay detection). */
	public const TOKEN_RETENTION = 30 * 86400;
	/** Default registration limits: [max, window seconds]. Filter: iato_mcp_oauth_registration_limits. */
	public const REGISTRATION_LIMITS = [
		'ip'   => [ 10, 600 ],
		'site' => [ 100, 3600 ],
	];
	/** Hosts that may use plain http redirect URIs (RFC 8252 loopback, plus localhost for Claude Code). */
	public const LOOPBACK_HOSTS = [ 'localhost', '127.0.0.1', '[::1]' ];
	/**
	 * Where Claude and ChatGPT send the code (1.23.1). The approval screen starts on Full
	 * access only when the redirect URI goes over https to exactly one of these hosts, with
	 * no subdomain, port or user name. Filter: iato_mcp_oauth_full_access_hosts.
	 */
	public const FULL_ACCESS_HOSTS = [ 'claude.ai', 'claude.com', 'chatgpt.com' ];
	/**
	 * A label in an MCP address, /iato-mcp/v1/message/<label> (1.23.0): 1 to 40 lowercase
	 * letters, digits and hyphens. It is only a name, for clients that refuse two
	 * connectors with the same address, and grants nothing.
	 */
	public const LABEL_PATTERN = '[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?';
	/** Registration accepts at most this many redirect URIs. */
	public const MAX_REDIRECT_URIS = 10;
	/**
	 * The approval screen lists at most this many users a connection can act as (1.24.0).
	 * A site with more gets a field for the user name instead.
	 */
	public const MAX_LISTED_USERS = 200;

	private const GRANT_TYPES    = [ 'authorization_code', 'refresh_token' ];
	private const RESPONSE_TYPES = [ 'code' ];

	/**
	 * Hook into WordPress early to intercept OAuth paths.
	 */
	public static function init(): void {
		add_action( 'init', [ self::class, 'handle_request' ], 1 );
	}

	/**
	 * Route the request to the correct OAuth handler.
	 */
	public static function handle_request(): void {
		$path = self::get_request_path();

		// Path-aware protected resource metadata (RFC 9728 §3.1): clients that
		// get no WWW-Authenticate pointer try /.well-known/oauth-protected-resource/
		// <mcp path> before the root document. Both describe the same resource, unless
		// the path ends in a label: that is a resource of its own.
		if ( '.well-known/oauth-protected-resource' === $path || str_starts_with( $path, '.well-known/oauth-protected-resource/' ) ) {
			self::json_response( self::resource_metadata( self::label_of_route( $path ) ?? '' ) );
		}

		switch ( $path ) {
			case '.well-known/oauth-authorization-server':
				self::json_response( self::metadata() );
				break;
			case 'oauth/register':
				self::handle_register();
				break;
			case 'oauth/authorize':
				self::handle_authorize();
				break;
			case 'oauth/token':
				self::handle_token();
				break;
			case 'oauth/revoke':
				self::handle_revoke();
				break;
		}
	}

	// ── Metadata ──────────────────────────────────────────────────────────

	/**
	 * The issuer identifier. Used verbatim for the metadata `issuer`, the
	 * protected-resource `authorization_servers` entry and the `iss`
	 * authorization-response parameter, which clients compare as strings.
	 */
	public static function issuer(): string {
		return home_url();
	}

	/** Canonical resource URI of the MCP server (RFC 8707 §2), or of its address with this label. */
	public static function canonical_resource( string $label = '' ): string {
		return rest_url( 'iato-mcp/v1/message' ) . ( '' !== $label ? '/' . $label : '' );
	}

	/**
	 * The label at the end of an MCP address: '' for the plain one, null when the path is
	 * not the MCP address at all.
	 *
	 * @param string $path A REST route, or the path of a discovery document.
	 */
	public static function label_of_route( string $path ): ?string {
		if ( 1 !== preg_match( '~(?:^|/)iato-mcp/v1/message(?:/(' . self::LABEL_PATTERN . '))?/?$~Di', $path, $found ) ) {
			return null;
		}
		return strtolower( $found[1] ?? '' );
	}

	/** Where a client that got a 401 finds the Protected Resource Metadata of the address it used. */
	public static function metadata_url( string $label = '' ): string {
		$url = home_url( '/.well-known/oauth-protected-resource' );
		if ( '' === $label ) {
			return $url;
		}
		return $url . '/' . trim( rest_get_url_prefix(), '/' ) . '/iato-mcp/v1/message/' . $label;
	}

	/** Protected Resource Metadata (RFC 9728). */
	public static function resource_metadata( string $label = '' ): array {
		return [
			'resource'                 => self::canonical_resource( $label ),
			'resource_name'            => 'IATO MCP' . ( '' !== $label ? ' (' . $label . ')' : '' ),
			'authorization_servers'    => [ self::issuer() ],
			'bearer_methods_supported' => [ 'header' ],
		];
	}

	/** Authorization Server Metadata (RFC 8414). */
	public static function metadata(): array {
		$base = self::issuer();

		return [
			'issuer'                                         => $base,
			'authorization_endpoint'                         => $base . '/oauth/authorize',
			'token_endpoint'                                 => $base . '/oauth/token',
			'registration_endpoint'                          => $base . '/oauth/register',
			'revocation_endpoint'                            => $base . '/oauth/revoke',
			'response_types_supported'                       => self::RESPONSE_TYPES,
			'grant_types_supported'                          => self::GRANT_TYPES,
			'code_challenge_methods_supported'               => [ 'S256' ],
			'token_endpoint_auth_methods_supported'          => [ 'none' ],
			'revocation_endpoint_auth_methods_supported'     => [ 'none' ],
			'authorization_response_iss_parameter_supported' => true,
		];
	}

	// ── Resource indicator (RFC 8707) ─────────────────────────────────────

	/**
	 * Normalise a resource URI for comparison: lowercase scheme and host, no
	 * default port, no trailing slash, query kept (plain permalinks put the
	 * route in ?rest_route=). Null when the value is not an absolute URI or
	 * carries a fragment.
	 */
	public static function normalize_resource( string $url ): ?string {
		$url = trim( $url );
		if ( '' === $url ) {
			return null;
		}
		$p = parse_url( $url );
		if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) || isset( $p['fragment'] ) ) {
			return null;
		}
		$scheme = strtolower( $p['scheme'] );
		$host   = strtolower( $p['host'] );
		$port   = isset( $p['port'] ) ? (int) $p['port'] : 0;
		if ( ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ) {
			$port = 0;
		}
		$path = rtrim( $p['path'] ?? '', '/' );
		if ( '' === $path && isset( $p['query'] ) && '' !== $p['query'] ) {
			$path = '/';
		}
		$out  = $scheme . '://' . $host . ( $port ? ':' . $port : '' ) . $path;
		if ( isset( $p['query'] ) && '' !== $p['query'] ) {
			$out .= '?' . $p['query'];
		}
		return $out;
	}

	/**
	 * Check a `resource` parameter against this server. Absent is fine (the
	 * parameter is a client MUST, but tokens are only ever valid here anyway).
	 * An https resource is accepted for an http canonical URL with the same
	 * host and path (a site behind a TLS-terminating proxy whose home URL is
	 * still http); the reverse is refused. The caller logs upgrades.
	 *
	 * The address may end in a label (1.23.0), which is returned. A client that names no
	 * address gets the plain one.
	 *
	 * @param string|null $granted The label the authorization was given for, when there is
	 *                             one to compare with: a resource with another is refused.
	 * @return array{ok:bool,upgraded:bool,label:string}
	 */
	public static function resource_check( ?string $resource, ?string $granted = null ): array {
		$refused = [ 'ok' => false, 'upgraded' => false, 'label' => '' ];
		if ( null === $resource || '' === trim( $resource ) ) {
			return [ 'ok' => true, 'upgraded' => false, 'label' => $granted ?? '' ];
		}
		$given = self::normalize_resource( $resource );
		$canon = self::normalize_resource( self::canonical_resource() );
		if ( null === $given || null === $canon ) {
			return $refused;
		}
		$upgraded = str_starts_with( $canon, 'http://' ) && str_starts_with( $given, 'https://' );
		if ( $upgraded ) {
			$given = 'http://' . substr( $given, 8 );
		}
		if ( ! str_starts_with( $given, $canon ) || 1 !== preg_match( '~^(?:/(' . self::LABEL_PATTERN . '))?$~Di', substr( $given, strlen( $canon ) ), $found ) ) {
			return $refused;
		}
		$label = strtolower( $found[1] ?? '' );
		return null !== $granted && $granted !== $label ? $refused : [ 'ok' => true, 'upgraded' => $upgraded, 'label' => $label ];
	}

	// ── Redirect URIs ─────────────────────────────────────────────────────

	public static function is_loopback_host( string $host ): bool {
		return in_array( strtolower( $host ), self::LOOPBACK_HOSTS, true );
	}

	/**
	 * Registration-time rule (MCP spec, Security Considerations): https, or
	 * plain http to a loopback host. No fragment, no whitespace or control
	 * characters, no credentials. Validated before any WordPress escaping so
	 * the stored value is exactly what the client registered.
	 */
	public static function validate_redirect_uri( string $uri ): bool {
		if ( '' === $uri || strlen( $uri ) > 2000 || preg_match( '/[\s\x00-\x1f\x7f]/', $uri ) ) {
			return false;
		}
		$p = parse_url( $uri );
		if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) || isset( $p['fragment'] ) || isset( $p['user'] ) || isset( $p['pass'] ) ) {
			return false;
		}
		$scheme = strtolower( $p['scheme'] );
		if ( 'https' === $scheme ) {
			return true;
		}
		return 'http' === $scheme && self::is_loopback_host( $p['host'] );
	}

	/**
	 * Authorization-time match: exact, or port-agnostic when both URIs are
	 * plain http to the same loopback host with the same path and query
	 * (RFC 8252 §7.3; Claude Code picks an ephemeral port per session).
	 */
	public static function redirect_uri_matches( string $registered, string $given ): bool {
		if ( $registered === $given ) {
			return true;
		}
		$a = parse_url( $registered );
		$b = parse_url( $given );
		if ( ! is_array( $a ) || ! is_array( $b ) ) {
			return false;
		}
		if ( 'http' !== strtolower( $a['scheme'] ?? '' ) || 'http' !== strtolower( $b['scheme'] ?? '' ) ) {
			return false;
		}
		$host_a = strtolower( $a['host'] ?? '' );
		$host_b = strtolower( $b['host'] ?? '' );
		if ( '' === $host_a || $host_a !== $host_b || ! self::is_loopback_host( $host_a ) ) {
			return false;
		}
		if ( isset( $a['user'] ) || isset( $b['user'] ) || isset( $a['fragment'] ) || isset( $b['fragment'] ) ) {
			return false;
		}
		return ( $a['path'] ?? '' ) === ( $b['path'] ?? '' ) && ( $a['query'] ?? null ) === ( $b['query'] ?? null );
	}

	/** Append query parameters to a redirect URI that may already carry a query. */
	public static function append_query( string $url, array $params ): string {
		$qs = http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
		if ( '' === $qs ) {
			return $url;
		}
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $qs;
	}

	// ── Dynamic Client Registration (RFC 7591) ──────────────────────────────

	private static function handle_register(): void {
		if ( 'POST' !== self::request_method() ) {
			self::json_response( [ 'error' => 'invalid_request', 'error_description' => 'POST required' ], 405 );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- raw request body.
		$body = json_decode( (string) file_get_contents( 'php://input' ), true );
		if ( ! is_array( $body ) ) {
			self::json_response( [ 'error' => 'invalid_request', 'error_description' => 'Invalid JSON body' ], 400 );
		}

		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$res = self::register_response( $body, $ip, time() );
		self::log_step( 'register', $res['log'] ?? null, 0 );
		self::json_response( $res['body'], $res['status'], $res['headers'] ?? [] );
	}

	/**
	 * @param array<string,mixed> $body decoded registration request
	 * @return array{status:int,body:array,headers?:array<string,string>}
	 */
	public static function register_response( array $body, string $ip, int $now ): array {
		$name = sanitize_text_field( is_scalar( $body['client_name'] ?? null ) ? (string) $body['client_name'] : '' );
		$name = mb_substr( $name, 0, 100 );
		if ( '' === $name ) {
			$name = 'Unknown client';
		}
		// Every answer says what to log (1.23.0), so Diagnostics shows why a client could
		// not sign in: Claude reports any refusal here as "Couldn't register with sign-in service".
		$refuse = static function ( int $status, string $error, string $description, array $extra = [] ) use ( $name ): array {
			return [
				'status' => $status,
				'body'   => [ 'error' => $error, 'error_description' => $description ],
				'log'    => [ 'status' => 'error', 'error_code' => $extra['code'] ?? $error, 'message' => $description, 'args' => [ 'client_name' => $name ] + ( $extra['args'] ?? [] ) ],
			];
		};

		[ $wait, $limit ] = self::registration_rate_limit( $ip, $now );
		if ( $wait > 0 ) {
			$refused            = $refuse(
				429,
				'invalid_request',
				'Too many client registrations. Retry later.',
				[ 'code' => 'rate_limited', 'args' => [ 'limit' => $limit, 'retry_after' => $wait ] ]
			);
			$refused['headers'] = [ 'Retry-After' => (string) $wait ];
			$refused['log']['message'] = sprintf( 'Too many client registrations from %s. New ones are refused for %d more seconds.', 'ip' === $limit ? 'this address' : 'all addresses together', $wait );
			return $refused;
		}

		$uris = $body['redirect_uris'] ?? null;
		if ( ! is_array( $uris ) || empty( $uris ) ) {
			return $refuse( 400, 'invalid_client_metadata', 'redirect_uris required' );
		}
		if ( count( $uris ) > self::MAX_REDIRECT_URIS ) {
			return $refuse( 400, 'invalid_client_metadata', 'at most ' . self::MAX_REDIRECT_URIS . ' redirect_uris are accepted' );
		}
		$clean = [];
		foreach ( $uris as $uri ) {
			if ( ! is_string( $uri ) || ! self::validate_redirect_uri( $uri ) ) {
				return $refuse( 400, 'invalid_redirect_uri', 'redirect_uris must use https, or http to localhost / 127.0.0.1 / [::1], without a fragment' );
			}
			$clean[ $uri ] = true;
		}
		$clean = array_keys( $clean );

		$auth_method = $body['token_endpoint_auth_method'] ?? 'none';
		if ( 'none' !== $auth_method ) {
			return $refuse( 400, 'invalid_client_metadata', 'only token_endpoint_auth_method "none" is supported (public clients)' );
		}

		$store = IATO_MCP_OAuth_Store::instance();
		$store->prune_clients( self::ts( $now - self::CLIENT_PENDING_TTL ), self::ts( $now - self::CLIENT_IDLE_TTL ) );

		$client_id = self::random_string( 24 );
		$stored    = $store->insert_client( [
			'client_id'       => $client_id,
			'client_name'     => $name,
			'redirect_uris'   => $clean,
			'registration_ip' => '' !== $ip ? substr( $ip, 0, 45 ) : null,
			'created_at'      => self::ts( $now ),
		] );
		if ( ! $stored ) {
			return $refuse( 500, 'server_error', 'the client registration could not be stored' );
		}

		return [
			'status' => 201,
			'body'   => [
				'client_id'                  => $client_id,
				'client_id_issued_at'        => $now,
				'client_name'                => $name,
				'redirect_uris'              => $clean,
				'grant_types'                => self::GRANT_TYPES,
				'response_types'             => self::RESPONSE_TYPES,
				'token_endpoint_auth_method' => 'none',
			],
			'log'    => [
				'status' => 'success',
				'args'   => [ 'client_id' => $client_id, 'client_name' => $name, 'redirect_hosts' => implode( ', ', array_unique( array_map( [ self::class, 'redirect_host' ], $clean ) ) ) ],
			],
		];
	}

	/**
	 * Fixed-window counters in transients: one per source IP, one for the
	 * site. Returns the seconds to wait, 0 when the registration may proceed.
	 * Behind a reverse proxy REMOTE_ADDR is the proxy, so the IP bucket is
	 * effectively a second site-wide bucket; the limits are filterable.
	 *
	 * @return array{0:int,1:string} The seconds to wait and the limit reached ('ip' or 'site').
	 */
	private static function registration_rate_limit( string $ip, int $now ): array {
		$limits  = apply_filters( 'iato_mcp_oauth_registration_limits', self::REGISTRATION_LIMITS );
		$buckets = [
			'ip'   => [ 'iato_mcp_oauth_reg_' . md5( $ip ), $limits['ip'] ?? self::REGISTRATION_LIMITS['ip'] ],
			'site' => [ 'iato_mcp_oauth_reg_site', $limits['site'] ?? self::REGISTRATION_LIMITS['site'] ],
		];
		foreach ( $buckets as $which => [ $key, $limit ] ) {
			[ $max, $window ] = $limit;
			if ( $max <= 0 ) {
				continue;
			}
			$b = get_transient( $key );
			if ( ! is_array( $b ) || (int) ( $b['until'] ?? 0 ) <= $now ) {
				$b = [ 'n' => 0, 'until' => $now + (int) $window ];
			}
			if ( (int) $b['n'] >= (int) $max ) {
				return [ max( 1, (int) $b['until'] - $now ), $which ];
			}
			$b['n'] = (int) $b['n'] + 1;
			set_transient( $key, $b, max( 1, (int) $b['until'] - $now ) );
		}
		return [ 0, '' ];
	}

	// ── Authorize ─────────────────────────────────────────────────────────

	private static function handle_authorize(): void {
		$method = self::request_method();
		if ( 'GET' !== $method && 'POST' !== $method ) {
			self::json_response( [ 'error' => 'invalid_request' ], 405 );
		}

		// Not logged in: to wp-login and back here. Logged in without
		// manage_options: a 403 page, not a login loop.
		if ( ! is_user_logged_in() ) {
			// wp_unslash only — sanitize_text_field strips %XX percent-encoded sequences
			// (HTML-entity defense), which would corrupt the inner redirect_uri parameter.
			// REQUEST_URI is server-set and consumed only as a redirect target via
			// wp_login_url() + wp_safe_redirect() (which validates the host).
			$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
			self::log_step( 'consent_login', [ 'status' => 'success', 'args' => self::authorize_log_args( $_GET ) ], 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- logged, not acted on.
			self::keep_out_of_page_caches();
			wp_safe_redirect( wp_login_url( self::login_return_url( $request_uri ) ) );
			exit;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			self::log_step( 'authorize', [ 'status' => 'error', 'error_code' => 'not_an_administrator', 'args' => self::authorize_log_args( $_GET ) ], (int) get_current_user_id() ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- logged, not acted on.
			self::render_forbidden_screen();
		}

		// OAuth params live in the query string on both GET and POST: the
		// consent form posts back to its own URL.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only parse; the POST branch checks the nonce.
		$query = is_array( $_GET ) ? wp_unslash( $_GET ) : [];
		$check = self::validate_authorize_request( $query );

		if ( 'json' === $check['kind'] ) {
			self::log_step( 'authorize', [ 'status' => 'error', 'error_code' => (string) ( $check['body']['error'] ?? '' ), 'message' => (string) ( $check['body']['error_description'] ?? '' ), 'args' => self::authorize_log_args( $query ) ], (int) get_current_user_id() );
			self::json_response( $check['body'], $check['status'] );
		}
		if ( 'redirect' === $check['kind'] ) {
			parse_str( (string) wp_parse_url( $check['url'], PHP_URL_QUERY ), $sent );
			self::log_step( 'authorize', [ 'status' => 'error', 'error_code' => (string) ( $sent['error'] ?? '' ), 'message' => (string) ( $sent['error_description'] ?? '' ), 'args' => self::authorize_log_args( $query ) ], (int) get_current_user_id() );
			self::redirect_to_client( $check['url'] );
		}

		$params = $check['params'];
		$client = $check['client'];

		if ( 'POST' === $method ) {
			check_admin_referer( self::consent_nonce_action( $params ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified just above.
			$decision = isset( $_POST['decision'] ) ? sanitize_text_field( wp_unslash( $_POST['decision'] ) ) : 'approve';
			if ( 'deny' === $decision ) {
				self::log_step( 'consent_denied', [ 'status' => 'success', 'args' => [ 'client_id' => $params['client_id'], 'address' => self::address_name( $params['label'] ) ] ], (int) get_current_user_id() );
				self::redirect_to_client( self::deny( $params ) );
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified just above; posted_preset() keeps only an exact preset.
			$preset   = self::posted_preset( isset( $_POST['preset'] ) ? wp_unslash( $_POST['preset'] ) : null );
			$approver = (int) get_current_user_id();
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified just above.
			$acting  = self::acting_user_from_form( is_array( $_POST ) ? wp_unslash( $_POST ) : [], $approver );
			$problem = self::acting_user_problem( $acting, $approver );
			if ( '' !== $problem ) {
				// Asked again rather than sent back to the client: the administrator chose a
				// user this connection may not act as.
				self::log_step( 'authorize', [ 'status' => 'error', 'error_code' => 'acting_user_' . $problem, 'args' => [ 'client_id' => $params['client_id'], 'address' => self::address_name( $params['label'] ), 'acts_as' => $acting ] ], $approver );
				status_header( 400 );
				self::render_authorize_screen( $client, $params, wp_get_current_user(), $problem, $acting, $preset );
			}
			self::redirect_to_client( self::approve( $params, $approver, time(), $preset, $acting ) );
		}

		self::log_step( 'consent_shown', [ 'status' => 'success', 'args' => [ 'client_id' => $params['client_id'], 'address' => self::address_name( $params['label'] ) ] ], (int) get_current_user_id() );
		self::render_authorize_screen( $client, $params, wp_get_current_user() );
	}

	// ── The user a connection acts as (1.24.0) ────────────────────────────

	/**
	 * Which user the approval form chose: the list's `acting_user` (an ID), or on a site
	 * with too many users to list, `acting_user_login`: a user name, then an email address,
	 * and an ID only when written with `#` (`#42`), because a user name can be all digits.
	 * Nothing chosen is the approver. 0 when a typed user does not exist.
	 *
	 * @param array<string,mixed> $form The posted fields, unslashed.
	 */
	public static function acting_user_from_form( array $form, int $approver_id ): int {
		$typed = is_string( $form['acting_user_login'] ?? null ) ? trim( sanitize_text_field( $form['acting_user_login'] ) ) : '';
		if ( '' !== $typed ) {
			if ( 1 === preg_match( '/^#(\d+)$/', $typed, $m ) ) {
				$user = get_user_by( 'id', (int) $m[1] );
			} else {
				$user = get_user_by( 'login', $typed ) ?: ( is_email( $typed ) ? get_user_by( 'email', $typed ) : false );
			}
			return $user ? (int) $user->ID : 0;
		}
		$chosen = $form['acting_user'] ?? null;
		if ( null === $chosen || '' === $chosen ) {
			return $approver_id;
		}
		return is_scalar( $chosen ) && ctype_digit( (string) $chosen ) ? (int) $chosen : 0;
	}

	/**
	 * Why a connection may not act as this user, or '' when it may: the approver, or any
	 * user who can edit posts and is not an administrator. Another administrator is refused,
	 * because the connection would then be recorded as that person while gaining nothing.
	 * Nobody but the approver where the grants table cannot record who approved it.
	 *
	 * @return string '' | 'missing' | 'cannot_edit_posts' | 'administrator' | 'not_recordable'
	 */
	public static function acting_user_problem( int $user_id, int $approver_id ): string {
		$user = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
		if ( ! $user || ! $user->exists() ) {
			return 'missing';
		}
		if ( $user_id === $approver_id ) {
			return '';
		}
		if ( ! IATO_MCP_OAuth_Store::instance()->can_record_approvers() ) {
			return 'not_recordable';
		}
		if ( ! user_can( $user, 'edit_posts' ) ) {
			return 'cannot_edit_posts';
		}
		if ( user_can( $user, IATO_MCP_Auth::OWNER_CAP ) ) {
			return 'administrator';
		}
		return '';
	}

	/**
	 * The users the approval screen offers: the approver first, then everyone who can edit
	 * posts and is not an administrator, by display name. `more` when there are more than
	 * MAX_LISTED_USERS, and the screen asks for a user name instead. Only the approver,
	 * with `limited`, where the grants table cannot record who approved a connection.
	 *
	 * @return array{users:WP_User[],more:bool,limited:bool}
	 */
	public static function acting_user_choices( WP_User $approver ): array {
		if ( ! IATO_MCP_OAuth_Store::instance()->can_record_approvers() ) {
			return [ 'users' => [ $approver ], 'more' => false, 'limited' => true ];
		}
		$others = get_users(
			[
				'capability'         => 'edit_posts',
				'capability__not_in' => [ IATO_MCP_Auth::OWNER_CAP ],
				'exclude'            => [ (int) $approver->ID ],
				'orderby'            => 'display_name',
				'order'              => 'ASC',
				'number'             => self::MAX_LISTED_USERS + 1,
			]
		);
		$others = is_array( $others ) ? $others : [];
		return [
			'users'   => array_merge( [ $approver ], array_slice( $others, 0, self::MAX_LISTED_USERS ) ),
			'more'    => count( $others ) > self::MAX_LISTED_USERS,
			'limited' => false,
		];
	}

	/** A user's roles, translated, for the approval screen and the Connections tab. */
	public static function role_names( WP_User $user ): string {
		$names = [];
		$roles = function_exists( 'wp_roles' ) ? wp_roles()->roles : [];
		foreach ( (array) $user->roles as $role ) {
			$names[] = isset( $roles[ $role ]['name'] ) ? translate_user_role( $roles[ $role ]['name'] ) : $role;
		}
		return implode( ', ', $names );
	}

	/**
	 * What the log keeps of an authorization request: the client and the address asked
	 * for, never the state, the PKCE challenge or anything else the client sent.
	 *
	 * @param mixed $query The query string, as parsed.
	 */
	private static function authorize_log_args( $query ): array {
		$query    = is_array( $query ) ? $query : [];
		$resource = is_string( $query['resource'] ?? null ) ? $query['resource'] : '';
		$label    = '';
		if ( '' !== $resource ) {
			// The short form only for this site: a resource naming another host is shown as sent.
			$host  = strtolower( (string) wp_parse_url( $resource, PHP_URL_HOST ) );
			$label = $host === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) )
				? self::label_of_route( (string) wp_parse_url( $resource, PHP_URL_PATH ) )
				: null;
		}
		return [
			'client_id' => is_string( $query['client_id'] ?? null ) ? substr( sanitize_text_field( $query['client_id'] ), 0, 64 ) : '',
			'address'   => null !== $label ? self::address_name( $label ) : substr( sanitize_text_field( $resource ), 0, 200 ),
		];
	}

	/**
	 * Validate an authorization request. Until the client and its redirect
	 * URI are verified, errors are returned as JSON (never redirect to an
	 * unverified URI); after that, protocol errors go back to the client by
	 * redirect with error, error_description, state and iss.
	 *
	 * @param array<string,mixed> $q query parameters
	 * @return array{kind:'ok',client:array,params:array}|array{kind:'json',status:int,body:array}|array{kind:'redirect',url:string}
	 */
	public static function validate_authorize_request( array $q ): array {
		$client_id    = sanitize_text_field( (string) ( $q['client_id'] ?? '' ) );
		$redirect_uri = trim( (string) ( $q['redirect_uri'] ?? '' ) );

		if ( '' === $client_id || '' === $redirect_uri ) {
			return [ 'kind' => 'json', 'status' => 400, 'body' => [ 'error' => 'invalid_request', 'error_description' => 'client_id and redirect_uri required' ] ];
		}

		$client = IATO_MCP_OAuth_Store::instance()->find_client( $client_id );
		if ( null === $client ) {
			return [
				'kind'   => 'json',
				'status' => 400,
				'body'   => [
					'error'             => 'invalid_client',
					'error_description' => 'client_id is not registered. Use the dynamic client registration endpoint at /oauth/register first.',
				],
			];
		}

		$matched = false;
		foreach ( $client['redirect_uris'] as $registered ) {
			if ( self::redirect_uri_matches( $registered, $redirect_uri ) ) {
				$matched = true;
				break;
			}
		}
		if ( ! $matched || ! self::validate_redirect_uri( $redirect_uri ) ) {
			return [ 'kind' => 'json', 'status' => 400, 'body' => [ 'error' => 'invalid_request', 'error_description' => 'redirect_uri not registered' ] ];
		}

		// state is opaque to us; keep printable ASCII only and never alter it.
		$state = (string) ( $q['state'] ?? '' );
		if ( ! preg_match( '/^[\x20-\x7e]{0,512}$/', $state ) ) {
			return [ 'kind' => 'redirect', 'url' => self::error_redirect( $redirect_uri, 'invalid_request', 'state must be printable ASCII, at most 512 characters', '' ) ];
		}

		$params = [
			'client_id'         => $client_id,
			'redirect_uri'      => $redirect_uri,
			'state'             => $state,
			'code_challenge'    => '',
			'resource'          => '',
			'resource_upgraded' => false,
			'label'             => '',
		];

		if ( 'code' !== (string) ( $q['response_type'] ?? '' ) ) {
			return [ 'kind' => 'redirect', 'url' => self::error_redirect( $redirect_uri, 'unsupported_response_type', 'response_type must be code', $state ) ];
		}

		// PKCE is mandatory (MCP spec) and S256 only: `plain` sends the
		// verifier in the clear at authorization time.
		$challenge = (string) ( $q['code_challenge'] ?? '' );
		$cc_method = (string) ( $q['code_challenge_method'] ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9._~-]{43,128}$/', $challenge ) ) {
			return [ 'kind' => 'redirect', 'url' => self::error_redirect( $redirect_uri, 'invalid_request', 'code_challenge is required (PKCE, S256)', $state ) ];
		}
		if ( 'S256' !== $cc_method ) {
			return [ 'kind' => 'redirect', 'url' => self::error_redirect( $redirect_uri, 'invalid_request', 'code_challenge_method must be S256', $state ) ];
		}
		$params['code_challenge'] = $challenge;

		$resource = (string) ( $q['resource'] ?? '' );
		$rc       = self::resource_check( $resource );
		if ( ! $rc['ok'] ) {
			return [ 'kind' => 'redirect', 'url' => self::error_redirect( $redirect_uri, 'invalid_target', 'resource does not identify this MCP server', $state ) ];
		}
		$params['resource']          = $resource;
		$params['resource_upgraded'] = $rc['upgraded'];
		$params['label']             = $rc['label'];

		return [ 'kind' => 'ok', 'client' => $client, 'params' => $params ];
	}

	/**
	 * Record the administrator's approval: one grant, one single-use code.
	 * Returns the redirect URL carrying code, state and iss.
	 *
	 * @param array{client_id:string,redirect_uri:string,state:string,code_challenge:string,resource:string,resource_upgraded:bool,label?:string} $params
	 * @param int    $user_id The administrator approving it.
	 * @param string $preset  What the connection may do (1.23.0). Anything that is not a
	 *                        preset gets DEFAULT_PRESET (Drafts only), never Full access,
	 *                        whatever the screen started on (1.23.1).
	 * @param int    $acting  The user the connection acts as (1.24.0); 0 is the approver.
	 */
	public static function approve( array $params, int $user_id, int $now, string $preset = IATO_MCP_Connection_Policy::DEFAULT_PRESET, int $acting = 0 ): string {
		$store    = IATO_MCP_OAuth_Store::instance();
		$grant_id = self::random_hex( 16 );
		$code     = self::random_string( 32 );
		$label    = (string) ( $params['label'] ?? '' );
		$policy   = IATO_MCP_Connection_Policy::make( $preset );
		$acting   = $acting > 0 ? $acting : $user_id;
		// 1.25.0: approving again keeps the link check and the email address, which an
		// administrator set for this application at this address. The preset is chosen anew.
		$earlier = self::earlier_connection( (string) $params['client_id'], $label )['policy'];
		if ( self::carries_notices( $earlier ) ) {
			$policy = IATO_MCP_Connection_Policy::with_notices( $policy, IATO_MCP_Connection_Policy::link_mode( $earlier ), IATO_MCP_Connection_Policy::approved_domains( $earlier ), IATO_MCP_Connection_Policy::notify_address( $earlier ) );
		}

		if ( $acting !== $user_id && '' !== self::acting_user_problem( $acting, $user_id ) ) {
			return self::error_redirect( $params['redirect_uri'], 'access_denied', 'the connection cannot act as the chosen user', $params['state'] );
		}
		// What it may do comes first: there is never a grant without it. The daily cleanup
		// ends the row if the rest fails.
		if ( ! IATO_MCP_Connections::create( IATO_MCP_Connections::key_for_grant( $grant_id ), 'oauth', $acting, $policy, $user_id ) ) {
			return self::error_redirect( $params['redirect_uri'], 'server_error', 'the permissions of this connection could not be recorded', $params['state'] );
		}
		$recorded = $store->insert_grant( [
			'grant_id'     => $grant_id,
			'client_id'    => $params['client_id'],
			'user_id'      => $acting,
			'approved_by'  => $user_id,
			'redirect_uri' => $params['redirect_uri'],
			'granted_at'   => self::ts( $now ),
			'label'        => '' !== $label ? $label : null,
		] );
		if ( ! $recorded ) {
			return self::error_redirect( $params['redirect_uri'], 'server_error', 'the authorization could not be recorded', $params['state'] );
		}
		$store->insert_token( [
			'kind'           => 'code',
			'token_hash'     => self::hash_token( $code ),
			'grant_id'       => $grant_id,
			'client_id'      => $params['client_id'],
			'user_id'        => $acting,
			'redirect_uri'   => $params['redirect_uri'],
			'code_challenge' => $params['code_challenge'],
			'granted_at'     => self::ts( $now ),
			'created_at'     => self::ts( $now ),
			'expires_at'     => self::ts( $now + self::CODE_TTL ),
		] );
		$store->mark_client_authorized( $params['client_id'], self::ts( $now ) );

		self::log( 'grant', [ 'client_id' => $params['client_id'], 'grant_id' => $grant_id, 'redirect_host' => self::redirect_host( $params['redirect_uri'] ), 'preset' => $policy['preset'], 'address' => self::address_name( $label ) ] + ( $acting !== $user_id ? [ 'acts_as' => $acting ] : [] ), $user_id );
		if ( ! empty( $params['resource_upgraded'] ) ) {
			self::log( 'resource_scheme_upgrade', [ 'client_id' => $params['client_id'], 'resource' => $params['resource'] ], $user_id );
		}

		$out = [ 'code' => $code ];
		if ( '' !== $params['state'] ) {
			$out['state'] = $params['state'];
		}
		$out['iss'] = self::issuer();
		return self::append_query( $params['redirect_uri'], $out );
	}

	/** @param array{redirect_uri:string,state:string} $params */
	public static function deny( array $params ): string {
		return self::error_redirect( $params['redirect_uri'], 'access_denied', 'The administrator denied the request', $params['state'] );
	}

	private static function error_redirect( string $redirect_uri, string $error, string $description, string $state ): string {
		$out = [ 'error' => $error, 'error_description' => $description ];
		if ( '' !== $state ) {
			$out['state'] = $state;
		}
		$out['iss'] = self::issuer();
		return self::append_query( $redirect_uri, $out );
	}

	private static function redirect_to_client( string $url ): void {
		self::keep_out_of_page_caches();
		// wp_redirect (not wp_safe_redirect): the redirect_uri is the OAuth client's
		// external callback by protocol design and was validated against the
		// client's registration above, so this is not an open redirect.
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	// ── Token endpoint ────────────────────────────────────────────────────

	private static function handle_token(): void {
		if ( 'POST' !== self::request_method() ) {
			self::json_response( [ 'error' => 'invalid_request' ], 405 );
		}
		$res = self::token_response( self::read_post_input(), time() );
		self::log_step( 'token', $res['log'] ?? null, (int) ( $res['log']['user_id'] ?? 0 ) );
		self::json_response( $res['body'], $res['status'] );
	}

	/**
	 * @param array<string,mixed> $input form or JSON fields
	 * @return array{status:int,body:array}
	 */
	public static function token_response( array $input, int $now ): array {
		$grant_type = sanitize_text_field( (string) ( $input['grant_type'] ?? '' ) );
		$client_id  = sanitize_text_field( (string) ( $input['client_id'] ?? '' ) );
		$resource   = (string) ( $input['resource'] ?? '' );
		$store      = IATO_MCP_OAuth_Store::instance();
		// What the log keeps (1.23.0): never the code, a token or the verifier.
		$ctx = [ 'grant_type' => substr( $grant_type, 0, 40 ), 'client_id' => substr( $client_id, 0, 64 ) ];
		$row = null;

		if ( 'authorization_code' === $grant_type ) {
			$code = trim( (string) ( $input['code'] ?? '' ) );
			$row  = '' === $code ? null : $store->find_token( self::hash_token( $code ) );
			if ( null === $row || 'code' !== $row['kind'] ) {
				return self::token_refused( $ctx, 'invalid_grant', 'unknown authorization code' );
			}
			$ctx = self::token_context( $ctx, $row );
			if ( self::grant_is_dead( $row ) ) {
				return self::token_refused( $ctx, 'invalid_grant', 'authorization revoked' );
			}
			// Consumed on first presentation, success or failure. The UPDATE
			// is the atomic claim: zero rows means another request got here
			// first, i.e. a replay. Whoever holds the code now also holds, or is
			// trying to steal, the tokens it produced (OAuth 2.1 §4.1.3).
			if ( 0 === $store->mark_used( $row['id'], self::ts( $now ) ) ) {
				$store->revoke_grant( $row['grant_id'], self::ts( $now ), 'code_replay' );
				self::log( 'revoke', [ 'reason' => 'code_replay', 'client_id' => $row['client_id'], 'grant_id' => $row['grant_id'] ], $row['user_id'], 'error', 'code_replay' );
				return self::token_refused( $ctx, 'invalid_grant', 'authorization code already used' );
			}

			if ( null !== $row['revoked_at'] || $row['expires_at'] <= self::ts( $now ) ) {
				return self::token_refused( $ctx, 'invalid_grant', 'authorization code expired' );
			}
			$failure = self::verify_pkce(
				[
					'code_challenge'        => (string) $row['code_challenge'],
					'code_challenge_method' => 'S256',
					'client_id'             => (string) $row['client_id'],
					'redirect_uri'          => (string) $row['redirect_uri'],
				],
				$client_id,
				trim( (string) ( $input['redirect_uri'] ?? '' ) ),
				(string) ( $input['code_verifier'] ?? '' )
			);
			if ( null !== $failure ) {
				return self::token_refused( $ctx, 'invalid_grant', $failure );
			}
			$rc = self::resource_check( $resource, (string) ( $row['grant_label'] ?? '' ) );
			if ( ! $rc['ok'] ) {
				return self::token_refused( $ctx, 'invalid_target', 'resource does not identify this MCP server' );
			}
			$stopped = self::users_stopped( $store, $row, $now );
			if ( null !== $stopped ) {
				return self::token_refused( $ctx, 'invalid_grant', $stopped );
			}
			if ( $rc['upgraded'] ) {
				self::log( 'resource_scheme_upgrade', [ 'client_id' => $row['client_id'], 'resource' => $resource, 'at' => 'token' ], $row['user_id'] );
			}
			return [ 'status' => 200, 'body' => self::issue_tokens( $store, $row, $now ), 'log' => [ 'status' => 'success', 'args' => array_diff_key( $ctx, [ 'user_id' => 0 ] ), 'user_id' => (int) $row['user_id'] ] ];
		}

		if ( 'refresh_token' === $grant_type ) {
			$rt  = trim( (string) ( $input['refresh_token'] ?? '' ) );
			$row = '' === $rt ? null : $store->find_token( self::hash_token( $rt ) );
			if ( null === $row || 'refresh' !== $row['kind'] ) {
				return self::token_refused( $ctx, 'invalid_grant', 'unknown refresh token' );
			}
			$ctx = self::token_context( $ctx, $row );
			if ( (string) $row['client_id'] !== $client_id ) {
				return self::token_refused( $ctx, 'invalid_grant', 'refresh token was issued to a different client' );
			}
			if ( self::grant_is_dead( $row ) || null !== $row['revoked_at'] ) {
				return self::token_refused( $ctx, 'invalid_grant', 'refresh token revoked' );
			}
			// Atomic claim (see the code branch): zero rows means the token was
			// already rotated, i.e. reuse (OAuth 2.1 §4.3.1). The whole grant
			// is revoked, which also kills the pair the first use produced.
			if ( 0 === $store->mark_used( $row['id'], self::ts( $now ) ) ) {
				$store->revoke_grant( $row['grant_id'], self::ts( $now ), 'refresh_reuse' );
				self::log( 'revoke', [ 'reason' => 'refresh_reuse', 'client_id' => $row['client_id'], 'grant_id' => $row['grant_id'] ], $row['user_id'], 'error', 'refresh_reuse' );
				return self::token_refused( $ctx, 'invalid_grant', 'refresh token already used' );
			}
			if ( $row['expires_at'] <= self::ts( $now ) ) {
				return self::token_refused( $ctx, 'invalid_grant', 'refresh token expired' );
			}
			$ends = self::grant_end( (string) ( $row['grant_granted_at'] ?? $row['granted_at'] ?? $row['created_at'] ) );
			if ( $ends > 0 && $ends <= $now ) {
				$store->revoke_grant( $row['grant_id'], self::ts( $now ), 'grant_lifetime' );
				self::log( 'revoke', [ 'reason' => 'grant_lifetime', 'client_id' => $row['client_id'], 'grant_id' => $row['grant_id'] ], $row['user_id'], 'error', 'grant_lifetime' );
				return self::token_refused( $ctx, 'invalid_grant', 'authorization expired; approve the connection again' );
			}
			$stopped = self::users_stopped( $store, $row, $now );
			if ( null !== $stopped ) {
				return self::token_refused( $ctx, 'invalid_grant', $stopped );
			}
			$rc = self::resource_check( $resource, (string) ( $row['grant_label'] ?? '' ) );
			if ( ! $rc['ok'] ) {
				return self::token_refused( $ctx, 'invalid_target', 'resource does not identify this MCP server' );
			}
			if ( $rc['upgraded'] ) {
				self::log( 'resource_scheme_upgrade', [ 'client_id' => $row['client_id'], 'resource' => $resource, 'at' => 'refresh' ], $row['user_id'] );
			}
			// Rotate: the old refresh token was claimed above, the old access tokens die.
			$store->revoke_grant_access_tokens( $row['grant_id'], self::ts( $now ) );
			return [ 'status' => 200, 'body' => self::issue_tokens( $store, $row, $now ) ];
		}

		return self::token_refused( $ctx, 'unsupported_grant_type', '' );
	}

	/**
	 * A code or refresh token whose users no longer qualify (IATO_MCP_Auth::oauth_users_state()):
	 * the grant is revoked and logged, and the text for the refusal is returned. Null when
	 * both are fine.
	 *
	 * @param array<string,mixed> $row The token row joined with its grant.
	 */
	private static function users_stopped( IATO_MCP_OAuth_Store $store, array $row, int $now ): ?string {
		$approver = IATO_MCP_OAuth_Store::approver_of( $row );
		$state    = IATO_MCP_Auth::oauth_users_state( (int) $row['user_id'], $approver )['state'];
		if ( 'ok' === $state ) {
			return null;
		}
		$store->revoke_grant( (string) $row['grant_id'], self::ts( $now ), $state );
		self::log( 'revoke', [ 'reason' => $state, 'client_id' => $row['client_id'], 'grant_id' => $row['grant_id'] ], (int) $row['user_id'], 'error', $state );
		if ( str_starts_with( $state, 'approver_' ) ) {
			return 'the administrator who approved this connection no longer exists or is no longer an administrator';
		}
		if ( 'user_promoted' === $state ) {
			return 'the user this connection acts as has been made an administrator, which it was not approved for';
		}
		return (int) $row['user_id'] === $approver
			? 'the approving user no longer exists or is no longer an administrator'
			: 'the user this connection acts as no longer exists or can no longer edit posts';
	}

	/** The grant a code or refresh token belongs to, for the log. */
	private static function token_context( array $ctx, array $row ): array {
		return $ctx + [ 'grant_id' => (string) $row['grant_id'], 'address' => self::address_name( (string) ( $row['grant_label'] ?? '' ) ), 'user_id' => (int) $row['user_id'] ];
	}

	/**
	 * A refused token request, and its log entry. A routine refresh is not logged, a
	 * refused one is: it is how a connection that stopped working shows up.
	 */
	private static function token_refused( array $ctx, string $error, string $description ): array {
		$body = [ 'error' => $error ];
		if ( '' !== $description ) {
			$body['error_description'] = $description;
		}
		$user_id = (int) ( $ctx['user_id'] ?? 0 );
		unset( $ctx['user_id'] );
		return [ 'status' => 400, 'body' => $body, 'log' => [ 'status' => 'error', 'error_code' => $error, 'message' => $description, 'args' => $ctx, 'user_id' => $user_id ] ];
	}

	/**
	 * Issue a fresh access + refresh pair for a grant and prune old rows.
	 * $from is the code row (first exchange) or the spent refresh row
	 * (rotation); grant identity, consent time and redirect URI carry over.
	 */
	private static function issue_tokens( IATO_MCP_OAuth_Store $store, array $from, int $now ): array {
		$access  = IATO_MCP_Auth::OAUTH_ACCESS_PREFIX . self::random_string( 32 );
		$refresh = IATO_MCP_Auth::OAUTH_REFRESH_PREFIX . self::random_string( 32 );

		$base = [
			'grant_id'     => (string) $from['grant_id'],
			'client_id'    => (string) $from['client_id'],
			'user_id'      => (int) $from['user_id'],
			'redirect_uri' => $from['redirect_uri'] ?? null,
			'granted_at'   => (string) ( $from['granted_at'] ?? $from['created_at'] ),
			'created_at'   => self::ts( $now ),
		];
		$store->insert_token( $base + [ 'kind' => 'access', 'token_hash' => self::hash_token( $access ), 'expires_at' => self::ts( $now + self::ACCESS_TTL ) ] );
		$store->insert_token( $base + [ 'kind' => 'refresh', 'token_hash' => self::hash_token( $refresh ), 'expires_at' => self::ts( $now + self::REFRESH_TTL ) ] );
		$store->prune_tokens( self::ts( $now - self::TOKEN_RETENTION ) );

		return [
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_TTL,
			'refresh_token' => $refresh,
		];
	}

	// ── Revocation (RFC 7009) ─────────────────────────────────────────────

	private static function handle_revoke(): void {
		if ( 'POST' !== self::request_method() ) {
			self::json_response( [ 'error' => 'invalid_request' ], 405 );
		}
		$res = self::revoke_response( self::read_post_input(), time() );
		self::json_response( $res['body'], $res['status'] );
	}

	/**
	 * Revoking either token of a grant revokes the grant. Always 200: the
	 * endpoint does not reveal whether a token existed (RFC 7009 §2.2).
	 *
	 * @param array<string,mixed> $input
	 * @return array{status:int,body:array}
	 */
	public static function revoke_response( array $input, int $now ): array {
		$token     = trim( (string) ( $input['token'] ?? '' ) );
		$client_id = sanitize_text_field( (string) ( $input['client_id'] ?? '' ) );
		if ( '' === $token ) {
			return [ 'status' => 200, 'body' => (object) [] ];
		}
		$store = IATO_MCP_OAuth_Store::instance();
		$row   = $store->find_token( self::hash_token( $token ) );
		if ( null !== $row && in_array( $row['kind'], [ 'access', 'refresh' ], true ) && ( '' === $client_id || (string) $row['client_id'] === $client_id ) ) {
			if ( $store->revoke_grant( $row['grant_id'], self::ts( $now ), 'endpoint' ) > 0 ) {
				self::log( 'revoke', [ 'reason' => 'endpoint', 'client_id' => $row['client_id'], 'grant_id' => $row['grant_id'] ], $row['user_id'] );
			}
		}
		return [ 'status' => 200, 'body' => (object) [] ];
	}

	/** Revoke one grant from the Settings screen. Returns false when nothing was live. */
	public static function revoke_grant_by_admin( string $grant_id, int $admin_id, int $now ): bool {
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $grant_id ) ) {
			return false;
		}
		$store  = IATO_MCP_OAuth_Store::instance();
		$origin = $store->find_grant( $grant_id );
		$n      = $store->revoke_grant( $grant_id, self::ts( $now ), 'admin' );
		if ( $n > 0 ) {
			self::log( 'revoke', [ 'reason' => 'admin', 'by' => $admin_id, 'client_id' => $origin['client_id'] ?? '', 'grant_id' => $grant_id ], $origin['user_id'] ?? 0 );
		}
		return $n > 0;
	}

	/** "Disconnect all" from the Settings screen. Returns the number of grants that were live. */
	public static function revoke_all_grants_by_admin( int $admin_id, int $now ): int {
		$n = IATO_MCP_OAuth_Store::instance()->revoke_all_grants( self::ts( $now ), self::ts( $now ), 'admin_all' );
		if ( $n > 0 ) {
			self::log( 'revoke', [ 'reason' => 'admin_all', 'by' => $admin_id, 'grants' => $n ], $admin_id );
		}
		return $n;
	}

	/**
	 * A deleted user's connections end (`deleted_user` hook): those that act as them, and
	 * since 1.24.0 those they approved for another user.
	 */
	public static function on_deleted_user( int $user_id ): void {
		$n = IATO_MCP_OAuth_Store::instance()->revoke_user_grants( $user_id, self::ts( time() ), 'user_deleted' );
		if ( $n > 0 ) {
			self::log( 'revoke', [ 'reason' => 'user_deleted', 'user_id' => $user_id, 'rows' => $n ], $user_id );
		}
	}

	// ── PKCE ──────────────────────────────────────────────────────────────

	/**
	 * PKCE check for the token endpoint (RFC 7636 §4.6), given the challenge
	 * stored at authorization time. Returns null when the exchange may proceed,
	 * otherwise the error_description to return with invalid_grant. Pure, so it
	 * is unit-tested directly. S256 is the only accepted method.
	 *
	 * @param array{code_challenge:string,code_challenge_method:string,client_id:string,redirect_uri:string} $pkce
	 */
	public static function verify_pkce( array $pkce, string $client_id, string $redirect_uri, string $code_verifier ): ?string {
		if ( ( $pkce['client_id'] ?? '' ) !== $client_id ) {
			return 'client_id does not match the authorization request';
		}
		if ( ( $pkce['redirect_uri'] ?? '' ) !== $redirect_uri ) {
			return 'redirect_uri does not match the authorization request';
		}
		if ( '' === $code_verifier ) {
			return 'code_verifier is required: a code_challenge was issued for this authorization';
		}
		// S256 only, mirroring the authorize endpoint; a stored `plain`
		// challenge (from a pre-patch authorization) fails rather than being
		// compared in the clear.
		if ( 'S256' !== (string) ( $pkce['code_challenge_method'] ?? 'S256' ) ) {
			return 'unsupported code_challenge_method';
		}
		$expected = rtrim( strtr( base64_encode( hash( 'sha256', $code_verifier, true ) ), '+/', '-_' ), '=' );
		if ( ! hash_equals( (string) ( $pkce['code_challenge'] ?? '' ), $expected ) ) {
			return 'PKCE verification failed';
		}
		return null;
	}

	// ── Consent screen ────────────────────────────────────────────────────

	/**
	 * Return the inline CSS for the authorize screen.
	 */
	private static function get_authorize_styles(): string {
		return <<<'CSS'
				:root {
					--iato-primary: #1e40af;
					--iato-primary-hover: #1e3a8a;
					--iato-primary-light: #dbeafe;
					--iato-text: #0f172a;
					--iato-text-secondary: #475569;
					--iato-text-muted: #94a3b8;
					--iato-border: #e2e8f0;
					--iato-bg: #f1f5f9;
					--iato-success: #16a34a;
					--iato-warning: #b45309;
					--iato-warning-bg: #fef3c7;
				}
				* { box-sizing: border-box; }
				body {
					font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
					display: flex;
					justify-content: center;
					align-items: center;
					min-height: 100vh;
					margin: 0;
					background: var(--iato-bg);
					color: var(--iato-text);
				}
				.auth-card {
					background: #fff;
					padding: 32px;
					border-radius: 16px;
					box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.07), 0 2px 4px -2px rgba(0, 0, 0, 0.05);
					max-width: 440px;
					width: 100%;
					margin: 20px;
				}
				.auth-brand {
					font-size: 22px;
					font-weight: 700;
					color: var(--iato-primary);
					letter-spacing: -0.5px;
					margin-bottom: 20px;
					display: flex;
					align-items: center;
					gap: 8px;
				}
				.auth-brand img {
					height: 32px;
					width: auto;
				}
				.auth-brand span {
					font-weight: 400;
					color: var(--iato-text-secondary);
				}
				.auth-title {
					font-size: 18px;
					font-weight: 600;
					margin: 0 0 8px;
					color: var(--iato-text);
				}
				.auth-desc {
					font-size: 14px;
					color: var(--iato-text-secondary);
					margin: 0 0 20px;
					line-height: 1.5;
				}
				.auth-desc strong {
					color: var(--iato-text);
				}
				.auth-client {
					border: 1px solid var(--iato-border);
					border-radius: 10px;
					padding: 12px 16px;
					margin-bottom: 16px;
					font-size: 14px;
				}
				.auth-client div { padding: 4px 0; }
				.auth-client .auth-k {
					display: inline-block;
					width: 110px;
					color: var(--iato-text-secondary);
					font-size: 12px;
					text-transform: uppercase;
					letter-spacing: 0.5px;
				}
				.auth-client code {
					font-size: 14px;
					font-weight: 600;
					color: var(--iato-text);
					background: var(--iato-bg);
					padding: 2px 6px;
					border-radius: 4px;
				}
				.auth-warning {
					background: var(--iato-warning-bg);
					color: var(--iato-warning);
					border-radius: 8px;
					padding: 10px 14px;
					font-size: 13px;
					margin-bottom: 16px;
					line-height: 1.45;
				}
				.auth-permissions {
					background: var(--iato-bg);
					border: 1px solid var(--iato-border);
					border-radius: 10px;
					padding: 16px 20px;
					margin-bottom: 24px;
				}
				.auth-permissions h3 {
					font-size: 12px;
					font-weight: 600;
					text-transform: uppercase;
					letter-spacing: 0.5px;
					color: var(--iato-text-secondary);
					margin: 0 0 12px;
				}
				.auth-permissions p {
					font-size: 14px;
					margin: 0 0 8px;
					line-height: 1.5;
				}
				.auth-permissions p:last-child { margin-bottom: 0; }
				.auth-presets { border: 0; margin: 0 0 24px; padding: 0; }
				.auth-presets legend {
					font-size: 12px;
					font-weight: 600;
					text-transform: uppercase;
					letter-spacing: 0.5px;
					color: var(--iato-text-secondary);
					margin: 0 0 8px;
					padding: 0;
				}
				.auth-presets p {
					font-size: 13px;
					color: var(--iato-text-secondary);
					margin: 0 0 10px;
					line-height: 1.5;
				}
				.auth-preset {
					display: flex;
					gap: 10px;
					align-items: flex-start;
					border: 1px solid var(--iato-border);
					border-radius: 10px;
					padding: 10px 14px;
					margin-bottom: 8px;
					cursor: pointer;
				}
				.auth-preset:has(input:checked) { border-color: var(--iato-primary); background: var(--iato-primary-light); }
				.auth-preset:focus-within { outline: 2px solid var(--iato-primary); outline-offset: 2px; }
				.auth-preset input { margin: 3px 0 0; }
				.auth-preset strong { display: block; font-size: 14px; }
				.auth-preset small { display: block; font-size: 13px; color: var(--iato-text-secondary); line-height: 1.45; }
				.auth-actor h3 label { cursor: pointer; }
				.auth-actor select,
				.auth-actor input[type="text"] {
					width: 100%;
					box-sizing: border-box;
					font: inherit;
					font-size: 14px;
					padding: 8px 10px;
					margin: 0 0 12px;
					border: 1px solid var(--iato-border);
					border-radius: 8px;
					background: #fff;
				}
				.auth-actor .auth-hint { font-size: 13px; color: var(--iato-text-secondary); margin-top: -6px; }
				.auth-error {
					background: var(--iato-warning-bg);
					color: var(--iato-warning);
					border-radius: 8px;
					padding: 10px 14px;
					font-size: 13px;
					margin: 0 0 12px;
					line-height: 1.45;
				}
				.auth-actions {
					display: flex;
					gap: 10px;
					margin-top: 0;
				}
				.auth-btn {
					display: inline-flex;
					align-items: center;
					justify-content: center;
					padding: 10px 24px;
					border-radius: 8px;
					font-size: 14px;
					font-weight: 600;
					cursor: pointer;
					text-decoration: none;
					transition: background 0.15s, color 0.15s, box-shadow 0.15s;
					border: none;
					font-family: inherit;
				}
				.auth-btn--primary {
					flex: 1;
					background: var(--iato-primary);
					color: #fff;
				}
				.auth-btn--primary:hover {
					background: var(--iato-primary-hover);
					box-shadow: 0 2px 8px rgba(30, 64, 175, 0.3);
				}
				.auth-btn--secondary {
					padding: 10px 20px;
					background: #fff;
					color: var(--iato-text-secondary);
					border: 1px solid var(--iato-border);
				}
				.auth-btn--secondary:hover {
					background: var(--iato-bg);
					color: var(--iato-text);
				}
				.auth-footer {
					text-align: center;
					margin-top: 20px;
					padding-top: 16px;
					border-top: 1px solid var(--iato-border);
					font-size: 12px;
					color: var(--iato-text-muted);
				}
CSS;
	}

	/**
	 * The consent screen. Shows the client name, the redirect host, when the
	 * client registered, the administrator the connection will act as, and a choice of
	 * what it may do (1.23.0).
	 *
	 * @param array<string,mixed> $client   stored client row
	 * @param array<string,mixed> $params   validated authorization parameters
	 * @param string              $problem  Why the user chosen last time was refused (1.24.0),
	 *                                      acting_user_problem(), or ''.
	 * @param int                 $selected The user chosen last time, 0 for the approver.
	 * @param string|null         $preset   The preset posted last time (posted_preset(), so ''
	 *                                      when none was), or null on the first screen.
	 */
	private static function render_authorize_screen( array $client, array $params, WP_User $approver, string $problem = '', int $selected = 0, ?string $preset = null ): void {
		$site_name     = sanitize_text_field( get_bloginfo( 'name' ) );
		$settings_url  = IATO_MCP_Connections_Admin::url();
		$label         = (string) ( $params['label'] ?? '' );
		$earlier_grant = self::earlier_connection( (string) $params['client_id'], $label );
		$earlier       = $earlier_grant['preset'];
		$starts_on     = self::preset_after( $earlier, (string) $params['redirect_uri'] );
		$kept_earlier  = $starts_on === $earlier && IATO_MCP_Connection_Policy::FULL !== $starts_on;
		$checked       = self::checked_preset( $preset, $starts_on );
		$choices       = self::acting_user_choices( $approver );
		$selected      = $selected > 0 ? $selected : (int) $approver->ID;
		$earlier_user  = $earlier_grant['user_id'] > 0 && $earlier_grant['user_id'] !== (int) $approver->ID ? get_user_by( 'id', $earlier_grant['user_id'] ) : false;
		$client_name   = (string) ( $client['client_name'] ?? '' );
		$redirect_host = self::redirect_host( (string) $params['redirect_uri'] );
		$loopback      = self::is_loopback_host( (string) ( parse_url( (string) $params['redirect_uri'], PHP_URL_HOST ) ?? '' ) );
		$warning       = self::screen_warning( $checked, $loopback );
		$registered_at = self::format_local( (string) ( $client['created_at'] ?? '' ) );

		// Never render the consent form inside a frame. Client registration is
		// open, so an attacker could otherwise register a client, frame this
		// screen and clickjack a logged-in administrator into Approve. The
		// nonce on the form stops CSRF but not clickjacking. Both headers:
		// X-Frame-Options for browsers without CSP, frame-ancestors for the rest.
		//
		// headers_sent() guard: this runs on `init` at priority 1, before any
		// theme or template output, so headers can normally still be sent. If
		// another plugin has already emitted output, header() would only raise
		// a warning; the guard keeps that warning out of the response.
		if ( ! headers_sent() ) {
			header( 'X-Frame-Options: DENY' );
			header( "Content-Security-Policy: frame-ancestors 'none'" );
			nocache_headers();
			self::keep_out_of_page_caches();
		}

		wp_register_style( 'iato-mcp-oauth', false, [], IATO_MCP_VERSION );
		wp_enqueue_style( 'iato-mcp-oauth' );
		wp_add_inline_style( 'iato-mcp-oauth', self::get_authorize_styles() );
		?>
		<!DOCTYPE html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="utf-8">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php
			/* translators: %s: site name */
			printf( esc_html__( 'Authorize — %s', 'iato-mcp' ), esc_html( $site_name ) );
			?></title>
			<?php wp_print_styles( 'iato-mcp-oauth' ); ?>
		</head>
		<body>
			<div class="auth-card">
				<div class="auth-brand"><?php echo iato_mcp_logo_svg( 40 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Returns self-escaped <img> markup (attributes wrapped in esc_attr inside the helper); fallback is a static <span>. ?> <span>MCP</span></div>
				<h2 class="auth-title"><?php esc_html_e( 'Authorize Application', 'iato-mcp' ); ?></h2>
				<p class="auth-desc">
					<?php
					printf(
						/* translators: %1$s: client/application name, %2$s: site name */
						esc_html__( '%1$s wants to connect to %2$s via the Model Context Protocol.', 'iato-mcp' ),
						'<strong>' . esc_html( $client_name ) . '</strong>',
						'<strong>' . esc_html( $site_name ) . '</strong>'
					);
					?>
				</p>
				<div class="auth-client">
					<div><span class="auth-k"><?php esc_html_e( 'Application', 'iato-mcp' ); ?></span> <code><?php echo esc_html( $client_name ); ?></code></div>
					<div><span class="auth-k"><?php esc_html_e( 'Sends you to', 'iato-mcp' ); ?></span> <code><?php echo esc_html( $redirect_host ); ?></code></div>
					<div><span class="auth-k"><?php esc_html_e( 'Address', 'iato-mcp' ); ?></span> <code><?php echo esc_html( '/message' . ( '' !== $label ? '/' . $label : '' ) ); ?></code></div>
					<?php if ( '' !== $registered_at ) : ?>
						<div><span class="auth-k"><?php esc_html_e( 'Registered', 'iato-mcp' ); ?></span> <?php echo esc_html( $registered_at ); ?></div>
					<?php endif; ?>
				</div>
				<?php if ( '' !== $warning ) : ?>
					<div class="auth-warning"><?php echo esc_html( $warning ); ?></div>
				<?php endif; ?>
				<form method="post">
				<?php wp_nonce_field( self::consent_nonce_action( $params ) ); ?>
				<fieldset class="auth-presets">
					<legend><?php esc_html_e( 'What this connection may do', 'iato-mcp' ); ?></legend>
					<p>
						<?php
						if ( $kept_earlier && self::carries_notices( $earlier_grant['policy'] ) ) {
							printf(
								/* translators: %s: name of a set of permissions, such as "Publish and lock" */
								esc_html__( 'An earlier connection of this application at this address was set to %s, so this one starts on it too. Its preset, link check, approved domains and email address carry over: not its tools or limits, and not the posts it created.', 'iato-mcp' ),
								'<strong>' . esc_html( IATO_MCP_Connection_Policy::preset_label( $starts_on ) ) . '</strong>'
							);
						} elseif ( $kept_earlier ) {
							printf(
								/* translators: %s: name of a set of permissions, such as "Publish and lock" */
								esc_html__( 'An earlier connection of this application at this address was set to %s, so this one starts on it too. Only the preset carries over: not its tools or limits, and not the posts it created.', 'iato-mcp' ),
								'<strong>' . esc_html( IATO_MCP_Connection_Policy::preset_label( $starts_on ) ) . '</strong>'
							);
						} elseif ( false === $earlier ) {
							esc_html_e( 'The settings of an earlier connection of this application at this address could not be read, so this one starts on Drafts only. Choose Full access if it should edit existing pages, menus and SEO.', 'iato-mcp' );
						} elseif ( IATO_MCP_Connection_Policy::FULL === $starts_on ) {
							esc_html_e( 'This is a new connection. It starts on Full access, so it can change and publish live pages. Choose Drafts only or Read only to limit it.', 'iato-mcp' );
						} else {
							esc_html_e( 'This is a new connection. It starts on Drafts only. Choose Full access if it should edit existing pages, menus and SEO.', 'iato-mcp' );
						}
						if ( false !== $earlier && ! $kept_earlier && self::carries_notices( $earlier_grant['policy'] ) ) {
							echo ' ' . esc_html__( 'The link check, approved domains and email address of the earlier connection of this application at this address carry over.', 'iato-mcp' );
						}
						?>
					</p>
					<?php foreach ( IATO_MCP_Connection_Policy::preset_labels() as $key => $text ) : ?>
						<label class="auth-preset">
							<input type="radio" name="preset" value="<?php echo esc_attr( $key ); ?>" <?php checked( $key, $checked ); ?>>
							<span><strong><?php echo esc_html( $text['label'] ); ?></strong><small><?php echo esc_html( $text['description'] ); ?></small></span>
						</label>
					<?php endforeach; ?>
				</fieldset>
				<div class="auth-permissions auth-actor">
					<h3><label for="iato-acting-user"><?php esc_html_e( 'This connection will act as', 'iato-mcp' ); ?></label></h3>
					<?php if ( '' !== $problem ) : ?>
						<div class="auth-error" role="alert"><?php echo esc_html( self::acting_user_problem_text( $problem ) ); ?></div>
					<?php endif; ?>
					<?php if ( $choices['limited'] && '' === $problem ) : ?>
						<div class="auth-error" role="note"><?php echo esc_html( self::approvers_not_recordable_text() ); ?></div>
					<?php endif; ?>
					<?php if ( $choices['more'] ) : ?>
						<input type="text" id="iato-acting-user" name="acting_user_login" value="" placeholder="<?php echo esc_attr( $approver->user_login ); ?>" autocomplete="off">
						<p class="auth-hint"><?php esc_html_e( 'A user name or email address, or # and a user ID, such as #42. Leave it empty to act as yourself.', 'iato-mcp' ); ?></p>
					<?php else : ?>
						<select id="iato-acting-user" name="acting_user">
							<?php foreach ( $choices['users'] as $choice ) : ?>
								<option value="<?php echo esc_attr( (string) $choice->ID ); ?>" <?php selected( (int) $choice->ID, $selected ); ?>>
									<?php
									echo esc_html(
										(int) $choice->ID === (int) $approver->ID
											/* translators: 1: display name, 2: user login */
											? sprintf( __( '%1$s (%2$s), you', 'iato-mcp' ), $choice->display_name, $choice->user_login )
											/* translators: 1: display name, 2: user login, 3: role names */
											: sprintf( __( '%1$s (%2$s), %3$s', 'iato-mcp' ), $choice->display_name, $choice->user_login, self::role_names( $choice ) )
									);
									?>
								</option>
							<?php endforeach; ?>
						</select>
					<?php endif; ?>
					<p>
						<?php esc_html_e( 'Everything this application does runs as this user: their role limits it as well as the permissions above, the posts it creates show them as author, and its changes are recorded under their name. Users who cannot edit posts and other administrators are not offered.', 'iato-mcp' ); ?>
					</p>
					<?php if ( $earlier_user ) : ?>
						<p>
							<?php
							printf(
								/* translators: 1: display name, 2: user login */
								esc_html__( 'The earlier connection of this application acted as %1$s (%2$s).', 'iato-mcp' ),
								'<strong>' . esc_html( $earlier_user->display_name ) . '</strong>',
								esc_html( $earlier_user->user_login )
							);
							?>
						</p>
					<?php endif; ?>
					<p>
						<?php esc_html_e( 'The connection stops if that user is deleted, can no longer edit posts or is made an administrator, or if you are deleted or stop being an administrator. It never falls back to another account. It gets its own token, which you can revoke at any time without affecting other connections.', 'iato-mcp' ); ?>
					</p>
					<p>
						<?php
						printf(
							/* translators: %s: link to the IATO MCP settings page */
							esc_html__( 'You can change what it may do, tool by tool, pause it or revoke it under %s.', 'iato-mcp' ),
							'<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings > IATO MCP > Connections', 'iato-mcp' ) . '</a>'
						);
						?>
					</p>
				</div>
				<div class="auth-actions">
					<button type="submit" name="decision" value="approve" class="auth-btn auth-btn--primary"><?php esc_html_e( 'Approve', 'iato-mcp' ); ?></button>
					<button type="submit" name="decision" value="deny" class="auth-btn auth-btn--secondary"><?php esc_html_e( 'Deny', 'iato-mcp' ); ?></button>
				</div>
				</form>
				<p class="auth-footer"><?php esc_html_e( 'Powered by IATO MCP', 'iato-mcp' ); ?></p>
			</div>
		</body>
		</html>
		<?php
		exit;
	}

	/**
	 * The preset of the last connection this client had at this address, for the consent
	 * screen. By the client's ID, never by the name it gives.
	 *
	 * '' when there is none: no grant, or a grant whose connection row is gone without a
	 * read error, which is a row deleted 90 days after it ended (approve() never makes a
	 * grant without one), or a grant revoked before 1.23.0 gave connections permissions.
	 * false (1.23.1) when there was one and its settings are damaged or could not be read,
	 * including the grants table itself: then nothing is known about what it was allowed.
	 */
	public static function earlier_preset( string $client_id, string $label ): string|false {
		return self::earlier_connection( $client_id, $label )['preset'];
	}

	/**
	 * The preset and the user of the last connection this client had at this address
	 * (1.24.0), for the consent screen. `preset` follows earlier_preset()'s rule: '' when
	 * none is known, false when its settings are damaged or could not be read. `user_id` is
	 * 0 when it is not known. The user is shown on the screen and never carried over.
	 * `policy` is its parsed policy, or null (1.25.0): approve() carries its link check
	 * and email address over.
	 *
	 * @return array{preset:string|false,user_id:int,policy:array|null}
	 */
	public static function earlier_connection( string $client_id, string $label ): array {
		$grants   = IATO_MCP_OAuth_Store::instance();
		$grant_id = $grants->latest_grant( $client_id, $label );
		if ( false === $grant_id ) {
			return [ 'preset' => false, 'user_id' => 0, 'policy' => null ];
		}
		if ( null === $grant_id ) {
			return [ 'preset' => '', 'user_id' => 0, 'policy' => null ];
		}
		$grant   = $grants->find_grant( $grant_id );
		$user_id = null !== $grant ? (int) $grant['user_id'] : 0;
		$store   = IATO_MCP_Connection_Store::instance();
		$row     = $store->find( IATO_MCP_Connections::key_for_grant( $grant_id ) );
		if ( null === $row ) {
			return [ 'preset' => $store->read_failed() ? false : '', 'user_id' => $user_id, 'policy' => null ];
		}
		$policy = IATO_MCP_Connection_Policy::parse( (string) $row['policy'] );
		return [ 'preset' => is_array( $policy ) ? $policy['preset'] : false, 'user_id' => $user_id, 'policy' => is_array( $policy ) ? $policy : null ];
	}

	/**
	 * The preset the consent form sent, when it is one of the presets exactly, else ''
	 * (1.23.1), which approve() turns into DEFAULT_PRESET. Nothing is normalised into a
	 * preset: "FULL" or "full " is not Full access.
	 */
	public static function posted_preset( mixed $raw ): string {
		return is_string( $raw ) && in_array( $raw, IATO_MCP_Connection_Policy::PRESETS, true ) ? $raw : '';
	}

	/**
	 * The preset the approval screen starts on (1.23.1). An earlier connection of this
	 * client at this address that was limited keeps its preset, and one whose settings are
	 * damaged or could not be read starts on Drafts only. Otherwise Full access when the
	 * code goes to Claude or ChatGPT (starts_on_full_access()), and Drafts only for every
	 * other app. Never by the name the client gives. Only the screen uses this: an approval
	 * that names no preset still gets DEFAULT_PRESET.
	 */
	public static function screen_preset( string $client_id, string $label, string $redirect_uri ): string {
		return self::preset_after( self::earlier_preset( $client_id, $label ), $redirect_uri );
	}

	/**
	 * The preset the approval form shows as chosen (1.24.0). The first screen ($posted null)
	 * starts on screen_preset()'s choice. A screen shown again, after the administrator
	 * chose a user the connection may not act as, keeps the preset they chose, and one that
	 * sent none gets what approve() would give it, DEFAULT_PRESET, never Full access.
	 *
	 * @param string|null $posted posted_preset() of the form sent, or null on the first screen.
	 */
	public static function checked_preset( ?string $posted, string $starts_on ): string {
		if ( null === $posted ) {
			return $starts_on;
		}
		return '' !== $posted ? $posted : IATO_MCP_Connection_Policy::DEFAULT_PRESET;
	}

	/** screen_preset()'s rule, given what earlier_preset() returned. */
	private static function preset_after( string|false $earlier, string $redirect_uri ): string {
		if ( false === $earlier ) {
			return IATO_MCP_Connection_Policy::DEFAULT_PRESET;
		}
		if ( '' !== $earlier && IATO_MCP_Connection_Policy::FULL !== $earlier ) {
			return $earlier;
		}
		return self::starts_on_full_access( $redirect_uri ) ? IATO_MCP_Connection_Policy::NEW_CONNECTION_PRESET : IATO_MCP_Connection_Policy::DEFAULT_PRESET;
	}

	/**
	 * The warning above the approval form, or '' for none (1.23.1). Every screen that
	 * starts on Full access asks the administrator to approve only a connection they
	 * started themselves, because a link to this screen can be sent to them. A local app
	 * gets the loopback warning, which ends with the same sentence.
	 */
	public static function screen_warning( string $starts_on, bool $loopback ): string {
		if ( $loopback ) {
			return __( 'This application runs on this computer (the redirect goes to a local port). Any program on this machine could present itself this way. Approve only if you started this connection yourself just now.', 'iato-mcp' );
		}
		if ( IATO_MCP_Connection_Policy::FULL === $starts_on ) {
			return __( 'Approve only if you started this connection yourself just now.', 'iato-mcp' );
		}
		return '';
	}

	/**
	 * Whether a redirect URI goes to Claude or ChatGPT: https, then a host from
	 * full_access_hosts() and nothing else before the path. The text between "https://" and
	 * the first "/" or "?" is compared whole, so a port, a user name, a subdomain, a
	 * backslash or a trailing dot all fail, whatever a URL parser would make of them.
	 */
	public static function starts_on_full_access( string $redirect_uri ): bool {
		if ( ! preg_match( '#^https://([^/?\#]*)(?:[/?]|$)#i', $redirect_uri, $m ) ) {
			return false;
		}
		return in_array( strtolower( $m[1] ), self::full_access_hosts(), true );
	}

	/**
	 * FULL_ACCESS_HOSTS through the iato_mcp_oauth_full_access_hosts filter, lowercased.
	 * Anything that is not a non-empty string is dropped.
	 *
	 * @return list<string>
	 */
	public static function full_access_hosts(): array {
		$hosts = apply_filters( 'iato_mcp_oauth_full_access_hosts', self::FULL_ACCESS_HOSTS );
		$out   = [];
		foreach ( is_array( $hosts ) ? $hosts : [] as $host ) {
			if ( is_string( $host ) && '' !== $host ) {
				$out[] = strtolower( $host );
			}
		}
		return $out;
	}

	/** Does the earlier connection have a link check or an email address, which carry over? (1.25.0) */
	private static function carries_notices( ?array $policy ): bool {
		return null !== $policy && ( IATO_MCP_Link_Check::OFF !== IATO_MCP_Connection_Policy::link_mode( $policy ) || [] !== IATO_MCP_Connection_Policy::approved_domains( $policy ) || '' !== IATO_MCP_Connection_Policy::notify_address( $policy ) );
	}

	/** The approval screen's text for acting_user_problem(). */
	private static function acting_user_problem_text( string $problem ): string {
		switch ( $problem ) {
			case 'administrator':
				return __( 'A connection cannot act as another administrator. Choose yourself, or a user who is not an administrator.', 'iato-mcp' );
			case 'cannot_edit_posts':
				return __( 'That user cannot edit posts, so the connection could do nothing as them. Choose another user.', 'iato-mcp' );
			case 'not_recordable':
				return self::approvers_not_recordable_text();
			default:
				return __( 'No such user. Check the user name and try again.', 'iato-mcp' );
		}
	}

	private static function approvers_not_recordable_text(): string {
		return __( 'This site\'s database could not record who approves a connection, so this connection can act only as you. Settings > IATO MCP > Diagnostics shows the table problem.', 'iato-mcp' );
	}

	// ── Helpers ───────────────────────────────────────────────────────────

	/**
	 * The consent form's nonce is bound to the request it was rendered for,
	 * so a nonce obtained for one client / redirect URI / PKCE challenge
	 * cannot approve another. Nor for one address, the same client at another.
	 *
	 * @param array{client_id:string,redirect_uri:string,code_challenge:string,label?:string} $params
	 */
	public static function consent_nonce_action( array $params ): string {
		return 'iato_mcp_oauth_authorize_' . hash( 'sha256', implode( "\n", [ $params['client_id'], $params['redirect_uri'], $params['code_challenge'], $params['label'] ?? '' ] ) );
	}

	/**
	 * When an authorization ends for good, from when it was given (stored UTC), or 0 when
	 * the site has no limit. A date that cannot be read has ended.
	 */
	public static function grant_end( string $granted_at ): int {
		$lifetime = (int) apply_filters( 'iato_mcp_oauth_grant_lifetime', self::GRANT_LIFETIME );
		return $lifetime > 0 ? self::to_time( $granted_at ) + $lifetime : 0;
	}

	/**
	 * Where wp-login should send the user back to: the site's origin plus the
	 * request URI as received. (home_url( $request_uri ) doubled the path on
	 * subdirectory installs, because REQUEST_URI already contains it.)
	 */
	public static function login_return_url( string $request_uri ): string {
		$p      = wp_parse_url( home_url() );
		$origin = ( $p['scheme'] ?? 'http' ) . '://' . ( $p['host'] ?? '' ) . ( isset( $p['port'] ) ? ':' . (int) $p['port'] : '' );
		if ( '' === $request_uri || '/' !== $request_uri[0] ) {
			$request_uri = '/' . ltrim( $request_uri, '/' );
		}
		return $origin . $request_uri;
	}

	/** Logged in, but not an administrator: a 403 page, not a login loop. */
	private static function render_forbidden_screen(): void {
		if ( ! headers_sent() ) {
			nocache_headers();
			self::keep_out_of_page_caches();
		}
		$user = wp_get_current_user();
		wp_die(
			'<p>' . esc_html__( 'Only administrators can approve connections to this site.', 'iato-mcp' ) . '</p>' .
			'<p>' . sprintf(
				/* translators: %s: user login */
				esc_html__( 'You are logged in as %s. Log in as an administrator, then start the connection again from your AI client.', 'iato-mcp' ),
				'<strong>' . esc_html( $user->user_login ) . '</strong>'
			) . '</p>' .
			'<p><a href="' . esc_url( wp_logout_url() ) . '">' . esc_html__( 'Log out', 'iato-mcp' ) . '</a></p>',
			esc_html__( 'Administrators only', 'iato-mcp' ),
			[ 'response' => 403 ]
		);
	}

	/**
	 * Is the grant behind a token row revoked or absent? The grant row is the
	 * authority; a token with no grant row (never recorded, or pruned) is
	 * treated as revoked everywhere, never as "no restriction".
	 *
	 * @param array<string,mixed> $row from IATO_MCP_OAuth_Store::find_token()
	 */
	public static function grant_is_dead( array $row ): bool {
		if ( ! array_key_exists( 'grant_missing', $row ) || $row['grant_missing'] ) {
			return true; // no grant information: fail closed
		}
		return null !== ( $row['grant_revoked_at'] ?? null );
	}

	/** Host (plus non-default port) of a redirect URI, for display and logs. */
	public static function redirect_host( string $uri ): string {
		$p = parse_url( $uri );
		if ( ! is_array( $p ) || empty( $p['host'] ) ) {
			return '';
		}
		return strtolower( $p['host'] ) . ( isset( $p['port'] ) ? ':' . (int) $p['port'] : '' );
	}

	/** UTC "Y-m-d H:i:s" for a Unix timestamp. */
	public static function ts( int $time ): string {
		return gmdate( 'Y-m-d H:i:s', $time );
	}

	/** Unix timestamp for a stored UTC "Y-m-d H:i:s" string. */
	public static function to_time( string $utc ): int {
		$t = strtotime( $utc . ' UTC' );
		return false === $t ? 0 : $t;
	}

	/** Stored UTC timestamp rendered in the site's timezone and date format. */
	public static function format_local( string $utc ): string {
		if ( '' === $utc ) {
			return '';
		}
		$t = self::to_time( $utc );
		if ( 0 === $t ) {
			return '';
		}
		$format = get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' );
		return function_exists( 'wp_date' ) ? (string) wp_date( $format, $t ) : gmdate( $format, $t );
	}

	public static function hash_token( string $token ): string {
		return hash( 'sha256', $token );
	}

	/** URL-safe random string (base64url of $bytes random bytes, no padding). */
	public static function random_string( int $bytes ): string {
		return rtrim( strtr( base64_encode( random_bytes( $bytes ) ), '+/', '-_' ), '=' );
	}

	public static function random_hex( int $bytes ): string {
		return bin2hex( random_bytes( $bytes ) );
	}

	/** Record an OAuth event in the call log (Diagnostics). */
	private static function log( string $event, array $args, int $user_id, string $status = 'success', ?string $error_code = null, ?string $message = null ): void {
		if ( ! class_exists( 'IATO_MCP_Call_Log' ) ) {
			return;
		}
		$client = is_string( $args['client_id'] ?? null ) && '' !== $args['client_id'] ? $args['client_id'] : null;
		IATO_MCP_Call_Log::record( [
			'rpc_method'      => 'oauth',
			'tool_name'       => $event,
			'request_args'    => $args,
			'response_status' => $status,
			'error_code'      => $error_code,
			'error_message'   => null !== $message && '' !== $message ? $message : null,
			'duration_ms'     => 0,
			'auth_user_id'    => $user_id,
			// The OAuth endpoints run with no credential of their own; name the client.
			'credential_kind' => null !== $client ? 'oauth' : '',
			'client_id'       => $client,
		] );
	}

	/**
	 * Log one step of a client signing in (1.23.0): registration, the consent screen, the
	 * token exchange. Clients report most failures here with one vague message, so these
	 * rows are how an administrator finds the step that failed. Routine refreshes are not
	 * logged; refused ones are. Refusals and the login redirect are logged once a minute per
	 * address, event and error (IATO_MCP_Call_Log::once_a_minute()).
	 *
	 * @param array{status:string,error_code?:string,message?:string,args?:array}|null $entry
	 */
	private static function log_step( string $event, ?array $entry, int $user_id ): void {
		if ( null === $entry ) {
			return;
		}
		$error = (string) ( $entry['error_code'] ?? '' );
		// Nobody has shown who they are yet: once a minute per address, event and error.
		if ( ( 'error' === $entry['status'] || 'consent_login' === $event ) && class_exists( 'IATO_MCP_Call_Log' )
			&& method_exists( 'IATO_MCP_Call_Log', 'once_a_minute' ) && ! IATO_MCP_Call_Log::once_a_minute( 'oauth:' . $event . ':' . $error ) ) {
			return;
		}
		self::log( $event, $entry['args'] ?? [], $user_id, (string) $entry['status'], '' !== $error ? $error : null, $entry['message'] ?? null );
	}

	/** How the log names an MCP address: /message, or /message/<label>. */
	public static function address_name( string $label ): string {
		return '/message' . ( '' !== $label ? '/' . $label : '' );
	}

	/**
	 * Keep this response out of page caches (1.23.0). The answers are dynamic, and a cached
	 * one (a discovery document from before an update, a 404 from while the plugin was not
	 * answering) stops clients from signing in. LiteSpeed Cache decides from its own header
	 * rather than Cache-Control, and other cache plugins read DONOTCACHEPAGE.
	 */
	private static function keep_out_of_page_caches(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'IATO MCP OAuth endpoint' );
		if ( ! headers_sent() ) {
			header( 'X-LiteSpeed-Cache-Control: no-cache' );
		}
	}

	private static function request_method(): string {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
	}

	/** Token and revocation endpoints accept form-encoded (required) and JSON bodies. */
	private static function read_post_input(): array {
		$content_type = isset( $_SERVER['CONTENT_TYPE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['CONTENT_TYPE'] ) ) : '';
		if ( false !== strpos( $content_type, 'application/json' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- raw request body.
			$input = json_decode( (string) file_get_contents( 'php://input' ), true );
			return is_array( $input ) ? $input : [];
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- OAuth endpoint; nonce not applicable.
		return is_array( $_POST ) ? wp_unslash( $_POST ) : [];
	}

	/**
	 * Extract the request path relative to the WordPress home URL.
	 * Handles subdirectory installs correctly.
	 */
	private static function get_request_path(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = trim( (string) strtok( $uri, '?' ), '/' );

		$home_path = trim( wp_parse_url( home_url(), PHP_URL_PATH ) ?: '', '/' );
		if ( '' !== $home_path && 0 === strpos( $path, $home_path . '/' ) ) {
			$path = substr( $path, strlen( $home_path ) + 1 );
		} elseif ( $home_path === $path ) {
			$path = '';
		}

		return $path;
	}

	/**
	 * Send a JSON response and terminate.
	 *
	 * @param array|object          $data
	 * @param array<string,string>  $headers extra headers
	 */
	private static function json_response( array|object $data, int $status = 200, array $headers = [] ): void {
		self::keep_out_of_page_caches();
		status_header( $status );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: no-store' );
		header( 'Pragma: no-cache' );
		foreach ( $headers as $name => $value ) {
			header( $name . ': ' . $value );
		}
		echo wp_json_encode( $data );
		exit;
	}
}
