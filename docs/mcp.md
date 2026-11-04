# MCP: the database for Claude

The app has an MCP server at `/mcp`. Claude (claude.ai, Claude Desktop, Claude Code) connects to it
and can **read** the database to answer questions: "how many transfers per customer in October",
"which vehicles had the most tours this summer", "income per month vs last year".

- **Read only.** One `SELECT` at a time. No `UNION`, `INTO`, locks or comments, and no other database
  on the server. It runs in a `READ ONLY` transaction, is stopped after 15 s, and returns at most
  500 rows.
- **Personal data hidden.**
  - Never shown: passenger and lead names, phones, e-mails, staff ID numbers and pay, IBAN, passwords,
    keys and file contents (`config/mcp.php` → `hidden_columns`).
  - A query may not name these columns. With `SELECT *` they come back as `[hidden]`.
  - Phone numbers and e-mail addresses written inside notes are replaced by `[phone]` / `[email]`.
  - Names typed into free text (notes) cannot be detected.
- **Not available at all:** logins, settings, the activity and audit logs, Telegram and SMS
  (`blocked_tables`).
- **Logged.** Every call is written to `storage/logs/mcp-YYYY-MM-DD.log` (tool, query, rows; no data)
  and kept for 30 days.
- **Off** unless `MCP_TOKEN` is set.

Tools: `list_tables` (with notes on the main tables), `describe_table`, `run_sql`.

## Turn it on (once per business)

1. **A token.** Make a long random secret, e.g. `php -r "echo bin2hex(random_bytes(32));"`, and put it in
   the server's `.env`:
   ```
   MCP_TOKEN=<the secret>
   ```
   Then run `php artisan config:clear`, or redeploy.

2. **A read-only MySQL user (recommended).**
   1. In cPanel → *MySQL® Databases*, add a user, e.g. `kwi14599_mcp`, with a strong password.
   2. Under *Add User To Database*, choose that user and `kwi14599_myat`, and tick only **SELECT** and
      **SHOW VIEW**.
   3. Add to `.env`:
      ```
      MCP_DB_USERNAME=kwi14599_mcp
      MCP_DB_PASSWORD=<its password>
      ```

   Without these, the app's own user is used, still inside a read-only transaction.

3. **Connect Claude.** In claude.ai → *Settings → Connectors → Add custom connector*:
   - Name: `MyAT database`
   - URL: `https://new.myat.touro.gr/mcp/<the secret>`

   Claude Desktop and Claude Code can instead send the header `Authorization: Bearer <the secret>` to
   `https://new.myat.touro.gr/mcp`.

The token is the only key: whoever has the URL can read the (masked) data. Never put it in git, in a
chat or on a screenshot. To stop access, change or empty `MCP_TOKEN`.

## If Claude cannot connect

- `curl -X POST https://new.myat.touro.gr/mcp/<secret> -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"ping"}'`
  should answer `{"jsonrpc":"2.0","id":1,"result":{}}`.
  - 404: the token is not set on the server.
  - 401: the token is wrong.
- Imunify360 may challenge the servers Claude connects from, as it does GitHub's at times. Look in
  cPanel → Imunify360 → *Grey list*, and whitelist them if they show up there.

## Per business

The list of hidden columns and blocked tables is in `config/mcp.php`. A business with other personal
columns adds them there; `tests/Feature/McpTest.php` checks the masking.
