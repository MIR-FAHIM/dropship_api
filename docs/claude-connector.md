# ResellerBrain in Claude (connector)

A dropshipper adds ResellerBrain to Claude, signs in, and asks about products, their own orders and wallet, and how to
connect their own website.
Read-only: nothing can be ordered, paid or changed.

**Address to add in Claude:** `https://apidropship.resellerbrain.com/public/api/mcp`

## Deploy
1. `git pull`, then `php artisan migrate` (new table `connector_grants`), then `php artisan optimize:clear`.
2. No new packages and no new `.env` values.
3. The root `.htaccess` must allow `public` and `.well-known`, and answer 404 (not 500) for missing `.well-known` files.

## Connect
Open https://claude.ai/customize/connectors → Add → Add custom connector → paste the address → Connect → sign in with a dropshipper account.

Dropshippers have a guide for this in their panel: **Claude AI** (`/app/claude-ai`). It shows the steps, whether their
account is connected, ready questions, and a button to disconnect (`GET` / `DELETE /api/connector/claude`).
Everyone uses their own Claude account; ResellerBrain pays for no AI use.

## How it works
- `McpController`: the address Claude calls (Model Context Protocol, JSON-RPC over POST).
- `ConnectorOAuthController` + `ConnectorAuthService`: sign-in (OAuth 2.1, code + PKCE). Only Claude's own return
  addresses, or a program on the user's own computer, can receive a code.
- `ConnectorTools`: the tools. Orders and wallet always start from the signed-in user, never from an id Claude sends.
- `website_connection_guide` reads `resources/guides/partner-api.md`, the text version of https://resellerbrain.com/developers/partner-api.
  After a change in that page, make it again in the website project with `scripts/partner-guide-for-claude.mjs`.
- `get_my_website` shows whether their website is connected, never the keys or the webhook address.
- Keys work only on the address they were made for, last 1 hour and renew themselves for up to 90 days without use. Only hashes are stored.
- A new password, a switched-off account or a removed account ends the connection.
- Activity log: the admin dropshipper activity report gets `claude.connected`, `claude.connect_failed` (wrong password or account off), `claude.disconnect` and `claude.used` (once a day per dropshipper). What they ask Claude is never sent to us or stored.
- Limits: 60 look-ups a minute per connection; 8 wrong passwords lock that login on this page for 15 minutes.

## Never sent to Claude
Supplier names and prices, customers' phone numbers and addresses, staff notes. Customer name and district are sent.

## Claude for admins (separate address)
**Address:** `https://apidropship.resellerbrain.com/public/api/mcp-admin`. Page in the admin panel: **Claude AI** (`/admin-panel/claude-ai`).

Read-only look-ups over the whole business: orders, cash flow, who will give money to whom, dropshippers, products and
stock, CarryBee problems, activity, who opened products without ordering, potential dropshippers with an update report (`PotentialDropshipperTools`), WhatsApp chats, leads, support tickets, KYC status and marketers (`AdminPeopleTools`), ad jobs of the marketers (`AdJobTools`: guide, list, one job, report). Same code for the sign-in, but its own keys, people and tools (`ConnectorAudience`,
`AdminConnectorTools`). A key of one address never works on the other.

**Who can connect:** an active `admin` or `superadmin` who was added on the server. An empty list means nobody.
1. `php artisan migrate` and `php artisan optimize:clear` after `git pull`.
2. `php artisan connector:admin-add admin@email` shows a key for an authenticator app and asks for its first code.
   Running it again makes a new key and ends the old connections. Changing `APP_KEY` also means running it again.
3. In Claude, add the address and sign in with the admin login, password and the app's 6-digit code (works once).
4. `php artisan connector:admin-remove admin@email` stops it.

`ad_jobs_guide` sends `resources/guides/ad-jobs-admin.md` with today's settings and what waits now. When a page, a button or a
rule of the ad jobs changes, change that file too. The next step of a job comes from `HireProgress`, the money from `HireMoney`.
After new tools are deployed: `php artisan optimize:clear`, connect again in Claude and start a new chat.

- Only Claude's own return address gets a code, not programs on a computer.
- The connection ends after 14 days without use, after 90 days in any case, with a new password, or when the account
  is no longer an active admin on the list. 30 look-ups a minute.
- `connector_admin_logs` keeps every sign-in, refused sign-in and look-up (tool and search words) for 180 days; the
  latest 50 are on the page.
- Never sent: customers' names, phones and addresses from orders, phone and email fields, bank and transaction numbers,
  notes on orders and chats, CarryBee keys, KYC files, their names and the numbers on them, chat photos and files, marketers'
  papers, bank accounts, payment slips, ad screenshots and Facebook page links.
- Chats, leads, tickets and notes are sent as text after `PrivateText`: numbers of 10 digits or more, emails, passwords
  and codes are replaced. A person's name or address typed inside a sentence can not be recognised and is sent.
- Reading a chat from Claude does not mark it as read.

## Before asking for a place in Claude's directory
Needs a public help page, a privacy policy, a support contact and an icon. The directory does not accept connectors
that move money.
