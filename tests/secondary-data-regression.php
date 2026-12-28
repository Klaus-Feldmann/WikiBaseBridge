<?php
/** Native MediaWiki 1.47, SQLite, no remote access; disposable fixture only. */
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\Content\ContentHandler;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Context\RequestContext;
use WikiBaseBridge\WikidataStore;
use WikiBaseBridge\WikidataLookupException;
use WikiBaseBridge\WikidataPageCacheInvalidator;
use WikiBaseBridge\PageAssociationService;
$s=MediaWikiServices::getInstance();$cfg=$s->getMainConfig();
if(getenv('WBB_DISPOSABLE_FIXTURE')!=='1'||$cfg->get('DBtype')!=='sqlite'||!str_contains($cfg->get('SQLiteDataDir'),'/work/wbb-alpha4/'))throw new RuntimeException('fixture only');
$db=$s->getDBLoadBalancerFactory()->getAutoCommitPrimaryConnection();$raw=new WikidataStore($db);
$admin=MediaWiki\User\User::newFromName(getenv('WBB_TEST_ADMIN')?:'EtymologyAdmin');RequestContext::getMain()->setUser($admin);
function check(bool $ok,string $label):void {if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
$now=(int)(microtime(true)*1000000);$raw->sourceFailed($now,0,$now+3600*1000000,new WikidataLookupException('transport','fixture: no network'));
$save=function(string $name,string $text,?string $model=null)use($s,$admin):Title{$title=Title::newFromText($name);$up=$s->getWikiPageFactory()->newFromTitle($title)->newPageUpdater($admin);$up->setContent('main',ContentHandler::makeContent($text,$title,$model));$rev=$up->saveRevision(CommentStoreComment::newUnsavedComment('WBB isolated regression'),0);if(!$rev&&!$up->wasSuccessful())throw new RuntimeException($up->getStatus()->getWikiText());DeferredUpdates::doUpdates();return Title::newFromText($name);};
$cat='WBB_fixture_missing';$has=function(string $name)use($db,$cat):bool{$id=Title::newFromText($name)->getArticleID();return (bool)$db->newSelectQueryBuilder()->select('cl_from')->from('categorylinks')->join('linktarget',null,'lt_id=cl_target_id')->where(['cl_from'=>$id,'lt_namespace'=>NS_CATEGORY,'lt_title'=>$cat])->caller(__METHOD__)->fetchField();};
$mod='WbbReconcileProbe';$q='Q999999921';$q2='Q999999922';$src='WBB fixture source title';$local='WBB fixture local title';$direct='WBB fixture direct';$remote='WBB fixture refresh';$auto='WBB fixture same title';
$invoke='{{#invoke:'.$mod.'|category}}';$seed=function($qid,$rev=1)use($raw){$t=(int)(microtime(true)*1000000);$raw->observe([$qid],$t,$t,$qid,['id'=>$qid,'type'=>'item','lastrevid'=>$rev,'claims'=>[],'labels'=>[],'sitelinks'=>[]]);};
$missing=function($key)use($raw){$t=(int)(microtime(true)*1000000);$token=$raw->claim($key,$raw->read($key),$t,30000000);if($token!==null)$raw->complete($key,$token,$t,null);};
$phase=getenv('WBB_TEST_PHASE');
if($phase==='seed'){
 $seed($q);$t=(int)(microtime(true)*1000000);$raw->observe(['dewiki',$src],$t,$t,$q);$raw->observe(['dewiki',$auto],$t,$t,$q);
 foreach([$local,$direct,$remote] as $n)$missing(['dewiki',$n]);$missing([$q2]);
 $save('Module:'.$mod,'local p={} function p.category() if not mw.wikibase.getEntityIdForCurrentPage() then return "[[Category:WBB_fixture_missing]]" end return "" end return p','Scribunto');
 foreach([$local,$direct,$remote] as $n){$save($n,$invoke);check($has($n),$n.' initially categorised');}
 $save($auto,$invoke);check(!$has($auto),'same source title immediately correct');
 $save($local,'{{#wbb-wikidata:|'.$src.'}}' . "\n" . $invoke);
 $save($direct,'{{#wbb-wikidata:'.$q.'}}' . "\n" . $invoke);
 foreach([$local,$direct] as $n){$r=PageAssociationService::create()->resolve(Title::newFromText($n));check(($r['id']??null)===$q,$n.' saved association correct');echo 'CATEGORY '.json_encode([$n,$has($n)])."\n";}
 $save($remote,'{{#wbb-wikidata:'.$q2.'}}'."\n".$invoke);check($has($remote),'confirmed missing explicit ID remains categorised');
} elseif($phase==='refresh'){
 $invalidator=new WikidataPageCacheInvalidator($db);
 $affected=$invalidator->refresh([$q2],fn()=>$seed($q2));DeferredUpdates::doUpdates();check(in_array(Title::newFromText($remote)->getArticleID(),$affected,true),'confirmed remote change invalidated affected page');
 check($has($remote),'remote category initially still stored before link job');
 check($invalidator->refresh([$q2],static fn()=>null)===[],'unchanged result causes no invalidation');
} elseif($phase==='verify'){
 foreach([$local,$direct,$remote,$auto] as $n){echo 'CATEGORY '.json_encode([$n,$has($n)])."\n";if(getenv('WBB_EXPECT_FIXED')==='1')check(!$has($n),$n.' category removed without edit or RPL');}
} elseif($phase==='remove'){
 $save($direct,$invoke);echo 'CATEGORY after removing selector '.json_encode($has($direct))."\n";
} elseif($phase==='verify-remove'){
 check($has($direct),'removing explicit selector restores category');
} elseif($phase==='stale'){
 $save($direct,'{{#wbb-wikidata:'.$q.'}}'."\n".$invoke);
 $old=Title::newFromText($direct)->getLatestRevID();
 $save($direct,'{{#wbb-wikidata:'.$q.'}}'."\n".$invoke."\nNew revision while reconciliation is queued.");
 $new=Title::newFromText($direct)->getLatestRevID();check($old!==$new,'later revision supersedes queued revision');
 $save($local,'{{#wbb-wikidata:|'.$src.'}}'."\n".$invoke."\nUnchanged association with edited text.");
 echo 'QUEUED '.json_encode($s->getJobQueueGroup()->getQueueSizes())."\n";
} elseif($phase==='verify-stale'){
 check(!$has($direct)&&!$has($local),'newest revisions retain correct membership');
 echo 'QUEUED '.json_encode($s->getJobQueueGroup()->getQueueSizes())."\n";
} elseif($phase==='verify-count'){
 $count=(int)$db->newSelectQueryBuilder()->select('cat_pages')->from('category')->where(['cat_title'=>$cat])->caller(__METHOD__)->fetchField();
 $actual=(int)$db->newSelectQueryBuilder()->select('COUNT(*)')->from('categorylinks')->join('linktarget',null,'lt_id=cl_target_id')->where(['lt_namespace'=>NS_CATEGORY,'lt_title'=>$cat])->caller(__METHOD__)->fetchField();
 echo "COUNTER $count LINKS $actual\n";check($count===$actual,'native category counter equals membership');
}

