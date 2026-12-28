<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Document;

use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\DocumentTranslation;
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
 * Restores a version of a document translation on behalf of an actor, who must be granted ROLE_ACCESS_VERSIONS, then
 * what DocumentUpdater::updateTranslation() votes. The versioned values are read without touching the translation,
 * then saved by DocumentUpdater, which creates a new version.
 */
final readonly class DocumentTranslationVersionReverter
{
    public function __construct(
        private UserLogEntryRepository $userLogEntryRepository,
        private DocumentUpdater $documentUpdater,
        private ActorAuthorizationChecker $authorizationChecker,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * The values of a version, to preview it: the translation is left untouched. Null when the version does not exist.
     *
     * @throws AccessDeniedException when the actor may not access versions
     */
    public function versionInput(Actor $actor, DocumentTranslation $documentTranslation, int $version): ?DocumentTranslationInput
    {
        $this->authorizationChecker->denyAccessUnlessGranted($actor, 'ROLE_ACCESS_VERSIONS');
        $state = $this->userLogEntryRepository->findVersionState($documentTranslation, (string) $documentTranslation->getId(), $version);
        if (null === $state) {
            return null;
        }
        $values = $state[1];
        $input = DocumentTranslationInput::fromTranslation($documentTranslation);

        return new DocumentTranslationInput(
            \array_key_exists('name', $values) ? self::string($values['name']) : $input->name,
            \array_key_exists('description', $values) ? self::string($values['description']) : $input->description,
            \array_key_exists('copyright', $values) ? self::string($values['copyright']) : $input->copyright,
            \array_key_exists('externalUrl', $values) ? self::string($values['externalUrl']) : $input->externalUrl,
        );
    }

    /**
     * @throws AccessDeniedException when the actor may not access versions or edit the document
     */
    public function check(Actor $actor, DocumentTranslation $documentTranslation, int $version): CheckResult
    {
        $input = $this->versionInput($actor, $documentTranslation, $version);
        if (null === $input) {
            return new CheckResult(new ConstraintViolationList([
                new ConstraintViolation($this->translator->trans('This version does not exist.', [], 'validators'), 'This version does not exist.', [], $documentTranslation, 'version', $version),
            ]));
        }

        return $this->documentUpdater->checkTranslation($actor, self::document($documentTranslation), $documentTranslation->getTranslation(), $input);
    }

    /**
     * @throws ReadOnlyActorException    when the actor is read-only
     * @throws AccessDeniedException     when the actor may not access versions or edit the document
     * @throws ValidationFailedException when the version does not exist or a restored value is invalid
     */
    public function revert(Actor $actor, DocumentTranslation $documentTranslation, int $version): DocumentTranslation
    {
        $this->authorizationChecker->denyUnlessWritable($actor);
        $this->check($actor, $documentTranslation, $version)->throwIfInvalid($version);
        $input = $this->versionInput($actor, $documentTranslation, $version);
        \assert(null !== $input);

        return $this->documentUpdater->updateTranslation($actor, self::document($documentTranslation), $documentTranslation->getTranslation(), $input);
    }

    private static function document(DocumentTranslation $documentTranslation): Document
    {
        $document = $documentTranslation->getDocument();
        \assert($document instanceof Document);

        return $document;
    }

    private static function string(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }
}
