<?php
declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\Api\ApiBase;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/** Observation of existing Bridge state; no arbitrary SQL, remote access, refresh or parse. */
final class ApiWikidataStatus extends ApiBase {
	public function execute(): void {
		$this->getMain()->setCacheMode('private');
		$p=$this->extractRequestParams();
		$selectors=(int)isset($p['title'])+(int)isset($p['pageid'])+(int)isset($p['id']);
		if(($p['property']===null&&(isset($p['offset'])||isset($p['limit'])||isset($p['snapshot'])))||
			(isset($p['snapshot'])&&!preg_match('/\A[a-f0-9]{64}\z/',$p['snapshot']))||
			($p['includeentity']&&$p['property']!==null)||$selectors>1||($selectors===0&&($p['property']!==null||$p['includeentity']))||
			($p['id']!==null&&!WikidataApiClient::isEntityId($p['id']))||
			($p['property']!==null&&(!str_starts_with($p['property'],'P')||!WikidataApiClient::isEntityId($p['property'])))){
			$this->dieWithError('wbb-wikidata-status-invalid','invalidinput');
		}
		$s=MediaWikiServices::getInstance();
		$db=$s->getDBLoadBalancerFactory()->getAutoCommitPrimaryConnection();
		$observer=new WikidataObservation(new WikidataStore($db),$s->getMainConfig(),$db);
		$data=['version'=>1,'observedOnly'=>true,'source'=>$observer->source()];
		if(isset($p['title'])||isset($p['pageid'])){
			$title=isset($p['pageid'])?Title::newFromID($p['pageid']):Title::newFromText($p['title']);
			if(!$title||$title->isExternal()||$title->hasFragment()||!$title->canExist()||!$this->getAuthority()->authorizeRead('read',$title)||!$title->getArticleID()){
				$this->dieWithError('wbb-unavailable','unavailable');
			}
			$data['lookup']=$observer->page($title,$p['property'],$p['includeentity'],$p['offset']??0,$p['limit']??WikidataStatementPage::DEFAULT_LIMIT,$p['snapshot']);
		}elseif(isset($p['id'])){
			$data['lookup']=$observer->entity($p['id'],$p['property'],$p['includeentity'],$p['offset']??0,$p['limit']??WikidataStatementPage::DEFAULT_LIMIT,$p['snapshot']);
		}
		if(!$this->getResult()->addValue(null,$this->getModuleName(),$data)){
			$this->dieWithError('wbb-wikidata-status-too-large','result-too-large');
		}
	}
	public function getAllowedParams(): array {
		return [
			'title'=>[self::PARAM_TYPE=>'string'],
			'pageid'=>[self::PARAM_TYPE=>'integer',self::PARAM_MIN=>1],
			'id'=>[self::PARAM_TYPE=>'string'],'property'=>[self::PARAM_TYPE=>'string'],
			'offset'=>[self::PARAM_TYPE=>'integer',self::PARAM_MIN=>0,self::PARAM_MAX=>2147483647],
			'limit'=>[self::PARAM_TYPE=>'integer',self::PARAM_MIN=>1,self::PARAM_MAX=>WikidataStatementPage::MAX_LIMIT],
			'snapshot'=>[self::PARAM_TYPE=>'string'],
			'includeentity'=>[self::PARAM_TYPE=>'boolean',self::PARAM_DFLT=>false]
		];
	}
	public function isWriteMode(): bool {return false;}
}
