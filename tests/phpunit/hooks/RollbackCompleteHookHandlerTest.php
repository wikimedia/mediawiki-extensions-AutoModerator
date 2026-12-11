<?php

declare( strict_types = 1 );

namespace MediaWiki\Extension\AutoModerator\Tests\Hooks;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\AutoModerator\Hooks\RollbackCompleteHookHandler;
use MediaWiki\Extension\AutoModerator\TalkPageMessageSender;
use MediaWiki\Extension\AutoModerator\Util;
use MediaWiki\Language\Language;
use MediaWiki\Page\WikiPage;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\RevisionStore;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\UserGroupManager;
use MediaWiki\User\UserIdentity;
use MediaWikiIntegrationTestCase;

/**
 * @group AutoModerator
 * @group Database
 * @covers \MediaWiki\Extension\AutoModerator\Hooks\RollbackCompleteHookHandler
 */
class RollbackCompleteHookHandlerTest extends MediaWikiIntegrationTestCase {

	private function prepareMocks( bool $needsWikiPage, ?array $revSpec, ?array $rollbackRevisionSpec ): array {
		if ( $needsWikiPage ) {
			$title = $this->createMock( Title::class );
			$title->method( 'getPrefixedText' )->willReturn( 'RollbackCompleteHookHandlerTest' );
			$wikiPage = $this->createMock( WikiPage::class );
			$wikiPage->method( 'getId' )->willReturn( 1 );
			$wikiPage->method( 'getNamespace' )->willReturn( NS_MAIN );
			$wikiPage->method( 'getTitle' )->willReturn( $title );
		} else {
			$wikiPage = null;
		}

		if ( $revSpec !== null ) {
			$rev = $this->createMock( RevisionRecord::class );
			if ( array_key_exists( 'id', $revSpec ) ) {
				$rev->method( 'getId' )->willReturn( $revSpec['id'] );
			}
			if ( array_key_exists( 'parentId', $revSpec ) ) {
				$rev->method( 'getParentId' )->willReturn( $revSpec['parentId'] );
			}
			if ( array_key_exists( 'user', $revSpec ) ) {
				$userId = $revSpec['user'];

				$user = $this->createMock( UserIdentity::class );
				$user->method( 'getId' )->willReturn( $userId );
				$user->method( 'getName' )->willReturn( 'Example' );
				$user->method( 'isRegistered' )->willReturn( $userId !== 0 );

				$rev->method( 'getUser' )->willReturn( $user );
			}
			if ( $revSpec['slot'] ?? false ) {
				$mockSlotRecord = $this->createMock( SlotRecord::class );
				$mockSlotRecord->method( 'getModel' )->willReturn( "wikitext" );
				$rev->method( 'getSlot' )->willReturn( $mockSlotRecord );
			}
		} else {
			$rev = null;
		}

		if ( $rollbackRevisionSpec !== null ) {
			$rollbackRevision = $this->createMock( RevisionRecord::class );
			if ( array_key_exists( 'id', $rollbackRevisionSpec ) ) {
				$rollbackRevision->method( 'getId' )->willReturn( $rollbackRevisionSpec['id'] );
			}
			if ( array_key_exists( 'parentId', $rollbackRevisionSpec ) ) {
				$rollbackRevision->method( 'getParentId' )->willReturn( $rollbackRevisionSpec['parentId'] );
			}
			if ( $rollbackRevisionSpec['slot'] ?? false ) {
				$mockSlotRecord = $this->createMock( SlotRecord::class );
				$mockSlotRecord->method( 'getModel' )->willReturn( "wikitext" );
				$rollbackRevision->method( 'getSlot' )->willReturn( $mockSlotRecord );
			}
			$wikiPage->method( 'getRevisionRecord' )->willReturn( $rollbackRevision );
		} else {
			$rollbackRevision = null;
		}

		return [ $wikiPage, $rev, $rollbackRevision ];
	}

	public static function provideOnRollbackComplete(): array {
		$revSpec = [
			'id' => 999,
			'parentId' => 998,
			'user' => 1234,
			'slot' => true,
		];

		$rollbackRevisionSpec = [
			'id' => 1000,
			'parentId' => 999,
			'slot' => true,
		];

		return [
			[ true, $revSpec, $rollbackRevisionSpec ]
		];
	}

