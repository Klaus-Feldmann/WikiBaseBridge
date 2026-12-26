<?php

declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\JobQueue\GenericParameterJob;
use MediaWiki\JobQueue\Job;
use MediaWiki\Logger\LoggerFactory;
use Throwable;

/** Refresh a stale record; a replay rechecks the shared database, not the queued state. */
final class WikidataRefreshJob extends Job implements GenericParameterJob {
	public const TYPE = 'wbbWikidataRefresh';
	public function __construct(array $params) { parent::__construct(self::TYPE,$params);$this->removeDuplicates=true;$this->executionFlags|=self::JOB_NO_EXPLICIT_TRX_ROUND; }
	public function run(): bool {
		try {
			$key=$this->params['key']??[];
			if(!in_array(count($key),[1,2],true)){throw new \InvalidArgumentException('Invalid refresh key');}
			$db=\MediaWiki\MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->getAutoCommitPrimaryConnection();
			(new WikidataPageCacheInvalidator($db))->refresh($key,fn()=>WikidataServiceFactory::create()->refresh($key,$this->params['requestedAt']??null));
			return true;
		}
		catch(Throwable $e){$this->setLastError($e->getMessage());LoggerFactory::getInstance('WikiBaseBridge')->warning('Wikidata refresh failed',['exception'=>$e]);return false;}
	}
}
