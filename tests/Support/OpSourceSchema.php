<?php

namespace Tests\Support;

use Database\Seeders\Support\OpSchemaDemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Jeu d'essai du dashboard Ooredoo Privilèges : tables source minimales (mêmes noms et types
 * de colonnes que la base clubprivileges) + tables op_* créées par nos migrations, et
 * fonctions d'insertion d'événements.
 *
 * SÉCURITÉ : ces fonctions créent et suppriment des tables. Elles refusent toute base dont le
 * nom ne se termine pas par « _test » — un .env pointé sur la production ne risque rien.
 * Les numéros de téléphone écrits dans les « result » sont fictifs.
 */
final class OpSourceSchema
{
    public const TARIF_DAILY = 120;

    public const TARIF_WEEKLY = 119;

    public const TARIF_MONTHLY = 55;

    public const PRODUIT_DAILY = 32878;

    public const PRODUIT_WEEKLY = 32879;

    public const PRODUIT_MONTHLY = 27026;

    public const PRODUIT_MONTHLY_BIS = 31251;

    /** Tables source recréées par creer(). */
    public const TABLES_SOURCE = [
        'transactions_history', 'client_abonnement', 'history', 'promotion',
        'partner', 'partner_category', 'client',
    ];

    private static int $sequence = 0;

    // ------------------------------------------------------------------
    // Garde-fou et création
    // ------------------------------------------------------------------

    /**
     * Raison pour laquelle les tests d'intégration ne doivent pas tourner, ou null si tout va bien.
     * Contrôle la connexion par défaut ET la connexion source.
     */
    public static function raisonRefus(): ?string
    {
        try {
            $source = config('ooredoo_privileges.connexion_source') ?: null;
            foreach (array_unique([DB::getDefaultConnection(), $source ?? DB::getDefaultConnection()]) as $nom) {
                $connexion = DB::connection($nom);
                $base = (string) $connexion->getDatabaseName();

                if (! in_array($connexion->getDriverName(), ['mysql', 'mariadb'], true)) {
                    return "la connexion « {$nom} » n'est pas MySQL/MariaDB";
                }
                if (substr($base, -5) !== '_test') {
                    return "la base « {$base} » (connexion « {$nom} ») ne se termine pas par « _test »";
                }
                // Contrôle sur la base réellement ouverte, pas seulement sur la configuration.
                $ouverte = (string) ($connexion->selectOne('SELECT DATABASE() AS base')->base ?? '');
                if (substr($ouverte, -5) !== '_test') {
                    return "la base ouverte « {$ouverte} » (connexion « {$nom} ») ne se termine pas par « _test »";
                }
            }
        } catch (Throwable $e) {
            return 'base de test injoignable : '.$e->getMessage();
        }

        return null;
    }

    /**
     * (Re)crée les tables source et les tables op_* (migrations 2026_12_24_*). Destructif.
     *
     * @throws RuntimeException si la base n'est pas une base de test
     */
    public static function creer(): void
    {
        self::exigerBaseDeTest();

        Schema::disableForeignKeyConstraints();
        foreach (self::TABLES_SOURCE as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        // Définitions partagées avec le jeu de démonstration (database/seeders/Support/OpSchemaDemo).
        OpSchemaDemo::creerTablesSource();

        // Tables op_* : nos migrations, exécutées telles quelles (down puis up).
        foreach (self::migrations() as $fichier) {
            $migration = require $fichier;
            $migration->down();
            $migration->up();
        }
    }

    /**
     * Vide toutes les tables du jeu d'essai (source et résultats).
     */
    public static function vider(): void
    {
        self::exigerBaseDeTest();

        foreach (array_merge(self::TABLES_SOURCE, ['op_kpi_jour', 'op_nouveaux_heure', 'op_conversion_jour']) as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->truncate();
            }
        }
    }

    /**
     * Migrations du dashboard, dans l'ordre.
     *
     * @return list<string> chemins absolus
     */
    public static function migrations(): array
    {
        $fichiers = glob(database_path('migrations/2026_12_24_*.php')) ?: [];
        sort($fichiers);

        return $fichiers;
    }

