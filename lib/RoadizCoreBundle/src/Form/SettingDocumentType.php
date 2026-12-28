<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Form;

use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\FilesystemOperator;
use RZ\Roadiz\CoreBundle\Document\DocumentUploader;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Setting\SettingManager;
use RZ\Roadiz\Documents\AbstractDocumentFactory;
use RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * @deprecated since 2.8, will be removed in 3.0: it stores the uploaded document inside a data transformer, without
 *             any vote nor event, and clears the value when no file is sent. Bind SettingType to a SettingInput, upload
 *             the file with DocumentUploader and save the document id with SettingManager instead.
 */
final class SettingDocumentType extends AbstractType
{
    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly AbstractDocumentFactory $documentFactory,
        private readonly FilesystemOperator $documentsStorage,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        trigger_deprecation('roadiz/core-bundle', '2.8', 'The "%s" form type is deprecated, upload the document with "%s" and save its id with "%s" instead.', self::class, DocumentUploader::class, SettingManager::class);
        $builder->addModelTransformer(new CallbackTransformer(
            function ($value) {
                if (null !== $value) {
                    $manager = $this->managerRegistry
                        ->getManagerForClass(Document::class) ?? throw new \RuntimeException('No manager found for Document class.');
                    /** @var Document|null $document */
                    $document = $manager->find(Document::class, $value);
                    if (null !== $document && null !== $document->getMountPath()) {
                        // transform the array to a string
                        return new File($this->documentsStorage->publicUrl($document->getMountPath()), false);
                    }
                }

                return null;
            },
            function ($file) {
                if ($file instanceof UploadedFile && $file->isValid()) {
                    try {
                        $document = $this->documentFactory->createFromFile($file);
                    } catch (DocumentTypeNotAllowedException $exception) {
                        throw new TransformationFailedException($exception->getMessage(), 0, $exception);
                    }

                    if ($document instanceof Document) {
                        $manager = $this->managerRegistry
                            ->getManagerForClass(Document::class) ?? throw new \RuntimeException('No manager found for Document class.');
                        $manager->persist($document);
                        $manager->flush();

                        return $document->getId();
                    }
                }

                return null;
            }
        ));
    }

    #[\Override]
    public function getParent(): string
    {
        return FileType::class;
    }
}
