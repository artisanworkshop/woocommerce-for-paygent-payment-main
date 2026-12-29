<?php

namespace Paygent\Tests\Integration;

/**
 * Refunds of Paidy orders (Issue #65).
 *
 * Telegram 342 refunds everything when it has no amount, and telegram 340
 * always cancels the whole authorization.
 */
class PaidyRefundTest extends TestCase {

	/** @var \WC_Gateway_Paygent_Paidy */
	private $gateway;

	/** @var object Request client that records what is sent. */
	private $request;

	/** @var \WC_Order */
	private $order;

	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( '\WC_Gateway_Paygent_Paidy' ) ) {
			require_once dirname( __DIR__, 2 ) . '/includes/gateways/paygent/class-wc-gateway-paygent-paidy.php';
		}
		$this->request = new class() extends \WC_Gateway_Paygent_Request {
			public $sent     = array();
			public $response = array( 'result' => '0' );
			public function send_paygent_request( $test_mode, $order, $telegram_kind, $send_data, $debug = 'yes' ) {
				$this->sent[] = array( $telegram_kind, array_map( 'strval', $send_data ) );
				return $this->response;
			}
		};
		$this->gateway                  = new \WC_Gateway_Paygent_Paidy();
		$this->gateway->paygent_request = $this->request;
		$this->order                    = $this->create_test_order( 'paygent_paidy', 1000 );
	}

	public function tearDown(): void {
		$this->delete_test_order( $this->order );
		parent::tearDown();
	}

	private function refund( string $status, $amount ) {
		// Only the status matters here, so the sale telegram is kept out. The base
		// class does not restore hooks, so they are put back right away.
		$hooks = $GLOBALS['wp_filter']['woocommerce_order_status_completed'] ?? null;
		unset( $GLOBALS['wp_filter']['woocommerce_order_status_completed'] );
		$this->order->set_status( $status );
		$this->order->save();
		if ( null !== $hooks ) {
			$GLOBALS['wp_filter']['woocommerce_order_status_completed'] = $hooks;
		}
		return $this->gateway->process_refund( $this->order->get_id(), $amount );
	}

	private function responds_with_payment( string $payment_id ): void {
		$this->request->response = array(
			'result'       => '0',
			'result_array' => array( array( 'payment_id' => $payment_id ) ),
		);
	}

	public function test_partial_refund_sends_the_amount(): void {
		$this->assertTrue( $this->refund( 'completed', '300' ) );

		$this->assertSame(
			array(
				array(
					'342',
					array(
						'payment_id' => '',
						'trading_id' => (string) $this->order->get_id(),
						'amount'     => '300',
					),
				),
			),
			$this->request->sent
		);
	}

	public static function full_refunds(): array {
		return array(
			'completed'            => array( 'completed', '1000', '342' ),
			'completed, decimals'  => array( 'completed', '1000.00', '342' ),
			'completed, no amount' => array( 'completed', null, '342' ),
			'processing'           => array( 'processing', '1000', '340' ),
		);
	}

	/**
	 * @dataProvider full_refunds
	 */
	public function test_full_refund_sends_no_amount( string $status, ?string $amount, string $telegram_kind ): void {
		$this->responds_with_payment( '5001' );

		$this->assertTrue( $this->refund( $status, $amount ) );

		$ids = array(
			'payment_id' => '',
			'trading_id' => (string) $this->order->get_id(),
		);
		$this->assertSame( array( array( $telegram_kind, $ids ) ), $this->request->sent );
		$this->assertSame( '', wc_get_order( $this->order->get_id() )->get_meta( '_paygent_payment_id' ) );
	}

	/**
	 * @dataProvider full_refunds
	 */
	public function test_full_refund_names_the_confirmed_payment( string $status, ?string $amount, string $telegram_kind ): void {
		\WC_Paygent_Payment_Verifier::set_confirmed_payment_id( $this->order, '5001' );
		$this->order->save();

		$this->assertTrue( $this->refund( $status, $amount ) );

		$ids = array(
			'payment_id' => '5001',
			'trading_id' => '',
		);
		$this->assertSame( array( array( $telegram_kind, $ids ) ), $this->request->sent );
	}

	/**
	 * Subscriptions copies order meta to other orders, and a refund cannot be undone.
	 *
	 * @dataProvider full_refunds
	 */
	public function test_refund_does_not_use_a_payment_id_copied_from_another_order( string $status, ?string $amount, string $telegram_kind ): void {
		$this->order->update_meta_data( '_paygent_payment_id', '5001' );
		$this->order->update_meta_data( '_paygent_payment_order_id', $this->order->get_id() - 1 );
		$this->order->save();

		$this->assertTrue( $this->refund( $status, $amount ) );

		$ids = array(
			'payment_id' => '',
			'trading_id' => (string) $this->order->get_id(),
		);
		$this->assertSame( array( array( $telegram_kind, $ids ) ), $this->request->sent );
	}

	/**
	 * The rest of a partially refunded payment is a new payment.
	 */
	public function test_next_refund_uses_the_payment_id_of_the_rest(): void {
		$this->responds_with_payment( '5002' );
		$this->refund( 'completed', '300' );
		$this->responds_with_payment( '5003' );
		$this->refund( 'completed', '200' );
		$this->refund( 'completed', '500' );

		$this->assertSame(
			array(
				'payment_id' => '5002',
				'trading_id' => '',
				'amount'     => '200',
			),
			$this->request->sent[1][1]
		);
		$this->assertSame(
			array(
				'payment_id' => '5003',
				'trading_id' => '',
				'amount'     => '500',
			),
			$this->request->sent[2][1]
		);
	}

	public function test_failed_partial_refund_keeps_the_payment_id(): void {
		$this->responds_with_payment( '5002' );
		$this->refund( 'completed', '300' );
		$this->request->response = array(
			'result'         => '1',
			'responseCode'   => '24007',
			'responseDetail' => '',
			'result_array'   => array( array( 'payment_id' => '9999' ) ),
		);

		$this->assertFalse( $this->refund( 'completed', '900' ) );
		$this->assertSame( '5002', wc_get_order( $this->order->get_id() )->get_meta( '_paygent_payment_id' ) );
	}

	public function test_partial_refund_before_the_sale_is_refused(): void {
		$result = $this->refund( 'processing', '300' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'complete the order first', $result->get_error_message() );
		$this->assertSame( array(), $this->request->sent );
		$this->assertContains( $result->get_error_message(), array_column( wc_get_order_notes( array( 'order_id' => $this->order->get_id() ) ), 'content' ) );
	}

	/**
	 * Rounding 999.50 would refund all of the 1,000 yen.
	 */
	public function test_refund_that_is_not_whole_yen_is_refused(): void {
		foreach ( array( 'processing', 'completed' ) as $status ) {
			foreach ( array( '0', '0.5', '300.4', '300.0005', '999.50', '999.9995' ) as $amount ) {
				$result = $this->refund( $status, $amount );
				$this->assertInstanceOf( \WP_Error::class, $result );
				$this->assertStringContainsString( 'whole number of yen', $result->get_error_message() );
			}
		}
		$this->assertSame( array(), $this->request->sent );
	}

	public function test_full_refund_of_a_total_with_decimals_is_sent(): void {
		$two_decimals = static function () {
			return 2;
		};
		add_filter( 'wc_get_price_decimals', $two_decimals );
		$this->order->set_total( '1000.50' );
		$result = $this->refund( 'completed', '1000.50' );
		remove_filter( 'wc_get_price_decimals', $two_decimals );

		$this->assertTrue( $result );
		$this->assertSame( array( '342' ), array_column( $this->request->sent, 0 ) );
		$this->assertArrayNotHasKey( 'amount', $this->request->sent[0][1] );
	}

	/**
	 * Paygent still holds 1,000 yen here, because a manual refund is not sent.
	 */
	public function test_last_refund_after_a_manual_refund_sends_its_amount(): void {
		$this->order->set_status( 'on-hold' );
		$this->order->save();
		$manual = wc_create_refund(
			array(
				'order_id' => $this->order->get_id(),
				'amount'   => '300',
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $manual );

		$this->assertTrue( $this->refund( 'completed', '700' ) );
		$this->assertSame( '700', $this->request->sent[0][1]['amount'] ?? null );
	}
}
