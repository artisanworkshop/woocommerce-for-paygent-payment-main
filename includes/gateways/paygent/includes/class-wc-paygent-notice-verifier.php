<?php
/**
 * Verification of payment notices that do not come straight from Paygent.
 *
 * @package PaygentForWooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Checks payment notices with an inquiry to Paygent before they reach an order.
 *
 * Behind a CDN, a firewall or a load balancer a notice arrives from the address
 * of that service, and nothing in the request proves that Paygent sent it. Such
 * a notice only says that something may have happened to a payment. What happens
 * to the order depends on the answer to the inquiry:
 *
 * - A payment moves an unpaid order forward under the same rules as the return
 *   of the customer (WC_Paygent_Payment_Verifier).
 * - The end of a payment (canceled, expired, refunded) and its capture are only
 *   applied when it is the payment of that order.
 *
 * Customers know the IDs of their payments and can send a real notice again at
 * any time, so every result is applied once.
 *
 * Paygent never sends a notice again that was answered with "result=0". So a
 * notice about an unpaid order of this plugin ends in one of these ways: the
 * order changes, the result was applied before, an order note says why nothing
 * changed, a later check is scheduled, or Paygent does not know the payment.
 * Anyone can cause notes and checks, so both are limited: beyond the notes of a
 * day the reason goes to the log, and notices about payments that a paid order
 * does not know are only logged while there are too many of them.
 */
class WC_Paygent_Notice_Verifier {

	/**
	 * Action Scheduler hook of the later checks.
	 */
	const CHECK_HOOK = 'wc_paygent_check_notice';

	/**
	 * Order meta with the results that were applied to the order.
	 */
	const APPLIED_META = '_paygent_applied_notices';

	/**
	 * Start of the entries among them that count the notes of a day.
	 */
	const NOTE_PREFIX = 'note:';

	/**
	 * Number of applied results kept per order.
	 */
	const MAX_APPLIED = 50;

	/**
	 * Seconds until each later check, counted from the check before it.
	 */
	const CHECK_DELAYS = array( 60, 240, 900 );

	/**
	 * Seconds between two inquiries that notices about one order cause at once.
	 */
	const ORDER_INTERVAL = 10;

	/**
	 * Inquiries about payments that the order does not know stand in one line for
	 * the whole store, one per second. This many may be sent ahead of their turn,
	 * the others become later checks.
	 */
	const MAX_AHEAD = 30;

	/**
	 * Seconds after which an inquiry without a result is slow. All others then
	 * wait for a minute, so that they do not block the store.
	 */
	const SLOW_INQUIRY = 5;

	/**
	 * Payments of one order that wait for a later check of their own.
	 */
	const MAX_WAITING_PAYMENTS = 5;

	/**
	 * Notes per order and day about a payment that could not be confirmed. All
	 * payments that the order does not know count as one.
	 */
	const MAX_NOTES = 3;

	/**
	 * Result of settle() when the contract has to be inquired.
	 */
	const OPEN_CONTRACT = 'recurring contract';

	/**
	 * Paygent payment type of each gateway.
	 */
	const PAYMENT_TYPES = array(
		'paygent_atm'        => 1,
		'paygent_cc'         => 2,
		'paygent_mccc'       => 2,
		'paygent_cs'         => 3,
		'paygent_bn'         => 5,
		'paygent_mb'         => 6,
		'paygent_rakutenpay' => 17,
		'paygent_paidy'      => 22,
		'paygent_paypay'     => 26,
	);

	/**
	 * How far a payment has come. A status that is not listed is still open.
	 */
	const STAGES = array(
		'20' => 1, // Authorized.
		'21' => 1,
		'30' => 2, // Sold.
		'40' => 2,
		'41' => 2,
		'43' => 2,
		'44' => 2,
		'11' => 3, // Failed, expired or taken back.
		'12' => 3,
		'13' => 3,
		'15' => 3,
		'31' => 3,
		'32' => 3,
		'33' => 3,
		'50' => 3,
		'60' => 3,
		'61' => 3,
		'62' => 3,
	);

