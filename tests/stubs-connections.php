<?php
/**
 * An in-memory connection store (1.23.0), installed by tests/bootstrap.php.
 *
 * Most tests are about something else, so a connection the store has not been told
 * about has Full access, as every connection had before 1.23.0. Tests of the policies
 * turn that off with install( false ).
 */

declare( strict_types=1 );

final class IATO_Test_Connection_Store extends IATO_MCP_Connection_Store {
	/** @var array<string,array<string,mixed>> */
	public array $rows = [];
	/** @var array<int,array<string,mixed>> */
	public array $objects = [];
	/** @var array<int,array<string,mixed>> */
	public array $refusals = [];
	/** @var array<int,array{uuid:string,name:string,user_id:int,created:int,last_used:int}> */
	public array $passwords = [];
	/** @var array<int,array{content:string,elementor:string}> What post_markup() answers. */
	public array $markup = [];
	/** @var int[] Attachments that are the featured image of a locked post. */
	public array $featured = [];
	/** Give connections without a row Full access. */
	public bool $lenient = true;
	/** Test switches: the table cannot be read, or written. */
	public bool $fail_reads  = false;
	public bool $fail_writes = false;
	/** Test switch: how many times acquire_busy() finds another call running. */
	public int $busy_for = 0;
	public int $claims   = 0;

	public static function install( bool $lenient = true ): self {
		$store          = new self();
		$store->lenient = $lenient;
		IATO_MCP_Connection_Store::set_instance( $store );
		return $store;
	}

	/** The connection tests run as unless they choose another: the site key, Full access. */
	public static function full_access(): array {
		$policy = IATO_MCP_Connection_Policy::make( IATO_MCP_Connection_Policy::FULL );
		return [
			'key'     => IATO_MCP_Connections::SITE_KEY,
			'kind'    => 'site_key',
			'user_id' => 0,
			'row'     => self::row( IATO_MCP_Connections::SITE_KEY, 'site_key', 0, $policy ),
			'policy'  => $policy,
			'problem' => '',
		];
	}

	/** Back to how the bootstrap leaves it. */
	public static function reset(): void {
		self::install();
		IATO_MCP_Connections::set_current( self::full_access() );
	}

	public static function row( string $key, string $kind, int $user_id, array|string $policy ): array {
		return [
			'id'             => 1,
			'connection_key' => $key,
			'kind'           => $kind,
			'user_id'        => $user_id,
			'policy'         => is_array( $policy ) ? IATO_MCP_Connection_Policy::encode( $policy ) : $policy,
			'created_at'     => '2026-01-01 00:00:00',
			'updated_at'     => null,
			'updated_by'     => 0,
			'paused_at'      => null,
			'paused_by'      => 0,
			'last_used_at'   => null,
			'ended_at'       => null,
			'publish_day'    => null,
			'publish_count'  => 0,
			'busy_until'     => null,
			'busy_token'     => null,
			'refusal_mailed_day' => null,
			'end_warned_at'  => null,
		];
	}

	/** Add a connection and make it this request's. */
	public function connect( string $key, string $kind, int $user_id, array|string $policy ): void {
		$this->rows[ $key ] = self::row( $key, $kind, $user_id, $policy );
		$this->use( $key );
	}

	/** Make this request a call of the connection with this key. */
	public function use( string $key ): void {
		$row = $this->rows[ $key ];
		IATO_MCP_Connections::set_current( [ 'key' => $key, 'kind' => $row['kind'], 'user_id' => $row['user_id'] ] + IATO_MCP_Connections::read( $row['kind'], $key ) );
	}

	// ── The production API ────────────────────────────────────────────────

	public function read_failed(): bool {
		return $this->fail_reads;
	}

	public function insert( array $row, bool $or_ignore = false ): bool {
		if ( $this->fail_writes || isset( $this->rows[ $row['connection_key'] ] ) ) {
			return false;
		}
		$this->rows[ $row['connection_key'] ] = [ 'created_at' => $row['created_at'], 'updated_by' => (int) ( $row['updated_by'] ?? 0 ) ] + self::row( $row['connection_key'], $row['kind'], (int) $row['user_id'], $row['policy'] );
		return true;
	}

	public function find( string $connection_key ): ?array {
		if ( $this->fail_reads ) {
			return null;
		}
		if ( ! isset( $this->rows[ $connection_key ] ) && $this->lenient ) {
			return self::row( $connection_key, 'site_key', 0, IATO_MCP_Connection_Policy::make( IATO_MCP_Connection_Policy::FULL ) );
		}
		return $this->rows[ $connection_key ] ?? null;
	}

	public function all( bool $with_ended = false ): array {
		return array_values( array_filter( $this->rows, static fn( array $row ): bool => $with_ended || null === $row['ended_at'] ) );
	}

	private function change( string $key, array $columns ): bool {
		if ( $this->fail_writes ) {
			return false;
		}
		if ( isset( $this->rows[ $key ] ) ) {
			$this->rows[ $key ] = $columns + $this->rows[ $key ];
		}
		return true;
	}

	public function update_policy( string $connection_key, string $policy, int $by, string $at ): bool {
		return $this->change( $connection_key, [ 'policy' => $policy, 'updated_at' => $at, 'updated_by' => $by ] );
	}

	public function set_paused( string $connection_key, ?string $at, int $by ): bool {
		return $this->change( $connection_key, [ 'paused_at' => $at, 'paused_by' => $by ] );
	}

	public function touch( string $connection_key, string $at ): void {
		$this->change( $connection_key, [ 'last_used_at' => $at ] );
	}

