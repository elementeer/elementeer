<?php

declare(strict_types=1);

namespace Elementeer\Tests;

if ( ! class_exists( \Elementeer\MCP\Api\Router::class, false ) ) {
	require_once dirname( __DIR__ ) . '/includes/Api/Router.php';
}

use Brain\Monkey;
use Brain\Monkey\Functions;
use Elementeer\MCP\Addons\Registry;
use Elementeer\MCP\Api\Router;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Minimal WP_Hook stand-in matching WordPress's $wp_filter[ $tag ]->callbacks shape.
 */
final class AddonIsolationHookFixture {
	/** @var array<int, array<string, array{function: callable, accepted_args: int}>> */
	public array $callbacks = [];

	public function add( string $id, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		$this->callbacks[ $priority ][ $id ] = [
			'function'      => $callback,
			'accepted_args' => $accepted_args,
		];
	}
}

/**
 * GW-002: A throwing or fataling callback hooked to elementeer_register_addons
 * must be isolated per callback, logged, and reported in GET /addons/detailed
 * with a short sanitized error (no stack trace, no filesystem paths), while
 * healthy addons and their REST routes remain available.
 */
class AddonRegistrationIsolationTest extends TestCase {

	/** @var list<array{namespace: string, route: string, args: array}> */
	private array $registeredRoutes = [];

	private array $optionStore = [];

	/** @var mixed */
	private $previousWpFilter = null;

	/** @var mixed */
	private $previousWpActions = null;

	private string $previousErrorLog = '';

	private string $tempErrorLog = '';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$ref  = new \ReflectionClass( Registry::class );
		$inst = $ref->getProperty( 'instance' );
		$inst->setAccessible( true );
		$inst->setValue( null, null );

		if ( method_exists( Router::class, 'reset_failed_addon_registrations' ) ) {
			Router::reset_failed_addon_registrations();
		}

		$this->previousWpFilter  = $GLOBALS['wp_filter'] ?? null;
		$this->previousWpActions = $GLOBALS['wp_actions'] ?? null;
		$GLOBALS['wp_filter']    = [];
		$GLOBALS['wp_actions']   = [];

