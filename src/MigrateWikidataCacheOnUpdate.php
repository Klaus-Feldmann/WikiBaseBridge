<?php
declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;

/** Native updater runs this once, after schema creation and before purging objectcache. */
final class MigrateWikidataCacheOnUpdate extends Maintenance {
	public function execute(): bool {
		$s=MediaWikiServices::getInstance();$db=$s->getDBLoadBalancerFactory()->getAutoCommitPrimaryConnection();
		if(!$db->newSelectQueryBuilder()->select('pp_page')->from('page_props')
			->where($db->orExpr(['pp_propname'=>'unlinkedwikibase_id',$db->expr('pp_propname','LIKE',new \Wikimedia\Rdbms\LikeValue('unlinkedwikibase_entities_used_',$db->anyString()))]))
			->caller(__METHOD__)->fetchField()) {
			$this->output("WikiBaseBridge: no legacy Wikidata metadata to migrate.\n");return true;
		}
		require_once dirname(__DIR__).'/maintenance/LegacyWikidataCacheMigration.php';
		$this->output("WikiBaseBridge: migrating confirmed legacy Wikidata data before cache deletion. No external requests.\n");
		$stats=(new LegacyWikidataCacheMigration($db,WikidataLegacyCache::create(),$s->getMainConfig(),WikidataLegacyCache::base(),true,fn($line)=>$this->output($line."\n")))->run();
		$this->output(json_encode($stats,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n");
		return true;
	}
}