	/**
	 * Statuses of applications that ended without a payment.
	 */
	const UNPAID_ENDS = array( '11', '12', '13', '15' );

	/**
	 * Register the callback of the later checks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::CHECK_HOOK, array( __CLASS__, 'check' ), 10, 3 );
	}

	/**
	 * Take a notice from an unknown sender.
	 *
	 * Paygent waits for the answer to the notice, so at most one inquiry is sent
	 * before it. Everything else is left to a later check.
	 *
	 * @param array  $notice    Fields of the request.
	 * @param string $remote_ip Address of the sender, for the log.
	 * @return void
	 */
	public static function handle( $notice, $remote_ip = '' ) {
		$payment_id = ltrim( self::get_field( $notice, 'payment_id', '/\A[0-9]{1,18}\z/' ), '0' );
		$trading_id = self::get_field( $notice, 'trading_id', '/\A[0-9A-Za-z_-]{1,25}\z/' );
		$status     = self::get_field( $notice, 'payment_status', '/\A[0-9]{2}\z/' );
		$order      = self::find_order( $trading_id );
		$outcome    = 'not about an order of this plugin';
		if ( '' !== $payment_id && $order ) {
			$outcome = self::take( $order, $payment_id, $status );
		}
		wc_get_logger()->info(
			sprintf( 'Payment notice about payment "%1$s", trading ID "%2$s", status "%3$s": %4$s.', $payment_id, $trading_id, $status, $outcome ),
			array(
				'remote_ip' => $remote_ip,
				'source'    => 'paygent-endpoint',
			)
		);
	}

	/**
	 * Check a notice about an order at once, or schedule its check.
	 *
	 * @param WC_Order $order      Order object.
	 * @param string   $payment_id Payment ID from the notice.
	 * @param string   $status     Payment status from the notice, or empty.
	 * @return string What was done, for the log.
	 */
	private static function take( $order, $payment_id, $status ) {
		$order_id = $order->get_id();
		$is_known = self::is_known_payment( $order, $payment_id );
		if ( ! $is_known && self::get_line_length() >= self::MAX_AHEAD && ! WC_Paygent_Payment_Verifier::is_unpaid( $order ) ) {
			return 'not checked (too many notices, and the order is paid)';
		}
		if ( self::takes_several_telegrams( $order ) ) {
			$reason = 'several telegrams';
		} elseif ( ! self::allow_order( $order_id ) || ! self::allow_inquiry( $is_known ) ) {
			$reason = 'too many notices';
		} else {
			try {
				$reason = self::settle( $order_id, $payment_id, $status, false );
			} catch ( Throwable $thrown ) {
				// Paygent stops all notices of the merchant after five errors in a row.
				$reason = 'error: ' . $thrown->getMessage();
			}
		}
		if ( '' === $reason ) {
			return 'checked with Paygent';
		}
		self::schedule( $order_id, self::limit_waiting_payments( $order, $payment_id ), 1, self::CHECK_DELAYS[0], $is_known );
		return 'will be checked with Paygent later (' . $reason . ')';
	}

