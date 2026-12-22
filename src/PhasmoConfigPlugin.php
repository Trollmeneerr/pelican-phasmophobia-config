<?php

namespace PhasmoConfig;

use Filament\Contracts\Plugin;
use Filament\Panel;
use Filament\View\PanelsRenderHook;
use PhasmoConfig\Filament\Server\Pages\PhasmoConfigPage;
use PhasmoConfig\Support\LabeledActions;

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
            $panel->renderHook(PanelsRenderHook::HEAD_END, fn () => LabeledActions::styles());
        }
    }

    public function boot(Panel $panel): void {}
}
