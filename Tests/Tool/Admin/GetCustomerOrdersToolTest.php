<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Admin\Gateway\CustomerOrdersGatewayInterface;
use CommerceAgents\Tool\Admin\GetCustomerOrdersTool;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

class FakeCustomerOrdersGateway implements CustomerOrdersGatewayInterface
{
    /** @var array<string, mixed> */
    public array $lastCall = [];

    /**
     * @param list<array{ref: string, date: ?string, status: string, statusCode: string, totalAmount: float, currency: string, adminUrl: string}> $orders
     */
    public function __construct(private readonly array $orders = [])
    {
    }

    public function getOrdersForCustomer(int $customerId, int $limit, ToolContext $ctx): array
    {
        $this->lastCall = ['customerId' => $customerId, 'limit' => $limit];

        return $this->orders;
    }
}

class GetCustomerOrdersToolTest extends TestCase
{
    private function adminContext(): AiToolContext
    {
        return ToolTestContext::legacy(isAdmin: true, adminId: 1);
    }

    public function testLimitDefaultsAndBounds(): void
    {
        $gateway = new FakeCustomerOrdersGateway();
        $tool = new GetCustomerOrdersTool($gateway);

        $tool->execute(['customer_id' => 42], $this->adminContext());
        $this->assertSame(['customerId' => 42, 'limit' => 10], $gateway->lastCall);

        $tool->execute(['customer_id' => 42, 'limit' => 1000], $this->adminContext());
        $this->assertSame(50, $gateway->lastCall['limit']);

        $tool->execute(['customer_id' => 42, 'limit' => 0], $this->adminContext());
        $this->assertSame(1, $gateway->lastCall['limit']);
    }

    public function testInvalidCustomerIdReturnsError(): void
    {
        $this->expectException(AiToolFailedException::class);
        (new GetCustomerOrdersTool(new FakeCustomerOrdersGateway()))->execute(['customer_id' => -1], $this->adminContext());
    }

    public function testDelegatesToGateway(): void
    {
        $gateway = new FakeCustomerOrdersGateway([['ref' => 'ORD-1', 'date' => '2026-01-01', 'status' => 'Paid', 'statusCode' => 'paid', 'totalAmount' => 42.0, 'currency' => 'EUR', 'adminUrl' => 'https://shop/admin/order/1']]);
        $tool = new GetCustomerOrdersTool($gateway);

        $result = $tool->execute(['customer_id' => 42], $this->adminContext());

        $this->assertSame('ORD-1', $result['orders'][0]['ref']);
    }
}
