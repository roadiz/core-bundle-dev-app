<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Reference;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Declares which entity associations make an entity "used" (referenced).
 *
 * Each declaration is a pair: a referrer entity class (or an interface resolved by
 * `resolve_target_entities`) and the name of one of its associations; the referenced class is
 * the target of the association in Doctrine metadata. Any association kind works: to-one,
 * many-to-many, or one-to-many through a join entity (declare the join entity and its to-one).
 *
 * A referenced document is never listed as unused (back-office list, `documents:prune:unused`,
 * the `orphan` filter of the administration API), and the administration API lists and counts
 * the referrers of any entity in its usage groups. Declarations are checked against Doctrine
 * metadata when they are read (EntityReferences).
 */
#[AutoconfigureTag(self::TAG)]
interface EntityReferenceProviderInterface
{
    public const string TAG = 'roadiz_core.entity_reference_provider';

    /**
     * @return iterable<class-string, string|list<string>> referrer entity class => association(s)
     */
    public function getEntityReferences(): iterable;
}
