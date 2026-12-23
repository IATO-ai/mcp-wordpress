<?php
/**
 * Connections (1.23.0): which connection a request belongs to, and the life of its
 * policy row. What a policy allows is decided in IATO_MCP_Connection_Policy.
 *
 * A connection's key is never the name a client calls itself:
 *   site_key           the site API key. Regenerating it keeps its policy.
 *   oauth:<grant id>   one approval. Refreshing a token keeps it; approving again
 *                      makes a new one, with a policy of its own.
 *   app:<uuid>         one WordPress Application Password.
 *
 * @package IATO_MCP
 */

defined( 'ABSPATH' ) || exit;

class IATO_MCP_Connections {

	public const SITE_KEY = 'site_key';

	/** Set when the connections that existed at the upgrade have their Full access rows. */
	public const SEEDED_OPTION = 'iato_mcp_connections_seeded';

	/** When seeding was first tried, kept while the tables could not be made. */
	public const SEED_PENDING_OPTION = 'iato_mcp_connections_seed_pending';

	/** Daily WP-Cron event that clears old refusals and the rows of connections that ended. */
	public const CRON_HOOK = 'iato_mcp_connections_cleanup';

	public const REFUSAL_DAYS = 90;
	public const REFUSAL_ROWS = 20000;
	public const ENDED_DAYS   = 90;

	/** Why a connection has no usable policy. The refusal and the screen explain each. */
	public const PROBLEM_NONE      = '';
	public const PROBLEM_NO_PRESET = 'no_preset';
	public const PROBLEM_NO_UUID   = 'no_application_password';
	public const PROBLEM_MISSING   = 'missing';
	public const PROBLEM_DAMAGED   = 'damaged';
	public const PROBLEM_ENDED     = 'ended';

	/** @var array{key:string,kind:string,user_id:int,row:?array,policy:?array,problem:string}|null This request's connection. */
	private static ?array $current = null;

	public static function init(): void {
		add_action( 'init', [ self::class, 'ensure_scheduled' ] );
		add_action( self::CRON_HOOK, [ self::class, 'clean_up' ] );
		add_action( 'wp_delete_application_password', [ self::class, 'on_password_deleted' ], 10, 2 );
		// After WordPress's own Application Password (90) and cookie (100) checks.
		add_filter( 'rest_authentication_errors', [ self::class, 'contain_rest' ], 200 );
		add_action( 'wp_authenticate_application_password_errors', [ self::class, 'contain_elsewhere' ], 10, 3 );
	}

	public static function key_for_grant( string $grant_id ): string {
		return 'oauth:' . $grant_id;
	}

	public static function key_for_password( string $uuid ): string {
		return 'app:' . strtolower( $uuid );
	}

	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	// ── This request ──────────────────────────────────────────────────────

	/**
	 * Say which connection this request is. Called where a credential is accepted
	 * (IATO_MCP_Auth::authenticate()), and nowhere else. WordPress runs that more than
	 * once per request, so a connection already read is kept.
	 *
	 * @param string $key Empty when the credential cannot be told apart: Basic auth from
	 *                    another plugin, which has no Application Password behind it.
	 */
	public static function identify( string $kind, int $user_id, string $key ): void {
		if ( null !== self::$current && self::$current['key'] === $key && self::$current['kind'] === $kind ) {
			return;
		}
		self::$current = [ 'key' => $key, 'kind' => $kind, 'user_id' => $user_id ] + self::read( $kind, $key );

		$row = self::$current['row'];
		if ( null === $row ) {
			return;
		}
		$last = (string) ( $row['last_used_at'] ?? '' );
		if ( '' === $last || (int) strtotime( $last . ' UTC' ) + 60 <= time() ) {
			IATO_MCP_Connection_Store::instance()->touch( $key, self::now() );
		}
	}

	/** @return array{key:string,kind:string,user_id:int,row:?array,policy:?array,problem:string}|null Null outside an MCP request. */
	public static function current(): ?array {
		return self::$current;
	}

	/** This request's connection key, or '' when there is none. */
	public static function current_key(): string {
		return self::$current['key'] ?? '';
	}

	/** Read the policy again: a call that waited its turn may have been paused meanwhile. */
	public static function reload(): void {
		if ( null !== self::$current ) {
			self::$current = self::read( self::$current['kind'], self::$current['key'] ) + self::$current;
		}
	}

	/** For tests: forget the request's connection, or set one. */
	public static function set_current( ?array $current ): void {
		self::$current = $current;
	}

	/**
	 * A connection's row and policy. Anything that cannot be read is a problem, never an
	 * empty or a full policy.
	 *
	 * @return array{row:?array,policy:?array,problem:string}
	 */
	public static function read( string $kind, string $key ): array {
		$none = static fn( string $problem, ?array $row = null ): array => [ 'row' => $row, 'policy' => null, 'problem' => $problem ];
		if ( '' === $key ) {
			return $none( self::PROBLEM_NO_UUID );
		}
		$store = IATO_MCP_Connection_Store::instance();
		$row   = $store->find( $key );
		if ( null === $row ) {
			return $none( 'application_password' === $kind && ! $store->read_failed() ? self::PROBLEM_NO_PRESET : self::PROBLEM_MISSING );
		}
		if ( null !== $row['ended_at'] ) {
			return $none( self::PROBLEM_ENDED, $row );
		}
		$policy = IATO_MCP_Connection_Policy::parse( (string) $row['policy'] );
		if ( is_wp_error( $policy ) ) {
			return $none( self::PROBLEM_DAMAGED, $row );
		}
		return [ 'row' => $row, 'policy' => $policy, 'problem' => self::PROBLEM_NONE ];
	}

