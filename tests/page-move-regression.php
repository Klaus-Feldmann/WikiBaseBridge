<?php
/** Native move and association regression; disposable offline SQLite wiki only. */
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\Content\ContentHandler;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Context\RequestContext;
use WikiBaseBridge\WikidataStore;
use WikiBaseBridge\WikidataLookupException;
use WikiBaseBridge\PageAssociationService;
use WikiBaseBridge\PageAssociationStore;
use WikiBaseBridge\PageAssociation;
$s=MediaWikiServices::getInstance();$cfg=$s->getMainConfig();
if(getenv('WBB_DISPOSABLE_FIXTURE')!=='1'||$cfg->get('DBtype')!=='sqlite'||!str_contains($cfg->get('SQLiteDataDir'),'/work/wbb-101/'))throw new RuntimeException('fixture only');
$db=$s->getDBLoadBalancerFactory()->getAutoCommitPrimaryConnection();$raw=new WikidataStore($db);
$admin=MediaWiki\User\User::newFromName(getenv('WBB_TEST_ADMIN')?:'EtymologyAdmin');RequestContext::getMain()->setUser($admin);
function check(bool $ok,string $label):void {if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
$now=(int)(microtime(true)*1000000);$raw->sourceFailed($now,0,$now+3600*1000000,new WikidataLookupException('transport','fixture: no network'));
$save=function(string $name,string $text,?string $model=null)use($s,$admin):Title{$title=Title::newFromText($name);$up=$s->getWikiPageFactory()->newFromTitle($title)->newPageUpdater($admin);$up->setContent('main',ContentHandler::makeContent($text,$title,$model));$rev=$up->saveRevision(CommentStoreComment::newUnsavedComment('WBB move regression'),0);if(!$rev&&!$up->wasSuccessful())throw new RuntimeException($up->getStatus()->getWikiText());DeferredUpdates::doUpdates();return Title::newFromText($name);};
$move=function(string $from,string $to,bool $redirect)use($s,$admin):void{$old=Title::newFromText($from);$pageId=$old->getArticleID();$result=$s->getMovePageFactory()->newMovePage($old,Title::newFromText($to))->move($admin,'WBB move regression',$redirect);if(!$result->isOK())throw new RuntimeException($result->getWikiText());DeferredUpdates::doUpdates();check(Title::newFromText($to)->getArticleID()===$pageId,$to.' retains page ID');};
$cat='WBB_move_missing';$has=function(string $name)use($db,$cat):bool{$id=Title::newFromText($name)->getArticleID();return (bool)$db->newSelectQueryBuilder()->select('cl_from')->from('categorylinks')->join('linktarget',null,'lt_id=cl_target_id')->where(['cl_from'=>$id,'lt_namespace'=>NS_CATEGORY,'lt_title'=>$cat])->caller(__METHOD__)->fetchField();};
$qOld='Q999999931';$qNew='Q999999932';$qExplicit='Q999999933';$stem='WBB move fixture';$old="$stem old";$new="$stem new";$direct="$stem direct";$directNew="$stem direct renamed";$local="$stem local";$localNew="$stem local renamed";$source="$stem source";$off="$stem off";$offNew="$stem off renamed";$repair="$stem prior move";
$seed=function(string $qid)use($raw){$t=(int)(microtime(true)*1000000);$raw->observe([$qid],$t,$t,$qid,['id'=>$qid,'type'=>'item','lastrevid'=>1,'claims'=>[],'labels'=>[],'sitelinks'=>[]]);};
$link=function(string $name,string $qid)use($raw){$t=(int)(microtime(true)*1000000);$raw->observe(['dewiki',$name],$t,$t,$qid);};
$service=PageAssociationService::create();$stored=new PageAssociationStore($db);
$assert=function(string $name,?array $key,?string $qid,bool $checkStore=true)use($service,$stored):void{$t=Title::newFromText($name);$selector=$service->selector($t);check($selector?->key()===$key,$name.' current selector');if($checkStore)check($stored->read($t->getArticleID())?->key()===$key,$name.' stored selector');check(($selector===null?null:($service->known($selector)['id']??null))===$qid,$name.' expected entity');};
$invoke='{{#invoke:WbbMoveProbe|category}}';$phase=getenv('WBB_TEST_PHASE');
if($phase==='seed'){
 foreach([$qOld,$qNew,$qExplicit] as $q)$seed($q);
 foreach([$old=>$qOld,$new=>$qNew,$source=>$qExplicit,$direct=>$qOld,$directNew=>$qNew,$local=>$qOld,$localNew=>$qNew,$off=>$qOld,$offNew=>$qNew,$repair=>$qNew] as $name=>$q)$link($name,$q);
 $save('Module:WbbMoveProbe','local p={} function p.category() if mw.wikibase.getEntityIdForCurrentPage() == "'.$qOld.'" then return "[[Category:'.$cat.']]" end return "" end return p','Scribunto');
 $save($old,$invoke);$save($direct,'{{#wbb-wikidata:'.$qExplicit.'}}'."\n".$invoke);$save($local,'{{#wbb-wikidata:|'.$source.'}}'."\n".$invoke);$save($off,'{{#wbb-wikidata:||0}}'."\n".$invoke);$save($repair,$invoke);
 foreach([$old,$direct,$local,$off,$repair] as $n){$t=Title::newFromText($n);$service->sync($t->getArticleID(),$t->getLatestRevID(),true);} DeferredUpdates::doUpdates();
 $assert($old,['dewiki',$old],$qOld);check($has($old),'old object initially causes category');
} elseif($phase==='move'){
 $move($old,$new,true);$move($direct,$directNew,false);$move($local,$localNew,true);$move($off,$offNew,false);
 $selector=$service->selector(Title::newFromText($new));echo 'AUTO '.json_encode($selector?->key())."\n";
 $assert($new,['dewiki',$new],$qNew);$assert($directNew,[$qExplicit],$qExplicit);$assert($localNew,['dewiki',$source],$qExplicit);$assert($offNew,null,null);check($service->selector(Title::newFromText($old))===null,'redirect has no association');
 // Simulate an existing 1.0.0 association surviving a prior move; reconcile without overwriting explicit assignments.
 $t=Title::newFromText($repair);$stored->write($t->getArticleID(),PageAssociation::automatic('dewiki',$old),$now);
 $assert($repair,['dewiki',$repair],$qNew,false);$service->sync($t->getArticleID(),$t->getLatestRevID(),true);DeferredUpdates::doUpdates();$assert($repair,['dewiki',$repair],$qNew);
} elseif($phase==='upgrade'){
 $t=Title::newFromText($new);check($stored->read($t->getArticleID())?->key()===['dewiki',$old],'1.0.0 stored automatic selector still old');check($has($new),'1.0.0 old tracking category still stored');$assert($new,['dewiki',$new],$qNew,false);
 $service->sync($t->getArticleID(),$t->getLatestRevID(),true);DeferredUpdates::doUpdates();$assert($new,['dewiki',$new],$qNew);
} elseif($phase==='verify'){
 $assert($new,['dewiki',$new],$qNew);$assert($directNew,[$qExplicit],$qExplicit);$assert($localNew,['dewiki',$source],$qExplicit);$assert($offNew,null,null);check($service->selector(Title::newFromText($offNew))?->mode==='off','disabled selector remains explicitly disabled');
 check(!$has($new),'native link jobs remove old tracking category without RPL');check(!$has($repair),'prior automatic selector reconciled');check(!$has($directNew)&&!$has($localNew),'explicit selectors retain category result');
}
