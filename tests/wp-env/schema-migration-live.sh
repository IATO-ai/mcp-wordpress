#!/bin/zsh
# Live checks for the schema-version migrations on the wp-env dev site:
# a site that ran a pre-release build (db_version already the plugin version, OAuth
# tables but no grants table, no schema option) gets the grants table and the
# backfill; replaying all steps is a no-op for the data; the pre-1.13.0 path
# still carries the client option over; a site at schema 3 gets the receipt
# actor and call-log credential columns (step 4) with its rows intact; a site
# at schema 4 gets receipts.pruned_at and the cleanup index (step 5); a site at
# schema 5 gets its Elementor element cache refreshed (step 6); a site at
# schema 6 gets its tables repaired and checked (step 7), and a database that
# refuses the repair leaves a usable site, a recorded problem and an hourly
# retry (test-only mu-plugin tests/wp-env/mu-schema-refuse-alter.php); a site at
# schema 7 (1.22.0) gets the connection tables with Full access for every
# connection it has (step 8), and running the steps again gives nothing back to
# one that has been restricted or is new; a site at schema 8 (1.23.0) gets the
# grants' approved_by, filled with the user each grant acts as (step 9), and a
# replay leaves a grant approved for another user as it is; a site at schema 9
# (1.24.0) gets the connections table's refusal_mailed_day and end_warned_at
# (step 10), and a replay keeps their values.
#
# All state is prepared and read through `wp db query`, which does not boot
# WordPress: any `wp option` / `wp eval` call would run the plugin's
# migrations itself before executing and hide what the HTTP load does.
#   tests/wp-env/schema-migration-live.sh [base-url]
# Another site: WPENV_DIR (its wp-env folder) and WPENV_SVC (default cli), with its base-url.
set -u
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
cd "${WPENV_DIR:-$REPO}"
W() { npx @wordpress/env run "${WPENV_SVC:-cli}" "$@" 2>/dev/null </dev/null | tr -d '\r' | grep -v '^ℹ' | grep -v '^✔' | grep -v '^$'; }
Q() { W wp db query "$1" --skip-column-names | tail -1; }
X() { W wp db query "$1" >/dev/null; }
B="${1:-http://localhost:8888}"
P=$(W wp db prefix)
O="${P}options"
pass=0; fail=0
check() { if [ "$2" = "$3" ]; then echo "  PASS  $1"; pass=$((pass+1)); else echo "  FAIL  $1: got '$2', want '$3'"; fail=$((fail+1)); fi; }
load() { curl -s -o /dev/null "$B/"; }
opt() { Q "SELECT option_value FROM $O WHERE option_name='$1'"; }
setopt_() { X "INSERT INTO $O (option_name, option_value, autoload) VALUES ('$1', '$2', 'off') ON DUPLICATE KEY UPDATE option_value='$2'"; }
delopt() { X "DELETE FROM $O WHERE option_name='$1'"; }
LATEST=$(grep -o "VERSION = [0-9]*" "$REPO/includes/class-schema.php" | grep -o '[0-9]*$')
PLUGIN_VERSION=$(grep -o "IATO_MCP_VERSION', '[0-9.]*" "$REPO/iato-mcp.php" | grep -o '[0-9.]*$')

# Seed one grant so the backfill has something to derive.
GRANT=$(python3 -c 'import secrets;print(secrets.token_hex(16))')
NOW=$(date -u +'%Y-%m-%d %H:%M:%S')
X "INSERT INTO ${P}iato_mcp_oauth_tokens (kind, token_hash, grant_id, client_id, user_id, redirect_uri, granted_at, created_at, expires_at) VALUES ('access', SHA2('schema-live-$GRANT', 256), '$GRANT', 'schema-live', 1, 'https://claude.ai/cb', '$NOW', '$NOW', DATE_ADD('$NOW', INTERVAL 1 HOUR))"
TOKENS_BEFORE=$(Q "SELECT COUNT(*) FROM ${P}iato_mcp_oauth_tokens")
CLIENTS_BEFORE=$(Q "SELECT COUNT(*) FROM ${P}iato_mcp_oauth_clients")
GRANT_IDS=$(Q "SELECT COUNT(DISTINCT grant_id) FROM ${P}iato_mcp_oauth_tokens")

