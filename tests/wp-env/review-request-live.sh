#!/bin/zsh
# Live checks for the review request (1.26.0) on a wp-env site: what counts, with real
# MCP calls over the site key and an OAuth connection a second administrator approved
# (a dry run, an error, an unchanged value and a read count nothing; 20 calls at once
# all count; rollbacks through the tool and the REST route take one off); the setup
# notice stops after the first counted change; who sees the request and on which
# screens; other IATO MCP notices, a notice in a tab and "Settings saved" keep it
# away; the 7 days, 10 changes and last-was-a-rollback rules, DISABLE_NAG_NOTICES and
# the filter; each answer without JavaScript, a bad nonce and an editor; an update
# (deactivate, activate, older db_version) does not bring it back; it ends by itself
# after 14 days; nothing about it reaches the AI client.
#
# Makes three users (two administrators and an editor), installs the test-only
# mu-plugin mu-review-request-test.php, and saves the setup wizard options. The
# cleanup removes the users, posts, OAuth client, mu-plugin and the review request's
# options, and puts the wizard options back; it also runs at the end.
#
#   tests/wp-env/review-request-live.sh [base-url]
#   KEEP=1 tests/wp-env/review-request-live.sh      leave everything for a look
#   tests/wp-env/review-request-live.sh --cleanup
# Another site: WPENV_DIR (its wp-env folder) and WPENV_SVC (default cli; tests-cli).
set -u
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
cd "${WPENV_DIR:-$REPO}"
export WPENV_SVC="${WPENV_SVC:-cli}"
W() { npx @wordpress/env run "$WPENV_SVC" "$@" 2>/dev/null </dev/null | tr -d '\r' | grep -v '^ℹ' | grep -v '^✔' | grep -v '^$'; }
MU=wp-content/mu-plugins/iato-mcp-test-review-request.php
P=$(W wp db prefix)
[ -n "$P" ] || { echo "WP-CLI does not answer; is the site running?"; exit 1; }

cleanup() {
	W wp eval '
		global $wpdb;
		foreach ( get_posts( [ "post_type" => "post", "post_status" => [ "any", "trash", "auto-draft" ], "numberposts" => -1, "s" => "review-live" ] ) as $p ) { wp_delete_post( $p->ID, true ); }
		$clients = $wpdb->get_col( "SELECT client_id FROM {$wpdb->prefix}iato_mcp_oauth_clients WHERE client_name LIKE \"review-live%\"" );
		foreach ( $clients as $c ) {
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT grant_id FROM {$wpdb->prefix}iato_mcp_oauth_grants WHERE client_id = %s", $c ) ) as $g ) {
				$wpdb->delete( $wpdb->prefix . "iato_mcp_connections", [ "connection_key" => "oauth:" . $g ] );
			}
			foreach ( [ "tokens", "grants", "clients" ] as $t ) { $wpdb->delete( $wpdb->prefix . "iato_mcp_oauth_" . $t, [ "client_id" => $c ] ); }
		}
		require_once ABSPATH . "wp-admin/includes/user.php";
		foreach ( [ "rr-admin2", "rr-admin3", "rr-editor" ] as $login ) {
			$u = get_user_by( "login", $login );
			if ( $u ) { wp_delete_user( $u->ID, 1 ); }
		}
		$wpdb->query( "DELETE o FROM {$wpdb->prefix}iato_mcp_connection_objects o LEFT JOIN {$wpdb->posts} p ON p.ID = o.object_id WHERE p.ID IS NULL" );
		foreach ( [ "iato_mcp_review_changes", "iato_mcp_review_first", "iato_mcp_review_last", "iato_mcp_review_shown", "iato_mcp_review_done", "iato_test_review_nag", "iato_test_review_filter_off", "iato_mcp_oauth_legacy_notice" ] as $o ) { delete_option( $o ); }
		$saved = get_option( "iato_test_review_wizard" );
		if ( is_array( $saved ) ) {
			foreach ( $saved as $name => $value ) {
				null === $value ? delete_option( $name ) : update_option( $name, $value );
			}
			delete_option( "iato_test_review_wizard" );
		}
		echo "cleanup done";
	' --user=admin
	W rm -f "$MU"
}
if [ "${1:-}" = "--cleanup" ]; then cleanup; exit 0; fi

export BASE="${1:-http://localhost:8888}" PREFIX="$P"
W mkdir -p wp-content/mu-plugins
W cp wp-content/plugins/mcp-wordpress/tests/wp-env/mu-review-request-test.php "$MU"
# The wizard options as they are, for the cleanup: activating the plugin sets one.
W wp eval 'if ( false === get_option( "iato_test_review_wizard" ) ) { $o = []; foreach ( [ "iato_mcp_show_wizard", "iato_mcp_wizard_dismissed" ] as $n ) { $v = get_option( $n, null ); $o[ $n ] = $v; } add_option( "iato_test_review_wizard", $o, "", "no" ); }' --user=admin >/dev/null
stamp=$(date +%s)
for login in rr-admin2 rr-admin3 rr-editor; do
	role=administrator; [ "$login" = rr-editor ] && role=editor
	W wp user create "$login" "$login-$stamp@example.test" --role=$role --user_pass="pw-$login-$stamp" --porcelain >/dev/null
done
export STAMP=$stamp KEY=$(W wp option get iato_mcp_key)

code=0
python3 -I "$REPO/tests/wp-env/review-request-live.py" || code=1
[ -n "${KEEP:-}" ] || cleanup
exit $code
