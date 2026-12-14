<?php

namespace MWStake\MediaWiki\Component\DynamicConfig\Tests\Unit;

use MediaWiki\WikiMap\WikiMap;
use MediaWikiUnitTestCase;
use MWStake\MediaWiki\Component\DynamicConfig\DynamicConfigManager;
use MWStake\MediaWiki\Component\DynamicConfig\IDynamicConfig;
use MWStake\MediaWiki\Component\DynamicConfig\ILocalDynamicConfig;
use Psr\Log\LoggerInterface;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\DBConnRef;
use Wikimedia\Rdbms\FakeResultWrapper;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\SelectQueryBuilder;

/**
 * @group Database
 */
class DynamicConfigManagerTest extends MediaWikiUnitTestCase {

	private const TABLE = 'mwstake_dynamic_config';

	/**
	 * @covers \MWStake\MediaWiki\Component\DynamicConfig\DynamicConfigManager::getConfigObject
	 * @covers \MWStake\MediaWiki\Component\DynamicConfig\DynamicConfigManager::applyConfig
	 * @return void
	 */
	public function testApply() {
		$connectionProviderMock = $this->getConnectionProviderMock();
		$wanCache = $this->getWANObjectCache();
		$config1 = $this->getConfigMock();
		$config1->expects( $this->once() )->method( 'apply' )->with( 'dummy' );
		$currentWikiId = WikiMap::getCurrentWikiId();

		$manager = new DynamicConfigManager(
			$connectionProviderMock,
			$wanCache,
			$this->getLoggerMock(),
			[ $config1 ]
		);

		$c1 = $manager->getConfigObject( 'config1' );
		$this->assertInstanceOf( IDynamicConfig::class, $c1 );
		$c2 = $manager->getConfigObject( 'configInvalid' );
		$this->assertNull( $c2 );

		$connectionProviderMock->getPrimaryDatabase()->expects( $this->once() )
			->method( 'makeList' )
			->with( [ 'mwdc_wiki_id' => $currentWikiId, 'mwdc_wiki_id IS NULL' ], LIST_OR )
			->willReturn( 'wiki-or-null' );
		$connectionProviderMock->getPrimaryDatabase()->newSelectQueryBuilder()->expects( $this->once() )
			->method( 'fields' )
			->with( [ 'mwdc_key', 'mwdc_serialized', 'mwdc_wiki_id' ] );
		$connectionProviderMock->getPrimaryDatabase()->newSelectQueryBuilder()->expects( $this->once() )
			->method( 'where' )
			->with( [ 'mwdc_is_active' => 1, 'wiki-or-null' ] );

		$manager->applyConfig( $c1 );
	}

	/**
	 * @covers \MWStake\MediaWiki\Component\DynamicConfig\DynamicConfigManager::storeConfig
	 * @return void
	 */
	public function testStore() {
		$connectionProviderMock = $this->getConnectionProviderMock();
		$wanCache = $this->getWANObjectCache();
		$config = $this->getConfigMock();
		$config->expects( $this->once() )->method( 'serialize' )->willReturn( 'dummy' );

		$manager = new DynamicConfigManager(
			$connectionProviderMock,
			$wanCache,
			$this->getLoggerMock(),
			[ $config ]
		);

		$c1 = $manager->getConfigObject( 'config1' );

		$connectionProviderMock->getPrimaryDatabase()->method( 'timestamp' )->willReturn( '0000' );
		$connectionProviderMock->getPrimaryDatabase()->expects( $this->once() )->method( 'insert' )->with(
			self::TABLE,
			[
				'mwdc_key' => 'config1',
				'mwdc_serialized' => 'dummy',
				'mwdc_is_active' => 1,
				'mwdc_timestamp' => '0000'
			],
			DynamicConfigManager::class . '::store'
		);

		$manager->storeConfig( $c1 );
	}

	/**
	 * @covers \MWStake\MediaWiki\Component\DynamicConfig\DynamicConfigManager::storeConfig
	 * @return void
	 */
	public function testStoreLocal() {
		$connectionProviderMock = $this->getConnectionProviderMock();
		$wanCache = $this->getWANObjectCache();
		$config = $this->getLocalConfigMock();
		$config->expects( $this->once() )->method( 'serialize' )->willReturn( 'dummy' );
		$currentWikiId = WikiMap::getCurrentWikiId();

		$manager = new DynamicConfigManager(
			$connectionProviderMock,
			$wanCache,
			$this->getLoggerMock(),
			[ $config ]
		);

		$c1 = $manager->getConfigObject( 'config1' );

		$connectionProviderMock->getPrimaryDatabase()->method( 'timestamp' )->willReturn( '0000' );
		$connectionProviderMock->getPrimaryDatabase()->expects( $this->once() )->method( 'insert' )->with(
			self::TABLE,
			[
				'mwdc_key' => 'config1',
				'mwdc_serialized' => 'dummy',
				'mwdc_is_active' => 1,
				'mwdc_timestamp' => '0000',
				'mwdc_wiki_id' => $currentWikiId
			],
			DynamicConfigManager::class . '::store'
		);

		$manager->storeConfig( $c1 );
	}