		$this->tempErrorLog     = tempnam( sys_get_temp_dir(), 'elementeer_addon_iso_' );
		$this->previousErrorLog = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $this->tempErrorLog );

		$this->registeredRoutes = [];
		$this->optionStore      = [
			ELEMENTEER_OPTION_KEYS => [
				[
					'key'          => 'ek_test_addons_read',
					'label'        => 'Addon Read Key',
					'capabilities' => [ 'addon-analysis:read' ],
					'created_at'   => '2026-01-01T00:00:00Z',
					'last_used'    => null,
					'is_active'    => true,
				],
			],
		];

		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( fn ( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'sanitize_key' )->alias( fn ( $v ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ) );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'get_option' )->alias( fn ( string $key, $default = false ) => $this->optionStore[ $key ] ?? $default );
		Functions\when( 'update_option' )->alias( function ( string $key, $value ) {
			$this->optionStore[ $key ] = $value;
			return true;
		} );
		Functions\when( 'get_users' )->justReturn( [ 1 ] );
		Functions\when( 'wp_set_current_user' )->justReturn( null );
		Functions\when( 'wp_get_current_user' )->alias( fn () => (object) [
			'ID'    => 1,
			'roles' => [ 'administrator' ],
		] );

		Functions\when( 'register_rest_route' )->alias( function ( string $namespace, string $route, array $args ): bool {
			$this->registeredRoutes[] = [
				'namespace' => $namespace,
				'route'     => $route,
				'args'      => $args,
			];
			return true;
		} );

		// Faithful WordPress do_action stub: executes callbacks in $GLOBALS['wp_filter'][$tag]
		// in priority order without catching exceptions.
		Functions\when( 'do_action' )->alias( function ( string $tag, ...$args ): void {
			$hook = $GLOBALS['wp_filter'][ $tag ] ?? null;
			if ( null === $hook ) {
				return;
			}
			$callbacks = is_object( $hook ) && property_exists( $hook, 'callbacks' ) ? $hook->callbacks : ( is_array( $hook ) ? $hook : [] );
			ksort( $callbacks, SORT_NUMERIC );
			foreach ( $callbacks as $entries ) {
				foreach ( $entries as $entry ) {
					$fn            = $entry['function'];
					$accepted_args = (int) ( $entry['accepted_args'] ?? 1 );
					$call_args     = $accepted_args <= 0 ? [] : array_slice( $args, 0, $accepted_args );
					call_user_func_array( $fn, $call_args );
				}
			}
		} );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', $this->previousErrorLog );
		if ( '' !== $this->tempErrorLog && file_exists( $this->tempErrorLog ) ) {
			@unlink( $this->tempErrorLog );
		}

		if ( null === $this->previousWpFilter ) {
			unset( $GLOBALS['wp_filter'] );
		} else {
			$GLOBALS['wp_filter'] = $this->previousWpFilter;
		}

		if ( null === $this->previousWpActions ) {
			unset( $GLOBALS['wp_actions'] );
		} else {
			$GLOBALS['wp_actions'] = $this->previousWpActions;
		}

		if ( method_exists( Router::class, 'reset_failed_addon_registrations' ) ) {
			Router::reset_failed_addon_registrations();
		}

		Monkey\tearDown();
		parent::tearDown();
	}

	private function findRouteCallback( string $namespace, string $route, string $method = 'GET' ): ?callable {
		foreach ( $this->registeredRoutes as $entry ) {
			if ( $entry['namespace'] !== $namespace || $entry['route'] !== $route ) {
				continue;
			}
			foreach ( $entry['args'] as $handler ) {
				if ( is_array( $handler ) && ( $handler['methods'] ?? '' ) === $method && is_callable( $handler['callback'] ?? null ) ) {
					return $handler['callback'];
				}
			}
		}
		return null;
	}

	public function testThrowingAddonIsIsolatedAndHealthyAddonStaysAvailable(): void {
		$hook = new AddonIsolationHookFixture();

		$hook->add(
			'broken_voxel_addon',
			static function (): void {
				throw new \Error(
					"Failed opening required '/var/www/html/wp-content/plugins/voxel-bundle/includes/bootstrap.php'\nStack trace:\n#0 /var/www/html/wp-includes/class-wp-hook.php(324): BrokenVoxel::register()"
				);
			},
			10
		);

		$hook->add(
			'healthy_addon',
			static function ( Registry $registry ): void {
				$registry->register( 'healthy-addon', [
					'label'        => 'Healthy Addon',
					'version'      => '1.2.3',
					'capabilities' => [ 'addon-analysis:read' ],
				] );
				register_rest_route( Router::NAMESPACE, '/healthy-addon/status', [
					[
						'methods'             => 'GET',
						'callback'            => static fn () => new WP_REST_Response( [ 'ok' => true ], 200 ),
						'permission_callback' => '__return_true',
					],
				] );
			},
			20
		);

		$GLOBALS['wp_filter']['elementeer_register_addons'] = $hook;

		Router::register();

		// Healthy addon is registered in Registry and its REST route is registered.
		$registered = Registry::get_instance()->get_addon( 'healthy-addon' );
		$this->assertNotNull( $registered, 'Healthy addon must still register after a sibling callback throws.' );
		$this->assertSame( 'Healthy Addon', $registered['label'] );

		$healthyCallback = $this->findRouteCallback( Router::NAMESPACE, '/healthy-addon/status', 'GET' );
		$this->assertNotNull( $healthyCallback, 'Healthy addon REST route must remain registered.' );

		$healthyResponse = $healthyCallback( new WP_REST_Request( 'GET', '/elementeer/v1/healthy-addon/status' ) );
		$this->assertInstanceOf( WP_REST_Response::class, $healthyResponse );
		$this->assertSame( [ 'ok' => true ], $healthyResponse->get_data() );

		// Failure was logged.
		$logContents = (string) file_get_contents( $this->tempErrorLog );
		$this->assertNotSame( '', trim( $logContents ), 'Broken addon failure must be written to error_log.' );
		$this->assertStringContainsString( 'broken_voxel_addon', $logContents );
	}

	public function testAddonsDetailedReportsFailedAddonWithSanitizedError(): void {
		$hook = new AddonIsolationHookFixture();

		$hook->add(
			'broken_external_adapter',
			static function (): void {
				throw new \RuntimeException(
					"Adapter init failed in /srv/site/wp-content/plugins/broken-adapter/includes/Init.php and C:\\inetpub\\wwwroot\\wp-content\\plugins\\broken\\Init.php\nStack trace:\n#0 /srv/site/wp-includes/class-wp-hook.php(324): BrokenAdapter::boot()"
				);
			},
			10
		);

		$hook->add(
			'healthy_addon',
			static function ( Registry $registry ): void {
				$registry->register( 'healthy-addon', [
					'label'        => 'Healthy Addon',
					'version'      => '1.0.0',
					'capabilities' => [ 'addon-analysis:read' ],
				] );
			},
			20
		);

		$GLOBALS['wp_filter']['elementeer_register_addons'] = $hook;

		Router::register();

		$detailedCallback = $this->findRouteCallback( Router::NAMESPACE, '/addons/detailed', 'GET' );
		$this->assertNotNull( $detailedCallback, 'GET /addons/detailed route must be registered.' );

		$request = new WP_REST_Request( 'GET', '/elementeer/v1/addons/detailed' );
		$request->set_header( 'X-Elementeer-Key', 'ek_test_addons_read' );

		$response = $detailedCallback( $request );
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'addons', $data );
		$this->assertArrayHasKey( 'total', $data );
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( 'healthy-addon', $data['addons'][0]['slug'] );

		$this->assertArrayHasKey( 'failed_addons', $data );
		$this->assertCount( 1, $data['failed_addons'] );

		$failed = $data['failed_addons'][0];
		$this->assertSame( 'broken_external_adapter', $failed['addon'] );
		$this->assertSame( 'failed', $failed['status'] );
		$this->assertIsString( $failed['error'] );
		$this->assertNotSame( '', $failed['error'] );
		$this->assertLessThanOrEqual( 160, strlen( $failed['error'] ) );

		// No stack trace and no filesystem paths may leak in the reported error.
		$encoded = (string) json_encode( $data['failed_addons'] );
		$this->assertStringNotContainsString( '/srv/site', $encoded );
		$this->assertStringNotContainsString( 'wp-content', $encoded );
		$this->assertStringNotContainsString( 'Init.php', $encoded );
		$this->assertStringNotContainsString( 'inetpub', $encoded );
		$this->assertStringNotContainsString( 'Stack trace', $encoded );
		$this->assertStringNotContainsString( '#0 ', $encoded );
		$this->assertStringNotContainsString( "\n", $failed['error'] );
	}

	public function testAddonsDetailedPreservesAuthErrors(): void {
		Router::register();

		$detailedCallback = $this->findRouteCallback( Router::NAMESPACE, '/addons/detailed', 'GET' );
		$this->assertNotNull( $detailedCallback );

		$response = $detailedCallback( new WP_REST_Request( 'GET', '/elementeer/v1/addons/detailed' ) );
		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'elementeer_invalid_key', $response->get_error_code() );
	}
}
