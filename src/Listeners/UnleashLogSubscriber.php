<?php

namespace JWebb\Unleash\Listeners;

use Illuminate\Support\Facades\Log;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Unleash\Client\Event\FeatureToggleNotFoundEvent;
use Unleash\Client\Event\FetchingDataFailedEvent;
use Unleash\Client\Event\UnleashEvents;

/**
 * Makes the SDK's silent fallbacks visible: a failed fetch falls back to the stale flag list or the
 * bootstrap, and an unknown feature evaluates to the default.
 */
class UnleashLogSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            UnleashEvents::FETCHING_DATA_FAILED => 'onFetchingDataFailed',
            UnleashEvents::FEATURE_TOGGLE_NOT_FOUND => 'onFeatureToggleNotFound',
        ];
    }

    public function onFetchingDataFailed(FetchingDataFailedEvent $event): void
    {
        Log::channel(config('unleash.log_channel'))->error('Unleash: fetching features failed', [
            'exception' => $event->getException(),
        ]);
    }

    public function onFeatureToggleNotFound(FeatureToggleNotFoundEvent $event): void
    {
        // An unknown feature is not an error by itself: it may not exist yet, or no longer.
        Log::channel(config('unleash.log_channel'))->info('Unleash: feature not found', [
            'feature' => $event->getFeatureName(),
        ]);
    }
}
