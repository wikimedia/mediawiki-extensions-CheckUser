<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\Jobs;

use MediaWiki\Extension\CheckUser\Logging\TemporaryAccountLogger;
use MediaWiki\Extension\CheckUser\Logging\TemporaryAccountLoggerFactory;
use MediaWiki\JobQueue\IJobSpecification;
use MediaWiki\JobQueue\Job;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityLookup;

/**
 * Log when a user views the IP addresses of a temporary account or the user views the temporary accounts
 * associated with a given IP or IP range.
 */
class LogTemporaryAccountAccessJob extends Job {
	/**
	 * The type of this job, as registered in wgJobTypeConf.
	 */
	public const TYPE = 'checkuserLogTemporaryAccountAccess';

	/** Accepted values of the 'type' parameter. */
	private const ACCESS_TYPES = [
		TemporaryAccountLogger::ACTION_VIEW_IPS,
		TemporaryAccountLogger::ACTION_VIEW_TEMPORARY_ACCOUNTS_ON_IP,
		TemporaryAccountLogger::ACTION_VIEW_TEMPORARY_ACCOUNTS_ON_IP_GLOBAL,
		TemporaryAccountLogger::ACTION_VIEW_RELATED_TEMPORARY_ACCOUNTS,
	];

	/**
	 * @inheritDoc
	 */
	public function __construct(
		$title,
		array $params,
		private readonly TemporaryAccountLoggerFactory $temporaryAccountLoggerFactory,
		private readonly UserIdentityLookup $userIdentityLookup,
	) {
		parent::__construct( self::TYPE, $params );
	}

	/**
	 * Create a new job specification for logging access to temporary account data.
	 *
	 * @param UserIdentity $performer The user that accessed the data.
	 * @param string|string[] $target Name of the temporary account or IP address that was looked up,
	 * or a list of these names.
	 * @param string $type The type of data access that was performed
	 * (one of the TemporaryAccountLogger::ACTION_VIEW_* constants).
	 *
	 * @return IJobSpecification
	 */
	public static function newSpec(
		UserIdentity $performer,
		string|array $target,
		string $type
	): IJobSpecification {
		return new JobSpecification(
			self::TYPE,
			[
				'performer' => $performer->getName(),
				'target' => $target,
				'timestamp' => (int)wfTimestamp(),
				'type' => $type,
			],
			[],
			null
		);
	}

	/**
	 * @return bool
	 */
	public function run() {
		$performer = $this->userIdentityLookup
			->getUserIdentityByName( $this->params['performer'] );
		$timestamp = $this->params['timestamp'];
		$type = $this->params['type'];

		if ( !$performer ) {
			$this->setLastError( 'Invalid performer' );
			return false;
		}

		if ( !in_array( $type, self::ACCESS_TYPES, true ) ) {
			$this->setLastError( "Invalid type '$type'" );
			return false;
		}

		/** @var TemporaryAccountLogger $logger */
		$logger = $this->temporaryAccountLoggerFactory->getLogger();
		foreach ( (array)$this->params['target'] as $target ) {
			if ( $type === TemporaryAccountLogger::ACTION_VIEW_IPS ) {
				$logger->logViewIPs( $performer, $target, $timestamp );
			} elseif ( $type === TemporaryAccountLogger::ACTION_VIEW_TEMPORARY_ACCOUNTS_ON_IP ) {
				$logger->logViewTemporaryAccountsOnIP( $performer, $target, $timestamp );
			} elseif ( $type === TemporaryAccountLogger::ACTION_VIEW_TEMPORARY_ACCOUNTS_ON_IP_GLOBAL ) {
				$logger->logViewTemporaryAccountsOnIP( $performer, $target, $timestamp, true );
			} elseif ( $type === TemporaryAccountLogger::ACTION_VIEW_RELATED_TEMPORARY_ACCOUNTS ) {
				$logger->logViewRelatedTemporaryAccounts( $performer, $target, $timestamp );
			}
		}

		return true;
	}
}
