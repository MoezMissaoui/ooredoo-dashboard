<?php

namespace Database\Seeders;

use App\Models\OpParametre;
use App\Models\User;
use App\Models\UserOperator;
use App\Services\OoredooPrivileges\OpParametres;
use App\Services\OoredooPrivileges\OpPeriode;
use App\Services\OoredooPrivileges\OpSource;
use Carbon\CarbonImmutable;
use Database\Seeders\Support\OpSchemaDemo;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Jeu de démonstration du dashboard Ooredoo Privilèges, pour une base LOCALE de développement.
 *
 *   php artisan db:seed --class=OpDemoSeeder
 *
 * Crée, sans rien supprimer d'autre que ses propres lignes :
 *  - les tables manquantes (comptes, liste des opérateurs de la page /dashboard, source minimale,
 *    résultats op_*) ;
 *  - cinq comptes de démonstration (mot de passe « password ») ;
 *  - un historique synthétique et déterministe dans op_kpi_jour, op_nouveaux_heure et
 *    op_conversion_jour, du 1er janvier 2026 à hier, où les 14–23 décembre 2026 sont EXACTEMENT
 *    les valeurs de contrôle du cahier des charges (section 8) ;
 *  - quelques lignes source synthétiques (prélèvements du matin, remises, contrôles de la
 *    migration) pour que les blocs calculés en direct répondent.
 *
 * Garde-fous : refuse tout environnement autre que « local » ou « testing », toute source
 * externe (OP_SOURCE_DB_CONNECTION) et toute base qui contient déjà des données qui ne viennent
 * pas de lui. Aucune donnée réelle : clients, numéros et marchands (hors top 3 du cahier des
 * charges) sont fictifs.
 */
class OpDemoSeeder extends Seeder
{
    public const MOT_DE_PASSE = 'password';

    /** Marqueur des lignes de transactions_history créées ici. */
    public const REFERENCE = 'op-demo-';

    /** Clé du marqueur dans op_parametres : la base a été remplie par ce jeu de démonstration. */
    public const MARQUEUR = 'demo';

    /** Plages d'identifiants réservées au jeu de démonstration. */
    public const CLIENTS = [9000000, 9099999];

    private const MARCHANDS = [9100000, 9199999];

    private const PROMOTIONS = [9200000, 9299999];

    private const CATEGORIES = [9300000, 9399999];

    /** Opérateurs de démonstration (liste proposée au super admin par la page /dashboard). */
    private const OPERATEURS = [9400000, 9499999];

    private const TELEPHONE = '21600000000'; // numéro fictif

    /** Nouveaux abonnés du 7 au 13 décembre : avec les 14 et 15, 6 239 inscrits (section 8). */
    private const NOUVEAUX_FIXES = [
        '2026-12-07' => 742, '2026-12-08' => 731, '2026-12-09' => 705, '2026-12-10' => 698,
        '2026-12-11' => 724, '2026-12-12' => 716, '2026-12-13' => 706,
    ];

    /** Inscrits du 7 au 15 décembre facturés en 7 jours : 1 795 au total (section 8). */
    private const CONVERSION_FIXE = [
        '2026-12-07' => 214, '2026-12-08' => 210, '2026-12-09' => 203, '2026-12-10' => 201,
        '2026-12-11' => 208, '2026-12-12' => 206, '2026-12-13' => 203, '2026-12-14' => 177,
        '2026-12-15' => 173,
    ];

    /** Répartition d'une journée type entre les 24 heures. */
    private const PROFIL_HORAIRE = [
        1.0, 0.6, 0.4, 0.3, 0.3, 0.5, 1.0, 2.0, 3.0, 4.0, 5.0, 5.5,
        6.0, 5.5, 5.0, 5.0, 5.5, 6.0, 6.5, 7.0, 7.0, 6.0, 4.0, 2.0,
    ];

    private const COMPTES = [
        ['admin@demo.test', 'Admin', 'Démo', 'super_admin', 'club_privileges', null, null,
            'Super admin : tout voir, modifier les réglages'],
        ['admin-cp@demo.test', 'Admin CP', 'Démo', 'admin', 'club_privileges', null, null,
            'Admin Club Privilèges : tout voir, modifier les réglages'],
        ['ooredoo@demo.test', 'Équipe Ooredoo', 'Démo', 'collaborator', 'timwe_ooredoo', "S'abonner via Timwe", false,
            'Équipe Ooredoo : lecture seule'],
        ['ooredoo-sans-revenus@demo.test', 'Ooredoo sans revenus', 'Démo', 'collaborator', 'timwe_ooredoo',
            "S'abonner via Timwe", true, 'Équipe Ooredoo : lecture seule, revenus masqués'],
        ['autre@demo.test', 'Autre opérateur', 'Démo', 'collaborator', 'club_privileges', "S'abonner via Orange", null,
            'Autre opérateur : accès refusé (403)'],
    ];

    /** @var array<string, mixed> */
    private array $config = [];

    /** @var list<array<string, mixed>> lignes de transactions_history en attente d'insertion */
    private array $transactions = [];

    private int $sequence = 0;

