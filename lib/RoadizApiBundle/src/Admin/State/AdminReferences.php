<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * An entity a request refers to (id of a body, a query parameter or a path): a missing one and one the user may not
 * read are the same 404, so that the latter is not revealed. The caller names the attribute to vote.
 */
final class AdminReferences
{
    /**
     * @template T of object
     *
     * @param T|null $entity
     *
     * @return T
     *
     * @throws NotFoundHttpException when the entity is null or `$attribute` is not granted on it
     */
    public static function readable(AuthorizationCheckerInterface $authorizationChecker, string $attribute, ?object $entity, string $message): object
    {
        return null !== $entity && $authorizationChecker->isGranted($attribute, $entity) ? $entity : throw new NotFoundHttpException($message);
    }
}
