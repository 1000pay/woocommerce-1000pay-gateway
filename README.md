# 1000Pay WooCommerce Payment Gateway

A WooCommerce payment gateway plugin for [1000Pay](https://developer.1000pay.com/) virtual POS. Supports 3D Secure payments, installments, refunds, and cancellations.

---

## Features

- **3D Secure** — Modal overlay 3DS flow; bank OTP page loads inside an iframe without leaving the checkout
- **Installments (Taksit)** — Real-time installment table fetched by card BIN number
- **Refunds** — Full and partial refunds via WooCommerce admin or the native refund button
- **Cancellations** — Same-day cancellation (reverse) from the order detail page
- **Classic & Block Checkout** — Works with both the shortcode-based classic checkout and the Gutenberg block checkout
- **HPOS compatible** — Declared compatible with WooCommerce High-Performance Order Storage
- **ngrok / tunnel support** — Callback base URL override for local development

---

## Requirements

| Requirement | Version |
|---|---|
| PHP | 7.4+ |
| WordPress | 5.8+ |
| WooCommerce | 5.0+ |

---

## Installation

1. Download or clone this repository into your `wp-content/plugins/` directory:
   ```bash
   git clone https://github.com/YOUR_USERNAME/woocommerce-1000pay-gateway.git
   ```
2. Activate the plugin from **WordPress Admin → Plugins**.
3. Go to **WooCommerce → Settings → Payments → 1000Pay** and enter your credentials.

---

## Configuration

| Field | Description |
|---|---|
| **API Base URL** | `https://testpf-api.1000pay.com` for test, production URL for live |
| **Callback Base URL** | Override for local dev (e.g. your ngrok URL). Leave empty in production. |
| **Public Key** | From your 1000Pay merchant panel |
| **Private Key** | From your 1000Pay merchant panel |
| **Merchant Number** | From your 1000Pay merchant panel |
| **3D Secure** | Enable/disable 3DS (recommended: enabled) |
| **Payment Channel** | `WEB`, `MOBILE`, or `PF` |
| **Installments** | Show installment table and set maximum installment count |

---

## Payment Flow

### 3D Secure (Modal)

```
Customer submits checkout
       ↓
Card tokenized in browser (card number never hits your server)
       ↓
Server: getthreedsession → init3ds → returns HTML content
       ↓
checkout.js detects #milpay-3ds-TOKEN hash → opens modal overlay
       ↓
Bank OTP page loads inside srcdoc iframe (inherits parent origin)
       ↓
Customer completes OTP
       ↓
Bank POSTs to callback URL → server calls provision
       ↓
postMessage closes modal → redirect to order-received
```

### Signature Algorithm

Two-stage HMAC-SHA256:

```
rawKey       = base64_decode(privateKey)
securityData = base64( HMAC-SHA256( publicKey + nonce, rawKey ) )
signature    = base64( HMAC-SHA256( privateKey + conversationId + nonce + securityData, rawKey ) )
```

---

## Admin: Cancel & Refund

On any order paid via 1000Pay, the order detail page shows **1000Pay İptal** and **1000Pay İade** buttons.

- **İptal (Cancel/Reverse)** — Calls `/v1/Payments/reverse`. Available for `processing` and `on-hold` orders.
- **İade (Refund)** — Calls `/v1/Payments/return` with a custom amount. Available for `processing` and `completed` orders.

Both actions open a modal where the operator can enter TC Identity Number, reason, and (for refunds) the amount.

---

## Local Development with ngrok

1. Start ngrok: `ngrok http 80`
2. Copy the public HTTPS URL (e.g. `https://xxxx.ngrok-free.dev`)
3. Paste it into **Callback Base URL** in the plugin settings
4. The bank will send OTP results to your public URL, which ngrok tunnels to localhost

---

## File Structure

```
1000pay-woocommerce/
├── 1000pay-woocommerce.php       # Plugin bootstrap, top-level AJAX handlers
├── includes/
│   ├── class-1000pay-api.php     # API client (HTTP, signature, endpoints)
│   ├── class-1000pay-gateway.php # WC_Payment_Gateway implementation
│   └── class-1000pay-blocks.php  # Block Checkout integration
├── assets/
│   ├── css/checkout.css          # Checkout form + 3DS modal styles
│   ├── js/checkout.js            # Card tokenization, installments, 3DS modal
│   └── images/logo.png           # Gateway logo shown at checkout
└── templates/
    └── 3ds-page.php              # Fallback 3DS page (non-modal flow)
```

---

## Key Implementation Notes

**Why AJAX handlers are top-level functions, not gateway methods:**
WooCommerce does not instantiate payment gateways during `admin-ajax.php` requests. Handlers registered in the gateway constructor are never fired. All AJAX actions are registered as standalone functions in `1000pay-woocommerce.php`.

**Why `srcdoc` is used for the 3DS iframe:**
`blob:` URLs create a `null` origin context. Chrome's Private Network Access policy blocks connections from `null` origin to localhost. Using `srcdoc` causes the iframe to inherit the parent page's origin, bypassing this restriction.

---

## License

GPL-2.0-or-later
