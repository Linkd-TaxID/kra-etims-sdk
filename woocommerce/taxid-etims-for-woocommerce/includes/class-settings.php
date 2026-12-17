<?php
/**
 * Settings: WooCommerce > Settings > TaxID eTIMS.
 *
 * Secrets can live in wp-config.php instead of the database:
 *   define( 'TAXID_ETIMS_API_KEY', '...' );
 *   define( 'TAXID_ETIMS_WEBHOOK_SECRET', '...' );
 *
 * @package TaxID_Etims_For_WooCommerce
 */

declare(strict_types=1);

use TaxID\Etims\Client;

defined( 'ABSPATH' ) || exit;

final class TaxID_WC_Settings {

	public const OPTION = 'taxid_etims_settings';
	public const TAB    = 'taxid_etims';

	/** @return array<string, mixed> */
	public static function defaults(): array {
		return array(
			'enabled'              => 'no',
			'api_key'              => '',
			'base_url'             => Client::DEFAULT_BASE_URL,
			'supplier_pin'         => '',
			'branch_id'            => '00',
			'invoice_prefix'       => 'WC',
			'trigger_status'       => 'processing',
			'default_tax_band'     => 'B',
			'default_item_cls_cd'  => '',
			'shipping_tax_band'    => 'B',
			'shipping_item_cls_cd' => '',
			'default_payment_type' => '05',
			'payment_type_map'     => '',
			'collect_buyer_pin'    => 'yes',
			'webhook_secret'       => '',
			'webhook_require_v1'   => 'no',
		);
	}

	/** @return array<string, mixed> */
	public static function get(): array {
		$stored   = get_option( self::OPTION, array() );
		$settings = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		if ( defined( 'TAXID_ETIMS_API_KEY' ) && '' !== (string) TAXID_ETIMS_API_KEY ) {
			$settings['api_key'] = (string) TAXID_ETIMS_API_KEY;
		}
		if ( defined( 'TAXID_ETIMS_WEBHOOK_SECRET' ) && '' !== (string) TAXID_ETIMS_WEBHOOK_SECRET ) {
			$settings['webhook_secret'] = (string) TAXID_ETIMS_WEBHOOK_SECRET;
		}
		return $settings;
	}