    // ------------------------------------------------------------------
    // Clients et abonnements
    // ------------------------------------------------------------------

    /**
     * Crée un client (boutique 16 par défaut).
     */
    public static function client(int $id, int $boutique = 16): int
    {
        DB::table('client')->insert([
            'client_id' => $id,
            'client_store' => $boutique,
            'client_telephone' => '216000'.str_pad((string) $id, 5, '0', STR_PAD_LEFT),
        ]);

        return $id;
    }

    /**
     * Accès au service (ligne client_abonnement). Sans $expiration : essai gratuit de 72 heures.
     */
    public static function abonnement(int $client, int $tarif, string $creation, ?string $expiration = null): int
    {
        $expiration = $expiration ?? date('Y-m-d H:i:s', strtotime($creation.' UTC +72 hours'));

        return (int) DB::table('client_abonnement')->insertGetId([
            'client_id' => $client,
            'tarif_id' => $tarif,
            'client_abonnement_creation' => $creation,
            'client_abonnement_expiration' => $expiration,
            'created_at' => $creation,
        ]);
    }

    /**
     * Accès sans date de fin (cas réel : expiration NULL).
     */
    public static function abonnementSansFin(int $client, int $tarif, string $creation): int
    {
        return (int) DB::table('client_abonnement')->insertGetId([
            'client_id' => $client,
            'tarif_id' => $tarif,
            'client_abonnement_creation' => $creation,
            'client_abonnement_expiration' => null,
            'created_at' => $creation,
        ]);
    }

    // ------------------------------------------------------------------
    // Événements TIMWE (avant le 23/12/2026 à 16 h)
    // ------------------------------------------------------------------

    /** Demande d'abonnement TIMWE acceptée (OPTIN_ACTIVE). */
    public static function nouveauTimwe(int $client, int $tarif, string $moment): int
    {
        return self::transaction('TIMWE_REQUEST_SUBSCRIPTION', $client, $tarif, $moment, [
            'message' => 'OK', 'inError' => false, 'requestId' => self::uuid(), 'code' => 'SUCCESS',
            'responseData' => ['subscriptionResult' => 'OPTIN_ACTIVE_WAIT_CHARGING'],
        ]);
    }

    /** Demande d'abonnement TIMWE refusée : ne doit pas compter. */
    public static function nouveauTimweRefuse(int $client, int $tarif, string $moment): int
    {
        return self::transaction('TIMWE_REQUEST_SUBSCRIPTION', $client, $tarif, $moment, [
            'message' => 'KO', 'inError' => true, 'requestId' => self::uuid(), 'code' => 'ERROR',
            'responseData' => ['subscriptionResult' => 'OPTIN_ALREADY_PENDING'],
        ]);
    }

    /**
     * Facturation TIMWE réussie. L'offre se lit dans productId ; le montant est en millimes.
     * Le tarif_id est souvent faux ou absent sur ces notifications : il est libre ici.
     */
    public static function facturationTimwe(int $client, int $produit, int $millimes, string $moment, ?int $tarif = null): int
    {
        return self::transaction('TIMWE_RENEWED_NOTIF', $client, $tarif, $moment, [
            'productId' => $produit, 'pricepointId' => 1, 'mcc' => '605', 'mnc' => '01',
            'msisdn' => '21600000000', 'totalCharged' => $millimes, 'mnoDeliveryCode' => 'DELIVERED',
            'transactionUUID' => self::uuid(),
        ]);
    }

    /** Notification de renouvellement TIMWE non livrée : ne doit pas compter. */
    public static function facturationTimweNonLivree(int $client, int $produit, string $moment): int
    {
        return self::transaction('TIMWE_RENEWED_NOTIF', $client, null, $moment, [
            'productId' => $produit, 'msisdn' => '21600000000', 'totalCharged' => 0,
            'mnoDeliveryCode' => 'FAILED', 'transactionUUID' => self::uuid(),
        ]);
    }

