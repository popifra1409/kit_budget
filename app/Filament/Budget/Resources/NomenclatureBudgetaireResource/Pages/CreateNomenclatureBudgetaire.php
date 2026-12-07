<?php

namespace App\Filament\Budget\Resources\NomenclatureBudgetaireResource\Pages;

use App\Filament\Budget\Resources\NomenclatureBudgetaireResource;
use App\Traits\Filament\HasPorteExercice;
use Filament\Resources\Pages\CreateRecord;

class CreateNomenclatureBudgetaire extends CreateRecord
{
    use HasPorteExercice;

    protected static string $resource = NomenclatureBudgetaireResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['version'] = 1;
        $data['modifie_par'] = auth()->id();

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
