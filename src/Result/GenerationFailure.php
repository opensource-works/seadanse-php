<?php

declare(strict_types=1);

namespace Seadanse\Result;

final class GenerationFailure
{
    public function __construct(
        public readonly string $code,
        public readonly string $message,
    ) {
    }
}
