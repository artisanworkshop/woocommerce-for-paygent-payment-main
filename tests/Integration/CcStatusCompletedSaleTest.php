<?php

namespace Paygent\Tests\Integration;

/**
 * Regression tests for the on-completion sale request of the credit card
 * gateways (telegram 022 / 182).
 *
 * Both handlers used to send the 094 inquiry before looking at the payment
 * method. Every gateway listens to order completion, so completing an order paid
 * by another method queried Paygent for it and, when the inquiry failed, left a
 * "paygent Payment failed" note on that order.
 */
class CcStatusCompletedSaleTest extends TestCase {

	/** @var \WC_Order|null */
	private $order;

	/** @var object Fake request client capturing sent telegrams. */
	private $fake_request;

	public function setUp(): void {
		parent::setUp();

		foreach ( array( 'cc', 'mccc' ) as $slug ) {
			if ( ! class_exists( '\WC_Gateway_Paygent_' . strtoupper( $slug ) ) ) {
				require_once WC_PAYGENT_ABSPATH . 'includes/gateways/paygent/class-wc-gateway-paygent-' . $slug . '.php';
			}
		}

		$this->fake_request = new class() extends \WC_Gateway_Paygent_Request {
			public $sent    = array();
			public $inquiry = array(
				'result'       => '0',
				'result_array' => array( array( 'payment_status' => '20' ) ),
			);
			public function send_paygent_request( $test_mode, $order, $telegram_kind, $send_data, $debug = 'yes' ) {
				$this->sent[] = array(
					'kind' => $telegram_kind,
					'data' => $send_data,
				);
				return '094' === $telegram_kind ? $this->inquiry : array(
					'result'       => '0',
					'result_array' => array( array() ),
				);
			}
		};
	}

	public function tearDown(): void {
		if ( $this->order ) {
			$this->delete_test_order( $this->order );
		}
		parent::tearDown();
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
	 */
	public static function gateway_provider(): array {
		return array(
			'credit card'                => array( '\WC_Gateway_Paygent_CC', 'order_paygent_cc_status_completed', 'paygent_cc', '022' ),
			'multi-currency credit card' => array( '\WC_Gateway_Paygent_MCCC', 'order_paygent_mccc_status_completed', 'paygent_mccc', '182' ),
		);
	}

	/**
	 * @dataProvider gateway_provider
	 */
	public function test_completed_ignores_order_of_other_payment_method( string $class_name, string $handler, string $gateway_id, string $sale_kind ): void {
		$this->order                 = $this->create_test_order( 'paygent_mb', 4400 );
		$this->fake_request->inquiry = array(
			'result'         => '1',
			'responseCode'   => 'P004',
			'responseDetail' => 'no such payment',
		);
		$gateway                  = new $class_name();
		$gateway->paygent_request = $this->fake_request;
		$notes_before             = count( wc_get_order_notes( array( 'order_id' => $this->order->get_id() ) ) );

		$gateway->$handler( $this->order->get_id() );

		$this->assertSame( array(), array_column( $this->fake_request->sent, 'kind' ), "{$gateway_id} must not query orders of other gateways." );
		$this->assertCount( $notes_before, wc_get_order_notes( array( 'order_id' => $this->order->get_id() ) ), 'No failure note may be left on the order.' );
	}

	/**
	 * @dataProvider gateway_provider
	 */
	public function test_completed_captures_own_authorized_order( string $class_name, string $handler, string $gateway_id, string $sale_kind ): void {
		$this->order = $this->create_test_order( $gateway_id, 4400 );
		$this->order->set_transaction_id( '48325757' );
		$this->order->save();
		$gateway                  = new $class_name();
		$gateway->paygent_request = $this->fake_request;

		$gateway->$handler( $this->order->get_id() );

		$this->assertSame( array( '094', $sale_kind ), array_column( $this->fake_request->sent, 'kind' ) );
		$this->assertSame( '48325757', $this->fake_request->sent[1]['data']['payment_id'] );
	}
}
