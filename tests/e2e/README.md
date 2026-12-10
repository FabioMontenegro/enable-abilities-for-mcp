# OAuth end-to-end test

Runs the connection flow that ChatGPT uses against a local WordPress site, over HTTP, with no browser. It checks two ways a connector can identify itself:

- **Steps 1–16, Dynamic Client Registration (RFC 7591):** discovery, `/oauth/register`, login as an Editor, consent, PKCE token exchange, MCP `initialize` and `tools/list`, a read and a draft write as the Editor, refresh, the 401 without a token, and the wrong-URL hint.
- **Steps 17–25, CIMD (Client ID Metadata Document):** the client_id is a real URL such as `https://chatgpt.com/oauth/<id>/client.json`. chatgpt.com serves a document for any id, so **the site downloads it over outbound HTTPS**, exactly as with ChatGPT. The steps cover authorize, the cached client, consent, token, MCP, refresh, and refusing a foreign `redirect_uri`. Step 25 simulates a host that blocks outbound HTTPS and checks that the user sees a clear error.

Requests to the token and MCP endpoints use the `python-httpx` user agent, as OpenAI's servers do.

## Requirements

- A **disposable local site**. The scripts install a plugin zip, create a user and import a database dump.
- Bash (Git Bash on Windows), `curl`, `openssl`, `md5sum`, the `mysql` client, and WP-CLI.
- Outbound internet access from the site for steps 17–24.

## Run

```bash
cp tests/e2e/config.example.sh tests/e2e/config.sh   # then edit it
bash tests/e2e/setup.sh
bash tests/e2e/oauth-flow.sh mylabel                  # prints PASS/FAIL per step
bash tests/e2e/restore.sh
```

`setup.sh` exports the database and copies the installed plugin folder into `tests/e2e/.state/` before changing anything. It also creates an Editor with a random password. `restore.sh` puts both back and deletes `.state/`. `config.sh` and `.state/` are gitignored.
