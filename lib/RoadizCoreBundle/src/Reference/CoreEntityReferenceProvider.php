<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Reference;

use RZ\Roadiz\CoreBundle\Entity\AttributeDocuments;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\NodesCustomForms;
use RZ\Roadiz\CoreBundle\Entity\NodesSourcesDocuments;
use RZ\Roadiz\CoreBundle\Entity\NodesTags;
use RZ\Roadiz\CoreBundle\Entity\NodesToNodes;
use RZ\Roadiz\CoreBundle\Entity\Redirection;
use RZ\Roadiz\CoreBundle\Entity\TagTranslationDocuments;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Entity\Webhook;

/**
 * References between Core entities.
 *
 * Not references: folders (filing does not use a document), translations, tree parents, realms
 * (a realm protects a node, it does not use it). Settings store document ids in their value, not
 * in an association (see DocumentRepository::unusedCondition()); node-type relation fields are
 * generated per project (followed by the administration API `node_relations` usage group).
 */
final readonly class CoreEntityReferenceProvider implements EntityReferenceProviderInterface
{
    #[\Override]
    public function getEntityReferences(): iterable
    {
        return [
            // Documents
            NodesSourcesDocuments::class => 'document',
            TagTranslationDocuments::class => 'document',
            AttributeDocuments::class => 'document',
            // Any document linked to a custom form answer is used by it, private or not.
            CustomFormFieldAttribute::class => 'documents',
            // Tags
            NodesTags::class => 'tag',
            // Nodes: `nodes` fields (nodeA references nodeB), user chroots, webhook roots
            NodesToNodes::class => 'nodeB',
            User::class => 'chroot',
            Webhook::class => 'rootNode',
            // Node-sources: redirections
            Redirection::class => 'redirectNodeSource',
            // Custom forms: `custom-forms` fields
            NodesCustomForms::class => 'customForm',
        ];
    }
}
