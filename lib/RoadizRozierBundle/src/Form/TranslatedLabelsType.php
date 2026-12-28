<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Translated labels keyed by their default translation value (a choice or a group name), one input per key of the
 * keys option. Keys are free text: inputs are named by position, and the data stays keyed by the default value.
 */
final class TranslatedLabelsType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<string> $keys */
        $keys = array_values(array_unique($options['keys']));
        foreach ($keys as $i => $key) {
            $builder->add((string) $i, TextType::class, [
                'label' => $key,
                'translation_domain' => false,
                'required' => false,
                'attr' => ['placeholder' => $key],
            ]);
        }
        $builder->addModelTransformer(new CallbackTransformer(
            fn (?array $labels): array => array_map(fn (string $key) => $labels[$key] ?? null, $keys),
            fn (?array $values): array => array_combine($keys, array_map(fn (int $i) => $values[$i] ?? null, array_keys($keys))),
        ));
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('keys');
        $resolver->setAllowedTypes('keys', 'string[]');
        $resolver->setDefaults(['required' => false, 'error_bubbling' => false]);
    }
}
