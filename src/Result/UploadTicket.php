<?php

declare(strict_types=1);

namespace Seadanse\Result;

final class UploadTicket
{
    /** @param string $token authorizes this one upload; sent as X-Upload-Token */
    public function __construct(
        public readonly string $assetId,
        public readonly string $uploadUrl,
        #[\SensitiveParameter]
        public readonly string $token,
        public readonly string $expiresAt,
    ) {
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['token' => '(hidden)'] + get_object_vars($this);
    }
}
