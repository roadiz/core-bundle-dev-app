<?php

declare(strict_types=1);

namespace RZ\Roadiz\OpenId\Tests\Authentication\Provider;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\OpenId\Authentication\Provider\SettingsRoleStrategy;
use Symfony\Component\HttpFoundation\ParameterBag;

final class SettingsRoleStrategyTest extends TestCase
{
    public function testOnlyRoleNamesAreReturned(): void
    {
        $strategy = new SettingsRoleStrategy(new ParameterBag([
            SettingsRoleStrategy::SETTING_NAME => ' ROLE_BACKEND_USER, ,editor,ROLE_ACCESS_NODES,',
        ]));

        self::assertTrue($strategy->supports());
        self::assertSame(['ROLE_BACKEND_USER', 'ROLE_ACCESS_NODES'], $strategy->getRoles());
    }

    public function testWithoutSetting(): void
    {
        $strategy = new SettingsRoleStrategy(new ParameterBag());

        self::assertFalse($strategy->supports());
        self::assertNull($strategy->getRoles());
    }
}
