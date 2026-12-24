<?php

namespace App\Console\Commands;

use App\Models\OpKpiJour;
use App\Services\OoredooPrivileges\OpSource;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Dashboard Ooredoo Privilèges : recette. Compare les chiffres enregistrés aux valeurs de
 * contrôle du cahier des charges (§8, relevées le 24/12/2026 à 13 h 17).
 *
 * Tolérances : ±2 sur les nombres (comptes supprimés depuis), ±0,5 TND, ±0,1 point sur les taux.
 */
class OpRecetteCommand extends Command
{
    private const TOLERANCE_NOMBRE = 2;

    private const TOLERANCE_TND = 0.5;

    private const TOLERANCE_TAUX = 0.1;

    /** Toutes offres : jour => [nouveaux, désabonnés, actifs, hors essai, facturations, taux, taux hors essais, revenu]. */
    private const JOURS = [
        '2026-12-14' => [615, 265, 3195, 1796, 981, 30.7, 54.6, 372.6],
        '2026-12-15' => [602, 166, 3282, 1824, 1020, 31.1, 55.9, 376.2],
        '2026-12-16' => [707, 143, 3488, 1864, 1046, 30.0, 56.1, 408.3],
        '2026-12-17' => [631, 234, 3531, 1890, 1081, 30.6, 57.2, 414.8],
        '2026-12-18' => [692, 175, 3672, 1948, 1146, 31.2, 58.8, 430.2],
        '2026-12-19' => [611, 148, 3652, 2029, 1220, 33.4, 60.1, 445.0],
        '2026-12-20' => [639, 153, 3660, 2044, 1241, 33.9, 60.7, 449.3],
        '2026-12-21' => [851, 200, 3880, 2133, 1339, 34.5, 62.8, 512.4],
        '2026-12-22' => [1586, 268, 4849, 2303, 1417, 29.2, 61.5, 495.3],
        '2026-12-23' => [2657, 181, 6481, 1861, 1079, 16.6, 58.0, 383.8],
    ];

    /** Détail par offre du 23/12/2026 : offre => [nouveaux, désabonnés, actifs, facturations, revenu]. */
    private const JOUR_PAR_OFFRE = '2026-12-23';

    private const OFFRES = [
        'Daily' => [2649, 163, 5691, 1056, 316.8],
        'Weekly' => [12, 5, 18, 1, 1.0],
        'Monthly' => [15, 13, 772, 22, 66.0],
    ];

    /** Prélèvements avant 10 h 30 : jour => [réussis, échoués, montant, taux de réussite] (null = non disponible). */
    private const MATIN = [
        '2026-12-23' => [1075, null, 379.2, null],
        '2026-12-24' => [1193, 10604, 422.7, 10.1],
    ];

    /** Conversion après essai, inscrits du 7 au 15 décembre : [inscrits, facturés]. */
    private const CONVERSION = ['2026-12-07', '2026-12-15', 6239, 1795];

    /** Top 3 des marchands du 1er au 23 décembre : [marchand, remises]. */
    private const MARCHANDS = [['Baguette & Baguette', 24], ['Waffle Snap', 9], ['Zen', 8]];

    /** Contrôles de la migration : A à E le 23 décembre, F le 24. */
    private const CONTROLES = ['A' => 1, 'B' => 0, 'C' => 0, 'D' => 6, 'E' => 17];

