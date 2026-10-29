<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Shopping;

use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Shopping\Gateway\SiteUrlValidatorInterface;
use CommerceAgents\Tool\Shopping\OpenPageTool;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

class FakeSiteUrlValidator implements SiteUrlValidatorInterface
{
    public function isSiteUrl(string $url): bool
    {
        return str_starts_with($url, 'https://shop.example/') || str_starts_with($url, '/');
    }
}

class OpenPageToolTest extends TestCase
{
    private function tool(): OpenPageTool
    {
        return new OpenPageTool(new FakeSiteUrlValidator());
    }

    public function testReturnsNavigationForSiteUrl(): void
    {
        $result = $this->tool()->execute(['url' => 'https://shop.example/livraison.html'], ToolTestContext::legacy());

        $this->assertSame('https://shop.example/livraison.html', $result['navigation']['url']);
        $this->assertStringContainsString('being redirected', $result['message']);
    }

    public function testRelativeUrlIsAccepted(): void
    {
        $result = $this->tool()->execute(['url' => '/checkout/cart'], ToolTestContext::legacy());

        $this->assertSame('/checkout/cart', $result['navigation']['url']);
    }

    public function testExternalUrlIsRefused(): void
    {
        $this->expectException(AiToolFailedException::class);
        $this->tool()->execute(['url' => 'https://evil.example/phishing'], ToolTestContext::legacy());
    }

    public function testSchemaRequiresUrl(): void
    {
        $this->assertSame(['url'], $this->tool()->inputSchema()['required']);
    }
}
