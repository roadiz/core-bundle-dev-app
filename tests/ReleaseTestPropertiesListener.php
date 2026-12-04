<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\Test;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\TestListener;
use PHPUnit\Framework\TestListenerDefaultImplementation;

/**
 * PHPUnit keeps every test case instance until the end of the run: a property
 * holding a KernelBrowser keeps its whole kernel alive, with its open
 * connections, until the run exhausts the file descriptors. Unsets the
 * properties declared by test classes once each test is done.
 */
// ponytail: PHPUnit 9 listener, port to an extension subscribing to Test\Finished on PHPUnit 10.
final class ReleaseTestPropertiesListener implements TestListener
{
    use TestListenerDefaultImplementation;

    #[\Override]
    public function endTest(Test $test, float $time): void
    {
        if (!$test instanceof TestCase) {
            return;
        }
        for ($class = new \ReflectionClass($test); false !== $class; $class = $class->getParentClass()) {
            if (str_starts_with($class->getName(), 'PHPUnit\\') || str_starts_with($class->getName(), 'Symfony\\')) {
                return;
            }
            foreach ($class->getProperties() as $property) {
                if ($property->isStatic() || $property->isReadOnly() || $property->getDeclaringClass()->getName() !== $class->getName()) {
                    continue;
                }
                $name = $property->getName();
                \Closure::bind(function () use ($name): void {
                    unset($this->{$name});
                }, $test, $class->getName())();
            }
        }
    }
}
