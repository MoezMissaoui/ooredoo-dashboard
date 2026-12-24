<?php

namespace App\Services\OoredooPrivileges;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Container\Container;
use JsonSerializable;
use Throwable;

/**
 * Période du dashboard Ooredoo Privilèges : deux dates incluses, au format AAAA-MM-JJ.
 *
 * Objet immuable. Les dates sont des jours calendaires de Tunis ; « aujourd'hui » et « hier »
 * sont toujours calculés dans le fuseau de Tunis à partir d'une horloge injectable,
 * jamais à partir du fuseau de l'application (UTC).
 */
final class OpPeriode implements JsonSerializable
{
    public const FUSEAU = 'Africa/Tunis';

    public const HISTORIQUE_DEPUIS = '2026-01-01';

    public const DEPUIS_OCTOBRE = '2026-10-01';

    public const RACCOURCI_DEFAUT = '7j';

    /** Raccourcis proposés (cahier des charges §3) : code => libellé. */
    public const RACCOURCIS = [
        'hier' => 'Hier',
        '7j' => '7 jours',
        '30j' => '30 jours',
        'mois' => 'Mois en cours',
        'depuis_octobre' => 'Depuis le 1er octobre',
    ];

    private const MOIS = [
        1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin',
        'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre',
    ];

    private const JOURS_SEMAINE = [
        1 => 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche',
    ];

    private string $debut;

    private string $fin;

    private function __construct(string $debut, string $fin)
    {
        $this->debut = $debut;
        $this->fin = $fin;
    }

    /**
     * Période libre. Contrôle le format des dates et l'ordre début <= fin.
     * Les bornes métier (hier, début de l'historique) sont contrôlées par valider().
     *
     * @throws OpPeriodeInvalideException
     */
    public static function fromDates(string $debut, string $fin): self
    {
        $debut = self::dateValide($debut, 'debut', 'La date de début est invalide (format attendu : AAAA-MM-JJ).');
        $fin = self::dateValide($fin, 'fin', 'La date de fin est invalide (format attendu : AAAA-MM-JJ).');

        if ($debut > $fin) {
            throw new OpPeriodeInvalideException(
                'La date de début doit être antérieure ou égale à la date de fin.',
                'debut'
            );
        }

        return new self($debut, $fin);
    }

    /**
     * Période d'un raccourci : hier, 7j (7 derniers jours complets), 30j, mois, depuis_octobre.
     *
     * Toutes se terminent hier (heure de Tunis). « mois » est le mois d'hier : le 1er du mois,
     * aucun jour du mois en cours n'est complet, le raccourci donne alors le mois précédent entier.
     * Le début est ramené au début de l'historique s'il le précède.
     *
     * @param  DateTimeInterface|string|null  $maintenant  Horloge (tests) ; null = maintenant
     * @param  string|null  $historiqueDepuis  Premier jour chargé ; null = configuration
     *
     * @throws OpPeriodeInvalideException
     */
    public static function fromRaccourci(string $code, $maintenant = null, ?string $historiqueDepuis = null): self
    {
        $hier = self::hier($maintenant);
        $h = self::jour($hier);

        switch ($code) {
            case 'hier':
                $debut = $hier;
                break;
            case '7j':
                $debut = $h->subDays(6)->format('Y-m-d');
                break;
            case '30j':
                $debut = $h->subDays(29)->format('Y-m-d');
                break;
            case 'mois':
                $debut = $h->format('Y-m-01');
                break;
            case 'depuis_octobre':
                $debut = self::DEPUIS_OCTOBRE;
                break;
            default:
                throw new OpPeriodeInvalideException(
                    'Raccourci de période inconnu. Valeurs possibles : '.implode(', ', array_keys(self::RACCOURCIS)).'.',
                    'raccourci'
                );
        }

        $historiqueDepuis = $historiqueDepuis ?? self::historiqueDepuis();
        if ($debut < $historiqueDepuis && $hier >= $historiqueDepuis) {
            $debut = $historiqueDepuis;
        }

        if ($debut > $hier) {
            throw new OpPeriodeInvalideException(
                'Ce raccourci ne contient encore aucune journée complète.',
                'raccourci'
            );
        }

        return new self($debut, $hier);
    }

    /**
     * Période par défaut : les 7 derniers jours complets.
     *
     * @param  DateTimeInterface|string|null  $maintenant
     */
    public static function parDefaut($maintenant = null): self
    {
        return self::fromRaccourci(self::RACCOURCI_DEFAUT, $maintenant);
    }

