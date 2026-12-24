<?php

namespace MediaWiki\Extension\Listusers;

use MediaWiki\Block\HideUserUtils;
use MediaWiki\Cache\GenderCache;
use MediaWiki\Html\Html;
use MediaWiki\Html\TemplateParser;
use MediaWiki\Language\Language;
use MediaWiki\Linker\UserLinkRenderer;
use MediaWiki\MainConfigNames;
use MediaWiki\Page\LinkBatchFactory;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Specials\SpecialListUsers as CoreSpecialListUsers;
use MediaWiki\User\TempUser\TempUserConfig;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserGroupManager;
use MediaWiki\User\UserIdentityLookup;
use Wikimedia\Rdbms\IConnectionProvider;

class SpecialListUsers extends CoreSpecialListUsers {

	private const EDIT_OPTIONS = [ 0, 1, 5, 10, 20, 50, 100 ];

	public function __construct(
		private readonly LinkBatchFactory $linkBatchFactory,
		private readonly IConnectionProvider $dbProvider,
		private readonly UserGroupManager $userGroupManager,
		UserIdentityLookup $userIdentityLookup,
		HideUserUtils $hideUserUtils,
		private readonly TempUserConfig $tempUserConfig,
		private readonly UserLinkRenderer $userLinkRenderer,
		private readonly Language $contentLanguage,
		private readonly UserFactory $userFactory,
		private readonly GenderCache $genderCache,
	) {
		parent::__construct(
			$linkBatchFactory, $dbProvider, $userGroupManager, $userIdentityLookup, $hideUserUtils, $tempUserConfig
		);
	}

	/** @inheritDoc */
	public function execute( $par ) {
		if ( $this->including() ) {
			parent::execute( $par );
			return;
		}

		$this->setHeaders();

		$request = $this->getRequest();
		$allGroups = $this->userGroupManager->listAllGroups();
		$groups = $request->getArray( 'group', [] );
		$username = $request->getText( 'username' );

		[ $first, $second ] = explode( '/', $par ?? '', 2 ) + [ '', '' ];
		if ( in_array( $first, [ ...$allGroups, '*', 'user' ], true ) ) {
			$groups = $groups ?: [ $first ];
			$username = $username ?: $second;
		} else {
			$username = $username ?: $first;
		}

		$options = [ UsersPager::NO_GROUP, ...$allGroups ];
		$groups = array_values( array_intersect( $options, $groups ) ) ?: $options;
		$username = $this->contentLanguage->ucfirst( trim( strtr( $username, '_', ' ' ) ) );
		$minEdits = max( 0, $request->getInt( 'edits' ) );

		$pager = new UsersPager(
			$this->getContext(),
			$this->getLinkRenderer(),
			$this->linkBatchFactory,
			$this->dbProvider,
			$this->userGroupManager,
			$this->userFactory,
			$this->userLinkRenderer,
			$this->genderCache,
			$this->tempUserConfig,
			$this->getHookContainer(),
			count( $groups ) === count( $options ) ? null : $groups,
			$username,
			$minEdits,
		);

		$out = $this->getOutput();
		$render = $request->getRawVal( 'action' ) === 'render';
		if ( $render ) {
			$out->setArticleBodyOnly( true );
		} else {
			$this->outputHeader();
			$out->addModules( 'ext.listusers' );
			$out->addModuleStyles( [ 'ext.listusers.styles', 'mediawiki.interface.helpers.styles' ] );
			$out->addHTML( $this->getForm( $allGroups, $groups, $username, $minEdits, $pager->getLimit() ) );
			$out->addHTML( Html::openElement( 'div', [ 'class' => 'listusers-results', 'tabindex' => '-1' ] ) );
		}
		$out->addHTML( Html::element( 'h2', [],
			$this->msg( 'listusers-ext-results' )->numParams( $pager->getTotal() )->text()
		) );
		$out->addParserOutputContent( $pager->getFullOutput(), ParserOptions::newFromContext( $this->getContext() ) );
		if ( !$render ) {
			$out->addHTML( Html::closeElement( 'div' ) );
		}
	}

	private function getForm(
		array $allGroups, array $selected, string $username, int $minEdits, int $limit
	): string {
		$lang = $this->getLanguage();

		$names = [];
		foreach ( $allGroups as $group ) {
			$names[$group] = $lang->getGroupName( $group );
		}
		asort( $names );

		$db = $this->dbProvider->getReplicaDatabase();
		$counts = $db->newSelectQueryBuilder()
			->select( [ 'ug_group', 'members' => 'COUNT(*)' ] )
			->from( 'user_groups' )
			->where( $db->expr( 'ug_expiry', '=', null )->or( 'ug_expiry', '>=', $db->timestamp() ) )
			->groupBy( 'ug_group' )
			->caller( __METHOD__ )
			->fetchResultSet();
		$members = [];
		foreach ( $counts as $row ) {
			$members[$row->ug_group] = (int)$row->members;
		}

		$groups = [ [
			'value' => UsersPager::NO_GROUP,
			'name' => $this->msg( 'listusers-ext-no-group' )->text(),
			'checked' => in_array( UsersPager::NO_GROUP, $selected, true ),
		] ];
		foreach ( $names as $group => $name ) {
			$count = $members[$group] ?? 0;
			$groups[] = [
				'value' => $group,
				'name' => $name,
				'id' => $this->msg( 'parentheses' )->plaintextParams( $group )->text(),
				'count' => $this->msg( 'listusers-ext-group-count' )->numParams( $count )->params( $count )->text(),
				'checked' => in_array( $group, $selected, true ),
			];
		}

		$limits = array_unique( [ ...UsersPager::LIMITS, $limit ] );
		sort( $limits );
		$editOptions = array_unique( [ ...self::EDIT_OPTIONS, $minEdits ] );
		sort( $editOptions );

		return ( new TemplateParser( __DIR__ . '/../templates' ) )->processTemplate( 'Form', [
			'action' => $this->getConfig()->get( MainConfigNames::Script ),
			'title' => $this->getPageTitle()->getPrefixedDBkey(),
			'groups' => $groups,
			'username' => $username,
			'limits' => array_map( fn ( $value ) => [
				'value' => $value,
				'label' => $this->msg( 'listusers-ext-limit-option' )->numParams( $value )->text(),
				'selected' => $value === $limit,
			], $limits ),
			'edits' => array_map( fn ( $value ) => [
				'value' => $value,
				'label' => $value
					? $this->msg( 'listusers-ext-contributed-option' )->numParams( $value )->params( $value )->text()
					: $this->msg( 'listusers-ext-contributed-all' )->text(),
				'selected' => $value === $minEdits,
			], $editOptions ),
			'msg-groups' => $this->msg( 'listusers-ext-groups' )->text(),
			'msg-toggle' => $this->msg( 'listusers-ext-deselect-all' )->text(),
			'msg-limit' => $this->msg( 'listusers-ext-limit' )->text(),
			'msg-username' => $this->msg( 'listusers-ext-username' )->text(),
			'msg-contributed' => $this->msg( 'listusers-ext-contributed' )->text(),
			'msg-submit' => $this->msg( 'listusers-submit' )->text(),
		] );
	}
}
