<?php

namespace App\Services\OoredooPrivileges;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;

/**
 * Requêtes SQL du dashboard Ooredoo Privilèges (cahier des charges §6).
 *
 * Classe pure : aucune requête n'est exécutée ici. Chaque méthode rend [sql, liaisons] :
 * le SQL avec des « ? » et les valeurs à lier dans l'ordre. Les requêtes restent volontairement
 * proches du document pour pouvoir être comparées ligne à ligne ; les écarts sont signalés
 * dans le commentaire de chaque méthode.
 *
 * Toutes les constantes (boutique, tarifs, productId, date de migration, durée d'essai, marge)
 * viennent de config/ooredoo_privileges.php et sont liées comme les dates : rien n'est concaténé.
 * interpoler() rend le SQL final avec les valeurs en littéraux (console SQL, vue op_evenements).
 */
class OpSql
{
    public const TOUTES = 'Toutes';

    /** Les notifications TIMWE_OPTOUT_NOTIF ne servent d'arrêt d'accès qu'avant cette date (§6.3). */
    public const ARRETS_TIMWE_NOTIF_AVANT = '2026-08-01';

    /** Délai laissé à Playholding pour confirmer une demande acceptée (contrôle D, §6.7). */
    public const CONFIRMATION_MINUTES = 5;

    /** Libellés des contrôles de la migration (§6.7). Chaque contrôle doit donner 0. */
    public const CONTROLES = [
        'A' => 'Clients prélevés deux fois le même jour pour la même offre',
        'B' => 'Clients prélevés après un arrêt, sans nouvel abonnement entre les deux',
        'C' => 'Clients renouvelés pendant leur essai gratuit',
        'D' => 'Demandes acceptées, mais jamais confirmées par Playholding',
        'E' => 'Nouveaux abonnés confirmés, mais sans accès au service',
        'F' => 'Opérations encore traitées par TIMWE après la migration',
    ];

    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param  array<string, mixed>|null  $config  Configuration ooredoo_privileges ; null = config()
     */
    public function __construct(?array $config = null)
    {
        $this->config = $config ?? (array) config('ooredoo_privileges');

        if (empty($this->config['offres']) || ! is_array($this->config['offres'])) {
            throw new LogicException('Configuration ooredoo_privileges.offres absente.');
        }
    }

    // ------------------------------------------------------------------
    // 6.1 Vue de base
    // ------------------------------------------------------------------

    /**
     * Texte de « CREATE OR REPLACE VIEW op_evenements » (§6.1), valeurs en littéraux
     * (une vue n'accepte pas de paramètres liés).
     */
    public function vueEvenements(): string
    {
        [$sql, $liaisons] = $this->lier(
            "CREATE OR REPLACE VIEW op_evenements AS\n".$this->selectEvenements(false),
            $this->parametres()
        );

        return self::interpoler($sql, $liaisons);
    }

    // ------------------------------------------------------------------
    // 6.2 Nouveaux, désabonnés, facturations et revenu
    // ------------------------------------------------------------------

    /**
     * Nouveaux, désabonnés, facturations, revenu, clients facturés et prélèvements échoués par jour (§6.2).
     *
     * Écart avec le document : le SELECT de la vue est recopié en sous-requête et la période est
     * filtrée à l'intérieur, directement sur created_at (délai de 15 s du réplica).
     * Sans $parOffre, c'est le total « Toutes » : un client qui change d'offre dans la journée
     * n'y compte qu'une fois. Avec $parOffre, les événements sans offre reconnue ont offre = NULL.
     *
     * @return array{0: string, 1: list<mixed>} colonnes : jour, [offre,] nouveaux, desabonnes,
     *                                          facturations, revenu_tnd, clients_factures, prelevements_echoues
     */
    public function evenementsParJour(string $debut, string $fin, bool $parOffre = false): array
    {
        $groupe = $parOffre ? 'jour, offre' : 'jour';

        $sql = <<<SQL
SELECT {$groupe},
       COUNT(DISTINCT IF(type='nouveau', client_id, NULL))     AS nouveaux,
       SUM(type='desabonnement')                               AS desabonnes,
       SUM(type='facturation')                                 AS facturations,
       ROUND(SUM(montant), 1)                                  AS revenu_tnd,
       COUNT(DISTINCT IF(type='facturation', client_id, NULL)) AS clients_factures,
       SUM(type='echec')                                       AS prelevements_echoues
FROM (
{$this->selectEvenements(true)}
) e
GROUP BY {$groupe}
ORDER BY {$groupe}
SQL;

        return $this->lier($sql, $this->parametresPeriode($debut, $fin));
    }

