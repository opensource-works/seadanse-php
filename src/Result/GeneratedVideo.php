<?php

declare(strict_types=1);

namespace Seadanse\Result;

final class GeneratedVideo
{
    /**
     * @param int         $credits      credits held at submission
     * @param string      $video        MP4 bytes
     * @param string|null $imageAssetId set when an image was used
     */
    public function __construct(
        public readonly string $runId,
        public readonly string $requestId,
        public readonly int $credits,
        public readonly string $fileId,
        public readonly string $video,
        public readonly ?string $imageAssetId = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['video' => strlen($this->video) . ' bytes'] + get_object_vars($this);
    }
}
