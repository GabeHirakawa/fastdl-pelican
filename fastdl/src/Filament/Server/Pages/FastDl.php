<?php

namespace GabeHirakawa\Fastdl\Filament\Server\Pages;

use App\Facades\Activity;
use App\Models\Server;
use App\Traits\Filament\BlockAccessInConflict;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use GabeHirakawa\Fastdl\Enums\DeleteMode;
use GabeHirakawa\Fastdl\Enums\RunMode;
use GabeHirakawa\Fastdl\Enums\RunStatus;
use GabeHirakawa\Fastdl\Exceptions\FastdlException;
use GabeHirakawa\Fastdl\Filament\Shared\StorageForm;
use GabeHirakawa\Fastdl\Models\Agent;
use GabeHirakawa\Fastdl\Models\ServerConfig;
use GabeHirakawa\Fastdl\Models\StorageTarget;
use GabeHirakawa\Fastdl\Models\SyncRun;
use GabeHirakawa\Fastdl\Models\SyncRunEntry;
use GabeHirakawa\Fastdl\Providers\FastdlPluginProvider as Permissions;
use GabeHirakawa\Fastdl\Services\ProfileRepository;
use GabeHirakawa\Fastdl\Services\RunService;
use GabeHirakawa\Fastdl\Services\ServerFiles;
use GabeHirakawa\Fastdl\Services\WingsFiles;
use GabeHirakawa\Fastdl\Sync\GameProfile;
use GabeHirakawa\Fastdl\Sync\KeyLayout;
use GabeHirakawa\Fastdl\Sync\MappedFile;
use GabeHirakawa\Fastdl\Sync\PathMapper;
use GabeHirakawa\Fastdl\Sync\PlanEntry;
use GabeHirakawa\Fastdl\Sync\Selection;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The FastDL page of a server: pick the folders to sync, choose storage, and run syncs.
 *
 * @property Schema $form
 */
class FastDl extends Page
{
    use BlockAccessInConflict;
    use InteractsWithForms;

    /** Files shown per folder in the picker. A ticked folder still includes all of its files. */
    private const MAX_FILES_SHOWN = 300;

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-cloud-upload';

    protected static ?string $slug = 'fastdl';

    protected static ?int $navigationSort = 25;

    protected string $view = 'fastdl::server.fastdl';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var string[] Folder paths that are open in the picker, relative to the game directory */
    public array $expanded = [];

    /**
     * Folder listings that were loaded from the node, keyed by path.
     *
     * @var array<string, array{entries: array<int, array{n: string, d: bool, s: int}>, more: int, error: ?string}>
     */
    public array $listings = [];

    public static function canAccess(): bool
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        if (!parent::canAccess() || !user()?->can(Permissions::PERMISSION_READ, $server)) {
            return false;
        }