    /** Demande d'arrêt TIMWE acceptée (OPTOUT_). */
    public static function desabonnementTimwe(int $client, int $tarif, string $moment): int
    {
        return self::transaction('TIMWE_REQUEST_UNSUBSCRIPTION', $client, $tarif, $moment, [
            'message' => 'OK', 'inError' => false, 'requestId' => self::uuid(), 'code' => 'SUCCESS',
            'responseData' => ['subscriptionResult' => 'OPTOUT_CANCELED_SUCCESS'], 'tarif_id' => $tarif,
        ]);
    }

    /** Notification d'arrêt TIMWE (tarif_id absent, offre dans productId). $client null = non rattachée. */
    public static function desabonnementTimweNotif(?int $client, int $produit, string $moment): int
    {
        return self::transaction('TIMWE_OPTOUT_NOTIF', $client, null, $moment, [
            'productId' => $produit, 'mcc' => '605', 'mnc' => '01', 'msisdn' => '21600000000',
            'transactionUUID' => self::uuid(), 'entryChannel' => 'SMS',
        ]);
    }

    // ------------------------------------------------------------------
    // Événements Playholding (depuis le 23/12/2026 à 16 h)
    // ------------------------------------------------------------------

    /** Demande d'abonnement Playholding acceptée (HE_DIRECTSUB_SUCCESS). */
    public static function nouveauPlayholding(int $client, int $tarif, string $moment): int
    {
        return self::transaction('PLAYHOLDING_REQUEST_SUBSCRIPTION', $client, $tarif, $moment, [
            'billing_key' => 'k', 'request_body' => ['serviceId' => 1],
            'response' => ['status' => 'HE_DIRECTSUB_SUCCESS'],
        ]);
    }

    /** Demande d'abonnement Playholding refusée : ne doit pas compter. */
    public static function nouveauPlayholdingRefuse(int $client, int $tarif, string $moment): int
    {
        return self::transaction('PLAYHOLDING_REQUEST_SUBSCRIPTION', $client, $tarif, $moment, [
            'billing_key' => 'k', 'request_body' => ['serviceId' => 1],
            'response' => ['status' => 'HE_DIRECTSUB_FAILED'],
        ]);
    }

    /** Confirmation Playholding d'un nouvel abonné ($essaiJours > 0 : essai gratuit). */
    public static function confirmationPlayholding(int $client, int $tarif, string $moment, int $essaiJours = 3): int
    {
        return self::transaction('PLAYHOLDING_NOTIF_NEW_SUBSCRIBER', $client, $tarif, $moment, [
            'username' => 'u', 'requestid' => self::uuid(), 'msisdn' => '21600000000',
            'actionType' => 'NEW_SUBSCRIBER', 'serviceId' => '1', 'Channel' => 'WEB',
            'freeperiod' => (string) $essaiJours,
        ]);
    }

    /**
     * Facturation Playholding réussie. Le montant est en dinars (chaîne, comme en production).
     *
     * @param  string  $statut  PLAYHOLDING_NOTIF_RENEWAL ou PLAYHOLDING_NOTIF_BILLED
     */
    public static function facturationPlayholding(
        int $client,
        int $tarif,
        float $dinars,
        string $moment,
        string $statut = 'PLAYHOLDING_NOTIF_RENEWAL'
    ): int {
        return self::transaction($statut, $client, $tarif, $moment, [
            'username' => 'u', 'requestid' => self::uuid(), 'msisdn' => '21600000000',
            'actionType' => 'RENEWAL', 'serviceId' => '1',
            'Amount' => number_format($dinars, 3, '.', ''), 'creditTransactionId' => self::uuid(), 'status' => 'SUCCESS',
        ]);
    }

    /** Prélèvement Playholding échoué. */
    public static function echec(int $client, int $tarif, string $moment): int
    {
        return self::transaction('PLAYHOLDING_NOTIF_CHARGE_FAILED', $client, $tarif, $moment, [
            'username' => 'u', 'requestid' => self::uuid(), 'msisdn' => '21600000000',
            'actionType' => 'CHARGE_FAILED', 'serviceId' => '1', 'status' => 'INSUFFICIENT_BALANCE',
        ]);
    }

