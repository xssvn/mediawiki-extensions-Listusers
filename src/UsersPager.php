<?php

namespace MediaWiki\Extension\Listusers;

use MediaWiki\Cache\GenderCache;
use MediaWiki\Context\IContextSource;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\HookContainer\HookRunner;
use MediaWiki\Html\Html;
use MediaWiki\Linker\Linker;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\Linker\UserLinkRenderer;
use MediaWiki\Navigation\CodexPagerNavigationBuilder;
use MediaWiki\Page\LinkBatchFactory;
use MediaWiki\Pager\CodexTablePager;
use MediaWiki\Pager\IndexPager;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\TitleValue;
use MediaWiki\User\TempUser\TempUserConfig;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserGroupManager;
use MediaWiki\User\UserGroupMembership;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityValue;
use stdClass;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IResultWrapper;

class UsersPager extends CodexTablePager {

	public const NO_GROUP = 'none';
	public const LIMITS = [ 10, 25, 50 ];

	private const EXPRESSIONS = [
		'edits' => 'COALESCE(user_editcount, 0)',
		'joined' => "COALESCE(user_registration, '')",
	];

	private static int $shortcutThreshold = 2000;

	/** @inheritDoc */
	public $mDefaultDirection = IndexPager::DIR_DESCENDING;

	/** @var array<int,UserIdentity> */
	private array $users = [];
	/** @var array<int,array<string,UserGroupMembership>> */
	private array $memberships = [];
	/** @var array<int,true> */
	private array $blocked = [];
	/** @var array<int,stdClass> */
	private array $lastEdits = [];
	/** @var array<string,array<string,string>> */
	private array $groupLinks = [];
	/** @var array<string,string> */
	private array $labels = [];
	private readonly HookRunner $hookRunner;
	private readonly bool $canBlock;
	private readonly bool $canChangeRights;
	/** @var string[]|null */
	private ?array $hiddenUserIds = null;
	/** @var string[]|null */
	private ?array $candidates = null;
	private bool $neverEdited = false;
	private ?int $total = null;

	public function __construct(
		IContextSource $context,
		LinkRenderer $linkRenderer,
		private readonly LinkBatchFactory $linkBatchFactory,
		IConnectionProvider $dbProvider,
		private readonly UserGroupManager $userGroupManager,
		private readonly UserFactory $userFactory,
		private readonly UserLinkRenderer $userLinkRenderer,
		private readonly GenderCache $genderCache,
		private readonly TempUserConfig $tempUserConfig,
		HookContainer $hookContainer,
		/** @var string[]|null */
		private readonly ?array $groups,
		private readonly string $username,
		private readonly int $minEdits,
	) {
		$this->setContext( $context );
		$this->mDb = $dbProvider->getReplicaDatabase();
		if ( $this->getRequest()->getRawVal( 'sort' ) === 'user_name' ) {
			$this->mDefaultDirection = IndexPager::DIR_ASCENDING;
		}
		$this->setLimit( $this->getRequest()->getLimitOffsetForUser( $this->getUser(), self::LIMITS[0], '' )[0] );
		$this->hookRunner = new HookRunner( $hookContainer );
		$this->canBlock = $this->getAuthority()->isAllowed( 'block' );
		$this->canChangeRights = (bool)array_filter(
			$userGroupManager->getGroupsChangeableBy( $this->getAuthority() )
		);
		parent::__construct( $this->msg( 'listusers' )->text(), $context, $linkRenderer );
	}

	private function getConds(): array {
		$db = $this->mDb;
		// HideUserUtils is slow here because it checks every user separately
		$this->hiddenUserIds ??= $db->newSelectQueryBuilder()
			->select( 'bt_user' )
			->from( 'block' )
			->straightJoin( 'block_target', null, 'bl_target = bt_id' )
			->where( [ 'bl_deleted' => 1, $db->expr( 'bt_user', '!=', null ) ] )
			->caller( __METHOD__ )
			->fetchFieldValues();
		$conds = $this->hiddenUserIds ? [ $db->expr( 'user_id', '!=', $this->hiddenUserIds ) ] : [];

		if ( $this->username !== '' ) {
			$name = $db->getType() === 'mysql' ? 'CONVERT(user_name USING utf8mb4)' : 'user_name';
			$conds[] = "LOWER($name)" .
				$db->buildLike( $db->anyString(), mb_strtolower( $this->username ), $db->anyString() );
		}
		if ( $this->minEdits ) {
			$conds[] = $db->expr( 'user_editcount', '>=', $this->minEdits );
		}
		if ( $this->groups !== null ) {
			$members = $db->newSelectQueryBuilder()
				->select( 'ug_user' )
				->from( 'user_groups' )
				->where( $db->expr( 'ug_expiry', '=', null )->or( 'ug_expiry', '>=', $db->timestamp() ) )
				->caller( __METHOD__ );
			$any = [];
			if ( in_array( self::NO_GROUP, $this->groups, true ) ) {
				$any[] = 'user_id NOT IN (' . $members->getSQL() . ')';
			}
			$named = array_diff( $this->groups, [ self::NO_GROUP ] );
			if ( $named ) {
				$any[] = 'user_id IN (' . $members->andWhere( [ 'ug_group' => $named ] )->getSQL() . ')';
			}
			$conds[] = $db->makeList( $any, $db::LIST_OR );
		}

		return $conds;
	}

