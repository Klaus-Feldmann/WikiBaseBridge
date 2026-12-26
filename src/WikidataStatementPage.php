<?php
declare(strict_types=1);
namespace WikiBaseBridge;

/** Bounded, deterministic pages of complete statements from one stored snapshot. */
final class WikidataStatementPage {
	public const DEFAULT_LIMIT = 50;
	public const MAX_LIMIT = 100;
	public const MAX_BYTES = 200000;

	public static function read(string $id,string $property,array $claims,int $offset,int $limit,?string $expectedSnapshot): array {
		if($offset<0||$limit<1||$limit>self::MAX_LIMIT){throw new \InvalidArgumentException('Invalid statement page');}
		$claims=array_values($claims);$count=count($claims);
		$snapshot=hash('sha256',json_encode([$id,$property,$claims],JSON_THROW_ON_ERROR));
		$result=['id'=>$property,'statementCount'=>$count,'status'=>$count===0?'no-statements':'available',
			'snapshot'=>$snapshot,'offset'=>$offset,'limit'=>$limit,'returnedCount'=>0,'statements'=>[],
			'hasMore'=>false,'nextOffset'=>null];
		if($expectedSnapshot!==null&&!hash_equals($snapshot,$expectedSnapshot)){
			$result['status']='snapshot-changed';return $result;
		}
		if($offset>$count){$result['status']='offset-out-of-range';return $result;}
		$bytes=2; // JSON array brackets; count commas and complete encoded statements.
		for($i=$offset;$i<$count&&$i-$offset<$limit;$i++){
			$size=strlen(json_encode($claims[$i],JSON_THROW_ON_ERROR));$separator=$i===$offset?0:1;
			if($bytes+$separator+$size>self::MAX_BYTES){
				if($i===$offset){
					$result['status']='statement-too-large';$result['blockedOffset']=$i;$result['statementBytes']=$size;
				}
				break;
			}
			$result['statements'][]=$claims[$i];$bytes+=$separator+$size;
		}
		$result['returnedCount']=count($result['statements']);$next=$offset+$result['returnedCount'];
		$result['hasMore']=$next<$count;
		// In the blocked case the caller may explicitly choose a later offset; never skip silently.
		if($result['hasMore']&&$result['returnedCount']>0){$result['nextOffset']=$next;}
		return $result;
	}
}
