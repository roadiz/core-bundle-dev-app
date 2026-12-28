<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tag;

use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\TagTranslation;
use RZ\Roadiz\CoreBundle\Repository\UserLogEntryRepository;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Exception\ReadOnlyActorException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Restores a version of a tag translation on behalf of an actor, who must be granted ROLE_ACCESS_VERSIONS, then what
 * TagManager::updateTranslation() votes. Only the name and description are versioned: documents are kept. The
 * versioned values are read without touching the translation, then saved by TagManager, which creates a new version.
 */
final readonly class TagTranslationVersionReverter
{
    public function __construct(
        private UserLogEntryRepository $userLogEntryRepository,
        private TagManager $tagManager,
        private ActorAuthorizationChecker $authorizationChecker,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * The values of a version, to preview it: the translation is left untouched. Null when the version does not exist.
     *
     * @throws AccessDeniedException when the actor may not access versions
     */
    public function versionInput(Actor $actor, TagTranslation $tagTranslation, int $version): ?TagTranslationInput
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_VERSIONS');
        $state = $this->userLogEntryRepository->findVersionState($tagTranslation, (string) $tagTranslation->getId(), $version);
        if (null === $state) {
            return null;
        }
        $values = $state[1];
        $input = TagTranslationInput::fromTranslation($tagTranslation);

        return new TagTranslationInput(
            \array_key_exists('name', $values) && \is_string($values['name']) ? $values['name'] : $input->name,
            \array_key_exists('description', $values) ? (\is_string($values['description']) ? $values['description'] : null) : $input->description,
            $input->documents,
        );
    }

    /**
     * @throws AccessDeniedException when the actor may not access versions or edit the tag
     */
    public function check(Actor $actor, TagTranslation $tagTranslation, int $version): CheckResult
    {
        $input = $this->versionInput($actor, $tagTranslation, $version);
        if (null === $input) {
            return new CheckResult(new ConstraintViolationList([
                new ConstraintViolation($this->translator->trans('This version does not exist.', [], 'validators'), 'This version does not exist.', [], $tagTranslation, 'version', $version),
            ]));
        }

        return $this->tagManager->checkTranslation($actor, $tagTranslation->getTag(), $tagTranslation->getTranslation(), $input);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not access versions or edit the tag
     * @throws ValidationFailedException when the version does not exist or a restored value is invalid
     */
    public function revert(Actor $actor, TagTranslation $tagTranslation, int $version): TagTranslation
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->check($actor, $tagTranslation, $version)->throwIfInvalid($version);
        $input = $this->versionInput($actor, $tagTranslation, $version);
        \assert(null !== $input);

        return $this->tagManager->updateTranslation($actor, $tagTranslation->getTag(), $tagTranslation->getTranslation(), $input);
    }
}
