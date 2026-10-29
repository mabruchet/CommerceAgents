<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Shopping\Gateway;

interface PolicyGatewayInterface
{
    /**
     * @return list<array{title: string, text: string}>
     */
    public function getPolicies(string $locale): array;
}
