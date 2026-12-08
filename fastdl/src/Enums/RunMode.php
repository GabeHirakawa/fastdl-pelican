<?php

namespace GabeHirakawa\Fastdl\Enums;

use Filament\Support\Contracts\HasLabel;

enum RunMode: string implements HasLabel
{
    /** A node agent uploads straight to the bucket. */
    case Agent = 'agent';

    /** The panel pulls files through Wings and uploads them itself. Capped. */
    case Relay = 'relay';

    public function getLabel(): string
    {
        return trans('fastdl::strings.mode.' . $this->value);
    }
}
