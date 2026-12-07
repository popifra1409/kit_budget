<?php
// app/Http/Controllers/ExerciceTravailController.php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Exercice;
use Illuminate\Http\Request;

/**
 * #159 — basculer l'exercice de TRAVAIL sans toucher au cycle de vie.
 *
 * La couronne `exercices.actif` ne se pose que par « Lancer l'exercice », donc après l'adoption au
 * conseil (Exercice::activer()). Préparer l'année suivante pendant que l'année en cours court est
 * pourtant le statut `preparation` : sans ce choix, les écrans filtrent sur l'exercice lancé et le
 * hook `HasExercice::creating` y pose chaque nouvelle tâche, nomenclature ou mesure nouvelle.
 *
 * Le choix est donc en session, par navigateur et par agent : aucun statut changé, aucune colonne
 * ajoutée, aucune donnée déplacée. « Revenir » rend l'exercice lancé.
 */
class ExerciceTravailController extends Controller
{
    public function choisir(Request $request, Exercice $exercice)
    {
        $avant = Exercice::idExerciceDeTravail();
        if ($avant === $exercice->id) {
            return redirect()->back();
        }

        Exercice::choisirExerciceDeTravail($exercice->id);

        ActivityLog::logAction($exercice, 'exercice_travail', [
            'exercice'   => $exercice->annee,
            'statut'     => $exercice->statut,
            'id_avant'   => $avant,
            'nom_avant'  => $avant ? optional(Exercice::find($avant))->annee : 'exercice lancé',
            'agent'      => $request->user()?->name,
        ]);

        $message = "Exercice de travail : {$exercice->annee} — {$exercice->getBadgeStatut()}.";
        if ($exercice->estLectureSeule()) {
            $message .= ' ' . $exercice->motifVerrou() . ' La saisie y reste refusée.';
        } else {
            $message .= ' Les écrans et les nouvelles saisies portent cette année.';
        }

        return redirect()->back()->with('success', $message);
    }

    public function revenir(Request $request)
    {
        $avant = Exercice::idExerciceDeTravail();
        $lance = Exercice::getActif();

        if (!$avant || $avant === $lance?->id) {
            return redirect()->back();
        }

        Exercice::choisirExerciceDeTravail(null);

        if ($exercice = Exercice::find($avant)) {
            ActivityLog::logAction($exercice, 'exercice_travail', [
                'exercice'  => $exercice->annee,
                'retour'    => 'exercice lancé',
                'nouvel_id' => $lance?->id,
                'agent'     => $request->user()?->name,
            ]);
        }

        return redirect()->back()->with('success', $lance
            ? "Retour à l'exercice lancé : {$lance->annee}."
            : 'Retour au mode automatique — aucun exercice lancé en base.');
    }
}
