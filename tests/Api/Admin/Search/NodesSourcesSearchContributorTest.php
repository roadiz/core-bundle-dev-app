<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin\Search;

use App\GeneratedEntity\NSPage;
use App\Story\Persona;
use App\Tests\Api\Admin\Usage\UsageFixturesTrait;
use App\Tests\Helper\PersonaClientTrait;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Admin\Search\AdminSearchQuery;
use RZ\Roadiz\ApiBundle\Admin\Search\NodesSourcesSearchContributor;
use RZ\Roadiz\ApiBundle\Admin\Usage\NodeUsageScope;
use RZ\Roadiz\ApiBundle\Repository\AdminNodeRepository;
use RZ\Roadiz\ApiBundle\Security\AdminAuthentication;
use RZ\Roadiz\CoreBundle\Bag\DecoratedNodeTypes;
use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use RZ\Roadiz\CoreBundle\Entity\User;
use RZ\Roadiz\CoreBundle\Node\NodeOffspringResolverInterface;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeClassLocator;
use RZ\Roadiz\CoreBundle\Security\ActorAuthorizationChecker;
use RZ\Roadiz\CoreBundle\Security\Authorization\Chroot\NodeChrootResolver;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeTypeFieldVoter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Node-sources search: a field the actor may not view (NodeTypeFieldVoter::VIEW) is never
 * searched, so a hidden value does not leak through matches nor totals. Changes are rolled back.
 */
final class NodesSourcesSearchContributorTest extends KernelTestCase
{
    use PersonaClientTrait;
    use UsageFixturesTrait;

    private string $token;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->getEntityManager()->getConnection()->beginTransaction();
        $this->token = 'apisearch'.substr(md5(uniqid('', true)), 0, 10);
        $page = $this->source('Page level 3');
        self::assertInstanceOf(NSPage::class, $page);
        $page->setContent('Hidden '.$this->token);
        $this->getEntityManager()->flush();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testViewableFieldIsSearched(): void
    {
        $this->authenticate(self::persona(Persona::EDITOR));

        [$items, $total] = $this->contributor(null)->search(new AdminSearchQuery($this->token), 0, 10);

        self::assertSame(1, $total);
        self::assertSame(['content'], $items[0]['matches']);
    }

    public function testHiddenFieldIsNotSearched(): void
    {
        $this->authenticate(self::persona(Persona::EDITOR));

        self::assertSame([[], 0], $this->contributor('content')->search(new AdminSearchQuery($this->token), 0, 10));
        // Other fields are still searched.
        self::assertSame(1, $this->contributor('content')->search(new AdminSearchQuery('Page level 3'), 0, 10)[1]);
    }

    public function testActorWithoutNodeAccessGetsNothing(): void
    {
        $this->authenticate(self::persona(Persona::BACKEND_MINIMAL));

        self::assertSame([[], 0], $this->contributor(null)->search(new AdminSearchQuery($this->token), 0, 10));
    }

    /**
     * The contributor, its actor being denied NodeTypeFieldVoter::VIEW on the `$hiddenField` field
     * of Page.
     */
    private function contributor(?string $hiddenField): NodesSourcesSearchContributor
    {
        $container = static::getContainer();
        $accessDecisionManager = $container->get('security.access.decision_manager');
        \assert($accessDecisionManager instanceof AccessDecisionManagerInterface);
        $decisions = $this->createMock(AccessDecisionManagerInterface::class);
        $decisions->method('decide')->willReturnCallback(fn (TokenInterface $token, array $attributes, mixed $subject = null) => !(
            [NodeTypeFieldVoter::VIEW] === $attributes
            && $subject instanceof NodeTypeField
            && 'Page' === $subject->getNodeTypeName()
            && $hiddenField === $subject->getName()
        ) && $accessDecisionManager->decide($token, $attributes, $subject));

        return new NodesSourcesSearchContributor(
            $container->get(AdminAuthentication::class),
            new NodeUsageScope(
                new ActorAuthorizationChecker($decisions),
                $container->get(NodeChrootResolver::class),
                $container->get(NodeOffspringResolverInterface::class),
                $container->get(DecoratedNodeTypes::class),
            ),
            $container->get(AdminNodeRepository::class),
            $container->get(NodeTypeClassLocator::class),
        );
    }

    private function authenticate(User $user): void
    {
        $token = new PostAuthenticationToken($user, AdminAuthentication::FIREWALL, $user->getRoles());
        $token->setAttribute(AdminAuthentication::TOKEN_ID, 1);
        static::getContainer()->get('security.token_storage')->setToken($token);
    }

    protected function getEntityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
