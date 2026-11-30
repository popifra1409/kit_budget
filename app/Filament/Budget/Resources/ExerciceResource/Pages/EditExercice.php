<?php

namespace App\Filament\Budget\Resources\ExerciceResource\Pages;

use App\Filament\Budget\Resources\ExerciceResource;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditExercice extends EditRecord
{
    protected static string $resource = ExerciceResource::class;

    /**
     * Le refus se joue ici et non dans ExerciceResource::canEdit() : la règle métier doit être
     * dite à celui qui clique, pas au rendu de la liste. Accessible même par URL directe.
     */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        if ($this->record->estLectureSeule()) {
            Notification::make()
                ->title('🔒 Modification impossible')
                ->warning()
                ->body("L'exercice {$this->record->annee} est {$this->record->getBadgeStatut()}."
                    . ($this->record->motifVerrou() ? ' ' . $this->record->motifVerrou() : ''))
                ->persistent()
                ->send();

            $this->redirect(ExerciceResource::getUrl('index'));
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }
}
