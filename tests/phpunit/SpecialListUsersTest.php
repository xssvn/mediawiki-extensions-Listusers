<?php

namespace MediaWiki\Extension\Listusers\Tests;

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Listusers\UsersPager;
use MediaWiki\MainConfigNames;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use Wikimedia\TestingAccessWrapper;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group Database
 * @covers \MediaWiki\Extension\Listusers\SpecialListUsers
 * @covers \MediaWiki\Extension\Listusers\UsersPager
 */
class SpecialListUsersTest extends MediaWikiIntegrationTestCase {

	private const USERS = [
		'LuAda' => [ [ 'sysop', 'bot' ], 30, '20260103000000', '20250301000000' ],
		'LuBob' => [ [ 'bot' ], 5, '20260105000000', null ],
		'LuCid' => [ [], 100, '20260101000000', '20250501000000' ],
		'LuDee' => [ [], 0, null, '20250501000000' ],
		'LuEve' => [ [], 0, null, '20250101000000' ],
	];

	public function addDBDataOnce() {
		$groupManager = $this->getServiceContainer()->getUserGroupManager();
		foreach ( self::USERS as $name => [ $groups, $count, $timestamp, $joined ] ) {
			$user = $this->getServiceContainer()->getUserFactory()->newFromName( $name );
			$user->addToDatabase();
			foreach ( $groups as $group ) {
				$groupManager->addUserToGroup( $user, $group );
			}
			if ( $timestamp ) {
				$revId = $this->editPage( "Page of $name", 'x', '', NS_MAIN, $user )->getNewRevision()->getId();
				$this->getDb()->newUpdateQueryBuilder()->update( 'revision' )
					->set( [ 'rev_timestamp' => $this->getDb()->timestamp( $timestamp ) ] )
					->where( [ 'rev_id' => $revId ] )->caller( __METHOD__ )->execute();
			}
			$this->getDb()->newUpdateQueryBuilder()->update( 'user' )
				->set( [
					'user_editcount' => $count,
					'user_registration' => $joined ? $this->getDb()->timestamp( $joined ) : null,
				] )
				->where( [ 'user_id' => $user->getId() ] )->caller( __METHOD__ )->execute();
		}
	}

	protected function setUp(): void {
		parent::setUp();
		TestingAccessWrapper::newFromClass( UsersPager::class )->shortcutThreshold = 0;
	}

