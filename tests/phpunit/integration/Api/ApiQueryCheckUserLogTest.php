<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\Tests\Integration\Api;

use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiQuery;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Block\Block;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\CheckUser\Api\ApiQueryCheckUserLog;
use MediaWiki\Extension\CheckUser\Services\CheckUserLogService;
use MediaWiki\Permissions\Authority;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWiki\User\UserIdentityValue;
use Wikimedia\TestingAccessWrapper;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group API
 * @group medium
 * @group Database
 *
 * @covers \MediaWiki\Extension\CheckUser\Api\ApiQueryCheckUserLog
 */
class ApiQueryCheckUserLogTest extends ApiTestCase {

	use MockAuthorityTrait;

	private const INITIAL_API_PARAMS = [
		'action' => 'query',
		'list' => 'checkuserlog',
	];

	/**
	 * Does an API request to the checkuserlog API
	 *  and returns the result.
	 *
	 * @param array $params
	 * @param array|null $session
	 * @param Authority|null $performer
	 * @return array
	 * @throws ApiUsageException
	 */
	public function doCheckUserLogApiRequest(
		array $params = [],
		?array $session = null,
		?Authority $performer = null
	) {
		$performer ??= $this->getTestUser( 'checkuser' )->getAuthority();
		return $this->doApiRequest( self::INITIAL_API_PARAMS + $params, $session, false, $performer );
	}

	/**
	 * @param string $moduleName
	 * @return TestingAccessWrapper
	 */
	public function setUpObject( string $moduleName = '' ) {
		$services = $this->getServiceContainer();
		$main = new ApiMain( $this->apiContext, true );
		/** @var ApiQuery $query */
		$query = $main->getModuleManager()->getModule( 'query' );
		return TestingAccessWrapper::newFromObject( new ApiQueryCheckUserLog(
			$query,
			$moduleName,
			$services->getCommentStore(),
			$services->get( 'CheckUserLogService' ),
			$services->getUserFactory()
		) );
	}

	/**
	 * @dataProvider provideRequiredGroupAccess
	 */
	public function testRequiredRightsByGroup( $groups, $allowed ) {
		$testUser = $this->getTestUser( $groups );
		if ( !$allowed ) {
			$this->setExpectedApiException(
				[ 'apierror-permissiondenied', wfMessage( 'action-checkuser-log' )->text() ]
			);
		}
		$result = $this->doCheckUserLogApiRequest(
			[],
			null,
			$testUser->getUser()
		);
		$this->assertNotNull( $result );
	}

	public static function provideRequiredGroupAccess() {
		return [
			'No user groups' => [ '', false ],
			'Checkuser only' => [ 'checkuser', true ],
			'Checkuser and sysop' => [ [ 'checkuser', 'sysop' ], true ],
		];
	}

	/**
	 * @dataProvider provideRequiredRights
	 */
	public function testRequiredRights( $groups, $allowed ) {
		if ( $groups === "checkuser-log" ) {
			$this->setGroupPermissions(
				[ 'checkuser-log' => [ 'checkuser-log' => true, 'read' => true ] ]
			);
		}
		$this->testRequiredRightsByGroup( $groups, $allowed );
	}

	public static function provideRequiredRights() {
		return [
			'No user groups' => [ '', false ],
			'checkuser-log right only' => [ 'checkuser-log', true ],
		];
	}

	/** @dataProvider provideSitewideBlockStates */
	public function testOnlySitewideBlockedUserHasNoAccess( bool $isBlockSitewide ): void {
		$mockBlock = $this->createMock( Block::class );
		$mockBlock->method( 'isSitewide' )
			->willReturn( $isBlockSitewide );
		$mockBlock->method( 'getReasonComment' )
			->willReturn( CommentStoreComment::newUnsavedComment( 'Test' ) );

		if ( $isBlockSitewide ) {
			$this->expectApiErrorCode( 'blocked' );
		}
		$result = $this->doCheckUserLogApiRequest( performer: $this->mockUserAuthorityWithBlock(
			$this->getTestUser()->getUserIdentity(),
			$mockBlock,
			[ 'checkuser-log' ]
		) );

		// Should only reach here if $isBlockSitewide is false, just check the result looks valid
		// (as block errors will throw an exception)
		$this->assertNotNull( $result );
	}

	public static function provideSitewideBlockStates(): array {
		return [
			'Block is sitewide' => [ true ],
			'Block is not sitewide' => [ false ],
		];
	}

	/**
	 * Tests that the function returns valid URLs.
	 * Does not test that the URL is correct as if
	 * the URL is changed in a proposed commit the
	 * reviewer should check the URL points to the
	 * right place.
	 */
	public function testGetHelpUrls() {
		$helpUrls = $this->setUpObject()->getHelpUrls();
		if ( !is_string( $helpUrls ) && !is_array( $helpUrls ) ) {
			$this->fail( 'getHelpUrls should return an array of URLs or a URL' );
		}
		if ( is_string( $helpUrls ) ) {
			$helpUrls = [ $helpUrls ];
		}
		foreach ( $helpUrls as $helpUrl ) {
			$this->assertIsArray( parse_url( $helpUrl ) );
		}
	}

