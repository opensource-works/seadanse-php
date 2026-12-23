<?php

declare(strict_types=1);

namespace Seadanse\Result;

final class Account
{
    /** @param list<string> $scopes scopes granted to this API key */
    public function __construct(
        public readonly string $id,
        public readonly array $scopes,
    ) {
    }
}
