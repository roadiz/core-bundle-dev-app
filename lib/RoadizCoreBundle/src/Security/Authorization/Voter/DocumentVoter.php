<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Security\Authorization\Voter;

use RZ\Roadiz\CoreBundle\Entity\Document;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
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
    public const ATTACH = 'ATTACH';

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::ATTACH === $attribute && $subject instanceof Document;
    }

    public function supportsAttribute(string $attribute): bool
    {
        return self::ATTACH === $attribute;
    }

    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, Document::class, true);
    }

    /**
     * @param Document $subject
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        // Answer attachments include their derived documents, public or not.
        $isAttachment = $subject->isCustomFormAttachment();
        if (($subject->isPrivate() || $isAttachment) && !$this->accessDecisionManager->decide($token, ['ROLE_ACCESS_DOCUMENTS'])) {
            return false;
        }
        if ($isAttachment && !$this->accessDecisionManager->decide($token, ['ROLE_ACCESS_CUSTOMFORMS'])) {
            return false;
        }

        return true;
    }
}