    /**
     * Nouveaux abonnés par jour et par heure (§6.2 « par heure », bloc 10).
     * Seules les heures avec au moins un nouvel abonné sont rendues.
     *
     * @return array{0: string, 1: list<mixed>} colonnes : jour, heure, [offre,] nouveaux
     */
    public function nouveauxParHeure(string $debut, string $fin, bool $parOffre = false): array
    {
        $groupe = $parOffre ? 'jour, heure, offre' : 'jour, heure';

        $sql = <<<SQL
SELECT {$groupe},
       COUNT(DISTINCT IF(type='nouveau', client_id, NULL)) AS nouveaux
FROM (
{$this->selectEvenements(true)}
) e
WHERE type = 'nouveau'
GROUP BY {$groupe}
HAVING nouveaux > 0
ORDER BY {$groupe}
SQL;

        return $this->lier($sql, $this->parametresPeriode($debut, $fin));
    }

    // ------------------------------------------------------------------
    // 6.3 Abonnés actifs en fin de journée
    // ------------------------------------------------------------------

    /**
     * Abonnés actifs en fin de journée, essais gratuits compris (§6.3).
     *
     * Écarts avec le document :
     *  - colonnes hors essai par offre ({offre}_hors_essai) ;
     *  - la marge de 47 jours est appliquée à chaque jour (jointure finale), pour qu'une fenêtre
     *    de plusieurs jours donne le même résultat que le calcul nocturne d'un seul jour ;
     *  - le GROUP BY de « acces » liste aussi les colonnes de l'abonnement : même résultat
     *    (client_abonnement_id est la clé primaire), mais accepté avec ONLY_FULL_GROUP_BY,
     *    que Laravel active en mode strict.
     *
     * @return array{0: string, 1: list<mixed>} colonnes : jour, {offre}_actifs..., actifs, en_essai,
     *                                          hors_essai, {offre}_hors_essai... (offre en minuscules)
     */
    public function actifsParJour(string $debut, string $fin): array
    {
        $parametres = $this->parametresPeriode($debut, $fin);

        $actifs = [];
        $horsEssai = [];
        foreach ($this->offres() as $i => $offre) {
            $colonne = self::colonneOffre($offre);
            $actifs[] = "       SUM(x.tarif_id = :tarif_{$i}) AS {$colonne}_actifs,";
            $horsEssai[] = "       SUM(x.tarif_id = :tarif_{$i} AND x.essai = 0) AS {$colonne}_hors_essai";
        }
        $actifs = implode("\n", $actifs);
        $horsEssai = implode(",\n", $horsEssai);

        $sql = <<<SQL
WITH RECURSIVE jours AS (
  SELECT DATE(:debut) AS jour
  UNION ALL
  SELECT jour + INTERVAL 1 DAY FROM jours WHERE jour < :fin
),
arrets AS (
  SELECT client_id, tarif_id, created_at AS t
  FROM transactions_history
  WHERE status IN ('REMOVED_SUBSCRIPTION','PLAYHOLDING_NOTIF_OPTOUT','TIMWE_OPTOUT_NOTIF')
    AND created_at >= DATE(:debut) - INTERVAL :marge DAY
    AND (status = 'REMOVED_SUBSCRIPTION'
         OR (status = 'PLAYHOLDING_NOTIF_OPTOUT' AND created_at >= :migration)
         OR (status = 'TIMWE_OPTOUT_NOTIF' AND created_at < :arrets_timwe_avant AND client_id IS NOT NULL))
  GROUP BY client_id, tarif_id, created_at
),
acces AS (
  SELECT a.client_id, a.tarif_id,
         DATE(a.client_abonnement_creation) AS debut_acces,
         DATE(LEAST(a.client_abonnement_expiration, IFNULL(MIN(s.t),'2099-01-01'))) AS fin_acces,
         TIMESTAMPDIFF(HOUR, a.client_abonnement_creation, a.client_abonnement_expiration)
           BETWEEN :essai_min AND :essai_max AS essai
  FROM client_abonnement a
  LEFT JOIN arrets s
    ON s.client_id = a.client_id
   AND s.t >= a.client_abonnement_creation
   AND (s.tarif_id = a.tarif_id OR s.tarif_id IS NULL)
  WHERE a.tarif_id IN ({$this->listeTarifs()})
    AND a.client_abonnement_creation >= DATE(:debut) - INTERVAL :marge DAY
    AND a.client_abonnement_creation <  DATE(:fin) + INTERVAL 1 DAY
  GROUP BY a.client_abonnement_id, a.client_id, a.tarif_id,
           a.client_abonnement_creation, a.client_abonnement_expiration
  HAVING fin_acces > debut_acces
)
SELECT x.jour,
{$actifs}
       COUNT(*)              AS actifs,
       SUM(x.essai)          AS en_essai,
       SUM(1 - x.essai)      AS hors_essai,
{$horsEssai}
FROM (
  SELECT j.jour, a.client_id, a.tarif_id, MIN(a.essai) AS essai
  FROM jours j
  JOIN acces a ON a.debut_acces <= j.jour AND a.fin_acces > j.jour
              AND a.debut_acces + INTERVAL :marge DAY >= j.jour
  GROUP BY j.jour, a.client_id, a.tarif_id
) x
GROUP BY x.jour
ORDER BY x.jour
SQL;

        return $this->lier($sql, $parametres);
    }

