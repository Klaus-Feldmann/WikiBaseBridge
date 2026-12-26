<?php
declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\Parser\ParserOutput;
use Wikimedia\Rdbms\IDatabase;

/** Native secondary metadata: bounded parser evidence and an exact reverse dependency key. */
final class WikidataParserEvidence {
	// MySQL/MariaDB core pp_propname is VARBINARY(60); also avoid the selector prefix swsbase_wd_.
	private const USE_PREFIX='swsbase_wdu_';
	private const ERROR_PREFIX='swsbase_wde_';
	private static function name(string $prefix,array $data): string {
		return $prefix.sha1(json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
	}
	public static function used(ParserOutput $out,array $key): void {
		$out->setPageProperty(self::name(self::USE_PREFIX,$key),json_encode($key,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
	}
	public static function error(ParserOutput $out,string $reason,?string $code,?int $http): void {
		$data=['reason'=>$reason,'apiCode'=>$code,'httpStatus'=>$http,'messageKey'=>WikidataErrorMessages::key($reason)];
		$out->setPageProperty(self::name(self::ERROR_PREFIX,$data),json_encode($data,JSON_THROW_ON_ERROR));
	}
	public static function page(IDatabase $db,int $pageId): array {
		$uses=[];$errors=[];$complete=true;
		foreach($db->newSelectQueryBuilder()->select(['pp_propname','pp_value'])->from('page_props')
			->where(['pp_page'=>$pageId])->caller(__METHOD__)->fetchResultSet() as $row){
			$name=(string)$row->pp_propname;
			if(str_starts_with($name,self::USE_PREFIX)){if(count($uses)<200){$uses[]=json_decode($row->pp_value,true,512,JSON_THROW_ON_ERROR);}else{$complete=false;}}
			elseif(str_starts_with($name,self::ERROR_PREFIX)){if(count($errors)<100){$error=json_decode($row->pp_value,true,512,JSON_THROW_ON_ERROR);$error['messageKey']=WikidataErrorMessages::key($error['reason']);$errors[]=$error;}else{$complete=false;}}
		}
		return ['basis'=>'published-secondary-data','complete'=>$complete,'lookups'=>$uses,'errors'=>$errors];
	}
	public static function pageIds(IDatabase $db,array $key): array {
		return array_map('intval',$db->newSelectQueryBuilder()->select('pp_page')->from('page_props')
			->where(['pp_propname'=>self::name(self::USE_PREFIX,$key)])->caller(__METHOD__)->fetchFieldValues());
	}
}
