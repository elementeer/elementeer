<?php
declare(strict_types=1);

namespace Elementeer\Tests;

use Elementeer\MCP\Api\ElementorDocument;
use PHPUnit\Framework\TestCase;
use Brain\Monkey;
use Brain\Monkey\Functions;

/**
 * C257-013 / ELM-RENDER-002: the plugin returns and verifies one SHA-256
 * content_hash over a single canonical form (see ElementorDocument::canonicalForm()).
 */
class ContentHashTest extends TestCase {

    /**
     * Shape of a read-path response (GET /pages/{id}/data) for post 4242 as
     * the plugin emits it. `content_hash` is the SHA-256 the MCP receives and
     * passes through unchanged. Re-record this when the canonical form is
     * versioned; the contract tests below fail when plugin and MCP disagree on
     * length, algorithm or canonical form.
     */
    private const RECORDED_READ_RESPONSE = [
        'post_id'        => 4242,
        'elementor_data' => [
            [
                'id'       => 'c1',
                'elType'   => 'container',
                'settings' => [ 'content_width' => 'boxed', 'flex_direction' => 'column' ],
                'elements' => [
                    [
                        'id'         => 'w1',
                        'elType'     => 'widget',
                        'widgetType' => 'heading',
                        'settings'   => [ 'title' => 'Hello / Grüße' ],
                        'elements'   => [],
                    ],
                ],
            ],
        ],
    ];

    /** SHA-256 the plugin returned for RECORDED_READ_RESPONSE (canonical form v1). */
    private const RECORDED_HASH = '17641d55842e1da2c657829ef9f7d0bb880c955ab04530e7759b33252061dd01';

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        Functions\when( '__' )->returnArg();
        Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    private function sample(): array {
        return self::RECORDED_READ_RESPONSE['elementor_data'];
    }