    // ------------------------------------------------------------------
    // 6.4 Prélèvements du matin
    // ------------------------------------------------------------------

    /**
     * Prélèvements réussis et échoués avant une heure donnée, pour chaque jour de $debut à $fin (§6.4).
     *
     * Écarts avec le document : dates explicites (veille et jour, heure de Tunis) au lieu de
     * CURDATE() ; filtre d'offre optionnel ; échecs et taux de réussite à NULL pour un jour
     * antérieur à echecs_disponibles_depuis (TIMWE n'enregistrait pas les échecs).
     *
     * @param  string  $heure  'HH:MM' ou 'HH:MM:SS', exclue
     * @param  string|null  $offre  Daily, Weekly, Monthly ; null ou « Toutes » = toutes les offres
     * @return array{0: string, 1: list<mixed>} colonnes : jour, reussis, echoues, montant_tnd, taux_reussite
     */
    public function prelevementsMatin(string $debut, string $fin, string $heure, ?string $offre = null): array
    {
        $parametres = $this->parametresPeriode($debut, $fin);
        $parametres['heure'] = self::heure($heure);
        $parametres['echecs_depuis'] = self::jour((string) $this->config['echecs_disponibles_depuis']);

        $filtreOffre = '';
        if ($offre !== null && $offre !== self::TOUTES) {
            $parametres['offre'] = $this->offre($offre);
            $filtreOffre = "\n  AND offre = :offre";
        }

        $sql = <<<SQL
SELECT jour,
       SUM(type='facturation') AS reussis,
       IF(jour >= :echecs_depuis, SUM(type='echec'), NULL) AS echoues,
       ROUND(SUM(montant), 1)  AS montant_tnd,
       IF(jour >= :echecs_depuis,
          ROUND(100 * SUM(type='facturation') / SUM(type IN ('facturation','echec')), 1), NULL) AS taux_reussite
FROM (
{$this->selectEvenements(true)}
) e
WHERE TIME(moment) < :heure
  AND type IN ('facturation','echec'){$filtreOffre}
GROUP BY jour
ORDER BY jour
SQL;

        return $this->lier($sql, $parametres);
    }

    // ------------------------------------------------------------------
    // 6.5 Conversion après l'essai gratuit
    // ------------------------------------------------------------------

