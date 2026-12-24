<?php

namespace App\Services\OoredooPrivileges;

use App\Models\OpConversionJour;
use App\Models\OpKpiJour;
use App\Models\OpNouveauxHeure;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Enregistrement nocturne des chiffres (cahier des charges §7).
 *
 * Calcule op_kpi_jour, op_nouveaux_heure et op_conversion_jour à partir de la source, par lots
 * de snapshot.pas_jours jours. Les chiffres sont FIGÉS : un jour déjà enregistré n'est jamais
 * recalculé, sauf demande explicite ($forcer). Un jour est écrit d'un seul bloc (toutes ses
 * offres dans une même transaction).
 *
 * Deux garde-fous évitent de figer des chiffres incomplets :
 *  - la journée en cours et les jours à venir sont refusés ;
 *  - un jour n'est figé que si la source contient déjà des lignes du lendemain (copie à jour).
 *    Sinon il est « reporté » et repris au passage suivant.
 */
class OpSnapshotService
{
    private OpSource $source;

    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param  array<string, mixed>|null  $config  Configuration ooredoo_privileges ; null = config()
     */
    public function __construct(?OpSource $source = null, ?array $config = null)
    {
        $this->config = $config ?? (array) config('ooredoo_privileges');
        $this->source = $source ?? new OpSource(null, $this->config);
    }

    /**
     * Passage quotidien : la veille (heure de Tunis), le rattrapage des jours manquants des
     * snapshot.rattrapage_jours derniers jours, et la conversion des jours devenus mûrs.
     *
     * @param  bool  $forcer  Recalcule aussi la veille si elle est déjà enregistrée
     * @param  callable|null  $suivi  function (string $message): void, pour l'affichage
     * @return array<string, mixed> même format que enregistrer()
     */
    public function quotidien(bool $forcer = false, ?callable $suivi = null): array
    {
        $hier = $this->hier();
        $rattrapage = max(1, (int) ($this->config['snapshot']['rattrapage_jours'] ?? 10));
        $premier = min($hier, max(OpSource::decaler($hier, -($rattrapage - 1)), $this->historiqueDepuis()));

        $kpi = $this->enregistrerKpi($premier, $hier, false, $suivi);
        if ($forcer && in_array($hier, $kpi['figes'], true)) {
            $veille = $this->enregistrerKpi($hier, $hier, true, $suivi);
            $kpi['figes'] = array_values(array_diff($kpi['figes'], [$hier]));
            $kpi['enregistres'] = array_merge($kpi['enregistres'], $veille['enregistres']);
            $kpi['reportes'] = array_merge($kpi['reportes'], $veille['reportes']);
        }

        // Jours d'inscription mûrs : du plus ancien encore rattrapable au dernier devenu mûr.
        $dernierMur = OpSource::decaler($this->aujourdhui(), -$this->maturite());
        $premierMur = max(OpSource::decaler($dernierMur, -($rattrapage - 1)), $this->historiqueDepuis());
        $conversion = $premierMur <= $dernierMur
            ? $this->enregistrerConversion($premierMur, $dernierMur, false, $suivi)
            : $this->rapportVide();

        return $this->rapport($premier, $hier, $kpi, $conversion);
    }

    /**
     * Enregistre une période (bornes incluses) : chiffres du jour, nouveaux par heure et,
     * pour les jours d'inscription mûrs, conversion après essai.
     *
     * @param  bool  $forcer  Recalcule les jours déjà enregistrés (les chiffres ne sont plus figés)
     * @param  callable|null  $suivi  function (string $message): void, pour l'affichage
     * @return array{debut: string, fin: string, derniere_activite: string|null,
     *               jours_enregistres: list<string>, jours_figes: list<string>, jours_reportes: list<string>,
     *               conversion_enregistres: list<string>, conversion_figes: list<string>,
     *               conversion_reportes: list<string>, conversion_immatures: list<string>}
     *               listes de dates AAAA-MM-JJ : enregistrés pendant cet appel, déjà figés (non
     *               recalculés), reportés (source pas encore à jour), pas encore mûrs (conversion)
     *
     * @throws InvalidArgumentException période invalide, journée en cours ou à venir
     */
    public function enregistrer(string $debut, string $fin, bool $forcer = false, ?callable $suivi = null): array
    {
        $kpi = $this->enregistrerKpi($debut, $fin, $forcer, $suivi);
        $conversion = $this->enregistrerConversion($debut, $fin, $forcer, $suivi);

        return $this->rapport($debut, $fin, $kpi, $conversion);
    }

