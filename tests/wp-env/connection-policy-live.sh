#!/bin/zsh
# Live checks for per-connection permissions (1.23.0) on the wp-env dev site, for OAuth,
# Application Password and site API key connections: every preset, ownership, the lock,
# the daily limit with calls sent at once, pausing during an upload, damaged policies,
# two OAuth connections at two addresses, what a restricted Application Password can
# still reach, and a full Elementor run. Policies are set through the real form in
# wp-admin, and OAuth connections made through the real approval screen.
#
# Installs Yoast SEO for the run when it is absent, and the test-only mu-plugin
# mu-connection-policy-probe.php. Both go in --cleanup, which also runs at the end.
#
#   tests/wp-env/connection-policy-live.sh [base-url]
#   KEEP=1 tests/wp-env/connection-policy-live.sh     leave everything for a look
#   ONLY=oauth|password|key|shown|cross ...           one part
#   tests/wp-env/connection-policy-live.sh --cleanup
# Another site: WPENV_DIR (its wp-env folder) and WPENV_SVC (default cli; tests-cli).
set -u
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
cd "${WPENV_DIR:-$REPO}"
export WPENV_SVC="${WPENV_SVC:-cli}"
W() { npx @wordpress/env run "$WPENV_SVC" "$@" 2>/dev/null </dev/null | grep -v '^ℹ' | grep -v '^✔' | grep -v '^$' | tr -d '\r'; }
MU=wp-content/mu-plugins/iato-mcp-test-connections.php
P=$(W wp db prefix)
[ -n "$P" ] || { echo "WP-CLI does not answer; is the site running?"; exit 1; }

cleanup() {
	W wp eval '
		global $wpdb;
		foreach ( get_posts( [ "post_type" => [ "post", "page", "attachment" ], "post_status" => [ "any", "trash", "auto-draft" ], "numberposts" => -1, "s" => "connection-live" ] ) as $p ) {
			"attachment" === $p->post_type ? wp_delete_attachment( $p->ID, true ) : wp_delete_post( $p->ID, true );
		}
		foreach ( get_terms( [ "taxonomy" => [ "category", "post_tag" ], "hide_empty" => false, "search" => "connection-live" ] ) as $t ) { wp_delete_term( $t->term_id, $t->taxonomy ); }
		foreach ( get_users( [ "login__in" => [ "admin", "author" ] ] ) as $u ) {
			foreach ( WP_Application_Passwords::get_user_application_passwords( $u->ID ) as $a ) {
				if ( str_starts_with( $a["name"], "live-connection-" ) ) {
					WP_Application_Passwords::delete_application_password( $u->ID, $a["uuid"] );
					$wpdb->delete( $wpdb->prefix . "iato_mcp_connections", [ "connection_key" => "app:" . $a["uuid"] ] );
					$wpdb->delete( $wpdb->prefix . "iato_mcp_refusals", [ "connection_key" => "app:" . $a["uuid"] ] );
				}
			}
		}
		// Passwords the run deleted itself, and what the site key was refused.
		foreach ( array_filter( explode( " ", "'"${UUIDS:-}"'" ) ) as $pair ) {
			foreach ( [ "connections", "refusals" ] as $t ) { $wpdb->delete( $wpdb->prefix . "iato_mcp_" . $t, [ "connection_key" => "app:" . substr( strrchr( $pair, "," ), 1 ) ] ); }
		}
		foreach ( [ "site_key", "" ] as $k ) { $wpdb->delete( $wpdb->prefix . "iato_mcp_refusals", [ "connection_key" => $k ] ); }
		$clients = $wpdb->get_col( "SELECT client_id FROM {$wpdb->prefix}iato_mcp_oauth_clients WHERE client_name LIKE \"connection-live%\"" );
		foreach ( $clients as $c ) {
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT grant_id FROM {$wpdb->prefix}iato_mcp_oauth_grants WHERE client_id = %s", $c ) ) as $g ) {
				$wpdb->delete( $wpdb->prefix . "iato_mcp_connections", [ "connection_key" => "oauth:" . $g ] );
				$wpdb->delete( $wpdb->prefix . "iato_mcp_refusals", [ "connection_key" => "oauth:" . $g ] );
			}
			foreach ( [ "tokens", "grants", "clients" ] as $t ) { $wpdb->delete( $wpdb->prefix . "iato_mcp_oauth_" . $t, [ "client_id" => $c ] ); }
		}
		$wpdb->query( "DELETE o FROM {$wpdb->prefix}iato_mcp_connection_objects o LEFT JOIN {$wpdb->posts} p ON p.ID = o.object_id WHERE p.ID IS NULL" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}iato_mcp_connections WHERE ended_at IS NOT NULL AND ( connection_key LIKE \"oauth:%\" AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}iato_mcp_oauth_grants g WHERE CONCAT( \"oauth:\", g.grant_id ) = connection_key ) )" );
		delete_option( "iato_test_other_basic" );
		foreach ( [ "force_publish", "rest_answered", "publish_on_upload" ] as $o ) { delete_option( "iato_test_" . $o ); }
		if ( get_option( "iato_test_connection_yoast" ) ) {
			require_once ABSPATH . "wp-admin/includes/plugin.php"; require_once ABSPATH . "wp-admin/includes/file.php";
			deactivate_plugins( "wordpress-seo/wp-seo.php" );
			delete_plugins( [ "wordpress-seo/wp-seo.php" ] );
			delete_option( "iato_test_connection_yoast" );
		}
		echo "cleanup done";
	' --user=admin
	W rm -f "$MU"
}
if [ "${1:-}" = "--cleanup" ]; then cleanup; exit 0; fi

