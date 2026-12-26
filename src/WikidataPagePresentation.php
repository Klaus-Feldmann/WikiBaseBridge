<?php
declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Output\OutputPage;
use MediaWiki\Title\Title;
use MediaWiki\Permissions\Authority;
use MediaWiki\Registration\ExtensionRegistry;

/** Existing source sitelinks in native MediaWiki navigation, without causing a remote request. */
final class WikidataPagePresentation {
	private const LINKS='wbb-language-links';
	private static function known(Title $title,Authority $authority): ?array {
		if(!$title->getArticleID()||!$authority->authorizeRead('read',$title)){return null;}
		$selector=PageAssociationService::create()->selector($title);
		if($selector?->key()===null){return null;}
		$s=MediaWikiServices::getInstance();
		$trace=(new WikidataStore($s->getDBLoadBalancerFactory()->getAutoCommitPrimaryConnection()))->trace($selector->key());
		return $trace['state']==='resolved'&&PageAssociation::isItem($trace['data']['id']??null)?$trace['data']:null;
	}
	private static function sourceUrl(string $code,string $mapped,array $link): ?string {
		$title=$link['title']??null;
		if(!is_string($title)||trim($title)===''||preg_match('/[\x00-\x1f\x7f]/',$title)){return null;}
		$url=$link['url']??null;
		if(is_string($url)){
			$parts=parse_url($url);
			if(is_array($parts)&&($parts['scheme']??null)==='https'&&in_array($parts['host']??null,[$code.'.wikipedia.org',$mapped.'.wikipedia.org'],true)&&
				str_starts_with($parts['path']??'','/wiki/')&&!isset($parts['user'])&&!isset($parts['pass'])&&!isset($parts['port'])){return $url;}
		}
		return 'https://'.$mapped.'.wikipedia.org/wiki/'.rawurlencode(str_replace(' ','_',$title));
	}
	public static function languageLinks(OutputPage $out): void {
		$s=MediaWikiServices::getInstance();$cfg=$s->getMainConfig();
		if(ExtensionRegistry::getInstance()->isLoaded('WikibaseClient')||$cfg->get('HideInterlanguageLinks')||
			!$out->isArticle()||$out->getRequest()->getVal('action','view')!=='view'||$out->getRequest()->getVal('oldid')!==null){return;}
		$title=$out->getTitle();if(!$title){return;}
		$entity=self::known($title,$out->getAuthority());if($entity===null){return;}
		$existing=[];foreach($out->getLanguageLinks() as $link){$existing[explode(':',$link,2)[0]]=true;}
		$added=[];$urls=[];$map=$cfg->get('InterlanguageLinkCodeMap');$names=$s->getLanguageNameUtils();
		foreach($entity['sitelinks']??[] as $site=>$link){
			if(!is_array($link)||!preg_match('/\A([a-z0-9_-]+)wiki\z/',$site,$m)){continue;}
			$code=str_replace('_','-',$m[1]);$mapped=$map[$code]??$code;
			if(!preg_match('/\A[a-z0-9-]+\z/',$mapped)||$names->getLanguageName($mapped)===''||isset($existing[$code])){continue;}
			$url=self::sourceUrl($code,$mapped,$link);if($url===null){continue;}
			$added[]=$code.':'.$link['title'];$urls[$code]=$url;$existing[$code]=true;
		}
		$out->setProperty(self::LINKS,$urls);$out->addLanguageLinks($added);
	}
	/** Native Skin helper still supplies language labels, tooltip, and menu data. */
	public static function languageUrl(array &$link,Title $linkTitle,Title $title,OutputPage $out): void {
		$source=$out->getProperty(self::LINKS)??[];
		$code=$linkTitle->getInterwiki();if(isset($source[$code])){$link['href']=$source[$code];}
	}
	public static function info($context,array &$pageInfo): void {
		if(ExtensionRegistry::getInstance()->isLoaded('WikibaseClient')){return;}
		$title=$context->getTitle();if(!$title||!$title->getArticleID()||!$context->getAuthority()->authorizeRead('read',$title)){return;}
		$s=MediaWikiServices::getInstance();$db=$s->getDBLoadBalancerFactory()->getAutoCommitPrimaryConnection();
		$view=(new WikidataObservation(new WikidataStore($db),$s->getMainConfig(),$db))->page($title,null,false);
		if($view['status']==='disabled'&&$view['selector']===null){return;}
		$id=$view['entityId']??null;
		$value=PageAssociation::isItem($id)?Html::element('a',['href'=>'https://www.wikidata.org/wiki/'.$id],$id):
			$context->msg(match($view['status']){
				'confirmed-missing'=>'wbb-wikidata-registration-missing',
				'expired-missing'=>'wbb-wikidata-info-expired-missing',
				'disabled'=>'wbb-wikidata-registration-disabled',
				'conflict'=>'wbb-wikidata-registration-conflicting-id',
				'pending'=>'wbb-wikidata-registration-pending',
				'failed'=>'wbb-wikidata-info-failed',
				'storage-error'=>'wbb-wikidata-registration-storage',
				default=>'wbb-wikidata-info-not-requested'
			});
		$pageInfo['header-basic'][]=[$context->msg('wbb-wikidata-info-label'),$value];
	}
	public static function toolbox($skin,array &$sidebar): void {
		if(ExtensionRegistry::getInstance()->isLoaded('WikibaseClient')){return;}
		$title=$skin->getTitle();if(!$title){return;}
		$entity=self::known($title,$skin->getAuthority());
		if($entity!==null){$sidebar['TOOLBOX']['wbb-wikidata']=['msg'=>'wbb-wikidata-toolbox','href'=>'https://www.wikidata.org/wiki/'.$entity['id'],'id'=>'t-wbb-wikidata'];}
	}
}
