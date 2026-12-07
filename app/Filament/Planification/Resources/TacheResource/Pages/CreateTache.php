<?php

namespace App\Filament\Planification\Resources\TacheResource\Pages;

use App\Filament\Planification\Resources\TacheResource;
use App\Traits\Filament\HasPorteExercice;
use Filament\Actions;
use Filament\Resources\Pages\CreateRecord;

class CreateTache extends CreateRecord
{
    use HasPorteExercice;

    protected static string $resource = TacheResource::class;
}
