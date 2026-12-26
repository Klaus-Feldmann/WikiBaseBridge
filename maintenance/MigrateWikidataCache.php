<?php
declare(strict_types=1);
namespace WikiBaseBridge\Maintenance;

use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use WikiBaseBridge\WikidataLegacyCache;
use WikiBaseBridge\LegacyWikidataCacheMigration;

require_once __DIR__.'/LegacyWikidataCacheMigration.php';

final class MigrateWikidataCache extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension('WikiBaseBridge');
		$this->addDescription('Inspect or import confirmed Wikidata objects from the former UnlinkedWikibase cache without network requests.');
		$this->addOption('apply','Write verified historical data. Without this option, report only.');
		$this->addOption('legacy-cache','Old custom cache type (only if different from the main WAN cache)',false,true);
		$this->setBatchSize(500);
	}
	public function execute(): bool {
		$s=MediaWikiServices::getInstance();$apply=$this->hasOption('apply');
		if($apply&&$s->getReadOnlyMode()->isReadOnly()){$this->fatalError('Database is read-only.');}
		$base=WikidataLegacyCache::base();
		$cache=WikidataLegacyCache::create($this->getOption('legacy-cache'));
		$db=$s->getDBLoadBalancerFactory()->getAutoCommitPrimaryConnection();
		$this->output($apply?"APPLY: no external requests.\n":"DRY RUN: no application writes or external requests.\n");
		$stats=(new LegacyWikidataCacheMigration($db,$cache,$s->getMainConfig(),$base,$apply,fn($line)=>$this->output($line."\n")))->run($this->getBatchSize());
		$this->output(json_encode($stats,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n");
		return true;
	}
}
$maintClass=MigrateWikidataCache::class;
require_once RUN_MAINTENANCE_IF_MAIN;
