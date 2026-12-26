<?php

declare( strict_types = 1 );
namespace WikiBaseBridge;

use RuntimeException;

/** A failed lookup is distinct from a confirmed missing entity (null). */
final class WikidataLookupException extends RuntimeException {
	public function __construct(
		public readonly string $reason,
		string $message,
		public readonly ?string $apiCode = null,
		public readonly ?int $httpStatus = null
	) {
		parent::__construct( $message );
	}
	/** Only connection-wide failures trigger a shared pause, not malformed individual records. */
	public function isSourceFailure(): bool {
		return ($this->reason === 'transport' && ($this->httpStatus === null || $this->httpStatus >= 500 || $this->httpStatus === 429)) ||
			($this->reason === 'api-error' && (in_array($this->apiCode,['maxlag','ratelimited','readonly'],true) || $this->httpStatus === 429 || ($this->httpStatus !== null && $this->httpStatus >= 500)));
	}
}