	/**
	 * Run a later check.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $payment_id Payment ID from the notice. Empty to check the order
	 *                           without it, see limit_waiting_payments().
	 * @param int    $attempt    Number of this check.
	 * @return void
	 * @throws Throwable What the check threw, so that Action Scheduler shows it.
	 */
	public static function check( $order_id, $payment_id, $attempt ) {
		$order = wc_get_order( $order_id );
		if ( ! self::is_supported( $order ) ) {
			return;
		}
		$is_known = self::is_known_payment( $order, $payment_id );
		if ( self::is_paused() ) {
			self::schedule( $order_id, $payment_id, $attempt, MINUTE_IN_SECONDS, $is_known );
			return;
		}

		$is_last      = $attempt >= count( self::CHECK_DELAYS );
		$has_contract = self::has_open_contract( $order );
		$error        = null;
		try {
			$reason = '' === $payment_id ? self::settle_order( $order, $is_last ) : self::settle( $order_id, $payment_id, '', $is_last );
			if ( self::OPEN_CONTRACT === $reason ) {
				$failure = self::inquire_order( $order, $payment_id );
				$reason  = $failure['reason'] ?? '';
				$is_last = $is_last || empty( $failure['retry'] );
			} elseif ( '' === $reason && $has_contract && '' !== $payment_id ) {
				// In case Paygent does not list the payments of a contract. The payment
				// may as well be invented, so only an inquiry without an answer counts.
				$failure = self::inquire_order( $order, '' );
				if ( $failure && ( 'locked' === $failure['reason'] || false === ( $failure['is_unknown'] ?? null ) ) ) {
					$reason = $failure['reason'];
				}
			}
		} catch ( Throwable $thrown ) {
			$error  = $thrown;
			$reason = 'error during the check';
		}
		if ( '' !== $reason && ! $is_last ) {
			self::schedule( $order_id, $payment_id, $attempt + 1, self::CHECK_DELAYS[ $attempt ], $is_known );
		} elseif ( '' !== $reason ) {
			$order = WC_Paygent_Payment_Verifier::get_fresh_order( $order_id );
			if ( $order ) {
				self::add_unconfirmed_note( $order, $payment_id, $reason );
			}
		}
		if ( $error ) {
			throw $error;
		}
	}

	/**
	 * Remember that a result was applied to the order.
	 *
	 * The order ID goes with it, because Subscriptions copies order meta to
	 * other orders.
	 *
	 * @param WC_Order $order  Order object.
	 * @param string   $result Payment ID and status, joined by a colon.
	 * @return void
	 */
	public static function remember( $order, $result ) {
		$today   = self::NOTE_PREFIX . gmdate( 'Ymd' );
		$applied = array_filter(
			self::get_applied( $order ),
			static function ( $entry ) use ( $today ) {
				// The notes of earlier days do not count any more.
				return 0 !== strpos( $entry, self::NOTE_PREFIX ) || 0 === strpos( $entry, $today );
			}
		);

		$applied[] = $result;
		$order->update_meta_data(
			self::APPLIED_META,
			array(
				'order_id' => $order->get_id(),
				'applied'  => array_slice( array_values( array_unique( $applied ) ), -self::MAX_APPLIED ),
			)
		);
		$order->save_meta_data();
	}

	/**
	 * Inquire about a payment once and apply the answer to the order.
	 *
	 * @param int    $order_id      Order ID.
	 * @param string $payment_id    Payment ID from the notice.
	 * @param string $notice_status Payment status from the notice, or empty in a later
	 *                              check. It only tells whether the answer is older
	 *                              than the notice.
	 * @param bool   $is_last       Whether no check follows this one.
	 * @return string Empty when nothing is left to do, otherwise why a later check is
	 *                needed.
	 */
	private static function settle( $order_id, $payment_id, $notice_status, $is_last ) {
		if ( ! WC_Paygent_Payment_Verifier::lock( $order_id ) ) {
			return 'another check is running';
		}
		try {
			$order = WC_Paygent_Payment_Verifier::get_fresh_order( $order_id );
			if ( ! self::is_supported( $order ) ) {
				return '';
			}
			// The payment ID alone finds the payment, also when the order prefix has
			// changed since the application.
			$started = microtime( true );
			$row     = WC_Paygent_Payment_Verifier::send_inquiry(
				self::get_gateway( $order ),
				$order,
				'094',
				array(
					'payment_id' => $payment_id,
					'trading_id' => '',
				)
			);
			if ( isset( $row['reason'] ) ) {
				self::pause_after_slow_inquiry( $started );
				return $row['is_unknown'] ? '' : $row['reason'];
			}

			// The order may have changed while the inquiry was running.
			$order         = WC_Paygent_Payment_Verifier::get_fresh_order( $order_id );
			$payment_order = self::find_order( (string) ( $row['trading_id'] ?? '' ) );
			if ( ! self::is_supported( $order ) || ! $payment_order || $payment_order->get_id() !== $order->get_id() || (string) ( $row['payment_id'] ?? '' ) !== $payment_id ) {
				return '';
			}
			if ( self::has_open_contract( $order ) ) {
				return self::OPEN_CONTRACT;
			}
			$status = (string) ( $row['payment_status'] ?? '' );
			$result = $payment_id . ':' . $status;
			if ( ! in_array( $result, self::get_applied( $order ), true ) ) {
				$reason = self::apply( $order, $row, $is_last );
				if ( '' !== $reason ) {
					return $reason;
				}
				self::remember( $order, $result );
			}
			// A later check only looks again at a payment that is still open. Its
			// status is on the order already, so the last check needs no other note.
			$stage     = self::STAGES[ $status ] ?? 0;
			$is_behind = '' === $notice_status ? 0 === $stage && ! $is_last : $stage < ( self::STAGES[ $notice_status ] ?? 0 );
			return $is_behind ? 'status ' . $status : '';
		} finally {
			WC_Paygent_Payment_Verifier::unlock( $order_id );
		}
	}

