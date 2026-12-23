<?php
/**
 * Diagnostics — MCP server status and recent call log.
 *
 * Rendered as a tab ("Diagnostics") on the main Settings > IATO MCP page
 * via IATO_MCP_Diagnostics::render(). This class no longer registers a
 * menu of its own — the settings page loads its CSS and calls render()
 * when ?tab=diagnostics is active.
 *
 * @package IATO_MCP
 */

defined( 'ABSPATH' ) || exit;

class IATO_MCP_Diagnostics {

	/**
	 * Boot hooks — just the clear-log handler. Menu + enqueue are owned by the settings page.
	 */
	public static function init(): void {
		add_action( 'admin_post_iato_mcp_diag_clear_log', [ self::class, 'handle_clear_log' ] );
		add_action( 'admin_post_iato_mcp_diag_clear_media_log', [ self::class, 'handle_clear_media_log' ] );
		add_action( 'admin_post_iato_mcp_diag_repair_tables', [ self::class, 'handle_repair_tables' ] );
		add_action( 'admin_notices', [ self::class, 'table_health_notice' ] );
	}

	/**
	 * Inline styles — called from the settings page enqueue block when the
	 * Diagnostics tab is active.
	 *
	 * @return string
	 */
	public static function get_inline_styles(): string {
		return <<<'CSS'
.iato-diag .section { background: #fff; border: 1px solid #dcdcde; border-radius: 4px; padding: 16px 20px; margin-bottom: 16px; }
.iato-diag .section h2 { margin-top: 0; font-size: 15px; }
.iato-diag table.diag-kv { width: 100%; border-collapse: collapse; font-size: 13px; }
.iato-diag table.diag-kv td { padding: 6px 8px; border-bottom: 1px solid #f3f4f6; vertical-align: top; }
.iato-diag table.diag-kv td:first-child { font-weight: 600; color: #374151; width: 200px; }
.iato-diag table.diag-kv td code { background: #f3f4f6; padding: 1px 6px; border-radius: 4px; font-size: 12px; }
.iato-diag table.diag-list { width: 100%; border-collapse: collapse; font-size: 12px; }
.iato-diag table.diag-list th { text-align: left; padding: 6px 8px; background: #f9fafb; border-bottom: 2px solid #e5e7eb; font-weight: 600; color: #374151; }
.iato-diag table.diag-list td { padding: 6px 8px; border-bottom: 1px solid #f3f4f6; vertical-align: top; }
.iato-diag .empty { color: #6b7280; font-style: italic; padding: 16px; background: #f9fafb; border-radius: 4px; }
.iato-diag .badge { display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 600; text-transform: uppercase; }
.iato-diag .badge.success { background: #d1fae5; color: #065f46; }
.iato-diag .badge.error { background: #fee2e2; color: #991b1b; }
.iato-diag .badge.unauthorized { background: #fef3c7; color: #92400e; }
.iato-diag .badge.rejected { background: #fee2e2; color: #991b1b; }
.iato-diag .badge.deferred { background: #dbeafe; color: #1e40af; }
.iato-diag .badge.dry_run { background: #f3f4f6; color: #374151; }
.iato-diag details.phase-trace { margin-top: 4px; }
.iato-diag details.phase-trace summary { cursor: pointer; color: #2563eb; font-size: 12px; user-select: none; }
.iato-diag details.phase-trace table { margin-top: 8px; width: 100%; font-size: 11px; border-collapse: collapse; }
.iato-diag details.phase-trace td { padding: 4px 8px; border-bottom: 1px solid #f3f4f6; vertical-align: top; }
.iato-diag details.phase-trace td.phase-name { font-weight: 600; color: #374151; width: 220px; }
.iato-diag details.phase-trace td.phase-elapsed { width: 80px; color: #6b7280; font-variant-numeric: tabular-nums; }
.iato-diag details.phase-trace td.phase-extras { color: #6b7280; font-family: JetBrains Mono, monospace; word-break: break-all; }
CSS;
	}

	/**
	 * Render the diagnostics content. Called by the settings page when
	 * ?tab=diagnostics is active — the wrapping .wrap and <h1> come from
	 * the settings page's render_page(), so we only emit the body here.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'iato-mcp' ) );
		}

		$mcp_url   = rest_url( 'iato-mcp/v1/message' );
		$api_key   = sanitize_text_field( get_option( 'iato_mcp_api_key', '' ) );
		$api_valid = (bool) get_option( 'iato_mcp_api_key_valid', false );
		?>
		<div class="iato-diag">
			<div class="section">
				<h2><?php esc_html_e( 'Server status', 'iato-mcp' ); ?></h2>
				<table class="diag-kv">
					<tr>
						<td><?php esc_html_e( 'MCP endpoint', 'iato-mcp' ); ?></td>
						<td><code><?php echo esc_html( $mcp_url ); ?></code></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Plugin version', 'iato-mcp' ); ?></td>
						<td><code><?php echo esc_html( IATO_MCP_VERSION ); ?></code></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'MCP key owner', 'iato-mcp' ); ?></td>
						<td>
							<?php
							$owner_id = IATO_MCP_Auth::key_owner_id();
							$owner    = $owner_id > 0 ? get_user_by( 'id', $owner_id ) : null;
							if ( 0 === $owner_id ) :
								?>
								<span class="badge"><?php esc_html_e( 'Unassigned (legacy mode: requests run as user 0)', 'iato-mcp' ); ?></span>
							<?php elseif ( ! $owner || ! $owner->exists() ) : ?>
								<span class="badge error"><?php printf( /* translators: %d: user ID */ esc_html__( 'User ID %d missing; key rejected', 'iato-mcp' ), (int) $owner_id ); ?></span>
							<?php elseif ( ! user_can( $owner, IATO_MCP_Auth::OWNER_CAP ) ) : ?>
								<span class="badge error"><?php echo esc_html( $owner->user_login ); ?> <?php esc_html_e( '(demoted; key rejected)', 'iato-mcp' ); ?></span>
							<?php else : ?>
								<span class="badge success"><?php echo esc_html( $owner->user_login ); ?> (ID <?php echo (int) $owner->ID; ?>)</span>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'OAuth connections', 'iato-mcp' ); ?></td>
						<td>
							<?php
							$oauth_store = IATO_MCP_OAuth_Store::instance();
							$oauth_live  = $oauth_store->count_active_grants( gmdate( 'Y-m-d H:i:s' ) );
							$oauth_pend  = $oauth_store->count_pending_clients();
							printf(
								/* translators: 1: live connections, 2: registered clients that never completed an authorization */
								esc_html__( '%1$d connected, %2$d registered but never approved', 'iato-mcp' ),
								(int) $oauth_live,
								(int) $oauth_pend
							);
							?>
							&nbsp;<a href="<?php echo esc_url( admin_url( 'options-general.php?page=iato-mcp#iato-oauth-clients' ) ); ?>"><?php esc_html_e( 'Manage', 'iato-mcp' ); ?></a>
							<?php if ( get_option( 'iato_mcp_oauth_legacy_key', false ) ) : ?>
								<br><span class="badge unauthorized"><?php esc_html_e( 'pre-1.13.0 OAuth connections hold the site key', 'iato-mcp' ); ?></span>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Receipt cleanup', 'iato-mcp' ); ?></td>
						<td><?php echo esc_html( self::describe_retention() ); ?></td>
					</tr>
					<?php self::render_table_health(); ?>
					<tr>
						<td><?php esc_html_e( 'IATO API key', 'iato-mcp' ); ?></td>
						<td>
							<?php if ( '' === $api_key ) : ?>
								<span class="badge"><?php esc_html_e( 'Not configured', 'iato-mcp' ); ?></span>
								<?php esc_html_e( '(optional — required only for bridge read tools)', 'iato-mcp' ); ?>
							<?php elseif ( $api_valid ) : ?>
								<span class="badge success"><?php esc_html_e( 'Valid', 'iato-mcp' ); ?></span>
							<?php else : ?>
								<span class="badge error"><?php esc_html_e( 'Not validated', 'iato-mcp' ); ?></span>
							<?php endif; ?>
						</td>
					</tr>
				</table>
			</div>

			<?php self::render_call_log(); ?>
			<?php self::render_media_phase_log(); ?>
		</div>
		<?php
	}

	/**
	 * Table health and undo records that could not be saved (1.16.0), with a
	 * button that checks the tables again and starts the count over.
	 */
	private static function render_table_health(): void {
		$health   = IATO_MCP_Schema::health();
		$failures = IATO_MCP_Change_Receipt::failures();
		?>
		<tr>
			<td><?php esc_html_e( 'Database tables', 'iato-mcp' ); ?></td>
			<td>
				<?php if ( null === $health ) : ?>
					<span class="badge success"><?php esc_html_e( 'OK', 'iato-mcp' ); ?></span>
				<?php else : ?>
					<span class="badge error"><?php esc_html_e( 'Problem', 'iato-mcp' ); ?></span>
					<?php echo esc_html( self::describe_table_problems( $health['problems'] ?? [] ) ); ?>
					<?php if ( ! empty( $health['error'] ) ) : ?>
						<br><?php esc_html_e( 'Database message:', 'iato-mcp' ); ?> <code><?php echo esc_html( (string) $health['error'] ); ?></code>
					<?php endif; ?>
					<br>
					<?php
					printf(
						/* translators: 1: number of attempts, 2: date and time of the last attempt */
						esc_html__( 'Tried %1$d times, last on %2$s. Tried again automatically every hour.', 'iato-mcp' ),
						(int) ( $health['attempts'] ?? 1 ),
						esc_html( wp_date( 'Y-m-d H:i', (int) ( $health['checked_at'] ?? 0 ) ) )
					);
					?>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<td><?php esc_html_e( 'Undo records', 'iato-mcp' ); ?></td>
			<td>
				<?php if ( empty( $failures['count'] ) ) : ?>
					<span class="badge success"><?php esc_html_e( 'All saved', 'iato-mcp' ); ?></span>
				<?php else : ?>
					<span class="badge error">
						<?php
						printf(
							/* translators: %d: number of undo records */
							esc_html__( '%d could not be saved in full', 'iato-mcp' ),
							(int) $failures['count']
						);
						?>
					</span>
					<?php
					printf(
						/* translators: 1: what was being recorded, 2: date and time */
						esc_html__( 'Last: %1$s, on %2$s.', 'iato-mcp' ),
						esc_html( (string) ( $failures['last_what'] ?? '' ) ),
						esc_html( wp_date( 'Y-m-d H:i', (int) ( $failures['last_at'] ?? 0 ) ) )
					);
					?>
					<?php if ( ! empty( $failures['last_error'] ) ) : ?>
						<br><?php esc_html_e( 'Database message:', 'iato-mcp' ); ?> <code><?php echo esc_html( (string) $failures['last_error'] ); ?></code>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( null !== $health || ! empty( $failures['count'] ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px;">
						<input type="hidden" name="action" value="iato_mcp_diag_repair_tables">
						<?php wp_nonce_field( 'iato_mcp_diag_repair_tables' ); ?>
						<button type="submit" class="button"><?php esc_html_e( 'Check the tables again', 'iato-mcp' ); ?></button>
					</form>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/** One line per table: what is missing or the wrong type. */
	private static function describe_table_problems( array $problems ): string {
		$lines = [];
		foreach ( $problems as $table => $problem ) {
			if ( ! empty( $problem['table_missing'] ) ) {
				$lines[] = sprintf( '%s: table missing.', $table );
				continue;
			}
			$parts = [];
			if ( ! empty( $problem['missing'] ) ) {
				$parts[] = 'missing ' . implode( ', ', (array) $problem['missing'] );
			}
			foreach ( (array) ( $problem['wrong_type'] ?? [] ) as $column => $type ) {
				$parts[] = sprintf( '%s is %s', $column, $type );
			}
			$lines[] = $table . ': ' . implode( '; ', $parts ) . '.';
		}
		return implode( ' ', $lines );
	}

	/** On the plugin's own pages only: changes may have no undo record. */
	public static function table_health_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'iato-mcp' ) ) {
			return;
		}
		if ( null === IATO_MCP_Schema::health() && empty( IATO_MCP_Change_Receipt::failures()['count'] ) ) {
			return;
		}
		IATO_MCP_Review_Request::another_notice();
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'IATO MCP:', 'iato-mcp' ); ?></strong>
				<?php esc_html_e( 'some changes may not have a full undo record, because of a problem saving to the plugin\'s database tables.', 'iato-mcp' ); ?>
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=iato-mcp&tab=diagnostics' ) ); ?>"><?php esc_html_e( 'See Diagnostics', 'iato-mcp' ); ?></a>
			</p>
		</div>
		<?php
	}

	/** Check the tables again and start the count of unsaved undo records over. */
	public static function handle_repair_tables(): void {
		check_admin_referer( 'iato_mcp_diag_repair_tables' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'iato-mcp' ) );
		}
		IATO_MCP_Schema::repair();
		IATO_MCP_Change_Receipt::clear_failures();
		wp_safe_redirect( admin_url( 'options-general.php?page=iato-mcp&tab=diagnostics' ) );
		exit;
	}

	/**
	 * Render the recent create_media phase traces. Each row is one upload;
	 * the phase trace is collapsed into a native <details> element so admins
	 * can drill in without leaving the page (no JS required).
	 */
	private static function render_media_phase_log(): void {
		if ( ! class_exists( 'IATO_MCP_Media_Phase_Log' ) ) {
			return;
		}
		$rows = IATO_MCP_Media_Phase_Log::get_recent( 50 );
		?>
		<div class="section">
			<h2><?php esc_html_e( 'Recent media uploads', 'iato-mcp' ); ?></h2>
			<p style="color:#6b7280;font-size:13px">
				<?php esc_html_e( 'Last 100 create_media calls with per-phase timings. Use this to triage upload failures (oversized images, MIME mismatches, gateway timeouts) without enabling WP_DEBUG_LOG. Expand a row to see the phase trace.', 'iato-mcp' ); ?>
			</p>

			<?php if ( empty( $rows ) ) : ?>
				<div class="empty">
					<?php esc_html_e( 'No create_media calls recorded yet. Once an AI client uploads media, attempts will appear here — including rejections.', 'iato-mcp' ); ?>
				</div>
			<?php else : ?>
				<table class="diag-list">
					<thead>
						<tr>
							<th><?php esc_html_e( 'When', 'iato-mcp' ); ?></th>
							<th><?php esc_html_e( 'req_id', 'iato-mcp' ); ?></th>
							<th><?php esc_html_e( 'File', 'iato-mcp' ); ?></th>
							<th><?php esc_html_e( 'Outcome', 'iato-mcp' ); ?></th>
							<th><?php esc_html_e( 'Last phase', 'iato-mcp' ); ?></th>
							<th><?php esc_html_e( 'Total', 'iato-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $r ) :
							$req_id    = (string) ( $r['req_id'] ?? '' );
							$filename  = (string) ( $r['filename'] ?? '' );
							$outcome   = (string) ( $r['outcome'] ?? 'unknown' );
							$total_ms  = (int) ( $r['total_ms'] ?? 0 );
							$err_code  = (string) ( $r['error_code'] ?? '' );
							$created   = (string) ( $r['created_at'] ?? '' );
							$updated   = (string) ( $r['updated_at'] ?? '' );
							$mime      = (string) ( $r['mime_type'] ?? '' );
							$width     = (int) ( $r['width'] ?? 0 );
							$height    = (int) ( $r['height'] ?? 0 );
							$bytes     = (int) ( $r['bytes'] ?? 0 );
							$attach_id = (int) ( $r['attachment_id'] ?? 0 );

							$phases = json_decode( (string) ( $r['phases'] ?? '[]' ), true );
							if ( ! is_array( $phases ) ) {
								$phases = [];
							}
							$last_phase = '';
							if ( ! empty( $phases ) ) {
								$last = end( $phases );
								$last_phase = is_array( $last ) ? (string) ( $last['p'] ?? '' ) : '';
							}
							?>
							<tr>
								<td>
									<?php echo esc_html( $created ); ?>
									<?php if ( $updated !== $created && $updated !== '' ) : ?>
										<div style="color:#9ca3af;font-size:10px"><?php echo esc_html( sprintf( /* translators: %s: timestamp */ __( 'updated %s', 'iato-mcp' ), $updated ) ); ?></div>
									<?php endif; ?>
								</td>
								<td><code style="font-size:11px"><?php echo esc_html( $req_id ); ?></code></td>
								<td>
									<?php echo $filename !== '' ? '<code style="font-size:11px">' . esc_html( $filename ) . '</code>' : '<span style="color:#9ca3af">—</span>'; ?>
									<?php if ( $attach_id > 0 ) : ?>
										<div style="color:#9ca3af;font-size:10px"><?php echo esc_html( sprintf( /* translators: %d: attachment id */ __( 'attachment #%d', 'iato-mcp' ), $attach_id ) ); ?></div>
									<?php endif; ?>
									<?php if ( $mime !== '' || $width > 0 || $bytes > 0 ) : ?>
										<div style="color:#9ca3af;font-size:10px">
											<?php
											$dim_parts = [];
											if ( $mime !== '' ) {
												$dim_parts[] = $mime;
											}
											if ( $width > 0 && $height > 0 ) {
												$dim_parts[] = $width . '×' . $height;
											}
											if ( $bytes > 0 ) {
												$dim_parts[] = size_format( $bytes );
											}
											echo esc_html( implode( ' · ', $dim_parts ) );
											?>
										</div>
									<?php endif; ?>
								</td>
								<td>
									<span class="badge <?php echo esc_attr( $outcome ); ?>">
										<?php echo esc_html( $outcome ); ?>
									</span>
									<?php if ( $err_code !== '' ) : ?>
										<div style="margin-top:4px"><code style="color:#991b1b;font-size:11px"><?php echo esc_html( $err_code ); ?></code></div>
									<?php endif; ?>
								</td>
								<td><code style="font-size:11px"><?php echo esc_html( $last_phase ); ?></code></td>
								<td><?php echo esc_html( $total_ms . ' ms' ); ?></td>
							</tr>
							<?php if ( ! empty( $phases ) ) : ?>
								<tr>
									<td colspan="6" style="padding:0 8px 8px;">
										<details class="phase-trace">
											<summary><?php echo esc_html( sprintf( /* translators: %d: number of phases */ _n( '%d phase', '%d phases', count( $phases ), 'iato-mcp' ), count( $phases ) ) ); ?></summary>
											<table>
												<?php foreach ( $phases as $phase ) :
													$pn   = (string) ( $phase['p'] ?? '' );
													$pe   = isset( $phase['e'] ) ? (float) $phase['e'] : 0.0;
													$px   = isset( $phase['x'] ) && is_array( $phase['x'] ) ? $phase['x'] : [];
													$extras_str = '';
													if ( ! empty( $px ) ) {
														$kv = [];
														foreach ( $px as $k => $v ) {
															$kv[] = $k . '=' . ( is_scalar( $v ) ? (string) $v : wp_json_encode( $v ) );
														}
														$extras_str = implode( ' ', $kv );
													}
													?>
													<tr>
														<td class="phase-name"><?php echo esc_html( $pn ); ?></td>
														<td class="phase-elapsed"><?php echo esc_html( sprintf( '%.3fs', $pe ) ); ?></td>
														<td class="phase-extras"><?php echo esc_html( $extras_str ); ?></td>
													</tr>
												<?php endforeach; ?>
											</table>
										</details>
									</td>
								</tr>
							<?php endif; ?>
						<?php endforeach; ?>
					</tbody>
				</table>

				<p style="margin-top:12px">
					<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=iato_mcp_diag_clear_media_log' ), 'iato_mcp_diag_clear_media_log' ) ); ?>" class="button" onclick="return confirm('Clear all recorded media upload traces?');">
						<?php esc_html_e( 'Clear media log', 'iato-mcp' ); ?>
					</a>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Handler: clear the media phase log table. Returns to the Diagnostics tab.
	 */
	public static function handle_clear_media_log(): void {
		check_admin_referer( 'iato_mcp_diag_clear_media_log' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'iato-mcp' ) );
		}
		if ( class_exists( 'IATO_MCP_Media_Phase_Log' ) ) {
			IATO_MCP_Media_Phase_Log::purge();
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=iato-mcp&tab=diagnostics' ) );
		exit;
	}

	/**
	 * Render the recent MCP call log section.
	 */
	private static function render_call_log(): void {
		$rows = self::fetch_recent_calls( 50 );
		?>
		<div class="section">
			<h2><?php esc_html_e( 'Recent MCP calls', 'iato-mcp' ); ?></h2>
			<p style="color:#6b7280;font-size:13px">
				<?php esc_html_e( 'Last 50 JSON-RPC requests handled by the MCP endpoint. Useful for debugging Claude Desktop connection and tool calls.', 'iato-mcp' ); ?>
				<?php esc_html_e( 'The oauth rows are the steps of an AI client signing in (registration, the consent screen, the token exchange), and an auth row with no_credentials is a client reaching the address before it has signed in. When a client cannot connect, the last step listed is the one that failed, or the step after it never reached this site.', 'iato-mcp' ); ?>
			</p>

			<?php if ( empty( $rows ) ) : ?>
				<div class="empty">
					<?php esc_html_e( 'No MCP calls recorded yet. Once an AI client connects and invokes tools, they will appear here.', 'iato-mcp' ); ?>
				</div>
			<?php else : ?>
				<table class="diag-list">
					<thead>
						<tr>
							<th><?php esc_html_e( 'When', 'iato-mcp' ); ?></th>
							<th><?php esc_html_e( 'Method', 'iato-mcp' ); ?></th>
							<th><?php esc_html_e( 'Tool', 'iato-mcp' ); ?></th>
							<th><?php esc_html_e( 'Who', 'iato-mcp' ); ?></th>
							<th><?php esc_html_e( 'Status', 'iato-mcp' ); ?></th>
							<th><?php esc_html_e( 'Duration', 'iato-mcp' ); ?></th>
							<th><?php esc_html_e( 'Error', 'iato-mcp' ); ?></th>
							<th><?php esc_html_e( 'Details', 'iato-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $r ) :
							$status   = (string) ( $r['response_status'] ?? '' );
							$tool     = (string) ( $r['tool_name'] ?? '' );
							$method   = (string) ( $r['rpc_method'] ?? '' );
							$duration = (int) ( $r['duration_ms'] ?? 0 );
							$err_code = (string) ( $r['error_code'] ?? '' );
							$err_msg  = (string) ( $r['error_message'] ?? '' );
							$created  = (string) ( $r['created_at'] ?? '' );
							$who      = self::describe_caller( $r );
							?>
							<tr>
								<td><?php echo esc_html( $created ); ?></td>
								<td><code><?php echo esc_html( $method ); ?></code></td>
								<td><?php echo $tool !== '' ? '<code>' . esc_html( $tool ) . '</code>' : '<span style="color:#9ca3af">—</span>'; ?></td>
								<td><?php echo '' !== $who ? esc_html( $who ) : '<span style="color:#9ca3af">—</span>'; ?></td>
								<td>
									<span class="badge <?php echo esc_attr( $status ); ?>">
										<?php echo esc_html( $status ?: 'unknown' ); ?>
									</span>
								</td>
								<td><?php echo esc_html( $duration . ' ms' ); ?></td>
								<td style="color:#991b1b">
									<?php if ( $err_code !== '' || $err_msg !== '' ) : ?>
										<code><?php echo esc_html( $err_code ); ?></code> <?php echo esc_html( $err_msg ); ?>
									<?php endif; ?>
								</td>
								<td style="font-size:12px;color:#4b5563"><?php echo esc_html( self::describe_details( $r ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<p style="margin-top:12px">
					<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=iato_mcp_diag_clear_log' ), 'iato_mcp_diag_clear_log' ) ); ?>" class="button" onclick="return confirm('Clear all MCP call log entries?');">
						<?php esc_html_e( 'Clear log', 'iato-mcp' ); ?>
					</a>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/** One line on the receipt retention job: period, last run, next run. */
	private static function describe_retention(): string {
		if ( ! class_exists( 'IATO_MCP_Receipt_Retention' ) ) {
			return '';
		}
		$days  = IATO_MCP_Receipt_Retention::days();
		$parts = [ $days > 0
			/* translators: %d: number of days */
			? sprintf( __( 'Elementor page copies in change receipts are cleared after %d days.', 'iato-mcp' ), $days )
			: __( 'Disabled: Elementor page copies are kept.', 'iato-mcp' ) ];
		$last = IATO_MCP_Receipt_Retention::last_run();
		if ( null !== $last ) {
			/* translators: 1: UTC date and time, 2: number of receipts */
			$parts[] = sprintf( __( 'Last run %1$s UTC, %2$d cleared.', 'iato-mcp' ), $last['at'], (int) $last['pruned'] );
		}
		$next = wp_next_scheduled( IATO_MCP_Receipt_Retention::HOOK );
		$parts[] = false === $next
			? __( 'Not scheduled yet.', 'iato-mcp' )
			/* translators: %s: UTC date and time */
			: sprintf( __( 'Next run %s UTC.', 'iato-mcp' ), gmdate( 'Y-m-d H:i', (int) $next ) );
		return implode( ' ', $parts );
	}

	/**
	 * "user · credential · client" for a call log row (1.13.0 columns; rows
	 * logged before then show the user only).
	 */
	private static function describe_caller( array $row ): string {
		$user_id = (int) ( $row['auth_user_id'] ?? 0 );
		$kind    = (string) ( $row['credential_kind'] ?? '' );
		$client  = (string) ( $row['client_id'] ?? '' );
		$parts   = [];
		if ( $user_id > 0 ) {
			$user    = get_userdata( $user_id );
			$parts[] = $user ? $user->user_login : '#' . $user_id;
		} elseif ( 'site_key' === $kind ) {
			$parts[] = __( 'no user', 'iato-mcp' );
		}
		$labels = [
			'site_key'             => __( 'site key', 'iato-mcp' ),
			'oauth'                => __( 'OAuth', 'iato-mcp' ),
			'application_password' => __( 'Application Password', 'iato-mcp' ),
		];
		if ( '' !== $kind ) {
			$parts[] = $labels[ $kind ] ?? $kind;
		}
		if ( '' !== $client ) {
			$name    = class_exists( 'IATO_MCP_Change_Receipt' ) ? IATO_MCP_Change_Receipt::client_name( $client ) : null;
			$parts[] = null !== $name ? $name : $client;
		}
		return implode( ' · ', $parts );
	}

	/**
	 * For sign-in rows (oauth, auth, 1.23.0): the address, the limit or grant involved and
	 * where the request came from. Other rows show nothing here: their arguments can hold
	 * post content.
	 */
	public static function describe_details( array $row ): string {
		$method = (string) ( $row['rpc_method'] ?? '' );
		if ( 'oauth' !== $method && 'auth' !== $method ) {
			return '';
		}
		$args   = json_decode( (string) ( $row['request_args'] ?? '' ), true );
		$args   = is_array( $args ) ? $args : [];
		$labels = [
			'address'        => __( 'address', 'iato-mcp' ),
			'token_address'  => __( 'token is for', 'iato-mcp' ),
			'client_name'    => __( 'client', 'iato-mcp' ),
			'grant_type'     => __( 'grant type', 'iato-mcp' ),
			'preset'         => __( 'preset', 'iato-mcp' ),
			'reason'         => __( 'reason', 'iato-mcp' ),
			'limit'          => __( 'limit reached', 'iato-mcp' ),
			'retry_after'    => __( 'seconds left', 'iato-mcp' ),
			'redirect_hosts' => __( 'returns to', 'iato-mcp' ),
			'authorization'  => __( 'credentials sent', 'iato-mcp' ),
		];
		$parts = [];
		foreach ( $labels as $key => $label ) {
			if ( isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) && '' !== (string) $args[ $key ] ) {
				$parts[] = $label . ': ' . $args[ $key ];
			}
		}
		$ip = trim( (string) ( $row['ip_address'] ?? '' ) );
		$ua = trim( (string) ( $row['user_agent'] ?? '' ) );
		if ( '' !== $ip || '' !== $ua ) {
			/* translators: 1: IP address, 2: user agent */
			$parts[] = sprintf( __( 'from %1$s %2$s', 'iato-mcp' ), $ip, '' !== $ua ? '(' . mb_substr( $ua, 0, 80 ) . ')' : '' );
		}
		return trim( implode( ' · ', $parts ) );
	}

	/**
	 * Fetch recent call log rows.
	 *
	 * @param int $limit
	 * @return array<int, array<string, mixed>>
	 */
	private static function fetch_recent_calls( int $limit = 50 ): array {
		if ( ! class_exists( 'IATO_MCP_Call_Log' ) ) {
			return [];
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read; diagnostics log isn't cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i ORDER BY created_at DESC LIMIT %d',
				IATO_MCP_Call_Log::table_name(),
				$limit
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Handler: clear the call log table. Returns to the Diagnostics tab.
	 */
	public static function handle_clear_log(): void {
		check_admin_referer( 'iato_mcp_diag_clear_log' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'iato-mcp' ) );
		}
		if ( class_exists( 'IATO_MCP_Call_Log' ) ) {
			IATO_MCP_Call_Log::purge();
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=iato-mcp&tab=diagnostics' ) );
		exit;
	}
}
