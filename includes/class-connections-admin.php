<?php
/**
 * The "Connections" tab of Settings > IATO MCP (1.23.0): every connection to this site,
 * what it may do, and the calls it was refused.
 *
 * This is the only place a policy changes after the approval screen gave the first one.
 * No MCP tool reads or writes one. Every form posts to admin-post.php with a nonce for
 * its own connection, and needs manage_options. What a form sends goes through
 * IATO_MCP_Connection_Policy::make(), so a tool a preset cannot have is dropped whatever
 * the browser sent.
 *
 * @package IATO_MCP
 */

defined( 'ABSPATH' ) || exit;

final class IATO_MCP_Connections_Admin {

	public const TAB = 'connections';

	/** The tab warns this long before an OAuth connection ends. */
	public const END_WARNING = 14 * DAY_IN_SECONDS;

	private const SAVE   = 'iato_mcp_connection_save';
	private const PAUSE  = 'iato_mcp_connection_pause';
	private const RESUME = 'iato_mcp_connection_resume';
	private const SCAN   = 'iato_mcp_link_scan';

	/** Published posts read per request of the domain scan. */
	private const SCAN_BATCH = 25;

	public static function init(): void {
		add_action( 'admin_post_' . self::SAVE, [ self::class, 'handle_save' ] );
		add_action( 'admin_post_' . self::PAUSE, [ self::class, 'handle_pause' ] );
		add_action( 'admin_post_' . self::RESUME, [ self::class, 'handle_resume' ] );
		add_action( 'wp_ajax_' . self::SCAN, [ self::class, 'handle_scan' ] );
	}

	/** @param array<string,string> $args Such as `connection`, for one connection's page. */
	public static function url( array $args = [] ): string {
		return add_query_arg( [ 'page' => 'iato-mcp', 'tab' => self::TAB ] + array_map( 'rawurlencode', $args ), admin_url( 'options-general.php' ) );
	}

	// ── The connections ───────────────────────────────────────────────────

	/**
	 * Every credential that can reach the MCP address now, with a policy or without.
	 *
	 * approved_by (1.24.0): for an OAuth connection, the administrator who approved it; the
	 * user it acts as for every other one.
	 *
	 * @return array<string,array{key:string,kind:string,name:string,label:string,user_id:int,approved_by:int,since:string,last_used:string,ends:int,row:?array,policy:?array,problem:string}>
	 */
	public static function connections(): array {
		$out = [];
		$add = static function ( string $key, string $kind, string $name, int $user_id, string $since, string $last_used = '', string $label = '', int $ends = 0, int $approved_by = 0 ) use ( &$out ): void {
			$read        = IATO_MCP_Connections::read( $kind, $key );
			$out[ $key ] = [
				'key'         => $key,
				'kind'        => $kind,
				'name'        => $name,
				'label'       => $label,
				'user_id'     => $user_id,
				'approved_by' => $approved_by > 0 ? $approved_by : $user_id,
				'since'       => $since,
				'last_used'   => max( $last_used, (string) ( $read['row']['last_used_at'] ?? '' ) ),
				'ends'        => $ends,
			] + $read;
		};

		$add( IATO_MCP_Connections::SITE_KEY, 'site_key', __( 'Site API key', 'iato-mcp' ), IATO_MCP_Auth::key_owner_id(), '' );
		foreach ( IATO_MCP_OAuth_Store::instance()->list_active_grants( IATO_MCP_Connections::now() ) as $grant ) {
			$add(
				IATO_MCP_Connections::key_for_grant( $grant['grant_id'] ),
				'oauth',
				'' !== $grant['client_name'] ? $grant['client_name'] : $grant['client_id'],
				$grant['user_id'],
				$grant['connected_at'],
				(string) $grant['last_used_at'],
				(string) ( $grant['label'] ?? '' ),
				IATO_MCP_OAuth::grant_end( $grant['connected_at'] ),
				(int) ( $grant['approved_by'] ?? 0 )
			);
		}
		foreach ( IATO_MCP_Connection_Store::instance()->application_passwords() as $password ) {
			$add(
				IATO_MCP_Connections::key_for_password( $password['uuid'] ),
				'application_password',
				'' !== $password['name'] ? $password['name'] : $password['uuid'],
				$password['user_id'],
				$password['created'] > 0 ? gmdate( 'Y-m-d H:i:s', $password['created'] ) : ''
			);
		}
		return $out;
	}

	/**
	 * Whether the site offers a tool to connections at all (1.24.0): switched on under
	 * General, and for the 12 IATO tools, an IATO API key set, without which they are not
	 * registered (iato-mcp.php). The list's count uses it, so Full access shows the number
	 * of tools a connection really gets.
	 */
	public static function site_offers( string $tool ): bool {
		if ( ! IATO_MCP_Settings::is_tool_enabled( $tool ) ) {
			return false;
		}
		return ! in_array( $tool, iato_mcp_bridge_tool_names(), true ) || '' !== (string) get_option( 'iato_mcp_api_key', '' );
	}

	/** The tools this policy gives, of every tool the plugin has. @return string[] */
	private static function tools_of( ?array $policy ): array {
		if ( null === $policy ) {
			return [];
		}
		return array_values( array_filter( IATO_MCP_Connection_Policy::known_tools(), static fn( string $tool ): bool => IATO_MCP_Connection_Policy::has_tool( $policy, $tool ) ) );
	}

	// ── Saving ────────────────────────────────────────────────────────────

	/**
	 * The policy a form asks for.
	 *
	 * The tool list belongs to the preset the form was shown with. When another one was
	 * picked, that list says nothing about it, so the new preset starts with its own.
	 *
	 * @param array      $post    Unslashed: preset, shown_preset, tools[], meta_keys (text),
	 *                            daily_limit, and (1.25.0) link_mode, domains (text),
	 *                            domains_found[], notify_email.
	 * @param array|null $current The stored policy, whose link check and email are kept
	 *                            when the form has no such fields.
	 * @return array{policy:array,refused_keys:string[],refused_domains:string[],bad_email:bool}
	 */
	public static function policy_from_form( array $post, ?array $current = null ): array {
		$text   = static fn( string $name ): string => is_string( $post[ $name ] ?? null ) ? $post[ $name ] : '';
		$preset = $text( 'preset' );
		if ( ! in_array( $preset, IATO_MCP_Connection_Policy::PRESETS, true ) ) {
			$preset = IATO_MCP_Connection_Policy::DEFAULT_PRESET;
		}
		$tools = null;
		if ( $preset === $text( 'shown_preset' ) ) {
			$ticked = array_filter( (array) ( $post['tools'] ?? [] ), 'is_string' );
			$tools  = IATO_MCP_Connection_Policy::FULL === $preset ? array_diff( IATO_MCP_Connection_Policy::known_tools(), $ticked ) : $ticked;
		}

		$keys    = null;
		$refused = [];
		if ( array_key_exists( 'meta_keys', $post ) ) {
			$keys = [];
			foreach ( preg_split( '/\R/', $text( 'meta_keys' ) ) ?: [] as $key ) {
				$key = trim( $key );
				if ( '' === $key ) {
					continue;
				}
				if ( self::is_meta_key_allowed( $key ) ) {
					$keys[] = $key;
				} else {
					$refused[] = $key;
				}
			}
		}
		$limit  = $text( 'daily_limit' );
		$policy = IATO_MCP_Connection_Policy::make( $preset, $tools, $keys, is_numeric( $limit ) ? (int) $limit : null );

		$refused_domains = [];
		$bad_email       = false;
		$too_many        = false;
		if ( array_key_exists( 'link_mode', $post ) ) {
			$domains = [];
			// One per line (or comma). A line with spaces inside is refused whole: split on
			// spaces, "not a domain" would approve three one-word hosts.
			foreach ( array_merge( preg_split( '/[\r\n,]+/', $text( 'domains' ) ) ?: [], array_filter( (array) ( $post['domains_found'] ?? [] ), 'is_string' ) ) as $entry ) {
				$entry = trim( $entry );
				if ( '' === $entry ) {
					continue;
				}
				$host = IATO_MCP_Link_Check::normalize_entry( $entry );
				if ( null === $host ) {
					$refused_domains[] = $entry;
				} else {
					$domains[ $host ] = $entry;
				}
			}
			$email     = trim( $text( 'notify_email' ) );
			$bad_email = '' !== $email && false === is_email( $email );
			$too_many  = count( $domains ) > IATO_MCP_Link_Check::MAX_DOMAINS;
			$policy    = IATO_MCP_Connection_Policy::with_notices( $policy, $text( 'link_mode' ), array_values( $domains ), $bad_email ? ( null === $current ? '' : IATO_MCP_Connection_Policy::notify_address( $current ) ) : $email );
		} elseif ( null !== $current ) {
			$policy = IATO_MCP_Connection_Policy::with_notices( $policy, IATO_MCP_Connection_Policy::link_mode( $current ), IATO_MCP_Connection_Policy::approved_domains( $current ), IATO_MCP_Connection_Policy::notify_address( $current ) );
		}
		return [
			'policy'           => $policy,
			'refused_keys'     => $refused,
			'refused_domains'  => $refused_domains,
			'bad_email'        => $bad_email,
			'too_many_domains' => $too_many,
		];
	}