	private function render( array $query = [], ?string $par = null ): string {
		$context = new RequestContext();
		$context->setRequest( new FauxRequest( $query + [ 'username' => 'Lu' ] ) );
		$context->setTitle( Title::makeTitle( NS_SPECIAL, 'ListUsers' ) );
		$context->setLanguage( 'qqx' );
		$page = $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'Listusers' );
		$page->setContext( $context );
		$page->execute( $par );
		return $context->getOutput()->getHTML();
	}

	private function names( string $html ): array {
		preg_match_all( '/<td class="cdx-table-pager__col--user_name.*?<bdi>(.*?)<\/bdi>/s', $html, $matches );
		return $matches[1];
	}

	/** @dataProvider provideFilters */
	public function testFilters( array $query, ?string $par, array $expected ) {
		$html = $this->render( $query, $par );
		$this->assertSame( $expected, $this->names( $html ) );
		$this->assertStringContainsString( '(listusers-ext-results: ' . count( $expected ) . ')', $html );
	}

	public static function provideFilters(): array {
		$all = [ 'LuBob', 'LuAda', 'LuCid', 'LuEve', 'LuDee' ];
		return [
			'latest edit first' => [ [], null, $all ],
			'one group' => [ [ 'group' => [ 'sysop' ] ], null, [ 'LuAda' ] ],
			'overlapping groups' => [ [ 'group' => [ 'sysop', 'bot' ] ], null, [ 'LuBob', 'LuAda' ] ],
			'no group' => [ [ 'group' => [ 'none' ] ], null, [ 'LuCid', 'LuEve', 'LuDee' ] ],
			'no group or sysop' => [
				[ 'group' => [ 'none', 'sysop' ] ], null, [ 'LuAda', 'LuCid', 'LuEve', 'LuDee' ]
			],
			'core style group' => [ [ 'group' => 'sysop' ], null, [ 'LuAda' ] ],
			'unknown group' => [ [ 'group' => [ 'nope' ] ], null, $all ],
			'group subpage' => [ [], 'sysop', [ 'LuAda' ] ],
			'everyone subpage' => [ [], 'user', $all ],
			'user subpage' => [ [ 'username' => '' ], 'luAda', [ 'LuAda' ] ],
			'minimum edits' => [ [ 'edits' => 30 ], null, [ 'LuAda', 'LuCid' ] ],
			'sort by edits' => [
				[ 'sort' => 'edits', 'desc' => 1 ], null, [ 'LuCid', 'LuAda', 'LuBob', 'LuEve', 'LuDee' ]
			],
			'newest first' => [
				[ 'sort' => 'joined' ], null, [ 'LuDee', 'LuCid', 'LuAda', 'LuEve', 'LuBob' ]
			],
			'sort by name' => [
				[ 'sort' => 'user_name', 'asc' => 1 ], null, [ 'LuAda', 'LuBob', 'LuCid', 'LuDee', 'LuEve' ]
			],
			'part of a name in any case' => [ [ 'username' => 'UaD' ], null, [ 'LuAda' ] ],
			'no match' => [ [ 'username' => 'Lu%' ], null, [] ],
		];
	}

	public function testFormReflectsRequest() {
		$html = $this->render( [ 'group' => [ 'bot' ], 'edits' => 5, 'limit' => 25 ] );
		$this->assertMatchesRegularExpression( '/value="bot" checked/', $html );
		$this->assertDoesNotMatchRegularExpression( '/value="(none|sysop)" checked/', $html );
		$this->assertStringContainsString(
			'<small>(parentheses: bot)</small> <small>(listusers-ext-group-count: 2, 2)</small>', $html
		);
		$this->assertStringContainsString( '<option value="5" selected>', $html );
		$this->assertStringContainsString( '<option value="25" selected>', $html );
	}

	public function testPartialResponse() {
		$query = [ 'limit' => 2, 'group' => [ 'none' ] ];
		$partial = $this->render( $query + [ 'action' => 'render' ] );
		$this->assertStringNotContainsString( '<form', $partial );
		$this->assertStringNotContainsString( 'action=render', $partial );
		$this->assertStringContainsString( $partial, $this->render( $query ) );
	}

	/** @dataProvider provideSorts */
	public function testPaging( string $sort ) {
		$query = [ 'sort' => $sort, 'desc' => 1, 'group' => [ 'none', 'bot' ], 'username' => '' ];
		$expected = $this->names( $this->render( $query + [ 'limit' => 50 ] ) );
		$this->assertSame( [], array_diff( array_keys( self::USERS ), $expected ) );

		$this->assertSame( array_chunk( $expected, 2 ), $this->walk( $query + [ 'limit' => 2 ], 'next' ) );

		$backwards = $this->walk( $query + [ 'limit' => 2, 'dir' => 'prev' ], 'prev' );
		$this->assertSame( $expected, array_merge( ...array_reverse( $backwards ) ) );
	}

	private function walk( array $query, string $rel ): array {
		$pages = [];
		do {
			$html = $this->render( $query );
			$pages[] = $this->names( $html );
			$more = preg_match( "/href=\"([^\"]*)\" rel=\"$rel\"/", $html, $match );
			if ( $more ) {
				$query = wfCgiToArray( parse_url( html_entity_decode( $match[1] ), PHP_URL_QUERY ) );
			}
		} while ( $more && count( $pages ) < 25 );
		return $pages;
	}

	public static function provideSorts(): array {
		return [ [ 'last_edited' ], [ 'edits' ], [ 'user_name' ], [ 'joined' ] ];
	}

	public function testGroupsColumn() {
		$this->overrideConfigValue( MainConfigNames::Autopromote, [ 'veteran' => [ APCOND_EDITCOUNT, 30 ] ] );
		$column = function ( string $name ): string {
			preg_match( '/<td class="cdx-table-pager__col--groups.*?<\/td>/s',
				$this->render( [ 'username' => $name ] ), $match );
			return trim( strip_tags( $match[0] ) );
		};

		$ada = $column( 'LuAda' );
		foreach ( [ 'sysop', 'bot', 'veteran', 'user' ] as $group ) {
			$this->assertStringContainsString( "(group-$group-member: LuAda)", $ada );
		}
		$this->assertSame( '(group-user-member: LuDee)', $column( 'LuDee' ) );

		$services = $this->getServiceContainer();
		$services->getUserGroupManager()->addUserToGroup(
			$services->getUserFactory()->newFromName( 'LuDee' ), 'bot', '20990101000000'
		);
		$this->assertStringContainsString( '(group-membership-link-with-expiry: ', $column( 'LuDee' ) );
	}

	public function testUserWithoutActor() {
		$this->getDb()->newDeleteQueryBuilder()->deleteFrom( 'actor' )
			->where( [ 'actor_name' => 'LuEve' ] )->caller( __METHOD__ )->execute();
		$this->assertContains( 'LuEve', $this->names( $this->render() ) );
	}

	public function testHiddenAuthorIsNotRevealed() {
		$this->getDb()->newUpdateQueryBuilder()->update( 'revision' )
			->set( [ 'rev_deleted' => RevisionRecord::DELETED_USER ] )
			->where( [ 'rev_page' => Title::makeTitle( NS_MAIN, 'Page of LuBob' )->getArticleID() ] )
			->caller( __METHOD__ )->execute();

		$html = $this->render( [ 'username' => 'LuBob' ] );
		$this->assertSame( [ 'LuBob' ], $this->names( $html ) );
		$this->assertStringNotContainsString( 'Page_of_LuBob', $html );
	}

	/** @dataProvider provideBlocks */
	public function testBlockedMarker( string $expiry, array $options, bool $expected ) {
		$services = $this->getServiceContainer();
		$this->assertStatusGood( $services->getBlockUserFactory()->newBlockUser(
			$services->getUserFactory()->newFromName( 'LuDee' ),
			$this->getTestSysop()->getAuthority(),
			$expiry, '', $options
		)->placeBlockUnsafe() );
		ConvertibleTimestamp::setFakeTime( time() + 7200 );

		$html = $this->render();
		$this->assertSame( (int)$expected, substr_count( $html, 'class="listusers-blocked"' ) );
		$this->assertSame( $expected, str_contains( $html, '(listusers-blocked: LuDee)' ) );
	}

	public static function provideBlocks(): array {
		return [
			'infinite' => [ 'infinity', [], true ],
			'temporary' => [ '1 day', [], true ],
			'expired' => [ '1 hour', [], false ],
			'partial' => [ 'infinity', [ 'isPartial' => true, 'isCreateAccountBlocked' => true ], false ],
		];
	}

	public function testHiddenUserIsExcluded() {
		$services = $this->getServiceContainer();
		$this->assertStatusGood( $services->getBlockUserFactory()->newBlockUser(
			$services->getUserFactory()->newFromName( 'LuDee' ),
			$this->getTestUser( [ 'sysop', 'suppress' ] )->getAuthority(),
			'infinity', '', [ 'isHideUser' => true ]
		)->placeBlockUnsafe() );

		$this->assertNotContains( 'LuDee', $this->names( $this->render() ) );
	}
}
