<?php

declare(strict_types=1);

namespace Elementeer\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Elementeer\MCP\Addons\Registry;
use Elementeer\MCP\Api\Pages;
use Elementeer\MCP\Api\Router;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

class PageStatusTest extends TestCase {

	private array $optionStore      = [];
	private array $postStore        = [];
	private array $metaStore        = [];
	private array $registeredRoutes = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->optionStore      = [];
		$this->postStore        = [];
		$this->metaStore        = [];
		$this->registeredRoutes = [];

		$ref  = new \ReflectionClass( Registry::class );
		$inst = $ref->getProperty( 'instance' );
		$inst->setAccessible( true );
		$inst->setValue( null, null );

		$this->optionStore[ ELEMENTEER_OPTION_KEYS ] = [
			[
				'key'          => 'ek_test_write',
				'label'        => 'Write Key',
				'capabilities' => [ 'content-structure:read', 'content-structure:write' ],
				'created_at'   => '2026-01-01T00:00:00Z',
				'last_used'    => null,
				'is_active'    => true,
			],
			[
				'key'          => 'ek_test_readonly',
				'label'        => 'Readonly Key',
				'capabilities' => [ 'content-structure:read' ],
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
		Functions\when( 'get_post_meta' )->alias( function ( int $id, string $key, bool $single = false ) {
			return $this->metaStore[ $id ][ $key ] ?? ( $single ? '' : [] );
		} );
		Functions\when( 'update_post_meta' )->alias( function ( int $id, string $key, $value ) {
			$this->metaStore[ $id ][ $key ] = $value;
			return true;
		} );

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

		Functions\when( 'get_permalink' )->alias( fn ( int $id ) => 'https://example.test/?page_id=' . $id );
		Functions\when( 'get_users' )->justReturn( [ 1 ] );
		Functions\when( 'wp_set_current_user' )->justReturn( null );
		Functions\when( 'wp_get_current_user' )->alias( fn () => (object) [
			'ID'    => 1,
			'roles' => [ 'administrator' ],
		] );
		Functions\when( 'register_rest_route' )->alias( function ( string $ns, string $route, array $args ) {
			$this->registeredRoutes[] = [ 'namespace' => $ns, 'route' => $route, 'args' => $args ];
			return true;
		} );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function request( string $apiKey = 'ek_test_write', array $params = [], array $json = [] ): WP_REST_Request {
		$req = new WP_REST_Request();
		if ( $apiKey !== '' ) {
			$req->set_header( 'X-Elementeer-Key', $apiKey );
		}
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}
		if ( ! empty( $json ) ) {
			$req->set_json_params( $json );
		}
		return $req;
	}

	public function testRouterRegistersPutPageStatusRoute(): void {
		Router::register();

		$matches = array_values( array_filter(
			$this->registeredRoutes,
			fn ( array $r ) => $r['namespace'] === Router::NAMESPACE && $r['route'] === '/pages/(?P<id>\d+)/status'
		) );

		$this->assertCount( 1, $matches );
		$endpoint = $matches[0]['args'][0];
		$this->assertSame( 'PUT', $endpoint['methods'] );
		$this->assertSame( 'update_page_status', $endpoint['callback'][1] );
		$this->assertSame( '__return_true', $endpoint['permission_callback'] );
	}

	public function testUpdatePageStatusPublishesAndDraftsPage(): void {
		$pageId = 42;
		$this->postStore[ $pageId ] = new WP_Post( [
			'ID'          => $pageId,
			'post_title'  => 'Landing Page',
			'post_type'   => 'page',
			'post_status' => 'draft',
		] );
		$this->metaStore[ $pageId ] = [
			'_elementor_edit_mode' => 'builder',
			'_elementor_data'      => '[]',
		];

		$pages = new Pages();

		$publishResp = $pages->update_page_status(
			$this->request( 'ek_test_write', [ 'id' => $pageId ], [ 'status' => 'publish' ] )
		);

		$this->assertInstanceOf( WP_REST_Response::class, $publishResp );
		$this->assertSame( 200, $publishResp->get_status() );
		$publishData = $publishResp->get_data();
		$this->assertSame( $pageId, $publishData['id'] );
		$this->assertSame( 'publish', $publishData['status'] );
		$this->assertTrue( $publishData['updated'] );
		$this->assertSame( 'https://example.test/?page_id=' . $pageId, $publishData['permalink'] );
		$this->assertSame( 'publish', $this->postStore[ $pageId ]->post_status );

		$draftResp = $pages->update_page_status(
			$this->request( 'ek_test_write', [ 'id' => $pageId ], [ 'status' => 'draft' ] )
		);

		$this->assertInstanceOf( WP_REST_Response::class, $draftResp );
		$this->assertSame( 200, $draftResp->get_status() );
		$draftData = $draftResp->get_data();
		$this->assertSame( $pageId, $draftData['id'] );
		$this->assertSame( 'draft', $draftData['status'] );
		$this->assertTrue( $draftData['updated'] );
		$this->assertSame( 'draft', $this->postStore[ $pageId ]->post_status );
		$this->assertCount( 2, $this->optionStore['elementeer_snapshots'] ?? [] );
	}

	public function testUpdatePageStatusReturns404ForMissingOrTrashedPost(): void {
		$trashedId = 77;
		$this->postStore[ $trashedId ] = new WP_Post( [
			'ID'          => $trashedId,
			'post_title'  => 'Trashed Page',
			'post_type'   => 'page',
			'post_status' => 'trash',
		] );

		$pages = new Pages();

		$missing = $pages->update_page_status(
			$this->request( 'ek_test_write', [ 'id' => 9999 ], [ 'status' => 'publish' ] )
		);
		$this->assertInstanceOf( WP_Error::class, $missing );
		$this->assertSame( 'not_found', $missing->get_error_code() );
		$this->assertSame( 404, $missing->get_error_data()['status'] );

		$trashed = $pages->update_page_status(
			$this->request( 'ek_test_write', [ 'id' => $trashedId ], [ 'status' => 'publish' ] )
		);
		$this->assertInstanceOf( WP_Error::class, $trashed );
		$this->assertSame( 'not_found', $trashed->get_error_code() );
		$this->assertSame( 404, $trashed->get_error_data()['status'] );
	}

	public function testUpdatePageStatusReturns400ForInvalidStatus(): void {
		$pageId = 55;
		$this->postStore[ $pageId ] = new WP_Post( [
			'ID'          => $pageId,
			'post_title'  => 'Draft Page',
			'post_type'   => 'page',
			'post_status' => 'draft',
		] );

		$pages = new Pages();
		$resp  = $pages->update_page_status(
			$this->request( 'ek_test_write', [ 'id' => $pageId ], [ 'status' => 'bogus' ] )
		);

		$this->assertInstanceOf( WP_Error::class, $resp );
		$this->assertSame( 'invalid_status', $resp->get_error_code() );
		$this->assertSame( 400, $resp->get_error_data()['status'] );
	}

	public function testUpdatePageStatusReturns403WhenCapabilityMissing(): void {
		$pageId = 66;
		$this->postStore[ $pageId ] = new WP_Post( [
			'ID'          => $pageId,
			'post_title'  => 'Protected Page',
			'post_type'   => 'page',
			'post_status' => 'draft',
		] );

		$pages = new Pages();
		$resp  = $pages->update_page_status(
			$this->request( 'ek_test_readonly', [ 'id' => $pageId ], [ 'status' => 'publish' ] )
		);

		$this->assertInstanceOf( WP_Error::class, $resp );
		$this->assertSame( 'elementeer_insufficient_scope', $resp->get_error_code() );
		$this->assertSame( 403, $resp->get_error_data()['status'] );
	}
}
