<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\CheckUser\Pagers;

use MediaWiki\CommentFormatter\CommentFormatter;
use MediaWiki\CommentStore\CommentStore;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\CheckUser\Services\CheckUserLogService;
use MediaWiki\Html\Html;
use MediaWiki\Linker\Linker;
use MediaWiki\Page\LinkBatchFactory;
use MediaWiki\Pager\RangeChronologicalPager;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\ActorStore;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentityValue;
use stdClass;
use Wikimedia\IPUtils;
use Wikimedia\Rdbms\IResultWrapper;
use Wikimedia\Timestamp\TimestampFormat as TS;

class CheckUserLogPager extends RangeChronologicalPager {

	/**
	 * @param IContextSource $context
	 * @param array $opts A array of keys that can include 'target', 'initiator', 'reason', 'useragent', 'start',
	 * 		'end', 'year' and 'month'. Target should be a user, IP address or IP range. Initiator should be a user.
	 * 		Start and end should be timestamps. Year and month are converted to end but ignored if end is
	 * 		provided.
	 * @param LinkBatchFactory $linkBatchFactory
	 * @param CommentStore $commentStore
	 * @param CommentFormatter $commentFormatter
	 * @param CheckUserLogService $checkUserLogService
	 * @param UserFactory $userFactory
	 * @param ActorStore $actorStore
	 */
	public function __construct(
		IContextSource $context,
		private readonly array $opts,
		private readonly LinkBatchFactory $linkBatchFactory,
		private readonly CommentStore $commentStore,
		private readonly CommentFormatter $commentFormatter,
		private readonly CheckUserLogService $checkUserLogService,
		private readonly UserFactory $userFactory,
		private readonly ActorStore $actorStore,
	) {
		parent::__construct( $context );

		// Date filtering: use timestamp if available - From SpecialContributions.php
		$startTimestamp = '';
		$endTimestamp = '';
		if ( isset( $opts['start'] ) && $opts['start'] ) {
			$startTimestamp = $opts['start'] . ' 00:00:00';
		}
		if ( isset( $opts['end'] ) && $opts['end'] ) {
			$endTimestamp = $opts['end'] . ' 23:59:59';
		}
		$this->getDateRangeCond( $startTimestamp, $endTimestamp );

		// T373858: Limit the number of results to 500 (the maximum shown limit) due to the page being slow to load.
		// TODO: Remove this once improvements to the page loading speed have been made.
		$this->mLimit = min( 500, $this->mLimit );
	}

	/**
	 * If appropriate, generate a link that wraps around the provided date, time, or
	 * date and time. The date and time is escaped by this function.
	 *
	 * @param string $dateAndTime The string representation of the date, time or date and time.
	 * @param array|\stdClass $row The current row being formatted in formatRow().
	 * @return string|null The date and time wrapped in a link if appropriate.
	 */
	protected function generateTimestampLink( string $dateAndTime, $row ) {
		$highlight = $this->getRequest()->getVal( 'highlight' );
		// Add appropriate classes to the date and time.
		$dateAndTimeClasses = [];
		if (
			$highlight === strval( $row->cul_timestamp )
		) {
			$dateAndTimeClasses[] = 'mw-checkuser-log-highlight-entry';
		}
		// If the CU log search has a specified target, initiator or User-Agent string
		// then provide a link to this log entry without the current filtering
		// for these values.
		if (
			$this->opts['target'] ||
			$this->opts['initiator'] ||
			$this->opts['useragent'] !== ''
		) {
			return $this->getLinkRenderer()->makeLink(
				SpecialPage::getTitleFor( 'CheckUserLog' ),
				$dateAndTime,
				[
					'class' => $dateAndTimeClasses,
				],
				[
					// offset is used by IndexPager, it does not know this is a timestamp,
					// so provide in database format to make it working as string there.
					'offset' => $this->getDatabase()->timestamp(
						(int)wfTimestamp( TS_UNIX, $row->cul_timestamp ) + 3600
					),
					'highlight' => $row->cul_timestamp,
				]
			);
		} elseif ( $dateAndTimeClasses ) {
			return Html::element(
				'span',
				[ 'class' => $dateAndTimeClasses ],
				$dateAndTime
			);
		} else {
			return htmlspecialchars( $dateAndTime );
		}
	}

