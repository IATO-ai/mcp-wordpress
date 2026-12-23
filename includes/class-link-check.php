<?php
/**
 * The link check (1.25.0): the outside addresses a post holds, read the way a browser
 * reads them, and whether a connection may link to them.
 *
 * A post is read as it will be stored, from every place that puts an address on its
 * page: the markup of its content and excerpt (every attribute, srcset, inline styles,
 * style blocks, JSON-LD and iframes' srcdoc), block attributes, shortcode attributes and
 * embeds, addresses written as text, Elementor data, and its meta. It reads more than a
 * browser would, never less, and an address it cannot read counts as outside.
 *
 * Tags and character references are read here rather than with WP_HTML_Tag_Processor:
 * the one in WordPress 6.2 cannot list a tag's attributes, and decodes values with
 * PHP's HTML 4 table, which leaves "&sol;" and "&#47" (no semicolon) alone where a
 * browser reads a slash.
 *
 * Not seen: what a shortcode, block or plugin adds when the page is displayed.
 *
 * @package IATO_MCP
 */

defined( 'ABSPATH' ) || exit;

final class IATO_MCP_Link_Check {

	public const OFF    = 'off';
	public const NOTIFY = 'notify';
	public const HOLD   = 'hold';
	public const MODES  = [ self::OFF, self::NOTIFY, self::HOLD ];

	/** At most this many approved domains per connection. */
	public const MAX_DOMAINS = 500;

	/** Reports keep this much of an address. */
	private const MAX_ADDRESS_LENGTH = 300;

	/** Markup inside data inside markup, srcdoc inside srcdoc. */
	private const MAX_DEPTH = 6;

	/** Arrays inside arrays: Elementor's sections, columns and widgets go deep. */
	private const MAX_LEVEL = 256;

	/** Schemes that name no place on the web, so there is nothing to approve. */
	private const NOT_WEB = [ 'mailto', 'tel', 'sms', 'callto', 'fax', 'geo', 'data', 'about', 'urn', 'tag' ];

	/** Schemes with a host. Browsers skip any number of slashes and backslashes after them. */
	private const WITH_HOST = [ 'http', 'https', 'ftp', 'ws', 'wss', 'webcal' ];

	/** Of WITH_HOST, the schemes whose host a browser reads with no slashes: "http:evil.example". */
	private const SPECIAL = [ 'http', 'https', 'ftp', 'ws', 'wss' ];

	/** Attributes that name a vocabulary (microdata, RDFa), which nothing loads. */
	private const VOCABULARY_ATTRIBUTES = [ 'itemtype', 'vocab', 'typeof', 'property', 'prefix', 'datatype' ];

	/** Attributes whose whole value is one address. */
	private const URL_ATTRIBUTES = [ 'href', 'src', 'action', 'formaction', 'poster', 'data', 'cite', 'background', 'longdesc', 'lowsrc', 'dynsrc', 'manifest', 'codebase', 'classid', 'archive', 'xlink:href', 'profile', 'itemid', 'icon' ];

	/** Attributes holding image candidates. */
	private const SRCSET_ATTRIBUTES = [ 'srcset', 'imagesrcset', 'data-srcset', 'data-lazy-srcset' ];

	/** Shortcode attributes that hold an address even when it is written without a scheme. */
	private const SHORTCODE_URL_ATTRIBUTES = [ 'src', 'url', 'href', 'link', 'poster', 'mp3', 'm4a', 'ogg', 'wav', 'wma', 'mp4', 'm4v', 'webm', 'ogv', 'wmv', 'flv' ];

