<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Shopping;

use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Shopping\Gateway\CategoryGatewayInterface;
use CommerceAgents\Tool\Shopping\GetCategoriesTool;
use PHPUnit\Framework\TestCase;

class FakeCategoryGateway implements CategoryGatewayInterface
{
    /** @var array<string, mixed> */
    public array $lastCall = [];

    /**
     * @param list<array{id: int, title: string, url: string|null, productCount: int}> $categories
     */
    public function __construct(private readonly array $categories = [
        ['id' => 3, 'title' => 'Chairs', 'url' => 'https://shop.example/chairs.html', 'productCount' => 14],
        ['id' => 5, 'title' => 'Armchairs', 'url' => 'https://shop.example/armchairs.html', 'productCount' => 10],
    ])
    {
    }

    public function getCategories(string $locale, int $limit): array
    {
        $this->lastCall = ['locale' => $locale, 'limit' => $limit];

        return \array_slice($this->categories, 0, $limit);
    }

    public function findById(int $id, string $locale): ?array
    {
        foreach ($this->categories as $category) {
            if ($category['id'] === $id) {
                return $category;
            }
        }

        return null;
    }

    public function findByName(string $name, string $locale): ?array
    {
        return null;
    }

    public function getSiblings(int $categoryId, string $locale, int $limit): array
    {
        return [];
    }
}

class GetCategoriesToolTest extends TestCase
{
    public function testListsCategoriesInTheVisitorLocale(): void
    {
        $gateway = new FakeCategoryGateway();

        $result = (new GetCategoriesTool($gateway))->execute([], ToolTestContext::legacy(locale: 'fr_FR'));

        $this->assertSame('fr_FR', $gateway->lastCall['locale']);
        $this->assertSame(2, $result['count']);
        $this->assertSame('Chairs', $result['categories'][0]['title']);
        $this->assertSame(14, $result['categories'][0]['productCount']);
    }

    public function testSchemaTakesNoArgument(): void
    {
        $schema = (new GetCategoriesTool(new FakeCategoryGateway()))->inputSchema();

        $this->assertArrayNotHasKey('required', $schema);
        $this->assertInstanceOf(\stdClass::class, $schema['properties']);
    }
}
