#!/bin/bash
# End-to-end ChatGPT-style OAuth + MCP check against a local test site.
#   Steps 1-16:  Dynamic Client Registration (RFC 7591).
#   Steps 17-25: CIMD with a real chatgpt.com metadata URL (the site fetches it
#                over outbound HTTPS), plus a simulated outbound block.
# Run setup.sh first and restore.sh after. See README.md.
# Usage: oauth-flow.sh [label]   (results go to $E2E_STATE_DIR/results-<label>.txt)
D="$(cd "$(dirname "$0")" && pwd)"
. "$D/lib.sh"
L="${1:-run}"
B="$E2E_SITE_URL"
CB="https://chatgpt.com/connector/oauth/ewpa-e2e-dcr"
U="$E2E_USER"; PW="$(cat "$S/editor-password")"
J="$S/cj-$L.txt"; rm -f "$J"
OUT="$S/results-$L.txt"; : > "$OUT"
PASS=0; FAIL=0
ok(){ echo "PASS $1" | tee -a "$OUT"; PASS=$((PASS+1)); }
ko(){ echo "FAIL $1 :: $2" | tee -a "$OUT"; FAIL=$((FAIL+1)); }
C(){ curl -s -m 60 "$@"; }

# 1. Discovery documents.
AS=$(C "$B/.well-known/oauth-authorization-server")
echo "$AS" | grep -q '"registration_endpoint"' && echo "$AS" | grep -q '"S256"' && ok "1 authorization-server metadata (registration_endpoint, S256)" || ko 1 "$AS"
PR=$(C -o /dev/null -w "%{http_code}" "$B/.well-known/oauth-protected-resource/wp-json/mcp/mcp-oauth-server")
[ "$PR" = 200 ] && ok "2 protected-resource metadata 200" || ko 2 "$PR"

# 3. Dynamic Client Registration (what ChatGPT does).
REG=$(C -X POST -H "Content-Type: application/json" -A "python-httpx/0.27" \
  -d "{\"client_name\":\"ChatGPT test 72\",\"redirect_uris\":[\"$CB\"],\"grant_types\":[\"authorization_code\",\"refresh_token\"],\"response_types\":[\"code\"],\"token_endpoint_auth_method\":\"none\"}" \
  -w "\n%{http_code}" "$B/oauth/register")
RC=$(echo "$REG" | tail -1); RB=$(echo "$REG" | sed '$d')
CID=$(echo "$RB" | sed -n 's/.*"client_id":"\([^"]*\)".*/\1/p')
[ "$RC" = 201 ] && [ -n "$CID" ] && ok "3 DCR /oauth/register 201 client_id=$CID" || { ko 3 "$RC $RB"; echo "PASS=$PASS FAIL=$FAIL" | tee -a "$OUT"; exit 1; }

# PKCE pair.
VER=$(head -c 48 /dev/urandom | base64 | tr -d '=+/\n' | head -c 64)
CHAL=$(printf '%s' "$VER" | openssl dgst -sha256 -binary | base64 | tr '+/' '-_' | tr -d '=\n')
# 180 characters, like Muse (Meta) sends: longer than a bare transient name can hold (issue #7).
ST="st$(date +%s)$RANDOM"; ST="$ST$(printf 'x%.0s' $(seq 1 $((180 - ${#ST}))))"

# 4. Log in as the Editor (browser step).
C -c "$J" -b "$J" -o /dev/null "$B/wp-login.php"
LG=$(C -c "$J" -b "$J" -o /dev/null -w "%{http_code}" -d "log=$U&pwd=$PW&wp-submit=Log+In&testcookie=1&redirect_to=$B/wp-admin/" "$B/wp-login.php")
grep -q wordpress_logged_in "$J" && ok "4 editor login ($LG)" || ko 4 "login $LG"

