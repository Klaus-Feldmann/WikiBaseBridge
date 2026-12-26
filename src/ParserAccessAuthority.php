<?php
declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

/** Local title reads use the parser user, never the request user or an unrestricted authority. */
final class ParserAccessAuthority {
    private const OPTION = 'wbbAccessClass';
    public static function of(Parser $parser): Authority {
        $parser->getOptions()->getOption(self::OPTION);
        return MediaWikiServices::getInstance()->getUserFactory()->newFromUserIdentity($parser->getUserIdentity());
    }
    public static function register(array &$defaults,array &$inCacheKey,array &$lazyOptions): void {
        $defaults[self::OPTION]=null;$inCacheKey[self::OPTION]=true;
    }
    public static function hash(string &$hash,User $user,array &$options): void {
        if(!in_array(self::OPTION,$options,true)){return;}
        $s=MediaWikiServices::getInstance();
        $groups=$s->getUserGroupManager()->getUserEffectiveGroups($user);sort($groups);
        // Keep per-user permission hooks from sharing title-dependent output between registered users.
        $hash.='!'.self::OPTION.'='.hash('sha256',json_encode([$user->getId(),$groups,$s->getPermissionManager()->userHasRight($user,'read')],JSON_THROW_ON_ERROR));
    }
    public static function record(Parser $parser,Title $page): void {
        if($page->canExist()&&!( $parser->getPage()!==null && $page->isSamePageAs($parser->getPage()) )){
            $parser->getOutput()->addTemplate($page,$page->getArticleID(),$page->getLatestRevID());
        }
    }
}
