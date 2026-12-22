<?php
/**
 * What each connection may do (1.23.0). Every rule is here, and the dispatcher
 * (IATO_MCP_Server::run_tool()) asks before anything runs.
 *
 * A policy only removes access. The site's tool switches and the WordPress user's
 * capabilities are checked as before, whatever it says.
 *
 * Order of a call:
 *   1. refuse_connection()  the policy can be read and the connection is not paused
 *   2. (the dispatcher)     the tool is switched on for the site
 *   3. refuse_tool()        the tool is on this connection's list
 *   4. begin_call()         for the two presets with post limits: the capability on the
 *                           target, then ownership, the lock, the post type and the
 *                           arguments, then the publish rules and the day's limit
 *   5. end_call()           always, whatever the handler did
 *
 * Behind that, IATO_MCP_Auth::require_cap() and require_read_post() ask
 * object_refusal() about every post a handler touches, so a tool that reaches a post
 * the resolver did not name is still stopped.
 *
 * @package IATO_MCP
 */

defined( 'ABSPATH' ) || exit;

class IATO_MCP_Connection_Policy {

	public const FULL             = 'full';
	public const READ_ONLY        = 'read_only';
	public const DRAFTS_ONLY      = 'drafts_only';
	public const PUBLISH_AND_LOCK = 'publish_and_lock';

	public const PRESETS = [ self::FULL, self::READ_ONLY, self::DRAFTS_ONLY, self::PUBLISH_AND_LOCK ];

	/**
	 * What a missing or unknown preset becomes: make(), IATO_MCP_OAuth::approve() and
	 * IATO_MCP_Connections_Admin::policy_from_form() fall back to it. Never Full access.
	 * The OAuth approval screen also starts on it for apps other than Claude and ChatGPT.
	 */
	public const DEFAULT_PRESET = self::DRAFTS_ONLY;

	/**
	 * What the OAuth approval screen starts on for Claude and ChatGPT (1.23.1), chosen by
	 * where the client sends the code (IATO_MCP_OAuth::screen_preset()). Only the screen
	 * uses it: an approval that names no preset still gets DEFAULT_PRESET.
	 */
	public const NEW_CONNECTION_PRESET = self::FULL;

	/** Bumped when the stored shape changes. A policy of any other version is refused. */
	private const VERSION = 1;

	/** The meta keys update_post_meta starts with under the two presets with post limits. */
	public const DEFAULT_META_KEYS = [ '_yoast_wpseo_primary_category' ];

	public const DEFAULT_DAILY_LIMIT = 1;
	public const MAX_DAILY_LIMIT     = 1000;

	/** Seconds a write waits for this connection's other write, and how long a write may hold its turn. */
	private const BUSY_WAIT = 10;
	private const BUSY_HOLD = 120;

	/** What the two presets with post limits start with. An administrator can add to it. */
	private const POST_TOOLS = [
		'get_site_info',
		'get_posts',
		'get_post',
		'search_posts',
		'get_page_builder',
		'get_terms',
		'get_media',
		'get_seo_data',
		'create_post',
		'update_post',
		'update_post_content_patch',
		'update_seo_data',
		'assign_term',
		'update_taxonomy',
		'set_featured_image',
		'update_alt_text',
		'create_media',
		'media_upload_start',
		'media_upload_chunk',
		'media_upload_finish',
	];

	/**
	 * Tools that only read. A new read tool goes here, and a new write tool in
	 * WRITE_TOOLS: ConnectionPolicyTest fails for a tool in neither.
	 */
	private const READ_TOOLS = [
		'get_site_info',
		'get_site_settings',
		'get_custom_css',
		'get_posts',
		'get_post',
		'search_posts',
		'get_seo_data',
		'get_media',
		'get_comments',
		'get_menus',
		'get_menu_items',
		'get_terms',
		'get_page_builder',
		'get_elementor_data',
		'list_elementor_widgets',
		'get_elementor_widget',
		'find_elementor_widgets',
		'resolve_url',
		'list_elementor_templates',
		'get_post_meta',
		'get_page_css',
		'get_page_fonts',
		'get_page_script',
		'get_iato_sitemap',
		'get_iato_nav_audit',
		'get_iato_orphan_pages',
		'get_iato_taxonomy',
		'get_iato_seo_fixes',
		'get_iato_content_gaps',
		'get_iato_broken_links',
		'get_iato_suggestions',
		'get_iato_perf_report',
		'get_iato_crawl_status',
		'list_iato_crawls',
	];

	/** Reads that start work on IATO when there is none to show, so Read only leaves them off until they are ticked. */
	private const READS_WITH_SIDE_EFFECTS = [ 'get_iato_suggestions' ];

	/** Reads that answer with posts nobody has published, so the two presets with post limits cannot have them. */
	private const READS_OF_UNPUBLISHED = [ 'list_elementor_templates' ];

	/**
	 * Tools that write, and how to find the post or media item each call writes to:
	 * a resolver, then for `post` the arguments naming it, in the order the handler
	 * reads them. Null where the write is not to one post or media item: those cannot be
	 * given to a connection with post limits.
	 */
	private const WRITE_TOOLS = [
		'create_post'                       => [ 'new_post' ],
		'update_post'                       => [ 'post', 'id', 'post_id' ],
		'update_post_content_patch'         => [ 'post', 'id' ],
		'update_seo_data'                   => [ 'post', 'id', 'post_id' ],
		'update_canonical'                  => [ 'post', 'post_id' ],
		'update_structured_data'            => [ 'post', 'post_id' ],
		'update_post_meta'                  => [ 'post', 'id' ],
		'set_page_settings'                 => [ 'post', 'id' ],
		'set_featured_image'                => [ 'post', 'id' ],
		'assign_term'                       => [ 'post', 'post_id' ],
		'update_taxonomy'                   => [ 'post', 'post_id' ],
		'update_elementor_data'             => [ 'post', 'id' ],
		'update_elementor_widget'           => [ 'post', 'id' ],
		'update_elementor_patch'            => [ 'post', 'id' ],
		'update_elementor_widgets_bulk'     => [ 'rows' ],
		'set_heading_level'                 => [ 'post', 'id' ],
		'set_widget_setting'                => [ 'post', 'id' ],
		'set_page_css'                      => [ 'post', 'id' ],
		'set_page_fonts'                    => [ 'post', 'id' ],
		'set_page_script'                   => [ 'post', 'id' ],
		'create_preview_link'               => [ 'post', 'id' ],
		'update_alt_text'                   => [ 'alt_text' ],
		'create_media'                      => [ 'new_media' ],
		'media_upload_start'                => [ 'new_media' ],
		'media_upload_chunk'                => [ 'upload' ],
		'media_upload_finish'               => [ 'upload' ],
		'rollback'                          => null,
		'update_site_settings'              => null,
		'update_custom_css'                 => null,
		'update_user_profile'               => null,
		'update_menu_item'                  => null,
		'create_menu_item'                  => null,
		'delete_menu_item'                  => null,
		'update_menu_item_details'          => null,
		'create_menu'                       => null,
		'assign_menu_location'              => null,
		'create_term'                       => null,
		'update_term'                       => null,
		'delete_term'                       => null,
		'update_redirect'                   => null,
		'create_elementor_template'         => null,
		'set_elementor_template_conditions' => null,
		'start_iato_crawl'                  => null,
	];

	/**
	 * The call being checked or run, or null between calls.
	 *
	 * @var array{tool:string,limited:bool,read:bool,key:string,policy:array,dry_run:bool,approved:array<int,bool>,publish:bool,claimed:string,live:bool,turn:string,waited:bool}|null
	 */
	private static ?array $call = null;

	/** True while this class itself asks IATO_MCP_Auth about a capability. */
	private static bool $asking = false;

	private static bool $shutdown_set = false;

	/** Replaces usleep() in tests. */
	private static $sleeper = null;

	public static function init(): void {
		add_action( 'transition_post_status', [ self::class, 'on_status_change' ], 10, 3 );
		add_action( 'deleted_post', [ self::class, 'on_deleted' ] );
		// Before WordPress's own check_and_publish_future_post() at 10.
		add_action( 'publish_future_post', [ self::class, 'check_scheduled' ], 5 );
	}

	// ── Presets and tool lists ────────────────────────────────────────────

	/** @return array<string,array{label:string,description:string}> */
	public static function preset_labels(): array {
		return [
			self::FULL             => [
				'label'       => __( 'Full access', 'iato-mcp' ),
				'description' => __( 'Every tool that is on for this site, as far as the WordPress user allows. It can change and publish live pages.', 'iato-mcp' ),
			],
			self::READ_ONLY        => [
				'label'       => __( 'Read only', 'iato-mcp' ),
				'description' => __( 'Read tools. Changes nothing.', 'iato-mcp' ),
			],
			self::DRAFTS_ONLY      => [
				'label'       => __( 'Drafts only', 'iato-mcp' ),
				'description' => __( 'Creates posts as drafts, edits its own drafts and uploads images. Cannot publish, schedule, or edit anything else.', 'iato-mcp' ),
			],
			self::PUBLISH_AND_LOCK => [
				'label'       => __( 'Publish and lock', 'iato-mcp' ),
				'description' => __( 'Drafts only, plus publishing its own posts up to a daily limit. Once a post is live, this connection cannot change it.', 'iato-mcp' ),
			],
		];
	}

	public static function preset_label( string $preset ): string {
		return self::preset_labels()[ $preset ]['label'] ?? $preset;
	}

	/** The two presets that may touch only the posts and media their own connection created. */
	public static function has_post_limits( string $preset ): bool {
		return in_array( $preset, [ self::DRAFTS_ONLY, self::PUBLISH_AND_LOCK ], true );
	}

	public static function is_read_tool( string $tool ): bool {
		return in_array( $tool, self::READ_TOOLS, true );
	}

