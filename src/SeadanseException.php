<?php

declare(strict_types=1);

namespace Seadanse;

/** The only exception type this package throws on purpose. */
final class SeadanseException extends \RuntimeException
{
    /**
     * @param string      $message           human-readable description
     * @param string      $errorCode         code from the API, or one of the client codes listed in the README
     * @param int|null    $status            HTTP status, or null when no HTTP response caused the error
     * @param string|null $traceId           value of the X-Request-Id response header; quote it to support
     * @param float|null  $retryAfterSeconds value of the Retry-After response header, if sent
     * @param bool        $replayed          true when the API repeated the stored answer to an earlier requestId
     * @param string|null $requestId         idempotency key of the submission this error belongs to
     * @param string|null $runId             Set once a run exists. Check that run instead of resubmitting.
     * @param string|null $imageAssetId      set once an image has been uploaded, so it can be reused on a retry
     * @param bool        $submissionUncertain True when the API may have accepted the submission although no
     *                                         answer arrived. Repeat the call with the same requestId and
     *                                         parameters.
     */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly ?int $status = null,
        public readonly ?string $traceId = null,
        public readonly ?float $retryAfterSeconds = null,
        public readonly bool $replayed = false,
        public ?string $requestId = null,
        public ?string $runId = null,
        public ?string $imageAssetId = null,
        public readonly bool $submissionUncertain = false,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $status ?? 0, $previous);
    }
}
