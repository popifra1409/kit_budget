{{-- resources/views/filament/components/recherche-menu.blade.php --}}
{{-- Index : list<array{libelle:string, groupe:string, url:string}> (AvecRechercheMenu) --}}
{{-- CSS écrit à la main : les panels chargent le thème embarqué de Filament, pas le --}}
{{-- bundle Tailwind de l'application, donc aucune classe utilitaire n'est garantie. --}}
@php
    $uid = 'recherche-menu-' . (filament()->getCurrentPanel()?->getId() ?? 'panel');
@endphp

<style>
    .fi-menu-recherche {
        padding: 0 .5rem .5rem;
        margin-bottom: .5rem;
        border-bottom: 1px solid rgb(229 231 235);
    }

    .dark .fi-menu-recherche {
        border-bottom-color: rgb(255 255 255 / .1);
    }

    .fi-menu-recherche-champ {
        position: relative;
    }

    .fi-menu-recherche-champ > svg {
        position: absolute;
        inset-block: 0;
        inset-inline-start: .625rem;
        margin-block: auto;
        height: 1.125rem;
        width: 1.125rem;
        color: rgb(156 163 175);
        pointer-events: none;
    }

    .fi-menu-recherche input {
        -webkit-appearance: none;
        appearance: none;
        display: block;
        width: 100%;
        box-sizing: border-box;
        padding: .5rem .625rem .5rem 2.25rem;
        border-radius: .5rem;
        border: 1px solid rgb(229 231 235);
        background: rgb(243 244 246);
        color: rgb(55 65 81);
        font-size: .875rem;
        line-height: 1.25rem;
        outline: none;
        transition: background-color .15s, border-color .15s;
    }

    .fi-menu-recherche input::placeholder {
        color: rgb(156 163 175);
    }

    .fi-menu-recherche input:hover {
        background: rgb(229 231 235);
    }

    .fi-menu-recherche input:focus {
        background: rgb(255 255 255);
        border-color: var(--primary-600, rgb(59 130 246));
        box-shadow: 0 0 0 1px var(--primary-600, rgb(59 130 246));
    }

    .dark .fi-menu-recherche input {
        background: rgb(31 41 55);
        border-color: rgb(55 65 81);
        color: rgb(229 231 235);
    }

    .dark .fi-menu-recherche input:hover {
        background: rgb(55 65 81 / .7);
    }

    .dark .fi-menu-recherche input:focus {
        background: rgb(31 41 55);
    }

    .fi-menu-recherche-compteur,
    .fi-menu-recherche-vide {
        margin: .5rem 0 0;
        font-size: .75rem;
        color: rgb(107 114 128);
    }

    .fi-menu-recherche-resultats {
        display: flex;
        flex-direction: column;
        row-gap: .125rem;
        margin-top: .375rem;
    }

    .fi-menu-recherche-resultat {
        display: flex;
        flex-direction: column;
        row-gap: .0625rem;
        padding: .375rem .5rem;
        border-radius: .5rem;
        border: 1px solid transparent;
        color: rgb(55 65 81);
        font-size: .875rem;
        text-decoration: none;
        outline: none;
    }

    .fi-menu-recherche-resultat:hover,
    .fi-menu-recherche-resultat:focus-visible {
        background: rgb(243 244 246);
        border-color: rgb(229 231 235);
    }

    .fi-menu-recherche-resultat.est-selectionne {
        background: rgb(243 244 246);
        box-shadow: 0 0 0 2px var(--primary-600, rgb(59 130 246));
    }

    .fi-menu-recherche-resultat-libelle {
        font-weight: 500;
    }

    .fi-menu-recherche-resultat-groupe {
        font-size: .75rem;
        color: rgb(107 114 128);
    }

    .fi-menu-recherche-resultat mark {
        background: rgb(253 230 138);
        color: inherit;
        border-radius: .125rem;
    }

    .dark .fi-menu-recherche-resultat {
        color: rgb(229 231 235);
    }

    .dark .fi-menu-recherche-resultat:hover,
    .dark .fi-menu-recherche-resultat:focus-visible,
    .dark .fi-menu-recherche-resultat.est-selectionne {
        background: rgb(255 255 255 / .06);
        border-color: rgb(255 255 255 / .1);
    }

    .dark .fi-menu-recherche-resultat mark {
        background: rgb(245 158 11 / .4);
    }
</style>

<div
    x-show="$store.sidebar.isOpen"
    x-transition:enter="delay-100 lg:transition"
    x-transition:enter-start="opacity-0"
    x-transition:enter-end="opacity-100"
    class="fi-menu-recherche"
