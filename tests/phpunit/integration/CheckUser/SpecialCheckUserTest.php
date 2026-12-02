<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\Tests\Integration\CheckUser;

use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Extension\CheckUser\CheckUser\Pagers\CheckUserGetActionsPager;
use MediaWiki\Extension\CheckUser\CheckUser\Pagers\CheckUserGetIPsPager;
use MediaWiki\Extension\CheckUser\CheckUser\Pagers\CheckUserGetUsersPager;
use MediaWiki\Extension\CheckUser\CheckUser\SpecialCheckUser;
use MediaWiki\Extension\CheckUser\HookHandler\Preferences;
use MediaWiki\Extension\CheckUser\Services\CheckUserInsert;
use MediaWiki\Extension\CheckUser\Services\CheckUserLogService;
use MediaWiki\Extension\CheckUser\SuggestedInvestigations\Services\SuggestedInvestigationsCaseManagerService;
use MediaWiki\Extension\CheckUser\SuggestedInvestigations\Signals\SuggestedInvestigationsSignalMatchResult;
use MediaWiki\Extension\CheckUser\Tests\Integration\SuggestedInvestigations\SuggestedInvestigationsTestTrait;
use MediaWiki\Extension\CheckUser\Tests\SpecialCheckUserTestTrait;
use MediaWiki\Html\FormOptions;
use MediaWiki\Request\FauxRequest;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Tests\Specials\SpecialPageTestBase;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use Wikimedia\Parsoid\Core\DOMCompat;
use Wikimedia\Parsoid\DOM\Document;
use Wikimedia\Parsoid\Ext\DOMUtils;
use Wikimedia\TestingAccessWrapper;

/**
 * Test class for SpecialCheckUser class
 *
 * @group CheckUser
 * @group Database
 *
 * @covers \MediaWiki\Extension\CheckUser\CheckUser\SpecialCheckUser
 * @covers \MediaWiki\Extension\CheckUser\CheckUser\Pagers\AbstractCheckUserPager
 * @covers \MediaWiki\Extension\CheckUser\CheckUser\Pagers\CheckUserGetUsersPager
 * @covers \MediaWiki\Extension\CheckUser\CheckUser\Pagers\CheckUserGetActionsPager
 * @covers \MediaWiki\Extension\CheckUser\CheckUser\Pagers\CheckUserGetIPsPager
 */
class SpecialCheckUserTest extends SpecialPageTestBase {

	use MockAuthorityTrait;
	use SpecialCheckUserTestTrait;
	use SuggestedInvestigationsTestTrait;
	use TempUserTestTrait;

	private static UserIdentity $usernameTarget;
	private static UserIdentity $tempAccountTarget;

