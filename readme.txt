=== LDS UPS Live Rates ===
Contributors: limantourdesign
Requires at least: 6.2
Requires PHP: 7.4
Stable tag: 0.3.0
License: GPLv2 or later

Live UPS rates for WooCommerce by cart weight, with commercial or residential detection and adult signature.

== Setup ==

1. WooCommerce > Settings > Shipping > UPS Live Rates: enter the Client ID and Client Secret from your app on developer.ups.com, and your UPS account number. Leave Sandbox on while testing.
2. Every product needs a weight (Product data > Shipping). The plugin rates the cart's total weight.
3. Add "UPS Live Rates" to a shipping zone and choose which services it offers there, plus an optional handling charge.
4. Turn Sandbox off once rates look right.

Optional, safer: put the credentials in wp-config.php instead of the database, and they override the settings page:
define( 'LDS_UPS_CLIENT_ID', '...' );
define( 'LDS_UPS_CLIENT_SECRET', '...' );

Rate ids are lds_ups:<zone method id>:<UPS service code>, e.g. lds_ups:12:03 for Ground. The bottle promo is lds_ups:<zone method id>:promo.

== Bottle promo ==

Each zone's UPS Live Rates can also offer a set shipping price by bottle count, next to the UPS services. Turn on "Show the bottle promo at checkout" and enter one tier per line, bottles = price:

6 = 15
12 = 0

That charges $15 from 6 bottles and ships free from 12. Below the smallest tier, no promo shows.

"Counts toward the promo" picks the product categories that count as bottles, for example Wines. Leave it blank to count every item that ships. The promo price covers the whole order.

== Updates ==

Releases come from GitHub (godardcreative/lds-ups-live-rates). Bump the version in the plugin header and LDS_UPS_VERSION, then publish a release tagged with the new number. For a private repo, define LDS_GITHUB_TOKEN in wp-config.php.

== Changelog ==

= 0.3.0 =
* Added: Bottle promo per shipping zone, a set shipping price by bottle count (for example $15 from 6 bottles, free from 12) offered next to the UPS rates, counting only the product categories you choose. It shows even when UPS does not answer.

= 0.2.0 =
* Added: a Handling charge per shipping zone, a fixed amount added once per order to every UPS rate in that zone. The fallback rate is left as entered.

= 0.1.0 =
* First release: live rates by weight, address classification, adult signature, per-zone services, fallback rate, GitHub updates.
