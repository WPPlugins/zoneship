=== ZoneShip ===
Contributors: luxenllc
Tags: woocommerce, shipping, distance shipping, local pickup, delivery map
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 8.0
WC tested up to: 11.3
Stable tag: 2.6.7
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Distance-based delivery with a checkout map, regional flat rates and pickup locations for WooCommerce — set up for any country or city.

== Description ==

ZoneShip adds three delivery methods to WooCommerce checkout, each fully configurable from WooCommerce → Settings → Shipping → ZoneShip:

* **Distance-based delivery** — an interactive checkout map, a radius or (Premium) polygon service area drawn around your own store address, and a simple or (Premium) tiered pricing algorithm (base cost + price/km, min/max charge, free-shipping threshold).
* **Regional** — a flat rate for an admin-defined list of regions/areas outside the main delivery boundary.
* **Pickup** — one or more self-pickup locations with address, hours and one-tap navigation links (Google Maps, Waze, Yandex).

Nothing here is hardcoded to any country or city — the store address, boundary, pricing and region list are all set by the store owner.

**Free features**

* Distance-based delivery with a radius boundary and simple pricing formula
* Regional flat-rate delivery
* Unlimited pickup locations
* Interactive checkout map, geolocation, address autocomplete
* Works with any WooCommerce-compatible payment gateway automatically

**Premium features**

* Polygon (free-draw) delivery boundary, in addition to radius
* Tiered pricing table (different base/per-km rates by distance range)
* Real road-distance measurement via the Google Routes API (Free uses straight-line distance, at zero API cost)
* Interactive pickup map preview on checkout
* Priority support

ZoneShip never stores or processes payments itself — it only adds delivery/pickup selection to your existing WooCommerce checkout. Regional deliveries hide Cash on Delivery by default (third-party carrier, no cash collection on your end) — choose which payment methods to hide, or none, under "Payment methods hidden for Regional" (also filterable via `zoneship_regional_disabled_gateways`).

== Installation ==

1. Upload the `zoneship` folder to `/wp-content/plugins/`, or install through the WordPress plugin screen.
2. Activate the plugin.
3. Go to WooCommerce → Settings → Shipping → ZoneShip to set your store address (autocomplete fills coordinates), delivery boundary, pricing and regional list.
4. Add pickup locations under WooCommerce → Settings → Shipping → ZoneShip Pickup.
5. Add the "ZoneShip" shipping methods (Distance, Regional, Pickup) to a WooCommerce shipping zone (WooCommerce → Settings → Shipping → Shipping Zones) so they appear at checkout.

== Frequently Asked Questions ==

= Does ZoneShip work with my payment gateway? =

Yes, for Distance and Pickup deliveries — any gateway already installed in WooCommerce works unchanged. Regional delivery disables Cash on Delivery by default since it implies third-party carrier shipping.

= Do I need a Google Maps API key? =

Yes, for the checkout map, address autocomplete and (Premium) real road-distance measurement. ZoneShip never ships with a bundled API key — you provide your own in the settings. Without a key the map falls back to a text notice; delivery still works off the boundary radius and the plain address field.

Enable these APIs for the key in the Google Cloud console: Maps JavaScript API, Places API (New), Routes API and Geocoding API. For production also create a Map ID (Google Maps Platform → Map Management, type JavaScript) and enter it in the "Google Map ID" setting — without one Google's test-only DEMO_MAP_ID is used.

= How do I get ZoneShip Premium? =

ZoneShip Premium is available from https://zoneship.io as a separate plugin zip. Install it in place of the Free version (Plugins → Add New → Upload Plugin → "Replace current with uploaded") — your settings and pickup locations are kept. There is no license key to activate: every Premium feature works as soon as the plugin is active. To update Premium, upload the newer zip the same way.

== Screenshots ==

1. Checkout: the customer picks the delivery address on the map — distance and delivery price are calculated live.
2. Checkout: Regional delivery — a flat rate for an admin-defined list of regions.
3. Settings: store address with Places autocomplete and the delivery radius drawn on the map.
4. Settings: delivery boundary and the distance-based pricing formula (base cost + price per km).
5. Settings: pickup locations.

== External services ==

ZoneShip uses Google Maps Platform, with the store owner's own Google API key(s). Nothing is sent to the plugin author or any other server.

* **Maps JavaScript API** (checkout page and the ZoneShip settings page) — loads the map in the visitor's browser. Google receives the usual browser request data (IP address, user agent) and the map position being viewed.
* **Places API (New)** — when the customer (or admin) types into the address field, the typed text and the visible map area are sent to Google to get address suggestions; the chosen suggestion's coordinates are fetched from Google.
* **Geocoding API** — when the customer moves the map pin, its coordinates are sent from the browser to Google to look up the street address. Premium, with the "maximum pin-to-address gap" setting enabled: the typed billing address is sent from the store's server to Google at checkout.
* **Routes API** (Premium only) — the browser sends the store and pin coordinates to draw the driving route on the map. With "real road distance" enabled: the store's server sends the same two coordinates to Google to measure the driving distance used for the delivery price.

These requests only happen when a Google API key is entered in the settings. Google Maps Platform Terms of Service: https://cloud.google.com/maps-platform/terms — Google Privacy Policy: https://policies.google.com/privacy

The free plugin from WordPress.org connects to no other service. The separately sold Premium version also uses **Freemius** (freemius.com) for license activation and Premium updates: when the store owner activates a license key, the site URL, the WordPress / PHP / plugin versions, the license key and the admin's name and email are sent to Freemius, and the site then checks Freemius periodically for license status and Premium updates. Freemius Terms: https://freemius.com/terms/ — Freemius Privacy Policy: https://freemius.com/privacy/

== Changelog ==

= 2.6.7 =
* Initial release on WordPress.org.

