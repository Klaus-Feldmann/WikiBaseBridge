<?php

declare( strict_types = 1 );
namespace WikiBaseBridge;

use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\Authority;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikibase\Client\WikibaseClient;
use Wikibase\Repo\WikibaseRepo;

/** Caller authorizes the hosting page; the local entity is separately read-authorized here. */
final class PageIdentityLookup {
	public function wikidata( Title $page, ?PersistentWikidataService $data = null ): array {
		return PageAssociationService::create( $data )->resolve( $page );
	}

	public function wikibase( Title $page, Authority $authority ): array {
		$registry = ExtensionRegistry::getInstance();
		if ( !$registry->isLoaded( 'WikibaseRepository' ) ) {
			return [ 'status' => 'unavailable' ];
		}
		$siteId = MediaWikiServices::getInstance()->getMainConfig()->get( 'WikiBaseBridgeLocalSiteId' );
		if ( $siteId === null ) {
			$siteId = $registry->isLoaded( 'WikibaseClient' )
				? WikibaseClient::getSite()->getGlobalId() : WikiMap::getCurrentWikiId();
		}
		if ( !is_string( $siteId ) || $siteId === '' ) {
			return [ 'status' => 'error' ];
		}
		$id = WikibaseRepo::getStore()->getEntityByLinkedTitleLookup()
			->getEntityIdForLinkedTitle( $siteId, $page->getPrefixedText() );
		if ( $id === null ) {
			return [ 'status' => 'missing' ];
		}
		$text = $id->getSerialization();
		if ( preg_match( '/\AQ[1-9][0-9]*\z/', $text ) !== 1 ) {
			return [ 'status' => 'error' ];
		}
		$entityTitle = WikibaseRepo::getEntityTitleLookup()->getTitleForId( $id );
		if ( $entityTitle === null || !$authority->authorizeRead( 'read', $entityTitle ) ) {
			return [ 'status' => 'unavailable' ];
		}
		return [ 'status' => 'resolved', 'id' => $text, 'url' => $entityTitle->getFullURL(), 'origin' => 'local-sitelink' ];
	}
}
