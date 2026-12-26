<?php

declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\Extension\Scribunto\Engines\LuaCommon\LibraryBase;

/** Wikibase-compatible view of the Bridge data; all access is shared with mw.wbb. */
final class WikibaseFallbackLuaLibrary extends LibraryBase {
	public function register(): array {
		return $this->getEngine()->registerInterface(__DIR__.'/mw.wikibase.fallback.lua',[]);
	}
}
