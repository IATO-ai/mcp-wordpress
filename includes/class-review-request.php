<?php
/**
 * One request for a review on WordPress.org (1.26.0).
 *
 * After the plugin has made 10 changes over at least 7 days, the administrator who
 * approved the connection in use sees one notice, on the Dashboard and the plugin's
 * settings page. Write a review, Don't ask again and the close button end it for good,
 * for the whole site, and it ends by itself 14 days after it was first shown.
 *
 * Counting: one per tool call that changed something (IATO_MCP_Server::run_tool()),
 * one off per rollback. Nothing is read from the receipts, so every site starts at zero.
 * Nothing here reaches the AI client, sends email or calls another site.
 *
 * @package IATO_MCP
 */

defined( 'ABSPATH' ) || exit;

final class IATO_MCP_Review_Request {

	/** Counted changes. Changed only by single SQL statements, so two calls at once both count. */
	public const COUNT_OPTION = 'iato_mcp_review_changes';
	/** Unix time of the first counted change. Set once. */
	public const FIRST_OPTION = 'iato_mcp_review_first';
	/** 'change' or 'rollback': what the last counted call was. */
	public const LAST_OPTION = 'iato_mcp_review_last';
	/** Unix time the request was first shown. */
	public const SHOWN_OPTION = 'iato_mcp_review_shown';
	/** {answer, at, user_id} once it has ended. The first answer wins. */
	public const DONE_OPTION = 'iato_mcp_review_done';
	public const OPTIONS     = [ self::COUNT_OPTION, self::FIRST_OPTION, self::LAST_OPTION, self::SHOWN_OPTION, self::DONE_OPTION ];

	public const MIN_CHANGES  = 10;
	public const MIN_DAYS     = 7;
	public const EXPIRY_DAYS  = 14;
	/** last_used_at is written before the change, at most once a minute. */
	public const IN_USE_SLACK = 300;

	public const ACTION  = 'iato_mcp_review_answer';
	public const ANSWERS = [ 'review', 'decline', 'dismiss' ];
	public const FILTER  = 'iato_mcp_show_review_request';

	public const REVIEW_URL = 'https://wordpress.org/support/plugin/iato-mcp/reviews/#new-post';
	public const HELP_URL   = 'https://wordpress.org/support/plugin/iato-mcp/';

	public const DASHBOARD = 'dashboard';
	public const SETTINGS  = 'settings_page_iato-mcp';

	/** Printed by the settings page just below its tabs: the notice goes here, or nothing. */
	public const SLOT = '<!-- iato-mcp-review-request -->';

	/** Another IATO MCP notice was printed in this request. */
	private static bool $other_notice = false;

	/** @var object|null Test seam: add( int $delta ): void, count(): int. */
	private static ?object $store = null;
	/** @var callable|null Test seam: fn(): int, the time now. */
	private static $clock = null;
	/** @var callable|null Test seam: fn(): array{rows:array,grants:array<string,int>,key_owner:int}. */
	private static $connections = null;
	/** @var callable|null Test seam: fn( string $url ): void, in place of the redirect and exit. */
	private static $redirector = null;

	public static function init(): void {
		add_action( 'admin_notices', [ self::class, 'dashboard_notice' ], 20 );
		add_action( 'admin_post_' . self::ACTION, [ self::class, 'handle_answer' ] );
	}

	public static function set_store( ?object $store ): void {
		self::$store = $store;
	}

	public static function set_clock( ?callable $clock ): void {
		self::$clock = $clock;
	}

	public static function set_connections( ?callable $connections ): void {
		self::$connections = $connections;
	}

	public static function set_redirector( ?callable $redirector ): void {
		self::$redirector = $redirector;
	}

	/** For tests: a new request. */
	public static function reset(): void {
		self::$other_notice = false;
	}

	private static function now(): int {
		return null !== self::$clock ? (int) ( self::$clock )() : time();
	}

	// ── Counting ──────────────────────────────────────────────────────────

