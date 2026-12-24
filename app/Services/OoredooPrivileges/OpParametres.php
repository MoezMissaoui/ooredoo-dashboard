<?php

namespace App\Services\OoredooPrivileges;

use App\Models\OpCommunication;
use App\Models\OpParametre;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Réglages du dashboard Ooredoo Privilèges modifiables sans toucher au code :
 * seuils d'alerte (cahier des charges §2) et dates de communication (bloc 10).
 *
 * Seuils : la table op_parametres (clé « seuils ») l'emporte sur config('ooredoo_privileges.seuils'),
 * elle-même complétée par les seuils du cahier des charges. Tant que les tables n'existent pas
 * (migration non passée) ou si la base est indisponible, les valeurs de la configuration servent
 * de repli : la lecture ne lève jamais d'exception.
 *
 * Aucune donnée personnelle ici : uniquement des réglages et l'identifiant du compte qui les modifie.
 */
class OpParametres
{
    public const CLE_SEUILS = 'seuils';

    /** Cache court des réglages, vidé à chaque écriture. */
    public const CACHE_CLE = 'ooredoo_privileges:parametres';

    public const CACHE_TTL = 60;

    /** Borne haute d'un seuil (en % ou en points) : au-delà, c'est une erreur de saisie. */
    public const SEUIL_MAX = 1000;

    public const LIBELLE_MAX = 150;

    private const CACHE_CLE_ERREUR = 'ooredoo_privileges:parametres:erreur';

    /** @var array<string,mixed>|null Réglages déjà lus par cette instance */
    private ?array $memo = null;

    // ----- Seuils d'alerte -----

    /**
     * Seuils en vigueur pour les 5 indicateurs prioritaires, dans l'ordre du cahier des charges.
     *
     * @return array<string,array{sens:string,seuil:int|float,unite:string,niveau:string}>
     */
    public function seuils(): array
    {
        $enregistres = $this->lire(self::CLE_SEUILS);

        return self::fusionner($this->seuilsParDefaut(), is_array($enregistres) ? $enregistres : []);
    }

    /**
     * Seuils de la configuration (sans la table), complétés par ceux du cahier des charges.
     *
     * @return array<string,array{sens:string,seuil:int|float,unite:string,niveau:string}>
     */
    public function seuilsParDefaut(): array
    {
        $configuration = self::configuration('seuils');

        return self::fusionner(OpIndicateurs::SEUILS_DEFAUT, is_array($configuration) ? $configuration : []);
    }

    /**
     * Indique si des seuils personnalisés sont enregistrés dans la table.
     */
    public function seuilsPersonnalises(): bool
    {
        return is_array($this->lire(self::CLE_SEUILS));
    }

    /**
     * Contrôle une modification de seuils et rend les seuils complets qui en résultent.
     *
     * La modification peut être partielle : seuls les indicateurs et les champs fournis changent.
     * Champs modifiables : sens (baisse|hausse), seuil (nombre >= 0), niveau (alerte|surveiller).
     * L'unité n'est pas modifiable : points pour le taux de facturation, % pour les nombres.
     *
     * @param  array<string,mixed>  $seuils  Exemple : ['nouveaux' => ['seuil' => 25]]
     * @param  array<string,array<string,mixed>>|null  $base  Seuils en vigueur ; null = cahier des charges
     * @return array<string,array{sens:string,seuil:int|float,unite:string,niveau:string}>
     *
     * @throws OpParametresInvalidesException
     */
    public static function validerSeuils(array $seuils, ?array $base = null): array
    {
        $resultat = OpIndicateurs::normaliserSeuils($base);
        $erreurs = [];

        if ($seuils === []) {
            $erreurs['seuils'][] = 'Aucun seuil à enregistrer.';
        }

        foreach ($seuils as $cle => $seuil) {
            if (! is_string($cle) || ! isset(OpIndicateurs::SEUILS_DEFAUT[$cle])) {
                $erreurs['seuils'][] = 'Indicateur inconnu : '.self::apercu($cle)
                    .'. Indicateurs possibles : '.implode(', ', OpIndicateurs::INDICATEURS).'.';

                continue;
            }

            $libelle = OpIndicateurs::LIBELLES[$cle];
            if (! is_array($seuil)) {
                $erreurs[$cle][] = $libelle.' : un seuil se définit par un sens, une valeur et un niveau.';

                continue;
            }

            if (array_key_exists('sens', $seuil)) {
                $sens = self::champValide('sens', $seuil['sens']);
                if ($sens === null) {
                    $erreurs[$cle.'.sens'][] = $libelle.' : le sens doit être « baisse » ou « hausse ».';
                } else {
                    $resultat[$cle]['sens'] = $sens;
                }
            }

            if (array_key_exists('seuil', $seuil)) {
                $limite = self::champValide('seuil', $seuil['seuil']);
                if ($limite === null) {
                    $erreurs[$cle.'.seuil'][] = $libelle.' : le seuil doit être un nombre compris entre 0 et '
                        .self::SEUIL_MAX.'.';
                } else {
                    $resultat[$cle]['seuil'] = $limite;
                }
            }

            if (array_key_exists('niveau', $seuil)) {
                $niveau = self::champValide('niveau', $seuil['niveau']);
                if ($niveau === null) {
                    $erreurs[$cle.'.niveau'][] = $libelle.' : le niveau doit être « alerte » ou « surveiller ».';
                } else {
                    $resultat[$cle]['niveau'] = $niveau;
                }
            }
        }

        if ($erreurs !== []) {
            throw new OpParametresInvalidesException($erreurs);
        }

        return $resultat;
    }

