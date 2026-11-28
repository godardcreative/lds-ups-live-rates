<?php
// Offline test: stubs just enough WordPress and WooCommerce to run the plugin
// against canned UPS responses. No network.
define( 'ABSPATH', '/' );
define( 'MINUTE_IN_SECONDS', 60 ); define( 'HOUR_IN_SECONDS', 3600 ); define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['T'] = []; $GLOBALS['CALLS'] = []; $GLOBALS['LOG'] = [];
function get_transient( $k ) { return $GLOBALS['T'][ $k ] ?? false; }
function set_transient( $k, $v, $t ) { $GLOBALS['T'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['T'][ $k ] ); }
function wp_parse_args( $a, $d ) { return array_merge( $d, $a ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
class WP_Error { function __construct( $c = '', $m = '' ) { $this->m = $m; } function get_error_message() { return $this->m; } }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_post( $url, $args ) {
	$GLOBALS['CALLS'][] = [ $url, $args ];
	if ( strpos( $url, 'oauth' ) ) return [ 'code' => 200, 'body' => json_encode( [ 'access_token' => 'TKN', 'expires_in' => 14399 ] ) ];
	if ( strpos( $url, 'addressvalidation' ) ) return [ 'code' => 200, 'body' => json_encode( [ 'XAVResponse' => [ 'ValidAddressIndicator' => '', 'AddressClassification' => [ 'Code' => $GLOBALS['ADDR_CODE'], 'Description' => 'x' ] ] ] ) ];
	if ( strpos( $url, 'rating' ) ) {
		if ( ! empty( $GLOBALS['RATE_FAIL'] ) ) return new WP_Error( 'x', 'timeout' );
		return [ 'code' => 200, 'body' => json_encode( [ 'RateResponse' => [ 'RatedShipment' => [
			[ 'Service' => [ 'Code' => '01' ], 'TotalCharges' => [ 'MonetaryValue' => '88.10' ], 'NegotiatedRateCharges' => [ 'TotalCharge' => [ 'MonetaryValue' => '61.20' ] ] ],
			[ 'Service' => [ 'Code' => '03' ], 'TotalCharges' => [ 'MonetaryValue' => '24.55' ] ],
			[ 'Service' => [ 'Code' => '59' ], 'TotalCharges' => [ 'MonetaryValue' => '45.00' ] ],
			[ 'Service' => [ 'Code' => '99' ], 'TotalCharges' => [ 'MonetaryValue' => '1.00' ] ],
		] ] ] ) ];
	}
}
function wc_get_logger() { return new class { function log( $l, $m ) { $GLOBALS['LOG'][] = "$l: $m"; } }; }
function wc_format_decimal( $v ) { return trim( (string) $v ); }
function wc_get_weight( $w, $to ) { return $w * 2.20462; } // store unit kg
function get_bloginfo() { return 'Test Winery'; }
function __( $s ) { return $s; }
function absint( $n ) { return abs( (int) $n ); }
function add_action() {} function add_filter() {}
function wp_unslash( $v ) { return stripslashes( $v ); } function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); } function plugin_basename( $f ) { return 'lds-ups-live-rates/lds-ups-live-rates.php'; }
function WC() { return (object) [ 'countries' => new class { function get_base_address() { return '1 Vine St'; } function get_base_city() { return 'Healdsburg'; } function get_base_state() { return 'CA'; } function get_base_postcode() { return '95448'; } function get_base_country() { return 'US'; } } ]; }

class WC_Shipping_Method {
	public $rates = []; public $opts = []; public $id, $instance_id, $method_title, $method_description, $supports, $form_fields, $instance_form_fields, $title, $enabled;
	function init_settings() {}
	function get_option( $k, $d = null ) { return $this->opts[ $k ] ?? ( $this->form_fields[ $k ]['default'] ?? ( $this->instance_form_fields[ $k ]['default'] ?? $d ) ); }
	function get_rate_id( $s ) { return $this->id . ':' . $this->instance_id . ':' . $s; }
	function add_rate( $r ) { $this->rates[ $r['id'] ] = $r; }
}