    /**
     * Conversion après essai par jour d'inscription (§6.5).
     *
     * Écart avec le document : le EXISTS corrélé (une lecture de transactions_history par nouvel
     * abonné, par l'index client_id, lignes entières) dépasse le délai de 15 s du réplica dès
     * qu'un lot contient une semaine de campagne. Les facturations sont donc lues UNE fois, par
     * plage de dates (index status + created_at), réduites à (client, jour de facturation), puis
     * jointes aux inscrits. Même résultat : « facturé au moins une fois dans [jour, jour + 8 jours) ».
     * Sans $parOffre : inscrits distincts (jour, client), facturés toutes offres confondues.
     * Avec $parOffre : inscrits de l'offre, facturés dans cette même offre.
     *
     * @return array{0: string, 1: list<mixed>} colonnes : jour, [offre,] inscrits, factures_7j
     */
    public function conversion(string $debut, string $fin, bool $parOffre = false): array
    {
        $parametres = $this->parametresPeriode($debut, $fin);
        $parametres['observation'] = (int) ($this->config['conversion']['fenetre_jours'] ?? 7) + 1;

        $groupe = $parOffre ? 'x.jour, x.offre' : 'x.jour';
        $inscrit = $parOffre ? 'n.jour, n.offre, n.client_id' : 'n.jour, n.client_id';
        $distinct = $parOffre ? 'jour, offre, client_id' : 'jour, client_id';
        $filtreOffre = $parOffre ? "\n              AND offre IS NOT NULL" : '';
        $offreFacturee = $parOffre
            ? ",\n                    CASE WHEN status = 'TIMWE_RENEWED_NOTIF' THEN\n                      "
                .$this->caseOffreProduit('result', 24)
                ."\n                    ELSE\n                      ".$this->caseOffreTarif('tarif_id')
                ."\n                    END AS offre"
            : '';
        $groupeFacture = $parOffre ? 'client_id, DATE(created_at), offre' : 'client_id, DATE(created_at)';
        $memeOffre = $parOffre ? "\n       AND f.offre = n.offre" : '';

        $sql = <<<SQL
SELECT {$groupe},
       COUNT(*) AS inscrits,
       SUM(x.facture) AS factures_7j
FROM (SELECT {$inscrit},
             MAX(f.client_id IS NOT NULL) AS facture
      FROM (SELECT DISTINCT {$distinct}
            FROM (
{$this->selectEvenements(true)}
            ) e
            WHERE type = 'nouveau'{$filtreOffre}) n
      LEFT JOIN (SELECT client_id, DATE(created_at) AS jour_facture{$offreFacturee}
                 FROM transactions_history
                 WHERE status IN ('TIMWE_RENEWED_NOTIF','PLAYHOLDING_NOTIF_RENEWAL','PLAYHOLDING_NOTIF_BILLED')
                   AND created_at >= :debut
                   AND created_at <  :fin + INTERVAL :observation DAY
                   AND client_id IS NOT NULL
                   AND (    (status = 'TIMWE_RENEWED_NOTIF' AND result LIKE '%"DELIVERED"%')
                         OR (status IN ('PLAYHOLDING_NOTIF_RENEWAL','PLAYHOLDING_NOTIF_BILLED')
                             AND created_at >= :migration))
                 GROUP BY {$groupeFacture}) f
        ON f.client_id = n.client_id
       AND f.jour_facture >= n.jour
       AND f.jour_facture <  n.jour + INTERVAL :observation DAY{$memeOffre}
      GROUP BY {$inscrit}) x
GROUP BY {$groupe}
ORDER BY {$groupe}
SQL;

        return $this->lier($sql, $parametres);
    }

    // ------------------------------------------------------------------
    // 6.6 Remises : marchands et catégories
    // ------------------------------------------------------------------

    /**
     * Top des marchands (§6.6). Une remise = un client, une offre, un jour.
     *
     * @return array{0: string, 1: list<mixed>} colonnes : marchand, categorie, remises, clients
     */
    public function marchands(string $debut, string $fin, int $limite = 20): array
    {
        if ($limite < 1) {
            throw new InvalidArgumentException('Le nombre de marchands doit être supérieur à zéro.');
        }

        $sql = <<<SQL
SELECT r.partner_name AS marchand,
       k.partner_category_name AS categorie,
       COUNT(*) AS remises,
       COUNT(DISTINCT u.client_id) AS clients
{$this->fromRemises()}
GROUP BY r.partner_id, r.partner_name, k.partner_category_name
ORDER BY remises DESC, marchand
LIMIT :limite
SQL;

        return $this->lier($sql, $this->parametresPeriode($debut, $fin) + ['limite' => $limite]);
    }

    /**
     * Remises par catégorie (§6.6 « par catégorie »).
     *
     * @return array{0: string, 1: list<mixed>} colonnes : categorie, remises, clients
     */
    public function categories(string $debut, string $fin): array
    {
        $sql = <<<SQL
SELECT k.partner_category_name AS categorie,
       COUNT(*) AS remises,
       COUNT(DISTINCT u.client_id) AS clients
{$this->fromRemises()}
GROUP BY k.partner_category_name
ORDER BY remises DESC, categorie
SQL;

        return $this->lier($sql, $this->parametresPeriode($debut, $fin));
    }

    /**
     * Total des remises utilisées sur la période (carte « remises utilisées », bloc 3).
     * Mêmes jointures que les deux requêtes précédentes : le total est la somme des catégories.
     *
     * @return array{0: string, 1: list<mixed>} colonnes : remises, clients
     */
    public function totalRemises(string $debut, string $fin): array
    {
        $sql = <<<SQL
SELECT COUNT(*) AS remises,
       COUNT(DISTINCT u.client_id) AS clients
{$this->fromRemises()}
SQL;

        return $this->lier($sql, $this->parametresPeriode($debut, $fin));
    }

