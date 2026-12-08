<?php

namespace GabeHirakawa\Fastdl\Filament\Admin\Resources\Agents;

use App\Models\Node;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use GabeHirakawa\Fastdl\Filament\Admin\Resources\Agents\Pages\ManageAgents;
use GabeHirakawa\Fastdl\Models\Agent;
use GabeHirakawa\Fastdl\Models\ServerConfig;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class AgentResource extends Resource
{
    protected static ?string $model = Agent::class;

    protected static ?string $slug = 'fastdl-agents';

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-plug-connected';

    public static function getNavigationLabel(): string
    {
        return trans('fastdl::strings.agents.plural');
    }

    public static function getModelLabel(): string
    {
        return trans('fastdl::strings.agents.label');
    }

    public static function getPluralModelLabel(): string
    {
        return trans('fastdl::strings.agents.plural');
    }

    public static function getNavigationGroup(): ?string
    {
        return trans('fastdl::strings.navigation_group');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('node');
    }

    /**
     * The command an admin runs on the node. It contains the token, which exists only here.
     */
    public static function installCommand(Agent $agent, string $token): string
    {
        return implode(" \\\n  ", [
            'docker run -d --name fastdl-agent --restart unless-stopped',
            '--cap-drop ALL --cap-add DAC_READ_SEARCH --security-opt no-new-privileges',
            '-v ' . escapeshellarg($agent->node->daemon_base . ':/volumes:ro'),
            '-e PANEL_URL=' . escapeshellarg(rtrim((string) config('app.url'), '/')),
            '-e AGENT_TOKEN=' . escapeshellarg($token),
            (string) config('fastdl.agent_image', 'ghcr.io/gabehirakawa/fastdl-agent:latest'),
        ]);
    }

    public static function showInstallCommand(Agent $agent, string $token): void
    {
        Notification::make()
            ->title(trans('fastdl::strings.agents.install_heading', ['node' => $agent->node->name]))
            ->body(new HtmlString(
                '<p>' . e(trans('fastdl::strings.agents.install_help')) . '</p>'
                . '<pre style="margin-top:.75rem;padding:.75rem;border-radius:.5rem;background:rgba(127,127,127,.15);font-size:.75rem;line-height:1.5;white-space:pre-wrap;word-break:break-all;user-select:all">'
                . e(self::installCommand($agent, $token)) . '</pre>'
            ))
            ->success()
            ->persistent()
            ->send();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('node.name')
                    ->label(trans('fastdl::strings.agents.node')),
                TextColumn::make('status')
                    ->label(trans('fastdl::strings.agents.status'))
                    ->state(fn (Agent $agent) => match (true) {
                        $agent->isOnline() => trans('fastdl::strings.agents.online'),
                        $agent->last_seen_at === null => trans('fastdl::strings.agents.never_seen'),
                        default => trans('fastdl::strings.agents.offline'),
                    })
                    ->color(fn (Agent $agent) => match (true) {
                        $agent->isOnline() => 'success',
                        $agent->last_seen_at === null => 'gray',
                        default => 'danger',
                    })
                    ->badge(),
                TextColumn::make('version')
                    ->label(trans('fastdl::strings.agents.version'))
                    ->placeholder('-'),
                TextColumn::make('last_seen_at')
                    ->label(trans('fastdl::strings.agents.last_seen'))
                    ->since()
                    ->placeholder('-'),
                TextColumn::make('servers')
                    ->label(trans('fastdl::strings.agents.servers'))
                    ->state(fn (Agent $agent) => ServerConfig::query()->whereHas('server', fn (Builder $query) => $query->where('node_id', $agent->node_id))->count()),
            ])
            ->poll('15s')
            ->recordActions([
                Action::make('rotate')
                    ->label(trans('fastdl::strings.agents.rotate'))
                    ->icon('tabler-key')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription(trans('fastdl::strings.agents.rotate_confirm'))
                    ->authorize(fn (Agent $agent) => user()?->can('update', $agent))
                    ->action(function (Agent $agent) {
                        $token = $agent->rotateToken();
                        $agent->forceFill(['last_seen_at' => null, 'version' => null])->save();

                        self::showInstallCommand($agent, $token);
                    }),
                DeleteAction::make()
                    ->modalDescription(trans('fastdl::strings.agents.delete_confirm')),
            ])
            ->toolbarActions([
                CreateAction::make()
                    ->label(trans('fastdl::strings.agents.create'))
                    ->createAnother(false)
                    ->successNotification(null)
                    ->using(function (array $data) {
                        $agent = new Agent(['node_id' => $data['node_id']]);
                        $token = $agent->rotateToken();
                        $agent->save();

                        self::showInstallCommand($agent, $token);

                        return $agent;
                    }),
            ])
            ->emptyStateIcon('tabler-plug-connected')
            ->emptyStateHeading(trans('fastdl::strings.agents.plural'))
            ->emptyStateDescription(trans('fastdl::strings.agents.empty'));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('node_id')
                    ->label(trans('fastdl::strings.agents.node'))
                    ->options(fn () => Node::query()
                        ->whereIn('id', user()?->accessibleNodes()->pluck('id') ?? [])
                        ->whereNotIn('id', Agent::query()->select('node_id'))
                        ->orderBy('name')
                        ->pluck('name', 'id'))
                    ->helperText(fn () => Node::query()->whereNotIn('id', Agent::query()->select('node_id'))->exists() ? null : trans('fastdl::strings.agents.no_nodes'))
                    ->required()
                    ->exists('nodes', 'id')
                    ->unique('fastdl_agents', 'node_id'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageAgents::route('/'),
        ];
    }
}
