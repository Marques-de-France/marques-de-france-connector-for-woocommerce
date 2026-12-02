=== Marques de France ===
Contributors: marquesdefrance
Tags: woocommerce, sales attribution, product feed
Requires at least: 6.5
Tested up to: 7.1
Stable tag: 1.7.0
Requires PHP: 7.4
Requires Plugins: woocommerce
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect your WooCommerce store to Marques de France. Track attributed sales, generate a product feed, and sync data to the MDF platform.

== Description ==

**Marques de France** is the official plugin for WooCommerce stores listed in the [Marques de France](https://www.marques-de-france.fr) directory, a curated platform showcasing authentic French brands.

Once activated, the plugin works silently in the background to connect your store to the Marques de France platform. No ongoing configuration needed.

= What the plugin does =

**Tracks attributed sales**
When a customer clicks on your listing in Marques de France (site et app mobile) and completes a purchase on your store, the plugin automatically records the sale and reports it to Marques de France. It works across multiple visits: if someone browses, leaves, and comes back within 30 days, the attribution is still credited to your listing.

**Keeps your revenue data accurate**
Every attributed order is synced to Marques de France in real time, as soon as it is paid. An order whose payment fails or is abandoned is never reported as a sale. If a customer cancels or gets a refund, the platform is updated automatically so your revenue figures always stay accurate.

**Generates your product feed**
The plugin gives Marques de France access to your product catalog through a secure, token-protected endpoint. This powers the product listings displayed to visitors browsing your brand on the platform.

**WooCommerce admin dashboard**
A dedicated panel in your WooCommerce admin lets you monitor your connection status, view attributed revenue over time, and preview exactly which products are shared with Marques de France.

= What is and is not tracked =

The plugin tracks which orders originated from a Marques de France visit, using the same URL parameter technology as Google Analytics (utm_source, utm_medium, etc.). Attribution is stored for 30 days using first-touch logic: the first traffic source gets the credit.

No personal data is ever shared with Marques de France. Only the order number, amount, currency, and source attribution are transmitted. Customer names, email addresses, phone numbers, and shipping addresses are never collected or sent.

= Requirements =

* A brand listed on [marques-de-france.fr](https://www.marques-de-france.fr)
* A Secure Token provided by Marques de France (configured in the plugin settings)
* WooCommerce 8.0 or later

= Source Code =

The full source code including unminified JavaScript is available on GitHub:
[https://github.com/Marques-de-France/marques-de-france-connector-for-woocommerce](https://github.com/Marques-de-France/marques-de-france-connector-for-woocommerce)

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` or install via WP Admin > Plugins > Add New > Upload Plugin or search the plugin from the store via WP Admin > Plugins > And search "Marques de France".
2. Activate the plugin through **WP Admin > Plugins**.
3. Navigate to **Marques de France > Settings** in your WP admin sidebar.
4. Enter the **Secure Token** provided by Marques de France.
5. Click **Save**. The plugin will automatically connect to Marques de France and begin tracking attributed sales.

== External Services ==

This plugin communicates with **Marques de France**, a service operated by Marques de France.

**Service endpoint**: `https://flux.marques-de-france.fr`

**When data is sent**:

* On plugin activation: the store URL is sent to register the installation.
* On each attributed order, once it is paid: order ID, total amount, currency, and attribution signals (UTM parameters, referrer URL) are sent. An order whose payment fails or is abandoned is not sent.
* On order cancellation, refund or failed payment of an order already sent: the order ID and new status are sent to update the revenue record.

**Data sent**: site URL, WooCommerce order ID, order number, order amount, currency, and optional marketing attribution signals (UTM source, medium, campaign, content, term, landing page, referrer). No personal customer data (names, addresses, emails) is ever transmitted.

**Service terms and privacy**:

* Terms of Use: [https://www.marques-de-france.fr/cgv/](https://www.marques-de-france.fr/cgv/)
* Privacy Policy: [https://www.marques-de-france.fr/politique-de-confidentialite-et-donnees-personnelles/](https://www.marques-de-france.fr/politique-de-confidentialite-et-donnees-personnelles/)

== Frequently Asked Questions ==

= Where do I get my Secure Token? =

Your Secure Token is provided by Marques de France when you join the partner program. Log in to your partner dashboard at [marques-de-france.fr](https://www.marques-de-france.fr) to retrieve it.

= Which sales are tracked? =

Only paid orders that can be attributed to a visit originating from the Marques de France directory are recorded. Orders from other sources, and orders whose payment fails or is abandoned, are not sent to Marques de France. An order paid later, such as a bank transfer or a cheque, is sent when you mark it as paid (Processing or Completed).

= What data is sent to Marques de France? =

Order totals, currency, order ID, and marketing attribution signals (UTM parameters, landing page, referrer). No personal customer data is transmitted.

For more details on how tracking works, see our [tracking FAQ](https://www.marques-de-france.fr/faq-category/suivi-et-tracking/).

= Can I test the connection? =

Yes. Go to **Marques de France > Dashboard** in WP Admin. The dashboard shows the current connection status with Marques de France and a summary of attributed sales and revenue.

== Screenshots ==

1. Dashboard overview: connection status, total revenue, and 12-month sales chart.
2. Product feed: full product list with name/SKU search, brand, price, tag, and availability.
3. Sales tracking: daily analytics chart with attributed orders table (order number, attribution, amount, status, date).
4. Settings: Secure Token (access code) configuration to connect the store to Marques de France.

== Upgrade Notice ==

= 1.7.0 =
Recommended for all stores: the feed screen now shows which products are sent to Marques de France and why the others are not, and stays fast with large catalogues. For stores that choose their products by hand, ticking products is instant and the whole selection is saved at once with the Save button.

= 1.6.0 =
Recommended for all stores: an order is now reported to Marques de France only once it is paid, so a failed or abandoned payment no longer appears as a sale. After the update, earlier sales whose payment failed are cancelled automatically.

= 1.5.2 =
Recommended for stores selling products with variations: a visitor who clicks a variation on Marques de France now lands on your product page with that variation already selected.

= 1.5.1 =
Recommended for all stores: an order with a total of 0, such as a test order you place yourself, no longer appears as a Marques de France sale in the plugin's dashboard.

= 1.5.0 =
Recommended for brands taking part in Marques de France campaigns, such as a newsletter dedicated to your brand: sales from a visitor who comes back through the campaign are now credited to it.

= 1.4.2 =
Recommended for stores using scheduled sale price dates: the product feed now exports a sale price only while the sale is in effect, so Marques de France no longer shows expired or upcoming promotions.

= 1.4.1 =
Important update. Recommended for all stores. Fixes attributed sales not being recorded on stores using the block-based checkout. Also a security fix: Stores without a stored secure token were serving their full product feed to anyone; the feed now always requires a valid token. Missing tokens are restored from Marques de France automatically. Also confirms compatibility with WordPress 7.1.

= 1.4.0 =
Adds affiliation commission tracking (net amount, commission amount, commission rate) and displays commission metrics in the sales dashboard for eligible stores.

= 1.3.0 =
More reliable sales attribution after a store migration or reinstall. A small database update runs automatically on upgrade.

= 1.2.1 =
Bug fixes and stability improvements for feed branding, attribution persistence, and translation accuracy.

= 1.2.0 =
Improved partner-facing wording in admin notices and updated translations for clearer messaging.

= 1.0.0 =
Initial release.

== Changelog ==

= 1.7.0 =
* Improvement: in the manual product selection, ticking or unticking a product no longer sends anything to the server. The changes are kept across pages and searches, counted in a bar at the bottom of the screen, and saved together in one request when you click Save, with a confirmation message. Ticking every product of a page no longer sends one request per product, which could be slow and leave some boxes unticked. Leaving with changes not saved asks for confirmation.
* Improvement: after ticking every product of a page, a link selects all the products of the store (or of the current search) at once.
* Improvement: the pages of the manual selection list load faster: variations are counted instead of loaded one by one.
* Improvement: the feed screen lists every product you selected (or tagged) and shows for each whether the feed sends it to Marques de France, and if not why: not published, virtual product, out of stock, no price, or no variation available. For a product with variations, it shows how many variations are sent. The reasons come from the very checks the feed runs. Products the feed leaves out used to be hidden from this list.
* Improvement: the feed screen loads only the products of the page shown. It used to load every selected product and its variations at each page view, which took several seconds and hundreds of MB of memory past a few thousand products, and could fail.
* Improvement: searching products by SKU is faster: it reads WooCommerce's product lookup table, as WooCommerce's own product search does.
* Improvement: statuses in the feed, selection and sales lists (stock, publication, sending, sale status) are plain text with a small icon (green tick, red cross, grey dash) instead of coloured badges.
* Fix: the note above the feed list no longer says that products without an image or a brand are excluded. The feed sends them, with WooCommerce's placeholder image and your store's name as the brand.
* Fix: the plugin's texts written on the server side (menu, notices, the Marques de France box on the order screen) now show in your WordPress language when the plugin ships it (French). They always showed in English.
* Fix: in the sales list, each sale's status (Confirmed, Cancelled, Refunded) is now translated, in the badge and in the status filter. It showed the raw value stored in the database. In French: « Confirmée », « Annulée », « Remboursée ».

= 1.6.0 =
* Fix: an attributed order is sent to Marques de France once it is paid (Processing or Completed), no longer at checkout. An order whose payment fails or is abandoned at the payment page, for example a declined card followed by a new attempt, no longer counts as a sale nor sends a sale notification. An order paid later, such as a bank transfer or a cheque, is sent when you mark it as paid.
* Fix: a failed payment on an order already sent cancels the sale on Marques de France, as a cancellation does.
* Improvement: after the update, a one-off background check cancels the earlier sales whose order was never paid (failed, cancelled, or still awaiting payment two days after checkout), in the plugin's dashboard and on Marques de France.
* Improvement: the sales list no longer offers a "Pending" filter: orders awaiting payment are not sales and are not listed.

= 1.5.2 =
* Improvement: in the product feed, each variation's link (`g:link`) now opens your product page with that variation already selected, using WooCommerce's own variation URL (for example `?attribute_pa_size=m`). The product page link (`parent_link`) is unchanged.

= 1.5.1 =
* Improvement: an order whose total is 0, typically a test order placed by the store while the Marques de France cookie is still in the browser, or an order paid entirely with a 100% coupon, no longer appears as a Marques de France sale in the plugin's dashboard, sales chart, sales list or order screen. Such orders are still sent to Marques de France, which keeps them apart and never counts them as sales.

= 1.5.0 =
* Improvement: a visitor who comes back to your store through a Marques de France campaign, such as a newsletter dedicated to your brand, now has that campaign's click code recorded instead of the code of an earlier visit, so the sale is credited to the campaign. Any other click code still follows the first visit.

= 1.4.4 =
* Fix: pages of the product feed no longer overlap. Products sharing a publication date, for example after a bulk import, or reordered by a sorting plugin, could appear on two pages or on none; pages are now cut from one stable list of products, newest first. Marques de France can therefore read catalogues of more than 500 products in full.

= 1.4.3 =
* Fix: the product feed no longer exports page-builder shortcodes (WPBakery, Divi, theme tabs, custom shortcodes) in product descriptions. The text they wrap is kept, raw HTML/JS blocks are removed entirely, and bracketed prose such as "[Lot de 2]" is left untouched.

= 1.4.2 =
* Fix: the product feed no longer exports a sale price whose scheduled dates have expired or not yet started. The sale price now follows the product's "Sale price dates" exactly as the storefront does, so Marques de France always receives the price in effect at fetch time.

= 1.4.1 =
* Fix: attributed sales are now recorded on stores using the block-based checkout. The block checkout runs through the WooCommerce Store API, which never triggered the hooks the plugin relied on, so every attributed sale on those stores was silently lost.
* Improvement: fall back to WooCommerce's own order attribution data when the plugin's own tracking signals are unavailable, for example when a cookie consent banner blocks the tracker or Safari clears stored data.
* Security: the product feed now requires a valid secure token in all cases. Since 1.2.0, a store with no stored token served its full product catalogue to any unauthenticated request.
* Fix: a missing secure token is now restored from Marques de France automatically, retried daily from the admin, instead of only on plugin activation.
* Feature: restore the Settings tab so a store can enter or update its secure token. It remains reachable while a store is pending approval, since a missing token is itself a reason approval fails.
* Improvement: declare compatibility with WordPress 7.1.
* Fix: date range pickers in the Sales screen now anchor correctly against the updated WordPress component library (migrated from the removed `anchorRef` prop).
* Fix: the feed product selector now returns a full page of eligible products and an accurate total count, instead of dropping rows filtered out after the query.
* Improvement: exclude development-only and superseded files from the released package.

= 1.4.0 =
* Feature: add affiliation commission support for attributed WooCommerce sales.
* Feature: compute and sync `net_amount` to Marques de France Hub; store Hub-derived `commission_amount` and `commission_rate` snapshots.
* Feature: add commission KPI and chart series in the Sales admin page when affiliation is active.
* Feature: add a Commission column in the sales table when affiliation is active.
* Improvement: expose `affiliationActive` and commission aggregates in admin REST endpoints.
* Improvement: include commission fields in Hub backfill for newly inserted historical rows.
* Improvement: add automatic DB migration for `net_amount`, `commission_amount`, and `commission_rate` columns.

= 1.3.1 =
* Fix: always enqueue the frontend attribution tracker on storefront pages, even before the secure token is saved, so first-touch signals are not lost on unconfigured stores.
* Improvement: persist `click_id` directly on local sales rows and include the schema migration on upgrade.

= 1.3.0 =
* Improvement: attributed sales are now de-duplicated using the WooCommerce order key (a stable, non-sequential identifier) instead of the order ID. This prevents genuine new sales from being skipped when a store's order numbering resets after a migration or reinstall. Older orders already synced are unaffected; a small database column is added automatically on upgrade.

= 1.2.1 =
* Fix: decode HTML entities in product brand names shown in the feed and admin UI.
* Improvement: strengthen attribution persistence with localStorage + cookie fallback for Safari/ITP resilience.
* Fix: sync and refresh translation strings for the latest admin experience.

= 1.2.0 =
* Improvement: clearer admin notice wording for sales restore flow (partner-facing language).
* Improvement: replaced end-user "Hub" wording with "Marques de France" in restore/sync notices.
* Feature: added manual product selection for the feed (in addition to the `product_tag` tag mode).
* Improvement: UI improvements across the plugin admin screens.
* Fix: synchronized translation catalogs (POT/PO/JSON) with the updated admin copy.
* Fix: security hardening in tracker input handling for plugin checks.

= 1.1.0 =
* Fix: strip HTML tags from product and variation titles in the feed to prevent malformed XML.
* Fix: expose separate `parent_image` and `variant_image` fields in the feed for simple products and variations; the main image now correctly falls back to the parent image when no variation-specific image is set.

= 1.0.2 =
* Feature: report plugin version to Marques de France on each API request via X-Plugin-Version header.
* Fix: composite products (WooCommerce Composite Products by SomewhereWarm) now appear correctly in the product feed and admin product list. WC 10.7+ auto-injects a product_type tax_query that silently excludes unregistered types; both endpoints now use WP_Query directly to bypass this restriction.
* Fix: minor French (fr_FR) translation improvements.

= 1.0.1 =
* Fix: frontend tracker script missing from deployed package (MIME type error on page load).

= 1.0.0 =
* Initial release.
* Sales attribution tracking via UTM parameters and referrer signals.
* Automatic order sync to Marques de France with immediate + retry (Action Scheduler) strategy.
* Order cancellation and refund status propagation to Marques de France.
* Product feed REST endpoint (token-gated).
* React-powered WooCommerce admin dashboard with sales analytics chart, product feed preview, and connection status.
* French (fr_FR) translation included for all admin UI strings.
