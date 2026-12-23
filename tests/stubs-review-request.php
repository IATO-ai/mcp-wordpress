<?php
/**
 * 1.26.0: the review request's count in memory, so no test reaches a database through
 * it, and add_option(), which nothing stubbed before. Loaded by the bootstrap.
 *
 * @package IATO_MCP
 */

final class IATO_Test_Review_Store {
	public int $value = 0;
	/** @var list<int> Every add(), in order. */
	public array $adds = [];

	public static function install(): self {
		$store = new self();
		IATO_MCP_Review_Request::set_store( $store );
		return $store;
	}

	public function add( int $delta ): void {
		$this->adds[] = $delta;
		$this->value  = max( 0, $this->value + $delta );
	}

	public function count(): int {
		return $this->value;
	}
}

if ( ! function_exists( 'add_option' ) ) {
	/** As core: false when the option exists, so the first value stays. */
	function add_option( string $name, mixed $value = '', string $deprecated = '', mixed $autoload = null ): bool {
		if ( array_key_exists( $name, IATO_Test_Abilities_State::$options ) ) {
			return false;
		}
		IATO_Test_Abilities_State::$options[ $name ] = $value;
		return true;
	}
}

IATO_Test_Review_Store::install();
