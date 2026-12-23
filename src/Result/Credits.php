<?php

declare(strict_types=1);

namespace Seadanse\Result;

final class Credits
{
    /**
     * @param int  $credits     credits the account can spend now
     * @param bool $canDownload whether the account is eligible to generate and download through the API
     */
    public function __construct(
        public readonly int $credits,
        public readonly bool $canDownload,
    ) {
    }
}
