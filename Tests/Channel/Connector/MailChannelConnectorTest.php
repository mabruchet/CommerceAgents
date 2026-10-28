<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Channel\Connector;

use CommerceAgents\Channel\ChannelMessage;
use CommerceAgents\Channel\Connector\MailChannelConnector;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\Translation\Translator;
use Thelia\Model\ConfigQuery;
use Thelia\Test\IntegrationTestCase;

class FakeMailer implements MailerInterface
{
    /** @var list<RawMessage> */
    public array $sent = [];

    public ?\Throwable $throwOnSend = null;

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        if ($this->throwOnSend !== null) {
            throw $this->throwOnSend;
        }
        $this->sent[] = $message;
    }
}

/**
 * The connector reads the e-mail of the store: the test sets it itself and puts it back. Left to the state of the
 * database, it passed or failed with the tests that ran before (a booted Propel connection, an empty store e-mail).
 */
class MailChannelConnectorTest extends IntegrationTestCase
{
    private ?string $originalStoreEmail = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalStoreEmail = ConfigQuery::read('store_email');
        ConfigQuery::write('store_email', 'shop@example.com');
    }

    protected function tearDown(): void
    {
        ConfigQuery::write('store_email', $this->originalStoreEmail ?? '');

        parent::tearDown();
    }

    public function testSendBuildsEmailWithSubjectAndBody(): void
    {
        $mailer = new FakeMailer();
        $connector = new MailChannelConnector($mailer, new Translator(new RequestStack()));

        $connector->send(new ChannelMessage('Alerte stock', 'Le produit X est en rupture.'), ['to' => 'merchant@example.com']);

        $this->assertCount(1, $mailer->sent);
        /** @var Email $email */
        $email = $mailer->sent[0];
        $this->assertSame('Alerte stock', $email->getSubject());
        $this->assertSame('Le produit X est en rupture.', $email->getTextBody());
        $this->assertSame('merchant@example.com', $email->getTo()[0]->getAddress());
    }

    public function testSendRejectsInvalidRecipient(): void
    {
        $connector = new MailChannelConnector(new FakeMailer(), new Translator(new RequestStack()));

        $this->expectException(\CommerceAgents\Channel\ChannelException::class);
        $connector->send(new ChannelMessage(null, 'body'), ['to' => 'not-an-email']);
    }

    public function testTestSucceedsWhenMailerAccepts(): void
    {
        $connector = new MailChannelConnector(new FakeMailer(), new Translator(new RequestStack()));

        $result = $connector->test(['to' => 'merchant@example.com']);

        $this->assertTrue($result->success);
    }

    public function testTestFailsWhenTransportThrows(): void
    {
        $mailer = new FakeMailer();
        $mailer->throwOnSend = new TransportException('Connection refused');
        $connector = new MailChannelConnector($mailer, new Translator(new RequestStack()));

        $result = $connector->test(['to' => 'merchant@example.com']);

        $this->assertFalse($result->success);
        $this->assertStringContainsString('Connection refused', $result->message);
    }
}
