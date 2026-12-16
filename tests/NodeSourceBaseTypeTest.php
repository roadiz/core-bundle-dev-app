<?php

declare(strict_types=1);

namespace App\Tests;

use RZ\Roadiz\CoreBundle\Entity\Translation;
use RZ\Roadiz\CoreBundle\NodeSource\NodesSourcesInput;
use RZ\Roadiz\RozierBundle\Form\NodeSource\NodeSourceBaseType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

final class NodeSourceBaseTypeTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{?string, ?string, bool}>
     */
    public static function provideDates(): iterable
    {
        yield 'unpublished after published' => ['2026-01-01', '2026-01-02', true];
        yield 'unpublished before published' => ['2026-01-02', '2026-01-01', false];
        yield 'same date' => ['2026-01-01', '2026-01-01', false];
        yield 'never unpublished' => ['2026-01-01', null, true];
        yield 'not published yet' => [null, '2026-01-01', true];
    }

    /**
     * @dataProvider provideDates
     */
    public function testUnpublishedAtMustBeAfterPublishedAt(?string $publishedAt, ?string $unpublishedAt, bool $valid): void
    {
        $form = $this->createForm(publishable: true);
        $form->submit([
            'title' => 'Test',
            'publishedAt' => $this->dateTimeInput($publishedAt),
            'unpublishedAt' => $this->dateTimeInput($unpublishedAt),
        ]);

        $this->assertSame($valid, $form->isValid());
        $this->assertCount($valid ? 0 : 1, $form->get('unpublishedAt')->getErrors());
    }

    public function testUnpublishableOnlyNodeTypeIsValid(): void
    {
        $form = $this->createForm(publishable: false);
        $form->submit([
            'title' => 'Test',
            'unpublishedAt' => $this->dateTimeInput('2026-01-01'),
        ]);

        $this->assertTrue($form->isValid());
    }

    private function createForm(bool $publishable): FormInterface
    {
        /** @var FormFactoryInterface $formFactory */
        $formFactory = self::getContainer()->get(FormFactoryInterface::class);

        return $formFactory->create(NodeSourceBaseType::class, new NodesSourcesInput(), [
            'translation' => (new Translation())->setLocale('en')->setName('English'),
            'publishable' => $publishable,
            'unpublishable' => true,
            'inherit_data' => false,
            'csrf_protection' => false,
        ]);
    }

    /**
     * @return array{date: string, time: array{hour: string, minute: string}}
     */
    private function dateTimeInput(?string $date): array
    {
        return [
            'date' => $date ?? '',
            'time' => null === $date ? ['hour' => '', 'minute' => ''] : ['hour' => '10', 'minute' => '0'],
        ];
    }
}
