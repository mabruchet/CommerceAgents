<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Model\Admin;

/**
 * For the integration tests that act as an administrator of the back office: the request of the test gets this
 * administrator in its session, as the login of the back office puts him there, and loses him again.
 */
trait LogsInAdmin
{
    protected function logInAsAdmin(Admin $admin): void
    {
        $stack = self::getContainer()->get('request_stack');
        \assert($stack instanceof RequestStack);
        $request = $stack->getMainRequest();
        \assert(null !== $request);

        if (!$request->hasSession() || !$request->getSession() instanceof Session) {
            $request->setSession(new Session(new MockArraySessionStorage()));
        }

        $session = $request->getSession();
        \assert($session instanceof Session);
        $session->setAdminUser($admin);
    }

    protected function logOutAdmin(): void
    {
        $request = self::getContainer()->get('request_stack')->getMainRequest();

        if (null !== $request && $request->hasSession() && $request->getSession() instanceof Session) {
            $request->getSession()->clearAdminUser();
        }
    }
}
