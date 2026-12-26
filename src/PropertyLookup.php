<?php

declare( strict_types = 1 );
namespace WikiBaseBridge;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiMain;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\IContextSource;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Request\DerivativeRequest;
use RuntimeException;
use Wikibase\Repo\WikibaseRepo;

/** Source-specific property lookup, independent of consumer field types. */
final class PropertyLookup {
    public static function lookup(IContextSource $contextSource,array $p): array {
		$query = trim( $p['query'] );
		if ( preg_match( '/\Ap[1-9][0-9]*\z/i', $query ) === 1 ) {
			$query = strtoupper( $query );
		}
		if ( $query === '' || strlen( $query ) > 256 ||
			( $p['mode'] === 'resolve' && preg_match( '/\AP[1-9][0-9]{0,15}\z/', $query ) !== 1 ) ||
			preg_match( '/\A[a-z]{2,12}(?:-[a-z0-9]{1,12})*\z/', $p['language'] ) !== 1
		) {
			throw new \InvalidArgumentException('Invalid property lookup');
		}
		$language = $p['language'];
		$params = $p['mode'] === 'resolve' ? [ 'action' => 'wbgetentities', 'ids' => $query,
			'props' => 'labels|descriptions|datatype', 'languages' => $language, 'languagefallback' => 1 ] :
			[ 'action' => 'wbsearchentities', 'search' => $query, 'type' => 'property',
				'language' => $language, 'uselang' => $language, 'limit' => 10 ];
			if ( $p['source'] === 'wikidata' ) {
				$service = WikidataServiceFactory::create();
				if ( $p['mode'] === 'resolve' || preg_match( '/\AP[1-9][0-9]{0,15}\z/', $query ) === 1 ) {
					$entity = $service->entities( [$query] )[$query];
					$data = [ 'entities' => $entity === null ? [] : [
						$entity['id'] => EntityGateway::languageView( $entity, $language )
					] ];
					$resolvedId = $entity['id'] ?? $query;
				} else {
					$cache = MediaWikiServices::getInstance()->getMainWANObjectCache();
					$data = [ 'search' => $cache->getWithSetCallback(
						$cache->makeKey( 'WikiBaseBridge', 'property-search', hash( 'sha256', json_encode( [$query, $language] ) ) ),
						60, static fn () => $service->searchProperties( $query, $language )
					) ];
				}
				$link = static fn ( string $id ): string => 'https://www.wikidata.org/wiki/Property:' . $id;
			} else {
				if ( !ExtensionRegistry::getInstance()->isLoaded( 'WikibaseRepository' ) ) {
					throw new RuntimeException( 'Local repository unavailable' );
				}
				$context = new DerivativeContext( $contextSource );
				$context->setRequest( new DerivativeRequest( $contextSource->getRequest(), $params ) );
				$api = new ApiMain( $context, false, true );
				$api->execute();
				$data = $api->getResult()->getResultData();
				$link = function ( string $id ) use ($contextSource): ?string {
					$entityId = WikibaseRepo::getEntityIdParser()->parse( $id );
					$title = WikibaseRepo::getEntityTitleLookup()->getTitleForId( $entityId );
					return $title !== null && $contextSource->getAuthority()->authorizeRead( 'read', $title )
						? $title->getFullURL() : null;
				};
			}
			if ( isset( $data['error'] ) ) {
				throw new RuntimeException( 'Property lookup failed' );
			}
			$items = $p['mode'] === 'resolve' || isset( $resolvedId )
				? PropertyResults::fromEntity( $data, $resolvedId ?? $query, $language, $link )
				: PropertyResults::fromSearch( $data, $link );
            return [ 'version' => 1, 'source' => $p['source'], 'mode' => $p['mode'], 'query' => $query, 'items' => $items ];
    }

	public static function allowedParams(string $language): array {
		return [
            'source' => [ ApiBase::PARAM_TYPE => [ 'wikidata', 'wikibase-local' ], ApiBase::PARAM_REQUIRED => true ],
			'query' => [ ApiBase::PARAM_TYPE => 'string', ApiBase::PARAM_REQUIRED => true ],
			'mode' => [ ApiBase::PARAM_TYPE => [ 'search', 'resolve' ], ApiBase::PARAM_DFLT => 'search' ],
			'language' => [ ApiBase::PARAM_TYPE => 'string', ApiBase::PARAM_DFLT => $language ],
		];
	}
}
