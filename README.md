![SharpAPI GitHub cover](https://sharpapi.com/sharpapi-github-laravel-bg.jpg "SharpAPI PHP Client")

# Document Translator for PHP 8

## 🌍 Translate whole documents and keep their formatting — powered by SharpAPI AI.

Supported files - **7 file extensions**: **DOCX, XLSX, JSON, YAML, YML, PO, POT**

You get the same file back, translated: Word formatting, spreadsheet cells, JSON and YAML keys, PO msgids and placeholders such as `{name}` or `%s` stay as they were.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/sharpapi/php-document-translator.svg?style=flat-square)](https://packagist.org/packages/sharpapi/php-document-translator)
[![Total Downloads](https://img.shields.io/packagist/dt/sharpapi/php-document-translator.svg?style=flat-square)](https://packagist.org/packages/sharpapi/php-document-translator)

---

## Requirements

- PHP >= 8.1
- Guzzle 7.8.2+ or 8

---

## Installation

### Step 1. Install the package via Composer:

```bash
composer require sharpapi/php-document-translator
```

### Step 2. Visit [SharpAPI](https://sharpapi.com/) to get your API key.

---

## Laravel Integration

Building a Laravel application? Check the Laravel package version: https://github.com/sharpapi/laravel-document-translator

---

## What it does

This package uploads a document to the SharpAPI Document Translation endpoint (`POST /content/translate_document`) and returns a status URL. `fetchResults()` polls it until the job is done; `downloadTranslatedFile()` then saves the translated file.

---

## Usage

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use GuzzleHttp\Exception\GuzzleException;
use SharpAPI\Core\Enums\SharpApiJobStatusEnum;
use SharpAPI\Core\Exceptions\ApiClientException;
use SharpAPI\DocumentTranslator\DocumentTranslatorClient;

$client = new DocumentTranslatorClient(apiKey: 'your_api_key_here');

try {
    // 1. submit the translation job
    $statusUrl = $client->translateDocument(
        __DIR__ . '/contract.docx',
        'German',                                   // target language, full English name
        context: 'Service agreement for a SaaS product',
        voiceTone: 'formal',
        glossary: ['invoice' => 'Rechnung'],        // or [['source' => 'invoice', 'target' => 'Rechnung']]
        doNotTranslate: ['SharpAPI', 'A2Z WEB'],
    );

    // 2. wait for the job (blocks, up to 900 seconds by default)
    $job = $client->fetchResults($statusUrl);

    if ($job->status !== SharpApiJobStatusEnum::SUCCESS->value) {
        throw new RuntimeException("Translation job {$job->id} failed.");
    }

    // 3. save the translated file
    $client->downloadTranslatedFile($job, __DIR__ . '/contract.german.docx');

    print_r($job->getResultArray()); // file name, word counts, ...
} catch (ApiClientException $e) {
    // 402 / 422 refusals, see "Error handling" below
    echo $e->getStatusCode() . ': ' . $e->getMessage();
} catch (GuzzleException $e) {
    echo $e->getMessage();
}
```

### `translateDocument()`

```php
public function translateDocument(
    string $filePath,
    string $language,
    ?string $context = null,
    ?string $voiceTone = null,
    array $glossary = [],
    array $doNotTranslate = []
): string // status URL
```

| Parameter | Description |
|---|---|
| `$filePath` | Local, readable path. The extension decides the format, so keep it (`.docx`, `.xlsx`, `.json`, `.yaml`/`.yml`, `.po`/`.pot`). |
| `$language` | Target language as a full English name, e.g. `German`, not `de`. |
| `$context` | Optional. What the document is about, so the right terms are used. |
| `$voiceTone` | Optional. Tone of the translation, e.g. `formal`, `friendly`. |
| `$glossary` | Optional, up to 200 terms that must be translated this way. A list of `['source' => ..., 'target' => ...]` pairs or a `source => target` map. |
| `$doNotTranslate` | Optional, up to 200 terms kept exactly as written, such as brand and product names. |

Optional fields are only sent when given. `glossary` and `do_not_translate` are sent as JSON strings in the multipart form.

### `fetchResults()`

Inherited from `sharpapi/php-core`. It polls the status URL and returns a `SharpAPI\Core\DTO\SharpApiJob` once the job is `success` or `failed`. A failed job does not throw: check `$job->status`.

A 100,000-word file is translated in parallel batches and can take more than 10 minutes, so this client waits **up to 900 seconds** by default (the other SharpAPI clients wait 180). Change it if you need to:

```php
$client->setApiJobStatusPollingWait(1200);  // seconds total wait
$client->setApiJobStatusPollingInterval(10); // seconds between polls, used with:
$client->setUseCustomInterval(true);         // otherwise the API's Retry-After header wins
```

### `downloadTranslatedFile()`

```php
public function downloadTranslatedFile(SharpApiJob $job, string $targetPath): string // returns $targetPath
```

It reads `file_url` from the job result and writes the bytes to `$targetPath`. It throws `SharpAPI\Core\Exceptions\ApiException` when:

- the job did not succeed;
- `file_url` is `null`: the file was deleted 7 days after the job was created, and the job has to run again;
- the download answers with a non-2xx status (the exception code is the HTTP status; a 403 usually means the 24-hour link expired, so call `fetchResults()` again for a fresh one).

`file_url` is a pre-signed link that works without your API key. The download is sent with a plain Guzzle client, **without** the SharpAPI `Authorization` header: a pre-signed URL rejects a request that carries a second authentication mechanism. Do the same if you fetch `file_url` yourself.

---

## Supported formats and limits

| | |
|---|---|
| Formats | `docx`, `xlsx`, `json`, `yaml`/`yml`, `po`/`pot` |
| File size | up to 20 MB |
| Words | up to 100,000 words to translate |
| Glossary / do-not-translate | up to 200 entries each |

YAML files are rewritten from their data, so comments and anchors are not kept. JSON, PO, DOCX and XLSX keep everything except the translated text.

**Billing:** source words + translated words (plus the per-job minimum). If any part of the file cannot be translated after three attempts the job fails and nothing is billed.

**Retention:** uploaded and translated files are deleted **7 days after the job was created**. Download the file before then.

---

## Result fields

| Field | Description |
|---|---|
| `file_url` | Pre-signed link to the translated file, valid 24 h and refreshed on every status read. `null` once the file is deleted. |
| `file_url_expires_at` | When `file_url` stops working. |
| `file_name` | Name of the translated file. |
| `format` | `docx`, `xlsx`, `json`, `yaml` or `po`. |
| `from_language`, `to_language` | Detected source language and the target language. |
| `segments` | Number of text segments translated. |
| `source_words`, `translated_words` | Word counts (both are billed). |
| `formatting_fallbacks` | Number of DOCX paragraphs whose inline bold/italic could not be mapped back. |
| `file_deleted_at` | When the uploaded and translated files are deleted: 7 days after the job was created. |
| `content` | JSON, YAML and PO only: the translated file as text. |

Example (trimmed):

```json
{
  "file_url": "https://sharpapi.com/api/v1/content/translate_document/file/5a113c4d-...?expires=...&signature=...",
  "file_url_expires_at": "2026-12-24T10:00:00+00:00",
  "file_name": "contract.german.docx",
  "format": "docx",
  "from_language": "English",
  "to_language": "German",
  "segments": 212,
  "source_words": 1840,
  "translated_words": 1975,
  "formatting_fallbacks": 0,
  "file_deleted_at": "2026-12-30T09:58:12+00:00"
}
```

---

## Error handling

Some uploads are refused before a job is created. `sharpapi/php-core` throws them as `SharpAPI\Core\Exceptions\ApiClientException` (a subclass of Guzzle's `ClientException`, so existing `catch (ClientException $e)` blocks keep working), with the API's own message:

- **422** - unsupported or unreadable file, a file with no text to translate, or more than 100,000 words.
- **402** - `reason: insufficient_quota`: about twice the file's words exceed your remaining monthly quota. Both numbers are on the exception.

```php
use SharpAPI\Core\Exceptions\ApiClientException;

try {
    $statusUrl = $client->translateDocument($path, 'German');
} catch (ApiClientException $e) {
    if ($e->getStatusCode() === 402 && $e->getReason() === 'insufficient_quota') {
        echo "Needs about {$e->getEstimatedWords()} words, {$e->getRemainingWords()} left.";
    } elseif ($e->getStatusCode() === 422) {
        echo $e->getMessage();   // e.g. "The file contains no text to translate."
        print_r($e->getErrors()); // validation errors by field, if any
    }
}
```

Other errors:

- a 429 is retried automatically, then throws `SharpAPI\Core\Exceptions\ApiException` with code 429;
- a polling timeout throws `ApiException` ("Polling timed out ...");
- `InvalidArgumentException` when the file does not exist or a glossary entry has no `source` / `target`.

---

## Links

Learn more about the [Document Translation API](https://sharpapi.com/en/catalog/ai/content-marketing-automation/document-translator) on SharpAPI.com.

SharpAPI is a product of [A2Z WEB PTE. LTD.](https://a2zweb.co/).

---

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

---

## Credits

- [A2Z WEB LTD](https://github.com/a2zwebltd)
- [Dawid Makowski](https://github.com/makowskid)
- Boost your [PHP AI](https://sharpapi.com/) capabilities!

---

## License

[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE.md)

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.

---
## Social Media

🚀 For the latest news, tutorials, and case studies, don't forget to follow us on:
- [SharpAPI X (formerly Twitter)](https://x.com/SharpAPI)
- [SharpAPI YouTube](https://www.youtube.com/@SharpAPI)
- [SharpAPI Vimeo](https://vimeo.com/SharpAPI)
- [SharpAPI LinkedIn](https://www.linkedin.com/products/a2z-web-ltd-sharpapicom-automate-with-aipowered-api/)
- [SharpAPI Facebook](https://www.facebook.com/profile.php?id=61554115896974)