    // ------------------------------------------------------------------
    // 6.7 Contrôles de la migration
    // ------------------------------------------------------------------

    /**
     * Les six contrôles de la migration (§6.7). Chaque requête rend une seule colonne « total » :
     * un nombre de clients (A à E) ou d'opérations (F). Jamais d'identifiant.
     *
     * @return array<string, array{0: string, 1: list<mixed>}> indexé par A, B, C, D, E, F
     */
    public function controlesMigration(string $debut, string $fin): array
    {
        $parametres = $this->parametresPeriode($debut, $fin);
        $parametres['essai_min'] = (int) $this->config['essai_heures'][0];
        $parametres['confirmation'] = self::CONFIRMATION_MINUTES;
        // Premier jour entièrement géré par Playholding : le lendemain de la migration.
        $parametres['apres_migration'] = CarbonImmutable::parse((string) $this->config['migration_le'], 'UTC')
            ->addDay()->format('Y-m-d');

        $modeles = [];

        $modeles['A'] = <<<'SQL'
SELECT COUNT(DISTINCT client_id) AS total FROM (
  SELECT client_id FROM transactions_history
  WHERE status IN ('PLAYHOLDING_NOTIF_RENEWAL','PLAYHOLDING_NOTIF_BILLED')
    AND created_at >= :migration
    AND created_at >= :debut AND created_at < :fin + INTERVAL 1 DAY
  GROUP BY client_id, tarif_id, DATE(created_at)
  HAVING COUNT(*) > 1) x
SQL;

        $modeles['B'] = <<<'SQL'
SELECT COUNT(DISTINCT f.client_id) AS total
FROM transactions_history f
JOIN transactions_history o
  ON o.client_id = f.client_id AND o.tarif_id = f.tarif_id
 AND o.status = 'PLAYHOLDING_NOTIF_OPTOUT'
 AND o.created_at >= :migration AND o.created_at < f.created_at
WHERE f.status IN ('PLAYHOLDING_NOTIF_RENEWAL','PLAYHOLDING_NOTIF_BILLED')
  AND f.created_at >= :migration
  AND f.created_at >= :debut AND f.created_at < :fin + INTERVAL 1 DAY
  AND NOT EXISTS (SELECT 1 FROM transactions_history n
                  WHERE n.client_id = f.client_id AND n.tarif_id = f.tarif_id
                    AND n.status = 'PLAYHOLDING_NOTIF_NEW_SUBSCRIBER'
                    AND n.created_at > o.created_at AND n.created_at <= f.created_at)
SQL;

        // C et D : les confirmations (PLAYHOLDING_NOTIF_NEW_SUBSCRIBER) sont lues une seule fois, par
        // plage de dates (index status + created_at), puis jointes. Écart avec le document, dont les
        // requêtes relisent transactions_history par client pour chaque ligne : même résultat, mais un
        // coût qui ne croît plus avec le nombre de prélèvements et de demandes depuis la migration.
        $modeles['C'] = <<<'SQL'
SELECT COUNT(DISTINCT f.client_id) AS total
FROM transactions_history f
JOIN (SELECT client_id, tarif_id, created_at
      FROM transactions_history
      WHERE status = 'PLAYHOLDING_NOTIF_NEW_SUBSCRIBER'
        AND created_at >= :migration - INTERVAL :essai_min HOUR
        AND created_at >= :debut - INTERVAL :essai_min HOUR
        AND created_at <  :fin + INTERVAL 1 DAY
        AND client_id IS NOT NULL
        AND JSON_VALUE(result,'$.freeperiod') + 0 > 0
      GROUP BY client_id, tarif_id, created_at) n
  ON n.client_id = f.client_id AND n.tarif_id = f.tarif_id
 AND n.created_at >= f.created_at - INTERVAL :essai_min HOUR AND n.created_at < f.created_at
WHERE f.status = 'PLAYHOLDING_NOTIF_RENEWAL'
  AND f.created_at >= :migration
  AND f.created_at >= :debut AND f.created_at < :fin + INTERVAL 1 DAY
SQL;

        $modeles['D'] = <<<'SQL'
SELECT COUNT(DISTINCT s.client_id) AS total
FROM transactions_history s
LEFT JOIN (SELECT client_id, created_at
           FROM transactions_history
           WHERE status = 'PLAYHOLDING_NOTIF_NEW_SUBSCRIBER'
             AND created_at >= :migration - INTERVAL :confirmation MINUTE
             AND created_at >= :debut - INTERVAL :confirmation MINUTE
             AND client_id IS NOT NULL
           GROUP BY client_id, created_at) n
  ON n.client_id = s.client_id
 AND n.created_at >= s.created_at - INTERVAL :confirmation MINUTE
WHERE s.status = 'PLAYHOLDING_REQUEST_SUBSCRIPTION'
  AND s.result LIKE '%HE_DIRECTSUB_SUCCESS%'
  AND s.created_at >= :migration
  AND s.created_at >= :debut AND s.created_at < :fin + INTERVAL 1 DAY
  AND n.client_id IS NULL
SQL;

        $modeles['E'] = <<<SQL
SELECT COUNT(DISTINCT n.client_id) AS total
FROM transactions_history n
WHERE n.status = 'PLAYHOLDING_NOTIF_NEW_SUBSCRIBER'
  AND n.created_at >= :migration
  AND n.created_at >= :debut AND n.created_at < :fin + INTERVAL 1 DAY
  AND NOT EXISTS (SELECT 1 FROM client_abonnement a
                  WHERE a.client_id = n.client_id AND a.tarif_id IN ({$this->listeTarifs()})
                    AND a.client_abonnement_expiration > n.created_at)
SQL;

        $modeles['F'] = <<<'SQL'
SELECT COUNT(*) AS total FROM transactions_history
WHERE status IN ('TIMWE_RENEWED_NOTIF','TIMWE_REQUEST_SUBSCRIPTION')
  AND created_at >= :apres_migration
  AND created_at >= :debut AND created_at < :fin + INTERVAL 1 DAY
SQL;

        $requetes = [];
        foreach ($modeles as $code => $modele) {
            $requetes[$code] = $this->lier($modele, $parametres);
        }

        return $requetes;
    }

