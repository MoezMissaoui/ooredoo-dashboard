<?php

/*
|--------------------------------------------------------------------------
| Valeurs de contrôle du cahier des charges (section 8)
|--------------------------------------------------------------------------
|
| Relevées le 24 décembre 2026 à 13 h 17 (heure de Tunis) sur le réplica.
| Uniquement des chiffres agrégés de la boutique 16 : aucune donnée personnelle.
|
| 'lignes'   : lignes au format partagé (une par jour et par offre), prêtes pour op_kpi_jour
|              (ajouter 'calcule_le'). 10 jours « Toutes » du 14 au 23 décembre 2026,
|              puis le détail par offre du 23 décembre.
| 'attendus' : résultats que les calculs doivent retrouver.
|
| Les abonnés hors essai par offre du 23 décembre (Daily 1 099, Weekly 6, Monthly 756) ne
| figurent pas dans le cahier des charges : ils ont été mesurés sur le réplica (somme = 1 861).
|
*/

$ligne = static function (
    string $jour,
    string $offre,
    int $nouveaux,
    int $desabonnes,
    int $actifs,
    int $horsEssai,
    int $facturations,
    float $revenu
): array {
    return [
        'jour' => $jour,
        'offre' => $offre,
        'nouveaux' => $nouveaux,
        'desabonnes' => $desabonnes,
        'actifs' => $actifs,
        'actifs_hors_essai' => $horsEssai,
        'facturations' => $facturations,
        'prelevements_echoues' => null, // avant le 24/12/2026 : non disponible
        'revenu_tnd' => $revenu,
    ];
};

return [

    'lignes' => [
        // Toutes offres confondues
        $ligne('2026-12-14', 'Toutes', 615, 265, 3195, 1796, 981, 372.6),
        $ligne('2026-12-15', 'Toutes', 602, 166, 3282, 1824, 1020, 376.2),
        $ligne('2026-12-16', 'Toutes', 707, 143, 3488, 1864, 1046, 408.3),
        $ligne('2026-12-17', 'Toutes', 631, 234, 3531, 1890, 1081, 414.8),
        $ligne('2026-12-18', 'Toutes', 692, 175, 3672, 1948, 1146, 430.2),
        $ligne('2026-12-19', 'Toutes', 611, 148, 3652, 2029, 1220, 445.0),
        $ligne('2026-12-20', 'Toutes', 639, 153, 3660, 2044, 1241, 449.3),
        $ligne('2026-12-21', 'Toutes', 851, 200, 3880, 2133, 1339, 512.4),
        $ligne('2026-12-22', 'Toutes', 1586, 268, 4849, 2303, 1417, 495.3),
        $ligne('2026-12-23', 'Toutes', 2657, 181, 6481, 1861, 1079, 383.8),
        // Détail par offre du 23 décembre
        $ligne('2026-12-23', 'Daily', 2649, 163, 5691, 1099, 1056, 316.8),
        $ligne('2026-12-23', 'Weekly', 12, 5, 18, 6, 1, 1.0),
        $ligne('2026-12-23', 'Monthly', 15, 13, 772, 756, 22, 66.0),
    ],

    'attendus' => [

        // Taux de facturation du jour (%), toutes offres
        'taux' => [
            '2026-12-14' => 30.7, '2026-12-15' => 31.1, '2026-12-16' => 30.0, '2026-12-17' => 30.6,
            '2026-12-18' => 31.2, '2026-12-19' => 33.4, '2026-12-20' => 33.9, '2026-12-21' => 34.5,
            '2026-12-22' => 29.2, '2026-12-23' => 16.6,
        ],

        // Taux de facturation hors essais gratuits (%), toutes offres
        'taux_hors_essais' => [
            '2026-12-14' => 54.6, '2026-12-15' => 55.9, '2026-12-16' => 56.1, '2026-12-17' => 57.2,
            '2026-12-18' => 58.8, '2026-12-19' => 60.1, '2026-12-20' => 60.7, '2026-12-21' => 62.8,
            '2026-12-22' => 61.5, '2026-12-23' => 58.0,
        ],

        // Abonnés en essai gratuit (cahier des charges §2, « piège à éviter »)
        'en_essai' => ['2026-12-22' => 2546, '2026-12-23' => 4620],

        // Prélèvements avant 10 h 30 ; null = non disponible (TIMWE n'enregistrait pas les échecs)
        'matin' => [
            ['jour' => '2026-12-23', 'reussis' => 1075, 'echoues' => null, 'montant_tnd' => 379.2, 'taux_reussite' => null],
            ['jour' => '2026-12-24', 'reussis' => 1193, 'echoues' => 10604, 'montant_tnd' => 422.7, 'taux_reussite' => 10.1],
        ],

        // Conversion après essai, inscrits du 7 au 15 décembre
        'conversion' => [
            'debut' => '2026-12-07', 'fin' => '2026-12-15',
            'inscrits' => 6239, 'factures_7j' => 1795, 'taux' => 28.8,
        ],

        // Top 3 des marchands du 1er au 23 décembre
        'marchands' => [
            ['marchand' => 'Baguette & Baguette', 'remises' => 24],
            ['marchand' => 'Waffle Snap', 'remises' => 9],
            ['marchand' => 'Zen', 'remises' => 8],
        ],

        // Contrôles de la migration : A à E le 23 décembre, F le 24 décembre à 13 h 17
        'migration' => ['A' => 1, 'B' => 0, 'C' => 0, 'D' => 6, 'E' => 17, 'F' => 0],

        // Critère d'acceptation 4 : le 23 comparé au 22 donne exactement ces 2 alertes
        'alertes_23_vs_22' => ['facturations', 'taux_facturation'],
    ],
];
