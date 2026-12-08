<?php

namespace GabeHirakawa\Fastdl\Filament\Shared;

use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use GabeHirakawa\Fastdl\Models\StorageTarget;
use GabeHirakawa\Fastdl\Services\StorageClient;
use GabeHirakawa\Fastdl\Sync\KeyLayout;
use Throwable;

/**
 * The storage form, shared by the admin area (shared storage) and the server FastDL page
 * (storage an owner adds with their own credentials).
 */
class StorageForm
{
    /** @return Component[] */
    public static function components(bool $editing): array
    {
        return [
            TextInput::make('name')
                ->label(trans('fastdl::strings.storage.name'))
                ->required()
                ->maxLength(100),
            TextInput::make('bucket')
                ->label(trans('fastdl::strings.storage.bucket'))
                ->required()
                ->maxLength(255)
                ->regex('/^[A-Za-z0-9][A-Za-z0-9._-]{1,254}$/'),
            TextInput::make('endpoint')
                ->label(trans('fastdl::strings.storage.endpoint'))
                ->helperText(trans('fastdl::strings.storage.endpoint_help'))
                ->placeholder('https://')
                ->maxLength(255)
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    if (filled($value) && ($reason = StorageClient::guard()->check((string) $value)) !== null) {
                        $fail(trans('fastdl::strings.errors.endpoint_' . $reason));
                    }
                }),
            TextInput::make('region')
                ->label(trans('fastdl::strings.storage.region'))
                ->helperText(trans('fastdl::strings.storage.region_help'))
                ->default('us-east-1')
                ->required()
                ->maxLength(64),
            TextInput::make('access_key')
                ->label(trans('fastdl::strings.storage.access_key'))
                ->required()
                ->maxLength(255)
                ->autocomplete(false),
            TextInput::make('secret_key')
                ->label(trans('fastdl::strings.storage.secret_key'))
                ->helperText($editing ? trans('fastdl::strings.storage.secret_key_help') : null)
                ->password()
                ->required(!$editing)
                ->maxLength(255)
                ->autocomplete('new-password')
                // The stored secret is never sent back to the browser.
                ->formatStateUsing(fn () => null)
                ->dehydrated(fn ($state) => filled($state)),
            TextInput::make('public_url')
                ->label(trans('fastdl::strings.storage.public_url'))
                ->helperText(trans('fastdl::strings.storage.public_url_help'))
                ->placeholder('https://fastdl.example.com')
                ->required()
                ->maxLength(255)
                ->regex('/^https?:\/\/[^\s?#]+$/i'),
            Select::make('key_layout')
                ->label(trans('fastdl::strings.storage.key_layout'))
                ->helperText(trans('fastdl::strings.storage.key_layout_help'))
                ->options([
                    KeyLayout::SHARED => trans('fastdl::strings.storage.key_layout_shared'),
                    KeyLayout::PER_SERVER => trans('fastdl::strings.storage.key_layout_per_server'),
                ])
                ->default(KeyLayout::SHARED)
                ->selectablePlaceholder(false)
                ->required(),
            TextInput::make('cache_control')
                ->label(trans('fastdl::strings.storage.cache_control'))
                ->helperText(trans('fastdl::strings.storage.cache_control_help'))
                ->maxLength(255)
                ->regex('/^[\x20-\x7E]*$/'),
            Toggle::make('path_style')
                ->label(trans('fastdl::strings.storage.path_style'))
                ->helperText(trans('fastdl::strings.storage.path_style_help'))
                ->inline(false),
        ];
    }

    /**
     * Only the fields the form owns, so nothing else (such as owner_id) can be set through it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function clean(array $data): array
    {
        $clean = array_intersect_key($data, array_flip([
            'name', 'bucket', 'endpoint', 'region', 'access_key', 'secret_key', 'public_url', 'key_layout', 'cache_control', 'path_style',
        ]));

        foreach (['endpoint', 'cache_control'] as $nullable) {
            if (array_key_exists($nullable, $clean) && blank($clean[$nullable])) {
                $clean[$nullable] = null;
            }
        }

        if (isset($clean['public_url'])) {
            $clean['public_url'] = rtrim((string) $clean['public_url'], '/');
        }

        if (blank($clean['secret_key'] ?? null)) {
            unset($clean['secret_key']);
        }

        // Changed connection details have to be tested again.
        $clean['verified_at'] = null;

        return $clean;
    }

    /**
     * Run the connection test and tell the user what happened.
     */
    public static function test(StorageTarget $target): bool
    {
        try {
            $steps = StorageClient::for($target)->test();
        } catch (Throwable $exception) {
            $steps = ['connect' => StorageClient::describe($exception)];
        }

        $failed = array_filter($steps);

        if ($failed === []) {
            $target->forceFill(['verified_at' => now()])->save();

            Notification::make()
                ->title(trans('fastdl::strings.storage.test_ok'))
                ->success()
                ->send();

            return true;
        }

        $target->forceFill(['verified_at' => null])->save();

        Notification::make()
            ->title(trans('fastdl::strings.storage.test_failed'))
            ->body(collect($failed)->map(fn (string $error, string $step) => trans('fastdl::strings.storage.test_step', ['step' => ucfirst($step), 'error' => $error]))->implode("\n"))
            ->danger()
            ->persistent()
            ->send();

        return false;
    }
}
