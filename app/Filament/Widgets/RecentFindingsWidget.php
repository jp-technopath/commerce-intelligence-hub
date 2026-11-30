<?php

namespace App\Filament\Widgets;

use App\Enums\FindingStatus;
use App\Models\Finding;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

class RecentFindingsWidget extends BaseWidget
{
    protected static ?int $sort = 2;
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        /** @var \App\Models\User|null $user */
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        return $user->hasPermission('findings.view_any') || $user->hasPermission('findings.view');
    }

    public function table(Table $table): Table
    {
        /** @var \App\Models\User|null $user */
        $user = auth()->user();

        $query = Finding::with('client')
            ->whereHas('client', fn ($q) => $q->external())
            ->whereIn('status', [
                FindingStatus::New->value,
                FindingStatus::Investigating->value,
            ]);

        if (! $user) {
            $query->whereRaw('1 = 0');
        } elseif (! $user->isSuperAdmin()) {
            $assignedClientIds = $user->getAssignedClientIds();
            if (! in_array('*', $assignedClientIds, true)) {
                $query->whereIn('client_id', $assignedClientIds);
            }

            if ($user->hasRole([\App\Models\Role::ROLE_CUSTOMER_ADMIN, \App\Models\Role::ROLE_CLIENT_USER])
                && ! $user->hasRole([\App\Models\Role::ROLE_PRODUCT_OWNER, \App\Models\Role::ROLE_ANALYST, \App\Models\Role::ROLE_ENGINEER])) {
                $query->customerVisible()
                    ->whereNotIn('visibility_classification', [
                        \App\Services\VisibilityService::CLASSIFICATION_RESTRICTED_TECHNICAL,
                        \App\Services\VisibilityService::CLASSIFICATION_RESTRICTED_FINANCIAL,
                    ]);
            }
        }

        return $table
            ->query(
                $query->latest('detected_at')
                    ->limit(10)
            )
            ->heading('Recent Open Findings')
            ->columns([
                Tables\Columns\TextColumn::make('client.name')
                    ->label('Client'),

                Tables\Columns\TextColumn::make('title')
                    ->formatStateUsing(fn (Finding $record): string => app(\App\Services\Intelligence\CanonicalCustomerIdentityDisplayService::class)->formatFindingTitle($record))
                    ->limit(60)
                    ->description(function (Finding $record): ?string {
                        if (! empty($record->account_identity_hash)) {
                            $display = app(\App\Services\Intelligence\CanonicalCustomerIdentityDisplayService::class)
                                ->resolveForFinding($record);
                            return $display['account_label'];
                        }
                        return null;
                    }),

                Tables\Columns\TextColumn::make('severity')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state instanceof \App\Enums\FindingSeverity ? $state->label() : ucfirst((string) $state))
                    ->color(fn ($state) => $state instanceof \App\Enums\FindingSeverity ? $state->color() : 'gray'),

                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state instanceof \App\Enums\FindingStatus ? $state->label() : ucfirst((string) $state))
                    ->color(fn ($state) => $state instanceof \App\Enums\FindingStatus ? $state->color() : 'gray'),

                Tables\Columns\TextColumn::make('detected_at')
                    ->since()
                    ->label('Detected'),
            ]);
    }
}
