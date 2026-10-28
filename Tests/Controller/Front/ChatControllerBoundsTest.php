<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Controller\Front;

use Thelia\Test\WebIntegrationTestCase;

/**
 * The public routes read a `context` object and a coupon `code` from the body of an unauthenticated visitor: both
 * are bounded (size, depth, length) before anything reads them.
 */
final class ChatControllerBoundsTest extends WebIntegrationTestCase
{
    /**
     * @param array<string, mixed> $body
     */
    private function post(string $url, array $body): int
    {
        $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], json_encode($body, \JSON_THROW_ON_ERROR));

        return $this->client->getResponse()->getStatusCode();
    }

    public function testAnOversizedContextIsRefused(): void
    {
        $status = $this->post('/agent/chat/proactive-check', ['signal_type' => 'cart_idle', 'context' => ['note' => str_repeat('a', 5000)]]);

        self::assertSame(400, $status);
    }

    public function testADeeplyNestedContextIsRefused(): void
    {
        $context = ['a' => ['b' => ['c' => ['d' => ['e' => 1]]]]];

        self::assertSame(400, $this->post('/agent/chat/proactive-check', ['signal_type' => 'cart_idle', 'context' => $context]));
    }

    public function testAContextWithTooManyKeysIsRefused(): void
    {
        $context = array_fill_keys(array_map(static fn (int $i): string => 'k'.$i, range(1, 40)), 1);

        self::assertSame(400, $this->post('/agent/chat/proactive-check', ['signal_type' => 'cart_idle', 'context' => $context]));
    }

    public function testAnOrdinaryContextIsAccepted(): void
    {
        $status = $this->post('/agent/chat/proactive-check', ['signal_type' => 'cart_idle', 'context' => ['product_id' => 12, 'category_id' => 3]]);

        self::assertNotSame(400, $status);
        self::assertNotSame(403, $status);
    }

    public function testATooLongCouponCodeIsRefused(): void
    {
        self::assertSame(400, $this->post('/agent/chat/proactive-apply-coupon', ['code' => str_repeat('A', 200)]));
    }

    public function testACouponCodeThatIsNotAStringIsRefused(): void
    {
        self::assertSame(400, $this->post('/agent/chat/proactive-apply-coupon', ['code' => ['WELCOME10']]));
    }

    public function testABodyThatIsNotAnObjectIsRefusedCleanly(): void
    {
        $this->client->request('POST', '/agent/chat/proactive-apply-coupon', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], '5');

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }
}
