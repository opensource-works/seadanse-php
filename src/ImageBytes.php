<?php

declare(strict_types=1);

namespace Seadanse;

/** Image data held in memory. A plain string is always read as a file path. */
final class ImageBytes
{
    public function __construct(public readonly string $bytes)
    {
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['bytes' => strlen($this->bytes) . ' bytes'];
    }
}
