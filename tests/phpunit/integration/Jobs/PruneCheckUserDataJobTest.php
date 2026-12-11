<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\Tests\Integration\Jobs;

use MediaWiki\Config\HashConfig;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\CheckUser\Jobs\PruneCheckUserDataJob;
use MediaWiki\Extension\CheckUser\Services\CheckUserCentralIndexManager;
use MediaWiki\Extension\CheckUser\Services\CheckUserDataPurger;
use MediaWiki\Extension\CheckUser\Services\UserAgentClientHintsManager;
use MediaWiki\Extension\CheckUser\Tests\Integration\HookHandler\RecentChangeSaveHandlerTest;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\User\UserIdentityValue;
use MediaWikiIntegrationTestCase;
use Wikimedia\LockManager\ILockManager;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\CheckUser\Jobs\PruneCheckUserDataJob
 * @group CheckUser
 * @group Database
 * @see RecentChangeSaveHandlerTest::testPruneIPDataData for other tests that cover this job
 */
class PruneCheckUserDataJobTest extends MediaWikiIntegrationTestCase {
	public function testRunWhenDatabaseIsReadOnly() {
		$mockDatabase = $this->createMock( IDatabase::class );
		$mockDatabase->expects( $this->once() )
			->method( 'isReadOnly' )
			->willReturn( true );

		$mockConnectionProvider = $this->createMock( IConnectionProvider::class );
		$mockConnectionProvider->method( 'getPrimaryDatabase' )
			->with( 'enwiki' )
			->willReturn( $mockDatabase );

		$mockLockManager = $this->createNoOpMock( ILockManager::class );

		$job = new PruneCheckUserDataJob(
			'unused',
			[ 'domainID' => 'enwiki' ],
			$this->createNoOpMock( CheckUserCentralIndexManager::class ),
			$this->createNoOpMock( CheckUserDataPurger::class ),
			new HashConfig(),
			$mockConnectionProvider,
			$this->createNoOpMock( UserAgentClientHintsManager::class ),
			$mockLockManager,
		);
		$job->run();
	}

	public function testRunWhenUnableToAcquireLock() {
		$mockLockManager = $this->createMock( ILockManager::class );
		$mockLockManager->expects( $this->once() )
			->method( 'scopedLock' )
			->willReturnCallback( function ( $key ) {
				$this->assertSame( 'enwiki:PruneCheckUserData', $key, 'The lock key was not as expected' );
				// Simulate that the lock could not be acquired.
				return null;
			} );
		// Install a mock ConnectionProvider service that returns our mock IDatabase
		$mockConnectionProvider = $this->createMock( IConnectionProvider::class );
		$mockConnectionProvider->method( 'getPrimaryDatabase' )
			->with( 'enwiki' )
			->willReturn( $this->createMock( IDatabase::class ) );
		// Expect that no calls to the CheckUserDataPurger service occur, as the lock could not be acquired.
		// Call the code being tested.
		$job = new PruneCheckUserDataJob(
			'unused',
			[ 'domainID' => 'enwiki' ],
			$this->createNoOpMock( CheckUserCentralIndexManager::class ),
			$this->createNoOpMock( CheckUserDataPurger::class ),
			new HashConfig(),
			$mockConnectionProvider,
			$this->createNoOpMock( UserAgentClientHintsManager::class ),
			$mockLockManager,
		);
		$job->run();
	}

	public function testRunPurgesExpiredUserAgentsFromLogTable(): void {
		$this->overrideConfigValues( [
			'CUDMaxAge' => 30,
			'CheckUserWriteToCentralIndex' => false,
		] );
		$checkUserLogService = $this->getServiceContainer()->get( 'CheckUserLogService' );
		$performer = $this->getTestUser( 'checkuser' )->getUser();
		$checks = [
			[ '20230405060000', 'Expired UA' ],
			[ '20230405060700', 'Recent UA' ],
		];
		foreach ( $checks as [ $timestamp, $userAgent ] ) {
			ConvertibleTimestamp::setFakeTime( $timestamp );
			$checkUserLogService->addLogEntry(
				$performer,
				'ipusers',
				UserIdentityValue::newAnonymous( '127.0.0.1' ),
				'',
				userAgent: $userAgent
			);
		}
		DeferredUpdates::doUpdates();

		ConvertibleTimestamp::setFakeTime( '20230405060708' );
		$this->getServiceContainer()->getJobQueueGroup()->push( new JobSpecification(
			'checkuserPruneCheckUserDataJob',
			[ 'domainID' => $this->getDb()->getDomainID() ]
		) );
		$this->runJobs( [ 'minJobs' => 1 ], [ 'type' => 'checkuserPruneCheckUserDataJob' ] );

		$this->newSelectQueryBuilder()
			->select( [ 'cul_id', 'cul_user_agent' ] )
			->from( 'cu_log' )
			->caller( __METHOD__ )
			->assertResultSet( [ [ 1, '' ], [ 2, 'Recent UA' ] ] );
	}
}