	public static function provideOnRollbackCompleteNotRegistered(): array {
		$revSpec = [
			'id' => 999,
			'parentId' => 998,
			'user' => 0,
			'slot' => true,
		];

		$rollbackRevisionSpec = [
			'id' => 1000,
			'parentId' => 999,
			'slot' => true,
		];

		return [
			[ true, $revSpec, $rollbackRevisionSpec ]
		];
	}

	/**
	 * @dataProvider provideOnRollbackComplete
	 */
	public function testOnRollbackComplete(
		bool $needsWikiPage, ?array $revSpec, ?array $rollbackRevisionSpec
	) {
		[ $wikiPage, $rev, $rollbackRevision ] = $this->prepareMocks( $needsWikiPage, $revSpec, $rollbackRevisionSpec );

		$jobQueueGroup = $this->getServiceContainer()->getJobQueueGroup();
		$revisionStore = $this->createMock( RevisionStore::class );
		$revisionStore->method( 'getRevisionById' )->willReturn( $rev );

		$config = new HashConfig( [
			'AutoModeratorEnableRevisionCheck' => true,
			'AutoModeratorUsername' => 'AutoModerator',
			'AutoModeratorRevertTalkPageMessageEnabled' => true,
			'AutoModeratorRevertTalkPageMessageRegisteredUsersOnly' => false,
			'AutoModeratorFalsePositivePageTitle' => 'RollbackComplete',
			'AutoModeratorMultilingualConfigEnableMultilingual' => false,
			'DisableAnonTalk' => false,
			'AutoModeratorWikiId' => 'enwiki',
			'OresModels' => [
				'revertrisklanguageagnostic' => [ 'enabled' => false, 'namespaces' => [ 0 ] ]
			],
			'TranslateNumerals' => false,
			'AutoModeratorMultiLingualRevertRisk' => false,
		] );
		$userGroupManager = $this->createMock( UserGroupManager::class );
		$titleFactory = $this->createMock( TitleFactory::class );
		$titleFactory->method( 'newFromText' )->willReturn( $this->createMock( Title::class ) );

		$talkPageMessageSender = new TalkPageMessageSender(
			$revisionStore,
			$config,
			$jobQueueGroup,
			$titleFactory,
			$this->getServiceContainer()->getContentLanguage()
		);
		$user = Util::getAutoModeratorUser( $config, $userGroupManager );

		( new RollbackCompleteHookHandler( $userGroupManager, $config,
			$talkPageMessageSender, $this->getServiceContainer()->getUserIdentityUtils() ) )
			->onRollbackComplete( $wikiPage, $user, $rev, $rev );

		$actual = $jobQueueGroup->get( 'AutoModeratorSendRevertTalkPageMsgJob' )->pop()->getParams();
		$this->assertEquals( $rev->getId(), $actual['revId'] );
		$this->assertEquals( $rollbackRevision->getId(), $actual['rollbackRevId'] );
		$this->assertEquals( $user->getId(), $actual['autoModeratorUserId'] );
		$this->assertEquals( $user->getName(), $actual['autoModeratorUserName'] );
	}

	/**
	 * @dataProvider provideOnRollbackComplete
	 */
	public function testOnRollbackCompleteDoesNotQueueWhenDisabled(
		bool $needsWikiPage, ?array $revSpec, ?array $rollbackRevisionSpec
	) {
		[ $wikiPage, $rev, $rollbackRevision ] = $this->prepareMocks( $needsWikiPage, $revSpec, $rollbackRevisionSpec );

		$jobQueueGroup = $this->getServiceContainer()->getJobQueueGroup();
		$revisionStore = $this->createMock( RevisionStore::class );
		$revisionStore->method( 'getRevisionById' )->willReturn( $rev );

		$config = new HashConfig( [
			'AutoModeratorEnableRevisionCheck' => true,
			'AutoModeratorUsername' => 'AutoModerator',
			'AutoModeratorRevertTalkPageMessageEnabled' => false,
			'AutoModeratorRevertTalkPageMessageRegisteredUsersOnly' => false,
			'AutoModeratorFalsePositivePageTitle' => 'RollbackComplete',
			'AutoModeratorMultilingualConfigEnableMultilingual' => false,
			'DisableAnonTalk' => false,
			'AutoModeratorWikiId' => 'enwiki',
			'OresModels' => [
				'revertrisklanguageagnostic' => [ 'enabled' => false, 'namespaces' => [ 0 ] ]
			],
			'TranslateNumerals' => false,
			'AutoModeratorMultiLingualRevertRisk' => false,
		] );
		$userGroupManager = $this->createMock( UserGroupManager::class );
		$titleFactory = $this->getServiceContainer()->getTitleFactory();

		$talkPageMessageSender = new TalkPageMessageSender(
			$revisionStore,
			$config,
			$jobQueueGroup,
			$titleFactory,
			$this->createMock( Language::class )
		);
		$user = Util::getAutoModeratorUser( $config, $userGroupManager );

		( new RollbackCompleteHookHandler( $userGroupManager, $config,
			$talkPageMessageSender, $this->getServiceContainer()->getUserIdentityUtils() ) )
			->onRollbackComplete( $wikiPage, $user, $rev, $rev );

		$actual = $jobQueueGroup->get( 'AutoModeratorSendRevertTalkPageMsgJob' )->pop();
		$this->assertFalse( $actual );
	}

