<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\CustomForm;

use Doctrine\Persistence\ObjectManager;
use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RZ\Roadiz\CoreBundle\Bag\Settings;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Form\CustomFormsType;
use RZ\Roadiz\Documents\AbstractDocumentFactory;
use RZ\Roadiz\Documents\Events\DocumentCreatedEvent;
use RZ\Roadiz\Documents\Exceptions\DocumentTypeNotAllowedException;
use RZ\Roadiz\Documents\Models\DocumentInterface;
use RZ\Roadiz\Utils\StringHandler;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Exclude]
class CustomFormHelper
{
    public const ARRAY_SEPARATOR = ', ';

    public function __construct(
        protected readonly ObjectManager $em,
        protected readonly CustomForm $customForm,
        protected readonly AbstractDocumentFactory $documentFactory,
        protected readonly FormFactoryInterface $formFactory,
        protected readonly Settings $settingsBag,
        protected readonly EventDispatcherInterface $eventDispatcher,
        protected readonly LoggerInterface $logger = new NullLogger()
    ) {
    }

    /**
     * @param Request $request
     * @param boolean $forceExpanded
     * @param bool $prefix
     * @return FormInterface
     */
    public function getForm(
        Request $request,
        bool $forceExpanded = false,
        bool $prefix = true
    ): FormInterface {
        $defaults = $request->query->all();
        if ($prefix) {
            $name = (new AsciiSlugger())->slug($this->customForm->getName())->snake()->toString();
        } else {
            $name = '';
        }
        return $this->formFactory->createNamed($name, CustomFormsType::class, $defaults, [
            'customForm' => $this->customForm,
            'forceExpanded' => $forceExpanded,
        ]);
    }

    /**
     * Create or update custom-form answer and its attributes from
     * a submitted form data.
     *
     * @param FormInterface $form
     * @param CustomFormAnswer|null $answer
     * @param string $ipAddress
     * @return CustomFormAnswer
     * @throws FilesystemException
     */
    public function parseAnswerFormData(
        FormInterface $form,
        CustomFormAnswer $answer = null,
        string $ipAddress = ""
    ): CustomFormAnswer {
        if (!$form->isSubmitted()) {
            throw new \InvalidArgumentException('Form must be submitted before begin parsing.');
        }
        if (!$form->isValid()) {
            throw new \InvalidArgumentException('Form must be validated before begin parsing.');
        }

        /*
         * Create answer if null.
         */
        if (null === $answer) {
            $answer = new CustomFormAnswer();
            $answer->setCustomForm($this->customForm);
            $this->em->persist($answer);
        }
        $answer->setSubmittedAt(new \DateTime());
        $answer->setIp($ipAddress);
        $documentsUploaded = [];

        /** @var CustomFormField $customFormField */
        foreach ($this->customForm->getFields() as $customFormField) {
            $formField = null;
            $fieldAttr = null;

            /*
             * Get data in form groups
             */
            if ($customFormField->getGroupName() != '') {
                $groupCanonical = StringHandler::slugify($customFormField->getGroupName());
                $formGroup = $form->get($groupCanonical);
                if ($formGroup->has($customFormField->getName())) {
                    $formField = $formGroup->get($customFormField->getName());
                    $fieldAttr = $this->getAttribute($answer, $customFormField);
                }
            } else {
                if ($form->has($customFormField->getName())) {
                    $formField = $form->get($customFormField->getName());
                    $fieldAttr = $this->getAttribute($answer, $customFormField);
                }
            }

            if (null !== $formField) {
                $data = $formField->getData();
                /*
                * Create attribute if null.
                */
                if (null === $fieldAttr) {
                    $fieldAttr = new CustomFormFieldAttribute();
                    $fieldAttr->setCustomFormAnswer($answer);
                    $fieldAttr->setCustomFormField($customFormField);
                    $this->em->persist($fieldAttr);
                }

                if (is_array($data) && isset($data[0]) && $data[0] instanceof UploadedFile) {
                    /** @var UploadedFile $file */
                    foreach ($data as $file) {
                        $documentsUploaded[] = $this->handleUploadedFile($file, $fieldAttr);
                    }
                } elseif ($data instanceof UploadedFile) {
                    $documentsUploaded[] = $this->handleUploadedFile($data, $fieldAttr);
                } else {
                    $fieldAttr->setValue($this->formValueToString($data));
                }
            }
        }

        $this->em->flush();

        // Dispatch event on document uploaded
        foreach ($documentsUploaded as $documentUploaded) {
            if ($documentUploaded instanceof DocumentInterface) {
                $this->eventDispatcher->dispatch(new DocumentCreatedEvent($documentUploaded));
            }
        }

        $this->em->refresh($answer);

        return $answer;
    }

    /**
     * @param UploadedFile $file
     * @param CustomFormFieldAttribute $fieldAttr
     * @return DocumentInterface|null
     * @throws FilesystemException
     */
    protected function handleUploadedFile(
        UploadedFile $file,
        CustomFormFieldAttribute $fieldAttr
    ): ?DocumentInterface {
        $this->documentFactory->setFile($file);
        $this->documentFactory->setFolder($this->getDocumentFolderForCustomForm());

        try {
            // Never reuse an existing document with the same content: each attachment is a new document.
            $document = $this->documentFactory->getDocument(false, true);
        } catch (DocumentTypeNotAllowedException $exception) {
            $this->logger->warning(
                'Rejected custom-form file upload with a forbidden file type.',
                ['filename' => $exception->getFilename(), 'exception' => $exception]
            );

            return null;
        }

        if (null !== $document) {
            $fieldAttr->getDocuments()->add($document);
            // Keep the inverse side in sync: the document is checked before being reloaded.
            if ($document instanceof Document) {
                $document->getCustomFormFieldAttributes()->add($fieldAttr);
            }
            $fieldAttr->setValue($fieldAttr->getValue() . ', ' . $file->getPathname());
        }
        return $document;
    }

    protected function getDocumentFolderForCustomForm(): ?Folder
    {
        return $this->em->getRepository(Folder::class)
            ->findOrCreateByPath(
                'custom_forms/' .
                $this->customForm->getCreatedAt()->format('Ymd') . '_' .
                \mb_substr($this->customForm->getDisplayName(), 0, 30)
            );
    }

    private function formValueToString(mixed $rawValue): string
    {
        if ($rawValue instanceof \DateTimeInterface) {
            return $rawValue->format('Y-m-d H:i:s');
        } elseif (is_array($rawValue)) {
            $values = $rawValue;
            $values = array_map('trim', $values);
            $values = array_map('strip_tags', $values);
            return implode(static::ARRAY_SEPARATOR, $values);
        } else {
            return strip_tags((string) $rawValue);
        }
    }

    /**
     * @param CustomFormAnswer $answer
     * @param CustomFormField $field
     * @return CustomFormFieldAttribute|null
     */
    private function getAttribute(CustomFormAnswer $answer, CustomFormField $field): ?CustomFormFieldAttribute
    {
        return $this->em->getRepository(CustomFormFieldAttribute::class)->findOneBy([
            'customFormAnswer' => $answer,
            'customFormField' => $field,
        ]);
    }
}
