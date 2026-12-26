<?php

declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\MediaWikiServices;
use MediaWiki\Logger\LoggerFactory;
use Throwable;

/** A new logical operation shares durable data, never another operation's in-memory budget. */
final class WikidataServiceFactory {
	public static function create(): PersistentWikidataService {
		$services=MediaWikiServices::getInstance();
		// Use a separate autocommit connection for brief lease and result writes.
		// Do not commit or manipulate a transaction belonging to a page edit or parser caller.
		$config=$services->getMainConfig();
		$store=new WikidataStore($services->getDBLoadBalancerFactory()->getAutoCommitPrimaryConnection());
		return new PersistentWikidataService($store,MediaWikiWikidataTransport::client(),
			static function(array $key,?int $requestedAt=null) use($services): void {
				try {
					$services->getJobQueueGroup()->lazyPush(new JobSpecification(WikidataRefreshJob::TYPE,['key'=>$key,'requestedAt'=>$requestedAt,'explicit'=>$requestedAt!==null],['removeDuplicates'=>true,'removeDuplicatesIgnoreParams'=>['requestedAt']]));
				} catch(Throwable $e) { LoggerFactory::getInstance('WikiBaseBridge')->warning('Wikidata refresh scheduling failed',['exception'=>$e]); }
			},
			static fn(): int => (int)(microtime(true)*1000000),
			static fn(): bool => !$services->getReadOnlyMode()->isReadOnly(),
			(int)$config->get('WikiBaseBridgeWikidataRefreshInterval'),
			(int)$config->get('WikiBaseBridgeWikidataMissingRefreshInterval'),
			(int)$config->get('WikiBaseBridgeWikidataRetryDelay'),
			[(string)$config->get('WikiBaseBridgeWikidataSourceSite')]);
	}
}
