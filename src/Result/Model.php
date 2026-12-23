<?php

declare(strict_types=1);

namespace Seadanse\Result;

final class Model
{
    /**
     * @param list<string> $operations  "text-to-video" and/or "image-to-video"
     * @param list<string> $resolutions
     */
    public function __construct(
        public readonly string $id,
        public readonly array $operations,
        public readonly array $resolutions,
        public readonly int $minDurationSeconds,
        public readonly int $maxDurationSeconds,
    ) {
    }
}
