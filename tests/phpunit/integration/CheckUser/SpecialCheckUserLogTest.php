<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\Tests\Integration\CheckUser;

use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Exception\UserBlockedError;
use MediaWiki\Extension\CheckUser\CheckUser\SpecialCheckUserLog;
use MediaWiki\Extension\CheckUser\Services\CheckUserLogService;
use MediaWiki\Extension\CheckUser\Tests\Integration\SuggestedInvestigations\SuggestedInvestigationsTestTrait;
use MediaWiki\Html\Html;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Tests\Specials\SpecialPageTestBase;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use TestUser;
use Wikimedia\Parsoid\Core\DOMCompat;
use Wikimedia\Parsoid\Ext\DOMUtils;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Test class for SpecialCheckUserLog class and the CheckUserLogPager.
 *
 * @group CheckUser
 * @group Database
 *
 * @covers \MediaWiki\Extension\CheckUser\CheckUser\SpecialCheckUserLog
 * @covers \MediaWiki\Extension\CheckUser\CheckUser\Pagers\CheckUserLogPager
 */
class SpecialCheckUserLogTest extends SpecialPageTestBase {

	use SuggestedInvestigationsTestTrait;

	private static UserIdentity $testCheckUser;
	private static UserIdentity $blockedCheckUser;
	private static UserIdentity $firstTestUser;
	private static UserIdentity $secondTestUser;
	private static UserIdentity $testSuppressor;
	private static UserIdentity $testCheckUserWithHideUser;
	private static UserIdentity $hiddenUser;

