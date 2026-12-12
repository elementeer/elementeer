<?php

declare(strict_types=1);

namespace Elementeer\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Elementeer\MCP\Addons\Registry;
use Elementeer\MCP\Api\Translation;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * WPML exposes translation data through filters (apply_filters), not through
 * functions. wpml_get_element_translations is deliberately NOT defined as a
 * function here; only the filter answers it.
 */
class TranslationCoverageTest extends TestCase {

	private array $optionStore = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$ref  = new \ReflectionClass( Registry::class );
		$inst = $ref->getProperty( 'instance' );
		$inst->setAccessible( true );
		$inst->setValue( null, null );

		$this->optionStore = [
			'active_plugins'       => [ 'sitepress-multilingual-cms/sitepress.php' ],
			ELEMENTEER_OPTION_KEYS => [ [
				'key'          => 'ek_test_read',
				'label'        => 'Read Key',
				'capabilities' => [ 'translate:read' ],
				'created_at'   => '2026-01-01T00:00:00Z',
				'last_used'    => null,
				'is_active'    => true,
			] ],
		];

		Functions\when( '__' )->returnArg();
		Functions\when( 'do_action' )->justReturn( null );
		Functions\when( 'get_option' )->alias( fn ( string $k, $d = false ) => $this->optionStore[ $k ] ?? $d );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'get_bloginfo' )->justReturn( 'en-US' );
		Functions\when( 'get_users' )->justReturn( [ 1 ] );
		Functions\when( 'wp_set_current_user' )->justReturn( null );
		Functions\when( 'wp_get_current_user' )->alias( fn () => (object) [ 'ID' => 1, 'roles' => [ 'administrator' ] ] );

		$posts = [
			10 => $this->post( 10, 'Home', '2026-01-01' ),
			11 => $this->post( 11, 'About', '2026-01-02' ),
			20 => $this->post( 20, 'Startseite', '2026-01-03' ),
			21 => $this->post( 21, 'Accueil', '2026-01-04' ),
		];

		Functions\when( 'get_posts' )->justReturn( [ $posts[10], $posts[11] ] );
		Functions\when( 'get_post' )->alias( fn ( $id ) => $posts[ (int) $id ] ?? null );
		Functions\when( 'get_the_title' )->alias( fn ( $p ) => $p->post_title );
		Functions\when( 'icl_get_languages' )->justReturn( [
			'en' => [ 'language_code' => 'en' ],
			'de' => [ 'language_code' => 'de' ],
			'fr' => [ 'language_code' => 'fr' ],
		] );

		// Post 10 (trid 100): de translated, fr outdated. Post 11 (trid 101): source only.
		Functions\when( 'apply_filters' )->alias( function ( string $tag, $value = null, ...$args ) {
			switch ( $tag ) {
				case 'wpml_post_language_details':
					return [ 'language_code' => 'en' ];
				case 'wpml_element_trid':
					return [ 10 => 100, 11 => 101 ][ $args[0] ] ?? null;
				case 'wpml_get_element_translations':
					return $args[0] === 100
						? [
							'en' => (object) [ 'element_id' => 10 ],
							'de' => (object) [ 'element_id' => 20 ],
							'fr' => (object) [ 'element_id' => 21, 'needs_update' => 1 ],
						]
						: [ 'en' => (object) [ 'element_id' => 11 ] ];
			}
			return $value;
		} );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function post( int $id, string $title, string $modified ): object {
		return (object) [ 'ID' => $id, 'post_title' => $title, 'post_type' => 'page', 'post_modified' => $modified ];
	}

	private function coverage(): array {
		$req = new WP_REST_Request();
		$req->set_header( 'X-Elementeer-Key', 'ek_test_read' );
		$res = ( new Translation() )->get_coverage( $req );
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		return $res->get_data();
	}

	private function cells( array $row ): array {
		$out = [];
		foreach ( $row['translations'] as $t ) {
			$out[ $t['language'] ] = $t;
		}
		return $out;
	}

	public function testWpmlFiltersYieldTranslatedMissingAndOutdated(): void {
		$data = $this->coverage();
		$this->assertSame( 'WPML', $data['multilingual_plugin'] );

		$first = $this->cells( $data['coverage_matrix'][0] );
		$this->assertSame( 'translated', $first['de']['status'] );
		$this->assertSame( 20, $first['de']['post_id'] );
		$this->assertSame( 'outdated', $first['fr']['status'] );
		$this->assertSame( 21, $first['fr']['post_id'] );
		$this->assertArrayNotHasKey( 'en', $first, 'The source language is not its own translation.' );

		$second = $this->cells( $data['coverage_matrix'][1] );
		$this->assertSame( 'missing', $second['de']['status'] );
		$this->assertSame( 'missing', $second['fr']['status'] );

		$this->assertSame( 1, $data['summary']['total_translated'] );
		$this->assertSame( 1, $data['summary']['total_outdated'] );
		$this->assertSame( 2, $data['summary']['total_missing'] );
	}

	public function testResponseShapeStaysAdditive(): void {
		$data = $this->coverage();

		foreach ( [ 'multilingual_plugin', 'configured_languages', 'coverage_matrix', 'summary' ] as $key ) {
			$this->assertArrayHasKey( $key, $data );
		}
		foreach ( [ 'post_id', 'post_title', 'post_type', 'post_language', 'translations' ] as $key ) {
			$this->assertArrayHasKey( $key, $data['coverage_matrix'][0] );
		}
		foreach ( [ 'total_posts', 'total_translated', 'total_missing', 'total_outdated', 'coverage_percent' ] as $key ) {
			$this->assertArrayHasKey( $key, $data['summary'] );
		}
	}
}
