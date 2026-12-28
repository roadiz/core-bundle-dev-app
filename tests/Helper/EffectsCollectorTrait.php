<?php

declare(strict_types=1);

namespace App\Tests\Helper;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Collects dispatched events and Messenger messages sent to an in-memory transport.
 *
 * Listeners live in the current kernel: with an API or browser client, call
 * `$client->disableReboot()` so the kernel is not rebooted between requests.
 */
trait EffectsCollectorTrait
{
    /**
     * @template T of object
     *
     * @param class-string<T> $eventClass
     *
     * @return \ArrayObject<int, T> filled as events are dispatched
     */
    protected static function collectEvents(string $eventClass): \ArrayObject
    {
        /** @var \ArrayObject<int, T> $events */
        $events = new \ArrayObject();
        static::getContainer()->get('event_dispatcher')->addListener(
            $eventClass,
            function (object $event) use ($events): void {
                $events[] = $event;
            }
        );

        return $events;
    }

    /**
     * Messages sent so far to an in-memory transport (`async` in test environment).
     *
     * @return list<object>
     */
    protected static function sentMessages(string $transport = 'async'): array
    {
        $inMemory = static::getContainer()->get('messenger.transport.'.$transport);
        static::assertInstanceOf(InMemoryTransport::class, $inMemory);

        return array_values(array_map(fn (Envelope $envelope) => $envelope->getMessage(), $inMemory->getSent()));
    }
}
