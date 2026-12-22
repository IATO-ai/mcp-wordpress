<?php
/**
 * Emails about a connection (1.25.0): a post it published, a post the link check kept
 * as a draft, its first refusal of the day, and the warning 14 days before an OAuth
 * connection ends.
 *
 * Sent with wp_mail() once the response has gone out, so a slow mail server does not
 * hold up the AI client. The emails name the post and the addresses found in it, never
 * its content, a token or the call's arguments.
 *
 * @package IATO_MCP
 */

defined( 'ABSPATH' ) || exit;

final class IATO_MCP_Connection_Notices {

	/** When an email could not be sent, and when the last one was. Not autoloaded. */
	public const STATUS_OPTION = 'iato_mcp_notice_status';

	private const DEFANGED_NOTE = 'Addresses are written with [.] in place of each dot, so that no mail program makes them links.';

	/** At most this many addresses are listed for one post. */
	private const MAX_LISTED = 20;

	/** @var list<array{to:string,subject:string,body:string,event:string}> */
	private static array $queue = [];

	private static bool $hooked = false;

	/** @var callable|null Replaces wp_mail() in tests: fn( array $mail ): bool */
	private static $mailer = null;

	// ── Who hears about it ────────────────────────────────────────────────

	/**
	 * The connection's own address. For what the link check found, the site's
	 * administration email when the connection has none, since the check was turned on
	 * so that someone would know.
	 */
	public static function address( array $policy, bool $link_check ): string {
		$address = IATO_MCP_Connection_Policy::notify_address( $policy );
		if ( '' === $address && $link_check ) {
			$address = (string) get_option( 'admin_email', '' );
		}
		return '' !== $address && false !== is_email( $address ) ? $address : '';
	}

	// ── The events ────────────────────────────────────────────────────────

	/**
	 * Posts this call put live. Emailed when the connection has an address, or when
	 * one links somewhere it is not approved for.
	 *
	 * @param array            $call      The call: key, policy, links.
	 * @param array<int,array> $published post ID => its unapproved addresses (notify mode)
	 * @param bool             $scheduled Went live at the time the connection scheduled it.
	 */
	public static function published( array $call, array $published, bool $scheduled = false ): void {
		$flagged = [] !== array_filter( $published );
		$to      = self::address( (array) $call['policy'], $flagged );
		if ( '' === $to ) {
			return;
		}
		$name  = self::connection_name( (string) $call['key'] );
		$lines = [
			$scheduled
				? sprintf( 'A post the AI connection "%1$s" scheduled went live on %2$s:', $name, self::site() )
				: sprintf( 'The AI connection "%1$s" published %2$s on %3$s:', $name, 1 === count( $published ) ? 'a post' : count( $published ) . ' posts', self::site() ),
			'',
		];
		foreach ( $published as $id => $unapproved ) {
			$lines = array_merge( $lines, self::post_lines( (int) $id, true ) );
			if ( [] !== $unapproved ) {
				$lines[] = '  It links to addresses this connection is not approved for:';
				$lines   = array_merge( $lines, self::address_lines( $unapproved ) );
			}
			$lines[] = '';
		}
		if ( $flagged ) {
			$lines[] = self::DEFANGED_NOTE;
			$lines[] = '';
			$lines[] = 'The link check of this connection only reports these. To approve a domain, or to keep such posts as drafts instead, see:';
		} else {
			$lines[] = 'This connection\'s permissions and emails:';
		}
		$lines[] = self::connection_url( (string) $call['key'] );
		$subject = $flagged
			? sprintf( '[%1$s] "%2$s" published a post with links that are not approved', self::site(), $name )
			: sprintf( '[%1$s] "%2$s" published %3$s', self::site(), $name, 1 === count( $published ) ? '"' . self::title( (int) array_key_first( $published ) ) . '"' : count( $published ) . ' posts' );
		self::queue( $to, $subject, $lines, 'published' );
	}

	/**
	 * Posts the link check kept as drafts.
	 *
	 * @param array<int,array> $held      post ID => its unapproved addresses
	 * @param bool             $scheduled Due to go live at the time the connection scheduled it.
	 */
	public static function held( array $call, array $held, bool $scheduled = false ): void {
		$to = self::address( (array) $call['policy'], true );
		if ( '' === $to ) {
			return;
		}
		$name  = self::connection_name( (string) $call['key'] );
		$lines = [
			$scheduled
				? sprintf( 'A post the AI connection "%1$s" scheduled was due to go live on %2$s. It was saved as a draft instead, because it links to addresses this connection is not approved for.', $name, self::site() )
				: sprintf( 'The AI connection "%1$s" tried to publish %2$s on %3$s. %4$s saved as %5$s instead, because %6$s to addresses this connection is not approved for.', $name, 1 === count( $held ) ? 'a post' : count( $held ) . ' posts', self::site(), 1 === count( $held ) ? 'It was' : 'They were', 1 === count( $held ) ? 'a draft' : 'drafts', 1 === count( $held ) ? 'it links' : 'they link' ),
			'',
		];
		foreach ( $held as $id => $unapproved ) {
			$lines   = array_merge( $lines, self::post_lines( (int) $id, false ) );
			$lines[] = '  Addresses that are not approved:';
			$lines   = array_merge( $lines, self::address_lines( $unapproved ) );
			$lines[] = '';
		}
		$lines[] = self::DEFANGED_NOTE;
		$lines[] = '';
		$lines[] = 'Check the addresses, then publish the draft yourself, or change it first. The connection cannot publish it while these links are in it.';
		$lines[] = '';
		$lines[] = 'To approve a domain for this connection:';
		$lines[] = self::connection_url( (string) $call['key'] );
		self::queue( $to, sprintf( '[%1$s] A post by "%2$s" was kept as a draft: links to review', self::site(), $name ), $lines, 'held' );
	}

