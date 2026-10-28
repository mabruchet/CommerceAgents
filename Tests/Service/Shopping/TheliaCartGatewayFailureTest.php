<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Shopping;

use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Agent\Tool\ToolException;
use CommerceAgents\Service\Shopping\TheliaCartGateway;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Test\IntegrationTestCase;

final class TheliaCartGatewayFailureTest extends IntegrationTestCase
{
    public function testAnUnexpectedFailureOfTheCartIsNotRepeatedToTheVisitor(): void
    {
        $listener = static function (): never {
            throw new \RuntimeException('SQLSTATE[23000] in /var/www/html/secret/path.php');
        };
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);
        $dispatcher->addListener(TheliaEvents::CART_ADDITEM, $listener, 1000);

        try {
            static::getContainer()->get(TheliaCartGateway::class)->addToCart(1, 999999999, 1, new ToolContext(isAdmin: false));
            $this->fail('The cart must refuse this line.');
        } catch (ToolException $exception) {
            $this->assertSame('The product could not be added to the cart.', $exception->getMessage());
        } finally {
            $dispatcher->removeListener(TheliaEvents::CART_ADDITEM, $listener);
        }
    }
}
