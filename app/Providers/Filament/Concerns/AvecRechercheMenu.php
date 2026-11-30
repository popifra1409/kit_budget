<?php
// app/Providers/Filament/Concerns/AvecRechercheMenu.php

namespace App\Providers\Filament\Concerns;

use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Support\HtmlString;

/**
 * Champ de recherche des éléments du menu latéral, injecté au-dessus des groupes
 * de navigation (même emplacement que AvecRetourPortail).
 *
 * L'index est lu dans filament()->getNavigation() : il ne contient donc que ce
 * que l'utilisateur a le droit de voir, visible() et canAccess() étant déjà
 * appliqués par Filament. La recherche elle-même est entièrement côté client,
 * sans aller-retour serveur.
 *
 * Rien dans le DOM de Filament n'est modifié : les résultats s'affichent dans la
 * liste du champ, jamais en masquant les liens existants. Un filtre qui échouerait
 * ne peut donc pas couper la navigation.
 *
 * Utilisation dans un PanelProvider, via HasCommonPanelBootstrap::navbarUniforme() :
 *     ->renderHook(PanelsRenderHook::SIDEBAR_NAV_START, fn () => $this->renderRechercheMenu())
 */
trait AvecRechercheMenu
{
    protected function renderRechercheMenu(): HtmlString
    {
        $index = $this->indexElementsMenu();

        // Aucun élément visible pour cet agent : proposer une recherche qui ne
        // peut rien trouver serait une impasse.
        if ($index === []) {
            return new HtmlString('');
        }

        return new HtmlString(
            view('filament.components.recherche-menu', [
                'index' => $index,
            ])->render()
        );
    }

    /**
     * @return list<array{libelle: string, groupe: string, url: string}>
     */
    protected function indexElementsMenu(): array
    {
        $index = [];

        foreach (filament()->getNavigation() as $group) {
            if (! $group instanceof NavigationGroup) {
                continue;
            }

            $groupe = trim((string) $group->getLabel());

            foreach ($group->getItems() as $item) {
                $this->indexElementMenu($index, $groupe, $item);
            }
        }

        return $index;
    }

    /**
     * @param  list<array{libelle: string, groupe: string, url: string}>  $index
     */
    private function indexElementMenu(array &$index, string $groupe, NavigationItem $item): void
    {
        $libelle = trim((string) $item->getLabel());
        $url     = $item->getUrl();

        if ($libelle !== '' && filled($url)) {
            $index[] = [
                'libelle' => $libelle,
                'groupe'  => $groupe,
                'url'     => $url,
            ];
        }

        foreach ($item->getChildItems() as $enfant) {
            $this->indexElementMenu($index, $groupe, $enfant);
        }
    }
}
