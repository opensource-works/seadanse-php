<?php

declare(strict_types=1);

namespace Seadanse\Result;

final class GenerationFile
{
    /** @param string $downloadUrl API path that needs the API key; use downloadFile() to fetch it */
    public function __construct(
        public readonly string $id,
        public readonly string $downloadUrl,
    ) {
    }
}