# 5. Authorize -> callback -> consent screen.
AU=$(C -c "$J" -b "$J" -o /dev/null -w "%{http_code} %{redirect_url}" -G "$B/oauth/authorize" \
  --data-urlencode "client_id=$CID" --data-urlencode "redirect_uri=$CB" --data-urlencode "response_type=code" \
  --data-urlencode "code_challenge=$CHAL" --data-urlencode "code_challenge_method=S256" --data-urlencode "state=$ST" --data-urlencode "scope=mcp" \
  --data-urlencode "resource=$B/wp-json/mcp/mcp-oauth-server")
NEXT=$(echo "$AU" | cut -d' ' -f2-)
echo "$NEXT" | grep -q "authorize-callback" && ok "5 authorize redirects to consent callback" || ko 5 "$AU"
CS=$(C -c "$J" -b "$J" "$NEXT")
NONCE=$(echo "$CS" | sed -n 's/.*name="mcp_consent_nonce" value="\([^"]*\)".*/\1/p' | head -1)
[ -n "$NONCE" ] && ok "6 consent screen rendered with nonce" || ko 6 "$(echo "$CS" | head -c 300)"

# 7. Allow -> redirect to ChatGPT callback with code.
CO=$(C -c "$J" -b "$J" -o /dev/null -w "%{http_code} %{redirect_url}" -e "$NEXT" \
  --data-urlencode "state=$ST" --data-urlencode "mcp_action=allow" --data-urlencode "mcp_consent_nonce=$NONCE" --data-urlencode "_wp_http_referer=/oauth/authorize-callback" \
  "$B/oauth/consent")
LOC=$(echo "$CO" | cut -d' ' -f2-)
CODE=$(echo "$LOC" | sed -n 's/.*[?&]code=\([^&]*\).*/\1/p')
echo "$LOC" | grep -q "^$CB" && [ -n "$CODE" ] && echo "$LOC" | grep -q "state=$ST" && ok "7 consent allow returns code to callback" || ko 7 "$CO"

# 8. Token exchange from "OpenAI servers" (no cookies, python-httpx UA).
TK=$(C -X POST -A "python-httpx/0.27" -H "Content-Type: application/x-www-form-urlencoded" \
  --data-urlencode "grant_type=authorization_code" --data-urlencode "code=$CODE" --data-urlencode "redirect_uri=$CB" \
  --data-urlencode "client_id=$CID" --data-urlencode "code_verifier=$VER" --data-urlencode "resource=$B/wp-json/mcp/mcp-oauth-server" \
  -w "\n%{http_code}" "$B/oauth/token")
TC=$(echo "$TK" | tail -1); TB=$(echo "$TK" | sed '$d')
AT=$(echo "$TB" | sed -n 's/.*"access_token":"\([^"]*\)".*/\1/p'); RT=$(echo "$TB" | sed -n 's/.*"refresh_token":"\([^"]*\)".*/\1/p')
[ "$TC" = 200 ] && [ -n "$AT" ] && [ -n "$RT" ] && ok "8 token exchange 200 (access + refresh)" || ko 8 "$TC $TB"

M="$B/wp-json/mcp/mcp-oauth-server"
H=(-A "python-httpx/0.27" -H "Content-Type: application/json" -H "Accept: application/json, text/event-stream")

# 9. Unauthenticated call must be 401.
NA=$(C -o /dev/null -w "%{http_code}" -X POST "${H[@]}" -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' "$M")
[ "$NA" = 401 ] && ok "9 no token -> 401" || ko 9 "$NA"

# 10. initialize with bearer.
IN=$(C -D "$S/h-$L.txt" -X POST "${H[@]}" -H "Authorization: Bearer $AT" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"ewpa-e2e","version":"1"}}}' "$M")
SID=$(grep -i '^mcp-session-id:' "$S/h-$L.txt" | tr -d '\r' | awk '{print $2}')
echo "$IN" | grep -q '"serverInfo"' && ok "10 MCP initialize (session ${SID:-none})" || ko 10 "$IN"
SH=(); [ -n "$SID" ] && SH=(-H "Mcp-Session-Id: $SID")

