<?php

namespace PhasmoConfig\Console;

use App\Models\Server;
use Illuminate\Console\Command;
use PhasmoConfig\Services\RemoteConfigFile;
use PhasmoConfig\Support\Access;
use PhasmoConfig\Support\OfflineCopy;
use PhasmoConfig\Support\OfflineTick;

/** Sends changes that waited for an offline server, and keeps the copies fresh. Scheduled once a minute. */
class OfflineTickCommand extends Command
{
    protected $signature = 'phasmophobia-config:offline-tick';

    protected $description = 'Sends settings that waited for an offline Phasmophobia server and refreshes the offline copies';

    public static function hasWork(): bool
    {
        $copy = app(OfflineCopy::class);

        return $copy->enabled() || $copy->uuids() !== [];
    }

    public function handle(OfflineTick $tick): int
    {
        $tick->tidy();
        $servers = Server::query()->with(['egg', 'node'])->get()->filter(fn (Server $s) => Access::isPhasmoServer($s));
        $refresh = function (Server $server): array {
            $file = new RemoteConfigFile($server);
            foreach ($file->paths() as $path) {
                $file->readRaw($path);
            }

            return $file->paths();
        };
        foreach ($tick->run($servers, $refresh, 'Players see the change the next time the game asks.') as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
