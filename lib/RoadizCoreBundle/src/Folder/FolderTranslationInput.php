<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Folder;

use RZ\Roadiz\CoreBundle\Entity\FolderTranslation;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Translated label of a folder.
 */
final class FolderTranslationInput
{
    public function __construct(
        #[Assert\Length(max: 250)]
        public string $name = '',
    ) {
    }

    public static function fromTranslation(?FolderTranslation $translation): self
    {
        return new self($translation?->getName() ?? '');
    }
}
