<?php

namespace Deegitalbe\LaravelTrustupIoTranslationsLoader\Listeners;

use Deegitalbe\LaravelTrustupIoTranslationsLoader\LaravelTrustupIoTranslations;

class ForgetDegradedTranslations
{

    public function handle(object $event): void
    {
        if ( ! LaravelTrustupIoTranslations::$servedDegradedTranslations ) {
            return;
        }

        LaravelTrustupIoTranslations::$servedDegradedTranslations = false;

        $container = $event->sandbox ?? app();
        $container->make('translator')->setLoaded([]);
    }
}
