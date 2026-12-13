<?php

declare(strict_types=1);

namespace Elementeer\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Elementeer\MCP\Addons\Registry;
use Elementeer\MCP\Api\NativeBuilderIntrospection;
use Elementeer\MCP\Api\Pages;
use Elementeer\MCP\Api\PluginStackContext;
use Elementeer\MCP\Api\Router;
use Elementeer\MCP\Api\ThemeBuilder;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

class NativeBuilderIntrospectionTest extends TestCase {

	private array $optionStore = [];
	private array $postStore   = [];
	private array $metaStore   = [];
	private array $registeredRoutes = [];

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
			define( 'ELEMENTOR_VERSION', '3.25.0' );
		}
	}

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->optionStore      = [];
		$this->postStore        = [];
		$this->metaStore        = [];
		$this->registeredRoutes = [];

		// Reset Registry singleton state between tests via reflection
		$ref  = new \ReflectionClass( Registry::class );
		$inst = $ref->getProperty( 'instance' );
		$inst->setAccessible( true );
		$inst->setValue( null, null );

		// Seed default API key with wildcard capability
		$this->optionStore[ ELEMENTEER_OPTION_KEYS ] = [
			[
				'key'          => 'ek_test_wildcard',
				'label'        => 'Test Key',
				'capabilities' => [ '*' ],
				'created_at'   => '2026-01-01T00:00:00Z',
				'last_used'    => null,
				'is_active'    => true,
			],
		];

		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_slash' )->returnArg( 1 );
		Functions\when( 'wp_generate_uuid4' )->alias( fn () => bin2hex( random_bytes( 16 ) ) );
		Functions\when( 'sanitize_text_field' )->alias( fn ( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'sanitize_key' )->alias( fn ( $v ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ) );
		Functions\when( 'do_action' )->justReturn( null );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'wp_update_post' )->alias( function ( array $args ) {
			$id = (int) ( $args['ID'] ?? 0 );
			if ( isset( $this->postStore[ $id ] ) ) {
				foreach ( $args as $k => $v ) {
					if ( $k !== 'ID' ) {
						$this->postStore[ $id ]->$k = $v;
					}
				}
			}
			return $id;
		} );
		Functions\when( 'wp_insert_post' )->alias( function ( array $args ) {
			$id = count( $this->postStore ) + 100;
			$this->postStore[ $id ] = new WP_Post( [
				'ID'          => $id,
				'post_title'  => $args['post_title'] ?? '',
				'post_type'   => $args['post_type'] ?? 'post',
				'post_status' => $args['post_status'] ?? 'publish',
			] );
			return $id;
		} );

		Functions\when( 'get_option' )->alias( function ( string $key, $default = false ) {
			return $this->optionStore[ $key ] ?? $default;
		} );
		Functions\when( 'update_option' )->alias( function ( string $key, $value ) {
			$this->optionStore[ $key ] = $value;
			return true;
		} );

		Functions\when( 'get_post' )->alias( function ( int $id ) {
			return $this->postStore[ $id ] ?? null;
		} );
		Functions\when( 'get_post_status' )->alias( function ( int $id ) {
			return $this->postStore[ $id ]->post_status ?? false;
		} );
		Functions\when( 'get_posts' )->alias( function ( array $args = [] ) {
			$post_type = $args['post_type'] ?? 'post';
			$statuses  = (array) ( $args['post_status'] ?? [ 'publish' ] );
			$results   = [];
			foreach ( $this->postStore as $post ) {
				if ( $post->post_type === $post_type && in_array( $post->post_status, $statuses, true ) ) {
					$results[] = $post;
				}
			}
			return $results;
		} );

		Functions\when( 'get_post_meta' )->alias( function ( int $id, string $key, bool $single = false ) {
			return $this->metaStore[ $id ][ $key ] ?? ( $single ? '' : [] );
		} );
		Functions\when( 'update_post_meta' )->alias( function ( int $id, string $key, $value ) {
			$this->metaStore[ $id ][ $key ] = $value;
			return true;
		} );

		Functions\when( 'get_bloginfo' )->alias( function ( string $show = '' ) {
			return $show === 'version' ? '6.7.1' : 'Test Site';
		} );
		Functions\when( 'get_plugins' )->alias( fn () => [
			'the-plus-addons-for-elementor-page-builder/theplus_elementor_addon.php' => [
				'Name'    => 'The Plus Addons for Elementor',
				'Version' => '5.6.2',
				'Author'  => 'POSIMYTH',
			],
			'elementeer-pro/elementeer-pro.php' => [
				'Name'    => 'Elementeer Pro',
				'Version' => '2.5.0',
				'Author'  => 'Elementeer',
			],
		] );
		Functions\when( 'wp_get_theme' )->alias( fn () => [
			'slug'     => 'voxel',
			'name'     => 'Voxel',
			'version'  => '1.5.2',
			'template' => 'voxel',
		] );
		Functions\when( 'wp_get_nav_menus' )->alias( fn () => [
			(object) [ 'slug' => 'main-nav', 'name' => 'Main Navigation' ],
		] );

		Functions\when( 'get_users' )->justReturn( [ 1 ] );
		Functions\when( 'wp_set_current_user' )->justReturn( null );
		Functions\when( 'wp_get_current_user' )->alias( fn () => (object) [
			'ID'    => 1,
			'roles' => [ 'administrator' ],
		] );
		Functions\when( 'register_rest_route' )->alias( function ( string $ns, string $route, array $args ) {
			$this->registeredRoutes[] = [ 'namespace' => $ns, 'route' => $route ];
			return true;
		} );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function authedRequest( array $params = [], array $json = [] ): WP_REST_Request {
		$req = new WP_REST_Request();
		$req->set_header( 'X-Elementeer-Key', 'ek_test_wildcard' );
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}
		if ( ! empty( $json ) ) {
			$req->set_json_params( $json );
		}
		return $req;
	}

	// -----------------------------------------------------------------
	// 1. Router registration (elementeer/v1 + elementeer-rest/v1)
	// -----------------------------------------------------------------

	public function testRouterRegistersNativeBuilderRoutesInBothNamespaces(): void {
		Router::register();

		$core_routes = array_column(
			array_filter( $this->registeredRoutes, fn ( $r ) => $r['namespace'] === Router::NAMESPACE ),
			'route'
		);
		$rest_routes = array_column(
			array_filter( $this->registeredRoutes, fn ( $r ) => $r['namespace'] === Router::REST_NAMESPACE ),
			'route'
		);

		$expected = [
			'/native-builder/stack-versions',
			'/native-builder/widgets',
			'/native-builder/widgets/(?P<widget_type>[a-zA-Z0-9_-]+)/controls',
			'/native-builder/widgets/validate',
			'/native-builder/theme-builder',
			'/native-builder/pages/(?P<id>\d+)/spec',
			'/pages/(?P<id>\d+)/shell',
		];

		foreach ( $expected as $route ) {
			$this->assertContains( $route, $core_routes, "Missing $route in elementeer/v1" );
			$this->assertContains( $route, $rest_routes, "Missing $route in elementeer-rest/v1" );
		}
	}

	// -----------------------------------------------------------------
	// 2. Installed stack versions
	// -----------------------------------------------------------------

	public function testStackVersionsReturnsAllStackComponents(): void {
		$this->optionStore['active_plugins'] = [
			'the-plus-addons-for-elementor-page-builder/theplus_elementor_addon.php',
			'elementeer-pro/elementeer-pro.php',
		];

		Registry::get_instance()->register( 'essential-addons', [
			'label'        => 'Essential Addons',
			'version'      => '6.0.1',
			'capabilities' => [ 'essential-addons:read' ],
		] );

		$controller = new NativeBuilderIntrospection();
		$resp       = $controller->get_stack_versions( $this->authedRequest() );

		$this->assertInstanceOf( WP_REST_Response::class, $resp );
		$data = $resp->get_data();

		$this->assertSame( '6.7.1', $data['wordpress']['version'] );
		$this->assertTrue( $data['elementeer']['active'] );
		$this->assertTrue( $data['elementeer_pro']['active'] );
		$this->assertSame( '2.5.0', $data['elementeer_pro']['version'] );
		$this->assertSame( 'voxel', $data['theme']['slug'] );
		$this->assertSame( '1.5.2', $data['theme']['version'] );

		$addon_slugs = array_column( $data['addons'], 'slug' );
		$this->assertContains( 'the-plus-addons', $addon_slugs );
		$this->assertContains( 'voxel', $addon_slugs );
		$this->assertContains( 'essential-addons', $addon_slugs );

		// PluginStackContext also exposes stack_versions
		$ctx = ( new PluginStackContext() )->get_context( $this->authedRequest() )->get_data();
		$this->assertArrayHasKey( 'stack_versions', $ctx );
		$this->assertSame( '6.7.1', $ctx['stack_versions']['wordpress']['version'] );
	}

	// -----------------------------------------------------------------
	// 3. Widget control introspection + responsive variants
	// -----------------------------------------------------------------

	public function testWidgetControlIntrospectionCoversTypographySpacingSizingAlignmentWhiteSpaceNavMenuAndAddons(): void {
		$controller = new NativeBuilderIntrospection();

		// Heading covers typography, spacing, sizing, alignment, whiteSpace
		$headingResp = $controller->get_widget_controls( $this->authedRequest( [ 'widget_type' => 'heading' ] ) );
		$this->assertInstanceOf( WP_REST_Response::class, $headingResp );
		$heading = $headingResp->get_data();

		$controls = $heading['controls'];
		foreach ( [
			'typography_font_size',
			'typography_line_height',
			'typography_letter_spacing',
			'typography_font_weight',
			'flex_gap',
			'padding',
			'margin',
			'width',
			'max_width',
			'min_height',
			'alignment',
			'whiteSpace',
		] as $key ) {
			$this->assertArrayHasKey( $key, $controls, "Missing control $key" );
			$this->assertTrue( $controls[ $key ]['responsive'], "$key should be responsive" );
			$this->assertSame( [ 'desktop', 'tablet', 'mobile' ], $controls[ $key ]['breakpoints'] );
			$this->assertArrayHasKey( 'tablet', $controls[ $key ]['responsiveVariants'] );
			$this->assertArrayHasKey( 'mobile', $controls[ $key ]['responsiveVariants'] );
		}

		// Nav Menu includes layout, dropdown, pointer, and WP menu options
		$navResp = $controller->get_widget_controls( $this->authedRequest( [ 'widget_type' => 'nav-menu' ] ) );
		$nav     = $navResp->get_data();
		$this->assertSame( [ 'horizontal', 'vertical', 'dropdown' ], $nav['controls']['layout']['options'] );
		$this->assertContains( 'main-nav', $nav['controls']['menu']['options'] );

		// Third-party addons (The Plus + Voxel)
		$tpResp = $controller->get_widget_controls( $this->authedRequest( [ 'widget_type' => 'tp-navigation-menu' ] ) );
		$this->assertSame( 'the-plus-addons', $tpResp->get_data()['addon'] );

		$voxelResp = $controller->get_widget_controls( $this->authedRequest( [ 'widget_type' => 'ts-post-feed' ] ) );
		$this->assertSame( 'voxel', $voxelResp->get_data()['addon'] );
	}

	public function testPreWriteValidationAcceptsValidControlsAndRejectsUnknownOrIncompatibleControls(): void {
		$fullStack = [
			'elementor'       => [ 'active' => true, 'version' => '3.25.0' ],
			'elementor_pro'   => [ 'active' => true, 'version' => '3.25.0' ],
			'the-plus-addons' => [ 'active' => true, 'version' => '5.6.2' ],
			'addons'          => [
				[ 'slug' => 'the-plus-addons', 'version' => '5.6.2', 'active' => true ],
			],
		];

		// Valid responsive write passes
		$ok = NativeBuilderIntrospection::validate_widget_controls( 'heading', [
			'title'                      => 'Hello Native',
			'header_size'                => 'h1',
			'typography_font_size'       => [ 'unit' => 'px', 'size' => 64 ],
			'typography_font_size_tablet' => [ 'unit' => 'px', 'size' => 44 ],
			'typography_font_size_mobile' => [ 'unit' => 'px', 'size' => 32 ],
			'white_space'                => 'nowrap',
			'align'                      => 'center',
		], $fullStack );
		$this->assertTrue( $ok );

		// Unknown control rejects with UNKNOWN_WIDGET_CONTROL
		$unknownCtrl = NativeBuilderIntrospection::validate_widget_controls( 'heading', [
			'nonexistent_magic_control' => 'oops',
		], $fullStack );
		$this->assertInstanceOf( WP_Error::class, $unknownCtrl );
		$this->assertSame( 'UNKNOWN_WIDGET_CONTROL', $unknownCtrl->get_error_code() );

		// Unknown widget type rejects with UNKNOWN_WIDGET_CONTROL
		$unknownWidget = NativeBuilderIntrospection::validate_widget_controls( 'nonexistent-widget', [
			'title' => 'x',
		], $fullStack );
		$this->assertInstanceOf( WP_Error::class, $unknownWidget );
		$this->assertSame( 'UNKNOWN_WIDGET_CONTROL', $unknownWidget->get_error_code() );

		// Missing/too-old dependency rejects with INCOMPATIBLE_WIDGET_CONTROL
		$missingProStack = [
			'elementor'     => [ 'active' => true, 'version' => '3.25.0' ],
			'elementor_pro' => [ 'active' => false, 'version' => null ],
			'addons'        => [],
		];
		$incompatibleDep = NativeBuilderIntrospection::validate_widget_controls( 'nav-menu', [
			'layout' => 'horizontal',
		], $missingProStack );
		$this->assertInstanceOf( WP_Error::class, $incompatibleDep );
		$this->assertSame( 'INCOMPATIBLE_WIDGET_CONTROL', $incompatibleDep->get_error_code() );

		// Non-responsive control with _mobile suffix rejects with INCOMPATIBLE_WIDGET_CONTROL
		$badBreakpoint = NativeBuilderIntrospection::validate_widget_controls( 'heading', [
			'header_size_mobile' => 'h3',
		], $fullStack );
		$this->assertInstanceOf( WP_Error::class, $badBreakpoint );
		$this->assertSame( 'INCOMPATIBLE_WIDGET_CONTROL', $badBreakpoint->get_error_code() );

		// Invalid option value rejects with INCOMPATIBLE_WIDGET_CONTROL
		$badOption = NativeBuilderIntrospection::validate_widget_controls( 'heading', [
			'header_size' => 'marquee',
		], $fullStack );
		$this->assertInstanceOf( WP_Error::class, $badOption );
		$this->assertSame( 'INCOMPATIBLE_WIDGET_CONTROL', $badOption->get_error_code() );
	}

	// -----------------------------------------------------------------
	// 4. Page post_status + Shell Ownership read/write + Pages pre-write validation
	// -----------------------------------------------------------------

	public function testPageDataExposesPostStatusAndPatchWidgetValidatesControls(): void {
		$pageId = 42;
		$docData = [
			[
				'id'       => 'sec1',
				'elType'   => 'container',
				'settings' => [],
				'elements' => [
					[
						'id'         => 'hd1',
						'elType'     => 'widget',
						'widgetType' => 'heading',
						'settings'   => [ 'title' => 'Old Title', 'header_size' => 'h2' ],
						'elements'   => [],
					],
				],
			],
		];

		$this->postStore[ $pageId ] = new WP_Post( [
			'ID'          => $pageId,
			'post_title'  => 'Landing Page',
			'post_type'   => 'page',
			'post_status' => 'draft',
		] );
		$this->metaStore[ $pageId ] = [
			'_elementor_edit_mode' => 'builder',
			'_elementor_data'      => json_encode( $docData ),
		];

		$pages = new Pages();

		// Default get_page_data includes post_status
		$resp = $pages->get_page_data( $this->authedRequest( [ 'id' => $pageId ] ) );
		$this->assertInstanceOf( WP_REST_Response::class, $resp );
		$data = $resp->get_data();
		$this->assertSame( 'draft', $data['post_status'] );
		$hash = $data['content_hash'];

		// ?extract=all includes post_status
		$allResp = $pages->get_page_data( $this->authedRequest( [ 'id' => $pageId, 'extract' => 'all' ] ) );
		$this->assertSame( 'draft', $allResp->get_data()['post_status'] );

		// ?extract=section&index=0 includes post_status
		$secResp = $pages->get_page_data( $this->authedRequest( [ 'id' => $pageId, 'extract' => 'section', 'index' => 0 ] ) );
		$this->assertSame( 'draft', $secResp->get_data()['post_status'] );

		// Unknown control on patch_widget is blocked pre-write
		$badPatch = $pages->patch_widget( $this->authedRequest(
			[ 'id' => $pageId, 'widget_id' => 'hd1' ],
			[ 'content_hash' => $hash, 'settings' => [ 'bogus_control' => 'nope' ] ]
		) );
		$this->assertInstanceOf( WP_Error::class, $badPatch );
		$this->assertSame( 'UNKNOWN_WIDGET_CONTROL', $badPatch->get_error_code() );

		// Unknown control on patch_widgets_batch is blocked pre-write
		$badBatch = $pages->patch_widgets_batch( $this->authedRequest(
			[ 'id' => $pageId ],
			[
				'content_hash' => $hash,
				'operations'   => [
					[ 'widget_id' => 'hd1', 'settings' => [ 'bogus_batch_ctrl' => 'x' ] ],
				],
			]
		) );
		$this->assertInstanceOf( WP_Error::class, $badBatch );
		$this->assertSame( 'UNKNOWN_WIDGET_CONTROL', $badBatch->get_error_code() );

		// Incompatible dependency on insert_widget (nav-menu without Elementor Pro) is blocked pre-write
		$badInsert = $pages->insert_widget( $this->authedRequest(
			[ 'id' => $pageId ],
			[
				'content_hash'   => $hash,
				'container_path' => '0',
				'widget'         => [
					'id'         => 'nm1',
					'elType'     => 'widget',
					'widgetType' => 'nav-menu',
					'settings'   => [ 'layout' => 'horizontal' ],
					'elements'   => [],
				],
			]
		) );
		$this->assertInstanceOf( WP_Error::class, $badInsert );
		$this->assertSame( 'INCOMPATIBLE_WIDGET_CONTROL', $badInsert->get_error_code() );
	}

	public function testShellOwnershipReadWriteRoundTripAndValidation(): void {
		$pageId = 77;
		$this->postStore[ $pageId ] = new WP_Post( [
			'ID'          => $pageId,
			'post_title'  => 'Shell Test',
			'post_type'   => 'page',
			'post_status' => 'publish',
		] );
		$this->metaStore[ $pageId ] = [
			'_wp_page_template'        => 'default',
			'_elementor_page_settings' => [],
		];

		$controller = new NativeBuilderIntrospection();

		// Initial read derives theme ownership
		$initial = $controller->get_page_shell( $this->authedRequest( [ 'id' => $pageId ] ) )->get_data();
		$this->assertSame( 'default', $initial['pageLayout'] );
		$this->assertSame( 'theme', $initial['owner'] );

		// Write elementor_canvas + page background ownership
		$written = $controller->update_page_shell( $this->authedRequest(
			[ 'id' => $pageId ],
			[
				'pageLayout'       => 'elementor_canvas',
				'owner'            => 'page',
				'backgroundOwner'  => 'page',
				'backgroundColor'  => '#0B1020',
				'cssResetRequired' => true,
			]
		) );
		$this->assertInstanceOf( WP_REST_Response::class, $written );
		$shell = $written->get_data();
		$this->assertSame( 'elementor_canvas', $shell['pageLayout'] );
		$this->assertSame( 'page', $shell['owner'] );
		$this->assertSame( 'page', $shell['backgroundOwner'] );
		$this->assertSame( '#0B1020', $shell['backgroundColor'] );
		$this->assertTrue( $shell['cssResetRequired'] );

		// Confirm persisted into WordPress + Elementor meta
		$this->assertSame( 'elementor_canvas', $this->metaStore[ $pageId ]['_wp_page_template'] );
		$this->assertSame( '#0B1020', $this->metaStore[ $pageId ]['_elementor_page_settings']['background_color'] );

		// Invalid backgroundOwner rejected with 400 WP_Error
		$invalid = $controller->update_page_shell( $this->authedRequest(
			[ 'id' => $pageId ],
			[
				'pageLayout'      => 'elementor_canvas',
				'owner'           => 'page',
				'backgroundOwner' => 'invalid_owner',
			]
		) );
		$this->assertInstanceOf( WP_Error::class, $invalid );
		$this->assertSame( 'invalid_shell_ownership', $invalid->get_error_code() );
	}

	// -----------------------------------------------------------------
	// 5. Theme Builder normalized fallback read & overlap conflict block
	// -----------------------------------------------------------------

	public function testThemeBuilderNormalizedFallbackReadAndOverlapConflictBlock(): void {
		// Seed one active global header via elementor_pro_theme_builder_conditions fallback
		$this->postStore[10] = new WP_Post( [
			'ID'          => 10,
			'post_title'  => 'Primary Header',
			'post_type'   => 'elementor_library',
			'post_status' => 'publish',
		] );
		$this->metaStore[10] = [
			'_elementor_template_type' => 'header',
			'_elementor_conditions'    => [], // empty meta, falls back to option below
		];
		$this->optionStore['elementor_pro_theme_builder_conditions'] = [
			'header' => [
				10 => [ 'include/general' ],
			],
		];

		$status = ThemeBuilder::get_normalized_status();
		$this->assertFalse( $status['hasConflict'] );
		$this->assertCount( 1, $status['activeTemplates'] );
		$this->assertSame( 'header', $status['activeTemplates'][0]['location'] );
		$this->assertSame( 'include', $status['activeTemplates'][0]['conditions'][0]['type'] );
		$this->assertSame( 'general', $status['activeTemplates'][0]['conditions'][0]['group'] );
		$this->assertSame( 10, $status['renderedLocationProof']['header']['templateId'] );
		$this->assertSame( 1, $status['renderedLocationProof']['header']['activeCount'] );
		$this->assertTrue( $status['renderedLocationProof']['header']['rendered'] );

		// Creating a second published header with overlapping 'all' condition MUST fail with THEME_BUILDER_CONDITION_CONFLICT
		$tb = new ThemeBuilder();
		$blocked = $tb->create_template( $this->authedRequest( [], [
			'title'      => 'Conflicting Header',
			'type'       => 'header',
			'status'     => 'publish',
			'conditions' => 'all',
		] ) );
		$this->assertInstanceOf( WP_Error::class, $blocked );
		$this->assertSame( 'THEME_BUILDER_CONDITION_CONFLICT', $blocked->get_error_code() );

		// Passing explicit resolution 'deactivate_conflicting' succeeds and drafts the prior header
		$resolved = $tb->create_template( $this->authedRequest( [], [
			'title'      => 'Replacement Header',
			'type'       => 'header',
			'status'     => 'publish',
			'conditions' => 'all',
			'resolution' => 'deactivate_conflicting',
		] ) );
		$this->assertInstanceOf( WP_REST_Response::class, $resolved );
		$this->assertSame( 201, $resolved->get_status() );
		$this->assertSame( 'draft', $this->postStore[10]->post_status );
	}

	// -----------------------------------------------------------------
	// 6. NativeDeliverySpec builder output
	// -----------------------------------------------------------------

	public function testBuildNativeDeliverySpecMatchesV1ContractShape(): void {
		$pageId = 200;
		$this->postStore[ $pageId ] = new WP_Post( [
			'ID'          => $pageId,
			'post_title'  => 'Native Spec Page',
			'post_type'   => 'page',
			'post_status' => 'publish',
		] );
		$this->metaStore[ $pageId ] = [
			'_elementor_edit_mode' => 'builder',
			'_wp_page_template'    => 'elementor_canvas',
			'_elementor_data'      => json_encode( [
				[
					'id'       => 'c1',
					'elType'   => 'container',
					'settings' => [
						'padding' => [ 'unit' => 'px', 'top' => 48, 'right' => 20, 'bottom' => 48, 'left' => 20, 'isLinked' => false ],
					],
					'elements' => [
						[
							'id'         => 'h1',
							'elType'     => 'widget',
							'widgetType' => 'heading',
							'settings'   => [
								'title'       => 'Welcome',
								'header_size' => 'h1',
							],
							'elements'   => [],
						],
					],
				],
			] ),
		];

		$spec = NativeBuilderIntrospection::build_native_delivery_spec( $pageId );
		$this->assertSame( 'elementeer-native-delivery/v1', $spec['schemaVersion'] );
		$this->assertSame( 'native-elementor', $spec['mode'] );
		$this->assertSame( 1, $spec['widgetSummary']['totalWidgets'] );
		$this->assertSame( 1, $spec['widgetSummary']['nativeWidgets'] );
		$this->assertFalse( $spec['widgetSummary']['isFullPageMonolith'] );
		$this->assertSame( 'elementor_canvas', $spec['shellOwnership']['pageLayout'] );
		$this->assertArrayHasKey( 'typography', $spec['responsiveControls'] );
	}
}
