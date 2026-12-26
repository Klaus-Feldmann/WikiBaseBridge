<?php

declare(strict_types=1);
namespace WikiBaseBridge;

use Closure;
use InvalidArgumentException;

/**
 * One durable raw-data service for all future consumers. Refresh policy is independent of parsing.
 * Old confirmed positive data may be served while a refresh is queued; failures never mark data missing.
 */
final class PersistentWikidataService {
	private const SECOND = 1000000;
	private const LEASE_US = 30*self::SECOND;
	private array $scheduled = [];

	/** @param Closure(array):void $schedule @param Closure():int $clock @param Closure():bool $canWrite */
	public function __construct(
		private readonly WikidataStore $store,
		private readonly WikidataApiClient $api,
		private readonly Closure $schedule,
		private readonly Closure $clock,
		private readonly Closure $canWrite,
		private readonly int $ttl = 0,
		private readonly int $missingTtl = 0,
		private readonly int $retryDelay = 3600,
		private readonly array $indexSites = ['dewiki']
	) { if (min($ttl,$missingTtl)<0 || $retryDelay<1) { throw new InvalidArgumentException('Invalid Wikidata retention policy'); } }

	/** @return array<string,?array> raw objects indexed by the requested ID */
	public function entities(array $ids): array {
		return $this->readEntities($ids,false);
	}

	/** For multi-field views: omit unavailable IDs, retain explicitly confirmed nulls. */
	public function availableEntities(array $ids): array {
		return $this->readEntities($ids,true);
	}

	private function readEntities(array $ids,bool $partial): array {
		$roots=[];foreach($ids as $id){if(!is_string($id)){throw new InvalidArgumentException('Expected Wikidata IDs');}$roots[WikidataApiClient::rootId($id)]=true;}
		$claims=[];foreach(array_keys($roots) as $root){$token=$this->prepare([$root],false);if($token!==null){$claims[$root]=$token;}}
		$this->fetchEntities($claims);
		$result=[];foreach($ids as $id){
			try{$root=WikidataApiClient::rootId($id);$value=$this->readEntity($root);$result[$id]=WikidataApiClient::subentity($id,$value);}
			catch(WikidataLookupException $e){if(!$partial){throw $e;}}
		}
		return $result;
	}

	/** Text searches have no durable entity payload; they share the endpoint's cooldown. */
	public function searchProperties(string $query,string $language): array {
		if(!($this->canWrite)()){throw new WikidataLookupException('unavailable','Wikidata search unavailable in read-only mode');}
		return $this->request(fn()=>$this->api->searchProperties($query,$language));
	}

	public function bySitelink(string $site,string $title): ?array {
		$title=WikidataApiClient::normalizeSitelink($site,$title);
		$key=[$site,$title];$token=$this->prepare($key,false);
		if($token!==null){$this->fetchSitelink($key,$token);}
		$row=$this->usable($key);
		return $row['state']==='missing'?null:$this->entities([$row['target']])[$row['target']];
	}

	/** A save can request a refresh even with time-based refresh disabled; never fetch in the save hook. */
	public function requestRefresh(array $key): void {
		if(!($this->canWrite)()){return;}
		if(count($key)===1 && is_string($key[0])){$key=[WikidataApiClient::rootId($key[0])];}
		elseif(count($key)===2 && is_string($key[0]) && is_string($key[1])){$key[1]=WikidataApiClient::normalizeSitelink($key[0],$key[1]);}
		else{throw new InvalidArgumentException('Invalid Wikidata refresh key');}
		($this->schedule)($key,($this->clock)());
	}

	/** Invoked by the queue. Rechecks expiry and leases before making an external call. */
	public function refresh(array $key, ?int $requestedAt = null): void {
		if(count($key)===1 && is_string($key[0]) && WikidataApiClient::rootId($key[0])===$key[0]){
			$token=$this->prepare($key,true,$requestedAt);if($token!==null){$this->fetchEntities([$key[0]=>$token]);$this->throwIfFailed($key,$token);}return;
		}
		if(count($key)===2 && is_string($key[0]) && is_string($key[1])){
			$key[1]=WikidataApiClient::normalizeSitelink($key[0],$key[1]);
			$token=$this->prepare($key,true,$requestedAt);if($token!==null){$this->fetchSitelink($key,$token);$this->throwIfFailed($key,$token);}return;
		}
		throw new InvalidArgumentException('Invalid Wikidata refresh key');
	}

	private function throwIfFailed(array $key,int $token): void {
		$row=$this->store->read($key);if($row['attempt']===$token && $row['error']!==null){throw $this->storedError($row);}
	}

	private function fresh(array $row,int $now): bool {
		$ttl=$row['state']==='missing'?$this->missingTtl:$this->ttl;
		return $row['state']!=='unknown' && $row['confirmed']>0 && ($ttl===0 || $now-$row['confirmed']<$ttl*self::SECOND);
	}

