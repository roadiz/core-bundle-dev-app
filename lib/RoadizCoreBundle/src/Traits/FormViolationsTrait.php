<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Traits;

use RZ\Roadiz\CoreBundle\Effect\CheckResult;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;

/**
 * This trait MUST be used in Controllers ONLY.
 */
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
            // A path into a map (choiceLabels[key]) is shown on the map field.
            $field = explode('[', $violation->getPropertyPath(), 2)[0];
            $target = '' !== $field && $form->has($field) ? $form->get($field) : $form;
            // As the validator does: a repeated password shows its errors on its first input.
            $mapped = $target->getConfig()->getOption('error_mapping')['.'] ?? null;
            if (\is_string($mapped) && $target->has($mapped)) {
                $target = $target->get($mapped);
            }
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
