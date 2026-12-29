<?php

namespace Paygent\Tests\Integration;

/**
 * Regression tests for refund permit-status matching (paygent_process_refund).
 *
 * The 094 inquiry response returns payment_status / career_type as strings,
 * but the MB gateway declares its permit statuses as integers (numeric array
 * keys are always integers in PHP). The old strict comparisons never matched,
 * so the career loop fell through without choosing a telegram kind and a
 * broken request with an empty telegram_kind was sent, leaving only a generic
 * "Refund failed" note. Both sides are now normalized before comparison and
 * an unmatched status returns a WP_Error naming the status.
 */
class MbRefundStatusMatchTest extends TestCase {

	/** @var \WC_Gateway_Paygent_MB */
	private $gateway;

	/** @var \WC_Order */
	private $order;

	/** @var object Fake request client returning canned responses per telegram kind. */
	private $fake_request;

	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( '\WC_Gateway_Paygent_MB' ) ) {
			require_once dirname( __DIR__, 2 ) . '/includes/gateways/paygent/class-wc-gateway-paygent-mb.php';
		}

		$this->gateway = new \WC_Gateway_Paygent_MB();

		$this->fake_request = new class() extends \WC_Gateway_Paygent_Request {
			public $sent      = array();
			public $responses = array();
			public function send_paygent_request( $test_mode, $order, $telegram_kind, $send_data, $debug = 'yes' ) {
				$this->sent[] = array(
					'kind' => $telegram_kind,
					'data' => $send_data,
				);
				return $this->responses[ $telegram_kind ] ?? array( 'result' => '1' );
			}
		};

		$this->gateway->paygent_request = $this->fake_request;

		$this->order = $this->create_test_order( 'paygent_mb', 55 );
		$this->order->set_transaction_id( '48325776' );
		$this->order->update_meta_data( '_paygent_order_id', 'wcpg' . $this->order->get_id() );
		$this->order->update_meta_data( '_career_type', 'docomo' );
		$this->order->save();
	}

	public function tearDown(): void {
		$this->delete_test_order( $this->order );
		parent::tearDown();
	}

	private function inquiry_response( string $payment_status, string $career_type = '5' ): array {
		return array(
			'result'       => '0',
			'result_array' => array(
				array(
					'payment_status' => $payment_status,
					'career_type'    => $career_type,
					'payment_id'     => '48325776',
				),
			),
		);
	}

	public function test_docomo_full_refund_at_status_40_is_rejected_with_message(): void {
		$this->fake_request->responses['094'] = $this->inquiry_response( '40' );

		$result = $this->gateway->process_refund( $this->order->get_id(), $this->order->get_total() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'payment_status 40', $result->get_error_message() );
		$this->assertStringContainsString( 'Capture Completed (44)', $result->get_error_message(), 'The note must explain when the refund becomes possible.' );
		$this->assertCount( 1, $this->fake_request->sent, 'Only the inquiry telegram must be sent; no broken cancel telegram.' );
		$this->assertSame( '094', $this->fake_request->sent[0]['kind'] );
	}

	public function test_docomo_partial_refund_at_status_40_is_rejected_with_guidance(): void {
		$this->fake_request->responses['094'] = $this->inquiry_response( '40' );

		$result = $this->gateway->process_refund( $this->order->get_id(), '10' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'Capture Completed (44)', $result->get_error_message() );
		$this->assertCount( 1, $this->fake_request->sent );
	}

	public function test_docomo_full_refund_at_status_44_sends_cancel_telegram(): void {
		$this->fake_request->responses['094'] = $this->inquiry_response( '44' );
		$this->fake_request->responses['102'] = array(
			'result'       => '0',
			'result_array' => array( array() ),
		);

		$result = $this->gateway->process_refund( $this->order->get_id(), $this->order->get_total() );

		$this->assertTrue( $result );
		$this->assertSame( array( '094', '102' ), array_column( $this->fake_request->sent, 'kind' ) );
	}

	public function test_docomo_full_refund_at_status_21_sends_auth_cancel_telegram(): void {
		$this->fake_request->responses['094'] = $this->inquiry_response( '21' );
		$this->fake_request->responses['102'] = array(
			'result'       => '0',
			'result_array' => array( array() ),
		);

		$result = $this->gateway->process_refund( $this->order->get_id(), $this->order->get_total() );

		$this->assertTrue( $result );
		$this->assertSame( array( '094', '102' ), array_column( $this->fake_request->sent, 'kind' ) );
	}

	// -------------------------------------------------------------------------
	// au / SoftBank: captured (40) payments allow full cancellation (102) only;
	// correction (103) is limited to the authorized statuses by the spec.
	// -------------------------------------------------------------------------

	public function test_au_full_refund_at_status_40_sends_cancel_telegram(): void {
		$this->fake_request->responses['094'] = $this->inquiry_response( '40', '4' );
		$this->fake_request->responses['102'] = array(
			'result'       => '0',
			'result_array' => array( array() ),
		);

		$result = $this->gateway->process_refund( $this->order->get_id(), $this->order->get_total() );

		$this->assertTrue( $result );
		$this->assertSame( array( '094', '102' ), array_column( $this->fake_request->sent, 'kind' ) );
	}

	public function test_au_partial_refund_at_status_40_is_rejected_with_guidance(): void {
		$this->fake_request->responses['094'] = $this->inquiry_response( '40', '4' );

		$result = $this->gateway->process_refund( $this->order->get_id(), '10' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'only full refunds after capture', $result->get_error_message() );
		$this->assertCount( 1, $this->fake_request->sent, 'No correction telegram may be sent at status 40 for au.' );
	}

	public function test_sb_full_refund_at_status_40_sends_cancel_telegram(): void {
		$this->fake_request->responses['094'] = $this->inquiry_response( '40', '6' );
		$this->fake_request->responses['102'] = array(
			'result'       => '0',
			'result_array' => array( array() ),
		);

		$result = $this->gateway->process_refund( $this->order->get_id(), $this->order->get_total() );

		$this->assertTrue( $result );
		$this->assertSame( array( '094', '102' ), array_column( $this->fake_request->sent, 'kind' ) );
	}

	public function test_sb_partial_refund_at_status_40_is_rejected_with_guidance(): void {
		$this->fake_request->responses['094'] = $this->inquiry_response( '40', '6' );

		$result = $this->gateway->process_refund( $this->order->get_id(), '10' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'only full refunds after capture', $result->get_error_message() );
		$this->assertCount( 1, $this->fake_request->sent, 'No correction telegram may be sent at status 40 for SoftBank.' );
	}

	public function test_sb_partial_refund_at_status_21_sends_auth_change_telegram(): void {
		$this->fake_request->responses['094'] = $this->inquiry_response( '21', '6' );
		$this->fake_request->responses['103'] = array(
			'result'       => '0',
			'result_array' => array(
				array(
					'payment_id'      => '48325999',
					'base_payment_id' => '48325776',
				),
			),
		);

		$result = $this->gateway->process_refund( $this->order->get_id(), '10' );

		$this->assertTrue( $result );
		$this->assertSame( array( '094', '103' ), array_column( $this->fake_request->sent, 'kind' ) );
	}

	public function test_docomo_partial_refund_at_status_21_sends_auth_change_telegram(): void {
		$this->fake_request->responses['094'] = $this->inquiry_response( '21' );
		$this->fake_request->responses['103'] = array(
			'result'       => '0',
			'result_array' => array(
				array(
					'payment_id'      => '48325999',
					'base_payment_id' => '48325776',
				),
			),
		);

		$result = $this->gateway->process_refund( $this->order->get_id(), '10' );

		$this->assertTrue( $result );
		$this->assertSame( array( '094', '103' ), array_column( $this->fake_request->sent, 'kind' ) );
	}

	// -------------------------------------------------------------------------
	// Renewal orders: Subscriptions copies _paygent_order_id from an earlier
	// order, so 102 / 103 may only be sent for a payment that is provably the
	// renewal's own. No Subscriptions function is stubbed here, because the
	// orders stay when Subscriptions is deactivated.
	// -------------------------------------------------------------------------

	/**
	 * Turn the fixture into a renewal order without a transaction ID.
	 *
	 * @param string $paygent_order_id The _paygent_order_id meta, or '' for none.
	 */
	private function make_renewal_order( string $paygent_order_id ): void {
		$this->order->update_meta_data( '_subscription_renewal', '999999' );
		$this->order->set_transaction_id( '' );
		$this->order->delete_meta_data( '_paygent_order_id' );
		if ( '' !== $paygent_order_id ) {
			$this->order->update_meta_data( '_paygent_order_id', $paygent_order_id );
		}
		$this->order->save();

		// Refundable at Paygent, so nothing but the guard can stop the refund.
		$this->fake_request->responses['094'] = $this->inquiry_response( '21' );
		$this->fake_request->responses['102'] = array(
			'result'       => '0',
			'result_array' => array( array() ),
		);
		$this->fake_request->responses['103'] = array(
			'result'       => '0',
			'result_array' => array(
				array(
					'payment_id'      => '48325999',
					'base_payment_id' => '48325776',
				),
			),
		);
	}

	private function assert_refund_is_refused_without_telegram( string $amount ): void {
		$result = $this->gateway->process_refund( $this->order->get_id(), $amount );

		$this->assertSame( array(), array_column( $this->fake_request->sent, 'kind' ), 'Nothing may be sent for a payment that is not provably its own.' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( 'Nothing was sent to Paygent', $result->get_error_message() );
		$notes = wc_get_order_notes( array( 'order_id' => $this->order->get_id() ) );
		$this->assertStringContainsString( 'Nothing was sent to Paygent', $notes[0]->content );
	}

	public function test_full_refund_of_renewal_with_inherited_trading_id_is_refused(): void {
		$this->make_renewal_order( 'wcpg' . ( $this->order->get_id() - 1 ) );
		$this->assert_refund_is_refused_without_telegram( $this->order->get_total() );
	}

	public function test_partial_refund_of_renewal_with_inherited_trading_id_is_refused(): void {
		$this->make_renewal_order( 'wcpg' . ( $this->order->get_id() - 1 ) );
		$this->assert_refund_is_refused_without_telegram( '10' );
	}

	public function test_refund_of_renewal_without_trading_id_is_refused(): void {
		$this->make_renewal_order( '' );
		$this->assert_refund_is_refused_without_telegram( $this->order->get_total() );
	}

	public function test_refund_of_renewal_with_inherited_owner_is_refused(): void {
		$this->make_renewal_order( 'wcpg' . ( $this->order->get_id() - 1 ) );
		$this->order->update_meta_data( '_paygent_applied_order_id', $this->order->get_id() - 1 );
		$this->order->save();
		$this->assert_refund_is_refused_without_telegram( $this->order->get_total() );
	}

	public function test_refund_of_renewal_is_refused_when_trading_id_only_looks_like_own(): void {
		// Without a record of who applied, "shop2" + order 20 reads the same as
		// "shop" + order 220. A wrong cancellation cannot be undone.
		$this->make_renewal_order( 'wcpg' . $this->order->get_id() );
		$this->assert_refund_is_refused_without_telegram( $this->order->get_total() );
	}

	public function test_refund_of_renewal_paid_by_its_own_application_sends_cancel_telegram(): void {
		$own_trading_id = 'wcpg' . $this->order->get_id();
		$this->make_renewal_order( $own_trading_id );
		$this->order->update_meta_data( '_paygent_applied_order_id', $this->order->get_id() );
		$this->order->save();

		$result = $this->gateway->process_refund( $this->order->get_id(), $this->order->get_total() );

		$this->assertTrue( $result );
		$this->assertSame( array( '094', '102' ), array_column( $this->fake_request->sent, 'kind' ) );
		$this->assertSame( $own_trading_id, $this->fake_request->sent[1]['data']['trading_id'] );
	}

	public function test_refund_of_renewal_with_transaction_id_only_is_refused(): void {
		$this->make_renewal_order( 'wcpg' . ( $this->order->get_id() - 1 ) );
		$this->order->set_transaction_id( '48325776' );
		$this->order->save();
		$this->assert_refund_is_refused_without_telegram( $this->order->get_total() );
	}

	public function test_refund_of_renewal_with_own_application_and_transaction_id_sends_both(): void {
		$this->make_renewal_order( 'wcpg' . $this->order->get_id() );
		$this->order->update_meta_data( '_paygent_applied_order_id', $this->order->get_id() );
		$this->order->set_transaction_id( '48325776' );
		$this->order->save();

		$result = $this->gateway->process_refund( $this->order->get_id(), $this->order->get_total() );

		$this->assertTrue( $result );
		$this->assertSame( array( '094', '102' ), array_column( $this->fake_request->sent, 'kind' ) );
		$this->assertSame( '48325776', $this->fake_request->sent[1]['data']['payment_id'] );
		$this->assertSame( 'wcpg' . $this->order->get_id(), $this->fake_request->sent[1]['data']['trading_id'] );
	}

	public function test_refund_of_one_time_order_without_owner_record_sends_cancel_telegram(): void {
		// An order applied for by 3.0.1 or older whose customer never came back
		// has neither a transaction ID nor an owner. Only renewals inherit
		// another order's trading ID, so this one stays refundable.
		$trading_id = 'wcpg' . $this->order->get_id();
		$this->make_renewal_order( $trading_id );
		$this->order->delete_meta_data( '_subscription_renewal' );
		$this->order->save();

		$result = $this->gateway->process_refund( $this->order->get_id(), $this->order->get_total() );

		$this->assertTrue( $result );
		$this->assertSame( array( '094', '102' ), array_column( $this->fake_request->sent, 'kind' ) );
		$this->assertSame( $trading_id, $this->fake_request->sent[1]['data']['trading_id'] );
	}

	/**
	 * Run the au application sent on the way back from the au ID check. It ends
	 * with a redirect and exit, so the redirect is turned into an exception.
	 *
	 * @param string $telegram_kind 100 (one-time) or 120 (subscription).
	 */
	private function apply_by_au( string $telegram_kind ): void {
		$this->gateway->prefix_order = 'wcpg';
		$this->order->update_meta_data( '_career_type', 'au' );
		$this->order->save();
		$this->fake_request->responses[ $telegram_kind ] = array(
			'result'       => '0',
			'result_array' => array( array( 'redirect_url' => 'https://connect.auone.jp/pay' ) ),
		);

		$stop = static function () {
			throw new \RuntimeException( 'redirected' );
		};
		add_filter( 'wp_redirect', $stop );
		$_GET['open_id']       = 'open-id';
		$_GET['telegram_kind'] = $telegram_kind;
		try {
			$this->gateway->mb_check_open_id( $this->order->get_id() );
			$this->fail( 'Precondition: the customer is sent to au.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		} finally {
			unset( $_GET['open_id'], $_GET['telegram_kind'] );
			remove_filter( 'wp_redirect', $stop );
		}
		$this->assertSame( array( $telegram_kind ), array_column( $this->fake_request->sent, 'kind' ) );
		$this->fake_request->sent = array();
		$this->order              = wc_get_order( $this->order->get_id() );
	}

	public function test_refund_of_renewal_paid_by_au_sends_cancel_telegram(): void {
		// The customer never comes back to the thank you page, so there is no
		// transaction ID. The application has to replace the inherited values.
		$this->make_renewal_order( 'wcpg' . ( $this->order->get_id() - 1 ) );
		$this->order->update_meta_data( '_paygent_applied_order_id', $this->order->get_id() - 1 );
		$this->order->save();
		$this->apply_by_au( '100' );
		$this->fake_request->responses['094'] = $this->inquiry_response( '40', '4' );

		$result = $this->gateway->process_refund( $this->order->get_id(), $this->order->get_total() );

		$this->assertTrue( $result );
		$this->assertSame( array( '094', '102' ), array_column( $this->fake_request->sent, 'kind' ) );
		$this->assertSame( 'wcpg' . $this->order->get_id(), $this->fake_request->sent[1]['data']['trading_id'] );
	}

	public function test_au_subscription_application_records_no_one_time_payment(): void {
		require_once __DIR__ . '/subscriptions-stubs.php';
		require_once dirname( __DIR__, 2 ) . '/includes/gateways/paygent/class-wc-gateway-paygent-addon-mb.php';
		$this->gateway                  = new \WC_Gateway_Paygent_Addon_MB();
		$this->gateway->paygent_request = $this->fake_request;
		$this->order->delete_meta_data( '_paygent_order_id' );
		// The stand-in for Subscriptions only needs an existing order here.
		$this->order->update_meta_data( '_test_subscription', $this->order->get_id() );
		$this->order->save();
		$this->apply_by_au( '120' );

		$this->assertSame( '', $this->order->get_meta( '_paygent_order_id' ) );
		$this->assertSame( '', $this->order->get_meta( '_paygent_applied_order_id' ) );
	}
}