	// ── Creating and ending ───────────────────────────────────────────────

	/**
	 * Give a connection its first policy.
	 *
	 * @param int $by The administrator who chose it.
	 */
	public static function create( string $key, string $kind, int $user_id, array $policy, int $by ): bool {
		return IATO_MCP_Connection_Store::instance()->insert( [
			'connection_key' => $key,
			'kind'           => $kind,
			'user_id'        => $user_id,
			'policy'         => IATO_MCP_Connection_Policy::encode( $policy ),
			'created_at'     => self::now(),
			'updated_by'     => $by,
		] );
	}

	/** wp_delete_application_password: the password is gone for good. */
	public static function on_password_deleted( mixed $user_id, mixed $item = [] ): void {
		$uuid = is_array( $item ) ? ( $item['uuid'] ?? '' ) : '';
		if ( is_string( $uuid ) && '' !== $uuid ) {
			IATO_MCP_Connection_Store::instance()->end( self::key_for_password( $uuid ), self::now() );
		}
	}

	// ── Upgrade ───────────────────────────────────────────────────────────

	/**
	 * Give every connection that exists at the upgrade Full access, so nothing changes
	 * for it (schema step 8). Once only: replaying the step grants nothing, or a
	 * connection restricted since would get Full access back.
	 *
	 * On a new install only the site key gets a row. The Application Passwords already on
	 * the site were made for something else, so they need a preset like any new one.
	 *
	 * @param int|null $before Seed only what existed at this time, when the first attempt
	 *                         had no tables to write to.
	 * @param bool|null $new_install Whether it was a new install then. Null to look now.
	 * @return bool Whether it is done.
	 */
	public static function seed( ?int $before = null, ?bool $new_install = null ): bool {
		if ( get_option( self::SEEDED_OPTION ) ) {
			return true;
		}
		$store  = IATO_MCP_Connection_Store::instance();
		$policy = IATO_MCP_Connection_Policy::encode( IATO_MCP_Connection_Policy::make( IATO_MCP_Connection_Policy::FULL ) );
		$now    = self::now();
		$add    = static function ( string $key, string $kind, int $user_id ) use ( $store, $policy, $now ): void {
			$store->insert( [ 'connection_key' => $key, 'kind' => $kind, 'user_id' => $user_id, 'policy' => $policy, 'created_at' => $now ], true );
		};

		$add( self::SITE_KEY, 'site_key', (int) get_option( 'iato_mcp_key_owner', 0 ) );
		if ( null === $store->find( self::SITE_KEY ) ) {
			return false; // Nothing can be stored: not done, and nothing to mark as done.
		}

		// Every approval that still stands, with a token yet or not.
		$grants = IATO_MCP_OAuth_Store::instance()->unrevoked_grants();
		foreach ( $grants ?? [] as $grant ) {
			if ( null === $before || (int) strtotime( $grant['granted_at'] . ' UTC' ) <= $before ) {
				$add( self::key_for_grant( $grant['grant_id'] ), 'oauth', $grant['user_id'] );
			}
		}
		$passwords = ( $new_install ?? self::is_new_install() ) ? [] : $store->application_passwords();
		foreach ( $passwords as $password ) {
			if ( null === $before || $password['created'] <= $before ) {
				$add( self::key_for_password( $password['uuid'] ), 'application_password', $password['user_id'] );
			}
		}
		if ( null === $grants || ( [] === $passwords && $store->read_failed() ) ) {
			return false; // Some could not be read: try again, or they would stop working.
		}

		update_option( self::SEEDED_OPTION, $now, true );
		delete_option( self::SEED_PENDING_OPTION );
		return true;
	}

	/**
	 * Schema step 8's seeding. When it could not be finished, because a table could not be
	 * made or read, the time of this first attempt is kept for retry_seed().
	 */
	public static function seed_or_wait(): void {
		$new_install = self::is_new_install(); // Asked now: from the next request on, it no longer looks like one.
		if ( ! self::seed() && ! get_option( self::SEED_PENDING_OPTION ) ) {
			update_option( self::SEED_PENDING_OPTION, [ 'since' => time(), 'new_install' => $new_install ], true );
		}
	}

	/** On later requests, until it works: seed what existed when the upgrade first tried. */
	public static function retry_seed(): void {
		$pending = get_option( self::SEED_PENDING_OPTION );
		if ( is_array( $pending ) && null === IATO_MCP_Schema::health() ) {
			self::seed( (int) $pending['since'], (bool) $pending['new_install'] );
		}
	}

