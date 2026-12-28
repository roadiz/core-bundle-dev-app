<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\Tests\Serializer\Enricher;

use PHPUnit\Framework\TestCase;
use RZ\Roadiz\CoreBundle\Entity\CustomForm;
use RZ\Roadiz\CoreBundle\Entity\CustomFormTranslation;
use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\Serializer\Enricher\CustomFormEnricher;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A custom form is normalized in the context translation (a node-source one, or the request one), with the default
 * translation values as fallback.
 */
final class CustomFormEnricherTest extends TestCase
{
    public function testNameAndDescriptionFollowTheContextTranslation(): void
    {
        $customForm = (new CustomForm())->setDisplayName('Contact')->setDescription('Écrivez-nous');
        $english = (new Translation())->setLocale('en');
        (new CustomFormTranslation($customForm, $english))->setDisplayName('Contact us');
        $enricher = new CustomFormEnricher($this->createMock(UrlGeneratorInterface::class));

        $default = $enricher->enrich([], $customForm, 'json', []);
        self::assertSame(['Contact', 'Écrivez-nous', 'contact'], [$default['name'], $default['description'], $default['slug']]);

        $translated = $enricher->enrich([], $customForm, 'json', ['translation' => $english]);
        self::assertSame(['Contact us', 'Écrivez-nous', 'contact'], [$translated['name'], $translated['description'], $translated['slug']]);
    }

    public function testSuccessMessageFollowsTheContextTranslationWhenNormalized(): void
    {
        $customForm = (new CustomForm())->setSuccessMessage('Merci');
        $english = (new Translation())->setLocale('en');
        (new CustomFormTranslation($customForm, $english))->setSuccessMessage('Thanks');
        $enricher = new CustomFormEnricher($this->createMock(UrlGeneratorInterface::class));

        self::assertArrayNotHasKey('successMessage', $enricher->enrich([], $customForm, 'json', ['translation' => $english]), 'not in the groups');
        self::assertSame('Thanks', $enricher->enrich(['successMessage' => 'Merci'], $customForm, 'json', ['translation' => $english])['successMessage']);
        self::assertSame('Merci', $enricher->enrich(['successMessage' => 'Merci'], $customForm, 'json', [])['successMessage']);
    }
}
