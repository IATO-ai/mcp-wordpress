<?php
/**
 * Connection storage (1.23.0): one policy row per AI connection, which connection
 * created which post or media item, and the calls a policy refused.
 *
 *   {prefix}iato_mcp_connections         one row per connection: its policy, pause
 *                                        state, today's publish count and the marker
 *                                        that lets one write run at a time
 *   {prefix}iato_mcp_connection_objects  who created an item, and since when it is
 *                                        locked. A table rather than post meta: no
 *                                        meta tool, duplicate-post plugin or import
 *                                        can write or copy it
 *   {prefix}iato_mcp_refusals            refused calls, without their arguments
 *
 * Every $wpdb call is here and none of the decisions. The rules are in
 * IATO_MCP_Connection_Policy; tests put an in-memory subclass in with
 * set_instance(). Timestamps are UTC "Y-m-d H:i:s" strings made in PHP, as in
 * IATO_MCP_OAuth_Store.
 *
 * @package IATO_MCP
 */

defined( 'ABSPATH' ) || exit;

class IATO_MCP_Connection_Store {

	private static ?IATO_MCP_Connection_Store $instance = null;

	/**
	 * The last find() or application_passwords() failed in the database, so an empty
	 * answer does not mean there is nothing. Whoever acts on an empty one has to ask.
	 */
	protected bool $read_failed = false;

	public static function instance(): IATO_MCP_Connection_Store {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** Test seam: install a fake store (null restores the real one). */
	public static function set_instance( ?IATO_MCP_Connection_Store $store ): void {
		self::$instance = $store;
	}

	public static function connections_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'iato_mcp_connections';
	}

