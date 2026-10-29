<?php

declare(strict_types=1);

namespace CommerceAgents\Channel;

/**
 * A channel a configurable agent can send messages through. Implementations
 * are auto-tagged 'commerce_agents.channel_connector' (see
 * CommerceAgents::configureServices()) and picked up by
 * ChannelConnectorRegistry without any further wiring — a third-party module
 * only has to implement this interface.
 */
interface ChannelConnectorInterface
{
    /**
     * Stable identifier stored in agent_channel.connector_code, e.g. 'mail', 'mattermost', 'slack'.
     */
    public function getCode(): string;

    /**
     * Human-readable label for the BO configuration screen.
     */
    public function getLabel(): string;

    /**
     * JSON Schema describing the connector's settings, used to render and
     * validate the BO configuration form (issue E).
     *
     * @return array<string, mixed>
     */
    public function getSettingsSchema(): array;

    /**
     * Sends a short probe message with the given settings and reports whether
     * it went through, without throwing.
     *
     * @param array<string, mixed> $settings
     */
    public function test(array $settings): ConnectorTestResult;

    /**
     * @param array<string, mixed> $settings
     *
     * @throws ChannelException when the message could not be delivered
     */
    public function send(ChannelMessage $message, array $settings): void;
}
