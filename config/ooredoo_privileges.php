<?php

/*
|--------------------------------------------------------------------------
| Dashboard Ooredoo Privilèges (boutique 16)
|--------------------------------------------------------------------------
|
| Paramètres du dashboard décrit dans docs/ooredoo-privileges/cahier-des-charges.md.
| Toutes les dates et heures sont exprimées en heure de Tunis, comme les
| données source (base clubprivileges).
|
*/

return [

    // Boutique Ooredoo Privilèges : client_store = 16.
    'boutique_id' => 16,

    // Fuseau des données source. Ne jamais se reposer sur le fuseau de l'application (UTC).
    'fuseau' => 'Africa/Tunis',

    // Connexion Laravel qui porte les tables source (transactions_history, client_abonnement...).
    // null = connexion par défaut. Exemple : OP_SOURCE_DB_CONNECTION=clubprivileges_source.
    // En production, la source recommandée est le réplica en lecture seule (voir docs/ooredoo-privileges/README.md, 6.1).
    'connexion_source' => env('OP_SOURCE_DB_CONNECTION'),

    // Fraîcheur de la source : au-delà de ce nombre de minutes sans nouvelle ligne dans
    // transactions_history, les blocs calculés en direct affichent « source en retard ».
    // Sur le réplica, aucun quart d'heure sans ligne n'a été observé (10 au 24 décembre 2026).
    'source' => ['retard_minutes' => (int) env('OP_SOURCE_RETARD_MINUTES', 20)],

    // Bascule de la facturation TIMWE -> Playholding (heure de Tunis).
    'migration_le' => '2026-12-23 16:00:00',

    // Les prélèvements échoués ne sont pas enregistrés avant cette date : NULL / « non disponible ».
    'echecs_disponibles_depuis' => '2026-12-24',

    // Début de l'historique chargé dans les tables de résultats.
    'historique_depuis' => '2026-01-01',

    // Offres : tarif_id, productId TIMWE (dans result), prix TTC, date de lancement (null = depuis toujours).
    'offres' => [
        'Daily' => ['tarif_id' => 120, 'product_ids' => ['32878'], 'prix_ttc' => 0.300, 'depuis' => '2026-07-30'],
        'Weekly' => ['tarif_id' => 119, 'product_ids' => ['32879'], 'prix_ttc' => 1.000, 'depuis' => '2026-07-30'],
        'Monthly' => ['tarif_id' => 55, 'product_ids' => ['27026', '31251'], 'prix_ttc' => 3.000, 'depuis' => null],
    ],

    // Un accès d'environ 72 heures est un essai gratuit.
    'essai_heures' => [71, 73],

    // Marge (jours) pour retrouver les abonnements Monthly encore ouverts au début de la période.
    'marge_actifs_jours' => 47,

    // Conversion après essai : facturé au moins une fois en 7 jours, affichable après 8 jours.
    'conversion' => ['fenetre_jours' => 7, 'maturite_jours' => 8],

    // Seuils d'alerte par défaut ; modifiables sans toucher au code via la table op_parametres (voir OpParametres).
    'seuils' => [
        'facturations' => ['sens' => 'baisse', 'seuil' => 0, 'unite' => 'pct', 'niveau' => 'alerte'],
        'taux_facturation' => ['sens' => 'baisse', 'seuil' => 0, 'unite' => 'points', 'niveau' => 'alerte'],
        'actifs' => ['sens' => 'baisse', 'seuil' => 0, 'unite' => 'pct', 'niveau' => 'alerte'],
        'nouveaux' => ['sens' => 'baisse', 'seuil' => 20, 'unite' => 'pct', 'niveau' => 'surveiller'],
        'desabonnes' => ['sens' => 'hausse', 'seuil' => 30, 'unite' => 'pct', 'niveau' => 'surveiller'],
    ],

    // Repères de communication déjà connus (bloc 10) ; la table op_communications fait foi ensuite.
    'communications' => [
        ['date' => '2026-12-18', 'heure' => '15:00', 'libelle' => 'Vidéo 1'],
        ['date' => '2026-12-21', 'heure' => '18:00', 'libelle' => 'Vidéo 2'],
    ],

    // Enregistrement nocturne : heure (Tunis), jours de rattrapage, taille des lots (jours).
    'snapshot' => ['heure' => env('OP_SNAPSHOT_HEURE', '00:30'), 'rattrapage_jours' => 10, 'pas_jours' => 7],

    // Durées de cache (secondes) des blocs calculés en direct.
    'cache_ttl' => ['direct' => 120, 'usage' => 600, 'migration' => 300],

    // Contrôles de la migration (bloc 15) : délai maximal d'une requête, en secondes (0 = sans limite).
    // Au-delà, le contrôle est « indisponible » au lieu de bloquer la page.
    'controles' => ['delai_secondes' => (int) env('OP_CONTROLES_DELAI', 12)],

    // Blocs calculés en direct (12 à 15) : nombre maximal d'appels par minute et par compte.
    // Chaque appel sur une période nouvelle lance des requêtes sur la base source.
    'limite_direct_par_minute' => (int) env('OP_LIMITE_DIRECT', 60),

    // Opérateurs dont les comptes peuvent accéder au dashboard.
    'operateurs_autorises' => '/timwe|ooredoo|playholding/i',

];