    // ------------------------------------------------------------------
    // Fraîcheur de la source
    // ------------------------------------------------------------------

    /**
     * Horodatage de la dernière ligne reçue dans transactions_history, tous statuts confondus.
     * Lu par la clé primaire (il n'y a pas d'index sur created_at seul) : sert à savoir si une
     * journée est entièrement arrivée avant de la figer.
     *
     * @return array{0: string, 1: list<mixed>} colonne : derniere_activite
     */
    public function derniereActivite(): array
    {
        $sql = <<<'SQL'
SELECT MAX(created_at) AS derniere_activite
FROM (SELECT created_at FROM transactions_history
      ORDER BY transaction_history_id DESC LIMIT 50) t
SQL;

        return [$sql, []];
    }

    // ------------------------------------------------------------------
    // Outils
    // ------------------------------------------------------------------

    /**
     * Noms des offres configurées, dans l'ordre de la configuration.
     *
     * @return list<string> ex. ['Daily', 'Weekly', 'Monthly']
     */
    public function offres(): array
    {
        return array_map('strval', array_keys($this->config['offres']));
    }

    /**
     * Préfixe des colonnes d'une offre dans actifsParJour() : « Daily » => « daily ».
     */
    public static function colonneOffre(string $offre): string
    {
        return preg_replace('/[^a-z0-9]+/', '_', strtolower($offre));
    }

    /**
     * Remplace chaque « ? » par sa valeur en littéral SQL : le résultat peut être collé tel quel
     * dans une console SQL. Réservé à l'affichage et à la vue ; l'exécution passe par les liaisons.
     *
     * @param  list<mixed>  $liaisons
     */
    public static function interpoler(string $sql, array $liaisons): string
    {
        $morceaux = explode('?', $sql);
        if (count($morceaux) - 1 !== count($liaisons)) {
            throw new LogicException('Le nombre de paramètres ne correspond pas au SQL.');
        }

        $resultat = array_shift($morceaux);
        foreach (array_values($liaisons) as $i => $valeur) {
            $resultat .= self::litteral($valeur).$morceaux[$i];
        }

        return $resultat;
    }

    /**
     * Littéral SQL d'une valeur : NULL, nombre tel quel, chaîne entre apostrophes et échappée.
     *
     * @param  mixed  $valeur
     */
    public static function litteral($valeur): string
    {
        if ($valeur === null) {
            return 'NULL';
        }
        if (is_bool($valeur)) {
            return $valeur ? '1' : '0';
        }
        if (is_int($valeur)) {
            return (string) $valeur;
        }
        if (is_float($valeur)) {
            return rtrim(rtrim(sprintf('%.6F', $valeur), '0'), '.');
        }

        return "'".str_replace(['\\', "'"], ['\\\\', "''"], (string) $valeur)."'";
    }

