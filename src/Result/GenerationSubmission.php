<?php

declare(strict_types=1);

namespace Seadanse\Result;

final class GenerationSubmission
{
    /**
     * @param int  $credits  credits held for this run
     * @param bool $replayed true when the API returned the stored result of an earlier request
     */
    public function __construct(
        public readonly string $runId,
        public readonly string $status,
        public readonly int $credits,
        public readonly string $statusUrl,
        public readonly string $requestId,
        public readonly bool $replayed,
    ) {
    }
}
