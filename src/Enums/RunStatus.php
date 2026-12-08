<?php

namespace GabeHirakawa\Fastdl\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum RunStatus: string implements HasColor, HasLabel
{
    case Pending = 'pending';
    case Scanning = 'scanning';
    case AwaitingConfirmation = 'awaiting_confirmation';
    case Uploading = 'uploading';
    case Completed = 'completed';
    case CompletedWithErrors = 'completed_with_errors';
    case Previewed = 'previewed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /** @return self[] */
    public static function active(): array
    {
        return [self::Pending, self::Scanning, self::AwaitingConfirmation, self::Uploading];
    }

    public function isActive(): bool
    {
        return in_array($this, self::active(), true);
    }

    public function getLabel(): string
    {
        return trans('fastdl::strings.status.' . $this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Completed => 'success',
            self::Previewed => 'info',
            self::CompletedWithErrors, self::AwaitingConfirmation => 'warning',
            self::Failed => 'danger',
            self::Cancelled => 'gray',
            default => 'primary',
        };
    }
}
