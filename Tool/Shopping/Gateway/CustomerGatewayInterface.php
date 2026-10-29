<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Shopping\Gateway;

interface CustomerGatewayInterface
{
    /**
     * @return array{firstName: string, lastName: string, email: string,
     *               defaultAddress: array{address: string, zipcode: string, city: string, country: ?string}|null,
     *               accountUrl: string}|null
     */
    public function getProfile(int $customerId, string $locale): ?array;
}
