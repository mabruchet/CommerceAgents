<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Channel\Connector;

use CommerceAgents\Channel\ChannelMessage;
use CommerceAgents\Channel\Connector\SlackChannelConnector;
use CommerceAgents\Service\Transparency\EmailFooter;
use CommerceAgents\Tests\Support\EmailFooterFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Webhook\WebhookUrlValidator;

class SlackChannelConnectorTest extends TestCase
{
    public function testCodeAndLabelAreDistinctFromMattermost(): void
    {
        $connector = new SlackChannelConnector(new MockHttpClient(), new WebhookUrlValidator(), new Translator(new RequestStack()), EmailFooterFactory::create());

        $this->assertSame('slack', $connector->getCode());
        $this->assertSame('Slack', $connector->getLabel());
    }

    public function testSendWithoutSubjectSendsBodyOnly(): void
    {
        $http = new MockHttpClient(static fn () => new MockResponse('ok', ['http_code' => 200]));
        $connector = new SlackChannelConnector($http, new WebhookUrlValidator(), new Translator(new RequestStack()), EmailFooterFactory::create());

        $connector->send(new ChannelMessage(null, 'Ping'), ['url' => 'https://hooks.slack.example/local-fake']);

        $this->addToAssertionCount(1); // no exception thrown
    }

    public function testTestAgainstLocalFakeEndpointReportsSuccess(): void
    {
        $http = new MockHttpClient(static fn () => new MockResponse('ok', ['http_code' => 200]));
        $connector = new SlackChannelConnector($http, new WebhookUrlValidator(), new Translator(new RequestStack()), EmailFooterFactory::create());

        $result = $connector->test(['url' => 'https://hooks.slack.example/local-fake']);

        $this->assertTrue($result->success);
    }

    public function testGetSettingsSchemaMentionsSlackInDescription(): void
    {
        $connector = new SlackChannelConnector(new MockHttpClient(), new WebhookUrlValidator(), new Translator(new RequestStack()), EmailFooterFactory::create());

        $schema = $connector->getSettingsSchema();

        $this->assertSame(['url'], $schema['required']);
        $this->assertStringContainsString('Slack', $schema['properties']['url']['description']);
    }

    public function testTheMessageEndsWithTheLineSayingAnAiWroteIt(): void
    {
        $body = null;
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body) {
            $body = $options['body'] ?? null;

            return new MockResponse('ok', ['http_code' => 200]);
        });
        $connector = new SlackChannelConnector($http, new WebhookUrlValidator(), new Translator(new RequestStack()), EmailFooterFactory::create());

        $connector->send(new ChannelMessage('Low stock', 'Restock the mugs.'), ['url' => 'https://hooks.slack.example/local-fake']);

        $text = json_decode((string) $body, true)['text'];
        $this->assertStringContainsString('Restock the mugs.', $text);
        $this->assertStringEndsWith(EmailFooter::LINE, $text);
    }
}
