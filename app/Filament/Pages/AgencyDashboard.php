<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\RecentFindingsWidget;
use App\Filament\Widgets\StatsOverviewWidget;
use Filament\Pages\Dashboard as BaseDashboard;

class AgencyDashboard extends BaseDashboard
{
    protected static ?string $navigationIcon = 'heroicon-o-home';
    protected static ?string $navigationLabel = 'Agency Dashboard';
    protected static ?string $title = 'Agency Dashboard';
    protected static ?string $navigationGroup = 'Dashboard';
    protected static ?int $navigationSort = 1;

    public function mount(): void
    {
        /** @var \App\Models\User|null $user */
        $user = auth()->user();
        if (! $user || ! $user->isInternalStaff()) {
            $this->redirect(CustomerDashboard::getUrl());
            return;
        }
    }

    public function getWidgets(): array
    {
        /** @var \App\Models\User|null $user */
        $user = auth()->user();
        if (! $user || ! $user->isInternalStaff()) {
            return [];
        }

        return [
            StatsOverviewWidget::class,
            RecentFindingsWidget::class,
        ];
    }

    public static function shouldRegisterNavigation(): bool
    {
        /** @var \App\Models\User|null $user */
        $user = auth()->user();

        return $user !== null && $user->isInternalStaff();
    }

    public static function canAccess(): bool
    {
        /** @var \App\Models\User|null $user */
        $user = auth()->user();

        return $user !== null && $user->isInternalStaff();
    }
}
