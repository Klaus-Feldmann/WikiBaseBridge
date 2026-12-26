<?php
declare(strict_types=1);
namespace WikiBaseBridge;

final class WikidataErrorMessages {
	public static function key(string $reason): string {
		return 'wbb-wikidata-registration-'.match($reason){
			'budget'=>'limit','api-error'=>'api-error','conflict'=>'conflicting-id','invalid-id'=>'invalid-id',
			'unsupported-value'=>'unsupported-value','invalid-property'=>'invalid-property','unsupported-option'=>'unsupported-option',
			'invalid-response'=>'invalid-response','pending'=>'pending','storage','obsolete-revision','subentity-redirect'=>'storage',
			'response-limit'=>'response-limit',default=>'unavailable'
		};
	}
}
