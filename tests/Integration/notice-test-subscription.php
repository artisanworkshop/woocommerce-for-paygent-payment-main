<?php
/**
 * A stand-in for a subscription that is stored with an order type of its own.
 *
 * @package Paygent\Tests\Integration
 */

namespace Paygent\Tests\Integration;

/**
 * Subscription.
 */
class Notice_Test_Subscription extends \WC_Order {

	public function get_type() {
		return 'shop_subscription';
	}

	/**
	 * IDs of the orders that switched the subscription.
	 */
	public function get_related_orders( $return_fields = 'ids', $order_types = array( 'parent', 'renewal', 'switch' ) ) {
		$switch = $this->get_meta( '_test_switch' );
		return $switch ? array( (int) $switch => (int) $switch ) : array();
	}
}
