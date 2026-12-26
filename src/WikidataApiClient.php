<?php

declare( strict_types = 1 );
namespace WikiBaseBridge;

use Closure;
use InvalidArgumentException;
use JsonException;

/**
 * Read-only raw Wikidata access. One instance per logical operation, with a shared budget
 * and in-memory reuse. Persistent storage and refresh policy belong to the next layer.
 * No dependency on Wikibase, Scribunto, a wiki page, or an SWS Subject.
 */
final class WikidataApiClient {
	private const ENDPOINT = 'https://www.wikidata.org/w/api.php';
	private const PROPS = 'info|sitelinks/urls|aliases|labels|descriptions|claims|datatype';
	private const MAX_RESPONSE_BYTES = 16 * 1024 * 1024;
	private const MAX_BATCH = 25;
	/** @var array<string, ?array> confirmed full entities or misses; aliases share canonical data */
	private array $entities = [];
	/** @var array<string, ?string> title lookups in this operation */
	private array $titles = [];
	private array $searches = [];
	private int $requests = 0;
	private ?float $startedAt = null;

	/** @param Closure(string, float, float, int):string $transport */
	public function __construct(
		private readonly Closure $transport,
		private readonly int $maxRequests = 8,
		private readonly float $totalTimeout = 12.0,
		private readonly float $requestTimeout = 6.0
	) {
		if ( $maxRequests < 1 || $totalTimeout <= 0 || $requestTimeout <= 0 ||
			!is_finite( $totalTimeout ) || !is_finite( $requestTimeout )
		) {
			throw new InvalidArgumentException( 'Invalid Wikidata request budget' );
		}
	}

	public static function isEntityId( string $id ): bool {
		return preg_match( '/\A(?:[QP][1-9][0-9]{0,15}|L[1-9][0-9]{0,15}(?:-[FS][1-9][0-9]{0,15})?)\z/', $id ) === 1;
	}

	/** Parent lexeme is the storage and retrieval unit for forms and senses. */
	public static function rootId( string $id ): string {
		if ( !self::isEntityId( $id ) ) {
			throw new InvalidArgumentException( 'Invalid Wikidata entity ID' );
		}
		return explode( '-', $id, 2 )[0];
	}

	/**
	 * @param list<string> $ids
	 * @return array<string, ?array> Indexed by requested ID; null only for a confirmed miss.
	 * Form/sense results preserve their raw records; the parent is available via rootId().
	 */
	public function entities( array $ids ): array {
		$roots = [];
		foreach ( $ids as $id ) {
			if ( !is_string( $id ) ) {
				throw new InvalidArgumentException( 'Expected Wikidata entity IDs' );
			}
			$root = self::rootId( $id );
			if ( !array_key_exists( $root, $this->entities ) ) {
				$roots[$root] = $root;
			}
		}
		foreach ( array_chunk( array_values( $roots ), self::MAX_BATCH ) as $batch ) {
			$records = $this->fetch( [ 'ids' => implode( '|', $batch ) ] );
			$pending = [];
			foreach ( $batch as $root ) {
				if ( !isset( $records[$root] ) || !is_array( $records[$root] ) ) {
					throw self::invalid( 'Wikidata omitted a requested entity: ' . $root );
				}
				$record = $records[$root];
				if ( array_key_exists( 'missing', $record ) ) {
					if ( ( $record['id'] ?? null ) !== $root ) {
						throw self::invalid( 'Wikidata returned a mismatched missing ID' );
					}
					$pending[$root] = null;
					continue;
				}
				$pending[$root] = self::validatedEntity( $record, $root );
			}
			// Validate the full response before making any of its records reusable.
			foreach ( $pending as $root => $record ) {
				$this->remember( $root, $record );
			}
		}
		$result = [];
		foreach ( $ids as $id ) {
			$root = self::rootId( $id );
			$record = $this->entities[$root];
			$result[$id] = self::subentity( $id, $record );
		}
		return $result;
	}

	/** Resolve a subentity from its validated full Lexeme record. */
	public static function subentity( string $id, ?array $record ): ?array {
		$root = self::rootId( $id );
		if ( $record === null || $id === $root ) { return $record; }
		if ( $record['id'] !== $root ) {
			throw new WikidataLookupException( 'subentity-redirect', 'Cannot infer the form or sense of a redirected lexeme' );
		}
		$field = str_contains( $id, '-F' ) ? 'forms' : 'senses';
		foreach ( $record[$field] as $entry ) { if ( $entry['id'] === $id ) { return $entry; } }
		return null;
	}

	public static function normalizeSitelink( string $site, string $title ): string {
		$title = trim( str_replace( '_', ' ', $title ) );
		if ( preg_match( '/\A[a-z0-9_-]{1,80}\z/', $site ) !== 1 || $title === '' || strlen( $title ) > 1024 ||
			preg_match( '/[\x00-\x1f\x7f|#]/', $title ) === 1
		) {
			throw new InvalidArgumentException( 'Invalid Wikidata sitelink selector' );
		}
		return $title;
	}

