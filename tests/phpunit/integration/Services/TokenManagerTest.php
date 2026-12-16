<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\Tests\Integration\Services;

use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use MediaWiki\Config\ConfigException;
use MediaWiki\Extension\CheckUser\Services\TokenManager;
use MediaWiki\Request\FauxRequest;
use MediaWikiIntegrationTestCase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Test class for TokenManager class
 *
 * @group CheckUser
 * @group Database
 *
 * @covers \MediaWiki\Extension\CheckUser\Services\TokenManager
 */
class TokenManagerTest extends MediaWikiIntegrationTestCase {

	public function setUp(): void {
		parent::setUp();
		ConvertibleTimestamp::setFakeTime( 0 );
		JWT::$timestamp = 60;
	}

	public function tearDown(): void {
		parent::tearDown();
		ConvertibleTimestamp::setFakeTime( null );
		JWT::$timestamp = null;
	}

	public function testEncodeDecode() {
		$tokenManager = new TokenManager( 'abcdef' );
		$targets = [ 'Example', '10.0.0.0/8' ];
		$request = new FauxRequest( [], false, [
			'CheckUserTokenKey' => base64_encode( 'test' ),
		] );

		$encoded = $tokenManager->encode(
			$request->getSession(),
			[ 'targets' => $targets ],
			TokenManager::AUDIENCE_CHECKUSER
		);

		$decoded = $tokenManager->decode( $request->getSession(), $encoded, TokenManager::AUDIENCE_CHECKUSER );
		$this->assertIsArray( $decoded );
		$this->assertCount( 1, $decoded );
		$this->assertArrayHasKey( 'targets', $decoded );
		$this->assertSame( $targets, $decoded['targets'] );
	}

	public function testDecodeSecretFailure() {
		$this->expectExceptionMessage( 'Signature verification failed' );

		$tokenManager = new TokenManager( 'abcdef' );
		$session = $this->getServiceContainer()->getSessionManager()->getEmptySession();
		$encoded = $tokenManager->encode( $session, [], TokenManager::AUDIENCE_CHECKUSER );

		$tokenManager = new TokenManager( 'abcdef2' );
		$tokenManager->decode( $session, $encoded, TokenManager::AUDIENCE_CHECKUSER );
	}

	public function testDecodeSessionFailure() {
		$this->expectExceptionMessage( 'Signature verification failed' );

		$tokenManager = new TokenManager( 'abcdef' );
		$encoded = $tokenManager->encode(
			$this->getServiceContainer()->getSessionManager()->getEmptySession(),
			[],
			TokenManager::AUDIENCE_INVESTIGATE
		);
		$tokenManager->decode(
			$this->getServiceContainer()->getSessionManager()->getEmptySession(),
			$encoded,
			TokenManager::AUDIENCE_INVESTIGATE
		);
	}

	public function testDecodeExpiredToken() {
		$this->expectExceptionMessage( 'Expired token' );

		$tokenManager = new TokenManager( 'abcdef' );
		$targets = [ 'Example', '10.0.0.0/8' ];
		$request = new FauxRequest( [], false, [ 'CheckUserTokenKey' => base64_encode( 'test' ) ] );

		$encoded = $tokenManager->encode(
			$request->getSession(),
			[ 'targets' => $targets ],
			TokenManager::AUDIENCE_CHECKUSER
		);

		// Simulate that the token has expired by setting the $timestamp
		JWT::$timestamp = 96401;
		$tokenManager->decode( $request->getSession(), $encoded, TokenManager::AUDIENCE_CHECKUSER );
	}

	/** @dataProvider provideDecodeForMismatchingAudience */
	public function testDecodeForMismatchingAudience( string $encodeAudience, string $decodeAudience ): void {
		$this->expectExceptionMessage( 'Token audience mismatch' );

		$tokenManager = new TokenManager( 'abcdef' );
		$request = new FauxRequest( [], false, [ 'CheckUserTokenKey' => base64_encode( 'test' ) ] );

		$encoded = $tokenManager->encode( $request->getSession(), [ 'targets' => [ 'Example' ] ], $encodeAudience );
		$tokenManager->decode( $request->getSession(), $encoded, $decodeAudience );
	}

	public static function provideDecodeForMismatchingAudience(): array {
		return [
			'Special:CheckUser token used on Special:Investigate' => [
				TokenManager::AUDIENCE_CHECKUSER,
				TokenManager::AUDIENCE_INVESTIGATE,
			],
			'Special:Investigate token used on Special:CheckUser' => [
				TokenManager::AUDIENCE_INVESTIGATE,
				TokenManager::AUDIENCE_CHECKUSER,
			],
		];
	}

	public function testGetExpiryForNewToken(): void {
		$tokenManager = new TokenManager( 'abcdef' );
		$session = $this->getServiceContainer()->getSessionManager()->getEmptySession();
		$encoded = $tokenManager->encode( $session, [], TokenManager::AUDIENCE_INVESTIGATE );

		$this->assertSame(
			86400,
			$tokenManager->getExpiry( $session, $encoded ),
			'A new token should expire 24 hours after it is created'
		);
	}

	public function testEncodeWithExpiry(): void {
		$tokenManager = new TokenManager( 'abcdef' );
		$session = $this->getServiceContainer()->getSessionManager()->getEmptySession();
		$encoded = $tokenManager->encode( $session, [ 'foo' => 'bar' ], TokenManager::AUDIENCE_INVESTIGATE, 1234 );

		$this->assertSame(
			1234,
			$tokenManager->getExpiry( $session, $encoded ),
			'The token should use the expiry that was given to TokenManager::encode'
		);
		$this->assertSame(
			[ 'foo' => 'bar' ],
			$tokenManager->decode( $session, $encoded, TokenManager::AUDIENCE_INVESTIGATE ),
			'The token data should not change when an expiry is given'
		);
	}

	public function testGetExpiryForExpiredToken(): void {
		$this->expectException( ExpiredException::class );

		$tokenManager = new TokenManager( 'abcdef' );
		$session = $this->getServiceContainer()->getSessionManager()->getEmptySession();
		$encoded = $tokenManager->encode( $session, [], TokenManager::AUDIENCE_INVESTIGATE, 30 );

		$tokenManager->getExpiry( $session, $encoded );
	}

	public function testConstructorWithNoSecret() {
		$this->expectException( ConfigException::class );
		new TokenManager( '' );
	}
}