	/**
	 * @dataProvider provideOnRollbackComplete
	 */
	public function testOnRollbackCompleteDoesNotQueueWhenUserIsNotAutoModerator(
		bool $needsWikiPage, ?array $revSpec, ?array $rollbackRevisionSpec
	) {
		[ $wikiPage, $rev, $rollbackRevision ] = $this->prepareMocks( $needsWikiPage, $revSpec, $rollbackRevisionSpec );

		$jobQueueGroup = $this->getServiceContainer()->getJobQueueGroup();
		$revisionStore = $this->createMock( RevisionStore::class );
		$revisionStore->method( 'getRevisionById' )->willReturn( $rev );

		$config = new HashConfig( [
			'AutoModeratorEnableRevisionCheck' => true,
			'AutoModeratorUsername' => 'AutoModerator',
			'AutoModeratorRevertTalkPageMessageEnabled' => false,
			'AutoModeratorFalsePositivePageTitle' => 'RollbackComplete',
			'AutoModeratorMultilingualConfigEnableMultilingual' => false,
			'DisableAnonTalk' => false,
			'AutoModeratorWikiId' => 'enwiki',
			'OresModels' => [
				'revertrisklanguageagnostic' => [ 'enabled' => false, 'namespaces' => [ 0 ] ]
			],
			'TranslateNumerals' => false,
		] );
		$userGroupManager = $this->createMock( UserGroupManager::class );
		$titleFactory = $this->getServiceContainer()->getTitleFactory();

		$talkPageMessageSender = new TalkPageMessageSender(
			$revisionStore,
			$config,
			$jobQueueGroup,
			$titleFactory,
			$this->createMock( Language::class )
		);
		$user = $this->createMock( UserIdentity::class );
		$user->method( 'getId' )->willReturn( 1001 );
		$user->method( 'getName' )->willReturn( __METHOD__ );

		( new RollbackCompleteHookHandler( $userGroupManager, $config,
			$talkPageMessageSender, $this->getServiceContainer()->getUserIdentityUtils() ) )
			->onRollbackComplete( $wikiPage, $user, $rev, $rev );

		$actual = $jobQueueGroup->get( 'AutoModeratorSendRevertTalkPageMsgJob' )->pop();
		$this->assertFalse( $actual );
	}