# 11. tools/list.
TL=$(C -X POST "${H[@]}" "${SH[@]}" -H "Authorization: Bearer $AT" -d '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' "$M")
NT=$(echo "$TL" | grep -o '"name":"[^"]*"' | wc -l)
[ "$NT" -ge 1 ] && ok "11 tools/list returns $NT tools" || ko 11 "$(echo "$TL" | head -c 300)"

# 12. discover abilities.
DA=$(C -X POST "${H[@]}" "${SH[@]}" -H "Authorization: Bearer $AT" -d '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"mcp-adapter-discover-abilities","arguments":{}}}' "$M")
NA2=$(echo "$DA" | grep -oE 'ewpa[\\]*/[a-z]' | wc -l)
[ "$NA2" -ge 10 ] && ok "12 discover-abilities lists ewpa abilities ($NA2 mentions)" || ko 12 "$(echo "$DA" | head -c 300)"

# 13. Read ability as Editor.
RD=$(C -X POST "${H[@]}" "${SH[@]}" -H "Authorization: Bearer $AT" -d '{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"mcp-adapter-execute-ability","arguments":{"ability_name":"ewpa/get-posts","parameters":{"per_page":2}}}}' "$M")
echo "$RD" | grep -q '"isError":true' && ko 13 "$(echo "$RD" | head -c 400)" || { echo "$RD" | grep -q '"result"' && ok "13 execute ewpa/get-posts as Editor" || ko 13 "$(echo "$RD" | head -c 400)"; }

# 14. Write ability: create a draft page as Editor.
WR=$(C -X POST "${H[@]}" "${SH[@]}" -H "Authorization: Bearer $AT" -d '{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"mcp-adapter-execute-ability","arguments":{"ability_name":"ewpa/create-post","parameters":{"title":"OAuth e2e test draft","content":"test","status":"draft"}}}}' "$M")
echo "$WR" | grep -q '"isError":true' && ko 14 "$(echo "$WR" | head -c 400)" || { echo "$WR" | grep -q '"result"' && ok "14 execute ewpa/create-post (draft) as Editor" || ko 14 "$(echo "$WR" | head -c 400)"; }
echo "WRITE_RESPONSE: $(echo "$WR" | head -c 300)" >> "$OUT"

# 15. Refresh token grant.
RF=$(C -X POST -A "python-httpx/0.27" --data-urlencode "grant_type=refresh_token" --data-urlencode "refresh_token=$RT" --data-urlencode "client_id=$CID" -w "\n%{http_code}" "$B/oauth/token")
RFC=$(echo "$RF" | tail -1)
echo "$RF" | grep -q '"access_token"' && [ "$RFC" = 200 ] && ok "15 refresh_token grant 200" || ko 15 "$RF"

