# seadanse

[Seadanse](https://seadanse.com) is a web service that makes AI videos from text prompts and images. This package is the official PHP client for its public API: it uploads a starting image, submits a video, waits for it and downloads the MP4.

- [API guide](https://seadanse.com/developers/api-guide.md)
- [OpenAPI description](https://seadanse.com/developers/openapi.json)
- [Pricing](https://seadanse.com/pricing)
- [Source code](https://github.com/opensource-works/seadanse-php)
- [Main Seadanse repository](https://github.com/opensource-works/seadanse), with the JavaScript and Python clients

The API runs the Seedance 2.5 and Seedance 2.0 Mini video models. Seedance is made by ByteDance; Seadanse is an independent service that runs it.

## Requirements

- PHP 8.1 or later with the `curl` and `json` extensions. The package has no other runtime dependencies.
- A Seadanse account that has made a purchase. The API requires one for generating and downloading, and each video uses credits. See [pricing](https://seadanse.com/pricing).
- An API key from [Settings → Security](https://seadanse.com/settings/security), under Developer API.

An API key spends your credits, so keep it out of public repositories and out of anything you send to a browser.

## Install

```sh
composer require seadanse/seadanse
export SEADANSE_API_KEY="sd_live_..."
```

## Make a video from an image

```php
require 'vendor/autoload.php';

use Seadanse\Client;

$client = new Client(); // reads SEADANSE_API_KEY

$settings = [
    'model' => 'seedance-2.0-mini',
    'durationSeconds' => 4,
    'resolution' => '480p',
];

// A quote is free and reserves nothing.
$quote = $client->quote(...$settings);

$result = $client->generateVideo(
    ...$settings,
    prompt: 'The woman turns to the camera and smiles, slow push-in',
    image: 'photo.jpg',
    maxCredits: $quote->credits,
    requestId: 'order-1042-video-1',
    outputPath: 'video.mp4',
);

echo $result->runId, ' ', $result->credits, PHP_EOL;
```

Leave out `image` for text to video. `$result->video` holds the MP4 bytes, so `outputPath` is optional.

- `image` takes a file path, an `SplFileInfo` or, for image data in memory, `new Seadanse\ImageBytes($data)`. It must be a JPEG, PNG or WebP of at most 10 MiB. Convert or resize other images first.
- `maxCredits` is your spending limit. If the video would cost more, the API rejects the request before it holds any credits.
- `requestId` identifies this one video. See [Retries](#retries-without-paying-twice).

## Run the steps yourself

`generateVideo()` blocks until the video is done. In a queue or a web request, submit first and collect the video later:

```php
$image = $client->uploadImage('photo.jpg');

$submission = $client->createGeneration(
    model: 'seedance-2.0-mini',
    prompt: 'The woman turns to the camera and smiles',
    durationSeconds: 4,
    resolution: '480p',
    imageAssetId: $image->assetId,
    maxCredits: 100,
    requestId: 'order-1042-video-1',
);
// Store $submission->runId, then continue here or in another process.

$generation = $client->waitForGeneration($submission->runId);
$mp4 = $client->downloadFile($submission->runId, $generation->files[0]->id);
```

An uploaded image can start new videos for 24 hours. To be called when a video finishes instead of polling, pass `webhookUrl`; the [API guide](https://seadanse.com/developers/api-guide.md) explains how to verify the signature.

## Methods

| Method | Endpoint | Returns |
| --- | --- | --- |
| `getAccount()` | `GET /me` | Account ID and key scopes |
| `listModels()` | `GET /models` | Models with resolutions and duration bounds |
| `getCredits()` | `GET /credits` | Spendable credits and API eligibility |
| `quote(...)` | `POST /quotes` | Price in credits |
| `createUpload($contentType, $contentLength)` | `POST /uploads` | Upload address and token |
| `uploadImage($image)` | `POST /uploads`, then the upload | `assetId` |
| `createGeneration(...)` | `POST /generations` | `runId` and held credits |
| `getGeneration($runId)` | `GET /generations/{runId}` | Status and files |
| `waitForGeneration($runId)` | `GET /generations/{runId}`, repeated | The finished generation |
| `getDownloadUrl($runId, $fileId)` | `GET /generations/{runId}/files/{fileId}` | Temporary media address |
| `downloadFile($runId, $fileId)` | Same, then the download | MP4 bytes |
| `generateVideo(...)` | All of the above | MP4 bytes, `runId`, credits |

Results are objects with typed, read-only properties. Pass the parameters of `quote()`, `createGeneration()` and `generateVideo()` by name, as above.

## Waiting and timeouts

`waitForGeneration()` and `generateVideo()` check the run every 10 seconds for up to 30 minutes. Change this with `interval` and `waitTimeout` (both in seconds), and pass a function as `onUpdate` to see each status. An exception thrown in `onUpdate` ends the wait. It stops the client, not a run that has been submitted.

When the time is up they throw `WAIT_TIMEOUT`. The run is not cancelled: Seadanse keeps processing it, and it still uses the credits held for it. Continue with the run ID from the exception:

```php
use Seadanse\SeadanseException;

try {
    $client->generateVideo(...$params);
} catch (SeadanseException $error) {
    if ($error->errorCode !== 'WAIT_TIMEOUT') {
        throw $error;
    }
    $client->waitForGeneration($error->runId);
}
```

## Retries without paying twice

The client retries lost connections, timeouts, rate limits and 5xx answers twice, and follows `Retry-After`. It sends the same `requestId` (the `Idempotency-Key` header) and the same body each time, so a submission that did arrive returns its original run.

Use one `requestId` per video, such as your own order or job number, and store it before you submit. Then a job that crashed can be repeated safely:

- Repeat the call with the same `requestId` and the same parameters when `$error->submissionUncertain` is true, or when your process stopped before it got an answer.
- With an image, repeat with `imageAssetId` instead of `image`. A second upload gets a new asset ID, which the API treats as different parameters. `$error->imageAssetId` holds the ID; if your own process may stop, call `uploadImage()` first and store the ID.
- After a clear rejection, such as `BUDGET_EXCEEDED` or `CONCURRENCY_LIMIT`, fix the cause and submit with a new `requestId`. The API repeats its stored answer for the old one.

If `requestId` is left out, the client creates a random one and returns it in the result and in exceptions.

## Errors

Every failure is a `Seadanse\SeadanseException` with `status` (HTTP status or `null`), `errorCode` and `getMessage()`. Where known it also has `requestId`, `runId`, `imageAssetId`, `retryAfterSeconds` and `traceId`, the `X-Request-Id` to quote to support.

| Code | Status | What to do |
| --- | --- | --- |
| `UNAUTHORIZED` | 401 | Check the key; it may be expired or revoked |
| `FORBIDDEN` | 403 | Create a key with the missing scope |
| `PAYMENT_REQUIRED` | 402 | Make a purchase before using the generation API |
| `INSUFFICIENT_CREDITS` | 402 | Add credits |
| `CONTENT_BLOCKED` | 403 | Change the prompt or image |
| `BUDGET_EXCEEDED` | 409 | Request a new quote and raise `maxCredits` |
| `IDEMPOTENCY_CONFLICT` | 409 | This `requestId` belongs to other parameters; use a new one |
| `SUBMISSION_PENDING` | 409 | Repeat the same call after `retryAfterSeconds` |
| `VALIDATION_ERROR` | 422 | Fix the parameters named in the message |
| `CONCURRENCY_LIMIT` | 429 | Wait for a running video to finish |
| `RATE_LIMITED` | 429 | Send fewer requests per minute |
| `GENERATION_FAILED` | `null` | The held credits are released; submit again with a new `requestId` |

The client adds these codes: `INVALID_ARGUMENT`, `UNSUPPORTED_IMAGE_TYPE`, `IMAGE_TOO_LARGE`, `UPLOAD_FAILED`, `DOWNLOAD_FAILED`, `NO_OUTPUT_FILE`, `FILE_WRITE_FAILED`, `NETWORK_ERROR`, `REQUEST_TIMEOUT`, `WAIT_TIMEOUT`, `INVALID_RESPONSE` and `HTTP_ERROR`.

## Client options

```php
use Seadanse\Client;

$client = new Client(
    apiKey: 'sd_live_...', // default: SEADANSE_API_KEY
    timeout: 120, // seconds for one API request
    transferTimeout: 600, // seconds for one image upload or video download
    maxRetries: 2,
);
```

The default key is read with `getenv()`. If a `.env` loader fills only `$_ENV`, pass the key as `apiKey`.

`baseUrl`, `retryDelay` and `transport` can be replaced as well, for example to test against a local mock server. A transport implements `Seadanse\Http\Transport` and must not follow redirects, because a request may carry the API key.

The API key is sent to the Seadanse API only. Image uploads use a one-time upload token, and videos are downloaded from a temporary address without the key.

## Support

Email [support@seadanse.com](mailto:support@seadanse.com) and include the `traceId` of the failed request. For a bug in this package, [open an issue](https://github.com/opensource-works/seadanse-php/issues). Never post your API key there.

## License

[MIT](./LICENSE)