	/** @dataProvider provideExampleLogEntryDataForReasonFilterTest */
	public function testReasonFilter(
		$logType,
		$target,
		$reason,
		$timestamp,
		$reasonToSearchFor,
		$shouldSeeEntry
	) {
		ConvertibleTimestamp::setFakeTime( $timestamp );
		/** @var CheckUserLogService $checkUserLogService */
		$checkUserLogService = $this->getServiceContainer()->get( 'CheckUserLogService' );
		$checkUserLogService->addLogEntry(
			$this->getTestSysop()->getUser(),
			$logType,
			new UserIdentityValue( 0, $target ),
			$reason
		);
		DeferredUpdates::doUpdates();
		$result = $this->doCheckUserLogApiRequest( [
			'culreason' => $reasonToSearchFor,
		] )[0]['query']['checkuserlog']['entries'];
		if ( $shouldSeeEntry ) {
			$this->assertCount( 1, $result, 'A search for the reason should show one entry.' );
		} else {
			$this->assertCount( 0, $result, 'A search for the reason should show no entries.' );
		}
		$result = $this->doCheckUserLogApiRequest( [
			'culreason' => $checkUserLogService->getPlaintextReason( $reasonToSearchFor ),
		] )[0]['query']['checkuserlog']['entries'];
		if ( $shouldSeeEntry ) {
			$this->assertCount(
				1,
				$result,
				'A search for the plaintext version of the reason should show one entry.'
			);
		} else {
			$this->assertCount(
				0,
				$result,
				'A search for the plaintext version of the reason should show no entries.'
			);
		}
	}

	public static function provideExampleLogEntryDataForReasonFilterTest() {
		$tests = [];
		foreach ( self::provideExampleLogEntryData() as $name => $values ) {
			$tests[$name . ' with matching reason'] = array_merge( $values, [ $values[2], true ] );
			$tests[$name . ' with non-matching reason'] = array_merge( $values, [ 'Nonexisting reason12345', false ] );
		}
		return $tests;
	}

	/** @dataProvider provideExampleLogEntryData */
	public function testReturnsCorrectData( $logType, $target, $reason, $timestamp ) {
		ConvertibleTimestamp::setFakeTime( $timestamp );
		// Set up by the DB by inserting data.
		/** @var CheckUserLogService $checkUserLogService */
		$checkUserLogService = $this->getServiceContainer()->get( 'CheckUserLogService' );
		$checkUserLogService->addLogEntry(
			$this->getTestSysop()->getUser(),
			$logType,
			new UserIdentityValue( 0, $target ),
			$reason
		);
		DeferredUpdates::doUpdates();
		$result = $this->doCheckUserLogApiRequest()[0]['query']['checkuserlog']['entries'];
		$this->assertCount( 1, $result, 'Should only be one CheckUserLog entry returned.' );
		$this->assertArrayEquals(
			[
				'timestamp' => ConvertibleTimestamp::convert( TS_ISO_8601, $timestamp ),
				'checkuser' => $this->getTestSysop()->getUserIdentity()->getName(),
				'type' => $logType,
				'reason' => $reason,
				'target' => $target,
			],
			$result[0],
			'CheckUserLog entry returned was not correct.'
		);
	}

	public static function provideExampleLogEntryData() {
		return [
			'IP target' => [ 'ipusers', '127.0.0.1', 'testing', '1653047635' ],
			'User target' => [ 'userips', 'Testing', '1234 - [[test]]', '1653042345' ],
		];
	}

	/** @dataProvider provideUserAgentData */
	public function testReturnsUserAgentData( ?string $userAgent, array $expectedUserAgentData ): void {
		/** @var CheckUserLogService $checkUserLogService */
		$checkUserLogService = $this->getServiceContainer()->get( 'CheckUserLogService' );
		$checkUserLogService->addLogEntry(
			$this->getTestSysop()->getUser(),
			'ipusers',
			UserIdentityValue::newAnonymous( '127.0.0.1' ),
			'testing',
			userAgent: $userAgent
		);
		DeferredUpdates::doUpdates();

		$result = $this->doCheckUserLogApiRequest()[0]['query']['checkuserlog']['entries'];
		$this->assertCount( 1, $result, 'Should only be one CheckUserLog entry returned.' );
		$this->assertArrayEquals(
			$expectedUserAgentData,
			array_intersect_key( $result[0], [ 'useragent' => true, 'useragentpurged' => true ] ),
			false,
			true,
			'User agent data in the CheckUserLog entry was not correct.'
		);
	}

	public static function provideUserAgentData(): array {
		return [
			'Check was not filtered by user agent' => [ 'userAgent' => null, 'expectedUserAgentData' => [] ],
			'Check was filtered by user agent' => [
				'userAgent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0',
				'expectedUserAgentData' => [ 'useragent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0' ],
			],
			'User agent has been purged' => [
				'userAgent' => '',
				'expectedUserAgentData' => [ 'useragentpurged' => true ],
			],
		];
	}