require __DIR__ . '/../includes/class-lds-ups-api.php';
require __DIR__ . '/../includes/class-lds-ups-shipping-method.php';
define( 'LDS_UPS_VERSION', 'test' );

$fail = 0;
function ok( $cond, $msg ) { global $fail; echo ( $cond ? 'PASS ' : 'FAIL ' ) . $msg . "\n"; if ( ! $cond ) $fail++; }

class P { public $w; function __construct( $w ) { $this->w = $w; } function get_weight() { return $this->w; } function needs_shipping() { return true; } }
$pkg = [ 'contents' => [ [ 'data' => new P( 1.5 ), 'quantity' => 6 ] ], 'destination' => [ 'country' => 'US', 'state' => 'NY', 'postcode' => '10001', 'city' => 'New York', 'address' => '350 5th Ave', 'address_2' => 'Fl 3' ] ];

function method( $opts = [] ) { $m = new LDS_UPS_Shipping_Method( 12 ); $m->opts = array_merge( [ 'client_id' => 'id', 'client_secret' => 'sec', 'account' => 'A1B2C3', 'services' => [ '03', '01', '59' ] ], $opts ); return $m; }

// 1. Commercial address, three services enabled, negotiated rate used.
$GLOBALS['ADDR_CODE'] = '1';
$m = method(); $m->calculate_shipping( $pkg );
ok( array_keys( $m->rates ) === [ 'lds_ups:12:03', 'lds_ups:12:59', 'lds_ups:12:01' ], 'rates cheapest first, unknown code 99 dropped: ' . implode( ',', array_keys( $m->rates ) ) );
ok( 61.20 === $m->rates['lds_ups:12:01']['cost'], 'negotiated rate wins over list rate' );
$rateCall = array_values( array_filter( $GLOBALS['CALLS'], fn( $c ) => strpos( $c[0], 'rating' ) ) )[0];
$req = json_decode( $rateCall[1]['body'], true )['RateRequest'];
ok( ! isset( $req['Shipment']['ShipTo']['Address']['ResidentialAddressIndicator'] ), 'commercial address has no residential indicator' );
ok( '19.9' === $req['Shipment']['Package']['PackageWeight']['Weight'], '9 kg = 19.84 lb, rounds up to 19.9, rounded up: ' . $req['Shipment']['Package']['PackageWeight']['Weight'] );
ok( '3' === $req['Shipment']['Package']['PackageServiceOptions']['DeliveryConfirmation']['DCISType'], 'adult signature on by default' );
ok( 'A1B2C3' === $req['Shipment']['Shipper']['ShipperNumber'] && 'Healdsburg' === $req['Shipment']['Shipper']['Address']['City'], 'origin falls back to store address' );
ok( '01' === $req['PickupType']['Code'], 'daily pickup default' );
ok( 'https://wwwcie.ups.com/api/rating/v2403/Shop' === $rateCall[0], 'sandbox by default' );
ok( [ '350 5th Ave', 'Fl 3' ] === $req['Shipment']['ShipTo']['Address']['AddressLine'], 'both address lines sent' );

// 2. Cached: second call makes no HTTP requests.
$n = count( $GLOBALS['CALLS'] ); $m = method(); $m->calculate_shipping( $pkg );
ok( count( $GLOBALS['CALLS'] ) === $n && count( $m->rates ) === 3, 'second quote served from cache' );