echo "# A. site that ran a pre-release build: db_version already $PLUGIN_VERSION, no grants table, no schema option"
setopt_ iato_mcp_db_version "$PLUGIN_VERSION"
delopt iato_mcp_schema_version
delopt iato_mcp_oauth_grants_backfilled
X "DROP TABLE IF EXISTS ${P}iato_mcp_oauth_grants"
check "grants table gone before the load" "$(Q "SHOW TABLES LIKE '${P}iato_mcp_oauth_grants'")" ""
check "schema option gone before the load" "$(opt iato_mcp_schema_version)" ""
load
check "schema version recorded" "$(opt iato_mcp_schema_version)" "$LATEST"
check "grants table created" "$(Q "SHOW TABLES LIKE '${P}iato_mcp_oauth_grants'")" "${P}iato_mcp_oauth_grants"
check "one grant row per grant_id in the token table" "$(Q "SELECT COUNT(*) FROM ${P}iato_mcp_oauth_grants")" "$GRANT_IDS"
check "seeded grant backfilled with its client and user" "$(Q "SELECT CONCAT(client_id,':',user_id,':',IFNULL(revoked_at,'live')) FROM ${P}iato_mcp_oauth_grants WHERE grant_id='$GRANT'")" "schema-live:1:live"
check "token rows untouched" "$(Q "SELECT COUNT(*) FROM ${P}iato_mcp_oauth_tokens")" "$TOKENS_BEFORE"
check "db_version unchanged (it is not the gate any more)" "$(opt iato_mcp_db_version)" "$PLUGIN_VERSION"
check "old one-shot flag retired" "$(opt iato_mcp_oauth_grants_backfilled)" ""

echo "# B. replaying every step is harmless"
delopt iato_mcp_schema_version
load
check "schema version back to the latest" "$(opt iato_mcp_schema_version)" "$LATEST"
check "grant rows unchanged" "$(Q "SELECT COUNT(*) FROM ${P}iato_mcp_oauth_grants")" "$GRANT_IDS"
check "token rows unchanged" "$(Q "SELECT COUNT(*) FROM ${P}iato_mcp_oauth_tokens")" "$TOKENS_BEFORE"
check "client rows unchanged" "$(Q "SELECT COUNT(*) FROM ${P}iato_mcp_oauth_clients")" "$CLIENTS_BEFORE"

echo "# C. pre-1.13.0 site: option-based clients carried over, flags set"
delopt iato_mcp_schema_version
setopt_ iato_mcp_db_version 1.12.1
delopt iato_mcp_oauth_legacy_key
delopt iato_mcp_oauth_legacy_notice
LEGACY=$(php -r 'echo serialize(["schemaold" => ["client_name" => "Schema Old", "redirect_uris" => ["https://claude.ai/api/mcp/auth_callback"], "created" => time() - 86400]]);')
setopt_ iato_mcp_oauth_clients "$LEGACY"
check "legacy option in place before the load" "$(opt iato_mcp_oauth_clients | grep -c schemaold)" "1"
load
check "legacy client row created and authorized" "$(Q "SELECT CONCAT(client_name,':',IF(authorized_at IS NULL,'pending','authorized')) FROM ${P}iato_mcp_oauth_clients WHERE client_id='schemaold'")" "Schema Old:authorized"
check "legacy option removed" "$(opt iato_mcp_oauth_clients)" ""
check "legacy-key flag set" "$(opt iato_mcp_oauth_legacy_key)" "1"
check "notice flag set" "$(opt iato_mcp_oauth_legacy_notice)" "1"
check "db_version bumped to the plugin version" "$(opt iato_mcp_db_version)" "$PLUGIN_VERSION"
check "schema version latest again" "$(opt iato_mcp_schema_version)" "$LATEST"
load
check "second load: client not duplicated" "$(Q "SELECT COUNT(*) FROM ${P}iato_mcp_oauth_clients WHERE client_id='schemaold'")" "1"

echo "# D. site at schema 3: step 4 adds the actor and credential columns, rows intact"
R="${P}iato_change_receipts"
L="${P}iato_mcp_call_log"
col() { Q "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$1' AND COLUMN_NAME = '$2'"; }
# MariaDB's instant DROP COLUMN keeps the column in the table's metadata, where
# it still counts towards the row size limit. Enough runs of this suite on one
# site make ADD COLUMN fail with error 1118, and dbDelta does not report it.
# A rebuild clears them, so each run starts clean. The plugin never drops columns.
X "ALTER TABLE $R FORCE"
X "ALTER TABLE $L FORCE"
for c in actor_user_id actor_kind actor_client_id rolled_back_by_user_id rolled_back_by_kind rolled_back_by_client_id; do
	[ "$(col "$R" "$c")" = "1" ] && X "ALTER TABLE $R DROP COLUMN $c"
