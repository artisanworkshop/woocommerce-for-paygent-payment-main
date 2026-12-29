<?php
/**
 * A stand-in for Paygent that answers from a list of payments and contracts,
 * so that a wrong ID or amount in a telegram changes the answer.
 *
 * @package Paygent\Tests\Integration
 */

namespace Paygent\Tests\Integration;

/**
 * Fake request client.
 */
class Fake_Paygent extends \WC_Gateway_Paygent_Request {

	/** @var array Sent telegrams. */
	public $sent = array();

	/** @var array Payments known to Paygent. */
	public $payments = array();

	/** @var array Recurring contracts known to Paygent. */
	public $contracts = array();

	/** @var array Fixed responses by telegram kind; they win over the list. */
	public $responses = array();

	/** @var callable|null Runs while an inquiry is on its way. */
	public $during_inquiry;

	public function send_paygent_request( $test_mode, $order, $telegram_kind, $send_data, $debug = 'yes' ) {
		$this->sent[] = array(
			'kind' => $telegram_kind,
			'data' => $send_data,
		);
		if ( $this->during_inquiry && in_array( $telegram_kind, array( '094', '125' ), true ) ) {
			$callback             = $this->during_inquiry;
			$this->during_inquiry = null;
			$callback();
		}
		if ( isset( $this->responses[ $telegram_kind ] ) ) {
			return $this->responses[ $telegram_kind ];
		}
		if ( '094' === $telegram_kind ) {
			return $this->find( $this->payments, $send_data, 'payment_id' );
		}
		if ( '125' === $telegram_kind ) {
			return $this->find( $this->contracts, $send_data, 'running_id' );
		}
		return array(
			'result'       => '0',
			'result_array' => array( array() ),
		);
	}

	/**
	 * Every ID that is sent has to match, and only one row may match.
	 */
	private function find( $rows, $send_data, $id_field ) {
		$found = array();
		foreach ( $rows as $row ) {
			foreach ( array( $id_field, 'trading_id' ) as $field ) {
				if ( '' !== (string) ( $send_data[ $field ] ?? '' ) && $row[ $field ] !== $send_data[ $field ] ) {
					continue 2;
				}
			}
			$found[] = $row;
		}
		if ( 1 !== count( $found ) ) {
			return self::error( $found ? '13002' : '13001' );
		}
		return array(
			'result'       => '0',
			'result_array' => $found,
		);
	}

	public static function error( $code ) {
		return array(
			'result'         => '1',
			'responseCode'   => $code,
			'responseDetail' => '',
		);
	}

	public function kinds(): array {
		return array_column( $this->sent, 'kind' );
	}
}