	public function getTotal(): int {
		$this->total ??= (int)$this->mDb->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'user' )
			->where( $this->getConds() )
			->caller( __METHOD__ )
			->fetchField();
		return $this->total;
	}

	/** @inheritDoc */
	public function getQueryInfo() {
		$fields = [ 'user_id', 'user_name', 'actor_id' ] + self::EXPRESSIONS;
		$conds = $this->getConds();
		if ( $this->neverEdited ) {
			$fields['last_edited'] = "''";
			$conds[] = "({$this->getLastEditSQL( 'rev_id' )}) IS NULL";
		} elseif ( $this->mSort === 'last_edited' ) {
			$fields['last_edited'] = "COALESCE(({$this->getLastEditSQL( 'rev_timestamp' )}), '')";
		}
		if ( $this->candidates !== null ) {
			$conds['actor_id'] = $this->candidates;
		}

		return [
			'tables' => [ 'user', 'actor' ],
			'fields' => $fields,
			'conds' => $conds,
			'join_conds' => [ 'actor' => [ 'LEFT JOIN', 'actor_user = user_id' ] ],
			'options' => $this->indexUsesAggregate() ? [ 'GROUP BY' => 'user_id' ] : [],
		];
	}

	/** @inheritDoc */
	public function reallyDoQuery( $offset, $limit, $order ) {
		if ( $this->mSort === 'last_edited' && $this->getTotal() > self::$shortcutThreshold ) {
			$result = $this->doShortcutQuery( (string)$offset, $limit, $order );
			if ( $result ) {
				return $result;
			}
		}
		return parent::reallyDoQuery( $offset, $limit, $order );
	}

	// returns null unless the result is certain to match the full query
	private function doShortcutQuery( string $offset, int $limit, bool $order ): ?IResultWrapper {
		$ascending = $order === self::QUERY_ASCENDING;
		$from = explode( '|', $offset )[0];

		if ( $from === '' && ( $ascending || $offset !== '' ) ) {
			if ( $this->minEdits ) {
				return null;
			}
			$this->neverEdited = true;
			$result = parent::reallyDoQuery( $offset, $limit, $order );
			$this->neverEdited = false;
			return !$ascending || $result->numRows() >= $limit ? $result : null;
		}

		// anyone whose last edit is in this range has to be among its authors
		$size = min( 100 * $limit, 5000 );
		$query = $this->mDb->newSelectQueryBuilder()
			->select( [ 'rev_actor', 'rev_timestamp' ] )
			->from( 'revision' )
			->where( $this->mDb->bitAnd( 'rev_deleted', RevisionRecord::DELETED_USER ) . ' = 0' )
			->orderBy( 'rev_timestamp', $ascending ? 'ASC' : 'DESC' )
			->limit( $size )
			->caller( __METHOD__ );
		if ( $from !== '' ) {
			$query->andWhere( $this->mDb->expr( 'rev_timestamp', $ascending ? '>=' : '<=', $from ) );
		}
		$actors = [];
		$end = '';
		$revisions = $query->fetchResultSet();
		$enough = $offset === '' && !$this->minEdits && $this->username === '' ? 3 * $limit : $size;
		foreach ( $revisions as $row ) {
			$actors[$row->rev_actor] = true;
			$end = $row->rev_timestamp;
			if ( count( $actors ) === $enough ) {
				break;
			}
		}
		if ( count( $actors ) < $limit ) {
			return null;
		}

		$this->candidates = array_keys( $actors );
		$result = parent::reallyDoQuery( $offset, $limit, $order );
		$this->candidates = null;
		if ( $result->numRows() < $limit ) {
			return null;
		}
		if ( $revisions->numRows() === $size || count( $actors ) === $enough ) {
			// more users may share the timestamp at the cutoff
			$result->seek( $limit - 1 );
			$last = $result->fetchObject()->last_edited;
			$result->rewind();
			if ( $ascending ? $last >= $end : $last <= $end ) {
				return null;
			}
		}
		return $result;
	}

	private function getLastEditSQL( string $field ): string {
		// MAX() would read every revision of the user because of rev_deleted
		return $this->mDb->newSelectQueryBuilder()
			->select( "last_rev.$field" )
			->from( 'revision', 'last_rev' )
			->where( [
				'last_rev.rev_actor = actor_id',
				$this->mDb->bitAnd( 'last_rev.rev_deleted', RevisionRecord::DELETED_USER ) . ' = 0',
			] )
			->orderBy( [ 'last_rev.rev_timestamp', 'last_rev.rev_id' ], 'DESC' )
			->limit( 1 )
			->caller( __METHOD__ )
			->getSQL();
	}

	/** @inheritDoc */
	public function getIndexField() {
		return [ [ $this->mSort, 'user_id' ] ];
	}

	protected function indexUsesAggregate(): bool {
		return $this->mSort === 'last_edited';
	}

	/** @inheritDoc */
	protected function getOffsetCondsAndSortOptions( $offset, int $limit, bool $order ): array {
		$indexField = $this->mIndexField;
		$this->mIndexField = [ self::EXPRESSIONS[$this->mSort] ?? $this->mSort, 'user_id' ];
		$result = parent::getOffsetCondsAndSortOptions( $offset, $limit, $order );
		$this->mIndexField = $indexField;
		return $result;
	}

	protected function adjustQueryStringOffsets( array &$offsets ): void {
		foreach ( [ self::EXPRESSIONS['edits'], 'user_id' ] as $field ) {
			if ( isset( $offsets[$field] ) ) {
				$offsets[$field] = (int)$offsets[$field];
			}
		}
	}

	/** @inheritDoc */
	public function getDefaultQuery() {
		return array_diff_key( parent::getDefaultQuery(), [ 'action' => true ] );
	}

	/** @inheritDoc */
	public function getDefaultSort() {
		return 'last_edited';
	}

	/** @inheritDoc */
	protected function isFieldSortable( $field ) {
		return $field !== 'groups';
	}

	/** @inheritDoc */
	protected function getFieldNames() {
		return [
			'user_name' => $this->msg( 'listusers-ext-col-user' )->text(),
			'groups' => $this->msg( 'listusers-ext-groups' )->text(),
			'edits' => $this->msg( 'listusers-ext-col-edits' )->text(),
			'joined' => $this->msg( 'listusers-ext-col-joined' )->text(),
			'last_edited' => $this->msg( 'listusers-ext-col-last-edited' )->text(),
		];
	}

	protected function doBatchLookups() {
		$userIds = [];
		$actorIds = [];
		foreach ( $this->mResult as $row ) {
			$userIds[] = (int)$row->user_id;
			$actorIds[] = (int)$row->actor_id;
		}

		$batch = $this->linkBatchFactory->newLinkBatch()->setCaller( __METHOD__ );
		$users = User::newQueryBuilder( $this->mDb )
			->where( [ 'user_id' => $userIds ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		foreach ( $users as $row ) {
			$this->users[(int)$row->user_id] = $this->userFactory->newFromRow( $row );
		}
		foreach ( $this->mResult as $row ) {
			// User cannot load users without an actor
			$this->users[(int)$row->user_id] ??= new UserIdentityValue( (int)$row->user_id, $row->user_name );
			$batch->addUser( $this->users[(int)$row->user_id] );
		}

		$memberships = $this->userGroupManager->newQueryBuilder( $this->mDb )
			->where( [ 'ug_user' => $userIds ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		foreach ( $memberships as $row ) {
			$membership = $this->userGroupManager->newGroupMembershipFromRow( $row );
			if ( !$membership->isExpired() ) {
				$this->memberships[(int)$row->ug_user][$row->ug_group] = $membership;
			}
		}

		$this->blocked = array_fill_keys( $this->mDb->newSelectQueryBuilder()
			->select( 'bt_user' )
			->from( 'block_target' )
			->join( 'block', null, 'bl_target = bt_id' )
			->where( [
				'bt_user' => $userIds,
				'bl_sitewide' => 1,
				$this->mDb->expr( 'bl_expiry', '>=', $this->mDb->timestamp() ),
			] )
			->caller( __METHOD__ )
			->fetchFieldValues(), true );

		$edits = $this->mDb->newSelectQueryBuilder()
			->select( [ 'actor_id', 'rev_id', 'rev_timestamp', 'page_namespace', 'page_title' ] )
			->from( 'actor' )
			->join( 'revision', null, "rev_id = ({$this->getLastEditSQL( 'rev_id' )})" )
			->join( 'page', null, 'page_id = rev_page' )
			->where( [ 'actor_id' => $actorIds ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		foreach ( $edits as $row ) {
			$this->lastEdits[(int)$row->actor_id] = $row;
		}

		$batch->execute();
	}

	/** @inheritDoc */
	public function formatValue( $name, $value ) {
		$row = $this->getCurrentRow();
		return match ( $name ) {
			'user_name' => $this->formatUser( $row ),
			'groups' => $this->formatGroups( $row ),
			'edits' => htmlspecialchars( $this->getLanguage()->formatNum( (int)$value ) ),
			'joined' => $value === '' ? '' :
				htmlspecialchars( $this->getLanguage()->userDate( $value, $this->getUser() ) ),
			'last_edited' => $this->formatLastEdit( $row ),
		};
	}

	private function formatGroups( stdClass $row ): string {
		$user = $this->users[(int)$row->user_id];
		$gender = $this->genderCache->getGenderOf( $user, __METHOD__ );
		$implicit = array_diff( $this->userGroupManager->getUserImplicitGroups( $user ), [ '*' ] );
		$groups = ( $this->memberships[$user->getId()] ?? [] ) + array_fill_keys( $implicit, null );
		$links = [];
		foreach ( $groups as $group => $membership ) {
			if ( $membership?->getExpiry() ) {
				$links[] = UserGroupMembership::getLinkHTML( $membership, $this->getContext(), $user->getName() );
			} else {
				$this->groupLinks[$group][$gender] ??=
					UserGroupMembership::getLinkHTML( $group, $this->getContext(), $user->getName() );
				$links[] = $this->groupLinks[$group][$gender];
			}
		}
		return $this->getLanguage()->commaList( $links );
	}

	private function getLabel( string $key ): string {
		$this->labels[$key] ??= $this->msg( $key )->text();
		return $this->labels[$key];
	}

	private function formatUser( stdClass $row ): string {
		$user = $this->users[(int)$row->user_id];
		$name = $user->getName();
		$linkRenderer = $this->getLinkRenderer();

		$tools = [ $linkRenderer->makeLink(
			new TitleValue( NS_USER_TALK, strtr( $name, ' ', '_' ) ),
			$this->getLabel( 'talkpagelinktext' ),
			[ 'class' => 'mw-usertoollinks-talk' ]
		) ];
		if ( !$this->tempUserConfig->isTempName( $name ) ) {
			$tools[] = $linkRenderer->makeKnownLink(
				SpecialPage::getTitleValueFor( 'Contributions', $name ),
				$this->getLabel( 'contribslink' ),
				[ 'class' => 'mw-usertoollinks-contribs' .
					( (int)$row->edits ? '' : ' mw-usertoollinks-contribs-no-edits' ) ]
			);
		}
		if ( $this->canBlock ) {
			$tools[] = $linkRenderer->makeKnownLink(
				SpecialPage::getTitleValueFor( 'Block', $name ),
				$this->getLabel( 'blocklink' ),
				[ 'class' => 'mw-usertoollinks-block' ]
			);
		}
		$this->hookRunner->onUserToolLinksEdit( $user->getId(), $name, $tools );
		if ( $this->canChangeRights ) {
			$tools[] = $linkRenderer->makeKnownLink(
				SpecialPage::getTitleValueFor( 'Userrights', $name ),
				$this->getLabel( 'listusers-ext-rights' )
			);
		}

		return $this->userLinkRenderer->userLink( $user, $this->getContext() ) .
			Linker::renderUserToolLinksArray( $tools, false ) .
			( isset( $this->blocked[$user->getId()] )
				? ' ' . Html::element( 'span', [ 'class' => 'listusers-blocked' ],
					$this->msg( 'listusers-blocked', $name )->text() )
				: '' );
	}

	private function formatLastEdit( stdClass $row ): string {
		$edit = $this->lastEdits[(int)$row->actor_id] ?? null;
		if ( !$edit ) {
			return '';
		}
		$page = new TitleValue( (int)$edit->page_namespace, $edit->page_title );
		$linkRenderer = $this->getLinkRenderer();
		return $linkRenderer->makeKnownLink(
			$page, $this->getLanguage()->userTimeAndDate( $edit->rev_timestamp, $this->getUser() )
		) . Html::rawElement( 'small', [], $linkRenderer->makeKnownLink(
			$page, $this->getLabel( 'diff' ), [], [ 'diff' => 'prev', 'oldid' => $edit->rev_id ]
		) );
	}

	protected function createNavigationBuilder(): CodexPagerNavigationBuilder {
		// the limit form in core drops array parameters like group
		$builder = new class( $this->getContext(), $this->getDefaultQuery() ) extends CodexPagerNavigationBuilder {
			public function getLimitForm(): string {
				return '';
			}
		};
		return $builder->setNavClass( $this->getNavClass() );
	}
}