# 16. Wrong server URL hint (default adapter server with the OAuth token).
WU=$(C -X POST "${H[@]}" -H "Authorization: Bearer $AT" -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' "$B/wp-json/mcp/mcp-adapter-default-server")
echo "$WU" | grep -q 'ewpa_oauth_wrong_server_url' && ok "16 wrong-URL hint on default server" || ko 16 "$(echo "$WU" | head -c 300)"

# ── CIMD path (what ChatGPT uses today) ──────────────────────────────────────
# The client_id is a URL on chatgpt.com. WordPress itself downloads that
# document (outbound HTTPS), so these steps need real internet access from
# the site. chatgpt.com serves a document for any id, with the callback
# https://chatgpt.com/connector/oauth/<id>.
CX="ewpa-e2e-$(date +%s)$RANDOM"
CCID="https://chatgpt.com/oauth/$CX/client.json"
CCB="https://chatgpt.com/connector/oauth/$CX"
CVER=$(head -c 48 /dev/urandom | base64 | tr -d '=+/\n' | head -c 64)
CCHAL=$(printf '%s' "$CVER" | openssl dgst -sha256 -binary | base64 | tr '+/' '-_' | tr -d '=\n')
CST="cst$(date +%s)$RANDOM"

# Authorize with a metadata URL as client_id; prints "<code> <redirect_url>" and leaves the body in $S/body-$L.txt.
cimd_authorize(){ C -c "$J" -b "$J" -o "$S/body-$L.txt" -w "%{http_code} %{redirect_url}" -G "$B/oauth/authorize" \
  --data-urlencode "client_id=$1" --data-urlencode "redirect_uri=$2" --data-urlencode "response_type=code" \
  --data-urlencode "code_challenge=$CCHAL" --data-urlencode "code_challenge_method=S256" --data-urlencode "state=$3" --data-urlencode "scope=mcp" \
  --data-urlencode "resource=$M"; }
body_text(){ sed -n '/<body/,$p' "$S/body-$L.txt" | sed -e 's/<[^>]*>//g' | tr -s ' \n\t' ' ' | head -c 300; }

# 17. Authorize with the real chatgpt.com metadata URL -> site fetches it -> consent.
CA=$(cimd_authorize "$CCID" "$CCB" "$CST")
CNEXT=$(echo "$CA" | cut -d' ' -f2-)
echo "$CNEXT" | grep -q "authorize-callback" && ok "17 CIMD authorize: site fetched $CCID and accepted it" || ko 17 "$CA :: $(body_text)"

# 18. The fetched document is cached (proves the outbound fetch ran).
# The key carries the cache version, bumped whenever the allowlist is saved.
CV=$(e2e_wp option get ewpa_oauth_cimd_cache_version 2>/dev/null | tr -d '\r\n'); CV="${CV:-0}"
CK="ewpa_cimd_$(printf '%s|%s' "$CV" "$CCID" | md5sum | cut -c1-32)"
CR=$(e2e_wp transient get "$CK" --format=json 2>/dev/null)
echo "$CR" | grep -q '"publisher":"chatgpt.com"' && echo "$CR" | grep -q '"fetched":' && echo "$CR" | grep -q "$CX" && ok "18 CIMD document cached (publisher chatgpt.com)" || ko 18 "${CR:-no transient}"

# 19-20. Consent as Editor -> code at the chatgpt.com callback.
CCS=$(C -c "$J" -b "$J" "$CNEXT")
CNONCE=$(echo "$CCS" | sed -n 's/.*name="mcp_consent_nonce" value="\([^"]*\)".*/\1/p' | head -1)
[ -n "$CNONCE" ] && ok "19 CIMD consent screen rendered" || ko 19 "$(echo "$CCS" | head -c 300)"
CCO=$(C -c "$J" -b "$J" -o /dev/null -w "%{http_code} %{redirect_url}" -e "$CNEXT" \
  --data-urlencode "state=$CST" --data-urlencode "mcp_action=allow" --data-urlencode "mcp_consent_nonce=$CNONCE" --data-urlencode "_wp_http_referer=/oauth/authorize-callback" \
  "$B/oauth/consent")
CLOC=$(echo "$CCO" | cut -d' ' -f2-)
CCODE=$(echo "$CLOC" | sed -n 's/.*[?&]code=\([^&]*\).*/\1/p')
echo "$CLOC" | grep -q "^$CCB" && [ -n "$CCODE" ] && echo "$CLOC" | grep -q "state=$CST" && ok "20 CIMD consent returns code to $CCB" || ko 20 "$CCO"

# 21. Token exchange with the URL client_id, from "OpenAI servers".
CTK=$(C -X POST -A "python-httpx/0.27" -H "Content-Type: application/x-www-form-urlencoded" \
  --data-urlencode "grant_type=authorization_code" --data-urlencode "code=$CCODE" --data-urlencode "redirect_uri=$CCB" \
  --data-urlencode "client_id=$CCID" --data-urlencode "code_verifier=$CVER" --data-urlencode "resource=$M" \
  -w "\n%{http_code}" "$B/oauth/token")
CTC=$(echo "$CTK" | tail -1); CTB=$(echo "$CTK" | sed '$d')
CAT=$(echo "$CTB" | sed -n 's/.*"access_token":"\([^"]*\)".*/\1/p'); CRT=$(echo "$CTB" | sed -n 's/.*"refresh_token":"\([^"]*\)".*/\1/p')
[ "$CTC" = 200 ] && [ -n "$CAT" ] && [ -n "$CRT" ] && ok "21 CIMD token exchange 200 (access + refresh)" || ko 21 "$CTC $CTB"

# 22. MCP initialize + tools/list with the CIMD token.
CIN=$(C -D "$S/h-$L.txt" -X POST "${H[@]}" -H "Authorization: Bearer $CAT" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"cimd-e2e","version":"1"}}}' "$M")
CSID=$(grep -i '^mcp-session-id:' "$S/h-$L.txt" | tr -d '\r' | awk '{print $2}')
CSH=(); [ -n "$CSID" ] && CSH=(-H "Mcp-Session-Id: $CSID")
CTL=$(C -X POST "${H[@]}" "${CSH[@]}" -H "Authorization: Bearer $CAT" -d '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' "$M")
echo "$CIN" | grep -q '"serverInfo"' && echo "$CTL" | grep -q '"name":"' && ok "22 CIMD token: MCP initialize + tools/list" || ko 22 "$(echo "$CIN$CTL" | head -c 300)"

