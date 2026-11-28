=== LDS UPS Live Rates ===
Contributors: limantourdesign
Requires at least: 6.2
Requires PHP: 7.4
Stable tag: 0.2.0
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

Rate ids are lds_ups:<zone method id>:<UPS service code>, e.g. lds_ups:12:03 for Ground.

== Updates ==

Releases come from GitHub (godardcreative/lds-ups-live-rates). Bump the version in the plugin header and LDS_UPS_VERSION, then publish a release tagged with the new number. For a private repo, define LDS_GITHUB_TOKEN in wp-config.php.

== Changelog ==

= 0.2.0 =
* Added: a Handling charge per shipping zone, a fixed amount added once per order to every UPS rate in that zone. The fallback rate is left as entered.

= 0.1.0 =
* First release: live rates by weight, address classification, adult signature, per-zone services, fallback rate, GitHub updates.