	/**
	 * @covers \MWStake\MediaWiki\Component\DynamicConfig\DynamicConfigManager::loadConfigs
	 * @return void
	 */
	public function testActiveConfigsAreCachedAcrossRequests() {
		$connectionProviderMock = $this->getConnectionProviderMock();
		$dbMock = $connectionProviderMock->getPrimaryDatabase();
		// Warm-up request, plus the one after the check key was created
		$dbMock->newSelectQueryBuilder()->expects( $this->exactly( 2 ) )->method( 'fetchResultSet' );
		$wanCache = $this->getWANObjectCache();
		$now = 1700000000.0;
		$wanCache->setMockTime( $now );

		$this->warmUpCache( $connectionProviderMock, $wanCache, $now );
		foreach ( [ 1, 2, 3 ] as $request ) {
			$now += 60;
			$config = $this->getConfigMock();
			$config->expects( $this->once() )->method( 'apply' )->with( 'dummy' )->willReturn( true );
			$manager = new DynamicConfigManager(
				$connectionProviderMock, $wanCache, $this->getLoggerMock(), [ $config ]
			);
			$this->assertTrue( $manager->applyConfig( $config ) );
		}
	}

	/**
	 * @covers \MWStake\MediaWiki\Component\DynamicConfig\DynamicConfigManager::storeConfig
	 * @covers \MWStake\MediaWiki\Component\DynamicConfig\DynamicConfigManager::clearConfig
	 * @dataProvider provideWriteMethods
	 * @param string $method
	 * @return void
	 */
	public function testWritePurgesCachedActiveConfigs( string $method ) {
		$connectionProviderMock = $this->getConnectionProviderMock();
		$dbMock = $connectionProviderMock->getPrimaryDatabase();
		$dbMock->method( 'onTransactionCommitOrIdle' )->willReturnCallback( static function ( $callback ) {
			$callback();
		} );
		$dbMock->method( 'delete' )->willReturn( true );
		// Two for the warm-up, one after the write
		$dbMock->newSelectQueryBuilder()->expects( $this->exactly( 3 ) )->method( 'fetchResultSet' );
		$wanCache = $this->getWANObjectCache();
		$now = 1700000000.0;
		$wanCache->setMockTime( $now );
		$config = $this->getConfigMock();
		$config->method( 'serialize' )->willReturn( 'dummy' );

		$this->warmUpCache( $connectionProviderMock, $wanCache, $now );
		$now += 60;
		$manager = new DynamicConfigManager(
			$connectionProviderMock, $wanCache, $this->getLoggerMock(), [ $config ]
		);
		if ( $method === 'storeConfig' ) {
			$manager->storeConfig( $config );
		} else {
			$manager->clearConfig( 'config1' );
		}

		$now += 60;
		$nextRequestManager = new DynamicConfigManager(
			$connectionProviderMock, $wanCache, $this->getLoggerMock(), [ $config ]
		);
		$nextRequestManager->loadConfigs();
	}

	/**
	 * @covers \MWStake\MediaWiki\Component\DynamicConfig\DynamicConfigManager::loadConfigs
	 * @return void
	 */
	public function testLoadConfigsWhenTableDoesNotExist() {
		// Tests run on CLI, where the table is checked before querying it
		$connectionProviderMock = $this->getConnectionProviderMock( false );
		$dbMock = $connectionProviderMock->getPrimaryDatabase();
		$dbMock->expects( $this->exactly( 2 ) )->method( 'tableExists' );
		$dbMock->expects( $this->never() )->method( 'newSelectQueryBuilder' );
		$wanCache = $this->getWANObjectCache();

		// The empty result must not be cached, so the table is checked again
		foreach ( [ 1, 2 ] as $request ) {
			$config = $this->getConfigMock();
			$config->expects( $this->never() )->method( 'apply' );
			$logger = $this->getLoggerMock();
			$logger->expects( $this->never() )->method( 'warning' );
			$manager = new DynamicConfigManager(
				$connectionProviderMock, $wanCache, $logger, [ $config ]
			);
			$manager->loadConfigs();
			$this->assertNull( $manager->retrieveRaw( $config ) );
		}
	}

