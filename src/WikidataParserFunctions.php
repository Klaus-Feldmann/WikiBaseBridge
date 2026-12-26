<?php

declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\Html\Html;
use MediaWiki\Parser\Parser;

/** Parser functions share exactly the Lua source, current-page selector and lookup budget. */
final class WikidataParserFunctions {
	public static function property(Parser $parser,string $property='',string ...$options): string|array {return self::render($parser,$property,$options);}
	public static function statements(Parser $parser,string $property='',string ...$options): string|array {return self::render($parser,$property,$options);}
	private static function render(Parser $parser,string $property,array $options): string|array {
		$access=WikidataParserAccess::of($parser);$id=null;$property=trim($property);
		try{
			if(!WikidataApiClient::isEntityId($property)||!str_starts_with($property,'P')){throw new WikidataLookupException('invalid-property','Expected P-ID');}
			foreach($options as $option){if(str_starts_with(trim($option),'from=')){$id=trim(substr(trim($option),5));}elseif(trim($option)!==''){throw new WikidataLookupException('unsupported-option','Unsupported parser function option');}}
			$id??=$access->currentId();if($id===null){return '';}
			$entity=$access->entity($id);$claims=$entity['claims'][$property]??[];
			$preferred=[];$normal=[];foreach($claims as $claim){$rank=$claim['rank']??'normal';if($rank==='preferred'){$preferred[]=$claim;}elseif($rank==='normal'){$normal[]=$claim;}}
			$values=[];foreach($preferred?:$normal as $claim){$values[]=WikidataValueFormatter::plain($claim['mainsnak'],$access,$parser->getTargetLanguage());}
			$separator=wfMessage('comma-separator')->inLanguage($parser->getTargetLanguage())->plain();
			// Wikitext metacharacters from external values may not become executable wiki markup.
			return implode($separator,array_map(static fn(string $text):string=>wfEscapeWikiText($text),$values));
		}catch(WikidataLookupException|\InvalidArgumentException $e){return [Html::element('span',['class'=>'error'],$access->fail($e)),'isHTML'=>true,'noparse'=>true];}
	}
}
