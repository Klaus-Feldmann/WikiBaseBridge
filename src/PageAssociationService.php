<?php

declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\Config\Config;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDatabase;

/** Resolve local page identity by a published selector, using the common Wikidata data service. */
final readonly class PageAssociationService {
	private PageAssociationStore $pages;
	private WikidataStore $source;
	public function __construct(private IDatabase $db,private Config $config,private PersistentWikidataService $data) {
		$this->pages=new PageAssociationStore($db);$this->source=new WikidataStore($db);
	}
	public static function create(?PersistentWikidataService $data=null): self {
		$s=MediaWikiServices::getInstance();
		return new self($s->getDBLoadBalancerFactory()->getAutoCommitPrimaryConnection(),$s->getMainConfig(),$data??WikidataServiceFactory::create());
	}
	public static function sourceSite(Config $config): string {return (string)$config->get('WikiBaseBridgeWikidataSourceSite');}
	public static function allows(Config $config,int $ns,bool $explicit): bool {
		if($ns<0){return false;}
		$allowed=$config->get($explicit?'WikiBaseBridgeWikidataExplicitNamespaces':'WikiBaseBridgeWikidataAutoNamespaces');
		return $allowed===null?($explicit||$ns===NS_MAIN):in_array($ns,$allowed,true);
	}
	private function publishedSelector(int $pageId): ?PageAssociation {
		$rows=$this->db->newSelectQueryBuilder()->select(['pp_propname','pp_value'])->from('page_props')->where(['pp_page'=>$pageId])->caller(__METHOD__)->fetchResultSet();
		$properties=[];foreach($rows as $row){$properties[$row->pp_propname]=$row->pp_value;}
		return PageAssociation::fromProperties($properties);
	}
	private function choose(int $id,int $ns,string $title,?PageAssociation $explicit): ?PageAssociation {
		if($explicit!==null){return self::allows($this->config,$ns,true)?$explicit:null;}
		if(!self::allows($this->config,$ns,false)){return null;}
		$site=self::sourceSite($this->config);$old=$this->pages->read($id);
		// An established automatic association follows page_id when the local page is moved.
		// An unconfirmed/missing old title is instead replaced by the new title.
		if($old?->mode==='auto'&&$old->site===$site&&$this->known($old)['status']==='resolved'){return $old;}
		return PageAssociation::automatic($site,$title);
	}
	/** Called only for a published page, after core has written its page_props. No HTTP. */
	public function sync(int $pageId,?int $expectedRevision=null,bool $invalidateOnChange=false): ?PageAssociation {
		$changed=false;$reconcile=false;
		$result=$this->db->doAtomicSection(__METHOD__,function()use($pageId,$expectedRevision,&$changed,&$reconcile){
			$row=$this->db->newSelectQueryBuilder()->select(['page_namespace','page_title','page_latest','page_is_redirect'])->from('page')->where(['page_id'=>$pageId])->forUpdate()->caller(__METHOD__)->fetchRow();
			if($row===false){$this->pages->remove($pageId);return null;}
			if($expectedRevision!==null&&(int)$row->page_latest!==$expectedRevision){return null;}
			$selector=(int)$row->page_is_redirect===1?null:$this->choose($pageId,(int)$row->page_namespace,Title::makeTitle((int)$row->page_namespace,$row->page_title)->getPrefixedText(),$this->publishedSelector($pageId));
			$previous=$this->pages->read($pageId);
			if($previous!=$selector){
				$changed=true;
				// An initial implicit auto selector already agrees with an ordinary parse.
				// Do not queue a second parse for every newly indexed main-namespace page.
				$reconcile=$previous!==null||$selector?->mode!=='auto';
				if($selector===null){$this->pages->remove($pageId);}
				else{$this->pages->write($pageId,$selector,(int)(microtime(true)*1000000));}
			}
			return $selector;
		});
		if($changed&&$invalidateOnChange){WikidataPageCacheInvalidator::invalidatePages([$pageId],$reconcile);}
		return $result;
	}
	public function selector(Title $title): ?PageAssociation {
		if($title->isExternal()||!$title->canExist()||$title->getFragment()!==''){return null;}
		$id=$title->getArticleID();if($id<=0||$title->isRedirect()){return null;}
		// Read current saved parser directive, also for pages not yet rebuilt after installation.
		return $this->choose($id,$title->getNamespace(),$title->getPrefixedText(),$this->publishedSelector($id));
	}
	/** Current parser metadata only, for the existing Bridge page property provider. */
	public function parsedSelector(int $pageId,int $namespace,string $title,array $properties): ?PageAssociation {
		return $this->choose($pageId,$namespace,$title,PageAssociation::fromProperties($properties));
	}
	private static function identity(PageAssociation $selector,?array $record): array {
		if($record===null){return ['status'=>'missing'];}
		$id=$record['id']??null;
		return PageAssociation::isItem($id)?['status'=>'resolved','id'=>$id,'url'=>'https://www.wikidata.org/wiki/'.$id,'origin'=>$selector->mode]:['status'=>'error'];
	}
	/** Cached result only; used within parser/save processing where blocking network is undesirable. */
	public function known(PageAssociation $selector): array {
		$key=$selector->key();if($key===null){return ['status'=>$selector->mode==='conflict'?'error':'disabled'];}
		$trace=$this->source->trace($key);
		if($trace['state']==='missing'){return ['status'=>'missing'];}
		if($trace['state']==='resolved'){return self::identity($selector,$trace['data']);}
		if($trace['state']==='storage-error'){return ['status'=>'error'];}
		$last=end($trace['steps'])['row'];
		return ['status'=>'unavailable']+($last['error']!==null?['reason'=>$last['error']['reason']]:[]);

	}
	/** Resolve only when requested, not on all page views or maintenance runs. */
	public function resolve(Title $title): array {
		$selector=$this->selector($title);
		if($selector!==null&&$this->pages->read($title->getArticleID())===null&&!MediaWikiServices::getInstance()->getReadOnlyMode()->isReadOnly()){$selector=$this->sync($title->getArticleID());}
		if($selector===null){return ['status'=>'disabled'];}
		$key=$selector->key();if($key===null){return $this->known($selector);}
		try{$record=count($key)===1?$this->data->entities($key)[$key[0]]:$this->data->bySitelink($key[0],$key[1]);return self::identity($selector,$record);}
		catch(WikidataLookupException $e){return ['status'=>'unavailable','reason'=>$e->reason];}
	}
	public function candidateIds(string $id): array {return $this->pages->candidateIds($id);}

	/** Only a real edit calls this; refreshLinks and previews never request a remote refresh. */
	public function saved(int $pageId,int $revision): void {
		if(!$this->config->get('WikiBaseBridgeWikidataRefreshOnPageSave')){return;}
		$selector=$this->sync($pageId,$revision,true);$key=$selector?->key();if($key!==null){$this->data->requestRefresh($key);}
	}
	public function remove(int $pageId): void {$this->pages->remove($pageId);}
}
