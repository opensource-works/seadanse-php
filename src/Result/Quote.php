<?php

declare(strict_types=1);

namespace Seadanse\Result;

final class Quote
{
    public function __construct(
        public readonly int $credits,
        public readonly string $currency,
    ) {
    }
}
