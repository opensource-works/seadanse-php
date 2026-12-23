<?php

declare(strict_types=1);

namespace Seadanse\Http;

final class Response
{
    /** @var array<string, string> header values by lowercase name */
    public readonly array $headers;

    /** @param array<string, string|list<string>> $headers names in any case */
    public function __construct(
        public readonly int $status,
        array $headers,
        public readonly string $body,
    ) {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : $value;
        }
        $this->headers = $normalized;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function isSuccessful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
