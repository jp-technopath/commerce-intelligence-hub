<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\McpContentProposalResource\Pages;
use App\Models\Client;
use App\Models\McpContentProposal;
use App\Models\User;
use App\Services\Mcp\McpAuthorizationService;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

class McpContentProposalResource extends Resource
{
    protected static ?string $model = McpContentProposal::class;

    protected static ?string $navigationIcon = 'heroicon-o-pencil-square';

    protected static ?string $navigationLabel = 'Product Content Proposals';

    protected static ?string $navigationGroup = 'Intelligence';

    protected static ?int $navigationSort = 6;

    protected static ?string $modelLabel = 'Product Content Proposal';

    protected static ?string $pluralModelLabel = 'Product Content Proposals';

    protected static ?string $slug = 'mcp-content-proposals';

    public static function canViewAny(): bool
    {
        if (! Schema::hasTable('mcp_content_proposals')) {
            return false;
        }

        $user = Auth::user();
        if (! $user instanceof User) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $auth = app(McpAuthorizationService::class);
        $assignedIds = $user->getAssignedClientIds();
        $clients = in_array('*', $assignedIds, true)
            ? Client::query()->get()
            : Client::query()->whereIn('id', $assignedIds)->get();

        foreach ($clients as $client) {
            if ($auth->userHasMcpPermission($user, $client, 'mcp.content_review')
                || $auth->userHasMcpPermission($user, $client, 'mcp.content_approve')
                || $auth->userHasMcpPermission($user, $client, 'mcp.content_publish')
            ) {
                return true;
            }
        }

        return false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function canView(Model $record): bool
    {
        if (! $record instanceof McpContentProposal) {
            return false;
        }

        $user = Auth::user();
        if (! $user instanceof User) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $client = $record->client ?? Client::query()->find($record->client_id);
        if (! $client instanceof Client) {
            return false;
        }

        $auth = app(McpAuthorizationService::class);

        return $auth->userHasMcpPermission($user, $client, 'mcp.content_review')
            || $auth->userHasMcpPermission($user, $client, 'mcp.content_approve')
            || $auth->userHasMcpPermission($user, $client, 'mcp.content_publish');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canViewAny()) {
            return null;
        }

        $count = static::getEloquentQuery()
            ->whereIn('status', [
                McpContentProposal::STATUS_PENDING_APPROVAL,
                McpContentProposal::STATUS_APPROVED,
            ])
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make('Proposal Overview')
                ->schema([
                    Infolists\Components\TextEntry::make('client.name')
                        ->label('Customer'),
                    Infolists\Components\TextEntry::make('sku')
                        ->label('Product SKU')
                        ->copyable()
                        ->weight('bold'),
                    Infolists\Components\TextEntry::make('store_code')
                        ->label('Storefront View')
                        ->badge(),
                    Infolists\Components\TextEntry::make('proposal_type')
                        ->label('Request Type')
                        ->formatStateUsing(fn (string $state): string => $state === McpContentProposal::TYPE_ROLLBACK ? 'Rollback Request' : 'Content Update'),
                    Infolists\Components\TextEntry::make('status')
                        ->label('Status')
                        ->badge()
                        ->color(fn (string $state): string => match ($state) {
                            McpContentProposal::STATUS_PENDING_APPROVAL => 'warning',
                            McpContentProposal::STATUS_APPROVED => 'info',
                            McpContentProposal::STATUS_PUBLISHED => 'success',
                            McpContentProposal::STATUS_REJECTED, McpContentProposal::STATUS_FAILED, McpContentProposal::STATUS_STALE_BLOCKED => 'danger',
                            default => 'gray',
                        }),
                    Infolists\Components\TextEntry::make('proposer.name')
                        ->label('Proposed By'),
                    Infolists\Components\TextEntry::make('approver.name')
                        ->label('Approved By')
                        ->placeholder('Pending explicit approval'),
                    Infolists\Components\TextEntry::make('verified_at')
                        ->label('Published & Verified At')
                        ->dateTime()
                        ->placeholder('Not published yet'),
                    Infolists\Components\TextEntry::make('failure_reason')
                        ->label('Status / Failure Details')
                        ->visible(fn (McpContentProposal $record): bool => filled($record->failure_reason))
                        ->color('danger')
                        ->columnSpanFull(),
                ])
                ->columns(4),

            Infolists\Components\Section::make('Before vs. Proposed Comparison & Validation')
                ->schema([
                    Infolists\Components\ViewEntry::make('comparison')
                        ->view('filament.components.mcp-content-proposal-comparison')
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('client.name')
                    ->label('Customer')
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('sku')
                    ->label('SKU')
                    ->searchable()
                    ->weight('bold'),
                Tables\Columns\TextColumn::make('store_code')
                    ->label('Storefront')
                    ->badge(),
                Tables\Columns\TextColumn::make('changed_fields_json')
                    ->label('Fields')
                    ->formatStateUsing(fn ($state): string => is_array($state) ? implode(', ', $state) : (string) $state),
                Tables\Columns\BadgeColumn::make('status')
                    ->colors([
                        'warning' => McpContentProposal::STATUS_PENDING_APPROVAL,
                        'info' => McpContentProposal::STATUS_APPROVED,
                        'success' => McpContentProposal::STATUS_PUBLISHED,
                        'danger' => [
                            McpContentProposal::STATUS_REJECTED,
                            McpContentProposal::STATUS_FAILED,
                            McpContentProposal::STATUS_STALE_BLOCKED,
                            McpContentProposal::STATUS_UNCERTAIN_RECONCILIATION,
                        ],
                        'gray' => [
                            McpContentProposal::STATUS_EXPIRED,
                            McpContentProposal::STATUS_SUPERSEDED,
                            McpContentProposal::STATUS_ROLLED_BACK,
                        ],
                    ]),
                Tables\Columns\TextColumn::make('proposer.name')
                    ->label('Proposed By'),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Created')
                    ->since()
                    ->sortable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        McpContentProposal::STATUS_PENDING_APPROVAL => 'Pending Approval',
                        McpContentProposal::STATUS_APPROVED => 'Approved (Ready to Publish)',
                        McpContentProposal::STATUS_PUBLISHED => 'Published & Verified',
                        McpContentProposal::STATUS_REJECTED => 'Rejected',
                        McpContentProposal::STATUS_STALE_BLOCKED => 'Stale Blocked',
                        McpContentProposal::STATUS_UNCERTAIN_RECONCILIATION => 'Needs Reconciliation',
                        McpContentProposal::STATUS_FAILED => 'Failed',
                        McpContentProposal::STATUS_ROLLED_BACK => 'Rolled Back',
                    ]),
                Tables\Filters\SelectFilter::make('client_id')
                    ->label('Customer')
                    ->relationship('client', 'name'),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->label('Review'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMcpContentProposals::route('/'),
            'view' => Pages\ViewMcpContentProposal::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['client', 'proposer', 'reviewer', 'approver', 'executor']);

        $user = Auth::user();
        if (! $user instanceof User) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin()) {
            return $query;
        }

        $auth = app(McpAuthorizationService::class);
        $assignedIds = $user->getAssignedClientIds();
        $clients = in_array('*', $assignedIds, true)
            ? Client::query()->get()
            : Client::query()->whereIn('id', $assignedIds)->get();

        $allowedClientIds = [];
        foreach ($clients as $client) {
            if ($auth->userHasMcpPermission($user, $client, 'mcp.content_review')
                || $auth->userHasMcpPermission($user, $client, 'mcp.content_approve')
                || $auth->userHasMcpPermission($user, $client, 'mcp.content_publish')
            ) {
                $allowedClientIds[] = $client->id;
            }
        }

        if ($allowedClientIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('client_id', $allowedClientIds);
    }
}
