<?php

namespace Paygent\Tests\Integration;

/**
 * Payment notices that do not come from an IP address of Paygent.
 *
 * Stores behind a CDN or a load balancer get every notice this way, and anyone
 * else can send one, too. Such a notice only starts an inquiry: what happens to
 * the order depends on the answer of Paygent, never on the notice.
 */
class NoticeVerificationTest extends TestCase {

	private const PREFIX     = 'wcpg';
	private const PAYGENT_IP = '27.110.52.4';
	private const OTHER_IP   = '203.0.113.9';

	/**
	 * Gateway ID => file, class, payment type, application.
	 */
	private const GATEWAYS = array(
		'paygent_atm'        => array( 'atm', 'WC_Gateway_Paygent_ATM', 1, '' ),
		'paygent_cc'         => array( 'cc', 'WC_Gateway_Paygent_CC', 2, '' ),
		'paygent_mccc'       => array( 'mccc', 'WC_Gateway_Paygent_MCCC', 2, '' ),
		'paygent_cs'         => array( 'cs', 'WC_Gateway_Paygent_CS', 3, '' ),
		'paygent_bn'         => array( 'bn', 'WC_Gateway_Paygent_BN', 5, '060' ),
		'paygent_mb'         => array( 'mb', 'WC_Gateway_Paygent_MB', 6, '100' ),
		'paygent_rakutenpay' => array( 'rakuten-pay', 'WC_Gateway_Paygent_Rakuten_Pay', 17, '270' ),
		'paygent_paidy'      => array( 'paidy', 'WC_Gateway_Paygent_Paidy', 22, '' ),
		'paygent_paypay'     => array( 'paypay', 'WC_Gateway_Paygent_PayPay', 26, '420' ),
	);

	/** @var Fake_Paygent */
	private $paygent;

	/** @var \WC_Order[] */
	private $orders = array();

	/** @var \WC_Product[] */
	private $products = array();

	/** @var array */
	private $registered_gateways;

	/** @var \WP_Hook|null Callbacks of gateways that other tests created. */
	private $completed_hook;

	/** @var array */
	private $server;

