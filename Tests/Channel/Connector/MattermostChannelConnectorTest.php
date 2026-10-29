<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Channel\Connector;

use CommerceAgents\Channel\ChannelException;
use CommerceAgents\Channel\ChannelMessage;
use CommerceAgents\Channel\Connector\MattermostChannelConnector;
use CommerceAgents\Service\Transparency\EmailFooter;
use CommerceAgents\Tests\Support\EmailFooterFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Webhook\WebhookHttpClientFactory;
use Thelia\Domain\Webhook\WebhookUrlValidator;

class MattermostChannelConnectorTest extends TestCase
{
    public function testCodeAndLabelAreDistinctFromSlack(): void
    {
        $connector = new MattermostChannelConnector(new MockHttpClient(), new WebhookUrlValidator(), new Translator(new RequestStack()), EmailFooterFactory::create());

        $this->assertSame('mattermost', $connector->getCode());
        $this->assertSame('Mattermost', $connector->getLabel());
    }

    public function testSendPostsJsonTextPayloadToTheConfiguredUrl(): void
    {
        $capturedUrl = null;
        $capturedBody = null;

        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedUrl, &$capturedBody) {
            $this->assertSame('POST', $method);
            $capturedUrl = $url;
            $capturedBody = $options['body'] ?? null;

            return new MockResponse('ok', ['http_code' => 200]);
        });

        $connector = new MattermostChannelConnector($http, new WebhookUrlValidator(), new Translator(new RequestStack()), EmailFooterFactory::create());
        $connector->send(new ChannelMessage('Rupture de stock', 'Le produit X est épuisé.'), ['url' => 'https://hooks.mattermost.example/local-fake']);

        $this->assertSame('https://hooks.mattermost.example/local-fake', $capturedUrl);
        $decoded = json_decode((string) $capturedBody, true);
        $this->assertStringContainsString('Rupture de stock', $decoded['text']);
        $this->assertStringContainsString('Le produit X est épuisé.', $decoded['text']);
    }

    public function testSendRejectsInvalidUrl(): void
    {
        $connector = new MattermostChannelConnector(new MockHttpClient(), new WebhookUrlValidator(), new Translator(new RequestStack()), EmailFooterFactory::create());

        $this->expectException(ChannelException::class);
        $connector->send(new ChannelMessage(null, 'body'), ['url' => 'not-a-url']);
    }

    public function testSendRejectsUrlBlockedBySsrfGuard(): void
    {
        $connector = new MattermostChannelConnector(new MockHttpClient(), new WebhookUrlValidator(), new Translator(new RequestStack()), EmailFooterFactory::create());

        $this->expectException(ChannelException::class);
        $connector->send(new ChannelMessage(null, 'body'), ['url' => 'https://169.254.169.254/latest/meta-data']);
    }

    public function testSendThrowsOnNonSuccessStatus(): void
    {
        $http = new MockHttpClient(static fn () => new MockResponse('nope', ['http_code' => 500]));
        $connector = new MattermostChannelConnector($http, new WebhookUrlValidator(), new Translator(new RequestStack()), EmailFooterFactory::create());

        $this->expectException(ChannelException::class);
        $connector->send(new ChannelMessage(null, 'body'), ['url' => 'https://hooks.mattermost.example/local-fake']);
    }

    public function testTestAgainstLocalFakeEndpointReportsSuccess(): void
    {
        $http = new MockHttpClient(static fn () => new MockResponse('ok', ['http_code' => 200]));
        $connector = new MattermostChannelConnector($http, new WebhookUrlValidator(), new Translator(new RequestStack()), EmailFooterFactory::create());

        $result = $connector->test(['url' => 'https://hooks.mattermost.example/local-fake']);

        $this->assertTrue($result->success);
    }

    public function testTestAgainstLocalFakeEndpointReportsFailure(): void
    {
        $http = new MockHttpClient(static fn () => new MockResponse('', ['http_code' => 404]));
        $connector = new MattermostChannelConnector($http, new WebhookUrlValidator(), new Translator(new RequestStack()), EmailFooterFactory::create());

        $result = $connector->test(['url' => 'https://hooks.mattermost.example/local-fake']);

        $this->assertFalse($result->success);
        $this->assertStringContainsString('404', $result->message);
    }

    public function testConnectorWithTheClientOfTheCoreNeverReachesAPrivateAddressEvenIfTheValidatorLetsItThrough(): void
    {
        // The validator is a first filter on the written address; the client of
        // the core is the one that refuses a private target on every connection
        // (a name that resolves to a private address after the check).
        $client = WebhookHttpClientFactory::create();
        $this->assertInstanceOf(NoPrivateNetworkHttpClient::class, $client);

        $this->expectException(\Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface::class);
        $client->request('POST', 'https://10.0.0.5/hook')->getStatusCode();
    }

    public function testSendRefusesAPrivateAddressBeforeAnyRequest(): void
    {
        $calls = 0;
        $http = new MockHttpClient(static function () use (&$calls) {
            ++$calls;

            return new MockResponse('ok');
        });
        $connector = new MattermostChannelConnector($http, new WebhookUrlValidator(), new Translator(new RequestStack()), EmailFooterFactory::create());

        try {
            $connector->send(new ChannelMessage(null, 'body'), ['url' => 'https://192.168.1.10/hook']);
            $this->fail('A private address must be refused.');
        } catch (ChannelException) {
            $this->assertSame(0, $calls);
        }
    }

    public function testTransportFailureMessageNeverCarriesTheTransportDetail(): void
    {
        $http = new MockHttpClient(static fn () => throw new \Symfony\Component\HttpClient\Exception\TransportException('connect to 10.1.2.3:443 refused'));
        $connector = new MattermostChannelConnector($http, new WebhookUrlValidator(), new Translator(new RequestStack()), EmailFooterFactory::create());

        try {
            $connector->send(new ChannelMessage(null, 'body'), ['url' => 'https://hooks.mattermost.example/x']);
            $this->fail('A transport failure must raise.');
        } catch (ChannelException $exception) {
            $this->assertStringNotContainsString('10.1.2.3', $exception->getMessage());
        }
    }

    public function testTheMessageEndsWithTheLineSayingAnAiWroteIt(): void
    {
        $body = null;
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body) {
            $body = $options['body'] ?? null;

            return new MockResponse('ok', ['http_code' => 200]);
        });
        $connector = new MattermostChannelConnector($http, new WebhookUrlValidator(), new Translator(new RequestStack()), EmailFooterFactory::create());

        $connector->send(new ChannelMessage('Low stock', 'Restock the mugs.'), ['url' => 'https://hooks.mattermost.example/local-fake']);

        $text = json_decode((string) $body, true)['text'];
        $this->assertStringStartsWith("**Low stock**\n\nRestock the mugs.", $text, 'a blank line, not the characters backslash and n, parts the subject from the body');
        $this->assertStringEndsWith(EmailFooter::LINE, $text);
    }
}
