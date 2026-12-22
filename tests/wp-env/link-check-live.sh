#!/bin/zsh
# Live checks for the link check and the connection emails (1.25.0) on the wp-env dev
# site, for OAuth, Application Password and site API key connections: hold keeps a post
# with an unapproved address as a draft and emails it (an iframe, an image, an
# Elementor widget, a protocol-relative address, an address in the text, a look-alike
# host); approved and own addresses publish; notify publishes and emails; dry runs;
# rollback goes through the check; a scheduled post is checked when it is edited and
# when WordPress publishes it; with the check on, a Full access Application Password is
# refused by WordPress's own REST API; the first refusal each day is emailed once; the
# domain scan; a new approval keeps the settings; the warning before an OAuth
# connection ends. Settings go through the real form in wp-admin.
#
# Installs the test-only mu-plugin mu-link-check-mail.php, which keeps every email in an
# option instead of sending it. --cleanup removes it, the posts, the credentials and the
# mail, and puts the site key's policy back; it also runs at the end.
#
#   tests/wp-env/link-check-live.sh [base-url]
#   KEEP=1 tests/wp-env/link-check-live.sh      leave everything for a look
#   ONLY=oauth|password|key|site ...            one part
#   tests/wp-env/link-check-live.sh --cleanup
# Another site: WPENV_DIR (its wp-env folder) and WPENV_SVC (default cli; tests-cli).
set -u
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
cd "${WPENV_DIR:-$REPO}"
export WPENV_SVC="${WPENV_SVC:-cli}"
W() { npx @wordpress/env run "$WPENV_SVC" "$@" 2>/dev/null </dev/null | tr -d '\r' | grep -v '^ℹ' | grep -v '^✔' | grep -v '^$'; }
MU=wp-content/mu-plugins/iato-mcp-test-link-mail.php
P=$(W wp db prefix)
[ -n "$P" ] || { echo "WP-CLI does not answer; is the site running?"; exit 1; }

cleanup() {
	W wp eval '
		global $wpdb;
		foreach ( get_posts( [ "post_type" => [ "post", "page" ], "post_status" => [ "any", "trash", "auto-draft" ], "numberposts" => -1, "s" => "link-live" ] ) as $p ) { wp_delete_post( $p->ID, true ); }
		foreach ( get_users( [ "login__in" => [ "admin" ] ] ) as $u ) {
			foreach ( WP_Application_Passwords::get_user_application_passwords( $u->ID ) as $a ) {
				if ( str_starts_with( $a["name"], "link-live-" ) ) {
					WP_Application_Passwords::delete_application_password( $u->ID, $a["uuid"] );
					foreach ( [ "connections", "refusals" ] as $t ) { $wpdb->delete( $wpdb->prefix . "iato_mcp_" . $t, [ "connection_key" => "app:" . $a["uuid"] ] ); }
				}
			}
		}
		$clients = $wpdb->get_col( "SELECT client_id FROM {$wpdb->prefix}iato_mcp_oauth_clients WHERE client_name LIKE \"link-live%\"" );
		foreach ( $clients as $c ) {
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT grant_id FROM {$wpdb->prefix}iato_mcp_oauth_grants WHERE client_id = %s", $c ) ) as $g ) {
				foreach ( [ "connections", "refusals" ] as $t ) { $wpdb->delete( $wpdb->prefix . "iato_mcp_" . $t, [ "connection_key" => "oauth:" . $g ] ); }
			}
			foreach ( [ "tokens", "grants", "clients" ] as $t ) { $wpdb->delete( $wpdb->prefix . "iato_mcp_oauth_" . $t, [ "client_id" => $c ] ); }
		}
		$wpdb->query( "DELETE o FROM {$wpdb->prefix}iato_mcp_connection_objects o LEFT JOIN {$wpdb->posts} p ON p.ID = o.object_id WHERE p.ID IS NULL" );
		$saved = get_option( "iato_test_link_site_key_policy" );
		if ( is_string( $saved ) && "" !== $saved ) {
			$wpdb->update( $wpdb->prefix . "iato_mcp_connections", [ "policy" => $saved, "refusal_mailed_day" => null ], [ "connection_key" => "site_key" ] );
		}
		$wpdb->delete( $wpdb->prefix . "iato_mcp_refusals", [ "connection_key" => "site_key", "tool_name" => "update_custom_css" ] );
		$wpdb->delete( $wpdb->prefix . "iato_mcp_refusals", [ "connection_key" => "site_key", "code" => "connection_link_held" ] );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE \"iato\\_test\\_mail\\_%\" OR option_name IN ( \"iato_test_link_site_key_policy\", \"iato_test_mail_works\" )" );
		echo "cleanup done";
	' --user=admin
	W rm -f "$MU"
}
if [ "${1:-}" = "--cleanup" ]; then cleanup; exit 0; fi

export BASE="${1:-http://localhost:8888}" PREFIX="$P"
W mkdir -p wp-content/mu-plugins
W cp wp-content/plugins/mcp-wordpress/tests/wp-env/mu-link-check-mail.php "$MU"
# The site key's policy as it was, for the cleanup.
W wp eval 'global $wpdb; $p = $wpdb->get_var( "SELECT policy FROM {$wpdb->prefix}iato_mcp_connections WHERE connection_key = \"site_key\"" ); if ( null !== $p && false === get_option( "iato_test_link_site_key_policy" ) ) { add_option( "iato_test_link_site_key_policy", $p, "", "no" ); }' --user=admin >/dev/null
stamp=$(date +%s)
export PW_LINK=$(W wp user application-password create admin link-live-$stamp --porcelain)
export UUID_LINK=$(W wp user application-password list admin --fields=name,uuid --format=csv | grep "link-live-$stamp" | cut -d, -f2)
export KEY=$(W wp option get iato_mcp_key)

code=0
if [ -n "${ONLY:-}" ]; then
	python3 -I "$REPO/tests/wp-env/link-check-live.py" || code=1
else
	for part in oauth password key site; do
		ONLY=$part python3 -I "$REPO/tests/wp-env/link-check-live.py" || code=1
	done
fi
[ -n "${KEEP:-}" ] || cleanup
exit $code