// 3. Residential, adult signature off, a different address.
$GLOBALS['ADDR_CODE'] = '2'; $GLOBALS['CALLS'] = [];
$pkg2 = $pkg; $pkg2['destination']['address'] = '12 Elm St'; $pkg2['destination']['address_2'] = '';
$m = method( [ 'adult_signature' => 'no', 'services' => [ '03' ] ] ); $m->calculate_shipping( $pkg2 );
$req = json_decode( array_values( array_filter( $GLOBALS['CALLS'], fn( $c ) => strpos( $c[0], 'rating' ) ) )[0][1]['body'], true )['RateRequest'];
ok( isset( $req['Shipment']['ShipTo']['Address']['ResidentialAddressIndicator'] ), 'residential indicator set' );
ok( ! isset( $req['Shipment']['Package']['PackageServiceOptions'] ), 'adult signature off when unchecked' );
ok( array_keys( $m->rates ) === [ 'lds_ups:12:03' ], 'only enabled services offered' );
ok( 1 === count( array_filter( $GLOBALS['CALLS'], fn( $c ) => strpos( $c[0], 'oauth' ) ) ) || 0 === count( array_filter( $GLOBALS['CALLS'], fn( $c ) => strpos( $c[0], 'oauth' ) ) ), 'token reused' );

// 4. UPS down: fallback rate.
$GLOBALS['RATE_FAIL'] = true; $pkg3 = $pkg; $pkg3['destination']['postcode'] = '94110';
$m = method( [ 'fallback' => '25', 'title' => 'Shipping' ] ); $m->calculate_shipping( $pkg3 );
ok( array_keys( $m->rates ) === [ 'lds_ups:12:fallback' ] && '25' === $m->rates['lds_ups:12:fallback']['cost'], 'fallback rate when UPS fails' );
$m = method(); $m->calculate_shipping( $pkg3 );
ok( [] === $m->rates, 'no fallback set: no UPS option' );
ok( (bool) preg_grep( '/timeout/', $GLOBALS['LOG'] ), 'failure is logged even with debug off' );
$GLOBALS['RATE_FAIL'] = false;

// 5. No credentials, or international: nothing, no HTTP.
$GLOBALS['CALLS'] = [];
$m = method( [ 'client_id' => '' ] ); $m->calculate_shipping( $pkg );
$intl = $pkg; $intl['destination']['country'] = 'CA';
$m2 = method(); $m2->calculate_shipping( $intl );
ok( [] === $m->rates && [] === $m2->rates && [] === $GLOBALS['CALLS'], 'no credentials or non-US: no rates, no requests' );

// 6. Heavy order splits into packages under 150 lb.
ok( LDS_UPS_API::split_weight( 310 ) === [ 103.4, 103.4, 103.4 ], 'split 310 lb into 3 packages: ' . json_encode( LDS_UPS_API::split_weight( 310 ) ) );
ok( LDS_UPS_API::split_weight( 0 ) === [ 0.1 ], 'zero weight rates as 0.1 lb' );
$r = LDS_UPS_API::build_rate_request( 'X', [], [ 'country' => 'US' ], 200, [] );
ok( 2 === count( $r['RateRequest']['Shipment']['Package'] ), 'two packages sent as a list' );

// 7. Parsers.
ok( '2' === LDS_UPS_API::parse_address_classification( [ 'XAVResponse' => [ 'Candidate' => [ 'AddressClassification' => [ 'Code' => '2' ] ] ] ] ), 'single candidate object parsed' );
ok( null === LDS_UPS_API::parse_address_classification( [ 'response' => [ 'errors' => [] ] ] ), 'error response gives null' );
ok( [ '03' => 9.5 ] === LDS_UPS_API::parse_rate_response( [ 'RateResponse' => [ 'RatedShipment' => [ 'Service' => [ 'Code' => '03' ], 'TotalCharges' => [ 'MonetaryValue' => '9.50' ] ] ] ] ), 'single rated shipment object parsed' );

