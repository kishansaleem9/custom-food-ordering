=== Custom Food Ordering System ===
Contributors: kishansaleem
Tags: food ordering, restaurant, menu, delivery, pickup
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 2.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A modular food ordering system: menu grid, cart drawer, checkout, kitchen dashboard, and signed webhooks to a central API.

== Description ==

Custom Food Ordering System (CFOS) turns any WordPress site into a food ordering storefront.

* `food_item` post type with categories (Appetizers, Mains, Drinks seeded on activation), price, modifiers/add-ons, and preparation time.
* `[cfos_menu]` shortcode: responsive menu grid with category filters, a modifier selection modal, and a slide-out cart with AJAX checkout (name, phone, address, delivery/pickup, Cash on Delivery).
* Orders saved to a private `food_order` post type with server-side price recalculation — client totals are never trusted.
* Kitchen Orders dashboard with 10-second live polling, sound alerts for new pending orders, and one-click status updates.
* `cfos_after_order_created` action fires a signed (HMAC-SHA256) JSON webhook to your central API. Configure the URL in Settings, via the `cfos_webhook_url` filter, or lock it fleet-wide with the `CFOS_WEBHOOK_URL` constant.
* REST API (`cfos/v1`): public menu endpoint plus authenticated order management.
* Extensible payment methods via the `cfos_payment_methods` filter for gateway integrations.

== Hooks ==

* `do_action( 'cfos_after_order_created', $order_id, $order_data )`
* `do_action( 'cfos_order_status_changed', $order_id, $new_status, $old_status )`
* `apply_filters( 'cfos_payment_methods', $methods )`
* `apply_filters( 'cfos_webhook_url', $url )`
* `apply_filters( 'cfos_webhook_payload', $payload, $order_id )`
* `apply_filters( 'cfos_webhook_blocking', $blocking )`

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` and activate it.
2. Add Food Items under "Food Items" (price, modifiers JSON, prep time).
3. Place `[cfos_menu]` on any page.
4. Set the webhook URL under Food Orders → Settings (optional).

== Changelog ==

= 2.3.0 =
* Frontend Kitchen Display page: new [cfos_kitchen] shortcode renders the live order board (polling, sound alerts, status/ETA/Mark Paid controls) on a normal page. Access for logged-in staff, or for logged-out kitchen tablets via a secret Kitchen Access Key (Settings → General) appended as ?key=… to the page URL.

= 2.2.0 =
* Customer database: every order automatically saves/updates a customer profile (name, phone, address, zone, order count, total spent). New Customers admin page with search, one-click WhatsApp chat links (PK numbers auto-converted to international format), and CSV export for offer campaigns.
* Checkout auto-fill: returning customers get their name, phone, address, and delivery zone pre-filled from their previous order (stored in their own browser).
* Live order tracking: new [cfos_track_order] shortcode — customers enter order number + phone to see a status timeline (In Queue → Preparing → On the Way → Completed, pickup-aware) with per-step times and a live ETA, polling every 15 seconds.
* Auto-tracking banner on menu pages showing the visitor's latest order status and remaining time, with a Track link (set the Tracking Page URL under Settings → General).
* New "On the Way" order status for delivery orders with a kitchen button, plus per-order ETA controls (−5/+5 min) on the kitchen board; ETA auto-calculated from item prep times, a default prep time, and a delivery buffer (both configurable in Delivery settings).
* New hooks: cfos_customer_updated.

= 2.1.0 =
* Cart-first flow: "Add to Order" now updates the cart badge with an "Added" confirmation instead of opening the drawer; checkout happens from the cart button. Direct-buy mode still checks out instantly.
* PayFast Pakistan (GoPayFast) online gateway: cards, EasyPaisa/JazzCash wallets, and bank accounts via hosted checkout, with a validated server callback that automatically marks orders Paid. Sandbox/Live modes.
* Optional payment screenshot upload at checkout for EasyPaisa/JazzCash/Bank orders (JPG/PNG/WebP, 2 MB max, strictly validated); the thumbnail shows on the kitchen order card.
* Payment status on every order: Paid / Needs Verification / Unpaid (online) / Collect on Delivery — set automatically by payment type and gateway callbacks, plus a manual "Mark Paid" button on the kitchen board.
* New hooks: cfos_order_paid, cfos_payment_status_changed, cfos_process_online_payment.
* Price column on the Food Items list highlighting items with no price set.

= 2.0.0 =
* Meta box overhaul: Regular Price, Sale Price, Ingredients, and a repeater-based Add-ons builder (no raw JSON). Legacy modifier data is read automatically.
* Payment Methods settings tab: COD, EasyPaisa, JazzCash, and Bank Transfer with per-gateway account details and instructions; manual gateways require a Transaction ID at checkout.
* Delivery & Pickup settings tab: enable/disable order types, minimum order amount, flat delivery fee or a delivery-zones repeater with per-zone fees added to the total server-side.
* Appearance settings tab: primary color, button text color, card background, rounded/square corners, and square/rounded/circular item images, output as CSS variables.
* Shortcode attributes: columns="2|3|4", layout="grid|slider", category, direct_buy="true" (instant Order Now checkout that bypasses the cart).
* Shortcode Helper admin page with copy-pasteable examples and an attribute reference.
* Elementor compatibility: assets enqueue from the shortcode render, and the layout is fluid inside builder sections and columns.

= 1.0.0 =
* Initial release.