>
    <div class="fi-menu-recherche-champ">
        <label for="{{ $uid }}" class="sr-only">
            Rechercher un élément du menu
        </label>

        <svg fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round"
                  d="m21 21-4.35-4.35M17 10.5a6.5 6.5 0 1 1-13 0 6.5 6.5 0 0 1 13 0Z" />
        </svg>

        <input
            id="{{ $uid }}"
            type="search"
            autocomplete="off"
            spellcheck="false"
            placeholder="Rechercher une rubrique…"
        />
    </div>

    <p data-compteur hidden></p>

    <div data-resultats class="fi-menu-recherche-resultats"></div>

    <p data-vide hidden>Aucun élément de menu ne correspond.</p>

    <script>
        (function () {
            const bloc = document.currentScript?.closest('.fi-menu-recherche')

            if (! bloc) {
                return
            }

            const champ       = bloc.querySelector('input')
            const resultats   = bloc.querySelector('[data-resultats]')
            const compteur    = bloc.querySelector('[data-compteur]')
            const aucunTrouve = bloc.querySelector('[data-vide]')
            const MAX = 12

            {{-- JSON_HEX_TAG échappe < et > : aucun libellé ne peut fermer le <script>. --}}
            const index = {!! json_encode($index, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP) !!}

            // NFD ne sépare pas « œ » et « æ » : traités à la main.
            const normaliser = (texte) => String(texte ?? '')
                .normalize('NFD')
                .replace(/[\u0300-\u036f]/g, '')
                .replace(/œ/g, 'oe')
                .replace(/æ/g, 'ae')
                .toLowerCase()
                .trim()

            const cles = index.map((element) => ({
                element,
                libelle: normaliser(element.libelle),
                tout: normaliser(`${element.libelle} ${element.groupe}`),
            }))

            let selection = -1

            function surligne(noeud, texte, depart, longueur) {
                if (depart < 0) {
                    noeud.textContent = texte

                    return
                }

                if (depart > 0) {
                    noeud.append(texte.slice(0, depart))
                }

                const marque = document.createElement('mark')
                marque.textContent = texte.slice(depart, depart + longueur)
                noeud.append(marque)

                if (depart + longueur < texte.length) {
                    noeud.append(texte.slice(depart + longueur))
                }
            }

            function ligne(trouve, requete) {
                const element = trouve.element
                const lien = document.createElement('a')

                lien.href = element.url
                lien.dataset.cible = 'resultat'

                if (element.groupe !== '') {
                    lien.title = element.groupe
                }

                const libelle = document.createElement('span')
                libelle.className = 'fi-menu-recherche-resultat-libelle'
                surligne(libelle, element.libelle, trouve.libelle.indexOf(requete), requete.length)
                lien.append(libelle)

                if (element.groupe !== '') {
                    const groupe = document.createElement('span')
                    groupe.className = 'fi-menu-recherche-resultat-groupe'
                    groupe.textContent = element.groupe
                    lien.append(groupe)
                }

                lien.className = 'fi-menu-recherche-resultat'

                return lien
            }

            function rendre() {
                const requete = normaliser(champ.value)

                resultats.textContent = ''
                selection = -1

                if (requete === '') {
                    compteur.hidden = true
                    aucunTrouve.hidden = true

                    return
                }

                const score = (cle) => cle.libelle.startsWith(requete)
                    ? 0
                    : (cle.libelle.includes(requete) ? 1 : 2)

                const trouves = cles
                    .filter((cle) => cle.tout.includes(requete))
                    .sort((a, b) => score(a) - score(b) || a.libelle.localeCompare(b.libelle))

                aucunTrouve.hidden = trouves.length > 0
                compteur.hidden = trouves.length === 0
                compteur.textContent = trouves.length > MAX
                    ? `${MAX} premiers éléments sur ${trouves.length}`
                    : `${trouves.length} élément${trouves.length > 1 ? 's' : ''} trouvé${trouves.length > 1 ? 's' : ''}`

                trouves.slice(0, MAX).forEach((trouve) => {
                    resultats.append(ligne(trouve, requete))
                })
            }

            function parcourir(pas) {
                const lignes = [...resultats.querySelectorAll('[data-cible]')]

                if (lignes.length === 0) {
                    return
                }

                selection = (selection + pas + lignes.length) % lignes.length

                lignes.forEach((element, n) => {
                    element.classList.toggle('est-selectionne', n === selection)

                    if (n === selection) {
                        element.focus()
                    }
                })
            }

            champ.addEventListener('input', rendre)

            champ.addEventListener('keydown', (evenement) => {
                if (evenement.key === 'ArrowDown') {
                    evenement.preventDefault()
                    parcourir(1)
                } else if (evenement.key === 'ArrowUp') {
                    evenement.preventDefault()
                    parcourir(-1)
                } else if (evenement.key === 'Enter') {
                    const lignes = resultats.querySelectorAll('[data-cible]')

                    if (lignes.length > 0) {
                        evenement.preventDefault()
                            ;(lignes[selection] || lignes[0]).click()
                    }
                } else if (evenement.key === 'Escape') {
                    champ.value = ''
                    rendre()
                }
            })
        })()
    </script>
</div>
