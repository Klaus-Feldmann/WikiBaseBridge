<?php

declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Title\Title;

/** Declare a selector in ParserOutput. Previewing/parsing alone never changes a page association. */
final class WikidataRegistration {
	public static function render(Parser $parser,string $id='',string $wikipediaTitle='',string $automatic='1',string $missingCategory=''): string {
		$title=$parser->getTitle();if(!$title||$title->getNamespace()<0){return '';}
		$config=MediaWikiServices::getInstance()->getMainConfig();$site=PageAssociationService::sourceSite($config);
		try{$selector=PageAssociation::explicit($id,$wikipediaTitle,$automatic,$site);}
		catch(\InvalidArgumentException $e){if(PageAssociationService::allows($config,$title->getNamespace(),true)){$invalid=new PageAssociation('conflict');$parser->getOutput()->setPageProperty($invalid->propertyName(),$invalid->encode());}return self::notice($e->getMessage());}
		$output=$parser->getOutput();$prior=PageAssociation::fromProperties($output->getPageProperties());
		if($selector!==null){
			if(!PageAssociationService::allows($config,$title->getNamespace(),true)){return '';}
			$output->setPageProperty($selector->propertyName(),$selector->encode());
			if($prior!==null&&$prior!=$selector){return self::notice('conflicting-id');}
		}elseif($prior!==null){$selector=$prior;}
		elseif(PageAssociationService::allows($config,$title->getNamespace(),false)){$selector=PageAssociationService::create()->parsedSelector($title->getArticleID(),$title->getNamespace(),$title->getPrefixedText(),$output->getPageProperties());}
		if($selector===null||$selector->key()===null){return '';}
		$result=PageAssociationService::create()->known($selector);
		if($result['status']==='missing'){
			$category=trim($missingCategory)===''?null:Title::makeTitleSafe(NS_CATEGORY,trim($missingCategory));
			if($category&&!$category->isExternal()&&$category->getFragment()===''){$output->addCategory($category->getDBkey(),'');}
			return self::notice('missing');
		}
		if($result['status']==='unavailable'&&isset($result['reason'])){return self::notice($result['reason']==='api-error'?'api-error':'unavailable');}
		return '';
	}
	private static function notice(string $message): string {
		return Html::element('span',['class'=>'wbb-wikidata-status'],wfMessage('wbb-wikidata-registration-notice',wfMessage('wbb-wikidata-registration-'.$message)->text())->text());
	}
}
