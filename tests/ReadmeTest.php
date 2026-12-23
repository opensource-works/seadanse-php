<?php

declare(strict_types=1);

namespace Seadanse\Tests;

/** Runs every PHP example of the README against the mock server, in order. */
final class ReadmeTest extends MockTestCase
{
    public function testTheExamplesRun(): void
    {
        $readme = (string) file_get_contents(dirname(__DIR__) . '/README.md');
        self::assertSame(4, preg_match_all('/^```php\n(.*?)^```$/ms', $readme, $examples));

        $this->client([self::STATUS => [
            MockApi::generation('succeeded'),
            MockApi::generation('succeeded'),
            MockApi::hang(), // The third example shows what to do after a timeout.
            MockApi::generation('succeeded'),
        ]]);
        $params = self::JOB + ['waitTimeout' => 0.2];
        $folder = $this->folder();
        file_put_contents("{$folder}/photo.jpg", "\xFF\xD8\xFF\0\0\0\0\0\0\0\0\0");
        $previousFolder = (string) getcwd();
        $previousKey = getenv('SEADANSE_API_KEY');
        chdir($folder);
        putenv('SEADANSE_API_KEY=' . self::API_KEY);
        ob_start();
        try {
            foreach ($examples[1] as $example) {
                eval(strtr($example, [
                    "require 'vendor/autoload.php';" => '',
                    'new Client()' => "new Client(baseUrl: '{$this->mock->baseUrl}')",
                ]));
            }
        } finally {
            $output = ob_get_clean();
            putenv($previousKey === false ? 'SEADANSE_API_KEY' : "SEADANSE_API_KEY={$previousKey}");
            chdir($previousFolder);
        }

        self::assertSame(MockApi::RUN_ID . " 24\n", $output);
        self::assertSame(MockApi::MP4, file_get_contents("{$folder}/video.mp4"));
        self::assertSame(MockApi::MP4, $mp4 ?? null);
        self::assertCount(3, $this->mock->to(self::SUBMIT));
        self::assertCount(4, $this->mock->to(self::STATUS));
    }
}