    /**
     * Valide puis enregistre une modification (éventuellement partielle) des seuils.
     *
     * @param  array<string,mixed>  $seuils  Exemple : ['desabonnes' => ['seuil' => 40, 'niveau' => 'alerte']]
     * @param  int|null  $utilisateurId  Compte du dashboard à l'origine de la modification
     * @return array<string,array{sens:string,seuil:int|float,unite:string,niveau:string}> Seuils en vigueur après enregistrement
     *
     * @throws OpParametresInvalidesException
     */
    public function enregistrerSeuils(array $seuils, ?int $utilisateurId = null): array
    {
        $valides = self::validerSeuils($seuils, $this->seuils());
        $this->ecrire(self::CLE_SEUILS, $valides, $utilisateurId);

        return $valides;
    }

    /**
     * Supprime les seuils personnalisés : retour aux seuils de la configuration.
     *
     * @return array<string,array{sens:string,seuil:int|float,unite:string,niveau:string}>
     */
    public function reinitialiserSeuils(): array
    {
        $this->supprimer(self::CLE_SEUILS);

        return $this->seuils();
    }

    // ----- Réglages génériques (table op_parametres) -----

    /**
     * Valeur d'un réglage enregistré dans la table ; $defaut si absent ou si la table n'existe pas.
     *
     * @param  mixed  $defaut
     * @return mixed
     */
    public function lire(string $cle, $defaut = null)
    {
        $valeurs = $this->valeurs();

        return array_key_exists($cle, $valeurs) && $valeurs[$cle] !== null ? $valeurs[$cle] : $defaut;
    }

    /**
     * Enregistre un réglage (création ou remplacement) et vide le cache.
     *
     * @param  mixed  $valeur  Toute valeur encodable en JSON
     */
    public function ecrire(string $cle, $valeur, ?int $utilisateurId = null): void
    {
        OpParametre::query()->updateOrCreate(
            ['cle' => $cle],
            ['valeur' => $valeur, 'updated_by' => $utilisateurId]
        );
        $this->viderCache();
    }

    /**
     * Supprime un réglage et vide le cache.
     */
    public function supprimer(string $cle): void
    {
        OpParametre::query()->where('cle', $cle)->delete();
        $this->viderCache();
    }

    /**
     * Oublie les réglages mis en cache (à appeler après toute écriture directe dans la table).
     */
    public function viderCache(): void
    {
        $this->memo = null;
        try {
            Cache::forget(self::CACHE_CLE);
        } catch (Throwable $e) {
            // Cache indisponible : la prochaine lecture ira en base.
        }
    }

    // ----- Dates de communication (table op_communications) -----

    /**
     * Dates de communication, triées par date et heure, éventuellement limitées à un intervalle
     * de jours (bornes incluses). Si la table n'existe pas encore, rend les repères de la
     * configuration (id null : non modifiables).
     *
     * @param  string|null  $debut  AAAA-MM-JJ
     * @param  string|null  $fin  AAAA-MM-JJ
     * @return list<array{id:int|null,date:string,heure:string,libelle:string}>
     */
    public function communications(?string $debut = null, ?string $fin = null): array
    {
        try {
            $requete = OpCommunication::query()->orderBy('date')->orderBy('heure')->orderBy('id');
            if ($debut !== null) {
                $requete->where('date', '>=', $debut);
            }
            if ($fin !== null) {
                $requete->where('date', '<=', $fin);
            }

            return array_values($requete->get()->map(
                static fn (OpCommunication $communication): array => $communication->versTableau()
            )->all());
        } catch (Throwable $e) {
            $this->signaler('op_communications', $e);

            return $this->communicationsParDefaut($debut, $fin);
        }
    }