    /**
     * Contrôle une date AAAA-MM-JJ.
     *
     * @throws InvalidArgumentException
     */
    public static function jour(string $date): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException("Date invalide : « {$date} » (format attendu : AAAA-MM-JJ).");
        }

        return $date;
    }

    /**
     * Contrôle une heure HH:MM ou HH:MM:SS et la rend au format HH:MM:SS.
     *
     * @throws InvalidArgumentException
     */
    public static function heure(string $heure): string
    {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', $heure, $m) !== 1) {
            throw new InvalidArgumentException("Heure invalide : « {$heure} » (format attendu : HH:MM).");
        }

        return sprintf('%s:%s:%s', $m[1], $m[2], $m[3] ?? '00');
    }

    /**
     * Contrôle le nom d'une offre configurée.
     *
     * @throws InvalidArgumentException
     */
    public function offre(string $offre): string
    {
        if (! in_array($offre, $this->offres(), true)) {
            throw new InvalidArgumentException(
                "Offre inconnue : « {$offre} ». Valeurs possibles : ".implode(', ', $this->offres()).'.'
            );
        }

        return $offre;
    }

    // ------------------------------------------------------------------
    // Construction
    // ------------------------------------------------------------------

    /**
     * SELECT de la vue op_evenements (§6.1) : un événement par ligne, les deux systèmes de facturation.
     * Avec $periode, le filtre de dates est posé directement sur created_at, à l'intérieur.
     */
    private function selectEvenements(bool $periode): string
    {
        $evenements = <<<'SQL'
(status = 'TIMWE_REQUEST_SUBSCRIPTION'   AND result LIKE '%OPTIN_ACTIVE%')
   OR (status = 'TIMWE_RENEWED_NOTIF'          AND result LIKE '%"DELIVERED"%')
   OR (status = 'TIMWE_REQUEST_UNSUBSCRIPTION' AND result LIKE '%OPTOUT_%')
   OR (status = 'TIMWE_OPTOUT_NOTIF'           AND client_id IS NOT NULL)
   OR (status = 'PLAYHOLDING_REQUEST_SUBSCRIPTION' AND result LIKE '%HE_DIRECTSUB_SUCCESS%'
       AND created_at >= :migration)
   OR (status IN ('PLAYHOLDING_NOTIF_RENEWAL','PLAYHOLDING_NOTIF_BILLED',
                  'PLAYHOLDING_NOTIF_CHARGE_FAILED','PLAYHOLDING_NOTIF_OPTOUT')
       AND created_at >= :migration)
SQL;

        $where = $periode
            ? "created_at >= :debut AND created_at < :fin + INTERVAL 1 DAY\n  AND (  {$evenements})"
            : $evenements;

        return <<<SQL
SELECT
  created_at       AS moment,
  DATE(created_at) AS jour,
  HOUR(created_at) AS heure,
  client_id,
  CASE
    WHEN status IN ('TIMWE_REQUEST_SUBSCRIPTION','PLAYHOLDING_REQUEST_SUBSCRIPTION') THEN 'nouveau'
    WHEN status IN ('TIMWE_RENEWED_NOTIF','PLAYHOLDING_NOTIF_RENEWAL','PLAYHOLDING_NOTIF_BILLED') THEN 'facturation'
    WHEN status = 'PLAYHOLDING_NOTIF_CHARGE_FAILED' THEN 'echec'
    ELSE 'desabonnement'
  END AS type,
  CASE
    WHEN status IN ('TIMWE_RENEWED_NOTIF','TIMWE_OPTOUT_NOTIF') THEN
      {$this->caseOffreProduit('result', 8)}
    ELSE
      {$this->caseOffreTarif('tarif_id')}
  END AS offre,
  CASE
    WHEN status = 'TIMWE_RENEWED_NOTIF' THEN JSON_VALUE(result,'$.totalCharged') / 1000
    WHEN status IN ('PLAYHOLDING_NOTIF_RENEWAL','PLAYHOLDING_NOTIF_BILLED') THEN JSON_VALUE(result,'$.Amount') + 0
    ELSE 0
  END AS montant
FROM transactions_history
WHERE {$where}
SQL;
    }

    /**
     * Offre lue dans le productId des notifications TIMWE (le tarif_id y est souvent faux).
     */
    private function caseOffreProduit(string $colonne, int $retrait): string
    {
        $lignes = [];
        foreach ($this->offres() as $i => $offre) {
            $quand = [];
            foreach (array_values((array) $this->config['offres'][$offre]['product_ids']) as $j => $produit) {
                $quand[] = "WHEN :produit_{$i}_{$j} THEN :offre_{$i}";
            }
            $lignes[] = implode(' ', $quand);
        }

        return "CASE JSON_VALUE({$colonne},'$.productId')\n"
            .str_repeat(' ', $retrait).implode("\n".str_repeat(' ', $retrait), $lignes).' END';
    }

    /**
     * Offre lue dans tarif_id (demandes d'abonnement et d'arrêt, notifications Playholding).
     */
    private function caseOffreTarif(string $colonne): string
    {
        $quand = [];
        foreach ($this->offres() as $i => $offre) {
            $quand[] = "WHEN :tarif_{$i} THEN :offre_{$i}";
        }

        return "CASE {$colonne} ".implode(' ', $quand).' END';
    }

    /**
     * Liste des tarif_id des offres, pour un IN (...).
     */
    private function listeTarifs(): string
    {
        $noms = [];
        foreach ($this->offres() as $i => $offre) {
            $noms[] = ":tarif_{$i}";
        }

        return implode(',', $noms);
    }

    /**
     * FROM commun aux requêtes de remises (§6.6) : boutique 16 uniquement,
     * un seul scan compté par client, offre partenaire et jour.
     */
    private function fromRemises(): string
    {
        return <<<'SQL'
FROM (SELECT DISTINCT DATE(h.time) AS jour, h.client_id, h.promotion_id
      FROM history h
      JOIN client c ON c.client_id = h.client_id
      WHERE c.client_store = :boutique
        AND h.time >= :debut AND h.time < :fin + INTERVAL 1 DAY) u
JOIN promotion p        ON p.promotion_id = u.promotion_id
JOIN partner r          ON r.partner_id = p.partner_id
JOIN partner_category k ON k.partner_category_id = r.partner_category_id
SQL;
    }

    /**
     * Paramètres nommés tirés de la configuration.
     *
     * @return array<string, mixed>
     */
    private function parametres(): array
    {
        $parametres = [
            'boutique' => (int) $this->config['boutique_id'],
            'migration' => (string) $this->config['migration_le'],
            'marge' => (int) $this->config['marge_actifs_jours'],
            'essai_min' => (int) $this->config['essai_heures'][0],
            'essai_max' => (int) $this->config['essai_heures'][1],
            'arrets_timwe_avant' => self::ARRETS_TIMWE_NOTIF_AVANT,
        ];

        foreach ($this->offres() as $i => $offre) {
            $parametres["offre_{$i}"] = $offre;
            $parametres["tarif_{$i}"] = (int) $this->config['offres'][$offre]['tarif_id'];
            foreach (array_values((array) $this->config['offres'][$offre]['product_ids']) as $j => $produit) {
                $parametres["produit_{$i}_{$j}"] = (string) $produit;
            }
        }

        return $parametres;
    }

    /**
     * Paramètres de la configuration + période contrôlée (deux dates incluses).
     *
     * @return array<string, mixed>
     */
    private function parametresPeriode(string $debut, string $fin): array
    {
        $debut = self::jour($debut);
        $fin = self::jour($fin);
        if ($debut > $fin) {
            throw new InvalidArgumentException('La date de début doit précéder ou égaler la date de fin.');
        }

        return ['debut' => $debut, 'fin' => $fin] + $this->parametres();
    }

    /**
     * Remplace les paramètres nommés (:debut, :fin, ...) par des « ? » et rend les valeurs dans l'ordre.
     * Un même nom peut apparaître plusieurs fois (PDO ne le permet pas sans émulation).
     *
     * @param  array<string, mixed>  $parametres
     * @return array{0: string, 1: list<mixed>}
     */
    private function lier(string $modele, array $parametres): array
    {
        if (strpos($modele, '?') !== false) {
            throw new LogicException('Un modèle SQL ne doit pas contenir de « ? ».');
        }

        $liaisons = [];
        $sql = preg_replace_callback(
            '/(?<![:\w]):([a-z][a-z0-9_]*)/',
            static function (array $m) use ($parametres, &$liaisons): string {
                if (! array_key_exists($m[1], $parametres)) {
                    throw new LogicException("Paramètre SQL inconnu : {$m[1]}.");
                }
                $liaisons[] = $parametres[$m[1]];

                return '?';
            },
            $modele
        );

        return [$sql, $liaisons];
    }
}
