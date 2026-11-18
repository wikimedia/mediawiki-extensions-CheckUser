<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\Tests\Integration\IPContributions;

use MediaWiki\Extension\CheckUser\Jobs\LogTemporaryAccountAccessJob;
use MediaWiki\Extension\CheckUser\Logging\TemporaryAccountLogger;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\CheckUser\Jobs\LogTemporaryAccountAccessJob
 * @group CheckUser
 * @group Database
 */
class LogTemporaryAccountAccessJobTest extends MediaWikiIntegrationTestCase {
	public function testRunOnInvalidPerformer() {
		$services = $this->getServiceContainer();
		$job = new LogTemporaryAccountAccessJob(
			'unused',
			[
				'performer' => 'Template:InvalidUser#test',
				'target' => 'test', 'timestamp' => 0, 'type' => 'view-ips',
			],
			$services->getService( 'CheckUserTemporaryAccountLoggerFactory' ),
			$services->getUserIdentityLookup()
		);
		$this->assertFalse( $job->run() );
		$this->assertSame( 'Invalid performer', $job->getLastError() );
	}

	/** @dataProvider provideRunOnInvalidType */
	public function testRunOnInvalidType( string|array $target ): void {
		$services = $this->getServiceContainer();
		$job = new LogTemporaryAccountAccessJob(
			'unused',
			[
				'performer' => $this->getTestUser()->getUserIdentity()->getName(),
				'type' => 'invalidtype', 'target' => $target, 'timestamp' => 0,
			],
			$services->getService( 'CheckUserTemporaryAccountLoggerFactory' ),
			$services->getUserIdentityLookup()
		);
		$this->assertFalse( $job->run() );
		$this->assertSame( "Invalid type 'invalidtype'", $job->getLastError() );
	}

	public static function provideRunOnInvalidType(): array {
		return [
			'single target' => [ 'target' => 'test' ],
			'empty target list' => [ 'target' => [] ],
		];
	}

	public function testRunLogsOneEntryPerTarget(): void {
		$performer = $this->getTestUser()->getUser();
		$services = $this->getServiceContainer();
		$job = new LogTemporaryAccountAccessJob(
			'unused',
			[
				'performer' => $performer->getName(),
				'target' => [ '~2026-1', '~2026-2' ],
				'timestamp' => 1767225600,
				'type' => TemporaryAccountLogger::ACTION_VIEW_IPS,
			],
			$services->getService( 'CheckUserTemporaryAccountLoggerFactory' ),
			$services->getUserIdentityLookup()
		);
		$this->assertTrue( $job->run(), 'The job runs without an error for a list of targets' );
		$this->assertSame(
			[ '~2026-1', '~2026-2' ],
			$this->newSelectQueryBuilder()
				->select( 'log_title' )
				->from( 'logging' )
				->where( [
					'log_type' => TemporaryAccountLogger::LOG_TYPE,
					'log_action' => TemporaryAccountLogger::ACTION_VIEW_IPS,
					'log_actor' => $performer->getActorId(),
					'log_namespace' => NS_USER,
				] )
				->orderBy( 'log_id' )
				->caller( __METHOD__ )
				->fetchFieldValues(),
			'One log entry for each target, in order'
		);
	}
}
