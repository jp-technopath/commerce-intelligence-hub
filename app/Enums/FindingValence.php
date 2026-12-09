<?php

declare(strict_types=1);

namespace App\Enums;

enum FindingValence: string
{
    case Positive      = 'positive';
    case Negative      = 'negative';
    case Informational = 'informational';

    public function label(): string
    {
        return match ($this) {
            self::Positive      => 'Positive Achievement',
            self::Negative      => 'Performance Deviation',
            self::Informational => 'Informational',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Positive      => 'success',
            self::Negative      => 'danger',
            self::Informational => 'info',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::Positive      => 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300 border-emerald-200 dark:border-emerald-800',
            self::Negative      => 'bg-rose-50 text-rose-700 dark:bg-rose-950 dark:text-rose-300 border-rose-200 dark:border-rose-800',
            self::Informational => 'bg-sky-50 text-sky-700 dark:bg-sky-950 dark:text-sky-300 border-sky-200 dark:border-sky-800',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Positive      => 'heroicon-o-arrow-trending-up',
            self::Negative      => 'heroicon-o-arrow-trending-down',
            self::Informational => 'heroicon-o-information-circle',
        };
    }
}