	public static function objects_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'iato_mcp_connection_objects';
	}

	public static function refusals_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'iato_mcp_refusals';
	}

	/** Create or update the tables. Idempotent (dbDelta). */
	public static function create_tables(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( self::schema_sql() as $sql ) {
			dbDelta( $sql );
		}
	}

	/**
	 * The tables' definitions, for dbDelta and IATO_MCP_Schema::table_problems().
	 *
	 * @return array<string,string> table name => CREATE TABLE statement
	 */
	public static function schema_sql(): array {
		global $wpdb;

		$connections = self::connections_table();
		$objects     = self::objects_table();
		$refusals    = self::refusals_table();
		$charset     = $wpdb->get_charset_collate();

		return [
			$connections => "CREATE TABLE {$connections} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			connection_key VARCHAR(64) NOT NULL,
			kind VARCHAR(30) NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			policy LONGTEXT DEFAULT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME DEFAULT NULL,
			updated_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			paused_at DATETIME DEFAULT NULL,
			paused_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			last_used_at DATETIME DEFAULT NULL,
			ended_at DATETIME DEFAULT NULL,
			publish_day CHAR(10) DEFAULT NULL,
			publish_count INT UNSIGNED NOT NULL DEFAULT 0,
			busy_until DATETIME DEFAULT NULL,
			busy_token CHAR(32) DEFAULT NULL,
			refusal_mailed_day CHAR(10) DEFAULT NULL,
			end_warned_at DATETIME DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY connection_key (connection_key),
			KEY ended_at (ended_at)
		) {$charset};",
			$objects     => "CREATE TABLE {$objects} (
			object_id BIGINT UNSIGNED NOT NULL,
			connection_key VARCHAR(64) NOT NULL,
			object_type VARCHAR(20) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			locked_at DATETIME DEFAULT NULL,
			PRIMARY KEY  (object_id),
			KEY connection_key (connection_key)
		) {$charset};",
			$refusals    => "CREATE TABLE {$refusals} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL,
			connection_key VARCHAR(64) NOT NULL DEFAULT '',
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			tool_name VARCHAR(64) NOT NULL DEFAULT '',
			target_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			code VARCHAR(50) NOT NULL,
			reason VARCHAR(50) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY connection_key (connection_key, id),
			KEY created_at (created_at)
		) {$charset};",
		];
	}

	public function read_failed(): bool {
		return $this->read_failed;
	}

	// ── Connections ───────────────────────────────────────────────────────

	/**
	 * Add a connection.
	 *
	 * @param array{connection_key:string,kind:string,user_id:int,policy:string,created_at:string,updated_by?:int} $row
	 * @param bool $or_ignore Leave a row that is already there alone, for seeding.
	 * @return bool Whether this call added it.
	 */
	public function insert( array $row, bool $or_ignore = false ): bool {
		global $wpdb;
		$sql = $or_ignore ? 'INSERT IGNORE INTO' : 'INSERT INTO';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $sql is one of the two literals above.
		$n = $wpdb->query( $wpdb->prepare( "{$sql} %i (connection_key, kind, user_id, policy, created_at, updated_by) VALUES (%s, %s, %d, %s, %s, %d)", self::connections_table(), $row['connection_key'], $row['kind'], (int) $row['user_id'], $row['policy'], $row['created_at'], (int) ( $row['updated_by'] ?? 0 ) ) );
		return is_int( $n ) && $n > 0;
	}

	/** @return array<string,mixed>|null */
	public function find( string $connection_key ): ?array {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A policy has to be read as it is now.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE connection_key = %s', self::connections_table(), $connection_key ), ARRAY_A );
		$wpdb->suppress_errors( $suppress );
		$this->read_failed = null === $row && '' !== (string) $wpdb->last_error;
		// The column's collation ignores case; a key is one exact string.
		if ( ! is_array( $row ) || (string) $row['connection_key'] !== $connection_key ) {
			return null;
		}
		return self::typed( $row );
	}

	/** @return array<int,array<string,mixed>> Newest first. */
	public function all( bool $with_ended = false ): array {
		global $wpdb;
		$where = $with_ended ? '' : 'WHERE ended_at IS NULL';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is one of the two literals above.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i {$where} ORDER BY created_at DESC, id DESC", self::connections_table() ), ARRAY_A );
		return array_map( [ self::class, 'typed' ], is_array( $rows ) ? $rows : [] );
	}

	private static function typed( array $row ): array {
		foreach ( [ 'id', 'user_id', 'updated_by', 'paused_by', 'publish_count' ] as $column ) {
			$row[ $column ] = (int) ( $row[ $column ] ?? 0 );
		}
		return $row;
	}

	public function update_policy( string $connection_key, string $policy, int $by, string $at ): bool {
		return false !== $this->update( $connection_key, [ 'policy' => $policy, 'updated_at' => $at, 'updated_by' => $by ] );
	}

	/** Pause with a time, resume with null. */
	public function set_paused( string $connection_key, ?string $at, int $by ): bool {
		return false !== $this->update( $connection_key, [ 'paused_at' => $at, 'paused_by' => $by ] );
	}

	public function touch( string $connection_key, string $at ): void {
		$this->update( $connection_key, [ 'last_used_at' => $at ] );
	}

	/** Its grant was revoked or its Application Password deleted. Never undone. */
	public function end( string $connection_key, string $at ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET ended_at = %s WHERE connection_key = %s AND ended_at IS NULL', self::connections_table(), $at, $connection_key ) );
	}

	/**
	 * End the OAuth connections with no live token under a standing approval. One
	 * statement, so a read that fails ends nothing.
	 *
	 * @param string $settled Leave newer rows alone: an approval has a code before it has a token.
	 */
	public function end_dead_grants( string $now, string $settled ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table maintenance.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i c SET c.ended_at = %s
				 WHERE c.ended_at IS NULL AND c.kind = 'oauth' AND c.created_at < %s
				   AND NOT EXISTS (SELECT 1 FROM %i g JOIN %i t ON t.grant_id = g.grant_id
				                   WHERE c.connection_key = CONCAT('oauth:', g.grant_id) AND g.revoked_at IS NULL AND t.revoked_at IS NULL AND t.expires_at > %s)",
				self::connections_table(),
				$now,
				$settled,
				IATO_MCP_OAuth_Store::grants_table(),
				IATO_MCP_OAuth_Store::tokens_table(),
				$now
			)
		);
	}

	/** Forget connections that ended before $before. @return int rows deleted */
	public function prune_ended( string $before ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table maintenance.
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ended_at IS NOT NULL AND ended_at < %s', self::connections_table(), $before ) );
	}

	private function update( string $connection_key, array $columns ): int|false {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		return $wpdb->update( self::connections_table(), $columns, [ 'connection_key' => $connection_key ] );
	}

	// ── One publish, one write at a time ──────────────────────────────────

	/**
	 * Take one of the day's publishes. Two statements: the first starts a new day's
	 * count, the second counts up only while there is room, so of several calls sent
	 * at once the database lets through exactly as many as the limit allows.
	 */
	public function claim_publish( string $connection_key, string $day, int $limit ): bool {
		global $wpdb;
		$table = self::connections_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The claim is the write.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET publish_day = %s, publish_count = 0 WHERE connection_key = %s AND (publish_day IS NULL OR publish_day <> %s)', $table, $day, $connection_key, $day ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The claim is the write.
		return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET publish_count = publish_count + 1 WHERE connection_key = %s AND publish_day = %s AND publish_count < %d', $table, $connection_key, $day, $limit ) );
	}

	/** Give a claimed publish back: the post did not go live. */
	public function release_publish( string $connection_key, string $day ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET publish_count = publish_count - 1 WHERE connection_key = %s AND publish_day = %s AND publish_count > 0', self::connections_table(), $connection_key, $day ) );
	}

	// ── Emails sent once (1.25.0) ─────────────────────────────────────────

	/** The day's first refusal is emailed. True for the one call that gets to send it. */
	public function claim_refusal_mail( string $connection_key, string $day ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The claim is the write.
		return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET refusal_mailed_day = %s WHERE connection_key = %s AND (refusal_mailed_day IS NULL OR refusal_mailed_day <> %s)', self::connections_table(), $day, $connection_key, $day ) );
	}

	/** The warning that a connection is about to end is sent once. True for the run that sends it. */
	public function claim_end_warning( string $connection_key, string $at ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The claim is the write.
		return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET end_warned_at = %s WHERE connection_key = %s AND end_warned_at IS NULL AND ended_at IS NULL', self::connections_table(), $at, $connection_key ) );
	}

	/**
	 * Published posts of these types after $after, oldest first: the scan for the
	 * domains a site already links to.
	 *
	 * @param string[] $types
	 * @return int[]
	 */
	public function published_ids( int $after, int $limit, array $types ): array {
		global $wpdb;
		if ( [] === $types ) {
			return [];
		}
		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is placeholders only.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE ID > %d AND post_status = 'publish' AND post_type IN ({$in}) ORDER BY ID ASC LIMIT %d", $wpdb->posts, $after, ...array_merge( array_values( $types ), [ $limit ] ) ) );
		return array_map( 'intval', is_array( $ids ) ? $ids : [] );
	}

	/** Mark the connection as writing until $until, unless another call of it is. */
	public function acquire_busy( string $connection_key, string $token, string $now, string $until ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The claim is the write.
		return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET busy_until = %s, busy_token = %s WHERE connection_key = %s AND (busy_until IS NULL OR busy_until < %s)', self::connections_table(), $until, $token, $connection_key, $now ) );
	}

	public function release_busy( string $connection_key, string $token ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET busy_until = NULL, busy_token = NULL WHERE connection_key = %s AND busy_token = %s', self::connections_table(), $connection_key, $token ) );
	}

	// ── Who created what ──────────────────────────────────────────────────

	/**
	 * Record that a connection created this item. Replaces a row left by an item whose
	 * ID the database has used again.
	 */
	public function note_object( int $object_id, string $connection_key, string $type, string $at ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$n = $wpdb->query( $wpdb->prepare( 'REPLACE INTO %i (object_id, connection_key, object_type, created_at, locked_at) VALUES (%d, %s, %s, %s, NULL)', self::objects_table(), $object_id, $connection_key, $type, $at ) );
		return is_int( $n ) && $n > 0;
	}

	/** @return array{object_id:int,connection_key:string,object_type:string,created_at:string,locked_at:?string}|null */
	public function object( int $object_id ): ?array {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Ownership and the lock have to be read as they are now.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE object_id = %d', self::objects_table(), $object_id ), ARRAY_A );
		$wpdb->suppress_errors( $suppress );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$row['object_id'] = (int) $row['object_id'];
		return $row;
	}

	/** Lock an item for the connection that created it. There is no unlock. */
	public function lock_object( int $object_id, string $at ): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET locked_at = %s WHERE object_id = %d AND locked_at IS NULL', self::objects_table(), $at, $object_id ) );
		$wpdb->suppress_errors( $suppress );
	}

	/** The item was deleted for good, and its ID can be used again. */
	public function forget_object( int $object_id ): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE object_id = %d', self::objects_table(), $object_id ) );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Is this image the featured image of a post that is live, or locked for the
	 * connection that wrote it?
	 *
	 * @param string[] $live_statuses
	 */
	public function is_featured_on_locked_post( int $attachment_id, array $live_statuses ): bool {
		global $wpdb;
		$in = implode( ', ', array_fill( 0, count( $live_statuses ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock has to be judged on what is stored now.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in is a list of %s placeholders, one per status.
				"SELECT p.ID FROM %i m JOIN %i p ON p.ID = m.post_id LEFT JOIN %i o ON o.object_id = p.ID WHERE m.meta_key = '_thumbnail_id' AND m.meta_value = %s AND p.post_type <> 'revision' AND (p.post_status IN ({$in}) OR o.locked_at IS NOT NULL) LIMIT 1",
				...array_merge( [ $wpdb->postmeta, $wpdb->posts, self::objects_table(), (string) $attachment_id ], $live_statuses )
			)
		);
		return null !== $found;
	}

	/**
	 * A connection's locked posts whose content or Elementor data holds any of these
	 * texts. A first pass for the database to do: the caller looks closer, one post at a
	 * time (post_markup()), because together the pages could fill the memory.
	 *
	 * @param string[] $needles
	 * @return int[]
	 */
	public function locked_posts_holding( string $connection_key, array $needles ): array {
		global $wpdb;
		$likes  = [];
		$values = [];
		foreach ( $needles as $needle ) {
			$likes[]  = 'p.post_content LIKE %s OR m.meta_value LIKE %s';
			$like     = '%' . $wpdb->esc_like( $needle ) . '%';
			$values[] = $like;
			$values[] = $like;
		}
		if ( [] === $likes ) {
			return [];
		}
		$where = implode( ' OR ', $likes );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock has to be judged on what is stored now.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where holds only literals and %s placeholders.
				"SELECT DISTINCT p.ID FROM %i o JOIN %i p ON p.ID = o.object_id LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_elementor_data' WHERE o.connection_key = %s AND o.locked_at IS NOT NULL AND ({$where})",
				...array_merge( [ self::objects_table(), $wpdb->posts, $wpdb->postmeta, $connection_key ], $values )
			)
		);
		return array_map( 'intval', is_array( $ids ) ? $ids : [] );
	}

	/**
	 * The part of a query's WHERE that leaves a connection with post limits only what it
	 * may read, by the rules of IATO_MCP_Connection_Policy::may_read(): published, of a
	 * type with pages of its own and without a password, or created by it.
	 */
	public function readable_where( string $connection_key ): string {
		global $wpdb;
		$types = array_values( array_filter( get_post_types(), 'is_post_type_viewable' ) );
		$marks = implode( ', ', array_fill( 0, max( 1, count( $types ) ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $marks holds only placeholders.
		return ' ' . $wpdb->prepare( "AND ( ( {$wpdb->posts}.post_status = 'publish' AND {$wpdb->posts}.post_password = '' AND {$wpdb->posts}.post_type IN ( {$marks} ) ) OR {$wpdb->posts}.ID IN ( SELECT object_id FROM %i WHERE connection_key = %s ) )", ...array_merge( $types ?: [ '' ], [ self::objects_table(), $connection_key ] ) );
	}

	/** @return array{content:string,elementor:string} What one post stores, read past the caches. */
	public function post_markup( int $post_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read once and let go: the post cache would keep every page checked.
		$content = $wpdb->get_var( $wpdb->prepare( 'SELECT post_content FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- As above.
		$elementor = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = '_elementor_data' LIMIT 1", $wpdb->postmeta, $post_id ) );
		return [ 'content' => (string) $content, 'elementor' => (string) $elementor ];
	}

	// ── Refusals ──────────────────────────────────────────────────────────

	/** @param array{created_at:string,connection_key:string,user_id:int,tool_name:string,target_id:int,code:string,reason:string} $row */
	public function add_refusal( array $row ): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table write.
		$wpdb->insert(
			self::refusals_table(),
			[
				'created_at'     => $row['created_at'],
				'connection_key' => substr( $row['connection_key'], 0, 64 ),
				'user_id'        => (int) $row['user_id'],
				'tool_name'      => substr( $row['tool_name'], 0, 64 ),
				'target_id'      => max( 0, (int) $row['target_id'] ),
				'code'           => substr( $row['code'], 0, 50 ),
				'reason'         => substr( $row['reason'], 0, 50 ),
			],
			[ '%s', '%s', '%d', '%s', '%d', '%s', '%s' ]
		);
		$wpdb->suppress_errors( $suppress );
	}

	/** @return array<int,array<string,mixed>> Newest first. */
	public function recent_refusals( string $connection_key, int $limit = 50 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE connection_key = %s ORDER BY id DESC LIMIT %d', self::refusals_table(), $connection_key, $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}

	/** Delete refusals older than $before, then the oldest over $max rows. @return int rows deleted */
	public function prune_refusals( string $before, int $max ): int {
		global $wpdb;
		$table = self::refusals_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table maintenance.
		$n = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $table, $before ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table maintenance.
		$oldest_kept = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', $table, max( 0, $max - 1 ) ) );
		if ( null !== $oldest_kept ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table maintenance.
			$n += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id < %d', $table, (int) $oldest_kept ) );
		}
		return $n;
	}

	// ── Application Passwords ─────────────────────────────────────────────

	/**
	 * Every Application Password on the site, read straight from user meta because
	 * WordPress can only list one user's. An empty list may be a failed read: see
	 * read_failed().
	 *
	 * @return array<int,array{uuid:string,name:string,user_id:int,created:int,last_used:int}>
	 */
	public function application_passwords(): array {
		global $wpdb;
		$out = [];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- WordPress has no call that lists every user's passwords.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, meta_value FROM %i WHERE meta_key = %s ORDER BY user_id', $wpdb->usermeta, '_application_passwords' ), ARRAY_A );
		$this->read_failed = '' !== (string) $wpdb->last_error;
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$items = maybe_unserialize( $row['meta_value'] );
			foreach ( is_array( $items ) ? $items : [] as $item ) {
				if ( ! is_array( $item ) || empty( $item['uuid'] ) || ! is_string( $item['uuid'] ) ) {
					continue;
				}
				$out[] = [
					'uuid'      => $item['uuid'],
					'name'      => is_string( $item['name'] ?? null ) ? $item['name'] : '',
					'user_id'   => (int) $row['user_id'],
					'created'   => (int) ( $item['created'] ?? 0 ),
					'last_used' => (int) ( $item['last_used'] ?? 0 ),
				];
			}
		}
		return $out;
	}
}
