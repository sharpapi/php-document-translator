<?php

declare(strict_types=1);

namespace SharpAPI\DocumentTranslator\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use SharpAPI\Core\DTO\SharpApiJob;
use SharpAPI\Core\Exceptions\ApiClientException;
use SharpAPI\Core\Exceptions\ApiException;

class DocumentTranslatorClientTest extends TestCase
{
    private const STATUS_URL = 'https://sharpapi.com/api/v1/content/translate_document/job/status/job-1';

    private const FILE_URL = 'https://bucket.s3.amazonaws.com/strings.german.json?X-Amz-Signature=abc';

    /** @var array<int, array{request: RequestInterface}> */
    private array $apiHistory = [];

    /** @var array<int, array{request: RequestInterface}> */
    private array $downloadHistory = [];

    private string $workDir;

    private string $sourceFile;

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir().'/sharpapi-document-translator-'.bin2hex(random_bytes(4));
        mkdir($this->workDir);
        $this->sourceFile = $this->workDir.'/strings.json';
        file_put_contents($this->sourceFile, '{"greeting": "Hello"}');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->workDir.'/*') ?: []);
        rmdir($this->workDir);
    }

    public function testUploadsTheFileWithTheLanguageOnlyWhenNoOptionsAreGiven(): void
    {
        $client = $this->client([$this->accepted()]);

        $statusUrl = $client->translateDocument($this->sourceFile, 'German');

        $this->assertSame(self::STATUS_URL, $statusUrl);
        $request = $this->apiHistory[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://sharpapi.com/api/v1/content/translate_document', (string) $request->getUri());
        $this->assertSame('Bearer test-api-key', $request->getHeaderLine('Authorization'));
        $this->assertStringStartsWith('multipart/form-data', $request->getHeaderLine('Content-Type'));

        $fields = $this->multipartFields($request);
        $this->assertSame(['file', 'language'], array_keys($fields));
        $this->assertSame('strings.json', $fields['file']['filename']);
        $this->assertSame('{"greeting": "Hello"}', $fields['file']['contents']);
        $this->assertSame('German', $fields['language']['contents']);
    }

    public function testSendsTheOptionalFieldsWithTheListsAsJsonStrings(): void
    {
        $client = $this->client([$this->accepted()]);

        $client->translateDocument(
            $this->sourceFile,
            'German',
            context: 'Mobile app strings',
            voiceTone: 'friendly',
            glossary: [['source' => 'invoice', 'target' => 'Rechnung']],
            doNotTranslate: ['SharpAPI', 'A2Z'],
        );

        $fields = $this->multipartFields($this->apiHistory[0]['request']);
        $this->assertSame('Mobile app strings', $fields['context']['contents']);
        $this->assertSame('friendly', $fields['voice_tone']['contents']);
        $this->assertSame('[{"source":"invoice","target":"Rechnung"}]', $fields['glossary']['contents']);
        $this->assertSame('["SharpAPI","A2Z"]', $fields['do_not_translate']['contents']);
    }

    public function testTurnsAGlossaryMapIntoPairs(): void
    {
        $client = $this->client([$this->accepted()]);

        $client->translateDocument($this->sourceFile, 'German', glossary: ['invoice' => 'Rechnung', 'due date' => 'Fälligkeitsdatum']);

        $fields = $this->multipartFields($this->apiHistory[0]['request']);
        $this->assertSame(
            [['source' => 'invoice', 'target' => 'Rechnung'], ['source' => 'due date', 'target' => 'Fälligkeitsdatum']],
            json_decode($fields['glossary']['contents'], true)
        );
    }

    public function testRejectsAGlossaryEntryWithoutSourceAndTarget(): void
    {
        $client = $this->client([]);

        $this->expectException(InvalidArgumentException::class);

        $client->translateDocument($this->sourceFile, 'German', glossary: [['invoice', 'Rechnung']]);
    }

    public function testRejectsAMissingFile(): void
    {
        $client = $this->client([]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not exist');

        $client->translateDocument($this->workDir.'/missing.docx', 'German');
    }

    public function testInsufficientQuotaCarriesTheWordCounts(): void
    {
        $client = $this->client([new Response(402, [], json_encode([
            'message' => 'Translating this file needs about 9000 words, but only 1000 words are left in your monthly quota.',
            'reason' => 'insufficient_quota',
            'estimated_words' => 9000,
            'remaining_words' => 1000,
        ]))]);

        try {
            $client->translateDocument($this->sourceFile, 'German');
            $this->fail('Expected an ApiClientException.');
        } catch (ApiClientException $e) {
            $this->assertSame(402, $e->getStatusCode());
            $this->assertSame('insufficient_quota', $e->getReason());
            $this->assertSame(9000, $e->getEstimatedWords());
            $this->assertSame(1000, $e->getRemainingWords());
            $this->assertStringContainsString('needs about 9000 words', $e->getMessage());
        }
    }

    public function testARefusedFileCarriesTheApiMessage(): void
    {
        $client = $this->client([new Response(422, [], json_encode(['message' => 'The file contains no text to translate.']))]);

        try {
            $client->translateDocument($this->sourceFile, 'German');
            $this->fail('Expected an ApiClientException.');
        } catch (ApiClientException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertSame('The file contains no text to translate.', $e->getMessage());
        }
    }

    public function testWaitsUpTo900SecondsByDefault(): void
    {
        $client = $this->client([]);

        $this->assertSame(900, $client->getApiJobStatusPollingWait());

        $client->setApiJobStatusPollingWait(1200);
        $this->assertSame(1200, $client->getApiJobStatusPollingWait());
    }

    public function testAFailedJobIsReturnedAndHasNoFileToDownload(): void
    {
        $client = $this->client([$this->jobStatus('failed', null)]);

        $job = $client->fetchResults(self::STATUS_URL);

        $this->assertSame('failed', $job->status);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('ended as failed');

        $client->downloadTranslatedFile($job, $this->workDir.'/out.json');
    }

    public function testExplainsThatTheFileWasDeletedWhenFileUrlIsNull(): void
    {
        $client = $this->client([]);
        $job = new SharpApiJob('job-1', 'content_translate_document', 'success', (object) [
            'file_url' => null,
            'file_deleted_at' => '2026-12-30T10:00:00+00:00',
        ]);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('deleted 7 days after the job was created. Run the job again.');

        $client->downloadTranslatedFile($job, $this->workDir.'/out.json');
    }

    public function testDownloadsTheFileWithoutTheSharpApiAuthorizationHeader(): void
    {
        $client = $this->client(
            [$this->jobStatus('success', ['file_url' => self::FILE_URL, 'file_name' => 'strings.german.json', 'format' => 'json'])],
            [new Response(200, [], '{"greeting": "Hallo"}')]
        );
        $target = $this->workDir.'/strings.german.json';

        $job = $client->fetchResults(self::STATUS_URL);
        $savedPath = $client->downloadTranslatedFile($job, $target);

        $this->assertSame($target, $savedPath);
        $this->assertSame('{"greeting": "Hallo"}', file_get_contents($target));

        $request = $this->downloadHistory[0]['request'];
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame(self::FILE_URL, (string) $request->getUri());
        $this->assertFalse($request->hasHeader('Authorization'));
    }

    public function testThrowsWhenTheDownloadFails(): void
    {
        $client = $this->client([], [new Response(403, [], '<Error><Code>AccessDenied</Code></Error>')]);
        $job = new SharpApiJob('job-1', 'content_translate_document', 'success', (object) ['file_url' => self::FILE_URL]);
        $target = $this->workDir.'/out.json';

        try {
            $client->downloadTranslatedFile($job, $target);
            $this->fail('Expected an ApiException.');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getCode());
            $this->assertStringContainsString('HTTP 403', $e->getMessage());
            $this->assertFileDoesNotExist($target);
        }
    }

    /**
     * @param  array<int, Response>  $apiResponses
     * @param  array<int, Response>  $downloadResponses
     */
    private function client(array $apiResponses, array $downloadResponses = []): TestableDocumentTranslatorClient
    {
        $apiStack = HandlerStack::create(new MockHandler($apiResponses));
        $apiStack->push(Middleware::history($this->apiHistory));

        $downloadStack = HandlerStack::create(new MockHandler($downloadResponses));
        $downloadStack->push(Middleware::history($this->downloadHistory));

        return new TestableDocumentTranslatorClient(
            new Client(['handler' => $apiStack]),
            new Client(['handler' => $downloadStack]),
        );
    }

    private function accepted(): Response
    {
        return new Response(202, [], json_encode(['status_url' => self::STATUS_URL, 'job_id' => 'job-1']));
    }

    private function jobStatus(string $status, ?array $result): Response
    {
        return new Response(200, [], json_encode(['data' => [
            'type' => 'api_job_result',
            'id' => 'job-1',
            'attributes' => ['status' => $status, 'type' => 'content_translate_document', 'result' => $result],
        ]]));
    }

    /**
     * @return array<string, array{filename: string|null, contents: string}>
     */
    private function multipartFields(RequestInterface $request): array
    {
        preg_match('/boundary=(.+)$/', $request->getHeaderLine('Content-Type'), $matches);
        $parts = explode('--'.$matches[1], (string) $request->getBody());

        $fields = [];
        foreach ($parts as $part) {
            if (! preg_match('/name="([^"]+)"(?:; filename="([^"]+)")?.*?\r\n\r\n(.*)\r\n$/s', $part, $field)) {
                continue;
            }
            $fields[$field[1]] = ['filename' => $field[2] !== '' ? $field[2] : null, 'contents' => $field[3]];
        }

        return $fields;
    }
}