	/**
	 * The first refusal of the day, for a connection with an address. A post kept as a
	 * draft has its own email, and a call told to wait was not refused.
	 *
	 * @param array $connection IATO_MCP_Connections::current()
	 */
	public static function refused( array $connection, string $tool, WP_Error $error ): void {
		$code   = (string) $error->get_error_code();
		$policy = $connection['policy'] ?? null;
		$key    = (string) ( $connection['key'] ?? '' );
		if ( 'connection_link_held' === $code || ! is_array( $policy ) || '' === $key ) {
			return;
		}
		$to = self::address( $policy, false );
		if ( '' === $to || ! IATO_MCP_Connection_Store::instance()->claim_refusal_mail( $key, (string) wp_date( 'Y-m-d' ) ) ) {
			return;
		}
		$data   = (array) $error->get_error_data();
		$name   = self::connection_name( $key );
		$target = (int) ( $data['target_id'] ?? 0 );
		$lines  = [
			sprintf( 'The AI connection "%1$s" made a call on %2$s that its permissions do not allow, and it was refused. Nothing was changed.', $name, self::site() ),
			'',
			'Tool: ' . ( in_array( $tool, IATO_MCP_Connection_Policy::known_tools(), true ) ? $tool : '(unknown)' ),
			'Refusal: ' . $code . ( '' !== (string) ( $data['reason'] ?? '' ) ? ' (' . sanitize_key( (string) $data['reason'] ) . ')' : '' ),
		];
		if ( $target > 0 ) {
			$lines[] = 'Post or media item: #' . $target;
		}
		$lines[] = '';
		$lines[] = 'This is the first refusal today. Later ones today are not emailed; the connection\'s page lists them all:';
		$lines[] = self::connection_url( $key );
		self::queue( $to, sprintf( '[%1$s] "%2$s" was refused a call', self::site(), $name ), $lines, 'refused' );
	}

