<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin\Usage;

use App\Story\Persona;
use App\Story\PersonaStory;
use App\Tests\Helper\PersonaClientTrait;
use RZ\Roadiz\ApiBundle\Admin\Usage\AdminUsageContributorInterface;
use RZ\Roadiz\ApiBundle\Admin\Usage\NodeMarkdownLinksUsageContributor;
use RZ\Roadiz\ApiBundle\Test\AdminUsageContributorTestCase;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;

/**
 * Node-sources whose Markdown fields link to a node (root-relative path resolved as public paths:
 * optional locale prefix, node name or URL alias as last segment): readable nodes (chroot),
 * viewable fields. The subject is the chroot node (page-level-2).
 */
final class NodeMarkdownLinksUsageContributorTest extends AdminUsageContributorTestCase
{
    use PersonaClientTrait;
    use UsageFixturesTrait;

    private const string ALIAS = 'markdown-usage-alias';

    /**
     * One item per node-source and field, whatever the number of links; links resolving to another
     * node (prefix of the node name, images, code, absolute URLs) are not usages.
     */
    public function testItemsAreLinkingNodeSourcesAndFields(): void
    {
        $subject = $this->subject();
        $this->authenticate(self::persona(Persona::EDITOR));

        $item = fn (string $title) => ['node' => $this->source($title)->getNode()->getId(), 'locale' => 'en', 'title' => $title, 'field' => 'content'];
        self::assertSame([[$item('Page level 1'), $item('Page level 3'), $item('Page level 4')], 3], $this->getContributor()->getUsage($subject, 0, 50));
    }

    /**
     * countMany() (one pass for /usage_counts) answers the getUsage() totals.
     */
    public function testCountManyAnswersUsageTotals(): void
    {
        $subject = $this->subject();
        $other = $this->source('Page level 1')->getNode();
        foreach ([Persona::EDITOR, Persona::EDITOR_CHROOTED] as $persona) {
            $this->authenticate(self::persona($persona));
            $contributor = $this->getContributor();
            \assert($contributor instanceof NodeMarkdownLinksUsageContributor);
            self::assertSame(
                [$subject->getId() => $contributor->getUsage($subject, 0, 0)[1], $other->getId() => $contributor->getUsage($other, 0, 0)[1]],
                $contributor->countMany([$subject, $other]),
            );
        }
    }

    public function testChrootedActorOnlyGetsItsScope(): void
    {
        $subject = $this->subject();
        $this->authenticate(self::persona(Persona::EDITOR_CHROOTED));

        [$items, $total] = $this->getContributor()->getUsage($subject, 0, 50);
        self::assertSame(2, $total);
        self::assertSame(['Page level 3', 'Page level 4'], array_column($items, 'title'));
    }

    /**
     * Fields the actor may not view (NodeTypeFieldVoter::VIEW) are not read.
     */
    public function testFieldsAreFilteredByViewVote(): void
    {
        $this->denyViewOn('content');
        $subject = $this->subject();
        $this->authenticate(self::persona(Persona::EDITOR));

        self::assertSame([[], 0], $this->getContributor()->getUsage($subject, 0, 50));
    }

    #[\Override]
    protected function getContributor(): AdminUsageContributorInterface
    {
        return static::getContainer()->get(NodeMarkdownLinksUsageContributor::class);
    }

    /**
     * Page level 1 (outside the chroot) links by node name, Page level 3 by URL alias and Page
     * level 4 by reference definition with a locale prefix and a format; Page level 5 only holds
     * links that are not usages.
     */
    #[\Override]
    protected function createSubject(): Node
    {
        $em = $this->getEntityManager();
        $node = $em->getRepository(Node::class)->findOneBy(['nodeName' => PersonaStory::CHROOT_NODE_NAME]);
        self::assertInstanceOf(Node::class, $node);
        $connection = $em->getConnection();
        $connection->insert('url_aliases', ['alias' => self::ALIAS, 'ns_id' => $this->source('Page level 2')->getId()]);
        foreach ([
            'Page level 1' => '[Two](/page-level-2) and [again](/page-level-2?a=1#top)',
            'Page level 3' => '[Alias](/'.self::ALIAS.')',
            'Page level 4' => "[Two][ref]\n\n[ref]: /en/page-level-2.html",
            'Page level 5' => '[Twenty](/page-level-20) ![image](/page-level-2) `[code](/page-level-2)` [external](https://example.org/page-level-2)',
        ] as $title => $content) {
            $connection->update('nodes_sources', ['content' => $content], ['id' => $this->source($title)->getId()]);
        }

        return $node;
    }

    #[\Override]
    protected function getUnprivilegedUser(): User
    {
        return self::persona(Persona::BACKEND_MINIMAL);
    }

    #[\Override]
    protected function getPrivilegedUser(): User
    {
        return self::persona(Persona::EDITOR);
    }

    /**
     * Stands for a project voter refusing NodeTypeFieldVoter::VIEW on a field (the core voter
     * never refuses Markdown fields). Installed before the checker is used.
     */
    private function denyViewOn(string $fieldName): void
    {
        $container = static::getContainer();
        $inner = $container->get('security.access.decision_manager');
        \assert($inner instanceof AccessDecisionManagerInterface);
        $container->set(ActorAuthorizationChecker::class, new ActorAuthorizationChecker(new readonly class($inner, $fieldName) implements AccessDecisionManagerInterface {
            public function __construct(private AccessDecisionManagerInterface $inner, private string $fieldName)
            {
            }

            #[\Override]
            public function decide(TokenInterface $token, array $attributes, mixed $object = null, ?AccessDecision $accessDecision = null, bool $allowMultipleAttributes = false): bool
            {
                if ([NodeTypeFieldVoter::VIEW] === $attributes && $object instanceof NodeTypeField && $object->getName() === $this->fieldName) {
                    return false;
                }

                return $this->inner->decide($token, $attributes, $object, $accessDecision, $allowMultipleAttributes);
            }
        }));
    }
}
