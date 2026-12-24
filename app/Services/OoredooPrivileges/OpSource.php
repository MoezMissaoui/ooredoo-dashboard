<?php

namespace App\Services\OoredooPrivileges;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Lecture de la source Club Privilèges (transactions_history, client_abonnement, history...).
 *
 * Exécute les requêtes d'OpSql sur la connexion source configurée et rend des tableaux PHP
 * normalisés. Confidentialité (§9) : seuls des agrégats sortent d'ici — jamais de client_id,
 * de numéro ni de nom — et uniquement pour la boutique 16.
 */
class OpSource
{
    private OpSql $sql;

    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param  array<string, mixed>|null  $config  Configuration ooredoo_privileges ; null = config()
     */
    public function __construct(?OpSql $sql = null, ?array $config = null)
    {
        $this->config = $config ?? (array) config('ooredoo_privileges');
        $this->sql = $sql ?? new OpSql($this->config);
    }

    /**
     * Connexion qui porte les tables source (null ou vide en configuration = connexion par défaut).
     */
    public function connexion(): ConnectionInterface
    {
        return DB::connection(($this->config['connexion_source'] ?? null) ?: null);
    }

    /**
     * Désignation lisible de la base lue comme source, pour les commandes et les journaux :
     * nom de la connexion Laravel, base et serveur. Jamais d'identifiant ni de mot de passe.
     */
    public function description(): string
    {
        $nom = ($this->config['connexion_source'] ?? null) ?: null;

        try {
            $connexion = $this->connexion();
            $base = (string) $connexion->getDatabaseName();
            $hote = $connexion instanceof \Illuminate\Database\Connection ? $connexion->getConfig('host') : null;
            $hote = is_array($hote) ? implode(', ', $hote) : (string) $hote;
            $lieu = ' (base « '.$base.' »'.($hote !== '' ? ' sur '.$hote : '').')';
        } catch (\Throwable $e) {
            $lieu = ' (connexion non configurée ou injoignable)';
        }

        return $nom === null
            ? 'connexion par défaut de l\'application « '.DB::getDefaultConnection().' »'.$lieu
                .' : copie locale des tables Club Privilèges, OP_SOURCE_DB_CONNECTION est vide'
            : 'connexion « '.$nom.' »'.$lieu.', désignée par OP_SOURCE_DB_CONNECTION';
    }

    /**
     * La source est-elle la connexion par défaut de l'application (copie locale), et non une
     * connexion dédiée comme le réplica en lecture seule ?
     */
    public function estCopieLocale(): bool
    {
        return (($this->config['connexion_source'] ?? null) ?: null) === null;
    }

    /**
     * Lit une requête avec un délai maximal d'exécution : au-delà, le serveur l'interrompt et une
     * exception est levée (une requête lente échoue vite au lieu de bloquer la page).
     *
     * Le délai utilise « SET STATEMENT max_statement_time » de MariaDB (moteur de la source, §5).
     * Sur un autre moteur, ou avec un délai nul, la requête est lue sans limite.
     *
     * @param  array{0: string, 1: list<mixed>}  $requete
     * @return list<object>
     */
    public function lireAvecDelai(array $requete, int $secondes): array
    {
        $connexion = $this->connexion();

        if ($secondes > 0 && $this->estMariaDb($connexion)) {
            return $connexion->select('SET STATEMENT max_statement_time='.$secondes.' FOR '.$requete[0], $requete[1]);
        }

        return $connexion->select($requete[0], $requete[1]);
    }

