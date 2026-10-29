<?php

declare(strict_types=1);

namespace CommerceAgents\Twig;

use CommerceAgents\Service\Transparency\ChatNotice;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `commerceagents_ai_notice(usageId)` : the notice of the assistant for the pages of the back office.
 */
final class ChatNoticeExtension extends AbstractExtension
{
    public function __construct(private readonly ChatNotice $notice)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('commerceagents_ai_notice', $this->notice->forUsage(...))];
    }
}
