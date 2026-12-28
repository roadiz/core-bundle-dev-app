<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form;

use RZ\Roadiz\CoreBundle\Enum\NodeTypeDecoratorProperty;
use RZ\Roadiz\CoreBundle\NodeType\NodeTypeDecoratorInput;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ColorType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormTypeInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * A NodeTypeDecoratorInput, saved by NodeTypeDecoratorManager. Changing the field or the property submits the form:
 * the property choices follow the submitted path (field or node-type properties) and the value field the submitted
 * property, whose former value is dropped when its type changes.
 */
final class NodeTypeDecoratorType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('path', NodeTypeDecoratorPathType::class)
            ->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event): void {
                $input = $event->getData();
                if ($input instanceof NodeTypeDecoratorInput) {
                    self::addPropertyFields($event->getForm(), '' !== (explode('.', $input->path)[1] ?? ''), $input->property);
                }
            })
            ->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event): void {
                $input = $event->getForm()->getData();
                $submitted = $event->getData();
                if (!$input instanceof NodeTypeDecoratorInput || !\is_array($submitted)) {
                    return;
                }
                $property = \is_string($submitted['property'] ?? null) ? NodeTypeDecoratorProperty::tryFrom($submitted['property']) : null;
                $property ??= $input->property;
                if (self::getValueType($property) !== self::getValueType($input->property)) {
                    // The former value fits neither the new field nor the property: dropped.
                    $input->value = null;
                    unset($submitted['value']);
                    $event->setData($submitted);
                }
                $path = $submitted['path'] ?? null;
                self::addPropertyFields($event->getForm(), \is_array($path) && \is_string($path['field'] ?? null) && '' !== $path['field'], $property);
            })
        ;
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'nodetypedecorator';
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label' => false,
            'name' => '',
            'data_class' => NodeTypeDecoratorInput::class,
            'attr' => [
                'class' => 'uk-form node-type-form',
            ],
        ]);
    }

    private static function addPropertyFields(FormInterface $form, bool $withField, NodeTypeDecoratorProperty $property): void
    {
        $form
            ->add('property', EnumType::class, [
                'class' => NodeTypeDecoratorProperty::class,
                'choices' => array_values(array_filter(
                    NodeTypeDecoratorProperty::cases(),
                    fn (NodeTypeDecoratorProperty $case) => $withField !== $case->isNodeTypeProperty(),
                )),
                'choice_label' => fn (NodeTypeDecoratorProperty $case) => 'nodeTypeDecorator.property.'.$case->value,
                'label' => 'nodeTypeDecorator.property',
                'required' => true,
                'attr' => ['onchange' => 'document.forms["nodetypedecorator"].submit()'],
            ])
            ->add('value', self::getValueType($property), [
                'label' => 'nodeTypeDecorator.value',
                'required' => false,
                ...(NodeTypeDecoratorProperty::NODE_TYPE_COLOR === $property ? ['html5' => true] : []),
            ])
        ;
    }

    /**
     * @return class-string<FormTypeInterface>
     */
    private static function getValueType(NodeTypeDecoratorProperty $property): string
    {
        if ($property->isIntegerType()) {
            return IntegerType::class;
        } elseif ($property->isBooleanType()) {
            return CheckboxType::class;
        } elseif (NodeTypeDecoratorProperty::NODE_TYPE_COLOR === $property) {
            return ColorType::class;
        }

        return TextType::class;
    }
}