	/**
	 * Check an unpaid order without the payment ID of the notice.
	 *
	 * @param WC_Order $order   Order object.
	 * @param bool     $is_last Whether no check follows this one.
	 * @return string See settle(). Not empty while the order is unpaid, because the
	 *                notice may have been about a payment that this cannot find.
	 */
	private static function settle_order( $order, $is_last ) {
		if ( ! WC_Paygent_Payment_Verifier::is_unpaid( $order ) ) {
			return '';
		}
		$payment_id = self::get_current_payment_id( $order );
		if ( self::can_confirm( self::get_gateway( $order ), $order ) ) {
			self::inquire_order( $order, '' );
		} elseif ( ctype_digit( $payment_id ) ) {
			self::settle( $order->get_id(), $payment_id, '', $is_last );
		}
		$order = WC_Paygent_Payment_Verifier::get_fresh_order( $order->get_id() );
		return $order && WC_Paygent_Payment_Verifier::is_unpaid( $order ) ? 'too many notices' : '';
	}

	/**
	 * Inquire about the applications or the contract of an unpaid order.
	 *
	 * @param WC_Order $order      Order object.
	 * @param string   $payment_id Payment ID of the order, or empty.
	 * @return array See WC_Paygent_Payment_Verifier::check_notice().
	 */
	private static function inquire_order( $order, $payment_id ) {
		$started = microtime( true );
		$failure = WC_Paygent_Payment_Verifier::check_notice( self::get_gateway( $order ), $order->get_id(), $payment_id );
		if ( $failure ) {
			self::pause_after_slow_inquiry( $started );
		}
		return $failure;
	}