	protected function newSpecialPage() {
		return $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'CheckUser' );
	}

	/**
	 * Gets a test user with the checkuser group and also assigns that user as the user for the main request context.
	 *
	 * @return User
	 */
	private function getTestCheckUser(): User {
		$testCheckUser = $this->getTestUser( [ 'checkuser' ] )->getUser();
		RequestContext::getMain()->setUser( $testCheckUser );
		return $testCheckUser;
	}

	/** @return TestingAccessWrapper */
	protected function setUpObject() {
		$this->getTestCheckUser();
		$object = $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'CheckUser' );
		$testingWrapper = TestingAccessWrapper::newFromObject( $object );
		$testingWrapper->opts = new FormOptions();
		return $testingWrapper;
	}

	/** @dataProvider provideGetPager */
	public function testGetPager( $checkType, $userIdentity, $xfor = null ) {
		$object = $this->setUpObject();
		$object->opts->add( 'limit', 0 );
		$object->opts->add( 'reason', '' );
		$object->opts->add( 'period', 0 );
		if ( $checkType === SpecialCheckUser::SUBTYPE_GET_IPS ) {
			$this->assertInstanceOf(
				CheckUserGetIPsPager::class,
				$object->getPager( $checkType, $userIdentity, 'untested', $xfor ),
				'The Get IPs checktype should return the Get IPs pager.'
			);
		} elseif ( $checkType === SpecialCheckUser::SUBTYPE_GET_ACTIONS ) {
			$this->assertInstanceOf(
				CheckUserGetActionsPager::class,
				$object->getPager( $checkType, $userIdentity, 'untested', $xfor ),
				'The Get actions checktype should return the Get actions pager.'
			);
		} elseif ( $checkType === SpecialCheckUser::SUBTYPE_GET_USERS ) {
			$this->assertInstanceOf(
				CheckUserGetUsersPager::class,
				$object->getPager( $checkType, $userIdentity, 'untested', $xfor ),
				'The Get users checktype should return the Get users pager.'
			);
		} else {
			$this->assertNull(
				$object->getPager( $checkType, $userIdentity, 'untested' ),
				'An unrecognised check type should return no pager.'
			);
		}
	}

	public static function provideGetPager() {
		return [
			'Get IPs checktype' =>
				[ SpecialCheckUser::SUBTYPE_GET_IPS, UserIdentityValue::newRegistered( 1, 'test' ) ],
			'Get actions checktype with a registered user' =>
				[ SpecialCheckUser::SUBTYPE_GET_ACTIONS, UserIdentityValue::newRegistered( 1, 'test' ) ],
			'Get actions checktype with a IP' =>
				[ SpecialCheckUser::SUBTYPE_GET_ACTIONS, UserIdentityValue::newAnonymous( '127.0.0.1' ), false ],
			'Get actions checktype with a XFF IP' =>
				[ SpecialCheckUser::SUBTYPE_GET_ACTIONS, UserIdentityValue::newAnonymous( '127.0.0.1' ), true ],
			'Get users checktype with a IP' =>
				[ SpecialCheckUser::SUBTYPE_GET_USERS, UserIdentityValue::newAnonymous( '127.0.0.1' ), false ],
			'Get users checktype with a XFF IP' =>
				[ SpecialCheckUser::SUBTYPE_GET_USERS, UserIdentityValue::newAnonymous( '127.0.0.1' ), true ],
			'An invalid checktype' => [ '', UserIdentityValue::newRegistered( 1, 'test' ) ],
		];
	}

	/**
	 * @dataProvider provideRequiredGroupAccess
	 */
	public function testRequiredRightsByGroup( $groups, $allowed ) {
		$checkUserLog = $this->getServiceContainer()->getSpecialPageFactory()
			->getPage( 'CheckUser' );
		if ( $checkUserLog === null ) {
			$this->fail( 'CheckUser special page does not exist' );
		}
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
				'Groups/rights given to the test user should allow it to access CheckUser.'
			);
		} else {
			$this->assertNotContains(
				$requiredRight,
				$rightsGivenInGroups,
				'Groups/rights given to the test user should not include access to CheckUser.'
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
			'checkuser right only' => [ 'checkuser', true ],
		];
	}

	public function testLoadSpecialPageWhenMissingRequiredRight() {
		$this->expectException( PermissionsError::class );
		$this->executeSpecialPage();
	}

	/**
	 * Verifies that the form fields are present for the Special:CheckUser search form
	 */
	private function commonVerifyFormFieldsPresent( Document $doc ): void {
		$formHtml = $this->assertSelectorMatchesOneElementInNode( $doc, '#checkuserform', true );

		$this->assertStringContainsString( '(checkuser-target', $formHtml );
		$this->assertStringContainsString( '(checkuser-period', $formHtml );
		$this->assertStringContainsString( '(checkuser-reason', $formHtml );
		$this->assertStringContainsString( '(checkuser-ips', $formHtml );
		$this->assertStringContainsString( '(checkuser-actions', $formHtml );
		$this->assertStringContainsString( '(checkuser-users', $formHtml );
		$this->assertStringContainsString( '(checkuser-check', $formHtml );
	}

	/**
	 * Verifies that the CIDR form is shown on the page
	 */
	private function verifyCidrFormExists( Document $doc ): void {
		$cidrFormHtml = $this->assertSelectorMatchesOneElementInNode( $doc, '.mw-checkuser-cidrform', true );
		$this->assertStringContainsString( '(checkuser-cidr-label', $cidrFormHtml );
	}

	public function testLoadSpecialPageBeforeFormSubmission() {
		// Execute the special page. We need the full HTML to verify the subtitle links.
		[ $html ] = $this->executeSpecialPage( '', new FauxRequest(), null, $this->getTestCheckUser(), true );
		$doc = DOMUtils::parseHTML( $html );

		$this->commonVerifyFormFieldsPresent( $doc );
		$this->verifyCidrFormExists( $doc );
		$this->assertLogExtractNotShown( $html );

		// Assert that the normal subtitle links are present (those without a specific target)
		$this->assertStringContainsString( '(checkuser-showlog', $html );
		$investigateLink = $this->assertSelectorMatchesOneElementInNode(
			$doc,
			'.mw-checkuser-links-no-parentheses a[title="Special:Investigate"]'
		);
		$this->assertSame(
			'(checkuser-investigate)',
			$investigateLink->textContent,
			'Subtitle link to Special:Investigate has the wrong label'
		);
		$this->assertStringNotContainsString( '(checkuser-recent-checks', $html );
		// Verify that the summary text is present
		$this->assertStringContainsString( '(checkuser-summary', $html );
	}

	/** @dataProvider provideDefaultCheckType */
	public function testDefaultCheckType(
		string $target,
		?string $preferredType,
		string $requestedType,
		string $expectedType
	): void {
		$user = $this->getTestCheckUser();
		$preference = $target === '' ? Preferences::CHECKUSER_DEFAULT_CHECK_TYPE_EMPTY :
			( $target === 'Example' ? Preferences::CHECKUSER_DEFAULT_CHECK_TYPE_USERS :
				Preferences::CHECKUSER_DEFAULT_CHECK_TYPE_IPS );
		$this->getServiceContainer()->getUserOptionsManager()->setOption( $user, $preference, $preferredType );
		[ $html ] = $this->executeSpecialPage(
			$target,
			new FauxRequest( [ 'checktype' => $requestedType ] ),
			null,
			$user
		);
		$this->assertSelectorMatchesOneElement(
			$html,
			'input[name="checktype"][value="' . $expectedType . '"][checked]'
		);
	}

	public static function provideDefaultCheckType(): array {
		$ips = SpecialCheckUser::SUBTYPE_GET_IPS;
		$actions = SpecialCheckUser::SUBTYPE_GET_ACTIONS;
		$users = SpecialCheckUser::SUBTYPE_GET_USERS;
		return [
			'Empty target, unchanged default' => [ '', null, '', $ips ],
			'Username, unchanged default' => [ 'Example', null, '', $ips ],
			'IP, unchanged default' => [ '192.0.2.1', null, '', $actions ],
			'Empty target, actions preferred' => [ '', $actions, '', $actions ],
			'Empty target, users preferred' => [ '', $users, '', $users ],
			'Username, actions preferred' => [ 'Example', $actions, '', $actions ],
			'IP, users preferred' => [ '192.0.2.1', $users, '', $users ],
			'IPv4 range, users preferred' => [ '192.0.2.0/24', $users, '', $users ],
			'IPv6 range, users preferred' => [ '2001:db8::/32', $users, '', $users ],
			'Explicit IPs override preference' => [ 'Example', $actions, $ips, $ips ],
			'Explicit actions override preference' => [ '192.0.2.1', $users, $actions, $actions ],
			'Invalid preference falls back' => [ 'Example', 'invalid', '', $ips ],
			'Invalid IP preference falls back' => [ '192.0.2.1', 'invalid', '', $actions ],
			'Incompatible username preference falls back' => [ 'Example', $users, '', $ips ],
			'Incompatible IP preference falls back' => [ '192.0.2.1', $ips, '', $actions ],
		];
	}

	public function testSubmitFormForGetIPsCheckWithResults() {
		$request = new FauxRequest( [ 'checktype' => 'subuserips', 'reason' => 'Test check' ], true );
		$testCheckUser = $this->getTestCheckUser();
		[ $html ] = $this->executeSpecialPage( self::$usernameTarget->getName(), $request, null, $testCheckUser );
		$doc = DOMUtils::parseHTML( $html );

		$this->commonVerifyFormFieldsPresent( $doc );
		$this->verifyCidrFormExists( $doc );

		// Verify that the CheckUser helper fieldset is not present for a Get IPs check
		$this->assertCount(
			0,
			DOMCompat::querySelectorAll( $doc, '.mw-checkuser-helper-fieldset' ),
			'The CheckUserHelper fieldset should not be present for a "Get IPs" check'
		);

		// Verify that the results contain the IP '1.2.3.4'
		$resultHtml = $this->assertSelectorMatchesOneElementInNode( $doc, '.mw-checkuser-get-ips-results', true );
		$this->assertStringContainsString( '1.2.3.4', $resultHtml );

		$this->verifyCheckUserLogEntryCreated(
			$testCheckUser,
			'Test check',
			self::$usernameTarget->getName(),
			'userips',
			null
		);
	}

	/** @dataProvider provideSubmitFormForGetActionsCheckWithResults */
	public function testSubmitFormForGetActionsCheckWithResults( $tempAccountsHidden ) {
		// We need to set a title in the RequestContext because the HTMLFieldsetCheckUser (used to make the
		// checkuser helper) uses HTMLForm code which unconditionally uses the RequestContext title.
		RequestContext::getMain()->setTitle( SpecialPage::getTitleFor( 'CheckUser' ) );

		$testCheckUser = $this->getTestCheckUser();
		$request = new FauxRequest(
			[
				'checktype' => 'subactions', 'reason' => 'Test check',
				'wpHideTemporaryAccounts' => $tempAccountsHidden,
			],
			true
		);
		[ $html ] = $this->executeSpecialPage( '1.2.3.4', $request, null, $testCheckUser );
		$doc = DOMUtils::parseHTML( $html );

		$this->commonVerifyFormFieldsPresent( $doc );
		$this->verifyCidrFormExists( $doc );
		$this->assertSelectorMatchesOneElementInNode( $doc, '.mw-checkuser-helper-fieldset' );

		// Verify that the results contain the IP '1.2.3.4' and target username
		$resultHtml = $this->assertSelectorMatchesOneElementInNode( $doc, '.mw-checkuser-get-actions-results', true );
		$this->assertStringContainsString( '1.2.3.4', $resultHtml );
		$this->assertStringContainsString( self::$usernameTarget->getName(), $resultHtml );

		$this->assertStringContainsString( 'Testing user agent', $resultHtml );

		// Verify the temporary account edit is shown or not shown, depending on the state of the filters
		if ( $tempAccountsHidden ) {
			$this->assertStringNotContainsString( self::$tempAccountTarget->getName(), $resultHtml );
		} else {
			$this->assertStringContainsString( self::$tempAccountTarget->getName(), $resultHtml );
		}

		$this->verifyCheckUserLogEntryCreated( $testCheckUser, 'Test check', '1.2.3.4', 'ipedits', null );
	}

	public static function provideSubmitFormForGetActionsCheckWithResults(): array {
		return [
			'Temporary accounts hidden' => [ true ],
			'Temporary accounts not hidden' => [ false ],
		];
	}

	public function testSubmitFormForGetActionsCheckOnUsernameWithResults() {
		// We need to set a title in the RequestContext because the HTMLFieldsetCheckUser (used to make the
		// checkuser helper) uses HTMLForm code which unconditionally uses the RequestContext title.
		RequestContext::getMain()->setTitle( SpecialPage::getTitleFor( 'CheckUser' ) );

		$testCheckUser = $this->getTestCheckUser();
		$request = new FauxRequest( [ 'checktype' => 'subactions', 'reason' => 'Test check' ], true );
		[ $html ] = $this->executeSpecialPage( self::$usernameTarget->getName(), $request, null, $testCheckUser );
		$doc = DOMUtils::parseHTML( $html );

		$this->commonVerifyFormFieldsPresent( $doc );
		$this->verifyCidrFormExists( $doc );
		$this->assertSelectorMatchesOneElementInNode( $doc, '.mw-checkuser-helper-fieldset' );

		// Verify that the results contain the IP '1.2.3.4' and target username
		$resultHtml = $this->assertSelectorMatchesOneElementInNode( $doc, '.mw-checkuser-get-actions-results', true );
		$this->assertStringContainsString( '1.2.3.4', $resultHtml );
		$this->assertStringContainsString( self::$usernameTarget->getName(), $resultHtml );

		// Verify the temporary account edit is not shown, as the check was on a specific user and not their IP
		$this->assertStringNotContainsString( self::$tempAccountTarget->getName(), $resultHtml );

		$this->assertStringContainsString( 'Testing user agent', $resultHtml );

		$this->verifyCheckUserLogEntryCreated(
			$testCheckUser,
			'Test check',
			self::$usernameTarget->getName(),
			'useredits',
			null
		);
	}

	/** @dataProvider provideUserAgentSearchEnabled */
	public function testUserAgentFieldShownOnlyWhenEnabled( bool $userAgentSearchEnabled ): void {
		$this->overrideConfigValue( 'CheckUserUserAgentSearchEnabled', $userAgentSearchEnabled );

		[ $html ] = $this->executeSpecialPage( '', new FauxRequest(), null, $this->getTestCheckUser() );
		$formHtmlNode = $this->assertSelectorMatchesOneElementInNode(
			DOMUtils::parseHTML( $html ),
			'#checkuserform'
		);

		if ( $userAgentSearchEnabled ) {
			$userAgentField = $this->assertSelectorMatchesOneElementInNode( $formHtmlNode, 'input[name="useragent"]' );
			$formFieldLabel = $this->assertSelectorMatchesOneElementInNode(
				$formHtmlNode,
				'label[for="' . $userAgentField->getAttribute( 'id' ) . '"]'
			);
			$this->assertSame( '(checkuser-useragent)', $formFieldLabel->textContent );
		} else {
			$this->assertNull( DOMCompat::querySelector( $formHtmlNode, 'input[name="useragent"]' ) );
		}
	}

	public static function provideUserAgentSearchEnabled(): array {
		return [
			'User-Agent search enabled' => [ 'userAgentSearchEnabled' => true ],
			'User-Agent search disabled' => [ 'userAgentSearchEnabled' => false ],
		];
	}

	/** @dataProvider provideSubmitFormWithUserAgent */
	public function testSubmitFormWithUserAgent(
		string $checkType,
		callable $targetCallback,
		string $userAgent,
		array $expectedUserAgentsInResults,
		string $logType
	): void {
		$target = $targetCallback();

		$this->overrideConfigValue( 'CheckUserUserAgentSearchEnabled', true );

		// We need to set a title in the RequestContext because the HTMLFieldsetCheckUser (used to make the
		// checkuser helper) uses HTMLForm code which unconditionally uses the RequestContext title.
		RequestContext::getMain()->setTitle( SpecialPage::getTitleFor( 'CheckUser' ) );

		$testCheckUser = $this->getTestCheckUser();
		$request = new FauxRequest(
			[ 'checktype' => $checkType, 'reason' => 'Test check', 'useragent' => $userAgent ],
			true
		);
		[ $html ] = $this->executeSpecialPage( $target, $request, null, $testCheckUser );
		$doc = DOMUtils::parseHTML( $html );
		$resultHtml = $this->assertSelectorMatchesOneElementInNode( $doc, '#checkuserresults', true );

		$allUserAgents = [ 'Second testing user agent', 'Testing user agent', 'Other user agent' ];
		foreach ( $expectedUserAgentsInResults as $expectedUserAgent ) {
			$this->assertStringContainsString( $expectedUserAgent, $resultHtml );
		}
		foreach ( array_diff( $allUserAgents, $expectedUserAgentsInResults ) as $unexpectedUserAgent ) {
			$this->assertStringNotContainsString( $unexpectedUserAgent, $resultHtml );
		}
		if ( empty( $expectedUserAgentsInResults ) ) {
			$this->assertStringNotContainsString( 'mw-contributions-list', $resultHtml );
		}

		$this->verifyCheckUserLogEntryCreated( $testCheckUser, 'Test check', $target, $logType, trim( $userAgent ) );
	}

	public static function provideSubmitFormWithUserAgent(): array {
		return [
			'Matching user agent for Get actions check' => [
				'checkType' => 'subactions',
				'targetCallback' => static fn () => '1.2.3.4',
				'userAgent' => 'Testing user agent',
				'expectedUserAgentsInResults' => [ 'Testing user agent' ],
				'logType' => 'ipedits',
			],
			'Matching user agent with surrounding whitespace for Get users check' => [
				'checkType' => 'subipusers',
				'targetCallback' => static fn () => '1.2.3.4',
				'userAgent' => '  Testing user agent ',
				'expectedUserAgentsInResults' => [ 'Testing user agent' ],
				'logType' => 'ipusers',
			],
			'User agent with no matches for Get actions check' => [
				'checkType' => 'subactions',
				'targetCallback' => static fn () => '1.2.3.4',
				'userAgent' => 'Other user agent',
				'expectedUserAgentsInResults' => [],
				'logType' => 'ipedits',
			],
			'User agent does not match for Get actions check on user' => [
				'checkType' => 'subactions',
				'targetCallback' => static fn () => static::$usernameTarget->getName(),
				'userAgent' => 'Second testing user agent',
				'expectedUserAgentsInResults' => [],
				'logType' => 'useredits',
			],
			'User agent matches for Get actions check on user' => [
				'checkType' => 'subactions',
				'targetCallback' => static fn () => static::$usernameTarget->getName(),
				'userAgent' => 'Testing user agent',
				'expectedUserAgentsInResults' => [ 'Testing user agent' ],
				'logType' => 'useredits',
			],
		];
	}

	/** @dataProvider provideSubmitFormWithUserAgentForGetIPsCheck */
	public function testSubmitFormWithUserAgentForGetIPsCheck(
		callable $targetCallback,
		string $userAgent,
		bool $shouldExpectIPToBeShownInResults
	): void {
		$target = $targetCallback();

		$this->overrideConfigValue( 'CheckUserUserAgentSearchEnabled', true );

		// We need to set a title in the RequestContext because the HTMLFieldsetCheckUser (used to make the
		// checkuser helper) uses HTMLForm code which unconditionally uses the RequestContext title.
		RequestContext::getMain()->setTitle( SpecialPage::getTitleFor( 'CheckUser' ) );

		$testCheckUser = $this->getTestCheckUser();
		RequestContext::getMain()->setLanguage( 'qqx' );
		$request = new FauxRequest(
			[ 'checktype' => 'subuserips', 'reason' => 'Test check', 'useragent' => $userAgent ],
			true
		);
		[ $html ] = $this->executeSpecialPage( $target, $request, null, $testCheckUser );
		$doc = DOMUtils::parseHTML( $html );
		$resultHtml = $this->assertSelectorMatchesOneElementInNode( $doc, '#checkuserresults', true );

		if ( $shouldExpectIPToBeShownInResults ) {
			$this->assertStringContainsString( '1.2.3.4', $resultHtml );
		} else {
			$this->assertStringNotContainsString( '1.2.3.4', $resultHtml );
			$this->assertStringContainsString( '(checkuser-nomatch)', $resultHtml );
		}

		$this->verifyCheckUserLogEntryCreated( $testCheckUser, 'Test check', $target, 'userips', $userAgent );
	}

	public static function provideSubmitFormWithUserAgentForGetIPsCheck(): array {
		return [
			'User has used provided user agent string' => [
				'targetCallback' => static fn () => static::$usernameTarget->getName(),
				'userAgent' => 'Testing user agent',
				'shouldExpectIPToBeShownInResults' => true,
			],
			'A different user has used the provided user agent string' => [
				'targetCallback' => static fn () => static::$usernameTarget->getName(),
				'userAgent' => 'Second testing user agent',
				'shouldExpectIPToBeShownInResults' => false,
			],
		];
	}

	/** @dataProvider provideSubmitFormWithUserAgentNotUsed */
	public function testUserAgentNotLoggedWhenNotUsedInCheck(
		bool $userAgentSearchEnabled,
		string $userAgent
	): void {
		$this->overrideConfigValue( 'CheckUserUserAgentSearchEnabled', $userAgentSearchEnabled );

		// We need to set a title in the RequestContext because the HTMLFieldsetCheckUser (used to make the
		// checkuser helper) uses HTMLForm code which unconditionally uses the RequestContext title.
		RequestContext::getMain()->setTitle( SpecialPage::getTitleFor( 'CheckUser' ) );

		$testCheckUser = $this->getTestCheckUser();
		$request = new FauxRequest(
			[ 'checktype' => 'subipusers', 'reason' => 'Test check', 'useragent' => $userAgent ],
			true
		);
		$this->executeSpecialPage( '1.2.3.4', $request, null, $testCheckUser );

		$this->verifyCheckUserLogEntryCreated( $testCheckUser, 'Test check', '1.2.3.4', 'ipusers', null );
	}

	public static function provideSubmitFormWithUserAgentNotUsed(): array {
		return [
			'User-Agent search disabled' => [ 'userAgentSearchEnabled' => false, 'userAgent' => 'Testing user agent' ],
			'User-Agent search enabled but field is empty' => [ 'userAgentSearchEnabled' => true, 'userAgent' => '' ],
		];
	}

	public function testUserAgentTruncatedInTheSameWayAsWhenStored(): void {
		$this->overrideConfigValue( 'CheckUserUserAgentSearchEnabled', true );
		$object = $this->setUpObject();
		$object->opts->add( 'useragent', str_repeat( 'a', 300 ) );

		$object->normaliseUserAgent();

		$this->assertSame(
			$this->getServiceContainer()->getContentLanguage()->truncateForDatabase(
				str_repeat( 'a', 300 ),
				CheckUserInsert::TEXT_FIELD_LENGTH
			),
			$object->opts->getValue( 'useragent' )
		);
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

	/** @dataProvider provideSubmitFormForGetUsersCheckWithResults */
	public function testSubmitFormForGetUsersCheckWithResults( $tempAccountsHidden ) {
		// We need to set a title in the RequestContext because the HTMLFieldsetCheckUser (used to make the
		// checkuser helper) uses HTMLForm code which unconditionally uses the RequestContext title.
		RequestContext::getMain()->setTitle( SpecialPage::getTitleFor( 'CheckUser' ) );

		$testCheckUser = $this->getTestCheckUser();
		$request = new FauxRequest(
			[
				'checktype' => 'subipusers', 'reason' => 'Test check', 'user' => '1.2.3.4',
				'wpHideTemporaryAccounts' => $tempAccountsHidden,
			],
			true
		);
		[ $html ] = $this->executeSpecialPage( '', $request, null, $testCheckUser );
		$doc = DOMUtils::parseHTML( $html );

		$this->commonVerifyFormFieldsPresent( $doc );
		$this->verifyCidrFormExists( $doc );
		$this->assertSelectorMatchesOneElementInNode( $doc, '.mw-checkuser-helper-fieldset' );

		// Verify that the results contain the target IP '1.2.3.4' and the user who has used that IP
		$resultHtml = $this->assertSelectorMatchesOneElementInNode( $doc, '.mw-checkuser-get-users-results', true );
		$this->assertStringContainsString( '1.2.3.4', $resultHtml );
		$this->assertStringContainsString( self::$usernameTarget->getName(), $resultHtml );

		$this->assertStringContainsString( 'Testing user agent', $resultHtml );

		// Verify the temporary account is shown or not shown, depending on the state of the filters
		if ( $tempAccountsHidden ) {
			$this->assertStringNotContainsString( self::$tempAccountTarget->getName(), $resultHtml );
		} else {
			$this->assertStringContainsString( self::$tempAccountTarget->getName(), $resultHtml );
		}

		$this->verifyCheckUserLogEntryCreated( $testCheckUser, 'Test check', '1.2.3.4', 'ipusers', null );
	}

	public static function provideSubmitFormForGetUsersCheckWithResults(): array {
		return [
			'Temporary accounts hidden' => [ true ],
			'Temporary accounts not hidden' => [ false ],
		];
	}

	public function testSINoticeNotShownWhenIPHasNoResults(): void {
		$this->enableSuggestedInvestigations();
		RequestContext::getMain()->setTitle( SpecialPage::getTitleFor( 'CheckUser' ) );

		$testCheckUser = $this->getTestCheckUser();
		$cuRequest = new FauxRequest(
			[ 'checktype' => SpecialCheckUser::SUBTYPE_GET_USERS, 'user' => '5.6.7.8' ],
			true
		);
		[ $html ] = $this->executeSpecialPage( '', $cuRequest, null, $testCheckUser );

		$this->assertStringNotContainsString(
			'(checkuser-ip-results-suggestedinvestigations-notice-link',
			$html
		);
	}

	/** @dataProvider provideSubtypesForSINotice */
	public function testSINoticeShownForIPCheckWithOpenCases( string $checktype, string $subPage ): void {
		$this->enableSuggestedInvestigations();
		RequestContext::getMain()->setTitle( SpecialPage::getTitleFor( 'CheckUser' ) );

		$testCheckUser = $this->getTestCheckUser();
		$request = new FauxRequest(
			[ 'checktype' => $checktype, 'reason' => 'Test SI notice' ],
			true
		);
		[ $html ] = $this->executeSpecialPage( $subPage, $request, null, $testCheckUser );

		$this->assertStringContainsString(
			'(checkuser-ip-results-suggestedinvestigations-notice-link',
			$html
		);
		$this->assertStringContainsString( 'Special:SuggestedInvestigations', $html );
		$this->assertStringContainsString( self::$usernameTarget->getName(), $html );
	}

	public static function provideSubtypesForSINotice(): array {
		return [
			'Get users check on IP target' => [
				'checktype' => SpecialCheckUser::SUBTYPE_GET_USERS,
				'subPage' => '1.2.3.4',
			],
			'Get actions check on IP target' => [
				'checktype' => SpecialCheckUser::SUBTYPE_GET_ACTIONS,
				'subPage' => '1.2.3.4',
			],
		];
	}

	public function testSINoticeNotShownForGetActionsOnUsernameTarget(): void {
		$this->enableSuggestedInvestigations();
		RequestContext::getMain()->setTitle( SpecialPage::getTitleFor( 'CheckUser' ) );

		$testCheckUser = $this->getTestCheckUser();
		$request = new FauxRequest(
			[ 'checktype' => SpecialCheckUser::SUBTYPE_GET_ACTIONS, 'reason' => 'Test notice username' ],
			true
		);
		[ $html ] = $this->executeSpecialPage(
			self::$usernameTarget->getName(),
			$request,
			null,
			$testCheckUser
		);

		$this->assertStringNotContainsString(
			'(checkuser-ip-results-suggestedinvestigations-notice-link',
			$html
		);
	}

	private function assertLogExtractNotShown( string $html ): void {
		$this->assertCount(
			0,
			DOMCompat::querySelectorAll( DOMUtils::parseHTML( $html ), '.mw-checkuser-log-extract' ),
			'The log extract should not be shown'
		);
	}

	public function testLogExtractShownForTargetWithCheck(): void {
		$performer = $this->getTestCheckUser();

		/** @var CheckUserLogService $checkUserLogService */
		$checkUserLogService = $this->getServiceContainer()->get( 'CheckUserLogService' );
		$checkUserLogService->addLogEntry(
			$performer,
			'userips',
			'user',
			self::$usernameTarget->getName(),
			'Prior check',
			self::$usernameTarget->getId(),
		);
		$this->runDeferredUpdates();

		[ $html ] = $this->executeSpecialPage( self::$usernameTarget->getName(), performer: $performer );

		$extractHtml = $this->assertSelectorMatchesOneElementInNode(
			DOMUtils::parseHTML( $html ),
			'.mw-checkuser-log-extract',
			true
		);
		$this->assertStringContainsString(
			'(checkuserlog)',
			$extractHtml,
			'The log extract should have a heading'
		);
		$this->assertStringContainsString(
			'Prior check',
			$extractHtml,
			'The log extract should contain the prior check'
		);
		$this->assertStringNotContainsString(
			'(log-fulllog)',
			$extractHtml,
			'The link to the full log should not be shown when all entries are shown'
		);
	}

	public function testLogExtractFullLogLink(): void {
		/** @var CheckUserLogService $checkUserLogService */
		$checkUserLogService = $this->getServiceContainer()->get( 'CheckUserLogService' );
		$performer = $this->getTestUser( [ 'checkuser' ] )->getUser();

		for ( $i = 0; $i < 6; $i++ ) {
			$checkUserLogService->addLogEntry(
				$performer,
				'ipedits',
				'ip',
				'1.2.3.4',
				"Prior check $i"
			);
		}
		$this->runDeferredUpdates();

		[ $html ] = $this->executeSpecialPage( '1.2.3.4', performer: $performer );
		$doc = DOMUtils::parseHTML( $html );

		$this->assertCount(
			5,
			DOMCompat::querySelectorAll( $doc, '.mw-checkuser-log-extract li[data-mw-culogid]' ),
			'The log extract should show no more than 5 entries'
		);

		$footers = DOMCompat::querySelectorAll( $doc, '.mw-checkuser-log-extract .mw-logevent-footer' );
		$this->assertCount( 1, $footers, 'The link to the full log should be shown' );
		$footerHtml = DOMCompat::getOuterHTML( $footers[0] );
		$this->assertStringContainsString(
			'(log-fulllog)',
			$footerHtml,
			'The link to the full log should have the expected text'
		);
		$this->assertStringContainsString(
			SpecialPage::getTitleFor( 'CheckUserLog', '1.2.3.4' )->getLocalURL(),
			$footerHtml,
			'The link to the full log should link to Special:CheckUserLog for the target'
		);
	}

	public function testLogExtractNotShownWithoutCheckUserLogRight(): void {
		$this->setGroupPermissions( [
			'checkuser-without-log' => [ 'checkuser' => true, 'read' => true ],
		] );
		$performer = $this->getTestUser( [ 'checkuser-without-log' ] )->getUser();

		/** @var CheckUserLogService $checkUserLogService */
		$checkUserLogService = $this->getServiceContainer()->get( 'CheckUserLogService' );
		$checkUserLogService->addLogEntry(
			$performer,
			'userips',
			'user',
			self::$usernameTarget->getName(),
			'Prior check',
			self::$usernameTarget->getId(),
		);
		$this->runDeferredUpdates();

		[ $html ] = $this->executeSpecialPage( self::$usernameTarget->getName(), performer: $performer );
		$this->assertLogExtractNotShown( $html );
	}

	/**
	 * Verifies that one row exists in cu_log which has the expected properties
	 */
	private function verifyCheckUserLogEntryCreated(
		UserIdentity $expectedPerformer,
		string $expectedReason,
		string $expectedTarget,
		string $expectedLogType,
		?string $expectedUserAgent
	): void {
		$this->newSelectQueryBuilder()
			->select( [ 'actor_name', 'comment_text', 'cul_target_text', 'cul_type' ] )
			->from( 'cu_log' )
			->join( 'actor', null, 'actor_id=cul_actor' )
			->join( 'comment', null, 'comment_id=cul_reason_id' )
			->caller( __METHOD__ )
			->assertRowValue( [
				$expectedPerformer->getName(), $expectedReason, $expectedTarget, $expectedLogType,
			] );

		// Uses ::assertSame as ::assertRowValue would not distinguish between null and an empty string
		$this->assertSame(
			$expectedUserAgent,
			$this->newSelectQueryBuilder()
				->select( 'cul_user_agent' )
				->from( 'cu_log' )
				->where( [ 'cul_target_text' => $expectedTarget, 'cul_type' => $expectedLogType ] )
				->caller( __METHOD__ )
				->fetchField(),
			'The cul_user_agent column of the log entry is not as expected'
		);
	}

	public function addDBDataOnce(): void {
		$this->disableAutoCreateTempUser();
		$usernameTarget = $this->getTestUser();

		// Insert test edit(s) so that we get results in Special:CheckUser to look at.
		// More rigorous testing is done in the tests that target each check subtype pager.
		$request = RequestContext::getMain()->getRequest();
		$request->setIP( '1.2.3.4' );
		$request->setHeader( 'User-Agent', 'Testing user agent' );
		$testPage = $this->getNonexistingTestPage();
		$this->editPage(
			$testPage,
			'Test content',
			'Test summary',
			NS_MAIN,
			$usernameTarget->getAuthority()
		);
		$this->editPage(
			$testPage,
			'Test content2',
			'Test summary',
			NS_MAIN,
			$this->getServiceContainer()->getUserFactory()->newAnonymous( '1.2.3.4' )
		);
		$this->enableAutoCreateTempUser();
		$tempUser = $this->getServiceContainer()->getTempUserCreator()
			->create( null, new FauxRequest() )->getUser();
		$request->setHeader( 'User-Agent', 'Second testing user agent' );
		$this->editPage( $testPage, 'Test content3', 'Test summary', NS_MAIN, $tempUser );

		self::$usernameTarget = $usernameTarget->getUserIdentity();
		self::$tempAccountTarget = $tempUser;

		// Create an open SI case for the username target
		$this->enableSuggestedInvestigations();
		/** @var SuggestedInvestigationsCaseManagerService $caseManager */
		$caseManager = $this->getServiceContainer()
			->getService( 'CheckUserSuggestedInvestigationsCaseManager' );
		$caseManager->createCase(
			[ UserIdentityValue::newRegistered(
				self::$usernameTarget->getId(),
				self::$usernameTarget->getName()
			) ],
			[
				SuggestedInvestigationsSignalMatchResult::newPositiveResult(
					'TestSignal',
					'test-value',
					false
				),
			]
		);
	}
}
