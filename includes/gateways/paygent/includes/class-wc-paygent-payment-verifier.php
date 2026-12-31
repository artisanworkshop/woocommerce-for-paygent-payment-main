<?php
/**
 * Paygent payment verification for customers returning to the store.
 *
 * @package PaygentForWooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Confirms with Paygent that an order was paid before the order moves forward.
 *
 * The values on the return URL come from the customer's browser, so they only
 * serve as hints for the inquiry. An order is completed when the payment that
 * Paygent reports has the payment type, trading ID and amount of the order's
 * own application, and a status that means "paid" for that payment method.
 *
 * Gateways that use this class provide two methods:
 * - get_payment_verification_rule( $order ): array with
 *     'payment_type'   int      Paygent payment type.
 *     'statuses'       string[] Payment statuses that count as paid.
 *     'telegram_kinds' string[] Telegram kinds of the gateway's applications.
 *     'trading_id'     string   Optional. Trading ID of gateways that send no
 *                               application telegram of their own (Paidy).
 * - complete_verified_payment( $order, $payment ): moves the order forward.
 *     $payment has 'payment_id', 'running_id', 'trading_id' and 'inquiry'
 *     (the inquiry response), all taken from Paygent.
 */
class WC_Paygent_Payment_Verifier {

	/**
	 * Action Scheduler hook of the automatic checks.
	 */
	const CHECK_HOOK = 'wc_paygent_check_payment';

	/**
	 * Order meta with the applications accepted by Paygent.
	 */
	const APPLICATIONS_META = '_paygent_applications';

	/**
	 * Order meta with the progress of the checks. Its payment ID hint comes from
	 * the customer's browser and is not verified; nothing else may read it.
	 */
	const STATE_META = '_paygent_payment_check';

	/**
	 * Seconds until each automatic check, counted from the check before it: 1, 5
	 * and 20 minutes after the first one. WooCommerce cancels unpaid orders after
	 * 60 minutes by default.
	 */
	const CHECK_DELAYS = array( 60, 240, 900 );

	/**
	 * Seconds in which page views do not send another inquiry.
	 */
	const PAGE_VIEW_INTERVAL = 10;

	/**
	 * Number of applications kept per order.
	 */
	const MAX_APPLICATIONS = 5;

	/**
	 * Payment and running statuses that can no longer become a payment.
	 */
	const CLOSED_STATUSES = array( '11', '12', '15', '16', '32', '33', '40', '50', '60', '61', '62' );

	/**
	 * Register the callback of the automatic checks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::CHECK_HOOK, array( __CLASS__, 'run_scheduled_check' ) );
	}

	/**
	 * Record an application that Paygent accepted for an order.
	 *
	 * The order ID is part of the record because Subscriptions copies order meta
	 * to other orders; a copied record never counts for the order that got it.
	 *
	 * @param WC_Order $order         Order object.
	 * @param string   $telegram_kind Telegram kind of the application.
	 * @param string   $trading_id    Trading ID sent.
	 * @param mixed    $amount        Amount sent.
	 * @param array    $response_row  First row of the response.
	 * @return void
	 */
	public static function record_application( $order, $telegram_kind, $trading_id, $amount, $response_row ) {
		$applications   = self::get_own_applications( $order );
		$applications[] = array(
			'order_id'      => $order->get_id(),
			'telegram_kind' => (string) $telegram_kind,
			'trading_id'    => (string) $trading_id,
			'amount'        => (string) $amount,
			'order_total'   => (string) $order->get_total(),
			'payment_id'    => isset( $response_row['payment_id'] ) ? (string) $response_row['payment_id'] : '',
			'running_id'    => isset( $response_row['running_id'] ) ? (string) $response_row['running_id'] : '',
		);
		$order->update_meta_data( self::APPLICATIONS_META, array_slice( $applications, -self::MAX_APPLICATIONS ) );
		// A new application starts the automatic checks over.
		$order->delete_meta_data( self::STATE_META );
		$order->save_meta_data();
	}

