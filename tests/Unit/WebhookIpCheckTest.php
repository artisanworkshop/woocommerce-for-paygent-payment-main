<?php

namespace Paygent\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * Tests for the check whether a payment notice comes straight from Paygent.
 *
 * Paygent sends from a fixed set of IP addresses. Only the address of the
 * connection counts; every other notice is checked with an inquiry
 * (NoticeVerificationTest).
 */
class WebhookIpCheckTest extends TestCase {

	/** @var \WC_Paygent_Endpoint */
	private $endpoint;

	/** @var array Copy of $_SERVER, restored after each test. */
	private $server;

	protected function setUp(): void {
		parent::setUp();
		$this->server = $_SERVER;

		Functions\when( 'get_option' )->justReturn( '' );
		Functions\when( 'register_rest_route' )->justReturn( true );

		require_once dirname( __DIR__, 2 ) . '/includes/gateways/paygent/class-wc-paygent-endpoint.php';

		$this->endpoint = new \WC_Paygent_Endpoint();
	}

	protected function tearDown(): void {
		$_SERVER = $this->server;
		parent::tearDown();
	}

	/**
	 * Check a request that came with these server variables.
	 *
	 * @param array $server Server variables.
	 * @return bool
	 */
	private function is_sent_by_paygent( array $server ): bool {
		$_SERVER = $server;

		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();

		return $this->endpoint->is_sent_by_paygent();
	}

	public function test_request_from_paygent_is_recognized(): void {
		$this->assertTrue( $this->is_sent_by_paygent( array( 'REMOTE_ADDR' => '27.110.52.4' ) ) );
		$this->assertTrue( $this->is_sent_by_paygent( array( 'REMOTE_ADDR' => '202.232.189.65' ) ) );
	}

	public static function other_senders(): array {
		$paygent = '27.110.52.4';
		return array(
			'no address'      => array( array() ),
			'other address'   => array( array( 'REMOTE_ADDR' => '203.0.113.9' ) ),
			'empty address'   => array( array( 'REMOTE_ADDR' => '' ) ),
			'address list'    => array( array( 'REMOTE_ADDR' => $paygent . ', 203.0.113.9' ) ),
			'X-Forwarded-For' => array(
				array(
					'REMOTE_ADDR'          => '203.0.113.9',
					'HTTP_X_FORWARDED_FOR' => $paygent,
				),
			),
			'X-Real-IP'       => array(
				array(
					'REMOTE_ADDR'    => '203.0.113.9',
					'HTTP_X_REAL_IP' => $paygent,
				),
			),
			'headers only'    => array(
				array(
					'HTTP_X_REAL_IP'       => $paygent,
					'HTTP_X_FORWARDED_FOR' => $paygent,
				),
			),
		);
	}

	/**
	 * Anyone can write the request headers.
	 *
	 * @dataProvider other_senders
	 */
	public function test_request_headers_do_not_count( array $server ): void {
		$this->assertFalse( $this->is_sent_by_paygent( $server ) );
	}
}