	/**
	 * Apply an answer from Paygent to the order.
	 *
	 * @param WC_Order $order   Order object.
	 * @param array    $row     Inquiry response.
	 * @param bool     $is_last Whether no check follows this one.
	 * @return string Empty when the answer was applied or noted, otherwise why a later
	 *                check has to decide.
	 */
	private static function apply( $order, $row, $is_last ) {
		$endpoint = new WC_Paygent_Endpoint();
		$gateway  = self::get_gateway( $order );
		$stage    = self::STAGES[ $row['payment_status'] ] ?? 0;
		if ( ! WC_Paygent_Payment_Verifier::is_unpaid( $order ) || 0 === $stage || 3 === $stage ) {
			if ( self::is_change_of_order( $order, $row ) ) {
				$endpoint->apply_notice( $order, $row );
			}
		} elseif ( (int) ( $row['payment_type'] ?? 0 ) !== self::PAYMENT_TYPES[ $gateway->id ] ) {
			// The customer can apply with one payment method and pay with another.
			self::add_mismatch_note( $order, 'payment_method' );
		} elseif ( 'paygent_cs' === $gateway->id ) {
			if ( self::get_current_payment_id( $order ) !== $row['payment_id'] ) {
				self::add_mismatch_note( $order, 'payment_id' );
			} elseif ( ! WC_Paygent_Payment_Verifier::is_same_amount( $row['payment_amount'] ?? '', $order->get_total() ) ) {
				self::add_mismatch_note( $order, 'payment_amount' );
			} else {
				// WooCommerce sets no paid date when an order without shipping goes to
				// processing. Without it the order looks unpaid to later checks.
				$order->set_date_paid( time() );
				$endpoint->apply_notice( $order, $row );
			}
		} elseif ( 'paygent_atm' !== $gateway->id ) {
			// The answer to its own telegram completes a card payment, and it can still
			// be on its way. A payment method can be off now. If the order stays
			// unpaid, the store has to look at the payment.
			$failure = array(
				// translators: %s: Paygent status code.
				'reason' => sprintf( __( 'status at Paygent: %s', 'woocommerce-for-paygent-payment-main' ), $row['payment_status'] ),
				'retry'  => true,
			);
			if ( self::can_confirm( $gateway, $order ) ) {
				$failure = WC_Paygent_Payment_Verifier::confirm_payment( $gateway, $order, $row );
			}
			if ( $failure ) {
				if ( $failure['retry'] && ! $is_last ) {
					return $failure['reason'];
				}
				self::add_unconfirmed_note( $order, $row['payment_id'], $failure['reason'] );
			}
		}
		$endpoint->add_status_note( $order, $row );
		return '';
	}

	/**
	 * Whether the end or the capture of a payment changes the order.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $row   Inquiry response.
	 * @return bool
	 */
	private static function is_change_of_order( $order, $row ) {
		// A recurring contract has one payment per month, and those of earlier
		// months stay valid. The renewals check the contract themselves.
		if ( '' !== (string) ( $row['running_id'] ?? '' ) || '' !== (string) $order->get_meta( 'running_id' ) ) {
			return false;
		}
		if ( (int) ( $row['payment_type'] ?? 0 ) !== self::PAYMENT_TYPES[ $order->get_payment_method() ] || self::get_current_payment_id( $order ) !== $row['payment_id'] ) {
			return false;
		}
		if ( in_array( $row['payment_status'], self::UNPAID_ENDS, true ) ) {
			// The store may have received the money in another way.
			return WC_Paygent_Payment_Verifier::is_unpaid( $order ) && ! $order->has_status( 'cancelled' );
		}
		if ( 3 === ( self::STAGES[ $row['payment_status'] ] ?? 0 ) ) {
			return ! $order->has_status( array( 'cancelled', 'refunded' ) );
		}
		// Card and Paidy orders can be completed by the capture.
		return '40' === $row['payment_status']
			&& $order->has_status( 'processing' )
			&& in_array( $order->get_payment_method(), array( 'paygent_cc', 'paygent_mccc', 'paygent_paidy' ), true );
	}

	/**
	 * Schedule a later check, unless one for the same payment is waiting.
	 *
	 * A check that is running right now does not count: it may have asked Paygent
	 * before the notice came.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $payment_id Payment ID from the notice.
	 * @param int    $attempt    Number of the check.
	 * @param int    $delay      Seconds until the check.
	 * @param bool   $is_known   Whether the payment ID belongs to the order. Checks of
	 *                           other payments stand in line.
	 * @return void
	 */
	private static function schedule( $order_id, $payment_id, $attempt, $delay, $is_known ) {
		foreach ( array_keys( self::CHECK_DELAYS ) as $index ) {
			$waiting = as_get_scheduled_actions(
				array(
					'hook'     => self::CHECK_HOOK,
					'args'     => array( $order_id, $payment_id, $index + 1 ),
					'group'    => 'wc-paygent',
					'status'   => ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 1,
				),
				'ids'
			);
			if ( $waiting ) {
				return;
			}
		}
		if ( ! $is_known ) {
			$delay += self::join_line();
		}
		as_schedule_single_action( time() + $delay, self::CHECK_HOOK, array( $order_id, $payment_id, $attempt ), 'wc-paygent' );
	}

