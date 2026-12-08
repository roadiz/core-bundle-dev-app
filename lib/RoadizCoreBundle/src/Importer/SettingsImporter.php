<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Importer;

use RZ\Roadiz\CoreBundle\Entity\Setting;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Setting\SettingManager;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Imports settings for the system actor (installation commands, fixtures), through SettingManager::import(): the
 * file is validated first and saved in one transaction, or not at all.
 */
final readonly class SettingsImporter implements EntityImporterInterface
{
    public function __construct(private SettingManager $settingManager)
    {
    }

    #[\Override]
    public function supports(string $entityClass): bool
    {
        return Setting::class === $entityClass;
    }

    /**
     * @throws ValidationFailedException when the file or one of its settings is invalid: nothing is imported
     */
    #[\Override]
    public function import(string $serializedData): bool
    {
        $this->settingManager->import(Actor::system(), $serializedData);

        return true;
    }
}