        // Shown for games the plugin knows, for eggs tagged "fastdl", and wherever it is already set up.
        return app(ProfileRepository::class)->detect($server) !== null
            || in_array('fastdl', array_map('strtolower', $server->egg->tags ?? []), true)
            || ServerConfig::query()->where('server_id', $server->id)->exists();
    }

    public static function getNavigationLabel(): string
    {
        return trans('fastdl::strings.navigation');
    }

    public function getTitle(): string
    {
        return trans('fastdl::strings.page.title');
    }

    public function mount(): void
    {
        abort_unless($this->allowed(Permissions::PERMISSION_READ), 403);

        $config = $this->config();

        $this->form->fill([
            'profile' => $config->profile ?? app(ProfileRepository::class)->detect($this->server())?->id,
            'storage_target_id' => $this->usableStorage()->has($config->storage_target_id) ? $config->storage_target_id : null,
            'delete_mode' => $config->delete_mode->value,
            'upload_plain' => $config->upload_plain,
            'sync_interval_minutes' => $config->sync_interval_minutes,
            'write_resource_list' => $config->write_resource_list,
            'set_download_url' => $config->set_download_url,
        ]);

        if ($this->profile() !== null) {
            $this->loadListing('');
        }
    }

    // ---------------------------------------------------------------------------------------
    // State helpers
    // ---------------------------------------------------------------------------------------

    public function server(): Server
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return $server;
    }

    public function allowed(string $permission): bool
    {
        return (bool) user()?->can($permission, $this->server());
    }

    public function config(): ServerConfig
    {
        return ServerConfig::forServer($this->server());
    }

    public function profile(): ?GameProfile
    {
        return app(ProfileRepository::class)->find($this->data['profile'] ?? null);
    }

    /** @return Collection<int, StorageTarget> keyed by id */
    public function usableStorage(): Collection
    {
        return StorageTarget::query()->usableBy($this->server()->owner_id)->orderBy('name')->get()->keyBy('id');
    }

    public function storage(): ?StorageTarget
    {
        $id = $this->data['storage_target_id'] ?? null;

        return $id === null ? null : $this->usableStorage()->get((int) $id);
    }

    /**
     * Owners manage their own storage. Admins can do it on their behalf.
     */
    public function canManageStorage(): bool
    {
        $user = user();
        if ($user === null || !$this->allowed(Permissions::PERMISSION_STORAGE)) {
            return false;
        }

        if ($user->isRootAdmin()) {
            return true;
        }

        return (bool) config('fastdl.allow_owner_storage', true) && $user->id === $this->server()->owner_id;
    }

    public function downloadUrl(): ?string
    {
        $profile = $this->profile();
        $storage = $this->storage();
        if ($profile === null || $storage === null) {
            return null;
        }

        return KeyLayout::downloadUrl($storage->public_url, app(RunService::class)->prefixFor($this->server(), $storage, $profile));
    }

    public function prefix(): string
    {
        $profile = $this->profile();
        $storage = $this->storage();

        if ($profile === null) {
            return '';
        }

        return $storage === null ? $profile->id . '/' : app(RunService::class)->prefixFor($this->server(), $storage, $profile);
    }

    /**
     * How files will travel for this server right now.
     *
     * @return array{state: string, text: string}
     */
    public function transfer(): array
    {
        $agent = Agent::query()->where('node_id', $this->server()->node_id)->first();
        $cap = (int) config('fastdl.relay_cap_mb', 0);

        return match (true) {
            $agent?->isOnline() === true => ['state' => 'agent', 'text' => trans('fastdl::strings.page.transfer_agent')],
            $agent !== null => ['state' => 'offline', 'text' => trans('fastdl::strings.page.transfer_offline')],
            $cap > 0 => ['state' => 'relay', 'text' => trans('fastdl::strings.page.transfer_relay', ['cap' => $cap])],
            default => ['state' => 'none', 'text' => trans('fastdl::strings.page.transfer_none')],
        };
    }

    public function latestRun(): ?SyncRun
    {
        return SyncRun::query()->where('server_id', $this->server()->id)->latest('id')->first();
    }

    public function lastSyncedAt(): ?\Illuminate\Support\Carbon
    {
        return SyncRun::query()
            ->where('server_id', $this->server()->id)
            ->whereIn('status', [RunStatus::Completed, RunStatus::CompletedWithErrors])
            ->latest('id')
            ->first()?->finished_at;
    }

    /** @return Collection<int, SyncRun> */
    public function recentRuns(): Collection
    {
        return SyncRun::query()->with('user')->where('server_id', $this->server()->id)->latest('id')->limit(10)->get();
    }

    /**
     * A sample of what a run did or would do, for the details list.
     *
     * @return Collection<int, SyncRunEntry>
     */
    public function runEntries(SyncRun $run): Collection
    {
        return SyncRunEntry::query()
            ->where('run_id', $run->id)
            ->orderByRaw("case when state = 'failed' then 0 when action = 'delete' then 1 when action = 'skip' then 2 when action = 'changed' then 3 else 4 end")
            ->orderBy('object_key')
            ->limit(60)
            ->get();
    }

    // ---------------------------------------------------------------------------------------
    // Settings form
    // ---------------------------------------------------------------------------------------

    public function form(Schema $schema): Schema
    {
        $canUpdate = $this->allowed(Permissions::PERMISSION_UPDATE);

        return $schema
            ->statePath('data')
            ->columns(['default' => 1, 'md' => 2])
            ->components([
                Select::make('profile')
                    ->label(trans('fastdl::strings.setup.profile'))
                    ->helperText(trans('fastdl::strings.setup.profile_help'))
                    ->options(app(ProfileRepository::class)->options())
                    ->selectablePlaceholder(false)
                    ->disabled(!$canUpdate)
                    ->live()
                    ->afterStateUpdated(fn () => $this->saveSettings(true)),
                Select::make('storage_target_id')
                    ->label(trans('fastdl::strings.setup.storage'))
                    ->placeholder(trans('fastdl::strings.setup.storage_none'))
                    ->options(fn () => $this->usableStorage()->map(fn (StorageTarget $target) => $target->displayName())->all())
                    ->disabled(!$this->allowed(Permissions::PERMISSION_STORAGE))
                    ->live()
                    ->afterStateUpdated(fn () => $this->saveSettings()),
                Select::make('delete_mode')
                    ->label(trans('fastdl::strings.setup.delete_mode'))
                    ->options(DeleteMode::class)
                    ->selectablePlaceholder(false)
                    ->disabled(!$canUpdate)
                    ->live()
                    ->afterStateUpdated(fn () => $this->saveSettings()),
                Toggle::make('upload_plain')
                    ->label(trans('fastdl::strings.setup.upload_plain'))
                    ->helperText(trans('fastdl::strings.setup.upload_plain_help'))
                    ->inline(false)
                    ->disabled(!$canUpdate)
                    ->live()
                    ->afterStateUpdated(fn () => $this->saveSettings()),
                Select::make('sync_interval_minutes')
                    ->label(trans('fastdl::strings.setup.schedule'))
                    ->helperText(trans('fastdl::strings.setup.schedule_help'))
                    ->placeholder(trans('fastdl::strings.setup.schedule_off'))
                    ->options(fn () => self::scheduleOptions())
                    ->disabled(!$canUpdate)
                    ->columnSpanFull()
                    ->live()
                    ->afterStateUpdated(fn () => $this->saveSettings()),
                Toggle::make('set_download_url')
                    ->columnSpanFull()
                    ->label(trans('fastdl::strings.setup.set_download_url'))
                    ->helperText(fn () => trans('fastdl::strings.setup.set_download_url_help', ['file' => $this->profile()?->configFile]))
                    ->inline(false)
                    ->visible(fn () => $this->profile()?->configFile !== null)
                    ->disabled(!$canUpdate)
                    ->live()
                    ->afterStateUpdated(fn () => $this->saveSettings(extrasChanged: true)),
                Toggle::make('write_resource_list')
                    ->columnSpanFull()
                    ->label(trans('fastdl::strings.setup.write_resource_list'))
                    ->helperText(fn () => trans('fastdl::strings.setup.write_resource_list_help', ['file' => $this->profile()?->resourceList]))
                    ->inline(false)
                    ->visible(fn () => $this->profile()?->resourceList !== null)
                    ->disabled(!$canUpdate)
                    ->live()
                    ->afterStateUpdated(fn () => $this->saveSettings(extrasChanged: true)),
            ]);
    }

    /** @return array<int, string> minutes => label */
    public static function scheduleOptions(): array
    {
        $options = [];
        foreach ((array) config('fastdl.schedule_intervals', []) as $minutes) {
            $minutes = (int) $minutes;
            if ($minutes < 5) {
                continue;
            }

            $options[$minutes] = match (true) {
                $minutes % 1440 === 0 => trans_choice('fastdl::strings.setup.schedule_days', intdiv($minutes, 1440)),
                $minutes % 60 === 0 => trans_choice('fastdl::strings.setup.schedule_hours', intdiv($minutes, 60)),
                default => trans_choice('fastdl::strings.setup.schedule_minutes', $minutes),
            };
        }

        return $options;
    }

    public function saveSettings(bool $profileChanged = false, bool $extrasChanged = false): void
    {
        $canUpdate = $this->allowed(Permissions::PERMISSION_UPDATE);
        $canStorage = $this->allowed(Permissions::PERMISSION_STORAGE);
        abort_unless($canUpdate || $canStorage, 403);

        $config = $this->config();

        if ($canUpdate) {
            $profile = $this->profile();
            $config->profile = $profile?->id;
            $config->delete_mode = DeleteMode::tryFrom((string) ($this->data['delete_mode'] ?? '')) ?? DeleteMode::Mirror;
            $config->upload_plain = (bool) ($this->data['upload_plain'] ?? false);

            $interval = (int) ($this->data['sync_interval_minutes'] ?? 0);
            $config->sync_interval_minutes = array_key_exists($interval, self::scheduleOptions()) ? $interval : null;

            // The extras only exist for games that support them
            $config->write_resource_list = $profile?->resourceList !== null && (bool) ($this->data['write_resource_list'] ?? false);
            $config->set_download_url = $profile?->configFile !== null && (bool) ($this->data['set_download_url'] ?? false);
        }

        if ($canStorage) {
            $config->storage_target_id = $this->storage()?->id;
        }

        $config->save();

        if ($profileChanged) {
            $this->expanded = [];
            $this->listings = [];
            if ($this->profile() !== null) {
                $this->loadListing('');
            }
        }

        Activity::event('server:fastdl.settings')->log();

        // Switching an extra on or off takes effect right away, not only after the next sync
        if ($canUpdate && ($extrasChanged || $profileChanged || $config->wasChanged('storage_target_id'))) {
            $problems = app(ServerFiles::class)->apply($this->server());
            if ($problems !== []) {
                Notification::make()->title(trans('fastdl::strings.setup.saved'))->body(implode(' ', $problems))->warning()->send();

                return;
            }
        }

        Notification::make()->title(trans('fastdl::strings.setup.saved'))->success()->send();
    }

    // ---------------------------------------------------------------------------------------
    // Folder picker
    // ---------------------------------------------------------------------------------------

    private function loadListing(string $path): void
    {
        $profile = $this->profile();
        if ($profile === null) {
            return;
        }

        try {
            $entries = app(WingsFiles::class)->list($this->server(), WingsFiles::join($profile->gameDir, $path));
        } catch (FastdlException $exception) {
            $this->listings[$path] = ['entries' => [], 'more' => 0, 'error' => $exception->getMessage()];

            return;
        }

        $rows = [];
        $files = 0;
        $more = 0;

        foreach ($entries as $entry) {
            if ($entry['symlink']) {
                continue;
            }

            if (!$entry['directory'] && ++$files > self::MAX_FILES_SHOWN) {
                $more++;

                continue;
            }

            $rows[] = ['n' => $entry['name'], 'd' => $entry['directory'], 's' => $entry['size']];
        }

        $this->listings[$path] = ['entries' => $rows, 'more' => $more, 'error' => null];
    }

    public function toggleExpand(string $path): void
    {
        $path = PathMapper::normalize($path);
        if ($path === null || $path === '') {
            return;
        }

        if (in_array($path, $this->expanded, true)) {
            $this->expanded = array_values(array_diff($this->expanded, [$path]));

            return;
        }

        if ($this->profile()?->isBrowsable($path) !== true) {
            return;
        }

        $this->expanded[] = $path;
        $this->loadListing($path);
    }

    public function reloadTree(): void
    {
        $this->listings = [];
        $this->loadListing('');

        foreach ($this->expanded as $path) {
            $this->loadListing($path);
        }
    }

    public function toggleSelect(string $path): void
    {
        abort_unless($this->allowed(Permissions::PERMISSION_UPDATE), 403);

        $profile = $this->profile();
        $path = PathMapper::normalize($path);
        if ($profile === null || $path === null || $path === '' || $this->lockReason($profile, $path, $this->isKnownDirectory($path)) !== null) {
            return;
        }

        $config = $this->config();
        $config->profile ??= $profile->id;

        $selection = $config->selection();
        $selection->set($path, $selection->state($path) !== Selection::CHECKED);
        $config->applySelection($selection);
        $config->save();

        Activity::event('server:fastdl.selection')->property('path', $path)->log();
    }

    private function isKnownDirectory(string $path): bool
    {
        $position = strrpos($path, '/');
        $parent = $position === false ? '' : substr($path, 0, $position);
        $name = $position === false ? $path : substr($path, $position + 1);

        foreach ($this->listings[$parent]['entries'] ?? [] as $entry) {
            if ($entry['n'] === $name) {
                return $entry['d'];
            }
        }

        return true;
    }

    /**
     * Why a row cannot be ticked, or null when it can.
     */
    private function lockReason(GameProfile $profile, string $path, bool $directory): ?string
    {
        if ($directory) {
            if ($profile->isBrowsable($path)) {
                return null;
            }

            $segments = PathMapper::segments($path) ?? [];
            $name = strtolower((string) end($segments));

            return $profile->isNever($name) ? 'never' : 'not_content';
        }

        $mapped = (new PathMapper($profile))->map($path);

        return match ($mapped->skipReason) {
            null => null,
            MappedFile::SKIP_NEVER => 'never',
            default => 'not_content',
        };
    }

    /**
     * The picker as a flat list of rows, in display order.
     *
     * @return array<int, array{path: string, name: string, depth: int, directory: bool, size: int, state: int, lock: ?string, open: bool, note: ?string}>
     */
    public function treeRows(): array
    {
        $profile = $this->profile();
        if ($profile === null) {
            return [];
        }

        $selection = $this->config()->selection();
        $rows = [];
        $this->appendRows($rows, $profile, $selection, '', 0);

        return $rows;
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function appendRows(array &$rows, GameProfile $profile, Selection $selection, string $parent, int $depth): void
    {
        $listing = $this->listings[$parent] ?? null;
        if ($listing === null) {
            return;
        }

        if ($listing['error'] !== null) {
            $rows[] = ['path' => $parent . '/#error', 'name' => '', 'depth' => $depth, 'directory' => false, 'size' => 0, 'state' => 0, 'lock' => 'note', 'open' => false,
                'note' => trans('fastdl::strings.tree.load_failed', ['error' => $listing['error']])];

            return;
        }

        if ($listing['entries'] === [] && $parent !== '') {
            $rows[] = ['path' => $parent . '/#empty', 'name' => '', 'depth' => $depth, 'directory' => false, 'size' => 0, 'state' => 0, 'lock' => 'note', 'open' => false,
                'note' => trans('fastdl::strings.tree.empty')];
        }

        foreach ($listing['entries'] as $entry) {
            $path = WingsFiles::join($parent, $entry['n']);
            $lock = $this->lockReason($profile, $path, $entry['d']);
            $open = $entry['d'] && in_array($path, $this->expanded, true);

            $rows[] = [
                'path' => $path,
                'name' => $entry['n'],
                'depth' => $depth,
                'directory' => $entry['d'],
                'size' => $entry['s'],
                'state' => $lock === null ? $selection->state($path) : Selection::UNCHECKED,
                'lock' => $lock,
                'open' => $open,
                'note' => null,
            ];

            if ($open) {
                $this->appendRows($rows, $profile, $selection, $path, $depth + 1);
            }
        }

        if ($listing['more'] > 0) {
            $rows[] = ['path' => $parent . '/#more', 'name' => '', 'depth' => $depth, 'directory' => false, 'size' => 0, 'state' => 0, 'lock' => 'note', 'open' => false,
                'note' => trans('fastdl::strings.tree.more_files', ['count' => $listing['more']])];
        }
    }

    /**
     * Where the ticked folders end up in the bucket, for the "Uploads to" summary.
     *
     * @return array<int, array{key: string, note: ?string, excluded: bool}>
     */
    public function destinations(): array
    {
        $profile = $this->profile();
        if ($profile === null) {
            return [];
        }

        $selection = $this->config()->selection();
        $prefix = $this->prefix();
        $out = [];

        $describe = function (string $path, bool $excluded) use ($profile, $prefix): array {
            $segments = explode('/', $path);
            $note = null;

            if ($profile->addonDir !== null && strtolower($segments[0]) === $profile->addonDir) {
                if (count($segments) === 1) {
                    return ['key' => $prefix . '…', 'note' => trans('fastdl::strings.tree.from_all_addons'), 'excluded' => $excluded];
                }

                $note = trans('fastdl::strings.tree.from_addon', ['addon' => $segments[1]]);
                $segments = array_slice($segments, 2);
                if ($segments === []) {
                    return ['key' => $prefix . '…', 'note' => $note, 'excluded' => $excluded];
                }
            }

            $last = end($segments);
            $isFile = str_contains($last, '.') && !$profile->isBlockedExtension($last);

            return ['key' => $prefix . implode('/', $segments) . ($isFile ? '.bz2' : '/…'), 'note' => $note, 'excluded' => $excluded];
        };

        foreach ($selection->includes() as $path) {
            // A rule left over for a folder that is never synced uploads nothing
            if (!$profile->isBrowsable($path) && $this->lockReason($profile, $path, !str_contains(basename($path), '.')) !== null) {
                continue;
            }

            $out[] = $describe($path, false);
        }

        foreach ($selection->excludes() as $path) {
            $out[] = $describe($path, true);
        }

        return $out;
    }

    // ---------------------------------------------------------------------------------------
    // Sync actions
    // ---------------------------------------------------------------------------------------

    protected function getHeaderActions(): array
    {
        return [
            $this->runAction('preview', true)
                ->label(trans('fastdl::strings.actions.preview'))
                ->icon('tabler-list-search')
                ->color('gray'),
            $this->runAction('sync', false)
                ->label(trans('fastdl::strings.actions.sync'))
                ->icon('tabler-cloud-upload'),
            Action::make('cancel')
                ->label(trans('fastdl::strings.actions.cancel'))
                ->icon('tabler-x')
                ->color('danger')
                ->requiresConfirmation()
                ->visible(fn () => $this->allowed(Permissions::PERMISSION_SYNC) && $this->latestRun()?->status->isActive() === true)
                ->action(function (RunService $runs) {
                    abort_unless($this->allowed(Permissions::PERMISSION_SYNC), 403);

                    if (($run = $runs->activeRun($this->server())) !== null) {
                        $runs->cancel($run);
                        Activity::event('server:fastdl.cancel')->log();
                    }
                }),
        ];
    }

    private function runAction(string $name, bool $dryRun): Action
    {
        return Action::make($name)
            ->visible(fn () => $this->allowed(Permissions::PERMISSION_SYNC) && $this->latestRun()?->status->isActive() !== true)
            ->disabled(fn () => $this->storage() === null || $this->profile() === null)
            ->action(function (RunService $runs) use ($dryRun) {
                abort_unless($this->allowed(Permissions::PERMISSION_SYNC), 403);

                try {
                    $runs->start($this->server(), user(), 'manual', $dryRun);
                } catch (FastdlException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();

                    return;
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->title($exception->getMessage())->danger()->send();

                    return;
                }

                Activity::event($dryRun ? 'server:fastdl.preview' : 'server:fastdl.sync')->log();

                Notification::make()
                    ->title(trans($dryRun ? 'fastdl::strings.run.preview_notice' : 'fastdl::strings.run.started_notice'))
                    ->success()
                    ->send();
            });
    }

    public function confirmRun(bool $withDeletions): void
    {
        abort_unless($this->allowed(Permissions::PERMISSION_SYNC), 403);

        $runs = app(RunService::class);
        $run = $runs->activeRun($this->server());

        if ($run?->status === RunStatus::AwaitingConfirmation) {
            $runs->confirm($run, $withDeletions);
            Activity::event('server:fastdl.confirm')->property('deletions', $withDeletions)->log();
        }
    }

    // ---------------------------------------------------------------------------------------
    // Storage actions
    // ---------------------------------------------------------------------------------------

    public function addStorageAction(): Action
    {
        return Action::make('addStorage')
            ->label(trans('fastdl::strings.storage.add'))
            ->icon('tabler-plus')
            ->button()
            ->color('gray')
            ->size('sm')
            ->visible(fn () => $this->canManageStorage())
            ->modalHeading(trans('fastdl::strings.storage.add'))
            ->schema(StorageForm::components(false))
            ->action(function (array $data) {
                abort_unless($this->canManageStorage(), 403);

                $target = StorageTarget::query()->create([...StorageForm::clean($data), 'owner_id' => $this->server()->owner_id]);
                Activity::event('server:fastdl.storage-create')->property('name', $target->name)->log();

                $this->data['storage_target_id'] = $target->id;
                $this->saveSettings();

                StorageForm::test($target);
            });
    }

    public function editStorageAction(): Action
    {
        return Action::make('editStorage')
            ->label(trans('fastdl::strings.storage.edit'))
            ->icon('tabler-pencil')
            ->button()
            ->color('gray')
            ->size('sm')
            ->visible(fn () => $this->ownStorage() !== null)
            ->modalHeading(trans('fastdl::strings.storage.edit'))
            ->fillForm(fn () => collect($this->ownStorage()?->only(['name', 'bucket', 'endpoint', 'region', 'access_key', 'public_url', 'key_layout', 'cache_control', 'path_style']))->all())
            ->schema(StorageForm::components(true))
            ->action(function (array $data) {
                $target = $this->ownStorage();
                abort_if($target === null, 403);

                $target->update(StorageForm::clean($data));
                Activity::event('server:fastdl.storage-update')->property('name', $target->name)->log();

                StorageForm::test($target);
            });
    }

    public function testStorageAction(): Action
    {
        return Action::make('testStorage')
            ->label(trans('fastdl::strings.storage.test'))
            ->icon('tabler-plug-connected')
            ->button()
            ->color('gray')
            ->size('sm')
            ->visible(fn () => $this->ownStorage() !== null)
            ->action(function () {
                $target = $this->ownStorage();
                abort_if($target === null, 403);

                StorageForm::test($target);
            });
    }

    public function deleteStorageAction(): Action
    {
        return Action::make('deleteStorage')
            ->label(trans('fastdl::strings.storage.delete'))
            ->icon('tabler-trash')
            ->button()
            ->color('danger')
            ->size('sm')
            ->visible(fn () => $this->ownStorage() !== null)
            ->requiresConfirmation()
            ->modalDescription(trans('fastdl::strings.storage.delete_confirm'))
            ->action(function () {
                $target = $this->ownStorage();
                abort_if($target === null, 403);

                Activity::event('server:fastdl.storage-delete')->property('name', $target->name)->log();
                $target->delete();

                $this->data['storage_target_id'] = null;

                Notification::make()->title(trans('fastdl::strings.storage.deleted'))->success()->send();
            });
    }

    /**
     * The selected storage, when the current user may change its credentials.
     * Shared storage is only editable in the admin area.
     */
    private function ownStorage(): ?StorageTarget
    {
        $storage = $this->storage();

        return $storage !== null && !$storage->isShared() && $this->canManageStorage() ? $storage : null;
    }

    // ---------------------------------------------------------------------------------------
    // View data
    // ---------------------------------------------------------------------------------------

    protected function getViewData(): array
    {
        $latest = $this->latestRun();
        $url = $this->downloadUrl();

        return [
            'profile' => $this->profile(),
            'storage' => $this->storage(),
            'downloadUrl' => $url,
            'urlTooLong' => $url !== null && KeyLayout::isUrlTooLong($url),
            'transfer' => $this->transfer(),
            'rows' => $this->treeRows(),
            'destinations' => $this->destinations(),
            'latest' => $latest,
            'entries' => $latest !== null ? $this->runEntries($latest) : collect(),
            'runs' => $this->recentRuns(),
            'canUpdate' => $this->allowed(Permissions::PERMISSION_UPDATE),
            'canSync' => $this->allowed(Permissions::PERMISSION_SYNC),
            'active' => $latest?->status->isActive() === true,
            'relay' => RunMode::Relay,
        ];
    }

    public static function formatBytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 ** 3 => number_format($bytes / 1024 ** 3, 1) . ' GB',
            $bytes >= 1024 ** 2 => number_format($bytes / 1024 ** 2, $bytes >= 10 * 1024 ** 2 ? 0 : 1) . ' MB',
            $bytes >= 1024 => number_format($bytes / 1024) . ' KB',
            default => $bytes . ' B',
        };
    }

    public static function actionSymbol(SyncRunEntry $entry): string
    {
        return match (true) {
            $entry->state === SyncRunEntry::STATE_FAILED => '!',
            $entry->action === PlanEntry::UPLOAD_NEW => '+',
            $entry->action === PlanEntry::UPLOAD_CHANGED => '~',
            $entry->action === PlanEntry::DELETE => '−',
            default => '·',
        };
    }
}
