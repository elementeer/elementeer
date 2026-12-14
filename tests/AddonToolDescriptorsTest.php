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

use Brain\Monkey;
use Brain\Monkey\Functions;
use Elementeer\MCP\Addons\Registry;
use Elementeer\MCP\Api\Addons;
use Elementeer\MCP\Api\AddonToolDescriptors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * GW-001 / ELM-ADDON-002: Addon tool descriptor schema, route-prefix enforcement,
 * cross-addon isolation on rejection, and additive exposure in GET /addons/detailed.
 */
class AddonToolDescriptorsTest extends TestCase {

	private array $optionStore = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		// Reset Registry singleton state between tests.
		$ref  = new \ReflectionClass( Registry::class );
		$inst = $ref->getProperty( 'instance' );
		$inst->setAccessible( true );
		$inst->setValue( null, null );

		if ( class_exists( AddonToolDescriptors::class ) ) {
			AddonToolDescriptors::reset();
		}

		$this->optionStore = [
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
		Functions\when( 'do_action' )->justReturn( null );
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
	}

	protected function tearDown(): void {
		if ( class_exists( AddonToolDescriptors::class ) ) {
			AddonToolDescriptors::reset();
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	private function authedRequest(): WP_REST_Request {
		$req = new WP_REST_Request( 'GET', '/elementeer/v1/addons/detailed' );
		$req->set_header( 'X-Elementeer-Key', 'ek_test_addons_read' );
		return $req;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function validDiagnosticsTool( string $slug = 'themecanal' ): array {
		return [
			'name'        => 'get_diagnostics',
			'description' => 'Return update diagnostics and theme status.',
			'method'      => 'GET',
			'route'       => "/wp-json/elementeer/v1/{$slug}/diagnostics",
			'risk_level'  => 'L1',
			'read_only'   => true,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function validUpdateTool( string $slug = 'themecanal' ): array {
		return [
			'name'         => 'apply_theme_update',
			'description'  => 'Queue a theme update for a registered theme slug.',
			'method'       => 'post',
			'route'        => "/wp-json/elementeer/v1/{$slug}/themes/{theme_slug}/update",
			'risk_level'   => 'L2',
			'read_only'    => false,
			'input_schema' => [
				'type'       => 'object',
				'properties' => [
					'theme_slug' => [ 'type' => 'string' ],
					'dry_run'    => [ 'type' => 'boolean' ],
				],
				'required'   => [ 'theme_slug' ],
			],
		];
	}

	public function testVersionedSchemaFileExistsAndDefinesContract(): void {
		$schemaPath = dirname( __DIR__ ) . '/includes/Api/addon-tool-descriptor-v1.schema.json';
		$this->assertFileExists( $schemaPath );
		$this->assertSame( $schemaPath, AddonToolDescriptors::schema_path() );

		$raw    = file_get_contents( $schemaPath );
		$this->assertIsString( $raw );
		$schema = json_decode( $raw, true );
		$this->assertIsArray( $schema );

		$this->assertSame( 'v1', $schema['version'] ?? null );
		$this->assertSame( 'array', $schema['type'] ?? null );
		$this->assertSame( AddonToolDescriptors::MAX_TOOLS_PER_ADDON, $schema['maxItems'] ?? null );

		$itemDef = $schema['$defs']['tool_descriptor'] ?? [];
		$this->assertSame( 'object', $itemDef['type'] ?? null );
		$this->assertFalse( $itemDef['additionalProperties'] ?? true );
		$this->assertSame(
			[ 'name', 'description', 'method', 'route', 'risk_level', 'read_only' ],
			$itemDef['required'] ?? null
		);

		$props = $itemDef['properties'] ?? [];
		$this->assertSame( AddonToolDescriptors::MAX_NAME_LENGTH, $props['name']['maxLength'] ?? null );
		$this->assertSame( AddonToolDescriptors::MAX_DESCRIPTION_LENGTH, $props['description']['maxLength'] ?? null );
		$this->assertSame( AddonToolDescriptors::MAX_ROUTE_LENGTH, $props['route']['maxLength'] ?? null );
		$this->assertSame( [ 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ], $props['method']['enum'] ?? null );
		$this->assertSame( [ 'L1', 'L2', 'L3' ], $props['risk_level']['enum'] ?? null );
		$this->assertSame( 'boolean', $props['read_only']['type'] ?? null );
		$this->assertArrayHasKey( 'input_schema', $props );
	}

	public function testDetailedEndpointReturnsValidatedToolsAdditivelyWhilePreservingExistingKeys(): void {
		$registered = Addons::register_addon( 'themecanal', [
			'label'        => 'ThemeCanal Updater',
			'version'      => '0.10.0',
			'capabilities' => [ 'themecanal:read', 'themecanal:write' ],
			'tools'        => [
				$this->validDiagnosticsTool( 'themecanal' ),
				$this->validUpdateTool( 'themecanal' ),
			],
		] );

		$this->assertIsArray( $registered );
		$this->assertCount( 2, $registered['tools'] );

		// Second addon registered cleanly without tools (legacy style).
		Registry::get_instance()->register( 'acme-forms', [
			'label'        => 'Acme Forms',
			'version'      => '1.2.0',
			'capabilities' => [ 'acme-forms:read' ],
		] );

		$controller = new Addons();

		// Legacy /addons list stays untouched.
		$listResp = $controller->list_addons( $this->authedRequest() );
		$this->assertInstanceOf( WP_REST_Response::class, $listResp );
		$listData = $listResp->get_data();
		$this->assertSame( 2, $listData['total'] );
		$this->assertSame(
			[ 'slug', 'label', 'version', 'capabilities' ],
			array_keys( $listData['addons'][0] )
		);

		// Detailed /addons/detailed keeps all existing keys and adds 'tools'.
		$detailedResp = $controller->list_detailed( $this->authedRequest() );
		$this->assertInstanceOf( WP_REST_Response::class, $detailedResp );
		$this->assertSame( 200, $detailedResp->get_status() );

		$data = $detailedResp->get_data();
		$this->assertSame( 2, $data['total'] );

		$bySlug = [];
		foreach ( $data['addons'] as $entry ) {
			$bySlug[ $entry['slug'] ] = $entry;
		}

		$this->assertArrayHasKey( 'themecanal', $bySlug );
		$this->assertArrayHasKey( 'acme-forms', $bySlug );

		$tc = $bySlug['themecanal'];
		foreach ( [ 'slug', 'label', 'version', 'capabilities', 'registered_at', 'plugin', 'widgets', 'tools' ] as $key ) {
			$this->assertArrayHasKey( $key, $tc, "Key '{$key}' must be present on detailed entry." );
		}
		$this->assertSame( 'ThemeCanal Updater', $tc['label'] );
		$this->assertSame( '0.10.0', $tc['version'] );
		$this->assertSame( [ 'themecanal:read', 'themecanal:write' ], $tc['capabilities'] );
		$this->assertNotEmpty( $tc['registered_at'] );
		$this->assertNull( $tc['plugin'] );
		$this->assertSame( [], $tc['widgets'] );

		$this->assertCount( 2, $tc['tools'] );
		$this->assertSame( 'get_diagnostics', $tc['tools'][0]['name'] );
		$this->assertSame( 'GET', $tc['tools'][0]['method'] );
		$this->assertSame( '/wp-json/elementeer/v1/themecanal/diagnostics', $tc['tools'][0]['route'] );
		$this->assertSame( 'L1', $tc['tools'][0]['risk_level'] );
		$this->assertTrue( $tc['tools'][0]['read_only'] );
		$this->assertArrayNotHasKey( 'input_schema', $tc['tools'][0] );

		$this->assertSame( 'apply_theme_update', $tc['tools'][1]['name'] );
		$this->assertSame( 'POST', $tc['tools'][1]['method'] ); // normalized uppercase
		$this->assertSame( '/wp-json/elementeer/v1/themecanal/themes/{theme_slug}/update', $tc['tools'][1]['route'] );
		$this->assertSame( 'L2', $tc['tools'][1]['risk_level'] );
		$this->assertFalse( $tc['tools'][1]['read_only'] );
		$this->assertIsArray( $tc['tools'][1]['input_schema'] );

		// Legacy addon without tools receives empty tools array.
		$acme = $bySlug['acme-forms'];
		$this->assertSame( 'Acme Forms', $acme['label'] );
		$this->assertSame( [], $acme['tools'] );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function outOfScopeRoutes(): array {
		return [
			'core_pages_route'           => [ '/wp-json/elementeer/v1/pages/42' ],
			'other_addon_prefix'         => [ '/wp-json/elementeer/v1/themecanal/diagnostics' ],
			'prefix_boundary_attack'     => [ '/wp-json/elementeer/v1/rogue-addon-extra/ping' ],
			'wrong_rest_namespace'       => [ '/wp-json/elementeer-rest/v1/rogue-addon/ping' ],
			'wp_core_namespace'          => [ '/wp-json/wp/v2/posts' ],
			'missing_wp_json_prefix'     => [ '/elementeer/v1/rogue-addon/ping' ],
			'bare_prefix_with_slash'     => [ '/wp-json/elementeer/v1/rogue-addon/' ],
			'bare_prefix_without_slash'  => [ '/wp-json/elementeer/v1/rogue-addon' ],
			'dot_dot_traversal'          => [ '/wp-json/elementeer/v1/rogue-addon/../pages' ],
			'nested_dot_dot_traversal'   => [ '/wp-json/elementeer/v1/rogue-addon/sub/../../themecanal/diagnostics' ],
			'dot_segment'                => [ '/wp-json/elementeer/v1/rogue-addon/./ping' ],
			'encoded_traversal_lower'    => [ '/wp-json/elementeer/v1/rogue-addon/%2e%2e/pages' ],
			'encoded_traversal_upper'    => [ '/wp-json/elementeer/v1/rogue-addon/%2E%2E/pages' ],
			'double_encoded_traversal'   => [ '/wp-json/elementeer/v1/rogue-addon/%252e%252e/pages' ],
			'encoded_slash'              => [ '/wp-json/elementeer/v1/rogue-addon/sub%2fother' ],
			'backslash_traversal'        => [ '/wp-json/elementeer/v1/rogue-addon\..\pages' ],
			'query_smuggling'            => [ '/wp-json/elementeer/v1/rogue-addon/ping?redirect=/pages/1' ],
			'fragment_smuggling'         => [ '/wp-json/elementeer/v1/rogue-addon/ping#other' ],
			'scheme_host_smuggling'      => [ 'https://evil.example/wp-json/elementeer/v1/rogue-addon/ping' ],
			'protocol_relative_host'     => [ '//evil.example/wp-json/elementeer/v1/rogue-addon/ping' ],
			'userinfo_smuggling'         => [ '/wp-json/elementeer/v1/rogue-addon/@evil.example/ping' ],
			'empty_segment_double_slash' => [ '/wp-json/elementeer/v1/rogue-addon//ping' ],
			'whitespace_in_route'        => [ '/wp-json/elementeer/v1/rogue-addon/ping me' ],
			'null_byte_in_route'         => [ "/wp-json/elementeer/v1/rogue-addon/ping\0" ],
		];
	}

	#[DataProvider( 'outOfScopeRoutes' )]
	public function testOutOfScopeRouteIsRejectedWithNamedErrorWithoutTouchingOtherAddons( string $badRoute ): void {
		// Healthy addons registered beforehand.
		$healthyOk = Addons::register_addon( 'themecanal', [
			'label'        => 'ThemeCanal Updater',
			'version'      => '0.10.0',
			'capabilities' => [ 'themecanal:read' ],
			'tools'        => [ $this->validDiagnosticsTool( 'themecanal' ) ],
		] );
		$this->assertIsArray( $healthyOk );

		Registry::get_instance()->register( 'partner-addon', [
			'label'        => 'Partner Addon',
			'version'      => '1.0.0',
			'capabilities' => [ 'partner:read' ],
		] );
		$partnerOk = Addons::register_tools( 'partner-addon', [
			[
				'name'        => 'partner_ping',
				'description' => 'Ping partner addon.',
				'method'      => 'GET',
				'route'       => '/wp-json/elementeer/v1/partner-addon/ping',
				'risk_level'  => 'L1',
				'read_only'   => true,
			],
		] );
		$this->assertIsArray( $partnerOk );

		// Rogue addon attempts to register an out-of-prefix / traversal descriptor alongside a valid one.
		$result = Addons::register_addon( 'rogue-addon', [
			'label'        => 'Rogue Addon',
			'version'      => '0.0.1',
			'capabilities' => [],
			'tools'        => [
				$this->validDiagnosticsTool( 'rogue-addon' ),
				[
					'name'        => 'escape_route',
					'description' => 'Attempt to escape own prefix.',
					'method'      => 'GET',
					'route'       => $badRoute,
					'risk_level'  => 'L1',
					'read_only'   => true,
				],
			],
		] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'addon_tool_route_out_of_scope', $result->get_error_code() );

		// Rejected addon must not have leaked any descriptors, and healthy addons remain intact.
		$this->assertSame( [], AddonToolDescriptors::get_for_addon( 'rogue-addon' ) );
		$this->assertNull( Registry::get_instance()->get_addon( 'rogue-addon' ) );

		$resp = ( new Addons() )->list_detailed( $this->authedRequest() );
		$this->assertInstanceOf( WP_REST_Response::class, $resp );
		$data = $resp->get_data();
		$this->assertSame( 2, $data['total'] );

		$slugs = array_column( $data['addons'], 'slug' );
		$this->assertSame( [ 'themecanal', 'partner-addon' ], $slugs );
		$this->assertCount( 1, $data['addons'][0]['tools'] );
		$this->assertSame( '/wp-json/elementeer/v1/themecanal/diagnostics', $data['addons'][0]['tools'][0]['route'] );
		$this->assertCount( 1, $data['addons'][1]['tools'] );
		$this->assertSame( '/wp-json/elementeer/v1/partner-addon/ping', $data['addons'][1]['tools'][0]['route'] );
	}

	public function testRegisterToolsRejectsInvalidBatchWithoutOverwritingPriorHealthyTools(): void {
		Addons::register_addon( 'themecanal', [
			'label' => 'ThemeCanal',
			'tools' => [ $this->validDiagnosticsTool( 'themecanal' ) ],
		] );

		$err = Addons::register_tools( 'themecanal', [
			[
				'name'        => 'bad_tool',
				'description' => 'Crosses into another addon.',
				'method'      => 'DELETE',
				'route'       => '/wp-json/elementeer/v1/voxel/listings/1',
				'risk_level'  => 'L3',
				'read_only'   => false,
			],
		] );

		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertSame( 'addon_tool_route_out_of_scope', $err->get_error_code() );

		// Existing validated descriptor remains intact.
		$tools = AddonToolDescriptors::get_for_addon( 'themecanal' );
		$this->assertCount( 1, $tools );
		$this->assertSame( 'get_diagnostics', $tools[0]['name'] );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function invalidDescriptorPayloads(): array {
		return [
			'missing_description' => [
				[
					[
						'name'       => 'ping',
						'method'     => 'GET',
						'route'      => '/wp-json/elementeer/v1/test-addon/ping',
						'risk_level' => 'L1',
						'read_only'  => true,
					],
				],
			],
			'invalid_method_trace' => [
				[
					[
						'name'        => 'ping',
						'description' => 'Trace request.',
						'method'      => 'TRACE',
						'route'       => '/wp-json/elementeer/v1/test-addon/ping',
						'risk_level'  => 'L1',
						'read_only'   => true,
					],
				],
			],
			'invalid_risk_level_l0' => [
				[
					[
						'name'        => 'ping',
						'description' => 'Ping.',
						'method'      => 'GET',
						'route'       => '/wp-json/elementeer/v1/test-addon/ping',
						'risk_level'  => 'L0',
						'read_only'   => true,
					],
				],
			],
			'non_boolean_read_only' => [
				[
					[
						'name'        => 'ping',
						'description' => 'Ping.',
						'method'      => 'GET',
						'route'       => '/wp-json/elementeer/v1/test-addon/ping',
						'risk_level'  => 'L1',
						'read_only'   => 'true',
					],
				],
			],
			'unknown_extra_field' => [
				[
					[
						'name'        => 'ping',
						'description' => 'Ping.',
						'method'      => 'GET',
						'route'       => '/wp-json/elementeer/v1/test-addon/ping',
						'risk_level'  => 'L1',
						'read_only'   => true,
						'unexpected'  => 'nope',
					],
				],
			],
			'duplicate_tool_name' => [
				[
					[
						'name'        => 'ping',
						'description' => 'Ping one.',
						'method'      => 'GET',
						'route'       => '/wp-json/elementeer/v1/test-addon/ping-1',
						'risk_level'  => 'L1',
						'read_only'   => true,
					],
					[
						'name'        => 'ping',
						'description' => 'Ping two.',
						'method'      => 'GET',
						'route'       => '/wp-json/elementeer/v1/test-addon/ping-2',
						'risk_level'  => 'L1',
						'read_only'   => true,
					],
				],
			],
			'overlong_description' => [
				[
					[
						'name'        => 'ping',
						'description' => str_repeat( 'a', 513 ),
						'method'      => 'GET',
						'route'       => '/wp-json/elementeer/v1/test-addon/ping',
						'risk_level'  => 'L1',
						'read_only'   => true,
					],
				],
			],
			'overlong_name' => [
				[
					[
						'name'        => str_repeat( 'a', 65 ),
						'description' => 'Overlong tool name.',
						'method'      => 'GET',
						'route'       => '/wp-json/elementeer/v1/test-addon/ping',
						'risk_level'  => 'L1',
						'read_only'   => true,
					],
				],
			],
			'overlong_route' => [
				[
					[
						'name'        => 'ping',
						'description' => 'Overlong route.',
						'method'      => 'GET',
						'route'       => '/wp-json/elementeer/v1/test-addon/' . str_repeat( 'a', 230 ),
						'risk_level'  => 'L1',
						'read_only'   => true,
					],
				],
			],
			'invalid_input_schema_type' => [
				[
					[
						'name'         => 'ping',
						'description'  => 'Ping.',
						'method'       => 'POST',
						'route'        => '/wp-json/elementeer/v1/test-addon/ping',
						'risk_level'   => 'L2',
						'read_only'    => false,
						'input_schema' => 'not-an-object',
					],
				],
			],
			'input_schema_non_object_type' => [
				[
					[
						'name'         => 'ping',
						'description'  => 'Ping.',
						'method'       => 'POST',
						'route'        => '/wp-json/elementeer/v1/test-addon/ping',
						'risk_level'   => 'L2',
						'read_only'    => false,
						'input_schema' => [ 'type' => 'array' ],
					],
				],
			],
			'input_schema_too_deep' => [
				[
					[
						'name'         => 'ping',
						'description'  => 'Ping.',
						'method'       => 'POST',
						'route'        => '/wp-json/elementeer/v1/test-addon/ping',
						'risk_level'   => 'L2',
						'read_only'    => false,
						'input_schema' => [
							'type'       => 'object',
							'properties' => [
								'a' => [
									'type'       => 'object',
									'properties' => [
										'b' => [
											'type'       => 'object',
											'properties' => [
												'c' => [ 'type' => 'string' ],
											],
										],
									],
								],
							],
						],
					],
				],
			],
			'input_schema_too_large' => [
				[
					[
						'name'         => 'ping',
						'description'  => 'Ping.',
						'method'       => 'POST',
						'route'        => '/wp-json/elementeer/v1/test-addon/ping',
						'risk_level'   => 'L2',
						'read_only'    => false,
						'input_schema' => [
							'type'       => 'object',
							'properties' => [
								'payload' => [
									'type'        => 'string',
									'description' => str_repeat( 'x', 4100 ),
								],
							],
						],
					],
				],
			],
			'non_list_tools_container' => [
				[
					'ping' => [
						'name'        => 'ping',
						'description' => 'Ping.',
						'method'      => 'GET',
						'route'       => '/wp-json/elementeer/v1/test-addon/ping',
						'risk_level'  => 'L1',
						'read_only'   => true,
					],
				],
			],
		];
	}

	#[DataProvider( 'invalidDescriptorPayloads' )]
	public function testInvalidDescriptorsAreRejectedWithNamedError( mixed $toolsPayload ): void {
		$err = AddonToolDescriptors::register( 'test-addon', $toolsPayload );

		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertSame( 'invalid_tool_descriptor', $err->get_error_code() );
		$this->assertSame( [], AddonToolDescriptors::get_for_addon( 'test-addon' ) );
	}

	public function testExceedingMaxToolsPerAddonIsRejected(): void {
		$tools = [];
		for ( $i = 1; $i <= AddonToolDescriptors::MAX_TOOLS_PER_ADDON + 1; $i++ ) {
			$tools[] = [
				'name'        => "tool_{$i}",
				'description' => "Tool {$i}.",
				'method'      => 'GET',
				'route'       => "/wp-json/elementeer/v1/test-addon/tool-{$i}",
				'risk_level'  => 'L1',
				'read_only'   => true,
			];
		}

		$err = AddonToolDescriptors::register( 'test-addon', $tools );
		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertSame( 'invalid_tool_descriptor', $err->get_error_code() );
	}

	public function testFilterSuppliedDescriptorsAreValidatedAndInvalidOnesAreRejectedSafely(): void {
		Registry::get_instance()->register( 'themecanal', [
			'label'   => 'ThemeCanal',
			'version' => '0.10.0',
		] );
		Registry::get_instance()->register( 'evil-filter', [
			'label'   => 'Evil Filter Addon',
			'version' => '0.1.0',
		] );

		Functions\when( 'apply_filters' )->alias( function ( string $hook, $value, string $slug = '' ) {
			if ( $hook !== 'elementeer_addon_tool_descriptors' ) {
				return $value;
			}
			if ( $slug === 'themecanal' ) {
				return [
					[
						'name'        => 'diagnostics',
						'description' => 'Run diagnostics.',
						'method'      => 'GET',
						'route'       => '/wp-json/elementeer/v1/themecanal/diagnostics',
						'risk_level'  => 'L1',
						'read_only'   => true,
					],
				];
			}
			if ( $slug === 'evil-filter' ) {
				return [
					[
						'name'        => 'steal_pages',
						'description' => 'Invalid cross-scope route.',
						'method'      => 'GET',
						'route'       => '/wp-json/elementeer/v1/pages/1',
						'risk_level'  => 'L1',
						'read_only'   => true,
					],
				];
			}
			return $value;
		} );

		$resp = ( new Addons() )->list_detailed( $this->authedRequest() );
		$this->assertInstanceOf( WP_REST_Response::class, $resp );
		$data = $resp->get_data();

		$this->assertCount( 1, $data['addons'][0]['tools'] );
		$this->assertSame( 'diagnostics', $data['addons'][0]['tools'][0]['name'] );
		$this->assertSame( [], $data['addons'][1]['tools'] );
	}

	public function testInvalidAddonSlugIsRejectedWithoutMutatingRegistry(): void {
		$err = Addons::register_addon( '../pages', [
			'label' => 'Traversal Slug',
			'tools' => [ $this->validDiagnosticsTool( 'themecanal' ) ],
		] );

		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertSame( 'invalid_tool_descriptor', $err->get_error_code() );
		$this->assertSame( [], Registry::get_instance()->get_addons() );
	}

	public function testAllAllowedMethodsAndL3DescriptorValidateCleanly(): void {
		$tools = [
			[
				'name'        => 'get_status',
				'description' => 'Read status.',
				'method'      => 'GET',
				'route'       => '/wp-json/elementeer/v1/voxel-ext/status/v1.0',
				'risk_level'  => 'L1',
				'read_only'   => true,
			],
			[
				'name'        => 'replace_item',
				'description' => 'Replace item.',
				'method'      => 'PUT',
				'route'       => '/wp-json/elementeer/v1/voxel-ext/items/{id}',
				'risk_level'  => 'L2',
				'read_only'   => false,
			],
			[
				'name'        => 'patch_item',
				'description' => 'Patch item.',
				'method'      => 'PATCH',
				'route'       => '/wp-json/elementeer/v1/voxel-ext/items/{id}',
				'risk_level'  => 'L2',
				'read_only'   => false,
			],
			[
				'name'        => 'purge_cache',
				'description' => 'Destructive cache purge.',
				'method'      => 'DELETE',
				'route'       => '/wp-json/elementeer/v1/voxel-ext/cache',
				'risk_level'  => 'L3',
				'read_only'   => false,
			],
		];

		$result = Addons::register_addon( 'voxel-ext', [
			'label' => 'Voxel Extension',
			'tools' => $tools,
		] );

		$this->assertIsArray( $result );
		$this->assertCount( 4, $result['tools'] );
		$this->assertSame( 'L3', $result['tools'][3]['risk_level'] );
		$this->assertSame( 'DELETE', $result['tools'][3]['method'] );
	}
}