    /**
     * Repères de communication de la configuration (vidéo 1, vidéo 2), au même format que la table.
     *
     * @return list<array{id:null,date:string,heure:string,libelle:string}>
     */
    public function communicationsParDefaut(?string $debut = null, ?string $fin = null): array
    {
        $configuration = self::configuration('communications');
        $reperes = [];

        foreach (is_array($configuration) ? $configuration : [] as $repere) {
            try {
                $valide = self::validerCommunication(is_array($repere) ? $repere : []);
            } catch (OpParametresInvalidesException $e) {
                continue; // repère mal saisi dans la configuration : ignoré
            }
            if (($debut !== null && $valide['date'] < $debut) || ($fin !== null && $valide['date'] > $fin)) {
                continue;
            }
            $reperes[] = ['id' => null] + $valide;
        }

        usort($reperes, static fn (array $a, array $b): int => [$a['date'], $a['heure']] <=> [$b['date'], $b['heure']]);

        return $reperes;
    }

    /**
     * Contrôle une date de communication et la rend normalisée.
     *
     * @param  array<string,mixed>  $donnees  date (AAAA-MM-JJ), heure (HH:MM, heure de Tunis), libelle (1 à 150 caractères)
     * @return array{date:string,heure:string,libelle:string}
     *
     * @throws OpParametresInvalidesException
     */
    public static function validerCommunication(array $donnees): array
    {
        $erreurs = [];

        $date = is_string($donnees['date'] ?? null) ? trim($donnees['date']) : '';
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $erreurs['date'][] = 'La date est invalide (format attendu : AAAA-MM-JJ).';
        }

