<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Service\ModuleAvailabilityInterface;
use CommerceAgents\Tests\Support\ToolTestContext;
use CommerceAgents\Tool\Admin\Gateway\ReviewsGatewayInterface;
use CommerceAgents\Tool\Admin\GetProductReviewsTool;
use PHPUnit\Framework\TestCase;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

final class FakeModuleAvailability implements ModuleAvailabilityInterface
{
    public function __construct(private readonly bool $active = true)
    {
    }

    public function isActive(string $moduleCode): bool
    {
        return $this->active;
    }
}

final class FakeReviewsGateway implements ReviewsGatewayInterface
{
    /** @var list<bool|int|string> */
    public array $lastCall = [];

    /**
     * @param list<array{id: int, productRef: ?string, productTitle: ?string, rating: ?int, title: ?string, content: ?string, author: string, createdAt: ?string, hasReply: bool}> $reviews
     */
    public function __construct(private readonly array $reviews = [])
    {
    }

    public function getProductReviews(bool $onlyWithoutReply, int $limit, ToolContext $ctx): array
    {
        $this->lastCall = ['getProductReviews', $onlyWithoutReply, $limit];

        return $this->reviews;
    }

    public function findReview(int $commentId): ?array
    {
        return null;
    }
}

class GetProductReviewsToolTest extends TestCase
{
    private function adminContext(): AiToolContext
    {
        return ToolTestContext::legacy(isAdmin: true, adminId: 1);
    }

    public function testRefusesWhenCommentModuleIsInactive(): void
    {
        $gateway = new FakeReviewsGateway();
        $tool = new GetProductReviewsTool($gateway, new FakeModuleAvailability(active: false));

        $this->expectException(AiToolFailedException::class);

        $tool->execute([], $this->adminContext());
    }

    public function testListsReviewsWhenCommentModuleIsActive(): void
    {
        $reviews = [['id' => 1, 'productRef' => 'REF-1', 'productTitle' => 'T-shirt', 'rating' => 5, 'title' => null, 'content' => null, 'author' => 'Jean', 'createdAt' => null, 'hasReply' => false]];
        $gateway = new FakeReviewsGateway($reviews);
        $tool = new GetProductReviewsTool($gateway, new FakeModuleAvailability(active: true));

        $result = $tool->execute(['limit' => 5, 'only_without_reply' => false], $this->adminContext());

        $this->assertSame(['getProductReviews', false, 5], $gateway->lastCall);
        $this->assertSame(1, $result['count']);
        $this->assertSame($reviews, $result['reviews']);
    }

    public function testLimitDefaultsAndIsCapped(): void
    {
        $gateway = new FakeReviewsGateway();
        $tool = new GetProductReviewsTool($gateway, new FakeModuleAvailability());

        $tool->execute([], $this->adminContext());
        $this->assertSame(['getProductReviews', true, 10], $gateway->lastCall);

        $tool->execute(['limit' => 999], $this->adminContext());
        $this->assertSame(['getProductReviews', true, 50], $gateway->lastCall);
    }
}
