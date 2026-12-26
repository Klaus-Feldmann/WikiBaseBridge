<?php
declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\MediaWikiServices;
use Wikimedia\ObjectCache\WANObjectCache;

/** Only during explicit migration, before MediaWiki clears the objectcache table. */
final class WikidataLegacyCache {
	public static function create(?string $override=null): WANObjectCache {
		$s=MediaWikiServices::getInstance();
		$type=$override??$GLOBALS['wgUnlinkedWikibaseCache']??null;
		if(is_string($type)&&ctype_digit($type)){$type=(int)$type;}
		if($type){
			$store=$s->getObjectCacheFactory()->getInstance($type);
			return new WANObjectCache(['cache'=>$store,'logger'=>$store->getLogger()]);
		}
		return $s->getMainWANObjectCache();
	}
	public static function base(): string {return $GLOBALS['wgUnlinkedWikibaseBaseUrl']??'https://www.wikidata.org/wiki/';}
}
