<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\Services;

use LogicException;
use MediaWiki\CommentFormatter\CommentFormatter;
use MediaWiki\CommentStore\CommentStore;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Parser\Sanitizer;
use MediaWiki\Profiler\Profiler;
use MediaWiki\Title\Title;
use MediaWiki\User\ActorStore;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityLookup;
use Psr\Log\LoggerInterface;
use Wikimedia\IPUtils;
use Wikimedia\Rdbms\DBError;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\TransactionProfiler;
use Wikimedia\ScopedCallback;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * A service for methods that interact with the cu_log table, either for insertion or
 * reading log entries.
 */
class CheckUserLogService {

	public const CONSTRUCTOR_OPTIONS = [
		'CheckUserLogMaxRangeToShowInLog',
	];

	public function __construct(
		private readonly IConnectionProvider $dbProvider,
		private readonly CommentStore $commentStore,
		private readonly CommentFormatter $commentFormatter,
		private readonly LoggerInterface $logger,
		private readonly ActorStore $actorStore,
		private readonly UserIdentityLookup $userIdentityLookup,
		private readonly ServiceOptions $options,
	) {
		$this->options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	/**
	 * Adds a log entry to the CheckUserLog.
	 *
	 * @param UserIdentity $user
	 * @param string $logType
	 * @param UserIdentity|null $target The user, IP address or IP range that was checked, or null if the
	 *    check had no target and so was only by a User-Agent string. Must be from the local wiki.
	 * @param string $reason
	 * @param string|null $userAgent The User-Agent string the check was filtered by, or null if the
	 *    check was not filtered by a User-Agent string. An empty string indicates a check included a User-Agent
	 *    string that has been later purged, so should never be provided by non-test code.
	 * @param bool $silenceReplicasOnlyExpectations Whether to silence {@link TransactionProfiler} warnings
	 *    about making writes or accessing primary DB connections. Default this is not silenced.
	 */
	public function addLogEntry(
		UserIdentity $user,
		string $logType,
		?UserIdentity $target,
		string $reason,
		?string $userAgent = null,
		bool $silenceReplicasOnlyExpectations = false
	): void {
		if ( $userAgent === null && $target === null ) {
			throw new LogicException( 'Either a target or a User-Agent string must be provided' );
		}

		$target?->assertWiki( UserIdentity::LOCAL );
		$targetName = trim( $target?->getName() ?? '' );

		if ( IPUtils::isIPAddress( $targetName ) ) {
			[ $rangeStart, $rangeEnd ] = IPUtils::parseRange( $targetName );
			$targetHex = $rangeStart;
			if ( $rangeStart == $rangeEnd ) {
				$rangeStart = '';
				$rangeEnd = '';
			}
		} else {
			$targetHex = '';
			$rangeStart = '';
			$rangeEnd = '';
		}

		$timestamp = ConvertibleTimestamp::now();

		$transactionProfilerScope = null;
		if ( $silenceReplicasOnlyExpectations ) {
			$transactionProfilerScope = Profiler::instance()->getTransactionProfiler()->silenceForScope(
				TransactionProfiler::EXPECTATION_REPLICAS_ONLY
			);
		}
		$dbw = $this->dbProvider->getPrimaryDatabase();

		$data = [
			'cul_actor' => $this->actorStore->acquireActorId( $user, $dbw ),
			'cul_type' => $logType,
			'cul_target_id' => $target?->getId() ?? 0,
			'cul_target_text' => $targetName,
			'cul_target_hex' => $targetHex,
			'cul_range_start' => $rangeStart,
			'cul_range_end' => $rangeEnd,
			'cul_user_agent' => $userAgent,
		];

		$plaintextReason = $this->getPlaintextReason( $reason );

		ScopedCallback::consume( $transactionProfilerScope );

		$fname = __METHOD__;
		$commentStore = $this->commentStore;
		$logger = $this->logger;

		DeferredUpdates::addCallableUpdate(
			static function () use (
				$data,
				$timestamp,
				$reason,
				$plaintextReason,
				$fname,
				$dbw,
				$commentStore,
				$logger,
				$silenceReplicasOnlyExpectations
			) {
				try {
					$transactionProfilerScope = null;
					if ( $silenceReplicasOnlyExpectations ) {
						$transactionProfilerScope = Profiler::instance()->getTransactionProfiler()->silenceForScope(
							TransactionProfiler::EXPECTATION_REPLICAS_ONLY
						);
					}
					$data += $commentStore->insert( $dbw, 'cul_reason', $reason );
					$data += $commentStore->insert( $dbw, 'cul_reason_plaintext', $plaintextReason );
					$dbw->newInsertQueryBuilder()
						->insertInto( 'cu_log' )
						->row(
							[
								'cul_timestamp' => $dbw->timestamp( $timestamp ),
							] + $data
						)
						->caller( $fname )
						->execute();
					ScopedCallback::consume( $transactionProfilerScope );
				} catch ( DBError $e ) {
					$logger->critical(
						'CheckUserLog entry was not recorded. This means checks can occur without being auditable. ' .
						'Immediate fix required.'
					);
					throw $e;
				}
			}
		);
	}

	/**
	 * Returns whether the performer has a log entry of the given type for the given target which
	 * was created after the given timestamp. Used to debounce log entries.
	 *
	 * @param UserIdentity $performer
	 * @param string $logType
	 * @param string $target
	 * @param int $timestamp UNIX timestamp
	 * @return bool
	 */
	public function hasLogEntrySince(
		UserIdentity $performer,
		string $logType,
		string $target,
		int $timestamp
	): bool {
		// Read from the primary DB to find entries inserted earlier in the same request
		$dbw = $this->dbProvider->getPrimaryDatabase();
		$actorId = $this->actorStore->findActorId( $performer, $dbw );
		if ( !$actorId ) {
			return false;
		}

		return (bool)$dbw->newSelectQueryBuilder()
			->select( '1' )
			->from( 'cu_log' )
			->where( [
				'cul_actor' => $actorId,
				'cul_type' => $logType,
				'cul_target_text' => trim( $target ),
				$dbw->expr( 'cul_timestamp', '>', $dbw->timestamp( $timestamp ) ),
			] )
			->caller( __METHOD__ )
			->fetchField();
	}

	/**
	 * Get the plaintext reason
	 *
	 * @param string $reason
	 * @return string
	 */
	public function getPlaintextReason( $reason ) {
		return Sanitizer::stripAllTags(
			$this->commentFormatter->formatBlock(
				$reason,
				Title::newFromText( 'Special:CheckUserLog' ),
				false,
				false,
				false
			)
		);
	}

	/**
	 * Get DB search conditions for the cu_log table according to the target given.
	 *
	 * @param string $target the username, IP address or range of the target.
	 * @return array|null array if valid target, null if invalid target given
	 */
	public function getTargetSearchConds( string $target ): ?array {
		$result = $this->verifyTarget( $target );
		if ( is_array( $result ) ) {
			$dbr = $this->dbProvider->getReplicaDatabase();

			$targetHexSearchExpr = match ( count( $result ) ) {
				1 => $dbr->expr( 'cul_target_hex', '=', $result[0] ),
				2 => $dbr->expr( 'cul_target_hex', '>=', $result[0] )
					->and( 'cul_target_hex', '<=', $result[1] ),
				default => throw new LogicException(
					"Array returned from ::verifyTarget had the wrong number of items."
				),
			};

			$rangeSearchExpr = match ( count( $result ) ) {
				1 => $dbr->expr( 'cul_range_end', '>=', $result[0] )
					->and( 'cul_range_start', '<=', $result[0] ),
				2 => $dbr->expr( 'cul_range_end', '>=', $result[0] )
					->and( 'cul_range_start', '<=', $result[1] ),
			};

			// Exclude ranges above those defined as the max in
			// $wgCheckUserLogMaxRangeToShowInLog, unless the target is a range
			// above that defined maximum
			$maxRangeToShowInResultsConfig = $this->options->get( 'CheckUserLogMaxRangeToShowInLog' );
			if ( $maxRangeToShowInResultsConfig !== false ) {
				if ( IPUtils::isIPv6( $target ) ) {
					$maxRangeToShowInResults = $maxRangeToShowInResultsConfig['IPv6'];
				} else {
					$maxRangeToShowInResults = $maxRangeToShowInResultsConfig['IPv4'];
				}

				$ipParts = explode( '/', IPUtils::sanitizeIP( $target ) );
				if ( count( $ipParts ) === 1 || $ipParts[1] >= $maxRangeToShowInResults ) {
					[ $minRangeStart, $maxRangeEnd ] = IPUtils::parseRange(
						$ipParts[0] . '/' . $maxRangeToShowInResults
					);

					if ( $minRangeStart !== false ) {
						$rangeSearchExpr = $rangeSearchExpr
							->and( 'cul_range_start', '>=', $minRangeStart );
					}

					if ( $maxRangeEnd !== false ) {
						$rangeSearchExpr = $rangeSearchExpr
							->and( 'cul_range_end', '<=', $maxRangeEnd );
					}
				}
			}

			return [
				$dbr->orExpr( [ $targetHexSearchExpr, $rangeSearchExpr ] ),
			];
		} elseif ( is_int( $result ) ) {
			return [
				'cul_target_id' => $result,
			];
		}
		return null;
	}

	/**
	 * Verify if the target is a valid IP, IP range or user.
	 *
	 * @param string $target
	 * @return false|int|array If the target is a user, then the user's ID is returned.
	 *   If the target is valid IP address, then the IP address
	 *   in hexadecimal is returned as a one item array.
	 *   If the target is a valid IP address range, then the
	 *   start and end of the range in hexadecimal is returned
	 *   as an array.
	 *   Returns false for an invalid target.
	 */
	public function verifyTarget( string $target ) {
		[ $start, $end ] = IPUtils::parseRange( $target );

		if ( $start !== false ) {
			if ( $start === $end ) {
				return [ $start ];
			}

			return [ $start, $end ];
		}

		$user = $this->userIdentityLookup->getUserIdentityByName( $target );
		if ( $user && $user->getId() ) {
			return $user->getId();
		}

		return false;
	}
}