	/** Positive stale values are used immediately, even when a refresh is pending or fails. */
	private function prepare(array $key,bool $background,?int $requestedAt=null): ?int {
		$now=($this->clock)();$row=$this->store->read($key);
		if(($requestedAt===null?$this->fresh($row,$now):($row['state']!=='unknown' && $row['confirmed']>=$requestedAt))||$row['lease']>$now||($row['error']!==null && $now-$row['attempt']<$this->retryDelay*self::SECOND)||!($this->canWrite)()){return null;}
		if($row['state']==='resolved'&&!$background){
			$hash=json_encode($key,JSON_THROW_ON_ERROR);if(!isset($this->scheduled[$hash])){($this->schedule)($key);$this->scheduled[$hash]=true;}return null;
		}
		return $this->store->claim($key,$row,$now,self::LEASE_US);
	}

	private function usable(array $key): array {
		$row=$this->store->read($key);$now=($this->clock)();
		if($row['state']==='resolved'||($row['state']==='missing'&&$this->fresh($row,$now))){return $row;}
		if($row['lease']>$now){throw new WikidataLookupException('pending','A Wikidata fetch is already running');}
		if($row['error']!==null){throw $this->storedError($row);}
		throw new WikidataLookupException('unavailable','No confirmed current Wikidata data is available');
	}

	private function storedError(array $row): WikidataLookupException {
		$e=$row['error'];return new WikidataLookupException($e['reason'],$e['message'],$e['apiCode'],$e['httpStatus']);
	}

	private function readEntity(string $root): ?array {
		$current=$root;$seen=[];
		for($i=0;$i<5;$i++){
			if(isset($seen[$current])){throw new WikidataLookupException('storage','Stored entity redirect cycle');}$seen[$current]=true;
			if($current!==$root){$token=$this->prepare([$current],false);if($token!==null){$this->fetchEntities([$current=>$token]);}}
			$row=$this->usable([$current]);if($row['state']==='missing'){return null;}
			$target=$row['target'];if(!is_string($target)||WikidataApiClient::rootId($target)!==$target){throw new WikidataLookupException('storage','Invalid stored entity redirect');}
			if($target!==$current){$current=$target;continue;}
			if(!is_array($row['data'])||($row['data']['id']??null)!==$target){throw new WikidataLookupException('storage','Stored canonical entity has no valid data');}
			return $row['data'];
		}
		throw new WikidataLookupException('storage','Stored entity redirect chain exceeded its limit');
	}

	/** Shared source cooldown is checked only when an actual remote lookup is needed. */
	private function request(Closure $fetch): mixed {
		$started=($this->clock)();$probe=$this->store->beginSourceRequest($started,self::LEASE_US);
		try{$result=$fetch();}
		catch(WikidataLookupException $e){
			if($e->isSourceFailure()){$this->store->sourceFailed($started,$probe,($this->clock)()+$this->retryDelay*self::SECOND,$e);}
			
			throw $e;
		}
		$this->store->sourceResponded($probe);return $result;
	}

	private function fetchEntities(array $claims): void {
		foreach(array_chunk($claims,25,true) as $batch){
			try{$records=$this->request(fn()=>$this->api->entities(array_keys($batch)));}
			catch(WikidataLookupException $e){foreach($batch as $root=>$token){$this->store->fail([$root],$token,$e);}continue;}
			foreach($batch as $root=>$token){
				$record=$records[$root];$now=($this->clock)();$target=$record['id']??null;
				$old=$this->store->read([$root]);
				if($target===$root || $target===null){
					if($this->store->complete([$root],$token,$now,$target,$record)){$this->indexLinks($root,$record,$old['data'],$token,$now);}
				}else{
					$this->recordEntity($record,$token,$now);
					if($this->store->complete([$root],$token,$now,$target)){$this->indexLinks($root,null,$old['data'],$token,$now);}
				}
			}
		}
	}

	private function fetchSitelink(array $key,int $token): void {
		try{$record=$this->request(fn()=>$this->api->bySitelink($key[0],$key[1]));}
		catch(WikidataLookupException $e){$this->store->fail($key,$token,$e);return;}
		$now=($this->clock)();if($record!==null){$this->recordEntity($record,$token,$now,$key);}
		$this->store->complete($key,$token,$now,$record['id']??null);
	}

	private function recordEntity(array $record,int $token,int $now,?array $claimedLink=null): void {
		$id=$record['id'];$old=$this->store->read([$id]);
		if($this->store->observe([$id],$token,$now,$id,$record)){$this->indexLinks($id,$record,$old['data'],$token,$now,$claimedLink);}
	}

	/** Index only configured source sites and explicit lookups; all language links remain in raw data. */
	private function indexLinks(string $id,?array $record,?array $old,int $token,int $now,?array $claimedLink=null): void {
		foreach($this->indexSites as $site){
			$title=$record['sitelinks'][$site]['title']??null;$former=$old['sitelinks'][$site]['title']??null;
			if(is_string($former)&&$former!==$title){$this->store->invalidateSitelink([$site,WikidataApiClient::normalizeSitelink($site,$former)],$id,$token);}
			if(is_string($title)){$key=[$site,WikidataApiClient::normalizeSitelink($site,$title)];if($key!==$claimedLink){$this->store->observe($key,$token,$now,$id);}}
		}
	}
}