    /**
     * Construit la période demandée par l'utilisateur et la valide.
     *
     * Dates libres si début et fin sont fournis, sinon raccourci, sinon période par défaut.
     *
     * @param  DateTimeInterface|string|null  $maintenant
     *
     * @throws OpPeriodeInvalideException
     */
    public static function resoudre(
        ?string $debut,
        ?string $fin,
        ?string $raccourci = null,
        $maintenant = null,
        ?string $historiqueDepuis = null
    ): self {
        $debut = $debut !== null && trim($debut) !== '' ? trim($debut) : null;
        $fin = $fin !== null && trim($fin) !== '' ? trim($fin) : null;

        if ($debut !== null || $fin !== null) {
            if ($debut === null || $fin === null) {
                throw new OpPeriodeInvalideException(
                    'Indiquer à la fois la date de début et la date de fin.',
                    $debut === null ? 'debut' : 'fin'
                );
            }

            return self::fromDates($debut, $fin)->valider($maintenant, $historiqueDepuis);
        }

        $raccourci = $raccourci !== null && trim($raccourci) !== '' ? trim($raccourci) : self::RACCOURCI_DEFAUT;

        return self::fromRaccourci($raccourci, $maintenant, $historiqueDepuis);
    }

    /**
     * Semaine du lundi au dimanche qui contient la date donnée (bloc 4).
     * Peut dépasser hier : les jours à venir n'ont simplement pas encore de chiffres.
     *
     * @throws OpPeriodeInvalideException
     */
    public static function semaine(string $date): self
    {
        $date = self::dateValide($date, 'debut', 'La date est invalide (format attendu : AAAA-MM-JJ).');
        $lundi = self::jour($date)->startOfWeek(CarbonInterface::MONDAY);

        return new self($lundi->format('Y-m-d'), $lundi->addDays(6)->format('Y-m-d'));
    }

    /**
     * Semaine contenant la date et semaine d'avant, toutes deux du lundi au dimanche.
     *
     * @return array{courante: self, precedente: self}
     *
     * @throws OpPeriodeInvalideException
     */
    public static function semaines(string $date): array
    {
        $courante = self::semaine($date);

        return ['courante' => $courante, 'precedente' => $courante->precedente()];
    }

    /**
     * Jour en cours à Tunis (AAAA-MM-JJ). Incomplet : réservé au bloc « Prélèvements du matin ».
     *
     * @param  DateTimeInterface|string|null  $maintenant
     */
    public static function aujourdhui($maintenant = null): string
    {
        return self::maintenant($maintenant)->format('Y-m-d');
    }

    /**
     * Dernier jour complet à Tunis (AAAA-MM-JJ) : dernier jour proposé dans les filtres.
     *
     * @param  DateTimeInterface|string|null  $maintenant
     */
    public static function hier($maintenant = null): string
    {
        return self::maintenant($maintenant)->subDay()->format('Y-m-d');
    }

    /**
     * Bornes du sélecteur de dates.
     *
     * @param  DateTimeInterface|string|null  $maintenant
     * @return array{min: string, max: string} Premier et dernier jours sélectionnables
     */
    public static function bornes($maintenant = null, ?string $historiqueDepuis = null): array
    {
        return [
            'min' => $historiqueDepuis ?? self::historiqueDepuis(),
            'max' => self::hier($maintenant),
        ];
    }

    /**
     * Contrôle les bornes métier : fin <= hier (Tunis) et début >= début de l'historique.
     *
     * @param  DateTimeInterface|string|null  $maintenant
     * @return $this
     *
     * @throws OpPeriodeInvalideException
     */
    public function valider($maintenant = null, ?string $historiqueDepuis = null): self
    {
        $hier = self::hier($maintenant);
        if ($this->fin > $hier) {
            throw new OpPeriodeInvalideException(
                'La date de fin ne peut pas dépasser hier ('.self::dateCourte($hier)
                .') : la journée en cours est incomplète.',
                'fin'
            );
        }

        $historiqueDepuis = $historiqueDepuis ?? self::historiqueDepuis();
        if ($this->debut < $historiqueDepuis) {
            throw new OpPeriodeInvalideException(
                'La date de début ne peut pas être antérieure au '.self::dateCourte($historiqueDepuis)
                .' (début de l\'historique).',
                'debut'
            );
        }

        return $this;
    }

    /**
     * Période précédente de même durée (cahier des charges §3) :
     * début précédent = début − durée ; fin précédente = début − 1 jour.
     * Elle peut précéder le début de l'historique : elle est alors « non comparable ».
     */
    public function precedente(): self
    {
        $debut = self::jour($this->debut);

        return new self(
            $debut->subDays($this->duree())->format('Y-m-d'),
            $debut->subDay()->format('Y-m-d')
        );
    }

    /**
     * Nombre de jours de la période, bornes incluses.
     */
    public function duree(): int
    {
        return (int) self::jour($this->debut)->diffInDays(self::jour($this->fin)) + 1;
    }

