<?php

namespace GabeHirakawa\Fastdl\Filament\Admin\Resources\StorageTargets;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use GabeHirakawa\Fastdl\Filament\Admin\Resources\StorageTargets\Pages\ManageStorageTargets;
use GabeHirakawa\Fastdl\Filament\Shared\StorageForm;
use GabeHirakawa\Fastdl\Models\StorageTarget;
use GabeHirakawa\Fastdl\Sync\KeyLayout;
use Illuminate\Database\Eloquent\Builder;

/**
 * Shared storage that every server may upload to. Storage that owners add for themselves
 * is managed on the server's FastDL page and is not listed here.
 */
class StorageTargetResource extends Resource
{
    protected static ?string $model = StorageTarget::class;

    protected static ?string $slug = 'fastdl-storage';

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-bucket';

    public static function getNavigationLabel(): string
    {
        return trans('fastdl::strings.storage.heading');
    }

    public static function getModelLabel(): string
    {
        return trans('fastdl::strings.storage.heading');
    }

    public static function getPluralModelLabel(): string
    {
        return trans('fastdl::strings.storage.heading');
    }

    public static function getNavigationGroup(): ?string
    {
        return trans('fastdl::strings.navigation_group');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereNull('owner_id');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(trans('fastdl::strings.storage.name')),
                TextColumn::make('bucket')
                    ->label(trans('fastdl::strings.storage.bucket')),
                TextColumn::make('public_url')
                    ->label(trans('fastdl::strings.storage.public_url')),
                TextColumn::make('key_layout')
                    ->label(trans('fastdl::strings.storage.key_layout'))
                    ->formatStateUsing(fn (string $state) => $state === KeyLayout::PER_SERVER ? '{game}/{server}/' : '{game}/')
                    ->badge(),
                TextColumn::make('server_configs_count')
                    ->label(trans('fastdl::strings.storage.servers'))
                    ->counts('serverConfigs'),
                IconColumn::make('verified_at')
                    ->label(trans('fastdl::strings.storage.verified'))
                    ->state(fn (StorageTarget $target) => $target->verified_at !== null)
                    ->boolean()
                    ->tooltip(fn (StorageTarget $target) => $target->verified_at?->diffForHumans() ?? trans('fastdl::strings.storage.not_verified')),
            ])
            ->recordActions([
                Action::make('test')
                    ->label(trans('fastdl::strings.storage.test'))
                    ->icon('tabler-plug-connected')
                    ->authorize(fn (StorageTarget $target) => user()?->can('update', $target))
                    ->action(fn (StorageTarget $target) => StorageForm::test($target)),
                EditAction::make()
                    ->schema(StorageForm::components(true))
                    ->mutateDataUsing(fn (array $data) => StorageForm::clean($data)),
                DeleteAction::make()
                    ->modalDescription(trans('fastdl::strings.storage.delete_confirm')),
            ])
            ->toolbarActions([
                CreateAction::make()
                    ->createAnother(false)
                    ->schema(StorageForm::components(false))
                    ->mutateDataUsing(fn (array $data) => [...StorageForm::clean($data), 'owner_id' => null]),
            ])
            ->emptyStateIcon('tabler-bucket')
            ->emptyStateDescription('')
            ->emptyStateHeading(trans('fastdl::strings.setup.storage_none'));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(StorageForm::components(true));
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageStorageTargets::route('/'),
        ];
    }
}
