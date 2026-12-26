<?php

declare( strict_types = 1 );
namespace WikiBaseBridge;

use MediaWiki\Api\ApiMain;
use MediaWiki\Context\IContextSource;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use RuntimeException;
use Wikibase\Repo\WikibaseRepo;

/** Read-only, source-qualified entity access. No cross-source fallback or forwarded remote credentials. */
final class EntityGateway {
	private ?PersistentWikidataService $data = null;
	public function __construct( private readonly IContextSource $context ) {}

	public function wikidata(): PersistentWikidataService {
		return $this->data ??= WikidataServiceFactory::create();
	}

	public function url( string $source, string $id ): ?string {
		if ( preg_match( '/\A[QP][1-9][0-9]{0,15}\z/', $id ) !== 1 ) {
			return null;
		}
		if ( $source === 'wikidata' ) {
			return 'https://www.wikidata.org/wiki/' . ( $id[0] === 'P' ? 'Property:' : '' ) . $id;
		}
		if ( $source !== 'wikibase-local' || !ExtensionRegistry::getInstance()->isLoaded( 'WikibaseRepository' ) ) {
			return null;
		}
		$title = WikibaseRepo::getEntityTitleLookup()->getTitleForId( WikibaseRepo::getEntityIdParser()->parse( $id ) );
		return $title !== null && $this->context->getAuthority()->authorizeRead( 'read', $title )
			? $title->getFullURL() : null;
	}

	/** RDF concept URI; the existing url() remains the human-facing source page URL. */
	public function conceptUri( string $source, string $id ): ?string {
		if ( preg_match( '/\AQ[1-9][0-9]*\z/', $id ) !== 1 ) { return null; }
		if ( $source === 'wikidata' ) { return 'http://www.wikidata.org/entity/' . $id; }
		if ( $source === 'wikibase-local' && $this->url( $source, $id ) !== null ) {
			return WikibaseRepo::getItemVocabularyBaseUri() . $id;
		}
		return null;
	}

	public function entities( string $source, array $ids, string $language, bool $claims ): array {
		$ids = array_values( array_unique( array_filter( $ids, fn ( string $id ): bool => $this->url( $source, $id ) !== null ) ) );
		if ( $source === 'wikidata' ) {
			$result = [];
			foreach ( $this->wikidata()->availableEntities( $ids ) as $id => $entity ) {
				if ( $entity !== null ) {
					$result[$id] = self::languageView( $entity, $language );
				}
			}
			return $result;
		}
		$result = [];
		foreach ( array_chunk( $ids, 50 ) as $batch ) {
			$params = [ 'action' => 'wbgetentities', 'ids' => implode( '|', $batch ),
				'props' => 'labels|descriptions|datatype' . ( $claims ? '|claims' : '' ),
				'languages' => $language, 'languagefallback' => 1 ];
			$context = new DerivativeContext( $this->context );
			$context->setRequest( new DerivativeRequest( $this->context->getRequest(), $params ) );
			$api = new ApiMain( $context, false, true );
			$api->execute();
			$data = $api->getResult()->getResultData();
			if ( isset( $data['error'] ) || !isset( $data['entities'] ) ) {
				throw new RuntimeException( 'Entity lookup unavailable' );
			}
			foreach ( $batch as $id ) {
				$entity = $data['entities'][$id] ?? null;
				if ( is_array( $entity ) && !array_key_exists( 'missing', $entity ) && ( $entity['id'] ?? null ) === $id ) {
					$result[$id] = $entity;
				}
			}
		}
		return $result;
	}

	/** Presentation-only language fallback; the persistent record stays exactly as supplied. */
	public static function languageView( array $entity, string $language ): array {
		$fallbacks = [ $language, ...MediaWikiServices::getInstance()->getLanguageFallback()->getAll( $language ), 'mul' ];
		foreach ( [ 'labels', 'descriptions' ] as $field ) {
			foreach ( $fallbacks as $code ) {
				$term = $entity[$field][$code] ?? null;
				if ( is_array( $term ) && is_string( $term['value'] ?? null ) ) {
					$entity[$field][$language] = $term + [ 'language' => $code ];
					break;
				}
			}
		}
		return $entity;
	}
}