// 7b. Handling charge: added once to each live rate, not to the fallback.
$m = method( [ 'handling' => '20' ] ); $m->calculate_shipping( $pkg );
ok( round( 61.20 + 20, 2 ) === $m->rates['lds_ups:12:01']['cost'], 'handling of 20 added to a live rate: ' . $m->rates['lds_ups:12:01']['cost'] );
ok( 3 === count( $m->rates ), 'handling added to every enabled service' );
$m = method( [ 'handling' => '' ] ); $m->calculate_shipping( $pkg );
ok( 61.20 === $m->rates['lds_ups:12:01']['cost'], 'blank handling changes nothing' );
$m = method( [ 'handling' => '-5' ] ); $m->calculate_shipping( $pkg );
ok( 61.20 === $m->rates['lds_ups:12:01']['cost'], 'negative handling ignored' );
$GLOBALS['RATE_FAIL'] = true; $pkg4 = $pkg; $pkg4['destination']['postcode'] = '95476';
$m = method( [ 'handling' => '20', 'fallback' => '35' ] ); $m->calculate_shipping( $pkg4 ); $GLOBALS['RATE_FAIL'] = false;
ok( '35' === $m->rates['lds_ups:12:fallback']['cost'], 'handling not added to the fallback rate' );

// 8. Secret never logged.
ok( ! preg_grep( '/sec/', $GLOBALS['LOG'] ), 'client secret never in log' );

// 9. Secret field: blank keeps the saved value, a new value replaces it.
$m = method();
ok( 'sec' === $m->validate_password_field( 'client_secret', '' ), 'blank secret on save keeps the stored one' );
ok( 'new' === $m->validate_password_field( 'client_secret', ' new ' ), 'new secret replaces it' );

// 10. Updater sends the token only to the exact GitHub API repo path.
require __DIR__ . '/../includes/class-lds-github-updater.php';
define( 'LDS_GITHUB_TOKEN', 'GHTOKEN' );
$u = new LDS_GitHub_Updater( '/x/lds-ups-live-rates/lds-ups-live-rates.php', 'godardcreative/lds-ups-live-rates', '0.1.0', 'LDS UPS Live Rates' );
$good = $u->auth_download( [], 'https://api.github.com/repos/godardcreative/lds-ups-live-rates/zipball/v0.2.0' );
$evil = $u->auth_download( [], 'https://evil.example/?u=api.github.com/repos/godardcreative/lds-ups-live-rates/' );
$other = $u->auth_download( [], 'https://api.github.com/repos/godardcreative/lds-ups-live-rates-fake/zipball' );
$asset = $u->auth_download( [], 'https://api.github.com/repos/godardcreative/lds-ups-live-rates/releases/assets/5' );
ok( 'Bearer GHTOKEN' === ( $good['headers']['Authorization'] ?? '' ), 'token sent to the repo API' );
ok( ! isset( $evil['headers'] ) && ! isset( $other['headers'] ), 'token not sent to look-alike URLs' );
ok( 'application/octet-stream' === ( $asset['headers']['Accept'] ?? '' ), 'release asset requested as a file' );
$t = (object) [ 'checked' => [ 'x' => 1 ], 'response' => [] ];
$GLOBALS['T'][ 'lds_gh_' . md5( 'godardcreative/lds-ups-live-rates' ) ] = [ 'tag_name' => 'v0.2.0', 'zipball_url' => 'https://api.github.com/repos/godardcreative/lds-ups-live-rates/zipball/v0.2.0', 'assets' => [] ];
$t = $u->check( $t );
ok( '0.2.0' === ( $t->response['lds-ups-live-rates/lds-ups-live-rates.php']->new_version ?? '' ), 'newer release offered as an update' );
$GLOBALS['T'][ 'lds_gh_' . md5( 'godardcreative/lds-ups-live-rates' ) ]['tag_name'] = '0.1.0';
$t2 = $u->check( (object) [ 'checked' => [ 'x' => 1 ], 'response' => [] ] );
ok( empty( $t2->response ), 'same version not offered' );

echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit( $fail ? 1 : 0 );
