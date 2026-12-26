<?php
declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\Config\Config;
use MediaWiki\Title\Title;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\LikeValue;
use UnexpectedValueException;

/** One-time migration helper, loaded only by its maintenance command. Never requests a source URL. */
final class LegacyWikidataCacheMigration {
	private WikidataStore $store;
	private PageAssociationStore $pages;
	private array $tables;
	private array $links=[];
	private array $seen=[];
	private array $indexedIds=[];
	private array $registrations=[];
	private array $stats=[
		'pages_with_legacy_props'=>0,'entity_candidates'=>0,'cache_misses'=>0,'rejected_records'=>0,
		'retained_existing_entities'=>0,'eligible_entities'=>0,'inserted_entities'=>0,
		'conflicting_sitelinks'=>0,'retained_existing_links'=>0,'eligible_links'=>0,'inserted_links'=>0,
		'legacy_registrations'=>0,'eligible_associations'=>0,'inserted_associations'=>0,
		'unverified_registrations'=>0,'different_source_title'=>0,'skipped_associations'=>0
	];
	public function __construct(
		private readonly IDatabase $db,private readonly WANObjectCache $cache,private readonly Config $config,
		private readonly string $base='https://www.wikidata.org/wiki',private readonly bool $apply=false,
		private readonly ?\Closure $report=null
	) {
		if(rtrim($base,'/')!=='https://www.wikidata.org/wiki'){throw new \InvalidArgumentException('Legacy source is not the supported public Wikidata URL');}
		$this->store=new WikidataStore($db);$this->pages=new PageAssociationStore($db);
		foreach(['entity','sitelink','page'] as $name){$this->tables[$name]=$db->tableExists('wbb_wikidata_'.$name,__METHOD__);}
		if($apply&&in_array(false,$this->tables,true)){throw new \RuntimeException('Run the MediaWiki database update first; the update itself migrates before cache deletion.');}
	}

	private function read(array $key): array {
		return $this->tables[count($key)===1?'entity':'sitelink']?$this->store->read($key):['state'=>'unknown','attempt'=>0];
	}
	public function run(int $batch=500): array {
		if($batch<1||$batch>10000){throw new \InvalidArgumentException('Invalid batch size');}
		$after=0;
		$legacy=$this->db->orExpr(['pp_propname'=>'unlinkedwikibase_id',
			$this->db->expr('pp_propname','LIKE',new LikeValue('unlinkedwikibase_entities_used_',$this->db->anyString()))]);
		do {
			$ids=$this->db->newSelectQueryBuilder()->select('pp_page')->distinct()->from('page_props')
				->where([$legacy,$this->db->expr('pp_page','>',$after)])->orderBy('pp_page')->limit($batch)->caller(__METHOD__)->fetchFieldValues();
			if(!$ids){break;}
			$after=(int)end($ids);$this->stats['pages_with_legacy_props']+=count($ids);
			foreach($this->db->newSelectQueryBuilder()->select(['pp_page','pp_propname','pp_value'])->from('page_props')
				->where([$legacy,'pp_page'=>$ids])->caller(__METHOD__)->fetchResultSet() as $row){
				$id=(string)$row->pp_value;
				if(!WikidataApiClient::isEntityId($id)){continue;}
				if($row->pp_propname==='unlinkedwikibase_id'&&PageAssociation::isItem($id)){$this->registrations[(int)$row->pp_page]=$id;}
				$this->entity(WikidataApiClient::rootId($id));
			}
			if($this->report!==null){($this->report)("Scanned legacy page properties through page ID $after");}
		}while(count($ids)===$batch);
		foreach($this->links as $title=>$candidate){
			$title=(string)$title; // PHP casts numeric article-title array keys to integers.
			if($candidate===null){$this->stats['conflicting_sitelinks']++;continue;}
			$key=[PageAssociationService::sourceSite($this->config),$title];
			$row=$this->read($key);
			if($row['state']!=='unknown'||$row['attempt']!==0){$this->stats['retained_existing_links']++;continue;}
			$this->stats['eligible_links']++;
			if($this->apply&&$this->store->importConfirmed($key,$candidate[0],$candidate[1])){$this->stats['inserted_links']++;}
		}
		foreach($this->registrations as $pageId=>$id){$this->association($pageId,$id);}
		return $this->stats;
	}

