<?php

declare(strict_types=1);

namespace Elementeer\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Elementeer\MCP\Addons\Registry;
use Elementeer\MCP\Api\Pages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Post fixture that declares post_modified_gmt, so the test does not rely on
 * dynamic properties on the bootstrap WP_Post stub.
 */
class PagesDataModifiedPostFixture extends WP_Post {
	public string $post_modified_gmt = '';
}

/**
 * GET /pages/{id}/data must carry post_modified and post_modified_gmt in every
 * response shape (default, extract=all, extract=section), so consumers can use
 * them as a revision marker. The fields are additive.
 */
class PagesDataModifiedTest extends TestCase {

	private const PAGE_ID      = 42;
	private const MODIFIED     = '2026-12-11 10:15:30';
	private const MODIFIED_GMT = '2026-12-11 09:15:30';

	private array $optionStore = [];
	private array $postStore   = [];
	private array $metaStore   = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$ref  = new \ReflectionClass( Registry::class );
		$inst = $ref->getProperty( 'instance' );
		$inst->setAccessible( true );
		$inst->setValue( null, null );

		$this->optionStore = [
			ELEMENTEER_OPTION_KEYS => [
				[
					'key'          => 'ek_test_read',
					'label'        => 'Read Key',
					'capabilities' => [ 'content-structure:read' ],
					'created_at'   => '2026-01-01T00:00:00Z',
					'last_used'    => null,
					'is_active'    => true,
				],
			],
		];

		$elementorData = [
			[ 'id' => 'sec1', 'elType' => 'section', 'elements' => [] ],
			[ 'id' => 'sec2', 'elType' => 'container', 'elements' => [] ],
		];

		$this->postStore[ self::PAGE_ID ] = new PagesDataModifiedPostFixture( [
			'ID'                => self::PAGE_ID,
			'post_title'        => 'Landing Page',
			'post_type'         => 'page',
			'post_status'       => 'publish',
			'post_modified'     => self::MODIFIED,
			'post_modified_gmt' => self::MODIFIED_GMT,
		] );
		$this->metaStore[ self::PAGE_ID ] = [
			'_elementor_edit_mode' => 'builder',
			'_elementor_data'      => json_encode( $elementorData ),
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
		Functions\when( 'get_post' )->alias( fn ( int $id ) => $this->postStore[ $id ] ?? null );
		Functions\when( 'get_post_meta' )->alias(
			fn ( int $id, string $key, bool $single = false ) => $this->metaStore[ $id ][ $key ] ?? ( $single ? '' : [] )
		);
		Functions\when( 'get_users' )->justReturn( [ 1 ] );
		Functions\when( 'wp_set_current_user' )->justReturn( null );
		Functions\when( 'wp_get_current_user' )->alias( fn () => (object) [
			'ID'    => 1,
			'roles' => [ 'administrator' ],
		] );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @return array<string, array{0: array<string, mixed>, 1: list<string>}>
	 */
	public static function responseShapes(): array {
		return [
			'default'         => [ [], [ 'post_id', 'post_title', 'post_type', 'post_status', 'element_count', 'elementor_data', 'content_hash' ] ],
			'extract=all'     => [ [ 'extract' => 'all' ], [ 'post_id', 'post_title', 'post_type', 'post_status', 'element_count', 'elements' ] ],
			'extract=section' => [ [ 'extract' => 'section', 'index' => 1 ], [ 'post_id', 'post_title', 'post_status', 'index', 'element' ] ],
		];
	}

	private function getPageData( array $params ): array {
		$req = new WP_REST_Request();
		$req->set_header( 'X-Elementeer-Key', 'ek_test_read' );
		$req->set_param( 'id', self::PAGE_ID );
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}

		$resp = ( new Pages() )->get_page_data( $req );
		$this->assertInstanceOf( WP_REST_Response::class, $resp );
		$this->assertSame( 200, $resp->get_status() );

		return $resp->get_data();
	}

	#[DataProvider( 'responseShapes' )]
	public function testEveryShapeCarriesPostModified( array $params, array $existingKeys ): void {
		$data = $this->getPageData( $params );

		$this->assertArrayHasKey( 'post_modified', $data );
		$this->assertArrayHasKey( 'post_modified_gmt', $data );
		$this->assertSame( self::MODIFIED, $data['post_modified'] );
		$this->assertSame( self::MODIFIED_GMT, $data['post_modified_gmt'] );
	}

	#[DataProvider( 'responseShapes' )]
	public function testShapeStaysAdditive( array $params, array $existingKeys ): void {
		$data = $this->getPageData( $params );

		foreach ( $existingKeys as $key ) {
			$this->assertArrayHasKey( $key, $data, "existing key '{$key}' must survive" );
		}
		$this->assertSame( self::PAGE_ID, $data['post_id'] );
		$this->assertSame( 'publish', $data['post_status'] );
	}
}
