<?php

declare(strict_types=1);

namespace Seadanse\Tests;

/**
 * Starts mock-server.php and reads back the requests it has seen.
 *
 * @phpstan-type Answer array{kind: string, status?: int, headers?: array<string, string>, body?: string}
 * @phpstan-type Seen array{server: string, method: string, path: string, headers: array<string, string>, body: string}
 */
final class MockApi
{
    public const RUN_ID = '589c6998-b288-467f-bcb5-4abf8a5ab7e1';
    public const FILE_ID = '5aff93de-6204-4fea-91dc-910c7cb8a783';
    public const ASSET_ID = 'f8ecfbeb-98bb-45ad-ab96-0bc791b8b542';
    public const MP4 = "\0\0\0\x18ftypmp42 test video";

    public readonly string $url;
    public readonly string $externalUrl;
    public readonly string $baseUrl;

    /** @var resource|null */
    private $process;
    /** @var array<int, resource> */
    private array $pipes = [];
    private readonly string $routesFile;
    private readonly string $logFile;

    /**
     * `$script` maps "METHOD /path" to a list of answers. The last one repeats.
     * Routes that are not listed use the successful defaults below. The text
     * "{external}" in a header or body becomes the address of the second server.
     *
     * @param array<string, list<Answer>> $script
     */
    public function __construct(array $script = [])
    {
        $this->routesFile = (string) tempnam(sys_get_temp_dir(), 'seadanse-routes-');
        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'seadanse-log-');
        file_put_contents($this->routesFile, json_encode($script + self::defaults(), JSON_THROW_ON_ERROR));
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/mock-server.php', $this->routesFile, $this->logFile],
            [['pipe', 'r'], ['pipe', 'w'], STDERR],
            $this->pipes,
        );
        if ($process === false) {
            throw new \RuntimeException('The mock server did not start.');
        }
        $this->process = $process;
        $ports = json_decode((string) fgets($this->pipes[1]), true, flags: JSON_THROW_ON_ERROR);
        $this->url = "http://127.0.0.1:{$ports['api']}";
        $this->externalUrl = "http://127.0.0.1:{$ports['external']}";
        $this->baseUrl = "{$this->url}/api/v1";
    }

    public function close(): void
    {
        if ($this->process === null) {
            return;
        }
        // The server stops when its input is closed.
        array_map(fclose(...), $this->pipes);
        proc_close($this->process);
        $this->process = null;
        unlink($this->routesFile);
        unlink($this->logFile);
    }

    /**
     * Requests to the "api" or the "external" server, or to both, in order.
     *
     * @return list<Seen>
     */
    public function requests(?string $server = null): array
    {
        $requests = [];
        foreach ((array) file($this->logFile) as $line) {
            $seen = json_decode((string) $line, true, flags: JSON_THROW_ON_ERROR);
            if ($server === null || $seen['server'] === $server) {
                $seen['body'] = (string) base64_decode($seen['body'], true);
                $requests[] = $seen;
            }
        }

        return $requests;
    }

    /** @return list<Seen> requests to one route, such as "GET /api/v1/me" */
    public function to(string $route): array
    {
        return array_values(array_filter(
            $this->requests(),
            static fn (array $seen): bool => $seen['method'] . ' ' . explode('?', $seen['path'])[0] === $route,
        ));
    }

    /**
     * @param array<string, string> $headers
     *
     * @return Answer
     */
    public static function raw(int $status, string $body = '', array $headers = []): array
    {
        return ['kind' => 'reply', 'status' => $status, 'headers' => $headers, 'body' => base64_encode($body)];
    }

    /**
     * @param array<mixed>          $body
     * @param array<string, string> $headers
     *
     * @return Answer
     */
    public static function json(int $status, array $body, array $headers = []): array
    {
        return self::raw(
            $status,
            json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            $headers + ['Content-Type' => 'application/json', 'X-Request-Id' => 'trace-1'],
        );
    }

    /**
     * @param array<mixed>          $data
     * @param array<string, string> $headers
     *
     * @return Answer
     */
    public static function ok(array $data, int $status = 200, array $headers = []): array
    {
        return self::json($status, ['success' => true, 'data' => $data], $headers);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return Answer
     */
    public static function fail(int $status, string $code, ?string $message = null, array $headers = []): array
    {
        $error = ['code' => $code, 'message' => $message ?? $code];

        return self::json($status, ['success' => false, 'error' => $error], $headers);
    }

    /** @return Answer accepts the request, then drops the connection without an answer */
    public static function drop(): array
    {
        return ['kind' => 'drop'];
    }

    /** @return Answer accepts the request and never answers */
    public static function hang(): array
    {
        return ['kind' => 'hang'];
    }

    /** @return Answer sends all but the last byte of the body, then drops the connection */
    public static function cutOff(string $body): array
    {
        return ['kind' => 'cut'] + self::raw(200, $body);
    }

    /** @return Answer sends all but the last byte of the body, then stays silent */
    public static function stall(string $body): array
    {
        return ['kind' => 'stall'] + self::raw(200, $body);
    }

    /** @return Answer */
    public static function generation(string $status): array
    {
        $files = $status !== 'succeeded' ? [] : [[
            'id' => self::FILE_ID,
            'downloadUrl' => '/api/v1/generations/' . self::RUN_ID . '/files/' . self::FILE_ID,
        ]];

        return self::ok(['runId' => self::RUN_ID, 'status' => $status, 'files' => $files]);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return Answer
     */
    public static function accepted(array $headers = []): array
    {
        return self::ok([
            'runId' => self::RUN_ID,
            'status' => 'queued',
            'credits' => 24,
            'statusUrl' => '/api/v1/generations/' . self::RUN_ID,
        ], 202, $headers);
    }

    /** @return array<string, list<Answer>> */
    private static function defaults(): array
    {
        $run = '/api/v1/generations/' . self::RUN_ID;

        return [
            'GET /api/v1/me' => [self::ok(['id' => 'user-1', 'scopes' => ['account:read']])],
            'GET /api/v1/models' => [self::ok(['models' => [[
                'id' => 'seedance-2.0-mini',
                'operations' => ['text-to-video', 'image-to-video'],
                'resolutions' => ['480p', '720p'],
                'durationSeconds' => ['min' => 4, 'max' => 15],
            ]]])],
            'GET /api/v1/credits' => [self::ok(['credits' => 500, 'canDownload' => true])],
            'POST /api/v1/quotes' => [self::ok(['credits' => 24, 'currency' => 'credits'])],
            'POST /api/v1/uploads' => [self::ok([
                'assetId' => self::ASSET_ID,
                'uploadUrl' => '{external}/upload',
                'token' => 'upload-token',
                'expiresAt' => '2030-01-01T00:00:00.000Z',
            ])],
            'POST /upload' => [self::ok(['url' => 'https://media.example/x', 'key' => 'x'])],
            'POST /api/v1/generations' => [self::accepted()],
            "GET {$run}" => [
                self::generation('queued'),
                self::generation('processing'),
                self::generation('succeeded'),
            ],
            "GET {$run}/files/" . self::FILE_ID => [
                self::raw(307, headers: ['Location' => '{external}/media/video.mp4?grant=signed']),
            ],
            'GET /media/video.mp4' => [self::raw(200, self::MP4, ['Content-Type' => 'video/mp4'])],
            '*' => [self::fail(404, 'NOT_FOUND')],
        ];
    }
}
