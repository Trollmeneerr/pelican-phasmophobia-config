<?php

namespace PhasmoConfig\Services;

use App\Models\Server;
use App\Models\User;
use PhasmoConfig\Support\Access;
use PhasmoConfig\Support\OfflineSync;

/** How the Phasmophobia JSON files are compared and sent after a server was offline. */
class PhasmoOfflineSync extends OfflineSync
{
    protected function group(string $path): array
    {
        return basename($path) === 'badge-unlocks.json' ? ['badges', 'Badges for everyone'] : ["config:{$path}", 'Phasmophobia config'];
    }

    protected function settings(string $path, string $content): ?array
    {
        return self::flatten(RemoteConfigFile::decode($content));
    }

    protected function copySettings(string $path, string $to, array $keys, string $from): string
    {
        $source = RemoteConfigFile::decode($from);
        $data = RemoteConfigFile::decode($to);
        foreach ($keys as $key) {
            $steps = explode("\0", (string) $key);
            $last = array_pop($steps);
            $have = $source;
            $slot = $data;
            foreach ($steps as $step) {
                $have = $have instanceof \stdClass ? ($have->{$step} ?? null) : null;
                if (! ($slot->{$step} ?? null) instanceof \stdClass) {
                    $slot->{$step} = new \stdClass();
                }
                $slot = $slot->{$step};
            }
            if ($have instanceof \stdClass && property_exists($have, $last)) {
                $slot->{$last} = $have->{$last};
            } else {
                unset($slot->{$last});
            }
        }

        return RemoteConfigFile::encode($data);
    }

    protected function settingLabel(string $key): string
    {
        return str_replace("\0", ' › ', (string) preg_replace('/^configs\0settings\0/', '', $key));
    }

    /** @return array<string, string> lists (event tasks, map rotation) count as one setting */
    private static function flatten(object $tree, string $prefix = ''): array
    {
        $out = [];
        foreach (get_object_vars($tree) as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . "\0" . $key;
            if ($value instanceof \stdClass && get_object_vars($value) !== []) {
                $out += self::flatten($value, $path);
            } else {
                // 5 and 5.0 are the same setting, so the fraction is not kept here.
                $out[$path] = is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        return $out;
    }

    protected function backUp(Server $server, string $path, string $content): void
    {
        $file = new RemoteConfigFile($server);
        if ($path === $file->path()) {
            $file->backUp($content);
        }
    }

    protected function mayWrite(Server $server, User $user): bool
    {
        return Access::allows($server, $user, ['file.create', 'file.update']);
    }
}