    public function run(): void
    {
        $this->config = (array) config('ooredoo_privileges');

        $this->refuserSiDangereux();

        // Les créations de tables valident implicitement toute transaction : elles passent en premier.
        OpSchemaDemo::creerTablesApplication(true);
        OpSchemaDemo::creerTablesPage();
        OpSchemaDemo::creerTablesSource();
        OpSchemaDemo::creerTablesResultats(true);

        $this->refuserSiDonneesReelles();

        $bilan = DB::transaction(function (): array {
            $this->creerComptes();
            $this->creerOperateurs();
            $bilan = $this->semerHistorique();
            $bilan['source'] = $this->semerSource();
            $this->marquer();

            return $bilan;
        });

        $this->viderCaches();
        $this->afficher($bilan);
    }

    // ------------------------------------------------------------------
    // Garde-fous
    // ------------------------------------------------------------------

    private function refuserSiDangereux(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException(
                'OpDemoSeeder refusé : réservé aux environnements « local » et « testing » (APP_ENV='.app()->environment().').'
            );
        }

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('OpDemoSeeder refusé : la connexion par défaut doit être MySQL ou MariaDB.');
        }

        if (! empty($this->config['connexion_source'])) {
            throw new RuntimeException(
                'OpDemoSeeder refusé : OP_SOURCE_DB_CONNECTION est renseigné. Le jeu de démonstration '
                .'écrit ses lignes source sur la connexion par défaut ; videz cette variable.'
            );
        }
    }

    /**
     * Refuse d'écrire dans une base qui contient autre chose que des lignes de démonstration :
     * une copie locale de la production ne doit jamais recevoir de chiffres synthétiques.
     */
    private function refuserSiDonneesReelles(): void
    {
        $etrangeres = [
            'transactions_history' => fn () => DB::table('transactions_history')
                ->where(fn ($q) => $q->whereNull('reference')->orWhere('reference', 'not like', self::REFERENCE.'%'))->exists(),
            'client' => fn () => DB::table('client')->whereNotBetween('client_id', self::CLIENTS)->exists(),
            'client_abonnement' => fn () => DB::table('client_abonnement')
                ->where(fn ($q) => $q->whereNull('client_id')->orWhereNotBetween('client_id', self::CLIENTS))->exists(),
            'history' => fn () => DB::table('history')
                ->where(fn ($q) => $q->whereNull('client_id')->orWhereNotBetween('client_id', self::CLIENTS))->exists(),
            'partner' => fn () => DB::table('partner')->whereNotBetween('partner_id', self::MARCHANDS)->exists(),
            'promotion' => fn () => DB::table('promotion')->whereNotBetween('promotion_id', self::PROMOTIONS)->exists(),
            'partner_category' => fn () => DB::table('partner_category')
                ->whereNotBetween('partner_category_id', self::CATEGORIES)->exists(),
        ];

        foreach ($etrangeres as $table => $contientAutreChose) {
            if ($contientAutreChose()) {
                throw new RuntimeException(
                    "OpDemoSeeder refusé : la table « {$table} » contient des lignes qui ne viennent pas du jeu "
                    .'de démonstration. Utilisez une base locale vide.'
                );
            }
        }

        $dejaSemee = DB::table('op_parametres')->where('cle', self::MARQUEUR)->exists();
        foreach (['op_kpi_jour', 'op_nouveaux_heure', 'op_conversion_jour'] as $table) {
            if (! $dejaSemee && DB::table($table)->exists()) {
                throw new RuntimeException(
                    "OpDemoSeeder refusé : la table « {$table} » contient déjà des chiffres qui ne viennent pas "
                    .'du jeu de démonstration. Utilisez une base locale vide.'
                );
            }
        }
    }

    // ------------------------------------------------------------------
    // Comptes de démonstration
    // ------------------------------------------------------------------

    private function creerComptes(): void
    {
        $roles = [
            'super_admin' => 'Super Administrateur',
            'admin' => 'Administrateur',
            'collaborator' => 'Collaborateur',
        ];
        foreach ($roles as $nom => $libelle) {
            if (! DB::table('roles')->where('name', $nom)->exists()) {
                DB::table('roles')->insert([
                    'name' => $nom, 'display_name' => $libelle, 'is_active' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        $idRoles = DB::table('roles')->pluck('id', 'name');

        foreach (self::COMPTES as [$email, $prenom, $nom, $role, $plateforme, $operateur, $masquer]) {
            $compte = User::query()->firstOrNew(['email' => $email]);
            $compte->fill([
                'name' => trim($prenom.' '.$nom),
                'first_name' => $prenom,
                'last_name' => $nom,
                'password' => self::MOT_DE_PASSE, // haché par le modèle
                'role_id' => $idRoles[$role],
                'status' => 'active',
                'platform_type' => $plateforme,
                'is_otp_enabled' => false,
                'password_changed_at' => now(),
            ]);

            if ($masquer !== null) {
                $preferences = is_array($compte->preferences) ? $compte->preferences : [];
                $preferences['ooredoo_privileges']['masquer_revenus'] = $masquer;
                $compte->preferences = $preferences;
            }
            $compte->save();

            if ($operateur !== null) {
                UserOperator::query()->updateOrCreate(
                    ['user_id' => $compte->getKey(), 'operator_name' => $operateur],
                    ['is_primary' => true, 'is_active' => true]
                );
            }
        }
    }

    /**
     * Opérateurs de la page /dashboard (table country_payments_methods), pour que la page
     * s'affiche en local avec le compte super admin. Rien n'est écrit si la table contient déjà
     * des lignes qui ne viennent pas d'ici.
     */
    private function creerOperateurs(): void
    {
        $table = DB::table('country_payments_methods');
        if ((clone $table)->whereNotBetween('country_payments_methods_id', self::OPERATEURS)->exists()) {
            return;
        }

        foreach (["S'abonner via Timwe", "S'abonner via Orange"] as $rang => $nom) {
            DB::table('country_payments_methods')->updateOrInsert(
                ['country_payments_methods_id' => self::OPERATEURS[0] + $rang],
                ['country_payments_methods_name' => $nom]
            );
        }
    }

    // ------------------------------------------------------------------
    // Historique enregistré (op_kpi_jour, op_nouveaux_heure, op_conversion_jour)
    // ------------------------------------------------------------------

    /**
     * @return array{debut: string, fin: string, jours: int, heures: int, conversion: int}
     */
    private function semerHistorique(): array
    {
        $controle = $this->valeursDeControle();
        $debut = (string) $this->config['historique_depuis'];
        $dernierControle = max(array_keys($controle));
        // Au moins jusqu'au dernier jour de contrôle ; jusqu'à hier si le jeu est semé plus tard.
        $fin = max($dernierControle, OpPeriode::hier());
        $maturite = max(1, (int) ($this->config['conversion']['maturite_jours'] ?? 8));
        $dernierMur = OpSource::decaler(OpPeriode::aujourdhui(), -$maturite);
        $echecsDepuis = (string) $this->config['echecs_disponibles_depuis'];

        $kpi = [];
        $heures = [];
        $conversion = [];

        foreach (OpSource::jours($debut, $fin) as $jour) {
            $calculeLe = OpSource::decaler($jour, 1).' 00:30:00';

            foreach ($this->lignesDuJour($jour, $controle) as $offre => $ligne) {
                $kpi[] = [
                    'jour' => $jour,
                    'offre' => $offre,
                    'nouveaux' => $ligne['nouveaux'],
                    'desabonnes' => $ligne['desabonnes'],
                    'actifs' => $ligne['actifs'],
                    'actifs_hors_essai' => $ligne['actifs_hors_essai'],
                    'facturations' => $ligne['facturations'],
                    'prelevements_echoues' => $jour < $echecsDepuis ? null : $ligne['prelevements_echoues'],
                    'revenu_tnd' => $ligne['revenu_tnd'],
                    'calcule_le' => $calculeLe,
                ];

                foreach ($this->repartirParHeure($jour, $ligne['nouveaux']) as $heure => $nouveaux) {
                    $heures[] = [
                        'jour' => $jour, 'heure' => $heure, 'offre' => $offre,
                        'nouveaux' => $nouveaux, 'calcule_le' => $calculeLe,
                    ];
                }

                if ($jour <= $dernierMur) {
                    $conversion[] = [
                        'jour' => $jour,
                        'offre' => $offre,
                        'inscrits' => $ligne['nouveaux'],
                        'factures_7j' => $this->facturesEnSeptJours($jour, $offre, $ligne['nouveaux']),
                        'calcule_le' => OpSource::decaler($jour, $maturite).' 00:30:00',
                    ];
                }
            }
        }

        foreach (['op_kpi_jour' => $kpi, 'op_nouveaux_heure' => $heures, 'op_conversion_jour' => $conversion] as $table => $lignes) {
            DB::table($table)->delete();
            foreach (array_chunk($lignes, 1000) as $lot) {
                DB::table($table)->insert($lot);
            }
        }

        return [
            'debut' => $debut,
            'fin' => $fin,
            'jours' => count(OpSource::jours($debut, $fin)),
            'heures' => count($heures),
            'conversion' => count($conversion),
        ];
    }

    /**
     * Valeurs de contrôle de la section 8, par jour puis par offre.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function valeursDeControle(): array
    {
        $fichier = base_path('tests/Fixtures/op_section8.php');
        if (! is_file($fichier)) {
            throw new RuntimeException('OpDemoSeeder : fichier des valeurs de contrôle introuvable ('.$fichier.').');
        }

        $controle = [];
        foreach ((require $fichier)['lignes'] as $ligne) {
            $controle[$ligne['jour']][$ligne['offre']] = $ligne;
        }
        ksort($controle);

        return $controle;
    }

    /**
     * Lignes d'un jour, par offre (« Toutes » comprise). Une offre n'a pas de ligne avant son lancement.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $controle
     * @return array<string, array<string, int|float|null>>
     */
    private function lignesDuJour(string $jour, array $controle): array
    {
        if (isset($controle[$jour])) {
            $toutes = $controle[$jour]['Toutes'];
            $offres = count($controle[$jour]) > 1
                ? array_diff_key($controle[$jour], ['Toutes' => true])
                : $this->repartirJourDeControle($jour, $toutes);
        } elseif ($jour > max(array_keys($controle))) {
            $offres = $this->jourApresControle($jour, $controle[max(array_keys($controle))]);
            $toutes = null;
        } else {
            $offres = $this->jourSynthetique($jour);
            $toutes = null;
        }

        $lignes = [];
        foreach (array_keys((array) $this->config['offres']) as $offre) {
            if (isset($offres[$offre]) && $this->offreLancee($offre, $jour)) {
                $lignes[$offre] = $this->normaliser($offres[$offre]);
            }
        }

        return ['Toutes' => $toutes !== null ? $this->normaliser($toutes) : $this->totaliser($jour, $lignes)] + $lignes;
    }

    /**
     * Jour synthétique avant les valeurs de contrôle : Monthly seul jusqu'au lancement de Daily
     * et Weekly (30/07/2026), puis montée en charge régulière de Daily.
     *
     * @return array<string, array<string, int|float>>
     */
    private function jourSynthetique(string $jour): array
    {
        $rang = $this->ecartJours((string) $this->config['historique_depuis'], $jour);
        $semaine = [1 => 1.00, 0.97, 0.98, 1.02, 1.08, 1.12, 1.05][(int) date('N', strtotime($jour.' UTC'))];

        $actifs = (int) round(900 - 125 * min(1, $rang / 346) + 16 * ($this->alea($jour, 'm-actifs') - 0.5));
        $facturations = (int) round($actifs / 30 * (0.85 + 0.3 * $this->alea($jour, 'm-fact')));
        $offres = ['Monthly' => [
            'nouveaux' => (int) round((11 + 9 * $this->alea($jour, 'm-nouv')) * $semaine),
            'desabonnes' => (int) round(8 + 9 * $this->alea($jour, 'm-des')),
            'actifs' => $actifs,
            'actifs_hors_essai' => $actifs - (int) round(9 + 10 * $this->alea($jour, 'm-essai')),
            'facturations' => $facturations,
            'revenu_tnd' => $facturations * 3.0,
        ]];

        $lancement = (string) ($this->config['offres']['Daily']['depuis'] ?? '2026-07-30');
        if ($jour < $lancement) {
            return $offres;
        }

        // Progression de 0 (lancement) à 1 (veille des valeurs de contrôle).
        $progression = min(1, $this->ecartJours($lancement, $jour) / 136);

        $nouveaux = (int) round((220 + 470 * $progression) * $semaine * (0.92 + 0.16 * $this->alea($jour, 'd-nouv')));
        $actifs = (int) round($nouveaux * (0.9 + 2.6 * $progression ** 0.9));
        $horsEssai = (int) round($actifs * (0.40 + 0.03 * $this->alea($jour, 'd-essai')));
        $facturations = (int) round($horsEssai * (0.90 + 0.06 * $this->alea($jour, 'd-fact')));
        $offres['Daily'] = [
            'nouveaux' => $nouveaux,
            'desabonnes' => (int) round($nouveaux * (0.24 + 0.10 * $this->alea($jour, 'd-des'))),
            'actifs' => $actifs,
            'actifs_hors_essai' => $horsEssai,
            'facturations' => $facturations,
            'revenu_tnd' => $facturations * 0.3,
        ];

        $nouveaux = (int) round(2 + 9 * $this->alea($jour, 'w-nouv'));
        $actifs = max($nouveaux, (int) round(5 + 12 * $progression + 3 * $this->alea($jour, 'w-actifs')));
        $tirage = $this->alea($jour, 'w-fact');
        $facturations = $tirage < 0.35 ? 1 : ($tirage > 0.93 ? 2 : 0);
        $offres['Weekly'] = [
            'nouveaux' => $nouveaux,
            'desabonnes' => (int) round(1 + 4 * $this->alea($jour, 'w-des')),
            'actifs' => $actifs,
            'actifs_hors_essai' => (int) floor($actifs * 0.35),
            'facturations' => $facturations,
            'revenu_tnd' => $facturations * 1.0,
        ];

        // Du 7 au 13 décembre, le total des nouveaux abonnés est imposé (conversion de la section 8).
        if (isset(self::NOUVEAUX_FIXES[$jour])) {
            $offres['Daily']['nouveaux'] = self::NOUVEAUX_FIXES[$jour]
                - $offres['Weekly']['nouveaux'] - $offres['Monthly']['nouveaux'] + $this->doublons($jour);
        }

        return $offres;
    }

    /**
     * Détail par offre d'un jour de contrôle dont seul le total est connu (14 au 22 décembre).
     * Les trois offres retombent exactement sur le total : actifs, hors essai, facturations,
     * désabonnés et revenu (0,300 / 1,000 / 3,000 TND par facturation).
     *
     * @param  array<string, mixed>  $toutes
     * @return array<string, array<string, int|float>>
     */
    private function repartirJourDeControle(string $jour, array $toutes): array
    {
        $graine = (int) (crc32('op-demo:'.$jour) % 1000);

        // 300 d + 1000 w + 3000 m = revenu (millimes) et d + w + m = facturations
        // => 7 w + 27 m = (10 × revenu − 3 × facturations).
        $reste = (int) round($toutes['revenu_tnd'] * 10) - 3 * (int) $toutes['facturations'];
        $weekly = 0;
        while ($weekly < 27 && ($reste - 7 * $weekly) % 27 !== 0) {
            $weekly++;
        }
        $monthly = intdiv($reste - 7 * $weekly, 27);
        $daily = (int) $toutes['facturations'] - $weekly - $monthly;

        $actifsMonthly = 760 + $graine % 15;
        $actifsWeekly = 14 + $graine % 6;
        $horsEssaiMonthly = $actifsMonthly - (10 + $graine % 10);
        $horsEssaiWeekly = 5 + $graine % 3;
        $nouveauxWeekly = 8 + $graine % 8;
        $nouveauxMonthly = 11 + $graine % 9;
        $desabonnesWeekly = 2 + $graine % 5;
        $desabonnesMonthly = 9 + $graine % 7;

        return [
            'Daily' => [
                'nouveaux' => (int) $toutes['nouveaux'] - $nouveauxWeekly - $nouveauxMonthly + $this->doublons($jour),
                'desabonnes' => (int) $toutes['desabonnes'] - $desabonnesWeekly - $desabonnesMonthly,
                'actifs' => (int) $toutes['actifs'] - $actifsWeekly - $actifsMonthly,
                'actifs_hors_essai' => (int) $toutes['actifs_hors_essai'] - $horsEssaiWeekly - $horsEssaiMonthly,
                'facturations' => $daily,
                'revenu_tnd' => $daily * 0.3,
            ],
            'Weekly' => [
                'nouveaux' => $nouveauxWeekly,
                'desabonnes' => $desabonnesWeekly,
                'actifs' => $actifsWeekly,
                'actifs_hors_essai' => $horsEssaiWeekly,
                'facturations' => $weekly,
                'revenu_tnd' => $weekly * 1.0,
            ],
            'Monthly' => [
                'nouveaux' => $nouveauxMonthly,
                'desabonnes' => $desabonnesMonthly,
                'actifs' => $actifsMonthly,
                'actifs_hors_essai' => $horsEssaiMonthly,
                'facturations' => $monthly,
                'revenu_tnd' => $monthly * 3.0,
            ],
        ];
    }

    /**
     * Jour postérieur aux valeurs de contrôle (jeu semé après le 24/12/2026) : le dernier jour
     * de contrôle, à quelques pour cent près. Les échecs de prélèvement existent désormais.
     *
     * @param  array<string, array<string, mixed>>  $reference  lignes par offre du dernier jour de contrôle
     * @return array<string, array<string, int|float>>
     */
    private function jourApresControle(string $jour, array $reference): array
    {
        $offres = [];
        foreach (array_diff_key($reference, ['Toutes' => true]) as $offre => $ligne) {
            $facteur = 0.93 + 0.14 * $this->alea($jour, 'apres-'.$offre);
            $facturations = (int) round($ligne['facturations'] * $facteur);
            $prix = (float) ($this->config['offres'][$offre]['prix_ttc'] ?? 0);
            $actifs = (int) round($ligne['actifs'] * $facteur);

            $offres[$offre] = [
                'nouveaux' => (int) round($ligne['nouveaux'] * $facteur),
                'desabonnes' => (int) round($ligne['desabonnes'] * $facteur),
                'actifs' => $actifs,
                'actifs_hors_essai' => min($actifs, (int) round($ligne['actifs_hors_essai'] * $facteur)),
                'facturations' => $facturations,
                'prelevements_echoues' => (int) round($facturations * (8 + 2 * $this->alea($jour, 'echecs-'.$offre))),
                'revenu_tnd' => $facturations * $prix,
            ];
        }

        return $offres;
    }

    /**
     * Ligne « Toutes » d'un jour synthétique : somme des offres, sauf les nouveaux abonnés
     * (un client qui change d'offre dans la journée ne compte qu'une fois dans le total).
     *
     * @param  array<string, array<string, int|float|null>>  $offres
     * @return array<string, int|float|null>
     */
    private function totaliser(string $jour, array $offres): array
    {
        $somme = static fn (string $champ) => array_sum(array_column($offres, $champ));
        $nouveaux = (int) $somme('nouveaux');

        return $this->normaliser([
            'nouveaux' => self::NOUVEAUX_FIXES[$jour] ?? (count($offres) > 1 ? $nouveaux - $this->doublons($jour) : $nouveaux),
            'desabonnes' => $somme('desabonnes'),
            'actifs' => $somme('actifs'),
            'actifs_hors_essai' => $somme('actifs_hors_essai'),
            'facturations' => $somme('facturations'),
            'prelevements_echoues' => $somme('prelevements_echoues'),
            'revenu_tnd' => $somme('revenu_tnd'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $ligne
     * @return array<string, int|float|null>
     */
    private function normaliser(array $ligne): array
    {
        return [
            'nouveaux' => max(0, (int) $ligne['nouveaux']),
            'desabonnes' => max(0, (int) $ligne['desabonnes']),
            'actifs' => max(0, (int) $ligne['actifs']),
            'actifs_hors_essai' => max(0, (int) $ligne['actifs_hors_essai']),
            'facturations' => max(0, (int) $ligne['facturations']),
            'prelevements_echoues' => isset($ligne['prelevements_echoues']) ? (int) $ligne['prelevements_echoues'] : 0,
            'revenu_tnd' => round((float) $ligne['revenu_tnd'], 3),
        ];
    }

    /**
     * Répartit les nouveaux abonnés d'un jour entre les heures (plus forts restes : la somme est exacte).
     * Les heures qui suivent une communication (config communications) sont renforcées.
     *
     * @return array<int, int> heure => nouveaux, heures non nulles uniquement
     */
    private function repartirParHeure(string $jour, int $total): array
    {
        if ($total <= 0) {
            return [];
        }

        $poids = [];
        foreach (self::PROFIL_HORAIRE as $heure => $base) {
            $poids[$heure] = $base * (0.8 + 0.4 * $this->alea($jour, 'h'.$heure));
        }
        foreach ((array) ($this->config['communications'] ?? []) as $communication) {
            if (($communication['date'] ?? null) === $jour) {
                $h = (int) substr((string) $communication['heure'], 0, 2);
                foreach ([3.5, 2.0, 1.4] as $decalage => $renfort) {
                    if ($h + $decalage < 24) {
                        $poids[$h + $decalage] *= $renfort;
                    }
                }
            }
        }

        $somme = array_sum($poids);
        $parts = [];
        $restes = [];
        foreach ($poids as $heure => $p) {
            $exact = $total * $p / $somme;
            $parts[$heure] = (int) floor($exact);
            $restes[$heure] = $exact - $parts[$heure];
        }
        arsort($restes);
        foreach (array_slice(array_keys($restes), 0, $total - array_sum($parts)) as $heure) {
            $parts[$heure]++;
        }
        ksort($parts);

        return array_filter($parts, static fn (int $n): bool => $n > 0);
    }

    /**
     * Inscrits d'un jour facturés au moins une fois en 7 jours.
     */
    private function facturesEnSeptJours(string $jour, string $offre, int $inscrits): int
    {
        if ($offre === 'Toutes' && isset(self::CONVERSION_FIXE[$jour])) {
            return min($inscrits, self::CONVERSION_FIXE[$jour]);
        }

        $taux = [
            'Toutes' => 0.26 + 0.05 * $this->alea($jour, 'conv'),
            'Daily' => 0.255 + 0.05 * $this->alea($jour, 'conv'),
            'Weekly' => 0.15,
            'Monthly' => 0.45 + 0.10 * $this->alea($jour, 'conv-m'),
        ][$offre] ?? 0.25;

        return min($inscrits, (int) round($inscrits * $taux));
    }

    // ------------------------------------------------------------------
    // Lignes source (blocs calculés en direct)
    // ------------------------------------------------------------------

    /**
     * @return array{transactions: int, remises: int}
     */
    private function semerSource(): array
    {
        $this->effacerSource();

        // Clients fictifs de la boutique 16, et un client d'une autre boutique (jamais compté).
        $clients = [];
        foreach (array_merge(range(9000001, 9000600), range(9001001, 9001060), range(9002001, 9002120)) as $id) {
            $clients[] = ['client_id' => $id, 'client_store' => (int) $this->config['boutique_id'], 'client_telephone' => self::TELEPHONE];
        }
        $clients[] = ['client_id' => 9003001, 'client_store' => 5, 'client_telephone' => self::TELEPHONE];
        foreach (array_chunk($clients, 500) as $lot) {
            DB::table('client')->insert($lot);
        }

        // Prélèvements : les deux jours du cahier des charges, puis hier et aujourd'hui si le jeu est semé plus tard.
        $migration = substr((string) $this->config['migration_le'], 0, 10);
        $jours = array_unique([$migration, OpSource::decaler($migration, 1), OpPeriode::hier(), OpPeriode::aujourdhui()]);
        sort($jours);
        foreach ($jours as $jour) {
            if ($jour >= $migration) {
                $this->semerPrelevements($jour);
            }
        }

        $this->semerMigration($migration);
        $remises = $this->semerRemises();

        $total = count($this->transactions);
        foreach (array_chunk($this->transactions, 500) as $lot) {
            DB::table('transactions_history')->insert($lot);
        }
        $this->transactions = [];

        return ['transactions' => $total, 'remises' => $remises];
    }

    private function effacerSource(): void
    {
        DB::table('transactions_history')->where('reference', 'like', self::REFERENCE.'%')->delete();
        DB::table('client_abonnement')->whereBetween('client_id', self::CLIENTS)->delete();
        DB::table('history')->whereBetween('client_id', self::CLIENTS)->delete();
        DB::table('promotion')->whereBetween('promotion_id', self::PROMOTIONS)->delete();
        DB::table('partner')->whereBetween('partner_id', self::MARCHANDS)->delete();
        DB::table('partner_category')->whereBetween('partner_category_id', self::CATEGORIES)->delete();
        DB::table('client')->whereBetween('client_id', self::CLIENTS)->delete();
    }

    /**
     * Prélèvements d'une journée (bloc 12). Avant la migration (23/12/2026 16 h) : notifications
     * TIMWE, sans échec enregistré. Ensuite : Playholding, avec environ 9 échecs pour 1 réussite.
     * Chaque client n'est prélevé qu'une fois par jour.
     */
    private function semerPrelevements(string $jour): void
    {
        $migrationLe = (string) $this->config['migration_le'];
        $graine = (int) (crc32('op-demo:matin:'.$jour) % 8);

        // [première minute, dernière minute, nombre de réussites, premier client]
        $tranches = [[300, 625, 40 + $graine, 9000001], [660, 930, 14, 9000061]];

        foreach ($tranches as [$debut, $fin, $nombre, $premierClient]) {
            for ($i = 0; $i < $nombre; $i++) {
                $moment = $this->moment($jour, $debut + intdiv(($fin - $debut) * $i, $nombre), $i);
                $monthly = $i % 9 === 8;
                if ($moment < $migrationLe) {
                    $this->transaction('TIMWE_RENEWED_NOTIF', $premierClient + $i, null, $moment, [
                        'productId' => $monthly ? 27026 : 32878, 'msisdn' => self::TELEPHONE,
                        'totalCharged' => $monthly ? 3000 : 300, 'mnoDeliveryCode' => 'DELIVERED',
                    ]);
                } else {
                    $this->facturationPlayholding($premierClient + $i, $monthly ? 55 : 120, $monthly ? '3.000' : '0.300', $moment);
                }
            }

            // Échecs de prélèvement : enregistrés seulement depuis Playholding.
            $echecs = $nombre * 9 - $graine;
            for ($i = 0; $i < $echecs; $i++) {
                $moment = $this->moment($jour, $debut + intdiv(($fin - $debut) * $i, $echecs), $i);
                if ($moment >= $migrationLe) {
                    $this->transaction('PLAYHOLDING_NOTIF_CHARGE_FAILED', 9000101 + ($premierClient % 100) * 5 + $i, 120, $moment, [
                        'msisdn' => self::TELEPHONE, 'actionType' => 'CHARGE_FAILED', 'status' => 'INSUFFICIENT_BALANCE',
                    ]);
                }
            }
        }
    }

    /**
     * Soirée de la migration (23/12/2026 après 16 h) : de quoi retrouver les contrôles de la
     * section 8 — A = 1, B = 0, C = 0, D = 6, E = 17 — puis une journée du lendemain sans anomalie.
     */
    private function semerMigration(string $jour): void
    {
        // A : un client prélevé deux fois le même jour pour la même offre.
        $this->facturationPlayholding(9000590, 120, '0.300', $jour.' 17:00:00');
        $this->facturationPlayholding(9000590, 120, '0.300', $jour.' 17:05:00');

        // B = 0 : des arrêts, jamais suivis d'un prélèvement.
        for ($i = 0; $i < 5; $i++) {
            $this->transaction('PLAYHOLDING_NOTIF_OPTOUT', 9000580 + $i, 120, $jour.' 18:1'.$i.':00', [
                'msisdn' => self::TELEPHONE, 'actionType' => 'OPTOUT', 'Channel' => 'SMS',
            ]);
        }

        // 40 demandes acceptées : 34 confirmées (dont 17 sans accès : E), 6 jamais confirmées (D).
        for ($i = 1; $i <= 40; $i++) {
            $client = 9001000 + $i;
            $minute = 16 * 60 + 10 + $i * 11;
            $demande = $this->moment($jour, $minute, 0);
            $this->transaction('PLAYHOLDING_REQUEST_SUBSCRIPTION', $client, 120, $demande, [
                'request_body' => ['serviceId' => 1], 'response' => ['status' => 'HE_DIRECTSUB_SUCCESS'],
            ]);
            if ($i <= 34) {
                $confirmation = $this->moment($jour, $minute, 20);
                $this->transaction('PLAYHOLDING_NOTIF_NEW_SUBSCRIBER', $client, 120, $confirmation, [
                    'msisdn' => self::TELEPHONE, 'actionType' => 'NEW_SUBSCRIBER', 'freeperiod' => '3',
                ]);
                if ($i <= 17) {
                    $this->abonnement($client, 120, $confirmation);
                }
            }
        }

        // Lendemain : 20 abonnements complets (demande, confirmation, accès) => contrôles conformes.
        $lendemain = OpSource::decaler($jour, 1);
        for ($i = 41; $i <= 60; $i++) {
            $client = 9001000 + $i;
            $minute = 8 * 60 + ($i - 41) * 17;
            $this->transaction('PLAYHOLDING_REQUEST_SUBSCRIPTION', $client, 120, $this->moment($lendemain, $minute, 0), [
                'request_body' => ['serviceId' => 1], 'response' => ['status' => 'HE_DIRECTSUB_SUCCESS'],
            ]);
            $confirmation = $this->moment($lendemain, $minute, 20);
            $this->transaction('PLAYHOLDING_NOTIF_NEW_SUBSCRIBER', $client, 120, $confirmation, [
                'msisdn' => self::TELEPHONE, 'actionType' => 'NEW_SUBSCRIBER', 'freeperiod' => '3',
            ]);
            $this->abonnement($client, 120, $confirmation);
        }
    }

    /**
     * Remises (blocs 13 et 14) du 8 novembre au 23 décembre 2026 : top 3 du cahier des charges
     * (24, 9 et 8 remises du 1er au 23 décembre) et 21 marchands fictifs.
     *
     * @return int nombre de lignes history créées
     */
    private function semerRemises(): int
    {
        $categories = ['Restauration', 'Beauté et bien-être', 'Loisirs', 'Mode', 'Services'];
        foreach ($categories as $i => $nom) {
            DB::table('partner_category')->insert(['partner_category_id' => 9300001 + $i, 'partner_category_name' => $nom]);
        }

        // [marchand, indice de catégorie, remises du 1er au 23 décembre]
        $marchands = [['Baguette & Baguette', 0, 24], ['Waffle Snap', 0, 9], ['Zen', 1, 8]];
        foreach ([7, 7, 6, 6, 5, 5, 5, 4, 4, 4, 3, 3, 3, 2, 2, 2, 2, 1, 1, 1, 1] as $i => $remises) {
            $marchands[] = [sprintf('Marchand démo %02d', $i + 4), ($i + 2) % count($categories), $remises];
        }

        $lignes = [];
        foreach ($marchands as $m => [$nom, $categorie, $remises]) {
            $marchand = 9100001 + $m;
            $promotion = 9200001 + $m;
            DB::table('partner')->insert([
                'partner_id' => $marchand, 'partner_name' => $nom, 'partner_category_id' => 9300001 + $categorie,
            ]);
            DB::table('promotion')->insert(['promotion_id' => $promotion, 'partner_id' => $marchand]);

            // Période du cahier des charges (1er au 23 décembre), puis période précédente (8 au 30 novembre).
            $avant = (int) round($remises * (0.5 + $this->alea($nom, 'novembre')));
            foreach ([['2026-12-01', $remises, 0], ['2026-11-08', $avant, 60]] as [$premierJour, $nombre, $decalage]) {
                for ($i = 0; $i < $nombre; $i++) {
                    $lignes[] = [
                        'promotion_id' => $promotion,
                        'client_id' => 9002001 + ($m * 7 + $i * 13 + $decalage) % 120,
                        'time' => OpSource::decaler($premierJour, (intdiv($i * 23, $nombre) + $m * 3) % 23)
                            .sprintf(' %02d:%02d:00', 11 + $i % 9, ($m * 7) % 60),
                        'client_telephone' => self::TELEPHONE,
                    ];
                }
            }
        }

        // Une même offre scannée deux fois le même jour par le même client : une seule remise.
        foreach (array_slice($lignes, 0, 3) as $ligne) {
            $lignes[] = ['time' => substr($ligne['time'], 0, 10).' 22:30:00'] + $ligne;
        }
        // Client d'une autre boutique : jamais compté.
        for ($i = 0; $i < 4; $i++) {
            $lignes[] = [
                'promotion_id' => 9200001, 'client_id' => 9003001,
                'time' => '2026-12-'.sprintf('%02d', 5 + $i * 4).' 13:00:00', 'client_telephone' => self::TELEPHONE,
            ];
        }

        foreach (array_chunk($lignes, 500) as $lot) {
            DB::table('history')->insert($lot);
        }

        return count($lignes);
    }

    private function facturationPlayholding(int $client, int $tarif, string $dinars, string $moment): void
    {
        $this->transaction('PLAYHOLDING_NOTIF_RENEWAL', $client, $tarif, $moment, [
            'msisdn' => self::TELEPHONE, 'actionType' => 'RENEWAL', 'Amount' => $dinars, 'status' => 'SUCCESS',
        ]);
    }

    /**
     * Accès au service avec essai gratuit de 72 heures.
     */
    private function abonnement(int $client, int $tarif, string $creation): void
    {
        DB::table('client_abonnement')->insert([
            'client_id' => $client,
            'tarif_id' => $tarif,
            'client_abonnement_creation' => $creation,
            'client_abonnement_expiration' => CarbonImmutable::parse($creation, 'UTC')->addHours(72)->format('Y-m-d H:i:s'),
            'created_at' => $creation,
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function transaction(string $statut, ?int $client, ?int $tarif, string $moment, array $result): void
    {
        $this->transactions[] = [
            'client_id' => $client,
            'tarif_id' => $tarif,
            'reference' => self::REFERENCE.(++$this->sequence),
            'status' => $statut,
            'result' => json_encode($result),
            'created_at' => $moment,
            'updated_at' => $moment,
        ];
    }

    // ------------------------------------------------------------------
    // Divers
    // ------------------------------------------------------------------

    private function marquer(): void
    {
        OpParametre::query()->updateOrCreate(
            ['cle' => self::MARQUEUR],
            ['valeur' => ['jeu' => 'OpDemoSeeder', 'seme_le' => now(OpPeriode::fuseau())->format('Y-m-d H:i:s')]]
        );
    }

    private function viderCaches(): void
    {
        try {
            Cache::forget(OpParametres::CACHE_CLE);
        } catch (\Throwable $e) {
            // Cache indisponible : sans conséquence.
        }
    }

    /**
     * @param  array<string, mixed>  $bilan
     */
    private function afficher(array $bilan): void
    {
        if ($this->command === null) {
            return;
        }

        $this->command->info('Jeu de démonstration Ooredoo Privilèges prêt.');
        $this->command->line("  Historique : du {$bilan['debut']} au {$bilan['fin']} ({$bilan['jours']} jours, "
            ."{$bilan['heures']} lignes horaires, {$bilan['conversion']} lignes de conversion).");
        $this->command->line("  Source     : {$bilan['source']['transactions']} transactions et {$bilan['source']['remises']} scans de remises (fictifs).");
        $this->command->line('  Du 14 au 23 décembre 2026 : valeurs de contrôle du cahier des charges (section 8).');
        $this->command->newLine();
        $this->command->table(
            ['Compte', 'Mot de passe', 'Profil'],
            array_map(static fn (array $compte): array => [$compte[0], self::MOT_DE_PASSE, $compte[7]], self::COMPTES)
        );
        $this->command->line('  Connexion : /login   —   Rubrique : /dashboard?tab=ooredoo-privileges');
    }

    private function offreLancee(string $offre, string $jour): bool
    {
        $depuis = $this->config['offres'][$offre]['depuis'] ?? null;

        return $depuis === null || $jour >= $depuis;
    }

    /**
     * Clients comptés dans deux offres le même jour (changement d'offre) : la somme des offres
     * dépasse légèrement le total des nouveaux abonnés.
     */
    private function doublons(string $jour): int
    {
        return 15 + (int) (crc32('op-demo:doublons:'.$jour) % 8);
    }

    /**
     * Nombre pseudo-aléatoire stable entre 0 et 1 : dépend uniquement du jour et de l'usage.
     */
    private function alea(string $jour, string $usage): float
    {
        return (crc32('op-demo:'.$jour.':'.$usage) % 10000) / 10000;
    }

    private function ecartJours(string $debut, string $fin): int
    {
        return (int) round((strtotime($fin.' UTC') - strtotime($debut.' UTC')) / 86400);
    }

    /**
     * Horodatage d'un jour : minute de la journée (0 à 1439) et seconde.
     */
    private function moment(string $jour, int $minute, int $seconde): string
    {
        $minute = max(0, min(1439, $minute));

        return sprintf('%s %02d:%02d:%02d', $jour, intdiv($minute, 60), $minute % 60, $seconde % 60);
    }
}
