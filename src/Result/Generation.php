<?php

declare(strict_types=1);

namespace Seadanse\Result;

final class Generation
{
    /**
     * @param string               $status "queued", "processing", "succeeded" or "failed"
     * @param list<GenerationFile> $files
     */
    public function __construct(
        public readonly string $runId,
        public readonly string $status,
        public readonly array $files,
        public readonly ?GenerationFailure $error = null,
    ) {
    }
}