	private function entity(string $id): void {
		if(isset($this->seen[$id])){return;}
		$this->seen[$id]=true;$this->stats['entity_candidates']++;
		$old=$this->read([$id]);
		if($old['state']!=='unknown'||$old['attempt']!==0){
			$this->stats['retained_existing_entities']++;
			if($old['state']==='resolved'&&$old['target']===$id&&is_array($old['data'])){$this->index($old['data'],$old['confirmed']);}
			return;
		}
		$url=rtrim($this->base,'/').'/Special:EntityData/'.$id.'.json';
		$cached=$this->cache->get($this->cache->makeKey('ext-UnlinkedWikibase',$url));
		if($cached===false){$this->stats['cache_misses']++;return;}
		try{
			if(!is_array($cached)||isset($cached['error'])||!is_array($cached['entities']??null)||count($cached['entities'])!==1||
				!is_array($record=$cached['entities'][$id]??null)){throw new UnexpectedValueException('Not a complete canonical record');}
			$record=WikidataApiClient::validateArchivedEntity($record,$id);
			$time=$this->confirmedTime($this->cache->get($this->cache->makeKey('ext-UnlinkedWikibase',$url,'refreshed')),$record);
			if($time===null){throw new UnexpectedValueException('No reliable source timestamp');}
		}catch(\UnexpectedValueException|\JsonException|WikidataLookupException $e){$this->stats['rejected_records']++;return;}
		$this->stats['eligible_entities']++;
		if($this->apply){
			if(!$this->store->importConfirmed([$id],$id,$time,$record)){
				// A live lookup won the race; never index the older archive in its place.
				return;
			}
			$this->stats['inserted_entities']++;
		}
		$this->index($record,$time);
	}

	private function confirmedTime(mixed $refresh,array $record): ?int {
		$now=time();$times=[];
		// Cache timestamp is Unix seconds, as written by the old FetchJob. UpdateEntities
		// sometimes wrote no refresh timestamp; source revision time is a conservative lower bound.
		if((is_int($refresh)||is_string($refresh))&&preg_match('/\A[0-9]{1,10}\z/',(string)$refresh)){
			$t=(int)$refresh;if($t>0&&$t<=$now){$times[]=$t;}
		}
		$modified=$record['modified']??null;
		if(is_string($modified)&&preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/',$modified)){
			$t=strtotime($modified);if($t!==false&&$t>0&&$t<=$now){$times[]=$t;}
		}
		return $times?max($times)*1000000:null;
	}

	private function index(array $record,int $confirmed): void {
		$site=PageAssociationService::sourceSite($this->config);
		$title=$record['sitelinks'][$site]['title']??null;
		if(!is_string($title)||!PageAssociation::isItem($record['id']??null)){return;}
		try{$title=WikidataApiClient::normalizeSitelink($site,$title);}catch(\InvalidArgumentException){return;}
		if(array_key_exists($title,$this->links)&&($this->links[$title][0]??null)!==$record['id']){$this->links[$title]=null;return;}
		$this->links[$title]=[$record['id'],$confirmed];$this->indexedIds[$record['id']]=true;
	}

	private function association(int $pageId,string $id): void {
		$this->stats['legacy_registrations']++;
		$title=Title::newFromID($pageId);
		if(!$title||$title->isRedirect()||!PageAssociationService::allows($this->config,$title->getNamespace(),false)||($this->tables['page']&&$this->pages->read($pageId)!==null)){
			$this->stats['skipped_associations']++;return;
		}
		$site=PageAssociationService::sourceSite($this->config);$name=$title->getPrefixedText();
		$key=[$site,$name];$existing=$this->read($key);
		$target=$existing['state']==='resolved'?$existing['target']:
			($existing['attempt']===0?($this->links[$name][0]??null):null);
		if($target!==$id){
			$this->stats['unverified_registrations']++;
			if($target!==null||isset($this->indexedIds[$id])){
				$this->stats['different_source_title']++;
				if($this->report!==null){($this->report)("Review legacy page ID $pageId / $id: source title differs or conflicts");}
			}
			return;
		}
		// The actual published selector (including any new explicit declaration) wins.
		$service=null;
		if($this->tables['page']&&$this->tables['entity']&&$this->tables['sitelink']){
			$service=PageAssociationService::create();$selector=$service->selector($title);
		}else{
			$properties=[];foreach($this->db->newSelectQueryBuilder()->select(['pp_propname','pp_value'])->from('page_props')->where(['pp_page'=>$pageId])->caller(__METHOD__)->fetchResultSet() as $row){$properties[$row->pp_propname]=$row->pp_value;}
			$selector=PageAssociation::fromProperties($properties)??PageAssociation::automatic($site,$name);
		}
		if($selector?->mode!=='auto'){$this->stats['skipped_associations']++;return;}
		$this->stats['eligible_associations']++;
		if($this->apply&&$service->sync($pageId,$title->getLatestRevID())?->mode==='auto'){$this->stats['inserted_associations']++;}
	}
}