	/**
	 * @inheritDoc
	 */
	public function formatRow( $row ) {
		if ( $row->actor_user ) {
			$performerHidden = $this->userFactory->newFromUserIdentity(
				UserIdentityValue::newRegistered( (int)$row->actor_user, $row->actor_name )
			)->isHidden();
		} else {
			$performerHidden = $this->userFactory->newFromActorId( $row->actor_id )->isHidden();
		}
		if ( $performerHidden && !$this->getAuthority()->isAllowed( 'hideuser' ) ) {
			// Performer of the check is hidden and the logged in user does not have
			//  right to see hidden users.
			$user = Html::element(
				'span',
				[ 'class' => 'history-deleted' ],
				$this->msg( 'rev-deleted-user' )->text()
			);

			// userName is used for GENDER, force it to the default gender
			$userName = '<HIDDEN>';
		} else {
			$user = Linker::userLink( $row->actor_user, $row->actor_name );
			if ( $performerHidden ) {
				// Performer is hidden, but current user has rights to see it.
				// Mark the username has hidden by wrapping it in a history-deleted span.
				$user = Html::rawElement(
					'span',
					[ 'class' => 'history-deleted' ],
					$user
				);
			}
			// Only show checks made at a similar time to this check
			$checkTime = (int)wfTimestamp( TS::UNIX, $row->cul_timestamp );
			$user .= $this->msg( 'word-separator' )->escaped()
				. Html::rawElement(
					'span',
					[ 'class' => 'mw-usertoollinks' ],
					$this->msg( 'parentheses' )->rawParams( $this->getLinkRenderer()->makeLink(
						SpecialPage::getTitleFor( 'CheckUserLog' ),
						$this->msg( 'checkuser-log-checks-by' )->text(),
						[],
						[
							'cuInitiator' => $row->actor_name,
							'start' => gmdate( 'Y-m-d', $checkTime - 86400 ),
							'end' => gmdate( 'Y-m-d', $checkTime + 86400 ),
							'highlight' => $row->cul_timestamp,
						]
					) )->escaped()
				);

			// Plain user name for GENDER
			$userName = $row->actor_name;
		}

		$isUserAgentOnlyCheck = $row->cul_target_text === '' && $row->cul_user_agent !== null;
		if ( $isUserAgentOnlyCheck ) {
			$target = Html::element( 'span', [ 'dir' => 'ltr' ], $row->cul_user_agent );
			$targetName = '';
		} else {
			[ $target, $targetName ] = $this->getTargetHtmlAndName( $row );
		}

		$lang = $this->getLanguage();
		$contextUser = $this->getUser();
		// The following messages are generated here:
		// * checkuser-log-entry-userips
		// * checkuser-log-entry-ipactions
		// * checkuser-log-entry-ipusers
		// * checkuser-log-entry-ipactions-xff
		// * checkuser-log-entry-ipusers-xff
		// * checkuser-log-entry-useractions
		// * checkuser-log-entry-investigate
		// * checkuser-log-entry-af-view-protected-var-value
		// * checkuser-log-entry-useragent-only-userips
		// * checkuser-log-entry-useragent-only-useractions
		// * checkuser-log-entry-useragent-only-ipusers
		// * checkuser-log-entry-useragent-only-purged-userips
		// * checkuser-log-entry-useragent-only-purged-useractions
		// * checkuser-log-entry-useragent-only-purged-ipusers
		$logType = match ( $row->cul_type ) {
			'ipedits' => 'ipactions',
			'ipedits-xff' => 'ipactions-xff',
			'useredits' => 'useractions',
			default => $row->cul_type,
		};
		if ( !$isUserAgentOnlyCheck ) {
			$messageKey = 'checkuser-log-entry-' . $logType;
		} else {
			$messageKey = 'checkuser-log-entry-useragent-only-';
			if ( $row->cul_user_agent === '' ) {
				$messageKey .= 'purged-';
			}
			$messageKey .= $logType;
		}

		$rowContent = $this->msg( $messageKey )
			->rawParams(
				$user,
				$target,
				$this->generateTimestampLink(
					$lang->userTimeAndDate(
						wfTimestamp( TS_MW, $row->cul_timestamp ),
						$contextUser
					),
					$row
				),
				$this->generateTimestampLink(
					$lang->userDate( wfTimestamp( TS_MW, $row->cul_timestamp ), $contextUser ),
					$row
				),
				$this->generateTimestampLink(
					$lang->userTime( wfTimestamp( TS_MW, $row->cul_timestamp ), $contextUser ),
					$row
				)
			)
			->params( wfEscapeWikiText( $userName ), wfEscapeWikiText( $targetName ) )
			->parse();
		if ( !$isUserAgentOnlyCheck ) {
			$rowContent .= $this->getUserAgentDescription( $row->cul_user_agent );
		}
		$rowContent .= $this->commentFormatter->formatBlock(
			$this->commentStore->getComment( 'cul_reason', $row )->text
		);

		$attribs = [
			'data-mw-culogid' => $row->cul_id,
		];
		return Html::rawElement( 'li', $attribs, $rowContent ) . "\n";
	}