	/**
	 * @dataProvider provideOnRollbackCompleteNotRegistered
	 */
	public function testOnRollbackCompleteDoesNotQueueWhenUserIsNotRegistered(
		bool $needsWikiPage, ?array $revSpec, ?array $rollbackRevisionSpec
	) {
		[ $wikiPage, $rev, $rollbackRevision ] = $this->prepareMocks( $needsWikiPage, $revSpec, $rollbackRevisionSpec );

		$jobQueueGroup = $this->getServiceContainer()->getJobQueueGroup();
		$revisionStore = $this->createMock( RevisionStore::class );
		$revisionStore->method( 'getRevisionById' )->willReturn( $rev );

		$config = new HashConfig( [
			'AutoModeratorEnableRevisionCheck' => true,
			'AutoModeratorUsername' => 'AutoModerator',
			'AutoModeratorRevertTalkPageMessageEnabled' => true,
			'AutoModeratorRevertTalkPageMessageRegisteredUsersOnly' => true,
			'AutoModeratorFalsePositivePageTitle' => 'RollbackComplete',
			'AutoModeratorMultilingualConfigEnableMultilingual' => false,
			'DisableAnonTalk' => false,
			'AutoModeratorWikiId' => 'enwiki',
			'OresModels' => [
				'revertrisklanguageagnostic' => [ 'enabled' => false, 'namespaces' => [ 0 ] ]
			],
			'TranslateNumerals' => false,
			'AutoModeratorMultiLingualRevertRisk' => false
		] );
		$userGroupManager = $this->createMock( UserGroupManager::class );
		$titleFactory = $this->createMock( TitleFactory::class );
		$titleFactory->method( 'newFromText' )->willReturn( $this->createMock( Title::class ) );

		$talkPageMessageSender = new TalkPageMessageSender(
			$revisionStore,
			$config,
			$jobQueueGroup,
			$titleFactory,
			$this->createMock( Language::class )
		);
		$user = Util::getAutoModeratorUser( $config, $userGroupManager );

		( new RollbackCompleteHookHandler( $userGroupManager, $config,
			$talkPageMessageSender, $this->getServiceContainer()->getUserIdentityUtils() ) )
			->onRollbackComplete( $wikiPage, $user, $rev, $rev );

		$actual = $jobQueueGroup->get( 'AutoModeratorSendRevertTalkPageMsgJob' )->pop();
		$this->assertFalse( $actual );
	}

	/**
	 * @dataProvider provideOnRollbackComplete
	 */
	public function testOnRollbackCompleteDoesQueueWhenUserIsRegistered(
		bool $needsWikiPage, ?array $revSpec, ?array $rollbackRevisionSpec
	) {
		[ $wikiPage, $rev, $rollbackRevision ] = $this->prepareMocks( $needsWikiPage, $revSpec, $rollbackRevisionSpec );

		$jobQueueGroup = $this->getServiceContainer()->getJobQueueGroup();
		$revisionStore = $this->createMock( RevisionStore::class );
		$revisionStore->method( 'getRevisionById' )->willReturn( $rev );

		$config = new HashConfig( [
			'AutoModeratorEnableRevisionCheck' => true,
			'AutoModeratorUsername' => 'AutoModerator',
			'AutoModeratorRevertTalkPageMessageEnabled' => true,
			'AutoModeratorRevertTalkPageMessageRegisteredUsersOnly' => true,
			'AutoModeratorFalsePositivePageTitle' => 'RollbackComplete',
			'AutoModeratorMultilingualConfigEnableMultilingual' => false,
			'DisableAnonTalk' => false,
			'AutoModeratorWikiId' => 'enwiki',
			'OresModels' => [
				'revertrisklanguageagnostic' => [ 'enabled' => false, 'namespaces' => [ 0 ] ]
			],
			'TranslateNumerals' => false,
			'AutoModeratorMultiLingualRevertRisk' => false
		] );
		$userGroupManager = $this->createMock( UserGroupManager::class );
		$titleFactory = $this->createMock( TitleFactory::class );
		$titleFactory->method( 'newFromText' )->willReturn( $this->createMock( Title::class ) );

		$talkPageMessageSender = new TalkPageMessageSender(
			$revisionStore,
			$config,
			$jobQueueGroup,
			$titleFactory,
			$this->getServiceContainer()->getContentLanguage()
		);
		$user = Util::getAutoModeratorUser( $config, $userGroupManager );

		( new RollbackCompleteHookHandler( $userGroupManager, $config,
			$talkPageMessageSender, $this->getServiceContainer()->getUserIdentityUtils() ) )
			->onRollbackComplete( $wikiPage, $user, $rev, $rev );

		$actual = $jobQueueGroup->get( 'AutoModeratorSendRevertTalkPageMsgJob' )->pop()->getParams();
		$this->assertEquals( $rev->getId(), $actual['revId'] );
		$this->assertEquals( $rollbackRevision->getId(), $actual['rollbackRevId'] );
		$this->assertEquals( $user->getId(), $actual['autoModeratorUserId'] );
		$this->assertEquals( $user->getName(), $actual['autoModeratorUserName'] );
	}
}
