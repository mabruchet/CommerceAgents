<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Support;

use Propel\Runtime\Connection\ConnectionInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\Admin;
use Thelia\Model\ModuleQuery;
use Thelia\Model\ProfileModule;
use Thelia\Test\FixtureFactory;

/**
 * An administrator who may view the module and the home page of the back office, plus the resources given.
 */
final class ModuleViewer
{
    /**
     * @param array<string, list<string>> $resourceGrants [AdminResources code => list of AccessManager constants]
     */
    public static function create(ConnectionInterface $connection, array $resourceGrants = []): Admin
    {
        $factory = new FixtureFactory($connection);
        $profile = $factory->profile();
        $factory->profileResource($profile, 'admin.home', [AccessManager::VIEW]);
        foreach ($resourceGrants as $resourceCode => $accesses) {
            $factory->profileResource($profile, $resourceCode, $accesses);
        }

        $access = new AccessManager(0);
        $access->build([AccessManager::VIEW]);
        (new ProfileModule())
            ->setProfileId($profile->getId())
            ->setModuleId(ModuleQuery::create()->findOneByCode('CommerceAgents')->getId())
            ->setAccess($access->getAccessValue())
            ->save($connection);

        $admin = $factory->admin(['profile' => $profile]);
        $admin->eraseCredentials();

        return $admin;
    }
}