# 23. Refresh grant with the URL client_id.
CRF=$(C -X POST -A "python-httpx/0.27" --data-urlencode "grant_type=refresh_token" --data-urlencode "refresh_token=$CRT" --data-urlencode "client_id=$CCID" -w "\n%{http_code}" "$B/oauth/token")
echo "$CRF" | grep -q '"access_token"' && [ "$(echo "$CRF" | tail -1)" = 200 ] && ok "23 CIMD refresh_token grant 200" || ko 23 "$CRF"

# 24. A redirect_uri the document does not list is refused (no code issued).
BAD=$(cimd_authorize "$CCID" "https://chatgpt.com/connector/oauth/someone-else" "bad$RANDOM")
echo "$BAD" | grep -q "authorize-callback" && ko 24 "accepted a foreign redirect_uri: $BAD" || ok "24 CIMD foreign redirect_uri refused ($(echo "$BAD" | cut -d' ' -f1))"

# 25. Simulated hosting block on outbound HTTPS (the suspected BigScoots case):
# a test-only mu-plugin fails the fetch for ids starting with "ewpa-blocked-".
MU="$E2E_WP_PATH/wp-content/mu-plugins"
mkdir -p "$MU"
cat > "$MU/ewpa-e2e-block-cimd.php" <<'PHP'
<?php
// Test-only (oauth-flow.sh): simulate a host that blocks outbound HTTPS to one CIMD URL.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	return false !== strpos( (string) $url, '/oauth/ewpa-blocked-' )
		? new WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out after 5001 milliseconds' )
		: $pre;
}, 10, 3 );
PHP
BX="ewpa-blocked-$(date +%s)$RANDOM"
BL=$(cimd_authorize "https://chatgpt.com/oauth/$BX/client.json" "https://chatgpt.com/connector/oauth/$BX" "blk$RANDOM")
rm -f "$MU/ewpa-e2e-block-cimd.php"
BLC=$(echo "$BL" | cut -d' ' -f1)
[ "$BLC" = 400 ] && grep -qE "could not fetch the connector|no pudo descargar el documento" "$S/body-$L.txt" && grep -q "$BX/client.json" "$S/body-$L.txt" && ok "25 blocked outbound fetch -> 400 with a clear message" || ko 25 "$BL :: $(body_text)"
echo "BLOCKED_MESSAGE: $(body_text)" >> "$OUT"
rm -f "$S/body-$L.txt"

echo "PASS=$PASS FAIL=$FAIL" | tee -a "$OUT"