	/** Endings of a file name, which "page.html" in a link setting is, rather than a host. */
	private const FILE_TYPES = [ 'html', 'htm', 'php', 'asp', 'aspx', 'jsp', 'xml', 'json', 'txt', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp', 'tif', 'tiff', 'mp3', 'mp4', 'm4a', 'm4v', 'webm', 'ogg', 'ogv', 'wav', 'css', 'js', 'woff', 'woff2', 'ttf', 'otf', 'csv', 'rss', 'atom' ];

	/** Namespace names: identifiers that nothing fetches. */
	private const NAMESPACES = [ 'http://www.w3.org/2000/svg', 'http://www.w3.org/1999/xlink', 'http://www.w3.org/1999/xhtml', 'http://www.w3.org/1998/Math/MathML', 'http://www.w3.org/XML/1998/namespace' ];

	/** Keys of JSON-LD that name a vocabulary, not a page. */
	private const VOCABULARY_KEYS = [ '@context', '@type', '@vocab' ];

	/**
	 * Protected meta that puts an address on the page, or sends visitors elsewhere. Meta
	 * whose key does not start with an underscore is read whole.
	 */
	public const META_KEYS = [
		'_elementor_data',
		'_elementor_page_settings',
		'_iato_mcp_structured_data',
		'_iato_mcp_page_css',
		'_yoast_wpseo_canonical',
		'_yoast_wpseo_redirect',
		'_yoast_wpseo_opengraph-image',
		'_yoast_wpseo_twitter-image',
		'_seopress_robots_canonical',
		'_seopress_redirections_value',
		'_seopress_social_fb_img',
		'_seopress_social_twitter_img',
		'_links_to',
		'_product_url',
	];

	/** Of META_KEYS, those whose value is one address. */
	private const ADDRESS_META_KEYS = [
		'_yoast_wpseo_canonical',
		'_yoast_wpseo_redirect',
		'_yoast_wpseo_opengraph-image',
		'_yoast_wpseo_twitter-image',
		'_seopress_robots_canonical',
		'_seopress_redirections_value',
		'_seopress_social_fb_img',
		'_seopress_social_twitter_img',
		'_links_to',
		'_product_url',
	];

	/** @var string[]|null This site's hosts, once read. */
	private static ?array $own = null;

	// ── Addresses ─────────────────────────────────────────────────────────

	/**
	 * What an address is, read as a browser reads it in a page of this site.
	 *
	 * @return array{kind:string,host:string} kind: 'none' (a fragment, mail, a phone
	 *         number, inline data), 'own' (relative, or this site), 'outside', or
	 *         'unreadable'. host: lowercase, international names in their xn-- form.
	 */
	public static function classify( string $address ): array {
		return self::with_own( self::parse( $address ) );
	}

	/** @return array{kind:string,host:string} kind: 'none', 'relative', 'host' or 'unreadable'. */
	private static function parse( string $address ): array {
		// Browsers drop tabs and line breaks anywhere, and controls and spaces at the ends.
		$url = trim( str_replace( [ "\t", "\n", "\r" ], '', $address ), "\x00..\x20" );
		if ( '' === $url || '#' === $url[0] ) {
			return [ 'kind' => 'none', 'host' => '' ];
		}
		if ( 1 === preg_match( '/^([a-zA-Z][a-zA-Z0-9+.\-]*):/', $url, $scheme ) ) {
			$name = strtolower( $scheme[1] );
			if ( 'feed' === $name ) {
				// feed:https://host/ and feed://host/: a feed reader opens the address.
				$rest = substr( $url, strlen( $scheme[0] ) );
				return 1 === preg_match( '/^[a-zA-Z][a-zA-Z0-9+.\-]*:/', $rest ) ? self::parse( $rest ) : self::authority( ltrim( $rest, '/\\' ) );
			}
			if ( in_array( $name, self::NOT_WEB, true ) ) {
				return [ 'kind' => 'none', 'host' => '' ];
			}
			if ( ! in_array( $name, self::WITH_HOST, true ) ) {
				return [ 'kind' => 'unreadable', 'host' => '' ]; // javascript:, file:, an app's own scheme
			}
			// "https:evil.example" with no slashes is a host too, unless the page's own
			// scheme is the same: read as a host, which can only find more.
			return self::authority( ltrim( substr( $url, strlen( $scheme[0] ) ), '/\\' ) );
		}
		if ( 1 === preg_match( '#^[/\\\\]{2}#', $url ) ) {
			return self::authority( ltrim( $url, '/\\' ) ); // //host, and \\host, which browsers read alike
		}
		return [ 'kind' => 'relative', 'host' => '' ];
	}

	/** The host of what follows the scheme and slashes: user info and port left out. */
	private static function authority( string $rest ): array {
		$authority = substr( $rest, 0, strcspn( $rest, '/\\?#' ) );
		$at        = strrpos( $authority, '@' );
		if ( false !== $at ) {
			$authority = substr( $authority, $at + 1 );
		}
		if ( str_starts_with( $authority, '[' ) ) {
			$close = strpos( $authority, ']' );
			if ( false === $close ) {
				return [ 'kind' => 'unreadable', 'host' => '' ];
			}
			$host = substr( $authority, 0, $close + 1 );
			$port = substr( $authority, $close + 1 );
		} else {
			$colon = strpos( $authority, ':' );
			$host  = false === $colon ? $authority : substr( $authority, 0, $colon );
			$port  = false === $colon ? '' : substr( $authority, $colon );
		}
		if ( '' === $host ) {
			return [ 'kind' => 'none', 'host' => '' ]; // "https://" alone, or "http://:80": no browser goes anywhere
		}
		$host = self::normalize_host( $host );
		if ( null === $host || ( '' !== $port && 1 !== preg_match( '/^:[0-9]*$/', $port ) ) ) {
			return [ 'kind' => 'unreadable', 'host' => '' ];
		}
		return [ 'kind' => 'host', 'host' => $host ];
	}

	/**
	 * A host as browsers compare it: percent-decoded once, lowercase, no trailing dot,
	 * international names in their xn-- form. Null when it cannot be read.
	 */
	public static function normalize_host( string $host ): ?string {
		$host = rawurldecode( $host );
		if ( '' === $host ) {
			return null;
		}
		if ( '[' === $host[0] ) {
			return 1 === preg_match( '/^\[[0-9a-fA-F:.]+\]$/', $host ) ? strtolower( $host ) : null;
		}
		if ( 1 === preg_match( '/[^\x00-\x7F]/', $host ) ) {
			$host = self::to_ascii( $host );
			if ( null === $host ) {
				return null;
			}
		}
		// The URL standard's forbidden host code points, and %: what is left after decoding.
		if ( 1 === preg_match( '/[\x00-\x20\x7F#%\/:<>?@\[\\\\\]^|]/', $host ) ) {
			return null;
		}
		$host = rtrim( strtolower( $host ), '.' );
		return '' === $host || str_contains( $host, '..' ) ? null : $host;
	}

	/** An international name in its ASCII form, mapped as browsers map it. Null when it cannot be. */
	private static function to_ascii( string $host ): ?string {
		$ascii = null;
		if ( function_exists( 'idn_to_ascii' ) && defined( 'INTL_IDNA_VARIANT_UTS46' ) ) {
			$flags = defined( 'IDNA_NONTRANSITIONAL_TO_ASCII' ) ? IDNA_NONTRANSITIONAL_TO_ASCII : 0;
			$ascii = idn_to_ascii( $host, $flags, INTL_IDNA_VARIANT_UTS46 );
		} elseif ( class_exists( '\WpOrg\Requests\IdnaEncoder' ) ) {
			try {
				$ascii = \WpOrg\Requests\IdnaEncoder::encode( $host );
			} catch ( \Throwable $e ) {
				$ascii = null;
			}
		}
		return is_string( $ascii ) && '' !== $ascii && 1 !== preg_match( '/[^\x21-\x7E]/', $ascii ) ? $ascii : null;
	}

	/** @return string[] This site's hosts: its home, WordPress's address and the uploads address. */
	public static function own_hosts(): array {
		if ( null === self::$own ) {
			$urls = [ home_url( '/' ), site_url( '/' ) ];
			if ( function_exists( 'wp_get_upload_dir' ) ) {
				$urls[] = (string) ( wp_get_upload_dir()['baseurl'] ?? '' );
			}
			$hosts = [];
			foreach ( $urls as $url ) {
				$parsed = self::parse( (string) $url );
				if ( 'host' === $parsed['kind'] ) {
					$hosts[] = $parsed['host'];
					// www. and the bare name are the same site's.
					$hosts[] = str_starts_with( $parsed['host'], 'www.' ) ? substr( $parsed['host'], 4 ) : 'www.' . $parsed['host'];
				}
			}
			/**
			 * The hosts that count as this site's own, such as a CDN that serves its images.
			 *
			 * @param string[] $hosts
			 */
			$hosts      = (array) apply_filters( 'iato_mcp_link_check_own_hosts', $hosts );
			self::$own  = array_values( array_unique( array_filter( array_map( static fn( mixed $h ): ?string => is_string( $h ) ? self::normalize_host( $h ) : null, $hosts ) ) ) );
		}
		return self::$own;
	}

	/** For tests: set the site's hosts, or null to read them again. */
	public static function set_own_hosts( ?array $hosts ): void {
		self::$own = $hosts;
	}

	// ── The approved list ─────────────────────────────────────────────────

	/**
	 * An entry for the approved list, from what an administrator typed: a host, or *.
	 * and a host for its subdomains. A whole address is reduced to its host. Null when
	 * it is not one.
	 */
	public static function normalize_entry( string $entry ): ?string {
		// An address copied from an email, where it is written evil[.]example.
		$entry = str_replace( [ '[.]', '[:]' ], [ '.', ':' ], trim( $entry ) );
		if ( '' === $entry ) {
			return null;
		}
		$wild = str_starts_with( $entry, '*.' );
		$rest = $wild ? substr( $entry, 2 ) : $entry;
		if ( 1 === preg_match( '#^(?:[a-zA-Z][a-zA-Z0-9+.\-]*:)?//#', $rest ) ) {
			$parsed = self::parse( $rest );
			$host   = 'host' === $parsed['kind'] ? $parsed['host'] : null;
		} else {
			$host = substr( $rest, 0, strcspn( $rest, '/?#' ) );
			$host = self::normalize_host( (string) preg_replace( '/:[0-9]+$/', '', $host ) );
		}
		if ( null === $host || str_contains( $host, '*' ) || str_starts_with( $host, '.' ) || ( $wild && ! str_contains( $host, '.' ) ) ) {
			return null; // "*.com" would approve a whole top-level domain
		}
		return ( $wild ? '*.' : '' ) . $host;
	}

	/** Exact host names, and *.example.com for the subdomains of example.com (not example.com itself). */
	public static function host_matches( string $host, array $domains ): bool {
		foreach ( $domains as $domain ) {
			if ( ! is_string( $domain ) ) {
				continue;
			}
			if ( str_starts_with( $domain, '*.' ) ? str_ends_with( $host, substr( $domain, 1 ) ) : $host === $domain ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The addresses of a collection that are not approved: outside and not on the list,
	 * or unreadable.
	 *
	 * @param list<array{address:string,host:string,kind:string,where:string}> $found
	 * @return list<array{address:string,host:string,kind:string,where:string}>
	 */
	public static function unapproved( array $found, array $domains ): array {
		$out = [];
		foreach ( $found as $a ) {
			if ( 'unreadable' === $a['kind'] || ( 'outside' === $a['kind'] && ! self::host_matches( $a['host'], $domains ) ) ) {
				$out[ $a['kind'] . '|' . $a['host'] . '|' . $a['address'] ] = $a; // Once, though found in two places.
			}
		}
		return array_values( $out );
	}

	/**
	 * The hosts of these addresses, then a count of the ones that cannot be read.
	 *
	 * @return string[]
	 */
	public static function summary( array $addresses ): array {
		$hosts      = [];
		$unreadable = 0;
		foreach ( $addresses as $a ) {
			if ( '' === $a['host'] ) {
				++$unreadable;
			} else {
				$hosts[ $a['host'] ] = true;
			}
		}
		$out = array_keys( $hosts );
		sort( $out );
		if ( $unreadable > 0 ) {
			/* translators: %d: number of addresses */
			$out[] = sprintf( _n( '%d address that cannot be read', '%d addresses that cannot be read', $unreadable, 'iato-mcp' ), $unreadable );
		}
		return $out;
	}

	// ── Collecting ────────────────────────────────────────────────────────

	/**
	 * The outside and unreadable addresses of a post, as stored, or with the content and
	 * excerpt it is about to be saved with.
	 *
	 * @return list<array{address:string,host:string,kind:string,where:string}>
	 */
	public static function collect_post( int $post_id, ?string $content = null, ?string $excerpt = null ): array {
		$post  = $post_id > 0 ? get_post( $post_id ) : null;
		$found = [];
		self::from_markup( $content ?? (string) ( $post->post_content ?? '' ), 'content', $found, 0 );
		self::from_markup( $excerpt ?? (string) ( $post->post_excerpt ?? '' ), 'excerpt', $found, 0 );
		if ( $post_id > 0 ) {
			foreach ( (array) get_post_meta( $post_id ) as $key => $values ) {
				$key = (string) $key;
				if ( str_starts_with( $key, '_' ) && ! in_array( $key, self::META_KEYS, true ) ) {
					continue;
				}
				foreach ( (array) $values as $value ) {
					self::from_meta( $key, self::unserialized( $value ), $found );
				}
			}
		}
		return array_values( $found );
	}

	/**
	 * What a post links to that is not approved: collect_post(), plus more markup to read
	 * (column => text), then unapproved(). A post that cannot be read counts as not
	 * approved, as an address that cannot be read does.
	 *
	 * @param string[]              $domains
	 * @param array<string,string>  $more_markup
	 */
	public static function unapproved_in_post( int $post_id, array $domains, ?string $content = null, ?string $excerpt = null, array $more_markup = [] ): array {
		try {
			$found = self::collect_post( $post_id, $content, $excerpt );
			foreach ( $more_markup as $where => $html ) {
				$more = [];
				self::from_markup( $html, (string) $where, $more, 0 );
				$found = array_merge( $found, array_values( $more ) );
			}
			return self::unapproved( $found, $domains );
		} catch ( \Throwable $e ) {
			$found = [];
			self::add_unreadable( $found, 'post', 'the link check could not read this post' );
			return array_values( $found );
		}
	}

	/** A stored meta value, unserialized without making objects of any class. */
	private static function unserialized( mixed $value ): mixed {
		if ( ! is_string( $value ) || ! function_exists( 'is_serialized' ) || ! is_serialized( $value ) ) {
			return $value;
		}
		$out = @unserialize( trim( $value ), [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions,WordPress.PHP.NoSilencedErrors
		return false === $out && 'b:0;' !== trim( $value ) ? $value : $out;
	}

	/**
	 * The addresses of one meta value.
	 *
	 * @param array<string,array> $found
	 */
	public static function from_meta( string $key, mixed $value, array &$found ): void {
		$where = 'meta:' . $key;
		if ( '_elementor_data' === $key ) {
			$where = 'elementor';
			if ( is_string( $value ) && '' !== trim( $value ) && ! is_array( json_decode( $value, true ) ) ) {
				self::add_unreadable( $found, $where, 'Elementor data that cannot be read' );
			}
		}
		if ( in_array( $key, self::ADDRESS_META_KEYS, true ) && is_string( $value ) ) {
			self::add_address( $found, $value, $where );
		}
		self::from_value( $value, $where, $found, 0, strtolower( $key ), '_iato_mcp_structured_data' === $key );
	}

	/**
	 * Markup: tags and their attributes, style blocks, JSON-LD, block comments,
	 * shortcodes, and addresses written as text.
	 *
	 * @param array<string,array> $found
	 */
	public static function from_markup( string $html, string $where, array &$found, int $depth ): void {
		if ( '' === $html ) {
			return;
		}
		if ( $depth > self::MAX_DEPTH ) {
			self::add_unreadable( $found, $where, 'markup nested too deeply' );
			return;
		}
		$scan = $html; // What the text scan reads: JSON-LD that was read as data is left out.
		if ( str_contains( $html, '<' ) ) {
			foreach ( self::tags( $html ) as $tag ) {
				$type = '';
				foreach ( $tag['attributes'] as [ $name, $raw ] ) {
					$value = self::decode( $raw );
					self::from_attribute( $tag['tag'], $name, $value, $where, $found, $depth );
					if ( 'type' === $name ) {
						$type = strtolower( trim( $value ) );
					}
					// itemtype="https://schema.org/Recipe" names a vocabulary: nothing loads it.
					if ( in_array( $name, self::VOCABULARY_ATTRIBUTES, true ) && str_contains( $raw, '/' ) ) {
						$scan = str_replace( $raw, str_repeat( ' ', strlen( $raw ) ), $scan );
					}
				}
				$json = 'script' === $tag['tag'] && str_contains( $type, 'ld+json' );
				if ( 'style' !== $tag['tag'] && ! $json ) {
					continue;
				}
				$close = stripos( $html, '</' . $tag['tag'], $tag['end'] );
				$close = false === $close ? strlen( $html ) : $close;
				$inner = (string) substr( $html, $tag['end'], $close - $tag['end'] );
				if ( ! $json ) {
					self::from_css( $inner, $where, $found );
					continue;
				}
				$data = json_decode( $inner, true );
				if ( is_array( $data ) ) {
					self::from_value( $data, $where, $found, $depth + 1, '', true );
					// "@context": "https://schema.org" names a vocabulary, not a link.
					$scan = substr_replace( $scan, str_repeat( ' ', $close - $tag['end'] ), $tag['end'], $close - $tag['end'] );
				}
			}
		}
		$text = self::decode( $scan );
		self::from_text( $text, $where, $found );
		if ( str_contains( $html, '[' ) ) {
			self::from_shortcodes( $text, $where, $found );
		}
		if ( str_contains( $html, '<!-- wp:' ) && function_exists( 'parse_blocks' ) ) {
			foreach ( parse_blocks( $html ) as $block ) {
				if ( is_array( $block ) ) {
					self::from_block( $block, $where, $found, $depth );
				}
			}
		}
	}

	/**
	 * Every start tag and its attributes, read as an HTML tokenizer reads a start tag.
	 * Comments and the text of script and style elements are read as markup too, which
	 * can only find more. A value is returned as written, character references and all.
	 *
	 * @return list<array{tag:string,attributes:list<array{0:string,1:string}>,end:int}>
	 */
	public static function tags( string $html ): array {
		$out = [];
		$n   = strlen( $html );
		$i   = 0;
		while ( false !== ( $lt = strpos( $html, '<', $i ) ) ) {
			$i = $lt + 1;
			if ( $i >= $n || ! ctype_alpha( $html[ $i ] ) ) {
				continue;
			}
			$length = strcspn( $html, " \t\n\f\r/>", $i );
			$tag    = strtolower( substr( $html, $i, $length ) );
			$i     += $length;
			$attributes = [];
			while ( $i < $n ) {
				$i += strspn( $html, " \t\n\f\r/", $i );
				if ( $i >= $n ) {
					break;
				}
				if ( '>' === $html[ $i ] ) {
					++$i;
					break;
				}
				// The first character is part of the name, even "=".
				$start = $i++;
				$i    += strcspn( $html, " \t\n\f\r/>=", $i );
				$name  = strtolower( substr( $html, $start, $i - $start ) );
				$i    += strspn( $html, " \t\n\f\r", $i );
				$value = '';
				if ( $i < $n && '=' === $html[ $i ] ) {
					++$i;
					$i += strspn( $html, " \t\n\f\r", $i );
					if ( $i < $n && ( '"' === $html[ $i ] || "'" === $html[ $i ] ) ) {
						$close = strpos( $html, $html[ $i ], $i + 1 );
						$value = (string) substr( $html, $i + 1, false === $close ? null : $close - $i - 1 );
						$i     = false === $close ? $n : $close + 1;
					} else {
						$length = strcspn( $html, " \t\n\f\r>", $i );
						$value  = substr( $html, $i, $length );
						$i     += $length;
					}
				}
				$attributes[] = [ $name, $value ];
			}
			$out[] = [ 'tag' => $tag, 'attributes' => $attributes, 'end' => min( $i, $n ) ];
		}
		return $out;
	}

	/** @param array<string,array> $found */
	private static function from_attribute( string $tag, string $name, string $value, string $where, array &$found, int $depth ): void {
		if ( 'xmlns' === $name || str_starts_with( $name, 'xmlns:' ) || in_array( $name, self::VOCABULARY_ATTRIBUTES, true ) ) {
			return;
		}
		if ( in_array( $name, self::URL_ATTRIBUTES, true ) ) {
			self::add_address( $found, $value, $where );
		} elseif ( in_array( $name, self::SRCSET_ATTRIBUTES, true ) ) {
			foreach ( self::srcset_addresses( $value ) as $address ) {
				self::add_address( $found, $address, $where );
			}
		} elseif ( 'ping' === $name ) {
			foreach ( preg_split( '/[\s]+/', $value, -1, PREG_SPLIT_NO_EMPTY ) ?: [] as $address ) {
				self::add_address( $found, $address, $where );
			}
		} elseif ( 'style' === $name ) {
			self::from_css( $value, $where, $found );
		} elseif ( 'srcdoc' === $name ) {
			self::from_markup( $value, $where, $found, $depth + 1 );
		} elseif ( 'content' === $name && 'meta' === $tag ) {
			self::from_refresh( $value, $where, $found );
		} elseif ( self::looks_like_address( $value ) ) {
			self::add_address( $found, $value, $where );
		}
		// Any other value with an address inside it is found by from_text().
	}

	/**
	 * <meta http-equiv="refresh" content="0;url=…">, read as the HTML standard reads it:
	 * "url=" may be left out, and a quote ends the address only where it began it.
	 *
	 * @param array<string,array> $found
	 */
	private static function from_refresh( string $value, string $where, array &$found ): void {
		if ( 1 !== preg_match( '/^\s*[0-9.]*\s*[;,]?\s*(?:url\s*=\s*)?(.*)$/is', $value, $m ) ) {
			return;
		}
		$rest = $m[1];
		if ( '' !== $rest && ( '"' === $rest[0] || "'" === $rest[0] ) ) {
			$end  = strpos( $rest, $rest[0], 1 );
			$rest = false === $end ? substr( $rest, 1 ) : substr( $rest, 1, $end - 1 );
		}
		if ( '' !== trim( $rest ) ) {
			self::add_address( $found, $rest, $where );
		}
	}

	/** The addresses of a srcset, split as the HTML standard splits one. @return string[] */
	public static function srcset_addresses( string $value ): array {
		$out = [];
		$n   = strlen( $value );
		$i   = 0;
		while ( $i < $n ) {
			$i += strspn( $value, " \t\n\r\f,", $i );
			if ( $i >= $n ) {
				break;
			}
			$length = strcspn( $value, " \t\n\r\f", $i );
			$url    = substr( $value, $i, $length );
			$i     += $length;
			$bare   = rtrim( $url, ',' );
			if ( '' !== $bare ) {
				$out[] = $bare;
			}
			if ( $bare !== $url ) {
				continue; // A comma ended it: no descriptors.
			}
			$depth = 0;
			for ( ; $i < $n; ++$i ) {
				$c = $value[ $i ];
				if ( '(' === $c ) {
					++$depth;
				} elseif ( ')' === $c ) {
					$depth = max( 0, $depth - 1 );
				} elseif ( ',' === $c && 0 === $depth ) {
					++$i;
					break;
				}
			}
		}
		return $out;
	}

	/** CSS: url(), @import and image-set() targets, and addresses in it, after its escapes. @param array<string,array> $found */
	public static function from_css( string $css, string $where, array &$found ): void {
		if ( '' === $css ) {
			return;
		}
		// Strings as the tokenizer reads them, escapes undone after: image-set( "…" 1x ),
		// @import "…", and any other place a string can be an address.
		foreach ( self::css_strings( $css ) as $string ) {
			$string = self::decode_css( $string );
			if ( 1 === preg_match( '#^[\x00-\x20]*(?:(?:https?|wss?|ftp):|[/\\\\]{2})#i', str_replace( [ "\t", "\n", "\r" ], '', $string ) ) ) {
				self::add_address( $found, $string, $where );
			}
		}
		$css = self::decode_css( $css );
		if ( preg_match_all( '/url\(\s*([\'"]?)(.*?)\1\s*\)/is', $css, $urls ) ) {
			foreach ( $urls[2] as $address ) {
				self::add_address( $found, $address, $where );
			}
		}
		if ( preg_match_all( '/@import\s*([\'"])(.*?)\1/is', $css, $imports ) ) {
			foreach ( $imports[2] as $address ) {
				self::add_address( $found, $address, $where );
			}
		}
		self::from_text( $css, $where, $found );
	}

	/** The contents of a stylesheet's quoted strings, escapes as written. @return string[] */
	private static function css_strings( string $css ): array {
		$out = [];
		$n   = strlen( $css );
		for ( $i = 0; $i < $n; ++$i ) {
			$c = $css[ $i ];
			if ( '\\' === $c ) {
				++$i;
				continue;
			}
			if ( '/' === $c && $i + 1 < $n && '*' === $css[ $i + 1 ] ) {
				$end = strpos( $css, '*/', $i + 2 );
				$i   = false === $end ? $n : $end + 1;
				continue;
			}
			if ( '"' !== $c && "'" !== $c ) {
				continue;
			}
			$string = '';
			for ( ++$i; $i < $n && $css[ $i ] !== $c && "\n" !== $css[ $i ]; ++$i ) {
				if ( '\\' === $css[ $i ] && $i + 1 < $n ) {
					$string .= $css[ $i ] . $css[ $i + 1 ];
					++$i;
					continue;
				}
				$string .= $css[ $i ];
			}
			$out[] = $string;
		}
		return $out;
	}

	/**
	 * Addresses with a host written anywhere in text: "https://host", "//host" and the
	 * like. What follows the slashes ends where prose would end it.
	 *
	 * @param array<string,array> $found
	 */
	public static function from_text( string $text, string $where, array &$found ): void {
		if ( ! str_contains( $text, '/' ) && ! str_contains( $text, '\\' ) && ! str_contains( $text, ':' ) ) {
			return;
		}
		// JSON's escaped slashes, and the namespace names of SVG and MathML.
		$text = str_ireplace( [ '\\/', '\\u002f' ], '/', $text );
		$text = str_ireplace( self::NAMESPACES, ' ', $text );
		// Read as prose, where these spaces end an address, and as a URL parser reads it,
		// which drops tabs and line breaks, and IDNA, which drops invisible characters:
		// "/<tab>/evil.example" is "//evil.example" in a ping or style attribute.
		self::addresses_in_text( str_replace( [ "\xC2\xA0", "\xE2\x80\x8B", "\xE3\x80\x80" ], ' ', $text ), $where, $found );
		$squeezed = preg_replace( '/[\t\n\r]|\p{Cf}/u', '', $text );
		if ( is_string( $squeezed ) && $squeezed !== $text ) {
			self::addresses_in_text( $squeezed, $where, $found );
		}
	}

	/** @param array<string,array> $found */
	private static function addresses_in_text( string $text, string $where, array &$found ): void {
		$special = implode( '|', self::SPECIAL );
		if ( ! preg_match_all( '~(?<![a-z0-9+.\-])(?:(?:([a-z][a-z0-9+.\-]*):)?[/\\\\]{2,}|(' . $special . '):(?=[a-z0-9\[%]))~i', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return;
		}
		foreach ( $matches as $match ) {
			$bare   = isset( $match[2] ) && -1 !== $match[2][1]; // "http:host", no slashes
			$scheme = $bare ? strtolower( $match[2][0] ) : ( isset( $match[1] ) && -1 !== $match[1][1] ? strtolower( $match[1][0] ) : '' );
			if ( '' !== $scheme && ! in_array( $scheme, self::WITH_HOST, true ) ) {
				continue;
			}
			$start     = $match[0][1] + strlen( $match[0][0] );
			$candidate = substr( $text, $start, strcspn( $text, " \t\n\r\f\"'<>()[]{}|^`,;*", $start ) );
			$parsed    = self::authority( $candidate );
			if ( 'unreadable' === $parsed['kind'] && '' === $scheme ) {
				continue; // "// a comment" is no address
			}
			self::add( $found, ( '' !== $scheme ? $scheme . ':' : '' ) . ( $bare ? '' : '//' ) . $candidate, self::with_own( $parsed ), $where );
		}
	}

	/** @param array<string,array> $found */
	private static function from_shortcodes( string $text, string $where, array &$found ): void {
		if ( preg_match_all( '/\[([a-zA-Z0-9_\-]+)([^\[\]]*)\]/', $text, $tags, PREG_SET_ORDER ) ) {
			foreach ( $tags as [ , , $inside ] ) {
				$inside = str_replace( [ "\xC2\xA0", "\xE2\x80\x8B" ], ' ', $inside ); // As shortcode_parse_atts() does.
				preg_match_all( '/([\w-]+)\s*=\s*(?:"([^"]*)"?|\'([^\']*)\'?|([^\s"\']*))/', $inside, $pairs, PREG_SET_ORDER );
				foreach ( $pairs as $pair ) {
					// shortcode_parse_atts() undoes C escapes: "\x2f\x2f" is "//".
					$value = stripcslashes( (string) end( $pair ) );
					$name  = strtolower( $pair[1] );
					if ( in_array( $name, self::SHORTCODE_URL_ATTRIBUTES, true ) || self::is_address_key( $name ) || self::looks_like_address( $value ) ) {
						self::add_address( $found, $value, $where );
						self::add_printed( $found, $value, $where );
					}
				}
			}
		}
		if ( preg_match_all( '#\[embed[^\]]*\](.*?)\[/embed\]#is', $text, $embeds ) ) {
			foreach ( $embeds[1] as $address ) {
				self::add_address( $found, $address, $where );
				self::add_printed( $found, $address, $where );
			}
		}
	}

	/** @param array<string,array> $found */
	private static function from_block( array $block, string $where, array &$found, int $depth ): void {
		if ( is_array( $block['attrs'] ?? null ) && [] !== $block['attrs'] ) {
			self::from_value( $block['attrs'], $where, $found, $depth );
		}
		foreach ( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : [] as $inner ) {
			if ( is_array( $inner ) ) {
				self::from_block( $inner, $where, $found, $depth );
			}
		}
	}

	/**
	 * Data: Elementor's, block attributes, JSON-LD, meta. Every string is read as an
	 * address where it is one, as markup where it holds a tag, and as text.
	 *
	 * @param array<string,array> $found
	 */
	public static function from_value( mixed $value, string $where, array &$found, int $depth, string $key = '', bool $json_ld = false, int $level = 0 ): void {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( is_array( $value ) ) {
			if ( $level > self::MAX_LEVEL ) {
				self::add_unreadable( $found, $where, 'data nested too deeply' );
				return;
			}
			foreach ( $value as $k => $v ) {
				if ( $json_ld && in_array( (string) $k, self::VOCABULARY_KEYS, true ) ) {
					continue;
				}
				self::from_value( $v, $where, $found, $depth, is_string( $k ) ? strtolower( $k ) : $key, $json_ld, $level + 1 );
			}
			return;
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return;
		}
		$trimmed = trim( $value );
		if ( '' !== $trimmed && ( '{' === $trimmed[0] || '[' === $trimmed[0] ) ) {
			$decoded = json_decode( $trimmed, true );
			if ( is_array( $decoded ) ) {
				self::from_value( $decoded, $where, $found, $depth, $key, $json_ld, $level + 1 );
				return;
			}
		}
		// Values end up in attributes, where a browser decodes character references.
		$plain = self::decode( $value );
		if ( self::is_address_key( $key ) || self::looks_like_address( $plain ) ) {
			self::add_address( $found, $plain, $where );
			self::add_printed( $found, $plain, $where );
		}
		if ( str_contains( $value, '<' ) ) {
			self::from_markup( $value, $where, $found, $depth + 1 );
		} else {
			self::from_text( $plain, $where, $found );
			if ( str_contains( $plain, '[' ) ) {
				self::from_shortcodes( $plain, $where, $found );
			}
		}
		if ( str_contains( $key, 'css' ) ) {
			self::from_css( $value, $where, $found );
		}
		// Elementor 4 keeps an element's custom CSS in base64: styles[…].custom_css.raw.
		if ( 'raw' === $key && 1 === preg_match( '#^[A-Za-z0-9+/]+={0,2}$#', $trimmed ) ) {
			$css = base64_decode( $trimmed, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Elementor's own storage.
			if ( is_string( $css ) && '' !== $css && 1 === preg_match( '//u', $css ) ) {
				self::from_css( $css, $where, $found );
			}
		}
		// Elementor's dynamic tags keep their settings URL-encoded inside a shortcode.
		if ( str_contains( $value, '%' ) ) {
			$decoded = rawurldecode( $value );
			if ( $decoded !== $value ) {
				self::from_text( $decoded, $where, $found );
			}
		}
	}

	/**
	 * An address as WordPress's esc_url() prints it, which is how shortcodes, blocks and
	 * page builders put a setting on the page: the characters it does not allow are
	 * dropped, and a value with no colon that does not start with /, # or ? gets
	 * "http://", so "evil.example/a.mp3" and "user@evil.example" are hosts.
	 *
	 * @return array{0:string,1:bool} the address, and whether "http://" was put in front
	 */
	public static function as_printed( string $value ): array {
		$url = str_replace( ' ', '%20', ltrim( $value ) );
		$url = (string) preg_replace( '|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\\x80-\\xff]|i', '', $url );
		if ( '' === $url || str_contains( $url, ':' ) || in_array( $url[0], [ '/', '#', '?' ], true ) || 1 === preg_match( '/^[a-z0-9-]+?\.php/i', $url ) ) {
			return [ $url, false ];
		}
		return [ 'http://' . $url, true ];
	}

	/**
	 * The printed form of a setting, when it differs from the setting. Where WordPress
	 * added "http://", what it made a host of is left alone when it goes nowhere: a
	 * file name ("photo.jpg"), one word with no dot ("about-us/", a relative link in a
	 * URL field), or brackets that are no IPv6 address ("[elementor-tag …]"), which
	 * browsers refuse. A number stays: browsers read "http://3232235777" as an IPv4
	 * address. So does a name that was not ASCII, which may hold a dot of another script.
	 *
	 * @param array<string,array> $found
	 */
	private static function add_printed( array &$found, string $value, string $where ): void {
		[ $printed, $prepended ] = self::as_printed( $value );
		if ( '' === $printed || $printed === $value ) {
			return;
		}
		$classified = self::classify( $printed );
		if ( $prepended && 'unreadable' === $classified['kind'] && '[' === substr( $printed, 7, 1 ) ) {
			return;
		}
		if ( $prepended && 'outside' === $classified['kind'] ) {
			$host   = $classified['host'];
			$labels = explode( '.', $host );
			if ( in_array( (string) end( $labels ), self::FILE_TYPES, true ) ) {
				return;
			}
			if ( 1 === count( $labels ) && 1 === preg_match( '/^[a-z0-9_-]+$/', $host ) && ! str_contains( $host, 'xn--' )
				&& 1 !== preg_match( '/^(?:0x[0-9a-f]*|[0-9]+)$/', $host ) ) {
				return;
			}
		}
		self::add( $found, $printed, $classified, $where );
	}

	/** Keys whose value is an address even when written without a scheme. */
	private static function is_address_key( string $key ): bool {
		return '' !== $key && 1 === preg_match( '/^(?:url|href|link|src|destination|@id|sameas|image|logo)$|(?:_url|_link|_src|url)$/', $key );
	}

	/** A value that is one address with a host: a scheme and a slash, or two slashes. */
	private static function looks_like_address( string $value ): bool {
		$value = trim( str_replace( [ "\t", "\n", "\r" ], '', $value ), "\x00..\x20" );
		return 1 === preg_match( '#^(?:[a-zA-Z][a-zA-Z0-9+.\-]*:[/\\\\]|[/\\\\]{2})#', $value );
	}

	// ── Decoding ──────────────────────────────────────────────────────────

	/**
	 * Character references decoded as a browser decodes them: numeric ones with or
	 * without the semicolon, and every named one HTML5 has, with it. The named ones a
	 * browser also reads without a semicolon are Latin-1 letters and signs, which can
	 * make no scheme, slash or colon.
	 */
	public static function decode( string $text ): string {
		if ( ! str_contains( $text, '&' ) ) {
			return $text;
		}
		$out = preg_replace_callback(
			'/&(?:#[xX]([0-9a-fA-F]+);?|#([0-9]+);?|[a-zA-Z][a-zA-Z0-9]*;)/',
			static function ( array $m ): string {
				// Leading zeros do not count: &#x000000002f; is "/".
				$hex = ltrim( $m[1] ?? '', '0' );
				$dec = ltrim( $m[2] ?? '', '0' );
				if ( '' !== ( $m[1] ?? '' ) ) {
					return self::code_point( strlen( $hex ) > 6 ? 0 : (int) hexdec( '' === $hex ? '0' : $hex ) );
				}
				if ( '' !== ( $m[2] ?? '' ) ) {
					return self::code_point( strlen( $dec ) > 7 ? 0 : (int) $dec );
				}
				return html_entity_decode( $m[0], ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8' );
			},
			$text
		);
		return is_string( $out ) ? $out : $text;
	}

	/** CSS escapes undone: \2f and \/ are both "/". */
	public static function decode_css( string $css ): string {
		if ( ! str_contains( $css, '\\' ) ) {
			return $css;
		}
		$out = preg_replace_callback(
			'/\\\\(?:([0-9a-fA-F]{1,6})(?:\r\n|[ \t\r\n\f])?|(.))/s',
			static fn( array $m ): string => '' !== $m[1] ? self::code_point( (int) hexdec( $m[1] ) ) : $m[2],
			$css
		);
		return is_string( $out ) ? $out : $css;
	}

	/** One code point as UTF-8; what a browser substitutes for one that cannot be. */
	private static function code_point( int $code ): string {
		if ( $code <= 0 || $code > 0x10FFFF || ( $code >= 0xD800 && $code <= 0xDFFF ) ) {
			$code = 0xFFFD;
		}
		if ( $code < 0x80 ) {
			return chr( $code );
		}
		if ( $code < 0x800 ) {
			return chr( 0xC0 | ( $code >> 6 ) ) . chr( 0x80 | ( $code & 0x3F ) );
		}
		if ( $code < 0x10000 ) {
			return chr( 0xE0 | ( $code >> 12 ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
		}
		return chr( 0xF0 | ( $code >> 18 ) ) . chr( 0x80 | ( ( $code >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
	}

	// ── Results ───────────────────────────────────────────────────────────

	/** @param array<string,array> $found */
	private static function add_address( array &$found, string $address, string $where ): void {
		self::add( $found, $address, self::classify( $address ), $where );
	}

	/** classify()'s answer from parse()'s. */
	private static function with_own( array $parsed ): array {
		if ( 'host' !== $parsed['kind'] ) {
			return [ 'kind' => 'relative' === $parsed['kind'] ? 'own' : $parsed['kind'], 'host' => '' ];
		}
		return [ 'kind' => in_array( $parsed['host'], self::own_hosts(), true ) ? 'own' : 'outside', 'host' => $parsed['host'] ];
	}

	/**
	 * Keep an outside or unreadable address, once.
	 *
	 * @param array<string,array> $found
	 */
	private static function add( array &$found, string $address, array $classified, string $where ): void {
		if ( ! in_array( $classified['kind'], [ 'outside', 'unreadable' ], true ) ) {
			return;
		}
		$address = trim( str_replace( [ "\t", "\n", "\r" ], '', $address ) );
		if ( strlen( $address ) > self::MAX_ADDRESS_LENGTH ) {
			$address = substr( $address, 0, self::MAX_ADDRESS_LENGTH ) . '…';
		}
		$key = $classified['kind'] . '|' . $classified['host'] . '|' . $address;
		if ( ! isset( $found[ $key ] ) ) {
			$found[ $key ] = [ 'address' => $address, 'host' => $classified['host'], 'kind' => $classified['kind'], 'where' => $where ];
		}
	}

	/** @param array<string,array> $found */
	private static function add_unreadable( array &$found, string $where, string $what ): void {
		$found[ 'unreadable||' . $where . '|' . $what ] = [ 'address' => '(' . $what . ')', 'host' => '', 'kind' => 'unreadable', 'where' => $where ];
	}
}
