<?php
/**
 * Minimal WordPress and WooCommerce stand-ins, so the plugin's own logic runs
 * without a WordPress install. The SDK and the plugin classes are the real
 * ones; only wp_remote_request() is answered by the test's handler.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'TAXID_ETIMS_WC_VERSION', '0.1.0-test' );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'MINUTE_IN_SECONDS', 60 );

require __DIR__ . '/../../php/autoload.php';

final class WPStub {
	/** @var array<string, mixed> */
	public static array $options = array();
	/** @var list<array{hook: string, args: array, delay: int}> */
	public static array $scheduled = array();
	/** @var array<int, object> */
	public static array $orders = array();
	/** @var array<int, WC_Product> */
	public static array $products = array();
	/** @var list<array{method: string, url: string, headers: array, body: ?string}> */
	public static array $requests = array();
	/** @var callable|null */
	public static $http = null;

	public static function reset(): void {
		self::$options   = array();
		self::$scheduled = array();
		self::$orders    = array();
		self::$products  = array();
		self::$requests  = array();
		self::$http      = null;
	}

	/** Run and clear the scheduled actions, as Action Scheduler would. */
	public static function run_scheduled( int $max = 20 ): void {
		for ( $i = 0; $i < $max && array() !== self::$scheduled; $i++ ) {
			$next = array_shift( self::$scheduled );
			do_action( $next['hook'], ...$next['args'] );
		}
	}
}

// ---- hooks -----------------------------------------------------------------------
$GLOBALS['wp_stub_actions'] = array();
function add_action( string $hook, callable $cb, int $priority = 10, int $args = 1 ): void {
	$GLOBALS['wp_stub_actions'][ $hook ][] = $cb;
}
function add_filter( string $hook, callable $cb, int $priority = 10, int $args = 1 ): void {
	add_action( $hook, $cb );
}
function do_action( string $hook, ...$args ): void {
	foreach ( $GLOBALS['wp_stub_actions'][ $hook ] ?? array() as $cb ) {
		$cb( ...$args );
	}
}

// ---- i18n and escaping ---------------------------------------------------------------
function __( string $text, string $domain = '' ): string {
	return $text;
}
function _n( string $one, string $many, int $n, string $domain = '' ): string {
	return 1 === $n ? $one : $many;
}
function esc_html( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_attr( $text ): string {
	return esc_html( $text );
}
function esc_html__( string $text, string $domain = '' ): string {
	return esc_html( $text );
}
function wp_json_encode( $data ) {
	return json_encode( $data );
}
function home_url(): string {
	return 'https://shop.example.test';
}
function rest_url( string $path = '' ): string {
	return 'https://shop.example.test/wp-json/' . $path;
}

// ---- options -------------------------------------------------------------------------
function get_option( string $name, $default = false ) {
	return WPStub::$options[ $name ] ?? $default;
}
function add_option( string $name, $value = '', $deprecated = '', $autoload = null ): bool {
	if ( array_key_exists( $name, WPStub::$options ) ) {
		return false;
	}
	WPStub::$options[ $name ] = $value;
	return true;
}
function update_option( string $name, $value, $autoload = null ): bool {
	WPStub::$options[ $name ] = $value;
	return true;
}
function delete_option( string $name ): bool {
	unset( WPStub::$options[ $name ] );
	return true;
}
function wp_schedule_single_event( int $ts, string $hook, array $args = array() ): bool {
	return true;
}

// ---- Action Scheduler -------------------------------------------------------------------
function as_has_scheduled_action( string $hook, array $args = array(), string $group = '' ): bool {
	foreach ( WPStub::$scheduled as $s ) {
		if ( $s['hook'] === $hook && $s['args'] === $args ) {
			return true;
		}
	}
	return false;
}
function as_enqueue_async_action( string $hook, array $args = array(), string $group = '' ): int {
	WPStub::$scheduled[] = array( 'hook' => $hook, 'args' => $args, 'delay' => 0 );
	return 1;
}
function as_schedule_single_action( int $ts, string $hook, array $args = array(), string $group = '' ): int {
	WPStub::$scheduled[] = array( 'hook' => $hook, 'args' => $args, 'delay' => $ts - time() );
	return 1;
}

// ---- HTTP ---------------------------------------------------------------------------------
final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {
	}
	public function get_error_message(): string {
		return $this->message;
	}
	public function add( string $code, string $message ): void {
		$this->message = $message;
	}
}
function is_wp_error( $thing ): bool {
	return $thing instanceof WP_Error;
}
function wp_remote_request( string $url, array $args ) {
	$request              = array( 'method' => $args['method'], 'url' => $url, 'headers' => $args['headers'], 'body' => $args['body'] ?? null );
	WPStub::$requests[]   = $request;
	return ( WPStub::$http )( $request );
}
function wp_remote_retrieve_headers( $r ): array {
	return $r['headers'];
}
function wp_remote_retrieve_response_code( $r ): int {
	return $r['status'];
}
function wp_remote_retrieve_body( $r ): string {
	return $r['body'];
}
/** A canned HTTP reply in wp_remote_request's shape. */
function wp_stub_reply( int $status, $body, array $headers = array() ): array {
	return array( 'status' => $status, 'headers' => $headers, 'body' => is_string( $body ) ? $body : json_encode( $body ) );
}