	/** @return string[] Every tool this class knows. */
	public static function known_tools(): array {
		return array_merge( self::READ_TOOLS, array_keys( self::WRITE_TOOLS ) );
	}

	/**
	 * Why a preset cannot have a tool, or '' when it can. Stored lists are held to this
	 * on every call, so a list saved by an older version cannot widen a preset.
	 *
	 * @return string '' | 'writes' | 'no_target' | 'shows_unpublished' | 'unknown'
	 */
	public static function unavailable( string $preset, string $tool ): string {
		if ( self::FULL === $preset ) {
			return '';
		}
		$reads = self::is_read_tool( $tool );
		if ( ! $reads && ! array_key_exists( $tool, self::WRITE_TOOLS ) ) {
			return 'unknown';
		}
		if ( self::READ_ONLY === $preset ) {
			return $reads ? '' : 'writes';
		}
		if ( $reads ) {
			return in_array( $tool, self::READS_OF_UNPUBLISHED, true ) ? 'shows_unpublished' : '';
		}
		return null === self::WRITE_TOOLS[ $tool ] ? 'no_target' : '';
	}

	/** @return string[] The tools a preset starts with. Full access stores none: it has whatever the site has. */
	public static function default_tools( string $preset ): array {
		if ( self::READ_ONLY === $preset ) {
			return array_values( array_diff( self::READ_TOOLS, self::READS_WITH_SIDE_EFFECTS ) );
		}
		return self::has_post_limits( $preset ) ? self::POST_TOOLS : [];
	}

	// ── The stored policy ─────────────────────────────────────────────────

	/**
	 * A policy that is whole and within its preset, from what a screen sent.
	 *
	 * @param string[]|null $tools     Full access: the tools to leave out. Otherwise: the
	 *                                 tools to allow. Null for the preset's own.
	 * @param string[]|null $meta_keys
	 */
	public static function make( string $preset, ?array $tools = null, ?array $meta_keys = null, ?int $daily_limit = null ): array {
		$preset = in_array( $preset, self::PRESETS, true ) ? $preset : self::DEFAULT_PRESET;
		$names  = array_values( array_unique( array_filter( $tools ?? self::default_tools( $preset ), 'is_string' ) ) );
		if ( self::FULL === $preset ) {
			return [ 'version' => self::VERSION, 'preset' => $preset, 'tools_off' => array_values( array_intersect( $names, self::known_tools() ) ) ];
		}
		$policy = [
			'version' => self::VERSION,
			'preset'  => $preset,
			'tools'   => array_values( array_filter( $names, static fn( string $tool ): bool => '' === self::unavailable( $preset, $tool ) ) ),
		];
		if ( self::has_post_limits( $preset ) ) {
			$policy['meta_keys']   = array_values( array_unique( array_filter( $meta_keys ?? self::DEFAULT_META_KEYS, 'is_string' ) ) );
			$policy['daily_limit'] = max( 1, min( self::MAX_DAILY_LIMIT, $daily_limit ?? self::DEFAULT_DAILY_LIMIT ) );
		}
		return $policy;
	}

	public static function encode( array $policy ): string {
		return (string) wp_json_encode( $policy );
	}

	/**
	 * Read a stored policy. Strict: what is not exactly a policy is damaged, and a
	 * damaged policy allows nothing.
	 */
	public static function parse( string $json ): array|WP_Error {
		$damaged = new WP_Error( 'policy_damaged', 'The stored policy cannot be read.' );
		$policy  = json_decode( $json, true );
		if ( ! is_array( $policy ) || self::VERSION !== ( $policy['version'] ?? null ) || ! in_array( $policy['preset'] ?? null, self::PRESETS, true ) ) {
			return $damaged;
		}
		if ( self::FULL === $policy['preset'] ? ! self::is_list_of_strings( $policy['tools_off'] ?? null ) : ! self::is_list_of_strings( $policy['tools'] ?? null ) ) {
			return $damaged;
		}
		if ( self::has_post_limits( $policy['preset'] ) ) {
			$limit = $policy['daily_limit'] ?? null;
			if ( ! self::is_list_of_strings( $policy['meta_keys'] ?? null ) || ! is_int( $limit ) || $limit < 1 || $limit > self::MAX_DAILY_LIMIT ) {
				return $damaged;
			}
		}
		return self::notices_are_whole( $policy ) ? $policy : $damaged;
	}

	/** The link check and the email address, when a policy has them (1.25.0). */
	private static function notices_are_whole( array $policy ): bool {
		if ( array_key_exists( 'links', $policy ) ) {
			$links = $policy['links'];
			if ( ! is_array( $links ) || ! in_array( $links['mode'] ?? null, IATO_MCP_Link_Check::MODES, true ) || ! self::is_list_of_strings( $links['domains'] ?? null ) || count( $links['domains'] ) > IATO_MCP_Link_Check::MAX_DOMAINS ) {
				return false;
			}
			foreach ( $links['domains'] as $domain ) {
				if ( IATO_MCP_Link_Check::normalize_entry( $domain ) !== $domain ) {
					return false;
				}
			}
		}
		return ! array_key_exists( 'notify', $policy ) || ( is_string( $policy['notify'] ) && false !== is_email( $policy['notify'] ) );
	}

	// ── Links and emails (1.25.0) ─────────────────────────────────────────

	/** off, notify or hold. A policy without the setting is off, as every one was before 1.25.0. */
	public static function link_mode( array $policy ): string {
		$mode = $policy['links']['mode'] ?? IATO_MCP_Link_Check::OFF;
		return in_array( $mode, IATO_MCP_Link_Check::MODES, true ) ? $mode : IATO_MCP_Link_Check::OFF;
	}

	/** @return string[] Exact host names, and *.host for subdomains. */
	public static function approved_domains( array $policy ): array {
		return is_array( $policy['links']['domains'] ?? null ) ? $policy['links']['domains'] : [];
	}

	/** Where this connection's emails go, or ''. */
	public static function notify_address( array $policy ): string {
		return is_string( $policy['notify'] ?? null ) ? $policy['notify'] : '';
	}

	/**
	 * The policy with this link check and email address. What is left at its default is
	 * not stored, so a policy that uses neither reads as it did before 1.25.0.
	 *
	 * @param string[] $domains Entries as typed; those that are not a host are dropped.
	 */
	public static function with_notices( array $policy, string $mode, array $domains, string $address ): array {
		unset( $policy['links'], $policy['notify'] );
		$mode = in_array( $mode, IATO_MCP_Link_Check::MODES, true ) ? $mode : IATO_MCP_Link_Check::OFF;
		$kept = [];
		foreach ( $domains as $domain ) {
			$entry = is_string( $domain ) ? IATO_MCP_Link_Check::normalize_entry( $domain ) : null;
			if ( null !== $entry ) {
				$kept[ $entry ] = true;
			}
		}
		$kept = array_keys( $kept );
		sort( $kept );
		$kept = array_slice( $kept, 0, IATO_MCP_Link_Check::MAX_DOMAINS );
		if ( IATO_MCP_Link_Check::OFF !== $mode || [] !== $kept ) {
			$policy['links'] = [ 'mode' => $mode, 'domains' => $kept ];
		}
		$address = trim( $address );
		if ( '' !== $address && false !== is_email( $address ) ) {
			$policy['notify'] = $address;
		}
		return $policy;
	}

	/** Can this preset put a post live? Only then is there anything for the link check to do. */
	public static function can_publish( string $preset ): bool {
		return in_array( $preset, [ self::FULL, self::PUBLISH_AND_LOCK ], true );
	}

	/** What the agent is told about links, or ''. */
	private static function links_instructions( array $policy ): string {
		$mode = self::link_mode( $policy );
		if ( IATO_MCP_Link_Check::OFF === $mode || ! self::can_publish( $policy['preset'] ) ) {
			return '';
		}
		$domains = self::approved_domains( $policy );
		$list    = [] === $domains ? 'none' : implode( ', ', array_slice( $domains, 0, 50 ) ) . ( count( $domains ) > 50 ? sprintf( ', and %d more', count( $domains ) - 50 ) : '' );
		$then    = IATO_MCP_Link_Check::HOLD === $mode
			? 'A post that also links anywhere else is saved as a draft instead of being published, and the site owner is emailed the addresses: the call is answered with connection_link_held. Then stop and report it to the person who runs this site.'
			: 'When a post it publishes links anywhere else, the site owner is emailed the addresses.';
		return "LINKS:
Posts this connection publishes may link to this site and to these domains: " . $list . '. *.example.com covers the subdomains of example.com, not example.com itself. Links, images, embeds, forms and addresses written in the text all count. ' . $then;
	}

	private static function is_list_of_strings( mixed $value ): bool {
		return is_array( $value ) && array_values( $value ) === $value && array_filter( $value, 'is_string' ) === $value;
	}

	/** Is the tool on the policy's list? A tool added by a later version is not, except under Full access. */
	public static function has_tool( array $policy, string $tool ): bool {
		if ( self::FULL === $policy['preset'] ) {
			return ! in_array( $tool, $policy['tools_off'], true );
		}
		return in_array( $tool, $policy['tools'], true ) && '' === self::unavailable( $policy['preset'], $tool );
	}

	/**
	 * The tools of these this request's connection has, for tools/list, initialize and the
	 * instructions. A paused connection keeps its list, so resuming needs no reconnect.
	 *
	 * @param string[] $tools
	 * @return string[]
	 */
	public static function tools_of_connection( array $tools ): array {
		$policy = IATO_MCP_Connections::current()['policy'] ?? null;
		return null === $policy ? [] : array_values( array_filter( $tools, static fn( string $tool ): bool => self::has_tool( $policy, $tool ) ) );
	}