	/**
	 * Returns the HTML for the target of the check in the given cu_log row, along with
	 * the plain target name for use with GENDER.
	 *
	 * @return string[] The HTML and the plain target name
	 */
	private function getTargetHtmlAndName( stdClass $row ): array {
		$targetHidden = $this->userFactory->newFromUserIdentity(
			new UserIdentityValue( (int)$row->cul_target_id, $row->cul_target_text )
		)->isHidden();
		if ( $targetHidden && !$this->getAuthority()->isAllowed( 'hideuser' ) ) {
			// Target of the check is hidden and the logged in user does not have
			//  right to see hidden users.
			$target = Html::element(
				'span',
				[ 'class' => 'history-deleted' ],
				$this->msg( 'rev-deleted-user' )->text()
			);

			// targetName is used for GENDER, force it to the default gender
			$targetName = '<HIDDEN>';
		} else {
			$target = Linker::userLink( $row->cul_target_id, $row->cul_target_text );
			if ( $targetHidden ) {
				// Target is hidden, but current user has rights to see it.
				// Mark the username has hidden by wrapping it in a history-deleted span.
				$target = Html::rawElement(
					'span',
					[ 'class' => 'history-deleted' ],
					$target
				);
			}
			$target .= Linker::userToolLinks( $row->cul_target_id, trim( $row->cul_target_text ) );

			// Plain target name for GENDER
			$targetName = $row->cul_target_text;
		}

		return [ $target, $targetName ];
	}

	/**
	 * Returns HTML describing the User-Agent string that the check was filtered by for a given value
	 * of the cul_user_agent column, which should be appended after the target of the check
	 */
	private function getUserAgentDescription( ?string $userAgent ): string {
		if ( $userAgent === null ) {
			return '';
		}

		if ( $userAgent === '' ) {
			$message = $this->msg( 'checkuser-log-entry-useragent-purged' );
		} else {
			$message = $this->msg( 'checkuser-log-entry-useragent' )
				->rawParams( Html::element( 'span', [ 'dir' => 'ltr' ], $userAgent ) );
		}

		return $this->msg( 'word-separator' )->escaped() . Html::rawElement(
			'span',
			[ 'class' => 'mw-checkuser-log-entry-useragent' ],
			$message->parse()
		);
	}

	/**
	 * @return string
	 */
	public function getStartBody() {
		if ( $this->getNumRows() ) {
			return '<ul>';
		}

		return '';
	}

	/**
	 * @return string
	 */
	public function getEndBody() {
		if ( $this->getNumRows() ) {
			return '</ul>';
		}

		return '';
	}

	/**
	 * @return string
	 */
	public function getEmptyBody() {
		return '<p>' . $this->msg( 'checkuser-empty' )->escaped() . '</p>';
	}

