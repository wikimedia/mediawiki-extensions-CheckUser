<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\Tests\Integration\Services;

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\CheckUser\Services\CheckUserDataPurger;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group CheckUser
 * @group Database
 * @covers \MediaWiki\Extension\CheckUser\Services\CheckUserDataPurger
 */
class CheckUserDataPurgerTest extends MediaWikiIntegrationTestCase {

	/** @dataProvider providePurgeUserAgentsFromLogTable */
	public function testPurgeUserAgentsFromLogTable(
		array $rows,
		int $totalRowsToPurge,
		array $expectedUserAgents,
		int $expectedReturnValue
	): void {
		$checkUserLogService = $this->getServiceContainer()->get( 'CheckUserLogService' );
		$performer = $this->getTestUser( 'checkuser' )->getUser();
		foreach ( $rows as $row ) {
			ConvertibleTimestamp::setFakeTime( $row['timestamp'] );
			$checkUserLogService->addLogEntry(
				$performer,
				'ipusers',
				UserIdentityValue::newAnonymous( '127.0.0.1' ),
				'',
				userAgent: $row['userAgent']
			);
		}
		DeferredUpdates::doUpdates();

		$dbw = $this->getDb();
		/** @var CheckUserDataPurger $checkUserDataPurger */
		$checkUserDataPurger = $this->getServiceContainer()->get( 'CheckUserDataPurger' );
		$actualReturnValue = $checkUserDataPurger->purgeUserAgentsFromLogTable(
			$dbw,
			$dbw->timestamp( '20230405060638' ),
			__METHOD__,
			$totalRowsToPurge
		);

		$this->assertSame( $expectedReturnValue, $actualReturnValue, 'The number of purged rows is not as expected' );
		$this->newSelectQueryBuilder()
			->select( 'cul_user_agent' )
			->from( 'cu_log' )
			->caller( __METHOD__ )
			->assertFieldValues(
				$expectedUserAgents,
				'The cul_user_agent values after the purge are not as expected'
			);
	}

	public static function providePurgeUserAgentsFromLogTable(): array {
		return [
			'Expired User-Agent string is purged' => [
				'rows' => [ [ 'timestamp' => '20230405060000', 'userAgent' => 'Test UA' ] ],
				'totalRowsToPurge' => 500,
				'expectedUserAgents' => [ '' ],
				'expectedReturnValue' => 1,
			],
			'User-Agent string newer than the cutoff is kept' => [
				'rows' => [ [ 'timestamp' => '20230405060700', 'userAgent' => 'Test UA' ] ],
				'totalRowsToPurge' => 500,
				'expectedUserAgents' => [ 'Test UA' ],
				'expectedReturnValue' => 0,
			],
			'Expired check without a User-Agent string is unchanged' => [
				'rows' => [ [ 'timestamp' => '20230405060000', 'userAgent' => null ] ],
				'totalRowsToPurge' => 500,
				'expectedUserAgents' => [ null ],
				'expectedReturnValue' => 0,
			],
			'Already purged User-Agent string is not counted' => [
				'rows' => [ [ 'timestamp' => '20230405060000', 'userAgent' => '' ] ],
				'totalRowsToPurge' => 500,
				'expectedUserAgents' => [ '' ],
				'expectedReturnValue' => 0,
			],
			'Purge is limited to the given number of rows' => [
				'rows' => [
					[ 'timestamp' => '20230405060000', 'userAgent' => 'Test UA' ],
					[ 'timestamp' => '20230405060001', 'userAgent' => 'Test UA' ],
					[ 'timestamp' => '20230405060002', 'userAgent' => 'Test UA' ],
				],
				'totalRowsToPurge' => 2,
				'expectedUserAgents' => [ '', '', 'Test UA' ],
				'expectedReturnValue' => 2,
			],
		];
	}
}
