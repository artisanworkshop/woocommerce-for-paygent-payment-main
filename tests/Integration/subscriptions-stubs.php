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
