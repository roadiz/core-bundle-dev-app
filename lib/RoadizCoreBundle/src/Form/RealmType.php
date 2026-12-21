<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Form;

use RZ\Roadiz\CoreBundle\Model\RealmInterface;
use RZ\Roadiz\CoreBundle\Realm\RealmInput;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class RealmType extends AbstractType
{
    private const array ROLE_OPTIONS = [
        'label' => 'realm.role',
        'help' => 'realm.role.help',
        'multiple' => false,
        'required' => false,
        'placeholder' => 'realm.role.placeholder',
    ];

    public function __construct(private readonly Security $security)
    {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // Serialization groups widen API normalization context: superadmin only (RealmManager refuses other changes).
        $canEditSerializationGroup = $this->security->isGranted('ROLE_SUPERADMIN');

        $builder->add('name', TextType::class, [
            'label' => 'name',
            'empty_data' => '',
            'by_reference' => true,
            'required' => true,
        ])->add('type', ChoiceType::class, [
            'label' => 'realm.type',
            'help' => 'realm.type.help',
            'required' => true,
            'choices' => [
                'realm.'.RealmInterface::TYPE_PLAIN_PASSWORD => RealmInterface::TYPE_PLAIN_PASSWORD,
                'realm.'.RealmInterface::TYPE_ROLE => RealmInterface::TYPE_ROLE,
                'realm.'.RealmInterface::TYPE_USER => RealmInterface::TYPE_USER,
            ],
        ])->add('behaviour', ChoiceType::class, [
            'label' => 'realm.behaviour',
            'help' => 'realm.behaviour.help',
            'required' => true,
            'choices' => [
                'realm.behaviour_'.RealmInterface::BEHAVIOUR_NONE => RealmInterface::BEHAVIOUR_NONE,
                'realm.behaviour_'.RealmInterface::BEHAVIOUR_DENY => RealmInterface::BEHAVIOUR_DENY,
                'realm.behaviour_'.RealmInterface::BEHAVIOUR_HIDE_BLOCKS => RealmInterface::BEHAVIOUR_HIDE_BLOCKS,
            ],
        ])->add('plainPassword', PasswordType::class, [
            'label' => 'realm.plainPassword',
            'help' => 'realm.plainPassword.help',
            'empty_data' => '',
            'required' => false,
        ])->add('serializationGroup', TextType::class, [
            'label' => 'realm.serializationGroup',
            'help' => 'realm.serializationGroup.help',
            'empty_data' => null,
            'by_reference' => true,
            'required' => false,
            'disabled' => !$canEditSerializationGroup,
        ])->add('role', RolesType::class, self::ROLE_OPTIONS)->add('users', UserCollectionType::class, [
            'label' => 'realm.users',
            'help' => 'realm.users.help',
            'required' => false,
        ]);

        // RolesType only lists roles the editor holds, so an unheld realm role would be wiped on submit:
        // show it read-only instead (a disabled field keeps its model value and ignores submitted data).
        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event): void {
            $realm = $event->getData();
            $role = $realm instanceof RealmInput ? $realm->role : null;
            if (null === $role || '' === $role || $this->security->isGranted($role)) {
                return;
            }
            $event->getForm()->add('role', RolesType::class, [
                ...self::ROLE_OPTIONS,
                'choices' => [$role => $role],
                'disabled' => true,
            ]);
        });
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        // RealmManager validates the input, its uniqueness included.
        $resolver->setDefault('data_class', RealmInput::class);
    }
}
