<?php

namespace Paygent\Tests\Integration;

/**
 * An order moves forward on the order received page only when Paygent confirms
 * its payment. The values on the return URL come from the customer's browser.
 */
class ReturnVerificationTest extends TestCase {

	private const PREFIX = 'wcpg';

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

	public function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/subscriptions-stubs.php';
		require_once __DIR__ . '/fake-paygent.php';
		$this->paygent             = new Fake_Paygent();
		$this->registered_gateways = WC()->payment_gateways()->payment_gateways;
		$this->completed_hook      = $GLOBALS['wp_filter']['woocommerce_order_status_completed'] ?? null;
		unset( $GLOBALS['wp_filter']['woocommerce_order_status_completed'] );
	}

	public function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		WC()->payment_gateways()->payment_gateways = $this->registered_gateways;
		unset( $GLOBALS['wp_filter']['woocommerce_order_status_completed'] );
		if ( $this->completed_hook ) {
			$GLOBALS['wp_filter']['woocommerce_order_status_completed'] = $this->completed_hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		foreach ( $this->orders as $order ) {
			as_unschedule_all_actions( \WC_Paygent_Payment_Verifier::CHECK_HOOK, array( $order->get_id() ) );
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

	/**
	 * Gateway ID => file, class, return handler, payment type, application.
	 */
	private const GATEWAYS = array(
		'paygent_mb'         => array( 'mb', 'WC_Gateway_Paygent_MB', 'mb_thankyou', 6, '100' ),
		'paygent_paypay'     => array( 'paypay', 'WC_Gateway_Paygent_PayPay', 'paygent_paypay_thankyou', 26, '420' ),
		'paygent_rakutenpay' => array( 'rakuten-pay', 'WC_Gateway_Paygent_Rakuten_Pay', 'paygent_rakutenpay_thankyou', 17, '270' ),
		'paygent_bn'         => array( 'bn', 'WC_Gateway_Paygent_BN', 'thankyou_payment_form', 5, '060' ),
		'paygent_paidy'      => array( 'paidy', 'WC_Gateway_Paygent_Paidy', 'jp4wc_order_paidy_status_completed', 22, '' ),
	);

	public static function gateways(): array {
		$sets = array();
		foreach ( array_keys( self::GATEWAYS ) as $id ) {
			$sets[ $id ] = array( $id );
		}
		return $sets;
	}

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
		// The automatic checks look the gateway up.
		WC()->payment_gateways()->payment_gateways = array( $gateway );
		return $gateway;
	}

	private function order( string $id, int $total = 1000, bool $is_virtual = false ): \WC_Order {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Return test product' );
		$product->set_regular_price( (string) $total );
		$product->set_virtual( $is_virtual );
		$product->set_downloadable( $is_virtual );
		$product->save();
		$this->products[] = $product;

		$order = $this->create_test_order( $id, $total );
		$order->add_product( $product );
		$order->save();
		$this->orders[] = $order;
		return $order;
	}

	private function trading_id( \WC_Order $order ): string {
		return 'paygent_paidy' === $order->get_payment_method() ? (string) $order->get_id() : self::PREFIX . $order->get_id();
	}

	/**
	 * Let the customer apply, and add the payment at Paygent.
	 */
	private function apply( \WC_Order $order, string $payment_id, string $status, array $changes = array() ): void {
		list( , , , $type, $kind ) = self::GATEWAYS[ $order->get_payment_method() ];
		if ( '' !== $kind ) {
			$order->update_meta_data( '_paygent_order_id', $this->trading_id( $order ) );
			\WC_Paygent_Payment_Verifier::record_application(
				$order,
				$kind,
				$this->trading_id( $order ),
				$order->get_total(),
				'060' === $kind ? array() : array( 'payment_id' => $payment_id )
			);
		}
		$this->paygent->payments[ $payment_id ] = array_merge(
			array(
				'payment_id'     => $payment_id,
				'trading_id'     => $this->trading_id( $order ),
				'payment_type'   => sprintf( '%02d', $type ),
				'payment_status' => $status,
				'payment_amount' => (string) (int) $order->get_total(),
			),
			$changes
		);
	}

	private function visit( $gateway, \WC_Order $order, array $query = array() ): string {
		$_GET = $query;
		ob_start();
		$gateway->{self::GATEWAYS[ $gateway->id ][2]}( $order->get_id() );
		return (string) ob_get_clean();
	}

	/**
	 * Drop the minimum time between two inquiries.
	 */
	private function wait_for_next_view( \WC_Order $order ): void {
		$order = wc_get_order( $order->get_id() );
		$state = $order->get_meta( \WC_Paygent_Payment_Verifier::STATE_META );
		if ( is_array( $state ) ) {
			$state['checked_at'] = 0;
			$order->update_meta_data( \WC_Paygent_Payment_Verifier::STATE_META, $state );
			$order->save_meta_data();
		}
	}

	private function reload( \WC_Order $order ): \WC_Order {
		return wc_get_order( $order->get_id() );
	}

	private function notes( \WC_Order $order ): string {
		return implode( "\n", array_column( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) );
	}

	private function scheduled( \WC_Order $order ): array {
		return as_get_scheduled_actions(
			array(
				'hook'   => \WC_Paygent_Payment_Verifier::CHECK_HOOK,
				'args'   => array( $order->get_id() ),
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			)
		);
	}

	private static function every_return_value( string $payment_id, string $trading_id ): array {
		return array(
			'payment_id'        => $payment_id,
			'trading_id'        => $trading_id,
			'running_id'        => '777',
			'result'            => '0',
			'transaction_id'    => 'pay_fake',
			'paypay_payment_id' => '1',
			'rakuten_order_id'  => '1',
		);
	}

	// ---------------------------------------------------------------------
	// Every gateway
	// ---------------------------------------------------------------------

	/** @dataProvider gateways */
	public function test_unpaid_order_ignores_the_return_url( string $id ): void {
		$gateway = $this->gateway( $id );
		$order   = $this->order( $id );
		$this->apply( $order, '5001', '10' );

		$query  = self::every_return_value( '5001', $this->trading_id( $order ) );
		$_POST  = $query;
		$output = $this->visit( $gateway, $order, $query );

		$order = $this->reload( $order );
		$this->assertTrue( $order->has_status( 'pending' ), 'An application without a payment must not move the order.' );
		$this->assertNull( $order->get_date_paid() );
		$this->assertStringContainsString( 'We are confirming your payment', $output );
		$this->assertStringContainsString( 'status at Paygent: 10', $this->notes( $order ) );
		$this->assertCount( 1, $this->scheduled( $order ) );
	}

	/** @dataProvider gateways */
	public function test_paid_order_moves_forward( string $id ): void {
		$gateway = $this->gateway( $id );
		$order   = $this->order( $id );
		$this->apply( $order, '5001', 'paygent_bn' === $id ? '40' : '20', array( 'paidy_payment_id' => 'pay_real' ) );

		$output = $this->visit( $gateway, $order );

		$order = $this->reload( $order );
		$this->assertTrue( $order->has_status( 'processing' ) );
		$this->assertNotNull( $order->get_date_paid() );
		$this->assertSame( 'paygent_paidy' === $id ? 'pay_real' : '5001', $order->get_transaction_id() );
		$this->assertStringNotContainsString( 'We are confirming your payment', $output );
		$this->assertCount( 0, $this->scheduled( $order ) );

		// A reload changes nothing and asks nothing.
		$sent = count( $this->paygent->sent );
		$this->visit( $gateway, $order );
		$this->assertCount( $sent, $this->paygent->sent );
	}

	public static function mismatches(): array {
		$sets = array();
		foreach ( array_keys( self::GATEWAYS ) as $id ) {
			$sets[ $id . ' amount' ]         = array( $id, array( 'payment_amount' => '1' ), 'payment_amount' );
			$sets[ $id . ' no amount' ]      = array( $id, array( 'payment_amount' => '' ), 'payment_amount' );
			$sets[ $id . ' payment type' ]   = array( $id, array( 'payment_type' => '03' ), 'payment_type' );
			$sets[ $id . ' unknown status' ] = array( $id, array( 'payment_status' => '' ), 'unknown' );
		}
		return $sets;
	}

	/** @dataProvider mismatches */
	public function test_different_payment_is_not_accepted( string $id, array $changes, string $reason ): void {
		$gateway = $this->gateway( $id );
		$order   = $this->order( $id );
		$this->apply( $order, '5001', '40', $changes );

		$this->visit( $gateway, $order );

		$this->assertTrue( $this->reload( $order )->has_status( 'pending' ) );
		$this->assertStringContainsString( $reason, $this->notes( $order ) );
	}

	public static function other_ids(): array {
		return array(
			'one-time trading ID'  => array( '094', 'trading_id' ),
			'one-time payment ID'  => array( '094', 'payment_id' ),
			'recurring trading ID' => array( '125', 'trading_id' ),
			'recurring running ID' => array( '125', 'running_id' ),
		);
	}

	/**
	 * Paygent compares the IDs itself; the answer is still not taken on trust.
	 *
	 * @dataProvider other_ids
	 */
	public function test_answer_with_another_id_is_not_accepted( string $kind, string $field ): void {
		$gateway = $this->gateway( 'paygent_mb' );
		if ( '125' === $kind ) {
			$order = $this->subscription_order( '20' );
			$row   = $this->paygent->contracts[0];
		} else {
			$order = $this->order( 'paygent_mb' );
			$this->apply( $order, '5001', '20' );
			$row = $this->paygent->payments['5001'];
		}
		$row[ $field ]                     = '4999';
		$this->paygent->responses[ $kind ] = array(
			'result'       => '0',
			'result_array' => array( $row ),
		);

		$this->visit( $gateway, $order );

		$this->assertTrue( $this->reload( $order )->has_status( 'pending' ) );
		$this->assertStringContainsString( 'does not match this order: ' . $field, $this->notes( $order ) );
	}

	/** @dataProvider gateways */
	public function test_payment_of_another_order_is_not_accepted( string $id ): void {
		$gateway = $this->gateway( $id );
		$paid    = $this->order( $id );
		$this->apply( $paid, '5001', '40' );
		$order = $this->order( $id );
		$this->apply( $order, '5002', '10' );

		$query = self::every_return_value( '5001', $this->trading_id( $paid ) );
		$_POST = $query;
		$this->visit( $gateway, $order, $query );

		$this->assertTrue( $this->reload( $order )->has_status( 'pending' ) );
	}

	/** @dataProvider gateways */
	public function test_order_that_was_paid_once_is_left_alone( string $id ): void {
		$gateway = $this->gateway( $id );
		$order   = $this->order( $id );
		$this->apply( $order, '5001', '40' );
		$order->set_date_paid( time() );
		$order->set_status( 'cancelled' );
		$order->save();

		$this->visit( $gateway, $order );

		$this->assertTrue( $this->reload( $order )->has_status( 'cancelled' ), 'A paid order that the store cancelled must not come back.' );
		$this->assertSame( array(), $this->paygent->sent );
	}

	/** @dataProvider gateways */
	public function test_downloadable_order_does_not_come_back_after_the_store_cancelled_it( string $id ): void {
		$gateway = $this->gateway( $id );
		$order   = $this->order( $id, 1000, true );
		$this->apply( $order, '5001', 'paygent_paidy' === $id ? '20' : '40' );
		$this->visit( $gateway, $order );
		$order = $this->reload( $order );
		$this->assertTrue( $order->is_paid() );
		$this->assertNotNull( $order->get_date_paid() );

		$order->update_status( 'cancelled' );
		$this->visit( $gateway, $order );

		$this->assertTrue( $this->reload( $order )->has_status( 'cancelled' ) );
	}

	/** @dataProvider gateways */
	public function test_unpaid_order_that_was_cancelled_moves_forward_when_paid( string $id ): void {
		$gateway = $this->gateway( $id );
		$order   = $this->order( $id );
		$this->apply( $order, '5001', 'paygent_paidy' === $id ? '20' : '40' );
		$order->update_status( 'cancelled' );

		$this->visit( $gateway, $order );

		$this->assertTrue( $this->reload( $order )->has_status( 'processing' ) );
	}

	/** @dataProvider gateways */
	public function test_order_of_another_gateway_is_ignored( string $id ): void {
		$gateway = $this->gateway( $id );
		$order   = $this->order( $id );
		$this->apply( $order, '5001', '40' );
		$order->set_payment_method( 'cod' );
		$order->save();

		$this->visit( $gateway, $order );

		$this->assertTrue( $this->reload( $order )->has_status( 'pending' ) );
		$this->assertSame( array(), $this->paygent->sent );
	}

	// ---------------------------------------------------------------------
	// Applications are recorded when they are sent
	// ---------------------------------------------------------------------

	/**
	 * The last recorded application of the order, read from the database.
	 */
	private function recorded( \WC_Order $order ): array {
		$applications = $this->reload( $order )->get_meta( \WC_Paygent_Payment_Verifier::APPLICATIONS_META );
		$this->assertIsArray( $applications );
		return array_map( 'strval', end( $applications ) );
	}

	private function expected_record( \WC_Order $order, string $kind, string $payment_id, string $running_id = '' ): array {
		$sent = end( $this->paygent->sent );
		$this->assertSame( $kind, $sent['kind'] );
		return array(
			'order_id'      => (string) $order->get_id(),
			'telegram_kind' => $kind,
			'trading_id'    => $sent['data']['trading_id'],
			'amount'        => (string) ( $sent['data']['payment_amount'] ?? $sent['data']['amount'] ),
			'order_total'   => (string) $order->get_total(),
			'payment_id'    => $payment_id,
			'running_id'    => $running_id,
		);
	}

	public static function checkout_applications(): array {
		return array(
			'PayPay'      => array( 'paygent_paypay', '420', '5001' ),
			'Rakuten Pay' => array( 'paygent_rakutenpay', '270', '5001' ),
			'Bank Net'    => array( 'paygent_bn', '060', '' ),
		);
	}

	/** @dataProvider checkout_applications */
	public function test_checkout_records_the_application( string $id, string $kind, string $payment_id ): void {
		$gateway = $this->gateway( $id );
		$order   = $this->create_test_order( $id );
		$this->orders[]                   = $order;
		$this->paygent->responses[ $kind ] = array(
			'result'       => '0',
			'result_array' => array(
				array(
					'payment_id'    => '5001',
					'trading_id'    => 'wc_' . $order->get_id(),
					'redirect_html' => '<form></form>',
					'asp_url'       => 'https://example.com/asp',
				),
			),
		);

		$result = $gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( $this->expected_record( $order, $kind, $payment_id ), $this->recorded( $order ) );
	}

	public function test_softbank_checkout_records_the_application(): void {
		$gateway                         = $this->gateway( 'paygent_mb' );
		$order                           = $this->order( 'paygent_mb' );
		$this->paygent->responses['100'] = array(
			'result'       => '0',
			'result_array' => array( array( 'payment_id' => '5001', 'redirect_url' => 'https://example.com/pay' ) ),
		);

		$gateway->payment_mb_process(
			$order,
			array(
				'payment_id'     => null,
				'trading_id'     => $this->trading_id( $order ),
				'amount'         => '1000',
				'career_type'    => 6,
				'pc_mobile_type' => 0,
				'other_url'      => '',
			),
			'100'
		);

		$this->assertSame( $this->expected_record( $order, '100', '5001' ), $this->recorded( $order ) );
	}

	public static function carrier_applications(): array {
		$one_time  = array( 'payment_id' => '5001' );
		$recurring = array( 'running_id' => '777' );
		return array(
			'docomo one-time'               => array( 'docomo', '', '100', '100', $one_time ),
			'docomo recurring'              => array( 'docomo', '_test_subscription', '120', '120', $recurring ),
			'au one-time'                   => array( 'au', '', '100', '100', $one_time ),
			'au recurring'                  => array( 'au', '_test_subscription', '120', '120', $recurring ),
			'docomo one-time, URL changed'  => array( 'docomo', '', '120', '100', $one_time ),
			'docomo recurring, URL changed' => array( 'docomo', '_test_subscription', '100', '120', $recurring ),
			'au one-time, URL changed'      => array( 'au', '', '120', '100', $one_time ),
			'au recurring, URL changed'     => array( 'au', '_test_subscription', '100', '120', $recurring ),
			'au renewal'                    => array( 'au', '_subscription_renewal', '100', '100', $one_time ),
			'au renewal, URL changed'       => array( 'au', '_subscription_renewal', '120', '100', $one_time ),
			'au one-time, card disabled'    => array( 'au', '', '120', '100', $one_time, 'WC_Gateway_Paygent_MB' ),
		);
	}

	/**
	 * The order decides between a one-time and a recurring application.
	 *
	 * @dataProvider carrier_applications
	 */
	public function test_return_from_the_carrier_login_applies_for_the_order( string $career, string $relation, string $url_kind, string $kind, array $response, string $class = 'WC_Gateway_Paygent_Addon_MB' ): void {
		$this->gateway( 'paygent_mb' );
		require_once dirname( __DIR__, 2 ) . '/includes/gateways/paygent/class-wc-gateway-paygent-addon-mb.php';
		$class                    = '\\' . $class;
		$gateway                  = new $class();
		$gateway->paygent_request = $this->paygent;

		$order = $this->order( 'paygent_mb' );
		$order->update_meta_data( '_career_type', $career );
		if ( '' !== $relation ) {
			$order->update_meta_data( $relation, $this->order( 'paygent_mb' )->get_id() );
		}
		$order->save();
		$this->paygent->responses[ $kind ] = array(
			'result'       => '0',
			'result_array' => array(
				$response + array(
					'trading_id'    => 'wc_' . $order->get_id(),
					'redirect_html' => '<form></form>',
					'redirect_url'  => 'https://connect.auone.jp/pay',
				),
			),
		);
		$_GET                              = array(
			'telegram_kind' => $url_kind,
			'open_id'       => 'abc',
		);

		// The au branch ends with a redirect and exit.
		$stop = static function () {
			throw new \RuntimeException( 'redirect' );
		};
		add_filter( 'wp_redirect', $stop );
		ob_start();
		try {
			$gateway->mb_check_open_id( $order->get_id() );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'au', $career );
		} finally {
			ob_end_clean();
			remove_filter( 'wp_redirect', $stop );
		}

		$this->assertSame( array( $kind ), $this->paygent->kinds() );
		$this->assertSame( $this->expected_record( $order, $kind, $response['payment_id'] ?? '', $response['running_id'] ?? '' ), $this->recorded( $order ) );
	}

	/** @dataProvider gateways */
	public function test_return_handler_runs_on_the_order_received_page( string $id ): void {
		$gateway = $this->gateway( $id );

		$this->assertNotFalse( has_action( 'woocommerce_thankyou_' . $id, array( $gateway, self::GATEWAYS[ $id ][2] ) ) );
	}

	public static function card_returns(): array {
		$sets = array();
		foreach ( array(
			'credit card'    => array( 'cc', 'WC_Gateway_Paygent_CC', 'paygent_cc' ),
			'multi-currency' => array( 'mccc', 'WC_Gateway_Paygent_MCCC', 'paygent_mccc' ),
		) as $name => $gateway ) {
			// %s is the trading ID of the order.
			$sets[ $name . ', success' ]        = array_merge( $gateway, array( 'pending', 'trading_id=%s&result=0&payment_id=5001' ) );
			$sets[ $name . ', failure' ]        = array_merge( $gateway, array( 'processing', 'result=1&response_code=x' ) );
			$sets[ $name . ', authentication' ] = array_merge( $gateway, array( 'processing', '3ds_auth_id=auth1&result=0' ) );
		}
		return $sets;
	}

	/**
	 * Card orders are settled on the payment page.
	 *
	 * @dataProvider card_returns
	 */
	public function test_card_order_does_not_change_on_the_order_received_page( string $file, string $class, string $id, string $status, string $query ): void {
		if ( ! class_exists( '\\' . $class ) ) {
			require_once dirname( __DIR__, 2 ) . '/includes/gateways/paygent/class-wc-gateway-paygent-' . $file . '.php';
		}
		$settings = static function () {
			return array(
				'enabled'    => 'yes',
				'tds2_check' => 'yes',
			);
		};
		$hook     = 'woocommerce_thankyou_' . $id;
		$before   = $GLOBALS['wp_filter'][ $hook ] ?? null;
		unset( $GLOBALS['wp_filter'][ $hook ] );
		add_filter( 'pre_option_woocommerce_' . $id . '_settings', $settings );
		try {
			$class                    = '\\' . $class;
			$gateway                  = new $class();
			$gateway->paygent_request = $this->paygent;
			$this->assertSame( 'yes', $gateway->tds2_check );
			$order = $this->order( $id );
			$order->update_meta_data( '_paygent_order_id', $this->trading_id( $order ) );
			$order->update_meta_data( '_3ds_auth_id', 'auth1' );
			$order->update_status( $status );
			parse_str( sprintf( $query, $this->trading_id( $order ) ), $_GET );
			ob_start();
			do_action( $hook, $order->get_id() ); // phpcs:ignore WordPress.NamingConventions.ValidHookName, WooCommerce.Commenting.CommentHooks -- Hook of WooCommerce.
			ob_end_clean();
		} finally {
			remove_filter( 'pre_option_woocommerce_' . $id . '_settings', $settings );
			unset( $GLOBALS['wp_filter'][ $hook ] );
			if ( $before ) {
				$GLOBALS['wp_filter'][ $hook ] = $before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}

		$this->assertTrue( $this->reload( $order )->has_status( $status ) );
		$this->assertSame( array(), $this->paygent->sent );
	}

	// ---------------------------------------------------------------------
	// Which application counts
	// ---------------------------------------------------------------------

	public static function changed_payment_methods(): array {
		return array(
			'Rakuten Pay to Paidy'  => array( 'paygent_rakutenpay', 'paygent_paidy' ),
			'PayPay to Rakuten Pay' => array( 'paygent_paypay', 'paygent_rakutenpay' ),
			'PayPay to Bank Net'    => array( 'paygent_paypay', 'paygent_bn' ),
		);
	}

	/**
	 * The customer applies with one method, comes back and pays with another.
	 *
	 * @dataProvider changed_payment_methods
	 */
	public function test_payment_with_another_method_than_the_first_application_moves_forward( string $first, string $second ): void {
		$order = $this->order( $first );
		$this->apply( $order, '5001', '10' );
		$gateway = $this->gateway( $second );
		$order->set_payment_method( $second );
		$order->save();
		$this->apply( $order, '5002', 'paygent_bn' === $second ? '40' : '20' );

		$this->visit( $gateway, $order, array( 'payment_id' => '5002' ) );

		$this->assertTrue( $this->reload( $order )->has_status( 'processing' ) );
		$this->assertCount( 1, $this->paygent->sent );
	}

	public function test_changed_order_total_is_not_accepted(): void {
		$gateway = $this->gateway( 'paygent_paypay' );
		$order   = $this->order( 'paygent_paypay', 100 );
		$this->apply( $order, '5001', '20' );
		$order->set_total( '90000' );
		$order->save();

		$this->visit( $gateway, $order );

		$this->assertTrue( $this->reload( $order )->has_status( 'pending' ) );
		$this->assertStringContainsString( 'order_total', $this->notes( $order ) );
	}

	public function test_order_total_that_changes_during_the_inquiry_is_not_accepted(): void {
		$gateway = $this->gateway( 'paygent_paypay' );
		$order   = $this->order( 'paygent_paypay', 100 );
		$this->apply( $order, '5001', '20' );
		$this->paygent->during_inquiry = function () use ( $order ) {
			$changed = wc_get_order( $order->get_id() );
			$changed->set_total( '90000' );
			$changed->save();
		};

		$this->visit( $gateway, $order );

		$this->assertTrue( $this->reload( $order )->has_status( 'pending' ) );
		$this->assertStringContainsString( 'the order changed during the check', $this->notes( $order ) );
	}

	public function test_earlier_application_is_found_when_the_last_one_is_unpaid(): void {
		$gateway = $this->gateway( 'paygent_mb' );
		$order   = $this->order( 'paygent_mb' );
		$this->apply( $order, '5001', '20' );
		$this->apply( $order, '5002', '10' );

		$this->visit( $gateway, $order );

		$order = $this->reload( $order );
		$this->assertTrue( $order->has_status( 'processing' ) );
		$this->assertSame( '5001', $order->get_transaction_id() );
	}

	public function test_only_the_latest_applications_are_kept(): void {
		$order = $this->order( 'paygent_paypay' );
		for ( $i = 1; $i <= 8; $i++ ) {
			$this->apply( $order, (string) $i, '10' );
		}

		$applications = $this->reload( $order )->get_meta( \WC_Paygent_Payment_Verifier::APPLICATIONS_META );

		$this->assertSame( array( '4', '5', '6', '7', '8' ), array_column( $applications, 'payment_id' ) );
	}

	public function test_application_copied_from_another_order_does_not_count(): void {
		$gateway = $this->gateway( 'paygent_mb' );
		$parent  = $this->order( 'paygent_mb' );
		$this->apply( $parent, '5001', '40' );
		$renewal = $this->order( 'paygent_mb' );
		$renewal->update_meta_data( '_subscription_renewal', $parent->get_id() );
		foreach ( array( '_paygent_order_id', \WC_Paygent_Payment_Verifier::APPLICATIONS_META ) as $key ) {
			$renewal->update_meta_data( $key, $parent->get_meta( $key ) );
		}
		$renewal->save();

		$this->visit( $gateway, $renewal, self::every_return_value( '5001', $this->trading_id( $parent ) ) );

		$this->assertTrue( $this->reload( $renewal )->has_status( 'pending' ) );
		$this->assertSame( array(), $this->paygent->sent );
		$this->assertStringContainsString( 'no application for this order is recorded', $this->notes( $renewal ) );
	}

	public function test_renewal_does_not_use_a_trading_id_that_ends_with_its_id_by_chance(): void {
		$gateway = $this->gateway( 'paygent_mb' );
		$renewal = $this->order( 'paygent_mb' );
		$renewal->update_meta_data( '_subscription_renewal', '1' );
		$renewal->update_meta_data( '_paygent_order_id', 'shop' . $renewal->get_id() );
		$renewal->save();

		$this->visit( $gateway, $renewal );

		$this->assertTrue( $this->reload( $renewal )->has_status( 'pending' ) );
		$this->assertSame( array(), $this->paygent->sent );
	}

	public function test_renewal_paid_by_its_own_application_moves_forward(): void {
		$gateway = $this->gateway( 'paygent_mb' );
		$renewal = $this->order( 'paygent_mb' );
		$renewal->update_meta_data( '_subscription_renewal', '1' );
		$this->apply( $renewal, '5001', '20' );

		$this->visit( $gateway, $renewal );

		$this->assertTrue( $this->reload( $renewal )->has_status( 'processing' ) );
	}

	/**
	 * With manual renewals, any payment method can pay for a renewal. Paidy sends
	 * no application, and its trading ID is the order ID.
	 */
	public function test_renewal_paid_with_paidy_moves_forward(): void {
		$gateway = $this->gateway( 'paygent_paidy' );
		$order   = $this->order( 'paygent_paidy' );
		$order->update_meta_data( '_subscription_renewal', '999999' );
		$order->update_meta_data( '_paygent_order_id', 'wcpg1' );
		$order->save();
		$this->apply( $order, '5001', '20' );

		$this->visit( $gateway, $order );

		$this->assertTrue( $this->reload( $order )->has_status( 'processing' ) );
	}

	public function test_order_placed_before_the_record_existed_uses_its_trading_id(): void {
		$gateway = $this->gateway( 'paygent_mb' );
		$order   = $this->order( 'paygent_mb' );
		$this->apply( $order, '5001', '20' );
		$order->delete_meta_data( \WC_Paygent_Payment_Verifier::APPLICATIONS_META );
		$order->save();

		$this->visit( $gateway, $order, array( 'payment_id' => '5001' ) );

		$this->assertTrue( $this->reload( $order )->has_status( 'processing' ) );
	}

	public function test_trading_id_of_another_order_is_not_used_without_a_record(): void {
		$gateway = $this->gateway( 'paygent_mb' );
		$paid    = $this->order( 'paygent_mb' );
		$this->apply( $paid, '5001', '40' );
		$order = $this->order( 'paygent_mb' );
		$order->update_meta_data( '_paygent_order_id', $this->trading_id( $paid ) );
		$order->save();

		$this->visit( $gateway, $order, array( 'payment_id' => '5001' ) );

		$this->assertTrue( $this->reload( $order )->has_status( 'pending' ) );
		$this->assertSame( array(), $this->paygent->sent );
	}

	public function test_payment_id_on_the_url_tells_two_bank_payments_apart(): void {
		$gateway = $this->gateway( 'paygent_bn' );
		$order   = $this->order( 'paygent_bn' );
		$this->apply( $order, '5001', '15' );
		$this->apply( $order, '5002', '40' );

		$this->visit( $gateway, $order );
		$this->assertTrue( $this->reload( $order )->has_status( 'pending' ), 'Two payments share the trading ID.' );

		$this->wait_for_next_view( $order );
		$_POST = array( 'payment_id' => '5002' );
		$this->visit( $gateway, $order );

		$order = $this->reload( $order );
		$this->assertTrue( $order->has_status( 'processing' ) );
		$this->assertSame( '5002', $order->get_transaction_id() );
	}

	public function test_malformed_payment_id_is_not_sent(): void {
		$gateway = $this->gateway( 'paygent_bn' );
		$order   = $this->order( 'paygent_bn' );
		$this->apply( $order, '5001', '10' );

		$this->visit( $gateway, $order, array( 'payment_id' => "5001\n" ) );
		$this->wait_for_next_view( $order );
		$this->visit( $gateway, $order, array( 'payment_id' => array( '5001' ) ) );

		$this->assertSame( array( '', '' ), array_column( array_column( $this->paygent->sent, 'data' ), 'payment_id' ) );
	}

	// ---------------------------------------------------------------------
	// Checks that do not confirm the payment at once
	// ---------------------------------------------------------------------

	public function test_automatic_checks_run_three_times_and_then_ask_the_store(): void {
		$gateway                         = $this->gateway( 'paygent_paypay' );
		$order                           = $this->order( 'paygent_paypay' );
		$this->paygent->responses['094'] = Fake_Paygent::error( 'P010' );
		$this->apply( $order, '5001', '20' );

		$start = time();
		$this->visit( $gateway, $order );
		foreach ( array( 60, 240, 900 ) as $delay ) {
			$actions = $this->scheduled( $order );
			$this->assertCount( 1, $actions );
			$action = reset( $actions );
			$this->assertEqualsWithDelta( $start + $delay, $action->get_schedule()->get_date()->getTimestamp(), 5 );
			as_unschedule_all_actions( \WC_Paygent_Payment_Verifier::CHECK_HOOK, array( $order->get_id() ) );
			$action->execute();
		}

		$this->assertCount( 0, $this->scheduled( $order ) );
		$this->assertCount( 4, $this->paygent->sent );
		$this->assertTrue( $this->reload( $order )->has_status( 'pending' ) );
		$notes = $this->notes( $order );
		$this->assertSame( 1, substr_count( $notes, 'will be checked again automatically' ) );
		$this->assertSame( 1, substr_count( $notes, 'Please check the payment on the Paygent admin site' ) );
		$this->assertStringContainsString( 'P010', $notes );
	}

	public function test_automatic_check_moves_the_order_forward(): void {
		$gateway = $this->gateway( 'paygent_bn' );
		$order   = $this->order( 'paygent_bn' );
		$this->apply( $order, '5001', '10' );
		$this->visit( $gateway, $order, array( 'payment_id' => '5001' ) );
		$this->paygent->payments['5001']['payment_status'] = '40';
		$_GET = array();

		$actions = $this->scheduled( $order );
		reset( $actions )->execute();

		$order = $this->reload( $order );
		$this->assertTrue( $order->has_status( 'processing' ) );
		$this->assertSame( '5001', $order->get_transaction_id() );
		$this->assertSame( '5001', end( $this->paygent->sent )['data']['payment_id'], 'The hint of the return is kept.' );
	}

	public function test_reload_within_seconds_sends_no_inquiry(): void {
		$gateway = $this->gateway( 'paygent_paypay' );
		$order   = $this->order( 'paygent_paypay' );
		$this->apply( $order, '5001', '10' );

		$this->visit( $gateway, $order );
		$output = $this->visit( $gateway, $order );

		$this->assertCount( 1, $this->paygent->sent );
		$this->assertStringContainsString( 'We are confirming your payment', $output );
	}

	public function test_later_reload_inquires_again_without_another_schedule_or_note(): void {
		$gateway = $this->gateway( 'paygent_paypay' );
		$order   = $this->order( 'paygent_paypay' );
		$this->apply( $order, '5001', '10' );

		$this->visit( $gateway, $order );
		$this->wait_for_next_view( $order );
		$this->visit( $gateway, $order );

		$this->assertCount( 2, $this->paygent->sent );
		$this->assertCount( 1, $this->scheduled( $order ) );
		$this->assertSame( 1, substr_count( $this->notes( $order ), 'has not confirmed the payment' ) );
	}

	public function test_closed_payment_is_not_checked_again(): void {
		$gateway = $this->gateway( 'paygent_paypay' );
		$order   = $this->order( 'paygent_paypay' );
		$this->apply( $order, '5001', '12' );

		$this->visit( $gateway, $order );

		$this->assertCount( 0, $this->scheduled( $order ) );
		$this->assertStringContainsString( 'Please check the payment on the Paygent admin site', $this->notes( $order ) );
	}

	public function test_answer_without_data_is_not_a_payment(): void {
		$gateway                         = $this->gateway( 'paygent_paypay' );
		$order                           = $this->order( 'paygent_paypay' );
		$this->paygent->responses['094'] = array(
			'result'       => '0',
			'result_array' => array(),
		);
		$this->apply( $order, '5001', '20' );

		$this->visit( $gateway, $order );

		$this->assertTrue( $this->reload( $order )->has_status( 'pending' ) );
		$this->assertStringContainsString( 'no payment was found', $this->notes( $order ) );
		$this->assertCount( 1, $this->scheduled( $order ) );
	}

	public function test_new_application_starts_the_automatic_checks_over(): void {
		$gateway = $this->gateway( 'paygent_paypay' );
		$order   = $this->order( 'paygent_paypay' );
		$this->apply( $order, '5001', '12' );
		$this->visit( $gateway, $order );
		$order = $this->reload( $order );

		$this->apply( $order, '5002', '10' );
		$this->visit( $gateway, $order );

		$this->assertCount( 1, $this->scheduled( $order ) );
	}

	// ---------------------------------------------------------------------
	// Recurring carrier contracts (120, inquired with 125)
	// ---------------------------------------------------------------------

	/**
	 * Order of a subscription checkout. The trading ID derives from the
	 * subscription, not from the order.
	 */
	private function subscription_order( string $running_status, array $changes = array() ): \WC_Order {
		$subscription = $this->order( 'paygent_mb' );
		$order        = $this->order( 'paygent_mb' );
		$order->update_meta_data( '_test_subscription', $subscription->get_id() );
		$order->update_meta_data( '_career_type', 'au' );
		\WC_Paygent_Payment_Verifier::record_application( $order, '120', $this->trading_id( $subscription ), '1000', array( 'running_id' => '777' ) );
		$this->paygent->contracts[] = array_merge(
			array(
				'running_id'     => '777',
				'trading_id'     => $this->trading_id( $subscription ),
				'payment_amount' => '1000',
				'running_status' => $running_status,
			),
			$changes
		);
		return $order;
	}

	public function test_confirmed_contract_moves_the_order_forward_and_stores_its_ids(): void {
		$gateway = $this->gateway( 'paygent_mb' );
		$order   = $this->subscription_order( '20' );
		$trading_id = $this->paygent->contracts[0]['trading_id'];
		$this->paygent->payments[] = array(
			'payment_id'     => '6001',
			'trading_id'     => $trading_id,
			'payment_type'   => '06',
			'payment_status' => '20',
			'payment_amount' => '1000',
			'running_id'     => '777',
		);

		// The values on the URL are those of nobody.
		$this->visit( $gateway, $order, array( 'running_id' => '888', 'trading_id' => 'x1' ) );

		$order        = $this->reload( $order );
		$subscription = wcs_get_subscription( $order->get_meta( '_test_subscription' ) );
		$this->assertTrue( $order->has_status( 'processing' ) );
		$this->assertSame( array( '125', '094' ), $this->paygent->kinds() );
		$this->assertSame( '6001', $order->get_transaction_id() );
		foreach ( array( $order, $subscription ) as $object ) {
			$this->assertSame( '777', $object->get_meta( 'running_id' ) );
			$this->assertSame( $trading_id, $object->get_meta( 'trading_id' ) );
			$this->assertSame( '6001', $object->get_meta( 'payment_id' ) );
		}
		$this->assertStringContainsString( gmdate( 'Y-m-', strtotime( 'first day of next month' ) ), $subscription->get_meta( '_test_next_payment' ) );
	}

	public function test_contract_without_a_payment_yet_moves_the_order_forward(): void {
		$gateway = $this->gateway( 'paygent_mb' );
		$order   = $this->subscription_order( '20' );

		$this->visit( $gateway, $order, array( 'payment_id' => '6001' ) );

		$order = $this->reload( $order );
		$this->assertTrue( $order->has_status( 'processing' ) );
		$this->assertSame( '', $order->get_transaction_id(), 'An ID that only the URL names is not stored.' );
		$this->assertSame( '', $order->get_meta( 'payment_id' ) );

		// The missing ID does not make every page view ask again.
		$sent = count( $this->paygent->sent );
		$this->wait_for_next_view( $order );
		$this->visit( $gateway, $order );
		$this->assertCount( $sent, $this->paygent->sent );
	}

	public function test_payment_of_another_contract_is_not_stored(): void {
		$gateway                   = $this->gateway( 'paygent_mb' );
		$order                     = $this->subscription_order( '20' );
		$this->paygent->payments[] = array(
			'payment_id'     => '6001',
			'trading_id'     => $this->paygent->contracts[0]['trading_id'],
			'payment_type'   => '06',
			'payment_status' => '20',
			'payment_amount' => '1000',
			'running_id'     => '555',
		);

		$this->visit( $gateway, $order );

		$this->assertSame( '', $this->reload( $order )->get_transaction_id() );
	}

	public static function unconfirmed_contracts(): array {
		return array(
			'applied'           => array( '10', array(), 'status at Paygent: 10', 1 ),
			'interrupted'       => array( '15', array(), 'status at Paygent: 15', 0 ),
			'ended'             => array( '40', array(), 'status at Paygent: 40', 0 ),
			'cancelled'         => array( '50', array(), 'status at Paygent: 50', 0 ),
			'another amount'    => array( '20', array( 'payment_amount' => '1' ), 'payment_amount', 0 ),
		);
	}

	/** @dataProvider unconfirmed_contracts */
	public function test_unconfirmed_contract_leaves_the_order( string $status, array $changes, string $reason, int $scheduled ): void {
		$gateway = $this->gateway( 'paygent_mb' );
		$order   = $this->subscription_order( $status, $changes );

		$this->visit( $gateway, $order, self::every_return_value( '6001', 'x1' ) );

		$this->assertTrue( $this->reload( $order )->has_status( 'pending' ) );
		$this->assertStringContainsString( $reason, $this->notes( $order ) );
		$this->assertCount( $scheduled, $this->scheduled( $order ) );
	}

	// ---------------------------------------------------------------------
	// Payment notices (webhook)
	// ---------------------------------------------------------------------

	public function test_notice_during_the_inquiry_wins(): void {
		$gateway                = $this->gateway( 'paygent_mb' );
		$gateway->update_status = 'yes';
		$order                  = $this->order( 'paygent_mb' );
		$this->apply( $order, '5001', '20' );
		$this->paygent->during_inquiry = function () use ( $order ) {
			wc_get_order( $order->get_id() )->update_status( 'completed', 'By another request.' );
		};

		$output = $this->visit( $gateway, $order );

		$this->assertTrue( $this->reload( $order )->has_status( 'completed' ) );
		$this->assertSame( 1, substr_count( $this->notes( $order ), 'Order status changed' ) );
		$this->assertStringNotContainsString( 'We are confirming your payment', $output );
	}

	public function test_order_processed_by_a_notice_gets_its_ids_from_paygent(): void {
		$gateway                = $this->gateway( 'paygent_mb' );
		$gateway->update_status = 'yes';
		$order                  = $this->order( 'paygent_mb' );
		$this->apply( $order, '5001', '20' );
		$order->update_status( 'processing' );

		$this->visit( $gateway, $order, array( 'payment_id' => '9999' ) );

		$order = $this->reload( $order );
		$this->assertSame( '5001', $order->get_transaction_id() );
		$this->assertCount( 1, $order->get_meta( 'payment_id', false ) );
		$this->assertSame( '5001', $order->get_meta( 'payment_id' ) );
		$this->assertTrue( $order->has_status( 'completed' ), 'The completed setting still applies.' );
	}

	public function test_order_processed_by_a_notice_stays_quiet_when_it_is_not_confirmed(): void {
		$gateway                         = $this->gateway( 'paygent_mb' );
		$order                           = $this->order( 'paygent_mb' );
		$this->paygent->responses['094'] = Fake_Paygent::error( 'P010' );
		$this->apply( $order, '5001', '20' );
		$order->update_status( 'processing' );

		$output = $this->visit( $gateway, $order );

		$order = $this->reload( $order );
		$this->assertTrue( $order->has_status( 'processing' ) );
		$this->assertSame( '', $output );
		$this->assertStringNotContainsString( 'confirmed', $this->notes( $order ) );
		$this->assertCount( 0, $this->scheduled( $order ) );
	}

	/**
	 * Paygent can know a Paidy payment later than the customer is back.
	 */
	public function test_paidy_order_processed_by_a_notice_before_the_automatic_check_gets_its_ids(): void {
		$gateway = $this->gateway( 'paygent_paidy' );
		$order   = $this->order( 'paygent_paidy' );
		$this->visit( $gateway, $order );
		$this->assertCount( 1, $this->scheduled( $order ) );

		$this->apply( $order, '5001', '20', array( 'paidy_payment_id' => 'pay_1' ) );
		$this->reload( $order )->update_status( 'processing' );
		\WC_Paygent_Payment_Verifier::run_scheduled_check( $order->get_id() );

		$order = $this->reload( $order );
		$this->assertTrue( $order->has_status( 'processing' ) );
		$this->assertSame( 'pay_1', $order->get_transaction_id() );
		$this->assertSame( '5001', $order->get_meta( '_paygent_payment_id' ) );
	}

	public static function products_of_paidy_orders(): array {
		return array(
			'completed by the store' => array( false ),
			'completed right away'   => array( true ),
		);
	}

	/**
	 * @dataProvider products_of_paidy_orders
	 */
	public function test_sale_of_a_completed_paidy_order_is_sent_for_the_confirmed_payment( bool $is_virtual ): void {
		$gateway = $this->gateway( 'paygent_paidy' );
		$order   = $this->order( 'paygent_paidy', 1000, $is_virtual );
		$this->apply( $order, '5001', '20', array( 'paidy_payment_id' => 'pay_1' ) );

		$this->visit( $gateway, $order );
		$this->assertSame( $is_virtual ? 'completed' : 'processing', $this->reload( $order )->get_status() );
		$this->reload( $order )->update_status( 'completed' );

		$this->assertSame( array( '094', '094', '341' ), $this->paygent->kinds() );
		$this->assertSame( '5001', $this->paygent->sent[2]['data']['payment_id'] );
		$this->assertTrue( $this->reload( $order )->has_status( 'completed' ) );
		$this->assertStringContainsString( 'Success this order set to sale', $this->notes( $order ) );
	}

	/**
	 * The sale would capture the amount that was authorized, not the new total.
	 */
	public function test_paidy_order_with_a_changed_total_goes_back_on_hold_when_completed(): void {
		$gateway = $this->gateway( 'paygent_paidy' );
		$order   = $this->order( 'paygent_paidy' );
		$this->apply( $order, '5001', '20', array( 'paidy_payment_id' => 'pay_1' ) );
		$this->visit( $gateway, $order );
		$order = $this->reload( $order );
		$order->set_total( '800' );
		$order->save();

		$order->update_status( 'completed' );

		$this->assertSame( array( '094', '094' ), $this->paygent->kinds() );
		$this->assertSame( 'on-hold', $this->reload( $order )->get_status() );
		$this->assertStringContainsString( 'does not match this order (payment_amount)', $this->notes( $order ) );
	}

	/**
	 * The customer comes back, the store completes the order and refunds it twice.
	 */
	public function test_paidy_payment_is_named_the_same_way_from_the_return_to_the_refunds(): void {
		$gateway = $this->gateway( 'paygent_paidy' );
		$order   = $this->order( 'paygent_paidy' );
		$this->apply( $order, '5001', '20', array( 'paidy_payment_id' => 'pay_1' ) );
		$this->visit( $gateway, $order );
		$this->reload( $order )->update_status( 'completed' );

		$this->paygent->sent             = array();
		$this->paygent->responses['342'] = array(
			'result'       => '0',
			'result_array' => array( array( 'payment_id' => '5002' ) ),
		);
		$this->assertTrue( $gateway->process_refund( $order->get_id(), '300' ) );
		$this->assertTrue( $gateway->process_refund( $order->get_id(), '700' ) );

		$this->assertSame( array( '342', '342' ), $this->paygent->kinds() );
		$this->assertSame( array( '5001', '5002' ), array_column( array_column( $this->paygent->sent, 'data' ), 'payment_id' ) );
		$this->assertSame( array( '', '' ), array_column( array_column( $this->paygent->sent, 'data' ), 'trading_id' ) );
		$this->assertSame( array( '300', '700' ), array_column( array_column( $this->paygent->sent, 'data' ), 'amount' ) );
		$this->assertSame( 'pay_1', $this->reload( $order )->get_transaction_id() );
	}

	public function test_processing_paidy_order_with_a_transaction_id_is_left_alone(): void {
		$gateway = $this->gateway( 'paygent_paidy' );
		$order   = $this->order( 'paygent_paidy' );
		$this->apply( $order, '5001', '20', array( 'paidy_payment_id' => 'pay_1' ) );
		$order->set_transaction_id( 'pay_0' );
		$order->update_status( 'processing' );

		$this->visit( $gateway, $order );

		$this->assertSame( array(), $this->paygent->sent );
		$this->assertSame( 'pay_0', $this->reload( $order )->get_transaction_id() );
	}

	public function test_automatic_check_comes_back_when_another_check_is_still_running(): void {
		$this->gateway( 'paygent_paypay' );
		$order = $this->order( 'paygent_paypay' );
		$this->apply( $order, '5001', '20' );
		$get_name = new \ReflectionMethod( \WC_Paygent_Payment_Verifier::class, 'get_lock_name' );
		$get_name->setAccessible( true );
		$other_request = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', $other_request->get_var( $other_request->prepare( 'SELECT GET_LOCK( %s, 0 )', $get_name->invoke( null, $order->get_id() ) ) ) );

		\WC_Paygent_Payment_Verifier::run_scheduled_check( $order->get_id() );
		$other_request->close();

		$this->assertSame( array(), $this->paygent->sent );
		$this->assertCount( 1, $this->scheduled( $order ) );
		\WC_Paygent_Payment_Verifier::run_scheduled_check( $order->get_id() );
		$this->assertTrue( $this->reload( $order )->has_status( 'processing' ) );
	}
}