    /**
     * Enregistre op_kpi_jour et op_nouveaux_heure pour une période.
     *
     * @return array{enregistres: list<string>, figes: list<string>, reportes: list<string>, immatures: list<string>}
     *
     * @throws InvalidArgumentException
     */
    public function enregistrerKpi(string $debut, string $fin, bool $forcer = false, ?callable $suivi = null): array
    {
        $this->controlerPeriode($debut, $fin);

        $rapport = $this->rapportVide();
        $dejaFiges = array_flip(OpKpiJour::joursEnregistres($debut, $fin));
        $derniereActivite = $this->source->derniereActivite();

        $aCalculer = [];
        foreach (OpSource::jours($debut, $fin) as $jour) {
            if (isset($dejaFiges[$jour]) && ! $forcer) {
                $rapport['figes'][] = $jour;
            } elseif (! $this->sourceComplete($derniereActivite, $jour, 1)) {
                $rapport['reportes'][] = $jour;
                $this->dire($suivi, "{$jour} : reporté, la source n'a pas encore reçu la fin de la journée.");
            } else {
                $aCalculer[] = $jour;
            }
        }

        foreach ($this->lots($aCalculer) as $lot) {
            $premier = $lot[0];
            $dernier = $lot[count($lot) - 1];

            $kpi = $this->parJour($this->source->kpiParJour($premier, $dernier));
            $heures = $this->parJour($this->source->nouveauxParHeure($premier, $dernier));

            foreach ($lot as $jour) {
                $this->ecrireJour($jour, $kpi[$jour] ?? [], $heures[$jour] ?? []);
                $rapport['enregistres'][] = $jour;
            }

            $this->dire($suivi, $this->libelleLot('Chiffres', $premier, $dernier, count($lot)));
        }

        return $rapport;
    }

    /**
     * Enregistre op_conversion_jour pour les jours d'inscription mûrs d'une période
     * (jour + conversion.maturite_jours <= aujourd'hui, heure de Tunis).
     *
     * @return array{enregistres: list<string>, figes: list<string>, reportes: list<string>, immatures: list<string>}
     *
     * @throws InvalidArgumentException
     */
    public function enregistrerConversion(string $debut, string $fin, bool $forcer = false, ?callable $suivi = null): array
    {
        $this->controlerPeriode($debut, $fin);

        $rapport = $this->rapportVide();
        $dejaFiges = array_flip(OpConversionJour::joursEnregistres($debut, $fin));
        $derniereActivite = $this->source->derniereActivite();
        $dernierMur = OpSource::decaler($this->aujourdhui(), -$this->maturite());

        $aCalculer = [];
        foreach (OpSource::jours($debut, $fin) as $jour) {
            if ($jour > $dernierMur) {
                $rapport['immatures'][] = $jour;
            } elseif (isset($dejaFiges[$jour]) && ! $forcer) {
                $rapport['figes'][] = $jour;
            } elseif (! $this->sourceComplete($derniereActivite, $jour, $this->maturite())) {
                $rapport['reportes'][] = $jour;
                $this->dire($suivi, "{$jour} : conversion reportée, la source n'a pas encore reçu toute la période d'observation.");
            } else {
                $aCalculer[] = $jour;
            }
        }

        foreach ($this->lots($aCalculer) as $lot) {
            $premier = $lot[0];
            $dernier = $lot[count($lot) - 1];

            $conversion = $this->parJour($this->source->conversion($premier, $dernier));

            foreach ($lot as $jour) {
                $this->ecrireConversion($jour, $conversion[$jour] ?? []);
                $rapport['enregistres'][] = $jour;
            }

            $this->dire($suivi, $this->libelleLot('Conversion', $premier, $dernier, count($lot)));
        }

        return $rapport;
    }

    /**
     * Aujourd'hui à Tunis (AAAA-MM-JJ) : journée incomplète, jamais enregistrée.
     */
    public function aujourdhui(): string
    {
        return CarbonImmutable::now($this->fuseau())->format('Y-m-d');
    }

    /**
     * Hier à Tunis (AAAA-MM-JJ) : dernier jour complet.
     */
    public function hier(): string
    {
        return OpSource::decaler($this->aujourdhui(), -1);
    }

    // ------------------------------------------------------------------

    /**
     * @throws InvalidArgumentException
     */
    private function controlerPeriode(string $debut, string $fin): void
    {
        $debut = OpSql::jour($debut);
        $fin = OpSql::jour($fin);

        if ($debut > $fin) {
            throw new InvalidArgumentException('La date de début doit précéder ou égaler la date de fin.');
        }

        if ($fin >= $this->aujourdhui()) {
            throw new InvalidArgumentException(
                "La journée du {$fin} n'est pas terminée (heure de Tunis) : seuls les jours complets, "
                ."jusqu'à hier ({$this->hier()}), peuvent être enregistrés."
            );
        }
    }

    /**
     * La source a-t-elle reçu des lignes au-delà de la fin de l'observation du jour ?
     * ($nbJours = 1 pour les chiffres du jour, maturite_jours pour la conversion.)
     */
    private function sourceComplete(?string $derniereActivite, string $jour, int $nbJours): bool
    {
        return $derniereActivite !== null
            && $derniereActivite >= OpSource::decaler($jour, $nbJours).' 00:00:00';
    }

