<?php

namespace GabeHirakawa\Fastdl\Enums;

use Filament\Support\Contracts\HasLabel;

enum DeleteMode: string implements HasLabel
{
    case Mirror = 'mirror';
    case Keep = 'keep';

    public function getLabel(): string
    {
        return trans('fastdl::strings.delete_mode.' . $this->value);
    }
}
