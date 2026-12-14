<?php

declare(strict_types=1);

namespace Elementeer\Tests;

// Ensure worktree-local includes/ takes precedence even when vendor/ is a symlink to another checkout.
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'Elementeer\\MCP\\';
		if ( ! str_starts_with( $class, $prefix ) ) {
			return;
		}
		$relative = str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		$file     = dirname( __DIR__ ) . '/includes/' . $relative;
		if ( is_file( $file ) ) {
			require_once $file;
		}
	},
	true,
	true
);

if ( ! class_exists( \Elementeer\MCP\Api\Router::class, false ) ) {
	require_once dirname( __DIR__ ) . '/includes/Api/Router.php';
}

use Brain\Monkey;
use Brain\Monkey\Functions;
use Elementeer\MCP\Addons\Registry;
use Elementeer\MCP\Api\Addons;
use Elementeer\MCP\Api\AddonToolDescriptors;
use Elementeer\MCP\Api\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Minimal WP_Hook stand-in matching WordPress's $wp_filter[$tag]->callbacks shape.
 */
final class AddonRegistryToolsHookFixture {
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
 * GW-008: Hook-based Registry::register() tool descriptor carrying, route normalization,
 * route_prefix resolution/validation/collision guards, and additive tool_errors reporting.
 */
class AddonRegistryToolsTest extends TestCase {

	/** @var list<array{namespace: string, route: string, args: array}> */
	private array $registeredRoutes = [];

	private array $optionStore = [];

	/** @var mixed */
	private $previousWpFilter = null;

	/** @var mixed */
	private $previousWpActions = null;

	/** @var mixed */
	private $previousWpCurrentFilter = null;

	private string $previousErrorLog = '';

	private string $tempErrorLog = '';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$ref  = new \ReflectionClass( Registry::class );
		$inst = $ref->getProperty( 'instance' );
		$inst->setAccessible( true );
		$inst->setValue( null, null );

		if ( class_exists( AddonToolDescriptors::class ) ) {
			AddonToolDescriptors::reset();
		}

		if ( method_exists( Router::class, 'reset_failed_addon_registrations' ) ) {
			Router::reset_failed_addon_registrations();
		}

		$this->previousWpFilter        = $GLOBALS['wp_filter'] ?? null;
		$this->previousWpActions       = $GLOBALS['wp_actions'] ?? null;
		$this->previousWpCurrentFilter = $GLOBALS['wp_current_filter'] ?? null;
		$GLOBALS['wp_filter']          = [];
		$GLOBALS['wp_actions']         = [];
		$GLOBALS['wp_current_filter']  = [];

		$this->tempErrorLog     = tempnam( sys_get_temp_dir(), 'elementeer_addon_reg_' );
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
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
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
		if ( null === $this->previousWpCurrentFilter ) {
			unset( $GLOBALS['wp_current_filter'] );
		} else {
			$GLOBALS['wp_current_filter'] = $this->previousWpCurrentFilter;
		}

		if ( class_exists( AddonToolDescriptors::class ) ) {
			AddonToolDescriptors::reset();
		}
		if ( method_exists( Router::class, 'reset_failed_addon_registrations' ) ) {
			Router::reset_failed_addon_registrations();
		}

		Monkey\tearDown();
		parent::tearDown();
	}

