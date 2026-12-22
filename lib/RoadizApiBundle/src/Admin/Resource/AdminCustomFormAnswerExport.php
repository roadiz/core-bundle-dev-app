<?php

declare(strict_types=1);

namespace RZ\Roadiz\ApiBundle\Admin\Resource;

use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use Symfony\Component\Serializer\Attribute\Ignore;

/**
 * The CSV export of the answers of a custom form (`/api/admin/custom_forms/{id}/answers/export`), voted with
 * CustomFormAnswerVoter::EXPORT_ANSWERS on the custom form. Never serialized: its processor streams the file.
 *
 * @internal
 */
final readonly class AdminCustomFormAnswerExport implements AdminResourceInterface
{
    public function __construct(
        private CustomForm $customForm,
        public int $id,
    ) {
    }

    #[\Override]
    #[Ignore]
    public function getEntity(): CustomForm
    {
        return $this->customForm;
    }
}
