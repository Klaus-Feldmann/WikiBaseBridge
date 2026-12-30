<?php
/** Native Action API and REST description hook regression. Disposable offline SQLite only. */
use MediaWiki\Api\ApiMain;
use MediaWiki\Context\{DerivativeContext,RequestContext};
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\Content\ContentHandler;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\User\User;
use WikiBaseBridge\{WikidataSearchDescription,WikidataStore,WikidataLookupException};
$s=MediaWikiServices::getInstance();$cfg=$s->getMainConfig();
if(getenv('WBB_DISPOSABLE_FIXTURE')!=='1'||$cfg->get('DBtype')!=='sqlite'||!str_contains($cfg->get('SQLiteDataDir'),'/work/wbb-102/'))throw new RuntimeException('fixture only');
$db=$s->getDBLoadBalancerFactory()->getAutoCommitPrimaryConnection();$raw=new WikidataStore($db);
$admin=User::newFromName(getenv('WBB_TEST_ADMIN')?:'EtymologyAdmin');$ctx=RequestContext::getMain();$ctx->setUser($admin);
function check(bool $ok,string $label):void {if(!$ok)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
$stem='WBB description fixture';$a="$stem automatic";$b="$stem explicit";$c="$stem disabled";$d="$stem unknown";$e="$stem no German";$f="$stem own";$g="$stem explicit title";$redirect="$stem redirect";$q='Q999999951';$qe='Q999999952';$src="$stem source";
$phase=getenv('WBB_TEST_PHASE');
$save=function(string $name,string $text)use($s,$admin):Title{$title=Title::newFromText($name);$up=$s->getWikiPageFactory()->newFromTitle($title)->newPageUpdater($admin);$up->setContent('main',ContentHandler::makeContent($text,$title));$rev=$up->saveRevision(CommentStoreComment::newUnsavedComment('WBB description regression'),0);if(!$rev&&!$up->wasSuccessful())throw new RuntimeException($up->getStatus()->getWikiText());DeferredUpdates::doUpdates();return Title::newFromText($name);};
if($phase==='seed'){
 $now=(int)(microtime(true)*1000000);$raw->sourceFailed($now,0,$now+3600*1000000,new WikidataLookupException('transport','fixture: no network'));
 foreach([$q=>['de'=>['language'=>'de','value'=>'Lokale Testbeschreibung'],'en'=>['language'=>'en','value'=>'English description']],$qe=>['en'=>['language'=>'en','value'=>'English only']]] as $id=>$terms){$raw->observe([$id],$now,$now,$id,['id'=>$id,'type'=>'item','lastrevid'=>1,'claims'=>[],'labels'=>[],'descriptions'=>$terms,'sitelinks'=>[]]);}
 foreach([$a=>$q,$c=>$q,$e=>$qe,$f=>$q,$src=>$q] as $n=>$id){$raw->observe(['dewiki',$n],$now,$now,$id);}
 $save($a,'Article without a subject or explicit declaration.');$save($b,'{{#wbb-wikidata:'.$q.'}}');$save($c,'{{#wbb-wikidata:||0}}');$save($d,'No source data.');$save($e,'No German term.');$own=$save($f,'Local override.');$save($g,'{{#wbb-wikidata:|'.$src.'}}');$save($redirect,'#WEITERLEITUNG [['.$a.']]');
 // Standalone fixture has no ShortDescription extension: seed the ordinary published property.
 $db->newInsertQueryBuilder()->insertInto('page_props')->row(['pp_page'=>$own->getArticleID(),'pp_propname'=>'shortdesc','pp_value'=>'Eigene Kurzbeschreibung'])->caller(__METHOD__)->execute();
 echo "SEEDED\n";return;
}
$lookup=WikidataSearchDescription::create();
if($phase==='private'){
 $anon=$s->getUserFactory()->newAnonymous();check(!$anon->authorizeRead('read',Title::newFromText($a)),'private fixture denies anonymous read');check($lookup->get(Title::newFromText($a),$anon)===null,'unreadable page yields no description');
 $t=Title::newFromText($a);$native=[$t->getArticleID()=>null];$s->getHookContainer()->run('SearchResultProvideDescription',[[$t->getArticleID()=>$t],&$native]);check($native[$t->getArticleID()]===null,'shared native results do not enrich nonpublic page');return;
}
$expected=[$a=>'Lokale Testbeschreibung',$b=>'Lokale Testbeschreibung',$c=>null,$d=>null,$e=>null,$f=>'Lokale Testbeschreibung',$g=>'Lokale Testbeschreibung',$redirect=>null];
$before=[$raw->sourceRow(),$raw->read(['dewiki',$a]),$raw->read(['dewiki',$d]),$raw->read([$q]),$s->getJobQueueGroup()->getQueueSizes()];
foreach($expected as $name=>$value){check($lookup->get(Title::newFromText($name),$admin)===$value,$name.' lookup');}
$api=function(array $params)use($ctx){$c=new DerivativeContext($ctx);$c->setRequest(new DerivativeRequest($ctx->getRequest(),$params));$a=new ApiMain($c,false,true);$a->execute();return $a->getResult()->getResultData();};
$result=$api(['action'=>'query','prop'=>'wbbdescription|pageprops','ppprop'=>'shortdesc','titles'=>implode('|',array_keys($expected))]);
foreach($result['query']['pages'] as $page){if(!isset($page['title']))continue;check(($page['wbbdescription']??null)===$expected[$page['title']],$page['title'].' Action API');}
check(count($result['query']['pages'])>=count($expected),'all requested pages returned');
$resolved=$api(['action'=>'query','prop'=>'wbbdescription','titles'=>$redirect,'redirects'=>1]);
check(($resolved['query']['pages'][Title::newFromText($a)->getArticleID()]['wbbdescription']??null)==='Lokale Testbeschreibung','redirect resolution returns the canonical description');
$prefix=$api(['action'=>'query','generator'=>'prefixsearch','gpssearch'=>$stem,'gpsnamespace'=>0,'gpslimit'=>20,'prop'=>'wbbdescription']);
check(($prefix['query']['pages'][Title::newFromText($a)->getArticleID()]['wbbdescription']??null)==='Lokale Testbeschreibung','native prefixsearch generator includes WBB description');

$native=[];$pages=[];foreach($expected as $name=>$value){$t=Title::newFromText($name);$id=$t->getArticleID();$pages[$id]=$t;$native[$id]=null;}
$native[Title::newFromText($b)->getArticleID()]='Bereits vorhandene Beschreibung';
$s->getHookContainer()->run('SearchResultProvideDescription',[$pages,&$native]);
foreach($expected as $name=>$value){if($name===$b)$value='Bereits vorhandene Beschreibung';if($name===$f)$value='Eigene Kurzbeschreibung';check($native[Title::newFromText($name)->getArticleID()]===$value,$name.' native hook');}
$vars=[];$s->getHookContainer()->run('ResourceLoaderGetConfigVars',[&$vars,'vector-2022',$cfg]);check(($vars['wgWBBSearchDescriptions']??false)===true,'optional client feature detection');
$after=[$raw->sourceRow(),$raw->read(['dewiki',$a]),$raw->read(['dewiki',$d]),$raw->read([$q]),$s->getJobQueueGroup()->getQueueSizes()];check($before===$after,'search did not write source state or enqueue work');