    protected $signature = 'op:recette
                            {--source : Vérifie aussi, en direct sur la source, les prélèvements du matin, la conversion, les marchands et les contrôles de la migration}
                            {--ecarts : N\'affiche que les lignes en écart}';

    protected $description = 'Ooredoo Privilèges : compare les chiffres enregistrés (op_kpi_jour) aux valeurs de contrôle du cahier des charges (§8).';

    /**
     * Lignes du tableau : contrôle, attendu, obtenu, écart, conforme.
     * conforme = null : ligne d'information, hors recette (ne fait pas échouer la commande).
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: bool|null}>
     */
    private array $lignes = [];

    public function handle(): int
    {
        $this->lignes = [];

        try {
            // Dit toujours quelles bases sont lues : les chiffres enregistrés (connexion par défaut)
            // et, avec --source, la base source (copie locale ou réplica).
            $defaut = DB::connection();
            $this->line('Chiffres enregistrés (op_kpi_jour) lus sur : connexion par défaut « '.$defaut->getName()
                .' » (base « '.$defaut->getDatabaseName().' »).');
            $source = new OpSource;
            $this->line($this->option('source')
                ? 'Source lue en direct : '.$source->description().'.'
                : 'Source non lue (ajouter --source pour vérifier aussi les blocs calculés en direct sur : '.$source->description().').');

            $this->verifierJours();
            $this->verifierOffres();
            if ($this->option('source')) {
                $this->verifierSource($source);
            }
        } catch (Throwable $e) {
            $this->error('Recette interrompue : '.$e->getMessage());

            return self::FAILURE;
        }

        $controles = array_filter($this->lignes, static fn (array $l): bool => $l[4] !== null);
        $echecs = count(array_filter($controles, static fn (array $l): bool => $l[4] === false));
        $affichees = $this->option('ecarts')
            ? array_filter($this->lignes, static fn (array $l): bool => $l[4] !== true)
            : $this->lignes;

        $this->table(
            ['Contrôle', 'Attendu', 'Obtenu', 'Écart', 'Résultat'],
            array_map(static fn (array $l): array => [
                $l[0], $l[1], $l[2], $l[3], $l[4] === null ? 'À VÉRIFIER (hors recette)' : ($l[4] ? 'OK' : 'ÉCART'),
            ], $affichees)
        );

        if ($echecs > 0) {
            $this->error(sprintf('Recette en échec : %d écart(s) sur %d contrôles.', $echecs, count($controles)));

            return self::FAILURE;
        }

        $this->info(sprintf('Recette conforme : %d contrôles.', count($controles)));

        return self::SUCCESS;
    }

    private function verifierJours(): void
    {
        $jours = array_keys(self::JOURS);
        $lignes = [];
        foreach (OpKpiJour::lignes($jours[0], $jours[count($jours) - 1], 'Toutes') as $ligne) {
            $lignes[$ligne['jour']] = $ligne;
        }

        foreach (self::JOURS as $jour => [$nouveaux, $desabonnes, $actifs, $horsEssai, $facturations, $taux, $tauxHors, $revenu]) {
            $l = $lignes[$jour] ?? null;
            $prefixe = "{$jour} Toutes";

            $this->nombre("{$prefixe} nouveaux", $nouveaux, $l['nouveaux'] ?? null);
            $this->nombre("{$prefixe} désabonnés", $desabonnes, $l['desabonnes'] ?? null);
            $this->nombre("{$prefixe} actifs", $actifs, $l['actifs'] ?? null);
            $this->nombre("{$prefixe} hors essai", $horsEssai, $l['actifs_hors_essai'] ?? null);
            $this->nombre("{$prefixe} facturations", $facturations, $l['facturations'] ?? null);
            $this->decimal("{$prefixe} taux (%)", $taux, $l === null ? null : $this->taux($l['facturations'], $l['actifs']), self::TOLERANCE_TAUX);
            $this->decimal("{$prefixe} taux hors essais (%)", $tauxHors, $l === null ? null : $this->taux($l['facturations'], $l['actifs_hors_essai']), self::TOLERANCE_TAUX);
            $this->decimal("{$prefixe} revenu (TND)", $revenu, $l['revenu_tnd'] ?? null, self::TOLERANCE_TND);
        }
    }

    private function verifierOffres(): void
    {
        $lignes = [];
        foreach (OpKpiJour::lignes(self::JOUR_PAR_OFFRE, self::JOUR_PAR_OFFRE) as $ligne) {
            $lignes[$ligne['offre']] = $ligne;
        }

        foreach (self::OFFRES as $offre => [$nouveaux, $desabonnes, $actifs, $facturations, $revenu]) {
            $l = $lignes[$offre] ?? null;
            $prefixe = self::JOUR_PAR_OFFRE." {$offre}";

            $this->nombre("{$prefixe} nouveaux", $nouveaux, $l['nouveaux'] ?? null);
            $this->nombre("{$prefixe} désabonnés", $desabonnes, $l['desabonnes'] ?? null);
            $this->nombre("{$prefixe} actifs", $actifs, $l['actifs'] ?? null);
            $this->nombre("{$prefixe} facturations", $facturations, $l['facturations'] ?? null);
            $this->decimal("{$prefixe} revenu (TND)", $revenu, $l['revenu_tnd'] ?? null, self::TOLERANCE_TND);
        }
    }

    /**
     * Contrôles calculés en direct sur la source (non enregistrés dans op_kpi_jour).
     */
    private function verifierSource(OpSource $source): void
    {
        // Prélèvements avant 10 h 30, le 23 et le 24 décembre.
        $matin = [];
        foreach ($source->prelevementsMatin('2026-12-24', '10:30') as $ligne) {
            $matin[$ligne['jour']] = $ligne;
        }
        foreach (self::MATIN as $jour => [$reussis, $echoues, $montant, $taux]) {
            $l = $matin[$jour] ?? null;
            $prefixe = "{$jour} avant 10 h 30";

            $this->nombre("{$prefixe} réussis", $reussis, $l['reussis'] ?? null);
            $this->decimal("{$prefixe} montant (TND)", $montant, $l['montant_tnd'] ?? null, self::TOLERANCE_TND);
            if ($echoues === null) {
                $this->nonDisponible("{$prefixe} échoués", $l === null ? 'absent' : $l['echoues']);
                $this->nonDisponible("{$prefixe} taux de réussite", $l === null ? 'absent' : $l['taux_reussite']);
            } else {
                $this->nombre("{$prefixe} échoués", $echoues, $l['echoues'] ?? null);
                $this->decimal("{$prefixe} taux de réussite (%)", $taux, $l['taux_reussite'] ?? null, self::TOLERANCE_TAUX);
            }
        }

        // Conversion après essai, inscrits du 7 au 15 décembre.
        [$debut, $fin, $inscrits, $factures] = self::CONVERSION;
        $totalInscrits = 0;
        $totalFactures = 0;
        foreach ($source->conversion($debut, $fin) as $ligne) {
            if ($ligne['offre'] === 'Toutes') {
                $totalInscrits += $ligne['inscrits'];
                $totalFactures += $ligne['factures_7j'];
            }
        }
        $this->nombre('Conversion 7-15 déc. inscrits', $inscrits, $totalInscrits);
        $this->nombre('Conversion 7-15 déc. facturés en 7 jours', $factures, $totalFactures);

        // Top 3 des marchands du 1er au 23 décembre.
        $marchands = $source->marchands('2026-12-01', '2026-12-23', 3);
        foreach (self::MARCHANDS as $rang => [$nom, $remises]) {
            $m = $marchands[$rang] ?? null;
            $numero = $rang + 1;
            $this->texte("Marchand n° {$numero} (1-23 déc.)", $nom, $m['marchand'] ?? null);
            $this->nombre("Marchand n° {$numero} remises", $remises, $m['remises'] ?? null);
        }

        // Contrôles de la migration : A à E le 23 décembre, F le 24.
        $controles = $source->controlesMigration('2026-12-23', '2026-12-23');
        foreach (self::CONTROLES as $code => $attendu) {
            $this->nombre("Contrôle {$code} (23 déc.)", $attendu, $controles[$code]['total'] ?? null);
        }

        // Contrôle F : 0 le 24 décembre à 13 h 17. La journée a continué ensuite : une opération
        // TIMWE arrivée plus tard est à vérifier, mais ce n'est pas un écart de recette.
        $f = (int) $source->controlesMigration('2026-12-24', '2026-12-24')['F']['total'];
        $this->lignes[] = ['Contrôle F (24 déc., 0 à 13 h 17)', '0', (string) $f, sprintf('%+d', $f), $f === 0 ? true : null];
    }

    private function taux(int $facturations, int $actifs): ?float
    {
        return $actifs > 0 ? round($facturations / $actifs * 100, 1) : null;
    }

    private function nombre(string $controle, int $attendu, ?int $obtenu): void
    {
        $ok = $obtenu !== null && abs($obtenu - $attendu) <= self::TOLERANCE_NOMBRE;
        $this->lignes[] = [
            $controle,
            (string) $attendu,
            $obtenu === null ? 'non disponible' : (string) $obtenu,
            $obtenu === null ? '-' : sprintf('%+d', $obtenu - $attendu),
            $ok,
        ];
    }

    private function decimal(string $controle, float $attendu, ?float $obtenu, float $tolerance): void
    {
        // Petite marge pour les arrondis binaires (0,1 + 0,2...).
        $ok = $obtenu !== null && abs($obtenu - $attendu) <= $tolerance + 1e-9;
        $this->lignes[] = [
            $controle,
            number_format($attendu, 1, ',', ' '),
            $obtenu === null ? 'non disponible' : number_format($obtenu, 1, ',', ' '),
            $obtenu === null ? '-' : sprintf('%+.1f', $obtenu - $attendu),
            $ok,
        ];
    }

    private function texte(string $controle, string $attendu, ?string $obtenu): void
    {
        // Les noms de marchands sont saisis en majuscules dans la source : comparaison sans casse.
        $ok = $obtenu !== null && mb_strtolower(trim($obtenu)) === mb_strtolower(trim($attendu));
        $this->lignes[] = [$controle, $attendu, $obtenu ?? 'non disponible', '-', $ok];
    }

    /**
     * La valeur attendue est « non disponible » : toute valeur chiffrée (0, 100 %...) est un écart.
     *
     * @param  mixed  $obtenu  null = non disponible (attendu) ; 'absent' = ligne manquante
     */
    private function nonDisponible(string $controle, $obtenu): void
    {
        $this->lignes[] = [
            $controle,
            'non disponible',
            $obtenu === null ? 'non disponible' : (string) $obtenu,
            '-',
            $obtenu === null,
        ];
    }
}
