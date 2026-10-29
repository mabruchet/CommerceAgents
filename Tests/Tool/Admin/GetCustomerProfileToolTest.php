<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Admin;

use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Admin\Gateway\CustomerAdminGatewayInterface;
use CommerceAgents\Tool\Admin\GetCustomerProfileTool;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

class FakeCustomerAdminGateway implements CustomerAdminGatewayInterface
{
    /** @var array<string, mixed> */
    public array $lastCall = [];

    /**
     * @param array{customerId: int, reference: string, firstName: string, lastName: string, email: string, createdAt: ?string, defaultAddress: array{address: string, zipcode: string, city: string, country: ?string}|null, adminUrl: string}|null $profile
     */
    public function __construct(private readonly ?array $profile = null)
    {
    }

    public function getCustomerProfile(int $customerId, string $locale): ?array
    {
        $this->lastCall = ['customerId' => $customerId, 'locale' => $locale];

        return $this->profile;
    }
}

class GetCustomerProfileToolTest extends TestCase
{
    private function adminContext(): AiToolContext
    {
        return ToolTestContext::legacy(isAdmin: true, adminId: 1, locale: 'fr_FR');
    }

    public function testDelegatesToGatewayWithArgumentCustomerId(): void
    {
        $gateway = new FakeCustomerAdminGateway(['customerId' => 42, 'reference' => 'CUS1', 'firstName' => 'Jean', 'lastName' => 'Dupont', 'email' => 'jean@example.com', 'createdAt' => null, 'defaultAddress' => null, 'adminUrl' => 'https://shop/admin/customer/42']);
        $tool = new GetCustomerProfileTool($gateway);

        $result = $tool->execute(['customer_id' => 42], $this->adminContext());

        $this->assertSame(['customerId' => 42, 'locale' => 'fr_FR'], $gateway->lastCall);
        $this->assertSame('Jean', $result['profile']['firstName']);
    }

    public function testInvalidCustomerIdReturnsError(): void
    {
        $this->expectException(AiToolFailedException::class);
        (new GetCustomerProfileTool(new FakeCustomerAdminGateway()))->execute(['customer_id' => 0], $this->adminContext());
    }

    public function testUnknownCustomerReturnsError(): void
    {
        $this->expectException(AiToolFailedException::class);
        (new GetCustomerProfileTool(new FakeCustomerAdminGateway(null)))->execute(['customer_id' => 999], $this->adminContext());
    }
}
