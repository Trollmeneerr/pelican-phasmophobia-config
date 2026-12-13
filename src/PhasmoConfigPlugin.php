<?php

namespace PhasmoConfig;

use Filament\Contracts\Plugin;
use Filament\Panel;
use PhasmoConfig\Filament\Server\Pages\PhasmoConfigPage;

class PhasmoConfigPlugin implements Plugin
{
    public function getId(): string
    {
        return 'phasmophobia-config';
    }

    public function register(Panel $panel): void
    {
        if ($panel->getId() === 'server') {
            $panel->pages([PhasmoConfigPage::class]);
        }
    }

    public function boot(Panel $panel): void {}
}