    private function estMariaDb(ConnectionInterface $connexion): bool
    {
        try {
            if (! $connexion instanceof \Illuminate\Database\Connection || $connexion->getDriverName() !== 'mysql') {
                return false;
            }

            $version = (string) $connexion->getReadPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);

            return stripos($version, 'mariadb') !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Chiffres d'un ou plusieurs jours, au format partagé entre les couches : une ligne par
     * (jour, offre), « Toutes » comprise. Tous les jours de la période sont rendus.
     *
     * Une offre n'a pas de ligne avant sa date de lancement (config offres.X.depuis) : « non
     * disponible », jamais 0. prelevements_echoues vaut null avant echecs_disponibles_depuis.
     *
     * @return list<array{jour: string, offre: string, nouveaux: int, desabonnes: int, actifs: int,
     *                    actifs_hors_essai: int, facturations: int, prelevements_echoues: int|null,
     *                    revenu_tnd: float}>
     */
    public function kpiParJour(string $debut, string $fin): array
    {
        $toutes = [];
        foreach ($this->lire($this->sql->evenementsParJour($debut, $fin)) as $ligne) {
            $toutes[(string) $ligne->jour] = $ligne;
        }

        $parOffre = [];
        foreach ($this->lire($this->sql->evenementsParJour($debut, $fin, true)) as $ligne) {
            // Un événement sans offre reconnue ne compte que dans « Toutes ».
            if ($ligne->offre !== null) {
                $parOffre[(string) $ligne->jour][(string) $ligne->offre] = $ligne;
            }
        }

        $actifs = [];
        foreach ($this->lire($this->sql->actifsParJour($debut, $fin)) as $ligne) {
            $actifs[(string) $ligne->jour] = $ligne;
        }

        $echecsDepuis = (string) $this->config['echecs_disponibles_depuis'];
        $lignes = [];

        foreach (self::jours($debut, $fin) as $jour) {
            foreach ($this->offresDuJour($jour) as $offre) {
                $e = $offre === OpSql::TOUTES ? ($toutes[$jour] ?? null) : ($parOffre[$jour][$offre] ?? null);
                $a = $actifs[$jour] ?? null;
                $prefixe = $offre === OpSql::TOUTES ? null : OpSql::colonneOffre($offre);

                $lignes[] = [
                    'jour' => $jour,
                    'offre' => $offre,
                    'nouveaux' => (int) ($e->nouveaux ?? 0),
                    'desabonnes' => (int) ($e->desabonnes ?? 0),
                    'actifs' => (int) ($prefixe === null ? ($a->actifs ?? 0) : ($a->{$prefixe.'_actifs'} ?? 0)),
                    'actifs_hors_essai' => (int) ($prefixe === null
                        ? ($a->hors_essai ?? 0)
                        : ($a->{$prefixe.'_hors_essai'} ?? 0)),
                    'facturations' => (int) ($e->facturations ?? 0),
                    'prelevements_echoues' => $jour < $echecsDepuis ? null : (int) ($e->prelevements_echoues ?? 0),
                    'revenu_tnd' => round((float) ($e->revenu_tnd ?? 0), 3),
                ];
            }
        }

        return $lignes;
    }

    /**
     * Nouveaux abonnés par heure (bloc 10), « Toutes » et par offre.
     * Seules les heures avec au moins un nouvel abonné sont rendues.
     *
     * @return list<array{jour: string, heure: int, offre: string, nouveaux: int}>
     */
    public function nouveauxParHeure(string $debut, string $fin): array
    {
        $lignes = [];

        foreach ($this->lire($this->sql->nouveauxParHeure($debut, $fin)) as $ligne) {
            $lignes[] = $this->ligneHeure($ligne, OpSql::TOUTES);
        }

        foreach ($this->lire($this->sql->nouveauxParHeure($debut, $fin, true)) as $ligne) {
            if ($ligne->offre !== null && $this->offreDisponible((string) $ligne->offre, (string) $ligne->jour)) {
                $lignes[] = $this->ligneHeure($ligne, (string) $ligne->offre);
            }
        }

        return array_values(array_filter($lignes, static fn (array $l): bool => $l['nouveaux'] > 0));
    }

    /**
     * Conversion après essai par jour d'inscription (bloc 11), « Toutes » et par offre.
     * Tous les jours de la période sont rendus. L'appelant ne doit demander que des jours mûrs
     * (au moins conversion.maturite_jours jours) : les autres n'ont pas fini leur observation.
     *
     * @return list<array{jour: string, offre: string, inscrits: int, factures_7j: int}>
     */
    public function conversion(string $debut, string $fin): array
    {
        $toutes = [];
        foreach ($this->lire($this->sql->conversion($debut, $fin)) as $ligne) {
            $toutes[(string) $ligne->jour] = $ligne;
        }

        $parOffre = [];
        foreach ($this->lire($this->sql->conversion($debut, $fin, true)) as $ligne) {
            if ($ligne->offre !== null) {
                $parOffre[(string) $ligne->jour][(string) $ligne->offre] = $ligne;
            }
        }

        $lignes = [];
        foreach (self::jours($debut, $fin) as $jour) {
            foreach ($this->offresDuJour($jour) as $offre) {
                $c = $offre === OpSql::TOUTES ? ($toutes[$jour] ?? null) : ($parOffre[$jour][$offre] ?? null);
                $lignes[] = [
                    'jour' => $jour,
                    'offre' => $offre,
                    'inscrits' => (int) ($c->inscrits ?? 0),
                    'factures_7j' => (int) ($c->factures_7j ?? 0),
                ];
            }
        }

        return $lignes;
    }

    /**
     * Prélèvements du matin (bloc 12) : la veille et le jour demandé, avant la même heure.
     *
     * echoues et taux_reussite valent null avant echecs_disponibles_depuis (« non disponible »,
     * ni 0 ni 100 %) ; taux_reussite vaut aussi null quand il n'y a eu aucun prélèvement.
     *
     * @param  string  $jour  Jour observé (AAAA-MM-JJ, heure de Tunis) ; la veille est ajoutée
     * @param  string  $heure  'HH:MM' ou 'HH:MM:SS', exclue
     * @param  string|null  $offre  Daily, Weekly, Monthly ; null ou « Toutes » = toutes les offres
     * @return list<array{jour: string, reussis: int, echoues: int|null, montant_tnd: float,
     *                    taux_reussite: float|null}> deux lignes : la veille, puis le jour
     */
    public function prelevementsMatin(string $jour, string $heure, ?string $offre = null): array
    {
        $jour = OpSql::jour($jour);
        $veille = self::decaler($jour, -1);

        $trouves = [];
        foreach ($this->lire($this->sql->prelevementsMatin($veille, $jour, $heure, $offre)) as $ligne) {
            $trouves[(string) $ligne->jour] = $ligne;
        }

        $echecsDepuis = (string) $this->config['echecs_disponibles_depuis'];
        $lignes = [];

        foreach ([$veille, $jour] as $j) {
            $l = $trouves[$j] ?? null;
            $echecsConnus = $j >= $echecsDepuis;

            $lignes[] = [
                'jour' => $j,
                'reussis' => (int) ($l->reussis ?? 0),
                'echoues' => $echecsConnus ? (int) ($l->echoues ?? 0) : null,
                'montant_tnd' => round((float) ($l->montant_tnd ?? 0), 3),
                'taux_reussite' => $echecsConnus && isset($l->taux_reussite) ? (float) $l->taux_reussite : null,
            ];
        }

        return $lignes;
    }

    /**
     * Top des marchands de la boutique 16 (bloc 13).
     *
     * @return list<array{marchand: string, categorie: string, remises: int, clients: int}>
     */
    public function marchands(string $debut, string $fin, int $limite = 20): array
    {
        return array_map(static fn (object $l): array => [
            'marchand' => (string) $l->marchand,
            'categorie' => (string) $l->categorie,
            'remises' => (int) $l->remises,
            'clients' => (int) $l->clients,
        ], $this->lire($this->sql->marchands($debut, $fin, $limite)));
    }

    /**
     * Remises par catégorie de la boutique 16 (bloc 14).
     *
     * @return list<array{categorie: string, remises: int, clients: int}>
     */
    public function categories(string $debut, string $fin): array
    {
        return array_map(static fn (object $l): array => [
            'categorie' => (string) $l->categorie,
            'remises' => (int) $l->remises,
            'clients' => (int) $l->clients,
        ], $this->lire($this->sql->categories($debut, $fin)));
    }

    /**
     * Total des remises utilisées de la boutique 16 (bloc 3).
     *
     * @return array{remises: int, clients: int}
     */
    public function totalRemises(string $debut, string $fin): array
    {
        $ligne = $this->lire($this->sql->totalRemises($debut, $fin))[0] ?? null;

        return ['remises' => (int) ($ligne->remises ?? 0), 'clients' => (int) ($ligne->clients ?? 0)];
    }

    /**
     * Contrôles de la migration (bloc 15). Chaque contrôle doit donner 0.
     * Seul le nombre sort d'ici : les listes de clients restent en interne (§9).
     *
     * @return array<string, array{code: string, libelle: string, total: int, conforme: bool}> indexé par A..F
     */
    public function controlesMigration(string $debut, string $fin): array
    {
        $controles = [];
        foreach ($this->sql->controlesMigration($debut, $fin) as $code => $requete) {
            $total = (int) ($this->lire($requete)[0]->total ?? 0);
            $controles[$code] = [
                'code' => $code,
                'libelle' => OpSql::CONTROLES[$code],
                'total' => $total,
                'conforme' => $total === 0,
            ];
        }

        return $controles;
    }

    /**
     * Horodatage (heure de Tunis, 'Y-m-d H:i:s') de la dernière ligne reçue dans
     * transactions_history ; null si la table est vide. Une journée n'est complète
     * que si la source contient déjà des lignes du lendemain.
     */
    public function derniereActivite(): ?string
    {
        $ligne = $this->lire($this->sql->derniereActivite())[0] ?? null;

        return isset($ligne->derniere_activite) ? (string) $ligne->derniere_activite : null;
    }

    /**
     * Offres qui ont des chiffres un jour donné : « Toutes », puis les offres déjà lancées.
     *
     * @return list<string>
     */
    public function offresDuJour(string $jour): array
    {
        $offres = [OpSql::TOUTES];
        foreach ($this->sql->offres() as $offre) {
            if ($this->offreDisponible($offre, $jour)) {
                $offres[] = $offre;
            }
        }

        return $offres;
    }

    /**
     * Liste des jours d'une période, bornes incluses.
     *
     * @return list<string> dates AAAA-MM-JJ
     */
    public static function jours(string $debut, string $fin): array
    {
        $jours = [];
        for ($jour = OpSql::jour($debut), $fin = OpSql::jour($fin); $jour <= $fin; $jour = self::decaler($jour, 1)) {
            $jours[] = $jour;
        }

        return $jours;
    }

    /**
     * Décale une date AAAA-MM-JJ d'un nombre de jours (calcul calendaire, sans fuseau).
     */
    public static function decaler(string $jour, int $nbJours): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $jour, 'UTC')->addDays($nbJours)->format('Y-m-d');
    }

    private function offreDisponible(string $offre, string $jour): bool
    {
        if (! isset($this->config['offres'][$offre])) {
            return false;
        }
        $depuis = $this->config['offres'][$offre]['depuis'] ?? null;

        return $depuis === null || $jour >= $depuis;
    }

    /**
     * @return array{jour: string, heure: int, offre: string, nouveaux: int}
     */
    private function ligneHeure(object $ligne, string $offre): array
    {
        return [
            'jour' => (string) $ligne->jour,
            'heure' => (int) $ligne->heure,
            'offre' => $offre,
            'nouveaux' => (int) $ligne->nouveaux,
        ];
    }

    /**
     * @param  array{0: string, 1: list<mixed>}  $requete
     * @return list<object>
     */
    private function lire(array $requete): array
    {
        return $this->connexion()->select($requete[0], $requete[1]);
    }
}
