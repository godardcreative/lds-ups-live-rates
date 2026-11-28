<?php
/**
 * Talks to the UPS REST API: OAuth, Address Validation (for commercial or
 * residential), and Rating. Knows nothing about WooCommerce, so the request
 * and response shapes can be tested on their own.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LDS_UPS_API {

	const RATING_VERSION = 'v2403';

	/** UPS caps a single package at 150 lb. */
	const MAX_PACKAGE_LBS = 150;

	/** @var array */
	private $cfg;

	/**
	 * @param array $cfg client_id, client_secret, account, sandbox (bool), debug (bool)
	 */
	public function __construct( array $cfg ) {
		$this->cfg = wp_parse_args( $cfg, [
			'client_id'     => '',
			'client_secret' => '',
			'account'       => '',
			'sandbox'       => true,
			'debug'         => false,
		] );
	}

	public function has_credentials() {
		return '' !== $this->cfg['client_id'] && '' !== $this->cfg['client_secret'] && '' !== $this->cfg['account'];
	}

	private function base_url() {
		return $this->cfg['sandbox'] ? 'https://wwwcie.ups.com' : 'https://onlinetools.ups.com';
	}

	public function log( $msg, $level = 'debug' ) {
		if ( ! $this->cfg['debug'] && 'error' !== $level ) {
			return;
		}
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, is_string( $msg ) ? $msg : wp_json_encode( $msg ), [ 'source' => 'lds-ups' ] );
		}
	}

	/**
	 * OAuth client-credentials token, cached until shortly before it expires.
	 *
	 * @return string|false
	 */
	public function get_token() {
		$key   = 'lds_ups_token_' . md5( $this->cfg['client_id'] . '|' . $this->base_url() );
		$token = get_transient( $key );
		if ( $token ) {
			return $token;
		}

		$res = wp_remote_post( $this->base_url() . '/security/v1/oauth/token', [
			'headers' => [
				'Authorization' => 'Basic ' . base64_encode( $this->cfg['client_id'] . ':' . $this->cfg['client_secret'] ),
				'Content-Type'  => 'application/x-www-form-urlencoded',
				'x-merchant-id' => $this->cfg['account'],
			],
			'body'    => [ 'grant_type' => 'client_credentials' ],
			'timeout' => 15,
		] );

		if ( is_wp_error( $res ) ) {
			$this->log( 'OAuth request failed: ' . $res->get_error_message(), 'error' );
			return false;
		}

		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( empty( $body['access_token'] ) ) {
			// Never log the request itself: it carries the client secret.
			$this->log( [ 'oauth_error' => self::error_summary( $body ), 'http' => wp_remote_retrieve_response_code( $res ) ], 'error' );
			return false;
		}

		$ttl = max( 60, (int) ( $body['expires_in'] ?? 3600 ) - 120 );
		set_transient( $key, $body['access_token'], $ttl );
		return $body['access_token'];
	}

	/**
	 * Asks UPS whether an address is residential. Cached per address for a
	 * month, since an address rarely changes type.
	 *
	 * @return bool True for residential. Unknown or failed lookups count as
	 *              residential, so a quote never comes in under the real cost.
	 */
	public function is_residential( array $dest ) {
		if ( ! in_array( $dest['country'] ?? '', [ 'US', 'PR' ], true ) || empty( $dest['address'] ) ) {
			return true;
		}

		$key    = 'lds_ups_res_' . md5( strtolower( wp_json_encode( [ $dest['address'], $dest['city'] ?? '', $dest['state'] ?? '', substr( (string) ( $dest['postcode'] ?? '' ), 0, 5 ) ] ) ) );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return 'R' === $cached;
		}

		$token = $this->get_token();
		if ( ! $token ) {
			return true;
		}

		$res = wp_remote_post( $this->base_url() . '/api/addressvalidation/v2/3', [
			'headers' => $this->json_headers( $token ),
			'body'    => wp_json_encode( self::build_address_request( $dest ) ),
			'timeout' => 10,
		] );

		if ( is_wp_error( $res ) ) {
			$this->log( 'Address validation failed: ' . $res->get_error_message(), 'error' );
			return true;
		}

		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		$this->log( [ 'xav_response' => $body ] );

		$code = self::parse_address_classification( $body );
		if ( null === $code ) {
			return true; // Don't cache a failure.
		}

		set_transient( $key, '1' === $code ? 'C' : 'R', 30 * DAY_IN_SECONDS );
		return '1' !== $code;
	}

	/**
	 * Live rates for every service UPS offers on this shipment.
	 *
	 * @param array $origin  address, city, state, postcode, country
	 * @param array $dest    address, address_2, city, state, postcode, country
	 * @param float $lbs     Total weight in pounds.
	 * @param array $opts    pickup_type, adult_signature (bool), residential (bool), shipper_name
	 * @return array [ service_code => cost ], empty on failure.
	 */
	public function get_rates( array $origin, array $dest, $lbs, array $opts ) {
		$token = $this->get_token();
		if ( ! $token ) {
			return [];
		}

		$request = self::build_rate_request( $this->cfg['account'], $origin, $dest, $lbs, $opts );
		$this->log( [ 'rate_request' => $request ] );

		$res = wp_remote_post( $this->base_url() . '/api/rating/' . self::RATING_VERSION . '/Shop', [
			'headers' => $this->json_headers( $token ),
			'body'    => wp_json_encode( $request ),
			'timeout' => 20,
		] );

		if ( is_wp_error( $res ) ) {
			$this->log( 'Rating request failed: ' . $res->get_error_message(), 'error' );
			return [];
		}

		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		$this->log( [ 'rate_response' => $body ] );

		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			$this->log( [ 'rate_error' => self::error_summary( $body ), 'http' => wp_remote_retrieve_response_code( $res ) ], 'error' );
			return [];
		}

		return self::parse_rate_response( $body );
	}

	private function json_headers( $token ) {
		return [
			'Authorization'  => 'Bearer ' . $token,
			'Content-Type'   => 'application/json',
			'transId'        => substr( md5( uniqid( '', true ) ), 0, 32 ),
			'transactionSrc' => 'lds-ups-live-rates',
		];
	}

	/* ---------- Pure request builders and parsers (unit-testable) ---------- */

	public static function build_address_request( array $dest ) {
		$lines = array_values( array_filter( [ $dest['address'] ?? '', $dest['address_2'] ?? '' ] ) );
		return [
			'XAVRequest' => [
				'AddressKeyFormat' => [
					'AddressLine'        => $lines,
					'PoliticalDivision2' => (string) ( $dest['city'] ?? '' ),
					'PoliticalDivision1' => (string) ( $dest['state'] ?? '' ),
					'PostcodePrimaryLow' => substr( (string) ( $dest['postcode'] ?? '' ), 0, 5 ),
					'CountryCode'        => (string) $dest['country'],
				],
			],
		];
	}

	/**
	 * @return string|null '0' unknown, '1' commercial, '2' residential; null if absent.
	 */
	public static function parse_address_classification( $body ) {
		$xav = $body['XAVResponse'] ?? null;
		if ( ! is_array( $xav ) ) {
			return null;
		}
		if ( isset( $xav['AddressClassification']['Code'] ) ) {
			return (string) $xav['AddressClassification']['Code'];
		}
		$candidates = $xav['Candidate'] ?? [];
		if ( isset( $candidates['AddressClassification'] ) ) {
			$candidates = [ $candidates ]; // A single candidate comes back as an object.
		}
		foreach ( (array) $candidates as $c ) {
			if ( isset( $c['AddressClassification']['Code'] ) ) {
				return (string) $c['AddressClassification']['Code'];
			}
		}
		return null;
	}

	/**
	 * Splits a weight into the fewest packages under the UPS limit.
	 *
	 * @return float[] Package weights in pounds, one decimal, at least 0.1 each.
	 */
	public static function split_weight( $lbs ) {
		$lbs   = max( 0.1, (float) $lbs );
		$count = (int) ceil( $lbs / self::MAX_PACKAGE_LBS );
		$each  = ceil( ( $lbs / $count ) * 10 ) / 10; // Round up, never under-quote.
		return array_fill( 0, $count, $each );
	}

	public static function build_rate_request( $account, array $origin, array $dest, $lbs, array $opts ) {
		$opts = array_merge( [
			'pickup_type'     => '01',
			'adult_signature' => true,
			'residential'     => true,
			'shipper_name'    => 'Shipper',
		], $opts );

		$from = [
			'AddressLine'       => array_values( array_filter( [ $origin['address'] ?? '' ] ) ),
			'City'              => (string) ( $origin['city'] ?? '' ),
			'StateProvinceCode' => (string) ( $origin['state'] ?? '' ),
			'PostalCode'        => (string) ( $origin['postcode'] ?? '' ),
			'CountryCode'       => (string) ( $origin['country'] ?? 'US' ),
		];

		$to = [
			'AddressLine'       => array_values( array_filter( [ $dest['address'] ?? '', $dest['address_2'] ?? '' ] ) ),
			'City'              => (string) ( $dest['city'] ?? '' ),
			'StateProvinceCode' => (string) ( $dest['state'] ?? '' ),
			'PostalCode'        => (string) ( $dest['postcode'] ?? '' ),
			'CountryCode'       => (string) $dest['country'],
		];
		if ( $opts['residential'] ) {
			$to['ResidentialAddressIndicator'] = '';
		}

		$packages = [];
		foreach ( self::split_weight( $lbs ) as $w ) {
			$pkg = [
				'PackagingType' => [ 'Code' => '02' ], // Customer-supplied box.
				'PackageWeight' => [
					'UnitOfMeasurement' => [ 'Code' => 'LBS' ],
					'Weight'            => number_format( $w, 1, '.', '' ),
				],
			];
			if ( $opts['adult_signature'] ) {
				// Package level, DCISType 3 = Adult Signature Required (US domestic).
				$pkg['PackageServiceOptions'] = [ 'DeliveryConfirmation' => [ 'DCISType' => '3' ] ];
			}
			$packages[] = $pkg;
		}

		return [
			'RateRequest' => [
				'Request'    => [ 'RequestOption' => 'Shop' ],
				'PickupType' => [ 'Code' => (string) $opts['pickup_type'] ],
				'Shipment'   => [
					'Shipper'               => [ 'Name' => $opts['shipper_name'], 'ShipperNumber' => (string) $account, 'Address' => $from ],
					'ShipFrom'              => [ 'Name' => $opts['shipper_name'], 'Address' => $from ],
					'ShipTo'                => [ 'Name' => 'Customer', 'Address' => $to ],
					'Package'               => 1 === count( $packages ) ? $packages[0] : $packages,
					'ShipmentRatingOptions' => [ 'NegotiatedRatesIndicator' => '' ],
				],
			],
		];
	}

	/**
	 * @return array [ service_code => cost ], cheapest first. Uses negotiated
	 *               (account) rates when UPS returns them.
	 */
	public static function parse_rate_response( $body ) {
		$shipments = $body['RateResponse']['RatedShipment'] ?? [];
		if ( isset( $shipments['Service'] ) ) {
			$shipments = [ $shipments ]; // A single service comes back as an object.
		}

		$rates = [];
		foreach ( (array) $shipments as $s ) {
			$code = (string) ( $s['Service']['Code'] ?? '' );
			$cost = $s['NegotiatedRateCharges']['TotalCharge']['MonetaryValue']
				?? $s['TotalCharges']['MonetaryValue']
				?? null;
			if ( '' === $code || null === $cost || ! is_numeric( $cost ) ) {
				continue;
			}
			$rates[ $code ] = (float) $cost;
		}
		asort( $rates );
		return $rates;
	}

	public static function error_summary( $body ) {
		$errors = $body['response']['errors'] ?? [];
		$out    = [];
		foreach ( (array) $errors as $e ) {
			$out[] = trim( ( $e['code'] ?? '' ) . ' ' . ( $e['message'] ?? '' ) );
		}
		if ( ! $out && isset( $body['error_description'] ) ) {
			$out[] = (string) $body['error_description'];
		}
		return $out ? implode( '; ', $out ) : 'Unrecognized response';
	}
}
