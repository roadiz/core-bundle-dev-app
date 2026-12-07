<?php

declare(strict_types=1);

namespace RZ\Roadiz\RozierBundle\Controller;

use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;

trait FormViolationsTrait
{
    /**
     * Adds the violations of an application service check to the form field named after their path, or to the form.
     *
     * @return bool whether the check is valid
     */
    private function addViolations(FormInterface $form, CheckResult $check): bool
    {
        foreach ($check->violations as $violation) {
            $field = $violation->getPropertyPath();
            $target = '' !== $field && $form->has($field) ? $form->get($field) : $form;
            $target->addError(new FormError(
                (string) $violation->getMessage(),
                $violation->getMessageTemplate(),
                $violation->getParameters(),
                $violation->getPlural(),
                $violation,
            ));
        }

        return $check->isValid();
    }
}
