<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Form;

use RZ\Roadiz\CoreBundle\Entity\NodeTypeField;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Group selector form field type.
 */
final class EnumerationType extends AbstractType
{
    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'strict' => true,
            'multiple' => false,
            'placeholder' => 'choose.value',
        ]);

        $resolver->setRequired(['nodeTypeField']);
        $resolver->setAllowedTypes('nodeTypeField', [NodeTypeField::class]);

        $resolver->setNormalizer('choices', function (Options $options, $choices) {
            $values = $options['nodeTypeField']->getDefaultValuesAsArray();

            foreach ($values as $value) {
                $value = trim($value);
                $choices[$value] = $value;
            }

            return $choices;
        });

        $resolver->setNormalizer('placeholder', function (Options $options, $placeholder) {
            $field = $options['nodeTypeField'];
            if (null !== $field->getPlaceholder() && '' !== $field->getPlaceholder()) {
                return $field->getPlaceholder();
            }

            // Radio buttons can all be unchecked. A list without an empty choice would save its first value.
            return $field->isExpanded() && null === $field->getPlaceholder() ? null : $placeholder;
        });

        $resolver->setNormalizer('expanded', fn (Options $options, $expanded) => $options['nodeTypeField']->isExpanded());
    }

    #[\Override]
    public function getParent(): string
    {
        return ChoiceType::class;
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'enumeration';
    }
}
