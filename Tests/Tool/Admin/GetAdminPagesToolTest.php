<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Admin;

use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Admin\Gateway\AdminPagesGatewayInterface;
use CommerceAgents\Tool\Admin\GetAdminPagesTool;
use PHPUnit\Framework\TestCase;

class FakeAdminPagesGateway implements AdminPagesGatewayInterface
{
    /** @var array<string, mixed> */
    public array $lastCall = [];

    /**
     * @param list<array{title: string, url: string, key: string}> $pages
     */
    public function __construct(private readonly array $pages = [])
    {
    }

    public function getPages(?string $query, string $locale): array
    {
        $this->lastCall = ['query' => $query, 'locale' => $locale];

        return $this->pages;
    }
}

class GetAdminPagesToolTest extends TestCase
{
    public function testDelegatesWithContextLocaleAndOptionalQuery(): void
    {
        $gateway = new FakeAdminPagesGateway([['title' => 'Commandes', 'url' => 'https://shop/admin/orders', 'key' => 'orders']]);
        $tool = new GetAdminPagesTool($gateway);

        $result = $tool->execute(['query' => 'commandes'], ToolTestContext::legacy(isAdmin: true, adminId: 1, locale: 'fr_FR'));

        $this->assertSame(['query' => 'commandes', 'locale' => 'fr_FR'], $gateway->lastCall);
        $this->assertSame(1, $result['count']);
        $this->assertSame('orders', $result['pages'][0]['key']);

        $tool->execute([], ToolTestContext::legacy(isAdmin: true, adminId: 1));
        $this->assertNull($this->lastQueryOf($gateway));
    }

    private function lastQueryOf(object $gateway): ?string
    {
        return $gateway->lastCall['query'];
    }
}
