<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form\NodeSource;

use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesInput;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class NodeSourceSeoType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('metaTitle', TextType::class, [
            'property_path' => 'values[metaTitle]',
            'label' => 'metaTitle',
            'help' => 'nodeSource.metaTitle.help',
            'required' => false,
            'attr' => [
                'data-max-length' => 80,
            ],
        ])
            ->add('metaDescription', TextareaType::class, [
                'property_path' => 'values[metaDescription]',
                'label' => 'metaDescription',
                'help' => 'nodeSource.metaDescription.help',
                'required' => false,
                'attr' => [
                    'data-max-length' => 160,
                ],
            ])
            ->add('noIndex', CheckboxType::class, [
                'property_path' => 'values[noIndex]',
                'label' => 'nodeSource.noIndex',
                'help' => 'nodeSource.noIndex.help',
                'required' => false,
            ])
        ;
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => NodesSourcesInput::class,
        ]);
    }
}
