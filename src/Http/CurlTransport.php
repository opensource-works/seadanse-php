<?php

declare(strict_types=1);

namespace Seadanse\Http;

final class CurlTransport implements Transport
{
    private const MAX_TIMEOUT_MS = 2_147_483_647;

    public function send(Request $request): Response
    {
        // Without this line curl holds a large body back and asks for permission first.
        $lines = ['Expect:'];
        foreach ($request->headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        /** @var array<string, list<string>> $headers */
        $headers = [];
        $options = [
            CURLOPT_URL => $request->url,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            // Never let curl carry a credential on to another address.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TIMEOUT_MS => (int) min(max(1.0, ceil($request->timeout * 1000)), self::MAX_TIMEOUT_MS),
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    // A proxy or a 1xx answer sends its own header block first.
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))][] = trim($value);
                }

                return strlen($line);
            },
        ];
        if ($request->body !== null) {
            $options[CURLOPT_POSTFIELDS] = $request->body;
        }
        if (stripos($request->url, 'http:') === 0) {
            // Plain http is only for a mock server on this machine. The proxy
            // from the http_proxy variable must not see that traffic.
            $options[CURLOPT_PROXY] = '';
        }

        $handle = curl_init();
        if ($handle === false || !curl_setopt_array($handle, $options)) {
            throw new \RuntimeException('curl could not be set up.');
        }
        $body = curl_exec($handle);
        if (!is_string($body)) {
            $message = curl_error($handle);
            throw curl_errno($handle) === CURLE_OPERATION_TIMEDOUT
                ? new TimeoutException($message)
                : new \RuntimeException($message);
        }

        return new Response(curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $headers, $body);
    }
}
