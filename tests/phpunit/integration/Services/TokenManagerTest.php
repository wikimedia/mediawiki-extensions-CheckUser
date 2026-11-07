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

	protected function setUp(): void {
		parent::setUp();
		ConvertibleTimestamp::setFakeTime( 0 );
		JWT::$timestamp = 60;
	}

	protected function tearDown(): void {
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

		$encoded = $tokenManager->encode( $request->getSession(), [
			'targets' => $targets,
		] );

		$decoded = $tokenManager->decode( $request->getSession(), $encoded );
		$this->assertIsArray( $decoded );
		$this->assertCount( 1, $decoded );
		$this->assertArrayHasKey( 'targets', $decoded );
		$this->assertSame( $targets, $decoded['targets'] );
	}

	public function testDecodeSecretFailure() {
		$this->expectExceptionMessage( 'Signature verification failed' );

		$tokenManager = new TokenManager( 'abcdef' );
		$session = $this->getServiceContainer()->getSessionManager()->getEmptySession();
		$encoded = $tokenManager->encode( $session, [] );

		$tokenManager = new TokenManager( 'abcdef2' );
		$tokenManager->decode( $session, $encoded );
	}

	public function testDecodeSessionFailure() {
		$this->expectExceptionMessage( 'Signature verification failed' );

		$tokenManager = new TokenManager( 'abcdef' );
		$encoded = $tokenManager->encode( $this->getServiceContainer()->getSessionManager()->getEmptySession(), [] );
		$tokenManager->decode( $this->getServiceContainer()->getSessionManager()->getEmptySession(), $encoded );
	}

	public function testDecodeExpiredToken() {
		$this->expectExceptionMessage( 'Expired token' );

		$tokenManager = new TokenManager( 'abcdef' );
		$targets = [ 'Example', '10.0.0.0/8' ];
		$request = new FauxRequest( [], false, [ 'CheckUserTokenKey' => base64_encode( 'test' ) ] );

		$encoded = $tokenManager->encode( $request->getSession(), [ 'targets' => $targets ] );

		// Simulate that the token has expired by setting the $timestamp
		JWT::$timestamp = 96401;
		$tokenManager->decode( $request->getSession(), $encoded );
	}

	public function testGetExpiryForNewToken(): void {
		$tokenManager = new TokenManager( 'abcdef' );
		$session = $this->getServiceContainer()->getSessionManager()->getEmptySession();
		$encoded = $tokenManager->encode( $session, [] );

		$this->assertSame(
			86400,
			$tokenManager->getExpiry( $session, $encoded ),
			'A new token should expire 24 hours after it is created'
		);
	}

	public function testEncodeWithExpiry(): void {
		$tokenManager = new TokenManager( 'abcdef' );
		$session = $this->getServiceContainer()->getSessionManager()->getEmptySession();
		$encoded = $tokenManager->encode( $session, [ 'foo' => 'bar' ], 1234 );

		$this->assertSame(
			1234,
			$tokenManager->getExpiry( $session, $encoded ),
			'The token should use the expiry that was given to TokenManager::encode'
		);
		$this->assertSame(
			[ 'foo' => 'bar' ],
			$tokenManager->decode( $session, $encoded ),
			'The token data should not change when an expiry is given'
		);
	}

	public function testGetExpiryForExpiredToken(): void {
		$this->expectException( ExpiredException::class );

		$tokenManager = new TokenManager( 'abcdef' );
		$session = $this->getServiceContainer()->getSessionManager()->getEmptySession();
		$encoded = $tokenManager->encode( $session, [], 30 );

		$tokenManager->getExpiry( $session, $encoded );
	}

	public function testConstructorWithNoSecret() {
		$this->expectException( ConfigException::class );
		new TokenManager( '' );
	}
}
