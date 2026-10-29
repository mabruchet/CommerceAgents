<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Shopping;

use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Shopping\Gateway\PolicyGatewayInterface;
use CommerceAgents\Tool\Shopping\GetPoliciesTool;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

class FakePolicyGateway implements PolicyGatewayInterface
{
    public ?string $lastLocale = null;

    /**
     * @param list<array{title: string, text: string}> $policies
     */
    public function __construct(private readonly array $policies = [])
    {
    }

    public function getPolicies(string $locale): array
    {
        $this->lastLocale = $locale;

        return $this->policies;
    }
}

class GetPoliciesToolTest extends TestCase
{
    public function testDelegatesWithContextLocale(): void
    {
        $gateway = new FakePolicyGateway([['title' => 'CGV', 'text' => 'Conditions...']]);
        $tool = new GetPoliciesTool($gateway);

        $result = $tool->execute([], ToolTestContext::legacy(locale: 'en_US'));

        $this->assertSame('en_US', $gateway->lastLocale);
        $this->assertSame('CGV', $result['policies'][0]['title']);
    }

    public function testEmptyConfigurationReturnsError(): void
    {
        $this->expectException(AiToolFailedException::class);
        (new GetPoliciesTool(new FakePolicyGateway()))->execute([], ToolTestContext::legacy());
    }
}
