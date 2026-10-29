<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin\Gateway;

interface AdminPagesGatewayInterface
{
    /**
     * @return list<array{title: string, url: string, key: string}>
     */
    public function getPages(?string $query, string $locale): array;
}