done
for c in credential_kind client_id; do
	[ "$(col "$L" "$c")" = "1" ] && X "ALTER TABLE $L DROP COLUMN $c"
done
OLDCID="wr_$(python3 -c 'import secrets;print(secrets.token_hex(8))')"
X "INSERT INTO $R (change_id, post_id, target_type, field, before_value, after_value, applied_at) VALUES ('$OLDCID', 1, 'post', 'title', 'schema-live-before', 'schema-live-after', UTC_TIMESTAMP())"
RECEIPTS_BEFORE=$(Q "SELECT COUNT(*) FROM $R")
CALLS_BEFORE=$(Q "SELECT COUNT(*) FROM $L")
setopt_ iato_mcp_schema_version 3
check "actor columns gone before the load" "$(col "$R" actor_kind)$(col "$L" credential_kind)" "00"
load
check "schema version latest (step 4 and later ran)" "$(opt iato_mcp_schema_version)" "$LATEST"
for c in actor_user_id actor_kind actor_client_id rolled_back_by_user_id rolled_back_by_kind rolled_back_by_client_id; do
	check "receipts column $c added" "$(col "$R" "$c")" "1"
done
check "call log column credential_kind added" "$(col "$L" credential_kind)" "1"
check "call log column client_id added" "$(col "$L" client_id)" "1"
check "actor_user_id index added" "$(Q "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$R' AND INDEX_NAME = 'actor_user_id'")" "1"
check "one primary key, unchanged" "$(Q "SELECT GROUP_CONCAT(COLUMN_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$R' AND INDEX_NAME = 'PRIMARY'")" "id"
check "existing receipt kept, actor NULL (recorded before actors)" "$(Q "SELECT CONCAT(after_value, ':', IFNULL(actor_kind, 'NULL'), ':', IFNULL(actor_user_id, 'NULL')) FROM $R WHERE change_id = '$OLDCID'")" "schema-live-after:NULL:NULL"
check "receipt rows unchanged" "$(Q "SELECT COUNT(*) FROM $R")" "$RECEIPTS_BEFORE"
check "call log rows kept (the load adds none: no MCP call)" "$(Q "SELECT COUNT(*) FROM $L")" "$CALLS_BEFORE"
delopt iato_mcp_schema_version
load
check "replaying every step keeps the columns and the rows" "$(opt iato_mcp_schema_version):$(col "$R" actor_kind):$(Q "SELECT COUNT(*) FROM $R")" "$LATEST:1:$RECEIPTS_BEFORE"
X "DELETE FROM $R WHERE change_id = '$OLDCID'"

echo "# E. site at schema 4: step 5 adds pruned_at and the cleanup index"
idx() { Q "SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$1' AND INDEX_NAME = '$2'"; }
X "ALTER TABLE $R FORCE"
[ "$(col "$R" pruned_at)" = "1" ] && X "ALTER TABLE $R DROP COLUMN pruned_at"
[ "$(idx "$R" target_applied)" = "1" ] && X "ALTER TABLE $R DROP INDEX target_applied"
OLDCID="wr_$(python3 -c 'import secrets;print(secrets.token_hex(8))')"
X "INSERT INTO $R (change_id, post_id, target_type, field, before_value, after_value, applied_at, actor_user_id, actor_kind) VALUES ('$OLDCID', 1, 'elementor_widget', 'elementor:document:patch', '[]', 'sha256:schema-live', UTC_TIMESTAMP(), 1, 'site_key')"
setopt_ iato_mcp_schema_version 4
check "pruned_at and index gone before the load" "$(col "$R" pruned_at)$(idx "$R" target_applied)" "00"
load
check "schema version latest (step 5 and later ran)" "$(opt iato_mcp_schema_version)" "$LATEST"
check "pruned_at added" "$(col "$R" pruned_at)" "1"
check "index on (target_type, applied_at) added" "$(Q "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$R' AND INDEX_NAME = 'target_applied'")" "target_type,applied_at"
check "existing receipt kept, not pruned" "$(Q "SELECT CONCAT(before_value, ':', IFNULL(pruned_at, 'NULL'), ':', actor_kind) FROM $R WHERE change_id = '$OLDCID'")" "[]:NULL:site_key"
X "DELETE FROM $R WHERE change_id = '$OLDCID'"

echo "# F. site at schema 5: step 6 refreshes Elementor's element cache"
PM="${P}postmeta"
EC_KEY="$(python3 -c 'import secrets;print(secrets.token_hex(16))')"
EC_POST=$(Q "SELECT ID FROM ${P}posts WHERE post_type='page' ORDER BY ID LIMIT 1")
setopt_ _elementor_element_cache_unique_id "$EC_KEY"
X "INSERT INTO $PM (post_id, meta_key, meta_value) VALUES ($EC_POST, '_elementor_element_cache', '{\"timeout\":1}')"
setopt_ iato_mcp_schema_version 5
check "cached row present before the load" "$(Q "SELECT COUNT(*) > 0 FROM $PM WHERE meta_key='_elementor_element_cache' AND post_id=$EC_POST")" "1"
load
check "schema version latest" "$(opt iato_mcp_schema_version)" "$LATEST"
NEWK=$(opt _elementor_element_cache_unique_id)
check "key replaced" "$([ "$NEWK" != "$EC_KEY" ] && [ "${#NEWK}" = "32" ] && echo yes)" "yes"
check "the row written before the load is gone" "$(Q "SELECT COUNT(*) FROM $PM WHERE meta_key='_elementor_element_cache' AND meta_value='{\"timeout\":1}'")" "0"
check "one second pass scheduled" "$(Q "SELECT option_value LIKE '%iato_mcp_element_cache_sweep%' FROM $O WHERE option_name='cron'")" "1"
load
check "another load does not replace it again" "$(opt _elementor_element_cache_unique_id)" "$NEWK"
echo "# G. site at schema 5 that never ran Elementor's cache: no key is created"
delopt _elementor_element_cache_unique_id
setopt_ iato_mcp_schema_version 5
curl -s -o /dev/null "$B/wp-login.php"
check "schema version latest" "$(opt iato_mcp_schema_version)" "$LATEST"
check "no key created" "$(opt _elementor_element_cache_unique_id)" ""

echo "# H. site at schema 6: step 7 widens receipts.field and leaves a healthy site alone"
coltype() { Q "SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$1' AND COLUMN_NAME = '$2'" | tr '\t' ':'; }
X "ALTER TABLE $R FORCE"
X "ALTER TABLE $R MODIFY COLUMN field VARCHAR(100) NOT NULL"
check "field is narrow before the load" "$(coltype "$R" field)" "varchar:100"
RECEIPTS_BEFORE=$(Q "SELECT COUNT(*) FROM $R")
setopt_ iato_mcp_schema_version 6
load
check "schema version latest" "$(opt iato_mcp_schema_version)" "$LATEST"
check "field widened" "$(coltype "$R" field)" "varchar:255"
check "no problem recorded" "$(opt iato_mcp_schema_health)" ""
check "receipt rows unchanged" "$(Q "SELECT COUNT(*) FROM $R")" "$RECEIPTS_BEFORE"

echo "# I. the repair (step 10 runs it, as steps 7, 8 and 9 did) when the database refuses an ALTER: the site works, the problem is recorded, the retry waits"
MU=wp-content/mu-plugins/iato-mcp-test-refuse-alter.php
W mkdir -p wp-content/mu-plugins
W cp wp-content/plugins/mcp-wordpress/tests/wp-env/mu-schema-refuse-alter.php "$MU"
backdate() { X "UPDATE $O SET option_value = REGEXP_REPLACE(option_value, '\"checked_at\";i:[0-9]+', '\"checked_at\";i:1000000000') WHERE option_name = 'iato_mcp_schema_health'"; }
health_has() { opt iato_mcp_schema_health | grep -c "$1"; }
attempts() { opt iato_mcp_schema_health | grep -o '"attempts";i:[0-9]*' | grep -o '[0-9]*$'; }
X "ALTER TABLE $R FORCE"
X "ALTER TABLE $R DROP COLUMN pruned_at"
setopt_ iato_test_refuse_alter 1
setopt_ iato_mcp_schema_version 9 # From 8 or below, more than one step would make an attempt.
load
check "the step did not stop the run" "$(opt iato_mcp_schema_version)" "$LATEST"
check "the site still answers" "$(curl -s -o /dev/null -w '%{http_code}' "$B/")" "200"
check "the missing column is recorded" "$(health_has pruned_at)" "1"
check "with the database's own message" "$(health_has "doesn't exist")" "1"
check "first attempt" "$(attempts)" "1"
load
check "a second request does not retry within the hour" "$(attempts)" "1"
check "Diagnostics shows the problem" "$(W wp eval 'ob_start(); IATO_MCP_Diagnostics::render(); echo false !== strpos( ob_get_clean(), "pruned_at" ) ? "shown" : "hidden";' --user=admin | tail -1)" "shown"
backdate
load
check "an hour later it retries" "$(attempts)" "2"
X "DELETE FROM $O WHERE option_name = 'iato_test_refuse_alter'"
backdate
load
check "once the database allows it, the column is back" "$(col "$R" pruned_at)" "1"
check "and the problem is gone" "$(opt iato_mcp_schema_health)" ""
X "ALTER TABLE $R FORCE"
X "ALTER TABLE $R DROP COLUMN pruned_at"
setopt_ iato_test_refuse_alter 1
setopt_ iato_mcp_schema_version 9
load
check "the problem is recorded again" "$(health_has pruned_at)" "1"
X "DELETE FROM $O WHERE option_name = 'iato_test_refuse_alter'"
W wp eval '$_REQUEST["_wpnonce"] = wp_create_nonce( "iato_mcp_diag_repair_tables" ); IATO_MCP_Diagnostics::handle_repair_tables();' --user=admin >/dev/null
check "the Diagnostics button repairs it" "$(col "$R" pruned_at)" "1"
check "and clears the problem" "$(opt iato_mcp_schema_health)" ""
W rm -f "$MU"

echo "# J. site at schema 7 (1.22.0): step 8 gives every existing connection Full access, once"
C="${P}iato_mcp_connections"
W wp user application-password create 1 schema-live-pw --porcelain >/dev/null
PW_UUID=$(W wp user application-password list 1 --name=schema-live-pw --field=uuid | tail -1)
X "DROP TABLE IF EXISTS $C, ${P}iato_mcp_connection_objects, ${P}iato_mcp_refusals"
X "ALTER TABLE ${P}iato_mcp_oauth_grants FORCE"
[ "$(col "${P}iato_mcp_oauth_grants" label)" = "1" ] && X "ALTER TABLE ${P}iato_mcp_oauth_grants DROP COLUMN label"
delopt iato_mcp_connections_seeded
delopt iato_mcp_connections_seed_pending
setopt_ iato_mcp_schema_version 7
check "no connections table before the load" "$(Q "SHOW TABLES LIKE '$C'")" ""
load
check "schema version latest" "$(opt iato_mcp_schema_version)" "$LATEST"
check "the three tables are there" "$(Q "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('$C', '${P}iato_mcp_connection_objects', '${P}iato_mcp_refusals')")" "3"
check "grants have a label" "$(col "${P}iato_mcp_oauth_grants" label)" "1"
check "no problem recorded" "$(opt iato_mcp_schema_health)" ""
preset() { Q "SELECT JSON_UNQUOTE(JSON_EXTRACT(policy, '\$.preset')) FROM $C WHERE connection_key='$1'"; }
check "the site key has Full access" "$(preset site_key)" "full"
check "so has the live OAuth connection" "$(preset "oauth:$GRANT")" "full"
check "and the Application Password" "$(preset "app:$PW_UUID")" "full"
check "nothing got anything else" "$(Q "SELECT COUNT(*) FROM $C WHERE JSON_UNQUOTE(JSON_EXTRACT(policy, '\$.preset')) <> 'full'")" "0"
X "UPDATE $C SET policy = JSON_OBJECT('version', 1, 'preset', 'read_only', 'tools', JSON_ARRAY('get_post')) WHERE connection_key='site_key'"
X "DELETE FROM $C WHERE connection_key='app:$PW_UUID'"
ROWS=$(Q "SELECT COUNT(*) FROM $C")
delopt iato_mcp_schema_version
load
check "replayed: schema version latest" "$(opt iato_mcp_schema_version)" "$LATEST"
check "replayed: a restricted connection stays restricted" "$(preset site_key)" "read_only"
check "replayed: one with no permissions gets none" "$(preset "app:$PW_UUID")" ""
check "replayed: no row added" "$(Q "SELECT COUNT(*) FROM $C")" "$ROWS"
X "UPDATE $C SET policy = JSON_OBJECT('version', 1, 'preset', 'full', 'tools_off', JSON_ARRAY()) WHERE connection_key='site_key'"
W wp user application-password delete 1 "$PW_UUID" >/dev/null
X "DELETE FROM $C WHERE connection_key IN ('oauth:$GRANT', 'app:$PW_UUID')"

echo "# K. site at schema 8 (1.23.0): step 9 records who approved each OAuth connection"
G="${P}iato_mcp_oauth_grants"
OTHER=$(python3 -c 'import secrets;print(secrets.token_hex(16))')
X "ALTER TABLE $G FORCE"
[ "$(col "$G" approved_by)" = "1" ] && X "ALTER TABLE $G DROP COLUMN approved_by"
setopt_ iato_mcp_schema_version 8
check "no approved_by column before the load" "$(col "$G" approved_by)" "0"
load
check "schema version latest" "$(opt iato_mcp_schema_version)" "$LATEST"
check "grants have approved_by" "$(col "$G" approved_by)" "1"
check "and its index" "$(Q "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$G' AND INDEX_NAME = 'approved_by'")" "1"
check "an existing grant was approved by the user it acts as" "$(Q "SELECT approved_by FROM $G WHERE grant_id='$GRANT'")" "1"
check "no grant is left without an approver" "$(Q "SELECT COUNT(*) FROM $G WHERE approved_by = 0")" "0"
check "no problem recorded" "$(opt iato_mcp_schema_health)" ""
X "INSERT INTO $G (grant_id, client_id, user_id, approved_by, redirect_uri, granted_at) VALUES ('$OTHER', 'schema-live', 7, 3, 'https://claude.ai/cb', '$NOW')"
delopt iato_mcp_schema_version
load
check "replayed: schema version latest" "$(opt iato_mcp_schema_version)" "$LATEST"
check "replayed: a grant for another user keeps its approver" "$(Q "SELECT CONCAT(user_id, ':', approved_by) FROM $G WHERE grant_id='$OTHER'")" "7:3"
check "replayed: the existing grant unchanged" "$(Q "SELECT approved_by FROM $G WHERE grant_id='$GRANT'")" "1"
X "DELETE FROM $G WHERE grant_id='$OTHER'"

echo "# L. site at schema 9 (1.24.0): step 10 adds what the connection emails keep"
X "ALTER TABLE $C FORCE"
for c in refusal_mailed_day end_warned_at; do [ "$(col "$C" $c)" = "1" ] && X "ALTER TABLE $C DROP COLUMN $c"; done
setopt_ iato_mcp_schema_version 9
check "no refusal_mailed_day before the load" "$(col "$C" refusal_mailed_day)" "0"
load
check "schema version latest" "$(opt iato_mcp_schema_version)" "$LATEST"
check "connections have refusal_mailed_day" "$(col "$C" refusal_mailed_day)" "1"
check "and end_warned_at" "$(col "$C" end_warned_at)" "1"
check "no problem recorded" "$(opt iato_mcp_schema_health)" ""
check "the site key keeps its policy" "$(preset site_key)" "full"
X "UPDATE $C SET end_warned_at = '$NOW', refusal_mailed_day = '2026-01-01' WHERE connection_key='site_key'"
delopt iato_mcp_schema_version
load
check "replayed: schema version latest" "$(opt iato_mcp_schema_version)" "$LATEST"
check "replayed: what was recorded stays" "$(Q "SELECT CONCAT(end_warned_at IS NOT NULL, ':', refusal_mailed_day) FROM $C WHERE connection_key='site_key'")" "1:2026-01-01"
X "UPDATE $C SET end_warned_at = NULL, refusal_mailed_day = NULL WHERE connection_key='site_key'"

# Cleanup
delopt iato_test_refuse_alter
delopt iato_mcp_oauth_legacy_key
delopt iato_mcp_oauth_legacy_notice
X "DELETE FROM ${P}iato_mcp_oauth_clients WHERE client_id='schemaold'"
X "DELETE FROM ${P}iato_mcp_oauth_tokens WHERE grant_id='$GRANT'"
X "DELETE FROM ${P}iato_mcp_oauth_grants WHERE grant_id='$GRANT'"
echo "# $pass passed, $fail failed"
[ "$fail" -eq 0 ]