	public function testReturnsDataForUserAgentOnlyCheck(): void {
		/** @var CheckUserLogService $checkUserLogService */
		$checkUserLogService = $this->getServiceContainer()->get( 'CheckUserLogService' );
		$checkUserLogService->addLogEntry(
			$this->getTestSysop()->getUser(),
			'useredits',
			null,
			'testing',
			userAgent: 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'
		);
		DeferredUpdates::doUpdates();

		$result = $this->doCheckUserLogApiRequest()[0]['query']['checkuserlog']['entries'];
		$this->assertCount( 1, $result, 'Should only be one CheckUserLog entry returned.' );
		$this->assertSame( '', $result[0]['target'], 'The check should have no target' );
		$this->assertSame( 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0', $result[0]['useragent'] );
	}

	/** @dataProvider provideUserAgentFilter */
	public function testUserAgentFilter( bool $enabled, string $userAgent, array $expectedReasons ): void {
		$this->overrideConfigValue( 'CheckUserUserAgentSearchEnabled', $enabled );

		/** @var CheckUserLogService $checkUserLogService */
		$checkUserLogService = $this->getServiceContainer()->get( 'CheckUserLogService' );
		$logEntries = [
			'No user agent' => null,
			'Purged user agent' => '',
			'Firefox' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0',
		];
		foreach ( $logEntries as $reason => $loggedUserAgent ) {
			$checkUserLogService->addLogEntry(
				$this->getTestSysop()->getUser(),
				'ipusers',
				UserIdentityValue::newAnonymous( '127.0.0.1' ),
				$reason,
				userAgent: $loggedUserAgent
			);
		}
		DeferredUpdates::doUpdates();

		$result = $this->doCheckUserLogApiRequest( [
			'culuseragent' => $userAgent,
		] );

		$this->assertArrayEquals(
			$expectedReasons,
			array_column( $result[0]['query']['checkuserlog']['entries'], 'reason' ),
			false,
			false,
			'Entries returned by the user agent filter were not correct'
		);
		if ( $enabled ) {
			$this->assertArrayNotHasKey( 'warnings', $result[0], 'The useragent parameter should be recognised' );
		} else {
			$this->assertArrayHasKey( 'warnings', $result[0], 'The useragent parameter should be unrecognised' );
		}
	}

	public static function provideUserAgentFilter(): array {
		return [
			'User agent which was used in a check' => [
				'enabled' => true,
				'userAgent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0',
				'expectedReasons' => [ 'Firefox' ],
			],
			'User agent which was never used in a check' => [
				'enabled' => true,
				'userAgent' => 'Mozilla/5.0',
				'expectedReasons' => [],
			],
			'Empty user agent does not filter' => [
				'enabled' => true,
				'userAgent' => '',
				'expectedReasons' => [ 'No user agent', 'Firefox', 'Purged user agent' ],
			],
			'User agent is ignored when user agent search is disabled' => [
				'enabled' => false,
				'userAgent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0',
				'expectedReasons' => [ 'No user agent', 'Firefox', 'Purged user agent' ],
			],
		];
	}

	public function testTargetFilterForUser() {
		$testUser = $this->getTestUser()->getUserIdentity();
		/** @var CheckUserLogService $checkUserLogService */
		$checkUserLogService = $this->getServiceContainer()->get( 'CheckUserLogService' );
		$checkUserLogService->addLogEntry(
			$this->getTestSysop()->getUser(),
			'userips',
			$testUser,
			'test'
		);
		DeferredUpdates::doUpdates();
		$result = $this->doCheckUserLogApiRequest( [
			'cultarget' => $testUser->getName(),
		] )[0]['query']['checkuserlog']['entries'];
		$this->assertCount(
			1,
			$result,
			'A search for the target of the entry added to the cu_log table should have returned 1 check ' .
			'in the API response.'
		);
	}

	/** @dataProvider provideTargetFilter */
	public function testTargetFilterForIP( $target ) {
		/** @var CheckUserLogService $checkUserLogService */
		$checkUserLogService = $this->getServiceContainer()->get( 'CheckUserLogService' );
		$checkUserLogService->addLogEntry(
			$this->getTestSysop()->getUser(),
			'ipusers',
			UserIdentityValue::newAnonymous( $target ),
			'test'
		);
		DeferredUpdates::doUpdates();
		$result = $this->doCheckUserLogApiRequest( [
			'cultarget' => $target,
		] )[0]['query']['checkuserlog']['entries'];
		$this->assertCount(
			1,
			$result,
			'A search for the target of the entry added to the cu_log table should have returned 1 check ' .
			'in the API response.'
		);
	}

	public static function provideTargetFilter() {
		return [
			'IP address' => [ '1.2.3.4' ],
			'IP range' => [ '1.2.3.4/22' ],
		];
	}
}
