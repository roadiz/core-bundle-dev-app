<?php

declare(strict_types=1);

namespace RZ\Roadiz\EntityGenerator\Field;

use Nette\PhpGenerator\ClassType;
use Nette\PhpGenerator\Literal;
use Nette\PhpGenerator\PhpNamespace;
use Nette\PhpGenerator\Property;

final class ManyToOneFieldGenerator extends AbstractConfigurableFieldGenerator
{
    #[\Override]
    protected function addFieldAttributes(Property $property, PhpNamespace $namespace, bool $exclude = false): self
    {
        parent::addFieldAttributes($property, $namespace, $exclude);

        /*
         * Many Users have One Address.
         * #[ORM\ManyToOne(targetEntity="Address", inversedBy="users")]
         * #[ORM\JoinColumn(name="address_id", referencedColumnName="id", onDelete="SET NULL")]
         */
        $ormParams = [
            'name' => $this->field->getName().'_id',
            'referencedColumnName' => 'id',
            'onDelete' => 'SET NULL',
        ];
        $attributeOptions = [
            'targetEntity' => new Literal($this->getFullyQualifiedClassName().'::class'),
        ];
        $inversedBy = $this->configuration['inversedBy'] ?? $this->configuration['inversed_by'] ?? null;
        if (is_string($inversedBy) && '' !== $inversedBy) {
            $attributeOptions['inversedBy'] = $inversedBy;
        }
        $property->addAttribute(\Doctrine\ORM\Mapping\ManyToOne::class, $attributeOptions);
        $property->addAttribute(\Doctrine\ORM\Mapping\JoinColumn::class, $ormParams);

        if (true === $this->options['use_api_platform_filters'] && $this->isFilterable()) {
            $property->addAttribute(\ApiPlatform\Metadata\ApiFilter::class, [
                0 => new Literal($namespace->simplifyName(\ApiPlatform\Doctrine\Orm\Filter\SearchFilter::class).'::class'),
                'strategy' => 'exact',
            ]);
        }

        $this->addSerializationAttributes($property);

        return $this;
    }

    #[\Override]
    public function addFieldAnnotation(Property $property): self
    {
        $this->addFieldAutodoc($property);

        return $this;
    }

    #[\Override]
    protected function getFieldTypeDeclaration(): string
    {
        return '?'.$this->getFullyQualifiedClassName();
    }

    #[\Override]
    protected function getFieldDefaultValueDeclaration(): Literal
    {
        return new Literal('null');
    }

    #[\Override]
    public function addFieldGetter(ClassType $classType, PhpNamespace $namespace): self
    {
        $classType->addMethod($this->field->getGetterName())
            ->setReturnType($this->getFieldTypeDeclaration())
            ->setPublic()
            ->setBody(<<<PHP
return \$this->{$this->field->getVarName()};
PHP
            );

        return $this;
    }

    #[\Override]
    public function addFieldSetter(ClassType $classType): self
    {
        $setter = $classType->addMethod($this->field->getSetterName())
            ->setReturnType('static')
            ->addComment('@return $this')
            ->setPublic();
        $setter->addParameter($this->field->getVarName())
            ->setType($this->getFieldTypeDeclaration())
            ->setNullable();

        $setter->setBody(<<<PHP
\$this->{$this->field->getVarName()} = \${$this->field->getVarName()};
return \$this;
PHP
        );

        return $this;
    }
}
