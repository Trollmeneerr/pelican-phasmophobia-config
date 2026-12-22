<?php

namespace PhasmoConfig;

use App\Contracts\Plugins\HasPluginSettings;
use App\Traits\EnvironmentWriterTrait;
use Filament\Contracts\Plugin;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\View\PanelsRenderHook;
use PhasmoConfig\Filament\Server\Pages\PhasmoConfigPage;
use PhasmoConfig\Support\LabeledActions;
use PhasmoConfig\Support\OfflineCopy;
use PhasmoConfig\Support\OfflineTick;

class PhasmoConfigPlugin implements HasPluginSettings, Plugin
{
    use EnvironmentWriterTrait;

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

    public function getSettingsForm(): array
    {
        return [
            Toggle::make('offline_copy')
                ->label('Keep a copy for when servers are offline')
                ->helperText('For every Phasmophobia server on this panel. The page then opens from the copy while a server is offline, and saved changes are sent once it is back. A copy is made the first time a server is online, and is stored encrypted.'),
        ];
    }

    public function getSettingsFormData(): array
    {
        return ['offline_copy' => (bool) config('phasmophobia-config.offline_copy')];
    }

    public function saveSettings(array $data): void
    {
        $offline = (bool) ($data['offline_copy'] ?? false);
        if ($offline !== (bool) config('phasmophobia-config.offline_copy')) {
            if (! $offline && ($n = app(OfflineCopy::class)->serversWaiting()) > 0) {
                Notification::make()->title('Offline copies stay on')->body("{$n} server(s) still have changes waiting. Send or cancel those first, then turn this off.")->warning()->persistent()->send();

                return;
            }
            $this->writeToEnvironment(['PHASMO_OFFLINE_COPY' => $offline ? 'true' : 'false']);
            config(['phasmophobia-config.offline_copy' => $offline]);
            app(OfflineTick::class)->tidy();
        }

        Notification::make()->title('Settings saved')->success()->send();
    }
}