	/** @inheritDoc */
	public function getQueryInfo() {
		$queryInfo = [
			'tables' => [ 'cu_log', 'cu_log_actor' => 'actor' ],
			'fields' => $this->selectFields(),
			'conds' => [],
			'join_conds' => [ 'cu_log_actor' => [ 'JOIN', [ 'actor_id = cul_actor' ] ] ],
			'options' => [],
		];

		$reasonCommentQuery = $this->commentStore->getJoin( 'cul_reason' );
		$queryInfo['tables'] += $reasonCommentQuery['tables'];
		$queryInfo['fields'] += $reasonCommentQuery['fields'];
		$queryInfo['join_conds'] += $reasonCommentQuery['joins'];

		if ( $this->opts['target'] !== '' ) {
			$queryInfo['conds'] = array_merge(
				$queryInfo['conds'],
				$this->checkUserLogService->getTargetSearchConds( $this->opts['target'] ) ?? []
			);
			if ( IPUtils::isIPAddress( $this->opts['target'] ) ) {
				// Use the cul_target_hex index on the query if the target is an IP
				// otherwise the query could take a long time (T342639)
				$queryInfo['options']['USE INDEX'] = [ 'cu_log' => 'cul_target_hex' ];
			}
		}

		if ( $this->opts['initiator'] !== '' ) {
			$queryInfo['conds'] = array_merge(
				$queryInfo['conds'],
				$this->getPerformerSearchConds( $this->opts['initiator'] ) ?? []
			);
		}

		if ( $this->opts['useragent'] !== '' ) {
			$queryInfo['conds']['cul_user_agent'] = $this->opts['useragent'];
		}

		if ( $this->opts['reason'] !== '' ) {
			$reasonSearchQuery = $this->getQueryInfoForReasonSearch( $this->opts['reason'] );
			$queryInfo['tables'] += $reasonSearchQuery['tables'];
			$queryInfo['fields'] += $reasonSearchQuery['fields'];
			$queryInfo['conds'] = array_merge( $queryInfo['conds'], $reasonSearchQuery['conds'] );
			$queryInfo['join_conds'] += $reasonSearchQuery['join_conds'];
		}

		return $queryInfo;
	}

	/**
	 * @inheritDoc
	 */
	public function getIndexField() {
		return [ [ 'cul_timestamp', 'cul_id' ] ];
	}

	/**
	 * Gets the fields for a select on the cu_log table.
	 *
	 * @return string[]
	 */
	public function selectFields(): array {
		return [
			'cul_id', 'cul_timestamp', 'cul_type', 'cul_target_id',
			'cul_target_text', 'cul_user_agent', 'actor_name', 'actor_user', 'actor_id',
		];
	}

	/**
	 * Do a batch query for links' existence and add it to LinkCache
	 *
	 * @param IResultWrapper $result
	 */
	protected function preprocessResults( $result ) {
		if ( $this->getNumRows() === 0 ) {
			return;
		}

		$lb = $this->linkBatchFactory->newLinkBatch();
		$lb->setCaller( __METHOD__ );
		foreach ( $result as $row ) {
			// Performer
			$lb->add( NS_USER, $row->actor_name );

			if ( ( $row->cul_type == 'userips' || $row->cul_type == 'useredits' ) && $row->cul_target_text !== '' ) {
				$targetUser = new UserIdentityValue( (int)$row->cul_target_id, $row->cul_target_text );
				$lb->addUser( $targetUser );
			}
		}
		$lb->execute();
		$result->seek( 0 );
	}

	/**
	 * Get DB search conditions for the initiator
	 *
	 * @param string $initiator the username of the initiator.
	 * @return array|null array if valid target, null if invalid
	 */
	private function getPerformerSearchConds( string $initiator ): ?array {
		$initiatorId = $this->actorStore->findActorIdByName( $initiator, $this->mDb ) ?? false;
		if ( $initiatorId !== false ) {
			return [ 'cul_actor' => $initiatorId ];
		}
		return null;
	}

	/**
	 * Get the query info for a reason search
	 *
	 * @param string $reason The reason to search for
	 * @return string[][] With three keys to arrays for tables, fields and joins.
	 */
	public function getQueryInfoForReasonSearch( string $reason ): array {
		$queryInfo = [ 'tables' => [], 'fields' => [], 'conds' => [], 'join_conds' => [] ];
		$plaintextReason = $this->checkUserLogService->getPlaintextReason( $reason );

		if ( $plaintextReason == '' ) {
			return $queryInfo;
		}

		$plaintextReasonCommentQuery = $this->commentStore->getJoin( 'cul_reason_plaintext' );
		$queryInfo['tables'] += $plaintextReasonCommentQuery['tables'];
		$queryInfo['fields'] += $plaintextReasonCommentQuery['fields'];
		$queryInfo['join_conds'] += $plaintextReasonCommentQuery['joins'];

		$queryInfo['conds'] = [ 'comment_cul_reason_plaintext.comment_text' => $plaintextReason ];

		return $queryInfo;
	}
}
