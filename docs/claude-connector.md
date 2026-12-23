# ResellerBrain in Claude (connector)

A dropshipper adds ResellerBrain to Claude, signs in, and asks about products, their own orders and wallet.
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
- Keys work only on `/api/mcp`, last 1 hour and renew themselves for up to 90 days without use. Only hashes are stored.
- A new password, a switched-off account or a removed account ends the connection.
- Activity log: the admin dropshipper activity report gets `claude.connected`, `claude.connect_failed` (wrong password or account off), `claude.disconnect` and `claude.used` (once a day per dropshipper). What they ask Claude is never sent to us or stored.
- Limits: 60 look-ups a minute per connection; 8 wrong passwords lock that login on this page for 15 minutes.

## Never sent to Claude
Supplier names and prices, customers' phone numbers and addresses, staff notes. Customer name and district are sent.

## Before asking for a place in Claude's directory
Needs a public help page, a privacy policy, a support contact and an icon. The directory does not accept connectors
that move money.
