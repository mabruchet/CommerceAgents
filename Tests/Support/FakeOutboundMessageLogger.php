<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use CommerceAgents\Agent\Tool\AgentOutboundMessageLoggerInterface;
use CommerceAgents\Agent\Tool\ToolContext;

final class FakeOutboundMessageLogger implements AgentOutboundMessageLoggerInterface
{
    /** @var list<array{ctx: ToolContext, channel: string, recipient: ?string, status: string, error: ?string, bodyExcerpt: ?string}> */
    public array $logged = [];

    public function log(ToolContext $ctx, string $channel, ?string $recipient, string $status, ?string $error = null, ?string $bodyExcerpt = null): void
    {
        $this->logged[] = ['ctx' => $ctx, 'channel' => $channel, 'recipient' => $recipient, 'status' => $status, 'error' => $error, 'bodyExcerpt' => $bodyExcerpt];
    }
}
