<?php

declare(strict_types=1);

namespace Elementeer\Tests;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Elementeer\MCP\Api\Router;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * C257-011 / ELM-API-002: a Throwable inside an Elementeer REST callback must
 * reach the caller as a JSON error envelope, not as the WordPress HTML page.
 */
class RestErrorEnvelopeTest extends TestCase {

	private const ROUTE_FAILING = '/elementeer/v1/menus/(?P<menu_id>\d+)/items';
	private const ROUTE_HEALTHY = '/elementeer/v1/site';
	private const ROUTE_FOREIGN = '/other-plugin/v1/thing';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Monkey\Functions\when( 'register_rest_route' )->justReturn( true );
		Monkey\Functions\when( '__' )->returnArg();
		Monkey\Functions\when( 'sanitize_text_field' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function throwingHandler(): array {
		return [
			'callback' => static function () {
				throw new \InvalidArgumentException( 'WPML settings are broken' );
			},
		];
	}

	private function healthyHandler(): array {
		return [
			'callback' => static fn () => new WP_REST_Response( [ 'ok' => true ], 200 ),
		];
	}

	public function testRouterInstallsTheDispatchGuard(): void {
		Filters\expectAdded( 'rest_dispatch_request' )->once();
		Router::register();
		$this->addToAssertionCount( 1 );
	}

	public function testForcedExceptionReturnsJsonEnvelope(): void {
		$result = Router::guard_dispatch( null, new WP_REST_Request(), self::ROUTE_FAILING, $this->throwingHandler() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'elementeer_exception', $result->get_error_code() );
		$this->assertSame( 'WPML settings are broken', $result->get_error_message() );

		$data = $result->get_error_data();
		$this->assertSame( 500, $data['status'] );
		$this->assertSame( \InvalidArgumentException::class, $data['exception_class'] );
		$this->assertSame( self::ROUTE_FAILING, $data['route'] );
	}

	public function testEnvelopeCarriesNoFilePathOutsideDebugMode(): void {
		$result = Router::guard_dispatch( null, new WP_REST_Request(), self::ROUTE_FAILING, $this->throwingHandler() );
		$data   = $result->get_error_data();

		$this->assertArrayNotHasKey( 'file', $data );
		$this->assertArrayNotHasKey( 'line', $data );
		$this->assertArrayNotHasKey( 'trace', $data );
		$this->assertStringNotContainsString( __DIR__, (string) json_encode( $data ) );
	}

	public function testOtherRoutesKeepWorkingAfterAFailure(): void {
		Router::guard_dispatch( null, new WP_REST_Request(), self::ROUTE_FAILING, $this->throwingHandler() );

		$result = Router::guard_dispatch( null, new WP_REST_Request(), self::ROUTE_HEALTHY, $this->healthyHandler() );

		$this->assertInstanceOf( WP_REST_Response::class, $result );
	}

	public function testRoutesOfOtherPluginsAreLeftAlone(): void {
		$this->assertNull(
			Router::guard_dispatch( null, new WP_REST_Request(), self::ROUTE_FOREIGN, $this->throwingHandler() )
		);
	}

	public function testAnAlreadyShortCircuitedDispatchIsNotTouched(): void {
		$prior = new WP_REST_Response( [ 'prior' => true ], 200 );
		$this->assertSame(
			$prior,
			Router::guard_dispatch( $prior, new WP_REST_Request(), self::ROUTE_FAILING, $this->throwingHandler() )
		);
	}

	public function testErrorsReturnedByCallbacksStayUnchanged(): void {
		$error   = new WP_Error( 'invalid_param', 'Valid menu ID is required.', [ 'status' => 400 ] );
		$handler = [ 'callback' => static fn () => $error ];

		$this->assertSame(
			$error,
			Router::guard_dispatch( null, new WP_REST_Request(), self::ROUTE_FAILING, $handler )
		);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function testDebugModeAddsFileAndLine(): void {
		define( 'WP_DEBUG', true );

		$result = Router::guard_dispatch( null, new WP_REST_Request(), self::ROUTE_FAILING, $this->throwingHandler() );
		$data   = $result->get_error_data();

		$this->assertSame( __FILE__, $data['file'] );
		$this->assertIsInt( $data['line'] );
	}
}