	/**
	 * Limit the payments of one order that wait for a check of their own.
	 *
	 * Anyone can invent payment IDs. Beyond the limit the order is checked without
	 * the ID, so that invented IDs cannot push out the notice of a real payment.
	 *
	 * @param WC_Order $order      Order object.
	 * @param string   $payment_id Payment ID from the notice.
	 * @return string Payment ID to check, or empty beyond the limit.
	 */
	private static function limit_waiting_payments( $order, $payment_id ) {
		$state = self::get_order_state( $order->get_id() );
		if ( in_array( $payment_id, $state['waiting'], true ) || self::is_known_payment( $order, $payment_id ) ) {
			return $payment_id;
		}
		if ( count( $state['waiting'] ) >= self::MAX_WAITING_PAYMENTS ) {
			return '';
		}
		$state['waiting'][] = $payment_id;
		self::save_order_state( $order->get_id(), $state );
		return $payment_id;
	}

	/**
	 * Whether a notice about the order may cause an inquiry at once.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	private static function allow_order( $order_id ) {
		$state = self::get_order_state( $order_id );
		if ( time() - $state['inquired_at'] < self::ORDER_INTERVAL ) {
			return false;
		}
		$state['inquired_at'] = time();
		self::save_order_state( $order_id, $state );
		return true;
	}

	/**
	 * Whether a notice may cause an inquiry at once.
	 *
	 * Order numbers are easy to guess, so without a limit anyone could make the
	 * store send any number of inquiries and wait for their answers. Only Paygent
	 * and the customer know the payment ID of an order, so these do not count.
	 *
	 * @param bool $is_known Whether the payment ID belongs to the order.
	 * @return bool
	 */
	private static function allow_inquiry( $is_known ) {
		if ( self::is_paused() ) {
			return false;
		}
		if ( $is_known ) {
			return true;
		}
		if ( self::get_line_length() >= self::MAX_AHEAD ) {
			return false;
		}
		self::join_line();
		return true;
	}

	/**
	 * Number of inquiries about unknown payments whose turn is yet to come. As
	 * they take turns every second, it is also the wait in seconds.
	 *
	 * @return int
	 */
	private static function get_line_length() {
		return max( 0, (int) get_transient( 'paygent_notice_line' ) - time() );
	}

	/**
	 * Take the next turn for an inquiry about an unknown payment.
	 *
	 * @return int Seconds until the turn.
	 */
	private static function join_line() {
		$length = self::get_line_length();
		set_transient( 'paygent_notice_line', time() + $length + 1, $length + MINUTE_IN_SECONDS );
		return $length;
	}

	/**
	 * Whether all inquiries wait, see pause_after_slow_inquiry().
	 *
	 * @return bool
	 */
	private static function is_paused() {
		return (bool) get_transient( 'paygent_notice_pause' );
	}

	/**
	 * Let all inquiries wait for a while when Paygent does not answer in time.
	 *
	 * @param float $started Time when the inquiry started.
	 * @return void
	 */
	private static function pause_after_slow_inquiry( $started ) {
		if ( microtime( true ) - $started >= self::SLOW_INQUIRY ) {
			// A little less than the shortest delay of a later check.
			set_transient( 'paygent_notice_pause', 1, 50 );
		}
	}

	/**
	 * What recent notices about the order caused.
	 *
	 * @param int $order_id Order ID.
	 * @return array Time of the last inquiry and the payments that wait for a check.
	 */
	private static function get_order_state( $order_id ) {
		$state = get_transient( 'paygent_notice_' . $order_id );
		return is_array( $state ) && isset( $state['inquired_at'], $state['waiting'] ) ? $state : array(
			'inquired_at' => 0,
			'waiting'     => array(),
		);
	}

