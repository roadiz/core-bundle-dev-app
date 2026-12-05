<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Bag\Settings;
use RZ\Roadiz\CoreBundle\Entity\Setting;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Settings read by a request reflect the database at that request, even when another
 * process (worker) changed them after a previous request of the same kernel.
 */
final class LazyBagsFreshnessTest extends KernelTestCase
{
    private ?int $settingId = null;

    protected function tearDown(): void
    {
        if (null !== $this->settingId) {
            static::getContainer()->get(EntityManagerInterface::class)
                ->getConnection()
                ->delete('settings', ['id' => $this->settingId]);
        }

        parent::tearDown();
    }

    public function testSettingChangedByAnotherWorkerIsReadAfterReset(): void
    {
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $setting = new Setting();
        $setting->setName('worker_freshness_' . bin2hex(random_bytes(4)));
        $setting->setValue('Before');
        $em->persist($setting);
        $em->flush();
        $this->settingId = (int) $setting->getId();
        $name = (string) $setting->getName();

        $settings = $container->get(Settings::class);
        self::assertSame('Before', $settings->get($name));

        // Another worker saves the setting.
        $em->getConnection()->update('settings', ['value' => 'Changed elsewhere'], ['id' => $this->settingId]);
        $container->get('services_resetter')->reset();

        self::assertSame('Changed elsewhere', $settings->get($name), 'A new request reads current settings.');
    }
}