	protected function newSpecialPage(): SpecialCheckUserLog {
		/** @var SpecialCheckUserLog */
		return $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'CheckUserLog' );
	}

	/**
	 * @dataProvider provideRequiredGroupAccess
	 */
	public function testRequiredRightsByGroup( $groups, $allowed ) {
		$checkUserLog = $this->newSpecialPage();
		$requiredRight = $checkUserLog->getRestriction();
		if ( !is_array( $groups ) ) {
			$groups = [ $groups ];
		}
		$rightsGivenInGroups = $this->getServiceContainer()->getGroupPermissionsLookup()
			->getGroupPermissions( $groups );
		if ( $allowed ) {
			$this->assertContains(
				$requiredRight,
				$rightsGivenInGroups,
				'Groups/rights given to the test user should allow it to access the CheckUserLog.'
			);
		} else {
			$this->assertNotContains(
				$requiredRight,
				$rightsGivenInGroups,
				'Groups/rights given to the test user should not include access to the CheckUserLog.'
			);
		}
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
		if ( ( is_array( $groups ) && isset( $groups['checkuser-log'] ) ) || $groups === "checkuser-log" ) {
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

	public function testLoadSpecialPageWhenMissingRequiredRight() {
		$this->expectException( PermissionsError::class );
		$this->executeSpecialPage();
	}

	/**
	 * Gets a test user with the checkuser group and also assigns that user as the user for the main context.
	 *
	 * @param bool $canSeeHiddenUsers Whether the user should also have the hideuser right
	 * @return User
	 */
	private function getTestCheckUser( bool $canSeeHiddenUsers = false ): User {
		$testCheckUser = $this->getServiceContainer()->getUserFactory()->newFromUserIdentity(
			$canSeeHiddenUsers ? self::$testCheckUserWithHideUser : self::$testCheckUser
		);
		RequestContext::getMain()->setUser( $testCheckUser );
		return $testCheckUser;
	}

	public function testLoadSpecialPageWhileBlocked() {
		$this->expectException( UserBlockedError::class );
		$testCheckUser = $this->getServiceContainer()->getUserFactory()->newFromUserIdentity( self::$blockedCheckUser );
		RequestContext::getMain()->setUser( $testCheckUser );
		// Execute the special page which should throw a UserBlockedError.
		$this->executeSpecialPage( '', new FauxRequest(), null, $testCheckUser );
	}

	public function testLoadSpecialPageWithNoFilters() {
		// Execute the special page. We need the full HTML to verify the subtitle links.
		[ $html ] = $this->executeSpecialPage( '', new FauxRequest(), null, $this->getTestCheckUser(), true );
		// Verify that the HTML includes the form fields needed to filter logs.
		$this->assertStringContainsString( '(checkuser-log-search-target', $html );
		$this->assertStringContainsString( '(checkuser-log-search-initiator', $html );
		$this->assertStringContainsString( '(checkuser-log-search-reason', $html );
		$this->assertStringContainsString( '(date-range-from', $html );
		$this->assertStringContainsString( '(date-range-to', $html );
		// Verify that all checks are shown if no filters are applied
		$this->assertStringContainsString( '(checkuser-log-entry-userips', $html );
		$this->assertStringContainsString( '(checkuser-log-entry-ipusers', $html );
		$this->assertStringContainsString( '(checkuser-log-entry-useractions', $html );
		$this->assertStringContainsString( '(checkuser-log-entry-ipactions', $html );
		$this->assertStringContainsString( '(checkuser-log-entry-ipactions-xff', $html );
		// Verify that all the check reasons are shown
		foreach ( range( 0, 6 ) as $i ) {
			$this->assertStringContainsString( "Check $i", $html );
		}
		// Verify that the subtitle links were correctly generated
		$doc = DOMUtils::parseHTML( $html );
		$checkUserLink = $this->assertSelectorMatchesOneElementInNode(
			$doc,
			'.mw-checkuser-links-no-parentheses a[title="Special:CheckUser"]'
		);
		$this->assertSame(
			'(checkuser)',
			$checkUserLink->textContent,
			'Subtitle link to Special:CheckUser has the wrong label'
		);
		$investigateLink = $this->assertSelectorMatchesOneElementInNode(
			$doc,
			'.mw-checkuser-links-no-parentheses a[title="Special:Investigate"]'
		);
		$this->assertSame(
			'(checkuser-investigate)',
			$investigateLink->textContent,
			'Subtitle link to Special:Investigate has the wrong label'
		);
		$this->assertStringNotContainsString( '(checkuser-check-this-user', $html );
	}

	public function testLoadSpecialPageWithTargetAndInitiatorFilter() {
		$request = new FauxRequest();
		$request->setVal( 'cuInitiator', self::$testCheckUser );
		$request->setVal( 'cuSearch', self::$firstTestUser );
		// Execute the special page. We need the full HTML to verify the subtitle links.
		[ $html ] = $this->executeSpecialPage( '', $request, null, $this->getTestCheckUser(), true );
		// Verify that logs only performed on the $firstTestUser are shown and performed by $testCheckUser
		foreach ( range( 0, 6 ) as $i ) {
			if ( $i === 0 ) {
				$this->assertStringContainsString( "Check $i", $html );
			} else {
				$this->assertStringNotContainsString( "Check $i", $html );
			}
		}
	}

	public function testLoadSpecialPageForInvalidInitiator() {
		$request = new FauxRequest();
		$request->setVal( 'cuInitiator', 'InvalidUser' );
		// Execute the special page.
		[ $html ] = $this->executeSpecialPage( '', $request, null, $this->getTestCheckUser() );
		// Verify that an error is displayed indicating that the initiator is invalid
		$this->assertStringContainsString( "(checkuser-initiator-nonexistent", $html );
	}

	public function testLoadSpecialPageForInvalidTarget() {
		$request = new FauxRequest();
		$request->setVal( 'cuSearch', 'InvalidUser' );
		// Execute the special page.
		[ $html ] = $this->executeSpecialPage( '', $request, null, $this->getTestCheckUser(), true );
		// Verify that an error is displayed indicating that the target is invalid
		$this->assertStringContainsString( "(checkuser-target-nonexistent", $html );
	}

	public function testLoadSpecialPageForNoResults() {
		// Set the cuSearch parameter as an IP which has never been checked.
		$request = new FauxRequest();
		$request->setVal( 'cuSearch', '9.8.7.6' );
		// Execute the special page.
		[ $html ] = $this->executeSpecialPage( '', $request, null, $this->getTestCheckUser(), true );
		// Verify that the empty body message is displayed
		$this->assertStringContainsString( "(checkuser-empty", $html );
	}

	public function testLoadSpecialPageWithReasonFilter() {
		// Set the cuReasonSearch parameter to a reason used in one of the added logs with some wikitext that should be
		// ignored when searching for the reason.
		$request = new FauxRequest();
		$request->setVal( 'cuReasonSearch', '[[Check]] 3' );
		// Execute the special page.
		[ $html ] = $this->executeSpecialPage( '', $request, null, $this->getTestCheckUser(), true );
		// Verify that the correct check was displayed.
		foreach ( range( 0, 6 ) as $i ) {
			if ( $i === 3 ) {
				$this->assertStringContainsString( "Check $i", $html );
			} else {
				$this->assertStringNotContainsString( "Check $i", $html );
			}
		}
	}

	public function testLoadSpecialPageWithHighlightSet() {
		// Set the cuReasonSearch parameter to a reason used in one of the added logs with some wikitext that should be
		// ignored when searching for the reason.
		$request = new FauxRequest();
		$request->setVal( 'highlight', $this->getDb()->timestamp( '20240504030206' ) );
		// Execute the special page.
		[ $html ] = $this->executeSpecialPage( '', $request, null, $this->getTestCheckUser(), true );
		// Verify that one log entry has the highlight class
		$this->assertStringContainsString( 'mw-checkuser-log-highlight-entry', $html );
	}

	public function testChecksByLinkIsLimitedToTheDaysAroundTheCheck() {
		// The "checks by" link should only show the checks made by the performer
		// on the day before, the day of and the day after the check, and highlight it.
		$viewer = $this->getTestCheckUser();
		$this->getServiceContainer()->getUserOptionsManager()
			->setOption( $viewer, 'timecorrection', 'ZoneInfo|-600|Pacific/Honolulu' );
		[ $html ] = $this->executeSpecialPage( '', new FauxRequest(), null, $viewer );
		$queries = [];
		foreach ( DOMCompat::querySelectorAll( DOMUtils::parseHTML( $html ), '.mw-usertoollinks a' ) as $link ) {
			if ( $link->textContent === '(checkuser-log-checks-by)' ) {
				parse_str( (string)parse_url( $link->getAttribute( 'href' ), PHP_URL_QUERY ), $query );
				$queries[] = $query;
			}
		}
		$this->assertNotEmpty( $queries, 'No "checks by" links were found' );
		foreach ( $queries as $query ) {
			$this->assertArrayHasKey( 'start', $query );
			$this->assertArrayHasKey( 'end', $query );
			$this->assertArrayHasKey( 'highlight', $query );
		}

		$expected = [
			'cuInitiator' => self::$testCheckUser->getName(),
			'start' => '2024-05-03',
			'end' => '2024-05-05',
			'highlight' => $this->getDb()->timestamp( '20240504030202' ),
		];
		$matching = array_filter(
			$queries,
			static fn ( $query ) => array_intersect_key( $query, $expected ) == $expected
		);
		$this->assertNotEmpty( $matching, 'The link for the check made on 2024-05-04 has the wrong date range' );
	}

	/** @dataProvider provideLogEntryWithUserAgent */
	public function testLogEntryWithUserAgent(
		callable $targetCallback,
		?string $targetCheckReason,
		?string $expectedUserAgentHtml
	): void {
		$request = new FauxRequest();
		$request->setVal( 'cuSearch', $targetCallback() );
		if ( $targetCheckReason !== null ) {
			// Some targets may have multiple checks, so allow a reason filter to get a specific check for that target
			$request->setVal( 'cuReasonSearch', $targetCheckReason );
		}
		[ $html ] = $this->executeSpecialPage( '', $request, null, $this->getTestCheckUser() );

		$logEntry = $this->assertSelectorMatchesOneElementInNode(
			DOMUtils::parseHTML( $html ),
			'li[data-mw-culogid]'
		);

		$userAgentElement = DOMCompat::querySelector( $logEntry, '.mw-checkuser-log-entry-useragent' );
		if ( $expectedUserAgentHtml === null ) {
			$this->assertNull( $userAgentElement, 'User agent should not be shown if not set' );
		} else {
			$this->assertNotNull( $userAgentElement, 'User agent should be shown if set' );
			$this->assertSame( $expectedUserAgentHtml, DOMCompat::getInnerHTML( $userAgentElement ) );
		}
	}

	public static function provideLogEntryWithUserAgent(): array {
		return [
			'Check was not filtered by user agent' => [
				'targetCallback' => static fn () => '127.0.3.4',
				'targetCheckReason' => null,
				'expectedUserAgentHtml' => null,
			],
			'Check was filtered by user agent' => [
				'targetCallback' => static fn () => self::$secondTestUser,
				'targetCheckReason' => 'Check 6',
				'expectedUserAgentHtml' => '(checkuser-log-entry-useragent: ' . Html::element(
					'span',
					[ 'dir' => 'ltr' ],
					'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'
				) . ')',
			],
			'User agent has been purged' => [
				'targetCallback' => static fn () => '127.0.4.3',
				'targetCheckReason' => null,
				'expectedUserAgentHtml' => '(checkuser-log-entry-useragent-purged)',
			],
		];
	}

	/** @dataProvider provideLoadSpecialPageWithUserAgentFilter */
	public function testLoadSpecialPageWithUserAgentFilter(
		bool $enabled,
		string $userAgent,
		array $expectedChecks
	): void {
		$this->overrideConfigValue( 'CheckUserUserAgentSearchEnabled', $enabled );

		$request = new FauxRequest();
		$request->setVal( 'cuUserAgent', $userAgent );
		[ $html ] = $this->executeSpecialPage( '', $request, null, $this->getTestCheckUser() );

		if ( $enabled ) {
			$this->assertStringContainsString( '(checkuser-log-search-useragent', $html );
		} else {
			$this->assertStringNotContainsString( '(checkuser-log-search-useragent', $html );
		}

		foreach ( range( 0, 6 ) as $i ) {
			if ( in_array( $i, $expectedChecks ) ) {
				$this->assertStringContainsString( "Check $i", $html );
			} else {
				$this->assertStringNotContainsString( "Check $i", $html );
			}
		}
	}

	public static function provideLoadSpecialPageWithUserAgentFilter(): array {
		return [
			'User agent that was used in a check' => [
				'enabled' => true,
				'userAgent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0',
				'expectedChecks' => [ 6 ],
			],
			'User agent which was never used in a check' => [
				'enabled' => true,
				'userAgent' => 'Mozilla/5.0',
				'expectedChecks' => [],
			],
			'Empty user agent is treated as no filter' => [
				'enabled' => true,
				'userAgent' => '',
				'expectedChecks' => range( 0, 6 ),
			],
			'User agent is ignored when user agent search is disabled' => [
				'enabled' => false,
				'userAgent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0',
				'expectedChecks' => range( 0, 6 ),
			],
		];
	}

	/** @dataProvider provideLinkToSuggestedInvestigationsPresent */
	public function testLinkToSuggestedInvestigationsPresent(
		bool $enabled,
		bool $hidden,
		bool $linkExpected
	) {
		if ( $enabled ) {
			$this->enableSuggestedInvestigations();
		} else {
			$this->disableSuggestedInvestigations();
		}
		if ( $hidden ) {
			$this->hideSuggestedInvestigations();
		} else {
			$this->unhideSuggestedInvestigations();
		}

		[ $html ] = $this->executeSpecialPage( '', new FauxRequest(), null, $this->getTestCheckUser(), true );

		if ( $linkExpected ) {
			$this->assertStringContainsString( '(checkuser-show-suggestedinvestigations', $html );
		} else {
			$this->assertStringNotContainsString( '(checkuser-show-suggestedinvestigations', $html );
		}
	}

	public static function provideLinkToSuggestedInvestigationsPresent() {
		return [
			'Feature disabled, not hidden' => [
				'enabled' => false,
				'hidden' => false,
				'linkExpected' => false,
			],
			'Feature enabled, not hidden' => [
				'enabled' => true,
				'hidden' => false,
				'linkExpected' => true,
			],
			'Feature disabled, hidden' => [
				'enabled' => false,
				'hidden' => true,
				'linkExpected' => false,
			],
			'Feature enabled, hidden' => [
				'enabled' => true,
				'hidden' => true,
				'linkExpected' => false,
			],
		];
	}

	public function testPagingShowsChecksThatShareATimestamp(): void {
		$checkUser = $this->getTestCheckUser();
		$shownLogIds = [];
		$request = new FauxRequest( [ 'cuReasonSearch' => 'Same second', 'limit' => 2 ] );
		while ( $request && count( $shownLogIds ) < 10 ) {
			[ $html ] = $this->executeSpecialPage( '', $request, null, $checkUser );
			$htmlAsNode = DOMUtils::parseHTML( $html );
			foreach ( DOMCompat::querySelectorAll( $htmlAsNode, '[data-mw-culogid]' ) as $row ) {
				$shownLogIds[] = (int)$row->getAttribute( 'data-mw-culogid' );
			}
			$nextLink = DOMCompat::querySelector( $htmlAsNode, 'a.mw-nextlink' );
			$request = null;
			if ( $nextLink ) {
				parse_str( parse_url( $nextLink->getAttribute( 'href' ), PHP_URL_QUERY ), $query );
				$request = new FauxRequest( $query );
			}
		}

		$this->assertCount( 3, array_unique( $shownLogIds ), 'Each check should be shown on some page' );
		$this->assertCount( 3, $shownLogIds, 'No check should be shown twice' );
	}

	/** @dataProvider provideLoadSpecialPageWithDateFilter */
	public function testLoadSpecialPageWithDateFilter(
		string $start,
		string $end,
		bool $expectsChecksFromMay,
		bool $expectsChecksFromJune
	): void {
		$request = new FauxRequest( [ 'start' => $start, 'end' => $end ] );
		[ $html ] = $this->executeSpecialPage( '', $request, null, $this->getTestCheckUser() );

		if ( $expectsChecksFromMay ) {
			$this->assertStringContainsString( 'Check 0', $html );
		} else {
			$this->assertStringNotContainsString( 'Check 0', $html );
		}
		if ( $expectsChecksFromJune ) {
			$this->assertStringContainsString( 'Same second', $html );
		} else {
			$this->assertStringNotContainsString( 'Same second', $html );
		}
	}

	public static function provideLoadSpecialPageWithDateFilter(): array {
		return [
			'Start date after the checks in May' => [
				'start' => '2024-05-05',
				'end' => '',
				'expectsChecksFromMay' => false,
				'expectsChecksFromJune' => true,
			],
			'End date before the checks in June' => [
				'start' => '',
				'end' => '2024-05-04',
				'expectsChecksFromMay' => true,
				'expectsChecksFromJune' => false,
			],
			'Start and end date on the day of the checks in June' => [
				'start' => '2024-06-01',
				'end' => '2024-06-01',
				'expectsChecksFromMay' => false,
				'expectsChecksFromJune' => true,
			],
		];
	}

	public function testLoadSpecialPageWithReasonThatHasNoPlaintext(): void {
		// The reason "*" is formatted to an empty string, so it should not filter the results
		$request = new FauxRequest( [ 'cuReasonSearch' => '*' ] );
		[ $html ] = $this->executeSpecialPage( '', $request, null, $this->getTestCheckUser() );

		foreach ( range( 0, 6 ) as $i ) {
			$this->assertStringContainsString( "Check $i", $html );
		}
	}

	/** @dataProvider provideLogEntryWithHiddenUser */
	public function testLogEntryWithHiddenUser( string $reason, bool $canSeeHiddenUsers ): void {
		$request = new FauxRequest( [ 'cuReasonSearch' => $reason ] );
		[ $html ] = $this->executeSpecialPage( '', $request, null, $this->getTestCheckUser( $canSeeHiddenUsers ) );

		$logEntry = $this->assertSelectorMatchesOneElementInNode(
			DOMUtils::parseHTML( $html ),
			'li[data-mw-culogid]'
		);
		$hiddenUserElement = $this->assertSelectorMatchesOneElementInNode( $logEntry, '.history-deleted' );
		$hiddenUserName = self::$hiddenUser->getName();
		if ( $canSeeHiddenUsers ) {
			$this->assertSame(
				$hiddenUserName,
				$hiddenUserElement->textContent,
				'Hidden user should be shown to users with the hideuser right'
			);
		} else {
			$this->assertSame( '(rev-deleted-user)', $hiddenUserElement->textContent );
			$this->assertStringNotContainsString(
				$hiddenUserName,
				DOMCompat::getOuterHTML( $logEntry ),
				'Hidden user should not be shown to users without the hideuser right'
			);
		}
	}

	public static function provideLogEntryWithHiddenUser(): array {
		return [
			'Hidden performer when the viewer cannot see hidden users' => [
				'reason' => 'Check by hidden user',
				'canSeeHiddenUsers' => false,
			],
			'Hidden performer when the viewer can see hidden users' => [
				'reason' => 'Check by hidden user',
				'canSeeHiddenUsers' => true,
			],
			'Hidden target when the viewer cannot see hidden users' => [
				'reason' => 'Check on hidden user',
				'canSeeHiddenUsers' => false,
			],
			'Hidden target when the viewer can see hidden users' => [
				'reason' => 'Check on hidden user',
				'canSeeHiddenUsers' => true,
			],
		];
	}

	/** @dataProvider provideUserAgentOnlyLogEntry */
	public function testUserAgentOnlyLogEntry(
		string $reason,
		string $expectedMessageKey,
		?string $expectedTargetHtml
	): void {
		$request = new FauxRequest( [ 'cuReasonSearch' => $reason ] );
		[ $html ] = $this->executeSpecialPage( '', $request, null, $this->getTestCheckUser() );

		$logEntry = $this->assertSelectorMatchesOneElementInNode(
			DOMUtils::parseHTML( $html ),
			'li[data-mw-culogid]'
		);
		$logEntryHtml = DOMCompat::getInnerHTML( $logEntry );

		$this->assertStringContainsString(
			"($expectedMessageKey: ",
			$logEntryHtml,
			'User agent only checks should use the user agent only message'
		);
		if ( $expectedTargetHtml !== null ) {
			$this->assertStringContainsString(
				$expectedTargetHtml,
				$logEntryHtml,
				'User agent should be shown as the target of the check'
			);
		}
		$this->assertNull(
			DOMCompat::querySelector( $logEntry, '.mw-checkuser-log-entry-useragent' ),
			'User agent should not be shown again after the check description'
		);
	}

	public static function provideUserAgentOnlyLogEntry(): array {
		return [
			'User agent only check on IP users' => [
				'reason' => 'User agent only check for IPs',
				'expectedMessageKey' => 'checkuser-log-entry-useragent-only-ipusers',
				'expectedTargetHtml' => Html::element(
					'span',
					[ 'dir' => 'ltr' ],
					'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0'
				),
			],
			'User agent only check with a purged user agent' => [
				'reason' => 'User agent only check with purged user agent',
				'expectedMessageKey' => 'checkuser-log-entry-useragent-only-purged-useractions',
				'expectedTargetHtml' => null,
			],
		];
	}

	public function addDBDataOnce() {
		// Create two test users that will be referenced in the tests. These are constructed here to avoid creating the
		// users on each test.
		$firstTestUser = ( new TestUser( 'CheckUserLogTestUser1' ) )->getUserIdentity();
		$secondTestUser = ( new TestUser( 'CheckUserLogTestUser2' ) )->getUserIdentity();
		// Store some testing users for the tests to use to avoid them needing to call ::getTestUser and then
		// potentially causing the users table to be truncated.
		self::$testCheckUser = $this->getTestUser( [ 'checkuser', 'sysop' ] )->getUserIdentity();
		self::$blockedCheckUser = $this->getTestUser( [ 'checkuser' ] )->getUserIdentity();
		self::$firstTestUser = $firstTestUser;
		self::$secondTestUser = $secondTestUser;
		self::$testSuppressor = $this->getTestUser( [ 'suppress', 'sysop' ] )->getUserIdentity();
		self::$testCheckUserWithHideUser = $this->getTestUser( [ 'checkuser', 'suppress' ] )->getUserIdentity();
		self::$hiddenUser = ( new TestUser( 'CheckUserLogHiddenUser' ) )->getUserIdentity();
		// Actually block the blocked checkuser user
		$blockStatus = $this->getServiceContainer()->getBlockUserFactory()
			->newBlockUser(
				self::$blockedCheckUser,
				$this->getServiceContainer()->getUserFactory()->newFromUserIdentity( self::$testSuppressor ),
				'infinity',
				'block to test user cannot view log if blocked',
			)->placeBlock();
		$this->assertStatusGood( $blockStatus );
		$hideUserBlockStatus = $this->getServiceContainer()->getBlockUserFactory()
			->newBlockUser(
				self::$hiddenUser,
				$this->getServiceContainer()->getUserFactory()->newFromUserIdentity( self::$testSuppressor ),
				'infinity',
				'block to test that the user is hidden in the log',
				[ 'isHideUser' => true ]
			)->placeBlock();
		$this->assertStatusGood( $hideUserBlockStatus );
		// Create a few testing cu_log entries using the CheckUserLogService
		/** @var CheckUserLogService $checkUserLogService */
		$checkUserLogService = $this->getServiceContainer()->get( 'CheckUserLogService' );
		$logEntryData = [
			[
				'target' => self::$firstTestUser,
				'initiator' => self::$testCheckUser,
				'logType' => 'userips',
				'timestamp' => '20240504030201',
			],
			[
				'target' => UserIdentityValue::newAnonymous( '127.0.3.4' ),
				'initiator' => self::$testCheckUser,
				'logType' => 'ipusers',
				'timestamp' => '20240504030202',
			],
			[
				'target' => self::$secondTestUser,
				'initiator' => self::$testCheckUser,
				'logType' => 'useredits',
				'timestamp' => '20240504030203',
			],
			[
				'target' => UserIdentityValue::newAnonymous( '127.0.4.3' ),
				'initiator' => self::$testCheckUser,
				'logType' => 'ipedits',
				'timestamp' => '20240504030204',
				'userAgent' => '',
			],
			[
				'target' => UserIdentityValue::newAnonymous( '1.2.3.4' ),
				'initiator' => self::$blockedCheckUser,
				'logType' => 'ipedits-xff',
				'timestamp' => '20240504030205',
			],
			[
				'target' => self::$firstTestUser,
				'initiator' => self::$blockedCheckUser,
				'logType' => 'ipedits-xff',
				'timestamp' => '20240504030206',
			],
			[
				'target' => self::$secondTestUser,
				'initiator' => self::$blockedCheckUser,
				'logType' => 'investigate',
				'timestamp' => '20240504030207',
				'userAgent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0',
			],
			// Checks for ::testLogEntryWithHiddenUser
			[
				'target' => UserIdentityValue::newAnonymous( '127.0.5.3' ),
				'initiator' => self::$hiddenUser,
				'logType' => 'ipusers',
				'timestamp' => '20240701000000',
				'reason' => 'Check by hidden user',
			],
			[
				'target' => self::$hiddenUser,
				'initiator' => self::$testCheckUser,
				'logType' => 'userips',
				'timestamp' => '20240701000000',
				'reason' => 'Check on hidden user',
			],
			// Checks for ::testUserAgentOnlyLogEntry
			[
				'target' => null,
				'initiator' => self::$testCheckUser,
				'logType' => 'useredits',
				'timestamp' => '20240504030209',
				'reason' => 'User agent only check with purged user agent',
				'userAgent' => '',
			],
			[
				'target' => null,
				'initiator' => self::$testCheckUser,
				'logType' => 'ipusers',
				'timestamp' => '20240504030210',
				'reason' => 'User agent only check for IPs',
				'userAgent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0',
			],
		];
		foreach ( $logEntryData as $i => $data ) {
			ConvertibleTimestamp::setFakeTime( $data['timestamp'] );
			$checkUserLogService->addLogEntry(
				$data['initiator'],
				$data['logType'],
				$data['target'],
				$data['reason'] ?? "Check $i",
				userAgent: $data['userAgent'] ?? null
			);
		}
		// Three checks in the same second, for ::testPagingShowsChecksThatShareATimestamp
		ConvertibleTimestamp::setFakeTime( '20240601000000' );
		foreach ( range( 1, 3 ) as $i ) {
			$checkUserLogService->addLogEntry(
				self::$testCheckUser,
				'userips',
				self::$firstTestUser,
				'Same second'
			);
		}
		ConvertibleTimestamp::setFakeTime( false );
	}
}