	/**
	 * @covers \MWStake\MediaWiki\Component\DynamicConfig\DynamicConfigManager::loadConfigs
	 * @return void
	 */
	public function testLoadConfigsWhenQueryFails() {
		// Web requests skip the table check and rely on catching the DB error
		$dbMock = $this->getMockBuilder( DBConnRef::class )
			->disableOriginalConstructor()
			->getMock();
		$dbMock->method( 'tableExists' )->willReturn( true );
		$dbMock->method( 'newSelectQueryBuilder' )->willThrowException(
			new \RuntimeException( 'Base table or view not found' )
		);
		$connectionProviderMock = $this->getMockBuilder( IConnectionProvider::class )
			->disableOriginalConstructor()
			->getMock();
		$connectionProviderMock->method( 'getPrimaryDatabase' )->willReturn( $dbMock );
		$config = $this->getConfigMock();
		$config->expects( $this->never() )->method( 'apply' );
		$logger = $this->getLoggerMock();
		$logger->expects( $this->once() )->method( 'warning' )->with(
			$this->stringContains( 'DB error while fetching active configs:' )
		);

		$manager = new DynamicConfigManager(
			$connectionProviderMock,
			$this->getWANObjectCache(),
			$logger,
			[ $config ]
		);
		$manager->loadConfigs();

		$this->assertNull( $manager->retrieveRaw( $config ) );
	}

	/**
	 * Load the configs once, then again after the hold-off period, so the cache holds a value
	 * that is valid for the full TTL. When the global check key does not exist yet, the value
	 * stored along with its creation is not used after the hold-off period.
	 *
	 * @param IConnectionProvider $connectionProvider
	 * @param WANObjectCache $wanCache
	 * @param float &$now
	 * @return void
	 */
	private function warmUpCache(
		IConnectionProvider $connectionProvider, WANObjectCache $wanCache, float &$now
	) {
		foreach ( [ 1, 2 ] as $request ) {
			$manager = new DynamicConfigManager(
				$connectionProvider, $wanCache, $this->getLoggerMock(), [ $this->getConfigMock() ]
			);
			$manager->loadConfigs();
			$now += 60;
		}
	}

	/**
	 * @return array
	 */
	public static function provideWriteMethods() {
		return [
			'store' => [ 'storeConfig' ],
			'clear' => [ 'clearConfig' ],
		];
	}

	/**
	 * @param bool $tableExists
	 * @return IConnectionProvider&\PHPUnit\Framework\MockObject\MockObject
	 */
	public function getConnectionProviderMock( bool $tableExists = true ) {
		$mock = $this->getMockBuilder( IConnectionProvider::class )
			->disableOriginalConstructor()
			->getMock();
		$mock->method( 'getPrimaryDatabase' )->willReturn( $this->getDatabaseMock( $tableExists ) );
		$mock->method( 'getReplicaDatabase' )->willReturn( $this->getDatabaseMock() );

		return $mock;
	}

	/**
	 * @return WANObjectCache
	 */
	public function getWANObjectCache() {
		return new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
	}

	/**
	 * @param bool $tableExists
	 * @return DBConnRef&\PHPUnit\Framework\MockObject\MockObject
	 */
	public function getDatabaseMock( bool $tableExists = true ) {
		$mock = $this->getMockBuilder( DBConnRef::class )
			->disableOriginalConstructor()
			->getMock();
		$mock->method( 'tableExists' )->willReturn( $tableExists );
		$mock->method( 'fieldExists' )->willReturn( true );
		if ( $tableExists ) {
			$mock->method( 'newSelectQueryBuilder' )->willReturn( $this->getSelectQueryBuilderMock() );
		} else {
			$mock->method( 'newSelectQueryBuilder' )->willThrowException(
				new \RuntimeException( 'Base table or view not found' )
			);
		}

		return $mock;
	}

	/**
	 * @return DBConnRef&\PHPUnit\Framework\MockObject\MockObject
	 */
	public function getSelectQueryBuilderMock() {
		$mock = $this->getMockBuilder( SelectQueryBuilder::class )
			->disableOriginalConstructor()
			->getMock();
		$mock->method( 'table' )->willReturn( $mock );
		$mock->method( 'fields' )->willReturn( $mock );
		$mock->method( 'where' )->willReturn( $mock );
		$mock->method( 'caller' )->willReturn( $mock );

		$fakeResultWrapperMock = new FakeResultWrapper( [
			(object)[ 'mwdc_key' => 'config1', 'mwdc_serialized' => 'dummy', 'mwdc_wiki_id' => null ]
		] );

		$mock->method( 'fetchResultSet' )->willReturn( $fakeResultWrapperMock );

		return $mock;
	}

	/**
	 * @return \PHPUnit\Framework\MockObject\MockObject|LoggerInterface
	 */
	private function getLoggerMock() {
		return $this->getMockBuilder( LoggerInterface::class )
			->disableOriginalConstructor()
			->getMock();
	}

	/**
	 * @return IDynamicConfig&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function getConfigMock() {
		$config = $this->getMockBuilder( IDynamicConfig::class )
			->disableOriginalConstructor()
			->getMock();
		$config->method( 'getKey' )->willReturn( 'config1' );

		return $config;
	}

	/**
	 * @return ILocalDynamicConfig&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function getLocalConfigMock() {
		$config = $this->getMockBuilder( ILocalDynamicConfig::class )
			->disableOriginalConstructor()
			->getMock();
		$config->method( 'getKey' )->willReturn( 'config1' );

		return $config;
	}
}