    /** Arrêt d'abonnement notifié par Playholding. */
    public static function desabonnementPlayholding(int $client, int $tarif, string $moment): int
    {
        return self::transaction('PLAYHOLDING_NOTIF_OPTOUT', $client, $tarif, $moment, [
            'username' => 'u', 'requestid' => self::uuid(), 'msisdn' => '21600000000',
            'actionType' => 'OPTOUT', 'serviceId' => '1', 'Channel' => 'SMS',
        ]);
    }

    /**
     * Demande d'arrêt envoyée par l'application pour les autres offres à chaque nouvel
     * abonnement : ne doit JAMAIS compter comme un désabonnement.
     */
    public static function demandeArretPlayholding(int $client, int $tarif, string $moment): int
    {
        return self::transaction('PLAYHOLDING_REQUEST_UNSUBSCRIPTION', $client, $tarif, $moment, [
            'billing_key' => 'k', 'request_body' => ['serviceId' => 1],
            'response' => ['status' => 'SUBSCRIBER_NOT_FOUND'],
        ]);
    }

    /** Suppression d'abonnement par l'application (arrêt d'accès, §6.3). */
    public static function suppressionAbonnement(int $client, ?int $tarif, string $moment): int
    {
        return self::transaction('REMOVED_SUBSCRIPTION', $client, $tarif, $moment, ['message' => 'removed']);
    }

    /**
     * Ligne quelconque sans rapport avec le dashboard : sert à dire « la source a reçu des
     * données jusqu'à ce moment » (contrôle de fraîcheur de l'enregistrement nocturne).
     */
    public static function activite(string $moment): int
    {
        return self::transaction('AUTRE_OPERATION', null, null, $moment, ['message' => 'activite']);
    }

    /**
     * Ligne brute de transactions_history.
     *
     * @param  array<string, mixed>|string|null  $result  tableau encodé en JSON, ou texte brut
     */
    public static function transaction(string $statut, ?int $client, ?int $tarif, string $moment, $result = null): int
    {
        return (int) DB::table('transactions_history')->insertGetId([
            'client_id' => $client,
            'tarif_id' => $tarif,
            'reference' => 'ref-'.(++self::$sequence),
            'status' => $statut,
            'result' => is_array($result) ? json_encode($result) : $result,
            'created_at' => $moment,
            'updated_at' => $moment,
        ]);
    }

    // ------------------------------------------------------------------
    // Remises (usage)
    // ------------------------------------------------------------------

    public static function categorie(int $id, string $nom): int
    {
        DB::table('partner_category')->insert(['partner_category_id' => $id, 'partner_category_name' => $nom]);

        return $id;
    }

    public static function marchand(int $id, string $nom, ?int $categorie): int
    {
        DB::table('partner')->insert([
            'partner_id' => $id, 'partner_name' => $nom, 'partner_category_id' => $categorie,
        ]);

        return $id;
    }

    /** Offre d'un marchand (promotion). */
    public static function promotion(int $id, int $marchand): int
    {
        DB::table('promotion')->insert(['promotion_id' => $id, 'partner_id' => $marchand]);

        return $id;
    }

    /** Scan d'une offre par un client (ligne history). */
    public static function remise(int $client, int $promotion, string $moment): int
    {
        return (int) DB::table('history')->insertGetId([
            'client_id' => $client,
            'promotion_id' => $promotion,
            'time' => $moment,
            'client_telephone' => '21600000000',
        ]);
    }

    // ------------------------------------------------------------------

    private static function exigerBaseDeTest(): void
    {
        $raison = self::raisonRefus();
        if ($raison !== null) {
            throw new RuntimeException("Jeu d'essai Ooredoo Privilèges refusé : {$raison}.");
        }
    }

    private static function uuid(): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', ++self::$sequence);
    }
}