	/**
	 * What still blocks fiscalisation, in words a merchant can act on.
	 *
	 * @param array<string, mixed> $settings
	 * @return list<string>
	 */
	public static function problems( array $settings ): array {
		$problems = array();
		if ( 'yes' !== $settings['enabled'] ) {
			$problems[] = __( 'eTIMS fiscalisation is turned off.', 'taxid-etims-for-woocommerce' );
		}
		if ( '' === trim( (string) $settings['api_key'] ) ) {
			$problems[] = __( 'The TaxID API key is missing.', 'taxid-etims-for-woocommerce' );
		}
		if ( 1 !== preg_match( '/^[A-Z]\d{9}[A-Z]$/', (string) $settings['supplier_pin'] ) ) {
			$problems[] = __( 'Your business KRA PIN is missing or not valid.', 'taxid-etims-for-woocommerce' );
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9._:\/-]{1,40}$/', (string) $settings['invoice_prefix'] ) ) {
			$problems[] = __( 'The invoice prefix may use only letters, digits and . _ : / -', 'taxid-etims-for-woocommerce' );
		}
		return $problems;
	}

	public static function client( array $settings ): Client {
		return new Client(
			array(
				'apiKey'    => (string) $settings['api_key'],
				'baseUrl'   => (string) $settings['base_url'],
				'timeout'   => 30.0,
				'transport' => new TaxID_WC_WP_Transport(),
				'userAgent' => 'taxid-etims-for-woocommerce/' . TAXID_ETIMS_WC_VERSION . ' taxid-etims-php/' . Client::VERSION,
			)
		);
	}

	public static function register(): void {
		add_filter( 'woocommerce_settings_tabs_array', array( self::class, 'add_tab' ), 60 );
		add_action( 'woocommerce_settings_tabs_' . self::TAB, array( self::class, 'render' ) );
		add_action( 'woocommerce_update_options_' . self::TAB, array( self::class, 'save' ) );
		add_action( 'admin_post_taxid_etims_check_connection', array( self::class, 'check_connection' ) );
	}

	/** @param array<string, string> $tabs */
	public static function add_tab( array $tabs ): array {
		$tabs[ self::TAB ] = __( 'TaxID eTIMS', 'taxid-etims-for-woocommerce' );
		return $tabs;
	}

	/** @return list<array<string, mixed>> */
	private static function fields(): array {
		$bands = array(
			'A' => __( 'A: Exempt (0%)', 'taxid-etims-for-woocommerce' ),
			'B' => __( 'B: Standard VAT (16%)', 'taxid-etims-for-woocommerce' ),
			'C' => __( 'C: Zero-rated (0%)', 'taxid-etims-for-woocommerce' ),
			'D' => __( 'D: Non-VAT (0%)', 'taxid-etims-for-woocommerce' ),
			'E' => __( 'E: Special rate (8%)', 'taxid-etims-for-woocommerce' ),
		);
		$key_in_config    = defined( 'TAXID_ETIMS_API_KEY' ) && '' !== (string) TAXID_ETIMS_API_KEY;
		$secret_in_config = defined( 'TAXID_ETIMS_WEBHOOK_SECRET' ) && '' !== (string) TAXID_ETIMS_WEBHOOK_SECRET;
		$o                = self::OPTION;
		$fields           = array(
			array(
				'title' => __( 'TaxID eTIMS', 'taxid-etims-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => __( 'Send each paid order to KRA eTIMS through TaxID and keep the signed receipt on the order.', 'taxid-etims-for-woocommerce' ),
				'id'    => 'taxid_etims_main',
			),
			array(
				'title'   => __( 'Fiscalise orders', 'taxid-etims-for-woocommerce' ),
				'type'    => 'checkbox',
				'id'      => "{$o}[enabled]",
				'default' => 'no',
				'desc'    => __( 'Send orders to KRA eTIMS', 'taxid-etims-for-woocommerce' ),
			),
		);
		if ( ! $key_in_config ) {
			$fields[] = array(
				'title'    => __( 'API key', 'taxid-etims-for-woocommerce' ),
				'type'     => 'password',
				'id'       => "{$o}[api_key]",
				'desc_tip' => __( 'The branch API key from your TaxID workspace. You can define TAXID_ETIMS_API_KEY in wp-config.php instead.', 'taxid-etims-for-woocommerce' ),
			);
		}
		array_push(
			$fields,
			array(
				'title'    => __( 'API address', 'taxid-etims-for-woocommerce' ),
				'type'     => 'url',
				'id'       => "{$o}[base_url]",
				'default'  => Client::DEFAULT_BASE_URL,
				'desc_tip' => __( 'Your TaxID workspace API origin. Sandbox and production keys only work with their own environment.', 'taxid-etims-for-woocommerce' ),
			),
			array(
				'title'             => __( 'Business KRA PIN', 'taxid-etims-for-woocommerce' ),
				'type'              => 'text',
				'id'                => "{$o}[supplier_pin]",
				'placeholder'       => 'P051234567A',
				'custom_attributes' => array( 'pattern' => '[A-Z][0-9]{9}[A-Z]' ),
				'desc_tip'          => __( 'Must be the PIN of the branch your API key belongs to.', 'taxid-etims-for-woocommerce' ),
			),
			array(
				'title'   => __( 'Branch ID', 'taxid-etims-for-woocommerce' ),
				'type'    => 'text',
				'id'      => "{$o}[branch_id]",
				'default' => '00',
			),
			array(
				'title'    => __( 'Invoice prefix', 'taxid-etims-for-woocommerce' ),
				'type'     => 'text',
				'id'       => "{$o}[invoice_prefix]",
				'default'  => 'WC',
				'desc_tip' => __( 'Receipts are referenced as PREFIX-ORDERID. Give each store a different prefix if several share one TaxID branch.', 'taxid-etims-for-woocommerce' ),
			),
			array(
				'title'   => __( 'Fiscalise when the order becomes', 'taxid-etims-for-woocommerce' ),
				'type'    => 'select',
				'id'      => "{$o}[trigger_status]",
				'default' => 'processing',
				'options' => array(
					'processing' => __( 'Processing (paid)', 'taxid-etims-for-woocommerce' ),
					'completed'  => __( 'Completed', 'taxid-etims-for-woocommerce' ),
				),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'taxid_etims_main',
			),
			array(
				'title' => __( 'Tax bands and item codes', 'taxid-etims-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => __( 'Each product can set its own band and KRA item classification code on its General tab. These defaults apply to the rest. A classification code is required on every line when an order mixes bands or has discounts.', 'taxid-etims-for-woocommerce' ),
				'id'    => 'taxid_etims_tax',
			),
			array(
				'title'   => __( 'Default tax band', 'taxid-etims-for-woocommerce' ),
				'type'    => 'select',
				'id'      => "{$o}[default_tax_band]",
				'default' => 'B',
				'options' => $bands,
			),
			array(
				'title'       => __( 'Default item classification code', 'taxid-etims-for-woocommerce' ),
				'type'        => 'text',
				'id'          => "{$o}[default_item_cls_cd]",
				'placeholder' => '8 to 10 digits',
			),
			array(
				'title'   => __( 'Shipping tax band', 'taxid-etims-for-woocommerce' ),
				'type'    => 'select',
				'id'      => "{$o}[shipping_tax_band]",
				'default' => 'B',
				'options' => $bands,
			),
			array(
				'title'       => __( 'Shipping item classification code', 'taxid-etims-for-woocommerce' ),
				'type'        => 'text',
				'id'          => "{$o}[shipping_item_cls_cd]",
				'placeholder' => '8 to 10 digits',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'taxid_etims_tax',
			),
			array(
				'title' => __( 'Payments and customers', 'taxid-etims-for-woocommerce' ),
				'type'  => 'title',
				'id'    => 'taxid_etims_payments',
			),
			array(
				'title'   => __( 'Default payment type', 'taxid-etims-for-woocommerce' ),
				'type'    => 'select',
				'id'      => "{$o}[default_payment_type]",
				'default' => '05',
				'options' => array(
					'01' => __( '01: Cash', 'taxid-etims-for-woocommerce' ),
					'02' => __( '02: Credit', 'taxid-etims-for-woocommerce' ),
					'03' => __( '03: Cash and credit', 'taxid-etims-for-woocommerce' ),
					'04' => __( '04: Bank cheque', 'taxid-etims-for-woocommerce' ),
					'05' => __( '05: Debit or credit card', 'taxid-etims-for-woocommerce' ),
					'06' => __( '06: Mobile money', 'taxid-etims-for-woocommerce' ),
					'07' => __( '07: Other', 'taxid-etims-for-woocommerce' ),
				),
			),
			array(
				'title'       => __( 'Payment type per gateway', 'taxid-etims-for-woocommerce' ),
				'type'        => 'textarea',
				'id'          => "{$o}[payment_type_map]",
				'placeholder' => "bacs=07\nstripe=05",
				'desc'        => __( 'One gateway ID and code per line. Cash on delivery, cheque and gateways with "mpesa" in their ID are mapped automatically.', 'taxid-etims-for-woocommerce' ),
			),
			array(
				'title'   => __( 'Ask for a buyer KRA PIN', 'taxid-etims-for-woocommerce' ),
				'type'    => 'checkbox',
				'id'      => "{$o}[collect_buyer_pin]",
				'default' => 'yes',
				'desc'    => __( 'Show an optional KRA PIN field at checkout so business buyers get a receipt in their name.', 'taxid-etims-for-woocommerce' ),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'taxid_etims_payments',
			),
			array(
				'title' => __( 'Receipt updates (webhooks)', 'taxid-etims-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => sprintf(
					/* translators: %s: webhook URL */
					__( 'Optional but recommended. Register %s as your TaxID webhook URL so delayed receipts update orders straight away. Without it, the plugin checks pending receipts on a schedule.', 'taxid-etims-for-woocommerce' ),
					'<code>' . esc_html( rest_url( 'taxid-etims/v1/webhook' ) ) . '</code>'
				),
				'id'    => 'taxid_etims_webhooks',
			),
		);
		if ( ! $secret_in_config ) {
			$fields[] = array(
				'title'    => __( 'Signing secret', 'taxid-etims-for-woocommerce' ),
				'type'     => 'password',
				'id'       => "{$o}[webhook_secret]",
				'desc_tip' => __( 'The Base64 secret TaxID showed when you issued it. You can define TAXID_ETIMS_WEBHOOK_SECRET in wp-config.php instead.', 'taxid-etims-for-woocommerce' ),
			);
		}
		array_push(
			$fields,
			array(
				'title'   => __( 'Require v1 signatures', 'taxid-etims-for-woocommerce' ),
				'type'    => 'checkbox',
				'id'      => "{$o}[webhook_require_v1]",
				'default' => 'no',
				'desc'    => __( 'Refuse deliveries without a timestamped v1 signature. Turn on once v1 is enabled for your workspace.', 'taxid-etims-for-woocommerce' ),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'taxid_etims_webhooks',
			)
		);
		return $fields;
	}

	public static function render(): void {
		$settings = self::get();
		$problems = self::problems( $settings );
		if ( array() !== $problems && 'yes' === $settings['enabled'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( implode( ' ', $problems ) ) . '</p></div>';
		}
		$check = get_transient( 'taxid_etims_connection_check' );
		if ( is_array( $check ) ) {
			$class = $check['ok'] ? 'notice-success' : 'notice-error';
			echo '<div class="notice ' . esc_attr( $class ) . ' inline"><p>' . esc_html( (string) $check['message'] ) . '</p></div>';
		}
		woocommerce_admin_fields( self::fields() );
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=taxid_etims_check_connection' ), 'taxid_etims_check_connection' );
		echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Check connection to TaxID', 'taxid-etims-for-woocommerce' ) . '</a></p>';
	}

	public static function save(): void {
		woocommerce_update_options( self::fields() );
		$settings = get_option( self::OPTION, array() );
		if ( is_array( $settings ) ) {
			foreach ( array( 'supplier_pin' ) as $key ) {
				if ( isset( $settings[ $key ] ) ) {
					$settings[ $key ] = strtoupper( trim( (string) $settings[ $key ] ) );
				}
			}
			foreach ( array( 'default_item_cls_cd', 'shipping_item_cls_cd', 'invoice_prefix', 'branch_id', 'base_url' ) as $key ) {
				if ( isset( $settings[ $key ] ) ) {
					$settings[ $key ] = trim( (string) $settings[ $key ] );
				}
			}
			update_option( self::OPTION, $settings );
		}
	}

	/** Calls GET /v2/etims/device/health and reports in plain words. */
	public static function check_connection(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'taxid-etims-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'taxid_etims_check_connection' );
		$settings = self::get();
		try {
			$health = self::client( $settings )->deviceHealth();
			$result = array(
				'ok'      => true,
				/* translators: %s: device status such as AVAILABLE */
				'message' => sprintf( __( 'Connected. The branch control unit reports %s.', 'taxid-etims-for-woocommerce' ), (string) ( $health['status'] ?? 'OK' ) ),
			);
		} catch ( Throwable $e ) {
			$result = array(
				'ok'      => false,
				/* translators: %s: error message */
				'message' => sprintf( __( 'TaxID could not be reached or refused the key: %s', 'taxid-etims-for-woocommerce' ), $e->getMessage() ),
			);
		}
		set_transient( 'taxid_etims_connection_check', $result, 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=' . self::TAB ) );
		exit;
	}
}
