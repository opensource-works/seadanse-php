<?php

declare(strict_types=1);

namespace Seadanse\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Seadanse\Client;
use Seadanse\ImageBytes;
use Seadanse\Result\Generation;
use Seadanse\SeadanseException;

final class ClientTest extends MockTestCase
{
    private const JPEG = "\xFF\xD8\xFF\0\0\0\0\0\0\0\0\0";
    private const WEBP = "RIFF\x10\0\0\0WEBPVP8 ";
    private const TEN_MIB = 10 * 1024 * 1024;

    public function testTheVersionIsSetInTheCodeOnly(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/D', Client::VERSION);
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);
        self::assertArrayNotHasKey('version', $manifest);
    }

    public function testAccountModelsCreditsAndQuote(): void
    {
        $client = $this->client();
        $account = $client->getAccount();
        self::assertSame('user-1', $account->id);
        self::assertSame(['account:read'], $account->scopes);
        $model = $client->listModels()[0];
        self::assertSame('seedance-2.0-mini', $model->id);
        self::assertSame(['text-to-video', 'image-to-video'], $model->operations);
        self::assertSame(['480p', '720p'], $model->resolutions);
        self::assertSame([4, 15], [$model->minDurationSeconds, $model->maxDurationSeconds]);
        $credits = $client->getCredits();
        self::assertSame(500, $credits->credits);
        self::assertTrue($credits->canDownload);
        $quote = $client->quote(model: 'seedance-2.0-mini', durationSeconds: 4, resolution: '480p');
        self::assertSame(24, $quote->credits);
        self::assertSame('credits', $quote->currency);
        self::assertSame(
            '{"model":"seedance-2.0-mini","durationSeconds":4,"resolution":"480p"}',
            $this->mock->to('POST /api/v1/quotes')[0]['body'],
        );
        foreach ($this->mock->requests('api') as $seen) {
            self::assertSame('Bearer ' . self::API_KEY, $seen['headers']['authorization']);
            self::assertSame('seadanse-php/' . Client::VERSION, $seen['headers']['user-agent']);
        }
    }

    public function testImageToMp4WithTheApiKeySentToTheApiOnly(): void
    {
        $client = $this->client();
        $folder = $this->folder();
        $image = "{$folder}/photo.png";
        $outputPath = "{$folder}/video.mp4";
        file_put_contents($image, self::PNG);
        $statuses = [];
        $result = $client->generateVideo(
            ...self::JOB,
            durationSeconds: 4,
            resolution: '480p',
            aspectRatio: '9:16',
            image: $image,
            outputPath: $outputPath,
            requestId: 'order-0001',
            interval: 0.001,
            onUpdate: static function (Generation $generation) use (&$statuses): void {
                $statuses[] = $generation->status;
            },
        );

        self::assertSame(MockApi::RUN_ID, $result->runId);
        self::assertSame('order-0001', $result->requestId);
        self::assertSame(24, $result->credits);
        self::assertSame(MockApi::FILE_ID, $result->fileId);
        self::assertSame(MockApi::ASSET_ID, $result->imageAssetId);
        self::assertSame(MockApi::MP4, $result->video);
        self::assertSame(MockApi::MP4, file_get_contents($outputPath));
        self::assertSame(['queued', 'queued', 'processing', 'succeeded'], $statuses);

        [$ticket] = $this->mock->to('POST /api/v1/uploads');
        self::assertSame(
            ['contentType' => 'image/png', 'contentLength' => strlen(self::PNG)],
            json_decode($ticket['body'], true),
        );
        [$submit] = $this->mock->to(self::SUBMIT);
        self::assertSame('order-0001', $submit['headers']['idempotency-key']);
        self::assertSame('application/json', $submit['headers']['content-type']);
        self::assertSame([
            'model' => 'seedance-2.0-mini',
            'durationSeconds' => 4,
            'resolution' => '480p',
            'aspectRatio' => '9:16',
            'prompt' => 'A sunrise',
            'imageAssetId' => MockApi::ASSET_ID,
            'maxCredits' => 24,
        ], json_decode($submit['body'], true));

        self::assertCount(2, $this->mock->requests('external'));
        [$upload, $media] = $this->mock->requests('external');
        self::assertSame('/upload', $upload['path']);
        self::assertSame('upload-token', $upload['headers']['x-upload-token']);
        self::assertSame('image/png', $upload['headers']['content-type']);
        self::assertSame((string) strlen(self::PNG), $upload['headers']['content-length']);
        self::assertSame(self::PNG, $upload['body']);
        self::assertSame('/media/video.mp4?grant=signed', $media['path']);
        foreach ([$upload, $media] as $seen) {
            self::assertArrayNotHasKey('authorization', $seen['headers']);
            self::assertStringNotContainsString(self::API_KEY, print_r($seen, true));
        }
        foreach ($this->mock->requests('api') as $seen) {
            self::assertSame('Bearer ' . self::API_KEY, $seen['headers']['authorization']);
        }
    }

    public function testRedirectsAreNotFollowed(): void
    {
        $away = static fn (int $status): array => MockApi::raw($status, headers: ['Location' => '{external}/steal']);
        $client = $this->client([
            'GET /api/v1/me' => [$away(302)],
            self::SUBMIT => [$away(307)],
            'POST /upload' => [$away(307)],
            'GET /media/video.mp4' => [$away(302)],
        ], maxRetries: 0);
        self::rejected(fn () => $client->getAccount(), 'INVALID_RESPONSE');
        $error = self::rejected(fn () => $client->createGeneration(...self::JOB), 'INVALID_RESPONSE');
        self::assertSame(307, $error->status);
        self::assertSame([], $this->mock->requests('external'));
        $error = self::rejected(fn () => $client->uploadImage(new ImageBytes(self::PNG)), 'UPLOAD_FAILED');
        self::assertSame(307, $error->status);
        $error = self::rejected(
            fn () => $client->downloadFile(MockApi::RUN_ID, MockApi::FILE_ID),
            'DOWNLOAD_FAILED',
        );
        self::assertSame(302, $error->status);
        self::assertSame([], $this->mock->to('GET /steal'));
        self::assertSame([], $this->mock->to('POST /steal'));
    }

    public function testALostAnswerIsRetriedWithTheSameRequestIdAndBody(): void
    {
        $client = $this->client([self::SUBMIT => [
            MockApi::drop(),
            MockApi::fail(500, 'SERVER_ERROR'),
            MockApi::accepted(['Idempotency-Replayed' => 'true']),
        ]]);
        $submission = $client->createGeneration(...self::JOB);
        $attempts = $this->mock->to(self::SUBMIT);
        self::assertCount(3, $attempts);
        self::assertTrue($submission->replayed);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',
            $submission->requestId,
        );
        foreach ($attempts as $attempt) {
            self::assertSame($submission->requestId, $attempt['headers']['idempotency-key']);
            self::assertSame($attempts[0]['body'], $attempt['body']);
        }
    }

    public function testSubmissionPendingHonorsRetryAfterAndKeepsTheRequestId(): void
    {
        $client = $this->client([self::SUBMIT => [
            MockApi::fail(409, 'SUBMISSION_PENDING', 'pending', ['Retry-After' => '1']),
            MockApi::accepted(),
        ]]);
        $startedAt = microtime(true);
        $client->createGeneration(...self::JOB, requestId: 'order-0002');
        self::assertGreaterThanOrEqual(0.95, microtime(true) - $startedAt);
        self::assertSame(['order-0002', 'order-0002'], array_map(
            static fn (array $seen): string => $seen['headers']['idempotency-key'],
            $this->mock->to(self::SUBMIT),
        ));
    }

    public function testAnUnresolvedSubmissionReportsHowToResumeIt(): void
    {
        $client = $this->client([self::SUBMIT => [MockApi::drop()]], maxRetries: 1);
        $error = self::rejected(
            fn () => $client->generateVideo(
                ...self::JOB,
                image: new ImageBytes(self::PNG),
                requestId: 'order-0003',
            ),
            'NETWORK_ERROR',
        );
        self::assertCount(2, $this->mock->to(self::SUBMIT));
        self::assertTrue($error->submissionUncertain);
        self::assertSame('order-0003', $error->requestId);
        self::assertSame(MockApi::ASSET_ID, $error->imageAssetId);
        self::assertStringContainsString('order-0003', $error->getMessage());
        self::assertStringContainsString(MockApi::ASSET_ID, $error->getMessage());
    }

    public function testAnAnswerWithoutARunLeavesTheSubmissionUncertain(): void
    {
        $client = $this->client([self::SUBMIT => [MockApi::ok(['status' => 'queued'], 202)]]);
        $error = self::rejected(fn () => $client->createGeneration(...self::JOB), 'INVALID_RESPONSE');
        self::assertTrue($error->submissionUncertain);
        self::assertSame(202, $error->status);
        self::assertSame('trace-1', $error->traceId);
        self::assertCount(3, $this->mock->to(self::SUBMIT));
    }

    public function testAStoredRejectionIsFinal(): void
    {
        $client = $this->client([self::SUBMIT => [
            MockApi::fail(503, 'SUBMISSION_INTERRUPTED', 'stopped', ['Idempotency-Replayed' => 'true']),
        ]]);
        $error = self::rejected(fn () => $client->createGeneration(...self::JOB), 'SUBMISSION_INTERRUPTED');
        self::assertCount(1, $this->mock->to(self::SUBMIT));
        self::assertTrue($error->replayed);
        self::assertFalse($error->submissionUncertain);
    }

    /** @return iterable<string, array{int, string}> */
    public static function rejections(): iterable
    {
        yield 'INVALID_JSON' => [400, 'INVALID_JSON'];
        yield 'UNAUTHORIZED' => [401, 'UNAUTHORIZED'];
        yield 'PAYMENT_REQUIRED' => [402, 'PAYMENT_REQUIRED'];
        yield 'INSUFFICIENT_CREDITS' => [402, 'INSUFFICIENT_CREDITS'];
        yield 'FORBIDDEN' => [403, 'FORBIDDEN'];
        yield 'CONTENT_BLOCKED' => [403, 'CONTENT_BLOCKED'];
        yield 'NOT_FOUND' => [404, 'NOT_FOUND'];
        yield 'BUDGET_EXCEEDED' => [409, 'BUDGET_EXCEEDED'];
        yield 'IDEMPOTENCY_CONFLICT' => [409, 'IDEMPOTENCY_CONFLICT'];
        yield 'ASSET_NOT_READY' => [409, 'ASSET_NOT_READY'];
        yield 'PAYLOAD_TOO_LARGE' => [413, 'PAYLOAD_TOO_LARGE'];
        yield 'VALIDATION_ERROR' => [422, 'VALIDATION_ERROR'];
        yield 'CONCURRENCY_LIMIT' => [429, 'CONCURRENCY_LIMIT'];
    }

    #[DataProvider('rejections')]
    public function testARejectionIsReportedOnceWithoutARetry(int $status, string $code): void
    {
        $client = $this->client([self::SUBMIT => [MockApi::fail($status, $code, "Reason: {$code}")]]);
        $error = self::rejected(
            fn () => $client->createGeneration(...self::JOB, requestId: 'order-0004'),
            $code,
        );
        self::assertSame($status, $error->status);
        self::assertSame("Reason: {$code}", $error->getMessage());
        self::assertSame('trace-1', $error->traceId);
        self::assertSame('order-0004', $error->requestId);
        self::assertFalse($error->submissionUncertain);
        self::assertCount(1, $this->mock->to(self::SUBMIT));
    }

    public function testRateLimitedIsRetriedThenReportedWithRetryAfter(): void
    {
        $limited = MockApi::fail(429, 'RATE_LIMITED', 'slow down', ['Retry-After' => '0']);
        $client = $this->client([
            'GET /api/v1/me' => [$limited, MockApi::ok(['id' => 'user-1', 'scopes' => []])],
            'GET /api/v1/credits' => [$limited],
        ]);
        self::assertSame('user-1', $client->getAccount()->id);
        $error = self::rejected(fn () => $client->getCredits(), 'RATE_LIMITED');
        self::assertSame(429, $error->status);
        self::assertSame(0.0, $error->retryAfterSeconds);
        self::assertCount(3, $this->mock->to('GET /api/v1/credits'));
    }

    public function testANonJsonErrorPageBecomesHttpError(): void
    {
        $client = $this->client([
            'GET /api/v1/me' => [MockApi::raw(502, '<html>bad gateway</html>')],
        ], maxRetries: 0);
        $error = self::rejected(fn () => $client->getAccount(), 'HTTP_ERROR');
        self::assertSame(502, $error->status);
    }

    public function testAnIncompleteAnswerIsInvalid(): void
    {
        $client = $this->client([
            'GET /api/v1/me' => [MockApi::ok(['id' => 'user-1'])],
            'GET /api/v1/models' => [MockApi::ok(['models' => null])],
            self::STATUS => [MockApi::ok(['runId' => MockApi::RUN_ID, 'status' => 'succeeded', 'files' => [[]]])],
        ], maxRetries: 0);
        self::rejected(fn () => $client->getAccount(), 'INVALID_RESPONSE');
        self::rejected(fn () => $client->listModels(), 'INVALID_RESPONSE');
        self::rejected(fn () => $client->getGeneration(MockApi::RUN_ID), 'INVALID_RESPONSE');
    }

    public function testASilentApiEndsInRequestTimeout(): void
    {
        $client = $this->client(['GET /api/v1/me' => [MockApi::hang()]], timeout: 0.2, maxRetries: 1);
        self::rejected(fn () => $client->getAccount(), 'REQUEST_TIMEOUT');
        self::assertCount(2, $this->mock->to('GET /api/v1/me'));
    }

    public function testTheTimeLimitCoversTheAnswerBody(): void
    {
        $client = $this->client(['GET /api/v1/me' => [MockApi::stall('{}')]], timeout: 0.2, maxRetries: 0);
        self::rejected(fn () => $client->getAccount(), 'REQUEST_TIMEOUT');
    }

    public function testWaitingStopsAtTheDeadlineAndNamesTheUncancelledRun(): void
    {
        $client = $this->client([self::STATUS => [MockApi::generation('processing')]]);
        $error = self::rejected(
            fn () => $client->generateVideo(...self::JOB, interval: 0.1, waitTimeout: 1.5),
            'WAIT_TIMEOUT',
        );
        self::assertSame(MockApi::RUN_ID, $error->runId);
        self::assertStringContainsString(MockApi::RUN_ID, $error->getMessage());
        self::assertStringContainsString('not cancelled', $error->getMessage());
        self::assertCount(1, $this->mock->to(self::SUBMIT));
        $polls = count($this->mock->to(self::STATUS));
        self::assertTrue($polls >= 2 && $polls <= 16, "{$polls} polls");
    }

    public function testAFailedStatusCheckDoesNotAbandonTheRun(): void
    {
        $client = $this->client([self::STATUS => [
            MockApi::drop(),
            MockApi::fail(503, 'SERVICE_UNAVAILABLE'),
            MockApi::fail(429, 'RATE_LIMITED', 'slow', ['Retry-After' => '0']),
            MockApi::ok(['runId' => MockApi::RUN_ID, 'status' => 'succeeded', 'files' => []]),
        ]], maxRetries: 0);
        $generation = $client->waitForGeneration(MockApi::RUN_ID, interval: 0.001);
        self::assertSame('succeeded', $generation->status);
    }

    public function testAFailedRunThrowsWithItsRunId(): void
    {
        $client = $this->client([self::STATUS => [MockApi::ok([
            'runId' => MockApi::RUN_ID,
            'status' => 'failed',
            'files' => [],
            'error' => ['code' => 'GENERATION_FAILED', 'message' => 'Generation failed.'],
        ])]]);
        $error = self::rejected(fn () => $client->generateVideo(...self::JOB), 'GENERATION_FAILED');
        self::assertSame(MockApi::RUN_ID, $error->runId);
        self::assertNull($error->status);
    }

    public function testARunWithoutAFileIsReported(): void
    {
        $client = $this->client([self::STATUS => [
            MockApi::ok(['runId' => MockApi::RUN_ID, 'status' => 'succeeded', 'files' => []]),
        ]]);
        $error = self::rejected(fn () => $client->generateVideo(...self::JOB), 'NO_OUTPUT_FILE');
        self::assertSame(MockApi::RUN_ID, $error->runId);
    }

    public function testAnExceptionFromOnUpdateStopsTheWait(): void
    {
        $client = $this->client([self::STATUS => [MockApi::generation('processing')]]);
        $stop = new \DomainException('stop');
        try {
            $client->generateVideo(...self::JOB, onUpdate: static function (Generation $generation) use ($stop): void {
                if ($generation->status === 'processing') {
                    throw $stop;
                }
            });
            self::fail('The exception was swallowed.');
        } catch (\DomainException $error) {
            self::assertSame($stop, $error);
        }
    }

    public function testAnExpiredMediaAddressIsReplacedByAFreshOne(): void
    {
        $client = $this->client(['GET /media/video.mp4' => [
            MockApi::raw(403),
            MockApi::cutOff(MockApi::MP4),
            MockApi::raw(200, MockApi::MP4),
        ]]);
        self::assertSame(MockApi::MP4, $client->downloadFile(MockApi::RUN_ID, MockApi::FILE_ID));
        self::assertCount(3, $this->mock->to(self::FILE));
    }

    public function testARefusedDownloadKeepsTheRunId(): void
    {
        $client = $this->client([self::FILE => [MockApi::fail(402, 'PAYMENT_REQUIRED')]]);
        $error = self::rejected(
            fn () => $client->generateVideo(...self::JOB, interval: 0.001),
            'PAYMENT_REQUIRED',
        );
        self::assertSame(MockApi::RUN_ID, $error->runId);
    }

    public function testAVideoThatCannotBeWrittenIsReported(): void
    {
        $client = $this->client();
        $folder = $this->folder();
        $error = self::rejected(
            fn () => $client->generateVideo(...self::JOB, interval: 0.001, outputPath: "{$folder}/."),
            'FILE_WRITE_FAILED',
        );
        self::assertSame(MockApi::RUN_ID, $error->runId);
        self::assertStringContainsString(MockApi::FILE_ID, $error->getMessage());
        self::assertInstanceOf(\ErrorException::class, $error->getPrevious());
    }

    public function testAnAddressOutsideHttpsIsRefused(): void
    {
        $locations = [
            'ftp://media.example/video.mp4',
            'file:///etc/hosts',
            '/relative/video.mp4',
            'https://user:secret@media.example/video.mp4',
            'https://media.example\\@other.example/video.mp4',
        ];
        $client = $this->client([self::FILE => array_map(
            static fn (string $location): array => MockApi::raw(307, headers: ['Location' => $location]),
            $locations,
        )], maxRetries: 0);
        foreach ($locations as $location) {
            self::rejected(
                fn () => $client->getDownloadUrl(MockApi::RUN_ID, MockApi::FILE_ID),
                'INVALID_RESPONSE',
            );
        }
        self::assertCount(count($locations), $this->mock->to(self::FILE));
    }

    public function testJpegPngAndWebpAreRecognizedFromTheirBytes(): void
    {
        $client = $this->client();
        $path = $this->folder() . '/no-extension';
        file_put_contents($path, self::PNG);
        self::assertSame('image/jpeg', $client->uploadImage(new ImageBytes(self::JPEG))->contentType);
        self::assertSame('image/png', $client->uploadImage(new \SplFileInfo($path))->contentType);
        self::assertSame('image/webp', $client->uploadImage(new ImageBytes(self::WEBP))->contentType);
    }

    public function testImagesAreCheckedBeforeAnythingIsSent(): void
    {
        $client = $this->client();
        $sized = static fn (int $size): ImageBytes => new ImageBytes(str_pad(self::PNG, $size, "\0"));
        self::rejected(
            fn () => $client->generateVideo(...self::JOB, image: new ImageBytes('GIF89a..........')),
            'UNSUPPORTED_IMAGE_TYPE',
        );
        self::rejected(fn () => $client->uploadImage($sized(self::TEN_MIB + 1)), 'IMAGE_TOO_LARGE');
        self::rejected(fn () => $client->uploadImage(new ImageBytes('')), 'INVALID_ARGUMENT');
        self::rejected(fn () => $client->uploadImage('/no/such.png'), 'INVALID_ARGUMENT');
        self::rejected(fn () => $client->uploadImage(__DIR__), 'INVALID_ARGUMENT');
        self::rejected(fn () => $client->uploadImage("{$this->mock->externalUrl}/photo.png"), 'INVALID_ARGUMENT');
        self::rejected(fn () => $client->uploadImage('data:image/png;base64,iVBORw0KGgo='), 'INVALID_ARGUMENT');
        $error = self::rejected(fn () => $client->uploadImage(self::JPEG), 'INVALID_ARGUMENT');
        self::assertStringContainsString('ImageBytes', $error->getMessage());
        self::rejected(fn () => $client->createUpload('image/gif', 9), 'UNSUPPORTED_IMAGE_TYPE');
        $tooLarge = $this->folder() . '/large.png';
        file_put_contents($tooLarge, $sized(self::TEN_MIB + 1)->bytes);
        self::rejected(fn () => $client->uploadImage($tooLarge), 'IMAGE_TOO_LARGE');
        self::assertSame([], $this->mock->requests());

        self::assertSame(self::TEN_MIB, $client->uploadImage($sized(self::TEN_MIB))->contentLength);
        [$upload] = $this->mock->requests('external');
        self::assertSame((string) self::TEN_MIB, $upload['headers']['content-length']);
        self::assertArrayNotHasKey('expect', $upload['headers']);
        self::assertSame(self::TEN_MIB, strlen($upload['body']));
    }

    public function testARejectedUploadStopsBeforeTheGeneration(): void
    {
        $client = $this->client([
            'POST /upload' => [MockApi::json(401, ['error' => 'content_length_mismatch'])],
        ]);
        $error = self::rejected(
            fn () => $client->generateVideo(...self::JOB, image: new ImageBytes(self::PNG)),
            'UPLOAD_FAILED',
        );
        self::assertSame(401, $error->status);
        self::assertStringContainsString('content_length_mismatch', $error->getMessage());
        self::assertSame([], $this->mock->to(self::SUBMIT));
    }

    public function testBadArgumentsAreCaughtBeforeSpending(): void
    {
        $client = $this->client();
        foreach ([
            ['requestId' => 'short'],
            ['requestId' => "order-0005\n"],
            ['image' => new ImageBytes(self::PNG), 'imageAssetId' => MockApi::ASSET_ID],
            ['outputPath' => '/no/such/folder/video.mp4'],
            ['interval' => 0],
            ['waitTimeout' => NAN],
            ['waitTimeout' => INF],
            ['prompt' => "\xFF not UTF-8"],
        ] as $extra) {
            self::rejected(fn () => $client->generateVideo(...$extra + self::JOB), 'INVALID_ARGUMENT');
        }
        self::rejected(fn () => $client->getGeneration('../me'), 'INVALID_ARGUMENT');
        self::rejected(fn () => $client->getGeneration(MockApi::RUN_ID . "\n"), 'INVALID_ARGUMENT');
        self::assertSame([], $this->mock->requests());
    }

    public function testClientOptionsAreValidated(): void
    {
        $saved = getenv('SEADANSE_API_KEY');
        try {
            putenv('SEADANSE_API_KEY');
            self::rejected(fn () => new Client(), 'INVALID_ARGUMENT');
            putenv('SEADANSE_API_KEY=');
            self::rejected(fn () => new Client(), 'INVALID_ARGUMENT');
            putenv('SEADANSE_API_KEY=' . self::API_KEY);
            self::assertStringNotContainsString(self::API_KEY, print_r(new Client(), true));
        } finally {
            putenv($saved === false ? 'SEADANSE_API_KEY' : "SEADANSE_API_KEY={$saved}");
        }
        foreach ([
            ['apiKey' => 'Bearer ' . self::API_KEY],
            ['apiKey' => self::API_KEY . "\n"],
            ['baseUrl' => 'http://example.com/api/v1'],
            ['baseUrl' => 'http://127.0.0.1.example.com/api/v1'],
            ['baseUrl' => 'http://127.0.0.1@example.com/api/v1'],
            ['baseUrl' => 'ftp://127.0.0.1/api/v1'],
            ['baseUrl' => 'seadanse.com/api/v1'],
            ['timeout' => 0.0],
            ['transferTimeout' => -1.0],
            ['maxRetries' => -1],
            ['retryDelay' => 0.0],
        ] as $options) {
            self::rejected(fn () => new Client(...$options + ['apiKey' => self::API_KEY]), 'INVALID_ARGUMENT');
        }
        foreach (['https://example.com/api/v1/', 'http://localhost:3000/api/v1', 'http://[::1]:3000'] as $baseUrl) {
            self::assertInstanceOf(Client::class, new Client(self::API_KEY, baseUrl: $baseUrl));
        }
    }

    public function testTheApiKeyStaysPrivate(): void
    {
        $client = new Client(self::API_KEY);
        foreach ([
            print_r($client, true),
            var_export($client, true),
            self::dump($client),
            (string) json_encode($client),
        ] as $printed) {
            self::assertStringNotContainsString(self::API_KEY, $printed);
        }
        $this->expectException(\LogicException::class);
        serialize($client);
    }

    public function testCredentialsStayOutOfStackTraces(): void
    {
        $error = self::rejected(
            fn () => new Client('Bearer ' . self::API_KEY),
            'INVALID_ARGUMENT',
        );
        $frames = array_filter(
            $error->getTrace(),
            static fn (array $frame): bool => $frame['function'] === '__construct',
        );
        self::assertCount(1, $frames);

        $ticket = $this->client()->createUpload('image/png', 9);
        self::assertSame('upload-token', $ticket->token);
        self::assertStringNotContainsString('upload-token', print_r($ticket, true) . self::dump($ticket));
    }

    public function testTheExceptionCodeIsTheHttpStatus(): void
    {
        self::assertSame(429, (new SeadanseException('slow down', 'RATE_LIMITED', 429))->getCode());
        self::assertSame(0, (new SeadanseException('stop', 'WAIT_TIMEOUT'))->getCode());
    }
}
