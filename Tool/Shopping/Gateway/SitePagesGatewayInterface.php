<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Shopping\Gateway;

interface SitePagesGatewayInterface
{
    /**
     * @return list<array{title: string, url: string, type: string}> type is one of category|content|static
     */
    public function getPages(?string $query, string $locale): array;
}
