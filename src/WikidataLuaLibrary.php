<?php

declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\Extension\Scribunto\Engines\LuaCommon\LibraryBase;

final class WikidataLuaLibrary extends LibraryBase {
	public function register(): array {
		return $this->getEngine()->registerInterface(__DIR__.'/mw.wbb.lua',[
			'currentId'=>fn():array=>$this->access()->result(fn()=>$this->access()->currentId()),
			'entity'=>fn(string $id):array=>$this->access()->result(fn()=>self::luaValue($this->access()->entity($id))),
			'titleId'=>fn(string $name,?string $site=null):array=>$this->access()->result(fn()=>$this->access()->titleId($name,$site)),
			'localTitle'=>fn(string $id):array=>$this->access()->result(fn()=>$this->access()->localTitle($id)),
			'localSite'=>static fn():array=>[WikidataParserAccess::localSite()],
			'sourceSite'=>static fn():array=>[WikidataParserAccess::sourceSite()],
			'renderSnak'=>fn(array $snak):array=>$this->access()->result(fn()=>WikidataValueFormatter::plain($snak,$this->access(),$this->getParser()->getTargetLanguage())),
		]);
	}
	/** JSON sequences start at zero in PHP; Scribunto preserves numeric table keys. */
	private static function luaValue(mixed $value): mixed {
		if(!is_array($value)){return $value;}
		$list=array_is_list($value);$out=[];
		foreach($value as $key=>$entry){$out[$list?$key+1:$key]=self::luaValue($entry);}
		return $out;
	}

	private function access(): WikidataParserAccess {return WikidataParserAccess::of($this->getParser());}
}
