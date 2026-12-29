<?php
/**
 * Minimal stand-ins for the WooCommerce Subscriptions functions used by the
 * integration tests. Subscriptions is a paid extension, so CI cannot install it.
 *
 * @package Paygent\Tests\Integration
 */

if ( ! function_exists( 'wcs_order_contains_renewal' ) ) {
	/**
	 * Whether the order is a renewal. Subscriptions keeps this relation in the
	 * _subscription_renewal order meta, which holds the subscription ID.
	 *
	 * @param WC_Order|int $order Order object or ID.
	 * @return bool
	 */
	function wcs_order_contains_renewal( $order ) {
		$order = is_object( $order ) ? $order : wc_get_order( $order );
		return $order && '' !== (string) $order->get_meta( '_subscription_renewal' );
	}
}

if ( ! function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ) {
	/**
	 * The subscriptions a renewal order belongs to, keyed by ID. A plain order
	 * can stand in for the subscription.
	 *
	 * @param WC_Order|int $order Order object or ID.
	 * @return WC_Order[]
	 */
	function wcs_get_subscriptions_for_renewal_order( $order ) {
		$order        = is_object( $order ) ? $order : wc_get_order( $order );
		$subscription = $order ? wc_get_order( $order->get_meta( '_subscription_renewal' ) ) : false;
		return $subscription ? array( $subscription->get_id() => $subscription ) : array();
	}
}

if ( ! function_exists( 'wcs_get_subscription' ) ) {
	/**
	 * A plain order that takes subscription dates.
	 */
	class Paygent_Test_Subscription extends WC_Order {
		/**
		 * Keep the date where a test can read it.
		 *
		 * @param array $dates Dates.
		 */
		public function update_dates( $dates ) {
			$this->update_meta_data( '_test_next_payment', $dates['next_payment'] );
		}
	}

	/**
	 * The subscription with the ID.
	 *
	 * @param int $id Subscription ID.
	 * @return Paygent_Test_Subscription
	 */
	function wcs_get_subscription( $id ) {
		return new Paygent_Test_Subscription( (int) $id );
	}

	/**
	 * The subscriptions bought with an order. Tests name them in the
	 * _test_subscription order meta.
	 *
	 * @param WC_Order|int $order Order object or ID.
	 * @return WC_Order[]
	 */
	function wcs_get_subscriptions_for_order( $order ) {
		$order = is_object( $order ) ? $order : wc_get_order( $order );
		$id    = $order ? (int) $order->get_meta( '_test_subscription' ) : 0;
		return $id ? array( $id => wcs_get_subscription( $id ) ) : array();
	}

	/**
	 * Whether a subscription was bought with the order.
	 *
	 * @param WC_Order|int $order Order object or ID.
	 * @return bool
	 */
	function wcs_order_contains_subscription( $order ) {
		return array() !== wcs_get_subscriptions_for_order( $order );
	}
}

if ( ! function_exists( 'wcs_is_subscription' ) ) {
	/**
	 * Whether the object is a subscription. The stand-ins are plain orders.
	 *
	 * @param mixed $subscription Subscription object or ID.
	 * @return bool
	 */
	function wcs_is_subscription( $subscription ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature of Subscriptions.
		return false;
	}
}