	public function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/subscriptions-stubs.php';
		require_once __DIR__ . '/fake-paygent.php';
		$this->server              = $_SERVER;
		$this->paygent             = new Fake_Paygent();
		$this->registered_gateways = WC()->payment_gateways()->payment_gateways;
		$this->completed_hook      = $GLOBALS['wp_filter']['woocommerce_order_status_completed'] ?? null;
		unset( $GLOBALS['wp_filter']['woocommerce_order_status_completed'] );
		delete_transient( 'paygent_notice_line' );
		delete_transient( 'paygent_notice_pause' );

		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tearDown(): void {
		$_SERVER = $this->server;
		remove_all_filters( 'paygent_allow_x_forwarded_for_ip_check' );
		remove_all_filters( 'pre_option_woocommerce_paygent_cc_settings' );
		WC()->payment_gateways()->payment_gateways = $this->registered_gateways;
		unset( $GLOBALS['wp_filter']['woocommerce_order_status_completed'] );
		if ( $this->completed_hook ) {
			$GLOBALS['wp_filter']['woocommerce_order_status_completed'] = $this->completed_hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		foreach ( $this->scheduled() as $action ) {
			as_unschedule_all_actions( $action->get_hook(), $action->get_args() );
		}
		delete_transient( 'paygent_notice_line' );
		delete_transient( 'paygent_notice_pause' );
		foreach ( $this->orders as $order ) {
			$this->delete_test_order( $order );
		}
		foreach ( $this->products as $product ) {
			$product->delete( true );
		}
		parent::tearDown();
	}

	// ---------------------------------------------------------------------
	// Fixtures
	// ---------------------------------------------------------------------

	private function gateway( string $id ) {
		list( $file, $class ) = self::GATEWAYS[ $id ];
		if ( ! class_exists( '\\' . $class ) ) {
			require_once dirname( __DIR__, 2 ) . '/includes/gateways/paygent/class-wc-gateway-paygent-' . $file . '.php';
		}
		$class                    = '\\' . $class;
		$gateway                  = new $class();
		$gateway->paygent_request = $this->paygent;
		if ( property_exists( $gateway, 'update_status' ) ) {
			$gateway->update_status = 'no';
		}
		WC()->payment_gateways()->payment_gateways = array( $gateway );
		return $gateway;
	}

	private function trading_id( \WC_Order $order ): string {
		return 'paygent_paidy' === $order->get_payment_method() ? (string) $order->get_id() : self::PREFIX . $order->get_id();
	}

	/**
	 * An order whose customer applied for payment 5001, the way the gateways leave it.
	 */
	private function order( string $id, string $status_at_paygent, string $status = '', bool $is_virtual = false ): \WC_Order {
		$this->gateway( $id );
		$product = new \WC_Product_Simple();
		$product->set_name( 'Notice test product' );
		$product->set_regular_price( '1000' );
		$product->set_virtual( $is_virtual );
		$product->set_downloadable( $is_virtual );
		$product->save();
		$this->products[] = $product;

		$order = $this->create_test_order( $id, 1000 );
		$order->add_product( $product );
		$this->orders[] = $order;

		$kind = self::GATEWAYS[ $id ][3];
		if ( '' !== $kind ) {
			$order->update_meta_data( '_paygent_order_id', $this->trading_id( $order ) );
			// Bank Net assigns the payment ID later, when the customer selects a bank.
			\WC_Paygent_Payment_Verifier::record_application( $order, $kind, $this->trading_id( $order ), 1000, 'paygent_bn' === $id ? array() : array( 'payment_id' => '5001' ) );
		}
		if ( in_array( $id, array( 'paygent_cs', 'paygent_atm', 'paygent_paypay', 'paygent_rakutenpay' ), true ) ) {
			$order->set_transaction_id( '5001' );
		}
		if ( in_array( $id, array( 'paygent_cs', 'paygent_atm' ), true ) ) {
			$status = '' === $status ? 'on-hold' : $status;
		}
		if ( '' !== $status ) {
			$order->set_status( $status );
		}
		$order->save();
		$this->pay( $order, '5001', $status_at_paygent );
		return wc_get_order( $order->get_id() );
	}

	/**
	 * An order that was paid with payment 5001.
	 */
	private function paid_order( string $id, string $status_at_paygent, string $status = 'processing' ): \WC_Order {
		$order = $this->order( $id, $status_at_paygent );
		if ( 'paygent_paidy' === $id ) {
			$order->set_transaction_id( 'pay_real' );
			\WC_Paygent_Payment_Verifier::set_confirmed_payment_id( $order, '5001' );
		} else {
			$order->set_transaction_id( '5001' );
		}
		$order->set_date_paid( time() );
		$order->set_status( $status );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Add or change a payment at Paygent.
	 */
	private function pay( \WC_Order $order, string $payment_id, string $status, array $changes = array() ): void {
		$this->paygent->payments[ $payment_id ] = array_merge(
			array(
				'payment_id'       => $payment_id,
				'trading_id'       => $this->trading_id( $order ),
				'payment_type'     => sprintf( '%02d', self::GATEWAYS[ $order->get_payment_method() ][2] ),
				'payment_status'   => $status,
				'payment_amount'   => '1000',
				'paidy_payment_id' => 'pay_real',
			),
			$changes
		);
	}

	/**
	 * Send a notice to the endpoint. The values default to payment 5001.
	 */
	private function notify( \WC_Order $order, array $notice = array(), array $server = array() ): \WC_Order {
		// As if the notices were some time apart.
		delete_transient( 'paygent_notice_' . $order->get_id() );
		$this->assertSame( 'result=0', $this->post( $this->body( $order, $notice ), $server ) );
		return wc_get_order( $order->get_id() );
	}

	private function body( \WC_Order $order, array $notice = array() ): string {
		return http_build_query(
			array_merge(
				array(
					'payment_notice_id' => '1',
					'payment_id'        => '5001',
					'trading_id'        => $this->trading_id( $order ),
					'payment_type'      => sprintf( '%02d', self::GATEWAYS[ $order->get_payment_method() ][2] ),
					'payment_status'    => '40',
					'payment_amount'    => '1000',
				),
				$notice
			)
		);
	}

	private function post( string $body, array $server = array() ): string {
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'] );
		$_SERVER = array_merge( $_SERVER, array( 'REMOTE_ADDR' => self::OTHER_IP ), $server );
		$request = new \WP_REST_Request( 'POST', '/paygent/v1/check' );
		$request->set_header( 'content-type', 'application/x-www-form-urlencoded' );
		$request->set_body( $body );
		ob_start();
		$response = rest_get_server()->dispatch( $request );
		$output   = (string) ob_get_clean();
		$this->assertSame( 200, $response->get_status() );
		return $output;
	}

	private function notes( \WC_Order $order ): array {
		return array_column( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
	}

	/**
	 * Pending checks of the orders of this test.
	 */
	private function scheduled(): array {
		$order_ids = array_map(
			static function ( $order ) {
				return $order->get_id();
			},
			$this->orders
		);
		$actions   = as_get_scheduled_actions(
			array(
				'hook'     => 'wc_paygent_check_notice',
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			)
		);
		return array_filter(
			$actions,
			static function ( $action ) use ( $order_ids ) {
				return in_array( $action->get_args()[0], $order_ids, true );
			}
		);
	}

	private function order_limit_reached( \WC_Order $order ): void {
		set_transient(
			'paygent_notice_' . $order->get_id(),
			array(
				'inquired_at' => time(),
				'waiting'     => array(),
			),
			60
		);
	}

	/**
	 * As if this many inquiries about unknown payments were waiting for their turn.
	 */
	private function store_limit_reached( int $count ): void {
		// The line gets shorter with every second, so the exact numbers only hold
		// when the second does not change before the notice arrives.
		$elapsed = fmod( microtime( true ), 1 );
		if ( $elapsed > 0.5 ) {
			usleep( (int) ( ( 1.01 - $elapsed ) * 1000000 ) );
		}
		set_transient( 'paygent_notice_line', time() + $count, $count + 60 );
	}

	/**
	 * Seconds until each pending check, the soonest first.
	 */
	private function delays(): array {
		$delays = array();
		foreach ( $this->scheduled() as $action ) {
			$delays[] = $action->get_schedule()->get_date()->getTimestamp() - time();
		}
		sort( $delays );
		return $delays;
	}

	/**
	 * Run the pending checks without waiting for their time.
	 */
	private function run_scheduled(): void {
		foreach ( array_keys( $this->scheduled() ) as $action_id ) {
			\ActionScheduler::runner()->process_action( $action_id );
		}
	}

	// ---------------------------------------------------------------------
	// Notices that Paygent does not confirm
	// ---------------------------------------------------------------------

	public static function unconfirmed_notices(): array {
		$sets = array();
		foreach ( array_keys( self::GATEWAYS ) as $id ) {
			foreach ( array( '20', '40', '43', '12', '32', '33', '60' ) as $status ) {
				$sets[ $id . ' ' . $status ] = array( $id, $status );
			}
		}
		return $sets;
	}

	/** @dataProvider unconfirmed_notices */
	public function test_notice_about_an_open_application_leaves_the_order( string $id, string $claimed ): void {
		$order  = $this->order( $id, '10' );
		$status = $order->get_status();
		$notes  = $this->notes( $order );

		$after = $this->notify( $order, array( 'payment_status' => $claimed ) );

		$this->assertSame( $status, $after->get_status() );
		$this->assertNull( $after->get_date_paid() );
		$this->assertSame( array(), preg_grep( '/changed the status/', array_diff( $this->notes( $after ), $notes ) ) );
	}

	public static function forged_senders(): array {
		return array(
			'X-Forwarded-For'             => array( array( 'HTTP_X_FORWARDED_FOR' => self::PAYGENT_IP ), false ),
			'X-Forwarded-For with filter' => array( array( 'HTTP_X_FORWARDED_FOR' => '198.51.100.1, ' . self::PAYGENT_IP ), true ),
			'X-Real-IP, no address'       => array(
				array(
					'HTTP_X_REAL_IP' => self::PAYGENT_IP,
					'REMOTE_ADDR'    => '',
				),
				true,
			),
		);
	}

	/** @dataProvider forged_senders */
	public function test_header_with_the_address_of_paygent_is_not_trusted( array $server, bool $filter ): void {
		if ( $filter ) {
			add_filter( 'paygent_allow_x_forwarded_for_ip_check', '__return_true' );
		}
		$unpaid = $this->order( 'paygent_cs', '10' );
		$this->assertSame( 'on-hold', $this->notify( $unpaid, array( 'payment_status' => '40' ), $server )->get_status() );

		$paid = $this->paid_order( 'paygent_cc', '20' );
		$this->assertSame( 'processing', $this->notify( $paid, array( 'payment_status' => '32' ), $server )->get_status() );
	}

	public function test_order_paid_with_another_gateway_is_left_alone(): void {
		$order = $this->order( 'paygent_cs', '40' );
		$order->set_payment_method( 'bacs' );
		// Even when the other gateway uses the same transaction ID.
		$order->set_transaction_id( '5001' );
		$order->save();
		WC()->payment_gateways()->payment_gateways[] = new \WC_Gateway_BACS();

		$request = array(
			'payment_id'     => '5001',
			'trading_id'     => self::PREFIX . $order->get_id(),
			'payment_type'   => '03',
			'payment_status' => '40',
		);
		$this->assertSame( 'result=0', $this->post( http_build_query( $request ) ) );

		$this->assertSame( 'on-hold', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( array(), $this->paygent->sent );
		$this->assertCount( 0, $this->scheduled() );
	}

	// ---------------------------------------------------------------------
	// Notices that Paygent confirms
	// ---------------------------------------------------------------------

	public static function payments(): array {
		return array(
			'convenience store'             => array( 'paygent_cs', '40' ),
			'convenience store, early news' => array( 'paygent_cs', '43' ),
			'bank'                          => array( 'paygent_bn', '40' ),
			'carrier'                       => array( 'paygent_mb', '20' ),
			'carrier, captured'             => array( 'paygent_mb', '44' ),
			'Rakuten Pay'                   => array( 'paygent_rakutenpay', '20' ),
			'Paidy'                         => array( 'paygent_paidy', '20' ),
			'PayPay'                        => array( 'paygent_paypay', '40' ),
		);
	}

	/** @dataProvider payments */
	public function test_confirmed_payment_moves_the_order_forward( string $id, string $status ): void {
		$order = $this->notify( $this->order( $id, $status ), array( 'payment_status' => $status ) );

		$this->assertSame( 'processing', $order->get_status() );
		$this->assertNotNull( $order->get_date_paid() );
		$this->assertSame( 'paygent_paidy' === $id ? 'pay_real' : '5001', $order->get_transaction_id() );
		$this->assertCount( 0, $this->scheduled() );
	}

	public static function notice_contents(): array {
		return array(
			'other amount'   => array( array( 'payment_amount' => '1' ) ),
			'no amount'      => array( array( 'payment_amount' => '' ) ),
			'other type'     => array( array( 'payment_type' => '02' ) ),
			'no type'        => array( array( 'payment_type' => '' ) ),
			'expired'        => array( array( 'payment_status' => '12' ) ),
			'canceled'       => array( array( 'payment_status' => '61' ) ),
			'unknown status' => array( array( 'payment_status' => '99' ) ),
			'no status'      => array( array( 'payment_status' => '' ) ),
			'array status'   => array( array( 'payment_status' => array( '40' ) ) ),
			'extra fields'   => array(
				array(
					'running_id'        => '777',
					'running_target_ym' => '202612',
				),
			),
		);
	}

	/**
	 * The payment at Paygent stays the same while the notice changes.
	 *
	 * @dataProvider notice_contents
	 */
	public function test_result_depends_on_paygent_and_not_on_the_notice( array $notice ): void {
		$paid = $this->notify( $this->order( 'paygent_cs', '40' ), $notice );
		$this->assertSame( 'processing', $paid->get_status() );
		$this->assertStringContainsString( ':40', implode( "\n", $this->notes( $paid ) ) );

		$open = $this->notify( $this->order( 'paygent_cs', '10' ), $notice );
		$this->assertSame( 'on-hold', $open->get_status() );

		$expired = $this->notify( $this->order( 'paygent_cs', '12' ), $notice );
		$this->assertSame( 'cancelled', $expired->get_status() );
	}

	/** @dataProvider payments */
	public function test_payment_of_another_amount_is_noted_and_not_accepted( string $id, string $status ): void {
		$order = $this->order( $id, $status );
		$this->pay( $order, '5001', $status, array( 'payment_amount' => '1' ) );
		$before = $order->get_status();

		$order = $this->notify( $order, array( 'payment_status' => $status ) );

		$this->assertSame( $before, $order->get_status() );
		$this->assertNull( $order->get_date_paid() );
		$this->assertCount( 1, preg_grep( '/payment_amount/', $this->notes( $order ) ) );
	}

	public function test_payment_of_the_wrong_type_is_not_accepted(): void {
		$order = $this->order( 'paygent_cs', '40' );
		$this->pay( $order, '5001', '40', array( 'payment_type' => '26' ) );

		$order = $this->notify( $order );

		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertCount( 1, preg_grep( '/payment_method/', $this->notes( $order ) ) );
	}

	/**
	 * Before 3.0.2 a customer could leave the ID of another payment on an order.
	 */
	public function test_payment_of_another_order_is_not_accepted(): void {
		$cheap = $this->order( 'paygent_cs', '40' );
		$order = $this->order( 'paygent_cs', '10' );
		$this->pay( $cheap, '5001', '40' );
		$order->set_transaction_id( '5001' );
		$order->save();

		$this->assertSame( 'on-hold', $this->notify( $order )->get_status() );
	}

	public function test_payment_that_paygent_does_not_know_leaves_no_trace(): void {
		$order = $this->order( 'paygent_cs', '10' );
		$notes = $this->notes( $order );

		$order = $this->notify( $order, array( 'payment_id' => '9999' ) );

		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( $notes, $this->notes( $order ) );
		$this->assertCount( 0, $this->scheduled() );
	}

	/**
	 * The customer got a second number and then paid with the first one.
	 */
	public function test_payment_with_an_earlier_number_is_noted(): void {
		$order = $this->order( 'paygent_cs', '40' );
		$order->set_transaction_id( '5002' );
		$order->save();

		$order = $this->notify( $order );

		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertCount( 1, preg_grep( '/payment_id/', $this->notes( $order ) ) );
	}

	public function test_atm_payment_is_only_noted(): void {
		$order = $this->notify( $this->order( 'paygent_atm', '40' ) );

		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertCount( 1, preg_grep( '/payment status of .*:40/', $this->notes( $order ) ) );
	}

	// ---------------------------------------------------------------------
	// Canceled, expired and captured payments
	// ---------------------------------------------------------------------

	public static function ended_payments(): array {
		return array(
			'card revoked'         => array( 'paygent_cc', '32', 'cancelled' ),
			'card expired'         => array( 'paygent_cc', '33', 'cancelled' ),
			'card refunded'        => array( 'paygent_cc', '60', 'refunded' ),
			'early news withdrawn' => array( 'paygent_cs', '61', 'cancelled' ),
			'carrier revoked'      => array( 'paygent_mb', '32', 'cancelled' ),
			'Rakuten Pay refunded' => array( 'paygent_rakutenpay', '60', 'refunded' ),
			'Paidy expired'        => array( 'paygent_paidy', '33', 'cancelled' ),
			'PayPay refunded'      => array( 'paygent_paypay', '60', 'refunded' ),
		);
	}

	/** @dataProvider ended_payments */
	public function test_end_of_the_payment_is_applied( string $id, string $status, string $expected ): void {
		$order = $this->notify( $this->paid_order( $id, $status ), array( 'payment_status' => $status ) );

		$this->assertSame( $expected, $order->get_status() );
	}

	public function test_end_of_an_earlier_payment_does_not_cancel_the_order(): void {
		$order = $this->order( 'paygent_mb', '15' );
		\WC_Paygent_Payment_Verifier::record_application( $order, '100', $this->trading_id( $order ), 1000, array( 'payment_id' => '5002' ) );
		$this->pay( $order, '5002', '10' );
		$this->assertSame( 'pending', $this->notify( $order, array( 'payment_status' => '15' ) )->get_status(), 'The customer is paying with the next application.' );

		$order->set_transaction_id( '5002' );
		$order->set_date_paid( time() );
		$order->set_status( 'processing' );
		$order->save();
		$this->pay( $order, '5001', '32' );
		$this->assertSame( 'processing', $this->notify( $order, array( 'payment_status' => '32' ) )->get_status(), 'The order was paid with the next application.' );
	}

	/**
	 * @dataProvider ended_payments
	 */
	public function test_end_of_the_payment_does_not_change_a_closed_order( string $id, string $status ): void {
		foreach ( array( 'cancelled', 'refunded' ) as $closed ) {
			$order = $this->notify( $this->paid_order( $id, $status, $closed ), array( 'payment_status' => $status ) );

			$this->assertSame( $closed, $order->get_status() );
		}
	}

	/**
	 * The customer paid the store in another way, and the number expired later.
	 */
	public function test_expired_number_does_not_cancel_an_order_that_was_paid_otherwise(): void {
		foreach ( array( 'completed', 'on-hold' ) as $status ) {
			$order = $this->order( 'paygent_cs', '12' );
			$order->set_date_paid( time() );
			$order->set_status( $status );
			$order->save();

			$this->assertSame( $status, $this->notify( $order, array( 'payment_status' => '12' ) )->get_status() );
		}
	}

	public static function capture_settings(): array {
		return array(
			'captured on completion' => array( 'auth', 'completed' ),
			'captured at once'       => array( 'sale', 'processing' ),
		);
	}

	/** @dataProvider capture_settings */
	public function test_card_sale_completes_the_order_like_a_notice_from_paygent( string $paymentaction, string $expected ): void {
		add_filter(
			'pre_option_woocommerce_paygent_cc_settings',
			static function () use ( $paymentaction ) {
				return array( 'paymentaction' => $paymentaction );
			}
		);
		$this->assertSame( $expected, $this->notify( $this->paid_order( 'paygent_cc', '40' ) )->get_status() );
	}

	// ---------------------------------------------------------------------
	// Notices that are sent again
	// ---------------------------------------------------------------------

	public static function store_decisions(): array {
		$sets = array();
		foreach ( array( 'paygent_cc', 'paygent_cs', 'paygent_mb', 'paygent_rakutenpay', 'paygent_paidy', 'paygent_paypay' ) as $id ) {
			foreach ( array( 'on-hold', 'cancelled', 'refunded', 'failed', 'completed' ) as $status ) {
				$sets[ $id . ' ' . $status ] = array( $id, $status );
			}
		}
		return $sets;
	}

	/**
	 * The customer knows the IDs of the payment and can send its notice at any time.
	 *
	 * @dataProvider store_decisions
	 */
	public function test_paid_order_that_the_store_changed_does_not_come_back( string $id, string $status ): void {
		foreach ( array( '20', '40' ) as $payment_status ) {
			$order = $this->paid_order( $id, $payment_status, $status );

			$this->assertSame( $status, $this->notify( $order, array( 'payment_status' => $payment_status ) )->get_status() );
		}
	}

	public function test_same_notice_leaves_one_note(): void {
		$order = $this->notify( $this->order( 'paygent_cs', '40' ) );
		$notes = $this->notes( $order );

		$this->notify( $order );
		$this->notify( $order, array( 'payment_notice_id' => '2' ) );

		$this->assertSame( $notes, $this->notes( $order ) );
	}

	/**
	 * WooCommerce sets no paid date when an order without shipping goes to processing.
	 */
	public static function redirect_and_store_payments(): array {
		return array(
			'convenience store' => array( 'paygent_cs' ),
			'PayPay'            => array( 'paygent_paypay' ),
		);
	}

	/** @dataProvider redirect_and_store_payments */
	public function test_downloadable_order_paid_by_a_notice_from_paygent_does_not_come_back( string $id ): void {
		$order = $this->order( $id, '40', '', true );
		$order = $this->notify( $order, array(), array( 'REMOTE_ADDR' => self::PAYGENT_IP ) );
		$this->assertSame( 'processing', $order->get_status() );
		$order->update_status( 'cancelled' );

		$this->assertSame( 'cancelled', $this->notify( $order )->get_status() );
	}

	public function test_downloadable_order_gets_its_paid_date(): void {
		$order = $this->notify( $this->order( 'paygent_cs', '40', '', true ) );

		$this->assertSame( 'processing', $order->get_status() );
		$this->assertNotNull( $order->get_date_paid() );
	}

	/**
	 * Subscriptions copies order meta to the renewals.
	 */
	public function test_results_copied_from_another_order_do_not_count(): void {
		$first = $this->notify( $this->order( 'paygent_cs', '40' ) );
		$order = $this->order( 'paygent_cs', '40' );
		$order->update_meta_data( \WC_Paygent_Notice_Verifier::APPLIED_META, $first->get_meta( \WC_Paygent_Notice_Verifier::APPLIED_META ) );
		$order->save();

		$this->assertSame( 'processing', $this->notify( $order )->get_status() );
	}

	// ---------------------------------------------------------------------
	// Recurring carrier payments
	// ---------------------------------------------------------------------

	/**
	 * The payments of a contract stay valid at Paygent for good, also after the
	 * store put the subscription on hold.
	 */
	public function test_monthly_payment_does_not_bring_a_subscription_back(): void {
		$subscription = $this->create_test_order( 'paygent_mb' );
		$subscription->set_status( 'on-hold' );
		$subscription->save();
		$this->orders[] = $subscription;

		foreach ( array( '20', '40', '44', '62' ) as $status ) {
			$order = $this->paid_order( 'paygent_mb', $status );
			$order->update_meta_data( '_test_subscription', $subscription->get_id() );
			$order->update_meta_data( 'running_id', '777' );
			$order->save();
			$this->pay( $order, '5001', $status, array( 'running_id' => '777' ) );

			$this->assertSame( 'processing', $this->notify( $order, array( 'payment_status' => $status ) )->get_status() );
			$this->assertSame( 'on-hold', wc_get_order( $subscription->get_id() )->get_status() );
		}
	}

	/**
	 * A subscription whose own ID is the trading ID of the contract, and the order
	 * that it was bought with.
	 */
	private function subscription_order( string $running_status ): array {
		if ( ! class_exists( Notice_Test_Subscription::class ) ) {
			require_once __DIR__ . '/notice-test-subscription.php';
		}
		wc_register_order_type( 'shop_subscription', array( 'class_name' => Notice_Test_Subscription::class ) );
		$order        = $this->order( 'paygent_mb', '10' );
		$subscription = new Notice_Test_Subscription();
		$subscription->set_parent_id( $order->get_id() );
		$subscription->set_payment_method( 'paygent_mb' );
		$subscription->set_status( 'on-hold' );
		$subscription->save();
		$this->orders[] = $subscription;

		$order->delete_meta_data( \WC_Paygent_Payment_Verifier::APPLICATIONS_META );
		$order->update_meta_data( '_test_subscription', $subscription->get_id() );
		\WC_Paygent_Payment_Verifier::record_application( $order, '120', $this->trading_id( $subscription ), 1000, array( 'running_id' => '777' ) );
		$this->paygent->contracts[] = array(
			'running_id'     => '777',
			'trading_id'     => $this->trading_id( $subscription ),
			'payment_amount' => '1000',
			'running_status' => $running_status,
		);
		$this->paygent->payments['5001'] = array(
			'payment_id'     => '5001',
			'trading_id'     => $this->trading_id( $subscription ),
			'payment_type'   => '06',
			'payment_status' => '20',
			'payment_amount' => '1000',
			'running_id'     => '777',
		);
		return array( wc_get_order( $order->get_id() ), $subscription );
	}

	public function test_notice_with_the_id_of_a_subscription_reaches_its_order(): void {
		list( $order, $subscription ) = $this->subscription_order( '20' );
		$this->assertSame( 'shop_subscription', wc_get_order( $subscription->get_id() )->get_type() );

		$this->post( $this->body( $subscription, array( 'payment_status' => '20' ) ) );
		$this->assertSame( array(), $this->paygent->sent, 'A contract takes more than one telegram.' );
		$this->assertCount( 1, $this->scheduled() );
		$this->run_scheduled();

		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( array(), preg_grep( '/could not be confirmed/', $this->notes( $order ) ) );
	}

	public function test_contract_is_inquired_when_its_payment_is_not_listed(): void {
		list( $order, $subscription ) = $this->subscription_order( '20' );
		$this->post( $this->body( $subscription, array( 'payment_id' => '5009' ) ) );
		$this->run_scheduled();

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( '5001', $order->get_transaction_id() );
	}

	public function test_contract_is_inquired_again_after_an_error(): void {
		list( $order, $subscription )    = $this->subscription_order( '20' );
		$this->paygent->responses['125'] = Fake_Paygent::error( 'E02003' );
		$this->post( $this->body( $subscription, array( 'payment_id' => '5009' ) ) );
		$this->run_scheduled();
		$this->assertCount( 1, $this->scheduled() );
		$this->paygent->responses = array();
		$this->run_scheduled();

		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * The customer applied again with an order that switched the subscription.
	 */
	public function test_notice_about_a_switched_subscription_reaches_the_switch_order(): void {
		list( $order, $subscription ) = $this->subscription_order( '20' );
		$application                  = $order->get_meta( \WC_Paygent_Payment_Verifier::APPLICATIONS_META )[0];
		$order->delete_meta_data( \WC_Paygent_Payment_Verifier::APPLICATIONS_META );
		$order->set_date_paid( time() );
		$order->set_status( 'processing' );
		$order->save();
		$switch = $this->order( 'paygent_mb', '10' );
		$this->paygent->payments['5001'] = array_merge( $this->paygent->payments['5001'], array( 'trading_id' => $application['trading_id'], 'running_id' => '777' ) );
		$switch->delete_meta_data( \WC_Paygent_Payment_Verifier::APPLICATIONS_META );
		\WC_Paygent_Payment_Verifier::record_application( $switch, '120', $application['trading_id'], 1000, array( 'running_id' => '777' ) );
		$switch->update_meta_data( '_test_subscription', $subscription->get_id() );
		$switch->save();
		$subscription->update_meta_data( '_test_switch', $switch->get_id() );
		$subscription->save();

		$this->post( $this->body( $subscription, array( 'payment_status' => '20' ) ) );
		$this->run_scheduled();

		$this->assertSame( 'processing', wc_get_order( $switch->get_id() )->get_status() );
	}

	public function test_payment_of_a_later_month_is_noted_once(): void {
		list( $order, $subscription ) = $this->subscription_order( '20' );
		$order->update_meta_data( 'running_id', '777' );
		$order->payment_complete( '5001' );
		$this->paygent->payments['5002'] = array_merge( $this->paygent->payments['5001'], array( 'payment_id' => '5002' ) );
		$notes                           = $this->notes( $order );

		for ( $i = 0; $i < 2; $i++ ) {
			delete_transient( 'paygent_notice_' . $order->get_id() );
			$this->post( $this->body( $subscription, array( 'payment_id' => '5002' ) ) );
		}

		$new_notes = array_diff( $this->notes( $order ), $notes );
		$this->assertCount( 1, $new_notes );
		$this->assertCount( 1, preg_grep( '/payment status of .*:20/', $new_notes ) );
		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 'on-hold', wc_get_order( $subscription->get_id() )->get_status() );
	}

	public function test_contract_that_is_not_confirmed_is_noted(): void {
		list( $order, $subscription ) = $this->subscription_order( '10' );
		$this->post( $this->body( $subscription, array( 'payment_status' => '20' ) ) );
		for ( $checks = 1; $checks <= 4; $checks++ ) {
			$this->run_scheduled();
		}

		$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
		$this->assertCount( 1, preg_grep( '/could not be confirmed/', $this->notes( $order ) ) );
		$this->assertCount( 0, $this->scheduled() );
	}

	// ---------------------------------------------------------------------
	// Inquiries that fail
	// ---------------------------------------------------------------------

	public function test_failed_inquiry_is_repeated_later(): void {
		$order                             = $this->order( 'paygent_cs', '40' );
		$this->paygent->responses['094'] = Fake_Paygent::error( 'E02003' );

		$this->assertSame( 'on-hold', $this->notify( $order )->get_status() );
		$this->assertCount( 1, $this->scheduled() );
		$this->notify( $order );
		$this->assertCount( 1, $this->scheduled(), 'The same check is scheduled once.' );

		$this->paygent->responses = array();
		$this->run_scheduled();

		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
		$this->assertCount( 0, $this->scheduled() );
	}

	public static function obstacles(): array {
		$sets = array();
		foreach ( self::GATEWAYS as $id => $gateway ) {
			foreach ( array( 'none', 'one error', 'only errors', 'method off', 'store limit', 'order limit', 'crowded', 'crowded, method off', 'second time', 'other amount', 'late' ) as $obstacle ) {
				$sets[ $id . ', ' . $obstacle ] = array( $id, $obstacle );
			}
		}
		return $sets;
	}

	/**
	 * Paygent does not send an answered notice again. So a notice of a real payment
	 * moves the order forward, or a note tells the store about it. While Paygent
	 * waits for the answer, at most one telegram is sent.
	 *
	 * @dataProvider obstacles
	 */
	public function test_notice_of_a_real_payment_is_never_lost( string $id, string $obstacle ): void {
		$status = in_array( $id, array( 'paygent_mb', 'paygent_paidy', 'paygent_rakutenpay', 'paygent_cc', 'paygent_mccc' ), true ) ? '20' : '40';
		$order  = $this->order( $id, 'late' === $obstacle ? '10' : $status );
		$notes  = $this->notes( $order );
		if ( 'second time' === $obstacle ) {
			// The same has happened to an earlier notice today.
			$this->paygent->responses['094'] = Fake_Paygent::error( 'E02003' );
			$this->notify( $order, array( 'payment_status' => $status ) );
			for ( $checks = 1; $checks <= 3; $checks++ ) {
				$this->run_scheduled();
			}
			$this->paygent->sent = array();
			$notes               = $this->notes( $order );
		} elseif ( in_array( $obstacle, array( 'one error', 'only errors' ), true ) ) {
			$this->paygent->responses['094'] = Fake_Paygent::error( 'E02003' );
		} elseif ( in_array( $obstacle, array( 'method off', 'crowded, method off' ), true ) ) {
			$this->gateway( 'paygent_cs' === $id ? 'paygent_cc' : 'paygent_cs' );
		} elseif ( 'other amount' === $obstacle ) {
			$this->pay( $order, '5001', $status, array( 'payment_amount' => '1' ) );
		} elseif ( 'store limit' === $obstacle ) {
			$this->store_limit_reached( 30 );
		}
		if ( 'order limit' === $obstacle || 0 === strpos( $obstacle, 'crowded' ) ) {
			for ( $i = 0; $i < ( 'order limit' === $obstacle ? 1 : 10 ); $i++ ) {
				$this->post( $this->body( $order, array( 'payment_id' => (string) ( 9000 + $i ) ) ) );
			}
			$this->paygent->sent = array();
			$this->post( $this->body( $order, array( 'payment_status' => $status ) ) );
		} else {
			$this->notify( $order, array( 'payment_status' => $status ) );
		}
		$this->assertLessThanOrEqual( 1, count( $this->paygent->sent ) );

		$this->pay( $order, '5001', $status, 'other amount' === $obstacle ? array( 'payment_amount' => '1' ) : array() );
		for ( $checks = 1; $checks <= 4; $checks++ ) {
			if ( 'one error' === $obstacle ) {
				$this->paygent->responses = array();
			}
			$this->run_scheduled();
		}

		$this->assertCount( 0, $this->scheduled() );
		$order      = wc_get_order( $order->get_id() );
		$new_notes  = array_slice( $this->notes( $order ), 0, count( $this->notes( $order ) ) - count( $notes ) ); // The newest come first.
		$can_finish = ! in_array( $id, array( 'paygent_cc', 'paygent_mccc', 'paygent_atm' ), true )
			&& ! in_array( $obstacle, array( 'only errors', 'second time', 'other amount' ), true )
			&& ( false === strpos( $obstacle, 'method off' ) || 'paygent_cs' === $id );
		if ( $can_finish ) {
			$this->assertSame( 'processing', $order->get_status() );
		} else {
			$this->assertNull( $order->get_date_paid() );
			$this->assertNotEmpty( $new_notes );
			if ( 'paygent_atm' !== $id || in_array( $obstacle, array( 'only errors', 'second time' ), true ) ) {
				$this->assertNotEmpty( preg_grep( '/check the payment on the Paygent admin site/', $new_notes ) );
			}
		}
	}

	/**
	 * The notice of a card payment can be faster than the answer to its telegram.
	 */
	public function test_card_payment_that_is_just_being_completed_causes_no_alarm(): void {
		$order = $this->order( 'paygent_cc', '20' );
		$notes = $this->notes( $order );
		$order = $this->notify( $order, array( 'payment_status' => '20' ) );
		$this->assertSame( $notes, $this->notes( $order ) );

		$order->payment_complete( '5001' );
		$this->run_scheduled();

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( array(), preg_grep( '/could not be confirmed/', $this->notes( $order ) ) );
		$this->assertCount( 0, $this->scheduled() );
	}

	/**
	 * A later check that asked Paygent before the notice came does not cover it.
	 * The last check schedules no other one, so only the notice can.
	 */
	public function test_notice_during_the_last_check_is_checked_again(): void {
		$order     = $this->order( 'paygent_cs', '10' );
		$action_id = as_schedule_single_action( time(), 'wc_paygent_check_notice', array( $order->get_id(), '5001', 3 ), 'wc-paygent' );

		$this->paygent->during_inquiry = function () use ( $order ) {
			$this->order_limit_reached( $order );
			$this->post( $this->body( $order ) );
		};
		\ActionScheduler::runner()->process_action( $action_id );

		$this->assertCount( 1, $this->scheduled() );
		$this->pay( $order, '5001', '40' );
		$this->run_scheduled();
		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * Carrier payments go on from 40 to 44 at once.
	 */
	public function test_answer_that_is_newer_than_the_notice_needs_no_later_check(): void {
		foreach ( array( '44' => '40', '40' => '20', '60' => '40' ) as $answer => $claimed ) {
			$this->notify( $this->paid_order( 'paygent_mb', (string) $answer ), array( 'payment_status' => $claimed ) );
			$this->assertCount( 0, $this->scheduled() );
		}
	}

	/**
	 * The next notice can be the one that counts, but customers can send a real
	 * notice again as often as they like.
	 */
	public function test_notes_about_a_payment_are_limited_per_day(): void {
		$order                           = $this->order( 'paygent_cs', '40' );
		$this->paygent->responses['094'] = Fake_Paygent::error( 'E02003' );
		$warnings                        = array();
		$log                             = static function ( $message, $level ) use ( &$warnings ) {
			if ( 'warning' === $level && false !== strpos( $message, 'E02003' ) ) {
				$warnings[ $message ] = true;
			}
			return $message;
		};
		add_filter( 'woocommerce_logger_log_message', $log, 10, 2 );
		foreach ( array( 1, 2, 3, 3 ) as $expected ) {
			$this->assertCount( 0, $warnings );
			$this->notify( $order );
			for ( $checks = 1; $checks <= 3; $checks++ ) {
				$this->run_scheduled();
			}
			$this->assertCount( $expected, preg_grep( '/E02003/', $this->notes( $order ) ) );
		}
		remove_filter( 'woocommerce_logger_log_message', $log );
		$this->assertCount( 1, $warnings );

		// The next day.
		$order              = wc_get_order( $order->get_id() );
		$applied            = $order->get_meta( \WC_Paygent_Notice_Verifier::APPLIED_META );
		$applied['applied'] = array_merge( array( '4001:10' ), str_replace( gmdate( 'Ymd' ), '20260101', $applied['applied'] ) );
		$order->update_meta_data( \WC_Paygent_Notice_Verifier::APPLIED_META, $applied );
		$order->save();
		$this->notify( $order );
		for ( $checks = 1; $checks <= 3; $checks++ ) {
			$this->run_scheduled();
		}
		$order = wc_get_order( $order->get_id() );
		$this->assertCount( 4, preg_grep( '/E02003/', $this->notes( $order ) ) );
		$applied = $order->get_meta( \WC_Paygent_Notice_Verifier::APPLIED_META )['applied'];
		$this->assertContains( '4001:10', $applied );
		$this->assertCount( 2, $applied, 'The notes of earlier days are forgotten.' );
	}

	/**
	 * Another plugin can fail while the order changes.
	 */
	public function test_check_that_breaks_off_is_repeated(): void {
		$order = $this->order( 'paygent_cs', '40' );
		$this->order_limit_reached( $order );
		$this->post( $this->body( $order ) );
		$this->paygent->during_inquiry = static function () {
			throw new \Error( 'broken' );
		};
		$this->run_scheduled();

		$this->assertCount( 1, $this->scheduled() );
		$this->run_scheduled();
		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * After five errors in a row, Paygent stops the notices of all sites of the
	 * merchant for 15 minutes.
	 */
	public function test_error_before_the_answer_is_answered_and_repeated(): void {
		$order                         = $this->order( 'paygent_cs', '40' );
		$this->paygent->during_inquiry = static function () {
			throw new \Error( 'broken' );
		};
		$this->notify( $order );
		$this->assertCount( 1, $this->scheduled() );
		$this->run_scheduled();

		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * With PHP 8.2 or later the Paygent module causes messages, and some sites
	 * display them.
	 */
	public function test_output_during_the_check_does_not_reach_the_answer(): void {
		$order                         = $this->order( 'paygent_cs', '40' );
		$this->paygent->during_inquiry = static function () {
			echo 'Deprecated: something';
		};
		$this->assertSame( 'result=0', $this->post( $this->body( $order ) ) );
		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_answer_without_data_is_not_taken_for_an_unknown_payment(): void {
		$order                           = $this->order( 'paygent_cs', '40' );
		$this->paygent->responses['094'] = array(
			'result'       => '0',
			'result_array' => array(),
		);
		$this->notify( $order );

		$this->assertCount( 1, $this->scheduled() );
	}

	/**
	 * Completing the order can send the sale, and Paygent waits for the answer.
	 */
	public function test_order_that_is_completed_at_once_is_left_to_a_later_check(): void {
		$order                 = $this->order( 'paygent_mb', '20' );
		$gateways              = WC()->payment_gateways()->payment_gateways();
		$gateway               = reset( $gateways );
		$gateway->update_status = 'yes';

		$this->notify( $order, array( 'payment_status' => '20' ) );
		$this->assertSame( array(), $this->paygent->sent );
		$this->run_scheduled();

		$this->assertSame( 'completed', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * WooCommerce completes an order of downloads as soon as it is paid. The
	 * carrier gateway sets it back to processing afterwards.
	 */
	public function test_order_of_downloads_is_left_to_a_later_check(): void {
		foreach ( array( 'paygent_paidy' => 'completed', 'paygent_mb' => 'processing' ) as $id => $expected ) {
			$order               = $this->order( $id, '20', '', true );
			$this->paygent->sent = array();
			$this->notify( $order, array( 'payment_status' => '20' ) );
			$this->assertSame( array(), $this->paygent->sent );
			$this->run_scheduled();

			$this->assertSame( $expected, wc_get_order( $order->get_id() )->get_status() );
		}
	}

	/** @dataProvider ended_payments */
	public function test_end_of_a_payment_is_applied_after_an_error( string $id, string $status, string $expected ): void {
		$order                           = $this->paid_order( $id, $status );
		$this->paygent->responses['094'] = Fake_Paygent::error( 'E02003' );
		$this->notify( $order, array( 'payment_status' => $status ) );
		$this->paygent->responses = array();
		$this->run_scheduled();

		$this->assertSame( $expected, wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_failed_inquiry_is_repeated_three_times(): void {
		$order                             = $this->order( 'paygent_cs', '40' );
		$this->paygent->responses['094'] = Fake_Paygent::error( 'E02003' );
		$this->notify( $order );

		for ( $checks = 1; $checks <= 3; $checks++ ) {
			$this->assertCount( 1, $this->scheduled() );
			$this->run_scheduled();
		}

		$this->assertCount( 0, $this->scheduled() );
		$this->assertCount( 4, $this->paygent->sent );
	}

	/**
	 * The notice can be faster than the inquiry shows.
	 */
	public function test_payment_that_paygent_shows_a_little_later_is_found(): void {
		$order = $this->notify( $this->order( 'paygent_cs', '10' ) );
		$this->assertSame( 'on-hold', $order->get_status() );

		$this->pay( $order, '5001', '40' );
		$this->run_scheduled();

		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * Only the first of the two inquiries fails.
	 */
	public function test_payment_that_could_not_be_confirmed_yet_is_checked_again(): void {
		$order                         = $this->order( 'paygent_paypay', '40' );
		$this->paygent->during_inquiry = function () {
			$this->paygent->responses['094'] = Fake_Paygent::error( 'E02003' );
			$this->paygent->during_inquiry   = function () {
				$this->paygent->responses = array();
			};
		};
		$order                         = $this->notify( $order );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertSame( array(), preg_grep( '/could not be confirmed/', $this->notes( $order ) ) );
		$this->assertCount( 1, $this->scheduled() );

		$this->run_scheduled();

		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_check_comes_back_when_another_check_is_still_running(): void {
		global $wpdb;
		$order = $this->order( 'paygent_cs', '40' );
		$name  = 'wc_paygent_' . md5( DB_NAME . $wpdb->prefix . $order->get_id() );
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $name ) ) );

		$this->assertSame( 'on-hold', $this->notify( $order )->get_status() );
		$this->assertSame( array(), $this->paygent->sent );
		$this->assertCount( 1, $this->scheduled() );
		$other->close();

		$this->run_scheduled();
		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_change_of_the_total_during_the_inquiry_is_noticed(): void {
		$order                         = $this->order( 'paygent_paypay', '40' );
		$this->paygent->during_inquiry = static function () use ( $order ) {
			$same = wc_get_order( $order->get_id() );
			$same->set_total( '3000' );
			$same->save();
		};

		$this->assertSame( 'pending', $this->notify( $order )->get_status() );
	}

	public function test_change_during_the_inquiry_wins(): void {
		$order                         = $this->order( 'paygent_cs', '40' );
		$this->paygent->during_inquiry = static function () use ( $order ) {
			$same = wc_get_order( $order->get_id() );
			$same->set_date_paid( time() );
			$same->update_status( 'completed' );
		};

		$this->assertSame( 'completed', $this->notify( $order )->get_status() );
	}

	// ---------------------------------------------------------------------
	// Requests by anyone
	// ---------------------------------------------------------------------

	public static function malformed_bodies(): array {
		return array(
			'empty'                => array( '' ),
			'no value'             => array( 'payment_status' ),
			'no IDs'               => array( 'payment_status=40&payment_type=03' ),
			'array IDs'            => array( 'trading_id[]=1&payment_id[]=5001&payment_status=40' ),
			'words'                => array( 'trading_id=abc&payment_id=def' ),
			'number too long'      => array( 'trading_id=99999999999999999999999&payment_id=9999999999999999999999999' ),
			'broken encoding'      => array( 'trading_id=%FF%FE1&payment_id=%00' ),
			'card validity result' => array( 'trading_id=&payment_id=5001&payment_status=10' ),
		);
	}

	/** @dataProvider malformed_bodies */
	public function test_malformed_request_is_answered_and_ignored( string $body ): void {
		$this->gateway( 'paygent_cs' );
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			function ( $severity, $message ) {
				$this->fail( $message );
			}
		);
		try {
			$this->assertSame( 'result=0', $this->post( $body ) );
		} finally {
			restore_error_handler();
		}
		$this->assertSame( array(), $this->paygent->sent );
	}

	public static function guessed_orders(): array {
		return array(
			'bank'                                 => array( 'paygent_bn', '' ),
			'card without the answer to its telegram' => array( 'paygent_cc', '' ),
			'convenience store, an earlier number' => array( 'paygent_cs', '5002' ),
			'Paidy'                                => array( 'paygent_paidy', '' ),
		);
	}

	/**
	 * The number of an order is easy to guess, so guesses cannot cause any number
	 * of inquiries, notes or scheduled checks.
	 *
	 * @dataProvider guessed_orders
	 */
	public function test_guessed_payments_are_limited( string $id, string $transaction_id ): void {
		$order = $this->order( $id, '10' );
		if ( '' !== $transaction_id ) {
			$order->set_transaction_id( $transaction_id );
			$order->save();
		}
		$notes = $this->notes( $order );

		for ( $i = 0; $i < 40; $i++ ) {
			$this->post( $this->body( $order, array( 'payment_id' => (string) ( 9000 + $i ) ) ) );
		}
		$this->assertCount( 1, $this->paygent->sent );
		$this->assertLessThanOrEqual( 6, count( $this->scheduled() ) );
		$this->assertSame( $notes, $this->notes( $order ) );

		for ( $checks = 1; $checks <= 4; $checks++ ) {
			$this->run_scheduled();
		}
		$this->assertCount( 0, $this->scheduled() );
		$this->assertLessThanOrEqual( 1, count( array_diff( $this->notes( $order ), $notes ) ) );
	}

	/**
	 * A few guesses about a contract that the customer left leave no note.
	 */
	public function test_guess_about_an_open_contract_leaves_no_note(): void {
		list( $order, $subscription ) = $this->subscription_order( '10' );
		$notes                        = $this->notes( $order );

		$this->post( $this->body( $subscription, array( 'payment_id' => '9999' ) ) );
		for ( $checks = 1; $checks <= 4; $checks++ ) {
			$this->run_scheduled();
		}

		$this->assertSame( $notes, $this->notes( $order ) );
		$this->assertCount( 0, $this->scheduled() );
	}

	/**
	 * Checks of unknown payments take turns, those of payments that the order knows
	 * do not wait. No check is put off again when its turn has come.
	 */
	public function test_later_checks_are_in_line(): void {
		$bank    = $this->order( 'paygent_bn', '40' );
		$another = $this->order( 'paygent_bn', '40' );
		$store   = $this->order( 'paygent_cs', '40' );
		$this->store_limit_reached( 500 );
		foreach ( array( $bank, $another, $store ) as $order ) {
			$this->order_limit_reached( $order );
			$this->post( $this->body( $order ) );
		}
		$this->assertSame( array(), $this->paygent->sent );
		$delays = $this->delays();
		$this->assertCount( 3, $delays );
		$this->assertEqualsWithDelta( 60, $delays[0], 2 );
		$this->assertEqualsWithDelta( 560, $delays[1], 2 );
		$this->assertEqualsWithDelta( 561, $delays[2], 2 );
		$this->assertGreaterThan( $delays[1], $delays[2] );

		foreach ( array( $bank, $store ) as $order ) {
			$this->gateway( $order->get_payment_method() );
			$this->pay( $order, '5001', '40' );
			as_unschedule_all_actions( 'wc_paygent_check_notice', array( $another->get_id(), '5001', 1 ) );
			$action_id = as_get_scheduled_actions( array( 'hook' => 'wc_paygent_check_notice', 'args' => array( $order->get_id(), '5001', 1 ), 'status' => 'pending' ), 'ids' );
			\ActionScheduler::runner()->process_action( reset( $action_id ) );
			$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
		}
		$this->assertCount( 0, $this->scheduled() );
	}

	/**
	 * Every inquiry about an unknown payment takes a turn.
	 */
	public function test_store_counts_the_inquiries_about_unknown_payments(): void {
		$this->store_limit_reached( 29 );
		$first  = $this->order( 'paygent_bn', '10' );
		$second = $this->order( 'paygent_bn', '10' );
		$this->store_limit_reached( 29 );

		$this->notify( $first, array( 'payment_id' => '9001' ) );
		$this->notify( $second, array( 'payment_id' => '9002' ) );

		$this->assertCount( 1, $this->paygent->sent );
		$this->assertCount( 1, $this->scheduled() );
	}

	/**
	 * Paid orders are many, and nothing has to happen to them. Invented payments
	 * for them must not fill the line that the notices of unpaid orders stand in.
	 */
	public function test_store_ignores_unknown_payments_of_paid_orders_when_busy(): void {
		$unpaid = $this->order( 'paygent_bn', '10' );
		$paid   = $this->paid_order( 'paygent_paypay', '40' );
		$ended  = $this->paid_order( 'paygent_paypay', '60' );
		$this->store_limit_reached( 40 );

		$this->notify( $paid, array( 'payment_id' => '9001' ) );
		$this->assertCount( 0, $this->scheduled() );
		$this->notify( $unpaid, array( 'payment_id' => '9002' ) );
		$this->assertCount( 1, $this->scheduled() );
		$this->assertSame( array(), $this->paygent->sent );

		$this->pay( $ended, '5001', '60' );
		$this->notify( $ended, array( 'payment_status' => '60' ) );
		$this->assertSame( 'refunded', wc_get_order( $ended->get_id() )->get_status(), 'The payment of the order is still checked.' );
	}

	/**
	 * Invented payments cannot push out one that the order knows.
	 */
	public function test_known_payment_keeps_its_own_check(): void {
		$order = $this->order( 'paygent_paypay', '10' );
		for ( $i = 0; $i < 10; $i++ ) {
			$this->post( $this->body( $order, array( 'payment_id' => (string) ( 9000 + $i ) ) ) );
		}
		$this->post( $this->body( $order ) );

		$waiting = array_map(
			static function ( $action ) {
				return $action->get_args()[1];
			},
			$this->scheduled()
		);
		$this->assertContains( '5001', $waiting );
	}

	/**
	 * Every inquiry can take 35 seconds while Paygent is down.
	 */
	public function test_slow_inquiry_puts_the_others_off(): void {
		$first                           = $this->order( 'paygent_cs', '40' );
		$second                          = $this->order( 'paygent_cs', '40' );
		$this->paygent->responses['094'] = Fake_Paygent::error( 'E02005' );
		$this->paygent->during_inquiry   = static function () {
			sleep( 5 );
		};
		$this->notify( $first );
		$this->notify( $second );
		$this->assertCount( 1, $this->paygent->sent );
		$this->run_scheduled();
		$this->assertCount( 1, $this->paygent->sent );
		$attempts = array_column( array_map( static function ( $action ) { return $action->get_args(); }, $this->scheduled() ), 2 );
		$this->assertSame( array( 1, 1 ), array_values( $attempts ), 'Waiting does not use up the checks.' );

		delete_transient( 'paygent_notice_pause' );
		$this->paygent->responses = array();
		$this->pay( $second, '5001', '40' );
		$this->run_scheduled();
		$this->assertSame( 'processing', wc_get_order( $second->get_id() )->get_status() );
	}

	public function test_same_notice_many_times_is_checked_once(): void {
		$order = $this->notify( $this->order( 'paygent_paypay', '40' ) );
		$sent  = count( $this->paygent->sent );

		for ( $i = 0; $i < 30; $i++ ) {
			$this->post( $this->body( $order, array( 'payment_status' => (string) ( 10 + $i ) ) ) );
		}

		$this->assertCount( $sent, $this->paygent->sent );
		$this->assertCount( 1, $this->scheduled() );
	}

	/**
	 * A request is logged on the site only. Neither its headers nor the server
	 * variables may be mailed to anyone (WordPress.org guideline 7).
	 */
	public function test_request_is_logged_in_one_line_and_never_mailed(): void {
		$order = $this->order( 'paygent_cs', '10' );
		$lines = array();
		$log   = static function ( $message, $level, $context ) use ( &$lines ) {
			if ( 'paygent-endpoint' === ( $context['source'] ?? '' ) ) {
				$lines[ $message ] = true; // The filter runs once per log handler.
			}
			return $message;
		};
		$mail  = function ( $result, $mail ) {
			$this->fail( 'A request was mailed to ' . wp_json_encode( $mail['to'] ) );
		};
		add_filter( 'woocommerce_logger_log_message', $log, 10, 3 );
		add_filter( 'pre_wp_mail', $mail, 10, 2 );

		$this->notify( $order, array( 'payment_status' => '10' ) );
		$this->post( $this->body( $order ) );
		$this->post( 'payment_id=<b>1</b>&trading_id=x' );

		remove_filter( 'woocommerce_logger_log_message', $log );
		remove_filter( 'pre_wp_mail', $mail );
		$lines = array_keys( $lines );
		$this->assertCount( 3, $lines );
		$this->assertStringContainsString( 'checked with Paygent.', $lines[0] );
		$this->assertStringContainsString( 'later', $lines[1] );
		$this->assertStringNotContainsString( '<b>', $lines[2] );
	}

	public function test_store_limit_puts_inquiries_off(): void {
		$this->store_limit_reached( 30 );
		$order = $this->notify( $this->order( 'paygent_bn', '40' ) );

		$this->assertSame( array(), $this->paygent->sent );
		$this->assertCount( 1, $this->scheduled() );
	}

	/**
	 * Paygent ignores leading zeros in a payment ID.
	 */
	public function test_leading_zeros_do_not_make_another_payment(): void {
		$order = $this->notify( $this->order( 'paygent_cs', '40' ), array( 'payment_id' => '0005001' ) );
		$this->assertSame( 'processing', $order->get_status() );
	}

	/**
	 * The customer's return still checks the order after somebody guessed.
	 */
	public function test_guess_does_not_use_up_the_checks_of_the_customers_return(): void {
		$order = $this->notify( $this->order( 'paygent_paidy', '10' ), array( 'payment_id' => '9999' ) );

		$this->assertSame( '', $order->get_meta( \WC_Paygent_Payment_Verifier::STATE_META ) );
	}

	// ---------------------------------------------------------------------
	// Notices from Paygent itself
	// ---------------------------------------------------------------------

	/**
	 * Notices from an address of Paygent work as before, without an inquiry.
	 */
	public function test_notice_from_paygent_is_applied_without_an_inquiry(): void {
		$server = array( 'REMOTE_ADDR' => self::PAYGENT_IP );

		$this->assertSame( 'processing', $this->notify( $this->order( 'paygent_cs', '10' ), array(), $server )->get_status() );
		$this->assertSame( 'cancelled', $this->notify( $this->order( 'paygent_cs', '10' ), array( 'payment_status' => '12' ), $server )->get_status() );
		$this->assertSame( array(), $this->paygent->sent );
	}
}
