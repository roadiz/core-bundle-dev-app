<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Attaching a document to a node-source, a tag or an attribute requires reading it from the back-office:
 * private documents require ROLE_ACCESS_DOCUMENTS, custom form answer attachments also require
 * ROLE_ACCESS_CUSTOMFORMS. Public documents stay attachable.
 *
 * @extends Voter<'ATTACH', Document>
 */
final class DocumentVoter extends Voter
{
    public const string ATTACH = 'ATTACH';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    #[\Override]
    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::ATTACH === $attribute && $subject instanceof Document;
    }

    #[\Override]
    public function supportsAttribute(string $attribute): bool
    {
        return self::ATTACH === $attribute;
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, Document::class, true);
    }

    /**
     * @param Document $subject
     */
    #[\Override]
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        // Answer attachments include their derived documents, public or not.
        $isAttachment = $subject->isCustomFormAttachment();
        if (($subject->isPrivate() || $isAttachment) && !$this->accessDecisionManager->decide($token, ['ROLE_ACCESS_DOCUMENTS'])) {
            $vote?->addReason('You must be granted with ROLE_ACCESS_DOCUMENTS to attach a private document.');

            return false;
        }
        if ($isAttachment && !$this->accessDecisionManager->decide($token, ['ROLE_ACCESS_CUSTOMFORMS'])) {
            $vote?->addReason('You must be granted with ROLE_ACCESS_CUSTOMFORMS to attach a custom form answer document.');

            return false;
        }

        return true;
    }
}