	/** Resolve an external sitelink and reuse the complete returned item in subsequent reads. */
	public function bySitelink( string $site, string $title ): ?array {
		$title = self::normalizeSitelink( $site, $title );
		$key = $site . '|' . $title;
		if ( array_key_exists( $key, $this->titles ) ) {
			$id = $this->titles[$key];
			return $id === null ? null : $this->entities[$id];
		}
		$records = $this->fetch( [ 'sites' => $site, 'titles' => $title, 'normalize' => '1' ], $metadata );
		if ( count( $records ) !== 1 || !is_array( $record = reset( $records ) ) ) {
			throw self::invalid( 'Wikidata did not return exactly one sitelink result' );
		}
		if ( array_key_exists( 'missing', $record ) ) {
			if ( ( $record['site'] ?? null ) !== $site || !is_string( $record['title'] ?? null ) || !self::matchesTitle( $title, $record['title'], $metadata ) ) {
				throw self::invalid( 'Wikidata returned an unconfirmed sitelink miss' );
			}
			$this->titles[$key] = null;
			return null;
		}
		$record = self::validatedEntity( $record, null );
		if ( $record['type'] !== 'item' || !is_string( $record['sitelinks'][$site]['title'] ?? null ) || !self::matchesTitle( $title, $record['sitelinks'][$site]['title'], $metadata ) ) {
			throw self::invalid( 'Wikidata result did not contain the requested site' );
		}
		$this->remember( $record['id'], $record );
		$this->titles[$key] = $record['id'];
		return $record;
	}

	/** No local case folding, fuzzy matching or choice of another title. Accept source-confirmed normalization only. */
	private static function matchesTitle( string $requested, string $returned, array $metadata ): bool {
		$returned=trim(str_replace('_',' ',$returned));
		if($requested===$returned){return true;}
		$normalized=$metadata['normalized']??[];if(!is_array($normalized)){return false;}
		if(isset($normalized['from'],$normalized['to'])){$normalized=[$normalized];}
		foreach($normalized as $entry){
			if(is_array($entry)&&($entry['from']??null)===$requested&&($entry['to']??null)===$returned){return true;}
		}
		return false;
	}

	public function requestCount(): int { return $this->requests; }

	private function remember( string $requested, ?array $record ): void {
		if ( $record === null ) {
			$this->entities[$requested] = null;
			return;
		}
		$canonical = $record['id'];
		$this->entities[$canonical] = $record;
		$this->entities[$requested] = $record;
		foreach ( $record['sitelinks'] ?? [] as $site => $link ) {
			if ( is_string( $site ) && is_array( $link ) && is_string( $link['title'] ?? null ) ) {
				$this->titles[$site . '|' . trim( str_replace( '_', ' ', $link['title'] ) )] = $canonical;
			}
		}
	}

	/** Search returns suggestions only, never raw entity data or confirmed absence. */
	public function searchProperties( string $query, string $language ): array {
		if ( trim( $query ) === '' || strlen( $query ) > 256 ||
			preg_match( '/\A[a-z]{2,12}(?:-[a-z0-9]{1,12})*\z/', $language ) !== 1 ) {
			throw new InvalidArgumentException( 'Invalid property search' );
		}
		$key = json_encode( [ $query, $language ], JSON_THROW_ON_ERROR );
		if ( array_key_exists( $key, $this->searches ) ) { return $this->searches[$key]; }
		$data = $this->request( [ 'action' => 'wbsearchentities', 'search' => $query, 'type' => 'property',
			'language' => $language, 'uselang' => $language, 'limit' => 10 ] );
		if ( !is_array( $data['search'] ?? null ) || !array_is_list( $data['search'] ) ) {
			throw self::invalid( 'Wikidata search response is incomplete' );
		}
		foreach ( $data['search'] as $entry ) {
			if ( !is_array( $entry ) || !is_string( $entry['id'] ?? null ) ||
				!preg_match( '/\AP[1-9][0-9]{0,15}\z/', $entry['id'] ) ||
				( isset( $entry['label'] ) && !is_string( $entry['label'] ) ) ||
				( isset( $entry['description'] ) && !is_string( $entry['description'] ) ) ) {
				throw self::invalid( 'Invalid property search result' );
			}
		}
		return $this->searches[$key] = array_slice( $data['search'], 0, 10 );
	}

	private function fetch( array $selector, ?array &$metadata = null ): array {
		$data = $this->request( [ 'action' => 'wbgetentities', 'props' => self::PROPS,
			'redirects' => 'yes' ] + $selector );
		if ( !is_array( $data['entities'] ?? null ) ) { throw self::invalid( 'Wikidata response is incomplete' ); }
		$metadata = array_intersect_key( $data, [ 'normalized' => true ] );
		return $data['entities'];
	}