    /**
     * Tous les jours de la période, dans l'ordre.
     *
     * @return list<string> Dates AAAA-MM-JJ
     */
    public function jours(): array
    {
        $jours = [];
        $jour = self::jour($this->debut);
        $duree = $this->duree();
        for ($i = 0; $i < $duree; $i++) {
            $jours[] = $jour->addDays($i)->format('Y-m-d');
        }

        return $jours;
    }

    public function debut(): string
    {
        return $this->debut;
    }

    public function fin(): string
    {
        return $this->fin;
    }

    /**
     * Lendemain de la fin : borne haute exclue des requêtes (« moment < fin + 1 jour »).
     */
    public function finExclue(): string
    {
        return self::jour($this->fin)->addDay()->format('Y-m-d');
    }

    public function contient(string $jour): bool
    {
        return $jour >= $this->debut && $jour <= $this->fin;
    }

    public function egale(self $autre): bool
    {
        return $this->debut === $autre->debut && $this->fin === $autre->fin;
    }

    /**
     * Libellé lisible : « le 23 décembre 2026 », « du 16 au 22 décembre 2026 »,
     * « du 28 novembre au 4 décembre 2026 », « du 28 décembre 2025 au 3 janvier 2026 ».
     */
    public function libelle(): string
    {
        [$a1, $m1, $j1] = array_map('intval', explode('-', $this->debut));
        [$a2, $m2, $j2] = array_map('intval', explode('-', $this->fin));

        $fin = self::quantieme($j2).' '.self::MOIS[$m2].' '.$a2;

        if ($this->debut === $this->fin) {
            return 'le '.$fin;
        }
        if ($a1 !== $a2) {
            return 'du '.self::quantieme($j1).' '.self::MOIS[$m1].' '.$a1.' au '.$fin;
        }
        if ($m1 !== $m2) {
            return 'du '.self::quantieme($j1).' '.self::MOIS[$m1].' au '.$fin;
        }

        return 'du '.self::quantieme($j1).' au '.$fin;
    }

    /**
     * Nom français du jour de la semaine d'une date (« lundi » … « dimanche »).
     */
    public static function jourSemaine(string $jour): string
    {
        return self::JOURS_SEMAINE[self::jour($jour)->isoWeekday()];
    }

    /**
     * @return array{debut: string, fin: string, duree: int, libelle: string}
     */
    public function toArray(): array
    {
        return [
            'debut' => $this->debut,
            'fin' => $this->fin,
            'duree' => $this->duree(),
            'libelle' => $this->libelle(),
        ];
    }

    /**
     * @return array{debut: string, fin: string, duree: int, libelle: string}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Fuseau des données : configuration, sinon Africa/Tunis.
     */
    public static function fuseau(): string
    {
        return (string) self::reglage('fuseau', self::FUSEAU);
    }

    /**
     * Premier jour de l'historique chargé : configuration, sinon 1er janvier 2026.
     */
    public static function historiqueDepuis(): string
    {
        return (string) self::reglage('historique_depuis', self::HISTORIQUE_DEPUIS);
    }

    /**
     * Instant courant dans le fuseau de Tunis.
     *
     * @param  DateTimeInterface|string|null  $maintenant  Une chaîne sans décalage est lue en heure de Tunis
     */
    private static function maintenant($maintenant): CarbonImmutable
    {
        $fuseau = self::fuseau();

        if ($maintenant === null) {
            return CarbonImmutable::now($fuseau);
        }
        if ($maintenant instanceof DateTimeInterface) {
            return CarbonImmutable::instance($maintenant)->setTimezone($fuseau);
        }

        return CarbonImmutable::parse((string) $maintenant, $fuseau)->setTimezone($fuseau);
    }

    /**
     * Date calendaire pour l'arithmétique (UTC, minuit : aucun effet de changement d'heure).
     */
    private static function jour(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC');
    }

    /**
     * @throws OpPeriodeInvalideException
     */
    private static function dateValide(string $date, string $champ, string $message): string
    {
        $date = trim($date);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new OpPeriodeInvalideException($message, $champ);
        }

        return $date;
    }

    private static function quantieme(int $jour): string
    {
        return $jour === 1 ? '1er' : (string) $jour;
    }

    private static function dateCourte(string $date): string
    {
        return substr($date, 8, 2).'/'.substr($date, 5, 2).'/'.substr($date, 0, 4);
    }

    /**
     * Lit config('ooredoo_privileges.<cle>') si l'application Laravel est démarrée,
     * sinon rend la valeur par défaut (la classe reste utilisable hors framework).
     *
     * @param  mixed  $defaut
     * @return mixed
     */
    private static function reglage(string $cle, $defaut)
    {
        try {
            $conteneur = Container::getInstance();
            if ($conteneur->bound('config')) {
                return $conteneur->make('config')->get('ooredoo_privileges.'.$cle) ?? $defaut;
            }
        } catch (Throwable $e) {
            // Hors framework : valeur par défaut.
        }

        return $defaut;
    }
}
