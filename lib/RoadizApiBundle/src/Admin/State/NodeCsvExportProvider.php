<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\State;

use ApiPlatform\Metadata\Operation;
use RZ\Roadiz\ApiBundle\Admin\Listing\AdminListingRegistry;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeType;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Node\NodesSourcesCsvExporter;
use RZ\Roadiz\CoreBundle\Security\Actor;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * `GET /api/admin/nodes/export/csv`: the node-sources of the nodes `/api/admin/nodes` lists for the actor (same
 * filters, chroot included: the back-office node and search exports), in `locale` or in every language, as a CSV
 * attachment written by NodesSourcesCsvExporter, in the listing order. Fields the actor may not view
 * (NodeTypeFieldVoter::VIEW) are left out; cells a spreadsheet would read as formulas (`=`, `+`, `-`, `@`…) are
 * prefixed with `'`. At most `roadiz_api.admin.csv_export_max_sources` node-sources: beyond, 422.
 *
 * @implements AdminFilteredCollectionProviderInterface<StreamedResponse>
 *
 * @internal
 */
final readonly class NodeCsvExportProvider implements AdminFilteredCollectionProviderInterface
{
    private const int PAGE_SIZE = 100;

    public function __construct(
        private AdminAuthentication $adminAuthentication,
        private AdminListingRegistry $listings,
        private AdminNodeRepository $nodeRepository,
        private DecoratedNodeTypes $nodeTypes,
        private ActorAuthorizationChecker $authorizationChecker,
        private NodesSourcesCsvExporter $exporter,
        #[Autowire(param: 'roadiz_api.admin.csv_export_max_sources')]
        private int $maxSources,
    ) {
    }

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): StreamedResponse
    {
        // Defense in depth: only a personal token of the api_admin firewall (401 otherwise).
        $actor = $this->adminAuthentication->getActor();
        $listing = $this->listings->get(Node::class) ?? throw new \LogicException('The node listing is not registered.');
        if (!$listing->isGranted($actor)) {
            throw new AccessDeniedHttpException('Access denied to this listing.');
        }
        $filters = \is_array($context['filters'] ?? null) ? $context['filters'] : [];
        // The listing refuses an unknown locale (400) and a parent out of the chroot (404) before anything is read.
        $locale = AdminQueryFilters::string($filters, 'locale');

        // ponytail: every node-source is held in memory, as the back-office export, hence the maximum; stream by
        // node-type if large sites need more.
        $sources = [];
        $offset = 0;
        do {
            [$items, $total] = $listing->page($actor, $filters, $offset, self::PAGE_SIZE);
            $nodes = array_values(array_filter($items, fn (object|array $item) => $item instanceof Node));
            $byNode = [];
            foreach ($this->nodeRepository->findSourcesOfNodes(array_map(fn (Node $node) => (int) $node->getId(), $nodes), $locale) as $source) {
                $byNode[$source->getNode()->getId()][] = $source;
            }
            foreach ($nodes as $node) {
                array_push($sources, ...$byNode[$node->getId()] ?? []);
            }
            if (\count($sources) > $this->maxSources) {
                throw new UnprocessableEntityHttpException(\sprintf('The export holds more than the maximum of %d node-sources: narrow the filters.', $this->maxSources));
            }
            $offset += self::PAGE_SIZE;
        } while ($offset < $total);

        $csvContext = [
            CsvEncoder::ESCAPE_FORMULAS_KEY => true,
            AbstractNormalizer::IGNORED_ATTRIBUTES => $this->hiddenFieldProperties($actor),
        ];

        return new StreamedResponse(function () use ($sources, $csvContext): void {
            echo $this->exporter->export($sources, $csvContext);
        }, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, \sprintf('nodes_%s.csv', date('YmdHi'))),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Node-source properties of the fields the actor may not view: the field, and the node-source buffer of a nodes
     * field.
     *
     * @return list<string>
     */
    private function hiddenFieldProperties(Actor $actor): array
    {
        $hidden = [];
        // ponytail: by property name across node-types, a same-named viewable field of another node-type is left out
        // too; filter per node-source class if that matters.
        foreach ($this->nodeTypes->all() as $nodeType) {
            if (!$nodeType instanceof NodeType) {
                continue;
            }
            foreach ($nodeType->getFields() as $field) {
                if ($field instanceof NodeTypeField && !$this->authorizationChecker->isGranted($actor, NodeTypeFieldVoter::VIEW, $field)) {
                    $hidden[] = $field->getVarName();
                    $hidden[] = $field->getVarName().'Sources';
                }
            }
        }

        return array_values(array_unique($hidden));
    }
}
