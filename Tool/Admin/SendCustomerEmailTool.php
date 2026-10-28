<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Agent\Tool\AgentOutboundMessageLoggerInterface;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Channel\ChannelConnectorRegistry;
use CommerceAgents\Channel\ChannelException;
use CommerceAgents\Channel\ChannelMessage;
use CommerceAgents\Service\Approval\ToolApprovals;
use CommerceAgents\Tool\Admin\Gateway\CustomerAdminGatewayInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiApprovedChange;
use Thelia\Domain\Ai\Tool\AiChangeProposal;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolRisk;
use Thelia\Domain\Ai\Tool\AiWriteToolInterface;
use Thelia\Domain\Ai\Tool\AsAiTool;
use Thelia\Domain\Ai\Tool\Exception\AiStaleChangeException;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

/**
 * Sends an e-mail to a customer: the only tool of this module that reaches an actual customer of the shop rather
 * than the merchant (contrast with SendToChannelTool, whose destination is always the shop's own configured
 * channel). The model never supplies an address: only a customer_id, resolved server-side, so a hallucinated or
 * copied address can never receive mail. The mail leaves when an administrator approves it, and only if the
 * customer still has the address the proposal was made for.
 */
#[AsAiTool(
    name: 'commerceagents_send_email_to_customer',
    description: 'Proposes an e-mail to a customer, identified by customer_id only: never supply an e-mail address yourself. '
        .'Nothing is sent until an administrator approves it.',
    resource: AdminResources::CUSTOMER,
    access: AccessManager::UPDATE,
    risks: [AiToolRisk::PrivateData, AiToolRisk::ExternalCommunication],
)]
final readonly class SendCustomerEmailTool implements AiWriteToolInterface
{
    /** Excerpt length for the agent_outbound_message trail. */
    private const EXCERPT_LENGTH = 280;

    private const TARGET_PREFIX = 'customer:';

    public function __construct(
        private CustomerAdminGatewayInterface $customerAdminGateway,
        private ChannelConnectorRegistry $connectorRegistry,
        private ToolApprovals $approvals,
        private ?AgentOutboundMessageLoggerInterface $outboundMessageLogger = null,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'customer_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Customer id, e.g. from commerceagents_get_customer_profile or an order lookup'],
                'subject' => ['type' => 'string', 'maxLength' => 200, 'description' => 'E-mail subject; optional, a default is used when omitted'],
                'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 10000, 'description' => 'E-mail body, plain text'],
            ],
            'required' => ['customer_id', 'body'],
        ];
    }

    public function propose(array $arguments, AiToolContext $context): AiChangeProposal
    {
        $customerId = (int) $arguments['customer_id'];
        $body = trim((string) $arguments['body']);
        if ('' === $body) {
            throw new AiToolFailedException('body must not be empty.');
        }

        $subject = isset($arguments['subject']) ? trim((string) $arguments['subject']) : '';

        $profile = $this->customerAdminGateway->getCustomerProfile($customerId, $context->locale)
            ?? throw new AiToolFailedException(\sprintf('No customer found with id %d.', $customerId));

        $recipient = $profile['email'] ?? null;
        if (!\is_string($recipient) || '' === $recipient) {
            throw new AiToolFailedException(\sprintf('Customer %d has no e-mail address on file.', $customerId));
        }

        return new AiChangeProposal(
            self::TARGET_PREFIX.$customerId,
            \sprintf('E-mail to customer %d (%s): %s', $customerId, $recipient, '' === $subject ? 'default subject' : mb_strimwidth($subject, 0, 100, '…')),
            ['recipient' => $recipient],
            ['recipient' => $recipient, 'subject' => '' === $subject ? null : $subject, 'body' => $body],
        );
    }

    public function apply(AiApprovedChange $change): void
    {
        $customerId = (int) substr($change->target, \strlen(self::TARGET_PREFIX));
        $recipient = (string) ($change->after['recipient'] ?? '');

        $current = $this->customerAdminGateway->getCustomerProfile($customerId, 'en_US');
        if (null === $current || ($current['email'] ?? null) !== ($change->before['recipient'] ?? null) || '' === $recipient) {
            throw new AiStaleChangeException('The customer is gone or no longer has the address this e-mail was written for.');
        }

        $connector = $this->connectorRegistry->get('mail') ?? throw new AiToolFailedException('No "mail" channel connector is registered: this e-mail cannot be sent.');
        $body = (string) ($change->after['body'] ?? '');
        $subject = isset($change->after['subject']) ? (string) $change->after['subject'] : null;
        $trail = $this->trailContext($change->approvalId);

        // The e-mail is the only thing this change does: nothing is written after it that a failure could undo.
        try {
            $connector->send(new ChannelMessage($subject, $body), ['to' => $recipient]);
        } catch (ChannelException $exception) {
            $this->outboundMessageLogger?->log($trail, 'mail', $recipient, AgentOutboundMessageLoggerInterface::STATUS_FAILED, $exception->getMessage(), $this->excerpt($body));

            throw new AiToolFailedException($exception->getMessage(), 0, $exception);
        }

        $this->outboundMessageLogger?->log($trail, 'mail', $recipient, AgentOutboundMessageLoggerInterface::STATUS_SENT, null, $this->excerpt($body));
    }

    /**
     * The run the proposal came from, so the mail shows in the history of that run.
     */
    private function trailContext(int $approvalId): ToolContext
    {
        $entry = $this->approvals->entryOf($approvalId);

        return new ToolContext(isAdmin: true, agentDefinitionId: $entry?->agentDefinitionId, channel: ToolContext::CHANNEL_RUN, agentRunId: $entry?->runId);
    }

    private function excerpt(string $body): string
    {
        return mb_strlen($body) <= self::EXCERPT_LENGTH ? $body : mb_substr($body, 0, self::EXCERPT_LENGTH).'…';
    }
}
