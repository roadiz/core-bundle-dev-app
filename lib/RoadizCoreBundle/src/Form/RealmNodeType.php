<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Form;

use RZ\Roadiz\CoreBundle\Entity\RealmNode;
use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class RealmNodeType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('realm', RealmChoiceType::class, [
            'label' => 'realm_node.realm',
            'help' => 'realm_node.realm.help',
            'placeholder' => 'realm_node.realm.placeholder',
            'required' => true,
        ])->add('inheritanceType', ChoiceType::class, [
            'label' => 'realm_node.inheritanceType',
            'help' => 'realm_node.inheritanceType.help',
            'required' => true,
            // AUTO realm nodes are written by Roadiz on inheriting nodes only: one written by hand would be removed
            // when inherited realm nodes are cleaned or rebuilt with --prune.
            'choices' => [
                'realm_node.'.RealmInterface::INHERITANCE_ROOT => RealmInterface::INHERITANCE_ROOT,
                'realm_node.'.RealmInterface::INHERITANCE_NONE => RealmInterface::INHERITANCE_NONE,
            ],
        ]);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => RealmNode::class,
            'attr' => ['class' => 'rz-form__field-list'],
        ]);
    }
}