export BASE="${1:-http://localhost:8888}" PREFIX="$P"
W wp user list --field=user_login | grep -qx author || W wp user create author author@example.test --role=author --user_pass=author-pass >/dev/null
W mkdir -p wp-content/mu-plugins
W cp wp-content/plugins/mcp-wordpress/tests/wp-env/mu-connection-policy-probe.php "$MU"
W wp plugin list --field=name | grep -qx wordpress-seo || { W wp plugin install wordpress-seo >/dev/null; W wp option update iato_test_connection_yoast 1 >/dev/null; }
W wp plugin activate wordpress-seo >/dev/null
# An older WordPress refuses the current Yoast SEO. (wp-env takes --version for itself.)
for v in 27.0 25.0 21.5; do
	[ "$(W wp plugin list --name=wordpress-seo --field=status)" = active ] && break
	W wp plugin install https://downloads.wordpress.org/plugin/wordpress-seo.$v.zip --force --activate >/dev/null
done
stamp=$(date +%s)
for n in LIMITED FULL NONE OTHER; do
	export "PW_$n=$(W wp user application-password create admin live-connection-$n-$stamp --porcelain)"
done
export PW_AUTHOR=$(W wp user application-password create author live-connection-AUTHOR-$stamp --porcelain)
export UUIDS="$(W wp user application-password list admin --fields=name,uuid --format=csv | grep "live-connection-.*-$stamp" | tr '\n' ' ')$(W wp user application-password list author --fields=name,uuid --format=csv | grep "live-connection-.*-$stamp" | tr '\n' ' ')"
export KEY=$(W wp option get iato_mcp_key)
export OTHER_BASIC="other-$stamp-$RANDOM"
W wp option update iato_test_other_basic "$OTHER_BASIC" >/dev/null

# The three kinds of connection, and what a post may show, run side by side; the checks
# across them, which also regenerate the key, run after.
LOGS=$(mktemp -d)
code=0
part() { ONLY=$1 python3 -I "$REPO/tests/wp-env/connection-policy-live.py" > "$LOGS/$1" 2>&1; echo $? > "$LOGS/$1.code"; }
if [ -n "${ONLY:-}" ]; then
	part "$ONLY"
else
	part oauth & part password & part key & part shown &
	wait
	part cross
fi
for log in "$LOGS"/*.code(N); do
	cat "${log%.code}"
	[ "$(cat "$log")" = 0 ] || code=1
done
rm -rf "$LOGS"
[ -n "${KEEP:-}" ] || cleanup
exit $code
