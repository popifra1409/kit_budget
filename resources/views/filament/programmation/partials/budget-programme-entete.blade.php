{{-- resources/views/filament/programmation/partials/budget-programme-entete.blade.php --}}
{{-- L'en-tête du classeur soumis : neuf colonnes de description, puis N (AE · CP) et N+1 → N+3 (AE · CP · LR/MN). --}}
{{-- Attend : $annee, $years (N+1 → N+3), $sens (ae · cp · mn) --}}
<thead>
    <tr style="background:#1e3a5f; color:white;">
        <th rowspan="2" style="padding:.5rem .6rem; text-align:left; min-width:170px;">Actions</th>
        <th rowspan="2" style="padding:.5rem .6rem; text-align:left; min-width:170px;">Activités</th>
        <th rowspan="2" style="padding:.5rem .6rem; text-align:left; min-width:280px;">Tâches</th>
        <th rowspan="2" style="padding:.5rem .6rem; text-align:left; min-width:130px;">Services bénéficiaires</th>
        <th rowspan="2" style="padding:.5rem .6rem; text-align:left; min-width:90px;">Code budgétaire</th>
        <th rowspan="2" style="padding:.5rem .6rem; text-align:left; min-width:150px;">Nature économique</th>
        <th rowspan="2" style="padding:.5rem .6rem; text-align:right; min-width:110px;">Coût total</th>
        <th rowspan="2" style="padding:.5rem .6rem; text-align:center; min-width:70px;">Nature (I ou F)</th>
        <th rowspan="2" style="padding:.5rem .6rem; text-align:left; min-width:150px;">Maturité (VISA / NON VISA)</th>
        <th colspan="2" style="padding:.5rem .6rem; text-align:center; background:#1e3a8a; border-left:2px solid #93c5fd;">{{ $annee }}</th>
        @foreach ($years as $y)
            <th colspan="3" style="padding:.5rem .6rem; text-align:center; background:#1d4ed8; border-left:2px solid #93c5fd;">{{ $y }}</th>
        @endforeach
    </tr>
    <tr style="background:#1e3a5f; color:#bfdbfe; font-size:.7rem;">
        <th style="padding:.3rem .5rem; text-align:right; border-left:1px solid #3b82f6;">AE</th>
        <th style="padding:.3rem .5rem; text-align:right;">CP</th>
        @foreach ($years as $y)
            @foreach ($sens as $cle => $libelle)
                <th style="padding:.3rem .5rem; text-align:right; {{ $cle === 'ae' ? 'border-left:1px solid #3b82f6;' : '' }}">{{ $libelle }}</th>
            @endforeach
        @endforeach
    </tr>
</thead>