	/**
	 * The `instructions` of initialize for this connection. Full access gets the site's
	 * text as it is. The other presets get their own, which names only tools they have:
	 * the site's walks an agent through menus, templates and rollback.
	 *
	 * @param string   $full  The site's text.
	 * @param string[] $tools The tools switched on for the site.
	 */
	public static function instructions( string $full, array $tools ): string {
		$policy = IATO_MCP_Connections::current()['policy'] ?? null;
		if ( null === $policy ) {
			$refusal = self::refuse_connection();
			return null === $refusal ? '' : $refusal->get_error_message();
		}
		$mine  = self::tools_of_connection( $tools );
		$links = self::links_instructions( $policy );
		if ( self::FULL === $policy['preset'] ) {
			$off = array_values( array_diff( $tools, $mine ) );
			$out = [] === $off ? $full : $full . "\n\nNOT FOR THIS CONNECTION:\nThis connection is set to Full access, and an administrator has switched these tools\noff for it, whatever the text above says: " . implode( ', ', $off ) . '.'
				. "\nA call to one is refused, and nothing is changed. Then stop and report the refusal to the person who runs this site, and tell them an administrator can change this connection's tools in WordPress, under " . self::SETTINGS_PLACE . '. Do not look for another tool or another way to get the same result.';
			return '' === $links ? $out : $out . "\n\n" . $links;
		}

		$has   = static fn( string ...$names ): bool => [] === array_diff( $names, $mine );
		$parts = [ 'This MCP server connects to a self-hosted WordPress site.' ];

		if ( self::READ_ONLY === $policy['preset'] ) {
			$may = 'It can read this site. It cannot change anything.';
		} elseif ( self::DRAFTS_ONLY === $policy['preset'] ) {
			$may = 'It can create posts as drafts and change the drafts it created. It cannot publish or schedule: a person does that. Other content on the site can be read when it is published, and never changed.';
		} else {
			$may = sprintf( 'It can create posts, change its own while they are drafts, and publish up to %d per day. Other content on the site can be read when it is published, and never changed.', $policy['daily_limit'] );
		}
		$parts[] = "WHAT THIS CONNECTION MAY DO:\nAn administrator has set this connection to " . self::PRESET_NAMES[ $policy['preset'] ] . '. ' . $may
			. "\nA call outside these limits is refused with a code that starts with connection_, and nothing is changed. Then stop and report the refusal to the person who runs this site, and tell them an administrator can change this connection's preset in WordPress, under " . self::SETTINGS_PLACE . '. Do not look for another tool or another way to get the same result. connection_busy is the exception: send the same call again after a few seconds.';

		if ( self::has_post_limits( $policy['preset'] ) ) {
			$steps = [];
			if ( $has( 'create_post' ) ) {
				$steps[] = 'Create the post with create_post. It is saved as a draft.';
			}
			$finish = array_filter( [
				'update_seo_data'    => 'the SEO title and description (update_seo_data)',
				'update_taxonomy'    => 'the categories and tags (update_taxonomy replaces them, which also takes off the default category' . ( $has( 'assign_term' ) ? '; assign_term only adds)' : ')' ),
				'update_post_meta'   => [] === $policy['meta_keys'] ? '' : 'post meta (update_post_meta, for these keys only: ' . implode( ', ', $policy['meta_keys'] ) . ')',
				'set_featured_image' => 'the featured image (set_featured_image)',
				'update_alt_text'    => 'the alt text of its images (update_alt_text)',
			], static fn( string $text, string $tool ): bool => '' !== $text && $has( $tool ), ARRAY_FILTER_USE_BOTH );
			if ( [] !== $finish ) {
				$steps[] = 'Set ' . implode( ', ', $finish ) . '.';
			}
			if ( self::PUBLISH_AND_LOCK === $policy['preset'] && $has( 'update_post' ) ) {
				$steps[] = 'Publish last, with update_post and status publish. From then on this connection cannot change the post, its SEO data, its categories or its images, even if a person turns it back into a draft.';
			} elseif ( self::DRAFTS_ONLY === $policy['preset'] ) {
				$steps[] = 'Tell the person the draft is ready for them to review and publish.';
			}
			if ( [] !== $steps ) {
				$lines = [];
				foreach ( $steps as $i => $step ) {
					$lines[] = ( $i + 1 ) . '. ' . $step;
				}
				$parts[] = "WRITING A POST:\n" . implode( "\n", $lines ) . "\nUse dry_run: true to check a change first. When a response has sanitized_report, say what was removed.";
			}
		}

		$elementor = defined( 'ELEMENTOR_VERSION' );
		if ( $elementor && $has( 'get_elementor_data' ) ) {
			$text = 'This site uses Elementor. What visitors see on an Elementor page is in its Elementor data (get_elementor_data), not in the content of the post.';
			if ( $has( 'create_post', 'update_elementor_data' ) ) {
				$text .= ' To give a new post the layout of the others, read the Elementor data of a published post with get_elementor_data, create the draft with create_post, and write its layout with update_elementor_data. That turns Elementor on for the draft.';
			}
			$parts[] = "ELEMENTOR:\n" . $text;
		} elseif ( $elementor && $has( 'create_post' ) && ! $has( 'update_elementor_data' ) ) {
			$parts[] = "ELEMENTOR:\nThis site uses Elementor, and this connection cannot write Elementor layouts. Posts it creates hold plain content. Tell the person when a post needs the site's layout.";
		}
		if ( '' !== $links ) {
			$parts[] = $links;
		}
		return implode( "\n\n", $parts );
	}

	// ── Refusals ──────────────────────────────────────────────────────────

	/** What an agent should do about a refusal: not look for a way around it. */
	private const STOP = 'Nothing was changed. Stop here and report this to the person who runs this site. Do not try another tool to get the same result.';

	/** Where an administrator changes a connection, as the refusals and instructions name it. */
	private const SETTINGS_PLACE = 'Settings > IATO MCP > Connections';

	/** The presets' names in what AI clients read, which is in English like the rest of it. */
	private const PRESET_NAMES = [
		self::FULL             => 'Full access',
		self::READ_ONLY        => 'Read only',
		self::DRAFTS_ONLY      => 'Drafts only',
		self::PUBLISH_AND_LOCK => 'Publish and lock',
	];

	/** Codes that are not about what the preset allows, so their text does not name it. */
	private const NOT_ABOUT_THE_PRESET = [ 'connection_paused', 'connection_policy_invalid' ];

	/**
	 * A refusal names the connection's preset and where to change it (1.23.1), in the text
	 * and as `preset`, so the person the agent reports to knows what to do.
	 */
	private static function refuse( string $code, string $reason, string $message, int $target = 0 ): WP_Error {
		$data = [ 'status' => 403, 'reason' => $reason ];
		if ( $target > 0 ) {
			$data['target_id'] = $target;
		}
		$preset = (string) ( IATO_MCP_Connections::current()['policy']['preset'] ?? '' );
		if ( isset( self::PRESET_NAMES[ $preset ] ) ) {
			$data['preset'] = $preset;
			if ( ! in_array( $code, self::NOT_ABOUT_THE_PRESET, true ) ) {
				$message .= ' ' . sprintf( 'This connection is set to %s. An administrator can change what it may do in WordPress, under %s.', self::PRESET_NAMES[ $preset ], self::SETTINGS_PLACE );
			}
		}
		return new WP_Error( $code, $message . ' ' . self::STOP, $data );
	}

	private static function not_owner( int $target, string $what = 'Post' ): WP_Error {
		return self::refuse( 'connection_not_owner', 'not_created_here', sprintf( '%s %d was not created by this connection, and this connection can write only to what it created.', $what, $target ), $target );
	}

	/** Is this one of the refusals made here? Those are sent as JSON and kept in the refusal log. */
	public static function is_refusal( WP_Error $error ): bool {
		return str_starts_with( (string) $error->get_error_code(), 'connection_' );
	}

	/**
	 * Keep a refusal: when, which connection, user, tool, target and code. Never the
	 * arguments. A call told to wait was not refused.
	 */
	public static function log( string $tool, WP_Error $error ): void {
		if ( ! self::is_refusal( $error ) || 'connection_busy' === $error->get_error_code() ) {
			return;
		}
		$data       = (array) $error->get_error_data();
		$connection = IATO_MCP_Connections::current();
		IATO_MCP_Connection_Notices::refused( $connection, $tool, $error );
		IATO_MCP_Connection_Store::instance()->add_refusal( [
			'created_at'     => IATO_MCP_Connections::now(),
			'connection_key' => $connection['key'] ?? '',
			'user_id'        => $connection['user_id'] ?? 0,
			// Only a name of this plugin's: the rest is text an agent could choose.
			'tool_name'      => in_array( $tool, self::known_tools(), true ) ? $tool : '',
			'target_id'      => (int) ( $data['target_id'] ?? 0 ),
			'code'           => (string) $error->get_error_code(),
			'reason'         => (string) ( $data['reason'] ?? '' ),
		] );
	}

	/** Step 1: is there a policy that can be read, and is the connection running? */
	public static function refuse_connection(): ?WP_Error {
		$connection = IATO_MCP_Connections::current();
		$problem    = $connection['problem'] ?? IATO_MCP_Connections::PROBLEM_MISSING;
		if ( IATO_MCP_Connections::PROBLEM_NONE !== $problem || null === ( $connection['policy'] ?? null ) ) {
			$why = [
				IATO_MCP_Connections::PROBLEM_NO_PRESET => 'This Application Password has no permissions yet. An administrator has to choose them in WordPress, under Settings > IATO MCP > Connections.',
				IATO_MCP_Connections::PROBLEM_NO_UUID   => 'This sign-in does not come from a WordPress Application Password, so it has no permissions of its own. Connect with an Application Password or through OAuth instead.',
				IATO_MCP_Connections::PROBLEM_ENDED     => 'This connection has ended. An administrator has to connect it again.',
			][ $problem ] ?? 'The permissions of this connection are missing or damaged. An administrator has to choose them again in WordPress, under Settings > IATO MCP > Connections.';
			return self::refuse( 'connection_policy_invalid', $problem, $why );
		}
		if ( null !== ( $connection['row']['paused_at'] ?? null ) ) {
			return self::refuse( 'connection_paused', 'paused', 'An administrator has paused this connection. It can be resumed in WordPress, under ' . self::SETTINGS_PLACE . '.' );
		}
		return null;
	}

