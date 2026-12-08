<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Form;

use RZ\Roadiz\CoreBundle\Webhook\WebhookInput;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Edits a WebhookInput. The secret is write-only: never displayed, kept when left empty, removed with the
 * "remove_secret" checkbox (allow_secret_removal option).
 */
final class WebhookType extends AbstractType
{
    public function __construct(private readonly array $webhookMessageTypes)
    {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('messageType', ChoiceType::class, [
            'required' => true,
            'label' => 'webhooks.messageType',
            'choices' => $this->webhookMessageTypes,
        ])->add('description', TextType::class, [
            'required' => true,
            'label' => 'webhooks.description',
        ])->add('uri', TextareaType::class, [
            'required' => true,
            'label' => 'webhooks.uri',
        ])->add('payload', YamlType::class, [
            'required' => false,
            'label' => 'webhooks.payload',
        ])->add('secret', PasswordType::class, [
            'required' => false,
            'label' => 'webhooks.secret',
            'help' => 'webhooks.secret.help',
            'attr' => ['autocomplete' => 'new-password'],
        ])->add('throttleSeconds', IntegerType::class, [
            'required' => true,
            'label' => 'webhooks.throttleSeconds',
        ])->add('automatic', CheckboxType::class, [
            'required' => false,
            'label' => 'webhooks.automatic',
            'help' => 'webhooks.automatic.help',
        ])->add('rootNode', NodesType::class, [
            'required' => false,
            'label' => 'webhooks.rootNode',
            'help' => 'webhooks.rootNode.help',
            'asMultiple' => false,
        ]);
        if ($options['allow_secret_removal']) {
            $builder->add('removeSecret', CheckboxType::class, [
                'required' => false,
                'mapped' => false,
                'label' => 'webhooks.remove_secret',
            ]);
        }
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $input = $event->getData();
            if (!$input instanceof WebhookInput) {
                return;
            }
            $form = $event->getForm();
            if ($form->has('removeSecret') && true === $form->get('removeSecret')->getData()) {
                $input->secret = '';
            } elseif ('' === $input->secret) {
                $input->secret = null;
            }
        });

        $builder->get('payload')->addModelTransformer(new CallbackTransformer(fn (?array $model) => $model ? Yaml::dump($model) : null, function (?string $yaml) {
            try {
                return $yaml ? Yaml::parse($yaml) : null;
            } catch (ParseException $e) {
                throw new TransformationFailedException($e->getMessage(), 0, $e);
            }
        }));
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => WebhookInput::class,
            'allow_secret_removal' => false,
        ]);
        $resolver->setAllowedTypes('allow_secret_removal', 'bool');
    }
}
