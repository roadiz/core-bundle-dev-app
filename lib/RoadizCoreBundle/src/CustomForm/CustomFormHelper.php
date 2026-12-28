<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\CustomForm;

use Doctrine\Persistence\ObjectManager;
use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use RZ\Roadiz\Core\AbstractEntities\TranslationInterface;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormAnswer;
use RZ\Roadiz\CoreBundle\Entity\CustomFormField;
use RZ\Roadiz\CoreBundle\Entity\CustomFormFieldAttribute;
use RZ\Roadiz\CoreBundle\Entity\Document;
use RZ\Roadiz\CoreBundle\Entity\Folder;
use RZ\Roadiz\CoreBundle\Event\CustomFormAnswer\CustomFormAnswerSubmittedEvent;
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
final readonly class CustomFormHelper
{
    public const string ARRAY_SEPARATOR = ', ';

    public function __construct(
        private ObjectManager $em,
        private CustomForm $customForm,
        private AbstractDocumentFactory $documentFactory,
        private FormFactoryInterface $formFactory,
        private EventDispatcherInterface $eventDispatcher,
        private LoggerInterface $logger,
    ) {
    }

    public function getForm(
        Request $request,
        bool $forceExpanded = false,
        bool $prefix = true,
    ): FormInterface {
        $defaults = $request->query->all();
        if ($prefix) {
            $name = (new AsciiSlugger())->slug($this->customForm->getName())->snake()->toString();
        } else {
            $name = '';
        }

        // The request translation, resolved from _locale: the form is rendered in it, and answers record it.
        $translation = $request->attributes->get('_translation');

        return $this->formFactory->createNamed($name, CustomFormsType::class, $defaults, [
            'customForm' => $this->customForm,
            'forceExpanded' => $forceExpanded,
            'translation' => $translation instanceof TranslationInterface ? $translation : null,
        ]);
    }

    /**
     * Create or update custom-form answer and its attributes from
     * a submitted form data.
     *
     * @throws FilesystemException
     */
    public function parseAnswerFormData(
        FormInterface $form,
        ?CustomFormAnswer $answer = null,
        string $ipAddress = '',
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
        $translation = $form->getRoot()->getConfig()->getOption('translation');
        $answer->setLocale($translation instanceof TranslationInterface ? $translation->getLocale() : null);
        $documentsUploaded = [];

        /** @var CustomFormField $customFormField */
        foreach ($this->customForm->getFields() as $customFormField) {
            $formField = null;
            $fieldAttr = null;

            /*
             * Get data in form groups
             */
            if ('' != $customFormField->getGroupName()) {
                $groupCanonical = StringHandler::slugify($customFormField->getGroupName());
                $formGroup = $form->get($groupCanonical);
                if ($formGroup->has($customFormField->getName())) {
                    $formField = $formGroup->get($customFormField->getName());
                    $fieldAttr = $this->getAttribute($answer, $customFormField);
                }
            } elseif ($form->has($customFormField->getName())) {
                $formField = $form->get($customFormField->getName());
                $fieldAttr = $this->getAttribute($answer, $customFormField);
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

        $this->eventDispatcher->dispatch(new CustomFormAnswerSubmittedEvent($answer));

        return $answer;
    }

    /**
     * @throws FilesystemException
     * @throws \Exception
     */
    private function handleUploadedFile(
        UploadedFile $file,
        CustomFormFieldAttribute $fieldAttr,
    ): ?DocumentInterface {
        try {
            // Never reuse an existing document with the same content: each attachment is a new document.
            $document = $this->documentFactory->createFromFile($file, $this->getDocumentFolderForCustomForm(), true);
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
            $fieldAttr->setValue($fieldAttr->getValue().', '.$file->getPathname());
        }

        return $document;
    }

    private function getDocumentFolderForCustomForm(): ?Folder
    {
        return $this->em->getRepository(Folder::class)
            ->findOrCreateByPath(
                'custom_forms/'.
                $this->customForm->getCreatedAt()?->format('Ymd').'_'.
                \mb_substr($this->customForm->getDisplayName(), 0, 30)
            );
    }

    private function formValueToString(mixed $rawValue): string
    {
        if ($rawValue instanceof \DateTimeInterface) {
            return $rawValue->format('Y-m-d H:i:s');
        } elseif (is_array($rawValue)) {
            $values = $rawValue;
            $values = array_map(trim(...), $values);
            $values = array_map(strip_tags(...), $values);

            return implode(static::ARRAY_SEPARATOR, $values);
        }

        return strip_tags((string) $rawValue);
    }

    private function getAttribute(CustomFormAnswer $answer, CustomFormField $field): ?CustomFormFieldAttribute
    {
        return $this->em->getRepository(CustomFormFieldAttribute::class)->findOneBy([
            'customFormAnswer' => $answer,
            'customFormField' => $field,
        ]);
    }
}
