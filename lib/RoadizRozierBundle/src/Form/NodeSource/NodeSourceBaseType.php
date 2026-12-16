<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form\NodeSource;

use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\Utils\StringHandler;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\GreaterThan;

final class NodeSourceBaseType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('title', TextType::class, [
            'property_path' => 'values[title]',
            'by_reference' => false,
            'label' => 'title',
            'empty_data' => '',
            'required' => false,
            'attr' => [
                'data-dev-name' => '{{ nodeSource.'.StringHandler::camelCase('title').' }}',
                'lang' => \mb_strtolower(str_replace('_', '-', $options['translation']->getLocale())),
                'dir' => $options['translation']->isRtl() ? 'rtl' : 'ltr',
            ],
        ]);

        if (true === $options['publishable']) {
            $builder->add('publishedAt', DateTimeType::class, [
                'property_path' => 'values[publishedAt]',
                'by_reference' => false,
                'label' => 'publishedAt',
                'required' => false,
                'attr' => [
                    'class' => 'rz-datetime-field',
                    'data-dev-name' => '{{ nodeSource.'.StringHandler::camelCase('publishedAt').' }}',
                ],
                'date_widget' => 'single_text',
                'date_format' => 'yyyy-MM-dd',
                'placeholder' => [
                    'hour' => 'hour',
                    'minute' => 'minute',
                ],
            ]);
        }

        if (true === $options['unpublishable']) {
            $builder->add('unpublishedAt', DateTimeType::class, [
                'property_path' => 'values[unpublishedAt]',
                'by_reference' => false,
                'label' => 'unpublishedAt',
                'required' => false,
                'attr' => [
                    'class' => 'rz-datetime-field',
                    'data-dev-name' => '{{ nodeSource.'.StringHandler::camelCase('unpublishedAt').' }}',
                ],
                'date_widget' => 'single_text',
                'date_format' => 'yyyy-MM-dd',
                'placeholder' => [
                    'hour' => 'hour',
                    'minute' => 'minute',
                ],
                // publishedAt field only exists on publishable node-types
                'constraints' => true === $options['publishable'] ? [
                    new GreaterThan(
                        propertyPath: 'parent.all[publishedAt].data',
                        message: 'unpublished_at.must_be_after.published_at',
                    ),
                ] : [],
            ]);
        }
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'nodesourcebase';
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label' => false,
            'inherit_data' => true,
            'publishable' => false,
            'unpublishable' => false,
        ]);

        $resolver->setRequired('translation');

        $resolver->setAllowedTypes('publishable', 'boolean');
        $resolver->setAllowedTypes('translation', Translation::class);
    }
}
