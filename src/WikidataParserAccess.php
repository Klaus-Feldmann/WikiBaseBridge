<?php

declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use WeakMap;

/** One access budget for the Lua libraries and parser functions in a parser output. */
final class WikidataParserAccess {
	private static ?WeakMap $instances=null;
	private PersistentWikidataService $data;
	private PageAssociationService $pages;
	private array $lookups=[];
	private \WeakReference $parserRef;
	private function parser(): Parser {return $this->parserRef->get();}
	private function __construct(Parser $parser) {$this->parserRef=\WeakReference::create($parser);$this->data=WikidataServiceFactory::create();$this->pages=PageAssociationService::create($this->data);}
	public static function of(Parser $parser): self {
		self::$instances??=new WeakMap();$out=$parser->getOutput();return self::$instances[$out]??=new self($parser);
	}
	public static function localSite(): string {
		$config=MediaWikiServices::getInstance()->getMainConfig();$site=$config->get('WikiBaseBridgeLocalSiteId')??WikiMap::getCurrentWikiId();
		if($site===PageAssociationService::sourceSite($config)){throw new \InvalidArgumentException('Local Wikibase site ID must differ from source wiki');}
		return $site;
	}
	public static function sourceSite(): string {return PageAssociationService::sourceSite(MediaWikiServices::getInstance()->getMainConfig());}
	private function budget(array $key): void {
		WikidataParserEvidence::used($this->parser()->getOutput(),$key);
		$hash=json_encode($key,JSON_THROW_ON_ERROR);if(isset($this->lookups[$hash])){return;}
		if(!$this->parser()->incrementExpensiveFunctionCount()){throw new WikidataLookupException('budget','Wikidata lookup limit reached');}
		$this->lookups[$hash]=true;
	}
	public function entity(string $id): ?array {
		$this->budget([WikidataApiClient::rootId($id)]);$record=$this->data->entities([$id])[$id];
		if($record!==null){WikidataParserEvidence::used($this->parser()->getOutput(),[WikidataApiClient::rootId($record['id'])]);}return $record;
	}
	public function sourceEntity(string $site,string $title): ?array {
		$title=WikidataApiClient::normalizeSitelink($site,$title);$this->budget([$site,$title]);$record=$this->data->bySitelink($site,$title);
		if($record!==null){WikidataParserEvidence::used($this->parser()->getOutput(),[$record['id']]);}return $record;
	}
	private function currentSelector(): ?PageAssociation {
		$title=$this->parser()->getTitle();if(!$title||$title->isRedirect()){return null;}
		$props=$this->parser()->getOutput()->getPageProperties();
		if(PageAssociation::fromProperties($props)!==null){return $this->pages->parsedSelector($title->getArticleID(),$title->getNamespace(),$title->getPrefixedText(),$props);}
		return $this->pages->selector($title)??$this->pages->parsedSelector($title->getArticleID(),$title->getNamespace(),$title->getPrefixedText(),$props);
	}
	private function selectorId(?PageAssociation $selector): ?string {
		if($selector?->mode==='conflict'){throw new WikidataLookupException('conflict','Conflicting Wikidata association');}
		$key=$selector?->key();if($key===null){return null;}
		$record=count($key)===1?$this->entity($key[0]):$this->sourceEntity($key[0],$key[1]);
		return $record['id']??null;
	}
	public function currentId(): ?string {return $this->selectorId($this->currentSelector());}
	private function readable(Title $title): bool {
		return $title->canExist()&&!$title->isExternal()&&$title->getFragment()===''&&ParserAccessAuthority::of($this->parser())->authorizeRead('read',$title);
	}
	public function titleId(string $name,?string $site=null): ?string {
		if($site!==null&&$site!==self::localSite()){return $this->sourceEntity($site,$name)['id']??null;}
		$title=Title::newFromText($name);if(!$title||!$this->readable($title)){return null;}
		if($this->parser()->getTitle()?->isSamePageAs($title)){return $this->currentId();}
		ParserAccessAuthority::record($this->parser(),$title);
		return $this->selectorId($this->pages->selector($title));
	}
	/** Return only an authorized local association, preferring the current page; never invent a source sitelink. */
	public function localTitle(string $id): ?string {
		if(!PageAssociation::isItem($id)){return null;}
		$current=$this->parser()->getTitle();$selector=$this->currentSelector();
		if($current&&$selector&&$this->readable($current)&&($this->pages->known($selector)['id']??null)===$id){return $current->getPrefixedText();}
		$found=[];
		foreach($this->pages->candidateIds($id) as $pageId){
			$title=Title::newFromID($pageId);if(!$title||!$this->readable($title)){continue;}
			$selector=$this->pages->selector($title);if($selector===null||($this->pages->known($selector)['id']??null)!==$id){continue;}
			$found[]=$title;if(count($found)>1){return null;}
		}
		if(count($found)!==1){return null;}
		ParserAccessAuthority::record($this->parser(),$found[0]);return $found[0]->getPrefixedText();
	}
	public function fail(\Throwable $e): string {
		$this->parser()->getOutput()->updateCacheExpiry(60);
		$reason=$e instanceof WikidataLookupException?$e->reason:'invalid-id';
		WikidataParserEvidence::error($this->parser()->getOutput(),$reason,$e instanceof WikidataLookupException?$e->apiCode:null,$e instanceof WikidataLookupException?$e->httpStatus:null);
		return wfMessage(WikidataErrorMessages::key($reason))->inContentLanguage()->text();
	}
	/** Scribunto reads a tagged result so confirmed absence and temporary failure are distinguishable. */
	public function result(callable $fn): array {
		try{return [['ok'=>true,'value'=>$fn()]];}catch(WikidataLookupException|\InvalidArgumentException $e){return [['ok'=>false,'message'=>$this->fail($e)]];}
	}
}
