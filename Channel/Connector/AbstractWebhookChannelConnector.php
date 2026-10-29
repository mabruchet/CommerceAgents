<?php

declare(strict_types=1);

namespace CommerceAgents\Channel\Connector;

use CommerceAgents\Channel\ChannelConnectorInterface;
use CommerceAgents\Channel\ChannelException;
use CommerceAgents\Channel\ChannelMessage;
use CommerceAgents\Channel\ConnectorTestResult;
use CommerceAgents\CommerceAgents;
use CommerceAgents\Service\Transparency\EmailFooter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Webhook\Exception\InvalidWebhookUrlException;
use Thelia\Domain\Webhook\WebhookUrlValidator;

/**
 * Incoming-webhook send/test logic shared by every provider that accepts a
 * `{"text": "..."}` JSON body on an incoming webhook URL (Mattermost, Slack —
 * splits what used to be one generic 'webhook' connector into two
 * named, registry-visible connectors so the BO screen doesn't force merchants
 * to know they share a wire format; only getCode()/getLabel() differ).
 */
abstract readonly class AbstractWebhookChannelConnector implements ChannelConnectorInterface
{
    protected const TIMEOUT_SECONDS = 10;

    public function __construct(
        #[Autowire(service: 'thelia.webhook.http_client')]
        private HttpClientInterface $httpClient,
        private WebhookUrlValidator $urlValidator,
        private Translator $translator,
        private EmailFooter $aiNotice,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettingsSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'url' => [
                    'type' => 'string',
                    'format' => 'uri',
                    'description' => $this->translator->trans(
                        'Incoming webhook URL %label%',
                        ['%label%' => $this->getLabel()],
                        CommerceAgents::DOMAIN_NAME,
                    ),
                ],
            ],
            'required' => ['url'],
        ];
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function test(array $settings): ConnectorTestResult
    {
        try {
            $this->send(new ChannelMessage(null, 'Test de connexion CommerceAgents ✅'), $settings);
        } catch (ChannelException $exception) {
            return ConnectorTestResult::failure($exception->getMessage());
        }

        return ConnectorTestResult::success('Webhook de test envoyé avec succès');
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function send(ChannelMessage $message, array $settings): void
    {
        $url = trim((string) ($settings['url'] ?? ''));
        if ($url === '' || filter_var($url, \FILTER_VALIDATE_URL) === false) {
            throw new ChannelException('Le paramètre "url" doit être une URL valide');
        }
        // A webhook URL is an SSRF vector (internal services, cloud metadata
        // endpoint): the validator of the core refuses an address that is not
        // public as written, and the HTTP client of the core refuses, on every
        // connection, an address that resolves to a private network (DNS
        // rebinding included).
        try {
            $this->urlValidator->validate($url);
        } catch (InvalidWebhookUrlException) {
            throw new ChannelException('Le paramètre "url" doit être une URL HTTPS publique (pas d\'adresse privée/locale)');
        }

        $text = $message->subject !== null
            ? \sprintf("**%s**\n\n%s", $message->subject, $message->body)
            : $message->body;
        // The person who reads the channel is told an AI wrote the message, whatever the message says.
        $text = $this->aiNotice->appendToText($text);

        try {
            $response = $this->httpClient->request('POST', $url, [
                'json' => ['text' => $text],
                'timeout' => self::TIMEOUT_SECONDS,
            ]);
            $status = $response->getStatusCode();
        } catch (HttpClientExceptionInterface $exception) {
            throw new ChannelException('Envoi webhook impossible : le serveur distant est injoignable ou a refusé la connexion', previous: $exception);
        }

        if ($status < 200 || $status >= 300) {
            throw new ChannelException(\sprintf('Le webhook a répondu avec le statut HTTP %d', $status));
        }
    }
}
