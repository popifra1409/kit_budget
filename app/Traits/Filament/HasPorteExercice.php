<?php

namespace App\Traits\Filament;

use App\Models\Exercice;
use Filament\Notifications\Notification;

/**
 * Trait HasPorteExercice — #159 ①.5b : la porte de CRÉATION sur l'exercice.
 *
 * Posé sur une page `CreateRecord` : le bouton « Créer » reste visible — un bouton masqué ne dit pas
 * pourquoi la saisie est fermée —, le motif est affiché dès l'ouverture du formulaire, et la
 * soumission n'enregistre rien.
 *
 * L'exercice jugé est celui que le FORMULAIRE nomme (`exercice_id`), à défaut du choix de travail :
 * certains formulaires visent un autre exercice que celui du bandeau (exercice de la BC/DA à engager,
 * exercice d'origine d'un document reporté).
 */
trait HasPorteExercice
{
    /** Le motif du refus, ou null quand la création est ouverte. */
    protected function motifPorte(): ?string
    {
        $id = (int) ($this->data['exercice_id'] ?? 0);

        if (! $id) {
            return Exercice::motifSaisieRefusee();
        }

        $cible = Exercice::find($id);

        if (! $cible) {
            return "Création refusée : l'exercice demandé (#{$id}) n'existe plus — il est peut-être à la "
                . "corbeille. Choisissez un exercice proposé par le sélecteur.";
        }

        return Exercice::motifSaisieRefusee($cible);
    }

    /** Signale le motif (rien quand la porte est ouverte). */
    protected function signalerPorte(): void
    {
        $motif = $this->motifPorte();

        if ($motif === null) {
            return;
        }

        Notification::make()
            ->title('Exercice verrouillé')
            ->warning()
            ->persistent()
            ->body($motif)
            ->send();
    }

    public function mount(): void
    {
        parent::mount();

        $this->signalerPorte();
    }

    public function create(bool $another = false): void
    {
        if ($this->motifPorte() !== null) {
            $this->signalerPorte();

            return;
        }

        parent::create($another);
    }
}