	/** A key update_post_meta could write at all, for someone, so an approved key is not refused later. */
	private static function is_meta_key_allowed( string $key ): bool {
		return strlen( $key ) <= IATO_MCP_Meta_Policy::MAX_KEY_LENGTH
			&& 1 === preg_match( '/^[\x20-\x7E]+$/', $key )
			&& true === IATO_MCP_Meta_Policy::check_write( $key, true )
			&& true === IATO_MCP_Meta_Policy::check_elementor_meta_write( $key );
	}

	/** The connection a form names, after the nonce and the capability; dies otherwise. */
	private static function checked( string $action ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked on the next line, with an action that holds this value.
		$key = isset( $_POST['connection'] ) && is_string( $_POST['connection'] ) ? sanitize_text_field( wp_unslash( $_POST['connection'] ) ) : '';
		check_admin_referer( $action . '_' . $key );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'iato-mcp' ), '', [ 'response' => 403 ] );
		}
		$connection = self::connections()[ $key ] ?? null;
		if ( null === $connection ) {
			self::finish( __( 'That connection no longer exists.', 'iato-mcp' ), false );
		}
		return $connection;
	}

	/** @return never */
	private static function finish( string $message, bool $ok, string $key = '' ): void {
		add_settings_error( 'iato_mcp_connections', 'iato_mcp_connection', $message, $ok ? 'updated' : 'error' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( self::url( [ 'settings-updated' => 'true' ] + ( '' !== $key ? [ 'connection' => $key ] : [] ) ) );
		exit;
	}

	public static function handle_save(): void {
		$connection = self::checked( self::SAVE );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked() above; policy_from_form() keeps only names and numbers it knows.
		$asked = self::policy_from_form( wp_unslash( $_POST ), $connection['policy'] );
		$admin = (int) get_current_user_id();
		$saved = null === $connection['row']
			? IATO_MCP_Connections::create( $connection['key'], $connection['kind'], $connection['user_id'], $asked['policy'], $admin )
			: IATO_MCP_Connection_Store::instance()->update_policy( $connection['key'], IATO_MCP_Connection_Policy::encode( $asked['policy'] ), $admin, IATO_MCP_Connections::now() );
		if ( ! $saved ) {
			self::finish( __( 'The permissions could not be saved. See Diagnostics for the state of the plugin\'s database tables.', 'iato-mcp' ), false, $connection['key'] );
		}

		$message = __( 'Permissions saved. They apply from the next call.', 'iato-mcp' );
		if ( self::tools_of( $connection['policy'] ) !== self::tools_of( $asked['policy'] ) ) {
			$message .= ' ' . __( 'The tool list changed: reconnect the AI client, or start a new session in it, so it loads the new list.', 'iato-mcp' );
		}
		if ( [] !== $asked['refused_keys'] ) {
			$message .= ' ' . sprintf(
				/* translators: %s: meta keys, separated by commas */
				__( 'These meta keys were left out, because this plugin never writes them: %s.', 'iato-mcp' ),
				implode( ', ', array_map( 'sanitize_text_field', $asked['refused_keys'] ) )
			);
		}
		if ( [] !== $asked['refused_domains'] ) {
			$message .= ' ' . sprintf(
				/* translators: %s: entries, separated by commas */
				__( 'These approved domains were left out, because they are not domain names: %s.', 'iato-mcp' ),
				implode( ', ', array_map( 'sanitize_text_field', array_slice( $asked['refused_domains'], 0, 20 ) ) )
			);
		}
		if ( $asked['bad_email'] ) {
			$message .= ' ' . __( 'The email address was not changed, because the one entered is not a valid address.', 'iato-mcp' );
		}
		if ( $asked['too_many_domains'] ) {
			/* translators: %d: the largest number of approved domains */
			$message .= ' ' . sprintf( __( 'Only the first %d approved domains were kept.', 'iato-mcp' ), IATO_MCP_Link_Check::MAX_DOMAINS );
		}
		self::finish( $message, true, $connection['key'] );
	}

	public static function handle_pause(): void {
		self::set_paused( self::PAUSE, IATO_MCP_Connections::now(), __( 'The connection is paused. Its next call will be refused.', 'iato-mcp' ) );
	}

	public static function handle_resume(): void {
		self::set_paused( self::RESUME, null, __( 'The connection works again.', 'iato-mcp' ) );
	}

	/**
	 * admin-ajax: one batch of the scan for the domains published posts link to. Reads
	 * the posts with the link check's own collector, so what it lists is what the check
	 * would stop.
	 */
	public static function handle_scan(): void {
		check_ajax_referer( self::SCAN );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'iato-mcp' ) ], 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_ajax_referer() above.
		$after = isset( $_POST['after'] ) ? absint( wp_unslash( $_POST['after'] ) ) : 0;
		wp_send_json_success( self::scan( $after, self::SCAN_BATCH ) );
	}

	/**
	 * @return array{hosts:array<string,int>,unreadable:int,scanned:int,next:int} next is 0 when done.
	 */
	public static function scan( int $after, int $limit ): array {
		$types = array_values( array_diff( get_post_types( [ 'public' => true ] ), [ 'attachment' ] ) );
		$ids   = IATO_MCP_Connection_Store::instance()->published_ids( $after, $limit, $types );
		$hosts = [];
		$bad   = 0;
		foreach ( $ids as $id ) {
			$seen = [];
			try {
				$found = IATO_MCP_Link_Check::collect_post( $id );
			} catch ( \Throwable $e ) {
				++$bad;
				continue;
			}
			foreach ( $found as $a ) {
				if ( 'outside' === $a['kind'] ) {
					$seen[ $a['host'] ] = true;
				} elseif ( 'unreadable' === $a['kind'] ) {
					++$bad;
				}
			}
			foreach ( array_keys( $seen ) as $host ) {
				$hosts[ $host ] = ( $hosts[ $host ] ?? 0 ) + 1;
			}
		}
		return [
			'hosts'      => $hosts,
			'unreadable' => $bad,
			'scanned'    => count( $ids ),
			'next'       => count( $ids ) < $limit ? 0 : (int) end( $ids ),
		];
	}

	private static function set_paused( string $action, ?string $at, string $done ): void {
		$connection = self::checked( $action );
		$ok         = null !== $connection['row'] && IATO_MCP_Connection_Store::instance()->set_paused( $connection['key'], $at, (int) get_current_user_id() );
		self::finish( $ok ? $done : __( 'The change could not be saved.', 'iato-mcp' ), $ok, $connection['key'] );
	}

	// ── The tab ───────────────────────────────────────────────────────────

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$connections = self::connections();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Chooses what to show; changes nothing.
		$key = isset( $_GET['connection'] ) && is_string( $_GET['connection'] ) ? sanitize_text_field( wp_unslash( $_GET['connection'] ) ) : '';
		if ( isset( $connections[ $key ] ) ) {
			self::render_one( $connections[ $key ] );
			return;
		}
		if ( '' !== $key ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'That connection no longer exists.', 'iato-mcp' ) . '</p></div>';
		}

		$waiting = array_filter( $connections, static fn( array $c ): bool => IATO_MCP_Connections::PROBLEM_NO_PRESET === $c['problem'] );
		self::render_list( array_diff_key( $connections, $waiting ) );
		self::render_waiting( $waiting );
		self::render_how_to_connect();
	}

	private static function kind_label( string $kind ): string {
		return [
			'site_key'             => __( 'API key', 'iato-mcp' ),
			'oauth'                => __( 'OAuth', 'iato-mcp' ),
			'application_password' => __( 'Application Password', 'iato-mcp' ),
		][ $kind ] ?? $kind;
	}

	private static function badge( string $type, string $text ): string {
		return '<span class="iato-badge iato-badge--' . esc_attr( $type ) . '">' . esc_html( $text ) . '</span>';
	}

	/** The user a connection acts as, escaped, and who approved it when that is someone else (1.24.0). */
	private static function user_html( array $connection ): string {
		if ( $connection['user_id'] <= 0 ) {
			return 'site_key' === $connection['kind'] ? esc_html__( 'No user assigned', 'iato-mcp' ) : '—';
		}
		$html     = self::one_user_html( $connection['user_id'] );
		$approver = (int) ( $connection['approved_by'] ?? $connection['user_id'] );
		if ( 'oauth' === $connection['kind'] && $approver !== $connection['user_id'] ) {
			$user  = get_user_by( 'id', $connection['user_id'] );
			$html .= $user ? ' <small>' . esc_html( IATO_MCP_OAuth::role_names( $user ) ) . '</small>' : '';
			$by = get_user_by( 'id', $approver );
			/* translators: %s: a user's login */
			$html .= '<br><small>' . sprintf( esc_html__( 'approved by %s', 'iato-mcp' ), $by ? esc_html( $by->user_login ) : self::one_user_html( $approver ) ) . '</small>';
		}
		return $html;
	}

	private static function one_user_html( int $user_id ): string {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			/* translators: %d: user ID */
			return self::badge( 'danger', sprintf( __( 'deleted user #%d', 'iato-mcp' ), $user_id ) );
		}
		return esc_html( $user->display_name ) . ' <small>' . esc_html( $user->user_login ) . '</small>';
	}

	/**
	 * Why an OAuth connection will be refused on its next request because of its users
	 * (1.24.0), or '' when it will not. The refusal itself revokes it.
	 */
	public static function users_problem( array $connection ): string {
		if ( 'oauth' !== $connection['kind'] ) {
			return '';
		}
		$approver = (int) ( $connection['approved_by'] ?? $connection['user_id'] );
		$state    = IATO_MCP_Auth::oauth_users_state( $connection['user_id'], $approver )['state'];
		if ( 'ok' === $state ) {
			return '';
		}
		if ( $approver === $connection['user_id'] || str_starts_with( $state, 'approver_' ) ) {
			return 'approver_missing' === $state || 'user_missing' === $state
				? __( 'Stops on its next request: the administrator who approved it no longer exists.', 'iato-mcp' )
				: __( 'Stops on its next request: the administrator who approved it is no longer an administrator.', 'iato-mcp' );
		}
		switch ( $state ) {
			case 'user_missing':
				return __( 'Stops on its next request: the user it acts as no longer exists.', 'iato-mcp' );
			case 'user_promoted':
				return __( 'Stops on its next request: the user it acts as has been made an administrator.', 'iato-mcp' );
			default:
				return __( 'Stops on its next request: the user it acts as can no longer edit posts.', 'iato-mcp' );
		}
	}

	private static function preset_html( array $connection ): string {
		if ( null === $connection['policy'] ) {
			return '—';
		}
		$tools = array_filter( self::tools_of( $connection['policy'] ), [ self::class, 'site_offers' ] );
		return esc_html( IATO_MCP_Connection_Policy::preset_label( $connection['policy']['preset'] ) ) . ' <small>'
			/* translators: %d: number of tools */
			. esc_html( sprintf( _n( '%d tool', '%d tools', count( $tools ), 'iato-mcp' ), count( $tools ) ) ) . '</small>';
	}

	private static function status_html( array $connection ): string {
		$users = self::users_problem( $connection );
		if ( '' !== $users ) {
			return self::badge( 'danger', $users );
		}
		if ( null === $connection['policy'] ) {
			return IATO_MCP_Connections::PROBLEM_NO_PRESET === $connection['problem']
				? self::badge( 'neutral', __( 'No preset', 'iato-mcp' ) )
				: self::badge( 'danger', __( 'Refused: permissions missing or damaged', 'iato-mcp' ) );
		}
		if ( null !== ( $connection['row']['paused_at'] ?? null ) ) {
			return self::badge( 'warning', __( 'Paused', 'iato-mcp' ) );
		}
		return self::badge( 'success', __( 'Active', 'iato-mcp' ) );
	}

	/** Does this connection end within the next two weeks? */
	public static function ends_soon( array $connection, int $now ): bool {
		return $connection['ends'] > 0 && $connection['ends'] - $now <= self::END_WARNING;
	}

	private static function date( int $time ): string {
		return (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $time );
	}

	private static function end_html( array $connection ): string {
		if ( 0 === $connection['ends'] ) {
			return '—';
		}
		$date = self::date( $connection['ends'] );
		return self::ends_soon( $connection, time() ) ? self::badge( 'warning', $date ) : esc_html( $date );
	}

	private static function name_html( array $connection ): string {
		return esc_html( $connection['name'] ) . ( '' !== $connection['label'] ? ' <small>/message/' . esc_html( $connection['label'] ) . '</small>' : '' );
	}

	private static function render_list( array $connections ): void {
		$ending = array_filter( $connections, static fn( array $c ): bool => self::ends_soon( $c, time() ) );
		?>
		<div class="iato-card">
			<div class="iato-card-header">
				<div class="iato-card-title">
					<span class="dashicons dashicons-shield"></span>
					<h2><?php esc_html_e( 'Connections', 'iato-mcp' ); ?></h2>
				</div>
			</div>
			<p class="iato-card-desc"><?php esc_html_e( 'What each AI connection to this site may do. A connection can never do more than the tools switched on for the site and its WordPress user allow. Changes here apply from the next call.', 'iato-mcp' ); ?></p>
			<?php foreach ( $ending as $c ) : ?>
				<div class="notice notice-warning inline"><p>
					<?php echo esc_html( self::end_warning( $c ) ); ?>
				</p></div>
			<?php endforeach; ?>
			<div style="overflow-x:auto;">
			<table class="iato-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Name', 'iato-mcp' ); ?></th>
						<th><?php esc_html_e( 'Type', 'iato-mcp' ); ?></th>
						<th><?php esc_html_e( 'Acts as', 'iato-mcp' ); ?></th>
						<th><?php esc_html_e( 'Preset', 'iato-mcp' ); ?></th>
						<th><?php esc_html_e( 'Last used', 'iato-mcp' ); ?></th>
						<th><?php esc_html_e( 'Ends', 'iato-mcp' ); ?></th>
						<th><?php esc_html_e( 'Status', 'iato-mcp' ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $connections as $c ) : ?>
					<tr>
						<td><?php echo self::name_html( $c ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in name_html(). ?></td>
						<td><?php echo esc_html( self::kind_label( $c['kind'] ) ); ?></td>
						<td><?php echo self::user_html( $c ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in user_html(). ?></td>
						<td><?php echo self::preset_html( $c ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in preset_html(). ?></td>
						<td><?php echo '' !== $c['last_used'] ? esc_html( IATO_MCP_OAuth::format_local( $c['last_used'] ) ) : esc_html__( 'Never', 'iato-mcp' ); ?></td>
						<td><?php echo self::end_html( $c ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in end_html(). ?></td>
						<td><?php echo self::status_html( $c ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in status_html(). ?></td>
						<td style="text-align:right;"><a class="button button-small" href="<?php echo esc_url( self::url( [ 'connection' => $c['key'] ] ) ); ?>"><?php esc_html_e( 'Edit', 'iato-mcp' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<?php if ( [] !== array_filter( $connections, static fn( array $c ): bool => $c['ends'] > 0 ) ) : ?>
				<p class="iato-hint"><?php esc_html_e( 'An OAuth connection ends on its date even when it is in use, and sooner after 30 days without use.', 'iato-mcp' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * What to do before an OAuth connection ends, and what the approval screen starts the new
	 * one on (1.23.1): this connection's preset when it is limited and the app connects with
	 * the same registration (IATO_MCP_OAuth::screen_preset()), otherwise the host rule.
	 */
	private static function end_warning( array $connection ): string {
		$name   = $connection['name'] . ( '' !== $connection['label'] ? ' (' . $connection['label'] . ')' : '' );
		$preset = (string) ( $connection['policy']['preset'] ?? '' );
		if ( '' !== $preset && IATO_MCP_Connection_Policy::FULL !== $preset ) {
			return sprintf(
				/* translators: 1: the AI client's name, 2: a date, 3: name of a set of permissions, such as "Drafts only" */
				__( '%1$s ends on %2$s. To keep it working, connect it again in the AI client before then. That makes a new connection, which acts as you unless you choose another user when you approve it. If the app connects with the same registration, the approval screen starts on %3$s, this connection\'s preset. Otherwise it starts on Full access for Claude and ChatGPT and on Drafts only for other apps. Under Drafts only or Publish and lock, the new connection cannot edit the posts this one created.', 'iato-mcp' ),
				$name,
				self::date( $connection['ends'] ),
				IATO_MCP_Connection_Policy::preset_label( $preset )
			);
		}
		return sprintf(
			/* translators: 1: the AI client's name, 2: a date */
			__( '%1$s ends on %2$s. To keep it working, connect it again in the AI client before then. That makes a new connection, which acts as you unless you choose another user when you approve it. For Claude and ChatGPT the approval screen starts on Full access, and other apps start on Drafts only until you choose. Under Drafts only or Publish and lock, the new connection cannot edit the posts this one created.', 'iato-mcp' ),
			$name,
			self::date( $connection['ends'] )
		);
	}

	private static function render_waiting( array $waiting ): void {
		?>
		<div class="iato-card">
			<div class="iato-card-header">
				<div class="iato-card-title">
					<span class="dashicons dashicons-lock"></span>
					<h2><?php esc_html_e( 'Application Passwords without a preset', 'iato-mcp' ); ?></h2>
				</div>
			</div>
			<p class="iato-card-desc"><?php esc_html_e( 'These do not work with IATO MCP until you choose what they may do. If one was made for something else, such as a mobile app, leave it as it is.', 'iato-mcp' ); ?></p>
			<?php if ( [] === $waiting ) : ?>
				<p class="iato-hint"><?php esc_html_e( 'There are none.', 'iato-mcp' ); ?></p>
			<?php else : ?>
				<table class="iato-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Name', 'iato-mcp' ); ?></th>
							<th><?php esc_html_e( 'User', 'iato-mcp' ); ?></th>
							<th><?php esc_html_e( 'Created', 'iato-mcp' ); ?></th>
							<th></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $waiting as $c ) : ?>
						<tr>
							<td><?php echo esc_html( $c['name'] ); ?></td>
							<td><?php echo self::user_html( $c ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in user_html(). ?></td>
							<td><?php echo esc_html( IATO_MCP_OAuth::format_local( $c['since'] ) ); ?></td>
							<td style="text-align:right;"><a class="button button-small" href="<?php echo esc_url( self::url( [ 'connection' => $c['key'] ] ) ); ?>"><?php esc_html_e( 'Choose a preset', 'iato-mcp' ); ?></a></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/** How to connect: the recommended setup first, a second address last. */
	private static function render_how_to_connect(): void {
		$base = rest_url( 'iato-mcp/v1/message' );
		?>
		<div class="iato-card">
			<div class="iato-card-header">
				<div class="iato-card-title">
					<span class="dashicons dashicons-admin-links"></span>
					<h2><?php esc_html_e( 'How to connect', 'iato-mcp' ); ?></h2>
				</div>
			</div>
			<p class="iato-card-desc"><?php esc_html_e( 'Recommended setup: give Claude one connector to this site, a restricted one for your scheduled agents. For your own full access, use a client that can send a fixed Authorization header, such as Claude Code or Cursor, with an Application Password, or work in wp-admin. That avoids two connectors to one site in Claude.', 'iato-mcp' ); ?></p>

			<div class="iato-config-section">
				<h3 class="iato-config-title"><?php esc_html_e( 'Scheduled agents in Claude', 'iato-mcp' ); ?></h3>
				<p class="iato-hint"><?php esc_html_e( 'Add a custom connector in Claude at this address. On the approval screen, choose Drafts only or Publish and lock, and the WordPress user it acts as: a user of its own for the agent, such as an Author, so its posts show that user as their author and the user\'s role limits it as well as the preset. Then give your scheduled tasks that connector.', 'iato-mcp' ); ?></p>
				<div class="iato-code-block" style="margin-top:10px;">
					<code id="iato-address-plain"><?php echo esc_html( $base ); ?></code>
					<button type="button" class="iato-copy-btn" data-target="iato-address-plain" title="<?php esc_attr_e( 'Copy', 'iato-mcp' ); ?>"><span class="dashicons dashicons-clipboard"></span></button>
				</div>
			</div>

			<div class="iato-config-section">
				<h3 class="iato-config-title"><?php esc_html_e( 'Clients that send a fixed Authorization header', 'iato-mcp' ); ?></h3>
				<p class="iato-hint">
					<?php
					printf(
						/* translators: %s: link to the Users screen */
						esc_html__( 'Claude Code, Cursor and similar clients can use an Application Password instead of signing in. Create one on the user\'s profile under %s, choose its preset under "Application Passwords without a preset" above, and have the client send Authorization: Basic with the user name and password. For an agent, make the password for a WordPress user of its own: its posts then show that user as their author, and the user\'s role limits it as well as the preset.', 'iato-mcp' ),
						'<a href="' . esc_url( admin_url( 'users.php' ) ) . '">' . esc_html__( 'Users', 'iato-mcp' ) . '</a>'
					);
					?>
				</p>
			</div>

			<div class="iato-config-section">
				<h3 class="iato-config-title"><?php esc_html_e( 'A second address, if a client needs one', 'iato-mcp' ); ?></h3>
				<p class="iato-hint" style="margin-bottom:16px;"><?php esc_html_e( 'Only for a client that must connect to this site twice and refuses the same address. Add a name to the address to give the second connection its own. The name grants nothing: you choose the permissions when you approve the connection. Some clients may not complete sign-in at a second address. If that happens, use the recommended setup above.', 'iato-mcp' ); ?></p>
				<div class="iato-field-row">
					<label class="iato-label" for="iato-address-name"><?php esc_html_e( 'Name', 'iato-mcp' ); ?></label>
					<div class="iato-field-value">
						<input type="text" id="iato-address-name" class="iato-input" value="agent" maxlength="40" autocomplete="off" spellcheck="false" data-base="<?php echo esc_attr( $base ); ?>" aria-describedby="iato-address-hint" />
						<p class="iato-hint" id="iato-address-hint"><?php esc_html_e( 'Small letters, digits and hyphens, up to 40.', 'iato-mcp' ); ?></p>
					</div>
				</div>
				<div class="iato-field-row">
					<span class="iato-label"><?php esc_html_e( 'Address', 'iato-mcp' ); ?></span>
					<div class="iato-field-value">
						<div class="iato-code-block">
							<code id="iato-address" aria-live="polite"><?php echo esc_html( $base . '/agent' ); ?></code>
							<button type="button" class="iato-copy-btn" data-target="iato-address" title="<?php esc_attr_e( 'Copy', 'iato-mcp' ); ?>"><span class="dashicons dashicons-clipboard"></span></button>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	// ── One connection ────────────────────────────────────────────────────

	private static function render_one( array $c ): void {
		$policy = $c['policy'] ?? IATO_MCP_Connection_Policy::make( IATO_MCP_Connection_Policy::DEFAULT_PRESET );
		$row    = $c['row'];
		$paused = null !== ( $row['paused_at'] ?? null );
		?>
		<p><a href="<?php echo esc_url( self::url() ); ?>">&larr; <?php esc_html_e( 'All connections', 'iato-mcp' ); ?></a></p>
		<div class="iato-card">
			<div class="iato-card-header">
				<div class="iato-card-title">
					<span class="dashicons dashicons-shield"></span>
					<h2><?php echo esc_html( $c['name'] ); ?></h2>
				</div>
				<?php echo self::status_html( $c ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in status_html(). ?>
			</div>
			<?php if ( self::ends_soon( $c, time() ) ) : ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html( self::end_warning( $c ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( null === $c['policy'] ) : ?>
				<div class="notice notice-warning inline"><p>
					<?php
					echo IATO_MCP_Connections::PROBLEM_NO_PRESET === $c['problem']
						? esc_html__( 'This Application Password does not work with IATO MCP yet. Choose a preset below and save.', 'iato-mcp' )
						: esc_html__( 'The permissions of this connection are missing or damaged, so every call is refused. Choose them again below and save.', 'iato-mcp' );
					?>
				</p></div>
			<?php endif; ?>
			<table class="iato-table">
				<tbody>
					<tr><th scope="row"><?php esc_html_e( 'Type', 'iato-mcp' ); ?></th><td><?php echo esc_html( self::kind_label( $c['kind'] ) ); ?></td></tr>
					<?php if ( 'oauth' === $c['kind'] ) : ?>
						<tr><th scope="row"><?php esc_html_e( 'Address', 'iato-mcp' ); ?></th><td><code><?php echo esc_html( IATO_MCP_OAuth::canonical_resource( $c['label'] ) ); ?></code></td></tr>
					<?php endif; ?>
					<tr><th scope="row"><?php esc_html_e( 'Acts as', 'iato-mcp' ); ?></th><td><?php echo self::user_html( $c ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in user_html(). ?></td></tr>
					<?php if ( '' !== $c['since'] ) : ?>
						<tr><th scope="row"><?php esc_html_e( 'Since', 'iato-mcp' ); ?></th><td><?php echo esc_html( IATO_MCP_OAuth::format_local( $c['since'] ) ); ?></td></tr>
					<?php endif; ?>
					<tr><th scope="row"><?php esc_html_e( 'Last used', 'iato-mcp' ); ?></th><td><?php echo '' !== $c['last_used'] ? esc_html( IATO_MCP_OAuth::format_local( $c['last_used'] ) ) : esc_html__( 'Never', 'iato-mcp' ); ?></td></tr>
					<?php if ( $c['ends'] > 0 ) : ?>
						<tr><th scope="row"><?php esc_html_e( 'Ends', 'iato-mcp' ); ?></th><td><?php echo self::end_html( $c ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in end_html(). ?> <?php esc_html_e( 'or after 30 days without use', 'iato-mcp' ); ?></td></tr>
					<?php endif; ?>
					<?php if ( '' !== (string) ( $row['updated_at'] ?? '' ) ) : ?>
						<tr><th scope="row"><?php esc_html_e( 'Permissions changed', 'iato-mcp' ); ?></th><td>
							<?php
							$by = $row['updated_by'] > 0 ? get_user_by( 'id', $row['updated_by'] ) : null;
							echo esc_html( IATO_MCP_OAuth::format_local( (string) $row['updated_at'] ) . ( $by ? ' · ' . $by->user_login : '' ) );
							?>
						</td></tr>
					<?php endif; ?>
				</tbody>
			</table>
			<?php self::render_kind_note( $c ); ?>
			<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:14px;">
				<?php
				if ( null !== $c['policy'] ) {
					if ( $paused ) {
						self::button( self::RESUME, $c['key'], __( 'Resume', 'iato-mcp' ) );
					} else {
						self::button( self::PAUSE, $c['key'], __( 'Pause', 'iato-mcp' ) );
					}
				}
				self::render_revoke( $c );
				?>
			</div>
		</div>
		<?php
		self::render_form( $c, $policy );
		self::render_refusals( $c );
	}

	/** What an administrator should know about this kind of credential. */
	private static function render_kind_note( array $c ): void {
		if ( 'site_key' === $c['kind'] ) {
			echo '<p class="iato-hint">' . esc_html__( 'Everything that sends the site API key shares these permissions. Regenerating the key keeps them.', 'iato-mcp' );
			if ( get_option( 'iato_mcp_oauth_legacy_key', false ) ) {
				echo ' ' . esc_html__( 'OAuth connections made before version 1.13.0 use this key too.', 'iato-mcp' );
			}
			echo '</p>';
		} elseif ( 'application_password' === $c['kind'] ) {
			// IATO_MCP_Connections::is_contained(), for the policy shown.
			$contained = null !== $c['policy'] && ( IATO_MCP_Connection_Policy::FULL !== $c['policy']['preset'] || IATO_MCP_Link_Check::OFF !== IATO_MCP_Connection_Policy::link_mode( $c['policy'] ) );
			echo '<p class="iato-hint">' . ( $contained
				? esc_html__( 'This password works with IATO MCP only. WordPress\'s own REST API and XML-RPC refuse it while it has limits or the link check is on.', 'iato-mcp' )
				: esc_html__( 'This password also works on WordPress\'s own REST API and XML-RPC, where only its WordPress user\'s role limits it. With any preset other than Full access, or with the link check on, it works with IATO MCP only.', 'iato-mcp' ) ) . '</p>';
		}
	}

	private static function button( string $action, string $key, string $label ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="connection" value="' . esc_attr( $key ) . '">';
		wp_nonce_field( $action . '_' . $key );
		echo '<button type="submit" class="button">' . esc_html( $label ) . '</button></form>';
	}

	private static function render_revoke( array $c ): void {
		if ( 'oauth' === $c['kind'] ) {
			$grant_id = substr( $c['key'], strlen( 'oauth:' ) );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(' . esc_attr( (string) wp_json_encode( __( 'Revoke this connection? The client will have to connect and be approved again, and the new connection will not have these permissions.', 'iato-mcp' ) ) ) . ');"><input type="hidden" name="action" value="iato_mcp_oauth_revoke"><input type="hidden" name="return_tab" value="' . esc_attr( self::TAB ) . '"><input type="hidden" name="grant_id" value="' . esc_attr( $grant_id ) . '">';
			wp_nonce_field( 'iato_mcp_oauth_revoke_' . $grant_id );
			echo '<button type="submit" class="button button-link-delete">' . esc_html__( 'Revoke', 'iato-mcp' ) . '</button></form>';
		} elseif ( 'application_password' === $c['kind'] ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'user_id', $c['user_id'], admin_url( 'user-edit.php' ) ) . '#application-passwords-section' ) . '">' . esc_html__( 'Revoke in the user\'s profile', 'iato-mcp' ) . '</a>';
		} else {
			echo '<a class="button" href="' . esc_url( admin_url( 'options-general.php?page=iato-mcp' ) ) . '">' . esc_html__( 'Regenerate the key under General', 'iato-mcp' ) . '</a>';
		}
	}

	private static function why_unavailable( string $reason ): string {
		return [
			'writes'            => __( 'It changes the site.', 'iato-mcp' ),
			'no_target'         => __( 'It does not write to one post, so this preset\'s limits cannot apply to it.', 'iato-mcp' ),
			'shows_unpublished' => __( 'It shows content nobody has published.', 'iato-mcp' ),
		][ $reason ] ?? __( 'Not available with this preset.', 'iato-mcp' );
	}

	/** Every tool by the Settings page's categories. @return array<string,string[]> */
	private static function tools_by_category(): array {
		$groups = IATO_MCP_Settings::TOOL_CATEGORIES;
		$other  = array_diff( IATO_MCP_Connection_Policy::known_tools(), array_merge( ...array_values( $groups ) ) );
		return [] === $other ? $groups : $groups + [ 'Other' => array_values( $other ) ];
	}

	private static function render_form( array $c, array $policy ): void {
		$preset  = $policy['preset'];
		$limited = IATO_MCP_Connection_Policy::has_post_limits( $preset );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="iato-connection-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE ); ?>" />
			<input type="hidden" name="connection" value="<?php echo esc_attr( $c['key'] ); ?>" />
			<input type="hidden" name="shown_preset" value="<?php echo esc_attr( $preset ); ?>" />
			<?php wp_nonce_field( self::SAVE . '_' . $c['key'] ); ?>

			<div class="iato-card">
				<div class="iato-card-header"><div class="iato-card-title"><span class="dashicons dashicons-admin-settings"></span><h2><?php esc_html_e( 'Permissions', 'iato-mcp' ); ?></h2></div></div>
				<fieldset>
					<legend class="screen-reader-text"><?php esc_html_e( 'Preset', 'iato-mcp' ); ?></legend>
					<?php foreach ( IATO_MCP_Connection_Policy::preset_labels() as $slug => $text ) : ?>
						<p>
							<label>
								<input type="radio" name="preset" value="<?php echo esc_attr( $slug ); ?>" <?php checked( $slug, $preset ); ?> />
								<strong><?php echo esc_html( $text['label'] ); ?></strong>
							</label>
							<br /><span class="iato-hint" style="display:inline-block;margin:2px 0 0 24px;"><?php echo esc_html( $text['description'] ); ?></span>
						</p>
					<?php endforeach; ?>
				</fieldset>
				<p class="iato-hint" id="iato-preset-changed" role="status" hidden><?php esc_html_e( 'Saving switches this connection to the new preset and its own tools. You can adjust them after that.', 'iato-mcp' ); ?></p>
			</div>

			<div data-iato-shown-preset="<?php echo esc_attr( $preset ); ?>">
			<?php if ( $limited ) : ?>
				<div class="iato-card">
					<div class="iato-card-header"><div class="iato-card-title"><span class="dashicons dashicons-edit-page"></span><h2><?php esc_html_e( 'Post limits', 'iato-mcp' ); ?></h2></div></div>
					<?php if ( IATO_MCP_Connection_Policy::PUBLISH_AND_LOCK === $preset ) : ?>
						<div class="iato-field-row">
							<label class="iato-label" for="iato-daily-limit"><?php esc_html_e( 'Posts per day', 'iato-mcp' ); ?></label>
							<div class="iato-field-value">
								<input type="number" class="small-text" id="iato-daily-limit" name="daily_limit" min="1" max="<?php echo (int) IATO_MCP_Connection_Policy::MAX_DAILY_LIMIT; ?>" value="<?php echo (int) $policy['daily_limit']; ?>" />
								<p class="iato-hint">
									<?php
									/* translators: %s: the site's time zone */
									echo esc_html( sprintf( __( 'How many posts it may publish in a day, in the site\'s time zone (%s).', 'iato-mcp' ), wp_timezone_string() ) );
									?>
								</p>
							</div>
						</div>
					<?php endif; ?>
					<div class="iato-field-row">
						<label class="iato-label" for="iato-meta-keys"><?php esc_html_e( 'Meta keys', 'iato-mcp' ); ?></label>
						<div class="iato-field-value">
							<textarea class="large-text code" id="iato-meta-keys" name="meta_keys" rows="4" spellcheck="false"><?php echo esc_textarea( implode( "\n", $policy['meta_keys'] ) ); ?></textarea>
							<p class="iato-hint"><?php esc_html_e( 'One per line, spelled exactly. With update_post_meta switched on below, it can write these keys on its own posts and no others.', 'iato-mcp' ); ?></p>
						</div>
					</div>
				</div>
			<?php endif; ?>

			<div class="iato-card">
				<div class="iato-card-header"><div class="iato-card-title"><span class="dashicons dashicons-admin-tools"></span><h2><?php esc_html_e( 'Tools', 'iato-mcp' ); ?></h2></div></div>
				<p class="iato-card-desc">
					<?php
					echo IATO_MCP_Connection_Policy::FULL === $preset
						? esc_html__( 'Switch off what this connection should not have. Tools added by later versions of the plugin are on.', 'iato-mcp' )
						: esc_html__( 'Tools added by later versions of the plugin stay off until you switch them on here.', 'iato-mcp' );
					?>
				</p>
				<?php foreach ( self::tools_by_category() as $category => $tools ) : ?>
					<div class="iato-tool-category">
						<div class="iato-tool-category-header"><h3><?php echo esc_html( $category ); ?></h3></div>
						<div class="iato-tool-grid">
							<?php
							foreach ( $tools as $tool ) {
								self::render_tool( $tool, $policy );
							}
							?>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
			</div>

			<?php self::render_links( $policy ); ?>

			<div class="iato-submit"><?php submit_button( __( 'Save permissions', 'iato-mcp' ), 'primary', 'submit', false ); ?></div>
		</form>
		<?php
	}

	/** 1.25.0: the link check and the email address. Kept when the preset changes. */
	private static function render_links( array $policy ): void {
		$mode    = IATO_MCP_Connection_Policy::link_mode( $policy );
		$domains = IATO_MCP_Connection_Policy::approved_domains( $policy );
		$modes   = [
			IATO_MCP_Link_Check::OFF    => [ __( 'Off', 'iato-mcp' ), __( 'Posts are published whatever they link to.', 'iato-mcp' ) ],
			IATO_MCP_Link_Check::NOTIFY => [ __( 'Notify', 'iato-mcp' ), __( 'Publish, and email the addresses that are not approved. Suits an agent whose sources change often, such as one writing news.', 'iato-mcp' ) ],
			IATO_MCP_Link_Check::HOLD   => [ __( 'Hold', 'iato-mcp' ), __( 'Keep the post as a draft, and email the addresses with a link to review it. Suits an agent with a fixed list of sources.', 'iato-mcp' ) ],
		];
		$failed  = IATO_MCP_Connection_Notices::last_failure();
		?>
		<div class="iato-card" id="iato-links">
			<div class="iato-card-header"><div class="iato-card-title"><span class="dashicons dashicons-admin-links"></span><h2><?php esc_html_e( 'Links and email', 'iato-mcp' ); ?></h2></div></div>
			<p class="iato-card-desc"><?php esc_html_e( 'When this connection publishes a post, every outside address in it is checked against the approved domains: links, images, embeds, forms, styles, Elementor data, structured data and addresses written in the text. Relative links and this site\'s own addresses always pass. Edits to posts that are already live are not checked, and neither are links that a shortcode or another plugin adds when the page is displayed.', 'iato-mcp' ); ?></p>
			<fieldset>
				<legend class="screen-reader-text"><?php esc_html_e( 'Link check', 'iato-mcp' ); ?></legend>
				<?php foreach ( $modes as $slug => [ $label, $description ] ) : ?>
					<p>
						<label>
							<input type="radio" name="link_mode" value="<?php echo esc_attr( $slug ); ?>" <?php checked( $slug, $mode ); ?> />
							<strong><?php echo esc_html( $label ); ?></strong>
						</label>
						<br /><span class="iato-hint" style="display:inline-block;margin:2px 0 0 24px;"><?php echo esc_html( $description ); ?></span>
					</p>
				<?php endforeach; ?>
			</fieldset>
			<?php if ( ! IATO_MCP_Connection_Policy::can_publish( $policy['preset'] ) ) : ?>
				<p class="iato-hint"><?php esc_html_e( 'This preset cannot publish, so the link check has nothing to do until the connection may.', 'iato-mcp' ); ?></p>
			<?php endif; ?>
			<div class="iato-field-row">
				<label class="iato-label" for="iato-domains"><?php esc_html_e( 'Approved domains', 'iato-mcp' ); ?></label>
				<div class="iato-field-value">
					<textarea class="large-text code" id="iato-domains" name="domains" rows="5" spellcheck="false"><?php echo esc_textarea( implode( "\n", $domains ) ); ?></textarea>
					<p class="iato-hint"><?php esc_html_e( 'One per line. example.com allows that name exactly, and not www.example.com. *.example.com allows every subdomain of example.com, and not example.com itself.', 'iato-mcp' ); ?></p>
					<p>
						<button type="button" class="button" id="iato-link-scan" data-nonce="<?php echo esc_attr( wp_create_nonce( self::SCAN ) ); ?>" data-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"><?php esc_html_e( 'Find the domains published posts link to', 'iato-mcp' ); ?></button>
						<span class="iato-hint" id="iato-link-scan-status" role="status"></span>
					</p>
					<div id="iato-link-scan-results" hidden>
						<p class="iato-hint"><?php esc_html_e( 'Tick the domains to approve, then save. Nothing is approved unless you tick it.', 'iato-mcp' ); ?></p>
						<table class="iato-table">
							<thead><tr><th><?php esc_html_e( 'Approve', 'iato-mcp' ); ?></th><th><?php esc_html_e( 'Domain', 'iato-mcp' ); ?></th><th><?php esc_html_e( 'Published posts linking to it', 'iato-mcp' ); ?></th></tr></thead>
							<tbody></tbody>
						</table>
					</div>
				</div>
			</div>
			<div class="iato-field-row">
				<label class="iato-label" for="iato-notify-email"><?php esc_html_e( 'Email', 'iato-mcp' ); ?></label>
				<div class="iato-field-value">
					<input type="email" class="regular-text" id="iato-notify-email" name="notify_email" value="<?php echo esc_attr( IATO_MCP_Connection_Policy::notify_address( $policy ) ); ?>" />
					<p class="iato-hint">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: the site's administration email address */
								__( 'Gets an email when this connection publishes a post, when the link check finds addresses that are not approved, on its first refused call each day, and, for an OAuth connection, 14 days before it ends. Leave it empty for none, except that the link check then writes to the site\'s administration email (%s).', 'iato-mcp' ),
								(string) get_option( 'admin_email', '' )
							)
						);
						?>
					</p>
				</div>
			</div>
			<?php if ( '' !== $failed ) : ?>
				<div class="notice notice-warning inline"><p>
					<?php
					/* translators: %s: date and time */
					echo esc_html( sprintf( __( 'An email from IATO MCP could not be sent on %s. Check that this site can send email.', 'iato-mcp' ), IATO_MCP_OAuth::format_local( $failed ) ) );
					?>
				</p></div>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_tool( string $tool, array $policy ): void {
		$reason = IATO_MCP_Connection_Policy::unavailable( $policy['preset'], $tool );
		$on     = IATO_MCP_Connection_Policy::has_tool( $policy, $tool );
		$note   = '' !== $reason ? self::why_unavailable( $reason ) : ( IATO_MCP_Settings::TOOL_DESCRIPTIONS[ $tool ] ?? '' );
		?>
		<label class="iato-tool-item"<?php echo '' !== $reason ? ' style="opacity:.6;cursor:default;"' : ''; ?>>
			<span class="iato-toggle">
				<input type="checkbox" name="tools[]" value="<?php echo esc_attr( $tool ); ?>" <?php checked( $on ); ?> <?php disabled( '' !== $reason ); ?> />
				<span class="iato-toggle-slider"></span>
			</span>
			<span class="iato-tool-info">
				<code class="iato-tool-name"><?php echo esc_html( $tool ); ?></code>
				<span class="iato-tool-desc"><?php echo esc_html( $note ); ?></span>
				<?php if ( '' === $reason && 'create_preview_link' === $tool && IATO_MCP_Connection_Policy::has_post_limits( $policy['preset'] ) ) : ?>
					<span class="iato-tool-desc"><strong><?php esc_html_e( 'Anyone who has the link can see the draft without signing in.', 'iato-mcp' ); ?></strong></span>
				<?php endif; ?>
				<?php if ( '' === $reason && ! IATO_MCP_Settings::is_tool_enabled( $tool ) ) : ?>
					<span class="iato-tool-desc"><strong><?php esc_html_e( 'Off for the whole site, under General.', 'iato-mcp' ); ?></strong></span>
				<?php elseif ( '' === $reason && ! self::site_offers( $tool ) ) : ?>
					<span class="iato-tool-desc"><strong><?php esc_html_e( 'Needs an IATO API key, under General.', 'iato-mcp' ); ?></strong></span>
				<?php endif; ?>
			</span>
		</label>
		<?php
	}

	private static function render_refusals( array $c ): void {
		$refusals = IATO_MCP_Connection_Store::instance()->recent_refusals( $c['key'] );
		?>
		<div class="iato-card">
			<div class="iato-card-header"><div class="iato-card-title"><span class="dashicons dashicons-dismiss"></span><h2><?php esc_html_e( 'Recent refusals', 'iato-mcp' ); ?></h2></div></div>
			<p class="iato-card-desc">
				<?php
				/* translators: %d: number of days */
				echo esc_html( sprintf( __( 'The last 50 calls this connection was not allowed to make. Entries are kept for %d days and never hold what the call contained.', 'iato-mcp' ), IATO_MCP_Connections::REFUSAL_DAYS ) );
				?>
			</p>
			<?php if ( [] === $refusals ) : ?>
				<p class="iato-hint"><?php esc_html_e( 'None.', 'iato-mcp' ); ?></p>
			<?php else : ?>
				<table class="iato-table">
					<thead><tr>
						<th><?php esc_html_e( 'When', 'iato-mcp' ); ?></th>
						<th><?php esc_html_e( 'Tool', 'iato-mcp' ); ?></th>
						<th><?php esc_html_e( 'On', 'iato-mcp' ); ?></th>
						<th><?php esc_html_e( 'Why', 'iato-mcp' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $refusals as $r ) : ?>
						<tr>
							<td><?php echo esc_html( IATO_MCP_OAuth::format_local( (string) $r['created_at'] ) ); ?></td>
							<td><code><?php echo esc_html( '' !== (string) $r['tool_name'] ? (string) $r['tool_name'] : '—' ); ?></code></td>
							<td><?php echo (int) $r['target_id'] > 0 ? '#' . (int) $r['target_id'] : '—'; ?></td>
							<td><code><?php echo esc_html( (string) $r['code'] ); ?></code> <small><?php echo esc_html( (string) $r['reason'] ); ?></small></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Added to the settings page's script: the second-address builder, and the preset form. */
	public static function get_inline_script(): string {
		return <<<'JS'
(function() {
	var name = document.getElementById('iato-address-name');
	var address = document.getElementById('iato-address');
	if (name && address) {
		name.addEventListener('input', function() {
			// What IATO_MCP_OAuth::LABEL_PATTERN takes: no hyphen first or last.
			var label = name.value.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+/, '').slice(0, 40).replace(/-+$/, '');
			address.textContent = name.dataset.base + (label ? '/' + label : '');
		});
	}

	// The tool list on screen belongs to the preset it was shown with, so it steps back
	// while another one is picked. The server ignores it then.
	var form = document.getElementById('iato-connection-form');
	var shown = form && form.querySelector('[data-iato-shown-preset]');
	var notice = document.getElementById('iato-preset-changed');
	if (shown && notice) {
		var update = function() {
			var picked = form.querySelector('input[name="preset"]:checked');
			var changed = !!picked && picked.value !== shown.dataset.iatoShownPreset;
			shown.hidden = changed;
			notice.hidden = !changed;
		};
		form.querySelectorAll('input[name="preset"]').forEach(function(radio) {
			radio.addEventListener('change', update);
		});
		update();
	}

	// The domains published posts link to, read in batches. Nothing is ticked.
	var scan = document.getElementById('iato-link-scan');
	if (scan) {
		var status = document.getElementById('iato-link-scan-status');
		var results = document.getElementById('iato-link-scan-results');
		var body = results.querySelector('tbody');
		var approved = function() {
			return document.getElementById('iato-domains').value.split(/[\s,]+/).map(function(d) { return d.trim().toLowerCase(); }).filter(Boolean);
		};
		var covered = function(host, list) {
			return list.some(function(d) { return d === host || (d.indexOf('*.') === 0 && host.slice(-(d.length - 1)) === d.slice(1)); });
		};
		scan.addEventListener('click', function() {
			var counts = {}, scanned = 0, unreadable = 0;
			scan.disabled = true;
			body.textContent = '';
			results.hidden = true;
			var step = function(after) {
				var data = new FormData();
				data.append('action', 'iato_mcp_link_scan');
				data.append('_ajax_nonce', scan.dataset.nonce);
				data.append('after', String(after));
				fetch(scan.dataset.url, { method: 'POST', body: data, credentials: 'same-origin' })
					.then(function(r) { return r.json(); })
					.then(function(r) {
						if (!r || !r.success) { throw new Error('refused'); }
						scanned += r.data.scanned;
						unreadable += r.data.unreadable;
						Object.keys(r.data.hosts).forEach(function(h) { counts[h] = (counts[h] || 0) + r.data.hosts[h]; });
						status.textContent = 'Read ' + scanned + ' published posts…';
						if (r.data.next) { step(r.data.next); } else { done(); }
					})
					.catch(function() {
						status.textContent = 'The scan stopped with an error after ' + scanned + ' posts.';
						scan.disabled = false;
					});
			};
			var done = function() {
				var list = approved();
				var hosts = Object.keys(counts).sort(function(a, b) { return counts[b] - counts[a] || (a < b ? -1 : 1); });
				hosts.forEach(function(h) {
					var row = document.createElement('tr');
					var tick = document.createElement('td');
					var box = document.createElement('input');
					box.type = 'checkbox';
					box.name = 'domains_found[]';
					box.value = h;
					var already = covered(h, list);
					box.disabled = already;
					box.setAttribute('aria-label', h);
					tick.appendChild(box);
					var name = document.createElement('td');
					var code = document.createElement('code');
					code.textContent = h;
					name.appendChild(code);
					if (already) { name.appendChild(document.createTextNode(' (approved)')); }
					var n = document.createElement('td');
					n.textContent = String(counts[h]);
					row.appendChild(tick); row.appendChild(name); row.appendChild(n);
					body.appendChild(row);
				});
				status.textContent = 'Read ' + scanned + ' published posts: ' + hosts.length + ' outside domains' + (unreadable ? ', and ' + unreadable + ' addresses that cannot be read' : '') + '.';
				results.hidden = hosts.length === 0;
				scan.disabled = false;
			};
			step(0);
		});
	}
})();
JS;
	}
}
