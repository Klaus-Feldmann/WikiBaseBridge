<?php
declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\Config\Config;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/** An evidence-only view of the existing data; never calls the source or changes its state. */
final class WikidataObservation {
	private int $now;
	public function __construct(private readonly WikidataStore $store,private readonly Config $config,private readonly \Wikimedia\Rdbms\IDatabase $db) {
		$this->now=(int)(microtime(true)*1000000);
	}

	private static function timestamp(int $time): ?string {
		return $time>0?gmdate('Y-m-d\TH:i:s\Z',intdiv($time,1000000)):null;
	}
	private static function error(?array $error): ?array {
		if($error===null){return null;}
		// Native remote info can mention private requested titles. Publish the exact codes,
		// HTTP status and the localizable message key, not arbitrary remote text.
		return ['reason'=>$error['reason'],'apiCode'=>$error['apiCode'],'httpStatus'=>$error['httpStatus'],
			'messageKey'=>WikidataErrorMessages::key($error['reason'])];
	}
	/** Show configured values and actual allowed IDs, including extension namespaces. */
	private function namespacePolicy(): array {
		$namespaces=MediaWikiServices::getInstance()->getNamespaceInfo()->getValidNamespaces();
		$policy=[];
		foreach(['automatic'=>false,'explicit'=>true] as $mode=>$explicit){
			$configured=$this->config->get($explicit?'WikiBaseBridgeWikidataExplicitNamespaces':'WikiBaseBridgeWikidataAutoNamespaces');
			$allowed=array_values(array_filter($namespaces,fn(int $ns)=>PageAssociationService::allows($this->config,$ns,$explicit)));
			$policy[$mode]=['configured'=>$configured,'effective'=>$allowed];
		}
		return $policy;
	}
	public function source(): array {
		$row=$this->store->sourceRow();$until=(int)($row['sbwr_until']??0);$probe=(int)($row['sbwr_probe']??0);
		$error=isset($row['sbwr_error'])?json_decode($row['sbwr_error'],true,512,JSON_THROW_ON_ERROR):null;
		return [
			'status'=>$error===null?'no-recorded-outage':($probe>$this->now?'recovery-probe-running':($until>$this->now?'cooldown':'recovery-not-tested')),
			'lastRecordedFailure'=>self::error($error),'lastRecordedAttemptAt'=>self::timestamp($error===null?0:(int)$row['sbwr_attempt']),
			'retryAfter'=>self::timestamp($until),'probeUntil'=>self::timestamp($probe),
			'connectionTested'=>false,
			'sourceSite'=>PageAssociationService::sourceSite($this->config),
			'localSite'=>WikidataParserAccess::localSite(),
			'namespacePolicy'=>$this->namespacePolicy(),
			'refreshInterval'=>(int)$this->config->get('WikiBaseBridgeWikidataRefreshInterval'),
			'missingRefreshInterval'=>(int)$this->config->get('WikiBaseBridgeWikidataMissingRefreshInterval'),
			'retryDelay'=>(int)$this->config->get('WikiBaseBridgeWikidataRetryDelay'),
			'refreshOnPageSave'=>(bool)$this->config->get('WikiBaseBridgeWikidataRefreshOnPageSave')
		];
	}
	private function step(array $step): array {
		$row=$step['row'];$ttl=(int)$this->config->get($row['state']==='missing'?'WikiBaseBridgeWikidataMissingRefreshInterval':'WikiBaseBridgeWikidataRefreshInterval');
		return ['key'=>$step['key'],'state'=>$row['state'],'target'=>$row['target'],'confirmedAt'=>self::timestamp($row['confirmed']),
			'lastAttemptAt'=>self::timestamp($row['attempt']),'refreshDue'=>$row['confirmed']>0&&$ttl>0&&$row['confirmed']+$ttl*1000000<=$this->now,
			'leaseActive'=>$row['lease']>$this->now,'leaseUntil'=>self::timestamp($row['lease']),
			'lastError'=>self::error($row['error']),'sourceRevision'=>$row['revision']?:null,
			'lastPayloadAt'=>self::timestamp($row['payload_at']),'retainedPayload'=>$row['data']!==null];
	}
	/** Caller must authorize the local page. No page lookup is required for public ID queries. */
	public function page(Title $title,?string $property,bool $includeEntity,int $offset=0,int $limit=WikidataStatementPage::DEFAULT_LIMIT,?string $snapshot=null): array {
		$selector=PageAssociationService::create()->selector($title);
		$ns=$title->getNamespace();
		$identity=['pageId'=>$title->getArticleID(),'title'=>$title->getPrefixedText(),'revisionId'=>$title->getLatestRevID(),
			'namespaceId'=>$ns,'automaticAllowed'=>PageAssociationService::allows($this->config,$ns,false),
			'explicitAllowed'=>PageAssociationService::allows($this->config,$ns,true),
			'selector'=>$selector===null?null:['mode'=>$selector->mode,'key'=>$selector->key()],
			'parserEvidence'=>WikidataParserEvidence::page($this->db,$title->getArticleID())];
		if($selector===null||$selector->key()===null){
			return $identity+['status'=>$selector?->mode==='conflict'?'conflict':($title->isRedirect()?'redirect':'disabled'),'trace'=>[]];
		}
		return $identity+$this->lookup($selector->key(),null,$property,$includeEntity,$offset,$limit,$snapshot);
	}
	public function entity(string $id,?string $property,bool $includeEntity,int $offset=0,int $limit=WikidataStatementPage::DEFAULT_LIMIT,?string $snapshot=null): array {
		return ['requestedId'=>$id]+$this->lookup([WikidataApiClient::rootId($id)],$id,$property,$includeEntity,$offset,$limit,$snapshot);
	}
	private function lookup(array $key,?string $id,?string $property,bool $includeEntity,int $offset=0,int $limit=WikidataStatementPage::DEFAULT_LIMIT,?string $snapshot=null): array {
		$trace=$this->store->trace($key);$steps=array_map($this->step(...),$trace['steps']);$last=end($steps);
		$data=$trace['data'];$state=$trace['state'];
		$status=match($state){
			'resolved'=>'available','missing'=>$last['refreshDue']?'expired-missing':'confirmed-missing',
			'unknown'=>$last['leaseActive']?'pending':($last['lastError']!==null?'failed':($last['lastAttemptAt']===null?'not-requested':'unconfirmed')),
			default=>'storage-error'
		};
		if($data!==null&&$id!==null&&str_contains($id,'-')){
			try{$data=WikidataApiClient::subentity($id,$data);if($data===null){$status='confirmed-subentity-missing';}}
			catch(WikidataLookupException){$data=null;$status='subentity-redirect';}
		}
		$result=['status'=>$status,'trace'=>$steps,'entityId'=>$data['id']??null];
		if($data!==null){
			$result['type']=$data['type']??(str_contains($data['id'],'-F')?'form':(str_contains($data['id'],'-S')?'sense':null));
			$result['sitelinkCount']=count($data['sitelinks']??[]);
			$result['sourceSitelink']=$data['sitelinks'][PageAssociationService::sourceSite($this->config)]??null;
			if($property!==null){
				$claims=$data['claims'][$property]??[];
				$result['property']=WikidataStatementPage::read($data['id'],$property,$claims,$offset,$limit,$snapshot);
			}
			if($includeEntity){
				if(strlen(json_encode($data,JSON_THROW_ON_ERROR))<=WikidataStatementPage::MAX_BYTES){$result['entity']=$data;}
				else{$result['entityStatus']='too-large';}
			}
		}
		return $result;
	}
}