	/** No earlier version ran here: none stored its version, and no call was logged. */
	private static function is_new_install(): bool {
		if ( false !== get_option( 'iato_mcp_db_version', false ) ) {
			return false;
		}
		return ! class_exists( 'IATO_MCP_Call_Log' ) || 0 === IATO_MCP_Call_Log::count();
	}

	// ── Application Passwords outside the MCP address ─────────────────────

	/**
	 * rest_authentication_errors: an Application Password works on every REST route, where
	 * this plugin's limits mean nothing. One with limits works on the plugin's own only.
	 */
	public static function contain_rest( mixed $result ): mixed {
		if ( is_wp_error( $result ) || self::is_own_route() || ! function_exists( 'rest_get_authenticated_app_password' ) ) {
			return $result;
		}
		// WordPress looks at the password only when something asks who the user is. When
		// another plugin has answered this filter, nothing has yet.
		wp_get_current_user();
		if ( self::$turned_away ) {
			// WordPress reports a failed password before this, at priority 90, and may have
			// checked it only since. Without this the caller would be a visitor, not told why.
			return self::containment_error();
		}
		$uuid = rest_get_authenticated_app_password();
		if ( ! is_string( $uuid ) || '' === $uuid ) {
			return $result;
		}
		if ( ! self::is_contained( $uuid ) ) {
			return $result;
		}
		return self::containment_error();
	}

	/** contain_elsewhere() refused a password during this request. */
	private static bool $turned_away = false;

	/** Is the REST request for one of the plugin's own addresses? */
	private static function is_own_route(): bool {
		$route = '/' . ltrim( (string) ( $GLOBALS['wp']->query_vars['rest_route'] ?? '' ), '/' );
		return str_starts_with( strtolower( $route ), '/iato-mcp/v1/' );
	}

	/**
	 * wp_authenticate_application_password_errors: the same rule wherever WordPress checks
	 * the password, so also for XML-RPC, and for a REST route that takes a user name and
	 * password itself and gives out a token for them.
	 *
	 * @param mixed $error A WP_Error to add to.
	 */
	public static function contain_elsewhere( mixed $error, mixed $user = null, mixed $item = [] ): void {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST && self::is_own_route() ) {
			return;
		}
		$uuid = is_array( $item ) ? ( $item['uuid'] ?? '' ) : '';
		if ( $error instanceof WP_Error && is_string( $uuid ) && '' !== $uuid && self::is_contained( $uuid ) ) {
			self::$turned_away = true;
			$refusal           = self::containment_error();
			$error->add( $refusal->get_error_code(), $refusal->get_error_message(), $refusal->get_error_data() );
		}
	}

	/**
	 * Does this password have limits? One with no preset yet does not: WordPress decides
	 * what it may do, as before, and MCP refuses it. One whose policy cannot be read does,
	 * and so does Full access with the link check on (1.25.0): WordPress's own REST API
	 * would publish without it.
	 */
	public static function is_contained( string $uuid ): bool {
		$read = self::read( 'application_password', self::key_for_password( $uuid ) );
		if ( self::PROBLEM_NONE === $read['problem'] ) {
			return IATO_MCP_Connection_Policy::FULL !== $read['policy']['preset']
				|| IATO_MCP_Link_Check::OFF !== IATO_MCP_Connection_Policy::link_mode( $read['policy'] );
		}
		return self::PROBLEM_NO_PRESET !== $read['problem'];
	}

	private static function containment_error(): WP_Error {
		return new WP_Error(
			'iato_mcp_password_restricted',
			__( 'This Application Password is limited to IATO MCP (Settings > IATO MCP > Connections), so it does not work here.', 'iato-mcp' ),
			[ 'status' => 403 ]
		);
	}

	// ── Daily cleanup ─────────────────────────────────────────────────────

	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Mark connections whose credential is gone, then delete what is past its time. An
	 * ended row stays a while so the screen can still name it beside its refusals.
	 */
	public static function clean_up(): void {
		$store = IATO_MCP_Connection_Store::instance();
		$now   = self::now();
		$store->end_dead_grants( $now, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) );
		// WordPress says when a password is deleted, except with its user's account.
		$passwords = array_map( static fn( array $p ): string => self::key_for_password( $p['uuid'] ), $store->application_passwords() );
		if ( ! $store->read_failed() ) {
			foreach ( $store->all() as $row ) {
				if ( 'application_password' === $row['kind'] && ! in_array( $row['connection_key'], $passwords, true ) ) {
					$store->end( $row['connection_key'], $now );
				}
			}
		}
		$store->prune_ended( gmdate( 'Y-m-d H:i:s', time() - self::ENDED_DAYS * DAY_IN_SECONDS ) );
		$store->prune_refusals( gmdate( 'Y-m-d H:i:s', time() - self::REFUSAL_DAYS * DAY_IN_SECONDS ), self::REFUSAL_ROWS );
		// 1.25.0: the warning before an OAuth connection ends, to its email address.
		IATO_MCP_Connection_Notices::warn_ending( IATO_MCP_Connections_Admin::connections(), time() );
	}
}
