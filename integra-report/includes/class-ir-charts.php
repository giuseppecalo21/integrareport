<?php
/**
 * Grafici e cruscotto di sintesi del report.
 *
 * Regola di fondo, la stessa del resto del plugin: i grafici non introducono numeri nuovi. Ogni
 * valore disegnato è il risultato di un indicatore già calcolato dal motore (nodo "K:CHIAVE@PERIODO")
 * o un dato estratto e verificato; le uniche elaborazioni sono rappresentazioni dirette (quote
 * percentuali di una composizione, conteggio degli esiti). Se un indicatore è "non valutabile" non
 * viene disegnato; se mancano i valori necessari il grafico non compare.
 *
 * Ogni grafico è associato a una tabella del capitolo e compare subito dopo di essa: i valori
 * esatti e tracciabili restano nella tabella, il grafico ne dà la lettura immediata.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class IR_Charts
{
    private array $state;
    private array $calc;
    private array $nodes;
    private array $P;

    /** Indicatori con soglia usati nel conteggio degli esiti del cruscotto. */
    private const OUTCOME_KEYS = ['ROE', 'ROI', 'ROS', 'ROA', 'NET_M', 'EBITDA_M', 'CR', 'QR', 'CASH_R', 'DSO', 'CCC', 'CCN', 'AUTONOMIA', 'INDEBITAMENTO', 'PN_TERZI', 'MS_PRIMARIO', 'MS_SECONDARIO', 'PFN_EBITDA', 'PFN_PN', 'LEVERAGE', 'COPERTURA_OF', 'OF_RICAVI', 'ZSCORE'];
    /** Chiave del nodo => chiave della soglia nei parametri (quando diversa). */
    private const SOGLIA_KEY = ['CASH_R' => 'CASH_RATIO', 'NET_M' => 'NET_MARGIN'];

    public function __construct(array $state, ?array $calc = null)
    {
        $this->state = $state;
        $this->calc = $calc ?? ($state['kpi'] ?? []);
        $this->nodes = $this->calc['nodes'] ?? [];
        $this->P = IR_Params::get();
    }

    // ------------------------------------------------------------------ accesso ai dati

    private function annual(): array
    {
        return $this->calc['periods']['annual'] ?? [];
    }

    private function last(): ?string
    {
        return $this->calc['periods']['last'] ?? null;
    }

    private function prev(string $p): ?string
    {
        $a = $this->annual();
        $i = array_search($p, $a, true);
        return $i !== false && $i > 0 ? $a[$i - 1] : null;
    }

    private function node(string $key, string $p): ?array
    {
        return $this->nodes["$key@$p"] ?? null;
    }

    private function v(string $key, string $p): ?float
    {
        $n = $this->node($key, $p);
        return $n && $n['value'] !== null ? (float) $n['value'] : null;
    }

    /** Valore di un dato estratto (V:CODICE@PERIODO), solo se verificato. */
    private function d(string $code, string $p): ?float
    {
        $e = $this->calc['data']["$code@$p"] ?? null;
        if (!$e || ($e['status'] ?? '') === 'conflict' || ($e['status'] ?? '') === 'excluded' || $e['value'] === null) {
            return null;
        }
        return (float) $e['value'];
    }

    private function display(string $key, string $p): string
    {
        $n = $this->node($key, $p);
        return $n['display'] ?? IR_Format::value($n['value'], $n['unit']);
    }

    private static function plabel(string $p): string
    {
        return IR_Format::period_label($p);
    }

    /** Ultimi esercizi (al massimo $max) in cui la chiave ha un valore. */
    private function periods_with(array $keys, int $max = 5): array
    {
        $out = [];
        foreach ($this->annual() as $p) {
            foreach ($keys as $k) {
                if ($this->v($k, $p) !== null) {
                    $out[] = $p;
                    break;
                }
            }
        }
        return array_slice($out, -$max);
    }

    // ------------------------------------------------------------------ grafici per tabella

    /**
     * Grafici da mostrare dopo una tabella.
     * @return array<int, array> specifiche dei grafici
     */
    public function for_table(string $tableId): array
    {
        if (!$this->nodes) {
            return [];
        }
        $out = match ($tableId) {
            'ce_va' => [$this->trend_ce(), $this->waterfall_ce(), $this->margins()],
            'sp_finanziario' => [$this->composition('impieghi'), $this->composition('fonti')],
            'indici_reddituali' => [$this->redditivita()],
            'indici_liquidita' => [$this->zones_chart('liquidita', 'Indici di liquidità rispetto alle soglie di riferimento', ['CR', 'QR', 'CASH_R', 'DSO'])],
            'indici_solidita' => [$this->zones_chart('solidita', 'Indici di solidità rispetto alle soglie di riferimento', ['AUTONOMIA', 'INDEBITAMENTO', 'MS_PRIMARIO', 'MS_SECONDARIO'])],
            'indici_finanziari' => [$this->zones_chart('finanziari', 'Sostenibilità del debito rispetto alle soglie di riferimento', ['PFN_EBITDA', 'PFN_PN', 'LEVERAGE', 'COPERTURA_OF', 'OF_RICAVI'])],
            'pfn' => [$this->pfn_trend()],
            'zscore' => [$this->zscore_chart()],
            'rendiconto' => [$this->cashflow()],
            'ccc' => [$this->cycle()],
            'dscr' => [$this->dscr_chart()],
            'stress' => [$this->stress_chart()],
            default => [],
        };
        return array_values(array_filter($out));
    }

    /** Ricavi, EBITDA e risultato netto per esercizio. */
    private function trend_ce(string $id = 'trend_ce'): ?array
    {
        $periods = $this->periods_with(['RICAVI']);
        if (!$periods) {
            return null;
        }
        $series = [];
        foreach (['RICAVI' => 'Ricavi', 'EBITDA' => 'EBITDA', 'UTILE' => 'Risultato d\'esercizio'] as $k => $name) {
            $vals = array_map(fn($p) => $this->v($k, $p), $periods);
            if (array_filter($vals, fn($v) => $v !== null)) {
                $series[] = ['name' => $name, 'values' => $vals];
            }
        }
        return [
            'id' => $id,
            'kind' => 'columns',
            'title' => 'Ricavi, EBITDA e risultato d\'esercizio',
            'subtitle' => 'Importi in euro' . (count($periods) > 1 ? ', esercizi ' . self::plabel(reset($periods)) . '-' . self::plabel(end($periods)) : ', esercizio ' . self::plabel(reset($periods))),
            'categories' => array_map([self::class, 'plabel'], $periods),
            'series' => $series,
            'unit' => 'eur',
            'note' => 'Tra parentesi i valori dell\'ultimo esercizio; i valori completi sono nella tabella del Conto Economico riclassificato.',
        ];
    }

    /**
     * Cascata del Conto Economico dell'ultimo esercizio. Disegnata solo se i passaggi si chiudono
     * esattamente sul risultato di bilancio (controlli di quadratura superati).
     */
    private function waterfall_ce(): ?array
    {
        $p = $this->last();
        if (!$p) {
            return null;
        }
        $vp = $this->v('VP', $p);
        $est = $this->v('COSTI_EST', $p);
        $pers = $this->d('CE_B9', $p);
        $ebitda = $this->v('EBITDA', $p);
        $amm = $this->v('AMM_ACC', $p);
        $ebit = $this->v('EBIT', $p);
        $fin = $this->v('SALDO_FIN', $p);
        $rett = $this->d('CE_D_TOT', $p);
        $ebt = $this->v('EBT', $p);
        $imp = $this->v('IMPOSTE', $p);
        $utile = $this->v('UTILE', $p);
        foreach ([$vp, $est, $pers, $ebitda, $amm, $ebit, $fin, $rett, $ebt, $imp, $utile] as $x) {
            if ($x === null) {
                return null;
            }
        }
        $closes = abs($vp - $est - $pers - $ebitda) < 1 && abs($ebitda - $amm - $ebit) < 1 && abs($ebit + $fin + $rett - $ebt) < 1 && abs($ebt - $imp - $utile) < 1;
        if (!$closes) {
            return null;
        }
        $steps = [
            ['label' => 'Valore della produzione', 'value' => $vp, 'kind' => 'total'],
            ['label' => 'Costi esterni', 'value' => -$est, 'kind' => 'delta'],
            ['label' => 'Costo del personale', 'value' => -$pers, 'kind' => 'delta'],
            ['label' => 'EBITDA', 'value' => $ebitda, 'kind' => 'total'],
            ['label' => 'Amm.ti e accant.ti', 'value' => -$amm, 'kind' => 'delta'],
            ['label' => 'EBIT', 'value' => $ebit, 'kind' => 'total'],
            ['label' => 'Gestione finanziaria', 'value' => $fin, 'kind' => 'delta'],
        ];
        if (abs($rett) >= 1) {
            $steps[] = ['label' => 'Rettifiche di valore', 'value' => $rett, 'kind' => 'delta'];
        }
        $steps[] = ['label' => 'Risultato ante imposte', 'value' => $ebt, 'kind' => 'total'];
        $steps[] = ['label' => 'Imposte', 'value' => -$imp, 'kind' => 'delta'];
        $steps[] = ['label' => 'Risultato d\'esercizio', 'value' => $utile, 'kind' => 'total'];
        return [
            'id' => 'waterfall_ce',
            'kind' => 'waterfall',
            'title' => 'Dal valore della produzione al risultato d\'esercizio',
            'subtitle' => 'Esercizio ' . self::plabel($p) . ', importi in euro',
            'steps' => $steps,
            'unit' => 'eur',
            'note' => 'Ogni barra intermedia corrisponde a una voce del Conto Economico riclassificato; i passaggi si chiudono sul risultato di bilancio.',
        ];
    }

    private function margins(): ?array
    {
        $periods = $this->periods_with(['EBITDA_M', 'ROS', 'NET_M']);
        if (count($periods) < 2) {
            return null;
        }
        $series = [];
        foreach (['EBITDA_M' => 'EBITDA margin', 'ROS' => 'EBIT margin (ROS)', 'NET_M' => 'Margine netto'] as $k => $name) {
            $vals = array_map(fn($p) => $this->v($k, $p), $periods);
            if (array_filter($vals, fn($v) => $v !== null)) {
                $series[] = ['name' => $name, 'values' => $vals];
            }
        }
        return [
            'id' => 'margins',
            'kind' => 'lines',
            'title' => 'Marginalità sui ricavi',
            'subtitle' => 'Valori percentuali per esercizio',
            'categories' => array_map([self::class, 'plabel'], $periods),
            'series' => $series,
            'unit' => 'pct',
        ];
    }

    /** Composizione percentuale di impieghi o fonti (SP riclassificato finanziario). */
    private function composition(string $what): ?array
    {
        $parts = $what === 'impieghi'
            ? ['AI' => 'Attivo immobilizzato', 'DI' => 'Rimanenze', 'LD' => 'Liquidità differite', 'LI' => 'Liquidità immediate']
            : ['PN' => 'Patrimonio netto', 'PCNS' => 'Passivo consolidato', 'PC' => 'Passivo corrente'];
        $rows = [];
        foreach (array_slice($this->annual(), -3) as $p) {
            $segs = [];
            foreach ($parts as $k => $name) {
                $v = $this->v($k, $p);
                if ($v === null || $v < 0) {
                    continue 2; // valori negativi (es. PN negativo): la composizione percentuale non è rappresentabile
                }
                $segs[] = ['name' => $name, 'value' => $v];
            }
            if (array_sum(array_column($segs, 'value')) > 0) {
                $rows[] = ['label' => self::plabel($p), 'segments' => $segs];
            }
        }
        if (!$rows) {
            return null;
        }
        return [
            'id' => 'comp_' . $what,
            'kind' => 'stack100',
            'title' => $what === 'impieghi' ? 'Composizione degli impieghi' : 'Composizione delle fonti di finanziamento',
            'subtitle' => 'Quote percentuali sul totale dello Stato Patrimoniale riclassificato',
            'rows' => $rows,
            'note' => 'Quote calcolate sugli importi della tabella dello Stato Patrimoniale riclassificato (schema finanziario).',
        ];
    }

    private function redditivita(): ?array
    {
        $periods = $this->periods_with(['ROE', 'ROI', 'ROS']);
        if (count($periods) >= 2) {
            $series = [];
            foreach (['ROE' => 'ROE', 'ROI' => 'ROI', 'ROS' => 'ROS'] as $k => $name) {
                $vals = array_map(fn($p) => $this->v($k, $p), $periods);
                if (array_filter($vals, fn($v) => $v !== null)) {
                    $series[] = ['name' => $name, 'values' => $vals];
                }
            }
            return [
                'id' => 'redditivita',
                'kind' => 'lines',
                'title' => 'Indici di redditività per esercizio',
                'subtitle' => 'Valori percentuali',
                'categories' => array_map([self::class, 'plabel'], $periods),
                'series' => $series,
                'unit' => 'pct',
            ];
        }
        return $this->zones_chart('redditivita', 'Indici di redditività rispetto alle soglie di riferimento', ['ROE', 'ROI', 'ROS', 'ROA']);
    }

    /** Soglia (verde/rosso) di un indicatore, dai parametri del modello. */
    private function soglia(string $key): ?array
    {
        return $this->P['soglie'][self::SOGLIA_KEY[$key] ?? $key] ?? null;
    }

    private function zones_chart(string $id, string $title, array $keys, ?string $p = null): ?array
    {
        $p = $p ?? $this->last();
        if (!$p) {
            return null;
        }
        $rows = [];
        foreach ($keys as $k) {
            $n = $this->node($k, $p);
            $s = $this->soglia($k);
            if (!$n || $n['value'] === null || !$s) {
                continue;
            }
            $rows[] = $this->zone_row($n, $s, $k);
        }
        if (!$rows) {
            return null;
        }
        return [
            'id' => 'zones_' . $id,
            'kind' => 'zones',
            'title' => $title,
            'subtitle' => 'Esercizio ' . self::plabel($p) . ' — fasce: verde adeguato, giallo attenzione, rosso critico',
            'rows' => $rows,
            'note' => 'Soglie di prassi adottate dal modello (fonti nella sezione "Fonti normative e bibliografia"); i valori esatti sono nella tabella precedente.',
        ];
    }

    private function zone_row(array $n, array $s, string $key): array
    {
        $unit = $n['unit'];
        $fmt = static fn(float $v) => IR_Format::value($v, $unit);
        $short = [
            'CR' => 'Current ratio', 'QR' => 'Quick ratio', 'CASH_R' => 'Cash ratio', 'DSO' => 'Giorni di incasso (DSO)',
            'AUTONOMIA' => 'Autonomia finanziaria', 'INDEBITAMENTO' => 'Indebitamento', 'MS_PRIMARIO' => 'Quoziente primario', 'MS_SECONDARIO' => 'Quoziente secondario',
            'PFN_EBITDA' => 'PFN / EBITDA', 'PFN_PN' => 'PFN / Patrimonio netto', 'LEVERAGE' => 'Leverage', 'COPERTURA_OF' => 'Copertura oneri finanziari', 'OF_RICAVI' => 'Oneri finanziari / Ricavi',
            'ROE' => 'ROE', 'ROI' => 'ROI', 'ROS' => 'ROS', 'ROA' => 'ROA', 'DSCR' => 'DSCR a 12 mesi', 'DSCR2' => 'DSCR — approccio 2',
        ][$key] ?? $n['label'];
        return [
            'label' => $short,
            'unit' => $unit,
            'dir' => $s['dir'],
            'good' => (float) $s['good'],
            'bad' => (float) $s['bad'],
            'fmt_th' => [(string) (float) $s['good'] => $fmt((float) $s['good']), (string) (float) $s['bad'] => $fmt((float) $s['bad'])],
            'markers' => [['value' => (float) $n['value'], 'display' => $n['display'] ?? $fmt((float) $n['value']), 'level' => $n['eval']['level'] ?? null]],
        ];
    }

    private function pfn_trend(): ?array
    {
        $periods = $this->periods_with(['PFN']);
        if (!$periods) {
            return null;
        }
        $series = [['name' => 'Posizione finanziaria netta', 'values' => array_map(fn($p) => $this->v('PFN', $p), $periods)]];
        $eb = array_map(fn($p) => $this->v('EBITDA', $p), $periods);
        if (array_filter($eb, fn($v) => $v !== null)) {
            $series[] = ['name' => 'EBITDA', 'values' => $eb];
        }
        return [
            'id' => 'pfn_trend',
            'kind' => 'columns',
            'title' => 'Posizione finanziaria netta ed EBITDA',
            'subtitle' => 'Importi in euro; PFN positiva = indebitamento netto, negativa = cassa netta',
            'categories' => array_map([self::class, 'plabel'], $periods),
            'series' => $series,
            'unit' => 'eur',
        ];
    }

    private function zscore_chart(): ?array
    {
        $periods = $this->periods_with(['ZSCORE']);
        if (!$periods) {
            return null;
        }
        $zp = $this->P['zscore'][$this->calc['zmodel'] ?? 'Z2'] ?? null;
        if (!$zp) {
            return null;
        }
        $markers = [];
        foreach ($periods as $p) {
            $n = $this->node('ZSCORE', $p);
            $markers[] = ['value' => (float) $n['value'], 'display' => IR_Format::num($n['value'], 2), 'label' => count($periods) > 1 ? self::plabel($p) : '', 'level' => $n['eval']['level'] ?? null];
        }
        return [
            'id' => 'zscore',
            'kind' => 'zones',
            'title' => 'Z-Score di Altman e zone di classificazione',
            'subtitle' => $zp['nome'] . ' — rosso: rischio, giallo: zona grigia, verde: zona sicura',
            'markers_labels' => count($periods) > 1,
            'rows' => [[
                'label' => 'Z-Score ' . self::plabel(end($periods)),
                'unit' => 'z',
                'dir' => 'high',
                'good' => (float) $zp['safe'],
                'bad' => (float) $zp['distress'],
                'fmt_th' => [(string) (float) $zp['safe'] => IR_Format::num($zp['safe'], 2), (string) (float) $zp['distress'] => IR_Format::num($zp['distress'], 2)],
                'markers' => $markers,
            ]],
            'note' => 'Strumento di screening statistico, complementare all\'analisi qualitativa. Soglie: ' . $this->P['zscore']['fonte'] . '.',
        ];
    }

    private function cashflow(): ?array
    {
        $periods = [];
        foreach ($this->annual() as $p) {
            if ($this->v('RF_A', $p) !== null) {
                $periods[] = $p;
            }
        }
        $periods = array_slice($periods, -5);
        if (!$periods) {
            return null;
        }
        $series = [];
        foreach (['RF_A' => 'Gestione operativa', 'RF_B' => 'Investimenti', 'RF_C' => 'Finanziamenti'] as $k => $name) {
            $series[] = ['name' => $name, 'values' => array_map(fn($p) => $this->v($k, $p), $periods)];
        }
        return [
            'id' => 'cashflow',
            'kind' => 'columns',
            'title' => 'Flussi finanziari per area di gestione',
            'subtitle' => 'Importi in euro, dal rendiconto finanziario',
            'categories' => array_map([self::class, 'plabel'], $periods),
            'series' => $series,
            'unit' => 'eur',
        ];
    }

    private function cycle(): ?array
    {
        $p = $this->last();
        if (!$p) {
            return null;
        }
        $rows = [];
        $map = ['DSO' => 'Giorni medi di incasso (DSO)', 'DIO' => 'Giorni medi di giacenza (DIO)', 'DPO' => 'Giorni medi di pagamento (DPO)', 'CCC' => 'Ciclo di cassa (CCC)'];
        foreach ($map as $k => $label) {
            $v = $this->v($k, $p);
            if ($v !== null) {
                $rows[] = ['label' => $label, 'value' => $v, 'display' => $this->display($k, $p), 'color' => $k === 'CCC' ? 3 : 0];
            }
        }
        if (count($rows) < 2) {
            return null;
        }
        return [
            'id' => 'cycle',
            'kind' => 'hbars',
            'title' => 'Componenti del ciclo di cassa',
            'subtitle' => 'Esercizio ' . self::plabel($p) . ', giorni',
            'rows' => $rows,
            'unit' => 'gg',
        ];
    }

    private function dscr_chart(): ?array
    {
        $rows = [];
        foreach (['DSCR', 'DSCR2'] as $k) {
            $n = $this->node($k, 'prosp');
            if (!$n || $n['value'] === null) {
                continue;
            }
            $s = $k === 'DSCR' ? $this->soglia('DSCR') : ['dir' => 'high', 'good' => 1.0, 'bad' => 1.0];
            $rows[] = $this->zone_row($n, $s, $k);
        }
        if (!$rows) {
            return null;
        }
        return [
            'id' => 'dscr',
            'kind' => 'zones',
            'title' => 'DSCR a 12 mesi rispetto alle soglie',
            'subtitle' => 'Rapporto tra flussi al servizio del debito e servizio del debito',
            'rows' => $rows,
            'note' => 'Soglia di prassi del modello: ≥ 1,1 adeguato; tra 1,0 e 1,1 attenzione; < 1,0 segnale di allarme.',
        ];
    }

    private function stress_chart(): ?array
    {
        $rows = [];
        foreach ($this->P['stress']['scenari'] as $i => $s) {
            $n = $this->node('STRESS_DSCR', 'S' . $i);
            if ($n && $n['value'] !== null) {
                $rows[] = ['label' => 'Scenario ' . mb_strtolower($s['nome']), 'value' => (float) $n['value'], 'display' => IR_Format::num($n['value'], 2) . ($n['eval'] ? ' · ' . IR_Calculator::level_label($n['eval']['level']) : '')];
            }
        }
        if (!$rows) {
            return null;
        }
        $s = $this->soglia('DSCR');
        return [
            'id' => 'stress',
            'kind' => 'hbars',
            'title' => 'DSCR nei diversi scenari di stress',
            'subtitle' => 'Linee tratteggiate: soglie di attenzione e di allarme',
            'rows' => $rows,
            'refs' => [['value' => (float) $s['bad'], 'label' => 'allarme ' . IR_Format::num($s['bad'], 1)], ['value' => (float) $s['good'], 'label' => 'adeguato ' . IR_Format::num($s['good'], 1)]],
            'unit' => 'ratio',
        ];
    }

    // ------------------------------------------------------------------ cruscotto di sintesi

    /**
     * Cruscotto della prima pagina: riquadri con i numeri chiave dell'ultimo esercizio, conteggio
     * degli esiti degli indicatori e andamento economico. Null se i KPI non sono calcolati.
     */
    public function dashboard(): ?array
    {
        $p = $this->last();
        if (!$p || !$this->nodes) {
            return null;
        }
        $pp = $this->prev($p);
        $tiles = [];
        $tile = function (string $key, string $label, ?string $sub = null, ?string $level = null, ?string $p2 = null) use (&$tiles, $p) {
            $per = $p2 ?? $p;
            $n = $this->node($key, $per);
            if (!$n || $n['value'] === null) {
                return;
            }
            $unit = $n['unit'];
            $val = $unit === 'eur' ? IR_Chart_Render::compact((float) $n['value'], 'eur') : ($n['display'] ?? IR_Format::value($n['value'], $unit));
            // esito: quello dell'indicatore citato nella riga secondaria (es. margine EBITDA), altrimenti il proprio
            $own = $n['eval']['level'] ?? null;
            $lvl = $level ?? $own;
            $text = $lvl === null ? null : ($level === null && !empty($n['eval']['text']) ? preg_replace('/\s*\((safe|grey|distress)\)$/', '', $n['eval']['text']) : IR_Calculator::level_label($lvl));
            $tiles[] = ['key' => $key, 'label' => $label, 'value' => $val, 'ref' => "K:$key@$per", 'sub' => $sub, 'level' => $lvl, 'level_text' => $text];
        };

        $var = $pp ? $this->node('VAR_RICAVI', $p) : null;
        $tile('RICAVI', 'Ricavi', $var && $var['value'] !== null ? ($var['value'] >= 0 ? '+' : '') . IR_Format::value($var['value'], 'pct') . ' rispetto al ' . self::plabel($pp) : null, null);
        $m = $this->node('EBITDA_M', $p);
        $tile('EBITDA', 'EBITDA', $m && $m['value'] !== null ? 'Margine ' . IR_Format::value($m['value'], 'pct') . ' sui ricavi' : null, $m['eval']['level'] ?? null);
        $nm = $this->node('NET_M', $p);
        $tile('UTILE', ($this->v('UTILE', $p) ?? 0) < 0 ? 'Perdita d\'esercizio' : 'Utile d\'esercizio', $nm && $nm['value'] !== null ? 'Margine netto ' . IR_Format::value($nm['value'], 'pct') : null, $nm['eval']['level'] ?? null);
        $pe = $this->node('PFN_EBITDA', $p);
        $pfn = $this->v('PFN', $p);
        $tile('PFN', 'Posizione finanziaria netta', $pe && $pe['value'] !== null ? 'PFN / EBITDA ' . IR_Format::value($pe['value'], 'x') : ($pfn !== null && $pfn < 0 ? 'Cassa netta' : null), $pe['eval']['level'] ?? null);
        $au = $this->node('AUTONOMIA', $p);
        $tile('PN', 'Patrimonio netto', $au && $au['value'] !== null ? 'Autonomia finanziaria ' . IR_Format::value($au['value'], 'pct') : null, $au['eval']['level'] ?? null);
        $tile('ZSCORE', 'Z-Score di Altman');
        $tile('CR', 'Current ratio', 'Attivo corrente / Passivo corrente');
        if ($this->v('DSCR', 'prosp') !== null) {
            $tile('DSCR', 'DSCR a 12 mesi', 'Prospettico', null, 'prosp');
        } else {
            $tile('ROI', 'ROI', 'Redditività del capitale investito');
        }

        // esiti degli indicatori dell'ultimo esercizio
        $count = ['good' => 0, 'warn' => 0, 'bad' => 0];
        $lists = ['good' => [], 'warn' => [], 'bad' => []];
        foreach (self::OUTCOME_KEYS as $k) {
            $n = $this->node($k, $p);
            $lvl = $n['eval']['level'] ?? null;
            if ($n && $n['value'] !== null && isset($count[$lvl])) {
                $count[$lvl]++;
                $lists[$lvl][] = ['label' => $n['label'], 'value' => $n['display'] ?? IR_Format::value($n['value'], $n['unit']), 'ref' => "K:$k@$p"];
            }
        }
        $dscr = $this->node('DSCR', 'prosp');
        if ($dscr && $dscr['value'] !== null && isset($count[$dscr['eval']['level'] ?? ''])) {
            $count[$dscr['eval']['level']]++;
            $lists[$dscr['eval']['level']][] = ['label' => $dscr['label'], 'value' => IR_Format::num($dscr['value'], 2), 'ref' => 'K:DSCR@prosp'];
        }
        $outcome = null;
        if (array_sum($count) > 0) {
            $outcome = [
                'id' => 'outcome',
                'kind' => 'donut',
                'title' => 'Esito degli indicatori con soglia di riferimento',
                'subtitle' => 'Esercizio ' . self::plabel($p),
                'center' => 'indicatori',
                'segments' => [
                    ['name' => 'adeguati', 'value' => $count['good'], 'color' => IR_Chart_Render::STATUS['good']],
                    ['name' => 'da tenere sotto osservazione', 'value' => $count['warn'], 'color' => IR_Chart_Render::STATUS['warn']],
                    ['name' => 'critici', 'value' => $count['bad'], 'color' => IR_Chart_Render::STATUS['bad']],
                ],
            ];
        }
        if (!$tiles && !$outcome) {
            return null;
        }
        return [
            'title' => 'Cruscotto di sintesi',
            'subtitle' => 'Principali grandezze e indicatori dell\'esercizio ' . self::plabel($p),
            'period' => $p,
            'tiles' => $tiles,
            'outcome' => $outcome,
            'counts' => $count,
            'attention' => array_merge($lists['bad'], $lists['warn']),
            'strengths' => $lists['good'],
            'charts' => array_values(array_filter([$this->trend_ce('dash_trend'), $this->composition('fonti')])),
            'note' => 'Valori calcolati sui bilanci d\'esercizio esaminati; formule, soglie e dettaglio nei capitoli del report. Importi in forma abbreviata: i valori esatti sono nelle tabelle.',
        ];
    }

    // ------------------------------------------------------------------ esportazione per il modello

    /** Specifica + SVG, per il modello condiviso con il visualizzatore web. */
    public static function with_svg(array $spec): array
    {
        $spec['svg'] = IR_Chart_Render::svg($spec, $spec['title']);
        return $spec;
    }
}
