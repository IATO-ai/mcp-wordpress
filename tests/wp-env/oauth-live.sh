#!/bin/zsh
# Live OAuth checks (1.13.0) against the wp-env dev site: metadata, dynamic
# registration rules and limits, consent screen, single-use codes, per-client
# tokens, refresh rotation, revocation (endpoint and Settings), expiry, user
# checks, connections that act as another user (1.24.0), client pruning.
# Provisions a second and third administrator, an editor, two authors and a subscriber,
# then runs tests/wp-env/oauth-live.py, which drives WP-CLI itself for the
# role changes and backdating it needs.
#
#   tests/wp-env/oauth-live.sh [base-url]
#   tests/wp-env/oauth-live.sh --cleanup
# Another site: WPENV_DIR (its wp-env folder) and WPENV_SVC (default cli), with its base-url.
set -eu
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
cd "${WPENV_DIR:-$REPO}"
export WPENV_SVC="${WPENV_SVC:-cli}"
W() { npx @wordpress/env run "$WPENV_SVC" "$@" 2>/dev/null </dev/null | tr -d '\r' | grep -v '^ℹ' | grep -v '^✔' | grep -v '^$'; }

if [ "${1:-}" = "--cleanup" ]; then
	set +e
	for u in oauth2admin oauthed oauthagent oauthagent2 oauthsub oauth3admin; do W wp user get "$u" --field=ID >/dev/null 2>&1 && W wp user delete "$u" --yes --reassign=1; done
	for id in $(W wp post list --user=admin --post_type=post --post_status=any --s=oauth-live --format=ids | tr ' ' '\n'); do W wp post delete "$id" --force; done
	P=$(W wp db prefix)
	W wp db query "DELETE FROM ${P}iato_mcp_oauth_tokens WHERE client_id IN (SELECT client_id FROM ${P}iato_mcp_oauth_clients WHERE client_name LIKE 'oauth-live%')"
	W wp db query "DELETE FROM ${P}iato_mcp_oauth_clients WHERE client_name LIKE 'oauth-live%'"
	W wp db query "DELETE FROM ${P}options WHERE option_name LIKE '_transient_iato_mcp_oauth_reg_%' OR option_name LIKE '_transient_timeout_iato_mcp_oauth_reg_%'"
	echo "cleanup done"
	exit 0
fi
BASE="${1:-http://localhost:8888}"
W wp user get oauth2admin --field=ID >/dev/null 2>&1 || W wp user create oauth2admin oauth2admin@example.test --role=administrator --user_pass=oauth2-pass >/dev/null
W wp user get oauthed --field=ID >/dev/null 2>&1 || W wp user create oauthed oauthed@example.test --role=editor --user_pass=oauthed-pass >/dev/null
# 1.24.0: users a connection can act as, and one it cannot. Made afresh each run, because
# the run deletes some and changes the roles of others.
for u in oauthagent oauthagent2 oauthsub oauth3admin; do W wp user get "$u" --field=ID >/dev/null 2>&1 && W wp user delete "$u" --yes --reassign=1 >/dev/null; done
W wp user create oauthagent oauthagent@example.test --role=author --user_pass=oauthagent-pass >/dev/null
W wp user create oauthagent2 oauthagent2@example.test --role=author --user_pass=oauthagent2-pass >/dev/null
W wp user create oauthsub oauthsub@example.test --role=subscriber --user_pass=oauthsub-pass >/dev/null
W wp user create oauth3admin oauth3admin@example.test --role=administrator --user_pass=oauth3-pass >/dev/null
export BASE
export KEY=$(W wp option get iato_mcp_key)
export PREFIX=$(W wp db prefix)
python3 -I "$REPO/tests/wp-env/oauth-live.py"
