<?php

declare(strict_types=1);

namespace Seadanse\Tests;

use PHPUnit\Framework\TestCase;
use Seadanse\Client;
use Seadanse\SeadanseException;

abstract class MockTestCase extends TestCase
{
    protected const API_KEY = 'sd_live_kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';
    protected const PNG = "\x89PNG\r\n\x1A\n\1\1\1\1\1\1\1\1\1\1\1\1\1\1\1\1\1\1\1\1\1\1\1\1";
    protected const SUBMIT = 'POST /api/v1/generations';
    protected const STATUS = 'GET /api/v1/generations/' . MockApi::RUN_ID;
    protected const FILE = self::STATUS . '/files/' . MockApi::FILE_ID;
    protected const JOB = ['model' => 'seedance-2.0-mini', 'prompt' => 'A sunrise', 'maxCredits' => 24];

    protected ?MockApi $mock = null;
    private ?string $folder = null;

    protected function tearDown(): void
    {
        $this->mock?->close();
        $this->mock = null;
        if ($this->folder !== null) {
            foreach ((array) glob("{$this->folder}/*") as $file) {
                unlink((string) $file);
            }
            rmdir($this->folder);
            $this->folder = null;
        }
    }

    /**
     * Starts a mock server and returns a client for it.
     *
     * @param array<string, list<array<string, mixed>>> $script
     */
    protected function client(array $script = [], mixed ...$options): Client
    {
        $this->mock?->close();
        $this->mock = new MockApi($script);

        return new Client(...$options + [
            'apiKey' => self::API_KEY,
            'baseUrl' => $this->mock->baseUrl,
            'retryDelay' => 0.001,
        ]);
    }

    /** A new folder that is removed after the test. */
    protected function folder(): string
    {
        $this->folder = sys_get_temp_dir() . '/seadanse-test-' . bin2hex(random_bytes(6));
        mkdir($this->folder);

        return $this->folder;
    }

    /** Runs `$action`, expects a SeadanseException and returns it for inspection. */
    protected static function rejected(callable $action, string $errorCode): SeadanseException
    {
        try {
            $action();
        } catch (SeadanseException $error) {
            self::assertSame($errorCode, $error->errorCode, $error->getMessage());
            self::assertKeyIsHidden($error);

            return $error;
        }
        self::fail("Expected {$errorCode}.");
    }

    /** Looks for the key in everything a logger could write about an exception. */
    private static function assertKeyIsHidden(\Throwable $error): void
    {
        $printed = (string) $error;
        for ($current = $error; $current !== null; $current = $current->getPrevious()) {
            $fields = get_object_vars($current);
            unset($fields['xdebug_message']);
            $printed .= print_r($fields, true) . $current->getMessage();
            foreach ($current->getTrace() as $frame) {
                // Frames of PHPUnit hold the whole test suite.
                if (preg_match('/^Seadanse\\\\(?!Tests)/', $frame['class'] ?? '') === 1) {
                    self::assertArrayHasKey('args', $frame);
                    $printed .= print_r($frame['args'], true) . self::dump($frame['args']);
                }
            }
        }
        self::assertStringNotContainsString(self::API_KEY, $printed, 'The error exposes the API key.');
    }

    protected static function dump(mixed $value): string
    {
        ob_start();
        var_dump($value);

        return (string) ob_get_clean();
    }
}
