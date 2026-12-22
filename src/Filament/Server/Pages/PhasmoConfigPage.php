<?php

namespace PhasmoConfig\Filament\Server\Pages;

use App\Models\Server;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\CodeEditor\Enums\Language;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use PhasmoConfig\Filament\Server\Pages\Concerns\ShowsOfflineState;
use PhasmoConfig\Services\RemoteConfigFile;
use PhasmoConfig\Support\Access;
use PhasmoConfig\Support\LabeledActions;
use PhasmoConfig\Support\OfflineException;

/**
 * One form over the Phasmophobia server's remote-config.json (read by the server on every request, so saves apply at
 * once) and badge-unlocks.json. Keys the form does not show are kept as they are.
 *
 * @property Schema $form
 */
class PhasmoConfigPage extends Page implements HasForms
{
    use InteractsWithForms;
    use ShowsOfflineState;

    protected string $view = 'phasmophobia-config::page';

    protected static ?string $slug = 'phasmo-config';

    protected static ?int $navigationSort = 40;

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-ghost';

    public ?array $data = [];

    public ?string $loadError = null;

    /** sha1 of remote-config.json as loaded: a save refuses to overwrite changes made elsewhere in the meantime. */
    public ?string $loadedHash = null;

    /** badge-unlocks.json as loaded, to only write it when it changed. */
    public array $loadedUnlocks = [];

    /** @var list<string> every badge name seen: earned on this server or handed out by the remote config */
    public array $knownBadges = [];

    public int $playersWithBadges = 0;

    /** @var list<string> */
    public array $knownMaps = [];

    private const EVENTS = ['Halloween' => 'Halloween', 'Holiday' => 'Holiday', 'Easter' => 'Easter'];

    private const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    private const STAGES = ['One', 'Two', 'Three'];

    private const OPAQUE = ['ChallengeTaskOverride', 'GhostTypeWeightOverride', 'player_information'];

    private const GENERAL_STRINGS = ['SteamGameVersion', 'XboxGameVersion', 'PlayStationGameVersion', 'ViveportGameVersion'];

    public static function getNavigationLabel(): string
    {
        return 'Phasmophobia Config';
    }

    public function getTitle(): string
    {
        return 'Phasmophobia Config';
    }

    public static function canAccess(): bool
    {
        $server = Filament::getTenant();

        return $server instanceof Server
            && ! $server->isInConflictState()
            && Access::isPhasmoServer($server)
            && Access::allows($server, auth()->user(), ['file.read-content']);
    }

