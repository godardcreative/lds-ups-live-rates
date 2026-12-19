<?php
/**
 * The WooCommerce shipping method. Account settings (credentials, pickup
 * type, adult signature) are set once, under WooCommerce > Settings >
 * Shipping > UPS Live Rates. Each shipping zone that adds the method picks
 * its own services and fallback.
 *
 * Rate ids look like "lds_ups:<instance>:<service code>", e.g.
 * "lds_ups:12:03" for Ground, so anything reading WooCommerce rates (Club
 * Connection's batch orders included) can match on the service code. The
 * bottle promo is "lds_ups:<instance>:promo".
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LDS_UPS_Shipping_Method extends WC_Shipping_Method {

	const SERVICES = [
		'03' => 'UPS Ground',
		'12' => 'UPS 3 Day Select',
		'02' => 'UPS 2nd Day Air',
		'59' => 'UPS 2nd Day Air A.M.',
		'13' => 'UPS Next Day Air Saver',
		'01' => 'UPS Next Day Air',
		'14' => 'UPS Next Day Air Early',
	];

	const RATE_CACHE_MINUTES = 30;

	public function __construct( $instance_id = 0 ) {
		$this->id                 = 'lds_ups';
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'UPS Live Rates', 'lds-ups-live-rates' );
		$this->method_description = __( 'Live UPS rates calculated by cart weight. Detects commercial or residential delivery addresses and can require an adult signature.', 'lds-ups-live-rates' );
		$this->supports           = [ 'shipping-zones', 'instance-settings', 'settings' ];

		$this->init_form_fields();
		$this->init_settings();
		$this->init_instance_form_fields();

		$this->title   = $this->get_option( 'title', __( 'UPS', 'lds-ups-live-rates' ) );
		$this->enabled = 'yes';

		add_action( 'woocommerce_update_options_shipping_' . $this->id, [ $this, 'process_admin_options' ] );
	}

	/** Account-wide settings. */
	public function init_form_fields() {
		$this->form_fields = [
			'account_heading' => [
				'title'       => __( 'UPS account', 'lds-ups-live-rates' ),
				'type'        => 'title',
				'description' => __( 'From your app on developer.ups.com. Add UPS Live Rates to a shipping zone to offer it at checkout.', 'lds-ups-live-rates' ),
			],
			'client_id'       => [ 'title' => __( 'Client ID', 'lds-ups-live-rates' ), 'type' => 'text', 'default' => '' ],
			'client_secret'   => [ 'title' => __( 'Client Secret', 'lds-ups-live-rates' ), 'type' => 'password', 'default' => '' ],
			'account'         => [ 'title' => __( 'UPS account number', 'lds-ups-live-rates' ), 'type' => 'text', 'default' => '', 'description' => __( 'Six characters. Your negotiated rates are used when UPS returns them.', 'lds-ups-live-rates' ) ],
			'sandbox'         => [ 'title' => __( 'Sandbox', 'lds-ups-live-rates' ), 'label' => __( 'Use the UPS test environment', 'lds-ups-live-rates' ), 'type' => 'checkbox', 'default' => 'yes', 'description' => __( 'Test environment rates are not real prices. Turn this off before customers see these rates.', 'lds-ups-live-rates' ) ],

			'shipment_heading' => [ 'title' => __( 'Shipments', 'lds-ups-live-rates' ), 'type' => 'title' ],
			'pickup_type'     => [
				'title'       => __( 'Pickup type', 'lds-ups-live-rates' ),
				'type'        => 'select',
				'default'     => '01',
				'options'     => [
					'01' => __( 'Daily pickup', 'lds-ups-live-rates' ),
					'03' => __( 'Customer counter (drop off)', 'lds-ups-live-rates' ),
					'06' => __( 'One-time pickup', 'lds-ups-live-rates' ),
					'07' => __( 'On-call air', 'lds-ups-live-rates' ),
				],
				'description' => __( 'How packages reach UPS. It changes the rate UPS returns.', 'lds-ups-live-rates' ),
			],
			'adult_signature' => [ 'title' => __( 'Adult signature', 'lds-ups-live-rates' ), 'label' => __( 'Require an adult signature (21+) on every package', 'lds-ups-live-rates' ), 'type' => 'checkbox', 'default' => 'yes' ],
			'detect_commercial' => [ 'title' => __( 'Address type', 'lds-ups-live-rates' ), 'label' => __( 'Ask UPS whether each address is commercial or residential', 'lds-ups-live-rates' ), 'type' => 'checkbox', 'default' => 'yes', 'description' => __( 'Off, every address is rated as residential.', 'lds-ups-live-rates' ) ],

			'origin_heading'  => [ 'title' => __( 'Ship from', 'lds-ups-live-rates' ), 'type' => 'title', 'description' => __( 'Leave blank to use the store address under WooCommerce > Settings > General.', 'lds-ups-live-rates' ) ],
			'origin_address'  => [ 'title' => __( 'Street', 'lds-ups-live-rates' ), 'type' => 'text', 'default' => '' ],
			'origin_city'     => [ 'title' => __( 'City', 'lds-ups-live-rates' ), 'type' => 'text', 'default' => '' ],
			'origin_state'    => [ 'title' => __( 'State', 'lds-ups-live-rates' ), 'type' => 'text', 'default' => '', 'description' => __( 'Two letters, e.g. CA.', 'lds-ups-live-rates' ) ],
			'origin_postcode' => [ 'title' => __( 'ZIP', 'lds-ups-live-rates' ), 'type' => 'text', 'default' => '' ],

			'debug'           => [ 'title' => __( 'Debug log', 'lds-ups-live-rates' ), 'label' => __( 'Log UPS requests and responses (WooCommerce > Status > Logs, source lds-ups)', 'lds-ups-live-rates' ), 'type' => 'checkbox', 'default' => 'no', 'description' => __( 'The log holds customer addresses. Turn it off when you are done testing. Errors are always logged, without addresses or credentials.', 'lds-ups-live-rates' ) ],
		];
	}

	/** Per-zone settings. */
	private function init_instance_form_fields() {
		$this->instance_form_fields = [
			'title'          => [ 'title' => __( 'Fallback label', 'lds-ups-live-rates' ), 'type' => 'text', 'default' => __( 'Shipping', 'lds-ups-live-rates' ), 'description' => __( 'Shown with the fallback rate below. Live rates use the UPS service name.', 'lds-ups-live-rates' ) ],
			'services'       => [
				'title'   => __( 'Services offered', 'lds-ups-live-rates' ),
				'type'    => 'multiselect',
				'class'   => 'wc-enhanced-select',
				'default' => [ '03', '02', '01' ],
				'options' => self::SERVICES,
			],
			'fallback'       => [ 'title' => __( 'Fallback rate', 'lds-ups-live-rates' ), 'type' => 'price', 'default' => '', 'description' => __( 'Charged when UPS does not answer. Blank shows no UPS option at all in that case.', 'lds-ups-live-rates' ) ],
			'handling'       => [ 'title' => __( 'Handling charge', 'lds-ups-live-rates' ), 'type' => 'price', 'default' => '', 'description' => __( 'A fixed amount added to every UPS rate in this zone, once per order. Not added to the fallback rate, which is already the full price.', 'lds-ups-live-rates' ) ],

			'promo_heading'  => [ 'title' => __( 'Bottle promo', 'lds-ups-live-rates' ), 'type' => 'title', 'description' => __( 'A set shipping price by bottle count, offered next to the UPS rates. The customer can still choose a UPS service.', 'lds-ups-live-rates' ) ],
			'promo_enabled'  => [ 'title' => __( 'Offer the promo', 'lds-ups-live-rates' ), 'label' => __( 'Show the bottle promo at checkout', 'lds-ups-live-rates' ), 'type' => 'checkbox', 'default' => 'no' ],
			'promo_label'    => [ 'title' => __( 'Promo label', 'lds-ups-live-rates' ), 'type' => 'text', 'default' => __( 'Shipping Promo', 'lds-ups-live-rates' ), 'description' => __( 'What the customer sees at checkout.', 'lds-ups-live-rates' ) ],
			'promo_tiers'    => [
				'title'       => __( 'Promo tiers', 'lds-ups-live-rates' ),
				'type'        => 'textarea',
				'default'     => "6 = 15\n12 = 0",
				'css'         => 'width:12em;height:6em;',
				'description' => __( 'One line per tier: bottles = price. "6 = 15" charges $15 from 6 bottles, "12 = 0" ships free from 12. Below the smallest tier, no promo shows.', 'lds-ups-live-rates' ),
			],
			'promo_categories' => [
				'title'       => __( 'Counts toward the promo', 'lds-ups-live-rates' ),
				'type'        => 'multiselect',
				'class'       => 'wc-enhanced-select',
				'default'     => [],
				'options'     => self::category_options(),
				'description' => __( 'Only products in these categories, or their subcategories, count as bottles, for example Wines. Leave blank to count every item that ships. The promo price covers the whole order.', 'lds-ups-live-rates' ),
			],
		];
	}

	/** Product categories as [ term id => name ], for the promo setting. */
	private static function category_options() {
		if ( ! function_exists( 'get_terms' ) ) {
			return [];
		}
		$terms = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false ] );
		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			return [];
		}
		$options = [];
		foreach ( $terms as $term ) {
			$options[ (string) $term->term_id ] = $term->name;
		}
		return $options;
	}

	/**
	 * Promo tiers from the setting, as [ min bottles => price ], smallest
	 * first. Lines that don't read as "number = price" are skipped.
	 *
	 * @param string $text Setting text.
	 * @return array
	 */
	public static function parse_tiers( $text ) {
		$tiers = [];
		foreach ( preg_split( '/[\r\n,;]+/', (string) $text ) as $line ) {
			if ( preg_match( '/^\s*(\d+)\s*\+?\s*(?:=|:|->|bottles?\s*=?)?\s*\$?\s*(\d+(?:\.\d{1,2})?)\s*$/i', $line, $m ) && (int) $m[1] > 0 ) {
				$tiers[ (int) $m[1] ] = (float) $m[2];
			}
		}
		ksort( $tiers );
		return $tiers;
	}

	/**
	 * The promo price for a bottle count, or null below the smallest tier.
	 *
	 * @param array $tiers   [ min bottles => price ].
	 * @param int   $bottles Bottles in the cart.
	 * @return float|null
	 */
	public static function promo_price( array $tiers, $bottles ) {
		$price = null;
		foreach ( $tiers as $min => $cost ) {
			if ( (int) $bottles >= (int) $min ) {
				$price = (float) $cost;
			}
		}
		return $price;
	}

	/**
	 * Bottles in the package: shippable items counted by quantity, only in
	 * the chosen categories (and their subcategories) when any are chosen. A
	 * variation counts by its parent product's categories.
	 */
	private function package_bottles( array $package ) {
		$cats = array_filter( array_map( 'absint', (array) $this->get_option( 'promo_categories', [] ) ) );
		// A chosen category includes its subcategories: "Wines" counts
		// "Current Releases" and "Library" too.
		foreach ( $cats as $cat ) {
			$children = function_exists( 'get_term_children' ) ? get_term_children( $cat, 'product_cat' ) : [];
			if ( is_array( $children ) ) {
				$cats = array_merge( $cats, array_map( 'absint', $children ) );
			}
		}
		$cats  = array_unique( $cats );
		$count = 0;
		foreach ( $package['contents'] as $item ) {
			if ( empty( $item['data'] ) || ! $item['data']->needs_shipping() ) {
				continue;
			}
			if ( $cats ) {
				$product_id = ! empty( $item['product_id'] ) ? (int) $item['product_id'] : (int) ( method_exists( $item['data'], 'get_parent_id' ) && $item['data']->get_parent_id() ? $item['data']->get_parent_id() : ( method_exists( $item['data'], 'get_id' ) ? $item['data']->get_id() : 0 ) );
				if ( ! $product_id || ! has_term( $cats, 'product_cat', $product_id ) ) {
					continue;
				}
			}
			$count += (int) $item['quantity'];
		}
		return $count;
	}

	/**
	 * Adds the bottle promo when it applies. It does not depend on UPS, so
	 * it shows even when UPS does not answer or has no credentials.
	 *
	 * Rate id "lds_ups:<instance>:promo", so anything matching
	 * "lds_ups:<instance>" (Club Connection's per-club shipping filter)
	 * treats it as part of this zone's UPS method.
	 *
	 * @return bool Whether a promo rate was added.
	 */
	private function add_promo_rate( array $package ) {
		if ( 'yes' !== $this->get_option( 'promo_enabled' ) ) {
			return false;
		}
		$price = self::promo_price( self::parse_tiers( $this->get_option( 'promo_tiers' ) ), $this->package_bottles( $package ) );
		if ( null === $price ) {
			return false;
		}
		$label = trim( (string) $this->get_option( 'promo_label' ) );
		$this->add_rate( [
			'id'      => $this->get_rate_id( 'promo' ),
			'label'   => '' !== $label ? $label : __( 'Shipping Promo', 'lds-ups-live-rates' ),
			'cost'    => round( $price, 2 ),
			'package' => $package,
		] );
		return true;
	}

	/**
	 * The saved secret is never printed back into the page. The field shows
	 * empty, and leaving it empty on save keeps the stored value.
	 */
	public function generate_password_html( $key, $data ) {
		$field_key = $this->get_field_key( $key );
		$has_value = '' !== (string) $this->get_option( $key );
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><label for="<?php echo esc_attr( $field_key ); ?>"><?php echo esc_html( $data['title'] ); ?></label></th>
			<td class="forminp">
				<input class="input-text regular-input" type="password" name="<?php echo esc_attr( $field_key ); ?>" id="<?php echo esc_attr( $field_key ); ?>" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $has_value ? __( 'Saved. Leave blank to keep it.', 'lds-ups-live-rates' ) : '' ); ?>" />
				<?php if ( defined( 'LDS_UPS_CLIENT_SECRET' ) ) : ?>
					<p class="description"><?php esc_html_e( 'LDS_UPS_CLIENT_SECRET is set in wp-config.php and is used instead.', 'lds-ups-live-rates' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	public function validate_password_field( $key, $value ) {
		$value = is_null( $value ) ? '' : trim( wp_unslash( $value ) );
		return '' === $value ? (string) $this->get_option( $key ) : $value;
	}

	/** wp-config.php constants win over saved settings, so the secret can live outside the database. */
	private function credential( $key, $constant ) {
		return defined( $constant ) ? trim( (string) constant( $constant ) ) : trim( (string) $this->get_option( $key ) );
	}

	private function api() {
		return new LDS_UPS_API( [
			'client_id'     => $this->credential( 'client_id', 'LDS_UPS_CLIENT_ID' ),
			'client_secret' => $this->credential( 'client_secret', 'LDS_UPS_CLIENT_SECRET' ),
			'account'       => trim( (string) $this->get_option( 'account' ) ),
			'sandbox'       => 'yes' === $this->get_option( 'sandbox' ),
			'debug'         => 'yes' === $this->get_option( 'debug' ),
		] );
	}

	private function origin() {
		$countries = WC()->countries;
		$state     = trim( (string) $this->get_option( 'origin_state' ) );
		if ( '' === $state ) {
			$state = $countries->get_base_state();
		}
		return [
			'address'  => trim( (string) $this->get_option( 'origin_address' ) ) ?: $countries->get_base_address(),
			'city'     => trim( (string) $this->get_option( 'origin_city' ) ) ?: $countries->get_base_city(),
			'state'    => strtoupper( $state ),
			'postcode' => trim( (string) $this->get_option( 'origin_postcode' ) ) ?: $countries->get_base_postcode(),
			'country'  => $countries->get_base_country() ?: 'US',
		];
	}

	/** Total package weight in pounds. Items without a weight count as zero. */
	private function package_lbs( array $package ) {
		$weight = 0.0;
		foreach ( $package['contents'] as $item ) {
			if ( empty( $item['data'] ) || ! $item['data']->needs_shipping() ) {
				continue;
			}
			$weight += (float) $item['data']->get_weight() * (int) $item['quantity'];
		}
		return (float) wc_get_weight( $weight, 'lbs' );
	}

	public function calculate_shipping( $package = [] ) {
		$dest = wp_parse_args( $package['destination'] ?? [], [ 'country' => '', 'state' => '', 'postcode' => '', 'city' => '', 'address' => '', 'address_2' => '' ] );

		// Domestic only for now.
		if ( 'US' !== $dest['country'] || '' === trim( $dest['postcode'] ) ) {
			return;
		}

		// First, so it is listed above the UPS services.
		$this->add_promo_rate( $package );

		$api = $this->api();
		if ( ! $api->has_credentials() ) {
			$api->log( 'UPS Live Rates has no credentials yet; no rates offered.', 'error' );
			return;
		}

		$lbs = $this->package_lbs( $package );
		if ( $lbs <= 0 ) {
			$api->log( 'Cart has no product weights; rating it as the 0.1 lb minimum. Add weights to products.', 'error' );
		}

		$enabled = array_map( 'strval', (array) $this->get_option( 'services', [] ) );

		$cache_key = 'lds_ups_rates_' . md5( wp_json_encode( [
			$dest['country'], $dest['state'], $dest['postcode'], $dest['city'], $dest['address'], $dest['address_2'],
			round( $lbs, 1 ), $this->instance_id,
			$this->get_option( 'pickup_type' ), $this->get_option( 'adult_signature' ), $this->get_option( 'detect_commercial' ),
			$this->get_option( 'sandbox' ), $this->origin(), LDS_UPS_VERSION,
		] ) );

		$rates = get_transient( $cache_key );
		if ( false === $rates ) {
			$residential = 'yes' === $this->get_option( 'detect_commercial' ) ? $api->is_residential( $dest ) : true;
			$rates       = $api->get_rates( $this->origin(), $dest, $lbs, [
				'pickup_type'     => $this->get_option( 'pickup_type' ),
				'adult_signature' => 'yes' === $this->get_option( 'adult_signature' ),
				'residential'     => $residential,
				'shipper_name'    => get_bloginfo( 'name' ),
			] );
			if ( $rates ) {
				set_transient( $cache_key, $rates, self::RATE_CACHE_MINUTES * MINUTE_IN_SECONDS );
			}
		}

		$handling = max( 0.0, (float) wc_format_decimal( (string) $this->get_option( 'handling', '' ) ) );

		$added = 0;
		foreach ( (array) $rates as $code => $cost ) {
			$code = (string) $code;
			if ( ! isset( self::SERVICES[ $code ] ) || ! in_array( $code, $enabled, true ) ) {
				continue;
			}
			$this->add_rate( [
				'id'        => $this->get_rate_id( $code ),
				'label'     => self::SERVICES[ $code ],
				'cost'      => round( (float) $cost + $handling, 2 ),
				'package'   => $package,
			] );
			$added++;
		}

		if ( 0 === $added ) {
			$fallback = $this->get_option( 'fallback' );
			if ( '' !== (string) $fallback ) {
				$this->add_rate( [
					'id'      => $this->get_rate_id( 'fallback' ),
					'label'   => $this->title,
					'cost'    => $fallback,
					'package' => $package,
				] );
			}
		}
	}
}