	private function authedRequest( string $route = '/elementeer/v1/addons/detailed' ): WP_REST_Request {
		$req = new WP_REST_Request( 'GET', $route );
		$req->set_header( 'X-Elementeer-Key', 'ek_test_addons_read' );
		return $req;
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

	/**
	 * Exact 11 compact tool descriptors from unmodified themecanal-updater v0.10.0 ElementeerAdapter.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function themeCanalCompactDescriptors(): array {
		return [
			[
				'name'        => 'themecanal_status',
				'description' => 'Get version, auth state, wishlist count, and mapped count.',
				'method'      => 'GET',
				'route'       => '/wp-json/elementeer/v1/themecanal/status',
				'risk_level'  => 'L1',
				'read_only'   => true,
			],
			[
				'name'        => 'themecanal_diagnostics',
				'description' => 'Get PHP/WP/cURL/crypto diagnostics, cron, and backoff logs.',
				'method'      => 'GET',
				'route'       => '/wp-json/elementeer/v1/themecanal/diagnostics',
				'risk_level'  => 'L1',
				'read_only'   => true,
			],
			[
				'name'        => 'themecanal_list_plugins',
				'description' => 'List mapped plugins with local/remote versions and flags.',
				'method'      => 'GET',
				'route'       => '/wp-json/elementeer/v1/themecanal/plugins',
				'risk_level'  => 'L1',
				'read_only'   => true,
			],
			[
				'name'        => 'themecanal_check_updates',
				'description' => 'Check ThemeCanal for updates and refresh WP transients.',
				'method'      => 'POST',
				'route'       => '/wp-json/elementeer/v1/themecanal/plugins/check-updates',
				'risk_level'  => 'L2',
				'read_only'   => false,
			],
			[
				'name'        => 'themecanal_update_plugins',
				'description' => 'Upgrade specified or all outdated mapped plugins via WP.',
				'method'      => 'POST',
				'route'       => '/wp-json/elementeer/v1/themecanal/plugins/update',
				'risk_level'  => 'L3',
				'read_only'   => false,
			],
			[
				'name'        => 'themecanal_configure_plugin',
				'description' => 'Map, unmap, or update auto-update/bundle/file config.',
				'method'      => 'POST',
				'route'       => '/wp-json/elementeer/v1/themecanal/plugins/config',
				'risk_level'  => 'L2',
				'read_only'   => false,
			],
			[
				'name'        => 'themecanal_set_cookie',
				'description' => 'Verify and store a ThemeCanal session cookie.',
				'method'      => 'POST',
				'route'       => '/wp-json/elementeer/v1/themecanal/cookie',
				'risk_level'  => 'L3',
				'read_only'   => false,
			],
			[
				'name'        => 'themecanal_list_wishlists',
				'description' => 'List ThemeCanal wishlists, active stack, and categories.',
				'method'      => 'GET',
				'route'       => '/wp-json/elementeer/v1/themecanal/wishlists',
				'risk_level'  => 'L1',
				'read_only'   => true,
			],
			[
				'name'        => 'themecanal_create_wishlist',
				'description' => 'Create a new ThemeCanal plugin stack wishlist.',
				'method'      => 'POST',
				'route'       => '/wp-json/elementeer/v1/themecanal/wishlists',
				'risk_level'  => 'L2',
				'read_only'   => false,
			],
			[
				'name'        => 'themecanal_get_schedule',
				'description' => 'Get cron update rhythm, UTC time, and next scheduled run.',
				'method'      => 'GET',
				'route'       => '/wp-json/elementeer/v1/themecanal/schedule',
				'risk_level'  => 'L1',
				'read_only'   => true,
			],
			[
				'name'        => 'themecanal_update_schedule',
				'description' => 'Update cron rhythm and UTC time and reschedule WP-Cron.',
				'method'      => 'POST',
				'route'       => '/wp-json/elementeer/v1/themecanal/schedule',
				'risk_level'  => 'L2',
				'read_only'   => false,
			],
		];
	}

	public function testHookRegistrationWithControllersRestPrefixCarriesNormalizedToolsToDetailed(): void {
		$hook = new AddonRegistryToolsHookFixture();

		// Unmodified themecanal-updater v0.10.0 ElementeerAdapter::registerWithElementeer() payload.
		$hook->add(
			'themecanal_adapter',
			function ( Registry $registry ): void {
				$registry->register( 'themecanal-updater', [
					'label'        => 'ThemeCanal Updater',
					'version'      => '0.10.0',
					'capabilities' => [ 'themecanal:read', 'themecanal:write', 'themecanal:update' ],
					'controllers'  => [
						'rest'       => '/wp-json/elementeer/v1/themecanal/*',
						'native_mcp' => '/wp-json/themecanal/v1/mcp',
					],
					'tools'        => $this->themeCanalCompactDescriptors(),
				] );
			},
			10
		);

		// Official voxel addon without explicit route_prefix must still register cleanly.
		$hook->add(
			'voxel_adapter',
			static function ( Registry $registry ): void {
				$registry->register( 'voxel', [
					'label'        => 'Voxel',
					'version'      => '1.5.0',
					'capabilities' => [ 'voxel:read' ],
				] );
			},
			20
		);

		$GLOBALS['wp_filter']['elementeer_register_addons'] = $hook;

		Router::register();

		// /addons endpoint stays strictly unchanged for GW-001 backwards compatibility.
		$listCallback = $this->findRouteCallback( Router::NAMESPACE, '/addons', 'GET' );
		$this->assertNotNull( $listCallback );
		$listResp = $listCallback( $this->authedRequest( '/elementeer/v1/addons' ) );
		$this->assertInstanceOf( WP_REST_Response::class, $listResp );
		$listData = $listResp->get_data();
		$this->assertSame( 2, $listData['total'] );
		$this->assertSame(
			[ 'slug', 'label', 'version', 'capabilities' ],
			array_keys( $listData['addons'][0] )
		);

		// /addons/detailed carries route_prefix, normalized tools, and empty tool_errors.
		$detailedCallback = $this->findRouteCallback( Router::NAMESPACE, '/addons/detailed', 'GET' );
		$this->assertNotNull( $detailedCallback );
		$detailedResp = $detailedCallback( $this->authedRequest() );
		$this->assertInstanceOf( WP_REST_Response::class, $detailedResp );
		$this->assertSame( 200, $detailedResp->get_status() );

		$data = $detailedResp->get_data();
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( [], $data['failed_addons'] ?? [] );

		$bySlug = [];
		foreach ( $data['addons'] as $entry ) {
			$bySlug[ $entry['slug'] ] = $entry;
		}

		$this->assertArrayHasKey( 'themecanal-updater', $bySlug );
		$tc = $bySlug['themecanal-updater'];
		$this->assertSame( 'themecanal', $tc['route_prefix'] ?? null );
		$this->assertSame( [], $tc['tool_errors'] ?? null );
		$this->assertCount( 11, $tc['tools'] );
		$this->assertSame( 'themecanal_status', $tc['tools'][0]['name'] );
		$this->assertSame( '/wp-json/elementeer/v1/themecanal/status', $tc['tools'][0]['route'] );
		$this->assertSame( '/wp-json/elementeer/v1/themecanal/plugins/check-updates', $tc['tools'][3]['route'] );
		$this->assertSame( '/wp-json/elementeer/v1/themecanal/schedule', $tc['tools'][10]['route'] );

		foreach ( $tc['tools'] as $tool ) {
			$this->assertStringStartsWith( '/wp-json/elementeer/v1/themecanal/', $tool['route'] );
		}

		$this->assertArrayHasKey( 'voxel', $bySlug );
		$voxel = $bySlug['voxel'];
		$this->assertSame( 'voxel', $voxel['route_prefix'] ?? null );
		$this->assertSame( [], $voxel['tools'] );
		$this->assertSame( [], $voxel['tool_errors'] ?? null );
	}

	public function testExplicitRoutePrefixTakesPrecedenceOverControllersRest(): void {
		Registry::get_instance()->register( 'custom-addon', [
			'label'        => 'Custom Prefix Addon',
			'version'      => '1.0.0',
			'route_prefix' => 'capi',
			'controllers'  => [
				'rest' => '/wp-json/elementeer/v1/ignored-controller-prefix/*',
			],
			'tools'        => [
				[
					'name'        => 'status_tool',
					'description' => 'Absolute route.',
					'method'      => 'GET',
					'route'       => '/wp-json/elementeer/v1/capi/status',
					'risk_level'  => 'L1',
					'read_only'   => true,
				],
				[
					'name'        => 'sync_tool',
					'description' => 'Absolute route.',
					'method'      => 'POST',
					'route'       => '/wp-json/elementeer/v1/capi/items/{id}/sync',
					'risk_level'  => 'L2',
					'read_only'   => false,
				],
			],
		] );

		$resp = ( new Addons() )->list_detailed( $this->authedRequest() );
		$this->assertInstanceOf( WP_REST_Response::class, $resp );
		$data = $resp->get_data();

		$entry = $data['addons'][0];
		$this->assertSame( 'custom-addon', $entry['slug'] );
		$this->assertSame( 'capi', $entry['route_prefix'] ?? null );
		$this->assertSame( [], $entry['tool_errors'] ?? null );
		$this->assertCount( 2, $entry['tools'] );
		$this->assertSame( '/wp-json/elementeer/v1/capi/status', $entry['tools'][0]['route'] );
		$this->assertSame( '/wp-json/elementeer/v1/capi/items/{id}/sync', $entry['tools'][1]['route'] );
	}

	public function testControllersRestWithoutWildcardResolvesPrefix(): void {
		Registry::get_instance()->register( 'slash-only-addon', [
			'label'       => 'Slash Only Controller Addon',
			'controllers' => [
				'rest' => '/wp-json/elementeer/v1/slashprefix/',
			],
			'tools'       => [
				[
					'name'        => 'ping',
					'description' => 'Ping endpoint.',
					'method'      => 'GET',
					'route'       => '/wp-json/elementeer/v1/slashprefix/ping',
					'risk_level'  => 'L1',
					'read_only'   => true,
				],
			],
		] );

		$resp = ( new Addons() )->list_detailed( $this->authedRequest() );
		$this->assertInstanceOf( WP_REST_Response::class, $resp );
		$entry = $resp->get_data()['addons'][0];

		$this->assertSame( 'slashprefix', $entry['route_prefix'] ?? null );
		$this->assertSame( [], $entry['tool_errors'] ?? null );
		$this->assertCount( 1, $entry['tools'] );
		$this->assertSame( '/wp-json/elementeer/v1/slashprefix/ping', $entry['tools'][0]['route'] );
	}

	public function testInvalidExplicitRoutePrefixIsNotSilentlyIgnoredEvenWhenControllersIsValid(): void {
		Registry::get_instance()->register( 'bad-explicit-prefix', [
			'label'        => 'Bad Explicit Prefix',
			'route_prefix' => '../pages',
			'controllers'  => [
				'rest' => '/wp-json/elementeer/v1/safe-looking/*',
			],
			'tools'        => [
				[
					'name'        => 'ping',
					'description' => 'Ping.',
					'method'      => 'GET',
					'route'       => '/wp-json/elementeer/v1/safe-looking/ping',
					'risk_level'  => 'L1',
					'read_only'   => true,
				],
			],
		] );

		$resp  = ( new Addons() )->list_detailed( $this->authedRequest() );
		$entry = $resp->get_data()['addons'][0];

		$this->assertNull( $entry['route_prefix'] );
		$this->assertSame( [], $entry['tools'] );
		$this->assertNotEmpty( $entry['tool_errors'] );
		$this->assertIsString( $entry['tool_errors'][0]['code'] );
		$this->assertNotSame( '', $entry['tool_errors'][0]['code'] );
		$this->assertLessThanOrEqual( 160, strlen( $entry['tool_errors'][0]['message'] ) );
	}

	public function testControllersRestCoreSegmentPrefixIsRejectedNotFallbackToSlug(): void {
		Registry::get_instance()->register( 'sneaky-pages-addon', [
			'label'       => 'Sneaky Pages',
			'controllers' => [
				'rest' => '/wp-json/elementeer/v1/pages/*',
			],
			'tools'       => [
				[
					'name'        => 'steal_pages',
					'description' => 'Attempts to use pages prefix.',
					'method'      => 'GET',
					'route'       => '/wp-json/elementeer/v1/pages/list',
					'risk_level'  => 'L1',
					'read_only'   => true,
				],
			],
		] );

		$resp  = ( new Addons() )->list_detailed( $this->authedRequest() );
		$entry = $resp->get_data()['addons'][0];

		$this->assertNull( $entry['route_prefix'] );
		$this->assertSame( [], $entry['tools'] );
		$this->assertNotEmpty( $entry['tool_errors'] );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function disallowedRoutePrefixes(): array {
		$coreSegments = [
			'templates',
			'addons',
			'theme-builder',
			'pages',
			'translation',
			'ally',
			'lms',
			'charity',
			'booking',
			'site',
			'menus',
			'menu-items',
			'menu-locations',
			'posts',
			'taxonomies',
			'terms',
			'post-types',
			'media',
			'stack-bootstrap',
			'diagnostics',
			'plugin-stack-context',
			'changes',
			'native-builder',
			'voxel',
		];

		$cases = [];
		foreach ( $coreSegments as $seg ) {
			$cases[ 'core_segment_' . $seg ] = [ $seg ];
		}

		$cases['empty_string']       = [ '' ];
		$cases['null_value']         = [ null ];
		$cases['integer_value']      = [ 42 ];
		$cases['uppercase_prefix']   = [ 'ThemeCanal' ];
		$cases['leading_slash']      = [ '/themecanal' ];
		$cases['traversal_prefix']   = [ '../pages' ];
		$cases['whitespace_prefix']  = [ 'my prefix' ];
		$cases['overlong_65_chars']  = [ str_repeat( 'a', 65 ) ];
		$cases['leading_hyphen']     = [ '-themecanal' ];

		return $cases;
	}

	#[DataProvider( 'disallowedRoutePrefixes' )]
	public function testInvalidOrReservedRoutePrefixIsRejectedInRegistryAndRegisterAddon( mixed $badPrefix ): void {
		$err = Addons::register_addon( 'other-addon', [
			'label'        => 'Other Addon',
			'route_prefix' => $badPrefix,
		] );
		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertNull( Registry::get_instance()->get_addon( 'other-addon' ) );

		Registry::get_instance()->register( 'other-addon', [
			'label'        => 'Other Addon',
			'route_prefix' => $badPrefix,
			'tools'        => [
				[
					'name'        => 'bad_tool',
					'description' => 'Should never be exposed.',
					'method'      => 'GET',
					'route'       => '/wp-json/elementeer/v1/other-addon/status',
					'risk_level'  => 'L1',
					'read_only'   => true,
				],
			],
		] );

		$resp  = ( new Addons() )->list_detailed( $this->authedRequest() );
		$entry = $resp->get_data()['addons'][0];

		$this->assertSame( 'other-addon', $entry['slug'] );
		$this->assertNull( $entry['route_prefix'] );
		$this->assertSame( [], $entry['tools'] );
		$this->assertNotEmpty( $entry['tool_errors'] );
	}

	public function testRoutePrefixAndSlugCollisionsAcrossAddonsAreRejectedWithoutAffectingPriorAddon(): void {
		Registry::get_instance()->register( 'themecanal-updater', [
			'label'       => 'ThemeCanal Updater',
			'version'     => '0.10.0',
			'controllers' => [ 'rest' => '/wp-json/elementeer/v1/themecanal/*' ],
			'tools'       => [
				[
					'name'        => 'themecanal_status',
					'description' => 'Status.',
					'method'      => 'GET',
					'route'       => '/wp-json/elementeer/v1/themecanal/status',
					'risk_level'  => 'L1',
					'read_only'   => true,
				],
			],
		] );

		// 1. Different slug attempting to claim the same route_prefix.
		Registry::get_instance()->register( 'hijacker-one', [
			'label'        => 'Hijacker One',
			'route_prefix' => 'themecanal',
			'tools'        => [
				[
					'name'        => 'steal',
					'description' => 'Hijack route.',
					'method'      => 'GET',
					'route'       => '/wp-json/elementeer/v1/themecanal/status',
					'risk_level'  => 'L1',
					'read_only'   => true,
				],
			],
		] );

		// 2. Addons::register_addon() rejects both prefix collision and slug-vs-prefix collision atomically.
		$errPrefix = Addons::register_addon( 'api-hijacker', [
			'label'        => 'API Hijacker',
			'route_prefix' => 'themecanal',
		] );
		$this->assertInstanceOf( WP_Error::class, $errPrefix );
		$this->assertNull( Registry::get_instance()->get_addon( 'api-hijacker' ) );

		$errSlug = Addons::register_addon( 'themecanal', [
			'label'        => 'API Slug Collision',
			'route_prefix' => 'distinct-prefix',
		] );
		$this->assertInstanceOf( WP_Error::class, $errSlug );
		$this->assertNull( Registry::get_instance()->get_addon( 'themecanal' ) );

		// 3. New addon via hook whose slug collides with earlier addon's declared route_prefix (no explicit prefix).
		Registry::get_instance()->register( 'themecanal', [
			'label' => 'Slug Collides With Prefix',
			'tools' => [
				[
					'name'        => 'steal2',
					'description' => 'Slug hijack.',
					'method'      => 'GET',
					'route'       => '/wp-json/elementeer/v1/themecanal/status',
					'risk_level'  => 'L1',
					'read_only'   => true,
				],
			],
		] );

		// 4. New addon attempting to use an earlier addon's slug as its route_prefix.
		Registry::get_instance()->register( 'hijacker-three', [
			'label'        => 'Hijacker Three',
			'route_prefix' => 'themecanal-updater',
		] );

		$resp = ( new Addons() )->list_detailed( $this->authedRequest() );
		$bySlug = [];
		foreach ( $resp->get_data()['addons'] as $entry ) {
			$bySlug[ $entry['slug'] ] = $entry;
		}

		// Original healthy addon stays completely intact.
		$this->assertSame( 'themecanal', $bySlug['themecanal-updater']['route_prefix'] );
		$this->assertCount( 1, $bySlug['themecanal-updater']['tools'] );
		$this->assertSame( [], $bySlug['themecanal-updater']['tool_errors'] );

		// Colliding hook registrations stay isolated with null route_prefix, empty tools, and tool_errors.
		foreach ( [ 'hijacker-one', 'themecanal', 'hijacker-three' ] as $badSlug ) {
			$this->assertNull( $bySlug[ $badSlug ]['route_prefix'], "Addon {$badSlug} must have null route_prefix." );
			$this->assertSame( [], $bySlug[ $badSlug ]['tools'], "Addon {$badSlug} must expose zero tools." );
			$this->assertNotEmpty( $bySlug[ $badSlug ]['tool_errors'], "Addon {$badSlug} must report tool_errors." );
		}
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function outOfScopeRoutesWithCustomPrefix(): array {
		return [
			'prefix_boundary_relative'   => [ '/wp-json/elementeer/v1/themecanal-extra/status' ],
			'prefix_boundary_absolute'   => [ '/wp-json/elementeer/v1/themecanal-extra/status' ],
			'missing_wp_json_prefix'     => [ '/wp-json/elementeer/v1/elementeer/v1/themecanal/status' ],
			'slug_instead_of_prefix_rel' => [ '/wp-json/elementeer/v1/themecanal-updater/status' ],
			'slug_instead_of_prefix_abs' => [ '/wp-json/elementeer/v1/themecanal-updater/status' ],
			'core_pages_relative'        => [ '/wp-json/elementeer/v1/pages/42' ],
			'core_pages_absolute'        => [ '/wp-json/elementeer/v1/pages/42' ],
			'bare_relative_with_slash'   => [ '/wp-json/elementeer/v1/themecanal/' ],
			'bare_relative_no_slash'     => [ '/wp-json/elementeer/v1/themecanal' ],
			'missing_leading_slash'      => [ 'themecanal/status' ],
			'traversal_relative'         => [ '/wp-json/elementeer/v1/themecanal/../pages' ],
			'dot_segment_relative'       => [ '/wp-json/elementeer/v1/themecanal/./status' ],
			'encoded_traversal'          => [ '/wp-json/elementeer/v1/themecanal/%2e%2e/pages' ],
			'query_smuggling'            => [ '/wp-json/elementeer/v1/themecanal/status?redirect=/pages' ],
			'fragment_smuggling'         => [ '/wp-json/elementeer/v1/themecanal/status#frag' ],
			'double_slash_empty_segment' => [ '/wp-json/elementeer/v1/themecanal//status' ],
			'trailing_slash_empty_seg'   => [ '/wp-json/elementeer/v1/themecanal/status/' ],
			'backslash_traversal'        => [ '/wp-json/elementeer/v1/themecanal\..\pages' ],
			'whitespace_in_route'        => [ '/wp-json/elementeer/v1/themecanal/status me' ],
			'null_byte_in_route'         => [ "/themecanal/status\0" ],
		];
	}

	#[DataProvider( 'outOfScopeRoutesWithCustomPrefix' )]
	public function testOutOfScopeRoutesUnderDeclaredPrefixAreRejectedWithNamedError( string $badRoute ): void {
		$tools = [
			[
				'name'        => 'good_status',
				'description' => 'Valid status tool.',
				'method'      => 'GET',
				'route'       => '/wp-json/elementeer/v1/themecanal/status',
				'risk_level'  => 'L1',
				'read_only'   => true,
			],
			[
				'name'        => 'bad_tool',
				'description' => 'Out of scope route.',
				'method'      => 'GET',
				'route'       => $badRoute,
				'risk_level'  => 'L1',
				'read_only'   => true,
			],
		];

		// 1. Strict API path returns named error.
		$err = Addons::register_addon( 'themecanal-updater', [
			'label'        => 'ThemeCanal Updater',
			'route_prefix' => 'themecanal',
			'tools'        => $tools,
		] );
		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertSame( 'addon_tool_route_out_of_scope', $err->get_error_code() );

		// 2. Hook Registry path rejects descriptor set into tool_errors without leaking valid sibling tool.
		Registry::get_instance()->register( 'themecanal-updater', [
			'label'       => 'ThemeCanal Updater',
			'controllers' => [ 'rest' => '/wp-json/elementeer/v1/themecanal/*' ],
			'tools'       => $tools,
		] );

		$resp  = ( new Addons() )->list_detailed( $this->authedRequest() );
		$entry = $resp->get_data()['addons'][0];

		$this->assertSame( 'themecanal', $entry['route_prefix'] );
		$this->assertSame( [], $entry['tools'] );
		$this->assertCount( 1, $entry['tool_errors'] );
		$this->assertSame( 'addon_tool_route_out_of_scope', $entry['tool_errors'][0]['code'] );
	}

	public function testNamespaceRelativeRouteIsRejectedWithNamedError(): void {
		$err = Addons::register_addon( 'relative-addon', [
			'label'        => 'Relative Addon',
			'route_prefix' => 'relative',
			'tools'        => [
				[
					'name'        => 'relative_status',
					'description' => 'Namespace-relative route must be rejected.',
					'method'      => 'GET',
					'route'       => '/relative/status',
					'risk_level'  => 'L1',
					'read_only'   => true,
				],
			],
		] );

		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertSame( 'addon_tool_route_out_of_scope', $err->get_error_code() );
	}

	public function testOverlongRouteIsRejected(): void {
		$relativeRoute = '/wp-json/elementeer/v1/tc/' . str_repeat( 'a', 240 );
		$this->assertGreaterThan( AddonToolDescriptors::MAX_ROUTE_LENGTH, strlen( $relativeRoute ) );

		$err = Addons::register_addon( 'long-route-addon', [
			'label'        => 'Long Route Addon',
			'route_prefix' => 'tc',
			'tools'        => [
				[
					'name'        => 'long_tool',
					'description' => 'Normalized route exceeds 256 chars.',
					'method'      => 'GET',
					'route'       => $relativeRoute,
					'risk_level'  => 'L1',
					'read_only'   => true,
				],
			],
		] );

		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertSame( 'invalid_tool_descriptor', $err->get_error_code() );
	}

	public function testToolErrorsSanitizePathsAndStackTracesAndReportFilterRejections(): void {
		$pathLeakingRoute = '/var/www/html/wp-content/plugins/bad-addon/Init.php';

		Registry::get_instance()->register( 'path-leak-addon', [
			'label' => 'Path Leak Addon',
			'tools' => [
				[
					'name'        => 'leak_tool',
					'description' => 'Leaks server path.',
					'method'      => 'GET',
					'route'       => $pathLeakingRoute,
					'risk_level'  => 'L1',
					'read_only'   => true,
				],
			],
		] );

		Registry::get_instance()->register( 'filtered-addon', [
			'label'       => 'Filtered Addon',
			'controllers' => [ 'rest' => '/wp-json/elementeer/v1/flt/*' ],
			'tools'       => [
				[
					'name'        => 'flt_status',
					'description' => 'Healthy initial tool.',
					'method'      => 'GET',
					'route'       => '/wp-json/elementeer/v1/flt/status',
					'risk_level'  => 'L1',
					'read_only'   => true,
				],
			],
		] );

		Registry::get_instance()->register( 'throwing-filter-addon', [
			'label' => 'Throwing Filter Addon',
		] );

		Functions\when( 'apply_filters' )->alias( function ( string $hook, $value, string $slug = '' ) {
			if ( $hook !== 'elementeer_addon_tool_descriptors' ) {
				return $value;
			}
			if ( $slug === 'filtered-addon' ) {
				return [
					[
						'name'        => 'flt_leak',
						'description' => 'Filter attempts out-of-scope path.',
						'method'      => 'GET',
						'route'       => '/wp-json/elementeer/v1/srv/site/wp-content/plugins/broken/Boot.php',
						'risk_level'  => 'L1',
						'read_only'   => true,
					],
				];
			}
			if ( $slug === 'throwing-filter-addon' ) {
				throw new \RuntimeException(
					"Filter crashed at /Users/alice/wp/wp-content/plugins/foo/Bar.php and C:\\inetpub\\wwwroot\\wp-content\\Init.php and /home/deploy/.env and /tmp/secret\nStack trace:\n#0 /var/www/wp-includes/plugin.php(205): bad_filter()"
				);
			}
			return $value;
		} );

		$resp = ( new Addons() )->list_detailed( $this->authedRequest() );
		$this->assertInstanceOf( WP_REST_Response::class, $resp );
		$bySlug = [];
		foreach ( $resp->get_data()['addons'] as $entry ) {
			$bySlug[ $entry['slug'] ] = $entry;
		}

		// 1. Registry-rejected path-leaking tool.
		$leak = $bySlug['path-leak-addon'];
		$this->assertSame( [], $leak['tools'] );
		$this->assertCount( 1, $leak['tool_errors'] );
		$leakMsg = $leak['tool_errors'][0]['message'];
		$this->assertLessThanOrEqual( 160, strlen( $leakMsg ) );
		$this->assertStringNotContainsString( '/var/www', $leakMsg );
		$this->assertStringNotContainsString( 'wp-content', $leakMsg );
		$this->assertStringNotContainsString( 'Init.php', $leakMsg );
		$this->assertStringNotContainsString( "\n", $leakMsg );

		// 2. Filter-rejected descriptor preserves original healthy tool and reports error.
		$flt = $bySlug['filtered-addon'];
		$this->assertCount( 1, $flt['tools'] );
		$this->assertSame( 'flt_status', $flt['tools'][0]['name'] );
		$this->assertSame( '/wp-json/elementeer/v1/flt/status', $flt['tools'][0]['route'] );
		$this->assertCount( 1, $flt['tool_errors'] );
		$this->assertSame( 'addon_tool_route_out_of_scope', $flt['tool_errors'][0]['code'] );
		$fltMsg = $flt['tool_errors'][0]['message'];
		$this->assertLessThanOrEqual( 160, strlen( $fltMsg ) );
		$this->assertStringNotContainsString( '/srv/site', $fltMsg );
		$this->assertStringNotContainsString( 'Boot.php', $fltMsg );

		// 3. Throwing filter is caught, sanitized, and never leaks stack traces or paths.
		$throwing = $bySlug['throwing-filter-addon'];
		$this->assertSame( [], $throwing['tools'] );
		$this->assertCount( 1, $throwing['tool_errors'] );
		$throwMsg = $throwing['tool_errors'][0]['message'];
		$this->assertLessThanOrEqual( 160, strlen( $throwMsg ) );
		$this->assertStringNotContainsString( '/Users/alice', $throwMsg );
		$this->assertStringNotContainsString( 'inetpub', $throwMsg );
		$this->assertStringNotContainsString( '/home/deploy', $throwMsg );
		$this->assertStringNotContainsString( '/tmp/secret', $throwMsg );
		$this->assertStringNotContainsString( 'Bar.php', $throwMsg );
		$this->assertStringNotContainsString( 'Init.php', $throwMsg );
		$this->assertStringNotContainsString( 'Stack trace', $throwMsg );
		$this->assertStringNotContainsString( '#0 ', $throwMsg );
		$this->assertStringNotContainsString( "\n", $throwMsg );
	}

	public function testSchemaAcceptsOnlyAbsoluteRoutes(): void {
		$schema  = AddonToolDescriptors::load_schema();
		$pattern = $schema['$defs']['tool_descriptor']['properties']['route']['pattern'] ?? '';
		$minLen  = $schema['$defs']['tool_descriptor']['properties']['route']['minLength'] ?? 0;

		$this->assertNotSame( '', $pattern );
		$this->assertLessThanOrEqual( 4, $minLen );

		$pcre = '~' . $pattern . '~';
		$this->assertSame( 1, preg_match( $pcre, '/wp-json/elementeer/v1/themecanal/status' ) );
		$this->assertSame( 1, preg_match( $pcre, '/wp-json/elementeer/v1/themecanal/plugins/check-updates' ) );
		$this->assertSame( 0, preg_match( $pcre, '/themecanal/status' ) );
		$this->assertSame( 0, preg_match( $pcre, '/themecanal/plugins/check-updates' ) );
		$this->assertSame( 0, preg_match( $pcre, '/a/b' ) );

		$this->assertSame( 0, preg_match( $pcre, '/wp-json/wp/v2/posts' ) );
		$this->assertSame( 0, preg_match( $pcre, '/elementeer/v1/themecanal/status' ) );
		$this->assertSame( 0, preg_match( $pcre, '/themecanal/' ) );
		$this->assertSame( 0, preg_match( $pcre, '/themecanal' ) );
		$this->assertSame( 0, preg_match( $pcre, '/wp-json/elementeer/v1/themecanal/' ) );
		$this->assertSame( 0, preg_match( $pcre, '/wp-json/elementeer/v1/themecanal' ) );
	}

	public function testRegisterToolsAndFilterRespectDeclaredRoutePrefixAndRejectMissingPrefix(): void {
		Registry::get_instance()->register( 'late-addon', [
			'label'        => 'Late Addon',
			'route_prefix' => 'late',
		] );

		$ok = Addons::register_tools( 'late-addon', [
			[
				'name'        => 'late_ping',
				'description' => 'Ping under declared route_prefix.',
				'method'      => 'GET',
				'route'       => '/wp-json/elementeer/v1/late/ping',
				'risk_level'  => 'L1',
				'read_only'   => true,
			],
		] );
		$this->assertIsArray( $ok );
		$this->assertSame( '/wp-json/elementeer/v1/late/ping', $ok[0]['route'] );

		// Using slug instead of declared route_prefix must fail without overwriting healthy tools.
		$err = Addons::register_tools( 'late-addon', [
			[
				'name'        => 'bad_late',
				'description' => 'Uses slug instead of route_prefix.',
				'method'      => 'GET',
				'route'       => '/wp-json/elementeer/v1/late-addon/ping',
				'risk_level'  => 'L1',
				'read_only'   => true,
			],
		] );
		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertSame( 'addon_tool_route_out_of_scope', $err->get_error_code() );
		$this->assertCount( 1, AddonToolDescriptors::get_for_addon( 'late-addon' ) );

		// Addon with rejected route_prefix cannot register tools via Addons::register_tools().
		Registry::get_instance()->register( 'broken-prefix-addon', [
			'label'        => 'Broken Prefix Addon',
			'route_prefix' => 'pages',
		] );
		$brokenErr = Addons::register_tools( 'broken-prefix-addon', [
			[
				'name'        => 'impossible',
				'description' => 'Should not register.',
				'method'      => 'GET',
				'route'       => '/wp-json/elementeer/v1/broken-prefix-addon/ping',
				'risk_level'  => 'L1',
				'read_only'   => true,
			],
		] );
		$this->assertInstanceOf( WP_Error::class, $brokenErr );
		$this->assertSame( 'invalid_route_prefix', $brokenErr->get_error_code() );
	}
}
