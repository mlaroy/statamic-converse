<?php

namespace Cascadia\StatamicConverse\Support;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecorder;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\App;
use Statamic\Facades\Blink;
use Statamic\Statamic;
use Statamic\Support\Blink as BlinkStore;

/**
 * Statamic keeps per-request lookups (blueprints, a collection's blueprint
 * for an entry and more) in Blink, an in-memory cache it expects to live for
 * one request. A queue worker is one long process, so without this a
 * blueprint edited after the worker started stays invisible to the bot until
 * the worker restarts. Each Converse job on a worker starts with a fresh one,
 * like a request would.
 */
class FreshStatamic
{
    public static function handle(JobProcessing $event): void
    {
        if (! Statamic::isWorker() || ! str_starts_with((string) $event->job->resolveName(), 'Laravel\\Converse\\')) {
            return;
        }

        static::reset();
    }

    public static function reset(): void
    {
        App::forgetInstance(BlinkStore::class);
        ApprovalAskers::reset();
        Blink::clearResolvedInstance(BlinkStore::class);

        // The change log's in-flight state lives on a singleton too.
        if (App::getFacadeRoot()->resolved(ChangeRecorder::class)) {
            App::make(ChangeRecorder::class)->reset();
        }
    }
}