        $heure = is_string($donnees['heure'] ?? null) ? trim($donnees['heure']) : '';
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $heure) !== 1) {
            $erreurs['heure'][] = 'L\'heure est invalide (format attendu : HH:MM, de 00:00 à 23:59).';
        }

        $libelle = $donnees['libelle'] ?? null;
        $libelle = is_string($libelle) || is_int($libelle) || is_float($libelle)
            ? trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', (string) $libelle))
            : '';
        if ($libelle === '') {
            $erreurs['libelle'][] = 'Le libellé est obligatoire.';
        } elseif (mb_strlen($libelle) > self::LIBELLE_MAX) {
            $erreurs['libelle'][] = 'Le libellé ne doit pas dépasser '.self::LIBELLE_MAX.' caractères.';
        }

        if ($erreurs !== []) {
            throw new OpParametresInvalidesException($erreurs);
        }

        return ['date' => $date, 'heure' => substr($heure, 0, 5), 'libelle' => $libelle];
    }

    /**
     * Ajoute une date de communication.
     *
     * @param  array<string,mixed>  $donnees  date, heure, libelle
     * @return array{id:int,date:string,heure:string,libelle:string}
     *
     * @throws OpParametresInvalidesException
     */
    public function creerCommunication(array $donnees, ?int $utilisateurId = null): array
    {
        $valide = self::validerCommunication($donnees);

        $communication = OpCommunication::query()->create([
            'date' => $valide['date'],
            'heure' => $valide['heure'].':00',
            'libelle' => $valide['libelle'],
            'created_by' => $utilisateurId,
        ]);

        return ['id' => (int) $communication->getKey()] + $valide;
    }

    /**
     * Modifie une date de communication ; les champs non fournis gardent leur valeur.
     *
     * @param  array<string,mixed>  $donnees  date, heure et/ou libelle
     * @return array{id:int,date:string,heure:string,libelle:string}
     *
     * @throws OpParametresInvalidesException
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException Identifiant inconnu
     */
    public function modifierCommunication(int $id, array $donnees): array
    {
        /** @var OpCommunication $communication */
        $communication = OpCommunication::query()->findOrFail($id);

        $actuel = $communication->versTableau();
        $valide = self::validerCommunication([
            'date' => array_key_exists('date', $donnees) ? $donnees['date'] : $actuel['date'],
            'heure' => array_key_exists('heure', $donnees) ? $donnees['heure'] : $actuel['heure'],
            'libelle' => array_key_exists('libelle', $donnees) ? $donnees['libelle'] : $actuel['libelle'],
        ]);

        $communication->update([
            'date' => $valide['date'],
            'heure' => $valide['heure'].':00',
            'libelle' => $valide['libelle'],
        ]);

        return ['id' => $id] + $valide;
    }

    /**
     * Supprime une date de communication.
     *
     * @return bool false si l'identifiant n'existe pas
     */
    public function supprimerCommunication(int $id): bool
    {
        return OpCommunication::query()->whereKey($id)->delete() > 0;
    }

    // ----- Interne -----

    /**
     * Tous les réglages de la table, par clé. Tableau vide si la table est absente ou illisible.
     *
     * @return array<string,mixed>
     */
    private function valeurs(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }

        try {
            $enCache = Cache::get(self::CACHE_CLE);
            if (is_array($enCache)) {
                return $this->memo = $enCache;
            }
        } catch (Throwable $e) {
            // Cache indisponible : lecture directe.
        }

        try {
            $valeurs = [];
            foreach (OpParametre::query()->get(['cle', 'valeur']) as $parametre) {
                $valeurs[(string) $parametre->cle] = $parametre->valeur;
            }
        } catch (Throwable $e) {
            // Table absente ou base indisponible : repli sur la configuration, sans mise en cache.
            $this->signaler('op_parametres', $e);

            return $this->memo = [];
        }

        try {
            Cache::put(self::CACHE_CLE, $valeurs, self::CACHE_TTL);
        } catch (Throwable $e) {
            // Cache indisponible : sans conséquence.
        }

        return $this->memo = $valeurs;
    }

    /**
     * Applique des seuils partiels sur une base complète ; un champ invalide garde la valeur de la base.
     *
     * @param  array<string,array<string,mixed>>  $base
     * @param  array<string,mixed>  $surcharge
     * @return array<string,array{sens:string,seuil:int|float,unite:string,niveau:string}>
     */
    private static function fusionner(array $base, array $surcharge): array
    {
        $resultat = OpIndicateurs::normaliserSeuils($base);

        foreach ($resultat as $cle => $seuil) {
            if (! is_array($surcharge[$cle] ?? null)) {
                continue;
            }
            foreach (['sens', 'seuil', 'niveau'] as $champ) {
                $valeur = self::champValide($champ, $surcharge[$cle][$champ] ?? null);
                if ($valeur !== null) {
                    $resultat[$cle][$champ] = $valeur;
                }
            }
        }

        return $resultat;
    }

    /**
     * Valeur normalisée d'un champ de seuil, ou null si elle est invalide.
     *
     * @param  mixed  $valeur
     * @return string|int|float|null
     */
    private static function champValide(string $champ, $valeur)
    {
        if ($champ === 'sens') {
            return in_array($valeur, OpIndicateurs::SENS, true) ? $valeur : null;
        }
        if ($champ === 'niveau') {
            return in_array($valeur, OpIndicateurs::NIVEAUX, true) ? $valeur : null;
        }

        // Seuil : nombre >= 0, virgule décimale acceptée (« 2,5 »).
        if (is_string($valeur)) {
            $valeur = str_replace(',', '.', trim($valeur));
        }
        if (is_bool($valeur) || ! is_numeric($valeur)) {
            return null;
        }
        $nombre = round((float) $valeur, 2);
        if (! is_finite($nombre) || $nombre < 0 || $nombre > self::SEUIL_MAX) {
            return null;
        }

        return $nombre == (int) $nombre ? (int) $nombre : $nombre;
    }

    /**
     * @return mixed config('ooredoo_privileges.<cle>'), ou null hors application Laravel
     */
    private static function configuration(string $cle)
    {
        try {
            return config('ooredoo_privileges.'.$cle);
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Texte court et sûr d'une clé reçue de l'extérieur, pour un message d'erreur.
     *
     * @param  mixed  $valeur
     */
    private static function apercu($valeur): string
    {
        return '« '.mb_substr(preg_replace('/[^\w\-. ]+/u', '', (string) $valeur) ?? '', 0, 40).' »';
    }

    /**
     * Journalise le repli sur la configuration, au plus une fois toutes les 10 minutes par table.
     */
    private function signaler(string $table, Throwable $e): void
    {
        try {
            if (Cache::add(self::CACHE_CLE_ERREUR.':'.$table, true, 600)) {
                Log::warning('Ooredoo Privilèges : table '.$table.' illisible, réglages par défaut utilisés.', [
                    'erreur' => get_class($e),
                ]);
            }
        } catch (Throwable $ignore) {
            // Journal ou cache indisponible : le repli reste silencieux.
        }
    }
}
