<?php

declare(strict_types=1);

namespace SharpAPI\DocumentTranslator;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use SharpAPI\Core\Client\SharpApiClient;
use SharpAPI\Core\DTO\SharpApiJob;
use SharpAPI\Core\Enums\SharpApiJobStatusEnum;
use SharpAPI\Core\Exceptions\ApiClientException;
use SharpAPI\Core\Exceptions\ApiException;

/**
 * @api
 */
class DocumentTranslatorClient extends SharpApiClient
{
    /**
     * A 100,000-word file is translated in parallel batches and can take over
     * 10 minutes, so fetchResults() waits up to 900 seconds by default.
     */
    protected int $apiJobStatusPollingWait = 900;

    public function __construct(
        string $apiKey,
        ?string $apiBaseUrl = 'https://sharpapi.com/api/v1',
        ?string $userAgent = 'SharpAPIPHPDocumentTranslator/1.0.0'
    ) {
        parent::__construct($apiKey, $apiBaseUrl, $userAgent);
    }

    /**
     * Uploads a document for translation and returns the async status URL.
     *
     * Supported formats: DOCX, XLSX, JSON, YAML/YML, PO/POT; max 20 MB and
     * 100,000 words to translate. The file extension decides the format.
     *
     * An upload the API refuses before a job exists throws ApiClientException:
     * 422 for an unsupported or unreadable file, a file with no text or more than
     * 100,000 words; 402 with getEstimatedWords() and getRemainingWords() when
     * the monthly quota cannot cover the file.
     *
     * @param  string  $filePath  Local path of the document.
     * @param  string  $language  Target language as a full English name, e.g. 'German'.
     * @param  string|null  $context  What the document is about, so the right terms are used.
     * @param  string|null  $voiceTone  Tone of the translation, e.g. 'formal'.
     * @param  array<int, array{source: string, target: string}>|array<string, string>  $glossary  Up to 200 terms
     *                                                                                             that must be translated this way, as
     *                                                                                             source/target pairs or a source => target map.
     * @param  array<int, string>  $doNotTranslate  Up to 200 terms kept exactly as written, such as brand names.
     * @return string The status URL to pass to fetchResults().
     *
     * @throws ApiClientException on a 4xx answer (402 insufficient quota, 422 refused file).
     * @throws ApiException when rate-limit retries are exhausted.
     * @throws GuzzleException on other HTTP failures.
     * @throws InvalidArgumentException when the file cannot be read or a glossary entry is malformed.
     *
     * @api
     */
    public function translateDocument(
        string $filePath,
        string $language,
        ?string $context = null,
        ?string $voiceTone = null,
        array $glossary = [],
        array $doNotTranslate = []
    ): string {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new InvalidArgumentException("The file {$filePath} does not exist or is not readable.");
        }

        $data = ['language' => $language];

        if ($context !== null && $context !== '') {
            $data['context'] = $context;
        }
        if ($voiceTone !== null && $voiceTone !== '') {
            $data['voice_tone'] = $voiceTone;
        }

        // Multipart fields are strings, so the lists go as JSON.
        if ($glossary !== []) {
            $data['glossary'] = $this->encodeJson($this->normalizeGlossary($glossary));
        }
        if ($doNotTranslate !== []) {
            $data['do_not_translate'] = $this->encodeJson(array_map('strval', array_values($doNotTranslate)));
        }

        $response = $this->makeRequest('POST', '/content/translate_document', $data, $filePath);

        return $this->parseStatusUrl($response);
    }

    /**
     * Downloads the translated file of a finished job and saves it to $targetPath.
     *
     * The file is fetched from the result's `file_url`, a pre-signed link valid for
     * 24 hours and refreshed on every status read. The link carries its own
     * signature, so it is requested without the SharpAPI Authorization header: a
     * pre-signed storage URL rejects a request that carries a second
     * authentication mechanism, and the API key never leaves for the file host.
     *
     * @param  SharpApiJob  $job  The job returned by fetchResults().
     * @param  string  $targetPath  Where to save the file.
     * @return string $targetPath
     *
     * @throws ApiException when the job did not succeed, the file was deleted, the download failed or the file cannot be written.
     * @throws GuzzleException when the download cannot be sent.
     *
     * @api
     */
    public function downloadTranslatedFile(SharpApiJob $job, string $targetPath): string
    {
        if ($job->status !== SharpApiJobStatusEnum::SUCCESS->value) {
            throw new ApiException("The translation job {$job->id} ended as {$job->status}, there is no file to download.");
        }

        $fileUrl = $job->result->file_url ?? null;
        if (! is_string($fileUrl) || $fileUrl === '') {
            throw new ApiException('The translated file was deleted 7 days after the job was created. Run the job again.');
        }

        $response = $this->downloadClient()->request('GET', $fileUrl, ['http_errors' => false]);
        $statusCode = $response->getStatusCode();

        if ($statusCode < 200 || $statusCode >= 300) {
            $message = "Downloading the translated file failed with HTTP {$statusCode}.";
            if ($statusCode === 403) {
                $message .= ' The link is valid for 24 hours: call fetchResults() again for a fresh one.';
            } elseif ($statusCode === 404) {
                $message .= ' The file is deleted 7 days after the job was created: run the job again.';
            }

            throw new ApiException($message, $statusCode);
        }

        if (@file_put_contents($targetPath, (string) $response->getBody()) === false) {
            throw new ApiException("Could not write the translated file to {$targetPath}.");
        }

        return $targetPath;
    }

    /**
     * The HTTP client for the file download: a plain Guzzle client with no
     * SharpAPI headers, because a pre-signed URL rejects a request that also
     * carries an Authorization header.
     */
    protected function downloadClient(): ClientInterface
    {
        return new Client;
    }

    /**
     * Turns a source => target map into the list of pairs the API expects; a
     * list of pairs is passed through.
     *
     * @param  array<int, array{source: string, target: string}>|array<string, string>  $glossary
     * @return list<array{source: string, target: string}>
     *
     * @throws InvalidArgumentException when a pair has no source or target.
     */
    private function normalizeGlossary(array $glossary): array
    {
        if (! array_is_list($glossary)) {
            $pairs = [];
            foreach ($glossary as $source => $target) {
                $pairs[] = ['source' => (string) $source, 'target' => (string) $target];
            }

            return $pairs;
        }

        return array_map(function (mixed $pair): array {
            if (! is_array($pair) || ! isset($pair['source'], $pair['target'])) {
                throw new InvalidArgumentException(
                    'Each glossary entry must be an array with "source" and "target" keys, or pass a source => target map.'
                );
            }

            return ['source' => (string) $pair['source'], 'target' => (string) $pair['target']];
        }, $glossary);
    }

    private function encodeJson(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