	public function end( string $connection_key, string $at ): void {
		if ( null === ( $this->rows[ $connection_key ]['ended_at'] ?? null ) ) {
			$this->change( $connection_key, [ 'ended_at' => $at ] );
		}
	}

	public function end_dead_grants( string $now, string $settled ): void {}

	public function prune_ended( string $before ): int {
		$kept       = array_filter( $this->rows, static fn( array $row ): bool => null === $row['ended_at'] || $row['ended_at'] >= $before );
		$n          = count( $this->rows ) - count( $kept );
		$this->rows = $kept;
		return $n;
	}

	public function claim_publish( string $connection_key, string $day, int $limit ): bool {
		++$this->claims;
		$row = $this->rows[ $connection_key ] ?? null;
		if ( null === $row || $this->fail_writes ) {
			return false;
		}
		$count = $day === $row['publish_day'] ? $row['publish_count'] : 0;
		if ( $count >= $limit ) {
			return false;
		}
		return $this->change( $connection_key, [ 'publish_day' => $day, 'publish_count' => $count + 1 ] );
	}

	public function release_publish( string $connection_key, string $day ): void {
		if ( $day === ( $this->rows[ $connection_key ]['publish_day'] ?? null ) && $this->rows[ $connection_key ]['publish_count'] > 0 ) {
			--$this->rows[ $connection_key ]['publish_count'];
		}
	}

	public function claim_refusal_mail( string $connection_key, string $day ): bool {
		if ( ! isset( $this->rows[ $connection_key ] ) || $day === $this->rows[ $connection_key ]['refusal_mailed_day'] ) {
			return false;
		}
		return $this->change( $connection_key, [ 'refusal_mailed_day' => $day ] );
	}

	public function claim_end_warning( string $connection_key, string $at ): bool {
		$row = $this->rows[ $connection_key ] ?? null;
		if ( null === $row || null !== $row['end_warned_at'] || null !== $row['ended_at'] ) {
			return false;
		}
		return $this->change( $connection_key, [ 'end_warned_at' => $at ] );
	}

	/** @var int[] What published_ids() answers from. */
	public array $published = [];

	public function published_ids( int $after, int $limit, array $types ): array {
		$ids = array_values( array_filter( $this->published, static fn( int $id ): bool => $id > $after ) );
		sort( $ids );
		return array_slice( $ids, 0, $limit );
	}

	public function acquire_busy( string $connection_key, string $token, string $now, string $until ): bool {
		if ( $this->busy_for > 0 ) {
			--$this->busy_for;
			return false;
		}
		$busy = $this->rows[ $connection_key ]['busy_until'] ?? null;
		if ( ! isset( $this->rows[ $connection_key ] ) || ( null !== $busy && $busy >= $now ) ) {
			return false;
		}
		return $this->change( $connection_key, [ 'busy_until' => $until, 'busy_token' => $token ] );
	}

	public function release_busy( string $connection_key, string $token ): void {
		if ( $token === ( $this->rows[ $connection_key ]['busy_token'] ?? null ) ) {
			$this->change( $connection_key, [ 'busy_until' => null, 'busy_token' => null ] );
		}
	}

	public function note_object( int $object_id, string $connection_key, string $type, string $at ): bool {
		if ( $this->fail_writes ) {
			return false;
		}
		$this->objects[ $object_id ] = [ 'object_id' => $object_id, 'connection_key' => $connection_key, 'object_type' => $type, 'created_at' => $at, 'locked_at' => null ];
		return true;
	}

	public function object( int $object_id ): ?array {
		return $this->fail_reads ? null : ( $this->objects[ $object_id ] ?? null );
	}

	public function lock_object( int $object_id, string $at ): void {
		if ( isset( $this->objects[ $object_id ] ) && null === $this->objects[ $object_id ]['locked_at'] ) {
			$this->objects[ $object_id ]['locked_at'] = $at;
		}
	}

	public function forget_object( int $object_id ): void {
		unset( $this->objects[ $object_id ] );
	}

	public function is_featured_on_locked_post( int $attachment_id, array $live_statuses ): bool {
		return in_array( $attachment_id, $this->featured, true );
	}

	public function locked_posts_holding( string $connection_key, array $needles ): array {
		$ids = [];
		foreach ( $this->objects as $id => $object ) {
			if ( $object['connection_key'] !== $connection_key || null === $object['locked_at'] ) {
				continue;
			}
			$text = implode( "\n", $this->post_markup( $id ) );
			foreach ( $needles as $needle ) {
				if ( str_contains( $text, $needle ) ) {
					$ids[] = $id;
					break;
				}
			}
		}
		return $ids;
	}

	public function readable_where( string $connection_key ): string {
		return " AND readable by $connection_key";
	}

	public function post_markup( int $post_id ): array {
		return $this->markup[ $post_id ] ?? [ 'content' => '', 'elementor' => '' ];
	}

	public function add_refusal( array $row ): void {
		$this->refusals[] = $row;
	}

	public function recent_refusals( string $connection_key, int $limit = 50 ): array {
		return array_slice( array_reverse( array_values( array_filter( $this->refusals, static fn( array $r ): bool => $r['connection_key'] === $connection_key ) ) ), 0, $limit );
	}

	public function prune_refusals( string $before, int $max ): int {
		$n              = count( $this->refusals );
		$this->refusals = array_slice( array_values( array_filter( $this->refusals, static fn( array $r ): bool => $r['created_at'] >= $before ) ), -$max );
		return $n - count( $this->refusals );
	}

	public function application_passwords(): array {
		return $this->fail_reads ? [] : $this->passwords;
	}
}
