<?php

declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\MediaWikiServices;
use MediaWiki\JobQueue\Jobs\RefreshLinksJob;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;

/** Invalidate caches and reconcile native secondary data only for affected local pages. */
final readonly class WikidataPageCacheInvalidator {
	private WikidataStore $source;
	private PageAssociationStore $pages;
	public function __construct(private IDatabase $db) {$this->source=new WikidataStore($db);$this->pages=new PageAssociationStore($db);}
	private function snapshot(array $key): array {
		$row=$this->source->read($key);$signature=[$row['state'],$row['target'],$row['revision']];
		$ids=array_merge($this->pages->idsForKey($key),WikidataParserEvidence::pageIds($this->db,$key));$seen=[];
		if(count($key)===1){$ids=array_merge($ids,$this->pages->candidateIds($key[0]));}
		$target=$row['target'];
		while(is_string($target)&&!isset($seen[$target])&&count($seen)<5){
			$seen[$target]=true;$ids=array_merge($ids,$this->pages->candidateIds($target),WikidataParserEvidence::pageIds($this->db,[$target]));$r=$this->source->read([$target]);
			$signature[]=[$r['state'],$r['target'],$r['revision']];$target=$r['target'];
		}
		return [$signature,array_values(array_unique($ids))];
	}
	/** The callback performs the existing refresh; returning unchanged state never purges anything. */
	public function refresh(array $key,callable $update): array {
		[$before,$oldPages]=$this->snapshot($key);$update();[$after,$newPages]=$this->snapshot($key);
		if($before===$after){return [];}
		return self::invalidatePages(array_merge($oldPages,$newPages));
	}

	public static function invalidatePages(array $ids,bool $refreshLinks=true): array {
		$services=MediaWikiServices::getInstance();$affected=[];$jobs=[];
		foreach(array_unique($ids) as $id){
			$page=$services->getPageStore()->getPageById((int)$id,IDBAccessObject::READ_LATEST);
			if($page===null){continue;}
			$title=Title::newFromID((int)$id);if($title===null){continue;}
			// Delete the metadata as well as touching the page, including two updates within the same second.
			$services->getParserCache()->deleteOptionsKey($page);$title->invalidateCache();
			$services->getHTMLCacheUpdater()->purgeTitleUrls($title);$affected[]=(int)$id;
			// Native link jobs reparse the saved revision after the new association is published.
			// No root timestamp: never reuse the pre-change parser output, even in the same second.
			if($refreshLinks&&!$page->isRedirect()&&$page->getLatest()>0){
				$jobs[]=RefreshLinksJob::newPrioritized($page,[
					'causeAction'=>'wbb-association-change','causeAgent'=>'WikiBaseBridge',
					'triggeringRevisionId'=>$page->getLatest(),'recursive'=>false,'useRecursiveLinksUpdate'=>false
				]);
			}
		}
		if($jobs){$services->getJobQueueGroup()->lazyPush($jobs);}
		return $affected;
	}
}
