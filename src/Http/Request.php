<?php

declare(strict_types=1);

namespace Seadanse\Http;

final class Request
{
    private const SECRET_HEADERS = ['authorization', 'x-upload-token'];

    /**
     * @param array<string, string> $headers
     * @param float                 $timeout limit for the whole exchange, body included, in seconds
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        #[\SensitiveParameter]
        public readonly array $headers,
        #[\SensitiveParameter]
        public readonly ?string $body,
        public readonly float $timeout,
    ) {
    }

    /**
     * Keeps credentials out of var_dump(), print_r() and stack traces.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $headers = [];
        foreach ($this->headers as $name => $value) {
            $headers[$name] = in_array(strtolower($name), self::SECRET_HEADERS, true) ? '(hidden)' : $value;
        }

        return [
            'method' => $this->method,
            'url' => $this->url,
            'headers' => $headers,
            'body' => $this->body === null ? null : strlen($this->body) . ' bytes',
            'timeout' => $this->timeout,
        ];
    }
}
