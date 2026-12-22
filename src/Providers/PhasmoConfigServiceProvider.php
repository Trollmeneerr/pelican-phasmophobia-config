<?php

namespace PhasmoConfig\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use PhasmoConfig\Console\OfflineTickCommand;
use PhasmoConfig\Services\PhasmoOfflineSync;
use PhasmoConfig\Services\RemoteConfigFile;
use PhasmoConfig\Support\OfflineCopy;
use PhasmoConfig\Support\OfflineFiles;
use PhasmoConfig\Support\OfflineSync;

class PhasmoConfigServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(OfflineCopy::class, fn () => new OfflineCopy('phasmophobia-config'));
        $this->app->scoped(OfflineFiles::class, fn ($app) => new OfflineFiles(
            $app->make(OfflineCopy::class),
            RemoteConfigFile::isSettingsFile(...),
            fn (string $dir) => false,
            RemoteConfigFile::isSettingsFile(...),
            RemoteConfigFile::MAX_BYTES,
        ));
        $this->app->scoped(OfflineSync::class, PhasmoOfflineSync::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([OfflineTickCommand::class]);
        }

        $this->app->booted(function (): void {
            $this->app->make(Schedule::class)
                ->command('phasmophobia-config:offline-tick')
                ->everyMinute()
                ->when(fn () => OfflineTickCommand::hasWork())
                ->withoutOverlapping(10)
                ->runInBackground();
        });
    }
}
