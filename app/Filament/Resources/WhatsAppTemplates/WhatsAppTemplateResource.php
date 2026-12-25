<?php

namespace App\Filament\Resources\WhatsAppTemplates;

use App\Filament\Clusters\Plantillas\PlantillasCluster;
use App\Filament\Resources\WhatsAppTemplates\Pages\CreateWhatsAppTemplate;
use App\Filament\Resources\WhatsAppTemplates\Pages\EditWhatsAppTemplate;
use App\Filament\Resources\WhatsAppTemplates\Pages\ListWhatsAppTemplates;
use App\Filament\Resources\WhatsAppTemplates\Pages\ViewWhatsAppTemplate;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsAppCommunication;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class WhatsAppTemplateResource extends Resource
{
    protected static ?string $model = WhatsAppTemplate::class;

    protected static ?string $cluster = PlantillasCluster::class;

    protected static ?string $modelLabel = 'Plantilla de WhatsApp';

    protected static ?string $pluralModelLabel = 'Plantillas de WhatsApp';

    protected static ?string $navigationLabel = 'Plantillas de WhatsApp';

    protected static ?int $navigationSort = 40;

    private static function hasTemplatePermission(string $permission): bool
    {
        $user = User::current();

        return $user !== null && $user->isAssociationUser() && $user->hasPermission($permission);
    }

    public static function canViewAny(): bool
    {
        return static::hasTemplatePermission('whatsapp_templates.view');
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny();
    }

    public static function canCreate(): bool
    {
        return static::canViewAny() && static::hasTemplatePermission('whatsapp_templates.create');
    }

    public static function canEdit(Model $record): bool
    {
        return static::canViewAny() && static::hasTemplatePermission('whatsapp_templates.edit');
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Plantilla de mensaje')
                ->schema([
                    TextInput::make('name')
                        ->label('Nombre')
                        ->required()
                        ->maxLength(WhatsAppTemplate::MAX_NAME_LENGTH)
                        ->unique(ignoreRecord: true),
                    Textarea::make('message')
                        ->label('Mensaje')
                        ->required()
                        ->rows(8)
                        ->maxLength(WhatsAppCommunication::MAX_MESSAGE_LENGTH)
                        ->helperText('Variables disponibles: {nombre}, {nombre_completo} y {asociacion}. No incluyas datos sensibles ni enlaces privados.')
                        ->rules([
                            fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if ($error = WhatsAppCommunication::templateError($value)) {
                                    $fail($error);
                                }
                            },
                        ])
                        ->columnSpanFull(),
                    Toggle::make('is_active')
                        ->label('Activa')
                        ->default(true)
                        ->required()
                        ->helperText('Desactiva la plantilla para archivarla y ocultarla en el Centro de comunicaciones.'),
                ])
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Nombre')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('message')
                    ->label('Mensaje')
                    ->limit(80)
                    ->wrap(),
                IconColumn::make('is_active')
                    ->label('Activa')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label('Última modificación')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
            ])
            ->defaultSort('name')
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Estado')
                    ->trueLabel('Activas')
                    ->falseLabel('Archivadas')
                    ->placeholder('Todas'),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make()->label('Ver'),
                    static::duplicateAction(),
                    EditAction::make()->label('Editar'),
                    static::statusAction(false),
                    static::statusAction(true),
                ]),
            ]);
    }

    private static function duplicateAction(): Action
    {
        return Action::make('duplicate')
            ->label('Duplicar')
            ->icon('heroicon-o-document-duplicate')
            ->color('gray')
            ->visible(fn (): bool => static::canCreate())
            ->modalHeading('Duplicar plantilla')
            ->modalDescription('La copia se crea archivada para que puedas revisarla antes de activarla.')
            ->fillForm(fn (WhatsAppTemplate $record): array => [
                'name' => mb_substr($record->name, 0, 110).' (copia)',
            ])
            ->schema([
                TextInput::make('name')
                    ->label('Nombre de la copia')
                    ->required()
                    ->maxLength(WhatsAppTemplate::MAX_NAME_LENGTH)
                    ->unique(table: WhatsAppTemplate::class, column: 'name', ignoreRecord: false),
            ])
            ->action(function (WhatsAppTemplate $record, array $data): void {
                abort_unless(static::canCreate(), 403);
                $source = WhatsAppTemplate::query()->findOrFail($record->getKey());

                WhatsAppTemplate::query()->create([
                    'name' => $data['name'],
                    'message' => $source->message,
                    'is_active' => false,
                ]);

                Notification::make()->success()->title('Plantilla duplicada')->send();
            });
    }

    private static function statusAction(bool $active): Action
    {
        return Action::make($active ? 'reactivate' : 'archive')
            ->label($active ? 'Reactivar' : 'Archivar')
            ->icon($active ? 'heroicon-o-check-circle' : 'heroicon-o-archive-box')
            ->color('gray')
            ->visible(fn (WhatsAppTemplate $record): bool => static::canEdit($record) && $record->is_active !== $active)
            ->requiresConfirmation()
            ->action(function (WhatsAppTemplate $record) use ($active): void {
                abort_unless(static::canEdit($record), 403);
                $current = WhatsAppTemplate::query()->findOrFail($record->getKey());
                $current->update(['is_active' => $active]);

                Notification::make()->success()->title($active ? 'Plantilla reactivada' : 'Plantilla archivada')->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWhatsAppTemplates::route('/'),
            'create' => CreateWhatsAppTemplate::route('/create'),
            'view' => ViewWhatsAppTemplate::route('/{record}'),
            'edit' => EditWhatsAppTemplate::route('/{record}/edit'),
        ];
    }
}
