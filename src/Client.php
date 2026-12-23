<?php

declare(strict_types=1);

namespace Seadanse;

use Seadanse\Http\CurlTransport;
use Seadanse\Http\Request;
use Seadanse\Http\Response;
use Seadanse\Http\TimeoutException;
use Seadanse\Http\Transport;
use Seadanse\Result\Account;
use Seadanse\Result\Credits;
use Seadanse\Result\GeneratedVideo;
use Seadanse\Result\Generation;
use Seadanse\Result\GenerationFailure;
use Seadanse\Result\GenerationFile;
use Seadanse\Result\GenerationSubmission;
use Seadanse\Result\Model;
use Seadanse\Result\Quote;
use Seadanse\Result\UploadedImage;
use Seadanse\Result\UploadTicket;

/**
 * Client for the Seadanse API.
 *
 * Every failure is thrown as a SeadanseException. All durations are in seconds.
 */
class Client
{
    /** Equal to the git tag of the release, without the "v". */
    public const VERSION = '0.1.2';

    private const DEFAULT_BASE_URL = 'https://seadanse.com/api/v1';
    private const DEFAULT_INTERVAL = 10.0;
    private const DEFAULT_WAIT_TIMEOUT = 1800.0;
    private const MAX_IMAGE_BYTES = 10 * 1024 * 1024;
    private const MAX_RETRY_DELAY = 120.0;
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];
    private const RETRYABLE_CODES = [
        'NETWORK_ERROR',
        'REQUEST_TIMEOUT',
        'RATE_LIMITED',
        'SUBMISSION_PENDING',
        'INVALID_RESPONSE',
    ];

    /** Returns the API key. A closure keeps it out of var_export() too. */
    private readonly \Closure $apiKey;
    private readonly string $baseUrl;
    private readonly bool $allowHttp;
    private readonly float $timeout;
    private readonly float $transferTimeout;
    private readonly int $maxRetries;
    private readonly float $retryDelay;
    private readonly Transport $transport;

    /**
     * @param string|null    $apiKey          defaults to the SEADANSE_API_KEY environment variable
     * @param string         $baseUrl         an https:// address; http:// works for this machine only
     * @param float          $timeout         limit for one API request
     * @param float          $transferTimeout limit for one image upload or video download
     * @param int            $maxRetries      extra attempts after a retryable failure
     * @param float          $retryDelay      First backoff step when the response has no Retry-After.
     *                                        It doubles on each attempt.
     * @param Transport|null $transport       replaces the built-in curl transport
     */
    public function __construct(
        #[\SensitiveParameter]
        ?string $apiKey = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
        float $timeout = 120.0,
        float $transferTimeout = 600.0,
        int $maxRetries = 2,
        float $retryDelay = 1.0,
        ?Transport $transport = null,
    ) {
        $key = $apiKey ?? getenv('SEADANSE_API_KEY');
        // Stack traces hold the current value of each argument, and PHP 8.1
        // does not know the attribute above.
        self::erase($apiKey);
        if ($key === false || $key === '') {
            throw self::invalidArgument('Missing API key. Pass apiKey or set SEADANSE_API_KEY. Create a key at https://seadanse.com/settings/security');
        }
        if (preg_match('/^[\x21-\x7e]+$/D', $key) !== 1) {
            throw self::invalidArgument('The API key contains spaces or line breaks. Pass the key alone, without "Bearer".');
        }
        $base = self::parseUrl($baseUrl);
        $this->allowHttp = $base !== null
            && $base['scheme'] === 'http'
            && in_array($base['host'], self::LOOPBACK_HOSTS, true);
        if ($base === null || !($base['scheme'] === 'https' || $this->allowHttp)) {
            throw self::invalidArgument('baseUrl must be an https:// address.');
        }
        if ($maxRetries < 0) {
            throw self::invalidArgument('maxRetries must be 0 or a positive integer.');
        }
        $this->apiKey = static fn (): string => $key;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = self::positive('timeout', $timeout);
        $this->transferTimeout = self::positive('transferTimeout', $transferTimeout);
        $this->maxRetries = $maxRetries;
        $this->retryDelay = self::positive('retryDelay', $retryDelay);
        $this->transport = $transport ?? new CurlTransport();
    }

    /**
     * Keeps the API key out of var_dump(), print_r() and stack traces.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'baseUrl' => $this->baseUrl,
            'timeout' => $this->timeout,
            'transferTimeout' => $this->transferTimeout,
            'maxRetries' => $this->maxRetries,
            'retryDelay' => $this->retryDelay,
        ];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('The Seadanse client holds an API key and cannot be serialized.');
    }

    /** `GET /me`: the account and the scopes of this key. */
    public function getAccount(): Account
    {
        return $this->call('GET', '/me', static fn (array $data): Account => new Account(
            id: $data['id'] ?? null,
            scopes: $data['scopes'] ?? null,
        ));
    }

    /**
     * `GET /models`: available models with their resolutions and durations.
     *
     * @return list<Model>
     */
    public function listModels(): array
    {
        return $this->call('GET', '/models', static fn (array $data): array => array_map(
            static fn (array $model): Model => new Model(
                id: $model['id'] ?? null,
                operations: $model['operations'] ?? null,
                resolutions: $model['resolutions'] ?? null,
                minDurationSeconds: $model['durationSeconds']['min'] ?? null,
                maxDurationSeconds: $model['durationSeconds']['max'] ?? null,
            ),
            $data['models'] ?? null,
        ));
    }

    /** `GET /credits`: spendable credits and API eligibility. */
    public function getCredits(): Credits
    {
        return $this->call('GET', '/credits', static fn (array $data): Credits => new Credits(
            credits: $data['credits'] ?? null,
            canDownload: $data['canDownload'] ?? null,
        ));
    }

    /**
     * `POST /quotes`: the credit price of a generation. Spends nothing.
     *
     * @param string      $model           "seedance-2.5" or "seedance-2.0-mini"; listModels() returns the live list
     * @param int|null    $durationSeconds whole seconds; the API default is 5
     * @param string|null $resolution      "480p", "720p" or "1080p"; the API default is "720p"
     * @param string|null $aspectRatio     "16:9", "9:16", "1:1", "4:3", "3:4" or "21:9"; the API default is "16:9"
     */
    public function quote(
        string $model,
        ?int $durationSeconds = null,
        ?string $resolution = null,
        ?string $aspectRatio = null,
    ): Quote {
        return $this->call(
            'POST',
            '/quotes',
            static fn (array $data): Quote => new Quote(
                credits: $data['credits'] ?? null,
                currency: $data['currency'] ?? null,
            ),
            [
                'model' => $model,
                'durationSeconds' => $durationSeconds,
                'resolution' => $resolution,
                'aspectRatio' => $aspectRatio,
            ],
        );
    }

    /**
     * `POST /uploads`: reserves an upload. Most callers want uploadImage(),
     * which also sends the bytes.
     *
     * @param string $contentType   "image/jpeg", "image/png" or "image/webp"
     * @param int    $contentLength exact size of the image in bytes, at most 10 MiB
     */
    public function createUpload(string $contentType, int $contentLength): UploadTicket
    {
        if (!in_array($contentType, self::IMAGE_TYPES, true)) {
            throw self::unsupportedImage();
        }
        self::checkImageSize($contentLength);

        return $this->call(
            'POST',
            '/uploads',
            static fn (array $data): UploadTicket => new UploadTicket(
                assetId: $data['assetId'] ?? null,
                uploadUrl: $data['uploadUrl'] ?? null,
                token: $data['token'] ?? null,
                expiresAt: $data['expiresAt'] ?? null,
            ),
            ['contentType' => $contentType, 'contentLength' => $contentLength],
        );
    }

    /**
     * Uploads a JPEG, PNG or WebP image of at most 10 MiB. The type is read
     * from the image bytes, not from the file name.
     *
     * @param string|\SplFileInfo|ImageBytes $image a file path, a file object, or the image bytes in memory
     */
    public function uploadImage(string|\SplFileInfo|ImageBytes $image): UploadedImage
    {
        $bytes = self::readImage($image);
        self::checkImageSize(strlen($bytes));
        $contentType = self::detectImageType($bytes);
        $ticket = $this->createUpload($contentType, strlen($bytes));
        $this->checkExternalUrl($ticket->uploadUrl);
        if (preg_match('/^[\x21-\x7e]+$/D', $ticket->token) !== 1) {
            throw new SeadanseException('The API returned an invalid upload token.', 'INVALID_RESPONSE');
        }
        // The upload token is the only credential this address may see.
        $request = new Request(
            'POST',
            $ticket->uploadUrl,
            [
                'User-Agent' => self::userAgent(),
                'Content-Type' => $contentType,
                'X-Upload-Token' => $ticket->token,
            ],
            $bytes,
            $this->transferTimeout,
        );
        $this->retry(function () use ($request): void {
            $response = $this->exchange($request);
            if (!$response->isSuccessful()) {
                throw self::uploadError($response);
            }
        });

        return new UploadedImage($ticket->assetId, $contentType, strlen($bytes));
    }

    /**
     * `POST /generations`: starts a video and holds its credits. Lost answers
     * are retried with the same idempotency key and the same body.
     *
     * @param string      $model           "seedance-2.5" or "seedance-2.0-mini"; listModels() returns the live list
     * @param string      $prompt          1 to 4000 characters
     * @param int|null    $durationSeconds whole seconds; the API default is 5
     * @param string|null $resolution      "480p", "720p" or "1080p"; the API default is "720p"
     * @param string|null $aspectRatio     "16:9", "9:16", "1:1", "4:3", "3:4" or "21:9"; the API default is "16:9"
     * @param string|null $imageAssetId    uses an uploaded image as the starting image; see uploadImage()
     * @param int|null    $maxCredits      rejects the request before any credits are held if it would cost more
     * @param string|null $webhookUrl      public HTTPS address that receives the completion event
     * @param string|null $requestId       Identifies this one video. Sent as the Idempotency-Key header, so
     *                                     repeating a call with the same requestId and parameters returns the
     *                                     original run instead of starting and charging a second one. 8 to 128
     *                                     letters, digits, ".", "_", ":" or "-". A random UUID is used if omitted.
     */
    public function createGeneration(
        string $model,
        string $prompt,
        ?int $durationSeconds = null,
        ?string $resolution = null,
        ?string $aspectRatio = null,
        ?string $imageAssetId = null,
        ?int $maxCredits = null,
        ?string $webhookUrl = null,
        ?string $requestId = null,
    ): GenerationSubmission {
        $requestId ??= self::uuid();
        self::checkRequestId($requestId);
        // Encoded once, so every attempt sends identical bytes.
        $body = self::encode([
            'model' => $model,
            'durationSeconds' => $durationSeconds,
            'resolution' => $resolution,
            'aspectRatio' => $aspectRatio,
            'prompt' => $prompt,
            'imageAssetId' => $imageAssetId,
            'maxCredits' => $maxCredits,
            'webhookUrl' => $webhookUrl,
        ]);
        $uncertain = false;
        try {
            return $this->retry(function () use ($body, $requestId, &$uncertain): GenerationSubmission {
                try {
                    $response = $this->api('POST', '/generations', $body, ['Idempotency-Key' => $requestId]);

                    return self::read($response, static fn (array $data): GenerationSubmission => new GenerationSubmission(
                        runId: $data['runId'] ?? null,
                        status: $data['status'] ?? null,
                        credits: $data['credits'] ?? null,
                        statusUrl: $data['statusUrl'] ?? null,
                        requestId: $requestId,
                        replayed: self::isReplayed($response),
                    ));
                } catch (SeadanseException $error) {
                    // No answer, or one that does not say whether a run was created.
                    if (self::isRetryable($error) && $error->status !== 429) {
                        $uncertain = true;
                    }
                    // A stored answer settles what happened to earlier attempts.
                    if ($error->replayed) {
                        $uncertain = false;
                    }
                    throw $error;
                }
            });
        } catch (SeadanseException $error) {
            if (!$uncertain) {
                throw self::withContext($error, requestId: $requestId);
            }
            $image = $imageAssetId === null ? '' : ", imageAssetId \"{$imageAssetId}\"";
            throw new SeadanseException(
                "{$error->getMessage()} The generation may have been accepted. Repeat the call with requestId \"{$requestId}\"{$image} and otherwise the same parameters to get its run without starting a second one.",
                $error->errorCode,
                status: $error->status,
                traceId: $error->traceId,
                retryAfterSeconds: $error->retryAfterSeconds,
                requestId: $requestId,
                submissionUncertain: true,
                previous: $error,
            );
        }
    }

    /** `GET /generations/{runId}`: current status and finished files. */
    public function getGeneration(string $runId): Generation
    {
        self::checkUuid('runId', $runId);

        return $this->call('GET', "/generations/{$runId}", self::toGeneration(...));
    }

    /**
     * Checks a run until it succeeds. Throws `GENERATION_FAILED` if it fails and
     * `WAIT_TIMEOUT` if it is still running at the deadline; the run itself is
     * not cancelled by a timeout.
     *
     * @param float                             $interval    pause between status checks
     * @param float                             $waitTimeout total time to wait
     * @param (callable(Generation): void)|null $onUpdate    called after every status check
     */
    public function waitForGeneration(
        string $runId,
        float $interval = self::DEFAULT_INTERVAL,
        float $waitTimeout = self::DEFAULT_WAIT_TIMEOUT,
        ?callable $onUpdate = null,
    ): Generation {
        self::checkUuid('runId', $runId);
        self::positive('interval', $interval);
        self::positive('waitTimeout', $waitTimeout);
        $deadline = self::now() + $waitTimeout;
        while (true) {
            $pause = $interval;
            $generation = null;
            $lastError = null;
            try {
                $remaining = max(0.001, $deadline - self::now());
                $generation = self::read(
                    $this->api('GET', "/generations/{$runId}", timeout: min($this->timeout, $remaining)),
                    self::toGeneration(...),
                );
            } catch (SeadanseException $error) {
                // A failed status check says nothing about the run; keep checking.
                if (!self::isRetryable($error)) {
                    throw self::withContext($error, runId: $runId);
                }
                $lastError = $error;
                $pause = max($pause, $error->retryAfterSeconds ?? 0.0);
            }
            if ($generation !== null) {
                if ($onUpdate !== null) {
                    $onUpdate($generation);
                }
                if ($generation->status === 'succeeded') {
                    return $generation;
                }
                if ($generation->status === 'failed') {
                    throw new SeadanseException(
                        $generation->error?->message ?? 'Generation failed.',
                        $generation->error?->code ?? 'GENERATION_FAILED',
                        runId: $runId,
                    );
                }
            }
            $remaining = $deadline - self::now();
            if ($remaining <= 0) {
                throw new SeadanseException(
                    "Stopped waiting for run {$runId} after {$waitTimeout} seconds. The run was not cancelled and is still processed by Seadanse. Call waitForGeneration(\"{$runId}\") to continue; do not submit it again.",
                    'WAIT_TIMEOUT',
                    runId: $runId,
                    previous: $lastError,
                );
            }
            self::pause(min($pause, $remaining));
        }
    }

    /**
     * `GET /generations/{runId}/files/{fileId}`: a private media address that
     * works for about two minutes without the API key. Do not store it.
     */
    public function getDownloadUrl(string $runId, string $fileId): string
    {
        self::checkUuid('runId', $runId);
        self::checkUuid('fileId', $fileId);
        $response = $this->retry(fn (): Response => $this->api('GET', "/generations/{$runId}/files/{$fileId}"));
        $location = $response->header('Location');
        if ($response->status !== 307 || $location === null || $location === '') {
            throw self::invalidResponse($response);
        }
        $this->checkExternalUrl($location);

        return $location;
    }

    /**
     * Downloads one finished MP4 and returns its bytes. Each attempt asks for a
     * fresh address.
     */
    public function downloadFile(string $runId, string $fileId): string
    {
        return $this->retry(
            function () use ($runId, $fileId): string {
                // The address carries its own signature. The API key stays here.
                $request = new Request(
                    'GET',
                    $this->getDownloadUrl($runId, $fileId),
                    ['User-Agent' => self::userAgent()],
                    null,
                    $this->transferTimeout,
                );
                try {
                    $response = $this->exchange($request);
                } catch (SeadanseException $error) {
                    throw new SeadanseException(
                        "Video download failed: {$error->getMessage()}",
                        'DOWNLOAD_FAILED',
                        runId: $runId,
                        previous: $error,
                    );
                }
                if ($response->status !== 200 || $response->body === '') {
                    throw new SeadanseException(
                        "Video download failed (HTTP {$response->status}).",
                        'DOWNLOAD_FAILED',
                        status: $response->status,
                        runId: $runId,
                    );
                }

                return $response->body;
            },
            static fn (SeadanseException $error): bool => $error->errorCode === 'DOWNLOAD_FAILED',
        );
    }

    /**
     * Uploads the optional image, starts the generation, waits for it and
     * downloads the MP4. Errors carry requestId, runId and imageAssetId as far
     * as they are known, so an interrupted job can be continued.
     *
     * The parameters are those of createGeneration() and waitForGeneration(), and:
     *
     * @param string|\SplFileInfo|ImageBytes|null $image      Uploads this image first. Use either image or
     *                                                        imageAssetId.
     * @param string|null                         $outputPath Also writes the MP4 to this path. The folder must
     *                                                        already exist.
     * @param (callable(Generation): void)|null   $onUpdate   called after the submission and every status check
     */
    public function generateVideo(
        string $model,
        string $prompt,
        ?int $durationSeconds = null,
        ?string $resolution = null,
        ?string $aspectRatio = null,
        string|\SplFileInfo|ImageBytes|null $image = null,
        ?string $imageAssetId = null,
        ?int $maxCredits = null,
        ?string $webhookUrl = null,
        ?string $requestId = null,
        ?string $outputPath = null,
        float $interval = self::DEFAULT_INTERVAL,
        float $waitTimeout = self::DEFAULT_WAIT_TIMEOUT,
        ?callable $onUpdate = null,
    ): GeneratedVideo {
        $requestId ??= self::uuid();
        $runId = null;
        try {
            // Everything that can be checked locally is checked before spending.
            self::checkRequestId($requestId);
            self::positive('interval', $interval);
            self::positive('waitTimeout', $waitTimeout);
            if ($image !== null && $imageAssetId !== null) {
                throw self::invalidArgument('Pass either image or imageAssetId, not both.');
            }
            if ($outputPath !== null) {
                self::checkOutputPath($outputPath);
            }
            if ($image !== null) {
                $imageAssetId = $this->uploadImage($image)->assetId;
            }

            $submission = $this->createGeneration(
                model: $model,
                prompt: $prompt,
                durationSeconds: $durationSeconds,
                resolution: $resolution,
                aspectRatio: $aspectRatio,
                imageAssetId: $imageAssetId,
                maxCredits: $maxCredits,
                webhookUrl: $webhookUrl,
                requestId: $requestId,
            );
            $runId = $submission->runId;
            if ($onUpdate !== null) {
                $onUpdate(new Generation($runId, $submission->status, []));
            }
            $generation = $this->waitForGeneration($runId, $interval, $waitTimeout, $onUpdate);
            $file = $generation->files[0]
                ?? throw new SeadanseException("Run {$runId} succeeded without a file.", 'NO_OUTPUT_FILE');
            $video = $this->downloadFile($runId, $file->id);
            if ($outputPath !== null) {
                try {
                    self::strictly(static fn () => file_put_contents($outputPath, $video));
                } catch (\ErrorException $cause) {
                    throw new SeadanseException(
                        "The video is ready but could not be written to {$outputPath}. Use downloadFile(\"{$runId}\", \"{$file->id}\") to fetch it again.",
                        'FILE_WRITE_FAILED',
                        previous: $cause,
                    );
                }
            }

            return new GeneratedVideo(
                runId: $runId,
                requestId: $requestId,
                credits: $submission->credits,
                fileId: $file->id,
                video: $video,
                imageAssetId: $imageAssetId,
            );
        } catch (SeadanseException $error) {
            throw self::withContext($error, $requestId, $runId, $imageAssetId);
        }
    }

    /**
     * One API call with retries, converted to a result.
     *
     * @template T
     *
     * @param callable(array<mixed>): T $convert
     * @param array<string, mixed>|null $body
     *
     * @return T
     */
    private function call(string $method, string $path, callable $convert, ?array $body = null): mixed
    {
        $encoded = $body === null ? null : self::encode($body);

        return $this->retry(fn (): mixed => self::read($this->api($method, $path, $encoded), $convert));
    }

    /**
     * One authenticated request to the API itself. Throws on 4xx and 5xx.
     *
     * @param array<string, string> $headers
     */
    private function api(
        string $method,
        string $path,
        ?string $body = null,
        array $headers = [],
        ?float $timeout = null,
    ): Response {
        // The key goes straight into the request, never through an argument
        // that a stack trace could show.
        $response = $this->exchange(new Request(
            $method,
            $this->baseUrl . $path,
            [
                'User-Agent' => self::userAgent(),
                ...$headers,
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . ($this->apiKey)(),
                ...($body === null ? [] : ['Content-Type' => 'application/json']),
            ],
            $body,
            $timeout ?? $this->timeout,
        ));
        if ($response->status >= 400) {
            throw self::apiError($response);
        }

        return $response;
    }

    /** One HTTP exchange, body included. Returns every status. */
    private function exchange(Request $request): Response
    {
        try {
            return $this->transport->send($request);
        } catch (TimeoutException $cause) {
            throw new SeadanseException(
                "No complete answer within {$request->timeout} seconds.",
                'REQUEST_TIMEOUT',
                previous: $cause,
            );
        } catch (\Throwable $cause) {
            throw new SeadanseException('The connection failed.', 'NETWORK_ERROR', previous: $cause);
        }
    }

    /**
     * @template T
     *
     * @param callable(): T                             $attempt
     * @param (callable(SeadanseException): bool)|null $shouldRetry
     *
     * @return T
     */
    private function retry(callable $attempt, ?callable $shouldRetry = null): mixed
    {
        $shouldRetry ??= self::isRetryable(...);
        for ($retries = 0; ; ++$retries) {
            try {
                return $attempt();
            } catch (SeadanseException $error) {
                if ($retries >= $this->maxRetries || !$shouldRetry($error)) {
                    throw $error;
                }
                $delay = $error->retryAfterSeconds ?? $this->retryDelay * 2 ** $retries;
            }
            self::pause(min($delay, self::MAX_RETRY_DELAY));
        }
    }

    /** Checks an upload or media address handed out by the API. */
    private function checkExternalUrl(string $value): void
    {
        $url = self::parseUrl($value);
        if ($url === null || !($url['scheme'] === 'https' || ($url['scheme'] === 'http' && $this->allowHttp))) {
            throw new SeadanseException('The API returned an invalid address.', 'INVALID_RESPONSE');
        }
    }

    /**
     * Whether the same request may be sent again unchanged. A replayed answer
     * is final: the API stores it under the idempotency key and repeats it. So
     * is CONCURRENCY_LIMIT, a 429 that is stored like any other rejection.
     */
    private static function isRetryable(SeadanseException $error): bool
    {
        if ($error->replayed) {
            return false;
        }
        if (in_array($error->errorCode, self::RETRYABLE_CODES, true)) {
            return true;
        }
        if ($error->status === null) {
            return false;
        }

        return $error->status >= 500 || ($error->status === 429 && $error->errorCode === 'HTTP_ERROR');
    }

    private static function withContext(
        SeadanseException $error,
        ?string $requestId = null,
        ?string $runId = null,
        ?string $imageAssetId = null,
    ): SeadanseException {
        $error->requestId ??= $requestId;
        $error->runId ??= $runId;
        $error->imageAssetId ??= $imageAssetId;

        return $error;
    }

    /**
     * Scheme and host of an absolute address, in lowercase. Null for anything
     * that curl and PHP could read differently, and for a user name or password.
     *
     * @return array{scheme: string, host: string}|null
     */
    private static function parseUrl(string $value): ?array
    {
        $url = preg_match('/[\x00-\x20\x7f\\\\]/', $value) === 1 ? false : parse_url($value);
        if ($url === false || !isset($url['scheme'], $url['host']) || isset($url['user']) || isset($url['pass'])) {
            return null;
        }

        return ['scheme' => strtolower($url['scheme']), 'host' => strtolower($url['host'])];
    }

    /** Written through a reference, because opcache drops a plain unused assignment. */
    private static function erase(?string &$secret): void
    {
        $secret = null;
    }

    private static function userAgent(): string
    {
        return 'seadanse-php/' . self::VERSION;
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /** Sleeps in short steps, because a signal can end one early. */
    private static function pause(float $seconds): void
    {
        $end = self::now() + $seconds;
        while (($left = $end - self::now()) > 0) {
            usleep((int) ceil(min($left, 1.0) * 1e6));
        }
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function positive(string $name, float $value): float
    {
        if (!is_finite($value) || $value <= 0) {
            throw self::invalidArgument("{$name} must be greater than 0.");
        }

        return $value;
    }

    private static function checkUuid(string $name, string $value): void
    {
        if (preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $value) !== 1) {
            throw self::invalidArgument("{$name} must be a UUID returned by the API.");
        }
    }

    private static function checkRequestId(string $value): void
    {
        if (preg_match('/^[a-zA-Z0-9._:-]{8,128}$/D', $value) !== 1) {
            throw self::invalidArgument('requestId must be 8 to 128 letters, digits, ".", "_", ":" or "-".');
        }
    }

    private static function checkImageSize(int $size): void
    {
        if ($size > self::MAX_IMAGE_BYTES) {
            throw new SeadanseException('The image must be at most 10 MiB.', 'IMAGE_TOO_LARGE');
        }
        if ($size <= 0) {
            throw self::invalidArgument('The image is empty.');
        }
    }

    private static function readImage(string|\SplFileInfo|ImageBytes $image): string
    {
        if ($image instanceof ImageBytes) {
            return $image->bytes;
        }
        $path = $image instanceof \SplFileInfo ? $image->getPathname() : $image;
        if (str_contains($path, "\0") || strlen($path) > 4096) {
            throw self::invalidArgument('The image is not a file path. Pass image data as new ImageBytes($data).');
        }
        $cause = null;
        try {
            $bytes = self::strictly(static function () use ($path): string|false {
                clearstatcache(true, $path);
                // realpath() finds local files only, so an address such as
                // http:// or phar:// is never opened.
                $file = realpath($path);
                if ($file === false || !is_file($file)) {
                    return false;
                }
                self::checkImageSize((int) filesize($file));

                return file_get_contents($file, false, null, 0, self::MAX_IMAGE_BYTES + 1);
            });
        } catch (\ErrorException $cause) {
            $bytes = false;
        }
        if ($bytes === false) {
            throw self::invalidArgument("The image file could not be read: {$path}", $cause);
        }

        return $bytes;
    }

    private static function detectImageType(string $bytes): string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            default => throw self::unsupportedImage(),
        };
    }

    private static function checkOutputPath(string $outputPath): void
    {
        $folder = dirname($outputPath);
        clearstatcache();
        if (str_contains($outputPath, "\0") || !is_dir($folder) || !is_writable($folder)) {
            throw self::invalidArgument("The folder of outputPath does not exist or is not writable: {$outputPath}");
        }
    }

    /**
     * Runs a file operation and turns PHP warnings into an exception, whatever
     * error handler the application has installed.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    private static function strictly(callable $operation): mixed
    {
        set_error_handler(static function (int $level, string $message): never {
            throw new \ErrorException($message, 0, $level);
        });
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    /** @param array<string, mixed> $body */
    private static function encode(array $body): string
    {
        try {
            return json_encode(
                array_filter($body, static fn (mixed $value): bool => $value !== null),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (\JsonException $cause) {
            throw self::invalidArgument('The parameters must be valid UTF-8 text.', $cause);
        }
    }

    /** @return array<mixed> */
    private static function decode(string $body): array
    {
        $payload = json_decode($body, true);

        return is_array($payload) ? $payload : [];
    }

    /**
     * Converts the `data` of a successful answer. A missing or mistyped field
     * makes the constructor of the result throw a TypeError.
     *
     * @template T
     *
     * @param callable(array<mixed>): T $convert
     *
     * @return T
     */
    private static function read(Response $response, callable $convert): mixed
    {
        $payload = self::decode($response->body);
        $data = $payload['data'] ?? null;
        if (!$response->isSuccessful() || ($payload['success'] ?? null) !== true || !is_array($data)) {
            throw self::invalidResponse($response);
        }
        try {
            return $convert($data);
        } catch (\TypeError) {
            throw self::invalidResponse($response);
        }
    }

    /** @param array<mixed> $data */
    private static function toGeneration(array $data): Generation
    {
        $error = $data['error'] ?? null;

        return new Generation(
            runId: $data['runId'] ?? null,
            status: $data['status'] ?? null,
            files: array_map(
                static fn (array $file): GenerationFile => new GenerationFile(
                    id: $file['id'] ?? null,
                    downloadUrl: $file['downloadUrl'] ?? null,
                ),
                $data['files'] ?? null,
            ),
            error: $error === null ? null : new GenerationFailure(
                code: $error['code'] ?? 'GENERATION_FAILED',
                message: $error['message'] ?? 'Generation failed.',
            ),
        );
    }

    private static function isReplayed(Response $response): bool
    {
        return $response->header('Idempotency-Replayed') === 'true';
    }

    private static function invalidArgument(string $message, ?\Throwable $previous = null): SeadanseException
    {
        return new SeadanseException($message, 'INVALID_ARGUMENT', previous: $previous);
    }

    private static function unsupportedImage(): SeadanseException
    {
        return new SeadanseException('The image must be a JPEG, PNG or WebP file.', 'UNSUPPORTED_IMAGE_TYPE');
    }

    private static function invalidResponse(Response $response): SeadanseException
    {
        return new SeadanseException(
            "The API returned an unexpected answer (HTTP {$response->status}).",
            'INVALID_RESPONSE',
            status: $response->status,
            traceId: $response->header('X-Request-Id'),
        );
    }

    private static function apiError(Response $response): SeadanseException
    {
        $error = self::decode($response->body)['error'] ?? null;
        $code = is_array($error) ? $error['code'] ?? null : null;
        $message = is_array($error) ? $error['message'] ?? null : null;
        $retryAfter = $response->header('Retry-After');
        $retryAfter = is_numeric($retryAfter) ? (float) $retryAfter : null;

        return new SeadanseException(
            is_string($message) ? $message : "The request failed (HTTP {$response->status}).",
            is_string($code) ? $code : 'HTTP_ERROR',
            status: $response->status,
            traceId: $response->header('X-Request-Id'),
            retryAfterSeconds: $retryAfter !== null && is_finite($retryAfter) && $retryAfter >= 0 ? $retryAfter : null,
            replayed: self::isReplayed($response),
        );
    }

    /** The upload host answers `{ "error": "some_reason" }`, not the API shape. */
    private static function uploadError(Response $response): SeadanseException
    {
        $error = self::decode($response->body)['error'] ?? null;
        $reason = is_string($error) ? ": {$error}" : '';

        return new SeadanseException(
            "Image upload failed (HTTP {$response->status}){$reason}.",
            'UPLOAD_FAILED',
            status: $response->status,
        );
    }
}
