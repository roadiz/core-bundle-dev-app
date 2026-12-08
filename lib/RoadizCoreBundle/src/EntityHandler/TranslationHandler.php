<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EntityHandler;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\Core\Handlers\AbstractHandler;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Translation\TranslationManager;
use Symfony\Component\Cache\ResettableInterface;

/**
 * Handle operations with translations entities.
 */
final class TranslationHandler extends AbstractHandler
{
    private ?TranslationInterface $translation = null;

    /**
     * @return $this
     */
    public function setTranslation(TranslationInterface $translation): static
    {
        $this->translation = $translation;

        return $this;
    }

    /**
     * Set current translation as default one.
     *
     * @return $this
     *
     * @deprecated since 2.8, will be removed in 3.0, use TranslationManager::makeDefault() instead: it votes for an
     *             explicit actor, refuses an unavailable translation and dispatches TranslationUpdatedEvent
     */
    public function makeDefault(): static
    {
        trigger_deprecation('roadiz/core-bundle', '2.8', 'Method "%s()" is deprecated, use "%s::makeDefault()" instead.', __METHOD__, TranslationManager::class);
        $defaults = $this->objectManager
            ->getRepository(Translation::class)
            ->findBy(['defaultTranslation' => true]);

        /** @var TranslationInterface $default */
        foreach ($defaults as $default) {
            $default->setDefaultTranslation(false);
        }
        $this->objectManager->flush();
        $this->translation?->setDefaultTranslation(true);
        $this->objectManager->flush();

        if ($this->objectManager instanceof EntityManagerInterface) {
            $resultCache = $this->objectManager->getConfiguration()->getResultCache();
            $resultCache?->clear();
            if ($resultCache instanceof ResettableInterface) {
                $resultCache->reset();
            }
        }

        return $this;
    }
}
