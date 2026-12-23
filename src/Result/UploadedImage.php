<?php

declare(strict_types=1);

namespace Seadanse\Result;

final class UploadedImage
{
    public function __construct(
        public readonly string $assetId,
        public readonly string $contentType,
        public readonly int $contentLength,
    ) {
    }
}
