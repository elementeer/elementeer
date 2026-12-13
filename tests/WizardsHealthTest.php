<?php

declare(strict_types=1);

namespace Elementeer\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Elementeer\MCP\Api\Wizards;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Regression for ELM-WIZ-001: the wizard routes must not call
 * Assessment::get_assessment() without a request object.
 */
class WizardsHealthTest extends TestCase {

	private array $optionStore    = [];
	private array $transientStore = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->optionStore    = [
			ELEMENTEER_OPTION_KEYS => [
				[
					'key'          => 'ek_test_audit',
					'label'        => 'Audit Key',
					'capabilities' => [ 'plugin-stack-context:read', 'site-audit:read' ],
					'created_at'   => '2026-01-01T00:00:00Z',
					'last_used'    => null,
					'is_active'    => true,
				],
			],
		];
		$this->transientStore = [];

		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_generate_uuid4' )->alias( fn () => bin2hex( random_bytes( 16 ) ) );
		Functions\when( 'sanitize_text_field' )->alias( fn ( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'do_action' )->justReturn( null );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'get_users' )->justReturn( [ 1 ] );
		Functions\when( 'wp_set_current_user' )->justReturn( null );
		Functions\when( 'wp_get_current_user' )->alias( fn () => (object) [ 'ID' => 1, 'roles' => [ 'administrator' ] ] );
		Functions\when( 'get_option' )->alias( fn ( string $key, $default = false ) => $this->optionStore[ $key ] ?? $default );
		Functions\when( 'update_option' )->alias( function ( string $key, $value ) {
			$this->optionStore[ $key ] = $value;
			return true;
		} );
		Functions\when( 'get_transient' )->alias( fn ( string $key ) => $this->transientStore[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias( function ( string $key, $value ) {
			$this->transientStore[ $key ] = $value;
			return true;
		} );
		if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
			define( 'HOUR_IN_SECONDS', 3600 );
		}
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function request( string $wizardId ): WP_REST_Request {
		$req = new WP_REST_Request();
		$req->set_header( 'X-Elementeer-Key', 'ek_test_audit' );
		$req->set_param( 'wizard_id', $wizardId );
		return $req;
	}

	public function testHealthWizardAnswers200WithoutFatal(): void {
		$response = ( new Wizards() )->get_wizard( $this->request( 'health' ) );

		$this->assertNotInstanceOf( WP_Error::class, $response );
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertIsArray( $response->get_data() );
	}

	public function testCachedAssessmentIsCallableAndStoresPlainData(): void {
		$wizards = new Wizards();
		$method  = new \ReflectionMethod( $wizards, 'get_cached_assessment' );
		$method->setAccessible( true );

		$first = $method->invoke( $wizards, $this->request( 'health' ) );

		$this->assertIsArray( $first );
		$this->assertArrayHasKey( 'elementeer_assessment_cache', $this->transientStore );
		$this->assertIsArray( $this->transientStore['elementeer_assessment_cache'] );
		$this->assertSame( $first, $this->transientStore['elementeer_assessment_cache'] );
	}
}
