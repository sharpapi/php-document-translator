<?php

declare(strict_types=1);

namespace SharpAPI\DocumentTranslator\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use ReflectionClass;
use SharpAPI\Core\Client\SharpApiClient;
use SharpAPI\DocumentTranslator\DocumentTranslatorClient;

/**
 * Injects mock Guzzle clients: one for the SharpAPI calls, one for the file download.
 */
class TestableDocumentTranslatorClient extends DocumentTranslatorClient
{
    public function __construct(Client $apiClient, private ?Client $downloadClient = null)
    {
        parent::__construct('test-api-key');

        // Replace core's private Guzzle client via reflection (accessible without setAccessible() since PHP 8.1).
        $prop = (new ReflectionClass(SharpApiClient::class))->getProperty('client');
        $prop->setValue($this, $apiClient);
    }

    protected function downloadClient(): ClientInterface
    {
        return $this->downloadClient ?? parent::downloadClient();
    }
}
