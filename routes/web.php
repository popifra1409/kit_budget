<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CadreLogiqueController;
use App\Http\Controllers\MemoireDepenseController;
use App\Http\Controllers\PdfTestController;
use App\Http\Controllers\PdfDownloadController;
use App\Http\Controllers\WelcomeController;
use App\Http\Controllers\CompteDesactiveController;
use App\Http\Controllers\SecureLogoutController;
use App\Services\BonCommandePdfService;
use App\Services\DecisionAdministrativePdfService;
use App\Models\BonCommande;
use App\Models\DecisionAdministrative;
use App\Models\ParametresStructure;
use App\Http\Controllers\FicheControleEngagementsController;
use App\Http\Controllers\Planification\RapportController;
use App\Http\Controllers\Programmation\RapportPpaController;
use \App\Http\Controllers\Programmation\TableauBordPspController;
use \App\Http\Controllers\Programmation\RapportCbmtCdmtController;
use App\Http\Controllers\SuiviEvaluation\RapportSuiviEvaluationController;
use App\Http\Controllers\Planification\ArborescenceLibellesController;

Route::get('/', fn() => redirect('/portal'))->name('welcome');

Route::get('/compte-desactive', [CompteDesactiveController::class, 'index'])
    ->name('compte.desactive');

Route::post('/secure-logout', [SecureLogoutController::class, 'logout'])
    ->name('secure.logout')
    ->middleware('auth');

