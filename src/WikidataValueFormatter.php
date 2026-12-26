<?php

declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\Language\Language;

/** Plain value presentation for the Lua and parser adapters, not a second data source. */
final class WikidataValueFormatter {
	public static function plain(array $snak,WikidataParserAccess $access,Language $language): string {
		$kind=$snak['snaktype']??'';
		if($kind==='somevalue'||$kind==='novalue'){return wfMessage('wbb-wikidata-'.$kind)->inLanguage($language)->text();}
		if($kind!=='value'||!isset($snak['datavalue']['type'],$snak['datavalue']['value'])){throw new WikidataLookupException('invalid-response','Invalid statement value');}
		$value=$snak['datavalue']['value'];$type=$snak['datavalue']['type'];
		if($type==='string'&&is_string($value)){return $value;}
		if(!is_array($value)){throw new WikidataLookupException('invalid-response','Invalid statement value');}
		return match($type){
			'wikibase-entityid'=>self::label(self::entityId($value),$access,$language),
			'monolingualtext'=>(string)($value['text']??''),
			'time'=>self::time($value,$language),
			'quantity'=>self::quantity($value,$access,$language),
			'globecoordinate'=>self::coordinate($value),
			default=>throw new WikidataLookupException('unsupported-value','Unsupported Wikidata value type: '.$type)
		};
	}
	private static function entityId(array $value): string {
		if(is_string($value['id']??null)&&WikidataApiClient::isEntityId($value['id'])){return $value['id'];}
		$prefix=['item'=>'Q','property'=>'P','lexeme'=>'L'][$value['entity-type']??'']??null;
		$id=$prefix!==null?$prefix.($value['numeric-id']??''):'';
		if(!WikidataApiClient::isEntityId($id)){throw new WikidataLookupException('invalid-response','Invalid statement entity ID');}return $id;
	}
	private static function label(string $id,WikidataParserAccess $access,Language $lang): string {
		$e=$access->entity($id);$terms=$e['labels']??$e['lemmas']??$e['representations']??$e['glosses']??[];
		foreach(array_merge([$lang->getCode()],$lang->getFallbackLanguages(),['mul']) as $code){if(is_string($terms[$code]['value']??null)){return $terms[$code]['value'];}}
		return $id;
	}
	private static function time(array $v,Language $lang): string {
		if(!preg_match('/^([+-])(\d+)-(\d\d)-(\d\d)T(\d\d):(\d\d):(\d\d)Z$/D',(string)($v['time']??''),$m)){throw new WikidataLookupException('invalid-response','Invalid Wikidata time');}
		$p=(int)($v['precision']??0);$y=ltrim($m[2],'0')?:'0';$year=($m[1]==='-'?'-':'').$y;
		// Preserve source calendar and precision; never supply an unknown month/day or convert calendars silently.
		if($p<9){return wfMessage('wbb-wikidata-coarse-time',$year,(string)$p)->inLanguage($lang)->text();}
		if($p===9){return $year;}
		if((int)$m[3]<1||(int)$m[3]>12){throw new WikidataLookupException('invalid-response','Invalid Wikidata month');}
		if($p===10){return $year.'-'.$m[3];}
		if((int)$m[4]<1||(int)$m[4]>31){throw new WikidataLookupException('invalid-response','Invalid Wikidata day');}
		return $year.'-'.$m[3].'-'.$m[4].($p>=12?' '.$m[5].($p>=13?':'.$m[6]:'').($p>=14?':'.$m[7]:''):'');
	}
	private static function quantity(array $v,WikidataParserAccess $access,Language $lang): string {
		$amount=(string)($v['amount']??'');if(!preg_match('/^[+-]?\d+(?:\.\d+)?$/D',$amount)){throw new WikidataLookupException('invalid-response','Invalid Wikidata quantity');}
		$unit=(string)($v['unit']??'1');$amount=ltrim($amount,'+');
		return $unit==='1'?$amount:$amount.' '.(preg_match('~^https?://www\.wikidata\.org/entity/(Q[1-9][0-9]*)$~D',$unit,$m)?self::label($m[1],$access,$lang):$unit);
	}
	private static function coordinate(array $v): string {
		if(!is_numeric($v['latitude']??null)||!is_numeric($v['longitude']??null)){throw new WikidataLookupException('invalid-response','Invalid Wikidata coordinates');}
		return $v['latitude'].', '.$v['longitude'];
	}
}
