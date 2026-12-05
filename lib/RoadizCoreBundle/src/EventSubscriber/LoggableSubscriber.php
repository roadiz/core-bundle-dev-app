<?php

declare(strict_types=1);

namespace RZ\Roadiz\CoreBundle\EventSubscriber;

use RZ\Roadiz\CoreBundle\Doctrine\Loggable\LoggableListener;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * @deprecated since 2.3.57, the loggable listener reads the current user at flush time
 *             (RZ\Roadiz\CoreBundle\Doctrine\Loggable\LoggableListener). Will be removed in 3.0.
 */
final class LoggableSubscriber implements EventSubscriberInterface
{
    /**
     * Former arguments (LoggableListener, Security) are still accepted and ignored.
     */
    public function __construct()
    {
        trigger_deprecation(
            'roadiz/core-bundle',
            '2.3.57',
            'The "%s" class is deprecated, "%s" reads the current user at flush time.',
            self::class,
            LoggableListener::class
        );
    }

    public function onKernelRequest(RequestEvent $event): void
    {
    }

    /**
     * No subscribed event anymore: the class is only instantiated by code that still references it.
     */
    public static function getSubscribedEvents(): array
    {
        return [];
    }
}
