<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Form;

use RZ\Roadiz\CoreBundle\Bag\NodeTypes;
use RZ\Roadiz\CoreBundle\Entity\Node;
use RZ\Roadiz\CoreBundle\Node\NodeSettingsInput;
use RZ\Roadiz\CoreBundle\Security\Authorization\Voter\NodeVoter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Edits the settings of the node given in the `node` option, through a NodeSettingsInput.
 */
class NodeType extends AbstractType
{
    public function __construct(
        private readonly NodeTypes $nodeTypesBag,
        private readonly Security $security,
    ) {
    }

    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var Node $node */
        $node = $options['node'];
        $isReachable = (bool) $this->nodeTypesBag->get($node->getNodeTypeName())?->isReachable();
        $isShadow = $node->isShadow();

        $builder->add('nodeName', TextType::class, [
            'label' => 'nodeName',
            'empty_data' => '',
            'help' => 'node.nodeName.help',
        ])
            ->add('dynamicNodeName', CheckboxType::class, [
                'label' => 'node.dynamicNodeName',
                'required' => false,
                'help' => 'dynamic_node_name_will_follow_any_title_change_on_default_translation',
                'disabled' => $isShadow,
            ])
        ;
        if ($isReachable) {
            $builder->add('home', CheckboxType::class, [
                'label' => 'node.isHome',
                'help' => 'node.isHome.help',
                'required' => false,
                'disabled' => $isShadow,
            ]);
        }

        if ($this->security->isGranted(NodeVoter::EDIT_STATUS, $node)) {
            $builder->add('visible', CheckboxType::class, [
                'label' => 'node.visible',
                'help' => 'node.visible.help',
                'required' => false,
            ]);
            $builder->add('hideChildren', CheckboxType::class, [
                'label' => 'node.hideChildren',
                'help' => 'node.hideChildren.help',
                'required' => false,
            ]);
            $builder->add('locked', CheckboxType::class, [
                'label' => 'node.locked',
                'help' => 'node.locked.help',
                'required' => false,
                'disabled' => $isShadow,
            ]);
            $builder->add('shadow', CheckboxType::class, [
                'label' => 'node.shadow',
                'help' => 'node.shadow.help',
                'required' => false,
            ]);
        }

        $builder->add('childrenOrder', ChoiceType::class, [
            'label' => 'node.childrenOrder',
            'choices' => Node::$orderingFields,
        ])
            ->add('childrenOrderDirection', ChoiceType::class, [
                'label' => 'node.childrenOrderDirection',
                'choices' => [
                    'ascendant' => 'ASC',
                    'descendant' => 'DESC',
                ],
            ])
        ;

        if ($isReachable) {
            $builder->add('ttl', IntegerType::class, [
                'label' => 'node.ttl',
                'help' => 'node_time_to_live_cache_on_front_controller',
                'disabled' => $isShadow,
            ]);
        }
    }

    #[\Override]
    public function getBlockPrefix(): string
    {
        return 'node';
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'compound' => true,
            'label' => false,
            'nodeName' => null,
            'data_class' => NodeSettingsInput::class,
            'attr' => [
                'class' => 'uk-form node-form',
            ],
        ]);
        $resolver->setRequired('node');
        $resolver->setAllowedTypes('node', Node::class);
        $resolver->setAllowedTypes('nodeName', ['string', 'null']);
    }
}
