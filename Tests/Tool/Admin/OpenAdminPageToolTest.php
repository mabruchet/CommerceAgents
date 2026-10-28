<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Admin;

use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Admin\OpenAdminPageTool;
use CommerceAgents\Tool\Shopping\Gateway\SiteUrlValidatorInterface;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

class FakeAdminSiteUrlValidator implements SiteUrlValidatorInterface
{
    public function isSiteUrl(string $url): bool
    {
        return str_starts_with($url, 'https://shop.example/') || str_starts_with($url, '/');
    }
}

class OpenAdminPageToolTest extends TestCase
{
    private function tool(): OpenAdminPageTool
    {
        return new OpenAdminPageTool(new FakeAdminSiteUrlValidator());
    }

    private function admin(): AiToolContext
    {
        return ToolTestContext::legacy(isAdmin: true, adminId: 1);
    }

    public function testReturnsNavigationForAdminUrl(): void
    {
        $result = $this->tool()->execute(['url' => 'https://shop.example/admin/orders'], $this->admin());

        $this->assertSame('https://shop.example/admin/orders', $result['navigation']['url']);
        $this->assertStringContainsString('being redirected', $result['message']);
    }

    public function testRelativeAdminPathIsAccepted(): void
    {
        $result = $this->tool()->execute(['url' => '/admin/customers'], $this->admin());

        $this->assertSame('/admin/customers', $result['navigation']['url']);
    }

    public function testFrontUrlOfTheSameSiteIsRefused(): void
    {
        $this->expectException(AiToolFailedException::class);
        $this->tool()->execute(['url' => 'https://shop.example/horatio.html'], $this->admin());
    }

    public function testExternalUrlIsRefused(): void
    {
        $this->expectException(AiToolFailedException::class);
        $this->tool()->execute(['url' => 'https://evil.example/admin/orders'], $this->admin());
    }

    public function testAdminPrefixMustBeAWholeSegment(): void
    {
        $this->expectException(AiToolFailedException::class);
        $this->tool()->execute(['url' => '/administrator-tools'], $this->admin());
    }
}
