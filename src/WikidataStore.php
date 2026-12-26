<?php

declare(strict_types=1);
namespace WikiBaseBridge;

use Wikimedia\Rdbms\IDatabase;

/** SQL store for raw public Wikidata data, independent of SWS Subjects and local page associations. */
final readonly class WikidataStore {
	public function __construct(private IDatabase $db) {}

	/** The public Wikidata endpoint has one durable, wiki-wide outage state. */
	public function sourceRow(): ?array {
		$row=$this->db->newSelectQueryBuilder()->select(['sbwr_until','sbwr_probe','sbwr_attempt','sbwr_error'])
			->from('wbb_wikidata_source')->where(['sbwr_id'=>'wikidata'])->caller(__METHOD__)->fetchRow();
		return $row===false?null:(array)$row;
	}

	/** Normal access is not serialized; following an outage only one worker can test recovery. */
	public function beginSourceRequest(int $now,int $lease): int {
		$row=$this->sourceRow();
		if($row===null||$row['sbwr_error']===null){return 0;}
		if((int)$row['sbwr_until']<=$now&&(int)$row['sbwr_probe']<=$now){
			$probe=$now+$lease;
			$this->db->newUpdateQueryBuilder()->update('wbb_wikidata_source')->set(['sbwr_probe'=>$probe,'sbwr_attempt'=>$now])
				->where(['sbwr_id'=>'wikidata','sbwr_attempt'=>$row['sbwr_attempt'],'sbwr_until'=>$row['sbwr_until'],'sbwr_probe'=>$row['sbwr_probe']])->caller(__METHOD__)->execute();
			if($this->db->affectedRows()===1){return $probe;}
		}
		$e=json_decode($row['sbwr_error'],true,512,JSON_THROW_ON_ERROR);
		throw new WikidataLookupException($e['reason'],$e['message'],$e['apiCode'],$e['httpStatus']);
	}

	public function sourceFailed(int $started,int $probe,int $until,WikidataLookupException $error): void {
		$this->db->newInsertQueryBuilder()->insertInto('wbb_wikidata_source')->row(['sbwr_id'=>'wikidata'])->ignore()->caller(__METHOD__)->execute();
		$old=$this->sourceRow();
		if($old===null||(int)$old['sbwr_attempt']>$started||($probe!==0&&(int)$old['sbwr_probe']!==$probe)){return;}
		$this->db->newUpdateQueryBuilder()->update('wbb_wikidata_source')->set([
			'sbwr_until'=>$until,'sbwr_probe'=>0,'sbwr_attempt'=>$started,'sbwr_error'=>json_encode([
				'reason'=>$error->reason,'message'=>$error->getMessage(),'apiCode'=>$error->apiCode,'httpStatus'=>$error->httpStatus
			],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE)
		])->where(['sbwr_id'=>'wikidata','sbwr_attempt'=>$old['sbwr_attempt'],'sbwr_probe'=>$old['sbwr_probe']])->caller(__METHOD__)->execute();
	}

	/** Only a reserved recovery probe can close an active outage state. */
	public function sourceResponded(int $probe): void {
		if($probe===0){return;}
		$this->db->newUpdateQueryBuilder()->update('wbb_wikidata_source')->set(['sbwr_until'=>0,'sbwr_probe'=>0,'sbwr_error'=>null])
			->where(['sbwr_id'=>'wikidata','sbwr_probe'=>$probe])->caller(__METHOD__)->execute();
	}

	/** The key is either [root ID] or [site ID, normalized source title]. */
	private function location(array $key): array {
		return count($key) === 1
			? ['wbb_wikidata_entity','sbwe',['sbwe_id'=>$key[0]]]
			: ['wbb_wikidata_sitelink','sbws',['sbws_site'=>$key[0],'sbws_title'=>$key[1]]];
	}

	/** Timestamps use Unix microseconds; error describes the most recent attempt, not the last good data. */
	public function read(array $key): array {
		[$table,$p,$where] = $this->location($key);
		$fields = ['state','target','confirmed','attempt','lease','error'];
		if ($p === 'sbwe') { array_push($fields,'data','revision','payload_at'); }
		$aliases = []; foreach ($fields as $field) { $aliases[$field] = $p.'_'.$field; }
		$row = $this->db->newSelectQueryBuilder()->select($aliases)->from($table)->where($where)->caller(__METHOD__)->fetchRow();
		if ($row === false) { return ['state'=>'unknown','target'=>null,'confirmed'=>0,'attempt'=>0,'lease'=>0,'error'=>null,'data'=>null,'revision'=>0,'payload_at'=>0]; }
		$r = (array)$row;
		foreach (['confirmed','attempt','lease','revision','payload_at'] as $name) { $r[$name] = (int)($r[$name] ?? 0); }
		foreach (['error','data'] as $name) { $r[$name] = isset($r[$name]) ? json_decode($r[$name],true,512,JSON_THROW_ON_ERROR) : null; }
		return $r;
	}

	/** Observe the stored canonical chain without preparing, scheduling or fetching anything. */
	public function trace(array $key): array {
		$visited=[];$steps=[];
		for($i=0;$i<6;$i++){
			$hash=json_encode($key,JSON_THROW_ON_ERROR);
			if(isset($visited[$hash])){break;}$visited[$hash]=true;
			$row=$this->read($key);$steps[]=['key'=>$key,'row'=>$row];
			if($row['state']!=='resolved'){return ['steps'=>$steps,'state'=>$row['state'],'data'=>null];}
			$target=$row['target'];
			if(!is_string($target)||!WikidataApiClient::isEntityId($target)||WikidataApiClient::rootId($target)!==$target){break;}
			if(count($key)===1&&$target===$key[0]){
				if(is_array($row['data'])&&($row['data']['id']??null)===$target){
					return ['steps'=>$steps,'state'=>'resolved','data'=>$row['data']];
				}
				break;
			}
			$key=[$target];
		}
		return ['steps'=>$steps,'state'=>'storage-error','data'=>null];
	}

	private function ensure(array $key): void {
		[$table,$p,$where] = $this->location($key);
		$this->db->newInsertQueryBuilder()->insertInto($table)->row($where+[$p.'_state'=>'unknown'])->ignore()->caller(__METHOD__)->execute();
	}

	/** Reserve a bounded lease via compare-and-set. No transaction is held over the HTTP call. */
	public function claim(array $key, array $old, int $now, int $leaseUs): ?int {
		if ($old['lease'] > $now) { return null; }
		if ($old['attempt'] === 0) { $this->ensure($key); }
		[$table,$p,$where] = $this->location($key);
		$token = max($now,$old['attempt']+1);
		$this->db->newUpdateQueryBuilder()->update($table)->set([$p.'_attempt'=>$token,$p.'_lease'=>$token+$leaseUs])
			->where($where+[$p.'_attempt'=>$old['attempt'],$p.'_lease'=>$old['lease']])->caller(__METHOD__)->execute();
		return $this->db->affectedRows() === 1 ? $token : null;
	}

	/** A failed fetch never overwrites the last confirmed state, payload or revision. */
	public function fail(array $key, int $token, WikidataLookupException $error): void {
		[$table,$p,$where] = $this->location($key);
		$this->db->newUpdateQueryBuilder()->update($table)->set([$p.'_lease'=>0,$p.'_error'=>json_encode([
			'reason'=>$error->reason,'message'=>$error->getMessage(),'apiCode'=>$error->apiCode,'httpStatus'=>$error->httpStatus
		],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE)])->where($where+[$p.'_attempt'=>$token])->caller(__METHOD__)->execute();
	}

	/** Complete a claimed lookup; raw data is written only on the canonical entity row. */
	public function complete(array $key, int $token, int $now, ?string $target, ?array $payload = null): bool {
		$old = $this->read($key);
		if ($payload !== null && $old['revision'] > $payload['lastrevid']) {
			$this->fail($key,$token,new WikidataLookupException('obsolete-revision','Wikidata returned an older revision'));
			return false;
		}
		[$table,$p,$where] = $this->location($key);
		$set = $this->confirmation($p,$target,$payload,$now);
		$this->db->newUpdateQueryBuilder()->update($table)->set($set)->where($where+[$p.'_attempt'=>$token])->caller(__METHOD__)->execute();
		return $this->db->affectedRows() === 1;
	}

	/** Also store an entity or a sitelink discovered by a different selector, without an extra fetch. */
	public function observe(array $key, int $started, int $now, string $target, ?array $payload = null): bool {
		$old = $this->read($key);
		if ($old['attempt'] > $started || $old['confirmed'] > $started ||
			($payload !== null && $old['revision'] > $payload['lastrevid'])) { return false; }
		if ($old['attempt'] === 0) { $this->ensure($key); }
		[$table,$p,$where] = $this->location($key);
		$set = $this->confirmation($p,$target,$payload,$now)+[$p.'_attempt'=>$started];
		$this->db->newUpdateQueryBuilder()->update($table)->set($set)->where($where+[$p.'_attempt'=>$old['attempt'],$p.'_lease'=>$old['lease']])->caller(__METHOD__)->execute();
		return $this->db->affectedRows() === 1;
	}

	/** A removed source sitelink becomes unknown, not a confirmed missing title. */
	public function invalidateSitelink(array $key,string $target,int $started): void {
		[$table,$p,$where] = $this->location($key);
		$old=$this->read($key);
		if ($old['target']!==$target || $old['attempt']>$started || $old['confirmed']>$started || $old['lease']>0) { return; }
		$this->db->newUpdateQueryBuilder()->update($table)->set([$p.'_state'=>'unknown',$p.'_target'=>null,$p.'_confirmed'=>0,$p.'_error'=>null])
			->where($where+[$p.'_attempt'=>$old['attempt'],$p.'_lease'=>$old['lease'],$p.'_target'=>$target])->caller(__METHOD__)->execute();
	}

	/** One-time migration: insert confirmed historical data only if the key does not exist. */
	public function importConfirmed(array $key,string $target,int $confirmed,?array $payload=null): bool {
		[$table,$p,$where]=$this->location($key);
		$this->db->newInsertQueryBuilder()->insertInto($table)->row(
			$where+$this->confirmation($p,$target,$payload,$confirmed)+[$p.'_attempt'=>$confirmed]
		)->ignore()->caller(__METHOD__)->execute();
		return $this->db->affectedRows()===1;
	}

	private function confirmation(string $p, ?string $target, ?array $payload, int $now): array {
		$set = [$p.'_state'=>$target === null ? 'missing' : 'resolved',$p.'_target'=>$target,
			$p.'_confirmed'=>$now,$p.'_lease'=>0,$p.'_error'=>null];
		// Confirmed deletion retains last-good data but the state is missing (not served).
		if ($p === 'sbwe' && $payload !== null) {
			$set += ['sbwe_data'=>json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
				'sbwe_revision'=>$payload['lastrevid'],'sbwe_payload_at'=>$now];
		}
		return $set;
	}
}