    /**
     * Regroupe des jours triés en lots couvrant au plus snapshot.pas_jours jours calendaires.
     *
     * @param  list<string>  $jours
     * @return list<list<string>>
     */
    private function lots(array $jours): array
    {
        $pas = max(1, (int) ($this->config['snapshot']['pas_jours'] ?? 7));
        $lots = [];
        $lot = [];

        foreach ($jours as $jour) {
            if ($lot !== [] && $jour > OpSource::decaler($lot[0], $pas - 1)) {
                $lots[] = $lot;
                $lot = [];
            }
            $lot[] = $jour;
        }
        if ($lot !== []) {
            $lots[] = $lot;
        }

        return $lots;
    }

    /**
     * Écrit un jour d'un seul bloc : toutes les offres et toutes les heures dans une transaction.
     *
     * @param  list<array<string, mixed>>  $kpi  lignes au format partagé
     * @param  list<array<string, mixed>>  $heures  lignes de nouveauxParHeure()
     */
    private function ecrireJour(string $jour, array $kpi, array $heures): void
    {
        $calculeLe = $this->maintenant();
        $ajouter = static fn (array $ligne): array => $ligne + ['calcule_le' => $calculeLe];

        DB::connection()->transaction(function () use ($jour, $kpi, $heures, $ajouter): void {
            OpKpiJour::query()->toBase()->where('jour', $jour)->delete();
            OpNouveauxHeure::query()->toBase()->where('jour', $jour)->delete();

            OpKpiJour::query()->toBase()->insert(array_map($ajouter, $kpi));
            foreach (array_chunk(array_map($ajouter, $heures), 500) as $paquet) {
                OpNouveauxHeure::query()->toBase()->insert($paquet);
            }
        });
    }

    /**
     * @param  list<array<string, mixed>>  $conversion  lignes de OpSource::conversion()
     */
    private function ecrireConversion(string $jour, array $conversion): void
    {
        $calculeLe = $this->maintenant();

        DB::connection()->transaction(function () use ($jour, $conversion, $calculeLe): void {
            OpConversionJour::query()->toBase()->where('jour', $jour)->delete();
            OpConversionJour::query()->toBase()->insert(
                array_map(static fn (array $ligne): array => $ligne + ['calcule_le' => $calculeLe], $conversion)
            );
        });
    }

    /**
     * @param  list<array<string, mixed>>  $lignes
     * @return array<string, list<array<string, mixed>>>
     */
    private function parJour(array $lignes): array
    {
        $parJour = [];
        foreach ($lignes as $ligne) {
            $parJour[$ligne['jour']][] = $ligne;
        }

        return $parJour;
    }

    private function libelleLot(string $quoi, string $premier, string $dernier, int $nb): string
    {
        $periode = $premier === $dernier ? "du {$premier}" : "du {$premier} au {$dernier}";

        return "{$quoi} {$periode} : {$nb} jour(s) enregistré(s).";
    }

    private function dire(?callable $suivi, string $message): void
    {
        if ($suivi !== null) {
            $suivi($message);
        }
    }

    /**
     * @return array{enregistres: list<string>, figes: list<string>, reportes: list<string>, immatures: list<string>}
     */
    private function rapportVide(): array
    {
        return ['enregistres' => [], 'figes' => [], 'reportes' => [], 'immatures' => []];
    }

    /**
     * @param  array<string, list<string>>  $kpi
     * @param  array<string, list<string>>  $conversion
     * @return array<string, mixed>
     */
    private function rapport(string $debut, string $fin, array $kpi, array $conversion): array
    {
        return [
            'debut' => $debut,
            'fin' => $fin,
            'derniere_activite' => $this->source->derniereActivite(),
            'jours_enregistres' => $kpi['enregistres'],
            'jours_figes' => $kpi['figes'],
            'jours_reportes' => $kpi['reportes'],
            'conversion_enregistres' => $conversion['enregistres'],
            'conversion_figes' => $conversion['figes'],
            'conversion_reportes' => $conversion['reportes'],
            'conversion_immatures' => $conversion['immatures'],
        ];
    }

    /**
     * Désignation de la base lue comme source (connexion, base, serveur) : affichée par op:snapshot.
     */
    public function descriptionSource(): string
    {
        return $this->source->description();
    }

    private function maintenant(): string
    {
        return CarbonImmutable::now($this->fuseau())->format('Y-m-d H:i:s');
    }

    private function maturite(): int
    {
        return max(1, (int) ($this->config['conversion']['maturite_jours'] ?? 8));
    }

    private function fuseau(): string
    {
        return (string) ($this->config['fuseau'] ?? 'Africa/Tunis');
    }

    private function historiqueDepuis(): string
    {
        return (string) ($this->config['historique_depuis'] ?? '2026-01-01');
    }
}
