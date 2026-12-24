<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Tests\Admin\State;

use ApiPlatform\Metadata\GetCollection;
use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\ApiBundle\Admin\State\AdminSubject;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Entity\Webhook;
use RZ\Roadiz\CoreBundle\Logger\Entity\Log;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The subject of an entity behaviour operation is loaded by an id typed after its Doctrine
 * identifier: anything else is a 404 (null), never a database error.
 */
final class AdminSubjectTest extends KernelTestCase
{
    private const string PROPERTY = 'roadiz_api.test';

    private ?Webhook $webhook = null;

    #[\Override]
    protected function tearDown(): void
    {
        if (null !== $this->webhook) {
            $em = $this->em();
            $em->remove($em->find(Webhook::class, $this->webhook->getId()) ?? $this->webhook);
            $em->flush();
        }

        parent::tearDown();
    }

    public function testIntegerId(): void
    {
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $translation);
        $operation = $this->operation(Translation::class);

        self::assertSame($translation, $this->subject()->find($operation, self::PROPERTY, (string) $translation->getId()));
        self::assertSame($translation, $this->subject()->find($operation, self::PROPERTY, $translation->getId()));
        self::assertSame($translation->getId(), $this->subject()->id($translation));
        foreach (['abc', '-1', '', Uuid::v7()->toRfc4122(), null] as $id) {
            self::assertNull($this->subject()->find($operation, self::PROPERTY, $id));
        }
    }

    /**
     * An interface mapped by `resolve_target_entities` (overridable entity of a bundle) declares
     * the subject of its entity.
     */
    public function testInterfaceSubjectResolvesToItsEntity(): void
    {
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $translation);
        $operation = $this->operation(TranslationInterface::class, ['security' => 'object.isDefaultTranslation()']);

        self::assertSame($translation, $this->subject()->find($operation, self::PROPERTY, (string) $translation->getId()));
        self::assertNull($this->subject()->find($operation, self::PROPERTY, 'abc'));
        self::assertSame([$translation], $this->subject()->findMany($operation, self::PROPERTY, [(string) $translation->getId()]));
        // Ids of a bulk action on a listing keyed by the interface.
        self::assertSame([12, 13], $this->subject()->parseIds(TranslationInterface::class, [12, '13']));
        self::assertNull($this->subject()->parseIds(TranslationInterface::class, ['abc']));
    }

    public function testParseIdsRequiresAnEntity(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('is not a Doctrine entity');

        $this->subject()->parseIds(\Countable::class, ['1']);
    }

    public function testUuidId(): void
    {
        $this->webhook = new Webhook();
        $this->em()->persist($this->webhook);
        $this->em()->flush();
        $uuid = $this->webhook->getId();
        self::assertInstanceOf(Uuid::class, $uuid);
        $operation = $this->operation(Webhook::class);

        self::assertSame($this->webhook, $this->subject()->find($operation, self::PROPERTY, $uuid->toRfc4122()));
        foreach (['not-a-uuid', '12', $uuid->toBase58(), Uuid::v7()->toRfc4122()] as $id) {
            self::assertNull($this->subject()->find($operation, self::PROPERTY, $id));
        }
        // The logs query compares the id as the log handler stores it.
        self::assertSame($uuid->toRfc4122(), $this->subject()->id($this->webhook));
        self::assertSame($this->subject()->id($this->webhook), (new Log(200, 'test'))->setEntityId($uuid)->getEntityId());
    }

    public function testExpressionsVoteOnTheSubject(): void
    {
        $translation = $this->em()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $translation);
        $operation = $this->operation(Translation::class, ['security' => 'object.isDefaultTranslation() and false', 'other' => 'object.isDefaultTranslation()']);

        self::assertNull($this->subject()->find($operation, self::PROPERTY, (string) $translation->getId()));
        self::assertTrue($this->subject()->isGranted($operation, self::PROPERTY, 'other', 'false', $translation));
        self::assertFalse($this->subject()->isGranted($operation, self::PROPERTY, 'missing', 'false', $translation));
    }

    public function testSubjectClassIsRequired(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('extraProperties.roadiz_api.test.class');

        $this->subject()->find(new GetCollection(name: 'test_operation'), self::PROPERTY, '1');
    }

    /**
     * @param array<string, string> $config
     */
    private function operation(string $class, array $config = ['security' => 'true']): GetCollection
    {
        return new GetCollection(name: 'test_operation', extraProperties: [self::PROPERTY => ['class' => $class, ...$config]]);
    }

    private function subject(): AdminSubject
    {
        return static::getContainer()->get(AdminSubject::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