// ---- WooCommerce objects ---------------------------------------------------------------------
class WC_Data_Stub {
	/** @var array<string, mixed> */
	public array $meta = array();
	/** @var list<string> */
	public array $notes = array();
	public int $saves   = 0;
	public function get_meta( string $key, bool $single = true ) {
		return $this->meta[ $key ] ?? '';
	}
	public function update_meta_data( string $key, $value ): void {
		$this->meta[ $key ] = $value;
	}
	public function delete_meta_data( string $key ): void {
		unset( $this->meta[ $key ] );
	}
	public function save(): int {
		$this->saves++;
		return 1;
	}
}

class WC_Product extends WC_Data_Stub {
	public function __construct( private int $id, private string $sku = '', private int $parent = 0 ) {
		WPStub::$products[ $id ] = $this;
	}
	public function get_id(): int {
		return $this->id;
	}
	public function get_sku(): string {
		return $this->sku;
	}
	public function get_parent_id(): int {
		return $this->parent;
	}
}
function wc_get_product( int $id ) {
	return WPStub::$products[ $id ] ?? false;
}

class WC_Order_Item_Stub extends WC_Data_Stub {
	/** @param array<string, mixed> $d */
	public function __construct( public array $d ) {
		$this->meta = $d['meta'] ?? array();
	}
	public function get_name(): string {
		return $this->d['name'];
	}
	public function get_type(): string {
		return $this->d['type'] ?? 'line_item';
	}
	public function get_quantity() {
		return $this->d['qty'] ?? 1;
	}
	public function get_subtotal() {
		return $this->d['subtotal'] ?? $this->d['total'];
	}
	public function get_subtotal_tax() {
		return $this->d['subtotal_tax'] ?? $this->d['total_tax'] ?? '0';
	}
	public function get_total() {
		return $this->d['total'];
	}
	public function get_total_tax() {
		return $this->d['total_tax'] ?? '0';
	}
	public function get_product() {
		return $this->d['product'] ?? false;
	}
}