Route::middleware(['web', 'auth'])->group(function () {

    Route::get('/set-locale/{locale}', [
        \App\Http\Controllers\LocaleController::class,
        'setLocale'
    ])->name('locale.set')
        ->where('locale', 'fr|en');

    // #159 — exercice de travail (session de l'agent, aucun statut d'exercice changé)
    Route::get('/exercice-travail/{exercice}', [\App\Http\Controllers\ExerciceTravailController::class, 'choisir'])
        ->name('exercice-travail.choisir');

    Route::get('/exercice-travail', [\App\Http\Controllers\ExerciceTravailController::class, 'revenir'])
        ->name('exercice-travail.revenir');

    // ── Cadre Logique ─────────────────────────────────────────
    Route::get('/cadre-logique/telecharger', [CadreLogiqueController::class, 'telecharger'])
        ->name('cadre-logique.telecharger');

    // ── Mémoires de Dépenses ──────────────────────────────────
    Route::prefix('memoire-depense')
        ->middleware(['module.access:budget'])
        ->group(function () {
            Route::get('/{memoire}/pdf', [MemoireDepenseController::class, 'genererPdf'])
                ->name('memoire-depense.pdf');
            Route::get('/{memoire}/preview', [MemoireDepenseController::class, 'afficherPdf'])
                ->name('memoire-depense.preview');
        });

    // ── PDF Générique ─────────────────────────────────────────
    Route::prefix('pdf')->group(function () {
        Route::get('/telecharger/{etat}/{id}', [PdfDownloadController::class, 'telecharger'])
            ->name('pdf.telecharger');
        Route::get('/afficher/{etat}/{id}', [PdfDownloadController::class, 'afficher'])
            ->name('pdf.afficher');
    });

    // ── Bons de Commande PDF ──────────────────────────────────
    Route::get('/bons-commande/{id}/pdf/preview-simple', function (int $id) {
        $bonCommande = BonCommande::withoutGlobalScope('exercice')
            ->with(['fournisseur', 'serviceDemandeur', 'lignes.nomenclature', 'engagement'])
            ->findOrFail($id);
        return BonCommandePdfService::apercu($bonCommande, 'simple');
    })->name('bons-commande.pdf.preview.simple');

    Route::get('/bons-commande/{id}/pdf/download-simple', function (int $id) {
        $bonCommande = BonCommande::withoutGlobalScope('exercice')
            ->with(['fournisseur', 'serviceDemandeur', 'lignes.nomenclature', 'engagement'])
            ->findOrFail($id);
        return BonCommandePdfService::telecharger($bonCommande, 'simple');
    })->name('bons-commande.pdf.download.simple');

    Route::get('/bons-commande/{id}/pdf/preview-complet', function (int $id) {
        $bonCommande = BonCommande::withoutGlobalScope('exercice')
            ->with(['fournisseur', 'serviceDemandeur', 'lignes.nomenclature', 'engagement'])
            ->findOrFail($id);
        return BonCommandePdfService::apercu($bonCommande, 'complet');
    })->name('bons-commande.pdf.preview.complet');

    Route::get('/bons-commande/{id}/pdf/download-complet', function (int $id) {
        $bonCommande = BonCommande::withoutGlobalScope('exercice')
            ->with(['fournisseur', 'serviceDemandeur', 'lignes.nomenclature', 'engagement'])
            ->findOrFail($id);
        return BonCommandePdfService::telecharger($bonCommande, 'complet');
    })->name('bons-commande.pdf.download.complet');

    Route::get('/bons-commande/{id}/pdf/preview-simple-preimprime', function (int $id) {
        $bonCommande = BonCommande::withoutGlobalScope('exercice')
            ->with(['fournisseur', 'serviceDemandeur', 'lignes.nomenclature', 'engagement'])
            ->findOrFail($id);
        return BonCommandePdfService::apercu($bonCommande, 'simple_preimprime');
    })->name('bons-commande.pdf.preview.simple-preimprime');

    Route::get('/bons-commande/{id}/pdf/download/simple-preimprime', function (int $id) {
        $bonCommande = BonCommande::withoutGlobalScope('exercice')
            ->with(['fournisseur', 'serviceDemandeur', 'lignes.nomenclature', 'engagement'])
            ->findOrFail($id);
        return BonCommandePdfService::telecharger($bonCommande, 'simple_preimprime');
    })->name('bons-commande.pdf.download.simple-preimprime');

    // ── Décisions Administratives PDF ────────────────────────
    Route::get('/decisions-administratives/{id}/pdf/preview', function (int $id) {
        $decision = DecisionAdministrative::withoutGlobalScope('exercice')
            ->with(['personnel', 'fournisseur', 'typeDecision', 'exercice', 'budget', 'engagement'])
            ->findOrFail($id);
        return DecisionAdministrativePdfService::apercu($decision);
    })->name('decisions-administratives.pdf.preview');

    Route::get('/decisions-administratives/{id}/pdf/download', function (int $id) {
        $decision = DecisionAdministrative::withoutGlobalScope('exercice')
            ->with(['personnel', 'fournisseur', 'typeDecision', 'exercice', 'budget', 'engagement'])
            ->findOrFail($id);
        return DecisionAdministrativePdfService::telecharger($decision);
    })->name('decisions-administratives.pdf.download');

    // ── Expressions de Besoins PDF ────────────────────────────
    Route::get('/expressions-besoins/{id}/pdf/preview', function (int $id) {
        $expressionBesoin = \App\Models\ExpressionBesoin::with([
            'serviceDemandeur',
            'responsableService',
            'comptableMatieres',
            'ordonnateur',
            'lignes.article.uniteMesure',
            'lignes.conditionnement',
        ])->findOrFail($id);
        return \App\Services\ExpressionBesoinPdfService::apercu($expressionBesoin);
    })->name('expressions-besoins.pdf.preview');

    Route::get('/expressions-besoins/{id}/pdf/download', function (int $id) {
        $expressionBesoin = \App\Models\ExpressionBesoin::with([
            'serviceDemandeur',
            'responsableService',
            'comptableMatieres',
            'ordonnateur',
            'lignes.article.uniteMesure',
            'lignes.conditionnement',
        ])->findOrFail($id);
        return \App\Services\ExpressionBesoinPdfService::telecharger($expressionBesoin);
    })->name('expressions-besoins.pdf.download');

    // ── Fiche Contrôle Engagements ────────────────────────────
    Route::get('/fiche-controle-engagements/{id}/preview', [FicheControleEngagementsController::class, 'preview'])
        ->name('fiche-controle-engagements.preview');

    Route::get('/fiche-controle-engagements/{id}/pdf', [FicheControleEngagementsController::class, 'telechargerPdf'])
        ->name('fiche-controle-engagements.pdf');

    // ── Bons de Commande Régie ────────────────────────────────
    Route::get('/bcr/{bcr}/apercu', [App\Http\Controllers\BonCommandeRegiePdfController::class, 'apercu'])
        ->name('bcr.pdf.apercu')
        ->middleware(['auth']);

    Route::get('/bcr/{bcr}/telecharger', [App\Http\Controllers\BonCommandeRegiePdfController::class, 'telecharger'])
        ->name('bcr.pdf.telecharger')
        ->middleware(['auth']);

    // ── Décaissements Régie d'Avance ──────────────────────────
    Route::middleware(['auth'])->group(function () {
        Route::get(
            '/regie/{regie}/decaissement/{decaissement}/mandat/apercu',
            [App\Http\Controllers\MandatDecaissementPdfController::class, 'apercu']
        )->name('mandat.decaissement.apercu');

        Route::get(
            '/regie/{regie}/decaissement/{decaissement}/mandat/telecharger',
            [App\Http\Controllers\MandatDecaissementPdfController::class, 'telecharger']
        )->name('mandat.decaissement.telecharger');
    });

    // ── Prévisions de Recettes — Export Excel & PDF ───────────
    // ✅ Dans le groupe middleware web+auth pour sécuriser les téléchargements
    // Ces routes sont appelées via ->url() depuis PrevisionRecetteResource
    // (évite le problème de streaming dans Livewire/Filament actions)
    Route::get(
        '/prevision-recette/{id}/export/excel',
        [App\Http\Controllers\PrevisionRecetteExportController::class, 'excel']
    )->name('prevision-recette.export.excel');

    Route::get(
        '/prevision-recette/{id}/export/pdf',
        [App\Http\Controllers\PrevisionRecetteExportController::class, 'pdf']
    )->name('prevision-recette.export.pdf');

    // Budget Programme Triennal — exports
    Route::prefix('budget-programme')->name('budget-programme.')->middleware(['auth'])->group(function () {
        Route::get('/export/excel', [\App\Http\Controllers\BudgetProgrammeExportController::class, 'exportExcel'])
            ->name('export.excel');
        Route::get('/export/pdf', [\App\Http\Controllers\BudgetProgrammeExportController::class, 'exportPdf'])
            ->name('export.pdf');
        Route::get('/preview', [\App\Http\Controllers\BudgetProgrammeExportController::class, 'preview'])
            ->name('preview');
    });

    // ── Rapports Planification Stratégique (Tableaux 14 & 15 — guide MINEPAT) ──
    Route::prefix('planification/rapports')
        ->name('planification.rapports.')
        ->middleware(['module.access:planification'])
        ->group(function () {
            Route::get('/identification-sous-programmes/{psp}/pdf', [RapportController::class, 'identificationSousProgrammesPdf'])
                ->name('identification-sous-programmes.pdf');
            Route::get('/identification-sous-programmes/{psp}/excel', [RapportController::class, 'identificationSousProgrammesExcel'])
                ->name('identification-sous-programmes.excel');

            Route::get('/activites-sous-programme/{sousProgramme}/pdf', [RapportController::class, 'activitesSousProgrammePdf'])
                ->name('activites-sous-programme.pdf');
            Route::get('/activites-sous-programme/{sousProgramme}/excel', [RapportController::class, 'activitesSousProgrammeExcel'])
                ->name('activites-sous-programme.excel');

            // Cadre logique de la programmation triennale (CDMT)
            Route::get('/cadre-logique/{psp}/{exercice}/pdf', [RapportController::class, 'cadreLogiquePdf'])
                ->name('cadre-logique.pdf');
            Route::get('/cadre-logique/{psp}/{exercice}/excel', [RapportController::class, 'cadreLogiqueExcel'])
                ->name('cadre-logique.excel');

            // Cadre logique — modèle étendu : nomenclature, AE/CP et tâches d'un sous-programme
            Route::get('/cadre-logique-etendu/{sousProgramme}/{exercice}/pdf', [RapportController::class, 'cadreLogiqueEtenduPdf'])
                ->name('cadre-logique-etendu.pdf');
            Route::get('/cadre-logique-etendu/{sousProgramme}/{exercice}/excel', [RapportController::class, 'cadreLogiqueEtenduExcel'])
                ->name('cadre-logique-etendu.excel');

            // Cadre logique de l'exercice : tous les sous-programmes dans un seul état
            Route::get('/cadre-logique-exercice/{exercice}/pdf', [RapportController::class, 'cadreLogiqueExercicePdf'])
                ->name('cadre-logique-exercice.pdf');
            Route::get('/cadre-logique-exercice/{exercice}/excel', [RapportController::class, 'cadreLogiqueExerciceExcel'])
                ->name('cadre-logique-exercice.excel');

            // États isolés des actions : un état (une page, un onglet) par action du sous-programme
            Route::get('/etats-actions/{sousProgramme}/{exercice}/pdf', [RapportController::class, 'etatsActionsPdf'])
                ->name('etats-actions.pdf');
            Route::get('/etats-actions/{sousProgramme}/{exercice}/excel', [RapportController::class, 'etatsActionsExcel'])
                ->name('etats-actions.excel');
        });

    // ── Rapport PPA ──
    Route::prefix('programmation/rapports')
        ->name('programmation.rapports.')
        ->middleware(['module.access:programmation'])
        ->group(function () {
            Route::get('/ppa/{ppa}/pdf', [RapportPpaController::class, 'pdf'])
                ->name('ppa.pdf');
            Route::get('/ppa/{ppa}/excel', [RapportPpaController::class, 'excel'])
                ->name('ppa.excel');
            Route::get('/tableau-bord-psp/{psp}/pdf', [TableauBordPspController::class, 'pdf'])
                ->name('tableau-bord-psp.pdf');
            Route::get('/tableau-bord-psp/{psp}/excel', [TableauBordPspController::class, 'excel'])
                ->name('tableau-bord-psp.excel');
            Route::get('/cbmt-cdmt/{cdmt}/pdf', [RapportCbmtCdmtController::class, 'pdf'])
                ->name('cbmt-cdmt.pdf');
            Route::get('/cbmt-cdmt/{cdmt}/excel', [RapportCbmtCdmtController::class, 'excel'])
                ->name('cbmt-cdmt.excel');
            Route::get('/cbmt/{cbmt}/pdf', [\App\Http\Controllers\Programmation\RapportCbmtController::class, 'pdf'])
                ->name('cbmt.pdf');
            Route::get('/cbmt/{cbmt}/excel', [\App\Http\Controllers\Programmation\RapportCbmtController::class, 'excel'])
                ->name('cbmt.excel');
        });


    // ── Rapports Suivi et Évaluation (Annexes 9 & 10) ──
    Route::prefix('suivi-evaluation/rapports')
        ->name('suivi-evaluation.rapports.')
        ->middleware(['module.access:suivi_evaluation'])
        ->group(function () {
            Route::get('/activite/{rapport}/pdf',   [RapportSuiviEvaluationController::class, 'activitePdf'])->name('activite.pdf');
            Route::get('/activite/{rapport}/excel', [RapportSuiviEvaluationController::class, 'activiteExcel'])->name('activite.excel');
            Route::get('/rap/{rap}/pdf',            [RapportSuiviEvaluationController::class, 'rapPdf'])->name('rap.pdf');
            Route::get('/rap/{rap}/excel',          [RapportSuiviEvaluationController::class, 'rapExcel'])->name('rap.excel');
            Route::get('/matrice/pdf',   [RapportSuiviEvaluationController::class, 'matricePdf'])->name('matrice.pdf');
            Route::get('/matrice/excel', [RapportSuiviEvaluationController::class, 'matriceExcel'])->name('matrice.excel');
        });

    // ── Tableau de revue des libellés (Planification) ──
    Route::prefix('planification/libelles')
        ->name('planification.libelles.')
        ->middleware(['module.access:planification'])
        ->group(function () {
            Route::get('/pdf',   [ArborescenceLibellesController::class, 'pdf'])->name('pdf');
            Route::get('/excel', [ArborescenceLibellesController::class, 'excel'])->name('excel');
        });
});

/*
|--------------------------------------------------------------------------
| Routes de test (désactivées en production)
|--------------------------------------------------------------------------
*/
if (config('app.env') !== 'production') {
    Route::prefix('test-pdf')->group(function () {
        Route::get('/certificat', [PdfTestController::class, 'certificat']);
        Route::get('/bon-commande', [PdfTestController::class, 'bonCommande']);
    });
}

Route::redirect('/', '/portal');

// ── Exports de la clôture d'exercice (dossier PDF et classeur Excel) ──
Route::middleware(['web', 'auth'])->prefix('budget/cloture')->name('budget.cloture.')->group(function () {
    Route::get('/{cloture}/pdf', [\App\Http\Controllers\Budget\ClotureExerciceExportController::class, 'pdf'])->name('pdf');
    Route::get('/{cloture}/excel', [\App\Http\Controllers\Budget\ClotureExerciceExportController::class, 'excel'])->name('excel');
});
