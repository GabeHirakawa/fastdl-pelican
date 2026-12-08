<?php

namespace GabeHirakawa\Fastdl;

use App\Contracts\Plugins\HasPluginSettings;
use App\Traits\EnvironmentWriterTrait;
use Filament\Contracts\Plugin;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Panel;

class FastdlPlugin implements HasPluginSettings, Plugin
{
    use EnvironmentWriterTrait;

    public function getId(): string
    {
        return 'fastdl';
    }

    public function register(Panel $panel): void
    {
        $id = str($panel->getId())->title();

        $panel->discoverResources(plugin_path($this->getId(), "src/Filament/$id/Resources"), "GabeHirakawa\\Fastdl\\Filament\\$id\\Resources");
        $panel->discoverPages(plugin_path($this->getId(), "src/Filament/$id/Pages"), "GabeHirakawa\\Fastdl\\Filament\\$id\\Pages");
    }

    public function boot(Panel $panel): void {}

    public function getSettingsFormData(): array
    {
        return [
            'max_file_size_mb' => (int) config('fastdl.max_file_size_mb'),
            'deletion_threshold_percent' => (int) config('fastdl.deletion_threshold_percent'),
            'relay_cap_mb' => (int) config('fastdl.relay_cap_mb'),
            'agent_concurrency' => (int) config('fastdl.agent_concurrency'),
            'allow_owner_storage' => (bool) config('fastdl.allow_owner_storage'),
            'allow_private_endpoints' => (bool) config('fastdl.allow_private_endpoints'),
        ];
    }

    public function getSettingsForm(): array
    {
        return [
            TextInput::make('max_file_size_mb')
                ->label(trans('fastdl::strings.settings.max_file_size_mb'))
                ->helperText(trans('fastdl::strings.settings.max_file_size_mb_help'))
                ->numeric()->integer()->minValue(0)->required(),
            TextInput::make('deletion_threshold_percent')
                ->label(trans('fastdl::strings.settings.deletion_threshold_percent'))
                ->helperText(trans('fastdl::strings.settings.deletion_threshold_percent_help'))
                ->numeric()->integer()->minValue(0)->maxValue(100)->required(),
            TextInput::make('relay_cap_mb')
                ->label(trans('fastdl::strings.settings.relay_cap_mb'))
                ->helperText(trans('fastdl::strings.settings.relay_cap_mb_help'))
                ->numeric()->integer()->minValue(0)->required(),
            TextInput::make('agent_concurrency')
                ->label(trans('fastdl::strings.settings.agent_concurrency'))
                ->numeric()->integer()->minValue(1)->maxValue(16)->required(),
            Toggle::make('allow_owner_storage')
                ->label(trans('fastdl::strings.settings.allow_owner_storage')),
            Toggle::make('allow_private_endpoints')
                ->label(trans('fastdl::strings.settings.allow_private_endpoints'))
                ->helperText(trans('fastdl::strings.settings.allow_private_endpoints_help')),
        ];
    }

    public function saveSettings(array $data): void
    {
        $this->writeToEnvironment([
            'FASTDL_MAX_FILE_SIZE_MB' => (int) $data['max_file_size_mb'],
            'FASTDL_DELETION_THRESHOLD_PERCENT' => (int) $data['deletion_threshold_percent'],
            'FASTDL_RELAY_CAP_MB' => (int) $data['relay_cap_mb'],
            'FASTDL_AGENT_CONCURRENCY' => (int) $data['agent_concurrency'],
            'FASTDL_ALLOW_OWNER_STORAGE' => $data['allow_owner_storage'] ? 'true' : 'false',
            'FASTDL_ALLOW_PRIVATE_ENDPOINTS' => $data['allow_private_endpoints'] ? 'true' : 'false',
        ]);

        Notification::make()
            ->title(trans('fastdl::strings.settings.saved'))
            ->success()
            ->send();
    }
}
