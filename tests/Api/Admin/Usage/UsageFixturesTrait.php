<?php

declare(strict_types=1);

namespace App\Tests\Api\Admin\Usage;

use Doctrine\ORM\EntityManagerInterface;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\NodesSources;
use RZ\Roadiz\CoreBundle\Entity\Translation;

/**
 * Fixture helpers of the usage contributor tests (their changes are rolled back).
 */
trait UsageFixturesTrait
{
    abstract protected function getEntityManager(): EntityManagerInterface;

    protected function createDocument(string $filename, bool $private = false): Document
    {
        $document = (new Document())
            ->setFilename('usage_'.$filename)
            ->setMimeType('application/pdf')
            ->setFolder('apitest')
            ->setPrivate($private);
        $this->getEntityManager()->persist($document);

        return $document;
    }

    /**
     * Node-source of the default translation of a fixture node, by title.
     */
    protected function source(string $title): NodesSources
    {
        $em = $this->getEntityManager();
        $id = $em->getConnection()->fetchOne('SELECT id FROM nodes_sources WHERE title = ?', [$title]);
        self::assertNotFalse($id, $title.' node-source is missing: load fixtures first.');

        return $em->find(NodesSources::class, (int) $id) ?? throw new \LogicException($title.' is missing.');
    }

    protected function defaultTranslation(): Translation
    {
        $translation = $this->getEntityManager()->getRepository(Translation::class)->findOneBy(['defaultTranslation' => true]);
        self::assertInstanceOf(Translation::class, $translation);

        return $translation;
    }
}
