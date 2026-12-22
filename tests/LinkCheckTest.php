<?php
declare( strict_types=1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * 1.25.0: the link check reads a post's outside addresses as a browser would, and
 * matches them against a connection's approved domains. This site is site.example.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class LinkCheckTest extends TestCase {

	/** @return string[] */
	private static function hosts( array $found ): array {
		return array_values( array_unique( array_column( $found, 'host' ) ) );
	}

	protected function setUp(): void {
		require_once __DIR__ . '/stubs-link-check.php';
		require_once IATO_MCP_DIR . 'includes/class-link-check.php';
		IATO_MCP_Link_Check::set_own_hosts( [ 'site.example', 'cdn.site.example' ] );
	}

	/** @return array<string,array{0:string,1:string,2:string}> address, kind, host */
	public static function addresses(): array {
		return [
			'absolute'                      => [ 'https://evil.example/x', 'outside', 'evil.example' ],
			'protocol-relative'             => [ '//evil.example/x', 'outside', 'evil.example' ],
			'backslashes'                   => [ '\\\\evil.example\\x', 'outside', 'evil.example' ],
			'slash then backslash'          => [ '/\\evil.example', 'outside', 'evil.example' ],
			'scheme then backslashes'       => [ 'https:\\\\evil.example', 'outside', 'evil.example' ],
			'scheme with no slashes'        => [ 'https:evil.example', 'outside', 'evil.example' ],
			'scheme with one slash'         => [ 'https:/evil.example', 'outside', 'evil.example' ],
			'case and trailing dot'         => [ 'HTTPS://EVIL.Example./', 'outside', 'evil.example' ],
			'user info'                     => [ 'https://user:pw@evil.example', 'outside', 'evil.example' ],
			'own host as user info'         => [ 'https://site.example@evil.example/', 'outside', 'evil.example' ],
			'two at signs'                  => [ 'https://a@site.example@evil.example/', 'outside', 'evil.example' ],
			'port'                          => [ 'https://evil.example:8443/x', 'outside', 'evil.example' ],
			'empty port'                    => [ 'https://evil.example:/x', 'outside', 'evil.example' ],
			'backslash ends the host'       => [ 'https://evil.example\\@site.example', 'outside', 'evil.example' ],
			'own site with a fragment'      => [ 'https://site.example#@evil.example', 'own', 'site.example' ],
			'own site after a question'     => [ 'https://site.example?@evil.example', 'own', 'site.example' ],
			'lookalike suffix'              => [ 'https://site.example.attacker.net/', 'outside', 'site.example.attacker.net' ],
			'percent-encoded host'          => [ 'https://ev%69l.example/', 'outside', 'evil.example' ],
			'tab inside the scheme'         => [ "ht\ttps://evil.example", 'outside', 'evil.example' ],
			'line break inside the host'    => [ "https://evil.\nexample", 'outside', 'evil.example' ],
			'leading spaces'                => [ "  \x01https://evil.example", 'outside', 'evil.example' ],
			'international name'            => [ 'https://bücher.example/', 'outside', 'xn--bcher-kva.example' ],
			'fullwidth dot'                 => [ "https://evil\u{FF0E}example/", 'outside', 'evil.example' ],
			'IPv6'                          => [ 'http://[::1]:80/', 'outside', '[::1]' ],
			'IPv4'                          => [ 'http://127.0.0.1/', 'outside', '127.0.0.1' ],
			'ftp'                           => [ 'ftp://files.example/a', 'outside', 'files.example' ],
			'websocket'                     => [ 'wss://socket.example/', 'outside', 'socket.example' ],
			'own site'                      => [ 'https://site.example/page/', 'own', 'site.example' ],
			'own site, other case'          => [ 'HTTP://Site.Example./x', 'own', 'site.example' ],
			'own CDN'                       => [ '//cdn.site.example/a.jpg', 'own', 'cdn.site.example' ],
			'subdomain of own is outside'   => [ 'https://www.site.example/', 'outside', 'www.site.example' ],
			'relative'                      => [ '/about/', 'own', '' ],
			'relative file'                 => [ 'about.html', 'own', '' ],
			'query'                         => [ '?p=1', 'own', '' ],
			'fragment'                      => [ '#top', 'none', '' ],
			'mail'                          => [ 'mailto:a@evil.example', 'none', '' ],
			'phone'                         => [ 'tel:+15551234', 'none', '' ],
			'inline image'                  => [ 'data:image/png;base64,AAAA', 'none', '' ],
			'empty'                         => [ '', 'none', '' ],
			'javascript'                    => [ 'javascript:alert(1)', 'unreadable', '' ],
			'javascript with a tab'         => [ "java\tscript:alert(1)", 'unreadable', '' ],
			'an app scheme'                 => [ 'intent://evil.example#Intent;end', 'unreadable', '' ],
			'a port that is not a number'   => [ 'https://evil.example:80a/', 'unreadable', '' ],
			'a space in the host'           => [ 'https://evil example/', 'unreadable', '' ],
			'an unclosed IPv6'              => [ 'https://[::1/', 'unreadable', '' ],
			'nothing after the slashes'     => [ 'https://', 'none', '' ],
			'a host of dots'                => [ 'https://../', 'unreadable', '' ],
		];
	}

	#[DataProvider( 'addresses' )]
	public function test_classify( string $address, string $kind, string $host ): void {
		$got = IATO_MCP_Link_Check::classify( $address );
		// The cases with a host outside ASCII expect intl, which maps names as browsers do.
		if ( 1 === preg_match( '/[^\x00-\x7F]/', $address ) && ! function_exists( 'idn_to_ascii' ) ) {
			if ( class_exists( '\WpOrg\Requests\IdnaEncoder' ) ) {
				// WordPress's own encoder: a full-width dot stays inside a label, so the host
				// can differ from the browser's, and it is still an outside host.
				$this->assertSame( 'outside', $got['kind'] );
				$this->assertStringStartsWith( 'xn--', $got['host'] );
			} else {
				$this->assertSame( [ 'kind' => 'unreadable', 'host' => '' ], $got, 'a name that cannot be converted is not approved' );
			}
			return;
		}
		$this->assertSame( [ 'kind' => $kind, 'host' => $host ], $got );
	}

	public function test_host_matching(): void {
		$list = [ 'example.com', '*.news.example' ];
		$this->assertTrue( IATO_MCP_Link_Check::host_matches( 'example.com', $list ) );
		$this->assertFalse( IATO_MCP_Link_Check::host_matches( 'www.example.com', $list ), 'an exact name covers no subdomain' );
		$this->assertFalse( IATO_MCP_Link_Check::host_matches( 'example.com.attacker.net', $list ) );
		$this->assertFalse( IATO_MCP_Link_Check::host_matches( 'badexample.com', $list ) );
		$this->assertTrue( IATO_MCP_Link_Check::host_matches( 'www.news.example', $list ) );
		$this->assertTrue( IATO_MCP_Link_Check::host_matches( 'a.b.news.example', $list ) );
		$this->assertFalse( IATO_MCP_Link_Check::host_matches( 'news.example', $list ), '*. covers subdomains only' );
		$this->assertFalse( IATO_MCP_Link_Check::host_matches( 'fakenews.example', $list ) );
		$this->assertFalse( IATO_MCP_Link_Check::host_matches( 'news.example.attacker.net', $list ) );
	}

	public function test_entries(): void {
		$this->assertSame( 'example.com', IATO_MCP_Link_Check::normalize_entry( ' Example.COM. ' ) );
		$this->assertSame( 'www.example.com', IATO_MCP_Link_Check::normalize_entry( 'https://www.Example.com/path?q=1' ) );
		$this->assertSame( 'example.com', IATO_MCP_Link_Check::normalize_entry( 'example.com:8080' ) );
		$this->assertSame( 'example.com', IATO_MCP_Link_Check::normalize_entry( 'example.com/news/' ) );
		$this->assertSame( '*.example.com', IATO_MCP_Link_Check::normalize_entry( '*.Example.com' ) );
		$idna = function_exists( 'idn_to_ascii' ) || class_exists( '\WpOrg\Requests\IdnaEncoder' );
		$this->assertSame( $idna ? 'xn--bcher-kva.example' : null, IATO_MCP_Link_Check::normalize_entry( 'bücher.example' ), 'refused when it cannot be converted' );
		$this->assertNull( IATO_MCP_Link_Check::normalize_entry( '*.com' ), 'a whole top-level domain' );
		$this->assertNull( IATO_MCP_Link_Check::normalize_entry( '*.*.example.com' ) );
		$this->assertNull( IATO_MCP_Link_Check::normalize_entry( 'exa*mple.com' ) );
		$this->assertNull( IATO_MCP_Link_Check::normalize_entry( 'exa mple.com' ) );
		$this->assertNull( IATO_MCP_Link_Check::normalize_entry( '' ) );
		$this->assertNull( IATO_MCP_Link_Check::normalize_entry( 'javascript:alert(1)' ) );
	}

	/** @return array<string,array{0:string,1:string[]}> markup, the hosts found ('' for one that cannot be read) */
	public static function markup(): array {
		return [
			'link'                       => [ '<p><a href="https://evil.example/a">x</a></p>', [ 'evil.example' ] ],
			'iframe'                     => [ '<iframe src="https://video.example/embed/1"></iframe>', [ 'video.example' ] ],
			'image'                      => [ '<img src="//img.example/a.jpg" alt="">', [ 'img.example' ] ],
			'srcset'                     => [ '<img src="/a.jpg" srcset="https://a.example/1.jpg 1x, //b.example/2.jpg 2x,https://c.example/3,4.jpg 3x">', [ 'a.example', 'b.example', 'c.example' ] ],
			'picture source'             => [ '<picture><source srcset="https://p.example/a.webp"></picture>', [ 'p.example' ] ],
			'form'                       => [ '<form action="https://collect.example/x" method="post"><button formaction="//other.example">Go</button></form>', [ 'collect.example', 'other.example' ] ],
			'video'                      => [ '<video poster="https://poster.example/p.jpg"><source src="https://media.example/v.mp4"><track src="https://subs.example/t.vtt"></video>', [ 'poster.example', 'media.example', 'subs.example' ] ],
			'object and param'           => [ '<object data="https://obj.example/x"><param name="movie" value="https://param.example/m"></object>', [ 'obj.example', 'param.example' ] ],
			'ping'                       => [ '<a href="/x" ping="https://track.example/p https://track2.example/q">x</a>', [ 'track.example', 'track2.example' ] ],
			'data attribute'             => [ '<div data-bg="//lazy.example/bg.jpg"></div>', [ 'lazy.example' ] ],
			'svg use and xlink'          => [ '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><use href="https://sprite.example/s.svg#a"/><image xlink:href="https://svgimg.example/i.png"/></svg>', [ 'sprite.example', 'svgimg.example' ] ],
			'meta refresh'               => [ '<meta http-equiv="refresh" content="0; url=https://refresh.example/">', [ 'refresh.example' ] ],
			'inline style'               => [ '<div style="background:url(\'https://style.example/b.png\')">x</div>', [ 'style.example' ] ],
			'css escape'                 => [ '<div style="background:url(\\68ttps://escaped.example/b.png)">x</div>', [ 'escaped.example' ] ],
			'style block import'         => [ '<style>@import "https://import.example/a.css"; .a{background:url(//bg.example/x.png)}</style>', [ 'import.example', 'bg.example' ] ],
			'style block escape'         => [ '<style>.a{background:url(\\2f\\2f escaped2.example/x.png)}</style>', [ 'escaped2.example' ] ],
			'json-ld'                    => [ '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","url":"https://jsonld.example/a","image":"//jsonimg.example/i.jpg"}</script>', [ 'jsonld.example', 'jsonimg.example' ] ],
			'broken json-ld is text'     => [ '<script type="application/ld+json">{"url":"https://broken.example/",</script>', [ 'broken.example' ] ],
			'srcdoc'                     => [ '<iframe srcdoc="&lt;img src=&quot;https://srcdoc.example/a.png&quot;&gt;"></iframe>', [ 'srcdoc.example' ] ],
			'unquoted'                   => [ '<a href=https://unquoted.example/x>x</a>', [ 'unquoted.example' ] ],
			'upper case'                 => [ '<A HREF="//upper.example">x</A>', [ 'upper.example' ] ],
			'slash between attributes'   => [ '<img/src="https://slash.example/a.png"/>', [ 'slash.example' ] ],
			'named references'           => [ '<a href="https&colon;&sol;&sol;named.example/">x</a>', [ 'named.example' ] ],
			'numeric references'         => [ '<a href="&#104;ttps&#58//numeric.example/">x</a>', [ 'numeric.example' ] ],
			'hex references'             => [ '<a href="&#x68;ttps&#x3a;&#x2f;&#x2f;hex.example/">x</a>', [ 'hex.example' ] ],
			'javascript'                 => [ '<a href="java&#x09;script:alert(1)">x</a>', [ '' ] ],
			'handler with an address'    => [ '<a href="/x" onclick="location=\'https://handler.example/\'">x</a>', [ 'handler.example' ] ],
			'text address'               => [ '<p>Read https://text.example/story today.</p>', [ 'text.example' ] ],
			'text address with nbsp'     => [ "<p>See https://nbsp.example\u{00A0}now</p>", [ 'nbsp.example' ] ],
			'commented out'              => [ '<!-- <a href="https://comment.example/">x</a> -->', [ 'comment.example' ] ],
			'embed shortcode'            => [ '[embed]https://www.youtube.example/watch?v=1[/embed]', [ 'www.youtube.example' ] ],
			'audio shortcode'            => [ '[audio mp3="//audio.example/a.mp3"]', [ 'audio.example' ] ],
			'shortcode without a scheme' => [ '[video src="cdn.attacker.example/v.mp4"]', [ 'cdn.attacker.example' ] ],
			'autoembed line'             => [ "<p>Intro</p>\nhttps://vimeo.example/123\n<p>More</p>", [ 'vimeo.example' ] ],
			'block attributes'           => [ '<!-- wp:image {"url":"https://block.example/a.jpg"} /-->', [ 'block.example' ] ],
			'own site only'              => [ '<a href="https://site.example/a">a</a><img src="/wp-content/uploads/a.jpg" srcset="//cdn.site.example/a-300.jpg 300w"><a href="#x">x</a><a href="mailto:me@site.example">m</a>', [] ],
			'namespaces only'            => [ '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><path d="M0 0"/></svg>', [] ],
			'lookalike suffix'           => [ '<a href="https://site.example.attacker.net/">x</a>', [ 'site.example.attacker.net' ] ],
			'own site as user info'      => [ '<a href="https://site.example@evil.example/">x</a>', [ 'evil.example' ] ],
		];
	}

	/**
	 * What the independent review of 1.25.0 found: addresses the collector missed, and
	 * text it held a post for although nothing there loads.
	 *
	 * @return array<string,array{0:string,1:string[]}> markup, the hosts found
	 */
	public static function reviewed(): array {
		// Without an IDNA library the address with the zero-width space cannot be read either.
		$idna = function_exists( 'idn_to_ascii' ) || class_exists( '\WpOrg\Requests\IdnaEncoder' );
		return [
			'shortcode src with no scheme'     => [ '[audio src="evil.example/a.mp3"]', [ 'evil.example' ] ],
			'embed with no scheme'             => [ '[embed]evil.example[/embed]', [ 'evil.example' ] ],
			'shortcode hex escapes'            => [ '[audio src="\x2f\x2fevil.example/a.mp3"]', [ 'evil.example' ] ],
			'shortcode octal escapes'          => [ '[audio mp3="\057\057evil.example/a.mp3"]', [ 'evil.example' ] ],
			'textarea and a line break'        => [ '<textarea><a title="</textarea><img src="/&#10;/evil.example/x.png">', [ 'evil.example' ] ],
			'hex reference with zeros'         => [ '<img src="&#x0000002f;&#x0000002f;evil.example/x.png">', [ 'evil.example' ] ],
			'decimal reference with zeros'     => [ '<img src="&#000000047;&#000000047;evil.example/x.png">', [ 'evil.example' ] ],
			'named line break'                 => [ '<a href="/&NewLine;/evil.example">x</a>', [ 'evil.example' ] ],
			'raw tab between the slashes'      => [ "<img src=\"/\t/evil.example/x.png\">", [ 'evil.example' ] ],
			'comment that swallows a tag'      => [ '<!-- <x a=" --><a href="/&#9;/evil.example">x</a><!-- " -->', [ 'evil.example' ] ],
			'refresh with no url='             => [ '<meta http-equiv="refresh" content="0;https:evil.example">', [ 'evil.example' ] ],
			'refresh with a quote'             => [ '<meta http-equiv="refresh" content="0;url=//site.example\'x@evil.example/">', [ 'evil.example' ] ],
			'image-set string with user info'  => [ '<style>a{background:image-set(\'//site.example"x@evil.example/a.png\' 1x)}</style>', [ 'evil.example' ] ],
			'image-set with no slashes'        => [ '<style>a{background:image-set("http:evil.example/a.png" 1x)}</style>', [ 'evil.example' ] ],
			'zero-width space in a host'       => [ "<style>a{background:image-set(\"//site.example\u{200B}.evil.example/a.png\" 1x)}</style>", $idna ? [ 'site.example.evil.example' ] : [ '', 'site.example.evil.example' ] ],
			'@import with no space'            => [ '<style>@import"//evil.example/x.css";</style>', [ 'evil.example' ] ],
			'@import after a comment'          => [ "<style>@import/**/'http:evil.example/x.css';</style>", [ 'evil.example' ] ],
			'svg set'                          => [ '<svg><a><set attributeName="href" to="http:evil.example"/><text>x</text></a></svg>', [ 'evil.example' ] ],
			'navigation link with no scheme'   => [ '<!-- wp:navigation-link {"label":"x","url":"evil.example"} /-->', [ 'evil.example' ] ],
			'navigation link with user info'   => [ '<!-- wp:navigation-link {"label":"x","url":"site.example@evil.example"} /-->', [ 'evil.example' ] ],
			'prose naming the schemes'         => [ '<p>Start every address with http:// or https:// as needed.</p>', [] ],
			'placeholder in braces'            => [ '<p>Call <code>https://{your-domain}/wp-json/</code></p>', [] ],
			'placeholder in angle brackets'    => [ '<pre>curl https://&lt;your-site&gt;/wp-json/</pre>', [] ],
			'wildcard in text'                 => [ '<p>Allow https://*.example.com in CSP</p>', [] ],
			'microdata itemtype'               => [ '<div itemscope itemtype="https://schema.org/Recipe"><span itemprop="name">Pie</span></div>', [] ],
			'rdfa vocab'                       => [ '<div vocab="https://schema.org/" typeof="Person">x</div>', [] ],
			'webcal to the own site'           => [ '<a href="webcal://site.example/events.ics">Subscribe</a>', [] ],
			'feed to the own site'             => [ '<a href="feed:https://site.example/feed/">RSS</a>', [] ],
			'urn citation'                     => [ '<blockquote cite="urn:isbn:0451450523">q</blockquote>', [] ],
			'webcal elsewhere'                 => [ '<a href="webcal://cal.example/e.ics">x</a>', [ 'cal.example' ] ],
			'feed elsewhere'                   => [ '<a href="feed:https://feed.example/rss">x</a>', [ 'feed.example' ] ],
		];
	}

	#[DataProvider( 'reviewed' )]
	public function test_reviewed( string $html, array $hosts ): void {
		$found = [];
		IATO_MCP_Link_Check::from_markup( $html, 'content', $found, 0 );
		$this->assertEqualsCanonicalizing( $hosts, self::hosts( $found ), (string) json_encode( array_values( $found ) ) );
	}

	/** Elementor settings are printed through esc_url(): what that makes of them counts. */
	public function test_settings_as_printed(): void {
		$this->assertSame( [ 'http://evil.example/x', true ], IATO_MCP_Link_Check::as_printed( 'evil.example/x' ) );
		$this->assertSame( [ '/about/', false ], IATO_MCP_Link_Check::as_printed( '/about/' ) );
		$this->assertSame( [ 'index.php?p=1', false ], IATO_MCP_Link_Check::as_printed( 'index.php?p=1' ) );
		$this->assertSame( [ 'https://evil.example/', false ], IATO_MCP_Link_Check::as_printed( "https://evil.example/\x01" ) );
		$cases = [
			'a host and a path'       => [ [ 'link' => [ 'url' => 'evil.example/go' ] ], [ 'evil.example' ] ],
			'a backslash'             => [ [ 'link' => [ 'url' => '/\\evil.example/' ] ], [ 'evil.example' ] ],
			'no slashes'              => [ [ 'link' => [ 'url' => 'http:evil.example' ] ], [ 'evil.example' ] ],
			'a number is an address'  => [ [ 'link' => [ 'url' => '3232235777' ] ], [ '3232235777' ] ],
			'a relative slug'         => [ [ 'link' => [ 'url' => 'about-us/' ] ], [] ],
			'a file name'             => [ [ 'link' => [ 'url' => 'contact.html' ] ], [] ],
			'an empty link'           => [ [ 'link' => [ 'url' => 'https://' ] ], [] ],
			'a dynamic tag'           => [ [ '__dynamic__' => [ 'link' => '[elementor-tag id="a1" name="post-url" settings="%7B%7D"]' ] ], [] ],
			'a ping attribute'        => [ [ 'link' => [ 'url' => '/', 'custom_attributes' => "ping|/\t/evil.example" ] ], [ 'evil.example' ] ],
			'a style attribute'       => [ [ '_attributes' => "style|background-image:url('/&#9;/evil.example/x.png')" ], [ 'evil.example' ] ],
			'custom CSS image-set'    => [ [ 'custom_css' => "selector{background-image:image-set('//site.example\"x@evil.example/a.png' 1x)}" ], [ 'evil.example' ] ],
		];
		foreach ( $cases as $label => [ $settings, $hosts ] ) {
			$found = [];
			IATO_MCP_Link_Check::from_meta( '_elementor_data', (string) json_encode( [ [ 'id' => 'a1', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => $settings ] ] ), $found );
			$this->assertEqualsCanonicalizing( $hosts, self::hosts( $found ), $label . ': ' . json_encode( array_values( $found ) ) );
		}
	}

	/** Elementor 4 keeps a class's custom CSS in base64. */
	public function test_atomic_custom_css(): void {
		$css   = base64_encode( '.e-x{background:url(https://atomic-css.example/a.png)}' );
		$tree  = [ [ 'id' => 'b1', 'elType' => 'widget', 'widgetType' => 'e-heading', 'settings' => [], 'styles' => [ 'e-b1' => [ 'id' => 'e-b1', 'type' => 'class', 'variants' => [ [ 'meta' => [ 'breakpoint' => 'desktop', 'state' => null ], 'props' => [], 'custom_css' => [ 'raw' => $css ] ] ] ] ] ] ];
		$found = [];
		IATO_MCP_Link_Check::from_meta( '_elementor_data', (string) json_encode( $tree ), $found );
		$this->assertSame( [ 'atomic-css.example' ], self::hosts( $found ) );
	}

	public function test_product_url_meta(): void {
		$found = [];
		IATO_MCP_Link_Check::from_meta( '_product_url', 'https://shop.example/buy', $found );
		$this->assertSame( [ 'shop.example' ], self::hosts( $found ) );
	}

	/** A site at www. also owns the bare name, and the reverse. */
	public function test_www_and_the_bare_name_are_the_site(): void {
		IATO_Test_OAuth_State::$home_url = 'https://www.own.example';
		IATO_MCP_Link_Check::set_own_hosts( null );
		$own = IATO_MCP_Link_Check::own_hosts();
		$this->assertContains( 'www.own.example', $own );
		$this->assertContains( 'own.example', $own );
		$this->assertNotContains( 'www.www.own.example', $own );
		IATO_Test_OAuth_State::$home_url = 'https://own.example';
		IATO_MCP_Link_Check::set_own_hosts( null );
		$this->assertContains( 'www.own.example', IATO_MCP_Link_Check::own_hosts() );
		$this->assertSame( 'outside', IATO_MCP_Link_Check::classify( 'https://cdn.own.example/a.png' )['kind'], 'other subdomains are not the site' );
	}

	#[DataProvider( 'markup' )]
	public function test_markup( string $html, array $hosts ): void {
		$found = [];
		IATO_MCP_Link_Check::from_markup( $html, 'content', $found, 0 );
		$this->assertEqualsCanonicalizing( $hosts, self::hosts( $found ), (string) json_encode( array_values( $found ) ) );
	}

	public function test_elementor_data(): void {
		$tree = [
			[
				'elType'   => 'container',
				'settings' => [ 'background_image' => [ 'url' => 'https://site.example/wp-content/uploads/bg.jpg', 'id' => 5 ] ],
				'elements' => [
					[ 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [ 'link' => [ 'url' => '//button.example/go', 'is_external' => 'on' ] ] ],
					[ 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => [ 'editor' => '<p><a href="https://editor.example/">x</a></p>' ] ],
					[ 'elType' => 'widget', 'widgetType' => 'html', 'settings' => [ 'html' => '<iframe src="https://htmlwidget.example/e"></iframe>' ] ],
					[ 'elType' => 'widget', 'widgetType' => 'image', 'settings' => [ 'image' => [ 'url' => 'https:\\\\imgwidget.example/a.png', 'id' => '' ], 'custom_css' => 'selector{background:url(//css.example/x.png)}' ] ],
					[ 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ '__dynamic__' => [ 'link' => '[elementor-tag id="a1" name="internal-url" settings="%7B%22url%22%3A%22https%3A%2F%2Fdynamic.example%2F%22%7D"]' ] ] ],
					[ 'elType' => 'widget', 'widgetType' => 'e-button', 'settings' => [ 'link' => [ '$$type' => 'link', 'value' => [ 'destination' => [ '$$type' => 'url', 'value' => 'https://atomic.example/' ] ] ] ] ],
					[ 'elType' => 'widget', 'widgetType' => 'video', 'settings' => [ 'youtube_url' => 'www.youtube.example/watch?v=1' ] ],
					[ 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [ 'link' => [ 'url' => 'contact.html' ] ] ],
					[ 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [ 'link' => [ 'url' => 'about-us/' ] ] ],
				],
			],
		];
		$found = [];
		IATO_MCP_Link_Check::from_meta( '_elementor_data', (string) json_encode( $tree ), $found );
		$hosts = array_values( array_unique( array_column( $found, 'host' ) ) );
		$this->assertEqualsCanonicalizing( [ 'button.example', 'editor.example', 'htmlwidget.example', 'imgwidget.example', 'css.example', 'dynamic.example', 'atomic.example', 'www.youtube.example' ], $hosts );
		$this->assertSame( [ 'elementor' ], array_values( array_unique( array_column( $found, 'where' ) ) ) );
	}

	public function test_elementor_data_that_cannot_be_read(): void {
		$found = [];
		IATO_MCP_Link_Check::from_meta( '_elementor_data', '[{"elType":"widget","settings":{"link":{"url":"https://x.example"', $found );
		$this->assertContains( 'unreadable', array_column( $found, 'kind' ) );
	}

	public function test_deep_elementor_data_is_read(): void {
		$node = [ 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [ 'link' => [ 'url' => 'https://deep.example/' ] ] ];
		for ( $i = 0; $i < 40; $i++ ) {
			$node = [ 'elType' => 'container', 'settings' => [], 'elements' => [ $node ] ];
		}
		$found = [];
		IATO_MCP_Link_Check::from_meta( '_elementor_data', (string) json_encode( [ $node ] ), $found );
		$this->assertSame( [ 'deep.example' ], self::hosts( $found ) );
	}

	public function test_structured_data_skips_the_vocabulary(): void {
		$found = [];
		IATO_MCP_Link_Check::from_meta( '_iato_mcp_structured_data', '{"@context":{"@vocab":"https://schema.org/"},"@type":"Organization","sameAs":["https://social.example/me"],"logo":"https://logo.example/l.png"}', $found );
		$this->assertEqualsCanonicalizing( [ 'social.example', 'logo.example' ], self::hosts( $found ) );
	}

	public function test_address_meta(): void {
		$found = [];
		IATO_MCP_Link_Check::from_meta( '_yoast_wpseo_canonical', 'https://canonical.example/a', $found );
		IATO_MCP_Link_Check::from_meta( '_links_to', '//redirect.example/', $found );
		IATO_MCP_Link_Check::from_meta( 'enclosure', "https://podcast.example/e.mp3\n1234\naudio/mpeg", $found );
		$this->assertEqualsCanonicalizing( [ 'canonical.example', 'redirect.example', 'podcast.example' ], self::hosts( $found ) );
	}

	public function test_collect_post_reads_content_excerpt_and_meta(): void {
		IATO_Test_Link_WP::$posts[7] = (object) [ 'ID' => 7, 'post_content' => '<a href="https://stored.example/">x</a>', 'post_excerpt' => 'See //excerpt.example/' ];
		IATO_Test_Link_WP::set_meta( 7, [
			'_elementor_data'   => [ '[{"elType":"widget","settings":{"link":{"url":"https://el.example/"}}}]' ],
			'_edit_lock'        => [ '1700000000:1' ],
			'_some_plugin_url'  => [ 'https://private-meta.example/' ],
			'public_field'      => [ serialize( [ 'link' => 'https://public.example/' ] ) ],
			'_wp_page_template' => [ 'default' ],
		] );
		$stored = IATO_MCP_Link_Check::collect_post( 7 );
		$this->assertEqualsCanonicalizing( [ 'stored.example', 'excerpt.example', 'el.example', 'public.example' ], self::hosts( $stored ), 'protected meta outside the list is not read' );
		$about = IATO_MCP_Link_Check::collect_post( 7, '<a href="https://new.example/">x</a>', '' );
		$this->assertEqualsCanonicalizing( [ 'new.example', 'el.example', 'public.example' ], self::hosts( $about ), 'the content about to be saved replaces the stored' );
	}

	public function test_serialized_objects_are_not_made(): void {
		IATO_Test_Link_WP::$posts[8] = (object) [ 'ID' => 8, 'post_content' => '', 'post_excerpt' => '' ];
		IATO_Test_Link_WP::set_meta( 8, [ 'public_field' => [ 'O:16:"IATO_Test_Wakeup":1:{s:3:"url";s:24:"https://object.example/x";}' ] ] );
		IATO_Test_Wakeup::$woken     = false;
		$found                       = IATO_MCP_Link_Check::collect_post( 8 );
		$this->assertFalse( IATO_Test_Wakeup::$woken );
		$this->assertSame( [ 'object.example' ], self::hosts( $found ) );
	}

	public function test_unapproved_and_summary(): void {
		$found = [];
		IATO_MCP_Link_Check::from_markup( '<a href="https://ok.example/">a</a><a href="https://www.news.example/">b</a><a href="https://bad.example/">c</a><a href="javascript:x">d</a>', 'content', $found, 0 );
		$left = IATO_MCP_Link_Check::unapproved( array_values( $found ), [ 'ok.example', '*.news.example' ] );
		$this->assertSame( [ 'bad.example', '' ], array_column( $left, 'host' ) );
		$this->assertSame( [ 'bad.example', '1 address that cannot be read' ], IATO_MCP_Link_Check::summary( $left ) );
	}

	public function test_long_addresses_are_shortened(): void {
		$found = [];
		IATO_MCP_Link_Check::from_markup( '<a href="https://long.example/' . str_repeat( 'a', 1000 ) . '">x</a>', 'content', $found, 0 );
		$this->assertLessThan( 320, strlen( array_values( $found )[0]['address'] ) );
	}

	public function test_nested_markup_has_a_limit(): void {
		$html = '<a href="https://inner.example/">x</a>';
		for ( $i = 0; $i < 10; $i++ ) {
			$html = '<iframe srcdoc="' . htmlspecialchars( $html, ENT_QUOTES ) . '"></iframe>';
		}
		$found = [];
		IATO_MCP_Link_Check::from_markup( $html, 'content', $found, 0 );
		$this->assertContains( 'inner.example', array_column( $found, 'host' ), 'the text scan still sees it' );
	}

	public function test_a_post_that_cannot_be_read_is_not_approved(): void {
		IATO_Test_Link_WP::$posts[9] = (object) [
			'ID'           => 9,
			'post_content' => new class() {
				public function __toString(): string {
					throw new RuntimeException( 'broken' );
				}
			},
		];
		$left = IATO_MCP_Link_Check::unapproved_in_post( 9, [ 'ok.example' ] );
		$this->assertSame( [ 'unreadable' ], array_column( $left, 'kind' ) );
		$this->assertSame( [ '1 address that cannot be read' ], IATO_MCP_Link_Check::summary( $left ) );

		IATO_Test_Link_WP::$posts[10] = (object) [ 'ID' => 10, 'post_content' => '<a href="https://ok.example/">a</a>', 'post_excerpt' => '' ];
		$this->assertSame( [], IATO_MCP_Link_Check::unapproved_in_post( 10, [ 'ok.example' ] ) );
		$this->assertSame( [ 'more.example' ], array_column( IATO_MCP_Link_Check::unapproved_in_post( 10, [ 'ok.example' ], null, null, [ 'content' => '<img src="//more.example/i.png">' ] ), 'host' ), 'markup given as well as stored' );
	}

	public function test_an_address_copied_from_an_email_is_a_domain(): void {
		$this->assertSame( 'evil.example', IATO_MCP_Link_Check::normalize_entry( 'evil[.]example' ) );
		$this->assertSame( 'evil.example', IATO_MCP_Link_Check::normalize_entry( 'https[:]//evil[.]example/x' ) );
		$this->assertSame( '*.evil.example', IATO_MCP_Link_Check::normalize_entry( '*.evil[.]example' ) );
		$this->assertSame( 'evil[.]example  https[:]//evil[.]example/x', IATO_MCP_Connection_Notices::defanged( 'evil.example' ) . '  ' . IATO_MCP_Connection_Notices::defanged( 'https://evil.example/x' ) );
	}
}
