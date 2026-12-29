<?php

namespace Paygent\Tests\Integration;

/**
 * Sale (telegram 341) sent when a Paidy order is completed.
 *
 * The transaction ID of Paidy orders is the ID that Paidy assigned ("pay_..."),
 * so Paygent never found the payment and the sale was not sent.
 */
class PaidySaleTest extends TestCase {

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
			public $sent    = array();
			public $fields  = array();
			public $sale    = array( 'result' => '0' );
			public $payment = array();
			public function send_paygent_request( $test_mode, $order, $telegram_kind, $send_data, $debug = 'yes' ) {
				$this->sent[] = array( $telegram_kind, $send_data['payment_id'], $send_data['trading_id'] );
				$this->fields[ $telegram_kind ] = array_keys( $send_data );
				if ( '341' === $telegram_kind ) {
					return $this->sale;
				}
				return array(
					'result'       => '0',
					'result_array' => array( $this->payment ),
				);
			}
		};

		$this->gateway                  = new \WC_Gateway_Paygent_Paidy();
		$this->gateway->paygent_request = $this->request;

		$this->order = $this->create_test_order( 'paygent_paidy', 1000 );
		$this->order->set_transaction_id( 'pay_1' );
		$this->order->save();
		$this->request->payment = array(
			'payment_type'   => '22',
			'payment_status' => '20',
			'payment_amount' => '1000',
			'trading_id'     => (string) $this->order->get_id(),
		);
	}

	public function tearDown(): void {
		$this->delete_test_order( $this->order );
		parent::tearDown();
	}

	private function complete(): void {
		$this->gateway->order_paidy_status_completed( $this->order->get_id() );
	}

	private function notes(): string {
		return implode( "\n", array_column( wc_get_order_notes( array( 'order_id' => $this->order->get_id() ) ), 'content' ) );
	}

	public function test_sale_names_the_confirmed_payment(): void {
		\WC_Paygent_Payment_Verifier::set_confirmed_payment_id( $this->order, '5001' );
		$this->order->save();

		$this->complete();

		$this->assertSame( array( array( '094', '5001', '' ), array( '341', '5001', '' ) ), $this->request->sent );
		$this->assertStringContainsString( 'Success this order set to sale', $this->notes() );
	}

	/**
	 * Orders paid with 3.0.1 or older, or moved by a payment notice.
	 */
	public function test_sale_without_a_confirmed_payment_names_the_order_number(): void {
		$this->complete();

		$id = (string) $this->order->get_id();
		$this->assertSame( array( array( '094', '', $id ), array( '341', '', $id ) ), $this->request->sent );
	}

	/**
	 * Paygent: "PaidyではサイトIDを指定できません".
	 */
	public function test_sale_has_no_site_id(): void {
		$this->request->site_id = '2';

		$this->complete();

		$this->assertSame( array( 'payment_id', 'trading_id' ), $this->request->fields['341'] );
	}

	/**
	 * Subscriptions copies order meta to other orders.
	 */
	public function test_payment_id_copied_from_another_order_is_not_used(): void {
		$this->order->update_meta_data( '_paygent_payment_id', '5001' );
		$this->order->update_meta_data( '_paygent_payment_order_id', $this->order->get_id() - 1 );
		$this->order->save();

		$this->complete();

		$id = (string) $this->order->get_id();
		$this->assertSame( array( array( '094', '', $id ), array( '341', '', $id ) ), $this->request->sent );
	}

	public function test_captured_payment_is_not_sold_again(): void {
		$this->request->payment['payment_status'] = '40';

		$this->complete();

		$this->assertSame( array( '094' ), array_column( $this->request->sent, 0 ) );
	}

	public static function other_payments(): array {
		return array(
			'smaller amount'   => array( 'payment_amount', '1' ),
			'larger amount'    => array( 'payment_amount', '1001' ),
			'no amount'        => array( 'payment_amount', null ),
			'another order'    => array( 'trading_id', '9999999' ),
			'no trading ID'    => array( 'trading_id', null ),
			'another method'   => array( 'payment_type', '26' ),
			'no payment type'  => array( 'payment_type', null ),
		);
	}

	/**
	 * The store can complete an order whose payment was never confirmed.
	 *
	 * @dataProvider other_payments
	 */
	public function test_payment_that_does_not_match_the_order_is_not_sold( string $field, ?string $value ): void {
		foreach ( array( '', '5001' ) as $confirmed_id ) {
			\WC_Paygent_Payment_Verifier::set_confirmed_payment_id( $this->order, $confirmed_id );
			$this->order->save();
			$this->request->sent             = array();
			$this->request->payment[ $field ] = $value;

			$this->complete();

			$this->assertSame( array( '094' ), array_column( $this->request->sent, 0 ) );
			$this->assertStringContainsString( 'does not match this order (' . $field . ')', $this->notes() );
			$this->assertStringNotContainsString( 'Success', $this->notes() );
			// The money is not captured, so the order must not look finished.
			$this->assertTrue( wc_get_order( $this->order->get_id() )->has_status( 'on-hold' ) );
		}
	}

	public function test_failed_sale_is_sent_once_and_puts_the_order_on_hold(): void {
		$this->request->sale = array(
			'result'       => '1',
			'responseCode' => '24004',
		);

		$this->complete();

		$this->assertSame( array( '094', '341', '094' ), array_column( $this->request->sent, 0 ) );
		$this->assertTrue( wc_get_order( $this->order->get_id() )->has_status( 'on-hold' ) );
		$this->assertStringContainsString( '24004', $this->notes() );
	}

	public function test_order_of_another_method_is_left_alone(): void {
		$this->order->set_payment_method( 'paygent_paypay' );
		$this->order->save();

		$this->complete();

		$this->assertSame( array(), $this->request->sent );
	}
}
