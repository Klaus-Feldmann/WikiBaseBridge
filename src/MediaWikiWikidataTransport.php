<?php

declare( strict_types = 1 );
namespace WikiBaseBridge;

use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\MediaWikiServices;
use Throwable;

/** HTTP boundary: fixed public endpoint, no credentials, no redirects and bounded responses. */
final readonly class MediaWikiWikidataTransport {
	public function __construct( private HttpRequestFactory $factory, private string $userAgent ) {}

	public static function client(): WikidataApiClient {
		$services = MediaWikiServices::getInstance();
		$contact = $services->getMainConfig()->get( 'Server' );
		$transport = new self( $services->getHttpRequestFactory(), 'WikiBaseBridge/1.0-alpha (' . $contact . ')' );
		return new WikidataApiClient( $transport->__invoke( ... ) );
	}

	public function __invoke( string $url, float $timeout, float $connectTimeout, int $maxBytes ): string {
		if ( !str_starts_with( $url, 'https://www.wikidata.org/w/api.php?' ) ) {
			throw new WikidataLookupException( 'transport', 'Only the public Wikidata API endpoint is allowed' );
		}
		$body = '';
		$tooLarge = false;
		try {
			$request = $this->factory->create( $url, [ 'timeout' => $timeout, 'connectTimeout' => $connectTimeout,
				'followRedirects' => false, 'userAgent' => $this->userAgent ], __METHOD__ );
			$request->setCallback( static function ( $resource, string $buffer ) use ( &$body, &$tooLarge, $maxBytes ): int {
				if ( strlen( $body ) + strlen( $buffer ) > $maxBytes ) {
					$tooLarge = true;
					return 0;
				}
				$body .= $buffer;
				return strlen( $buffer );
			} );
			$status = $request->execute();
			$code = $request->getStatus();
		} catch ( Throwable $error ) {
			throw new WikidataLookupException( $tooLarge ? 'response-limit' : 'transport',
				$tooLarge ? 'Wikidata response too large' : 'Wikidata HTTP request failed' );
		}
		if ( $tooLarge ) {
			throw new WikidataLookupException( 'response-limit', 'Wikidata response too large' );
		}
		if ( !$status->isOK() || $code !== 200 ) {
			$data = json_decode( $body, true );
			if ( is_array( $data['error'] ?? null ) && is_string( $data['error']['code'] ?? null ) ) {
				$info = is_string( $data['error']['info'] ?? null ) ? substr( $data['error']['info'], 0, 1000 ) : 'Wikidata API error';
				throw new WikidataLookupException( 'api-error', $info, $data['error']['code'], $code ?: null );
			}
			throw new WikidataLookupException( 'transport', 'Wikidata HTTP request failed (' . $code . ')', null, $code ?: null );
		}
		return $body;
	}
}
