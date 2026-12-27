<?php

declare(strict_types=1);

namespace Netgen\Bundle\LayoutsBundle\EventListener\HttpCache;

use Netgen\Layouts\Persistence\Storage\StorageSelector;
use Netgen\Layouts\Utils\BackwardsCompatibility\MainRequestEventTrait;
use Netgen\Layouts\View\View\BlockViewInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Shortens the time for which shared caches keep the pages made with layouts of Exponential.
 *
 * Exponential does not know about the cache in front of the platform, so its changes can not purge the pages.
 */
final class ExponentialMaxAgeListener implements EventSubscriberInterface
{
    use MainRequestEventTrait;

    private const LAYOUT_ATTRIBUTES = ['nglLayoutView', 'nglOverrideLayoutView', 'nglExceptionLayoutView'];

    private StorageSelector $storageSelector;

    private ?int $maxAge;

    /**
     * @param array<string, mixed> $httpCacheConfig
     */
    public function __construct(StorageSelector $storageSelector, array $httpCacheConfig)
    {
        $this->storageSelector = $storageSelector;
        $this->maxAge = $httpCacheConfig['exponential_max_age'] ?? null;
    }

    public static function getSubscribedEvents(): array
    {
        // After the listeners which set the lifetime, and before the one which makes the pages with a session private
        return [KernelEvents::RESPONSE => ['onKernelResponse', -20]];
    }

    /**
     * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
     */
    public function onKernelResponse($event): void
    {
        if ($this->maxAge === null || !$this->isMainRequest($event)) {
            return;
        }

        $response = $event->getResponse();

        // Shared caches use the "max-age" directive too if there is no "s-maxage"
        if ($response->headers->hasCacheControlDirective('private') || ($response->getMaxAge() ?? 0) <= $this->maxAge) {
            return;
        }

        $attributes = $event->getRequest()->attributes;

        // The attribute is set to false if there is no layout for the page, which can change in Exponential as well
        $usesLayouts = $attributes->get('nglView') instanceof BlockViewInterface;
        foreach (self::LAYOUT_ATTRIBUTES as $attributeName) {
            $usesLayouts = $usesLayouts || $attributes->has($attributeName);
        }

        if ($usesLayouts && $this->storageSelector->useExponential()) {
            $response->setSharedMaxAge($this->maxAge);
        }
    }
}