	/** Step 3: is the tool on this connection's list? */
	public static function refuse_tool( string $tool ): ?WP_Error {
		$policy = IATO_MCP_Connections::current()['policy'] ?? null;
		if ( null !== $policy && self::has_tool( $policy, $tool ) ) {
			return null;
		}
		return self::refuse( 'connection_tool_not_allowed', 'not_on_list', sprintf( 'This connection is not allowed to use %s.', $tool ) );
	}

	// ── One call ──────────────────────────────────────────────────────────

	/**
	 * Step 4: check what the call would do, and hold it to that until end_call(). Dry
	 * runs get the same checks and the same refusals.
	 */
	public static function begin_call( string $tool, array $args ): ?WP_Error {
		$connection = IATO_MCP_Connections::current();
		self::$call = [
			'tool'     => $tool,
			'limited'  => self::has_post_limits( $connection['policy']['preset'] ?? '' ),
			'read'     => self::is_read_tool( $tool ),
			'key'      => $connection['key'] ?? '',
			'policy'   => $connection['policy'] ?? [],
			'dry_run'  => ! empty( $args['dry_run'] ),
			'approved' => [],
			'publish'  => false,
			'claimed'  => '',
			'live'     => false,
			'turn'     => '',
			'waited'   => false,
			// 1.25.0: the link check, and what went live or was held in this call.
			'links'    => is_array( $connection['policy'] ?? null ) ? self::link_mode( $connection['policy'] ) : IATO_MCP_Link_Check::OFF,
			'went'     => [],
			'held'     => [],
			'held_new' => null,
		];
		if ( self::$call['read'] ) {
			return self::$call['limited'] ? self::check_read( $args ) : null;
		}
		if ( self::$call['limited'] ) {
			add_filter( 'wp_insert_post_data', [ self::class, 'keep_unpublished' ], PHP_INT_MAX, 2 );
			add_filter( 'pre_do_shortcode_tag', [ self::class, 'hide_unpublished_template' ], PHP_INT_MAX, 3 );
		}
		// Added after keep_unpublished, so it sees what that left live.
		if ( IATO_MCP_Link_Check::HOLD === self::$call['links'] ) {
			add_filter( 'wp_insert_post_data', [ self::class, 'hold_links' ], PHP_INT_MAX, 3 );
			add_filter( 'wp_insert_post', [ self::class, 'note_held_id' ], 0, 3 ); // An action: WordPress keeps both in one list.
		}
		$refusal = self::$call['limited'] ? self::check_write( $tool, $args ) : null;
		if ( null === $refusal && self::$call['dry_run'] ) {
			$refusal = self::would_hold( $tool, $args );
		}
		if ( null !== $refusal ) {
			self::end_call( true );
		}
		return $refusal;
	}

	/**
	 * The call is over. Gives the day's publish back when nothing went live, and (1.25.0)
	 * checks the links of what went live.
	 *
	 * @param bool $returned False when the handler threw. The publish stays taken then:
	 *                       the post may be live without WordPress having said so.
	 * @return WP_Error|null connection_link_held when a post was kept as a draft for its
	 *                       links: the call's answer, in place of the handler's.
	 */
	public static function end_call( bool $returned ): ?WP_Error {
		$call       = self::$call;
		self::$call = null;
		if ( null === $call || $call['read'] ) {
			return null;
		}
		if ( IATO_MCP_Link_Check::HOLD === $call['links'] ) {
			remove_filter( 'wp_insert_post_data', [ self::class, 'hold_links' ], PHP_INT_MAX );
			remove_filter( 'wp_insert_post', [ self::class, 'note_held_id' ], 0 );
		}
		$held = null;
		try {
			$held = $call['dry_run'] ? null : self::after_publishing( $call );
		} catch ( \Throwable $e ) {
			// Another plugin's hook on the save that takes a post back, or the mail: the
			// call's own answer stands.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[iato-mcp] link check after the call: ' . get_class( $e ) . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		} finally {
			if ( $call['limited'] ) {
				remove_filter( 'wp_insert_post_data', [ self::class, 'keep_unpublished' ], PHP_INT_MAX );
				remove_filter( 'pre_do_shortcode_tag', [ self::class, 'hide_unpublished_template' ], PHP_INT_MAX );
				$store = IATO_MCP_Connection_Store::instance();
				if ( '' !== $call['claimed'] && $returned && ! $call['live'] ) {
					$store->release_publish( $call['key'], $call['claimed'] );
				}
				if ( '' !== $call['turn'] ) {
					$store->release_busy( $call['key'], $call['turn'] );
				}
			}
		}
		return $held;
	}

	// ── The link check (1.25.0) ───────────────────────────────────────────

	/** Post types that are no page of their own, or are written for WordPress's own use. */
	private const NOT_CHECKED_TYPES = [ 'attachment', 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'custom_css', 'wp_global_styles', 'wp_font_family', 'wp_font_face' ];

	/**
	 * wp_insert_post_data, after keep_unpublished(): a post this call would put live
	 * stays a draft when it links to an address the connection is not approved for. It
	 * is never live, not even for a moment. Edits to a post that is live already are
	 * not checked, except a scheduled one, which goes live later with no call to check
	 * it, and one moving between live statuses (private or scheduled to published).
	 *
	 * The text is read twice: as filtered, and as given. keeping_post_columns(), which
	 * runs after this, puts back the given text of a column the call does not change.
	 */
	public static function hold_links( array $data, mixed $postarr = [], mixed $given = [] ): array {
		if ( null === self::$call || IATO_MCP_Link_Check::HOLD !== self::$call['links'] || ! self::is_live( (string) ( $data['post_status'] ?? '' ) ) || in_array( (string) ( $data['post_type'] ?? '' ), self::NOT_CHECKED_TYPES, true ) ) {
			return $data;
		}
		$postarr = (array) $postarr;
		$id      = (int) ( $postarr['ID'] ?? 0 );
		$before  = $id > 0 ? get_post( $id ) : null;
		if ( $before && (string) $before->post_status === (string) $data['post_status'] && 'future' !== (string) $data['post_status'] ) {
			return $data;
		}
		$given = (array) $given;
		$more  = [];
		foreach ( [ 'post_content' => 'content', 'post_excerpt' => 'excerpt' ] as $column => $where ) {
			if ( is_string( $given[ $column ] ?? null ) && $given[ $column ] !== ( $data[ $column ] ?? null ) ) {
				$more[ $where ] = (string) wp_unslash( $given[ $column ] );
			}
		}
		$bad = IATO_MCP_Link_Check::unapproved_in_post( $before ? $id : 0, self::approved_domains( self::$call['policy'] ), (string) wp_unslash( $data['post_content'] ?? '' ), (string) wp_unslash( $data['post_excerpt'] ?? '' ), $more );
		if ( [] === $bad ) {
			return $data;
		}
		$data['post_status'] = 'draft';
		// Saved as publish, WordPress has fixed the date to now. A draft that had no date
		// of its own keeps none, so it goes out with the date a person publishes it on.
		$dated = '' !== (string) ( $postarr['post_date_gmt'] ?? '' ) && '0000-00-00 00:00:00' !== (string) $postarr['post_date_gmt'];
		if ( $before ? '0000-00-00 00:00:00' === (string) $before->post_date_gmt && ! $dated : ! $dated && empty( $postarr['post_date'] ) ) {
			$data['post_date_gmt'] = '0000-00-00 00:00:00';
		}
		if ( $before ) {
			self::$call['held'][ $id ] = $bad;
		} else {
			self::$call['held_new'] = [ 'type' => (string) ( $data['post_type'] ?? '' ), 'unapproved' => $bad ];
		}
		return $data;
	}

	/** wp_insert_post: the ID of a new post hold_links() kept as a draft. */
	public static function note_held_id( mixed $post_id, mixed $post = null, mixed $update = false ): void {
		$pending = self::$call['held_new'] ?? null;
		if ( null === $pending || $update || ! is_object( $post ) || $pending['type'] !== $post->post_type ) {
			return;
		}
		self::$call['held_new']                = null;
		self::$call['held'][ (int) $post_id ] = $pending['unapproved'];
	}

	/**
	 * What went live in this call is checked once more, as stored: in hold mode a post
	 * that went live some other way is taken back to a draft. The emails go after the
	 * response.
	 */
	private static function after_publishing( array $call ): ?WP_Error {
		$published = [];
		foreach ( array_keys( $call['went'] ) as $id ) {
			$post = get_post( $id );
			if ( ! $post || ! self::is_live( (string) $post->post_status ) ) {
				continue;
			}
			$bad = IATO_MCP_Link_Check::OFF === $call['links'] ? [] : IATO_MCP_Link_Check::unapproved_in_post( $id, self::approved_domains( $call['policy'] ) );
			if ( IATO_MCP_Link_Check::HOLD === $call['links'] && [] !== $bad ) {
				self::take_back( $id );
				$call['held'][ $id ] = $bad;
				continue;
			}
			$published[ $id ] = $bad;
		}
		if ( [] !== $published ) {
			IATO_MCP_Connection_Notices::published( $call, $published );
		}
		if ( [] === $call['held'] ) {
			return null;
		}
		IATO_MCP_Connection_Notices::held( $call, $call['held'] );
		return self::held( $call['held'], false );
	}

	/**
	 * A post that went live with links the check holds goes back to a draft. Its page
	 * may have been cached in the moment it was live, and the call's own purge has run.
	 */
	private static function take_back( int $id ): void {
		IATO_MCP_Auth::update_post_fields( [ 'ID' => $id, 'post_status' => 'draft' ] );
		if ( IATO_MCP_Cache::is_enabled() ) {
			try {
				IATO_MCP_Cache::purge( 'all', $id );
			} catch ( \Throwable $e ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( '[iato-mcp] link check purge: ' . get_class( $e ) . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				}
			}
		}
	}

