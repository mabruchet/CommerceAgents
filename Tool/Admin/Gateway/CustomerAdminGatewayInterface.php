<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin\Gateway;

interface CustomerAdminGatewayInterface
{
    /**
     * @return array{customerId: int, reference: string, firstName: string, lastName: string, email: ?string,
     *               createdAt: ?string,
     *               defaultAddress: array{address: string, zipcode: string, city: string, country: ?string}|null,
     *               adminUrl: string}|null null when no customer exists for that id
     */
    public function getCustomerProfile(int $customerId, string $locale): ?array;
}
