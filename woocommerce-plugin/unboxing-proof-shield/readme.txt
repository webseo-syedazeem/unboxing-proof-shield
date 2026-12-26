=== Unboxing Proof Shield ===
Contributors: unboxingproofshield
Tags: woocommerce, unboxing, video, qr-code, chargeback
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Generate unique QR slips per WooCommerce order for guided customer unboxing videos. Stop fake empty-box and damaged-item claims.

== Description ==
Unboxing Proof Shield helps WooCommerce stores stop fraudulent "empty box" and "damaged item" claims. When an order is placed, a unique unguessable QR link is created automatically. Customers scan the slip on their parcel, accept GDPR consent, and record a guided unboxing video (max 60 seconds) directly from their phone browser—no app download required.

**Key Features:**
* Full merchant dashboard inside WordPress Admin (Orders, Videos, Bulk QR Slips PDF, Export CSV, Alerts, Branding)
* 1-click automatic store connection (no external dashboard required)
* Fully compatible with WooCommerce HPOS (High-Performance Order Storage)
* Shared cloud backend API (Cloudflare R2 / AWS S3 compatible) for both WooCommerce & Shopify
* Print A6 QR slip PDF directly from any WooCommerce order
* Resumable chunked video upload built for weak mobile connections
* Automatic order email reminder with secure upload link
* GDPR consent checkbox, suggested privacy policy text, and one-click owner deletion
* Evidence PDF export on Pro+ plan with SHA-256 integrity hash

== External Services ==
This plugin connects to your configured Unboxing Proof Shield backend API URL (set in **Proof Shield → Settings**) to:
1. Register new WooCommerce orders and receive unique cryptographic QR upload URLs.
2. Generate printable A6 QR slip PDFs and Evidence PDFs.
3. Store and stream customer unboxing proof videos with GDPR consent metadata.

Data sent on order creation: order ID, order number, customer name, customer email, product names, and order total. Terms of Service and Privacy Policy are available on your Unboxing Proof Shield portal (`/terms` and `/privacy`).

== Installation ==
1. Upload `unboxing-proof-shield-woocommerce.zip` via **Plugins → Add New → Upload Plugin**.
2. Activate the plugin.
3. Navigate to **Proof Shield** in your WordPress admin menu and click **Connect Store Automatically** (or enter your Store API Key).
4. Manage all orders, videos, Bulk QR Slips, Export CSV, alerts, and branding directly inside WordPress Admin.

== Frequently Asked Questions ==
= Does it work with WooCommerce HPOS? =
Yes. The plugin explicitly declares compatibility with `custom_order_tables`.

= Do customers need to install an app? =
No. Customers simply scan the QR code with their default phone camera and record in their browser.

== Changelog ==
= 1.2.0 =
* Fixed third-party admin notices (e.g., Click to Chat PRO banners) being injected inside the green hero header using WordPress `.wp-header-end` anchor.
* Full-width modern admin dashboard UI — removed the 1140px max-width gap and added pill tabs, KPI cards, monthly usage progress bar, live A6 QR slip preview, and crisp inline SVG branding.
* Fixed missing order data on connect & disconnected views: auto-syncs recent WooCommerce orders after 1-click connect, adds "Sync WC Orders" button (with bidirectional status sync), shows real connection/API errors, and displays a local WooCommerce orders preview table before connecting.
* Fixed fallback `wc-...` tokens blocking future sync once connected, and added Disconnect Store button.

= 1.1.1 =
* Fixed critical error on Save Settings (`update_option()` infinite recursion inside `sanitize_settings()`).
* Quick 1-Click Connection now includes the backend URL field directly and auto-replaces legacy `localhost:3080` with `https://unboxing-proof-shield.onrender.com`.

= 1.1.0 =
* Added complete merchant dashboard inside WordPress Admin: Orders & Videos, inline video player, Bulk QR Slips (PDF), Export CSV, Manual Order & QR creation, Flag/Unflag claims, GDPR video deletion, Alerts log, and 1-click automatic store connection.
* Removed external dashboard redirect link so WordPress merchants manage everything inside WP Admin.
* Fixed activation default API URL to production backend and retention default to 7 days (Free plan).

= 1.0.0 =
* Initial release with HPOS support, A6 QR slip PDF, order status column, order metabox, email snippet injection, and GDPR privacy content hook.

== Upgrade Notice ==
= 1.1.0 =
Full in-plugin Orders, Videos, Bulk QR PDF, Export CSV, Alerts, and 1-click auto-connection inside WordPress Admin.
