<?php

namespace Paygent\Tests\Integration;

/**
 * Integration tests for the Paygent REST API webhook endpoint.
 *
 * Verifies that the `POST /wp-json/paygent/v1/check` route is registered and
 * answers.
 */
class WebhookEndpointTest extends TestCase {

	public function setUp(): void {
		parent::setUp();

		// Ensure REST server is initialized.
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function test_webhook_route_is_registered(): void {
		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( '/paygent/v1/check', $routes );
	}

	public function test_webhook_route_accepts_post_method(): void {
		$routes  = rest_get_server()->get_routes();
		$route   = $routes['/paygent/v1/check'];
		$methods = array_keys( $route[0]['methods'] ?? array() );

		$this->assertContains( 'POST', $methods );
	}

	/**
	 * A notice from any other address is answered like every notice, because
	 * stores behind a CDN get those of Paygent this way. It is not used before
	 * Paygent confirms it (NoticeVerificationTest).
	 */
	public function test_notice_from_another_address_is_answered(): void {
		$_SERVER['REMOTE_ADDR'] = '1.2.3.4';

		foreach ( array( 'payment_type=02&payment_status=40', '' ) as $body ) {
			$request = new \WP_REST_Request( 'POST', '/paygent/v1/check' );
			$request->set_body( $body );

			ob_start();
			$response = rest_get_server()->dispatch( $request );
			$output   = ob_get_clean();

			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( 'result=0', $output );
		}

		unset( $_SERVER['REMOTE_ADDR'] );
	}
}