	/**
	 * Check the payment when the customer is back on the order received page.
	 *
	 * @param object $gateway  Payment gateway.
	 * @param int    $order_id Order ID.
	 * @return void
	 */
	public static function handle_return( $gateway, $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::needs_check( $order, $gateway ) ) {
			return;
		}
		if ( ! self::check( $gateway, $order->get_id(), self::get_payment_id_hint() ) ) {
			wc_print_notice( esc_html__( 'We are confirming your payment. If your order is not updated after a while, please contact the store.', 'woocommerce-for-paygent-payment-main' ), 'notice' );
		}
	}

	/**
	 * Run an automatic check.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function run_scheduled_check( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		// The hook runs outside the checkout, so the gateway is looked up here.
		$gateways = WC()->payment_gateways()->payment_gateways();
		$gateway  = $gateways[ $order->get_payment_method() ] ?? null;
		if ( $gateway && is_callable( array( $gateway, 'complete_verified_payment' ) ) ) {
			self::check( $gateway, $order->get_id(), '', true );
		}
	}

	/**
	 * Inquire about the payment and move the order forward when it is confirmed.
	 *
	 * @param object $gateway         Payment gateway.
	 * @param int    $order_id        Order ID.
	 * @param string $payment_id_hint Unverified payment ID from the return URL.
	 * @param bool   $is_scheduled    Whether this is an automatic check.
	 * @return bool False while the order waits for its payment.
	 */
	private static function check( $gateway, $order_id, $payment_id_hint, $is_scheduled = false ) {
		// A page view, a reload and an automatic check can overlap.
		if ( ! self::lock( $order_id ) ) {
			if ( $is_scheduled ) {
				// The state still says that a check is queued.
				as_schedule_single_action( time() + self::CHECK_DELAYS[0], self::CHECK_HOOK, array( $order_id ), 'wc-paygent' );
			}
			return false;
		}
		try {
			$order = self::get_fresh_order( $order_id );
			if ( ! $order || ! self::needs_check( $order, $gateway ) ) {
				return true;
			}

			$state = self::get_state( $order );
			if ( ! $is_scheduled && time() - $state['checked_at'] < self::PAGE_VIEW_INTERVAL ) {
				return ! self::is_unpaid( $order );
			}
			if ( '' !== $payment_id_hint ) {
				$state['payment_id_hint'] = $payment_id_hint;
			}
			$order_total = $order->get_total();
			$result      = self::inquire( $gateway, $order, $state['payment_id_hint'] );

			// A payment notice from Paygent or a change of the order may have been
			// saved while the inquiry was running.
			$order = self::get_fresh_order( $order_id );
			if ( ! $order || ! self::needs_check( $order, $gateway ) ) {
				return true;
			}
			if ( isset( $result['payment'] ) && self::is_same_amount( $order_total, $order->get_total() ) ) {
				self::complete( $gateway, $order, $result['payment'] );
				return true;
			}
			if ( self::is_unpaid( $order ) ) {
				self::keep_waiting( $order, $state, $result, $is_scheduled );
				return false;
			}
			self::save_state( $order, $state );
			return true;
		} finally {
			self::unlock( $order_id );
		}
	}

	/**
	 * Inquire about the payment of an unpaid order after a payment notice.
	 *
	 * Unlike the customer's return, anyone can cause this check. It leaves no
	 * trace on the order unless the payment is confirmed, so that it cannot use
	 * up the automatic checks that follow the return.
	 *
	 * @param object $gateway    Payment gateway.
	 * @param int    $order_id   Order ID.
	 * @param string $payment_id Unverified payment ID from the notice.
	 * @return array Empty when nothing is left to do, otherwise a failure().
	 */
	public static function check_notice( $gateway, $order_id, $payment_id ) {
		if ( ! self::lock( $order_id ) ) {
			return self::failure( 'locked', true );
		}
		try {
			$order = self::get_fresh_order( $order_id );
			if ( ! $order || ! self::needs_check( $order, $gateway ) ) {
				return array();
			}
			$order_total = $order->get_total();
			$result      = self::inquire( $gateway, $order, $payment_id );

			$order = self::get_fresh_order( $order_id );
			if ( ! $order || ! self::needs_check( $order, $gateway ) ) {
				return array();
			}
			if ( ! isset( $result['payment'] ) ) {
				return $result;
			}
			if ( ! self::is_same_amount( $order_total, $order->get_total() ) ) {
				return self::mismatch( 'order_total' );
			}
			self::complete( $gateway, $order, $result['payment'] );
			return array();
		} finally {
			self::unlock( $order_id );
		}
	}

	/**
	 * Move an unpaid order forward when an answer about a payment (094) matches it.
	 *
	 * The caller holds the lock and has read the order after the inquiry.
	 *
	 * @param object   $gateway Payment gateway.
	 * @param WC_Order $order   Order object.
	 * @param array    $row     Inquiry response.
	 * @return array Empty when the order moved forward, otherwise a failure().
	 */
	public static function confirm_payment( $gateway, $order, $row ) {
		$rule    = $gateway->get_payment_verification_rule( $order );
		$failure = array();
		foreach ( self::get_applications_to_check( $order, $rule, (string) ( $row['payment_id'] ?? '' ) ) as $application ) {
			if ( '120' === $application['telegram_kind'] ) {
				continue;
			}
			$result = self::match_one_time( $order, $rule, $application, $row );
			if ( isset( $result['payment'] ) ) {
				self::complete( $gateway, $order, $result['payment'] );
				return array();
			}
			// The reason of the application that the payment belongs to says the most.
			if ( ! $failure || (string) ( $row['payment_id'] ?? '' ) === $application['payment_id'] ) {
				$failure = $result;
			}
		}
		return $failure ? $failure : self::mismatch( 'trading_id' );
	}

	/**
	 * Move the order forward with a payment that Paygent confirmed.
	 *
	 * @param object   $gateway Payment gateway.
	 * @param WC_Order $order   Order object.
	 * @param array    $payment Confirmed payment.
	 * @return void
	 */
	private static function complete( $gateway, $order, $payment ) {
		$order->update_meta_data(
			self::STATE_META,
			array(
				'order_id'     => $order->get_id(),
				'is_confirmed' => true,
			)
		);
		// WooCommerce sets no paid date when an order without shipping goes to
		// processing, and is_unpaid() relies on the date.
		if ( ! $order->get_date_paid( 'edit' ) ) {
			$order->set_date_paid( time() );
		}
		$gateway->complete_verified_payment( $order, $payment );
	}

	/**
	 * Leave the order as it is, note the reason and schedule the next check.
	 *
	 * @param WC_Order $order        Order object.
	 * @param array    $state        Progress of the checks.
	 * @param array    $result       Result of inquire().
	 * @param bool     $is_scheduled Whether this is an automatic check.
	 * @return void
	 */
	private static function keep_waiting( $order, $state, $result, $is_scheduled ) {
		$reason = $result['reason'] ?? __( 'the order changed during the check', 'woocommerce-for-paygent-payment-main' );
		$retry  = $result['retry'] ?? true;

		if ( $is_scheduled ) {
			$state['is_queued'] = false;
		}
		if ( $retry && ! $state['is_queued'] && isset( self::CHECK_DELAYS[ $state['queued_checks'] ] ) ) {
			$delay = self::CHECK_DELAYS[ $state['queued_checks'] ];
			if ( as_schedule_single_action( time() + $delay, self::CHECK_HOOK, array( $order->get_id() ), 'wc-paygent' ) ) {
				$state['is_queued'] = true;
				++$state['queued_checks'];
			}
		}

		$is_waiting = $retry && $state['is_queued'];
		$note_key   = ( $is_waiting ? 'waiting:' : 'stopped:' ) . $reason;
		if ( $note_key !== $state['note'] ) {
			if ( $is_waiting ) {
				// translators: %s: reason.
				$note = __( 'Paygent has not confirmed the payment for this order yet (%s). The order status was left unchanged. The payment will be checked again automatically.', 'woocommerce-for-paygent-payment-main' );
			} else {
				// translators: %s: reason.
				$note = __( 'The payment for this order could not be confirmed at Paygent (%s). The order status was left unchanged. Please check the payment on the Paygent admin site.', 'woocommerce-for-paygent-payment-main' );
			}
			$order->add_order_note( sprintf( $note, $reason ) );
		}

		$state['note'] = $note_key;
		self::save_state( $order, $state );
	}

	/**
	 * Save the progress after an inquiry.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $state Progress of the checks.
	 * @return void
	 */
	private static function save_state( $order, $state ) {
		$state['checked_at'] = time();
		$order->update_meta_data( self::STATE_META, $state );
		$order->save_meta_data();
	}

	/**
	 * Look for a payment of the order at Paygent.
	 *
	 * @param object   $gateway         Payment gateway.
	 * @param WC_Order $order           Order object.
	 * @param string   $payment_id_hint Unverified payment ID from the return URL.
	 * @return array 'payment' when a payment is confirmed, otherwise 'reason' and
	 *               'retry' (whether a later check can still confirm it).
	 */
	private static function inquire( $gateway, $order, $payment_id_hint ) {
		$rule    = $gateway->get_payment_verification_rule( $order );
		$failure = null;
		foreach ( self::get_applications_to_check( $order, $rule, $payment_id_hint ) as $application ) {
			if ( '120' === $application['telegram_kind'] ) {
				$result = self::inquire_recurring( $gateway, $order, $rule, $application, $payment_id_hint );
			} else {
				$result = self::inquire_one_time( $gateway, $order, $rule, $application );
			}
			if ( isset( $result['payment'] ) ) {
				return $result;
			}
			// Prefer the reason that can still change.
			if ( ! $failure || ( $result['retry'] && ! $failure['retry'] ) ) {
				$failure = $result;
			}
		}
		return $failure ?? self::failure( __( 'no application for this order is recorded', 'woocommerce-for-paygent-payment-main' ), false );
	}

	/**
	 * Inquire about a one-time payment (094).
	 *
	 * @param object   $gateway     Payment gateway.
	 * @param WC_Order $order       Order object.
	 * @param array    $rule        Verification rule of the gateway.
	 * @param array    $application Application to check.
	 * @return array See inquire().
	 */
	private static function inquire_one_time( $gateway, $order, $rule, $application ) {
		$row = self::send_inquiry(
			$gateway,
			$order,
			'094',
			array(
				'payment_id' => $application['payment_id'],
				'trading_id' => $application['trading_id'],
			)
		);
		return isset( $row['reason'] ) ? $row : self::match_one_time( $order, $rule, $application, $row );
	}

	/**
	 * Compare an answer about a one-time payment (094) with an application.
	 *
	 * @param WC_Order $order       Order object.
	 * @param array    $rule        Verification rule of the gateway.
	 * @param array    $application Application to check.
	 * @param array    $row         Inquiry response.
	 * @return array See inquire().
	 */
	private static function match_one_time( $order, $rule, $application, $row ) {
		$mismatch = self::find_mismatch( $order, $application, $row );
		if ( ! $mismatch && (int) ( $row['payment_type'] ?? 0 ) !== $rule['payment_type'] ) {
			$mismatch = 'payment_type';
		}
		if ( ! $mismatch && ( '' === (string) ( $row['payment_id'] ?? '' ) || ( '' !== $application['payment_id'] && (string) $row['payment_id'] !== $application['payment_id'] ) ) ) {
			$mismatch = 'payment_id';
		}
		if ( $mismatch ) {
			return self::mismatch( $mismatch );
		}

		$status = (string) ( $row['payment_status'] ?? '' );
		if ( ! in_array( $status, $rule['statuses'], true ) ) {
			return self::status_failure( $status );
		}
		return array(
			'payment' => array(
				'payment_id' => (string) $row['payment_id'],
				'running_id' => '',
				'trading_id' => $application['trading_id'],
				'inquiry'    => $row,
			),
		);
	}

	/**
	 * Inquire about a recurring carrier contract (125).
	 *
	 * @param object   $gateway         Payment gateway.
	 * @param WC_Order $order           Order object.
	 * @param array    $rule            Verification rule of the gateway.
	 * @param array    $application     Application to check.
	 * @param string   $payment_id_hint Unverified payment ID from the return URL.
	 * @return array See inquire().
	 */
	private static function inquire_recurring( $gateway, $order, $rule, $application, $payment_id_hint ) {
		$row = self::send_inquiry(
			$gateway,
			$order,
			'125',
			array(
				'running_id' => $application['running_id'],
				'trading_id' => $application['trading_id'],
			)
		);
		if ( isset( $row['reason'] ) ) {
			return $row;
		}

		$mismatch = self::find_mismatch( $order, $application, $row );
		if ( ! $mismatch && (string) ( $row['running_id'] ?? '' ) !== $application['running_id'] ) {
			$mismatch = 'running_id';
		}
		if ( $mismatch ) {
			return self::mismatch( $mismatch );
		}

		$status = (string) ( $row['running_status'] ?? '' );
		if ( '20' !== $status ) {
			return self::status_failure( $status );
		}

		// The contract is confirmed. The payment of the first month only adds its
		// ID, and au creates that payment later.
		$first_payment = self::send_inquiry(
			$gateway,
			$order,
			'094',
			array(
				'payment_id' => $payment_id_hint,
				'trading_id' => $application['trading_id'],
			)
		);
		$is_own        = (int) ( $first_payment['payment_type'] ?? 0 ) === $rule['payment_type']
			&& (string) ( $first_payment['trading_id'] ?? '' ) === $application['trading_id']
			&& (string) ( $first_payment['running_id'] ?? '' ) === $application['running_id'];
		return array(
			'payment' => array(
				'payment_id' => $is_own ? (string) ( $first_payment['payment_id'] ?? '' ) : '',
				'running_id' => $application['running_id'],
				'trading_id' => $application['trading_id'],
				'inquiry'    => $row,
			),
		);
	}

	/**
	 * Send an inquiry telegram.
	 *
	 * @param object   $gateway       Payment gateway.
	 * @param WC_Order $order         Order object.
	 * @param string   $telegram_kind Telegram kind.
	 * @param array    $send_data     Send data.
	 * @return array First row of the response, or a failure(). 'is_unknown' tells
	 *               whether Paygent answered that there is no such payment (13001).
	 */
	public static function send_inquiry( $gateway, $order, $telegram_kind, $send_data ) {
		$response = $gateway->paygent_request->send_paygent_request( $gateway->test_mode, $order, $telegram_kind, $send_data, $gateway->debug );
		if ( ! isset( $response['result'] ) || '0' !== (string) $response['result'] ) {
			$code = sanitize_text_field( $response['responseCode'] ?? '' );
			// translators: %s: Paygent error code.
			$failure = self::failure( sprintf( __( 'inquiry error: %s', 'woocommerce-for-paygent-payment-main' ), $code ), true );
			return array_merge( $failure, array( 'is_unknown' => '13001' === $code ) );
		}
		// An inquiry without a match can be answered with result 0 and no data.
		if ( empty( $response['result_array'][0] ) || ! is_array( $response['result_array'][0] ) ) {
			$failure = self::failure( __( 'no payment was found', 'woocommerce-for-paygent-payment-main' ), true );
			return array_merge( $failure, array( 'is_unknown' => false ) );
		}
		return $response['result_array'][0];
	}

	/**
	 * Compare the values that every inquiry response shares with the application.
	 *
	 * @param WC_Order $order       Order object.
	 * @param array    $application Application to check.
	 * @param array    $row         Inquiry response.
	 * @return string Name of the first field that differs, or an empty string.
	 */
	private static function find_mismatch( $order, $application, $row ) {
		if ( (string) ( $row['trading_id'] ?? '' ) !== $application['trading_id'] ) {
			return 'trading_id';
		}
		if ( ! self::is_same_amount( $row['payment_amount'] ?? '', $application['amount'] ) ) {
			return 'payment_amount';
		}
		// The cart can change after the application while the order stays the same.
		if ( ! self::is_same_amount( $order->get_total(), $application['order_total'] ) ) {
			return 'order_total';
		}
		return '';
	}

	/**
	 * Applications whose payment can belong to the order, latest first.
	 *
	 * @param WC_Order $order           Order object.
	 * @param array    $rule            Verification rule of the gateway.
	 * @param string   $payment_id_hint Unverified payment ID from the return URL.
	 * @return array
	 */
	private static function get_applications_to_check( $order, $rule, $payment_id_hint ) {
		$applications = array();
		foreach ( array_reverse( self::get_own_applications( $order ) ) as $application ) {
			// The customer can apply with one payment method and then pay with another.
			if ( in_array( $application['telegram_kind'], $rule['telegram_kinds'], true ) ) {
				$applications[] = $application;
			}
		}
		if ( ! $applications ) {
			// Paidy sends no application, and orders placed before this record was
			// introduced only have the trading ID.
			$applications = array(
				array(
					'telegram_kind' => '',
					'trading_id'    => (string) ( $rule['trading_id'] ?? $order->get_meta( '_paygent_order_id' ) ),
					'amount'        => (string) $order->get_total(),
					'order_total'   => (string) $order->get_total(),
					'payment_id'    => '',
					'running_id'    => '',
				),
			);
		}

		$to_check = array();
		foreach ( $applications as $application ) {
			if ( '120' === $application['telegram_kind'] ) {
				$is_usable = '' !== $application['running_id'];
			} elseif ( '' !== $application['payment_id'] ) {
				$is_usable = true;
			} else {
				// Only the trading ID ties such a payment to the order. The hint
				// tells several payments with that trading ID apart. A trading ID
				// from the rule is made from the order ID and never copied.
				$is_usable                 = isset( $rule['trading_id'] ) || self::is_trading_id_of_order( $application['trading_id'], $order );
				$application['payment_id'] = $payment_id_hint;
			}
			if ( $is_usable ) {
				$to_check[] = $application;
			}
		}
		return $to_check;
	}

	/**
	 * Applications recorded for this very order, oldest first.
	 *
	 * @param WC_Order $order Order object.
	 * @return array
	 */
	public static function get_own_applications( $order ) {
		$own          = array();
		$applications = $order->get_meta( self::APPLICATIONS_META );
		foreach ( is_array( $applications ) ? $applications : array() as $application ) {
			if ( isset( $application['order_id'] ) && (int) $application['order_id'] === $order->get_id() ) {
				$own[] = $application;
			}
		}
		return $own;
	}

	/**
	 * Whether a trading ID was made for the order: a prefix and the order ID.
	 *
	 * Subscriptions copies the trading ID of an earlier order to its renewals.
	 * The end of a copied value can look right by chance ("shop2" and order 20
	 * for order 220), so a renewal needs a recorded application.
	 *
	 * @param string   $trading_id Trading ID.
	 * @param WC_Order $order      Order object.
	 * @return bool
	 */
	private static function is_trading_id_of_order( $trading_id, $order ) {
		if ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) && ! self::get_own_applications( $order ) ) {
			return false;
		}
		$order_id = (string) $order->get_id();
		return substr( $trading_id, -strlen( $order_id ) ) === $order_id;
	}

	/**
	 * Whether the order has something to learn from an inquiry.
	 *
	 * A payment notice from Paygent can move the order to processing before the
	 * customer is back. The notice handler stores no IDs, so an order with an
	 * application of its own is still checked once to add them. Paidy orders have
	 * no application; they are checked while the transaction ID is missing.
	 *
	 * @param WC_Order $order   Order object.
	 * @param object   $gateway Payment gateway.
	 * @return bool
	 */
	private static function needs_check( $order, $gateway ) {
		if ( ! $order instanceof WC_Order || $order->get_payment_method() !== $gateway->id ) {
			return false;
		}
		if ( self::is_unpaid( $order ) ) {
			return true;
		}
		if ( ! $order->has_status( 'processing' ) || self::get_state( $order )['is_confirmed'] ) {
			return false;
		}
		return array() !== self::get_own_applications( $order )
			|| ( isset( $gateway->get_payment_verification_rule( $order )['trading_id'] ) && '' === $order->get_transaction_id() );
	}

	/**
	 * Whether the order still waits for its payment.
	 *
	 * An order that was paid once keeps its paid date. It is left alone, for
	 * example when the store cancelled it or a capture failure put it on hold.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	public static function is_unpaid( $order ) {
		return $order->has_status( array( 'pending', 'on-hold', 'failed', 'cancelled' ) ) && ! $order->get_date_paid( 'edit' );
	}

	/**
	 * Progress of the checks of the order.
	 *
	 * @param WC_Order $order Order object.
	 * @return array
	 */
	private static function get_state( $order ) {
		$default = array(
			'order_id'        => $order->get_id(),
			'checked_at'      => 0,
			'is_queued'       => false,
			'queued_checks'   => 0,
			'note'            => '',
			'payment_id_hint' => '',
			'is_confirmed'    => false,
		);
		$state   = $order->get_meta( self::STATE_META );
		if ( ! is_array( $state ) || ! isset( $state['order_id'] ) || (int) $state['order_id'] !== $order->get_id() ) {
			return $default;
		}
		return array_merge( $default, $state );
	}

	/**
	 * Payment ID on the return URL. It is not verified.
	 *
	 * @return string
	 */
	private static function get_payment_id_hint() {
		// Bank Net may send its result by POST.
		$value = $_GET['payment_id'] ?? $_POST['payment_id'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Matched against a strict pattern below.
		return is_string( $value ) && preg_match( '/\A[0-9]{1,18}\z/', $value ) ? $value : '';
	}

	/**
	 * Store the ID of the confirmed payment of an order.
	 *
	 * The order ID goes with it, because Subscriptions copies order meta to
	 * other orders. The caller saves the order.
	 *
	 * @param WC_Order $order      Order object.
	 * @param string   $payment_id Payment ID at Paygent.
	 */
	public static function set_confirmed_payment_id( $order, $payment_id ) {
		$order->update_meta_data( '_paygent_payment_id', $payment_id );
		$order->update_meta_data( '_paygent_payment_order_id', $order->get_id() );
	}

	/**
	 * Get the ID of the confirmed payment of an order.
	 *
	 * @param WC_Order $order Order object.
	 * @return string Empty when no payment of this order was confirmed.
	 */
	public static function get_confirmed_payment_id( $order ) {
		if ( (int) $order->get_meta( '_paygent_payment_order_id' ) !== $order->get_id() ) {
			return '';
		}
		return (string) $order->get_meta( '_paygent_payment_id' );
	}

	/**
	 * Whether two amounts are the same. Paygent answers with strings.
	 *
	 * @param mixed $amount Amount.
	 * @param mixed $other  Other amount.
	 * @return bool
	 */
	public static function is_same_amount( $amount, $other ) {
		return is_numeric( $amount ) && is_numeric( $other ) && abs( (float) $amount - (float) $other ) < 0.001;
	}

	/**
	 * Result for a payment that is not confirmed.
	 *
	 * @param string $reason Reason for the order note.
	 * @param bool   $retry  Whether a later check can still confirm it.
	 * @return array
	 */
	private static function failure( $reason, $retry ) {
		return array(
			'reason' => $reason,
			'retry'  => $retry,
		);
	}

	/**
	 * Result for a payment that does not belong to the application.
	 *
	 * @param string $field Field that differs.
	 * @return array
	 */
	private static function mismatch( $field ) {
		// translators: %s: field name.
		return self::failure( sprintf( __( 'the payment does not match this order: %s', 'woocommerce-for-paygent-payment-main' ), $field ), false );
	}

	/**
	 * Result for a payment whose status does not mean "paid".
	 *
	 * @param string $status Payment or running status.
	 * @return array
	 */
	private static function status_failure( $status ) {
		// translators: %s: Paygent status code.
		return self::failure( sprintf( __( 'status at Paygent: %s', 'woocommerce-for-paygent-payment-main' ), '' === $status ? 'unknown' : $status ), ! in_array( $status, self::CLOSED_STATUSES, true ) );
	}

	/**
	 * Read the order again, without the copies cached in this request.
	 *
	 * @param int $order_id Order ID.
	 * @return WC_Order|false
	 */
	public static function get_fresh_order( $order_id ) {
		clean_post_cache( $order_id );
		// Only the HPOS data store has this method; others ignore the call.
		WC_Data_Store::load( 'order' )->clear_cached_data( array( $order_id ) );
		if ( class_exists( \Automattic\WooCommerce\Caches\OrderCache::class ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
		}
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$order->read_meta_data( true );
		}
		return $order;
	}

	/**
	 * Wait for other checks of the same order to finish.
	 *
	 * @param int $order_id Order ID.
	 * @return bool False when another check is still running.
	 */
	public static function lock( $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress has no API for database locks.
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', self::get_lock_name( $order_id ) ) );
		// NULL means that the database cannot lock; the check still runs then.
		return '0' !== $result;
	}

	/**
	 * Release the lock of an order.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function unlock( $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress has no API for database locks.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::get_lock_name( $order_id ) ) );
	}

	/**
	 * Lock name of an order. Locks are shared by the whole database server.
	 *
	 * @param int $order_id Order ID.
	 * @return string
	 */
	private static function get_lock_name( $order_id ) {
		global $wpdb;
		return 'wc_paygent_' . md5( DB_NAME . $wpdb->prefix . $order_id );
	}
}
