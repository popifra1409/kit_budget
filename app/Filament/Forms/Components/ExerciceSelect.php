<?php

namespace App\Filament\Forms\Components;

use App\Models\Exercice;
use Filament\Forms\Components\Select;

class ExerciceSelect
{
    public static function make(
        string $name      = 'exercice_id',
        bool   $avecReports = false  // ← NOUVEAU paramètre
    ): Select {
        // ✅ Statuts autorisés selon le contexte : les exercices où l'on saisit, plus les
        //    exercices clos quand le document porte des reports.
        $statuts = $avecReports
            ? [...Exercice::SAISISSIBLES, ...Exercice::CLOTURES]
            : Exercice::SAISISSIBLES;

        return Select::make($name)
            ->label($avecReports ? 'Exercice budgétaire (reports inclus)' : 'Exercice budgétaire')
            ->relationship(
                'exercice',
                'annee',
                fn($query) => $query->whereIn('statut', $statuts)->orderBy('annee', 'desc')
            )
            ->searchable()
            ->preload()
            ->required()
            // L'exercice de travail, s'il est saisissable dans ce contexte : proposer un exercice clos
            // comme défaut écrirait une valeur absente de la liste des options.
            ->default(function () use ($statuts) {
                $travail = Exercice::exerciceDeTravail();

                return $travail && in_array($travail->statut, $statuts, true)
                    ? $travail->id
                    : Exercice::getActif()?->id;
            })
            ->disabled(
                fn($record) =>
                $record && method_exists($record, 'estLectureSeule') && $record->estLectureSeule()
            )
            ->helperText(function ($record) use ($avecReports) {
                if ($record && method_exists($record, 'estLectureSeule') && $record->estLectureSeule()) {
                    $exercice = $record->exercice ?? null;
                    $motif = $exercice instanceof Exercice ? $exercice->motifVerrou() : '';

                    return $motif ?: '⚠️ Exercice non modifiable - Modification impossible';
                }
                return $avecReports
                    ? '📅 Sélectionnez l\'exercice d\'origine pour les documents reportés (ex: 2025)'
                    : 'Exercice dans lequel sera créé cet élément';
            })
            ->getSearchResultsUsing(function (string $search) use ($statuts) {
                return Exercice::whereIn('statut', $statuts)
                    ->where(function ($query) use ($search) {
                        $query->where('annee', 'like', "%{$search}%")
                            ->orWhere('libelle', 'like', "%{$search}%");
                    })
                    ->orderBy('annee', 'desc')
                    ->limit(50)
                    ->get()
                    ->mapWithKeys(fn($exercice) => [
                        $exercice->id => $exercice->annee
                            . ' - ' . $exercice->getBadgeStatut()
                            . ($exercice->statut === 'cloture' ? ' 📋 (report)' : '')
                    ]);
            })
            ->getOptionLabelUsing(function ($value) {
                if (!$value) return null;
                if ($value instanceof Exercice) {
                    return $value->annee . ' - ' . $value->getBadgeStatut();
                }
                $exercice = Exercice::find($value);
                return $exercice
                    ? $exercice->annee . ' - ' . $exercice->getBadgeStatut()
                    . ($exercice->statut === 'cloture' ? ' 📋 (report)' : '')
                    : null;
            });
    }
}