	/** Posts the scheduled check has looked at in this request. @var array<int,true> */
	private static array $scheduled_checked = [];

	/**
	 * publish_future_post, before WordPress publishes a scheduled post: one a connection
	 * created is checked against that connection's link check, since no call is there
	 * to do it. Kept as a draft in hold mode; reported in notify mode.
	 */
	public static function check_scheduled( mixed $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( ! $post || 'future' !== $post->post_status || strtotime( $post->post_date_gmt . ' GMT' ) > time() ) {
			return; // WordPress reschedules it and does nothing now.
		}
		self::check_without_call( $post, false );
	}

	/**
	 * A post going live with no call: the scheduled check, or what another plugin did
	 * with wp_publish_post(). Only a post a connection created, and only once a request.
	 *
	 * @param bool $live Already live: the backstop for a post published another way.
	 */
	private static function check_without_call( object $post, bool $live ): void {
		$id = (int) $post->ID;
		if ( isset( self::$scheduled_checked[ $id ] ) || in_array( (string) $post->post_type, self::NOT_CHECKED_TYPES, true ) ) {
			return;
		}
		self::$scheduled_checked[ $id ] = true;
		try {
			$object = IATO_MCP_Connection_Store::instance()->object( $id );
			$row    = null === $object ? null : IATO_MCP_Connection_Store::instance()->find( (string) $object['connection_key'] );
			$policy = null === $row ? null : self::parse( (string) $row['policy'] );
			if ( ! is_array( $policy ) || IATO_MCP_Link_Check::OFF === self::link_mode( $policy ) ) {
				return;
			}
			$mode = self::link_mode( $policy );
			$bad  = IATO_MCP_Link_Check::unapproved_in_post( $id, self::approved_domains( $policy ) );
			$call = [ 'key' => (string) $row['connection_key'], 'policy' => $policy, 'links' => $mode ];
			if ( IATO_MCP_Link_Check::HOLD === $mode && [] !== $bad ) {
				if ( $live ) {
					self::take_back( $id );
				} else {
					IATO_MCP_Auth::update_post_fields( [ 'ID' => $id, 'post_status' => 'draft' ] );
				}
				IATO_MCP_Connection_Notices::held( $call, [ $id => $bad ], true );
				return;
			}
			IATO_MCP_Connection_Notices::published( $call, [ $id => $bad ], true );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[iato-mcp] link check of a scheduled post: ' . get_class( $e ) . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}

	/**
	 * A dry run of create_post or update_post that would put a post live with links
	 * that are not approved: what the real call would do.
	 */
	private static function would_hold( string $tool, array $args ): ?WP_Error {
		if ( IATO_MCP_Link_Check::HOLD !== self::$call['links'] || ! in_array( $tool, [ 'create_post', 'update_post' ], true ) || ! is_string( $args['status'] ?? null ) || ! self::is_live( $args['status'] ) ) {
			return null;
		}
		$id   = 'update_post' === $tool ? self::id_from( $args, [ 'id', 'post_id' ] ) : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( 'update_post' === $tool && ( ! $post || self::is_live( (string) $post->post_status ) ) ) {
			return null;
		}
		$type = $post ? (string) $post->post_type : ( is_string( $args['post_type'] ?? null ) ? $args['post_type'] : 'post' );
		if ( in_array( $type, self::NOT_CHECKED_TYPES, true ) ) {
			return null;
		}
		$content = is_string( $args['content'] ?? null )
			? ( function_exists( 'iato_mcp_post_content_as_stored' ) ? iato_mcp_post_content_as_stored( $args['content'], $id ) : $args['content'] )
			: (string) ( $post->post_content ?? '' );
		$excerpt = is_string( $args['excerpt'] ?? null ) ? $args['excerpt'] : (string) ( $post->post_excerpt ?? '' );
		$bad     = IATO_MCP_Link_Check::unapproved_in_post( $id, self::approved_domains( self::$call['policy'] ), $content, $excerpt );
		return [] === $bad ? null : self::held( [ $id => $bad ], true );
	}

	/**
	 * connection_link_held. Not a refusal of the call: the changes were saved, as a draft.
	 *
	 * @param array<int,array> $held post ID (0 for one a dry run would create) => the addresses
	 */
	private static function held( array $held, bool $dry_run ): WP_Error {
		$ids   = array_keys( $held );
		$hosts = IATO_MCP_Link_Check::summary( array_merge( ...array_values( $held ) ) );
		$what  = 1 === count( $ids ) ? ( $ids[0] > 0 ? sprintf( 'Post %d', $ids[0] ) : 'The post' ) : 'Posts ' . implode( ', ', $ids );
		$links = 'it links to addresses this connection is not approved for: ' . implode( ', ', $hosts ) . '.';
		$text  = $dry_run
			? sprintf( '%s would be saved as a draft and not published: %s', $what, $links )
			: sprintf( '%1$s %2$s saved as a draft and not published: %3$s The site owner has been emailed the addresses and a link to review %4$s.', $what, 1 === count( $ids ) ? 'was' : 'were', $links, 1 === count( $ids ) ? 'it' : 'them' );
		$data  = [
			'status'      => 403,
			'reason'      => 'unapproved_links',
			'target_id'   => $ids[0],
			'post_ids'    => $ids,
			'post_status' => 'draft',
			'unapproved'  => $hosts,
		];
		if ( $dry_run ) {
			$data['dry_run'] = true;
		}
		// The preset, as on every refusal (1.23.1). The text names the link check rather than
		// the preset, because it is the approved domains that hold the post, under any preset.
		$preset = (string) ( IATO_MCP_Connections::current()['policy']['preset'] ?? '' );
		if ( isset( self::PRESET_NAMES[ $preset ] ) ) {
			$data['preset'] = $preset;
		}
		return new WP_Error( 'connection_link_held', $text . ' A person has to review it. An administrator can approve more domains for this connection in WordPress, under ' . self::SETTINGS_PLACE . '. Stop here and report this to the person who runs this site. Do not try to publish it another way.', $data );
	}

	/**
	 * The post a read tool names. One that does not exist gets the answer a hidden one
	 * gets, so the answer does not say which it is.
	 */
	private static function check_read( array $args ): ?WP_Error {
		$id = self::id_from( $args, [ 'id', 'post_id' ] );
		return $id > 0 && ! self::may_read( $id ) ? self::not_readable( $id ) : null;
	}

	private static function check_write( string $tool, array $args ): ?WP_Error {
		$target = self::WRITE_TOOLS[ $tool ] ?? null;
		if ( null === $target ) {
			return self::refuse( 'connection_tool_not_allowed', 'no_target', sprintf( '%s does not write to one post, so a connection limited to its own posts cannot use it.', $tool ) );
		}
		// One write at a time: an edit that started just before the post was published
		// must not land after it. Uploads write no post, and a dry run writes nothing.
		if ( ! self::$call['dry_run'] && ! in_array( $target[0], [ 'new_media', 'upload' ], true ) ) {
			$wait = self::take_turn();
			if ( null !== $wait ) {
				return $wait;
			}
		}
		switch ( $target[0] ) {
			case 'new_post':
				return self::check_new_post( $args );
			case 'post':
				$id = self::id_from( $args, array_slice( $target, 1 ) );
				return self::check_post( $id ) ?? self::check_arguments( $tool, $args, $id );
			case 'rows':
				return self::check_rows( $args );
			case 'alt_text':
				$attachment = self::id_from( $args, [ 'id', 'attachment_id' ] );
				// As the handler decides it: an attachment, or an element on a post.
				return $attachment > 0 || ! ( isset( $args['post_id'] ) || isset( $args['element_id'] ) )
					? self::check_attachment( $attachment )
					: self::check_post( self::id_from( $args, [ 'post_id' ] ) );
			case 'new_media':
				return self::check_new_image( self::id_from( $args, [ 'attach_to_post' ] ) );
			case 'upload':
				return null; // IATO_MCP_Media_Chunks lets a connection use only the uploads it started.
		}
		return self::refuse( 'connection_tool_not_allowed', 'no_target', sprintf( '%s cannot be checked for this connection.', $tool ) );
	}

	/** The first of these arguments that is set, read the way the handlers read it. */
	private static function id_from( array $args, array $names ): int {
		foreach ( $names as $name ) {
			if ( isset( $args[ $name ] ) ) {
				return absint( $args[ $name ] );
			}
		}
		return 0;
	}

	// ── Targets ───────────────────────────────────────────────────────────

	/** May this connection write to this post? */
	private static function check_post( int $id ): ?WP_Error {
		if ( $id <= 0 ) {
			return new WP_Error( 'missing_id', 'This call does not name the post to change. Nothing was written.', [ 'status' => 400 ] );
		}
		self::forget_cached( $id );
		$post = get_post( $id );
		if ( ! $post ) {
			return self::not_owner( $id ); // The same answer as for somebody else's post.
		}
		$capability = self::require_cap( 'edit_post', $id );
		if ( null !== $capability ) {
			return $capability;
		}
		$object = IATO_MCP_Connection_Store::instance()->object( $id );
		if ( null === $object || $object['connection_key'] !== self::$call['key'] ) {
			return self::not_owner( $id );
		}
		if ( 'post' !== $post->post_type ) {
			return self::refuse( 'connection_tool_not_allowed', 'post_type', sprintf( '%d is not a post. This connection can write to posts only, not pages or other content.', $id ), $id );
		}
		if ( 'trash' === $post->post_status ) {
			return self::refuse( 'connection_post_locked', 'in_trash', sprintf( 'Post %d is in the Trash.', $id ), $id );
		}
		if ( self::is_locked( $post, $object ) ) {
			return self::refuse( 'connection_post_locked', 'published', sprintf( 'Post %d is or was live, so this connection can no longer change it.', $id ), $id );
		}
		self::$call['approved'][ $id ] = true;
		return null;
	}

	/** May this connection write to this media item? */
	private static function check_attachment( int $id ): ?WP_Error {
		if ( $id <= 0 ) {
			return new WP_Error( 'missing_id', 'This call does not name the media item to change. Nothing was written.', [ 'status' => 400 ] );
		}
		$attachment = get_post( $id );
		if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
			return self::not_owner( $id, 'Media item' );
		}
		$capability = self::require_cap( 'edit_post', $id );
		if ( null !== $capability ) {
			return $capability;
		}
		$object = IATO_MCP_Connection_Store::instance()->object( $id );
		if ( null === $object || $object['connection_key'] !== self::$call['key'] ) {
			return self::not_owner( $id, 'Media item' );
		}
		if ( 'trash' === $attachment->post_status ) {
			return self::refuse( 'connection_post_locked', 'in_trash', sprintf( 'Media item %d is in the Trash.', $id ), $id );
		}
		if ( self::is_used_by_locked_post( $attachment ) ) {
			return self::refuse( 'connection_post_locked', 'image_in_use', sprintf( 'Media item %d is used by a post that is or was live, so this connection can no longer change it.', $id ), $id );
		}
		self::$call['approved'][ $id ] = true;
		return null;
	}

	/** May this connection add an image to this post, or to none? */
	private static function check_new_image( int $parent ): ?WP_Error {
		if ( $parent > 0 ) {
			return self::check_post( $parent );
		}
		return self::live_post_shows_unattached() ? self::refuse( 'connection_post_locked', 'shows_unattached', 'A live post of this connection has a gallery of every image that is attached to no post, so a new one would appear in it. Attach the image to a draft with attach_to_post.' ) : null;
	}

	/**
	 * Asked just before an upload becomes a media item: receiving and checking the file
	 * takes time, and the post may have gone live since the call was checked.
	 */
	public static function recheck_new_image( int $parent ): ?WP_Error {
		if ( null === self::$call || ! self::$call['limited'] ) {
			return null;
		}
		unset( self::$call['approved'][ $parent ] );
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $parent, 'posts' );
		}
		return self::check_new_image( $parent );
	}

	/** Every row must pass, or none is written. */
	private static function check_rows( array $args ): ?WP_Error {
		foreach ( is_array( $args['updates'] ?? null ) ? $args['updates'] : [] as $row ) {
			$id = is_array( $row ) ? self::id_from( $row, [ 'post_id', 'id' ] ) : 0;
			if ( $id <= 0 || isset( self::$call['approved'][ $id ] ) ) {
				continue; // The handler answers for a row that names no post.
			}
			$refusal = self::check_post( $id );
			if ( null !== $refusal ) {
				return $refusal;
			}
		}
		return null;
	}

	private static function check_new_post( array $args ): ?WP_Error {
		if ( 'post' !== sanitize_text_field( $args['post_type'] ?? 'post' ) ) {
			return self::refuse( 'connection_tool_not_allowed', 'post_type', 'This connection can create posts only, not pages or other content.' );
		}
		return self::check_author( $args, (int) get_current_user_id(), 0 ) ?? self::check_publish( $args, null );
	}

	/** What else a call on the connection's own post may not ask for. */
	private static function check_arguments( string $tool, array $args, int $id ): ?WP_Error {
		$post = get_post( $id );
		switch ( $tool ) {
			case 'update_post':
				return self::check_author( $args, (int) $post->post_author, $id ) ?? self::check_publish( $args, $post );
			case 'update_post_meta':
				$key = $args['key'] ?? '';
				return is_string( $key ) && in_array( $key, self::$call['policy']['meta_keys'], true ) ? null : self::refuse_meta_key( $id );
			case 'update_elementor_data':
				if ( absint( $args['inherit_settings_from'] ?? 0 ) > 0 && is_array( $args['inherit_keys'] ?? null ) ) {
					$allowed = array_merge( IATO_MCP_Meta_Policy::INHERIT_DEFAULT_KEYS, self::$call['policy']['meta_keys'] );
					foreach ( $args['inherit_keys'] as $key ) {
						if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
							return self::refuse_meta_key( $id );
						}
					}
				}
				return null;
			case 'create_preview_link':
				// Whoever has the link sees the post as if it were published.
				$shown = self::shows_unpublished( $post, (string) $post->post_content );
				return null === $shown ? null : self::refuse( 'connection_tool_not_allowed', 'shows_unpublished', $shown, $id );
			case 'set_featured_image':
				$image = absint( $args['attachment_id'] ?? 0 );
				return $image > 0 && ! self::may_read( $image ) ? self::not_readable( $image ) : null;
		}
		return null;
	}

	private static function refuse_meta_key( int $id ): WP_Error {
		return self::refuse( 'connection_tool_not_allowed', 'meta_key', sprintf( 'That meta key is not one this connection may write. It may write: %s.', implode( ', ', self::$call['policy']['meta_keys'] ) ?: 'none' ), $id );
	}

	private static function check_author( array $args, int $author, int $id ): ?WP_Error {
		if ( ! isset( $args['author'] ) || ( is_numeric( $args['author'] ) && (int) $args['author'] === $author ) ) {
			return null;
		}
		return self::refuse( 'connection_tool_not_allowed', 'author', 'This connection cannot choose who a post is by.', $id );
	}

	// ── Publishing ────────────────────────────────────────────────────────

	/** Statuses in which a post is or will be live without anyone else acting. */
	public static function is_live( string $status ): bool {
		if ( in_array( $status, IATO_MCP_Auth::PUBLISH_STATUSES, true ) ) {
			return true;
		}
		// A status another plugin added that shows the post. Attachments are 'inherit'.
		$object = 'inherit' !== $status && function_exists( 'get_post_status_object' ) ? get_post_status_object( $status ) : null;
		return $object && ( ! empty( $object->public ) || ! empty( $object->private ) );
	}

	/**
	 * May this call put the post live? Takes one of the day's publishes, last of all the
	 * checks, so a call refused for another reason does not use it up.
	 */
	private static function check_publish( array $args, ?object $post ): ?WP_Error {
		$status = $args['status'] ?? null;
		if ( ! is_string( $status ) || ! self::is_live( $status ) ) {
			return null; // Anything else stays a draft: see keep_unpublished().
		}
		$id = $post ? (int) $post->ID : 0;
		if ( self::PUBLISH_AND_LOCK !== self::$call['policy']['preset'] ) {
			return self::refuse( 'connection_publish_not_allowed', 'preset', 'This connection can only save drafts. A person has to publish them.', $id );
		}
		if ( 'publish' !== $status ) {
			return self::refuse( 'connection_publish_not_allowed', 'future' === $status ? 'future_date' : 'status', sprintf( 'This connection can publish a post now. It cannot set the status %s.', sanitize_key( $status ) ), $id );
		}
		$date = IATO_MCP_Post_Date::from_args( $args );
		if ( is_wp_error( $date ) ) {
			return null; // The handler says what is wrong with the date. Nothing is granted.
		}
		$gmt = null !== $date ? $date['gmt'] : (string) ( $post->post_date_gmt ?? '' );
		if ( 'publish' !== IATO_MCP_Post_Date::resulting_status( 'publish', $gmt, 'post' ) ) {
			return self::refuse( 'connection_publish_not_allowed', 'future_date', 'The post has a future date, so WordPress would schedule it. This connection can publish a post now, not schedule one.', $id );
		}
		$capability = IATO_MCP_Auth::require_publish_cap( 'post' );
		if ( is_wp_error( $capability ) ) {
			return $capability;
		}
		$content = (string) ( $post->post_content ?? '' );
		if ( is_string( $args['content'] ?? null ) ) {
			// Sanitising can join what was sent in pieces, so judge what will be stored.
			$content = function_exists( 'iato_mcp_post_content_as_stored' ) ? iato_mcp_post_content_as_stored( $args['content'], $id ) : $args['content'];
		}
		$shown = self::shows_unpublished( $post, $content );
		if ( null !== $shown ) {
			return self::refuse( 'connection_publish_not_allowed', 'shows_unpublished', $shown, $id );
		}
		$store = IATO_MCP_Connection_Store::instance();
		$limit = self::$call['policy']['daily_limit'];
		$day   = (string) wp_date( 'Y-m-d' );
		if ( self::$call['dry_run'] ) {
			$row   = $store->find( self::$call['key'] );
			$taken = null === $row || ( $day === $row['publish_day'] && $row['publish_count'] >= $limit );
		} else {
			$taken = ! $store->claim_publish( self::$call['key'], $day, $limit );
		}
		if ( $taken ) {
			return self::refuse( 'connection_daily_limit', 'daily_limit', sprintf( 'This connection has published %1$s today, which is its daily limit. The day follows the site\'s time zone (%2$s).', 1 === $limit ? 'one post' : $limit . ' posts', wp_timezone_string() ), $id );
		}
		self::$call['publish'] = true;
		self::$call['claimed'] = self::$call['dry_run'] ? '' : $day;
		return null;
	}

	/**
	 * wp_insert_post_data, the last word before a post is saved: a post of this call that
	 * was not granted a publish stays a draft, whatever another plugin's filter or this
	 * one's handlers made of the status.
	 */
	public static function keep_unpublished( array $data, mixed $postarr = [] ): array {
		if ( null === self::$call || ! self::$call['limited'] || ! self::is_live( (string) ( $data['post_status'] ?? '' ) ) ) {
			return $data;
		}
		$id   = (int) ( ( (array) $postarr )['ID'] ?? 0 );
		$mine = $id > 0 ? isset( self::$call['approved'][ $id ] ) : 'create_post' === self::$call['tool'] && 'post' === ( $data['post_type'] ?? '' );
		if ( ! $mine ) {
			return $data;
		}
		$granted = self::$call['publish'] && 'publish' === $data['post_status'];
		// The content as it is saved, after every other plugin's filter.
		if ( ! $granted || null !== self::shows_unpublished( $id > 0 ? get_post( $id ) : null, (string) wp_unslash( $data['post_content'] ?? '' ) ) ) {
			$data['post_status'] = 'draft';
		}
		return $data;
	}

	// ── What a post shows from elsewhere ──────────────────────────────────

	/**
	 * Why this post cannot go live as it is, or null. Two shortcodes show things nobody
	 * published: WordPress's gallery with id 0 shows every image attached to no post, so
	 * the live post would change with each upload; Elementor Pro's elementor-template
	 * shows any Elementor post, drafts of other people included.
	 *
	 * @param object|null $post The post as stored, or null for a new one.
	 */
	private static function shows_unpublished( ?object $post, string $content ): ?string {
		$id        = $post ? (int) $post->ID : 0;
		$elementor = $id > 0 ? IATO_MCP_Connection_Store::instance()->post_markup( $id )['elementor'] : '';
		foreach ( self::shortcodes_in( $content . "\n" . self::elementor_texts( $elementor ) ) as [ $tag, $name, $value ] ) {
			if ( 'id' === $name ) {
				$shown = (int) $value; // As both shortcodes read it.
				if ( 'gallery' === $tag ? ( $shown > 0 && ( $shown === $id || self::is_published( $shown ) ) ) : self::is_published( $shown ) ) {
					continue;
				}
				return sprintf( 'The post has the shortcode [%1$s id="%2$d"], which shows %3$s.', $tag, $shown, 0 === $shown ? 'images that belong to no post' : 'something that is not published' );
			}
		}
		foreach ( array_merge( self::gallery_ids( $content, $elementor ), self::media_ids( $elementor ) ) as $written ) {
			// "5e2" is 500 to WordPress. Written like that, it would not be found when the
			// image has to be locked: see locked_posts_holding().
			if ( absint( $written ) > 0 && ! str_contains( $written, (string) absint( $written ) ) ) {
				return sprintf( 'The post names an image by "%s". Write the ID as a plain number.', sanitize_text_field( $written ) );
			}
		}
		return null;
	}

	/** Can a visitor see this post or template? A template's type has no address of its own. */
	private static function is_published( int $id ): bool {
		$post = $id > 0 ? get_post( $id ) : null;
		return $post && 'publish' === $post->post_status && '' === (string) $post->post_password;
	}

	/**
	 * pre_do_shortcode_tag: Elementor writes a text version of a page into its content,
	 * and this connection can read its own posts. So during its calls, an unpublished
	 * template gives nothing.
	 */
	public static function hide_unpublished_template( mixed $output, mixed $tag = '', mixed $attributes = [] ): mixed {
		return 'elementor-template' === $tag && ! self::is_published( (int) ( is_array( $attributes ) ? ( $attributes['id'] ?? 0 ) : 0 ) ) ? '' : $output;
	}

	/**
	 * The attributes of the two shortcodes that show other posts and images. Reads more
	 * than WordPress would, never less.
	 *
	 * @return list<array{0:string,1:string,2:string}> tag, attribute, value
	 */
	private static function shortcodes_in( string $text ): array {
		if ( ! str_contains( $text, '[' ) || ! preg_match_all( '/\[(gallery|elementor-template)(?![\w-])([^\]]*)/', $text, $tags, PREG_SET_ORDER ) ) {
			return [];
		}
		$found = [];
		foreach ( $tags as [ , $tag, $inside ] ) {
			$inside = str_replace( [ "\xC2\xA0", "\xE2\x80\x8B" ], ' ', $inside ); // As shortcode_parse_atts() does.
			preg_match_all( '/([\w-]+)\s*=\s*(?:"([^"]*)"?|\'([^\']*)\'?|([^\s"\']*))/', $inside, $pairs, PREG_SET_ORDER );
			foreach ( $pairs as $pair ) {
				$found[] = [ $tag, strtolower( $pair[1] ), (string) end( $pair ) ];
			}
		}
		return $found;
	}

	/** The texts in Elementor data, with the settings of dynamic tags, which are URL-encoded inside them. */
	private static function elementor_texts( string $json ): string {
		$tree = '' === $json ? null : json_decode( $json, true );
		if ( ! is_array( $tree ) ) {
			return stripslashes( $json );
		}
		$texts = [];
		array_walk_recursive( $tree, static function ( mixed $value ) use ( &$texts ): void {
			if ( is_string( $value ) && ( str_contains( $value, '[' ) || str_contains( $value, '%5' ) ) ) {
				$texts[] = $value;
				if ( str_contains( $value, '%5' ) ) {
					$texts[] = stripslashes( rawurldecode( $value ) );
				}
			}
		} );
		return implode( "\n", $texts );
	}

	/** @return string[] The image IDs in gallery shortcodes, as they are written. */
	private static function gallery_ids( string $content, string $elementor ): array {
		$ids = [];
		foreach ( self::shortcodes_in( $content . "\n" . self::elementor_texts( $elementor ) ) as [ $tag, $name, $value ] ) {
			if ( 'gallery' === $tag && in_array( $name, [ 'ids', 'include' ], true ) ) {
				array_push( $ids, ...( preg_split( '/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY ) ?: [] ) );
			}
		}
		return $ids;
	}

	/** @return string[] The IDs in Elementor data that are not an element's own, as they are written. */
	private static function media_ids( string $json ): array {
		$ids  = [];
		$walk = static function ( array $node ) use ( &$walk, &$ids ): void {
			if ( ! isset( $node['elType'] ) && is_scalar( $node['id'] ?? null ) ) {
				$ids[] = (string) $node['id'];
			}
			if ( 'image-attachment-id' === ( $node['$$type'] ?? null ) && is_scalar( $node['value'] ?? null ) ) {
				$ids[] = (string) $node['value'];
			}
			foreach ( $node as $value ) {
				if ( is_array( $value ) ) {
					$walk( $value );
				}
			}
		};
		$tree = '' === $json ? null : json_decode( $json, true );
		if ( is_array( $tree ) ) {
			$walk( $tree );
		}
		return $ids;
	}

	/** Does a live post of this connection have a gallery of all the images that belong to no post? */
	private static function live_post_shows_unattached(): bool {
		$store = IATO_MCP_Connection_Store::instance();
		foreach ( $store->locked_posts_holding( self::$call['key'], [ '[gallery', '%5Bgallery' ] ) as $post_id ) {
			$markup = $store->post_markup( $post_id );
			foreach ( self::shortcodes_in( $markup['content'] . "\n" . self::elementor_texts( $markup['elementor'] ) ) as [ $tag, $name, $value ] ) {
				if ( 'gallery' === $tag && 'id' === $name && 0 === (int) $value ) {
					return true;
				}
			}
		}
		return false;
	}

	// ── One write at a time ───────────────────────────────────────────────

	private static function take_turn(): ?WP_Error {
		$store    = IATO_MCP_Connection_Store::instance();
		$token    = bin2hex( random_bytes( 16 ) );
		$attempts = (int) ceil( self::BUSY_WAIT / 0.2 );
		for ( $i = 0; $i <= $attempts; $i++ ) {
			$now = time();
			if ( $store->acquire_busy( self::$call['key'], $token, gmdate( 'Y-m-d H:i:s', $now ), gmdate( 'Y-m-d H:i:s', $now + self::BUSY_HOLD ) ) ) {
				self::$call['turn']   = $token;
				self::$call['waited'] = $i > 0;
				self::release_on_shutdown();
				if ( $i > 0 ) {
					IATO_MCP_Connections::reload(); // Paused while this call waited?
					return self::refuse_connection() ?? self::refuse_tool( self::$call['tool'] );
				}
				return null;
			}
			null === self::$sleeper ? usleep( 200000 ) : call_user_func( self::$sleeper );
		}
		return new WP_Error(
			'connection_busy',
			'Another change by this connection is still running. Nothing was changed. Send this call again in a few seconds.',
			[ 'status' => 409, 'reason' => 'busy', 'retry' => true ]
		);
	}

	/** A fatal error ends the request without end_call(); the next write should not wait for it. */
	private static function release_on_shutdown(): void {
		if ( self::$shutdown_set ) {
			return;
		}
		self::$shutdown_set = true;
		register_shutdown_function( static function (): void {
			self::end_call( false );
		} );
	}

	/** After waiting, what this request read of the post before its turn may be old. */
	private static function forget_cached( int $id ): void {
		if ( self::$call['waited'] && function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $id, 'posts' );
			wp_cache_delete( $id, 'post_meta' );
		}
	}

	/** For tests: what a waiting call does instead of sleeping. */
	public static function set_sleeper( ?callable $sleeper ): void {
		self::$sleeper = $sleeper;
	}

	// ── Behind the handlers ───────────────────────────────────────────────

	/**
	 * Asked by IATO_MCP_Auth about every post a handler reads or writes. Null lets it on
	 * to the capability check. Only during a call of a connection with post limits: the
	 * abilities run the same handlers outside MCP.
	 */
	public static function object_refusal( string $cap, int $id ): ?WP_Error {
		if ( null === self::$call || ! self::$call['limited'] || self::$asking || isset( self::$call['approved'][ $id ] ) ) {
			return null;
		}
		// A read tool may ask for edit_post where the content is more than a visitor sees.
		if ( 'read_post' === $cap || self::$call['read'] ) {
			return self::may_read( $id ) ? null : self::not_readable( $id );
		}
		return 'attachment' === get_post_type( $id ) ? self::check_attachment( $id ) : self::check_post( $id );
	}

	/** Whether a list may name this item, for tools that check no post of their own. */
	public static function may_list( int $id ): bool {
		return null === self::$call || ! self::$call['limited'] || self::may_read( $id );
	}

	/** What is published, and what this connection created: not other people's drafts or private posts. */
	private static function may_read( int $id ): bool {
		$post     = get_post( $id );
		$revision = $post && 'revision' === $post->post_type;
		if ( $revision ) {
			$post = get_post( (int) $post->post_parent );
		}
		if ( ! $post ) {
			return false;
		}
		// What somebody took out of a published post, or has not saved to it yet, is not public.
		if ( ! $revision && self::is_public( $post ) ) {
			return true;
		}
		$object = IATO_MCP_Connection_Store::instance()->object( (int) $post->ID );
		return null !== $object && $object['connection_key'] === self::$call['key'];
	}

	private static function is_public( object $post ): bool {
		if ( '' !== (string) $post->post_password ) {
			return false;
		}
		if ( 'attachment' === $post->post_type ) {
			if ( ! in_array( $post->post_status, [ 'inherit', 'publish' ], true ) ) {
				return false;
			}
			$parent = $post->post_parent > 0 ? get_post( (int) $post->post_parent ) : null;
			return null === $parent || self::is_public( $parent );
		}
		// Orders, form entries, coupons and the like are 'published' but no visitor sees them.
		return 'publish' === $post->post_status && is_post_type_viewable( $post->post_type );
	}

	private static function not_readable( int $id ): WP_Error {
		return self::refuse( 'connection_not_owner', 'not_published', sprintf( 'There is no published item %d, and this connection did not create one with that ID, so it cannot be read.', $id ), $id );
	}

	/**
	 * For a tool that looks a post up by something other than its ID: the refusal for one
	 * that was not found or may not be read, without saying which. Null when this
	 * connection may read it, or has no post limits.
	 */
	public static function refuse_lookup( ?object $post ): ?WP_Error {
		if ( null === self::$call || ! self::$call['limited'] || ( $post && self::may_read( (int) $post->ID ) ) ) {
			return null;
		}
		return self::refuse( 'connection_not_owner', 'not_published', 'No published post was found, and none this connection created.' );
	}

	/** Is a connection with post limits being served? */
	public static function limits_this_call(): bool {
		return null !== self::$call && self::$call['limited'];
	}

	/**
	 * Run a list query. For a connection with post limits it finds only what the
	 * connection may read, so its totals and pages count nothing else.
	 */
	public static function query( array $args ): WP_Query {
		if ( ! self::limits_this_call() ) {
			return new WP_Query( $args );
		}
		$key   = self::$call['key'];
		$limit = static fn( mixed $where ): string => $where . IATO_MCP_Connection_Store::instance()->readable_where( $key );
		add_filter( 'posts_where', $limit, PHP_INT_MAX );
		try {
			return new WP_Query( $args );
		} finally {
			remove_filter( 'posts_where', $limit, PHP_INT_MAX );
		}
	}

	/** require_cap() without this class asking itself. @return WP_Error|null */
	private static function require_cap( string $cap, int $id ): ?WP_Error {
		self::$asking = true;
		try {
			$check = IATO_MCP_Auth::require_cap( $cap, $id );
		} finally {
			self::$asking = false;
		}
		return is_wp_error( $check ) ? $check : null;
	}

	// ── Ownership and the lock ────────────────────────────────────────────

	/**
	 * Called for every receipt a write records. What a tool call creates belongs to its
	 * connection, Full access included: a connection restricted later keeps its drafts.
	 */
	public static function note_created( ?int $id, string $type, string $field ): void {
		if ( null === self::$call || '' === self::$call['key'] || 'create' !== $field || null === $id || $id <= 0 || ! in_array( $type, [ 'post', 'attachment', 'elementor_template' ], true ) ) {
			return;
		}
		IATO_MCP_Connection_Store::instance()->note_object( $id, self::$call['key'], $type, IATO_MCP_Connections::now() );
		self::$call['approved'][ $id ] = true; // The rest of this call may finish it.
		// Published in the same call: WordPress said so before there was a row to lock.
		if ( 'attachment' !== $type && self::is_live( (string) get_post_status( $id ) ) ) {
			IATO_MCP_Connection_Store::instance()->lock_object( $id, IATO_MCP_Connections::now() );
		}
	}

	/**
	 * transition_post_status: lock a post for the connection that wrote it as soon as it
	 * goes live, whoever put it there. Nothing takes the lock off again.
	 */
	public static function on_status_change( mixed $new, mixed $old, mixed $post ): void {
		if ( $new === $old || ! is_object( $post ) || ! self::is_live( (string) $new ) ) {
			return;
		}
		IATO_MCP_Connection_Store::instance()->lock_object( (int) $post->ID, IATO_MCP_Connections::now() );
		if ( null === self::$call ) {
			if ( 'future' === $old ) {
				// Published with no call and not through the scheduler's hook: a plugin
				// that publishes missed schedules calls wp_publish_post() itself.
				self::check_without_call( $post, true );
			}
			return;
		}
		if ( isset( self::$call['approved'][ (int) $post->ID ] ) || ( 'create_post' === self::$call['tool'] && 'post' === $post->post_type ) ) {
			self::$call['live'] = true;
		}
		if ( ! in_array( (string) $post->post_type, self::NOT_CHECKED_TYPES, true ) ) {
			self::$call['went'][ (int) $post->ID ] = true;
		}
	}

	/** deleted_post: the database can give the ID to something else. */
	public static function on_deleted( mixed $id ): void {
		IATO_MCP_Connection_Store::instance()->forget_object( (int) $id );
	}

	/** Live now, or locked when it was. */
	private static function is_locked( object $post, array $object ): bool {
		if ( null !== $object['locked_at'] ) {
			return true;
		}
		if ( ! self::is_live( (string) $post->post_status ) ) {
			return false;
		}
		// It went live while nothing was watching: the plugin was off.
		IATO_MCP_Connection_Store::instance()->lock_object( (int) $post->ID, IATO_MCP_Connections::now() );
		return true;
	}

	/**
	 * Is this image part of a post that is locked? Judged on what is stored now, because
	 * anyone can add an image to a post: as its featured image, attached to it, or named
	 * in its content or Elementor data.
	 */
	private static function is_used_by_locked_post( object $attachment ): bool {
		$id     = (int) $attachment->ID;
		$store  = IATO_MCP_Connection_Store::instance();
		$parent = $attachment->post_parent > 0 ? get_post( (int) $attachment->post_parent ) : null;
		if ( $parent && ( self::is_live( (string) $parent->post_status ) || null !== ( $store->object( (int) $parent->ID )['locked_at'] ?? null ) ) ) {
			return true;
		}
		if ( $store->is_featured_on_locked_post( $id, IATO_MCP_Auth::PUBLISH_STATUSES ) ) {
			return true;
		}
		if ( 0 === (int) $attachment->post_parent && self::live_post_shows_unattached() ) {
			return true;
		}
		$file = self::file_stem( (string) get_post_meta( $id, '_wp_attached_file', true ) );
		foreach ( $store->locked_posts_holding( self::$call['key'], array_filter( [ (string) $id, basename( $file ) ] ) ) as $post_id ) {
			$markup = $store->post_markup( $post_id );
			if ( self::markup_names_image( $markup['content'], $markup['elementor'], $id, $file ) ) {
				return true;
			}
		}
		return false;
	}

	/** 2026/12/photo-scaled.jpg => 2026/12/photo, which every size of it starts with. */
	public static function file_stem( string $attached_file ): string {
		$stem = (string) preg_replace( '/\.[A-Za-z0-9]+$/', '', $attached_file );
		return (string) preg_replace( '/-(?:scaled|rotated)$/', '', $stem );
	}

	/**
	 * Does a post's content or Elementor data show this image? By its ID, where markup
	 * holds IDs, or by the address of its file at any size. A number in the text is not
	 * an ID, so visible text is left out.
	 */
	public static function markup_names_image( string $content, string $elementor, int $id, string $stem ): bool {
		if ( '' !== $stem ) {
			$file = '~(?:^|/)' . preg_quote( $stem, '~' ) . '(?:-(?:\d+x\d+|scaled|rotated|e\d{6,}))*\.[a-z0-9]{2,5}~i';
			foreach ( [ $content, $elementor ] as $text ) {
				if ( 1 === preg_match( $file, str_replace( '\\/', '/', $text ) ) ) {
					return true;
				}
			}
		}
		// Read as WordPress reads them: "012" and "12a" are 12.
		if ( in_array( $id, array_map( 'absint', array_merge( self::gallery_ids( $content, $elementor ), self::media_ids( $elementor ) ) ), true ) ) {
			return true;
		}
		$number = '(?<!\d)0*' . $id . '(?!\d)';
		// Tags and block comments, and shortcodes. Numbers in an address (/2026/12/) and
		// sizes are not IDs.
		if ( false === preg_match_all( '/<[^>]*+>|\[[^\]]*+\]/', $content, $markup ) ) {
			return true;
		}
		$part   = '[^\s"\'<>\[\](){},=?&]';
		$markup = preg_replace( [ '~' . $part . '*/' . $part . '+~', '/\b(?:width|height)"?\s*[=:]\s*["\']?\d+/i' ], ' ', str_replace( '\\/', '/', implode( "\n", $markup[0] ) ) );
		if ( null === $markup || 1 === preg_match( '/' . $number . '(?![a-z%]|\.\d)/i', $markup ) ) {
			return true;
		}
		$in_elementor = [
			'"(?:id|[a-z0-9_]*_id)"\s*:\s*"?\s*0*' . $id . '(?:\.\d*)?\s*"?\s*[,}\]]',
			'"image-attachment-id"\s*,\s*"value"\s*:\s*"?' . $id . '(?!\d)',
			'wp-image-' . $id . '(?!\d)',
			'\bids=[\\\\"\'\d,\s]*' . $number,
		];
		return 1 === preg_match( '/' . implode( '|', $in_elementor ) . '/', $elementor );
	}
}
