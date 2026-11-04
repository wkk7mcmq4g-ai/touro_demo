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

What Claude gets:

- **Ready questions** (MCP prompts; in claude.ai under «+» → the connector) — `app/Mcp/Prompts.php`:
  - Ενημέρωση ημέρας, Προετοιμασία για αύριο, Η εβδομάδα που έρχεται;
  - Ο μήνας με μια ματιά, Η χρονιά μήνα-μήνα;
  - Κορυφαίοι πελάτες, Ένας πελάτης;
  - Παραστατικά και οφειλές, Απόδοση στόλου, Ακυρώσεις;
  - Ρυθμός κρατήσεων, Έλεγχος δεδομένων.
- **Report tools** (`app/Mcp/ReportTools.php`). Same rules as the app's screens: cancelled jobs left out;
  no vehicle = empty Coach; own vehicle = Coach is a `vehicles.VehicleName`; Income/Assets as the
  database calculates them.
  - `day_briefing`: one day — totals, no vehicle, Pending, tours without a guide, issues, per vehicle,
    the jobs.
  - `kpis`: a period, compared with the period before or last year, broken down by
    month/week/day/type/customer/coach.
  - `unassigned`: jobs without a vehicle.
  - `to_invoice`: documents to issue, money owed to us and by us.
  - `fleet_usage`: own vehicles and partners.
  - `customer_report`: one customer.
  - `booking_pace`: the coming months booked so far vs. the same point last year (by booking date,
    `ImportDate`) and last year's final; lead time per customer.
  - `data_checks`: jobs that look wrong, with links:
    - completed or coming without a price;
    - TBD time today/tomorrow;
    - no passengers;
    - duplicates (same customer, booking reference, date, type, time, from and to);
    - more pax than the own vehicle's seats;
    - own vehicle without a driver today/tomorrow;
    - a price under half the customer's usual for that type and car type.
- **Glossary** (`resources/mcp/glossary.md`, also as tool `glossary` and resource `business://glossary`):
  what the columns and values mean, so free questions get the right SQL. A business adapts it.
- **Links**: every job comes with its link in the app (`/admin/transfers/<id>/edit`); `run_sql` adds
  `transfer_links` when the result has a `TransferID` column.
- **Free SQL**: `list_tables` (with notes on the main tables), `describe_table`, `run_sql`.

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
   - Name: `Myat`
   - URL: `https://new.myat.touro.gr/mcp`, without the token.
   - The check shows «Couldn't check the server» (there is no OAuth). Choose **Continue anyway**.
   - Authentication: **No sign-in**.
   - Request headers → **Add header**:
     - Pick **Authorization** from the list (not «Custom header»: own header names need Anthropic's
       approval and are refused).
     - Value: `Bearer <the secret>`, or only the secret if the option already says Bearer.
     - The value is stored hidden.
   - **Add**. Then, in a new chat, turn Myat on from the tools button.

   Apps that take only a URL (ChatGPT, for instance) can use `https://new.myat.touro.gr/mcp/<the secret>`
   with no authentication. The secret is then part of the address, so keep that address private.

   The ready questions are under «+» → Myat. The `myat-reports` skill runs the same reports when you
   ask in plain words.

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
columns adds them there, and adapts `resources/mcp/glossary.md`, the report rules in `ReportTools` (statuses,
`Όχι`/`Ναι` values) and the prompts; `tests/Feature/McpTest.php` checks the masking.

## Later: a token per user (not built)

Today there is one token (`MCP_TOKEN`), and everyone who has it sees the same masked data. Two ways to
give each person their own token were discussed (George, 2026-11-04); for now it stays as it is.

**A. A list in `.env`.**
- `MCP_TOKENS="george:xxx,maria:yyy"`.
- Each person has a token, the log names who asked what, and removing a line stops that person.
- Tokens are made and changed by hand on the server.
- Everyone still sees the same data.

**B. A token per app login (preferred if built).**
- User menu → «Σύνδεση με Claude» → «Νέο token»: the user sees it once, copies it into their connector,
  and can revoke or renew it.
- Admins see who has a token and when it was last used, and can revoke any of them.
- The MCP follows that user's rights:
  - only users who may view Transfers get a token;
  - users without money rights (Entry without `Dashboard` view, `TransferCellEdit::seesMoney()`) get no
    sales, income or debts.
- A deactivated login stops working at once.
- Tokens are stored hashed in the settings table (`UserSetting`), so no new table and no SQL to run.
- `MCP_TOKEN` stays as the admin's key, or goes once the admin has a personal token.
