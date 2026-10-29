<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Channel\Connector;

use CommerceAgents\Channel\ChannelConnectorRegistry;
use CommerceAgents\Channel\Connector\AbstractWebhookChannelConnector;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Thelia\Test\IntegrationTestCase;

/**
 * The webhook connectors dial out through the HTTP client of the core, which
 * checks the address on every connection (no DNS rebinding window).
 */
final class WebhookConnectorWiringTest extends IntegrationTestCase
{
    /** @return iterable<string, array{string}> */
    public static function connectorCodes(): iterable
    {
        yield 'slack' => ['slack'];
        yield 'mattermost' => ['mattermost'];
    }

    #[DataProvider('connectorCodes')]
    public function testTheConnectorUsesTheAntiSsrfClientOfTheCore(string $code): void
    {
        $connector = static::getContainer()->get(ChannelConnectorRegistry::class)->get($code);
        $this->assertNotNull($connector);

        $client = (new \ReflectionProperty(AbstractWebhookChannelConnector::class, 'httpClient'))->getValue($connector);

        $this->assertInstanceOf(NoPrivateNetworkHttpClient::class, $client);
    }
}
