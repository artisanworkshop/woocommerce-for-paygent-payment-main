<?php

namespace Paygent\Tests\Integration;

/**
 * Payment notices of Paidy.
 *
 * The amount and the order number are handed to Paidy in the browser, so a
 * notice only counts for an order that it matches.
 */
class PaidyNoticeTest extends TestCase {

	private function order( string $payment_method, string $status ): \WC_Order {
		$order = new \WC_Order();
		$order->set_payment_method( $payment_method );
		$order->set_total( 1000 );
		$order->set_status( $status );
		$order->save();
		return $order;
	}

	private function notify( \WC_Order $order, string $payment_status, ?string $amount ): \WC_Order {
		$notice = array(
			'payment_type'   => '22',
			'payment_status' => $payment_status,
			'trading_id'     => (string) $order->get_id(),
			'payment_id'     => '5001',
		);
		if ( null !== $amount ) {
			$notice['payment_amount'] = $amount;
		}
		( new \WC_Paygent_Endpoint() )->paygent_paidy_webhook( $order, $notice );
		return wc_get_order( $order->get_id() );
	}

	private function mismatch_notes( \WC_Order $order ): array {
		$notes = array_column( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		return array_values( preg_grep( '/^A payment notice from Paygent does not match this order/', $notes ) );
	}

	public static function matching_notices(): array {
		return array(
			'authorized'            => array( 'pending', '20', 'processing' ),
			'sale'                  => array( 'processing', '40', 'completed' ),
			'canceled'              => array( 'processing', '32', 'cancelled' ),
			'authorization expired' => array( 'processing', '33', 'cancelled' ),
		);
	}

	/**
	 * @dataProvider matching_notices
	 */
	public function test_matching_notice_moves_the_order( string $status, string $payment_status, string $expected ): void {
		$order = $this->notify( $this->order( 'paygent_paidy', $status ), $payment_status, '1000' );

		$this->assertSame( $expected, $order->get_status() );
		$this->assertSame( array(), $this->mismatch_notes( $order ) );
	}

	public static function other_notices(): array {
		return array(
			'smaller amount'                   => array( 'paygent_paidy', 'pending', '20', '1', 'payment_amount' ),
			'larger amount'                    => array( 'paygent_paidy', 'pending', '20', '1001', 'payment_amount' ),
			'no amount'                        => array( 'paygent_paidy', 'pending', '20', null, 'payment_amount' ),
			'sale of a smaller amount'         => array( 'paygent_paidy', 'pending', '40', '1', 'payment_amount' ),
			'expiry of a smaller payment'      => array( 'paygent_paidy', 'processing', '33', '1', 'payment_amount' ),
			'order of another method'          => array( 'paygent_paypay', 'pending', '20', '1000', 'payment_method' ),
			'expiry for another method\'s order' => array( 'paygent_cc', 'processing', '33', '1000', 'payment_method' ),
		);
	}

	/**
	 * @dataProvider other_notices
	 */
	public function test_notice_that_does_not_match_leaves_the_order( string $payment_method, string $status, string $payment_status, ?string $amount, string $field ): void {
		$order = $this->notify( $this->order( $payment_method, $status ), $payment_status, $amount );

		$this->assertSame( $status, $order->get_status() );
		$notes = $this->mismatch_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( '(' . $field . ')', $notes[0] );
	}

	public static function notices_of_canceled_payments(): array {
		return array(
			'own payment'                       => array( '5001', '1000', 'cancelled' ),
			'own payment, order total changed'  => array( '5001', '900', 'cancelled' ),
			'other payment of the same amount'  => array( '9999', '1000', 'processing' ),
		);
	}

	/**
	 * Once the payment of an order is confirmed, only its own end cancels the order.
	 *
	 * @dataProvider notices_of_canceled_payments
	 */
	public function test_notice_of_a_canceled_payment_needs_the_confirmed_payment_id( string $confirmed_id, string $amount, string $expected ): void {
		foreach ( array( '31', '32', '33' ) as $payment_status ) {
			$order = $this->order( 'paygent_paidy', 'processing' );
			\WC_Paygent_Payment_Verifier::set_confirmed_payment_id( $order, $confirmed_id );
			$order->save();

			$order = $this->notify( $order, $payment_status, $amount );

			$this->assertSame( $expected, $order->get_status() );
			$this->assertCount( 'cancelled' === $expected ? 0 : 1, $this->mismatch_notes( $order ) );
		}
	}

	public function test_sale_of_the_confirmed_payment_still_needs_the_order_total(): void {
		$order = $this->order( 'paygent_paidy', 'processing' );
		\WC_Paygent_Payment_Verifier::set_confirmed_payment_id( $order, '5001' );
		$order->save();

		$order = $this->notify( $order, '40', '400' );

		$this->assertSame( 'processing', $order->get_status() );
		$this->assertCount( 1, $this->mismatch_notes( $order ) );
	}

	/**
	 * Completing the order sells the confirmed payment, so another one must not do it.
	 */
	public function test_sale_of_another_payment_does_not_complete_the_order(): void {
		foreach ( array( '5001' => 'completed', '9999' => 'processing' ) as $confirmed_id => $expected ) {
			$order = $this->order( 'paygent_paidy', 'processing' );
			\WC_Paygent_Payment_Verifier::set_confirmed_payment_id( $order, (string) $confirmed_id );
			$order->save();

			$order = $this->notify( $order, '40', '1000' );

			$this->assertSame( $expected, $order->get_status() );
			$this->assertCount( 'completed' === $expected ? 0 : 1, $this->mismatch_notes( $order ) );
		}
	}

	/**
	 * A sale that timed out at Paygent is reported as "requesting sales" (30) later.
	 */
	public function test_late_notice_does_not_move_a_completed_order_back(): void {
		foreach ( array( '20', '30' ) as $payment_status ) {
			$order = $this->order( 'paygent_paidy', 'completed' );
			\WC_Paygent_Payment_Verifier::set_confirmed_payment_id( $order, '5001' );
			$order->save();

			$order = $this->notify( $order, $payment_status, '1000' );

			$this->assertSame( 'completed', $order->get_status() );
			$this->assertSame( array(), $this->mismatch_notes( $order ) );
		}
	}

	/**
	 * A partial refund creates a payment with the remaining amount.
	 */
	public function test_notice_after_a_partial_refund_adds_no_warning(): void {
		$order = $this->notify( $this->order( 'paygent_paidy', 'completed' ), '40', '400' );

		$this->assertSame( 'completed', $order->get_status() );
		$this->assertSame( array(), $this->mismatch_notes( $order ) );
	}
}
