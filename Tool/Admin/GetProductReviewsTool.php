<?php

declare(strict_types=1);

namespace CommerceAgents\Tool\Admin;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Service\ModuleAvailabilityInterface;
use CommerceAgents\Tool\Admin\Gateway\ReviewsGatewayInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Ai\Tool\AiReadToolInterface;
use Thelia\Domain\Ai\Tool\AiToolContext;
use Thelia\Domain\Ai\Tool\AiToolRisk;
use Thelia\Domain\Ai\Tool\AsAiTool;
use Thelia\Domain\Ai\Tool\Exception\AiToolFailedException;

#[AsAiTool(
    name: 'commerceagents_get_product_reviews',
    description: 'List accepted product reviews, most recent first. By default only returns reviews '
            .'that do not have a drafted reply yet, so you never draft a duplicate.',
    resource: AdminResources::PRODUCT,
    access: AccessManager::VIEW,
    risks: [AiToolRisk::PrivateData, AiToolRisk::UntrustedContent],
)]
final readonly class GetProductReviewsTool implements AiReadToolInterface
{
    private const DEFAULT_LIMIT = 10;
    private const MAX_LIMIT = 50;

    public function __construct(
        private ReviewsGatewayInterface $reviewsGateway,
        private ModuleAvailabilityInterface $moduleAvailability,
    ) {
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'only_without_reply' => ['type' => 'boolean', 'description' => 'Default true: skip reviews already replied to'],
                'limit' => ['type' => 'integer', 'description' => 'Max results (default 10, max 50)'],
            ],
        ];
    }

    public function execute(array $arguments, AiToolContext $context): array
    {
        $toolContext = ToolContext::fromAiContext($context);

        if (!$this->moduleAvailability->isActive('Comment')) {
            throw new AiToolFailedException('The "Comment" module is not active on this shop; product reviews are unavailable.');
        }

        $limit = min(max(1, (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT)), self::MAX_LIMIT);
        $onlyWithoutReply = (bool) ($arguments['only_without_reply'] ?? true);

        $reviews = $this->reviewsGateway->getProductReviews($onlyWithoutReply, $limit, $toolContext);

        return ['count' => \count($reviews), 'reviews' => $reviews];
    }
}