	/**
	 * Keep what a notice about the order caused, until all later checks are over.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $state    See get_order_state().
	 * @return void
	 */
	private static function save_order_state( $order_id, $state ) {
		set_transient( 'paygent_notice_' . $order_id, $state, array_sum( self::CHECK_DELAYS ) + self::get_line_length() );
	}

	/**
	 * Order that a trading ID was made for.
	 *
	 * @param string $trading_id Trading ID.
	 * @return WC_Order|null Null when it is not an order of this plugin.
	 */
	private static function find_order( $trading_id ) {
		$order_id = absint( preg_replace( '/[^0-9]/', '', $trading_id ) );
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( $order instanceof WC_Order && 'shop_subscription' === $order->get_type() ) {
			// Recurring contracts can be made for the subscription. The customer applied
			// with its first order or with an order that switched the subscription.
			$subscription = $order;
			$order        = wc_get_order( $subscription->get_parent_id() );
			$switches     = is_callable( array( $subscription, 'get_related_orders' ) ) ? $subscription->get_related_orders( 'ids', array( 'switch' ) ) : array();
			foreach ( $switches as $switch_id ) {
				$switch = wc_get_order( $switch_id );
				if ( self::is_supported( $switch ) && in_array( $trading_id, array_column( WC_Paygent_Payment_Verifier::get_own_applications( $switch ), 'trading_id' ), true ) ) {
					$order = $switch;
				}
			}
		}
		return self::is_supported( $order ) ? $order : null;
	}

	/**
	 * Whether the order was placed with a payment method of this plugin.
	 *
	 * @param mixed $order Order object, or false when there is none.
	 * @return bool
	 */
	private static function is_supported( $order ) {
		return $order instanceof WC_Order && 'shop_order' === $order->get_type() && isset( self::PAYMENT_TYPES[ $order->get_payment_method() ] );
	}

