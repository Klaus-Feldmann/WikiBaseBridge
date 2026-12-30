<?php
declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\Api\ApiQueryBase;
use MediaWiki\Api\ApiQuery;
use MediaWiki\Title\Title;

/** Separate property avoids replacing ShortDescription's prop=description. */
final class ApiQueryWbbDescription extends ApiQueryBase {
	public function __construct(ApiQuery $query,string $moduleName) {
		parent::__construct($query,$moduleName,'wbbd');
	}
	public function getAllowedParams(): array {
		return ['continue'=>[self::PARAM_TYPE=>'integer',self::PARAM_MIN=>1]];
	}
	public function execute(): void {
		$params=$this->extractRequestParams();
		$lookup=WikidataSearchDescription::create();
		$pages=$this->getPageSet()->getGoodPages();ksort($pages,SORT_NUMERIC);
		foreach ($pages as $id=>$page) {
			if ($id<($params['continue']??1)) { continue; }
			$title=Title::newFromPageIdentity($page);
			$text=$lookup->get($title,$this->getAuthority());
			if ($text!==null) {
				if (!$this->getResult()->addValue(['query','pages',$id],'wbbdescription',$text)) {
					$this->setContinueEnumParameter('continue',$id);break;
				}
			}
		}
	}
}
