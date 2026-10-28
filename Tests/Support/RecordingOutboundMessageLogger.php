<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use CommerceAgents\Agent\Tool\AgentOutboundMessageLoggerInterface;
use CommerceAgents\Agent\Tool\ToolContext;

final class RecordingOutboundMessageLogger implements AgentOutboundMessageLoggerInterface
{
    /** @var list<array{channel: string, recipient: ?string, status: string, error: ?string, runId: ?int}> */
    public array $logged = [];

    public function log(ToolContext $ctx, string $channel, ?string $recipient, string $status, ?string $error = null, ?string $bodyExcerpt = null): void
    {
        $this->logged[] = ['channel' => $channel, 'recipient' => $recipient, 'status' => $status, 'error' => $error, 'runId' => $ctx->agentRunId];
    }
}
