<p align="center">
  <img src="iato-logo.png" alt="IATO" width="280" />
</p>

<h1 align="center">IATO MCP — User's Guide</h1>

<p align="center">
  Connect your self-hosted WordPress site to Claude Desktop and other AI clients.<br>
  Audit SEO, fix broken links, clean up navigation, and manage content — all from a single conversation.
</p>

---

## Table of Contents

1. [Getting Started](#getting-started)
2. [Connecting an AI Client](#connecting-an-ai-client)
3. [Settings & Configuration](#settings--configuration)
4. [WordPress Tools](#wordpress-tools)
5. [IATO Bridge Tools](#iato-bridge-tools)
6. [SEO Plugin Support](#seo-plugin-support)
7. [Dry-Run Mode](#dry-run-mode)
8. [Undoing Changes](#undoing-changes)
9. [Pages Sent Back to the WordPress Editor](#pages-sent-back-to-the-wordpress-editor)
10. [Example Prompts](#example-prompts)
11. [Troubleshooting](#troubleshooting)

---

## Getting Started

### Requirements

- WordPress 6.0 or higher
- PHP 8.0 or higher
- Works on all hosting environments including shared hosting

### Installation

1. Upload the plugin files to `/wp-content/plugins/iato-mcp/`, or install via the WordPress plugin directory.
2. Activate the plugin from **Plugins** in your WordPress admin.
3. A setup wizard appears automatically — follow the steps to connect your first AI client.
4. Optionally, go to **Settings → IATO MCP** to enter your IATO API key for the full analysis pipeline.

### What You Get

| | Without IATO Account | With <img src="iato-icon.png" alt="IATO" width="16" align="top" /> IATO Account (free up to 500 pages) |
|---|---|---|
| **Tools** | WordPress tools only | WordPress tools + 12 IATO bridge tools |
| **Read content** | Posts, pages, media, menus, taxonomy, comments, Elementor | Everything in WordPress tools |
| **Edit content** | Create/update posts, SEO, alt text, menus, taxonomy, canonical, structured data, redirects, Elementor | Everything in WordPress tools |
| **Site audit** | — | SEO issues with WP slugs attached |
| **Broken links** | — | Broken pages + resources mapped to source posts |
| **Orphan pages** | — | Pages missing from navigation |
| **Content gaps** | — | Thin content flagged with recommendations |
| **AI suggestions** | — | Prioritized improvements across SEO, content, links, performance |
| **Performance report** | — | Slowest and largest pages with WP slugs |

---

## Connecting an AI Client

IATO MCP works with any MCP-enabled AI client: Claude Desktop, Cursor, VS Code with GitHub Copilot, and others.

### Recommended setup for scheduled agents

Give Claude one connector to each site: a restricted one, for your scheduled agents.

1. In WordPress, make a user for the agent, for example with the **Author** role.
2. In Claude, add a custom connector at the plain address, `https://yoursite.com/wp-json/iato-mcp/v1/message` ([Option B](#option-b-add-custom-connector-oauth)).
3. On the approval screen, choose **Drafts only** or **Publish and lock** instead of **Full access**, which the screen starts on for Claude ([Connection Permissions](#connection-permissions)), and choose the agent's user under **This connection will act as**.
4. Give your scheduled tasks that connector.

The agent's posts then show its user as author, and that user's role limits it as well as the preset.

For your own full access, use a client that can send a fixed `Authorization` header, such as Claude Code or Cursor, with an Application Password ([Option C](#option-c-application-password)), or work in wp-admin. That avoids two connectors to one site in Claude.

### Option A: Paste the JSON Config (Simplest)

1. Go to **Settings → IATO MCP** in your WordPress admin.
2. Copy the JSON config from the **Claude Desktop Configuration** card.
3. Open Claude Desktop → Settings → Developer → Edit Config.
4. Paste the config and save.

The config looks like this:

```json
{
  "mcpServers": {
    "wordpress": {
      "url": "https://yoursite.com/wp-json/iato-mcp/v1/message",
      "headers": {
        "Authorization": "Bearer your-api-key-here"
      }
    }
  }
}
```

### Option B: Add Custom Connector (OAuth)

1. In Claude (claude.ai or Claude Desktop), add a custom connector.
2. Paste your MCP server URL, such as `https://yoursite.com/wp-json/iato-mcp/v1/message`, then choose **Continue**, then **Add**.
3. Claude finds your site's sign-in through its OAuth metadata.
4. Log in to your WordPress admin when prompted.
5. On the authorization screen, choose what the connection may do and which WordPress user it acts as (it starts on you), then approve it. For Claude and ChatGPT, the approval screen starts on **Full access**, so your AI can edit pages, menus and SEO right away. Choose **Drafts only** or **Read only** to limit it. Other apps start on **Drafts only** until you choose.

This method uses OAuth 2.1 with PKCE, so there is no key to copy. Each connection gets its own token (not the API key), acts as the user chosen on the authorization screen, and can be revoked on its own under **Settings → IATO MCP → Connections**. A connection stays valid for 180 days, then asks for approval again. Approving again makes a new connection, acting as you unless you choose another user. If the app's earlier connection at the same address was limited, the screen starts on that preset; otherwise it follows the rule above. The new connection cannot edit the drafts of the earlier one.

**The user a connection acts as** (1.24.0). The screen offers you and every user who can edit posts and is not an administrator. Everything the connection does runs as that user: the user's role limits it as well as its permissions, its posts show that user as author, and its changes are recorded under that user's name. The connection stops on its next request, with no fallback to another account, if that user is deleted, can no longer edit posts or is made an administrator, or if you are deleted or stop being an administrator. An administrator then approves it again. Connections approved before 1.24.0 act as the administrator who approved them.

On a site with more than 200 users who can edit posts, the screen asks you to type the user instead: a user name or email address, or `#` and a user ID, such as `#42`.

### Option C: Application Password

For clients that can send a fixed `Authorization` header, such as Claude Code, Cursor and other clients with a config file. Create one under **Users → Profile**, then open **Settings → IATO MCP → Connections** and choose its permissions. Until you do, every call is refused (`connection_policy_invalid`).

The client sends `Authorization: Basic` followed by the base64 of `username:application password`. For Claude Code:

```
claude mcp add --transport http wordpress https://yoursite.com/wp-json/iato-mcp/v1/message \
  --header "Authorization: Basic $(printf '%s' 'username:xxxx xxxx xxxx xxxx xxxx xxxx' | base64)"
```

An agent that runs on such a client can use an Application Password too. Make the password for a WordPress user of its own, for example with the Author role, and choose **Drafts only** or **Publish and lock** for it. The agent then acts as that user: its posts show that user as their author, and the role limits it as well as the preset. A password has no end date. Revoke it on the user's profile, or pause it on the Connections tab.

### MCP Endpoint

Once connected, all communication goes through a single endpoint:

```
POST https://yoursite.com/wp-json/iato-mcp/v1/message
```

Each request is a standard HTTP POST — no long-lived connections or WebSockets needed.

### An address with a name (fallback)

If a client must connect to one site twice and refuses a second connector at the same address, give the second one an address with a name of 1 to 40 lowercase letters, digits and hyphens:

```
https://yoursite.com/wp-json/iato-mcp/v1/message/agent
```

The name is only a name: it gives no access, and nothing has to be registered first. The **Connections** tab has a field that builds the address for you. An OAuth connection works only at the address it was approved for. The site API key and Application Passwords work at any of them.

Some clients may not complete sign-in at a second address. If that happens, use the [recommended setup](#recommended-setup-for-scheduled-agents) above. [Troubleshooting](#claude-says-couldnt-register-with-sign-in-service-or-a-connector-never-finishes) shows how far sign-in got.

---

## Settings & Configuration

Navigate to **Settings → IATO MCP** in your WordPress admin.

### MCP Connection

- **Endpoint URL** — Your MCP server URL. Share this with AI clients.
- **API Key** — A 32-character key generated on plugin activation. Used in the `Authorization: Bearer` header.
- **Regenerate Key** — Creates a new key (invalidates the old one — you'll need to update your AI client config). OAuth connections made before version 1.13.0 also stop working; connections listed under Connected OAuth clients are not affected.

### What gets filtered

Content written through MCP is filtered the way WordPress filters a non-administrator's: scripts, event handlers and embeds are removed from post content and from Elementor widgets, whatever the role of the user behind the credential. Elementor edits report `sanitized: true`, the setting paths that were changed, and a `sanitized_report` naming the tags and attributes removed from each value, so the AI client can tell you what was removed; dry runs report the same. Only the values a request changes are filtered; content a person authored in other widgets on the same page stays as it is. If you need raw HTML through MCP, a developer can enable it for Application Password users with the `iato_mcp_allow_unfiltered_html` filter.

`<style>` and `<script>` elements are removed whole, contents included, on WordPress 6.5 or later. `<svg>` is removed like any other disallowed tag. If CSS or a script's text would still stay on the page, for example from an unclosed `<style>` tag, the report warns about it. To keep them in Elementor HTML widgets, turn on **Allow inline SVG and style blocks in HTML widgets for administrators** (see [Caching and HTML widgets](#caching-and-html-widgets)).

The generic `update_post_meta` tool cannot write Elementor's own data (`_elementor_data`, caches, CSS); the Elementor tools are the way to edit pages, and the error says which one to use.

### Connection Permissions

**Settings → IATO MCP → Connections** (1.23.0) lists every connection that can reach this site: each OAuth connection, each Application Password, and the site API key. For each you see its name and address, the WordPress user it acts as, its preset, when it was last used, when it ends, and its status.

Click a connection to change it. Start with a preset, save, then adjust the tools:

| Preset | Can do | Cannot do |
|---|---|---|
| **Full access** | Everything that is on for the site, as far as the WordPress user allows. It can change and publish live pages | Nothing new is blocked |
| **Read only** | Use read tools | Any change |
| **Drafts only** | Create posts as drafts, edit its own drafts, upload images | Publish, schedule, or edit anything else |
| **Publish and lock** | The same, plus publish its own posts, up to a number per day | Change a post once it is live |

A preset only takes access away. The tool switches under **Tools** and the WordPress user's own role still apply.

**What a new OAuth connection starts on (1.23.1).** For Claude and ChatGPT, the approval screen starts on **Full access**, so your AI can edit pages, menus and SEO right away. Choose **Drafts only** or **Read only** to limit it. Other apps start on **Drafts only** until you choose. The screen decides by where the app sends you back after you approve it: exactly `https://claude.ai`, `https://claude.com` or `https://chatgpt.com`, with no subdomain or port. It never goes by the name the app gives itself, so an app that calls itself Claude and sends you elsewhere starts on **Drafts only**, and so does an app on your own computer. When an app connects again and its earlier connection at the same address was limited, the screen starts on that preset. If that connection's settings are damaged or cannot be read, the screen starts on **Drafts only** and says why. A connection's settings are deleted 90 days after it ended, and an app that connects after that is treated as new. Every screen that starts on **Full access** also says "Approve only if you started this connection yourself just now." A link to the approval screen can be sent to you by someone else, so approve only a connection you started from your AI client a moment ago. A developer can change the list of hosts with the `iato_mcp_oauth_full_access_hosts` filter. An approval that names no preset gets **Drafts only**.

**Drafts only and Publish and lock**

- They write only to posts and images that connection created. The post's author does not matter, and neither does sharing a WordPress user with another connection.
- They handle posts only, not pages. They cannot choose the author or set a future date.
- They read published content and what they created themselves. Other people's drafts, private posts and posts with a password are left out, and they are not told that those exist.
- Once one of their posts is published, scheduled or private, whoever did it, it is locked for that connection: content, title, slug, status, excerpt, date, SEO fields, categories, featured image, Elementor data, and the alt text of the images it uses. Turning it back into a draft does not unlock it. Correct it in WordPress or with a Full access connection.
- They cannot publish a post with the shortcode `[gallery id="0"]`, which shows every image that belongs to no post, or with `[elementor-template]` for a template that is not published.
- If you add `create_preview_link`, anyone who has the link can see the draft without signing in.
- **Posts per day** (Publish and lock) starts at 1. The day follows the site's time zone.
- **Meta keys** is the list of post meta that `update_post_meta` may write when you add that tool. It starts with `_yoast_wpseo_primary_category`.
- For sites that build posts in Elementor, add `get_elementor_data` and `update_elementor_data`.
- Tools that do not write to one post, such as `rollback`, menus, redirects, site settings and templates, are shown but cannot be added.

**Good to know**

- A change applies from the next call. If the tool list changed, also reconnect the AI client so it loads the new list.
- **Pause** refuses every call and keeps the permissions. **Resume** needs no reconnect.
- **Recent refusals** shows what was refused: the time, the tool, the post and the reason. The plugin keeps refusals for 90 days and never stores what the call tried to write.
- Tools added in later versions start off for every connection except Full access.
- Regenerating the site API key keeps its permissions.
- An Application Password with any preset but Full access works with IATO MCP only. WordPress's own REST API and XML-RPC refuse it, because the limits could not be applied there.
- Connections that existed when you updated to 1.23.0 have Full access. After a new install, the site API key has Full access and every Application Password needs a preset. Updating to 1.23.1 changes no connection.

**Link check and approved domains** (1.25.0)

Each connection has a list of approved domains and a link check, on its detail view:

| Link check | When the connection puts a post live with addresses that are not approved |
|---|---|
| **Off** (every connection starts with it) | The post is published. If the connection has an email address, the publish is emailed. |
| **Notify** | The post is published, and the addresses are emailed. Suits an agent whose sources change often. |
| **Hold** | The post stays a draft, and the addresses are emailed with a link to edit it. The AI client gets `connection_link_held`. Suits an agent with a fixed list of sources. |

- The check runs whenever the connection puts a post, page or template live: `create_post` or `update_post` with a live status, a date that publishes it, or a rollback. It works the same for every preset, Full access included, and for OAuth, Application Passwords and the site API key.
- A scheduled post is checked whenever the connection edits it, and again just before WordPress publishes it, if the connection created it. In hold mode it then stays a draft and you get the email.
- An Application Password with Full access works on WordPress's own REST API and XML-RPC too, where the check cannot reach. With the link check on, it works with IATO MCP only, as a password with any other preset does.
- It reads the post as it is saved: links, images and `srcset`, iframes and other embeds, forms, styles, block attributes, Elementor data, structured data, and addresses written in the text, including ones without `https://`. A link field holding `evil.example/x` counts as `http://evil.example/x`, because that is how WordPress prints it. Relative links and the site's own addresses always pass. An address it cannot read, such as `javascript:`, counts as not approved. `mailto:` and `tel:` addresses are not checked.
- The site's own addresses are its home, WordPress and uploads addresses, with and without `www.`. Images served from a CDN under another host name count as outside: approve that host, or a developer can add it to the site's own hosts with the `iato_mcp_link_check_own_hosts` filter.
- Write one domain per line, or separate them with commas. `example.com` approves that name only, not `www.example.com`. `*.example.com` approves every subdomain, but not `example.com` itself. A name that only starts like an approved one, such as `example.com.attacker.net`, is never approved.
- **Find the domains published posts link to** reads your published posts and lists each outside domain with how many posts link to it. Nothing is ticked: tick the ones to approve, then save.
- A held post that had no date of its own keeps none, so when you publish it, it gets the time you publish it. To publish it anyway, publish it in WordPress. To let the connection publish it, approve the domain or have the agent remove the link.
- A published or private post is not checked again when an edit leaves it published or private. Making a private post public is checked. Under Drafts only and Publish and lock a live post is locked anyway.
- If another plugin puts a post live during the call in a way the check could not stop, the post is taken back to a draft straight after, and page caches are cleared. Because it was live for a moment, it stays locked and counts towards the day's limit.
- The plugin cannot know which pages an agent read. The approved list is the part it can enforce.
- Not seen: links that a shortcode or another plugin adds when the page is displayed; links in menus; custom fields whose names start with `_`, other than the SEO, Elementor, redirect and product URL fields the check knows. A connection allowed unfiltered HTML (a filter, off by default) can add scripts, which can load anything.

**Emails**

Each connection can have an email address. It gets an email:

- when the connection publishes a post, or a post it scheduled goes live, with any addresses that are not approved;
- when the link check holds a post, with a link to edit it;
- on the connection's first refused call each day;
- 14 days before an OAuth connection ends, because a new approval is a new connection that cannot edit this one's posts.

With the link check on and no address set, the link check emails go to the site's administration email (Settings → General). The emails name the post, its link and the addresses, never the post's content. Each dot in an address is written `[.]`, so that no mail program turns it into a link; the approved domains field accepts addresses written that way. Emails go out with `wp_mail()` after the AI client has its answer, so a site needs working mail (an SMTP plugin on most hosts). If an email could not be sent, the Connections tab says so until one goes out.

Approving a client again keeps the earlier connection's link check, approved domains and email address. The preset is still chosen on the approval screen.

This limits what a misled agent can do. It cannot tell whether a post is true, or what the agent does outside WordPress.

### Connected OAuth clients

Every AI client that connected through OAuth (for example the Claude connector or Claude Code) is listed with the application name, the host it sends you back to, the WordPress user it acts as (and who approved it, when that is someone else), when it connected and when it was last used. **Revoke** disconnects that one client; the others and the API key keep working. **Disconnect all** revokes every OAuth connection at once (the API key is not affected). Deleting or demoting the approving administrator also disconnects their clients, and so does deleting a user a connection acts as, removing that user's ability to edit posts, or making that user an administrator. Connections made before version 1.13.0 hold the API key and are not listed; remove and re-add the connector in the AI client to move it to its own token.

### <img src="iato-icon.png" alt="" width="22" align="top" /> IATO Platform

- **IATO API Key** — Enter your key from the [IATO dashboard](https://iato.ai). This unlocks 12 additional bridge and sync tools.
- **Default Crawl ID** — Optional. Bridge tools use this crawl ID when none is specified in the request.

The API key is validated against the IATO API when you save settings. A green "Connected" badge confirms a valid key.

### Caching and HTML widgets

- **Allow page scripts** (off by default, 1.21.0). Lets `set_page_script` store JavaScript for one page. Nothing runs until an administrator approves it with their password under **Page assets**. See [Page Assets Tools](#page-assets-tools).
- **Purge page caches after changes** (on by default). After each change made through MCP, IATO purges the cache plugins it finds: LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache and SiteGround Optimizer. See [Page Caches](#page-caches).
- **Allow inline SVG and style blocks in HTML widgets for administrators** (off by default, WordPress 6.5 or later). The `html` setting of an Elementor HTML widget keeps `<style>` and these SVG elements: `svg`, `g`, `path`, `rect`, `circle`, `ellipse`, `line`, `polyline`, `polygon`, `title`, `text`, `tspan`, `defs`, `linearGradient`, `radialGradient`, `stop`, `marker`, `clipPath` and `use`.
  - **Who it applies to:** only a connection whose WordPress user holds both `unfiltered_html` and `manage_options`, on any kind of connection. It does not grant `unfiltered_html`, and every other value stays filtered.
  - **`use`:** only a reference inside the same SVG (`href="#id"`). A `<use>` pointing anywhere else is removed.
  - **`@property`:** since 1.21.0, a `syntax` descriptor such as `syntax:'<number>'` is kept, except in a style block inside an `<svg>` and below WordPress 6.7.
  - **Still removed:** `<script>`, event attributes, `javascript:` URLs, `foreignObject`, `image` and animation elements, and from style blocks `@import` and anything that loads from another site.
  - **Dropped whole:** a style block that can't be read safely, for example one with an unterminated `url()`, a character reference such as `&#105;`, or text that names another site (even in a `//` comment). `removed_css` says why.

With the setting on or off, HTML in Elementor widgets keeps:
- every `aria-*` attribute;
- `inert`;
- `disabled` and `readonly` where HTML has them;
- `<input>` with ordinary types (text, checkbox, radio, number and the like; not password, file, image, hidden or submit). `<form>` is still removed.

What another plugin already allows on your site keeps working as before. `sanitized_report` also names style declarations WordPress removed from `style` attributes, such as `style on <div>: color:rgb(1,2,3)`.

### Tool Toggles

Every tool can be individually enabled or disabled. Tools are organized by category:

| Category | Tools |
|----------|-------|
| Content | `get_posts`, `get_post`, `create_post`, `update_post`, `update_post_content_patch`, `search_posts` |
| Site | `get_site_info`, `get_site_settings`, `update_site_settings`, `get_custom_css`, `update_custom_css` |
| SEO | `get_seo_data`, `update_seo_data` |
| Media | `get_media`, `update_alt_text`, `create_media`, `media_upload_start`, `media_upload_chunk`, `media_upload_finish` |
| Navigation | `get_menus`, `get_menu_items`, `update_menu_item` |
| Taxonomy | `get_terms`, `assign_term` |
| Comments | `get_comments` |
| Users | `update_user_profile` |
| Page assets | `get_page_css`, `set_page_css`, `get_page_fonts`, `set_page_fonts`, `create_preview_link`, `get_page_script`, `set_page_script` |

Disabled tools will not appear in the AI client's tool list.

AI clients read the tool list when they connect. After you turn tools on or off, reconnect the connector in your AI client to see the change; the save message reminds you. The plugin has no way to tell a connected client that the list changed.

The **Page assets** tools (1.21.0) ship switched off, on new installs and on upgrades. Turn on the ones you want. Switching one off later only hides the tool: CSS and fonts it stored keep showing on their pages.

### Review request

Since 1.26.0, IATO MCP asks once for a review on WordPress.org. It counts the changes AI clients make through it: one for each tool call that changed something, and one off for each rollback. Reads, dry runs and calls that failed or changed nothing do not count. Every site starts at zero, whatever it did before 1.26.0.

The request appears when all of these hold:

- at least 10 changes have been counted;
- at least 7 days have passed since the first;
- the last counted change was not a rollback.

It shows on the main Dashboard and on the Settings > IATO MCP pages, and nowhere else. Only administrators see it. When the plugin knows who approved a connection in use (the administrator who approved an OAuth connection, the site key's owner, or the administrator who chose an Application Password's permissions), only they see it. It never appears next to another IATO MCP notice, such as the setup notice or a warning.

It offers three choices, the same for everyone: **Write a review** (opens the review form on WordPress.org in a new tab), **Get help** (opens the plugin's support forum in a new tab) and **Don't ask again**. Write a review, Don't ask again and the close button each end it for good, for the whole site, and updates do not bring it back. Get help does not end it. If nobody answers, it ends by itself 14 days after it first appears.

To turn it off:

- define `DISABLE_NAG_NOTICES` as `true` in `wp-config.php`, which also quiets other plugins that respect it; or
- add `add_filter( 'iato_mcp_show_review_request', '__return_false' );` to a small plugin or your theme's `functions.php`.

Nothing about it is sent to IATO or anyone else, and AI clients are never told about it. Deleting the plugin removes everything it stored.

Also since 1.26.0, the "Ready to Connect" setup notice stops showing once an AI client has made its first change.

---

## WordPress Tools

These tools work without an IATO account. They use native WordPress APIs.

### Content Tools

#### `get_posts`

List posts or pages with optional filters.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `post_type` | string | `post` | `post`, `page`, or `any` |
| `status` | string | `publish` | `publish`, `draft`, or `any` |
| `per_page` | integer | 20 | Results per page (max 100) |
| `page` | integer | 1 | Page number |

Returns each post's ID, title, slug, status and URL, with `date` (the site's local time), `date_gmt` (UTC, or null for a draft with no date of its own) and `modified` (UTC).

#### `get_post`

Get full details for a single post or page.

| Parameter | Type | Description |
|-----------|------|-------------|
| `id` | integer | Post ID |
| `slug` | string | Post slug (alternative to ID) |

Returns title, content (`post_content` as stored), `content_hash` and `content_bytes` (since 1.22.0; `content_hash` is what `update_post_content_patch` takes as `if_revision`), excerpt, status, URL, `parent` (0 for none), `menu_order`, author, categories, tags, `date` (the site's local time), `date_gmt` (UTC, or null for a draft with no date of its own) and `modified` (UTC).

#### `create_post`

Create a new post or page.

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `title` | string | Yes | | Post title |
| `content` | string | No | | HTML or plain text content |
| `status` | string | No | `draft` | `draft` or `publish` |
| `post_type` | string | No | `post` | `post` or `page` |
| `date` | string | No | now | Publish date in the site's local time, such as `2026-10-27T09:00:00` |
| `date_gmt` | string | No | | The same date in UTC. Send this or `date` |
| `allow_future` | boolean | No | `false` | Lets `status: publish` with a future date schedule the post |
| `author` | integer | No | you | A user who can edit this type of post. Someone else needs `edit_others_posts` |
| `parent` | integer | No | 0 | Pages only: the parent page. The URL becomes the parent's URL plus the new page's slug |
| `menu_order` | integer | No | 0 | Pages only: the order among its siblings |

**Capability:** `edit_posts`

#### `update_post`

Update an existing post's title, content, slug, excerpt, status, publish date, author, parent or menu order.

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `id` | integer | Yes | Post ID |
| `title` | string | No | New title |
| `content` | string | No | New content |
| `status` | string | No | `draft` or `publish` |
| `date` | string | No | Publish date in the site's local time, such as `2026-10-27T09:00:00`, with no offset |
| `date_gmt` | string | No | The same date in UTC. Send this or `date`: both are refused with `date_mismatch` if they are different moments |
| `allow_future` | boolean | No | See below. Default `false` |
| `author` | integer | No | A user who can edit this type of post. Someone else needs `edit_others_posts` |
| `slug` | string | No | Lowercase letters, numbers and single hyphens. Refused with `slug_conflict` when WordPress would not store it as sent |
| `parent` | integer | No | Pages only: the parent page, or `0` for none. See "Moving a page" |
| `menu_order` | integer | No | Pages only: the order among its siblings |
| `confirm_url_break` | boolean | No | Required for a slug change on a post that is not a draft, and for a new parent that moves a URL visitors can open |
| `redirect_old_urls` | boolean | No | With a new parent: a 301 from each published page's old URL. Default `true` when a published page moves |
| `return` | string | No | `full` (default) or `minimal`. See below |
| `dry_run` | boolean | No | Preview without saving |

**Capability:** `edit_posts`

**Response size (1.22.0).** A call with `content` returns `content_hash_before`, `content_hash_after`, `bytes_before` and `bytes_after`. With `return: "minimal"` the change receipts leave out `before_value` and `after_value`, and a dry run's `would_change` gives `content`, `title` and `excerpt` as `{bytes, sha256}`. The receipts keep the full values, so rollback is unchanged. A dry run shows the content as WordPress would store it, after its save filters. To change part of a long post, `update_post_content_patch` sends and returns much less.

**Slugs.** WordPress compares a page's slug with the pages and attachments under the same parent, and a post's with posts. A menu item or a page elsewhere with the same name is no conflict. A post whose new slug gives it a published page's URL gets a warning: WordPress shows the page there. A draft is checked as if published, so its slug does not become `-2` when it goes live. A slug WordPress keeps for itself, such as `feed`, is refused with the slug it would use instead.

**Moving a page.** A page's URL is its parent's URL plus its slug, so a new parent moves the page and every page under it.

- **Checks.** Only pages and other hierarchical types have a parent (`parent_not_supported`). A page cannot go under itself or a page below it (`parent_cycle`). The parent must be a page of the same type you can read (`invalid_parent`). A parent that is not published is allowed, with a warning. If a page there already has this page's slug, the move is refused with `slug_conflict` rather than renamed: send a new `slug` with it.
- **Confirmation.** When any of the URLs that move can be opened now, the call needs `confirm_url_break: true`. The refusal lists them.
- **Dry run.** `dry_run: true` returns `url_changes` (each page's `old_url` and `new_url`) and `redirects_planned`, and writes nothing.
- **Redirects.** By default each published page's old URL gets a 301 to its new one, through the redirect plugin `update_redirect` uses: Redirection, Safe Redirect Manager, Yoast Premium, or the plugin's own list. An old URL that already redirects is left as it is (`redirects_skipped`), and so is one with characters outside ASCII (`encoded_path`), which the plugin's own list and Safe Redirect Manager cannot match. Creating redirects needs an administrator; an Editor gets `redirects_need_admin` and can pass `redirect_old_urls: false`.
- **Moving back.** Moving a page back with a new call, rather than a rollback, takes away the redirect the first move left on its URL (`redirects_removed`), or it would loop. A redirect someone else set on a URL the move would give a page is refused with `new_url_redirected`: remove it first.
- **Undo.** One receipt (`page_attributes`) covers the parent, the order and a slug changed in the same call. Each entry in `redirects_created` names it as `rollback_id`. Rolling it back removes the redirects first, then puts the page back.

| The post | Given | Result |
|---|---|---|
| Published | A past date | Stays published, with the new date |
| Published | A future date | Refused with `future_date_on_published`, unless `allow_future` is true. Then it is scheduled, leaves the site until that date, and the response says so |
| Draft | Any date | Stays a draft, and uses the date when published |
| Draft with a future date | `status: publish` | Refused the same way, unless `allow_future` is true |
| Scheduled | A later date | Stays scheduled |
| Scheduled | A past date | Goes live, and the response says so |

Scheduling or publishing because of a date needs the capability to publish. If the permalink has the date in it, the response gives `previous_url`, and WordPress redirects the old address. Rolling back a date restores the date, the UTC date and the status together. The post's modified time is not restored.

#### `update_post_content_patch`

Edit part of a post's content without sending the whole post (1.22.0).

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `id` | integer | Yes | Post ID |
| `ops` | array | Yes | 1 to 50 operations, applied in order, all or nothing |
| `dry_run` | boolean | No | Preview the hashes, sizes, spans and sanitising without saving |
| `if_revision` | string | No | `content_hash` from `get_post`, or `content_hash_after` from an earlier patch. Refused with `revision_conflict` (and `current_revision`) if the content has changed |
| `idempotency_key` | string | No | For writes: the same key and arguments within 60 seconds return the first response with `idempotency_replay: true`; other arguments are refused with `idempotency_replay` |
| `allow_markup_removal` | boolean | No | See "Markup sanitising removes". Default `false` |

**Capability:** `edit_posts`, and `edit_post` on the post

The operations:

| `op` | Fields | What it does |
|---|---|---|
| `replace` | `find`, `replace` | Replaces `find`. `replace: ""` deletes it |
| `insert_before` | `anchor`, `html` | Inserts `html` in front of `anchor` |
| `insert_after` | `anchor`, `html` | Inserts `html` after `anchor` |
| `append` | `html` | Adds `html` at the end, as given, with no line break added |

- **Matching.** `find` and `anchor` are exact: they must match the content as `get_post` returns it, byte for byte, including line breaks and entities such as `&amp;`. Each must match exactly once in the content as the operations before it left it; overlapping matches count. No match is refused with `patch_no_match` and a `hint` when the text is there with entities, Windows line breaks or other capitals. Several matches are refused with `patch_multiple_matches`, the count and up to five `match_contexts`. Either way `op_index` names the operation and nothing is written.
- **Response.** No content: `content_hash_before`, `content_hash_after`, `bytes_before`, `bytes_after`, and `spans`. Each span is an edited region with `offset_before` and `offset_after` (bytes), `removed` and `inserted` (text over 400 bytes is shown as its start and end, with `removed_cut` / `inserted_cut`), `removed_bytes`, `inserted_bytes`, about 80 characters of `context_before` and `context_after`, and the `ops` behind it. Edits that touch or overlap are one span. `stored_matches_patch` is false when sanitising changed what was stored, with `stored_difference` (`markup_normalized` or `changed`) and `sanitized_report`.
- **Undo.** The change receipt (`post` / `content`) keeps the full content before and after, so `rollback` restores it byte for byte, and refuses with `rollback_conflict` when the post has changed since.
- **Markup sanitising removes.** Content is sanitised as `update_post` sanitises it. If the post already holds markup that sanitising removes, such as an iframe or a script added in wp-admin, any write to its content through MCP would remove it, so the patch is refused with `existing_markup_would_be_removed`, listing `removed_tags`, `removed_attributes` and `removed_css`. Ask the site owner; `allow_markup_removal: true` goes ahead, and the response's `existing_markup_removed` says what went.
- **Page builders.** Refused for posts built with Elementor (`elementor_active`: use the Elementor tools) and Beaver Builder (`beaver_builder_active`), where visitors do not see `post_content`. Divi and WPBakery posts keep their layout in shortcodes in the content: change text inside them, and the response carries a `notice`. On block posts, insert whole blocks with their `<!-- wp: -->` comments.
- **No change.** A patch that leaves the content as it is, or whose every change sanitising removes, returns `action: "no_change"` and writes nothing.

#### `search_posts`

Full-text search across posts and pages.

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `query` | string | Yes | | Search query |
| `per_page` | integer | No | 20 | Max results |

### Site Tools

#### `get_site_info`

Returns site name, URL, WordPress version, `plugin_version` (the IATO MCP version running on the site, since 1.19.2), active theme, plugin count, and `cache`: the page cache plugins found (`detected`) and notes about caches IATO cannot purge. No parameters required.

#### `get_site_settings`

Returns site title, tagline, admin email, timezone, permalink structure, the category and tag bases (`category_base`, `tag_base`; empty means WordPress's default), what the home page shows (`show_on_front`, `page_on_front`, `page_for_posts`), the site icon (`site_icon`) and the logo (`custom_logo`). Each of the last two is `{id, url}`, or null when none is set. A null `url` means the image no longer exists. From 512 pixels up WordPress uses the full image, so the icon's `url` can be larger than that.

**Capability:** `manage_options` (admin only)

#### `update_site_settings`

Sets the site title, the tagline, what the home page shows, the site icon, the logo and the permalink settings. Send only what should change; any other key is refused.

| Parameter | Option | Notes |
|---|---|---|
| `title` | `blogname` | Tags are removed |
| `tagline` | `blogdescription` | Tags are removed |
| `homepage_displays` | `show_on_front` | `posts` or `page` |
| `front_page_id` | `page_on_front` | A published page. Required when `homepage_displays` is `page` |
| `posts_page_id` | `page_for_posts` | A published page other than the front page, or `0` to clear |
| `site_icon` | `site_icon` | The favicon (browser tab, bookmark and app icon): an attachment ID, or `0` to clear it. See below |
| `custom_logo` | The theme's `custom_logo` | The logo: an attachment ID, or `0` to clear it. See below |
| `permalink_structure` | `permalink_structure` | Such as `/%postname%/` or `/blog/%postname%/`. See "Permalinks" below |
| `category_base` | `category_base` | Such as `topics`, or `""` for WordPress's default, `category` |
| `tag_base` | `tag_base` | Or `""` for WordPress's default, `tag` |

Accepts `dry_run`. Returns the before and after value of each option in `changes`, a change receipt per option changed (one `change_receipt`, or `change_receipts` for several), and a `cache` object: the whole site is purged.

**Site icon and logo.** Upload the image with `create_media` first, then send its ID. Clearing never deletes the attachment.

| Refused with | When |
|---|---|
| `attachment_not_found` | No attachment has that ID |
| `not_an_attachment` | The ID is a page or post |
| `attachment_in_trash` | The image is in the trash |
| `unsupported_image_type` | It is not PNG, JPEG, GIF or WebP, by its stored type or its real contents. SVG is refused |
| `attachment_not_ready` | Its sizes are still being generated (`create_media` with `defer_subsizes`). Try again shortly |
| `attachment_unreadable` | It has no metadata and its file is not on this server |
| `image_not_square` | Site icon only. The refusal gives the `width` and `height`. The image is not cropped |

- **Size.** A site icon should be 512x512 or larger. A smaller one is set, with an entry in `warnings`, because devices that ask for a larger icon will scale it up.
- **What it creates.** The sizes WordPress uses for a site icon (`sizes_created`; a dry run lists `would_create_sizes`), and nothing else. Its 512px icon is the full image, as WordPress does it, so an image larger than that stays larger. The icon is still set if the server cannot make a size, with a warning.
- **The same ID again.** Changes no setting and records no receipt, but creates any missing sizes. Use this to repair an icon set through Elementor's Site Favicon, which creates none.
- **The response** also has `icon_url_32` and `icon_url_192`, from WordPress's `get_site_icon_url()`.
- **Elementor.** Site Favicon and Site Logo in Elementor's Site Settings write these same two settings. When Site Settings has a saved image, a change here updates it too (`elementor_settings_synced`), because publishing Site Settings would otherwise put the old image back.
- **Browsers** keep favicons for a long time, so a correct page can still show the old icon in a tab for a while.

**Capability:** `manage_options` (admin only), and `edit_post` on the attachment, because the write changes its metadata.

**Permalinks.** These move the URL of every post and of the category, tag and author archives: under `/blog/%postname%/`, `/category/news/` becomes `/blog/category/news/`. Pages keep their URLs.

- **Accepted.** A structure starts and ends with `/`, contains `%postname%` or `%post_id%`, and uses only WordPress's tags (`%year%` `%monthnum%` `%day%` `%hour%` `%minute%` `%second%` `%post_id%` `%postname%` `%category%` `%author%`). Plain permalinks (an empty structure) are refused with `plain_permalinks_not_supported`. A site still on plain or `/index.php/` permalinks makes its first change in Settings > Permalinks, where WordPress checks the server can serve them (`permalinks_not_pretty`).
- **Confirmation.** Any change needs `confirm_url_break: true`. `dry_run: true` with it returns `moved_count`, the first 25 `url_changes` and the redirects it would create.
- **Redirects.** By default each moved URL gets a 301 (`redirect_old_urls`), at most 1,000. With more, or more than the plugin's own list (500) or Safe Redirect Manager can hold, none are created and `warnings` says so.
- **Bases** cannot start with a word WordPress uses for its own URLs (`page`, `feed`, `author`, `search`, `wp-json` and others) or with a number, and cannot be the start of the post URLs (`blog` with `/blog/%postname%/`).
- **Changing back.** A second change that puts URLs back where they were takes away the redirects the first one left (`redirects_removed_count`), or they would loop. A redirect someone else set on a URL that becomes live is refused with `new_url_redirected`.
- **Warnings.** A post whose new URL is already a published page's URL is named: WordPress shows the page there. A page at the start of the new structure, such as a page at `/blog/` with `/blog/%postname%/`, keeps working, and so does its `/blog/page/2/`.
- **Rewrite rules** are rebuilt by the first request after the change, as wp-admin does it.
- **Undo.** One receipt (`permalinks`) restores all three settings and removes the redirects it created.

#### `get_custom_css`

Returns the active theme's Additional CSS and the ID of the post it is stored in, or null when it has none.

**Capability:** `edit_theme_options`

#### `update_custom_css`

Sets the active theme's Additional CSS, which prints on every page. Send `css` to replace it all, or `append_css` to add to the end, with `dry_run` to preview.

- **Stored as sent.** Nothing is rewritten: it stores exactly what you send, or refuses. The limit is 200 KB, counted after appending (`css_too_large`).
- **Off-site loads are refused.** `@import`, or `url()` pointing at another host, is refused with `css_not_allowed`, and `found` says what it saw. CSS on every page can send data off-site if a client is tricked by injected instructions, so a person has to add that in the Customizer. With `append_css`, only what you add is checked.
- **Closing the style element.** Anything that would close it, such as `</style>`, is removed and listed in `sanitized_report`.
- **Text shaped like a tag.** `<a` and the like are refused with `css_not_allowed`, even in a comment, because WordPress below 7.1 removes them when it prints the CSS, which changes what the rest means. A less-than followed by a space is fine.
- **Appending.** If what is stored ends inside a comment, string or `url()`, `append_css` is refused with `stored_css_unreadable`, because what you add would be read as part of it. Send the whole CSS with `css`.
- **Response.** The sizes and hashes, and a short receipt, not the CSS. Rollback restores the previous CSS for the theme it was written for, even after a theme switch. The stored copy goes after 90 days, and WordPress's own revisions remain.

**Capability:** `manage_options`, and `edit_css` held by a real user, so a site key with no owner cannot use it.

---

### SEO Tools

#### `get_seo_data`

Get the SEO title and meta description for a post.

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `id` | integer | Yes | Post ID |

Returns the title, description, and which SEO plugin provided them (`yoast`, `rankmath`, `seopress`, or `fallback`).

#### `update_seo_data`

Update the SEO title and/or meta description for a post.

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `id` | integer | Yes | Post ID |
| `title` | string | No | New SEO title |
| `description` | string | No | New meta description |

**Capability:** `edit_posts`

### Media Tools

#### `get_media`

List media library items.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `per_page` | integer | 20 | Results per page (max 100) |
| `missing_alt` | boolean | false | Only return items with missing alt text |

#### `update_alt_text`

Update the alt text for a media attachment.

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `id` | integer | Yes | Attachment ID |
| `alt` | string | Yes | New alt text |

**Capability:** `edit_posts`

#### `create_media`

Upload an image. Base64 is reliable only up to about 3 KB, because the transport can drop or alter more. Use the chunked tools below for anything larger. URL ingestion is for an image that is already online.

- **`sha256`.** Send the digest of the original file. If the bytes that arrive differ, the call fails with `checksum_mismatch` and nothing is created. The response always gives `sha256` and `decoded_bytes`, so you can compare without sending one.
- **Damaged images.** Bytes that are not a whole image of the declared type fail with `invalid_image`, and `reason` says why. A PNG's checksums and end marker are checked, not only its header. Damaged pixels inside a JPEG can only be caught with a digest.
- **Sizes.** If WordPress could not make the sizes it expected, the response has `warnings` and `missing_sizes`. A small image legitimately has no sizes and gets no warning.

**Capability:** `upload_files`

#### Chunked uploads

For an image over about 3 KB:

1. **`media_upload_start`**: `filename`, `mime_type`, `total_bytes`, `sha256`, and optionally `alt_text`, `title`, `caption` and `attach_to_post`. Returns an `upload_id`. The limit is 15 MB, or less if the site's upload limit or Settings > IATO MCP > Media Uploads says so. That setting is 10 MB by default.
2. **`media_upload_chunk`**: `upload_id`, `index` (from 0) and `data`, the chunk's bytes in base64, up to about 3 KB decoded and 4 KB at most. Every chunk must be the size of the first, except the last. Optionally `chunk_sha256`. Sending a chunk again with the same contents is safe.
3. **`media_upload_finish`**: `upload_id`, and optionally `defer_subsizes`. Checks the total size, the `sha256` and the image, creates the attachment and returns what `create_media` returns, with a receipt. If it times out, call it again: it returns the same result and does not upload twice. If the earlier call stopped part way, the response has `recovered` and a warning, and any missing image sizes are made in the background.

An upload belongs to the connection that started it, and each connection can have five open. One with no activity for an hour is removed. A `checksum_mismatch` or `invalid_image` at the finish removes the upload, so start again.

**Capability:** `upload_files`

### Navigation Tools

#### `get_menus`

List all registered navigation menus with their item counts, and every menu location the theme registers with the menu in it (`locations`). No parameters required.

#### `get_menu_items`

Get all items in a navigation menu.

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `menu_id` | integer | Yes | Menu ID |

Returns each item's title, URL, parent ID, menu order, and matched WordPress post ID/slug.

#### `update_menu_item`

Add a page to a navigation menu or update an existing item.

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `menu_id` | integer | Yes | | Menu ID |
| `post_id` | integer | Yes | | Post/page ID to add |
| `parent_id` | integer | No | 0 | Parent menu item ID |
| `dry_run` | boolean | No | false | Preview without saving |

**Capability:** `edit_theme_options` (admin only)

#### `create_menu`

Create an empty navigation menu, optionally in a theme location. Add its links with `create_menu_item`. Elementor Pro's Nav Menu widget refers to a menu by the `slug` this returns.

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `name` | string | Yes | | Menu name, not in use by another menu |
| `location` | string | No | | Theme location slug, from `get_menus`. A menu already there is replaced in that location and kept |
| `dry_run` | boolean | No | false | Preview without saving |

**Capability:** `edit_theme_options` (admin only)

Rollback deletes the menu and gives the location back to the menu that held it. Deleting a menu deletes its items for good, so a menu that has items needs `force: true`. A menu given a location afterwards needs that change rolled back first, which puts the old menu back. WordPress keeps menu locations per theme, so a change that set a location cannot be rolled back after the theme is switched.

#### `assign_menu_location`

Put a menu in a theme location, or clear the location. The menu that was there is kept.

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `location` | string | Yes | | Theme location slug, from `get_menus` |
| `menu_id` | integer | Yes | | Menu ID, or 0 to clear the location |
| `dry_run` | boolean | No | false | Preview without saving |

**Capability:** `edit_theme_options` (admin only)

### Theme Builder Tools

Build the site-wide header and footer through your AI client: it can create the template, fill it, say where it shows, and check the result. These need Elementor Pro, except `section`, `container` and `page` templates. An IATO MCP key must be assigned to a user (Settings > IATO MCP) for these tools.

#### `create_elementor_template`

Create a template the way Add New Template does. It is built as a draft, filled, given its conditions and published last, so a failure on the way leaves nothing showing. A header or footer with conditions cannot be published empty, because it would replace the theme's with nothing: create a draft, fill it, then publish.

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `title` | string | Yes | | Template title |
| `template_type` | string | Yes | | `header`, `footer`, `single-post`, `single-page`, `archive`, `search-results`, `error-404`, `popup`, `section`, `container` or `page` |
| `status` | string | No | `draft` | `draft` or `publish`. A draft shows nowhere |
| `elementor_data` | string | No | | Full Elementor JSON |
| `conditions` | array | No | | Where it shows; see below |
| `dry_run` | boolean | No | false | Preview without saving |

**Capability:** `manage_options` (admin only)

Rollback moves the template to the trash. If it has been filled or changed since, rollback needs `force: true`, and the refusal says when it is live, because rolling back removes it from every page it shows on. On a site with no trash (`EMPTY_TRASH_DAYS` set to 0) it always needs `force`, because it deletes for good.

#### `set_elementor_template_conditions`

Set where a template shows. Elementor Pro keeps its own record of this, which decides what renders, so this goes through Pro rather than editing the template's data.

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `id` | integer | Yes | | Template ID, from `list_elementor_templates` |
| `conditions` | array | Yes | | Replaces what is there. An empty list removes them |
| `if_revision` | string | No | | Refuse if the conditions have changed since you read this `conditions_revision` |
| `dry_run` | boolean | No | false | Preview without saving |

**Capability:** `manage_options` (admin only)

Conditions are rules or strings: `{"type":"include","name":"general"}` or `include/general` for the entire site; `{"type":"exclude","name":"singular","sub_name":"page","sub_id":42}` or `exclude/singular/page/42` to leave out one page. Unknown names are refused with the list Pro registers.

The response says `verified: true` when the template is doing what its conditions say, and otherwise why not, such as `not_published` or `empty_template`. It warns when another published template may show on the same pages, because Elementor Pro shows one per URL: on the pages both cover, the narrower condition wins. A condition that can never show the template, such as an archive condition on a single page template, gets a warning rather than a refusal. If Elementor Pro's record has gone stale, sending the same conditions again rebuilds it (`cache_repaired`).

To see which header and footer a URL gets, use `resolve_url` and read `theme_locations`. A page using the Elementor Canvas template shows neither, and `hidden_by_page_template` says so; switch it to Elementor Full Width (`elementor_header_footer`) with `set_page_settings`.

### Taxonomy Tools

#### `get_terms`

List categories or tags with their post counts.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `taxonomy` | string | `category` | `category` or `post_tag` |

Returns each term's ID, name, slug, post count, and parent ID (for categories).

#### `assign_term`

Assign a category or tag to a post. Adds to existing terms (does not replace).

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `post_id` | integer | Yes | | Post ID |
| `term_id` | integer | Yes | | Term ID |
| `taxonomy` | string | No | `category` | `category` or `post_tag` |

**Capability:** `edit_posts`

### Comments

#### `get_comments`

List comments with optional filters.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `status` | string | `approve` | `approve`, `hold`, `spam`, or `trash` |
| `post_id` | integer | | Filter by post ID |
| `per_page` | integer | 20 | Max results |

---

### User Tools

#### `update_user_profile`

Changes the public fields of a profile: `display_name`, `nickname`, `first_name`, `last_name`, `description` and `url`, with `dry_run` to preview. It changes the authenticated user unless `user_id` is given. Any other key, including email, password and role, is refused with `field_not_allowed`.

`display_name` must be one of the names WordPress offers for that user under "Display name publicly as", or the call must set `nickname` to the same value. A refusal lists them in `offered`.

A site key with no owner has no user of its own, so it must send `user_id`.

**Capability:** `edit_user` on that user: yourself, or anyone if you hold `edit_users`.

---

### Page Assets Tools

These seven tools ship switched off. An administrator turns them on in **Settings > IATO MCP > Tools**. The **Page assets** tab of the same screen lists every page with page CSS or fonts, and every live preview link, with buttons to remove or revoke them.

#### `get_page_css` / `set_page_css`

`set_page_css` sets CSS for one post or page. It prints in that page's head only, after the theme's Additional CSS: on its own URL, on the front page when the page is the front page, and on preview links. Use it instead of a `<style>` block in an HTML widget.

- **Arguments:** `id`, then `css` to replace it all (an empty string removes it) or `append_css` to add to the end, and `dry_run`.
- **Same rules as Additional CSS:** at most 200 KB, nothing loaded from another site (`css_not_allowed`), and anything that would close the style element removed and reported.
- **`@property`:** a `syntax` descriptor such as `syntax:'<number>'` is kept.
- **Checked again when printed:** CSS that reached the page another way, such as a database edit, never prints unchecked.
- **Response and rollback:** a receipt whose rollback restores the previous CSS. Only that page's cache is purged.

**Capability:** `edit_post` on the page, and `edit_css` held by a real user (administrators and editors). A site key with no owner cannot use it.

#### `get_page_fonts` / `set_page_fonts`

`set_page_fonts` loads font families on one page only, through Elementor's own font loader, so the page's CSS can use a font the site does not load elsewhere.

- **`fonts`:** the list (at most 10; `[]` removes them).
- **Which families:** each must be one Elementor knows (Google fonts, system fonts, and Elementor Pro custom or Adobe fonts), spelled as Elementor lists it, or the call is refused with `unknown_font`.
- **Local hosting:** Elementor serves a Google font from your site when it already holds a copy, even with **Load Google Fonts Locally** off, and otherwise downloads one on the first page view when that setting is on. `served_from` says which for each family: `local`, `local_after_first_view` or `google`. `google_fonts_local` is true when every Google font on the page comes from your site, and `local_google_fonts_setting` is the setting itself (1.21.1).
- **Weights:** Elementor loads every weight of a family, so there is no weights option.

**Capability:** `edit_post` on the page. Needs Elementor.

#### `create_preview_link`

Makes a URL that shows one draft, pending or scheduled post to anyone who has it, without a login, so an AI client can look at its own work before it is published.

- **Lifetime:** `ttl_seconds`, 15 minutes by default and an hour at most. The link also stops working for good once the post is published or trashed, even if it goes back to draft.
- **Not for the posts page:** the page that lists your posts has no preview link (`preview_not_supported`).
- **Revoking:** roll back the link's receipt, or use **Revoke** in the Page assets tab.
- **Responses to it:** never cached by page caches, and marked `noindex` and `Referrer-Policy: no-referrer`.
- **Keep it private:** the token is in the URL, so access logs and analytics on that page record it.

**Capability:** `edit_post` on the post, and permission to publish it. An author can link their own drafts; a contributor cannot.

#### `get_page_script` / `set_page_script`

`set_page_script` stores inline JavaScript for one page, to run in its footer. Scripts written by an AI client are the main way injected instructions could cause harm, so:

- **It runs only after approval.** A stored script waits until an administrator reads it and approves it under **Settings > IATO MCP > Page assets**, entering their password. The approval is for that exact text: any change waits for approval again.
- **The setting.** **Allow page scripts** (Settings > IATO MCP, off by default) and the tool itself (Tools card, off by default) both have to be on. Turning either off, or deactivating the plugin, stops every page script and purges those pages from page caches, even when **Purge page caches after changes** is off. A CDN in front of the site may keep serving copies until they expire; the Page assets tab says so when it sees one.
- **The page's own content.** An approved script also runs for administrators who view the page while logged in, and editors can change the rest of the page. Prefer scripts that read nothing from the page's element IDs, names or data attributes.
- **Who may send one:** an administrator who may post unfiltered HTML, with a WordPress user behind the connection.
- **What it may hold:** inline JavaScript only, at most 100 KB, with no `<script`, `</script` or `<!--`. `<script>` is still removed from HTML widgets.
- **Invisible characters.** Direction controls, zero-width characters and line separators are refused, because they make the text you read differ from what runs. The approval screen marks every other character outside plain ASCII as `\u{…}`, so a look-alike letter in a name or address stands out.
- **Read every line before approving.** A script can do anything JavaScript can on that page, including sending data to other sites, and the plugin cannot tell what it does.
- **Undo.** A rollback restores the previous script. It runs again only if that exact text is still the approved one.
- **`get_page_script`:** `none`, `pending` or `approved`, with the size, the hash, who approved it (their display name) and when.
- **SSO sites.** Sites where administrators sign in without a WordPress password can replace the password check with the `iato_mcp_verify_script_approval` filter.
- **Known limit:** an AI agent that can operate your logged-in browser, and has your password or a password manager that fills it in, could approve a script itself.

#### What depends on the plugin

Page CSS and page fonts are printed by this plugin when the page renders.

- **Deactivated:** while the plugin is deactivated, those pages lose them. The Plugins screen warns before you deactivate it, with the number of pages affected.
- **Uninstalled:** deleting the plugin keeps page CSS and fonts, so they come back if you install it again. It removes preview links, page scripts and their approvals.
- **The alternative:** a `<style>` block in an HTML widget does not depend on the plugin. Choose it when that matters more.

#### Elementor write responses

- **What was stored:** in the responses of `update_elementor_widget` and `update_elementor_patch`, each change in `applied_patch` says `stored_matches_input`. When the stored value differs from what was sent, it also gives `stored_bytes`, `stored_sha256` and `stored_value`, and `stored_difference` says how (1.21.1):
  - `markup_normalized`: the same HTML written differently, for example single quotes rewritten as double quotes. Nothing was removed.
  - `keys_added` / `keys_removed`: the save added or dropped keys, listed in `added_paths` / `removed_paths`. Elementor's save drops `isInner` from a widget.
  - `changed`: a value differs otherwise. `sanitized_report` says what was removed.

  Key order does not count: Elementor writes an element's keys in its own order.
- **Patch ops on lists (1.21.1):** in `update_elementor_patch`, `add` at a list index inserts before the item there, `replace` overwrites it, and `/-` appends. `copy` and `move` insert the same way, and an index past the end is refused. Each op on a list item returns `list`, with the list's item ids afterwards, so a dry run shows where an insert lands. Before 1.21.1, `add` at an index replaced the item there.
- **Smaller responses:** pass `return: "minimal"` to those two tools and to `update_elementor_data`, on writes and dry runs, to get each value's size and hash instead of the value. That keeps a large widget's response small.

---

## <img src="iato-icon.png" alt="" width="28" align="top" /> IATO Bridge Tools

These 12 tools require an IATO API key. They call the IATO API, then enrich results with WordPress post IDs and slugs so the AI client can act on them directly.

### `get_iato_sitemap`

Returns the full site hierarchy from IATO with WordPress post IDs and slugs attached.

| Parameter | Type | Description |
|-----------|------|-------------|
| `sitemap_id` | integer | IATO sitemap ID (optional — uses most recent if omitted) |
| `crawl_id` | string | IATO crawl job ID used to pick the sitemap when `sitemap_id` is omitted (optional — falls back to the default crawl ID in Settings) |

Use this to understand your site structure before making navigation or link changes.

### `get_iato_seo_fixes`

Returns SEO issues with fix instructions. Auto-fixable issues (title, meta description, alt text) include current and suggested values. Manual issues (missing H1, duplicate H1, canonical) include step-by-step guidance.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `crawl_id` | string | settings default | IATO crawl ID |
| `severity` | string | all | `error`, `warning`, or `info` |
| `limit` | integer | 50 | Max issues |

**Auto-fixable issue types:**

| Issue | Fix Method |
|-------|-----------|
| Missing/bad title | `update_seo_data` |
| Missing/bad meta description | `update_seo_data` |
| Missing alt text | `update_alt_text` |

**Manual issue types:**

| Issue | Guidance Provided |
|-------|-------------------|
| Missing H1 | Add an H1 heading in the block editor |
| Duplicate H1 | Change extra H1s to H2 |
| Canonical issues | Add/correct canonical URL via SEO plugin |

### `get_iato_nav_audit`

Audits site navigation: lists menus with items, identifies orphan pages (pages not in any menu), and returns WordPress slugs for all pages so the AI client can add them to menus directly.

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `sitemap_id` | integer | Yes | IATO sitemap ID |

### `get_iato_orphan_pages`

Returns pages not linked from any navigation menu.

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `sitemap_id` | integer | Yes | IATO sitemap ID |

### `get_iato_taxonomy`

Returns IATO taxonomy (categories and tags) mapped to WordPress term IDs. Use this to audit content classification and identify mismatches between IATO and WordPress.

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `sitemap_id` | integer | Yes | IATO sitemap ID |

### `get_iato_content_gaps`

Returns pages with thin or low-quality content: low word count, missing H1, no images, or insufficient internal links.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `crawl_id` | string | settings default | IATO crawl ID |
| `min_word_count` | integer | 300 | Flag pages below this threshold |
| `limit` | integer | 20 | Max pages |

### `get_iato_broken_links`

Returns broken links found during crawl. Each result includes the broken URL, HTTP status code, anchor text, and the WordPress post that contains the link.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `crawl_id` | string | settings default | IATO crawl ID |
| `limit` | integer | 50 | Max broken links |

### `get_iato_suggestions`

Returns AI-prioritized improvement suggestions across SEO, content, links, and performance. This is the best starting point when you want to know the highest-impact changes to make.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `crawl_id` | string | settings default | IATO crawl ID |
| `focus_areas` | array | all | Filter: `seo`, `content`, `links`, `performance` |
| `limit` | integer | 10 | Max suggestions |

### `get_iato_perf_report`

Returns pages with poor load performance: slow load times, large page sizes, excessive images or scripts.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `crawl_id` | string | settings default | IATO crawl ID |
| `limit` | integer | 20 | Max pages |
| `min_load_time_ms` | integer | 2000 | Threshold in milliseconds |

### `list_iato_crawls`

Lists recent IATO crawl jobs with their status and IDs. Use it to find the latest completed `crawl_id` before reading SEO fixes, the sitemap or suggestions.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `limit` | integer | 20 | Max results |

### `get_iato_crawl_status`

Returns the status, progress and metadata of one crawl. Use it after `start_iato_crawl` to poll until the status is `completed`.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `crawl_id` | string | settings default | IATO crawl ID |

### `start_iato_crawl`

Starts a new IATO crawl and returns its `crawl_id`. Administrators only, because it uses your IATO quota.

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `url` | string | this site | URL to crawl |
| `max_pages` | integer | 1000 | Maximum pages to crawl |

---

## SEO Plugin Support

IATO MCP automatically detects and works with your installed SEO plugin.

| Priority | Plugin | Detection |
|----------|--------|-----------|
| 1 | Yoast SEO | `wordpress-seo/wp-seo.php` |
| 2 | RankMath | `seo-by-rank-math/rank-math.php` |
| 3 | SEOPress | `seopress/seopress.php` |
| 4 | Fallback | Native WordPress title, no description |

Detection happens once per request and is cached. The active SEO plugin is reported in responses from `get_seo_data` and `update_seo_data` so you always know which plugin is providing the data.

If no SEO plugin is installed, IATO MCP reads the native WordPress post title. SEO title and description writes require an active SEO plugin — the fallback mode is read-only.

---

## Page Caches

After a change, IATO purges the cache plugins it finds and adds a `cache` object to the tool's response:

```json
"cache": {
  "detected": ["litespeed"],
  "purged": true,
  "scope": "post",
  "notes": ["Hostinger server cache or a CDN may still hold the old page; purge it in hPanel or the CDN dashboard if changes don't appear."]
}
```

- **`detected`**: the cache plugins found: `litespeed`, `wp-rocket`, `w3-total-cache`, `wp-super-cache`, `wp-fastest-cache`, `sg-optimizer`.
- **`purged`**: `true` if IATO asked every detected plugin to purge and none failed, `false` if one failed or purging is off, `null` if none was found or nothing was written. It means the purge was requested: LiteSpeed acts on a response header and W3 Total Cache at the end of the request.
- **`scope`**: `post` or `all`, `null` when the call changed nothing. `post_ids` lists the pages when a bulk write touched several.
- **`notes`**: anything worth passing on, such as a CDN IATO cannot reach. Notes never change `purged`.

| Change | What is purged |
|---|---|
| One post or page, its SEO data, meta, Elementor content or featured image | That page, plus the home URL for the front page or posts page |
| The Elementor kit, Theme Builder templates, global widgets, saved templates | The whole site, and all Elementor CSS |
| Menus, terms, redirects, `update_site_settings`, `update_custom_css`, `update_user_profile` | The whole site |
| The date or author of a post that is or was published | The whole site: archives and listings change |
| A slug change, or unpublishing a post | The whole site: the old URL can't be derived from the post any more |
| A page's parent or menu order, or the permalink settings | The whole site: URLs, menus, breadcrumbs and page lists change |
| An image's alt text | The page the image is attached to. Other pages using the image stay cached, and the note says so |

A call that changes nothing, or a dry run, purges nothing. Dry runs and reads have no `cache` object.

Editing a page clears and rebuilds only that page's Elementor CSS, whichever setting is on. A developer can skip a purge with the `iato_mcp_cache_purge` filter (`$purge, $scope, $post_id`) or add their own with the `iato_mcp_after_cache_purge` action (`$scope, $post_id, $results`).

---

## Dry-Run Mode

Write operations that modify external data support `dry_run: true`. When enabled, the tool returns a preview of what *would* change without actually making any modifications.

Every tool that writes accepts it, and a tool that cannot preview refuses the flag with `dry_run_unsupported` instead of running.

Dry-run responses always include `"dry_run": true`, and an `action` such as `"would_update"`, `"would_create"`, `"would_delete"` or `"no_change"`. A preview runs the same checks as the real call, so it refuses what the real call would refuse. Updates list each field's before and after values in `would_change`. `not_checked` names what only a real write can reveal, such as another plugin's filter changing the value on save.

---

## Undoing Changes

Every write tool returns a `change_receipt` with a `change_id`. Pass it to the `rollback` tool to put back the value the change replaced. The receipt also says who made the change: the WordPress user, how they connected (site key, OAuth connection or Application Password) and, for OAuth, which application.

- **Who can undo a change.** The user who made it, or an administrator. An Editor cannot undo an Author's change, even on a post the Editor may edit. Changes recorded before version 1.13.0 keep the earlier rule: anyone allowed to edit the object.
- **Changes that were changed again.** If the value is no longer what the change left behind, because someone edited it afterwards in WordPress or another change came later, `rollback` refuses with `rollback_conflict` and shows the current and expected values. Undo the later change first, or pass `force: true` to overwrite it.
- **If a change cannot be undone.** A response with `"stored": false` and no `change_id` means the change was applied but its undo record could not be saved. Settings > IATO MCP > Diagnostics shows what went wrong and can check the plugin's database tables again.
- **Checking first.** `dry_run: true` reports what would be restored and whether the value has changed since, without writing anything.
- **Site settings.** Each option `update_site_settings` changed has its own receipt. A page that is no longer published cannot be restored as the front page or posts page.
- **Site icon and logo.** Rollback restores the previous attachment, or no icon or logo at all. An image that no longer exists cannot be restored, and a logo cannot be rolled back after a theme switch, because WordPress keeps one per theme. Rolling back `create_media` for the image in use needs `force`, which deletes the image and clears the setting.
- **Moved pages and permalinks.** Rolling back a new parent or a permalink change first removes the redirects the change created, then restores the page or the settings. A redirect someone changed since is kept and named in `warning`. A redirect stored by a plugin that is no longer active is left in place, with a warning. If a redirect cannot be removed, nothing is restored and the rollback can be run again.
- **Post dates and authors.** Rolling back a date restores the date, the UTC date and the status together. A scheduled post that has gone live since is a conflict. A previous author who no longer exists cannot be restored.
- **Custom CSS.** Rollback restores the previous CSS exactly, for the theme it was written for, and removes the CSS post if the change created it. The stored copy goes after 90 days.
- **User profiles.** One receipt covers all the fields in a call. Rollback restores them exactly, even where WordPress's filters would change them, and a user who no longer exists cannot be restored.
- **Elementor pages.** Elementor edits made with 1.13.0 or later can be undone exactly for 90 days, including content a person added elsewhere on the page. Each receipt keeps a copy of the page as it was, and a daily cleanup removes copies older than 90 days to keep the database small; the receipt itself stays. Older edits, and edits made with versions before 1.13.0, are restored in Elementor under History, then Revisions. Settings > IATO MCP Diagnostics shows when the cleanup last ran. A developer can change the period with the `iato_mcp_receipt_retention_days` filter (0 keeps every copy).

---

## Pages Sent Back to the WordPress Editor

Elementor's **Back to WordPress Editor** button turns Elementor off for a page but keeps its old layout, and visitors see the page's normal content. An Elementor edit would replace that content, so Elementor write tools refuse these pages with `elementor_not_active`, and `get_page_builder` reports them with `elementor_tree_present: true`.

To switch such a page to Elementor, call `update_elementor_data` with `activate_builder: true`. Try it with `dry_run: true` first. `rollback` then puts back the content, the setting and the old layout. If someone edited the content after the switch, `rollback` reports a conflict rather than overwriting the edit.

A new page with no layout needs none of this: `update_elementor_data` turns Elementor on for it.

Rollback also restores the content when the page had no elements yet and Elementor's flag was already on, which is what opening the Elementor editor and leaving without saving does. Rolling back a change that turned Elementor off is a conflict if the page was edited since, because turning it back on would hide that edit; `force: true` still does it.

---

## Example Prompts

Here are some things you can ask your AI client once connected:

### Content Management

> "Show me all draft posts and publish the ones that are ready."

> "Create a new blog post about our spring sale with a draft status."

> "Search for all posts mentioning 'pricing' and update their titles to be more SEO-friendly."

### SEO

> "Crawl my site and fix all missing meta descriptions."

> "Get the SEO data for my top 10 pages and suggest improvements."

> "Find all images with missing alt text and generate appropriate descriptions."

### Navigation & Structure

> "Show me pages that aren't in any navigation menu and add them to the right place."

> "Audit my main menu — are there any important pages missing?"

> "Find orphan pages and suggest which menu they should be added to."

### Analysis & Fixes

> "What are the most impactful improvements I can make to my site right now?"

> "Find all broken links and tell me which posts contain them."

> "Audit my categories and tags and suggest consolidations."

> "Show me pages that load slowly and explain why."

### Syncing

> "Sync all my published posts and pages to the IATO sitemap."

> "Push my WordPress categories and tags to IATO, preserving the hierarchy."

> "Sync my SEO metadata to IATO so the audit data is up to date."

---

## Troubleshooting

### "IATO API key not configured"

You'll see this error when using bridge or sync tools without an IATO API key. Go to **Settings → IATO MCP** and enter your key. You can get one free at [iato.ai](https://iato.ai).

### "Unauthorized" or 401 errors

- Check that your API key hasn't been regenerated — if it has, update your AI client config.
- Verify the `Authorization: Bearer <key>` header is being sent correctly.
- If using OAuth, try disconnecting and reconnecting through the Custom Connector flow. A connection that was revoked, that expired (180 days), whose approving administrator was deleted or demoted, or whose user was deleted, can no longer edit posts or was made an administrator answers 401 until it is approved again.

### A call is refused with a code that starts with `connection_`

The connection has limits. The message says which one. When the preset is the reason, it also names the preset and says where to change it (**Settings → IATO MCP → Connections**), and a paused connection's message says where to resume it. The response's `preset` field holds the preset's ID, and the **Connections** tab lists recent refusals. The AI client is told to stop and report the refusal to you rather than look for another way to do the same thing.

| Code | Meaning |
|---|---|
| `connection_paused` | An administrator paused it |
| `connection_tool_not_allowed` | The tool, post type, author or meta key is not allowed for it |
| `connection_not_owner` | The post or image was not created by this connection |
| `connection_post_locked` | The post is or was live, or is in the Trash, or the image is used by such a post |
| `connection_publish_not_allowed` | It may not publish, the post would be scheduled, or the post has a gallery or Elementor template shortcode that shows something unpublished |
| `connection_daily_limit` | It has published its number of posts for today |
| `connection_policy_invalid` | It has no permissions yet, or they cannot be read. Choose a preset on the Connections tab. |
| `connection_busy` | Another change by this connection is still running. Send the call again. |

If the client uses Basic authentication from another plugin, `connection_policy_invalid` means it has to change to a WordPress Application Password or OAuth.

### Tools not appearing in AI client

- Check the connection's preset under **Settings → IATO MCP → Connections**: a client sees only the tools it can use. A new Application Password with no preset sees none.
- Confirm the plugin is activated in WordPress.
- Check **Settings → IATO MCP** — disabled tools won't appear in the tool list.
- Bridge/sync tools only load when an IATO API key is configured.
- After turning a tool on, reconnect the connector in your AI client: clients read the tool list when they connect.

### SEO updates not working

- Verify you have Yoast SEO, RankMath, or SEOPress installed and active.
- The fallback mode (no SEO plugin) is read-only — title and description writes require a plugin.

### "Current user cannot edit_posts"

- The API key authenticates as the WordPress admin who activated the plugin.
- Ensure that admin account has the `edit_posts` capability (standard for administrators).

### Visitors still see the old page

Check `cache` in the tool's response. If `purged` is not `true`, or `notes` names a cache, purge that cache by hand. A CDN or host cache is out of IATO's reach. If `detected` is empty and the page is still stale, a cache IATO does not know is in front of the site: use the `iato_mcp_after_cache_purge` action to purge it automatically.

### Claude says "Couldn't register with sign-in service", or a connector never finishes

Claude shows one message for most sign-in failures, so look at what reached the site. **Settings → IATO MCP → Diagnostics** logs each step of signing in, and the Details column names the address and the reason:

| Row | What happened |
|---|---|
| `auth` · `iato_mcp_no_credentials` | The client reached the MCP address and has not signed in yet. Every new connection starts like this. |
| `oauth` · `register` | The client registered. An error row gives the reason, such as `rate_limited`. |
| `oauth` · `consent_login` | The browser was sent to the WordPress login. |
| `oauth` · `consent_shown` | The approval screen was shown. |
| `oauth` · `grant` | You approved the connection. |
| `oauth` · `token` | The client exchanged the approval for a token. An error row gives the reason. |
| `auth` · `iato_mcp_token_wrong_address` | A token was sent to an address it was not approved for, such as a token for `/message/agent` sent to `/message`. |

The last row tells you where to look:

- **No row at all.** The request did not reach WordPress. A firewall, CDN or security plugin blocked it. Let these paths through, for every visitor and without a cache: `/.well-known/oauth-protected-resource` and the paths under it, `/.well-known/oauth-authorization-server`, `/oauth/` (`register`, `authorize`, `token`, `revoke`) and `/wp-json/iato-mcp/`. Claude connects from Anthropic's servers over IPv4, not from your computer.
- **`register` with `rate_limited`.** Claude registers a new client on every attempt, and registration is limited to 10 per address in 10 minutes and 100 per site in an hour. Wait for the time the row gives, then add the connector again. Behind a proxy that sends every request from one address, the first limit applies to the whole site. A developer can raise both with the `iato_mcp_oauth_registration_limits` filter.
- **`grant` and no `token` row after it.** The site never received the token request. A refused one would appear as a `token` error. Check the firewall and CDN as above, then remove the connector in Claude and add it again. If it is a second connector to the same site, note that some clients may not complete sign-in at a second address. If that happens, use the [recommended setup](#recommended-setup-for-scheduled-agents) above.
- **`token` with success, but the connector still fails.** The site issued the token. Claude waits about 10 seconds for it, so check whether the site is slow to answer `/oauth/token`.

Rows for requests that have not signed in (no credentials, the login redirect, refused registrations and token requests) are logged once a minute per address and step, so scanners cannot push the rest out of the log.

**Page caches and CDNs.** The plugin tells page caches not to store these answers: it sends `Cache-Control: no-store`, LiteSpeed Cache's own no-cache header, and `DONOTCACHEPAGE`. A cache in front of WordPress that ignores them, or one that stored a 404 while the plugin was being installed or updated, can still break sign-in. LiteSpeed Cache, for example, keeps a 404 for an hour. After installing or updating the plugin, purge all caches, including the CDN or host cache, and exclude the paths above from them.

Also check:

- The site must be reachable over HTTPS.
- `/.well-known/oauth-protected-resource` and `/.well-known/oauth-authorization-server` should return JSON in a browser.
- If your site's address in Settings → General is `http://` but visitors reach it over `https://` (a TLS-terminating proxy), the plugin accepts the https resource and records it in Diagnostics.

---

## Data & Privacy

- **WordPress content** is never sent to IATO. IATO crawls your public URLs the same way a search engine would.
- **IATO API calls** only transmit crawl analysis data (URLs, scores, issues) — not your post content.
- The **IATO API** is only contacted when you use bridge or sync tools, and only if you've configured an API key.
- **OAuth tokens** stay between your WordPress site and the AI client — no data is sent to third parties during authentication.

For more information, see the [IATO Terms of Service](https://iato.ai/terms) and [IATO Privacy Policy](https://iato.ai/privacy).

---

<p align="center">
  <img src="iato-icon.png" alt="IATO" width="32" /><br>
  <sub>Built by <a href="https://iato.ai">IATO</a></sub>
</p>