class WC_Order extends WC_Data_Stub {
	/** @var array<string, array<int, WC_Order_Item_Stub>> */
	public array $items = array( 'line_item' => array(), 'shipping' => array(), 'fee' => array() );
	public string $status = 'processing';
	public string $total;
	public string $refunded = '0';
	public string $gateway  = 'cod';
	public array $billing   = array( 'company' => '', 'first' => 'Wanjiku', 'last' => 'Kamau' );
	public ?DateTimeImmutable $paid;
	public function __construct( public int $id, string $total ) {
		$this->total             = $total;
		$this->paid              = new DateTimeImmutable( '2026-12-07T11:55:00Z' );
		WPStub::$orders[ $id ] = $this;
	}
	public function add( string $type, int $item_id, array $data ): WC_Order_Item_Stub {
		$data['type']                    = $type;
		return $this->items[ $type ][ $item_id ] = new WC_Order_Item_Stub( $data );
	}
	public function get_id(): int {
		return $this->id;
	}
	public function get_items( $types = 'line_item' ): array {
		$out = array();
		foreach ( (array) $types as $t ) {
			$out += $this->items[ $t ] ?? array();
		}
		return $out;
	}
	public function get_total() {
		return $this->total;
	}
	public function get_total_refunded() {
		return $this->refunded;
	}
	public function get_status(): string {
		return $this->status;
	}
	public function get_payment_method(): string {
		return $this->gateway;
	}
	public function get_billing_company(): string {
		return $this->billing['company'];
	}
	public function get_billing_first_name(): string {
		return $this->billing['first'];
	}
	public function get_billing_last_name(): string {
		return $this->billing['last'];
	}
	public function get_date_paid() {
		return $this->paid;
	}
	public function get_date_created() {
		return $this->paid;
	}
	public function add_order_note( string $note ): int {
		$this->notes[] = $note;
		return count( $this->notes );
	}
}

class WC_Order_Refund extends WC_Data_Stub {
	/** @var array<int, WC_Order_Item_Stub> */
	public array $items = array();
	public function __construct( public int $id, public int $parent, public string $amount, public string $reason = '' ) {
		WPStub::$orders[ $id ] = $this;
	}
	public function get_id(): int {
		return $this->id;
	}
	public function get_parent_id(): int {
		return $this->parent;
	}
	public function get_amount() {
		return $this->amount;
	}
	public function get_reason(): string {
		return $this->reason;
	}
	public function get_items( $types = 'line_item' ): array {
		return array_filter( $this->items, static fn ( $i ) => in_array( $i->get_type(), (array) $types, true ) );
	}
}

function wc_get_order( $id ) {
	return WPStub::$orders[ (int) $id ] ?? false;
}
function wc_get_orders( array $args ): array {
	$ids = array();
	foreach ( WPStub::$orders as $id => $o ) {
		$is_refund = $o instanceof WC_Order_Refund;
		if ( ( 'shop_order_refund' === ( $args['type'] ?? 'shop_order' ) ) !== $is_refund ) {
			continue;
		}
		if ( isset( $args['meta_key'] ) && (string) $o->get_meta( $args['meta_key'] ) !== (string) $args['meta_value'] ) {
			continue;
		}
		$ids[] = $id;
	}
	return array_slice( $ids, 0, $args['limit'] ?? 10 );
}

// ---- REST ------------------------------------------------------------------------------------
final class WP_REST_Request {
	/** @param array<string, list<string>> $headers lower-case, underscores, as WordPress stores them */
	public function __construct( private string $body, private array $headers ) {
	}
	public function get_body(): string {
		return $this->body;
	}
	public function get_headers(): array {
		return $this->headers;
	}
}
final class WP_REST_Response {
	public function __construct( public $data = null, public int $status = 200 ) {
	}
}

foreach ( array( 'settings', 'wp-transport', 'order-mapper', 'fiscaliser', 'webhook' ) as $part ) {
	require __DIR__ . "/../taxid-etims-for-woocommerce/includes/class-{$part}.php";
}
TaxID_WC_Fiscaliser::register();

/** Plugin settings for tests; synthetic PIN from the repository allowlist. */
function wp_stub_settings( array $overrides = array() ): void {
	WPStub::$options[ TaxID_WC_Settings::OPTION ] = $overrides + array(
		'enabled'             => 'yes',
		'api_key'             => 'synthetic-test-key',
		'base_url'            => 'https://sandbox.example.test',
		'supplier_pin'        => 'P051234567A',
		'default_item_cls_cd' => '10101601',
		'shipping_item_cls_cd' => '78102200',
		'webhook_secret'      => base64_encode( str_repeat( "\x07", 32 ) ),
	);
}
