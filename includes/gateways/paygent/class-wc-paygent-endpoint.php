<?php
/**
 * Paygent Endpoint
 *
 * @package PaygentForWooCommerce
 * @version 2.4.8
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use ArtisanWorkshop\PluginFramework\v2_0_13 as Framework;

/**
 * WC_Paygent_Endpoint class.
 *
 * @version 2.4.8
 */
class WC_Paygent_Endpoint {

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'paygent_register_routes' ) );
	}

	/**
	 * Callback.
	 */
	public function paygent_register_routes() {
		// POST /wp-json/paygent/v1/check/ .
		register_rest_route(
			'paygent/v1',
			'/check',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'paygent_check_webhook' ),
				// Paygent has no credentials to send. Notices that do not come from
				// its addresses are checked with an inquiry before they are used.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Paygent Webhook response.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return void
	 */
	public function paygent_check_webhook( $request ) {
		if ( ! $this->is_sent_by_paygent() ) {
			$notice = array();
			parse_str( substr( $request->get_body(), 0, 4096 ), $notice );
			// Sites that display PHP messages would send them ahead of the result.
			ob_start();
			WC_Paygent_Notice_Verifier::handle( $notice, self::get_remote_ip() );
			ob_end_clean();
			$this->send_result();
			return;
		}

		$jp4wc_framework = new Framework\JP4WC_Framework();

		$body_data = $request->get_body();
		$get_array = $jp4wc_framework->jp4wc_url_to_array( $body_data );

		$payment_status = $get_array['payment_status'];
		$payment_type   = $get_array['payment_type'];

		if ( isset( $get_array['trading_id'] ) && '' !== $get_array['trading_id'] ) {
			$order_id = preg_replace( '/[^0-9]/', '', $get_array['trading_id'] );
			$order    = wc_get_order( $order_id );
			if ( $order ) {
				$order_payment_method = $order->get_payment_method();
				// Debug check by payment method.
				$debug = false;
				if ( isset( $order_payment_method ) ) {
					$option_name = 'woocommerce_' . $order_payment_method . '_settings';
					$get_setting = get_option( $option_name );
					$debug       = $get_setting['debug'] ?? false;
				}
				// Debug.
				$get_log_array = array();
				foreach ( $get_array as $key => $value ) {
					if ( isset( $value ) ) {
						$get_log_array[ $key ] = $value;
					}
				}
				$message_log = 'This is payment notice from Paygent to array' . "\n" . $jp4wc_framework->jp4wc_array_to_message( $get_log_array );
				$jp4wc_framework->jp4wc_debug_log( $message_log, $debug, 'wc-paygent' );
				$this->apply_notice( $order, $get_array );
				$this->add_status_note( $order, $get_array );
				if ( $order instanceof WC_Order ) {
					WC_Paygent_Notice_Verifier::remember( $order, ( $get_array['payment_id'] ?? '' ) . ':' . $payment_status );
				}
			} else {
				wc_get_logger()->info(
					sprintf( 'No order was found for the trading ID "%s" of a payment notice.', sanitize_text_field( $get_array['trading_id'] ) ),
					array( 'source' => 'paygent-endpoint' )
				);
			}
		} else {
			// Debug check by Credit Card Payment.
			$option_name = 'woocommerce_paygent_cc_settings';
			$get_setting = get_option( $option_name );
			$debug       = $get_setting['debug'] ?? false;
			if ( '10' === $get_array['payment_status'] ) {// Validity confirmed.
				$message = __( 'Validity confirmed', 'woocommerce-for-paygent-payment-main' ) . "\n";
			} else {
				$message = __( 'Validity confirmation NG', 'woocommerce-for-paygent-payment-main' ) . "\n" . 'payment_status:' . $get_array['payment_status'] . "\n";
			}
			$message .= $jp4wc_framework->jp4wc_array_to_message( $get_array );
			$jp4wc_framework->jp4wc_debug_log( $message, $debug, 'wc-paygent' );
		}

		if ( empty( $request ) ) {
			$message = 'No data,but this site get the request from paygent.';
			$jp4wc_framework->jp4wc_debug_log( $message, 'yes', 'wc-paygent' );
		}

		$this->send_result();
	}

	/**
	 * Answer that the notice was received. After any other answer, Paygent sends
	 * the notice again and stops all notices of the merchant for a while.
	 *
	 * @return void
	 */
	private function send_result() {
		if ( ! headers_sent() ) {
			header( 'Content-type: text/plain; charset=utf-8' );
		}
		echo 'result=0';
	}

	/**
	 * Hand a notice to the handler of its payment type.
	 *
	 * @param WC_Order $order     Order object.
	 * @param array    $get_array Fields of the notice or of an inquiry response.
	 * @return void
	 */
	public function apply_notice( $order, $get_array ) {
		$payment_type = $get_array['payment_type'] ?? null;
		if ( isset( $payment_type ) ) {
			switch ( $payment_type ) {
				case 01:// ATM.
					break;
				case 02:// Credit Card.
					$this->paygent_cc_webhook( $order, $get_array );
					break;
				case 03:// Convenience store(Number).
					$this->paygent_cv_webhook( $order, $get_array );
					break;
				case 05:// Bank Net.
					$this->paygent_bn_webhook( $order, $get_array );
					break;
				case 06:// Carrier payment.
					$this->paygent_mb_webhook( $order, $get_array );
					break;
				case 22:// Paidy.
					$this->paygent_paidy_webhook( $order, $get_array );
					break;
				case 26:// PayPay.
					$this->paygent_paypay_webhook( $order, $get_array );
					break;
				case 17:// Rakuten Pay.
					$this->paygent_rakutenpay_webhook( $order, $get_array );
					break;
			}
		}
	}

	/**
	 * Note the payment status on the order.
	 *
	 * @param WC_Order $order     Order object.
	 * @param array    $get_array Fields of the notice or of an inquiry response.
	 * @return void
	 */
	public function add_status_note( $order, $get_array ) {
		$payment_status = $get_array['payment_status'] ?? '';
		$status_array   = $this->paygent_payment_status_array();
		if ( isset( $status_array[ $payment_status ] ) ) {
			// translators: %s: payment status.
			$order->add_order_note( sprintf( __( 'I received a payment information inquiry telegram with a payment status of %s.', 'woocommerce-for-paygent-payment-main' ), $status_array[ $payment_status ] . ':' . $payment_status ) );
		} else {
			$order->add_order_note( 'No payment status from paygent. payment_status:' . $payment_status . 'payment_type:' . ( $get_array['payment_type'] ?? '' ) );
		}
	}

	/**
	 * Whether the request comes straight from Paygent.
	 *
	 * Only the address of the connection counts. Request headers such as
	 * X-Forwarded-For can be written by anyone.
	 *
	 * @return bool
	 */
	public function is_sent_by_paygent() {
		$is_permitted_ips = apply_filters(
			'paygent_permitted_ips',
			array(
				'27.110.52.4', // Add Paygent IP address.
				'202.232.189.65', // SandBox IP address.
			)
		);

		$remote_ip = self::get_remote_ip();
		return '' !== $remote_ip && in_array( $remote_ip, $is_permitted_ips, true );
	}

	/**
	 * Address of the connection.
	 *
	 * @return string
	 */
	private static function get_remote_ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/**
	 * Paygent update status by endpoint action.
	 *
	 * @param object $order WP_Order object.
	 * @param string $status default set are pending, on-hold, processing, completed, cancelled, refunded, failed.
	 */
	public function paygent_update_status_webhook( $order, $status ) {
		if ( 'not_set' === $status ) {
			return;
		}

		$current_status = $order->get_status();
		if ( 'pre-ordered' === $current_status ) {
			$order->add_order_note( __( 'This order is pre-order. Notice status is ', 'woocommerce-for-paygent-payment-main' ) . $status );
			return;
		}

		$order_type  = $order->get_type();
		$active_flag = false;
		if ( $current_status !== $status ) {
			$normal_flag = true;
			if ( 'shop_order' === $order_type ) {
				$base_status = array(
					0 => 'pending',
					1 => 'on-hold',
					2 => 'processing',
					3 => 'completed',
				);
			} elseif ( 'shop_subscription' === $order_type ) {
				$base_status = array(
					0 => 'pending',
					1 => 'on-hold',
					2 => 'pending-cancel',
					3 => 'active',
					4 => 'expired',
					5 => 'cancelled',
				);
				if ( 'active' === $current_status ) {
					$active_flag = true;
				}
			} else {
				$order->add_order_note( __( 'This order type does not support Paygent payment.', 'woocommerce-for-paygent-payment-main' ) );
				return;
			}
			if ( $active_flag && 'processing' === $status ) {
				$order->add_order_note( __( 'Since the subscription is activated, the payment order is also activated.', 'woocommerce-for-paygent-payment-main' ) );
				return;
			}
			$current_status_id = array_search( $order->get_status(), $base_status, true );
			$all_statuses      = wc_get_order_statuses();
			if ( in_array( $status, $base_status, true ) && $current_status_id ) {
				$status_id = array_search( $status, $base_status, true );
				if ( (int) $status_id < (int) $current_status_id ) {
					// A notification that would move the order backwards (e.g. the
					// capture notice arriving after the order was completed) is
					// recorded but never applied.
					$normal_flag = false;
				}
			}
			$next_status          = '';
			$current_status_title = $all_statuses[ 'wc-' . $current_status ];
			$status_title         = $all_statuses[ 'wc-' . $status ] ?? '';
			if ( 'all_refunded' === $status ) {
				$status_title = __( 'Sales canceled', 'woocommerce-for-paygent-payment-main' );
				$next_status  = 'refunded';
			}
			// translators: %1$s: current status, %2$s: new status.
			$status_message = sprintf( __( 'The current status of this order is %1$s. I received an application from Paygent and changed the status to %2$s.', 'woocommerce-for-paygent-payment-main' ), $current_status_title, $status_title );
			if ( 'refunded' === $next_status ) {
				$order->update_status( $next_status, $status_message );
			} elseif ( 'refunded' === $status || false === $normal_flag ) {
				// translators: %1$s: notified status, %2$s: current status.
				$order->add_order_note( sprintf( __( 'Received a %1$s status notification from Paygent, but the order status was left unchanged at %2$s. Please review the order if this is unexpected.', 'woocommerce-for-paygent-payment-main' ), $status_title, $current_status_title ) );
			} else {
				$order->update_status( $status, $status_message );
			}
		}
	}

	/**
	 * Paygent Credit Card response.
	 *
	 * @param object $order WP_Order.
	 * @param array  $get_array Paygent response.
	 */
	public function paygent_cc_webhook( $order, $get_array ) {
		if ( isset( $get_array['payment_status'] ) ) {
			$payment_status = $get_array['payment_status'];
			switch ( $payment_status ) {
				case '10':// Apply.
					$this->paygent_update_status_webhook( $order, 'pending' );
					break;
				case '11':// Approval failure.
					$this->paygent_update_status_webhook( $order, 'cancelled' );
					break;
				case '13':// 3D secure failure.
					$this->paygent_update_status_webhook( $order, 'cancelled' );
					break;
				case '20':// Authority OK.
					$this->paygent_update_status_webhook( $order, 'processing' );
					break;
				case '32':// Approval revoked.
					$this->paygent_update_status_webhook( $order, 'cancelled' );
					break;
				case '33':// Authorization expired.
					$this->paygent_update_status_webhook( $order, 'cancelled' );
					break;
				case '40':// Sales Completed.
					// Read the setting directly — constructing the gateway here would
					// register its hooks and double-fire them for this request.
					// Fall back to 'sale' (no status change) unless the value is a
					// string, so corrupted option data cannot complete the order.
					$cc_settings   = get_option( 'woocommerce_paygent_cc_settings', array() );
					$paymentaction = ( is_array( $cc_settings ) && isset( $cc_settings['paymentaction'] ) && is_string( $cc_settings['paymentaction'] ) )
						? $cc_settings['paymentaction']
						: 'sale';
					if ( 'sale' !== $paymentaction ) {
						$this->paygent_update_status_webhook( $order, 'completed' );
					}
					break;
				case '60':// Sales canceled.
					if ( $order->get_transaction_id() === $get_array['payment_id'] ) {
						$this->paygent_update_status_webhook( $order, 'all_refunded' );
					} else {
						$this->paygent_update_status_webhook( $order, 'refunded' );
					}
					break;
			}
		}
	}

	/**
	 * Paygent convenience store response.
	 *
	 * @param object $order WP_Order.
	 * @param array  $get_array Paygent response.
	 */
	public function paygent_cv_webhook( $order, $get_array ) {
		if ( isset( $get_array['payment_status'] ) ) {
			switch ( $get_array['payment_status'] ) {
				case '10':// Apply.
					$this->paygent_update_status_webhook( $order, 'on-hold' );
					break;
				case '12':// Expired payment.
					$this->paygent_update_status_webhook( $order, 'cancelled' );
					break;
				case '40':// Sales Completed.
					$this->paygent_update_status_webhook( $order, 'processing' );
					break;
				case '43':// Breaking news detected.
					$this->paygent_update_status_webhook( $order, 'processing' );
					break;
				case '61':// Breaking news canceled.
					$this->paygent_update_status_webhook( $order, 'cancelled' );
					break;
			}
		}
	}

	/**
	 * Paygent Bank Net response.
	 *
	 * @param object $order WP_Order.
	 * @param array  $get_array Paygent response.
	 */
	public function paygent_bn_webhook( $order, $get_array ) {
		if ( isset( $get_array['payment_status'] ) ) {
			switch ( $get_array['payment_status'] ) {
				case '10':// Apply.
					$this->paygent_update_status_webhook( $order, 'on-hold' );
					break;
				case '15':// Application interruption.
					$this->paygent_update_status_webhook( $order, 'cancelled' );
					break;
				case '40':// Sales Completed.
					$this->paygent_update_status_webhook( $order, 'processing' );
					break;
			}
		}
	}

	/**
	 * Paygent Carrier payment response.
	 *
	 * @param object $order WP_Order.
	 * @param array  $get_array Paygent response.
	 */
	public function paygent_mb_webhook( $order, $get_array ) {
		if ( isset( $get_array['payment_status'] ) ) {
			if ( ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) ||
				( function_exists( 'wcs_order_contains_subscription' ) && wcs_order_contains_subscription( $order ) ) ) {
				$renewal_status      = 'not_set';
				$subscription_status = 'not_set';
				switch ( $get_array['payment_status'] ) {
					case '10':// Apply.
						$renewal_status      = 'on-hold';
						$subscription_status = 'on-hold';
						break;
					case '15':// Application interruption.
						$renewal_status      = 'cancelled';
						$subscription_status = 'cancelled';
						break;
					case '20':// Authority OK.
						$renewal_status      = 'processing';
						$subscription_status = 'active';
						break;
					case '21':// Authority complete.
						$renewal_status      = 'processing';
						$subscription_status = 'not_set';
						break;
					case '32':// Approval revoked.
						$renewal_status      = 'cancelled';
						$subscription_status = 'cancelled';
						break;
					case '33':// Authorization expired.
						$renewal_status      = 'cancelled';
						$subscription_status = 'not_set';
						break;
					case '36':// Sales hold.
						$renewal_status      = 'on-hold';
						$subscription_status = 'on-hold';
						break;
					case '40':// Sales Completed.
						$renewal_status      = 'processing';
						$subscription_status = 'active';
						break;
					case '41':// Sales Completed (no change more).
						$renewal_status      = 'not_set';
						$subscription_status = 'not_set';
						break;
					case '43':// Breaking news detected.
						$renewal_status      = 'processing';
						$subscription_status = 'active';
						break;
					case '44':// Sales Completed.
						$renewal_status      = 'processing';
						$subscription_status = 'active';
						break;
					case '50':// Sales canceled.
						$renewal_status      = 'cancelled';
						$subscription_status = 'cancelled';
						break;
					case '60':// Sales canceled.
						$renewal_status      = 'refunded';
						$subscription_status = 'cancelled';
						break;
					case '62':// Cancellation completed.
						$renewal_status      = 'cancelled';
						$subscription_status = 'cancelled';
						break;
				}
				$this->paygent_update_status_webhook( $order, $renewal_status );
				$subscriptions = wcs_get_subscriptions_for_order( $order );
				foreach ( $subscriptions as $subscription ) {
					$this->paygent_update_status_webhook( $subscription, $subscription_status );
				}
			} elseif ( $order->get_type() === 'shop_order' ) {
				switch ( $get_array['payment_status'] ) {
					case '10':// Apply.
						$this->paygent_update_status_webhook( $order, 'on-hold' );
						break;
					case '15':// Application interruption.
						$this->paygent_update_status_webhook( $order, 'cancelled' );
						break;
					case '20':// Authority OK.
						$this->paygent_update_status_webhook( $order, 'processing' );
						break;
					case '21':// Authority complete.
						$this->paygent_update_status_webhook( $order, 'processing' );
						break;
					case '32':// Approval revoked.
						$this->paygent_update_status_webhook( $order, 'cancelled' );
						break;
					case '33':// Authorization expired.
						$this->paygent_update_status_webhook( $order, 'cancelled' );
						break;
					case '36':// Sales hold.
						$this->paygent_update_status_webhook( $order, 'on-hold' );
						break;
					case '40':// Sales Completed.
						$this->paygent_update_status_webhook( $order, 'processing' );
						break;
					case '41':// Sales Completed (no change more).
						$this->paygent_update_status_webhook( $order, 'not_set' );
						break;
					case '43':// Breaking news detected.
						$this->paygent_update_status_webhook( $order, 'processing' );
						break;
					case '44':// Sales Completed.
						$this->paygent_update_status_webhook( $order, 'processing' );
						break;
					case '60':// Sales canceled.
						$this->paygent_update_status_webhook( $order, 'refunded' );
						break;
					case '62':// Cancellation completed.
						$this->paygent_update_status_webhook( $order, 'cancelled' );
						break;
				}
			} elseif ( $order->get_type() === 'shop_subscription' ) {
				switch ( $get_array['payment_status'] ) {
					case '10':// Apply.
						$this->paygent_update_status_webhook( $order, 'on-hold' );
						break;
					case '15':// Application interruption.
						$this->paygent_update_status_webhook( $order, 'cancelled' );
						break;
					case '20':// Authority OK.
						$this->paygent_update_status_webhook( $order, 'active' );
						break;
					case '21':// Authority complete.
						$this->paygent_update_status_webhook( $order, 'not_set' );
						break;
					case '33':// Authorization expired.
						$this->paygent_update_status_webhook( $order, 'not_set' );
						break;
					case '40':// Sales Completed.
						$this->paygent_update_status_webhook( $order, 'active' );
						break;
					case '50':// Sales canceled.
						$this->paygent_update_status_webhook( $order, 'cancelled' );
						break;
					case '60':// Sales canceled.
						$this->paygent_update_status_webhook( $order, 'cancelled' );
						break;
				}
			}
		}
	}

	/**
	 * Paygent Paidy response.
	 *
	 * @param object $order WP_Order.
	 * @param array  $get_array Paygent response.
	 */
	public function paygent_paidy_webhook( $order, $get_array ) {
		$statuses = array(
			'20' => 'processing', // Authority OK.
			'30' => 'processing', // Requesting sales.
			'31' => 'cancelled', // The authority is being canceled.
			'32' => 'cancelled', // Approval revoked.
			'33' => 'cancelled', // Authorization expired.
			'40' => 'completed', // Cleared.
		);
		$status   = $statuses[ $get_array['payment_status'] ?? '' ] ?? '';
		// A notice that changes nothing is not checked: after a partial refund,
		// Paygent sends one with the remaining amount.
		if ( '' === $status || $order->get_status() === $status ) {
			return;
		}

		// The amount and the order number are handed to Paidy in the browser, so
		// an accepted payment does not have to be the payment of this order.
		$mismatch   = '';
		$payment_id = WC_Paygent_Payment_Verifier::get_confirmed_payment_id( $order );
		if ( 'paygent_paidy' !== $order->get_payment_method() ) {
			$mismatch = 'payment_method';
		} elseif ( '' !== $payment_id && 'processing' !== $status && (string) ( $get_array['payment_id'] ?? '' ) !== $payment_id ) {
			// Only the confirmed payment completes or cancels the order.
			$mismatch = 'payment_id';
		} elseif ( 'cancelled' === $status && '' !== $payment_id ) {
			// Its end counts, whatever the order total is by now.
			$mismatch = '';
		} elseif ( ! WC_Paygent_Payment_Verifier::is_same_amount( $get_array['payment_amount'] ?? '', $order->get_total() ) ) {
			$mismatch = 'payment_amount';
		}
		if ( '' !== $mismatch ) {
			// translators: %s: field name.
			$order->add_order_note( sprintf( __( 'A payment notice from Paygent does not match this order (%s). The order status was left unchanged. Please check the payment on the Paygent admin site.', 'woocommerce-for-paygent-payment-main' ), $mismatch ) );
			return;
		}
		$this->paygent_update_status_webhook( $order, $status );
	}


	/**
	 * Paygent PayPay response.
	 *
	 * @param object $order WP_Order.
	 * @param array  $get_array Paygent response.
	 */
	public function paygent_paypay_webhook( $order, $get_array ) {
		if ( isset( $get_array['payment_status'] ) ) {
			switch ( $get_array['payment_status'] ) {
				case '10':// Applied.
					$this->paygent_update_status_webhook( $order, 'pending' );
					break;
				case '15':// Application suspension.
					$this->paygent_update_status_webhook( $order, 'cancelled' );
					break;
				case '40':// Cleared.
					$this->paygent_update_status_webhook( $order, 'processing' );
					break;
				case '41':// Cleared (no change more).
					$this->paygent_update_status_webhook( $order, 'not_set' );
					break;
				case '60':// Refund.
					$this->paygent_update_status_webhook( $order, 'all_refunded' );
					break;
			}
		}
	}

	/**
	 * Paygent RakutenPay response.
	 *
	 * @param object $order WP_Order.
	 * @param array  $get_array Paygent response.
	 */
	public function paygent_rakutenpay_webhook( $order, $get_array ) {
		if ( isset( $get_array['payment_status'] ) ) {
			switch ( $get_array['payment_status'] ) {
				case '15':// Application suspension.
					$this->paygent_update_status_webhook( $order, 'cancelled' );
					break;
				case '20':// Authority OK.
					$this->paygent_update_status_webhook( $order, 'processing' );
					break;
				case '40':// Cleared.
					$this->paygent_update_status_webhook( $order, 'processing' );
					break;
				case '32':// Approval revoked.
					$this->paygent_update_status_webhook( $order, 'cancelled' );
					break;
				case '60':// Refund.
					$this->paygent_update_status_webhook( $order, 'all_refunded' );
					break;
				case '33':// Authorization expired.
					$this->paygent_update_status_webhook( $order, 'cancelled' );
					break;
				case '41':// Sales Completed (no change more).
					$this->paygent_update_status_webhook( $order, 'not_set' );
					break;
			}
		}
	}

	/**
	 * Get the array of payment statuses.
	 *
	 * @return array Array of payment statuses.
	 */
	public function paygent_payment_status_array() {
		return array(
			'10' => __( 'Apply', 'woocommerce-for-paygent-payment-main' ),
			'11' => __( 'Approval failure', 'woocommerce-for-paygent-payment-main' ),
			'12' => __( 'Expired payment', 'woocommerce-for-paygent-payment-main' ),
			'13' => __( '3D secure failure', 'woocommerce-for-paygent-payment-main' ),
			'15' => __( 'Application interruption', 'woocommerce-for-paygent-payment-main' ),
			'20' => __( 'Authority OK', 'woocommerce-for-paygent-payment-main' ),
			'21' => __( 'Authority Completed', 'woocommerce-for-paygent-payment-main' ),
			'30' => __( 'Requesting sales', 'woocommerce-for-paygent-payment-main' ),
			'31' => __( 'The authority is being canceled', 'woocommerce-for-paygent-payment-main' ),
			'32' => __( 'Approval revoked', 'woocommerce-for-paygent-payment-main' ),
			'33' => __( 'Authorization expired', 'woocommerce-for-paygent-payment-main' ),
			'36' => __( 'Sales hold', 'woocommerce-for-paygent-payment-main' ),
			'40' => __( 'Sales Completed', 'woocommerce-for-paygent-payment-main' ),
			'41' => __( 'Sales Completed (no change more)', 'woocommerce-for-paygent-payment-main' ),
			'43' => __( 'Breaking news detected', 'woocommerce-for-paygent-payment-main' ),
			'44' => __( 'Sales Completed', 'woocommerce-for-paygent-payment-main' ),
			'60' => __( 'Sales canceled', 'woocommerce-for-paygent-payment-main' ),
			'61' => __( 'Breaking news canceled', 'woocommerce-for-paygent-payment-main' ),
			'62' => __( 'Cancellation completed', 'woocommerce-for-paygent-payment-main' ),
		);
	}
}
