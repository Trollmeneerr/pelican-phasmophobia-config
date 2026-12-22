<?php

declare(strict_types=1);

/** Offline copies and waiting changes of the Phasmophobia page. Only runs on a local sqlite test panel (server 30). */
chdir('/var/www/html');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (config('app.env') !== 'local' || config('database.default') !== 'sqlite') {
    exit("Refusing to run outside a local test panel.\n");
}

use App\Models\Server;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PhasmoConfig\Filament\Server\Pages\PhasmoConfigPage;
use PhasmoConfig\Services\RemoteConfigFile;
use PhasmoConfig\Support\OfflineCopy;
use PhasmoConfig\Support\OfflineSync;

$bad = 0;
function ok(string $what, bool $pass): void
{
    global $bad;
    echo($pass ? 'ok   ' : 'FAIL ') . $what . "\n";
    $bad += $pass ? 0 : 1;
}
function fresh(): Server
{
    app(OfflineCopy::class)->flush();
    app()->forgetScopedInstances();
    Cache::flush();
    config(['phasmophobia-config.offline_copy' => true]);
    auth()->login(User::first());
    $server = Server::findOrFail(30);
    Filament::setCurrentPanel(Filament::getPanel('server'));
    Filament::setTenant($server, true);

    return $server;
}
function node(bool $up): void
{
    DB::table('nodes')->update(['daemon_connect' => $up ? 8080 : 8999]);
}
function tick(): string
{
    fresh();
    Artisan::call('phasmophobia-config:offline-tick');

    return trim(Artisan::output());
}
function waiting(): array
{
    return app(OfflineSync::class)->items(fresh());
}
$uuid = Server::findOrFail(30)->uuid;
$dir = "/pelican-data/fakefs/{$uuid}/";
$file = $dir . 'remote-config.json';
$had = is_file($file) ? file_get_contents($file) : null;
$get = fn (string $key) => json_decode((string) file_get_contents($file))->configs->settings->{$key};
$set = function (string $key, mixed $value) use ($file): void {
    $t = RemoteConfigFile::decode((string) file_get_contents($file));
    $t->configs->settings->{$key} = $value;
    file_put_contents($file, RemoteConfigFile::encode($t));
};
$begin = function () use ($file, $uuid, $dir): void {
    node(true);
    app(OfflineCopy::class)->forget($uuid);
    @unlink($dir . 'badge-unlocks.json');
    file_put_contents($file, RemoteConfigFile::defaults());
};
Filament::setCurrentPanel(Filament::getPanel('server'));
Filament::getPanel('server')->boot();

$begin();
ok('the background run copies the files: ' . ($out = tick()), str_contains($out, 'copied 3'));
$original = file_get_contents($file);
node(false);
fresh();
$p = Livewire::test(PhasmoConfigPage::class);
ok('the page opens from the copy', str_contains($p->html(), 'Server offline, showing the copy') && $p->get('loadError') === null);
ok('raw editing and restoring are hidden', ! str_contains($p->html(), 'Edit raw JSON<') && ! str_contains($p->html(), 'Reset to defaults'));
$p->set('data.general.EventRewardMultiplier', 3)->set('data.badges.allPlayers', true)->call('save');
ok('nothing reached the server', file_get_contents($file) === $original && ! is_file($dir . 'badge-unlocks.json'));
ok('both files wait: ' . implode(', ', array_column(waiting(), 'label')), count(waiting()) === 2);
echo '     ' . implode(' | ', array_merge(...array_values(array_column(waiting(), 'lines')))) . "\n";
fresh();
ok('reopening shows the change', (float) Livewire::test(PhasmoConfigPage::class)->get('data.general.EventRewardMultiplier') === 3.0);
$set('HolidayStageThreeTargetScore', 123);
node(true);
echo '     ' . tick() . "\n";
ok('sent, with the server\'s own change kept', (float) $get('EventRewardMultiplier') === 3.0 && $get('HolidayStageThreeTargetScore') === 123);
ok('badges arrived', json_decode((string) @file_get_contents($dir . 'badge-unlocks.json'))?->allPlayers === true);
ok('nothing waits, and a backup was made', waiting() === [] && glob($dir . 'remote-config-backups/*.json') !== []);
$a = json_decode($original);
$b = json_decode((string) file_get_contents($file));
unset($a->configs->settings->EventRewardMultiplier, $b->configs->settings->EventRewardMultiplier, $a->configs->settings->HolidayStageThreeTargetScore, $b->configs->settings->HolidayStageThreeTargetScore);
ok('every other setting is the same, {} and [] included', json_encode($a) === json_encode($b));

node(false);
fresh();
Livewire::test(PhasmoConfigPage::class)->set('data.general.EventRewardMultiplier', 5)->set('data.general.XboxCrossPlay', false)->call('save');
$set('EventRewardMultiplier', 9);
node(true);
tick();
$item = array_values(waiting())[0];
ok('changed in both places: kept, asked, the rest sent: ' . implode('|', $item['lines']), $item['clash'] && (float) $get('EventRewardMultiplier') === 9.0 && $get('XboxCrossPlay') === false);
app(OfflineSync::class)->prefer(Server::find(30), (string) array_key_first(waiting()), 'mine', 1);
tick();
ok('choosing mine sends it', (float) $get('EventRewardMultiplier') === 5.0 && waiting() === []);

fresh();
$p = Livewire::test(PhasmoConfigPage::class);
node(false);
fresh();
$p->set('data.general.EventRewardMultiplier', 6)->call('save');
node(true);
fresh();
Livewire::test(PhasmoConfigPage::class);
ok('opening the page sends what waits', (float) $get('EventRewardMultiplier') === 6.0 && waiting() === []);
fresh();
Livewire::test(PhasmoConfigPage::class)->set('data.general.EventRewardMultiplier', 7)->call('save');
ok('a normal online save still works', (float) $get('EventRewardMultiplier') === 7.0 && waiting() === []);

$begin();
$had === null ? unlink($file) : file_put_contents($file, $had);
echo $bad === 0 ? "All OfflineTest checks passed.\n" : "{$bad} FAILED\n";
exit($bad === 0 ? 0 : 1);