    protected function server(): Server
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return $server;
    }

    protected function canWrite(): bool
    {
        return Access::allows($this->server(), auth()->user(), ['file.create', 'file.update']);
    }

    protected function file(): RemoteConfigFile
    {
        return new RemoteConfigFile($this->server());
    }

    public function mount(): void
    {
        $this->load();
    }

    /* ---------------------------------------------------------------- reading */

    public function load(): void
    {
        $this->loadError = null;
        $this->sendWaiting();
        try {
            $file = $this->file();
            $raw = $file->readRaw() ?? RemoteConfigFile::defaults();
            $tree = RemoteConfigFile::decode($raw);
            $earned = $file->earnedBadges();
            $unlocks = $file->badgeUnlocks();
        } catch (\Throwable $e) {
            if (! $e instanceof OfflineException) {
                report($e);
            }
            $this->loadError = $e instanceof OfflineException ? $e->getMessage() : ($e instanceof \JsonException
                ? 'remote-config.json is not valid JSON (' . $e->getMessage() . '). Fix it with "Edit raw JSON" or restore a backup.'
                : 'Could not read the server files (' . class_basename($e) . ': ' . $e->getMessage() . ').');
            $this->form->fill([]);
            $this->noteCopy();

            return;
        }

        $this->loadedHash = sha1($raw);
        $this->loadedUnlocks = $unlocks;
        $this->playersWithBadges = count($earned);

        $s = $this->settings($tree);
        $this->knownBadges = $this->collectBadges($s, $earned, $unlocks['badges']);
        $this->knownMaps = $this->collectMaps($s);

        $this->form->fill([
            'general' => $this->readGeneral($s),
            'event' => $this->readEvent($s->CurrentEvent ?? new \stdClass()),
            'seasonal' => $this->readSeasonal($s),
            'maps' => $this->readMaps($s),
            'twitch' => $this->readTwitch($s),
            'advanced' => $this->readAdvanced($s),
            'badges' => $unlocks,
        ]);
        $this->noteCopy();
    }

    protected function afterWaitingChanged(): void
    {
        $this->load();
    }

    protected function appliesWhen(): string
    {
        return 'Players see the change the next time the game asks.';
    }

    private function settings(object $tree): object
    {
        $tree->configs ??= new \stdClass();
        $tree->configs->settings ??= new \stdClass();

        return $tree->configs->settings;
    }

    private function readGeneral(object $s): array
    {
        $out = [
            'CurrentEventName' => (string) ($s->CurrentEventName ?? ''),
            'EventRewardMultiplier' => $s->EventRewardMultiplier ?? null,
            'PlayStationCrossPlay' => (bool) ($s->PlayStationCrossPlay ?? false),
            'XboxCrossPlay' => (bool) ($s->XboxCrossPlay ?? false),
            'SaveGeneratorVersion' => $s->SaveGeneratorVersion ?? null,
        ];
        foreach (self::GENERAL_STRINGS as $key) {
            $out[$key] = $s->$key ?? null;
        }

        return $out;
    }

    private function readEvent(object $e): array
    {
        $trophy = $e->Trophy ?? new \stdClass();
        $tasks = [];
        foreach ((array) ($e->Tasks ?? []) as $task) {
            $tasks[(string) Str::uuid()] = [
                '_orig' => json_encode($task, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
                'Id' => $task->Id ?? null,
                'Name' => $task->Name ?? '',
                'Kind' => $task->Kind ?? 'Community',
                'Type' => $task->Type ?? 'SeasonalEventPoints',
                'Threshold' => $task->Threshold ?? null,
                'RequiredCompleted' => array_map('strval', (array) ($task->RequiredCompleted ?? [])),
                'Metadata' => $this->stringMap($task->Metadata ?? null),
                'Rewards' => array_map(fn ($r) => ['Type' => $r->Type ?? 'Badge', 'RewardKey' => $r->RewardKey ?? ''], (array) ($task->Rewards ?? [])),
            ];
        }

        return [
            'Name' => $e->Name ?? '',
            'Id' => $e->Id ?? '',
            'SeasonalEvent' => $e->SeasonalEvent ?? null,
            'EndDate' => $this->isoToState($e->EndDate ?? null),
            'GlobalScoreKey' => $e->GlobalScoreKey ?? '',
            'DefaultMaxSubmittableScore' => $e->DefaultMaxSubmittableScore ?? null,
            'MaxSubmittableScoreOverrides' => $this->stringMap($e->MaxSubmittableScoreOverrides ?? null),
            'TrophyKey' => $trophy->TrophyKey ?? '',
            'PersonalScoreKey' => $trophy->PersonalScoreKey ?? '',
            'TrophyStages' => array_map('strval', (array) ($trophy->TrophyStages ?? [])),
            'TrophyProgressRequirements' => array_map('strval', (array) ($trophy->TrophyProgressRequirements ?? [])),
            'TrophyMetadata' => $this->stringMap($trophy->Metadata ?? null),
            'Tasks' => $tasks,
        ];
    }

    private function readSeasonal(object $s): array
    {
        $out = [];
        foreach (self::EVENTS as $event) {
            foreach (self::STAGES as $stage) {
                $key = "{$event}Stage{$stage}TargetScore";
                $out[$key] = $s->$key ?? null;
            }
            $key = "{$event}EventEndDate";
            $out[$key] = $this->unixToState($s->$key ?? null);
        }
        foreach (self::STAGES as $stage) {
            $key = "SeasonalEventTrophyLevel{$stage}Threshold";
            $out[$key] = $s->$key ?? null;
        }
        $out['SeasonalEventFoilBadgeThreshold'] = $s->SeasonalEventFoilBadgeThreshold ?? null;

        return $out;
    }

    private function readMaps(object $s): array
    {
        $rotation = $s->SeasonalEventMapRotation ?? new \stdClass();
        $out = [];
        foreach (self::DAYS as $day) {
            $out[$day] = array_values(array_map('strval', (array) ($rotation->$day ?? [])));
        }

        return $out;
    }

    private function readTwitch(object $s): array
    {
        $status = $s->TwitchDropsStatus ?? new \stdClass();
        $rewards = [];
        foreach ((array) ($s->TwitchDropRewards ?? []) as $dropId => $reward) {
            $rewards[(string) Str::uuid()] = ['DropId' => (string) $dropId, 'Type' => $reward->Type ?? 'Badge', 'Reward' => $reward->Reward ?? ''];
        }

        return [
            'Status' => $status->Status ?? null,
            'StartDate' => $this->isoToState($status->StartDate ?? null),
            'EndDate' => $this->isoToState($status->EndDate ?? null),
            'Rewards' => $rewards,
        ];
    }

    private function readAdvanced(object $s): array
    {
        $out = [];
        foreach (self::OPAQUE as $key) {
            $out[$key] = property_exists($s, $key) ? rtrim(RemoteConfigFile::encode($s->$key)) : '';
        }

        return $out;
    }

    /* ---------------------------------------------------------------- writing */

    /** Puts the form's values into the decoded file. Only keys the form knows are touched. */
    private function apply(array $state, object $tree): void
    {
        $s = $this->settings($tree);

        $g = $state['general'] ?? [];
        $s->CurrentEventName = (string) ($g['CurrentEventName'] ?? '');
        $this->put($s, 'EventRewardMultiplier', $this->float($g['EventRewardMultiplier'] ?? null));
        $s->PlayStationCrossPlay = (bool) ($g['PlayStationCrossPlay'] ?? false);
        $s->XboxCrossPlay = (bool) ($g['XboxCrossPlay'] ?? false);
        $this->put($s, 'SaveGeneratorVersion', $this->int($g['SaveGeneratorVersion'] ?? null));
        foreach (self::GENERAL_STRINGS as $key) {
            $this->put($s, $key, $this->str($g[$key] ?? null));
        }

        $s->CurrentEvent = $this->applyEvent($state['event'] ?? [], is_object($s->CurrentEvent ?? null) ? $s->CurrentEvent : new \stdClass());

        $seasonal = $state['seasonal'] ?? [];
        foreach (self::EVENTS as $event) {
            foreach (self::STAGES as $stage) {
                $key = "{$event}Stage{$stage}TargetScore";
                $this->put($s, $key, $this->int($seasonal[$key] ?? null));
            }
            $key = "{$event}EventEndDate";
            $this->put($s, $key, $this->stateToUnix($seasonal[$key] ?? null));
        }
        foreach (self::STAGES as $stage) {
            $key = "SeasonalEventTrophyLevel{$stage}Threshold";
            $this->put($s, $key, $this->int($seasonal[$key] ?? null));
        }
        $this->put($s, 'SeasonalEventFoilBadgeThreshold', $this->int($seasonal['SeasonalEventFoilBadgeThreshold'] ?? null));

        $rotation = is_object($s->SeasonalEventMapRotation ?? null) ? $s->SeasonalEventMapRotation : new \stdClass();
        foreach (self::DAYS as $day) {
            $rotation->$day = array_values(array_filter(array_map('trim', (array) ($state['maps'][$day] ?? [])), 'strlen'));
        }
        $s->SeasonalEventMapRotation = $rotation;

        $t = $state['twitch'] ?? [];
        $status = is_object($s->TwitchDropsStatus ?? null) ? $s->TwitchDropsStatus : new \stdClass();
        $this->put($status, 'Status', $this->int($t['Status'] ?? null));
        $this->put($status, 'StartDate', $this->stateToIso($t['StartDate'] ?? null));
        $this->put($status, 'EndDate', $this->stateToIso($t['EndDate'] ?? null));
        $s->TwitchDropsStatus = $status;
        $rewards = new \stdClass();
        foreach ((array) ($t['Rewards'] ?? []) as $row) {
            $id = trim((string) ($row['DropId'] ?? ''));
            if ($id !== '') {
                $rewards->$id = (object) ['Type' => (string) ($row['Type'] ?? 'Badge'), 'Reward' => trim((string) ($row['Reward'] ?? ''))];
            }
        }
        $s->TwitchDropRewards = $rewards;

        foreach (self::OPAQUE as $key) {
            $text = trim((string) ($state['advanced'][$key] ?? ''));
            if ($text !== '') {
                $s->$key = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
            }
        }
    }

    private function applyEvent(array $f, object $e): object
    {
        $this->put($e, 'DefaultMaxSubmittableScore', $this->int($f['DefaultMaxSubmittableScore'] ?? null));
        $this->put($e, 'Id', $this->str($f['Id'] ?? null));
        $this->put($e, 'Name', $this->str($f['Name'] ?? null));

        $trophy = is_object($e->Trophy ?? null) ? $e->Trophy : new \stdClass();
        $trophy->Metadata = $this->objectMap($f['TrophyMetadata'] ?? []);
        $trophy->TrophyStages = $this->ints($f['TrophyStages'] ?? []);
        $this->put($trophy, 'PersonalScoreKey', $this->str($f['PersonalScoreKey'] ?? null));
        $this->put($trophy, 'TrophyKey', $this->str($f['TrophyKey'] ?? null));
        $trophy->TrophyProgressRequirements = $this->ints($f['TrophyProgressRequirements'] ?? []);
        $e->Trophy = $trophy;

        $tasks = [];
        foreach ((array) ($f['Tasks'] ?? []) as $row) {
            $task = json_decode((string) ($row['_orig'] ?? ''), false);
            $task = is_object($task) ? $task : new \stdClass();
            $this->put($task, 'Id', $this->int($row['Id'] ?? null));
            $task->Metadata = $this->objectMap($row['Metadata'] ?? []);
            $this->put($task, 'Threshold', $this->int($row['Threshold'] ?? null));
            $task->Name = (string) ($row['Name'] ?? '');
            $task->RequiredCompleted = $this->ints($row['RequiredCompleted'] ?? []);
            $task->Rewards = array_values(array_map(
                fn ($r) => (object) ['Type' => (string) ($r['Type'] ?? 'Badge'), 'RewardKey' => trim((string) ($r['RewardKey'] ?? ''))],
                array_filter((array) ($row['Rewards'] ?? []), fn ($r) => trim((string) ($r['RewardKey'] ?? '')) !== '')
            ));
            $task->Kind = (string) ($row['Kind'] ?? 'Community');
            $task->Type = (string) ($row['Type'] ?? 'SeasonalEventPoints');
            $tasks[] = $task;
        }
        $e->Tasks = $tasks;

        $e->MaxSubmittableScoreOverrides = $this->objectMap($f['MaxSubmittableScoreOverrides'] ?? [], numeric: true);
        $this->put($e, 'EndDate', $this->stateToIso($f['EndDate'] ?? null));
        $this->put($e, 'GlobalScoreKey', $this->str($f['GlobalScoreKey'] ?? null));
        $this->put($e, 'SeasonalEvent', $this->str($f['SeasonalEvent'] ?? null));

        return $e;
    }

    public function save(): void
    {
        if (! $this->canWrite() || $this->loadError !== null) {
            return;
        }

        $state = $this->form->getState();
        $file = $this->file();
        $this->beforeSave();

        try {
            $current = $file->readRaw() ?? RemoteConfigFile::defaults();
            if ($this->loadedHash !== null && sha1($current) !== $this->loadedHash) {
                Notification::make()->title('Not saved')
                    ->body('remote-config.json was changed somewhere else since this page loaded. Reload to see those changes, then make yours again.')
                    ->danger()->persistent()->send();

                return;
            }

            $tree = RemoteConfigFile::decode($current);
            $this->apply($state, $tree);
            $new = RemoteConfigFile::encode($tree);
            $configChanged = $new !== RemoteConfigFile::encode(RemoteConfigFile::decode($current));
            if ($configChanged) {
                $file->write($new);
            }

            $badges = $state['badges'] ?? [];
            $unlocks = [
                'allPlayers' => (bool) ($badges['allPlayers'] ?? false),
                'badges' => array_values(array_unique(array_filter(array_map('trim', (array) ($badges['badges'] ?? [])), 'strlen'))),
            ];
            $badgesChanged = $unlocks !== $this->loadedUnlocks;
            if ($badgesChanged) {
                $file->writeBadgeUnlocks($unlocks['allPlayers'], $unlocks['badges']);
            }
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->title('Not saved')->body(class_basename($e) . ': ' . $e->getMessage())->danger()->persistent()->send();

            return;
        }

        if (($configChanged || $badgesChanged) && ! $this->reachedServer()) {
            $this->load();

            return;
        }

        Notification::make()
            ->title($configChanged || $badgesChanged ? 'Saved' : 'Nothing to save')
            ->body($configChanged || $badgesChanged ? 'The server reads these files on every request: players see the change the next time the game asks.' : null)
            ->success()->send();

        $this->load();
    }

    /* ---------------------------------------------------------------- form */

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->disabled(fn () => ! $this->canWrite())
            ->components([
                ...$this->offlineCallouts(),
                Callout::make("Can't read the config")
                    ->description(fn () => $this->loadError)
                    ->danger()
                    ->visible(fn () => $this->loadError !== null),
                Tabs::make('sections')
                    ->persistTabInQueryString()
                    ->visible(fn () => $this->loadError === null)
                    ->tabs([
                        $this->generalTab(),
                        $this->eventTab(),
                        $this->seasonalTab(),
                        $this->mapsTab(),
                        $this->twitchTab(),
                        $this->badgesTab(),
                        $this->advancedTab(),
                    ]),
            ]);
    }

    private function generalTab(): Tab
    {
        return Tab::make('General')->icon('tabler-settings')->schema([
            Section::make('Event')->columns(2)->schema([
                Select::make('general.CurrentEventName')
                    ->label('Active event')
                    ->options(fn (Get $get) => ['' => 'None'] + self::EVENTS + $this->extraOption((string) $get('general.CurrentEventName'), self::EVENTS))
                    ->selectablePlaceholder(false)
                    ->helperText('Which seasonal event the game shows. Edit its details on the "Current event" tab.'),
                TextInput::make('general.EventRewardMultiplier')
                    ->label('Event reward multiplier')
                    ->numeric()->step(0.1)->minValue(0)
                    ->helperText('0 = the normal rewards.'),
            ]),
            Section::make('Crossplay')->columns(2)->schema([
                Toggle::make('general.XboxCrossPlay')->label('Xbox crossplay'),
                Toggle::make('general.PlayStationCrossPlay')->label('PlayStation crossplay'),
            ]),
            Section::make('Game versions')
                ->description('The version each platform must run. Players on another version are told to update.')
                ->columns(2)
                ->schema([
                    TextInput::make('general.SteamGameVersion')->label('Steam'),
                    TextInput::make('general.XboxGameVersion')->label('Xbox'),
                    TextInput::make('general.PlayStationGameVersion')->label('PlayStation'),
                    TextInput::make('general.ViveportGameVersion')->label('Viveport'),
                    TextInput::make('general.SaveGeneratorVersion')->label('Save generator version')->integer()->minValue(0),
                ]),
        ]);
    }

    private function eventTab(): Tab
    {
        return Tab::make('Current event')->icon('tabler-confetti')->schema([
            Section::make('Event')->columns(2)->schema([
                TextInput::make('event.Name')->label('Name'),
                Select::make('event.SeasonalEvent')
                    ->label('Season')
                    ->options(fn (Get $get) => self::EVENTS + $this->extraOption((string) $get('event.SeasonalEvent'), self::EVENTS)),
                TextInput::make('event.Id')
                    ->label('Event id')
                    ->helperText('A new id starts the event over for players.')
                    ->suffixAction(Action::make('newId')->icon('tabler-refresh')->tooltip('New id')
                        ->action(fn (Set $set) => $set('event.Id', (string) Str::uuid()))),
                DateTimePicker::make('event.EndDate')->label('Ends (UTC)')->seconds()->timezone('UTC'),
                TextInput::make('event.GlobalScoreKey')->label('Community score key'),
                TextInput::make('event.DefaultMaxSubmittableScore')->label('Default max score per submit')->integer(),
                KeyValue::make('event.MaxSubmittableScoreOverrides')
                    ->label('Max score per submit, by score type')
                    ->keyLabel('Score type')->valueLabel('Max')
                    ->columnSpanFull(),
            ]),
            Section::make('Trophy')->columns(2)->collapsible()->schema([
                TextInput::make('event.TrophyKey')->label('Trophy key'),
                TextInput::make('event.PersonalScoreKey')->label('Personal score key'),
                TagsInput::make('event.TrophyStages')->label('Trophy stages')->placeholder('Score')
                    ->nestedRecursiveRules(['integer'])->helperText('Personal score for each trophy stage.'),
                TagsInput::make('event.TrophyProgressRequirements')->label('Progress requirements')->placeholder('Score')
                    ->nestedRecursiveRules(['integer']),
                KeyValue::make('event.TrophyMetadata')->label('Metadata')->columnSpanFull(),
            ]),
            Section::make('Tasks')
                ->description('Community tasks count everyone\'s points together; personal tasks count one player\'s.')
                ->schema([
                    Repeater::make('event.Tasks')
                        ->hiddenLabel()
                        ->collapsible()
                        ->collapsed()
                        ->reorderable()
                        ->cloneable()
                        ->addActionLabel('Add task')
                        ->itemLabel(fn (array $state) => trim(($state['Id'] ?? '') . ' · ' . ($state['Name'] ?? ''), ' ·') ?: 'New task')
                        ->columns(['default' => 1, 'sm' => 2, 'xl' => 3])
                        ->schema([
                            Hidden::make('_orig'),
                            TextInput::make('Id')->label('Id')->integer()->required(),
                            TextInput::make('Name')->label('Name')->columnSpan(['default' => 1, 'xl' => 2]),
                            Select::make('Kind')->options(['Community' => 'Community', 'Personal' => 'Personal'])->default('Community')->selectablePlaceholder(false),
                            TextInput::make('Type')->label('Score type')->default('SeasonalEventPoints')->datalist(['SeasonalEventPoints']),
                            TextInput::make('Threshold')->label('Points needed')->integer()->minValue(0),
                            TagsInput::make('RequiredCompleted')->label('Unlocks after tasks')->placeholder('Task id')
                                ->nestedRecursiveRules(['integer'])->columnSpanFull(),
                            Repeater::make('Rewards')
                                ->table([
                                    Repeater\TableColumn::make('Type'),
                                    Repeater\TableColumn::make('Reward key'),
                                ])
                                ->schema([
                                    Select::make('Type')->options(['Badge' => 'Badge', 'Cosmetic' => 'Cosmetic'])->default('Badge')->selectablePlaceholder(false),
                                    TextInput::make('RewardKey')->datalist(fn () => $this->knownBadges),
                                ])
                                ->addActionLabel('Add reward')
                                ->defaultItems(0)
                                ->columnSpanFull(),
                            KeyValue::make('Metadata')->columnSpanFull(),
                        ]),
                ]),
        ]);
    }

    private function seasonalTab(): Tab
    {
        $sections = [];
        foreach (self::EVENTS as $event) {
            $fields = [];
            foreach (self::STAGES as $i => $stage) {
                $fields[] = TextInput::make("seasonal.{$event}Stage{$stage}TargetScore")->label('Stage ' . ($i + 1) . ' community target')->integer()->minValue(0);
            }
            $fields[] = DateTimePicker::make("seasonal.{$event}EventEndDate")->label('Ends (UTC)')->seconds()->timezone('UTC');
            $sections[] = Section::make($event)->columns(['default' => 1, 'sm' => 2, 'xl' => 4])->schema($fields);
        }

        return Tab::make('Seasonal targets')->icon('tabler-target')->schema([
            ...$sections,
            Section::make('Trophy and badge thresholds')
                ->description('Personal seasonal points needed for each trophy level and for the foil badge.')
                ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                ->schema([
                    TextInput::make('seasonal.SeasonalEventTrophyLevelOneThreshold')->label('Trophy level 1')->integer()->minValue(0),
                    TextInput::make('seasonal.SeasonalEventTrophyLevelTwoThreshold')->label('Trophy level 2')->integer()->minValue(0),
                    TextInput::make('seasonal.SeasonalEventTrophyLevelThreeThreshold')->label('Trophy level 3')->integer()->minValue(0),
                    TextInput::make('seasonal.SeasonalEventFoilBadgeThreshold')->label('Foil badge')->integer()->minValue(0),
                ]),
        ]);
    }

    private function mapsTab(): Tab
    {
        return Tab::make('Map rotation')->icon('tabler-map')->schema([
            Section::make('Seasonal event maps per weekday')
                ->description('Map ids, in the order the game shows them.')
                ->columns(2)
                ->schema(array_map(
                    fn ($day) => TagsInput::make("maps.$day")->label($day)->placeholder('Add a map')->reorderable()->suggestions(fn () => $this->knownMaps),
                    self::DAYS
                )),
        ]);
    }

    private function twitchTab(): Tab
    {
        return Tab::make('Twitch drops')->icon('tabler-brand-twitch')->schema([
            Section::make('Campaign')->columns(['default' => 1, 'sm' => 2, 'xl' => 3])->schema([
                TextInput::make('twitch.Status')->label('Status')->integer(),
                DateTimePicker::make('twitch.StartDate')->label('Starts (UTC)')->seconds()->timezone('UTC'),
                DateTimePicker::make('twitch.EndDate')->label('Ends (UTC)')->seconds()->timezone('UTC'),
            ]),
            Section::make('Rewards')
                ->description(fn (Get $get) => count((array) $get('twitch.Rewards')) . ' rewards. Open to edit them.')
                ->collapsible()->collapsed()
                ->schema([
                Repeater::make('twitch.Rewards')
                    ->hiddenLabel()
                    ->table([
                        Repeater\TableColumn::make('Drop id'),
                        Repeater\TableColumn::make('Type'),
                        Repeater\TableColumn::make('Reward'),
                    ])
                    ->schema([
                        TextInput::make('DropId')->required()->distinct(),
                        Select::make('Type')->options(['Badge' => 'Badge', 'Cosmetic' => 'Cosmetic'])->default('Badge')->selectablePlaceholder(false),
                        TextInput::make('Reward')->required()->datalist(fn () => $this->knownBadges),
                    ])
                    ->addActionLabel('Add reward')
                    ->defaultItems(0),
            ]),
        ]);
    }

    private function badgesTab(): Tab
    {
        return Tab::make('Badges')->icon('tabler-award')->schema([
            Section::make('Give everyone every badge')
                ->description(fn () => 'Badges only exist on this server; nothing reaches an official account. '
                    . $this->playersWithBadges . ' player(s) earned badges here so far.')
                ->schema([
                    Toggle::make('badges.allPlayers')
                        ->label('Every player has every badge')
                        ->helperText('Every player gets the badges listed below plus every badge anyone has earned on this server. Turn it off to go back to each player\'s own badges.'),
                    TagsInput::make('badges.badges')
                        ->label('Badges')
                        ->placeholder('Add a badge name')
                        ->suggestions(fn () => $this->knownBadges)
                        ->nestedRecursiveRules(['regex:/^[A-Za-z0-9_]{1,64}$/'])
                        ->helperText('Badge names as the game uses them (letters, digits and _). The game has no public list, so add any that are missing.'),
                    Actions::make(LabeledActions::row([
                        Action::make('fillBadges')
                            ->label('Add every known badge')
                            ->icon('tabler-list-check')
                            ->color('gray')
                            ->tooltip('Badges earned on this server and badges handed out by the event tasks and Twitch drops')
                            ->action(function (Get $get, Set $set) {
                                $list = array_values(array_unique([...(array) $get('badges.badges'), ...$this->knownBadges]));
                                $set('badges.badges', $list);
                                Notification::make()->title(count($list) . ' badges listed')->body('Save to apply.')->success()->send();
                            }),
                    ])),
                    Callout::make('Needs the updated server image')
                        ->description('Server builds from before 13 December 2026 ignore badge-unlocks.json. Reinstall the server (or rebuild its image) once to update it.')
                        ->info(),
                ]),
        ]);
    }

    private function advancedTab(): Tab
    {
        $editors = [];
        foreach (self::OPAQUE as $key) {
            $editors[] = CodeEditor::make("advanced.$key")
                ->label($key)
                ->language(Language::Json)
                ->rules([fn () => function (string $attribute, $value, \Closure $fail) {
                    if (trim((string) $value) !== '' && ! json_validate((string) $value)) {
                        $fail('This is not valid JSON.');
                    }
                }]);
        }

        return Tab::make('Advanced')->icon('tabler-code')->schema([
            Callout::make('Raw settings')
                ->description('Settings without a friendly editor. The header\'s "Edit raw JSON" edits the whole file.')
                ->warning(),
            ...$editors,
        ]);
    }

    /* ---------------------------------------------------------------- header actions */

    protected function getHeaderActions(): array
    {
        return LabeledActions::header([
            Action::make('save')
                ->label(fn () => $this->saveLabel())
                ->icon('tabler-device-floppy')
                ->keyBindings(['mod+s'])
                ->visible(fn () => $this->canWrite() && $this->loadError === null)
                ->action(fn () => $this->save()),
            Action::make('reload')
                ->label('Reload')
                ->icon('tabler-refresh')
                ->color('gray')
                ->tooltip('Read the files again and discard unsaved changes')
                ->action(fn () => $this->reloadFromServer()),
            ActionGroup::make([
                Action::make('raw')
                    ->label('Edit raw JSON')
                    ->icon('tabler-braces')
                    ->color('gray')
                    ->visible(fn () => $this->canWrite() && ! $this->isOffline())
                    ->modalWidth('6xl')
                    ->modalSubmitActionLabel('Save file')
                    ->fillForm(fn () => ['raw' => $this->file()->readRaw() ?? RemoteConfigFile::defaults()])
                    ->schema([
                        CodeEditor::make('raw')->hiddenLabel()->language(Language::Json)->required()
                            ->rules([fn () => function (string $attribute, $value, \Closure $fail) {
                                try {
                                    RemoteConfigFile::decode((string) $value);
                                } catch (\JsonException $e) {
                                    $fail('Not valid: ' . $e->getMessage());
                                }
                            }]),
                    ])
                    ->action(fn (array $data) => $this->writeWhole((string) $data['raw'], 'Saved the raw file')),
                Action::make('backups')
                    ->label('Restore backup')
                    ->icon('tabler-history')
                    ->color('gray')
                    ->visible(fn () => $this->canWrite() && ! $this->isOffline())
                    ->modalDescription('A copy of remote-config.json is kept before every save. Restoring also keeps a copy of the current file first.')
                    ->modalSubmitActionLabel('Restore')
                    ->schema([
                        Select::make('backup')
                            ->label('Backup (UTC)')
                            ->required()
                            ->options(fn () => collect($this->file()->backups())->mapWithKeys(fn ($name) => [
                                $name => preg_replace('/^remote-config-(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})\.json$/', '$1-$2-$3 $4:$5:$6', $name),
                            ])->all())
                            ->noOptionsMessage('No backups yet'),
                    ])
                    ->action(function (array $data) {
                        $raw = $this->file()->readBackup((string) $data['backup']);
                        if ($raw === null) {
                            Notification::make()->title('Backup not found')->danger()->send();

                            return;
                        }
                        $this->writeWhole($raw, 'Backup restored');
                    }),
                Action::make('download')
                    ->label('Download')
                    ->icon('tabler-download')
                    ->color('gray')
                    ->action(fn () => response()->streamDownload(function () {
                        echo $this->file()->readRaw() ?? RemoteConfigFile::defaults();
                    }, 'remote-config.json', ['Content-Type' => 'application/json'])),
                Action::make('defaults')
                    ->label('Reset to defaults')
                    ->icon('tabler-restore')
                    ->color('danger')
                    ->visible(fn () => $this->canWrite() && ! $this->isOffline())
                    ->requiresConfirmation()
                    ->modalDescription('Replaces remote-config.json with the one the server image ships with. A copy of the current file is kept as a backup.')
                    ->action(fn () => $this->writeWhole(RemoteConfigFile::defaults(), 'Reset to defaults')),
            ])->label('More')->icon('tabler-dots-vertical')->color('gray'),
        ]);
    }

    private function writeWhole(string $raw, string $title): void
    {
        try {
            $this->file()->write($raw);
        } catch (\Throwable $e) {
            report($e);
            Notification::make()->title('Not saved')->body(class_basename($e) . ': ' . $e->getMessage())->danger()->persistent()->send();

            return;
        }
        Notification::make()->title($title)->success()->send();
        $this->load();
    }

    /* ---------------------------------------------------------------- helpers */

    /** @return list<string> */
    private function collectBadges(object $s, array $earned, array $listed): array
    {
        $names = $listed;
        foreach ($earned as $badges) {
            array_push($names, ...$badges);
        }
        foreach ((array) ($s->CurrentEvent->Tasks ?? []) as $task) {
            foreach ((array) ($task->Rewards ?? []) as $reward) {
                if (($reward->Type ?? '') === 'Badge' && is_string($reward->RewardKey ?? null)) {
                    $names[] = $reward->RewardKey;
                }
            }
        }
        foreach ((array) ($s->TwitchDropRewards ?? []) as $reward) {
            if (($reward->Type ?? '') === 'Badge' && is_string($reward->Reward ?? null)) {
                $names[] = $reward->Reward;
            }
        }
        $names = array_values(array_unique(array_filter($names, fn ($n) => preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $n))));
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /** @return list<string> map ids from this file and the default one */
    private function collectMaps(object $s): array
    {
        $maps = [];
        try {
            $default = RemoteConfigFile::decode(RemoteConfigFile::defaults());
            $sources = [$s, $default->configs->settings ?? new \stdClass()];
        } catch (\Throwable) {
            $sources = [$s];
        }
        foreach ($sources as $src) {
            foreach ((array) ($src->SeasonalEventMapRotation ?? []) as $list) {
                array_push($maps, ...array_map('strval', (array) $list));
            }
        }
        $maps = array_values(array_unique($maps));
        sort($maps);

        return $maps;
    }

    /** Keeps an unknown current value selectable instead of silently dropping it. */
    private function extraOption(string $value, array $options): array
    {
        return $value !== '' && ! isset($options[$value]) ? [$value => $value] : [];
    }

    private function put(object $o, string $key, mixed $value): void
    {
        if ($value !== null) {
            $o->$key = $value;
        }
    }

    private function stringMap(mixed $map): array
    {
        $out = [];
        foreach ((array) ($map ?? []) as $k => $v) {
            $out[(string) $k] = is_scalar($v) ? (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v) : json_encode($v);
        }

        return $out;
    }

    private function objectMap(array $map, bool $numeric = false): object
    {
        $out = new \stdClass();
        foreach ($map as $k => $v) {
            $k = trim((string) $k);
            if ($k === '') {
                continue;
            }
            $out->$k = $numeric && is_numeric($v) ? $v + 0 : (string) $v;
        }

        return $out;
    }

    private function ints(array $values): array
    {
        return array_values(array_map('intval', array_filter($values, fn ($v) => is_numeric($v))));
    }

    private function int(mixed $v): ?int
    {
        return is_numeric($v) ? (int) $v : null;
    }

    private function float(mixed $v): ?float
    {
        return is_numeric($v) ? (float) $v : null;
    }

    private function str(mixed $v): ?string
    {
        return $v === null ? null : trim((string) $v);
    }

    private function isoToState(mixed $iso): ?string
    {
        if (! is_string($iso) || $iso === '') {
            return null;
        }
        try {
            return Carbon::parse($iso)->utc()->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    private function stateToIso(mixed $state): ?string
    {
        return $state ? Carbon::parse((string) $state, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }

    private function unixToState(mixed $unix): ?string
    {
        return is_numeric($unix) ? Carbon::createFromTimestampUTC((int) $unix)->format('Y-m-d H:i:s') : null;
    }

    private function stateToUnix(mixed $state): ?string
    {
        return $state ? (string) Carbon::parse((string) $state, 'UTC')->getTimestamp() : null;
    }
}
