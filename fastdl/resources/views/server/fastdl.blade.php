@php
    use GabeHirakawa\Fastdl\Enums\RunStatus;
    use GabeHirakawa\Fastdl\Filament\Server\Pages\FastDl;
    use GabeHirakawa\Fastdl\Models\SyncRunEntry;
    use GabeHirakawa\Fastdl\Sync\Selection;
@endphp

<x-filament-panels::page>
    <style>
        .fdl { --fdl-line: color-mix(in srgb, currentColor 14%, transparent); --fdl-soft: color-mix(in srgb, currentColor 6%, transparent); --fdl-muted: color-mix(in srgb, currentColor 62%, transparent); --fdl-accent: var(--primary-500, #f59e0b); display: flex; flex-direction: column; gap: 1.5rem; }
        .fdl-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .8125rem; }
        .fdl-muted { color: var(--fdl-muted); font-size: .8125rem; }
        .fdl-row { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem .75rem; }
        .fdl-url { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; padding: .75rem 1rem; border-radius: .5rem; background: var(--fdl-soft); }
        .fdl-url code { flex: 1; min-width: 14rem; overflow-wrap: anywhere; }
        .fdl-grid { display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr); gap: 1.5rem; align-items: start; }
        @media (max-width: 64rem) { .fdl-grid { grid-template-columns: minmax(0, 1fr); } }
        .fdl-tree { border: 1px solid var(--fdl-line); border-radius: .5rem; max-height: 38rem; overflow-y: auto; }
        .fdl-node { display: flex; align-items: center; gap: .5rem; padding: .3rem .75rem; border-bottom: 1px solid var(--fdl-line); min-height: 2.1rem; }
        .fdl-node:last-child { border-bottom: 0; }
        .fdl-node.is-locked { color: var(--fdl-muted); }
        .fdl-node button { all: unset; box-sizing: border-box; cursor: pointer; flex: none; }
        .fdl-node button:focus-visible { outline: 2px solid var(--fdl-accent); outline-offset: 2px; border-radius: .25rem; }
        .fdl-node button.fdl-twist { width: 1.25rem; height: 1.25rem; display: grid; place-items: center; font-size: .65rem; color: var(--fdl-muted); }
        .fdl-node button.fdl-twist.is-hidden { visibility: hidden; }
        .fdl-node button.fdl-check { flex: none; padding: 0; width: 1.05rem; height: 1.05rem; border: 1.5px solid var(--fdl-muted); border-radius: .25rem; display: grid; place-items: center; font-size: .7rem; line-height: 1; font-weight: 700; }
        .fdl-node button.fdl-check.is-on, .fdl-node button.fdl-check.is-partial { color: #fff; background: var(--fdl-accent); border-color: var(--fdl-accent); }
        .fdl-node button.fdl-check[aria-disabled="true"] { opacity: .35; cursor: not-allowed; }
        .fdl-name { flex: 1; min-width: 0; overflow-wrap: anywhere; }
        button.fdl-name { cursor: pointer; }
        .fdl-meta { font-size: .75rem; color: var(--fdl-muted); white-space: nowrap; font-variant-numeric: tabular-nums; }
        .fdl-note { font-size: .8125rem; color: var(--fdl-muted); font-style: italic; }
        .fdl-keys { display: flex; flex-direction: column; gap: .35rem; max-height: 16rem; overflow-y: auto; }
        .fdl-keys .is-excluded { text-decoration: line-through; color: var(--fdl-muted); }
        .fdl-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(7.5rem, 1fr)); gap: .75rem; }
        .fdl-stat { border: 1px solid var(--fdl-line); border-radius: .5rem; padding: .6rem .8rem; }
        .fdl-stat dt { font-size: .7rem; text-transform: uppercase; letter-spacing: .05em; color: var(--fdl-muted); }
        .fdl-stat dd { font-size: 1.15rem; font-weight: 600; font-variant-numeric: tabular-nums; margin: 0; }
        .fdl-diff { border: 1px solid var(--fdl-line); border-radius: .5rem; max-height: 22rem; overflow-y: auto; }
        .fdl-diff > div { display: flex; gap: .75rem; padding: .3rem .75rem; border-bottom: 1px solid var(--fdl-line); }
        .fdl-diff > div:last-child { border-bottom: 0; }
        .fdl-diff .sym { flex: none; width: 1rem; font-weight: 700; }
        .fdl-diff .key { flex: 1; min-width: 0; overflow-wrap: anywhere; }
        .fdl-diff .is-new .sym { color: rgb(22 163 74); } .fdl-diff .is-changed .sym { color: rgb(202 138 4); } .fdl-diff .is-delete .sym, .fdl-diff .is-failed .sym { color: rgb(220 38 38); }
        .fdl-bar { height: .4rem; border-radius: 999px; background: var(--fdl-soft); overflow: hidden; }
        .fdl-bar > span { display: block; height: 100%; background: var(--fdl-accent); transition: width .3s; }
        .fdl-table { width: 100%; border-collapse: collapse; font-size: .875rem; }
        .fdl-table th, .fdl-table td { text-align: left; padding: .5rem .75rem; border-bottom: 1px solid var(--fdl-line); vertical-align: top; }
        .fdl-table th { font-size: .7rem; text-transform: uppercase; letter-spacing: .05em; color: var(--fdl-muted); font-weight: 500; }
        .fdl-table .num { text-align: right; font-variant-numeric: tabular-nums; }
        .fdl-scroll { overflow-x: auto; }
        .fdl-stack { display: flex; flex-direction: column; gap: 1rem; }
    </style>

    <div class="fdl" @if ($active) wire:poll.3s @endif>
        {{-- Status and sv_downloadurl --}}
        <x-filament::section>
            <div class="fdl-stack">
                <div class="fdl-row">
                    @if ($latest)
                        <x-filament::badge :color="$latest->status->getColor()">{{ $latest->status->getLabel() }}</x-filament::badge>
                        @if ($lastSyncedAt = $this->lastSyncedAt())
                            <span class="fdl-muted">{{ trans('fastdl::strings.page.last_sync', ['time' => $lastSyncedAt->diffForHumans()]) }}</span>
                        @endif
                    @else
                        <x-filament::badge color="gray">{{ trans('fastdl::strings.status.never') }}</x-filament::badge>
                    @endif
                    <span class="fdl-muted">{{ $transfer['text'] }}</span>
                </div>

                @if ($downloadUrl)
                    <div class="fdl-url" x-data="{ copied: false }">
                        <span class="fdl-muted">{{ $this->config()->set_download_url && $this->profile()?->configFile ? trans('fastdl::strings.page.download_url_managed', ['file' => $this->profile()->configFile]) : trans('fastdl::strings.page.download_url') }}</span>
                        <code class="fdl-mono">sv_downloadurl "{{ $downloadUrl }}"</code>
                        <x-filament::button color="gray" size="sm" icon="tabler-copy"
                            data-copy="sv_downloadurl &quot;{{ $downloadUrl }}&quot;"
                            x-on:click="navigator.clipboard.writeText($el.dataset.copy).then(() => { copied = true; setTimeout(() => copied = false, 1500) }).catch(() => {})">
                            <span x-show="!copied">{{ trans('fastdl::strings.page.copy') }}</span>
                            <span x-show="copied" x-cloak>{{ trans('fastdl::strings.page.copied') }}</span>
                        </x-filament::button>
                    </div>
                    @if ($urlTooLong)
                        <p style="color: rgb(220 38 38); font-size: .875rem;">{{ trans('fastdl::strings.page.download_url_too_long') }}</p>
                    @endif
                @else
                    <div>
                        <p style="font-weight: 600;">{{ trans('fastdl::strings.page.not_set_up') }}</p>
                        <p class="fdl-muted">{{ trans('fastdl::strings.page.not_set_up_help') }}</p>
                    </div>
                @endif
            </div>
        </x-filament::section>

        {{-- Current or latest run --}}
        @if ($latest)
            <x-filament::section :heading="trans('fastdl::strings.run.latest')">
                <div class="fdl-stack">
                    @if ($latest->message)
                        <p style="font-size: .875rem;">{{ $latest->message }}</p>
                    @endif

                    @if ($latest->status === RunStatus::AwaitingConfirmation && $canSync)
                        <div class="fdl-row">
                            <x-filament::button color="danger" wire:click="confirmRun(true)" wire:confirm="{{ trans('fastdl::strings.actions.confirm_delete') }}?">{{ trans('fastdl::strings.actions.confirm_delete') }}</x-filament::button>
                            <x-filament::button color="gray" wire:click="confirmRun(false)">{{ trans('fastdl::strings.actions.confirm_keep') }}</x-filament::button>
                        </div>
                    @endif

                    <dl class="fdl-stats">
                        <div class="fdl-stat"><dt>{{ trans('fastdl::strings.run.new') }}</dt><dd>{{ number_format($latest->count_new) }}</dd></div>
                        <div class="fdl-stat"><dt>{{ trans('fastdl::strings.run.changed') }}</dt><dd>{{ number_format($latest->count_changed) }}</dd></div>
                        <div class="fdl-stat"><dt>{{ trans('fastdl::strings.run.to_remove') }}</dt><dd>{{ number_format($latest->count_delete) }}</dd></div>
                        <div class="fdl-stat"><dt>{{ trans('fastdl::strings.run.unchanged') }}</dt><dd>{{ number_format($latest->count_unchanged) }}</dd></div>
                        <div class="fdl-stat"><dt>{{ trans('fastdl::strings.run.skipped') }}</dt><dd>{{ number_format($latest->count_skipped) }}</dd></div>
                        <div class="fdl-stat"><dt>{{ trans('fastdl::strings.run.upload_size') }}</dt><dd>{{ FastDl::formatBytes($latest->bytes_planned) }}</dd></div>
                    </dl>

                    @if ($latest->status === RunStatus::Uploading && $latest->plannedUploads() > 0)
                        <div>
                            <div class="fdl-bar"><span style="width: {{ min(100, (int) round(($latest->count_uploaded + $latest->count_failed) * 100 / $latest->plannedUploads())) }}%"></span></div>
                            <p class="fdl-muted" style="margin-top: .35rem;">{{ trans('fastdl::strings.run.progress', ['done' => number_format($latest->count_uploaded), 'total' => number_format($latest->plannedUploads())]) }}</p>
                        </div>
                    @endif

                    @if ($entries->isNotEmpty())
                        <div class="fdl-diff fdl-mono">
                            @foreach ($entries as $entry)
                                <div class="{{ $entry->state === SyncRunEntry::STATE_FAILED ? 'is-failed' : 'is-' . $entry->action }}">
                                    <span class="sym">{{ FastDl::actionSymbol($entry) }}</span>
                                    <span class="key">{{ $entry->object_key }}</span>
                                    <span class="fdl-meta">
                                        @if ($entry->state === SyncRunEntry::STATE_FAILED && $entry->error)
                                            {{ \Illuminate\Support\Str::limit($entry->error, 80) }}
                                        @elseif ($entry->reason)
                                            {{ trans('fastdl::strings.run.reason.' . $entry->reason) }}
                                        @else
                                            {{ FastDl::formatBytes($entry->size) }}
                                        @endif
                                    </span>
                                </div>
                            @endforeach
                        </div>
                        @php($hidden = $latest->count_new + $latest->count_changed + $latest->count_delete + $latest->count_skipped - $entries->count())
                        @if ($hidden > 0)
                            <p class="fdl-muted">{{ trans('fastdl::strings.run.more', ['count' => number_format($hidden)]) }}</p>
                        @endif
                    @endif

                    @if ($latest->count_changed > 0)
                        <p class="fdl-muted">{{ trans('fastdl::strings.run.changed_same_name') }}</p>
                    @endif
                </div>
            </x-filament::section>
        @endif

        <div class="fdl-grid">
            {{-- Folder picker --}}
            <x-filament::section :heading="$profile ? trans('fastdl::strings.tree.heading', ['dir' => $profile->gameDir]) : trans('fastdl::strings.tree.heading', ['dir' => '…'])" :description="trans('fastdl::strings.tree.help')">
                <x-slot name="afterHeader">
                    <x-filament::button color="gray" size="sm" icon="tabler-refresh" wire:click="reloadTree" wire:loading.attr="disabled">{{ trans('fastdl::strings.tree.refresh') }}</x-filament::button>
                </x-slot>

                @if (! $profile)
                    <p class="fdl-muted">{{ trans('fastdl::strings.errors.no_profile') }}</p>
                @else
                    <div class="fdl-tree" role="tree" aria-label="{{ trans('fastdl::strings.tree.heading', ['dir' => $profile->gameDir]) }}">
                        @forelse ($rows as $row)
                            @if ($row['lock'] === 'note')
                                <div class="fdl-node" wire:key="fdl-{{ md5($row['path']) }}" style="padding-left: {{ 0.75 + $row['depth'] * 1.25 + 1.75 }}rem">
                                    <span class="fdl-note">{{ $row['note'] }}</span>
                                </div>
                            @else
                                @php($locked = $row['lock'] !== null)
                                <div class="fdl-node {{ $locked ? 'is-locked' : '' }}" role="treeitem" wire:key="fdl-{{ md5($row['path']) }}"
                                    @if ($row['directory']) aria-expanded="{{ $row['open'] ? 'true' : 'false' }}" @endif
                                    style="padding-left: {{ 0.75 + $row['depth'] * 1.25 }}rem">
                                    @if ($row['directory'] && ! $locked)
                                        <button type="button" class="fdl-twist" wire:click="toggleExpand(@js($row['path']))"
                                            aria-label="{{ trans($row['open'] ? 'fastdl::strings.tree.collapse' : 'fastdl::strings.tree.expand', ['name' => $row['name']]) }}">{{ $row['open'] ? '▼' : '▶' }}</button>
                                    @else
                                        <span class="fdl-twist is-hidden"></span>
                                    @endif

                                    <button type="button" role="checkbox"
                                        class="fdl-check {{ $row['state'] === Selection::CHECKED ? 'is-on' : ($row['state'] === Selection::PARTIAL ? 'is-partial' : '') }}"
                                        aria-checked="{{ $row['state'] === Selection::CHECKED ? 'true' : ($row['state'] === Selection::PARTIAL ? 'mixed' : 'false') }}"
                                        aria-label="{{ $row['name'] }}"
                                        @if ($locked || ! $canUpdate) aria-disabled="true" disabled @else wire:click="toggleSelect(@js($row['path']))" @endif
                                    >{{ $row['state'] === Selection::CHECKED ? '✓' : ($row['state'] === Selection::PARTIAL ? '–' : '') }}</button>

                                    @if ($row['directory'] && ! $locked)
                                        <button type="button" class="fdl-name fdl-mono" wire:click="toggleExpand(@js($row['path']))" tabindex="-1">{{ $row['name'] }}/</button>
                                    @else
                                        <span class="fdl-name fdl-mono">{{ $row['name'] }}{{ $row['directory'] ? '/' : '' }}</span>
                                    @endif

                                    <span class="fdl-meta">
                                        @if ($locked)
                                            {{ trans('fastdl::strings.tree.' . $row['lock']) }}
                                        @elseif (! $row['directory'])
                                            {{ FastDl::formatBytes($row['size']) }}
                                        @endif
                                    </span>
                                </div>
                            @endif
                        @empty
                            <div class="fdl-node"><span class="fdl-note">{{ trans('fastdl::strings.tree.empty') }}</span></div>
                        @endforelse
                    </div>
                @endif
            </x-filament::section>

            <div class="fdl-stack">
                {{-- Where it goes --}}
                <x-filament::section :heading="trans('fastdl::strings.tree.uploads_to')">
                    @if ($destinations === [])
                        <p class="fdl-muted">{{ trans('fastdl::strings.tree.nothing_selected') }}</p>
                    @else
                        <div class="fdl-keys fdl-mono">
                            @foreach ($destinations as $destination)
                                <div>
                                    <span class="{{ $destination['excluded'] ? 'is-excluded' : '' }}">{{ $destination['key'] }}</span>
                                    @if ($destination['excluded'])
                                        <span class="fdl-muted">{{ trans('fastdl::strings.tree.excluded') }}</span>
                                    @elseif ($destination['note'])
                                        <span class="fdl-muted">{{ $destination['note'] }}</span>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </x-filament::section>

                {{-- Settings and storage --}}
                <x-filament::section :heading="trans('fastdl::strings.setup.heading')">
                    <div class="fdl-stack">
                        {{ $this->form }}

                        <div class="fdl-row">
                            @if ($this->addStorageAction->isVisible()) {{ $this->addStorageAction }} @endif
                            @if ($this->editStorageAction->isVisible()) {{ $this->editStorageAction }} @endif
                            @if ($this->testStorageAction->isVisible()) {{ $this->testStorageAction }} @endif
                            @if ($this->deleteStorageAction->isVisible()) {{ $this->deleteStorageAction }} @endif
                        </div>

                        @if (! $this->canManageStorage() && ! config('fastdl.allow_owner_storage', true))
                            <p class="fdl-muted">{{ trans('fastdl::strings.storage.owner_storage_disabled') }}</p>
                        @endif
                    </div>
                </x-filament::section>
            </div>
        </div>

        {{-- History --}}
        <x-filament::section :heading="trans('fastdl::strings.run.heading')">
            @if ($runs->isEmpty())
                <p class="fdl-muted">{{ trans('fastdl::strings.run.none') }}</p>
            @else
                <div class="fdl-scroll">
                    <table class="fdl-table">
                        <thead>
                            <tr>
                                <th>{{ trans('fastdl::strings.run.started') }}</th>
                                <th>{{ trans('fastdl::strings.run.trigger') }}</th>
                                <th>{{ trans('fastdl::strings.run.status') }}</th>
                                <th class="num">{{ trans('fastdl::strings.run.uploaded') }}</th>
                                <th class="num">{{ trans('fastdl::strings.run.removed') }}</th>
                                <th class="num">{{ trans('fastdl::strings.run.failed') }}</th>
                                <th class="num">{{ trans('fastdl::strings.run.duration') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($runs as $run)
                                <tr wire:key="fdl-run-{{ $run->id }}">
                                    <td title="{{ $run->created_at }}">{{ $run->created_at->diffForHumans() }}</td>
                                    <td>{{ $run->user?->username ?? trans('fastdl::strings.trigger.' . $run->trigger) }} <span class="fdl-muted">· {{ $run->mode->getLabel() }}</span></td>
                                    <td>
                                        <x-filament::badge :color="$run->status->getColor()" style="display: inline-flex;">{{ $run->status->getLabel() }}</x-filament::badge>
                                        @if ($run->message && $run->id !== $latest?->id)
                                            <div class="fdl-muted" style="margin-top: .25rem; max-width: 32rem;">{{ $run->message }}</div>
                                        @endif
                                    </td>
                                    <td class="num">{{ number_format($run->count_uploaded) }}</td>
                                    <td class="num">{{ number_format($run->count_deleted) }}</td>
                                    <td class="num">{{ number_format($run->count_failed) }}</td>
                                    <td class="num">{{ $run->finished_at ? gmdate($run->started_at->diffInSeconds($run->finished_at) >= 3600 ? 'G:i:s' : 'i:s', (int) $run->started_at->diffInSeconds($run->finished_at)) : '…' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    </div>
</x-filament-panels::page>
