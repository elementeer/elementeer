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
use Elementeer\MCP\Auth\Capabilities;
use Elementeer\MCP\Auth\Manager;
use Elementeer\MCP\Governance\Settings;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;

/**
 * GW-011: Verify registration, labelling, grouping, key generation, and
 * additive isolation of the `addon-gateway:invoke` capability scope.
 */
class AddonGatewayScopeTest extends TestCase {

	private const SCOPE = 'addon-gateway:invoke';

	private array $optionStore = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->optionStore = [];
		$this->resetSingleton( Manager::class );
		$this->resetSingleton( Settings::class );

		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias( function ( string $key, $default = false ) {
			return $this->optionStore[ $key ] ?? $default;
		} );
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
		Monkey\tearDown();
		parent::tearDown();
	}

	private function resetSingleton( string $className ): void {
		$ref  = new \ReflectionClass( $className );
		$prop = $ref->getProperty( 'instance' );
		$prop->setAccessible( true );
		$prop->setValue( null, null );
	}

	public function testCapabilitiesRegistryIncludesAddonGatewayInvoke(): void {
		$this->assertContains( self::SCOPE, Capabilities::ALL );
		$this->assertContains( self::SCOPE, Capabilities::all() );
		$this->assertContains( self::SCOPE, Capabilities::all_known() );
		$this->assertContains( self::SCOPE, Capabilities::default_governance_allowed() );

		$this->assertSame( [ self::SCOPE ], Capabilities::normalize( self::SCOPE ) );
		$this->assertSame( [ self::SCOPE ], Capabilities::filter( [ self::SCOPE ] ) );

		$labels = Capabilities::labels();
		$this->assertArrayHasKey( self::SCOPE, $labels );
		$this->assertSame( 'Addon Gateway — Invoke', $labels[ self::SCOPE ] );

		$groups = Capabilities::groups();
		$this->assertArrayHasKey( 'Addon Gateway', $groups );
		$this->assertSame( [ self::SCOPE ], $groups['Addon Gateway'] );

		$this->assertSame(
			[ 'Addon Gateway — Invoke' ],
			Capabilities::display_labels( [ self::SCOPE ] )
		);
	}

	public function testMatchesGrantedAcceptsAddonGatewayInvokeAndWildcard(): void {
		$this->assertTrue( Capabilities::matches_granted( [ self::SCOPE ], self::SCOPE ) );
		$this->assertTrue( Capabilities::matches_granted( [ '*' ], self::SCOPE ) );
	}

	public function testAddonGatewayInvokeIsAdditiveAndNotImpliedByDefaultsAliasesOrAnalysisScopes(): void {
		$this->assertNotContains( self::SCOPE, Capabilities::DEFAULT_KEY_CAPABILITIES );
		$this->assertNotContains( self::SCOPE, Capabilities::default_key_capabilities() );

		$this->assertNotContains( self::SCOPE, Capabilities::LEGACY );
		$this->assertArrayNotHasKey( self::SCOPE, Capabilities::LEGACY_ALIASES );
		foreach ( Capabilities::LEGACY_ALIASES as $legacy => $targets ) {
			$this->assertNotContains(
				self::SCOPE,
				$targets,
				sprintf( 'Legacy alias "%s" must not map to %s.', $legacy, self::SCOPE )
			);
		}

		$this->assertFalse( Capabilities::matches_granted( [], self::SCOPE ) );
		$this->assertFalse(
			Capabilities::matches_granted( Capabilities::default_key_capabilities(), self::SCOPE )
		);
		$this->assertFalse(
			Capabilities::matches_granted( [ 'addon-analysis:read', 'addon-analysis:write' ], self::SCOPE )
		);

		$this->assertFalse( Capabilities::matches_granted( [ self::SCOPE ], 'addon-analysis:read' ) );
		$this->assertFalse( Capabilities::matches_granted( [ self::SCOPE ], 'addon-analysis:write' ) );
	}

	public function testGenerateKeyWithAllCapabilitiesContainsAddonGatewayInvoke(): void {
		$manager = Manager::get_instance();
		$record  = $manager->generate_key( 'Full Access Key', Capabilities::all() );

		$this->assertContains( self::SCOPE, $record['capabilities'] );
		$this->assertCount( 1, $this->optionStore[ ELEMENTEER_OPTION_KEYS ] ?? [] );
		$this->assertContains(
			self::SCOPE,
			$this->optionStore[ ELEMENTEER_OPTION_KEYS ][0]['capabilities']
		);
		$this->assertTrue( $manager->check_capability( $record, self::SCOPE ) );
		$this->assertTrue( $manager->governance_allows( self::SCOPE ) );
		$this->assertTrue( Settings::get_instance()->is_allowed( self::SCOPE ) );
	}

	public function testManagerCheckCapabilityDeniesKeysWithoutAddonGatewayInvoke(): void {
		$manager     = Manager::get_instance();
		$analysisKey = $manager->generate_key(
			'Addon Analysis Key',
			[ 'addon-analysis:read', 'addon-analysis:write' ]
		);
		$defaultKey  = $manager->generate_key(
			'Default Key',
			Capabilities::default_key_capabilities()
		);

		$this->assertNotContains( self::SCOPE, $analysisKey['capabilities'] );
		$this->assertNotContains( self::SCOPE, $defaultKey['capabilities'] );

		foreach ( [ $analysisKey, $defaultKey ] as $keyRecord ) {
			$check = $manager->check_capability( $keyRecord, self::SCOPE );
			$this->assertInstanceOf( WP_Error::class, $check );
			$this->assertSame( 'elementeer_insufficient_scope', $check->get_error_code() );
			$this->assertSame( 403, $check->get_error_data()['status'] );
		}
	}

	public function testManagerAuthorizeAcceptsGatewayKeyAndRejectsAnalysisOnlyKey(): void {
		$manager     = Manager::get_instance();
		$gatewayKey  = $manager->generate_key( 'Gateway Key', [ self::SCOPE ] );
		$analysisKey = $manager->generate_key(
			'Analysis Only Key',
			[ 'addon-analysis:read', 'addon-analysis:write' ]
		);

		$allowedRequest = new WP_REST_Request();
		$allowedRequest->set_header( 'X-Elementeer-Key', $gatewayKey['key'] );
		$allowedResult = $manager->authorize( $allowedRequest, self::SCOPE );

		$this->assertIsArray( $allowedResult );
		$this->assertSame( $gatewayKey['key'], $allowedResult['key'] );

		$deniedRequest = new WP_REST_Request();
		$deniedRequest->set_header( 'X-Elementeer-Key', $analysisKey['key'] );
		$deniedResult = $manager->authorize( $deniedRequest, self::SCOPE );

		$this->assertInstanceOf( WP_Error::class, $deniedResult );
		$this->assertSame( 'elementeer_insufficient_scope', $deniedResult->get_error_code() );
		$this->assertSame( 403, $deniedResult->get_error_data()['status'] );
	}
}
