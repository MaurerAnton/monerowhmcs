# Monero Payment Gateway for WHMCS v2.0.0

A self-hosted Monero (XMR) payment gateway module for WHMCS v8.9.0+.

**Bounty #158** — [bounties.monero.social/posts/158](https://bounties.monero.social/posts/158)
**Repository** — [github.com/MaurerAnton/monerowhmcs](https://github.com/MaurerAnton/monerowhmcs)
**Upstream origin** — [monero-integrations/monerowhmcs](https://github.com/monero-integrations/monerowhmcs)

---

## Table of Contents

1. [What This Is](#what-this-is)
2. [What Changed in v2.0.0](#what-changed-in-v200)
3. [Requirements](#requirements)
4. [Architecture Overview](#architecture-overview)
5. [File Manifest](#file-manifest)
6. [Installation](#installation)
7. [Configuration](#configuration)
8. [Payment Flow — Step by Step](#payment-flow--step-by-step)
9. [API Reference — Monero_rpc (library.php)](#api-reference--monero_rpc-libraryphp)
10. [API Reference — Gateway Functions (monero.php)](#api-reference--gateway-functions-monerophp)
11. [API Reference — Payment Verification (verify.php)](#api-reference--payment-verification-verifyphp)
12. [API Reference — Invoice Creation (createinvoice.php)](#api-reference--invoice-creation-createinvoicephp)
13. [The Monero Enabler Addon](#the-monero-enabler-addon)
14. [Security Model](#security-model)
15. [Confirmation Logic](#confirmation-logic)
16. [Price Feed](#price-feed)
17. [Troubleshooting](#troubleshooting)
18. [Upgrading from v1.x](#upgrading-from-v1x)
19. [License](#license)

---

## What This Is

This module adds Monero (XMR) as a payment method in WHMCS — the dominant web hosting billing platform. When a customer reaches checkout:

1. The invoice total is converted from fiat to XMR at live market rates.
2. The customer sees a Monero payment page with an integrated address, QR code, and copy-to-clipboard buttons.
3. The page polls your self-hosted `monero-wallet-rpc` every 5 seconds via AJAX.
4. Once the payment is detected on-chain, the invoice is marked paid in WHMCS.

The merchant retains full custody of funds — no third-party payment processor, no API key dependency, no KYC.

---

## What Changed in v2.0.0

This is a ground-up rewrite of the [original monero-integrations/monerowhmcs](https://github.com/monero-integrations/monerowhmcs) (last updated August 2022).

| Area | v1.x (original) | v2.0.0 (this fork) |
|------|----------------|---------------------|
| **WHMCS compatibility** | v7.2 only | v8.9.0+, backward compatible to v7.2 |
| **PHP compatibility** | PHP 5.6–7.4 | PHP 8.0–8.4 |
| **Gateway metadata** | Legacy `_config` format | `_MetaData()` + `APIVersion 1.1` (WHMCS 8+ standard) |
| **Database access** | Raw `mysql_*` / `mysqli` queries | WHMCS `Capsule` (Laravel Eloquent ORM) |
| **String formatting** | `money_format()` (removed in PHP 8) | `number_format()` |
| **Input sanitization** | `FILTER_SANITIZE_STRING` (deprecated PHP 8.1) | `FILTER_SANITIZE_FULL_SPECIAL_CHARS` + null coalescing |
| **Wallet auth** | HTTP Basic Auth | Digest auth (`CURLAUTH_DIGEST`) |
| **Price feed** | CryptoCompare only | CryptoCompare primary + CoinGecko fallback |
| **Confirmation logic** | Hardcoded — accepted mempool immediately | Configurable `confirmations` setting (0 = mempool, N = wait for N blocks) |
| **CSRF protection** | None | WHMCS `generate_token()` / `check_token()` on payment form |
| **Constructor** | Ignored passed parameters | Uses passed URL/credentials if provided, falls back to gateway config |
| **Ring size** | Not set | Configurable `ring_size` parameter (default 16) |
| **Error handling** | Silent `@` suppression | Try/catch with `error_log()` and `RuntimeException` |
| **Payment ID generation** | 8-byte random hex | Same, stored in cookie (45-minute TTL) |
| **Bulk payments fallback** | Not present | `get_bulk_payments()` fallback for older wallets |
| **Duplicate detection** | Not present | Checks `tblaccounts.transid` before recording payment |

---

## Requirements

### WHMCS

- WHMCS v8.9.0 or later (tested through 8.12)
- Backward compatible to WHMCS v7.2 with minor limitations

### PHP

- PHP 8.0, 8.1, 8.2, 8.3, or 8.4
- Required extensions: `curl`, `json`, `openssl`, `pdo_mysql`

### Monero Wallet

- A running `monero-wallet-rpc` instance connected to a fully synced `monerod`
- The wallet must contain funds if you use the auto-sweep addon
- Wallet must be configured with `--rpc-bind-port`, `--rpc-login` (if auth is used), and `--wallet-dir`

### Network

- WHMCS server must be able to reach `monero-wallet-rpc` over HTTP
- Can be on the same host (`127.0.0.1`) or a remote server
- Outbound HTTPS to `min-api.cryptocompare.com` and `api.coingecko.com` for price feeds

---

## Architecture Overview

```
                        ┌─────────────────────────┐
                        │       WHMCS Server       │
                        │                          │
Customer ──POST──────►  │  monero_link()           │  Generates payment form
  │                     │    ↓                     │  with Pay Now button
  │    ┌────────────────│  createinvoice.php       │  Shows XMR address,
  │    │  AJAX poll     │    ↓                     │  QR code, copy buttons
  │    │  every 5s      │    ├─ monero_payment_id()│  Random 8-byte hex
  │    │                │    └─ make_integrated_   │  wallet-rpc call
  │    │                │       address()          │
  │    │                │                          │
  │    │                │  verify.php              │  Polled by AJAX
  │    │                │    ├─ get_transfers()    │  Mempool check (if confirmations=0)
  │    │                │    ├─ get_payments()     │  Confirmed payments
  │    │                │    └─ get_bulk_payments()│  Older wallet fallback
  │    │                │                          │
  │    │                │  handle_whmcs()          │  Validates & records payment
  │    │                │    ├─ Duplicate check    │  tblaccounts.transid
  │    │                │    ├─ Confirmation check │  Block depth ≥ required
  │    │                │    ├─ Amount check       │  2% tolerance
  │    │                │    └─ addInvoicePayment()│  Marks invoice paid
  │    │                │                          │
  └────┼────────────────│  library.php             │  JSON-RPC 2.0 client
       │                │    └─ curl → wallet-rpc  │  Digest auth
       │                └─────────────────────────┘
       │
       │  Monero network
       ▼
  ┌──────────────┐      ┌─────────────────────────┐
  │  monero-wallet│◄────│  Price Feed (outbound)   │
  │  -rpc         │     │  CryptoCompare primary   │
  │               │     │  CoinGecko fallback      │
  └──────────────┘     └─────────────────────────┘
```

### Optional: Monero Enabler Addon

```
  RunFraudCheck hook  →  moneroEnable()  →  Skip fraud check for Monero orders
  AfterCronJob hook   →  monero_auto_withdrawal()  →  sweep_all to merchant address
```

---

## File Manifest

```
modules/
├── gateways/
│   ├── monero.php                          # Gateway module entry point
│   └── monero/
│       ├── whmcs.json                      # Module metadata (WHMCS Marketplace)
│       ├── library.php                     # Monero_rpc — JSON-RPC 2.0 client (240 lines)
│       ├── createinvoice.php               # Payment page generator (173 lines)
│       ├── verify.php                      # Payment verification endpoint (211 lines)
│       ├── style.css                       # Responsive payment page CSS (238 lines)
│       ├── spin.js                         # Loading spinner library (minified)
│       ├── monerologo.png                  # Monero logo (payment page + module icon)
│       ├── background.png                  # Payment box header background
│       ├── clippy.png                      # Copy-to-clipboard icon
│       └── loading.gif                     # Loading spinner graphic
└── addons/
    └── moneroenable/
        ├── whmcs.json                      # Addon metadata
        ├── moneroenable.php                # Addon config (fields + dropdown)
        ├── hooks.php                       # Fraud check skip + auto withdrawal (42 lines)
        ├── lang/
        │   └── english.php                 # Language strings (stub)
        └── logo.png                        # Addon logo
```

Plus root-level files:
```
composer.json       # Packagist metadata (monero-integrations/monerowhmcs)
LICENSE             # MIT License
README.md           # This file
```

---

## Installation

### Step 1: Set up monero-wallet-rpc

```bash
# Start monerod (pruned recommended for hosting use)
monerod --prune-blockchain --rpc-bind-ip 127.0.0.1 --rpc-bind-port 18081 --confirm-external-bind

# Wait for sync, then start wallet-rpc
monero-wallet-rpc \
  --wallet-dir /var/lib/monero/wallets \
  --rpc-bind-port 18083 \
  --rpc-login whmcs:yourStrongPassword \
  --daemon-address 127.0.0.1:18081 \
  --trusted-daemon
```

### Step 2: Copy files to WHMCS

```bash
cp -r modules/gateways/monero.php   /path/to/whmcs/modules/gateways/
cp -r modules/gateways/monero/      /path/to/whmcs/modules/gateways/monero/
cp -r modules/addons/moneroenable/  /path/to/whmcs/modules/addons/
```

### Step 3: Activate in WHMCS Admin

1. Log in to WHMCS Admin Panel
2. Navigate to **Setup → Payments → Payment Gateways**
3. Click the **All Payment Gateways** tab
4. Find **Monero (XMR)** and click to activate
5. Fill in the configuration:
   - **Monero Address** — your primary XMR receive address (used for auto-sweep addon)
   - **Module Secret Key** — any random string, used for callback hash verification
   - **Wallet RPC Host** — hostname of your monero-wallet-rpc (e.g., `127.0.0.1`)
   - **Wallet RPC Port** — port (default: `18083`)
   - **Wallet RPC Username** — leave blank if no auth, or set username
   - **Wallet RPC Password** — set if using `--rpc-login`
   - **Discount Percentage** — 0–100% discount for Monero payments
   - **Confirmations Required** — 0 for instant (mempool), or N blocks (recommended: 10)

### Step 4: (Optional) Activate the Monero Enabler Addon

1. Go to **Setup → Addon Modules**
2. Find **Monero Enabler** and click **Activate**
3. Click **Configure**:
   - Set **Enable Checking** to **On**
   - Select the Monero gateway from the **Disable on Method** dropdown

This addon does two things:
- Skips WHMCS fraud checks for orders paid with Monero (fraud checks are meaningless for irreversible crypto payments)
- Auto-sweeps wallet funds to your configured Monero address after each cron job

### Step 5: Test

1. Create a test invoice in WHMCS
2. Select Monero as the payment method
3. Click **Pay Now** — you should see the Monero payment page
4. Send a test payment from your Monero wallet to the displayed address
5. The page should detect the payment and redirect to the paid invoice within ~15 seconds

---

## Configuration

All configuration is managed through the WHMCS admin panel at **Setup → Payments → Payment Gateways → Monero (XMR)**.

| Field | Type | Default | Description |
|-------|------|---------|-------------|
| `address` | text | — | Your primary Monero address. Used by the auto-sweep addon to know where to send funds. Not required for basic payment processing. |
| `secretkey` | text | — | A random secret string. Used to compute an MD5 hash (`md5(invoice_id + payment_id + amount + secretkey)`) that is passed through the AJAX verification loop to prevent tampering. Generate a long random value. |
| `daemon_host` | text | `127.0.0.1` | Hostname or IP of your `monero-wallet-rpc` service. |
| `daemon_port` | text | `18083` | TCP port of your `monero-wallet-rpc` service. |
| `daemon_user` | text | — | Username for wallet-rpc digest authentication. Leave blank if wallet-rpc runs without `--rpc-login`. |
| `daemon_pass` | password | — | Password for wallet-rpc digest authentication. |
| `discount_percentage` | text | `0` | Percentage discount applied when customer pays with Monero. Example: `5` = 5% off. Clamped to 0–100. |
| `confirmations` | text | `10` | Number of blockchain confirmations required before accepting a payment. Set to `0` to accept unconfirmed mempool transactions instantly. Recommended: `10` (~20 minutes). |

---

## Payment Flow — Step by Step

### 1. Checkout — `monero_link($params)`

WHMCS calls `monero_link()` with invoice parameters. This function:

1. Reads the gateway configuration via `getGatewayVariables("monero")`
2. Applies the configured discount to the invoice amount
3. Converts the fiat total to XMR via `monero_changeto()` (calls price feed)
4. Renders an HTML `<form>` that posts to `createinvoice.php`
5. The form includes hidden fields: `invoice_id`, `amount_xmr`, `amount`, `currency`, `client_id`, and a CSRF `_token`
6. Displays exchange rate info below the Pay Now button

Parameters received in `$params`:
- `invoiceid` — WHMCS invoice ID (integer)
- `amount` — invoice total in fiat currency (float)
- `currency` — 3-letter currency code (e.g., `USD`, `EUR`)
- `systemurl` — base URL of the WHMCS installation
- `clientdetails.id` — client's WHMCS user ID
- `langpaynow` — localized "Pay Now" button text

### 2. Invoice Page — `createinvoice.php`

The form POST reaches this endpoint. Flow:

1. **Sanitization**: All POST inputs are filtered through `FILTER_SANITIZE_FULL_SPECIAL_CHARS`
2. **CSRF check**: Validates the `_token` against WHMCS `check_token()`
3. **Payment ID generation**: `monero_payment_id()` generates an 8-byte cryptographically random hex string. Stored in a browser cookie with 45-minute TTL. If the customer refreshes or returns, the same payment ID is reused.
4. **Integrated address creation**: Calls `monero-wallet-rpc` `make_integrated_address` with the payment ID. Returns a short integrated address (106 characters) that embeds the payment ID.
5. **Hash computation**: `md5(invoice_id + payment_id + amount_xmr + secretKey)` — this hash is passed to `verify.php` on each AJAX poll and re-verified against the gateway secret.
6. **Page rendering**: Inline HTML/CSS/JS payment page with:
   - Monero logo
   - Amount to send in XMR (with fiat conversion shown)
   - Copy-to-clipboard buttons for both amount and address
   - QR code generated via `api.qrserver.com`
   - Spinner animation during loading
   - Footer with links to getmonero.org
7. **AJAX polling loop**: JavaScript `verify()` function calls `verify.php` via POST every 5 seconds with `amount_xmr`, `payment_id`, `invoice_id`, `amount`, `hash`, and `currency`. On success (`"Payment has been received."`), redirects to the paid invoice page.

### 3. Payment Verification — `verify.php`

Called by the AJAX loop. Three-tier check:

**Tier 1 — Mempool (only if `confirmations = 0`)**

Calls `get_transfers('pool', true)` via wallet-rpc. Iterates incoming transactions still in the mempool. For each matching `payment_id`, delegates to `handle_whmcs()`. If the user set `confirmations > 0`, this tier is skipped entirely.

**Tier 2 — Confirmed payments**

Calls `get_payments(payment_id)` via wallet-rpc. Returns on-chain payments matching the payment ID. Each payment includes `block_height` — the confirmation depth is calculated as:

```
confirmations = current_height - tx_block_height + 1
```

If `confirmations >= required_confirmations`, the payment is accepted.

**Tier 3 — Bulk payments (fallback)**

Calls `get_bulk_payments(payment_id, 0)` for compatibility with older wallet-rpc versions that don't support `get_payments`. Same confirmation logic applies.

### 4. Payment Recording — `handle_whmcs()`

Called for each matched transaction. Checks in order:

1. **Payment ID match** — `tx_payment_id === payment_id`
2. **Confirmation depth** — `confirmations >= required_confirmations` (skipped if `required_confirmations = 0`)
3. **Duplicate check** — queries `tblaccounts` table via `Capsule` (Laravel ORM). If `transid` already exists, the transaction is skipped.
4. **Amount validation** — the received amount must be at least 98% of the expected amount (2% tolerance for exchange rate fluctuations during confirmation time).
   ```
   if (received_atomic * 1.02 < expected_atomic): reject
   ```
5. **Payment recording** — calls WHMCS built-in functions:
   - `checkCbTransID($txn_txid)` — WHMCS callback transaction ID validation
   - `xmr_to_fiat($amount_atomic, $currency)` — converts XMR atomic units to fiat for WHMCS accounting
   - `addInvoicePayment($invoice_id, $txn_txid, $fiat_amount, $fee, $gatewaymodule)` — marks invoice paid
   - `logTransaction($gatewaymodule, [...])` — logs to WHMCS gateway transaction log with all details

---

## API Reference — Monero_rpc (library.php)

The `Monero_rpc` class is a JSON-RPC 2.0 client for the Monero wallet-rpc daemon. It handles connection management, request/response serialization, authentication, and error handling.

### Constructor

```php
new Monero_rpc($pUrl, $pUser = null, $pPass = null)
```

| Parameter | Type | Description |
|-----------|------|-------------|
| `$pUrl` | `string` | Full URL or `host:port` string. If a valid URL is provided (starts with `http://` or `https://`), it is used directly. Otherwise, gateway config `daemon_host` and `daemon_port` are used to construct `http://{host}:{port}/json_rpc` |
| `$pUser` | `string|null` | Wallet-rpc username. If provided along with `$pPass`, these are used for auth. Otherwise, gateway config values are used. |
| `$pPass` | `string|null` | Wallet-rpc password. |

Example:
```php
// Use config defaults
$rpc = new Monero_rpc('127.0.0.1:18083/json_rpc');

// Use explicit credentials
$rpc = new Monero_rpc('http://10.0.0.5:18083/json_rpc', 'admin', 'secret');
```

### Configuration Methods

```php
$rpc->setDebug(true);          // Enable cURL debug logging to error_log
$rpc->setCurlOptions([         // Override cURL options
    CURLOPT_TIMEOUT => 30,
]);
```

### Core Request Method

```php
$rpc->request($method, $params)
```

| Parameter | Type | Description |
|-----------|------|-------------|
| `$method` | `string` | JSON-RPC method name (e.g., `get_balance`, `make_integrated_address`) |
| `$params` | `array|null` | Method parameters as associative array |

Returns decoded `result` array from the JSON-RPC response.

**JSON-RPC protocol details:**
- Sends `{"jsonrpc":"2.0", "method":"...", "params":{...}, "id":N}` via cURL POST
- Increments `id` per call
- Validates response `id` matches request `id`
- Throws `RuntimeException` on JSON decode errors, HTTP errors, and RPC errors

### Wallet Methods

```php
// Balance & Status
$rpc->getbalance();                                    // Get wallet balance
$rpc->getheight();                                     // Get blockchain height

// Address Management
$rpc->address();                                       // Get primary wallet address
$rpc->make_integrated_address($payment_id);            // Create integrated address
$rpc->split_integrated_address($integrated_address);   // Decode integrated address

// Payment Tracking
$rpc->get_transfers('in', true);                       // Get incoming transfers
$rpc->get_transfers('pool', true);                     // Get mempool transfers
$rpc->get_payments($payment_id);                       // Get payments for a payment ID
$rpc->get_bulk_payments($payment_id, $min_height);     // Bulk payment lookup

// Sending
$rpc->transfer($amount_xmr, $address, $ring_size=16);  // Send XMR
$rpc->sweep_all($address, $params);                    // Sweep all funds
$rpc->store();                                         // Save wallet state

// Raw access
$rpc->_run($method, $params);                          // Call any JSON-RPC method
```

### Authentication

The library uses **HTTP Digest authentication** (`CURLAUTH_DIGEST`). If both username and password are available (from constructor params or gateway config), cURL sends them as digest credentials. This matches `monero-wallet-rpc`'s `--rpc-login` mechanism.

### Error Handling

All methods throw `RuntimeException` with descriptive messages on:
- cURL connection failure (`cURL error N: Unable to connect to ...`)
- HTTP errors (`HTTP Error 4xx/5xx`)
- JSON decode errors
- RPC errors from the wallet (`RPC Error: ...`)

---

## API Reference — Gateway Functions (monero.php)

The gateway module file (`modules/gateways/monero.php`) is auto-loaded by WHMCS. It exports these functions:

### monero_MetaData()

```php
function monero_MetaData(): array
```

Returns WHMCS v8+ gateway metadata:
```php
[
    'DisplayName' => 'Monero (XMR)',
    'APIVersion'  => '1.1',
    'DisableLocalCreditCardInput' => true,
    'TokenisedStorage' => false,
]
```

### monero_config()

```php
function monero_config(): array
```

Returns the WHMCS admin configuration form definition. All 8 fields detailed in the [Configuration](#configuration) section above.

### monero_link($params)

```php
function monero_link(array $params): string
```

Renders the "Pay Now" HTML form. Detailed in [Payment Flow Step 1](#1-checkout--monero_linkparams).

### monero_changeto($amount, $currency)

```php
function monero_changeto(float $amount, string $currency): float
```

Converts a fiat amount to XMR at the current live exchange rate. Returns 0 if the price feed is unavailable. Rounds to 12 decimal places.

### xmr_to_fiat($amount_atomic, $currency)

```php
function xmr_to_fiat(int $amount_atomic, string $currency): float
```

Converts XMR atomic units (piconero, 1 XMR = 10¹² piconero) to fiat. Used by `handle_whmcs()` to record the fiat value of received payments.

### monero_retrieve_price($currency)

```php
function monero_retrieve_price(string $currency): float
```

Returns the XMR/fiat exchange rate. Calls `monero_retrieve_price_list()` which batches all 10 supported currencies in one API call, caching the result.

### monero_fetch_url($url)

```php
function monero_fetch_url(string $url): string|false
```

HTTP GET wrapper. Tries cURL first (10s connect, 20s read). Falls back to `file_get_contents()` if `allow_url_fopen` is enabled and cURL is unavailable. Uses `SSL_VERIFYPEER = true`.

---

## API Reference — Payment Verification (verify.php)

### verify_payment()

```php
function verify_payment(
    Monero_rpc $monero_daemon,
    string $payment_id,
    float $amount,
    float $amount_xmr,
    int $invoice_id,
    string $gatewaymodule,
    string $hash,
    string $secretKey,
    string $currency,
    int $requiredConfirmations
): string
```

The main verification orchestrator. Returns a status string:

| Return value | Meaning |
|--------------|---------|
| `"Error: No payment ID."` | POST missing payment_id |
| `"Hash Verification Failure"` | Tampered hash — amount/invoice/payment_id mismatch |
| `"Waiting for your payment..."` | No matching payment found yet |
| `"Error: Amount X.XXX XMR too small..."` | Payment received but below 98% threshold |
| `"Payment has been received."` | Payment verified and recorded in WHMCS |
| `"Error processing payment..."` | WHMCS integration error (logged) |

### get_current_height()

```php
function get_current_height(Monero_rpc $monero_daemon): int
```

Calls wallet-rpc `get_height` to get the current blockchain tip. Returns 0 on failure.

### get_confirmations()

```php
function get_confirmations(int $tx_block_height, int $current_height): int
```

Calculates: `current_height - tx_block_height + 1`. Returns 0 if either parameter is ≤ 0.

### handle_whmcs()

```php
function handle_whmcs(
    int $invoice_id,
    float $expected_xmr,
    int $txn_amt,        // atomic units (piconero)
    string $txn_txid,
    string $txn_payment_id,
    string $payment_id,
    string $currency,
    string $gatewaymodule,
    int $requiredConfirmations,
    int $tx_block_height,
    int $current_height
): string
```

The payment handler. Returns `'skipped'`, `'completed'`, or an error string. Detailed in [Payment Flow Step 4](#4-payment-recording--handle_whmcs).

---

## API Reference — Invoice Creation (createinvoice.php)

### monero_payment_id()

```php
function monero_payment_id(): string
```

Generates or retrieves the payment ID:
1. If cookie `payment_id` exists → return it
2. Otherwise → generate 8 random bytes via `openssl_random_pseudo_bytes(8)`, hex-encode, set cookie with 2700s (45 min) expiry
3. The cookie ensures the same payment ID is used if the customer refreshes or navigates back

### Page Structure

The generated HTML includes:

- **Spinner** — `spin.js` animation during AJAX loading
- **Payment box** — styled container with Monero orange branding
- **Amount display** — XMR amount + fiat conversion
- **Address display** — full integrated address with copy button
- **QR code** — via `api.qrserver.com` (`GET /v1/create-qr-code/?size=200x200&data=monero:ADDRESS?amount=X.XXX`)
- **AJAX loop** — polls `verify.php` every 5000ms. Redirects to `viewinvoice.php` on payment confirmation.

---

## The Monero Enabler Addon

The addon at `modules/addons/moneroenable/` provides two WHMCS hooks:

### Hook 1: Fraud Check Skip

```php
add_hook("RunFraudCheck", 1, "moneroEnable");
```

When a new order is placed with Monero as the payment method, the `RunFraudCheck` hook is triggered. The `moneroEnable()` function checks:
1. Is the addon enabled? (`option1 == 'on'`)
2. Is a payment method selected? (`option2` matches a gateway)
3. Does the order's payment method match the configured Monero gateway?

If all conditions are met, the function returns `true`, which tells WHMCS to **skip fraud checking** for this order. This makes sense for Monero because:
- Monero payments are irreversible (no chargebacks)
- Fraud checks are designed for credit card payments
- Running them on Monero orders can cause false positives

### Hook 2: Auto Withdrawal

```php
add_hook('AfterCronJob', 9, 'monero_auto_withdrawal');
```

After WHMCS runs its daily cron job, this hook loads the `Monero_rpc` library and calls `sweep_all()` on the wallet, sending all available XMR to the merchant's configured `address`. This automates fund collection — the wallet used for receiving payments holds zero balance between cron runs.

**Security note**: The withdrawal address is the `address` field from gateway config — ensure this is a cold-storage or business-controlled address, not the wallet-rpc's own address.

---

## Security Model

### Defense in Depth

| Layer | Mechanism |
|-------|-----------|
| **CSRF protection** | WHMCS `generate_token('payment')` in the payment form, `check_token()` on the invoice page |
| **Callback authentication** | MD5 hash of `(invoice_id + payment_id + amount_xmr + secretKey)` verified on each AJAX poll |
| **Payment ID binding** | Each invoice gets a unique `payment_id` embedded in the integrated Monero address — no two invoices can use the same payment ID |
| **Input sanitization** | `FILTER_SANITIZE_FULL_SPECIAL_CHARS` on all POST inputs, `(int)` / `(float)` casts on numeric values |
| **Database queries** | Uses WHMCS `Capsule` (Laravel ORM) — parameterized queries, no raw SQL injection |
| **Wallet auth** | Digest auth (`CURLAUTH_DIGEST`) between WHMCS and wallet-rpc. Credentials stored in WHMCS config (encrypted by WHMCS) |
| **Injection prevention** | All HTML output uses PHP string concatenation with already-sanitized variables. `stripslashes()` on final values. |
| **Replay prevention** | `checkCbTransID($txid)` — WHMCS built-in callback transaction ID deduplication |
| **Duplicate prevention** | Application-level check: `tblaccounts.transid` lookup before recording |

### Attack Surface

| Vector | Mitigation |
|--------|-----------|
| **Form tampering** (changing hidden `amount_xmr` field) | Hash verification fails because `md5(invoice_id + payment_id + tampered_amount + secretKey)` won't match |
| **Replay attack** (resending old AJAX POST) | `checkCbTransID()` prevents duplicate transaction recording |
| **Man-in-the-middle** (intercepting AJAX responses) | Doesn't affect payment flow — payment is verified on-chain |
| **Underpayment** (sending less XMR) | Amount validation with 2% tolerance rejects underpayments |
| **Wallet-rpc compromise** | Funds limited to the hot wallet. Auto-sweep moves funds to merchant's address after each cron |

### Recommendations

1. **Use a dedicated hot wallet** — not your cold storage address
2. **Set a strong `secretkey`** — at least 32 random characters
3. **Set `confirmations` to 10** — prevents double-spend attacks
4. **Run wallet-rpc with `--rpc-login`** — never expose an unauthenticated wallet
5. **Firewall wallet-rpc** — only allow connections from your WHMCS server IP
6. **Monitor the gateway log** — `Utilities → Logs → Gateway Log` in WHMCS admin

---

## Confirmation Logic

The `confirmations` setting controls how many blocks must be mined after a transaction before it's accepted:

```
if confirmations = 0:
    → Accept unconfirmed mempool transactions immediately (fastest, risk of double-spend)
    
if confirmations = N (e.g., 10):
    → Skip mempool entirely (tier 1 is bypassed)
    → For each on-chain payment: depth = current_height - tx_block_height + 1
    → Only accept if depth ≥ N
    → Unconfirmed on-chain transactions (depth < N) are silently skipped
    → They will be picked up on a subsequent poll when depth increases
```

### Timing

| Confirmations | Approximate time | Risk profile |
|---------------|-----------------|--------------|
| 0 | ~2 seconds (mempool) | Double-spend possible on low-value txs |
| 1 | ~2 minutes | Low risk (Monero blocks are ~2 min) |
| 10 | ~20 minutes | Recommended for production |
| 60 | ~2 hours | Maximum security, high-value payments |

### Transaction State Flow

```
  Customer sends XMR
       │
       ▼
  ┌─────────────┐     confirmations=0     ┌──────────────┐
  │  Mempool     │────────────────────────►│  Payment      │
  │  (unconf'd)  │                         │  Accepted     │
  └──────┬──────┘                         └──────────────┘
         │ confirmations>0
         │ (mempool skipped)
         ▼
  ┌─────────────┐    depth < required     ┌──────────────┐
  │  Block N     │───────────────────── ─►│  Waiting...   │
  │  (1 conf)    │                         │  (retry poll) │
  └──────┬──────┘                         └──────┬───────┘
         │ depth ≥ required                      │
         ▼                                       │ next poll
  ┌──────────────┐                               │
  │  Payment      │◄──────────────────────────────┘
  │  Accepted     │
  └──────────────┘
```

---

## Price Feed

The module uses a two-tier price feed with automatic fallback:

### Primary: CryptoCompare

```
GET https://min-api.cryptocompare.com/data/price?fsym=XMR&tsyms=BTC,USD,EUR,CAD,INR,GBP,BRL,AUD,JPY,CNY
```

Returns JSON: `{"BTC":0.00..., "USD":..., ...}`

### Fallback: CoinGecko

```
GET https://api.coingecko.com/api/v3/simple/price?ids=monero&vs_currencies=btc,usd,eur,cad,inr,gbp,brl,aud,jpy,cny
```

Returns JSON: `{"monero":{"usd":..., "eur":..., ...}}`

### Fallback Trigger

If `monero_fetch_url($source)` returns `false` (connection error, timeout, non-200 response), the CoinGecko API is tried. If both fail, `monero_retrieve_price()` returns 0 and `monero_changeto()` returns 0 — the payment form will show `0 XMR`, alerting the merchant to a price feed issue.

### HTTP Transport

`monero_fetch_url()` tries:
1. **cURL** — 10s connect timeout, 20s read timeout, SSL verification enabled
2. **file_get_contents()** — if `allow_url_fopen` is enabled and cURL unavailable
3. Returns `false` if neither method works

### Adding Currencies

To add more fiat currency support, modify the `$currencies` parameter in `monero_retrieve_price_list()`:

```php
// Add CHF (Swiss Franc)
$currencies = 'BTC,USD,EUR,CAD,INR,GBP,BRL,AUD,JPY,CNY,CHF';
```

Both the CryptoCompare and CoinGecko API calls will include the new currency automatically.

---

## Troubleshooting

### Payment page shows "Module not activated"

The gateway is not enabled in WHMCS. Go to **Setup → Payments → Payment Gateways**, find Monero (XMR), and activate it.

### Payment page loads but shows "0 XMR"

Price feed failure. Check:
1. Outbound HTTPS from your WHMCS server to `min-api.cryptocompare.com` and `api.coingecko.com`
2. Firewall rules allowing outbound connections on port 443
3. cURL extension is loaded (`php -m | grep curl`)
4. Check PHP error log for curl errors

### Payment not detected (stuck on "Waiting for your payment...")

Possible causes:
1. **Wallet-rpc not reachable** — verify connectivity: `curl -s http://127.0.0.1:18083/json_rpc -d '{"jsonrpc":"2.0","id":"0","method":"get_height"}'`
2. **Payment ID mismatch** — the payment ID in the Monero transfer must match the integrated address's payment ID
3. **Insufficient confirmations** — if `confirmations` is set to 10, the payment won't be accepted until 10 blocks are mined
4. **Amount too low** — the received amount must be ≥ 98% of the expected amount
5. **Wallet not synced** — wallet-rpc may not see the transaction if it's still scanning

### Wallet-rpc connection errors

```
cURL error 7: Unable to connect to 127.0.0.1:18083
```

- Verify `monero-wallet-rpc` is running: `ps aux | grep monero-wallet-rpc`
- Verify the port matches gateway config
- If using a remote wallet-rpc, check firewall rules and that `--rpc-bind-ip` is not `127.0.0.1`

### "JSON decode error" in logs

Wallet-rpc returned non-JSON response. This typically means:
- The wallet-rpc is not fully synced (returns HTML status page)
- The port is being used by another service (e.g., `monerod` instead of `monero-wallet-rpc`)
- Check: `curl -s http://127.0.0.1:18083/json_rpc -d '{"jsonrpc":"2.0","id":"0","method":"get_height"}'`

### "Hash Verification Failure"

The `secretkey` has changed, or someone is tampering with the POST data. Regenerate the invoice. If this happens consistently, the secret key may have been changed after the invoice was generated.

### Duplicate payment prevented

A transaction with the same `txid` was already recorded. This is expected behavior — the duplicate check is intentional. The payment was already accepted.

---

## Upgrading from v1.x

If you're upgrading from the original [monero-integrations/monerowhmcs](https://github.com/monero-integrations/monerowhmcs):

1. **Back up** your existing gateway configuration
2. **Replace all files** — copy this version over the old one
3. **Re-enter configuration** — the config schema has changed (added `confirmations`, `password` field type)
4. **Test in staging first** — the two versions are API-compatible but the internal architecture differs significantly

### Breaking Changes

- `FILTER_SANITIZE_STRING` replaced → requires PHP 8.1+ for `FILTER_SANITIZE_FULL_SPECIAL_CHARS`. If running PHP 8.0, change to `FILTER_SANITIZE_STRING` (deprecated but works).
- Constructor now uses Digest auth instead of Basic auth. If your wallet-rpc was using `--rpc-login`, it will continue to work. If you had a reverse proxy handling auth, remove it — digest auth is now built-in.
- Confirmation logic is now configurable. Previously, the module always accepted mempool transactions. Update your gateway config to set the desired `confirmations` value.

---

## License

MIT License — see [LICENSE](./LICENSE)

Original code copyright 2017 Monero Integrations (Kacper Rowinski, Serhack, cryptochangements).
v2.0.0 modifications copyright 2026 Anton Maurer.

---

*Bounty #158 on [bounties.monero.social](https://bounties.monero.social/posts/158)*