	/**
	 * Payment gateway of the order.
	 *
	 * The store may have switched the payment method off after the customer
	 * applied. The inquiry works without the gateway.
	 *
	 * @param WC_Order $order Order object.
	 * @return object The gateway, or the properties that an inquiry needs.
	 */
	private static function get_gateway( $order ) {
		$request = null;
		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( $gateway->id === $order->get_payment_method() ) {
				return $gateway;
			}
			if ( isset( self::PAYMENT_TYPES[ $gateway->id ] ) ) {
				$request = $gateway->paygent_request;
			}
		}
		return (object) array(
			'id'              => $order->get_payment_method(),
			'paygent_request' => $request ? $request : new WC_Gateway_Paygent_Request(),
			'test_mode'       => get_option( 'wc-paygent-testmode' ),
			'debug'           => 'no',
		);
	}

	/**
	 * Whether an inquiry can move the order forward by the rules of its gateway.
	 *
	 * @param object   $gateway Payment gateway.
	 * @param WC_Order $order   Order object.
	 * @return bool
	 */
	private static function can_confirm( $gateway, $order ) {
		return is_callable( array( $gateway, 'complete_verified_payment' ) ) && WC_Paygent_Payment_Verifier::is_unpaid( $order );
	}

	/**
	 * Whether the unpaid order waits for a recurring contract. The payments of a
	 * contract do not confirm it, so the contract itself is inquired.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private static function has_open_contract( $order ) {
		return self::can_confirm( self::get_gateway( $order ), $order )
			&& in_array( '120', array_column( WC_Paygent_Payment_Verifier::get_own_applications( $order ), 'telegram_kind' ), true );
	}

	/**
	 * Whether a confirmed payment needs more telegrams than its inquiry. Paygent
	 * waits for the answer to the notice, so such orders are left to a later check.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private static function takes_several_telegrams( $order ) {
		$gateway = self::get_gateway( $order );
		// Completing the order can send the sale. The payment completes orders that
		// need no processing, such as downloads.
		return self::has_open_contract( $order )
			|| ( self::can_confirm( $gateway, $order ) && ( 'yes' === ( $gateway->update_status ?? '' ) || ! $order->needs_processing() ) );
	}

	/**
	 * Whether Paygent gave the payment ID to this very order.
	 *
	 * @param WC_Order $order      Order object.
	 * @param string   $payment_id Payment ID.
	 * @return bool
	 */
	private static function is_known_payment( $order, $payment_id ) {
		return '' !== $payment_id && (
			self::get_current_payment_id( $order ) === $payment_id
			|| in_array( $payment_id, array_column( WC_Paygent_Payment_Verifier::get_own_applications( $order ), 'payment_id' ), true )
		);
	}

	/**
	 * ID of the payment that the order was, or is going to be, paid with.
	 *
	 * @param WC_Order $order Order object.
	 * @return string Empty when it is not known.
	 */
	private static function get_current_payment_id( $order ) {
		// The transaction ID of Paidy orders is an ID of Paidy.
		$payment_id = WC_Paygent_Payment_Verifier::get_confirmed_payment_id( $order );
		if ( '' === $payment_id ) {
			$payment_id = (string) $order->get_transaction_id();
		}
		if ( '' === $payment_id ) {
			$applications = WC_Paygent_Payment_Verifier::get_own_applications( $order );
			$latest       = end( $applications );
			$payment_id   = $latest ? (string) $latest['payment_id'] : '';
		}
		return $payment_id;
	}

	/**
	 * Results that were applied to this very order.
	 *
	 * @param WC_Order $order Order object.
	 * @return string[]
	 */
	private static function get_applied( $order ) {
		$meta = $order->get_meta( self::APPLIED_META );
		if ( ! is_array( $meta ) || ! isset( $meta['order_id'], $meta['applied'] ) || (int) $meta['order_id'] !== $order->get_id() ) {
			return array();
		}
		return $meta['applied'];
	}

	/**
	 * Tell the store that a payment does not match the order.
	 *
	 * @param WC_Order $order Order object.
	 * @param string   $field Field that differs.
	 * @return void
	 */
	private static function add_mismatch_note( $order, $field ) {
		// translators: %s: field name.
		$order->add_order_note( sprintf( __( 'A payment notice from Paygent does not match this order (%s). The order status was left unchanged. Please check the payment on the Paygent admin site.', 'woocommerce-for-paygent-payment-main' ), $field ) );
	}

	/**
	 * Tell the store that a payment could not be confirmed.
	 *
	 * @param WC_Order $order      Order object.
	 * @param string   $payment_id Payment ID, or empty.
	 * @param string   $reason     Reason.
	 * @return void
	 */
	private static function add_unconfirmed_note( $order, $payment_id, $reason ) {
		$scope = self::NOTE_PREFIX . gmdate( 'Ymd' ) . ':' . ( self::is_known_payment( $order, $payment_id ) ? $payment_id : '' ) . ':';
		$count = count(
			array_filter(
				self::get_applied( $order ),
				static function ( $result ) use ( $scope ) {
					return 0 === strpos( $result, $scope );
				}
			)
		);
		if ( $count >= self::MAX_NOTES ) {
			wc_get_logger()->warning(
				sprintf( 'Payment "%1$s" for order %2$d could not be confirmed (%3$s). The order has enough notes about this today.', $payment_id, $order->get_id(), $reason ),
				array( 'source' => 'paygent-endpoint' )
			);
			return;
		}
		// translators: %s: reason.
		$order->add_order_note( sprintf( __( 'The payment for this order could not be confirmed at Paygent (%s). The order status was left unchanged. Please check the payment on the Paygent admin site.', 'woocommerce-for-paygent-payment-main' ), $reason ) );
		self::remember( $order, $scope . $count );
	}

	/**
	 * Read a field of the request.
	 *
	 * @param array  $notice  Fields of the request.
	 * @param string $name    Field name.
	 * @param string $pattern Pattern of a valid value.
	 * @return string The value, or an empty string when it is missing or not valid.
	 */
	private static function get_field( $notice, $name, $pattern ) {
		$value = $notice[ $name ] ?? '';
		return is_string( $value ) && preg_match( $pattern, $value ) ? $value : '';
	}
}
