<?php
declare(strict_types=1);
namespace WikiBaseBridge;

use MediaWiki\Config\Config;
use MediaWiki\Context\RequestContext;
use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\Authority;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;
use MediaWiki\Logger\LoggerFactory;

/** Read-only search metadata; never resolve from the network, queue a job or write a page. */
final class WikidataSearchDescription {
	private array $descriptions = [];
	public function __construct(
		private readonly PageAssociationService $pages,
		private readonly WikidataStore $source,
		private readonly string $language
	) {}
	public static function create(): self {
		$s=MediaWikiServices::getInstance();
		return new self(PageAssociationService::create(),
			new WikidataStore($s->getDBLoadBalancerFactory()->getAutoCommitPrimaryConnection()),
			$s->getContentLanguage()->getCode());
	}
	public function get(Title $title, Authority $authority): ?string {
		if (!$title->getArticleID() || !$authority->authorizeRead('read',$title)) { return null; }
		try {
			$key=$this->pages->selector($title)?->key();
			if ($key===null) { return null; }
			$cacheKey=json_encode($key,JSON_THROW_ON_ERROR);
			if (!array_key_exists($cacheKey,$this->descriptions)) {
				$trace=$this->source->trace($key);
				$entity=$trace['data'];
				$text=$trace['state']==='resolved' && PageAssociation::isItem($entity['id']??null)
					? ($entity['descriptions'][$this->language]['value']??null) : null;
				$this->descriptions[$cacheKey]=is_string($text)&&trim($text)!==''?trim($text):null;
			}
			return $this->descriptions[$cacheKey];
		} catch (\Exception $e) {
			// An unreadable or damaged cached row must not break title completion.
			LoggerFactory::getInstance('WikiBaseBridge')->warning('Stored search description unavailable');
			return null;
		}
	}
	/** Discoverability for optional Action API clients, independent of SWS or ShortDescription. */
	public static function config(array &$vars, $skin, Config $config): void {
		$vars['wgWBBSearchDescriptions']=true;
	}
	/** Native REST search: fill only an unclaimed description, without taking over other providers. */
	public static function nativeSearch(array $pageIdentities, array &$descriptions): void {
		if (ExtensionRegistry::getInstance()->isLoaded('WikibaseClient')) { return; }
		$s=MediaWikiServices::getInstance();
		$authority=RequestContext::getMain()->getAuthority();
		// REST completion responses can be shared. Never enrich a non-public page via this hook.
		$public=$s->getUserFactory()->newAnonymous();
		$lookup=self::create();
		foreach ($pageIdentities as $id=>$page) {
			if (($descriptions[$id]??null)!==null && $descriptions[$id]!=='') { continue; }
			$title=Title::newFromPageIdentity($page);
			if (!$public->authorizeRead('read',$title) || !$authority->authorizeRead('read',$title)) { continue; }
			// Preserve own SHORTDESC even if the ShortDescription provider executes later.
			$own=$s->getPageProps()->getProperties($title,'shortdesc')[$id]??null;
			if (is_string($own) && trim($own)!=='') { $descriptions[$id]=trim($own); continue; }
			$text=$lookup->get($title,$authority);
			if ($text!==null) { $descriptions[$id]=$text; }
		}
	}
}
