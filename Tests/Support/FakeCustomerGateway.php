<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use CommerceAgents\Tool\Shopping\Gateway\CustomerGatewayInterface;

class FakeCustomerGateway implements CustomerGatewayInterface
{
    /** @var array<string, mixed> */
    public array $lastCall = [];

    /**
     * @param array{firstName: string, lastName: string, email: string, defaultAddress: array{address: string, zipcode: string, city: string, country: ?string}|null, accountUrl: string}|null $profile
     */
    public function __construct(private readonly ?array $profile = null)
    {
    }

    public function getProfile(int $customerId, string $locale): ?array
    {
        $this->lastCall = ['customerId' => $customerId, 'locale' => $locale];

        return $this->profile;
    }
}
