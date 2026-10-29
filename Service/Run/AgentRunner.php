<?php

declare(strict_types=1);

namespace CommerceAgents\Service\Run;

use CommerceAgents\Agent\AgentEvent;
use CommerceAgents\Agent\AgentRuntime;
use CommerceAgents\Agent\Ai\AiFailure;
use CommerceAgents\Agent\History\LlmMessage;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Model\AgentDefinition;
use CommerceAgents\Model\AgentRun;
use CommerceAgents\Service\AgentMemoryManager;
use CommerceAgents\Service\ConversationService;
use CommerceAgents\Service\Locale\AssistantLocaleResolver;
use CommerceAgents\Service\SystemPromptFactory;
use Psr\Log\LoggerInterface;
use Thelia\Domain\Ai\AiActor;

/**
 * Executes one queued agent_run: budget gates, a dedicated conversation, the
 * capability-scoped tool loop, then the persisted outcome. The model is reached through the AI gateway of the core, under the
 * `commerceagents.agent_run` usage: the gateway enforces the budget and the
 * rate, and a scripted gateway runs the whole path in tests.
 */
final readonly class AgentRunner
{
    /** Consecutive failures after which the agent is auto-paused (plan §3.3). */
    public const CIRCUIT_BREAKER_THRESHOLD = 3;

    private const SUMMARY_MAX_LENGTH = 2000;

    public function __construct(
        private AgentRuntime $runtime,
        private ConversationService $conversationService,
        private SystemPromptFactory $systemPromptFactory,
        private AgentMemoryManager $memoryManager,
        private LoggerInterface $logger,
        private AssistantLocaleResolver $localeResolver,
    ) {
    }

    /**
     * A run acts for the administrator who started it by hand, else for the one the agent acts for (the last to
     * save it): the registry of the core offers it the tools that administrator holds the right to, read at each
     * call. An agent without such an administrator (an old one, or his account was deleted) acts as the system,
     * which is offered no tool of the registry.
     *
     * @param array<string, mixed> $context
     */
    private function actorOf(array $context, AgentDefinition $definition): AiActor
    {
        $adminId = isset($context['admin_id']) ? (int) $context['admin_id'] : $definition->getActingAdminId();

        return null !== $adminId ? AiActor::admin($adminId) : AiActor::system('commerceagents:run');
    }

    public function executeRun(AgentRun $run, \DateTimeImmutable $now = new \DateTimeImmutable()): AgentRun
    {
        if ($run->getStatus() !== AgentRunQueue::STATUS_QUEUED) {
            return $run;
        }

        $definition = $run->getAgentDefinition();

        if (!$definition->getEnabled()) {
            return $this->finish($run, AgentRunQueue::STATUS_FAILED, error: 'Agent definition is disabled');
        }

        // The budgets are the gateway's: it refuses the call before any model is reached.
        $context = $this->decodeContext($run);
        $locale = $this->localeResolver->forAgentRun();

        $conversation = $this->conversationService->getOrCreate(
            'agent',
            'agent_run:'.$run->getId(),
            null,
            $locale,
            isset($context['admin_id']) ? (int) $context['admin_id'] : null,
        );

        $run
            ->setStatus(AgentRunQueue::STATUS_RUNNING)
            ->setConversationId($conversation->getId())
            ->setStartedAt(\DateTime::createFromImmutable($now));
        $run->save();

        $toolContext = new ToolContext(
            isAdmin: true,
            adminId: isset($context['admin_id']) ? (int) $context['admin_id'] : null,
            conversationId: $conversation->getId(),
            sessionId: 'agent_run:'.$run->getId(),
            locale: $locale,
            agentDefinitionId: $definition->getId(),
            capabilities: $this->capabilityCodes($definition),
            channel: ToolContext::CHANNEL_RUN,
            agentRunId: $run->getId(),
        );

        $instruction = $this->instruction($context);
        $this->conversationService->appendMessage($conversation->getId(), 'user', $instruction);

        $summary = '';
        $error = null;
        $refused = false;

        try {
            $assistantText = '';
            $toolWarnings = [];
            $failedTools = [];

            $systemPrompt = $this->systemPromptFactory->agent(
                $definition->getTitle(),
                (string) $definition->getRolePrompt(),
                $locale,
                $this->memoryManager->activeContents($definition->getId()),
            );

            foreach ($this->runtime->runTurn(
                [LlmMessage::user($instruction)],
                $systemPrompt,
                $toolContext,
                AgentRuntime::RUN_USAGE,
                'commerceagents.run.'.$run->getId(),
                $this->actorOf($context, $definition),
                max(1, $definition->getMaxIterations()),
            ) as $event) {
                switch ($event->type) {
                    case AgentEvent::TEXT_DELTA:
                        $assistantText .= $event->payload['text'];
                        break;

                    case AgentEvent::TOOL_CALL:
                        $this->conversationService->appendMessage(
                            $conversation->getId(),
                            'assistant',
                            $assistantText,
                            [['id' => $event->payload['id'], 'name' => $event->payload['name'], 'arguments' => $event->payload['arguments']]],
                        );
                        $assistantText = '';
                        break;

                    case AgentEvent::TOOL_RESULT:
                        $this->conversationService->appendMessage(
                            $conversation->getId(),
                            'tool',
                            json_encode($event->payload['result'], \JSON_THROW_ON_ERROR),
                            ['tool_call_id' => $event->payload['id']],
                        );
                        // A ToolException (unknown tool, denied capability, gateway failure) is
                        // recovered by AgentRuntime as an ordinary tool_result so the LLM can react
                        // to it, but that means it never reaches AgentEvent::ERROR below and the run
                        // still finishes STATUS_DONE: collect it so it surfaces on the run
                        // itself instead of staying buried in agent_action_log. Only the tool name goes on
                        // the run: the error text answers the arguments the model sent, and is shown from the
                        // action log only to an administrator who holds the right of the tool.
                        if (isset($event->payload['result']['error'])) {
                            $toolWarnings[] = \sprintf('%s: %s', $event->payload['name'], (string) $event->payload['result']['error']);
                            $failedTools[$event->payload['name']] = true;
                        }
                        break;

                    case AgentEvent::ERROR:
                        $error = (string) $event->payload['message'];
                        // A switched-off usage, a spent budget or a rate limit is
                        // a decision of the shop, not a failure of the agent.
                        $refused = \in_array($event->payload['reason'] ?? null, [AiFailure::REASON_UNAVAILABLE, AiFailure::REASON_RATE_LIMIT], true);
                        break;
                }
            }

            if ($assistantText !== '') {
                $this->conversationService->appendMessage($conversation->getId(), 'assistant', $assistantText);
                $summary = $assistantText;
            }
        } catch (\Throwable $exception) {
            $error = 'The run stopped on an unexpected error, see the logs.';
            $this->logger->error('[commerce-agents] run crashed: '.$exception->getMessage(), [
                'run_id' => $run->getId(),
                'agent' => $definition->getCode(),
                'exception' => $exception::class,
                'trace' => $exception->getTraceAsString(),
            ]);
        }

        if ($error !== null && $refused) {
            return $this->finish($run, AgentRunQueue::STATUS_SKIPPED_BUDGET, summary: $summary, error: $error);
        }

        if ($error !== null) {
            $this->registerFailure($definition);

            return $this->finish($run, AgentRunQueue::STATUS_FAILED, summary: $summary, error: $error);
        }

        $definition->setConsecutiveFailures(0);
        $definition->save();

        if ($toolWarnings !== []) {
            $this->logger->warning('[commerce-agents] run finished successfully but recovered from tool call failures', [
                'run_id' => $run->getId(),
                'agent' => $definition->getCode(),
                'tool_warnings' => $toolWarnings,
            ]);
        }

        $warning = $toolWarnings !== []
            ? \sprintf('Tool call(s) failed during this run; the agent recovered and still completed its mission: %s. The action log of the run holds the detail for the administrators who hold the right of the tool.', implode(', ', array_keys($failedTools)))
            : null;

        return $this->finish($run, AgentRunQueue::STATUS_DONE, summary: $summary, error: $warning);
    }

    /**
     * @return list<string>
     */
    private function capabilityCodes(AgentDefinition $definition): array
    {
        $codes = [];
        foreach ($definition->getAgentCapabilities() as $capability) {
            $codes[] = $capability->getCapability();
        }

        return $codes;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function instruction(array $context): string
    {
        $instruction = isset($context['instruction']) && trim((string) $context['instruction']) !== ''
            ? trim((string) $context['instruction'])
            : 'Carry out your mission now.';

        $payload = array_diff_key($context, array_flip(['instruction', 'admin_id']));
        if ($payload !== []) {
            $instruction .= "\n\nTrigger context:\n".json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT);
        }

        return $instruction;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeContext(AgentRun $run): array
    {
        $decoded = json_decode((string) $run->getContext(), true);

        return \is_array($decoded) ? $decoded : [];
    }

    private function registerFailure(AgentDefinition $definition): void
    {
        $failures = $definition->getConsecutiveFailures() + 1;
        $definition->setConsecutiveFailures($failures);

        if ($failures >= self::CIRCUIT_BREAKER_THRESHOLD && $definition->getEnabled()) {
            $definition->setEnabled(0);
            $this->logger->warning('[commerce-agents] agent auto-paused after consecutive failures', [
                'agent' => $definition->getCode(),
                'failures' => $failures,
            ]);
        }

        $definition->save();
    }

    private function finish(AgentRun $run, string $status, string $summary = '', ?string $error = null): AgentRun
    {
        $run
            ->setStatus($status)
            ->setSummary($summary !== '' ? mb_substr($summary, 0, self::SUMMARY_MAX_LENGTH) : null)
            ->setError($error)
            ->setFinishedAt(new \DateTime());
        $run->save();

        return $run;
    }
}