	/**
	 * From the daily cleanup: warn once about each OAuth connection with an address that
	 * ends within the warning period. Sent at once: there is no response to wait for.
	 *
	 * @param array<string,array> $connections IATO_MCP_Connections_Admin::connections()
	 */
	public static function warn_ending( array $connections, int $now ): void {
		foreach ( $connections as $c ) {
			if ( 'oauth' !== $c['kind'] || null === $c['row'] || ! is_array( $c['policy'] ) || ! IATO_MCP_Connections_Admin::ends_soon( $c, $now ) ) {
				continue;
			}
			$to = self::address( $c['policy'], false );
			if ( '' === $to || ! IATO_MCP_Connection_Store::instance()->claim_end_warning( $c['key'], gmdate( 'Y-m-d H:i:s', $now ) ) ) {
				continue;
			}
			$lines = [
				sprintf( 'The AI connection "%1$s" on %2$s ends on %3$s, or sooner if it goes 30 days without being used.', $c['name'], self::site(), wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $c['ends'] ) ),
				'',
				'To keep it working, connect it again in the AI client before then and approve it on this site. The new connection starts with the preset you choose on the approval screen, keeps this connection\'s link check and email address, and cannot edit the posts this one created.',
				'',
				self::connection_url( $c['key'] ),
			];
			self::send( [ 'to' => $to, 'subject' => sprintf( '[%1$s] The AI connection "%2$s" ends soon', self::site(), $c['name'] ), 'body' => implode( "\n", $lines ), 'event' => 'ending' ] );
		}
	}

	// ── Sending ───────────────────────────────────────────────────────────

	/** @param string[] $lines */
	private static function queue( string $to, string $subject, array $lines, string $event ): void {
		self::$queue[] = [ 'to' => $to, 'subject' => $subject, 'body' => implode( "\n", $lines ), 'event' => $event ];
		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', [ self::class, 'send_queued' ], PHP_INT_MAX );
		}
	}

	/** shutdown, last: the response has gone out by now. */
	public static function send_queued(): void {
		$queue       = self::$queue;
		self::$queue = [];
		if ( [] === $queue ) {
			return;
		}
		if ( null === self::$mailer ) {
			if ( function_exists( 'fastcgi_finish_request' ) ) {
				fastcgi_finish_request();
			} elseif ( function_exists( 'litespeed_finish_request' ) ) {
				litespeed_finish_request();
			}
		}
		foreach ( $queue as $mail ) {
			self::send( $mail );
		}
	}

	/** @param array{to:string,subject:string,body:string,event:string} $mail */
	private static function send( array $mail ): bool {
		// One line, whatever a title held.
		$mail['subject'] = trim( (string) preg_replace( '/[\r\n\t]+/', ' ', $mail['subject'] ) );
		try {
			$sent = null !== self::$mailer ? (bool) call_user_func( self::$mailer, $mail ) : (bool) wp_mail( $mail['to'], $mail['subject'], $mail['body'] );
		} catch ( \Throwable $e ) {
			$sent = false;
		}
		$status = (array) get_option( self::STATUS_OPTION, [] );
		if ( $sent ) {
			$status['last_sent_at'] = gmdate( 'Y-m-d H:i:s' );
		} else {
			$status['failed']         = (int) ( $status['failed'] ?? 0 ) + 1;
			$status['last_failed_at'] = gmdate( 'Y-m-d H:i:s' );
			$status['last_failed']    = $mail['event'];
		}
		update_option( self::STATUS_OPTION, $status, false );
		return $sent;
	}

	/** The time of the last email that could not be sent, when no email has been sent since; else ''. */
	public static function last_failure(): string {
		$status = (array) get_option( self::STATUS_OPTION, [] );
		$failed = (string) ( $status['last_failed_at'] ?? '' );
		return '' !== $failed && $failed > (string) ( $status['last_sent_at'] ?? '' ) ? $failed : '';
	}

	/** For tests: send through this instead of wp_mail(), at once. */
	public static function set_mailer( ?callable $mailer ): void {
		self::$mailer = $mailer;
		self::$queue  = [];
		self::$hooked = false;
	}

	/** For tests: what is waiting for the end of the request. @return list<array> */
	public static function queued(): array {
		return self::$queue;
	}

	// ── Text ──────────────────────────────────────────────────────────────

	private static function site(): string {
		return wp_specialchars_decode( (string) get_option( 'blogname', '' ), ENT_QUOTES );
	}

	/** A connection's name as the Connections tab shows it. */
	private static function connection_name( string $key ): string {
		$name = IATO_MCP_Connections_Admin::connections()[ $key ]['name'] ?? '';
		return '' !== $name ? self::plain( $name ) : $key;
	}

	private static function connection_url( string $key ): string {
		return IATO_MCP_Connections_Admin::url( [ 'connection' => $key ] );
	}

	private static function title( int $id ): string {
		$title = self::plain( (string) get_the_title( $id ) );
		return '' !== $title ? $title : sprintf( '(no title, #%d)', $id );
	}

	/**
	 * Text an agent or an AI client chose (a title, a client's name), with what looks
	 * like a web address written so no mail program makes it a link: example[.]com.
	 */
	private static function plain( string $text ): string {
		// Decoded first, so markup written as entities is taken out too.
		$text = trim( wp_strip_all_tags( wp_specialchars_decode( $text, ENT_QUOTES ) ) );
		$text = str_replace( '://', '[:]//', $text );
		return (string) preg_replace( '/(?<=[\p{L}\p{N}])\.(?=[\p{L}\p{N}\-]*\p{L})/u', '[.]', $text );
	}

	/** @return string[] */
	private static function post_lines( int $id, bool $live ): array {
		$lines = [ '  ' . self::title( $id ) ];
		if ( $live ) {
			$url = get_permalink( $id );
			if ( is_string( $url ) && '' !== $url ) {
				$lines[] = '  ' . $url;
			}
		}
		$lines[] = '  Edit: ' . admin_url( 'post.php?post=' . $id . '&action=edit' );
		return $lines;
	}

	/**
	 * Written so no mail program makes it a link: evil[.]example, https[:]//. The
	 * approved domains field reads it back as written.
	 */
	public static function defanged( string $address ): string {
		return str_replace( [ '://', '.' ], [ '[:]//', '[.]' ], $address );
	}

	/** @return string[] */
	private static function address_lines( array $addresses ): array {
		$lines = [];
		foreach ( array_slice( $addresses, 0, self::MAX_LISTED ) as $a ) {
			$lines[] = '    ' . ( '' !== $a['host'] ? self::defanged( $a['host'] ) . '  ' : '' ) . self::defanged( (string) $a['address'] );
		}
		if ( count( $addresses ) > self::MAX_LISTED ) {
			$lines[] = sprintf( '    and %d more', count( $addresses ) - self::MAX_LISTED );
		}
		return $lines;
	}
}