	/**
	 * After a tool call that was not held by the link check. Never throws and never
	 * prints: it runs inside every write.
	 *
	 * @param bool  $changed Did the call leave anything for the page cache, which is how
	 *                       the plugin tells a write from a no-op?
	 * @param mixed $result  The tool result.
	 */
	public static function after_call( string $tool, array $arguments, bool $changed, mixed $result ): void {
		try {
			if ( ! is_array( $result ) || ! empty( $result['isError'] ) || ! empty( $arguments['dry_run'] ) ) {
				return;
			}
			if ( 'rollback' === $tool ) {
				self::rolled_back();
			} elseif ( $changed ) {
				self::changed();
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // a count is never worth a failed write
		}
	}

	/** A rollback that happened, from the tool or the REST route. */
	public static function rolled_back(): void {
		try {
			if ( self::answered() ) {
				return;
			}
			self::add( -1 );
			update_option( self::LAST_OPTION, 'rollback', true );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	private static function changed(): void {
		if ( self::answered() ) {
			return;
		}
		self::add( 1 );
		if ( (int) get_option( self::FIRST_OPTION, 0 ) <= 0 ) {
			add_option( self::FIRST_OPTION, self::now(), '', true );
		}
		update_option( self::LAST_OPTION, 'change', true );
	}

	/** Has the site made a counted change? Setup has worked by then. */
	public static function has_counted_change(): bool {
		return (int) get_option( self::FIRST_OPTION, 0 ) > 0;
	}

	public static function count(): int {
		if ( null !== self::$store ) {
			return max( 0, (int) self::$store->count() );
		}
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read past a persistent object cache, which add() changes without.
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::COUNT_OPTION ) );
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
		return max( 0, (int) $value );
	}

	/** One statement each way, so two calls at the same moment both count. Never below zero. */
	private static function add( int $delta ): void {
		if ( null !== self::$store ) {
			self::$store->add( $delta );
			return;
		}
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		try {
			if ( $delta > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic increment; the cache is cleared below.
				$wpdb->query( $wpdb->prepare( "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + %d", $wpdb->options, self::COUNT_OPTION, (string) $delta, $delta ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic decrement; the cache is cleared below.
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = GREATEST(CAST(option_value AS SIGNED) - %d, 0) WHERE option_name = %s', $wpdb->options, -$delta, self::COUNT_OPTION ) );
			}
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
		wp_cache_delete( self::COUNT_OPTION, 'options' );
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $missing ) && isset( $missing[ self::COUNT_OPTION ] ) ) {
			unset( $missing[ self::COUNT_OPTION ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
	}

	// ── Ending ────────────────────────────────────────────────────────────

	/** Has it ended? Not counting the 14 days, which only matter once it has been shown. */
	private static function answered(): bool {
		$done = get_option( self::DONE_OPTION, false );
		return is_array( $done ) && '' !== (string) ( $done['answer'] ?? '' );
	}

	/** Has it ended, the 14 days included? Ends it when they have passed. */
	public static function has_ended(): bool {
		if ( self::answered() ) {
			return true;
		}
		$shown = (int) get_option( self::SHOWN_OPTION, 0 );
		if ( $shown > 0 && self::now() - $shown >= self::EXPIRY_DAYS * DAY_IN_SECONDS ) {
			self::end( 'expired', 0 );
			return true;
		}
		return false;
	}

	/** End it for good. The first answer wins; an update never touches it. */
	public static function end( string $answer, int $user_id ): void {
		add_option( self::DONE_OPTION, [ 'answer' => $answer, 'at' => self::now(), 'user_id' => $user_id ], '', true );
	}

	/** admin-post.php?action=iato_mcp_review_answer&answer=review|decline|dismiss */
	public static function handle_answer(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'iato-mcp' ), '', [ 'response' => 403 ] );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- check_admin_referer() above.
		$answer = isset( $_GET['answer'] ) ? sanitize_key( wp_unslash( $_GET['answer'] ) ) : '';
		if ( ! in_array( $answer, self::ANSWERS, true ) ) {
			wp_die( esc_html__( 'Unknown answer.', 'iato-mcp' ), '', [ 'response' => 400 ] );
		}
		self::end( $answer, (int) get_current_user_id() );
		if ( 'review' === $answer ) {
			if ( ! headers_sent() ) {
				header( 'Referrer-Policy: no-referrer' );
			}
			self::redirect( self::REVIEW_URL );
			return;
		}
		$back = function_exists( 'wp_get_referer' ) ? wp_get_referer() : false;
		self::redirect( is_string( $back ) && '' !== $back ? $back : admin_url() );
	}

	private static function redirect( string $url ): void {
		if ( null !== self::$redirector ) {
			( self::$redirector )( $url );
			return;
		}
		$allow = static fn( array $hosts ): array => array_merge( $hosts, [ 'wordpress.org' ] );
		add_filter( 'allowed_redirect_hosts', $allow );
		wp_safe_redirect( $url );
		exit;
	}

	// ── Showing ───────────────────────────────────────────────────────────

	/** Called by every other IATO MCP notice when it prints: setup and problems come first. */
	public static function another_notice(): void {
		self::$other_notice = true;
	}

	/** May this user see the request on this screen? Nothing about other notices. */
	public static function should_show( int $user_id, string $screen ): bool {
		if ( ! in_array( $screen, [ self::DASHBOARD, self::SETTINGS ], true ) ) {
			return false;
		}
		if ( defined( 'DISABLE_NAG_NOTICES' ) && DISABLE_NAG_NOTICES ) {
			return false;
		}
		if ( $user_id <= 0 || ! user_can( $user_id, 'manage_options' ) ) {
			return false;
		}
		if ( self::has_ended() ) {
			return false;
		}
		$first = (int) get_option( self::FIRST_OPTION, 0 );
		if ( $first <= 0 || self::now() - $first < self::MIN_DAYS * DAY_IN_SECONDS ) {
			return false;
		}
		if ( 'rollback' === get_option( self::LAST_OPTION, '' ) ) {
			return false;
		}
		if ( self::count() < self::MIN_CHANGES ) {
			return false;
		}
		if ( ! (bool) apply_filters( self::FILTER, true, $user_id ) ) {
			return false;
		}
		$approvers = self::approvers( $first );
		return [] === $approvers || in_array( $user_id, $approvers, true );
	}

	/**
	 * The administrators who approved a connection in use: one not ended, used no more
	 * than 5 minutes before the first counted change, or later. Empty when none is
	 * known, and then any administrator sees the request.
	 *
	 * @return int[]
	 */
	public static function approvers( int $since ): array {
		$data = null !== self::$connections ? ( self::$connections )() : self::read_connections();
		$ids  = self::approver_ids( (array) ( $data['rows'] ?? [] ), (array) ( $data['grants'] ?? [] ), (int) ( $data['key_owner'] ?? 0 ), $since );
		return array_values( array_filter( $ids, static fn( int $id ): bool => user_can( $id, 'manage_options' ) ) );
	}

	/**
	 * Who approved each connection in use, before checking who is an administrator.
	 *
	 * @param array<int,array<string,mixed>> $rows      Connection rows not ended.
	 * @param array<string,int>              $grants    grant_id => approver, for grants with a live token.
	 * @param int                            $key_owner The site key's owner, 0 when unbound.
	 * @return int[]
	 */
	public static function approver_ids( array $rows, array $grants, int $key_owner, int $since ): array {
		$ids = [];
		foreach ( $rows as $row ) {
			if ( ! empty( $row['ended_at'] ) ) {
				continue;
			}
			$used = (string) ( $row['last_used_at'] ?? '' );
			if ( '' === $used || (int) strtotime( $used . ' UTC' ) < $since - self::IN_USE_SLACK ) {
				continue;
			}
			$key = (string) ( $row['connection_key'] ?? '' );
			switch ( (string) ( $row['kind'] ?? '' ) ) {
				case 'site_key':
					$id = $key_owner;
					break;
				case 'oauth':
					// A grant with no live token is not in use, whatever the row says.
					$id = (int) ( $grants[ substr( $key, strlen( 'oauth:' ) ) ] ?? 0 );
					break;
				case 'application_password':
					// Before 1.23.0 nobody chose a preset: the password's own user.
					$by = (int) ( $row['updated_by'] ?? 0 );
					$id = $by > 0 ? $by : (int) ( $row['user_id'] ?? 0 );
					break;
				default:
					$id = 0;
			}
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		return array_values( $ids );
	}

	/** @return array{rows:array,grants:array<string,int>,key_owner:int} */
	private static function read_connections(): array {
		$grants = [];
		foreach ( IATO_MCP_OAuth_Store::instance()->list_active_grants( IATO_MCP_Connections::now() ) as $grant ) {
			$grants[ (string) $grant['grant_id'] ] = (int) $grant['approved_by'];
		}
		return [
			'rows'      => IATO_MCP_Connection_Store::instance()->all(),
			'grants'    => $grants,
			'key_owner' => IATO_MCP_Auth::key_owner_id(),
		];
	}

	/** admin_notices, on the Dashboard. The settings page places it itself, below its tabs. */
	public static function dashboard_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || self::DASHBOARD !== $screen->id || self::$other_notice ) {
			return;
		}
		echo self::notice( self::DASHBOARD ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in notice().
	}

	/** The settings page's slot, just below its tabs. */
	public static function slot(): void {
		echo self::SLOT; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A constant HTML comment.
	}

	/**
	 * The settings page, rendered: its slot becomes the request when nothing else on the
	 * page is a notice, and no settings message is waiting.
	 */
	public static function fill_slot( string $html ): string {
		$at = strpos( $html, self::SLOT );
		if ( false === $at ) {
			return $html;
		}
		$notice = '';
		if ( ! self::$other_notice && ! self::settings_message_waiting() && ! self::holds_notice( $html ) ) {
			$notice = self::notice( self::SETTINGS );
		}
		return substr_replace( $html, $notice, $at, strlen( self::SLOT ) );
	}

	private static function settings_message_waiting(): bool {
		return function_exists( 'get_settings_errors' ) && [] !== get_settings_errors();
	}

	/** Is any element in this markup a notice? Script text is not markup. */
	public static function holds_notice( string $html ): bool {
		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$tags = new WP_HTML_Tag_Processor( $html );
			while ( $tags->next_tag() ) {
				$class = $tags->get_attribute( 'class' );
				if ( is_string( $class ) && in_array( 'notice', preg_split( '/\s+/', trim( $class ) ), true ) ) {
					return true;
				}
			}
			return false;
		}
		$html = (string) preg_replace( '#<script\b.*?</script\s*>#is', '', $html );
		return 1 === preg_match( '#<[a-z][^>]*\sclass\s*=\s*["\']?(?:[^"\'>]*\s)?notice(?:[\s"\'>])#i', $html );
	}

	/** The request's markup, or '' when this user may not see it here. Marks it shown. */
	private static function notice( string $screen ): string {
		$user_id = (int) get_current_user_id();
		if ( ! self::should_show( $user_id, $screen ) ) {
			return '';
		}
		if ( (int) get_option( self::SHOWN_OPTION, 0 ) <= 0 ) {
			add_option( self::SHOWN_OPTION, self::now(), '', true );
		}
		return self::markup( self::count() );
	}

	public static function markup( int $count ): string {
		$answer = static fn( string $answer ): string => wp_nonce_url( add_query_arg( [ 'action' => self::ACTION, 'answer' => $answer ], admin_url( 'admin-post.php' ) ), self::ACTION );
		$number = function_exists( 'number_format_i18n' ) ? number_format_i18n( $count ) : (string) $count;
		/* translators: %s: the number of changes, always 10 or more */
		$text    = sprintf( _n( 'IATO MCP has made %s change on this site.', 'IATO MCP has made %s changes on this site.', $count, 'iato-mcp' ), $number )
			. ' ' . __( 'If it is saving you time, a short review on WordPress.org helps other people find it.', 'iato-mcp' );
		$new_tab = '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'iato-mcp' ) . '</span>';
		$js      = "document.querySelectorAll('.iato-mcp-review-write').forEach(function(a){a.addEventListener('click',function(){var n=a.closest('.iato-mcp-review-request');if(n){n.style.display='none';}});});";

		return '<div class="notice notice-info iato-mcp-review-request" style="position:relative;padding-right:38px">'
			. '<p>' . esc_html( $text ) . '</p>'
			. '<p>'
			. '<a class="button button-primary iato-mcp-review-write" href="' . esc_url( $answer( 'review' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Write a review', 'iato-mcp' ) . $new_tab . '</a>'
			. ' &nbsp; <a href="' . esc_url( self::HELP_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Get help', 'iato-mcp' ) . $new_tab . '</a>'
			. ' &nbsp;|&nbsp; <a href="' . esc_url( $answer( 'decline' ) ) . '">' . esc_html__( "Don't ask again", 'iato-mcp' ) . '</a>'
			. '</p>'
			. '<a class="notice-dismiss" style="text-decoration:none" href="' . esc_url( $answer( 'dismiss' ) ) . '"><span class="screen-reader-text">' . esc_html__( 'Dismiss this notice.', 'iato-mcp' ) . '</span></a>'
			. '</div>'
			. ( function_exists( 'wp_get_inline_script_tag' ) ? wp_get_inline_script_tag( $js ) : '<script>' . $js . '</script>' );
	}
}