	private function request( array $params ): array {
		$now = hrtime( true ) / 1e9;
		$this->startedAt ??= $now;
		$time = min( $this->requestTimeout, $this->totalTimeout - ( $now - $this->startedAt ) );
		if ( $this->requests >= $this->maxRequests || $time < 0.1 ) {
			throw new WikidataLookupException( 'budget', 'Wikidata lookup budget exhausted' );
		}
		$params += [ 'format' => 'json', 'maxlag' => '5' ];
		$this->requests++;
		$raw = ( $this->transport )( self::ENDPOINT . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ),
			$time, min( 3.0, $time ), self::MAX_RESPONSE_BYTES );
		if ( strlen( $raw ) > self::MAX_RESPONSE_BYTES ) {
			throw new WikidataLookupException( 'response-limit', 'Wikidata response too large' );
		}
		try {
			$data = json_decode( $raw, true, 512, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			throw self::invalid( 'Wikidata returned invalid JSON' );
		}
		if ( is_array( $data['error'] ?? null ) ) {
			$code = is_string( $data['error']['code'] ?? null ) ? $data['error']['code'] : null;
			$info = is_string( $data['error']['info'] ?? null ) ? substr( $data['error']['info'], 0, 1000 ) : 'Wikidata API error';
			throw new WikidataLookupException( 'api-error', $info, $code );
		}
		if ( !is_array( $data ) || ( $data['success'] ?? null ) !== 1 ) {
			throw self::invalid( 'Wikidata response is incomplete' );
		}
		return $data;
	}

	/** One-time import of a complete, positively identified cached source object. */
	public static function validateArchivedEntity( array $record, string $id ): array {
		if ( ($record['id'] ?? null) !== $id || array_key_exists('missing',$record) ||
			isset($record['redirects']) || strlen(json_encode($record,JSON_THROW_ON_ERROR)) > self::MAX_RESPONSE_BYTES ) {
			throw self::invalid('Archived entity is not a complete canonical record');
		}
		foreach ( ['labels','descriptions','aliases'] as $field ) {
			if ( $id[0] !== 'L' && !is_array($record[$field] ?? null) ) {
				throw self::invalid('Archived entity lacks full terms');
			}
		}
		return self::validatedEntity($record,$id);
	}

	private static function validatedEntity( array $record, ?string $requested ): array {
		$id = $record['id'] ?? null;
		if ( !is_string( $id ) || !self::isEntityId( $id ) || self::rootId( $id ) !== $id ||
			( $requested !== null && $requested[0] !== $id[0] )
		) {
			throw self::invalid( 'Wikidata returned an invalid entity ID' );
		}
		if ( $requested !== null && $requested !== $id &&
			( ( $record['redirects']['from'] ?? null ) !== $requested || ( $record['redirects']['to'] ?? null ) !== $id )
		) {
			throw self::invalid( 'Wikidata returned an unconfirmed redirect' );
		}
		$type = [ 'Q' => 'item', 'P' => 'property', 'L' => 'lexeme' ][$id[0]];
		if ( ( $record['type'] ?? null ) !== $type || !is_int( $record['lastrevid'] ?? null ) ||
			$record['lastrevid'] < 1 || !is_array( $record['claims'] ?? null )
		) {
			throw self::invalid( 'Wikidata entity is incomplete: ' . $id );
		}
		if ( ( $type === 'item' && !is_array( $record['sitelinks'] ?? null ) ) ||
			( $type === 'property' && !is_string( $record['datatype'] ?? null ) )
		) {
			throw self::invalid( 'Wikidata omitted entity data: ' . $id );
		}
		if ( $type === 'lexeme' ) {
			if ( !is_array( $record['lemmas'] ?? null ) || !is_string( $record['lexicalCategory'] ?? null ) ||
				!is_string( $record['language'] ?? null )
			) {
				throw self::invalid( 'Wikidata lexeme is incomplete: ' . $id );
			}
			foreach ( [ 'forms' => 'F', 'senses' => 'S' ] as $field => $prefix ) {
				if ( !is_array( $record[$field] ?? null ) || !array_is_list( $record[$field] ) ) {
					throw self::invalid( 'Wikidata lexeme omitted ' . $field );
				}
				$seen = [];
				foreach ( $record[$field] as $entry ) {
					$sub = $entry['id'] ?? null;
					if ( !is_string( $sub ) || !self::isEntityId( $sub ) || !str_starts_with( $sub, $id . '-' . $prefix ) || isset( $seen[$sub] ) ) {
						throw self::invalid( 'Wikidata returned an invalid lexeme subentity' );
					}
					$seen[$sub] = true;
				}
			}
		}
		// Redirect metadata describes the lookup, not the canonical entity itself.
		unset( $record['redirects'] );
		return $record;
	}

	private static function invalid( string $message ): WikidataLookupException {
		return new WikidataLookupException( 'invalid-response', $message );
	}
}
