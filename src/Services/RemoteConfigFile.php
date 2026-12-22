<?php

namespace PhasmoConfig\Services;

use App\Models\Server;
use PhasmoConfig\Support\OfflineFiles;

/**
 * remote-config.json, badges.json and badge-unlocks.json of one Phasmophobia server, through the Wings file API.
 * JSON is decoded to objects (not arrays) so that an empty {} is written back as {} and not as [].
 */
final class RemoteConfigFile
{
    private const CONTAINER_ROOT = '/home/container';

    public const MAX_BYTES = 8_000_000;

    public const BACKUP_DIR = 'remote-config-backups';

    private OfflineFiles $files;

    public function __construct(private Server $server)
    {
        $this->files = app(OfflineFiles::class);
    }

    /** The files worth a copy for when the server is offline. */
    public static function isSettingsFile(string $path): bool
    {
        return preg_match('/\.json$/i', $path) === 1 && ! str_starts_with($path, self::BACKUP_DIR . '/');
    }

    /** @return list<string> every file the page reads */
    public function paths(): array
    {
        $dir = ltrim($this->dataDir() . '/', '/');

        return [$this->path(), $dir . 'badges.json', $dir . 'badge-unlocks.json'];
    }

    /** remote-config.json's path inside the server's files, from the REMOTE_CONFIG variable. */
    public function path(): string
    {
        return $this->serverPath($this->variable('REMOTE_CONFIG') ?? self::CONTAINER_ROOT . '/remote-config.json');
    }

    /** Folder that holds badges.json and badge-unlocks.json, from the DATA_DIR variable. */
    public function dataDir(): string
    {
        return $this->serverPath($this->variable('DATA_DIR') ?? self::CONTAINER_ROOT);
    }

    /** @return string|null the file's text, or null when it does not exist yet */
    public function readRaw(?string $path = null): ?string
    {
        return $this->files->read($this->server, $path ?? $this->path());
    }

    /** Decodes JSON text to an object tree; throws \JsonException with a readable message. */
    public static function decode(string $raw): object
    {
        $tree = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        if (! is_object($tree)) {
            throw new \JsonException('The file must hold a JSON object ({ ... }).');
        }

        return $tree;
    }

    /** Pretty JSON with 2-space indent, like the server's own file. Floats keep their ".0". */
    public static function encode(mixed $value): string
    {
        $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

        // json_encode escapes newlines inside strings, so leading spaces on a line are always indentation.
        return preg_replace_callback('/^(?: {4})+/m', fn ($m) => str_repeat('  ', intdiv(strlen($m[0]), 4)), $json) . "\n";
    }

    /** Writes remote-config.json, first copying the current file to the backup folder. */
    public function write(string $raw): void
    {
        self::decode($raw);

        $current = $this->readRaw();
        if ($current !== null && $current !== $raw && ! $this->files->needsCopy($this->server)) { // the sync keeps its own backup
            $this->backUp($current);
        }

        $this->files->write($this->server, $this->path(), $raw);
    }

    public function backUp(string $current): void
    {
        $this->files->put($this->server, self::BACKUP_DIR . '/remote-config-' . now('UTC')->format('Ymd-His') . '.json', $current);
        $this->pruneBackups();
    }

    /** @return list<string> backup file names, newest first */
    public function backups(): array
    {
        try {
            $list = $this->files->list($this->server, self::BACKUP_DIR);
        } catch (\Throwable) {
            return [];
        }

        $names = [];
        foreach ($list as $item) {
            $name = (string) ($item['name'] ?? '');
            if (($item['file'] ?? $item['is_file'] ?? true) && preg_match('/^remote-config-\d{8}-\d{6}\.json$/', $name)) {
                $names[] = $name;
            }
        }
        rsort($names);

        return $names;
    }

    public function readBackup(string $name): ?string
    {
        if (! preg_match('/^remote-config-\d{8}-\d{6}\.json$/', $name)) {
            return null;
        }

        return $this->readRaw(self::BACKUP_DIR . '/' . $name);
    }

    private function pruneBackups(): void
    {
        $keep = max(1, (int) config('phasmophobia-config.backups_kept', 20));
        $old = array_slice($this->backups(), $keep);
        if ($old !== []) {
            try {
                $this->files->drop($this->server, self::BACKUP_DIR, $old);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** The bundled default remote-config.json (the one the server image ships with). */
    public static function defaults(): string
    {
        return (string) file_get_contents(plugin_path('phasmophobia-config', 'resources/defaults/remote-config.json'));
    }

    /** @return array<string, list<string>> player id => badges earned on this server */
    public function earnedBadges(): array
    {
        $raw = $this->readRaw($this->dataDir() . '/badges.json');
        $data = $raw === null ? null : json_decode($raw, true);
        if (! is_array($data)) {
            return [];
        }

        $out = [];
        foreach ($data as $player => $badges) {
            $out[(string) $player] = array_values(array_filter((array) $badges, 'is_string'));
        }

        return $out;
    }

    /** @return array{allPlayers: bool, badges: list<string>} */
    public function badgeUnlocks(): array
    {
        $raw = $this->readRaw($this->dataDir() . '/badge-unlocks.json');
        $data = $raw === null ? null : json_decode($raw, true);

        return [
            'allPlayers' => (bool) ($data['allPlayers'] ?? false),
            'badges' => array_values(array_filter((array) ($data['badges'] ?? []), 'is_string')),
        ];
    }

    /** @param list<string> $badges */
    public function writeBadgeUnlocks(bool $allPlayers, array $badges): void
    {
        $this->files->write($this->server, $this->dataDir() . '/badge-unlocks.json', self::encode([
            'allPlayers' => $allPlayers,
            'badges' => array_values($badges),
        ]));
    }

    private function variable(string $name): ?string
    {
        $variable = $this->server->variables()->where('env_variable', $name)->first();
        $value = $variable ? ($variable->server_value ?? $variable->default_value) : null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** Container path (/home/container/x) to a path in the server's files (x). Refuses anything outside them. */
    private function serverPath(string $containerPath): string
    {
        $path = '/' . trim(str_replace('\\', '/', $containerPath), '/');
        if ($path !== self::CONTAINER_ROOT && ! str_starts_with($path, self::CONTAINER_ROOT . '/')) {
            throw new \RuntimeException("$containerPath is outside the server's files (" . self::CONTAINER_ROOT . ').');
        }
        if (str_contains($path, '/../') || str_ends_with($path, '/..')) {
            throw new \RuntimeException("$containerPath is not a valid path.");
        }

        return ltrim(substr($path, strlen(self::CONTAINER_ROOT)), '/');
    }
}