    /** Independent re-statement of the documented canonical form (the "MCP side"). */
    private function referenceHash( int $postId, array $data ): string {
        $sort = static function ( $v ) use ( &$sort ) {
            if ( ! is_array( $v ) ) {
                return $v;
            }
            $out = array_map( $sort, $v );
            if ( ! array_is_list( $out ) ) {
                ksort( $out, SORT_STRING );
            }
            return $out;
        };
        $json = json_encode( $sort( $data ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        return hash( 'sha256', "elementeer-content-hash-v1\n" . $postId . "\n" . $json );
    }

    /** Contract check the MCP applies to a plugin response. */
    private function contractViolations( array $response ): array {
        $v    = [];
        $hash = (string) ( $response['content_hash'] ?? '' );
        if ( strlen( $hash ) !== 64 ) {
            $v[] = 'length';
        }
        if ( $hash !== $this->referenceHash( (int) $response['post_id'], $response['elementor_data'] ) ) {
            $v[] = 'algorithm_or_canonical_form';
        }
        return $v;
    }

    public function testHashIsSha256HexOfSixtyFourCharacters(): void {
        $hash = ElementorDocument::fromArray( 1, $this->sample() )->contentHash();
        $this->assertSame( 64, strlen( $hash ) );
        $this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $hash );
    }

    public function testHashEqualsDocumentedCanonicalForm(): void {
        $doc = ElementorDocument::fromArray( 4242, $this->sample() );
        $this->assertSame( $this->referenceHash( 4242, $this->sample() ), $doc->contentHash() );
    }

    public function testHashIsIndependentOfKeyOrder(): void {
        $reordered = [
            [
                'elements' => [
                    [
                        'elements'   => [],
                        'settings'   => [ 'title' => 'Hello / Grüße' ],
                        'widgetType' => 'heading',
                        'elType'     => 'widget',
                        'id'         => 'w1',
                    ],
                ],
                'settings' => [ 'flex_direction' => 'column', 'content_width' => 'boxed' ],
                'elType'   => 'container',
                'id'       => 'c1',
            ],
        ];
        $this->assertSame(
            ElementorDocument::fromArray( 7, $this->sample() )->contentHash(),
            ElementorDocument::fromArray( 7, $reordered )->contentHash()
        );
    }

    public function testListOrderStillChangesTheHash(): void {
        $a = [ [ 'id' => 'a', 'elType' => 'container' ], [ 'id' => 'b', 'elType' => 'container' ] ];
        $b = [ $a[1], $a[0] ];
        $this->assertNotSame(
            ElementorDocument::fromArray( 7, $a )->contentHash(),
            ElementorDocument::fromArray( 7, $b )->contentHash()
        );
    }

    public function testEditChangesHashAndRestoreReturnsBaseline(): void {
        $doc      = ElementorDocument::fromArray( 7, $this->sample() );
        $baseline = $doc->contentHash();
        $doc->updateById( 'w1', [ 'settings' => [ 'title' => 'Changed' ] ] );
        $this->assertNotSame( $baseline, $doc->contentHash() );

        $restored = ElementorDocument::fromArray( 7, $this->sample() );
        $this->assertSame( $baseline, $restored->contentHash() );
    }

    public function testPagesWithIdenticalElementsAreToldApartByPageId(): void {
        $this->assertNotSame(
            ElementorDocument::fromArray( 10, $this->sample() )->contentHash(),
            ElementorDocument::fromArray( 11, $this->sample() )->contentHash()
        );
    }

    public function testGuardRejectsHashOfAnotherPageWithIdenticalElements(): void {
        $foreign = ElementorDocument::fromArray( 10, $this->sample() )->contentHash();
        Functions\when( 'get_post_meta' )->justReturn( json_encode( $this->sample() ) );

        $result = ElementorDocument::loadWithHashGuard( 11, $foreign );
        $this->assertInstanceOf( \WP_Error::class, $result );
        $this->assertSame( 'target_changed', $result->get_error_code() );
        $this->assertSame( 409, $result->get_error_data()['status'] );
    }

    public function testGuardAcceptsOwnHash(): void {
        Functions\when( 'get_post_meta' )->justReturn( json_encode( $this->sample() ) );
        $own = ElementorDocument::fromArray( 11, $this->sample() )->contentHash();
        $this->assertInstanceOf( ElementorDocument::class, ElementorDocument::loadWithHashGuard( 11, $own ) );
    }

    public function testStaleMd5HashYieldsExactlyOne409ThenReadSucceeds(): void {
        Functions\when( 'get_post_meta' )->justReturn( json_encode( $this->sample() ) );
        $staleMd5 = md5( json_encode( $this->sample() ) );

        $first = ElementorDocument::loadWithHashGuard( 11, $staleMd5 );
        $this->assertInstanceOf( \WP_Error::class, $first );
        $data = $first->get_error_data();
        $this->assertSame( 409, $data['status'] );
        $this->assertSame( 64, strlen( $data['current_hash'] ) );

        // Re-read hands out the new value; the retry passes.
        $retry = ElementorDocument::loadWithHashGuard( 11, $data['current_hash'] );
        $this->assertInstanceOf( ElementorDocument::class, $retry );
    }

    public function testHashDescriptorNamesAlgorithmAndLength(): void {
        $this->assertSame(
            [ 'algorithm' => 'sha256', 'length' => 64, 'canonical_form' => 'v1' ],
            ElementorDocument::contentHashSpec()
        );
    }

    // ----------------------------------------------------------------- //
    // Contract: recorded plugin response versus the MCP-side expectation
    // ----------------------------------------------------------------- //

    private function recorded(): array {
        $r                 = self::RECORDED_READ_RESPONSE;
        $r['content_hash'] = ElementorDocument::fromArray( $r['post_id'], $r['elementor_data'] )->contentHash();
        return $r;
    }

    public function testRecordedResponseSatisfiesContract(): void {
        $this->assertSame( [], $this->contractViolations( $this->recorded() ) );
        $this->assertSame( self::RECORDED_HASH, $this->recorded()['content_hash'] );
    }

    public function testContractFailsOnLengthMismatch(): void {
        $r                 = $this->recorded();
        $r['content_hash'] = md5( 'x' );
        $this->assertContains( 'length', $this->contractViolations( $r ) );
    }

    public function testContractFailsOnAlgorithmMismatch(): void {
        $r                 = $this->recorded();
        $r['content_hash'] = hash( 'sha512/256', 'x' ); // 64 chars, wrong algorithm
        $this->assertSame( [ 'algorithm_or_canonical_form' ], $this->contractViolations( $r ) );
    }

    public function testContractFailsOnCanonicalFormMismatch(): void {
        $r                 = $this->recorded();
        $r['content_hash'] = hash( 'sha256', json_encode( $r['elementor_data'] ) ); // no page id, no version tag
        $this->assertSame( [ 'algorithm_or_canonical_form' ], $this->contractViolations( $r ) );
    }
}
