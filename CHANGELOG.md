# Changelog

All notable changes to `sharpapi/php-document-translator` will be documented in this file.

## 1.0.0 - 2026-12-23
- Initial release: Pure PHP client for SharpAPI Document Translation (`POST /content/translate_document`).
- `DocumentTranslatorClient::translateDocument()` uploads a DOCX, XLSX, JSON, YAML or PO file with an optional context, voice tone, glossary (pairs or a `source => target` map) and do-not-translate list.
- `downloadTranslatedFile()` saves the translated file from the job's pre-signed `file_url`, without the SharpAPI `Authorization` header, and explains when the file was already deleted (7 days after the job was created).
- `fetchResults()` waits up to 900 seconds by default.
- Requires `sharpapi/php-core` ^1.5.0: 402 and 422 refusals throw `SharpAPI\Core\Exceptions\ApiClientException` with the API message and, for 402, the word counts. Supports Guzzle 7.8.2+ and 8.
