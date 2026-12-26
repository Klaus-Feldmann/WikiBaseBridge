<?php

declare(strict_types=1);
namespace WikiBaseBridge;

use Wikimedia\Rdbms\IDatabase;

/** Page IDs and source selectors are stored separately from source objects. */
final readonly class PageAssociationStore {
	public function __construct(private IDatabase $db) {}
	public function read(int $pageId): ?PageAssociation {
		$row=$this->db->newSelectQueryBuilder()->select(['sbwp_mode','sbwp_item','sbwp_site','sbwp_title'])->from('wbb_wikidata_page')
			->where(['sbwp_page'=>$pageId])->caller(__METHOD__)->fetchRow();
		return $row===false?null:new PageAssociation($row->sbwp_mode,$row->sbwp_item,$row->sbwp_site,$row->sbwp_title);
	}
	public function write(int $pageId,PageAssociation $association,int $now): void {
		$fields=['sbwp_mode'=>$association->mode,'sbwp_item'=>$association->item,'sbwp_site'=>$association->site,'sbwp_title'=>$association->title,'sbwp_updated'=>$now];
		$this->db->newInsertQueryBuilder()->insertInto('wbb_wikidata_page')->row(['sbwp_page'=>$pageId]+$fields)
			->onDuplicateKeyUpdate()->uniqueIndexFields(['sbwp_page'])->set($fields)->caller(__METHOD__)->execute();
	}
	public function idsForKey(array $key): array {
		$where=count($key)===1?['sbwp_item'=>$key[0]]:['sbwp_site'=>$key[0],'sbwp_title'=>$key[1]];
		return array_map('intval',$this->db->newSelectQueryBuilder()->select('sbwp_page')->from('wbb_wikidata_page')->where($where)->caller(__METHOD__)->fetchFieldValues());
	}

	/** Reverse association via the existing canonical entity and source-index rows. */
	public function candidateIds(string $id): array {
		$ids=[$id];$q=$this->db->newSelectQueryBuilder()->select('sbwe_id')->from('wbb_wikidata_entity')->where(['sbwe_target'=>$id,'sbwe_state'=>'resolved'])->caller(__METHOD__)->fetchFieldValues();
		$ids=array_values(array_unique(array_merge($ids,$q)));
		$result=$this->db->newSelectQueryBuilder()->select('sbwp_page')->from('wbb_wikidata_page')->where(['sbwp_item'=>$ids])->caller(__METHOD__)->fetchFieldValues();
		$links=$this->db->newSelectQueryBuilder()->select(['sbws_site','sbws_title'])->from('wbb_wikidata_sitelink')->where(['sbws_target'=>$ids,'sbws_state'=>'resolved'])->caller(__METHOD__)->fetchResultSet();
		foreach($links as $link){$result=array_merge($result,$this->db->newSelectQueryBuilder()->select('sbwp_page')->from('wbb_wikidata_page')->where(['sbwp_site'=>$link->sbws_site,'sbwp_title'=>$link->sbws_title])->caller(__METHOD__)->fetchFieldValues());}
		return array_values(array_unique(array_map('intval',$result)));
	}

	public function remove(int $pageId): void {
		$this->db->newDeleteQueryBuilder()->deleteFrom('wbb_wikidata_page')->where(['sbwp_page'=>$pageId])->caller(__METHOD__)->execute();
	}
}
