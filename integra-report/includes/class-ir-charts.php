<?php
/**
 * Grafici del report: specifiche ricavate SOLO dai valori del motore di calcolo (nessun numero
 * nuovo) e disegnate in SVG statico, identico nella lettura a schermo, nella stampa e, come
 * immagine, nel file Word.
 *
 * Regole di disegno (metodo "dataviz"): una sola scala per grafico; colori categoriali nell'ordine
 * fisso della palette validata (al massimo tre serie insieme); colori di stato solo per i giudizi e
 * sempre con icona ed etichetta; barre ≤ 24 px con estremità arrotondata di 4 px; linee di 2 px;
 * marcatori con anello bianco di 2 px; griglia sottile e grigia; testi sempre nei colori del testo.
 * I valori sono etichettati con parsimonia: il dettaglio completo resta nelle tabelle del capitolo.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class IR_Charts
{
    // palette categoriale validata (slot 1-3) e colori di stato
    private const S1 = '#257de0';
    private const S2 = '#f47230';
    private const S3 = '#00b894';
    private const S4 = '#f2a600';
    private const S5 = '#ee7fac';
    private const INK = '#191919';
    private const INK2 = '#666666';
    private const GRID = '#e7e7e7';
    private const AXIS = '#c2c2c2';
    private const GOOD = '#0aac23';
    private const WARN = '#fbb315';
    private const BAD = '#dc3c3d';
    private const GOOD_TXT = '#006c10';
    private const FONT = 'Arial, Helvetica, sans-serif';
    private const W = 680;

    private array $calc;
    private array $state;
    private array $years;

    public function __construct(array $state, array $calc)
    {
        $this->state = $state;
        $this->calc = $calc;
        IR_Params::pin($calc['params'] ?? null);
        $this->years = array_values(array_map('strval', $calc['periods']['annual'] ?? []));
    }

    // ------------------------------------------------------------------ accesso ai valori

    private function node(string $key, string $p): ?float
    {
        $v = $this->calc['nodes']["$key@$p"]['value'] ?? null;
        return is_numeric($v) ? (float) $v : null;
    }

    private function data(string $code, string $p): ?float
    {
        $v = $this->calc['data']["$code@$p"]['value'] ?? null;
        return is_numeric($v) ? (float) $v : null;
    }

    private function evalOf(string $key, string $p): ?array
    {
        return $this->calc['nodes']["$key@$p"]['eval'] ?? null;
    }

    /** Valori di un indicatore per anno, solo gli anni con valore. */
    private function series(string $key, bool $isData = false): array
    {
        $out = [];
        foreach ($this->years as $y) {
            $v = $isData ? $this->data($key, $y) : $this->node($key, $y);
            if ($v !== null) {
                $out[$y] = $v;
            }
        }
        return $out;
    }

    private function last(): ?string
    {
        return $this->years ? end($this->years) : null;
    }

    // ------------------------------------------------------------------ insiemi di grafici

    /** Cruscotto di sintesi: i grafici della prima pagina del report. */
    public function dashboard(): array
    {
        $out = [];
        foreach ([$this->tiles(), $this->trendColumns(), $this->marginLines(), $this->scorecard(), $this->structureLast()] as $c) {
            if ($c) {
                $out[] = $c;
            }
        }
        return $out;
    }

    /** Grafici di un capitolo, con la tabella dopo cui collocarli (anchor). */
    public function forSection(string $sid): array
    {
        $list = match ($sid) {
            'S3' => [[$this->structureYears(), 'sp_finanziario']],
            'S4' => [[$this->waterfall(), 'ce_va'], [$this->trendColumns('S4'), 'ce_va']],
            'S5' => [[$this->marginLines('S5'), 'indici_reddituali'], [$this->returnLines(), 'indici_reddituali'], [$this->liquidityLines(), 'indici_liquidita'], [$this->scorecard('S5'), 'benchmark']],
            'S6' => [[$this->cashflow(), 'rendiconto']],
            'S7' => [[$this->zscore(), 'zscore']],
            'S9' => [[$this->columnsOf('S9', 'PFN', 'Posizione finanziaria netta negli esercizi', 'Valori positivi: debiti finanziari superiori alla liquidità', self::S1), 'pfn']],
            'S10' => [[$this->cashCycle(), 'ccc']],
            'S13' => [[$this->dscr(), 'dscr']],
            'S14' => [[$this->stress(), 'stress']],
            'S16' => [[$this->columnsOf('S16', 'CCN', 'Capitale circolante netto negli esercizi', 'Attivo corrente meno passivo corrente', self::S1), 'ccn']],
            'S21' => [[$this->rating(), null]],
            default => [],
        };
        $out = [];
        foreach ($list as [$c, $anchor]) {
            if ($c) {
                $c['anchor'] = $anchor;
                $out[] = $c;
            }
        }
        return $out;
    }

    private function chart(string $id, string $title, string $subtitle, string $svg, int $h, string $note = ''): array
    {
        $id = strtolower($id); // l'identificativo diventa anche il nome del file dell'immagine
        return ['type' => 'chart', 'id' => $id, 'title' => $title, 'subtitle' => $subtitle, 'note' => $note, 'svg' => $svg, 'w' => self::W, 'h' => $h, 'hash' => substr(md5($svg), 0, 12)];
    }

    // ------------------------------------------------------------------ specifiche

    private function tiles(): ?array
    {
        $p = $this->last();
        if (!$p) {
            return null;
        }
        $defs = [
            ['Ricavi', 'RICAVI', false, true, 'eur'],
            ['EBITDA', 'EBITDA', false, true, 'eur'],
            ['Utile netto', 'UTILE', false, true, 'eur'],
            ['Patrimonio netto', 'PN', false, true, 'eur'],
            ['Liquidità', 'SP_CIV', true, true, 'eur'],
            ['EBITDA margin', 'EBITDA_M', false, true, 'pct'],
        ];
        $tiles = [];
        foreach ($defs as [$label, $key, $isData, $upGood, $unit]) {
            $s = $this->series($key, $isData);
            if (!isset($s[$p])) {
                continue;
            }
            $tiles[] = ['ref' => ($isData ? 'V:' : 'K:') . "$key@$p", 'label' => $label, 'series' => $s, 'up_good' => $upGood, 'unit' => $unit];
        }
        if (count($tiles) < 3) {
            return null;
        }
        $tiles = array_slice($tiles, 0, 6);
        $cols = 3;
        $tw = (self::W - 2 * 12) / $cols;
        $th = 136;
        $rows = (int) ceil(count($tiles) / $cols);
        $h = $rows * $th + ($rows - 1) * 12;
        $g = '';
        foreach ($tiles as $i => $t) {
            $x = ($i % $cols) * ($tw + 12);
            $y = intdiv($i, $cols) * ($th + 12);
            $g .= $this->tile($x, $y, $tw, $th, $t, $p);
        }
        return $this->chart('dash-tiles', "I numeri chiave dell'esercizio {$p}", 'Valore, variazione sull\'esercizio precedente e andamento negli esercizi analizzati', $this->svg($h, $g), $h);
    }

    private function tile(float $x, float $y, float $w, float $h, array $t, string $p): string
    {
        $s = $t['series'];
        $v = $s[$p];
        $ys = array_map('strval', array_keys($s));
        $o = '<g class="ir-tile-g" data-a="trace" data-ref="' . $this->x($t['ref']) . '" transform="translate(' . $this->f($x) . ',' . $this->f($y) . ')">';
        $o .= '<rect x="0.5" y="0.5" width="' . $this->f($w - 1) . '" height="' . $this->f($h - 1) . '" rx="12" fill="#ffffff" stroke="rgba(11,11,11,0.10)"/>';
        $o .= $this->text(16, 26, $t['label'], 12, self::INK2);
        $o .= $this->text(16, 60, $this->fmtVal($v, $t['unit']), 26, self::INK, 'start', 600);
        $prevKey = array_search((string) $p, $ys, true);
        if ($prevKey !== false && $prevKey > 0) {
            $pv = $s[$ys[$prevKey - 1]];
            if ($t['unit'] === 'pct') {
                $d = $v - $pv;
                $dTxt = ($d >= 0 ? '+' : '−') . IR_Format::num(abs($d), 1) . ' punti';
            } elseif (abs($pv) > 0.5 && $pv > 0) {
                $d = ($v - $pv) / abs($pv) * 100;
                $dTxt = ($d >= 0 ? '+' : '−') . IR_Format::num(abs($d), 1) . '%';
            } else {
                $d = $v - $pv;
                $dTxt = ($d >= 0 ? '+' : '−') . $this->fmtVal(abs($d), 'eur');
            }
            $good = ($d >= 0) === $t['up_good'];
            $col = abs($d) < 0.0001 ? self::INK2 : ($good ? self::GOOD_TXT : self::BAD);
            $o .= '<path d="' . ($d >= 0 ? 'M16,84 L25,84 L20.5,76 Z' : 'M16,76 L25,76 L20.5,84 Z') . '" fill="' . $col . '"/>';
            $o .= $this->text(30, 84, "{$dTxt} sul " . $ys[$prevKey - 1], 11.5, $col, 'start', 600);
        }
        // sparkline: grigio, ultimo punto in evidenza
        if (count($s) >= 2) {
            $vals = array_values($s);
            $min = min($vals);
            $max = max($vals);
            $sx = 16;
            $sw = $w - 32;
            $sy = 98;
            $sh = 16;
            $pts = [];
            $n = count($vals);
            foreach ($vals as $k => $vv) {
                $px = $sx + ($n === 1 ? 0 : $k * $sw / ($n - 1));
                $py = $sy + $sh - ($max > $min ? ($vv - $min) / ($max - $min) * $sh : $sh / 2);
                $pts[] = [$px, $py];
            }
            $o .= '<polyline points="' . implode(' ', array_map(fn($q) => $this->f($q[0]) . ',' . $this->f($q[1]), $pts)) . '" fill="none" stroke="#b5b5b5" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>';
            [$lx, $ly] = end($pts);
            $o .= '<circle cx="' . $this->f($lx) . '" cy="' . $this->f($ly) . '" r="4" fill="' . self::S1 . '" stroke="#ffffff" stroke-width="2"/>';
            $o .= $this->text($sx, $sy + $sh + 13, (string) array_key_first($s), 9.5, self::INK2) . $this->text($sx + $sw, $sy + $sh + 13, (string) array_key_last($s), 9.5, self::INK2, 'end');
        }
        return $o . '<title>' . $this->x($t['label'] . ': ' . implode(' · ', array_map(fn($y, $vv) => "$y " . $this->fmtVal($vv, $t['unit']), array_keys($s), $s))) . '</title></g>';
    }

    private function trendColumns(string $ctx = 'dash'): ?array
    {
        $series = [];
        foreach ([['Ricavi', 'RICAVI', self::S1], ['EBITDA', 'EBITDA', self::S2], ['Utile netto', 'UTILE', self::S3]] as [$n, $k, $c]) {
            $s = $this->series($k);
            if ($s) {
                $series[] = ['name' => $n, 'color' => $c, 'values' => $s];
            }
        }
        if (count($series) < 2 || count($this->years) < 1) {
            return null;
        }
        [$svg, $h] = $this->columns($series, 'eur');
        return $this->chart("$ctx-trend", 'Ricavi, EBITDA e utile negli esercizi', 'Importi in euro', $svg, $h);
    }

    private function columnsOf(string $ctx, string $key, string $title, string $sub, string $color): ?array
    {
        $s = $this->series($key);
        if (!$s) {
            return null;
        }
        [$svg, $h] = $this->columns([['name' => $title, 'color' => $color, 'values' => $s]], 'eur');
        return $this->chart("$ctx-" . strtolower($key), $title, $sub, $svg, $h);
    }

    private function marginLines(string $ctx = 'dash'): ?array
    {
        $series = [];
        foreach ([['EBITDA margin', 'EBITDA_M', self::S1], ['ROS (EBIT su ricavi)', 'ROS', self::S2], ['Utile su ricavi', 'NET_M', self::S3]] as [$n, $k, $c]) {
            $s = $this->series($k);
            if ($s) {
                $series[] = ['name' => $n, 'color' => $c, 'values' => $s];
            }
        }
        if (!$series || count($this->years) < 2) {
            return null;
        }
        [$svg, $h] = $this->lines($series, 'pct');
        return $this->chart("$ctx-margini", 'Margini sui ricavi', 'Percentuali sui ricavi delle vendite e delle prestazioni', $svg, $h);
    }

    private function liquidityLines(): ?array
    {
        $series = [];
        foreach ([['Current ratio', 'CR', self::S1], ['Quick ratio', 'QR', self::S2], ['Quoziente secondario di struttura', 'MS_SECONDARIO', self::S3]] as [$n, $k, $c]) {
            $s = $this->series($k);
            if ($s) {
                $series[] = ['name' => $n, 'color' => $c, 'values' => $s];
            }
        }
        if (!$series || count($this->years) < 2) {
            return null;
        }
        [$svg, $h] = $this->lines($series, 'x', 1.0, 'Riferimento 1,0');
        return $this->chart('S5-liquidita', 'Liquidità ed equilibrio di struttura', 'Rapporti (volte); sopra 1,0 le risorse coprono gli impieghi corrispondenti', $svg, $h);
    }

    private function scorecard(string $ctx = 'dash'): ?array
    {
        $p = $this->last();
        if (!$p) {
            return null;
        }
        $keys = [['EBITDA_M', 'EBITDA margin'], ['ROS', 'ROS'], ['ROE', 'ROE'], ['ROA', 'ROA'], ['CR', 'Current ratio'], ['QR', 'Quick ratio'],
            ['AUTONOMIA', 'Autonomia finanziaria'], ['MS_SECONDARIO', 'Quoziente secondario di struttura'], ['COPERTURA_OF', 'Copertura degli oneri finanziari'], ['PFN_EBITDA', 'PFN / EBITDA'], ['ZSCORE', 'Z-Score di Altman'], ['DSO', 'Giorni medi di incasso']];
        $rows = [];
        foreach ($keys as [$k, $label]) {
            $n = $this->calc['nodes']["$k@$p"] ?? null;
            if (!$n || !is_numeric($n['value']) || empty($n['eval']['level']) || !in_array($n['eval']['level'], ['good', 'warn', 'bad'], true)) {
                continue;
            }
            $rows[] = ['label' => $label, 'value' => $this->fmtVal((float) $n['value'], $n['unit']), 'level' => $n['eval']['level'], 'text' => (string) $n['eval']['text'], 'soglia' => (string) ($n['eval']['soglia'] ?? '')];
        }
        if (count($rows) < 3) {
            return null;
        }
        $rh = 40;
        $h = count($rows) * $rh + 30;
        $g = $this->text(0, 14, 'Indicatore', 11, self::INK2) . $this->text(250, 14, 'Valore ' . $p, 11, self::INK2, 'end') . $this->text(276, 14, 'Giudizio', 11, self::INK2) . $this->text(420, 14, 'Riferimento', 11, self::INK2);
        foreach ($rows as $i => $r) {
            $y = 30 + $i * $rh;
            $g .= '<line x1="0" x2="' . self::W . '" y1="' . ($y - 4) . '" y2="' . ($y - 4) . '" stroke="' . self::GRID . '" stroke-width="1"/>';
            $g .= $this->text(0, $y + 20, $r['label'], 13, self::INK, 'start', 600);
            $g .= $this->text(250, $y + 20, $r['value'], 13, self::INK, 'end', 600);
            $g .= $this->statusChip(276, $y + 6, $r['level'], $r['text']);
            $g .= $this->wrapText(420, $y + 15, $r['soglia'], 10.5, self::INK2, 44, 2);
        }
        return $this->chart("$ctx-pagella", "Gli indicatori in sintesi (esercizio {$p})", 'Giudizio del motore di calcolo rispetto alle soglie indicate, con icona e testo', $this->svg($h, $g), $h);
    }

    private function structureLast(): ?array
    {
        $p = $this->last();
        if (!$p) {
            return null;
        }
        $rows = $this->structureRows($p);
        if (!$rows) {
            return null;
        }
        [$svg, $h] = $this->segbars($rows);
        return $this->chart('dash-struttura', "Come è composto il patrimonio (esercizio {$p})", 'Impieghi e fonti in percentuale del totale', $svg, $h);
    }

    private function structureYears(): ?array
    {
        $rows = [];
        foreach ($this->years as $y) {
            foreach ($this->structureRows($y) as $r) {
                $r['label'] = $r['label'] . ' ' . $y;
                $rows[] = $r;
            }
        }
        if (!$rows) {
            return null;
        }
        [$svg, $h] = $this->segbars($rows);
        return $this->chart('S3-struttura', 'Struttura patrimoniale negli esercizi', 'Impieghi e fonti in percentuale del totale', $svg, $h);
    }

    private function structureRows(string $p): array
    {
        $rows = [];
        $ai = $this->node('AI', $p);
        $ld = $this->node('LD', $p);
        $li = $this->node('LI', $p);
        $di = $this->node('DI', $p);
        $at = $this->node('AT', $p);
        // rimanenze non lette: si disegna solo se il resto spiega già tutto l'attivo; una parte negativa falserebbe le percentuali
        $senzaDi = $di === null && $at !== null && $ai !== null && $ld !== null && $li !== null && abs($at - $ai - $ld - $li) <= 2;
        if ($ai !== null && $ld !== null && $li !== null && ($di !== null || $senzaDi) && min($ai, $ld, $li, $di ?? 0.0) >= 0) {
            $rows[] = ['label' => 'Impieghi', 'parts' => array_values(array_filter([
                ['name' => 'Attivo immobilizzato', 'value' => $ai, 'color' => self::S1],
                ['name' => 'Rimanenze', 'value' => $di ?? 0.0, 'color' => self::S2],
                ['name' => 'Liquidità differite', 'value' => $ld, 'color' => self::S3],
                ['name' => 'Liquidità immediate', 'value' => $li, 'color' => self::S4],
            ], fn($x) => $x['value'] > 0))];
        }
        $pn = $this->node('PN', $p);
        $pcns = $this->node('PCNS', $p);
        $pc = $this->node('PC', $p);
        if ($pn !== null && $pcns !== null && $pc !== null && $pn > 0 && min($pcns, $pc) >= 0) {
            $rows[] = ['label' => 'Fonti', 'parts' => array_values(array_filter([
                ['name' => 'Patrimonio netto', 'value' => $pn, 'color' => self::S1],
                ['name' => 'Passivo consolidato', 'value' => $pcns, 'color' => self::S2],
                ['name' => 'Passivo corrente', 'value' => $pc, 'color' => self::S3],
            ], fn($x) => $x['value'] > 0))];
        }
        return $rows;
    }

    private function waterfall(): ?array
    {
        $p = $this->last();
        if (!$p) {
            return null;
        }
        $vp = $this->node('VP', $p);
        $va = $this->node('VA', $p);
        $ebitda = $this->node('EBITDA', $p);
        $ebit = $this->node('EBIT', $p);
        $ebt = $this->node('EBT', $p);
        $ut = $this->node('UTILE', $p);
        if ($vp === null || $va === null || $ebitda === null || $ebit === null || $ebt === null || $ut === null) {
            return null;
        }
        $steps = [
            ['Valore della produzione', $vp, 'total'],
            ['Costi esterni', $va - $vp, 'delta'],
            ['Valore aggiunto', $va, 'total'],
            ['Costo del personale', $ebitda - $va, 'delta'],
            ['EBITDA', $ebitda, 'total'],
            ['Ammortamenti e accantonamenti', $ebit - $ebitda, 'delta'],
            ['EBIT', $ebit, 'total'],
            ['Gestione finanziaria', $ebt - $ebit, 'delta'],
            ['Imposte', $ut - $ebt, 'delta'],
            ['Utile netto', $ut, 'total'],
        ];
        [$svg, $h] = $this->bridge($steps);
        return $this->chart('S4-ponte', "Dal valore della produzione all'utile (esercizio {$p})", 'Ogni passaggio mostra quanto resta dopo ciascuna area di costo; importi in euro', $svg, $h);
    }

    private function zscore(): ?array
    {
        $s = $this->series('ZSCORE');
        if (!$s) {
            return null;
        }
        $zm = $this->calc['zmodel'] ?? 'Z2';
        $P = IR_Params::get()['zscore'][$zm] ?? null;
        if (!$P) {
            return null;
        }
        $lo = 0.0;
        $hi = max($P['safe'] * 1.6, max($s) * 1.1);
        $min = min(min($s) * 1.1, $lo);
        $zones = [['from' => $min, 'to' => $P['distress'], 'level' => 'bad', 'label' => 'Area di rischio'], ['from' => $P['distress'], 'to' => $P['safe'], 'level' => 'warn', 'label' => 'Area grigia'], ['from' => $P['safe'], 'to' => $hi, 'level' => 'good', 'label' => 'Area di sicurezza']];
        [$svg, $h] = $this->zoneBar($zones, $s, $min, $hi, 2);
        return $this->chart('S7-zscore', 'Z-Score di Altman rispetto alle aree di rischio', $P['nome'] . '; soglie ' . IR_Format::num($P['distress'], 2) . ' e ' . IR_Format::num($P['safe'], 2), $svg, $h);
    }

    /** ROE e ROI negli esercizi. */
    private function returnLines(): ?array
    {
        $series = [];
        foreach ([['ROE', 'ROE', self::S1], ['ROI', 'ROI', self::S2]] as [$n, $k, $c]) {
            $s = $this->series($k);
            if (count($s) >= 2) {
                $series[] = ['name' => $n, 'color' => $c, 'values' => $s];
            }
        }
        if (!$series) {
            return null;
        }
        [$svg, $h] = $this->lines($series, 'pct');
        $names = implode(' e ', array_column($series, 'name'));
        return $this->chart('S5-redditivita', 'Redditività del capitale negli esercizi', "$names, valori percentuali", $svg, $h);
    }

    /** Flussi del rendiconto finanziario per area di gestione. */
    private function cashflow(): ?array
    {
        $series = [];
        foreach ([['Gestione operativa', 'RF_A', self::S1], ['Investimenti', 'RF_B', self::S2], ['Finanziamenti', 'RF_C', self::S3]] as [$n, $k, $c]) {
            $s = $this->series($k);
            if ($s) {
                $series[] = ['name' => $n, 'color' => $c, 'values' => $s];
            }
        }
        if (count($series) < 3) {
            return null;
        }
        [$svg, $h] = $this->columns($series, 'eur');
        return $this->chart('S6-flussi', 'Flussi finanziari per area di gestione', 'Importi in euro; valori negativi: liquidità assorbita', $svg, $h);
    }

    private function cashCycle(): ?array
    {
        $p = $this->last();
        if (!$p) {
            return null;
        }
        $rows = [];
        // lo stesso DPO usato nel calcolo: se comprende i debiti di gruppo, le barre devono tornare con il risultato
        $dpo = str_contains((string) ($this->calc['nodes']["CCC@$p"]['formula'] ?? ''), 'complessivo') ? 'DPO_TOT' : 'DPO';
        foreach (['DSO' => 'Giorni medi di incasso', 'DIO' => 'Giorni medi di giacenza', $dpo => $dpo === 'DPO' ? 'Giorni medi di pagamento' : 'Pagamento (anche gruppo)', 'CCC' => 'Ciclo di cassa'] as $k => $label) {
            $v = $this->node($k, $p);
            if ($v !== null) {
                $rows[] = ['label' => $label, 'value' => $v, 'display' => $this->fmtVal($v, 'gg'), 'color' => $k === 'CCC' ? self::S2 : self::S1];
            }
        }
        if (count($rows) < 2) {
            return null;
        }
        [$svg, $h] = $this->hbars($rows);
        return $this->chart('S10-ciclo', "Le componenti del ciclo di cassa (esercizio {$p})", 'Giorni stimati sui saldi di bilancio; ciclo di cassa = incasso + giacenza − pagamento', $svg, $h);
    }

    private function dscr(): ?array
    {
        $v = $this->node('DSCR', 'prosp');
        $s = IR_Params::get()['soglie']['DSCR'] ?? null;
        if ($v === null || !$s) {
            return null;
        }
        [$bad, $good] = [(float) $s['bad'], (float) $s['good']];
        $hi = max($good * 2, $v * 1.1);
        $min = min(0.0, $v * 1.1);
        $zones = [['from' => $min, 'to' => $bad, 'level' => 'bad', 'label' => 'Segnale di allarme'], ['from' => $bad, 'to' => $good, 'level' => 'warn', 'label' => 'Attenzione'], ['from' => $good, 'to' => $hi, 'level' => 'good', 'label' => 'Adeguato']];
        [$svg, $h] = $this->zoneBar($zones, ['DSCR a 12 mesi' => $v], $min, $hi, 2);
        return $this->chart('S13-dscr', 'DSCR a 12 mesi rispetto alle soglie', 'Flussi al servizio del debito rispetto al debito da rimborsare', $svg, $h);
    }

    private function stress(): ?array
    {
        $rows = [];
        foreach (IR_Params::get()['stress']['scenari'] ?? [] as $i => $sc) {
            $v = $this->node('STRESS_DSCR', 'S' . $i);
            if ($v !== null) {
                $lvl = $this->evalOf('STRESS_DSCR', 'S' . $i)['level'] ?? null;
                $rows[] = ['label' => 'Scenario ' . mb_strtolower($sc['nome']), 'value' => $v, 'display' => IR_Format::num($v, 2) . ($lvl ? ' · ' . IR_Calculator::level_label($lvl) : ''), 'color' => self::S1];
            }
        }
        $s = IR_Params::get()['soglie']['DSCR'] ?? null;
        if (!$rows || !$s) {
            return null;
        }
        [$svg, $h] = $this->hbars($rows, (float) $s['good'], 'Soglia di adeguatezza ' . IR_Format::num($s['good'], 1));
        return $this->chart('S14-stress', 'DSCR nei diversi scenari di stress', 'Capacità di servire il debito se le ipotesi peggiorano', $svg, $h);
    }

    private function rating(): ?array
    {
        $s = $this->series('RATING');
        if (!$s) {
            return null;
        }
        $scale = IR_Params::get()['rating']['scala'] ?? null;
        if (!is_array($scale) || !$scale) {
            return null;
        }
        $scale = array_values($scale);
        $n = count($scale);
        $cw = self::W / $n;
        $g = '';
        foreach ($scale as $i => $cls) {
            $lvl = $i <= 3 ? 'good' : ($i <= 5 ? 'warn' : 'bad'); // stesse soglie del giudizio del motore
            $col = ['good' => self::GOOD, 'warn' => self::WARN, 'bad' => self::BAD][$lvl];
            $x = $i * $cw;
            $g .= '<rect x="' . $this->f($x + 1) . '" y="40" width="' . $this->f($cw - 2) . '" height="28" rx="4" fill="' . $col . '" fill-opacity="' . (0.22 + 0.12 * ($i % 3)) . '"/>';
            $g .= $this->text($x + $cw / 2, 59, (string) $cls, 12, self::INK, 'middle', 600);
        }
        $last = array_key_last($s);
        foreach ($s as $y => $v) {
            $i = (int) round($v); // classe 0 = AAA, come nella scala dei parametri
            $i = max(0, min($n - 1, $i));
            $cx = $i * $cw + $cw / 2;
            $isLast = $y === $last;
            $g .= '<path d="M' . $this->f($cx - 7) . ',28 L' . $this->f($cx + 7) . ',28 L' . $this->f($cx) . ',37 Z" fill="' . ($isLast ? self::INK : '#9a9a9a') . '"/>';
            $g .= $this->text($cx, 22, (string) $y, 11, $isLast ? self::INK : self::INK2, 'middle', $isLast ? 600 : 400);
        }
        $g .= $this->text(0, 90, 'Classi migliori', 10.5, self::INK2) . $this->text(self::W, 90, 'Classi peggiori', 10.5, self::INK2, 'end');
        $h = 96;
        return $this->chart('S21-rating', 'Rating interno sintetico sulla scala da AAA a D', 'Giudizio gestionale calcolato con le formule del report, non un rating bancario', $this->svg($h, $g), $h);
    }

    // ------------------------------------------------------------------ primitive di disegno

    /** Colonne raggruppate per esercizio (una sola scala). */
    private function columns(array $series, string $unit): array
    {
        // un esercizio senza alcun valore (es. il primo nel rendiconto) non occupa spazio nel grafico
        $years = array_values(array_filter($this->years, static fn($y) => (bool) array_filter($series, static fn($s) => isset($s['values'][$y]))));
        $legendH = count($series) > 1 ? 26 : 0;
        $top = $legendH + 18;
        $plotH = 190;
        $left = 64;
        $right = 8;
        $h = $top + $plotH + 28;
        $all = [];
        foreach ($series as $s) {
            $all = array_merge($all, array_values($s['values']));
        }
        [$lo, $hi, $ticks] = $this->niceScale(min(0, min($all)), max(0, max($all)));
        $y = fn($v) => $top + $plotH - ($v - $lo) / ($hi - $lo) * $plotH;
        $g = $this->legend($series, 0, 12);
        foreach ($ticks as $t) {
            $g .= '<line x1="' . $left . '" x2="' . (self::W - $right) . '" y1="' . $this->f($y($t)) . '" y2="' . $this->f($y($t)) . '" stroke="' . (abs($t) < 1e-9 ? self::AXIS : self::GRID) . '" stroke-width="1"/>';
            $g .= $this->text($left - 8, $y($t) + 4, $this->fmtAxis($t, $unit), 10.5, self::INK2, 'end');
        }
        $band = (self::W - $left - $right) / max(1, count($years));
        $n = count($series);
        $bw = min(24, ($band * 0.6 - 2 * ($n - 1)) / $n);
        $groupW = $n * $bw + 2 * ($n - 1);
        foreach ($years as $i => $yr) {
            $x0 = $left + $i * $band + ($band - $groupW) / 2;
            foreach ($series as $k => $s) {
                if (!isset($s['values'][$yr])) {
                    continue;
                }
                $v = $s['values'][$yr];
                $bx = $x0 + $k * ($bw + 2);
                $g .= '<path d="' . $this->barPath($bx, $y(0), $bw, $y($v)) . '" fill="' . $s['color'] . '"><title>' . $this->x($s['name'] . ' ' . $yr . ': ' . $this->fmtVal($v, $unit)) . '</title></path>';
                if ($yr === end($years)) {
                    $lbl = $this->fmtShort($v, $unit);
                    $lw = $this->textW($lbl, 10);
                    $ly = $v >= 0 ? $y($v) - 6 : $y($v) + 14;
                    // etichette selettive: si salta quella che toccherebbe la precedente
                    if (!isset($lastLbl) || $bx + $bw / 2 - $lw / 2 > $lastLbl[0] + 4 || abs($ly - $lastLbl[1]) > 13) {
                        $g .= $this->text($bx + $bw / 2, $ly, $lbl, 10, self::INK, 'middle', 600);
                        $lastLbl = [$bx + $bw / 2 + $lw / 2, $ly];
                    }
                }
            }
            $g .= $this->text($left + $i * $band + $band / 2, $top + $plotH + 20, (string) $yr, 11.5, self::INK2, 'middle');
        }
        return [$this->svg($h, $g), $h];
    }

    /** Linee per esercizio (una sola unità), legenda e valore all'ultimo punto. */
    private function lines(array $series, string $unit, ?float $refLine = null, string $refLabel = ''): array
    {
        $years = $this->years;
        // due serie identiche si sovrapporrebbero: si disegna una sola linea con entrambi i nomi
        $merged = [];
        foreach ($series as $s) {
            foreach ($merged as &$m) {
                if ($m['values'] == $s['values']) {
                    $m['name'] .= ' = ' . $s['name'];
                    continue 2;
                }
            }
            unset($m);
            $merged[] = $s;
        }
        unset($m);
        $series = $merged;
        $top = 44;
        $plotH = 180;
        $left = 52;
        $right = 70;
        $h = $top + $plotH + 28;
        $all = $refLine !== null ? [$refLine] : [];
        foreach ($series as $s) {
            $all = array_merge($all, array_values($s['values']));
        }
        [$lo, $hi, $ticks] = $this->niceScale(min(0, min($all)), max($all));
        $y = fn($v) => $top + $plotH - ($v - $lo) / ($hi - $lo) * $plotH;
        $n = count($years);
        $x = fn($i) => $left + ($n === 1 ? (self::W - $left - $right) / 2 : $i * (self::W - $left - $right) / ($n - 1));
        $g = $this->legend($series, 0, 12);
        foreach ($ticks as $t) {
            $g .= '<line x1="' . $left . '" x2="' . (self::W - $right) . '" y1="' . $this->f($y($t)) . '" y2="' . $this->f($y($t)) . '" stroke="' . (abs($t) < 1e-9 ? self::AXIS : self::GRID) . '" stroke-width="1"/>';
            $g .= $this->text($left - 8, $y($t) + 4, $this->fmtAxis($t, $unit), 10.5, self::INK2, 'end');
        }
        foreach ($years as $i => $yr) {
            $g .= $this->text($x($i), $top + $plotH + 20, (string) $yr, 11.5, self::INK2, 'middle');
        }
        if ($refLine !== null) {
            $g .= '<line x1="' . $left . '" x2="' . (self::W - $right) . '" y1="' . $this->f($y($refLine)) . '" y2="' . $this->f($y($refLine)) . '" stroke="' . self::INK2 . '" stroke-width="1.5" stroke-dasharray="6 4"/>';
            $g .= $this->text($left + 6, $y($refLine) - 5, $refLabel, 10, self::INK2);
        }
        $ends = [];
        foreach ($series as $s) {
            $pts = [];
            foreach ($years as $i => $yr) {
                if (isset($s['values'][$yr])) {
                    $pts[] = [$x($i), $y($s['values'][$yr]), $yr, $s['values'][$yr]];
                }
            }
            if (!$pts) {
                continue;
            }
            $g .= '<polyline points="' . implode(' ', array_map(fn($q) => $this->f($q[0]) . ',' . $this->f($q[1]), $pts)) . '" fill="none" stroke="' . $s['color'] . '" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>';
            foreach ($pts as $q) {
                $g .= '<circle cx="' . $this->f($q[0]) . '" cy="' . $this->f($q[1]) . '" r="4" fill="' . $s['color'] . '" stroke="#ffffff" stroke-width="2"><title>' . $this->x($s['name'] . ' ' . $q[2] . ': ' . $this->fmtVal($q[3], $unit)) . '</title></circle>';
            }
            $lastPt = end($pts);
            $ends[] = $lastPt;
        }
        // valore all'ultimo punto solo se non si sovrappone agli altri
        usort($ends, fn($a, $b) => $a[1] <=> $b[1]);
        $prevY = -100;
        foreach ($ends as $q) {
            if ($q[1] - $prevY >= 14) {
                $g .= $this->text($q[0] + 9, $q[1] + 4, $this->fmtShort($q[3], $unit), 10.5, self::INK, 'start', 600);
                $prevY = $q[1];
            }
        }
        return [$this->svg($h, $g), $h];
    }

    /** Barre segmentate alte (parti di un intero), con quota dentro il blocco se c'è spazio. */
    private function segbars(array $rows): array
    {
        $labelW = 120;
        $bh = 28;
        $g = '';
        $y = 0;
        foreach ($rows as $i => $r) {
            $names = [];
            $tot = array_sum(array_column($r['parts'], 'value'));
            if ($tot <= 0) {
                continue;
            }
            $g .= $this->text(0, $y + 18, $r['label'], 12, self::INK, 'start', 600);
            $x = $labelW;
            $avail = self::W - $labelW;
            $nParts = count($r['parts']);
            $widthNet = $avail - 2 * ($nParts - 1);
            foreach ($r['parts'] as $k => $part) {
                $w = $part['value'] / $tot * $widthNet;
                $pct = $part['value'] / $tot * 100;
                $g .= '<rect x="' . $this->f($x) . '" y="' . $y . '" width="' . $this->f(max(0.5, $w)) . '" height="' . $bh . '" rx="4" fill="' . $part['color'] . '"><title>' . $this->x($r['label'] . ' — ' . $part['name'] . ': ' . $this->fmtVal($part['value'], 'eur') . ' (' . IR_Format::num($pct, 1) . '%)') . '</title></rect>';
                $lbl = IR_Format::num($pct, 0) . '%';
                if ($w >= $this->textW($lbl, 11) + 14) {
                    $ink = in_array($part['color'], [self::S4, self::WARN], true) ? '#0b0b0b' : '#ffffff';
                    $g .= $this->text($x + 7, $y + 18, $lbl, 11, $ink, 'start', 600);
                }
                $x += $w + 2;
                $names[] = ['name' => $part['name'], 'color' => $part['color']];
            }
            [$lg, $lh] = $this->legendWrap($names, $labelW, $y + $bh + 18, self::W - $labelW);
            $g .= $lg;
            $y += $bh + 18 + $lh + 14;
        }
        $h = (int) $y;
        return [$this->svg($h, $g), $h];
    }

    /** Grafico a cascata: totali in blu, riduzioni in arancio, aumenti in verde acqua. */
    private function bridge(array $steps): array
    {
        $top = 36;
        $plotH = 200;
        $left = 62;
        $h = $top + $plotH + 46;
        $levels = [0.0];
        $run = 0.0;
        foreach ($steps as [, $v, $k]) {
            $run = $k === 'total' ? $v : $run + $v;
            $levels[] = $run;
        }
        [$lo, $hi, $ticks] = $this->niceScale(min($levels), max($levels));
        $y = fn($v) => $top + $plotH - ($v - $lo) / ($hi - $lo) * $plotH;
        $hasUp = (bool) array_filter($steps, fn($st) => $st[2] === 'delta' && $st[1] > 0);
        $hasDown = (bool) array_filter($steps, fn($st) => $st[2] === 'delta' && $st[1] < 0);
        $g = $this->legend(array_values(array_filter([['name' => 'Risultati intermedi', 'color' => self::S1], $hasDown ? ['name' => 'Riduzioni', 'color' => self::S2] : null, $hasUp ? ['name' => 'Aumenti', 'color' => self::S3] : null])), 0, 12);
        foreach ($ticks as $t) {
            $g .= '<line x1="' . $left . '" x2="' . self::W . '" y1="' . $this->f($y($t)) . '" y2="' . $this->f($y($t)) . '" stroke="' . (abs($t) < 1e-9 ? self::AXIS : self::GRID) . '" stroke-width="1"/>';
            $g .= $this->text($left - 8, $y($t) + 4, $this->fmtAxis($t, 'eur'), 10.5, self::INK2, 'end');
        }
        $band = (self::W - $left) / count($steps);
        $bw = min(24, $band - 14);
        $run = 0.0;
        $prevTop = null;
        foreach ($steps as $i => [$label, $v, $k]) {
            $cx = $left + $i * $band + $band / 2;
            if ($k === 'total') {
                $from = 0.0;
                $to = $v;
                $run = $v;
                $col = self::S1;
            } else {
                $from = $run;
                $to = $run + $v;
                $run = $to;
                $col = $v < 0 ? self::S2 : self::S3;
            }
            $ya = $y(max($from, $to));
            $yb = $y(min($from, $to));
            $tip = '<title>' . $this->x($label . ': ' . $this->fmtVal($v, 'eur')) . '</title>';
            if ($k === 'total') {
                // risultato intermedio: colonna dalla base, estremità arrotondata dal lato del valore
                $g .= '<path d="' . $this->barPath($cx - $bw / 2, $y(0), $bw, $y($to)) . '" fill="' . $col . '">' . $tip . '</path>';
            } else {
                $g .= '<rect x="' . $this->f($cx - $bw / 2) . '" y="' . $this->f($ya) . '" width="' . $this->f($bw) . '" height="' . $this->f(max(1, $yb - $ya)) . '" rx="3" fill="' . $col . '">' . $tip . '</rect>';
            }
            if ($prevTop !== null) {
                $g .= '<line x1="' . $this->f($cx - $band + $bw / 2) . '" x2="' . $this->f($cx - $bw / 2) . '" y1="' . $this->f($y($from)) . '" y2="' . $this->f($y($from)) . '" stroke="' . self::AXIS . '" stroke-width="1"/>';
            }
            $prevTop = $to;
            $g .= $this->text($cx, $ya - 6, $this->fmtShort($v, 'eur'), 9.5, self::INK, 'middle', 600);
            $g .= $this->wrapText($cx, $top + $plotH + 16, $label, 9.5, self::INK2, 14, 3, 'middle');
        }
        return [$this->svg($h, $g), $h];
    }

    /** Barre orizzontali con valore scritto accanto e, se indicata, una linea di riferimento. */
    private function hbars(array $rows, ?float $ref = null, string $refLabel = ''): array
    {
        $left = 190;
        $right = 120;
        $rh = 36;
        $top = $ref !== null ? 24 : 4;
        $vals = array_column($rows, 'value');
        $lo = min(0, min($vals));
        $hi = max(0, max($vals), $ref ?? 0);
        if ($hi - $lo < 1e-9) {
            $hi = $lo + 1;
        }
        $x = fn($v) => $left + ($v - $lo) / ($hi - $lo) * (self::W - $left - $right);
        $h = $top + count($rows) * $rh + 6;
        $g = '';
        foreach ($rows as $i => $r) {
            $y = $top + $i * $rh;
            $a = $x(min(0, $r['value']));
            $b = $x(max(0, $r['value']));
            $g .= $this->text(0, $y + 22, $r['label'], 12, self::INK);
            $g .= '<rect x="' . $this->f($a) . '" y="' . ($y + 8) . '" width="' . $this->f(max(1, $b - $a)) . '" height="20" rx="4" fill="' . $r['color'] . '"/>';
            $g .= $this->text($b + 8, $y + 22, $r['display'], 11.5, self::INK, 'start', 600);
        }
        $g .= '<line x1="' . $this->f($x(0)) . '" x2="' . $this->f($x(0)) . '" y1="' . $top . '" y2="' . ($h - 4) . '" stroke="' . self::AXIS . '" stroke-width="1"/>';
        if ($ref !== null) {
            $g .= '<line x1="' . $this->f($x($ref)) . '" x2="' . $this->f($x($ref)) . '" y1="' . ($top - 4) . '" y2="' . ($h - 4) . '" stroke="' . self::INK2 . '" stroke-width="1.5" stroke-dasharray="6 4"/>';
            $g .= $this->text($x($ref), $top - 9, $refLabel, 10.5, self::INK2, 'middle');
        }
        return [$this->svg($h, $g), $h];
    }

    /** Barra a zone di stato con un marcatore per esercizio. */
    private function zoneBar(array $zones, array $markers, float $min, float $max, int $dec): array
    {
        $left = 0;
        $wd = self::W;
        $x = fn($v) => $left + ($v - $min) / ($max - $min) * $wd;
        $g = '';
        foreach ($zones as $z) {
            $col = ['good' => self::GOOD, 'warn' => self::WARN, 'bad' => self::BAD][$z['level']];
            $x0 = $x(max($min, $z['from']));
            $x1 = $x(min($max, $z['to']));
            $g .= '<rect x="' . $this->f($x0 + 1) . '" y="52" width="' . $this->f(max(0, $x1 - $x0 - 2)) . '" height="14" rx="4" fill="' . $col . '" fill-opacity="0.85"/>';
            $g .= $this->text(($x0 + $x1) / 2, 86, $z['label'], 11, self::INK2, 'middle');
        }
        foreach ([$zones[0]['to'], $zones[1]['to']] as $th) {
            $g .= $this->text($x($th), 104, IR_Format::num($th, $dec), 10.5, self::INK2, 'middle');
        }
        $last = array_key_last($markers);
        $placed = [];
        foreach ($markers as $yr => $v) {
            $cx = $x(max($min, min($max, $v)));
            $isLast = $yr === $last;
            $g .= '<circle cx="' . $this->f($cx) . '" cy="59" r="' . ($isLast ? 7 : 5) . '" fill="' . ($isLast ? self::INK : '#8f8f8f') . '" stroke="#ffffff" stroke-width="2"><title>' . $this->x($yr . ': ' . IR_Format::num($v, $dec)) . '</title></circle>';
            $ty = 38;
            foreach ($placed as $px) {
                if (abs($px - $cx) < 64) {
                    $ty -= 16;
                }
            }
            $placed[] = $cx;
            $g .= $this->text($cx, $ty, $yr . ': ' . IR_Format::num($v, $dec), 11, $isLast ? self::INK : self::INK2, 'middle', $isLast ? 600 : 400);
        }
        $h = 112;
        return [$this->svg($h, $g, -6), $h + 6];
    }

    private function statusChip(float $x, float $y, string $level, string $text): string
    {
        $o = '<g transform="translate(' . $this->f($x) . ',' . $this->f($y) . ')">' . self::status_mark($level) . '</g>';
        $o .= $this->text($x + 24, $y + 13.5, $text, 12, self::INK);
        return $o;
    }

    /** Icona di stato in un quadrato di 18 punti: disegnata, così non dipende dai caratteri disponibili. */
    private static function status_mark(string $level): string
    {
        return match ($level) {
            'good' => '<circle cx="9" cy="9" r="9" fill="' . self::GOOD . '"/><path d="M5,9.2 L7.9,12 L13,6.3" fill="none" stroke="#ffffff" stroke-width="2"/>',
            'warn' => '<circle cx="9" cy="9" r="9" fill="' . self::WARN . '"/><path d="M8,4.2 L10,4.2 L10,10.2 L8,10.2 Z M8,11.8 L10,11.8 L10,13.8 L8,13.8 Z" fill="#0b0b0b"/>',
            default => '<circle cx="9" cy="9" r="9" fill="' . self::BAD . '"/><path d="M5.8,5.8 L12.2,12.2 M12.2,5.8 L5.8,12.2" fill="none" stroke="#ffffff" stroke-width="2"/>',
        };
    }

    public static function status_icon(string $level): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 18 18" width="18" height="18">' . self::status_mark($level) . '</svg>';
    }

    /**
     * Lo stesso disegno per il PDF generato sul server: il motore PDF usa i caratteri standard, che
     * non comprendono alcuni segni matematici, e non gestisce descrizioni e collegamenti.
     */
    public static function svg_for_pdf(string $svg): string
    {
        $svg = (string) preg_replace('#<title>.*?</title>#s', '', $svg);
        return strtr($svg, ['font-family="' . self::FONT . '"' => 'font-family="helvetica"', 'font-weight="600"' => 'font-weight="bold"', '−' => '–', '≥' => '&gt;=', '≤' => '&lt;=', 'rgba(11,11,11,0.10)' => '#e6e6e6']);
    }

    private function legend(array $series, float $x, float $y): string
    {
        if (count($series) < 2) {
            return '';
        }
        $o = '';
        foreach ($series as $s) {
            $o .= '<rect x="' . $this->f($x) . '" y="' . $this->f($y - 9) . '" width="10" height="10" rx="2" fill="' . $s['color'] . '"/>';
            $o .= $this->text($x + 15, $y, $s['name'], 11.5, self::INK2);
            $x += 15 + $this->textW($s['name'], 11.5) + 18;
        }
        return $o;
    }

    /** Legenda che va a capo; restituisce il disegno e l'altezza occupata. */
    private function legendWrap(array $items, float $x0, float $y0, float $maxW): array
    {
        $o = '';
        $x = $x0;
        $y = $y0;
        foreach ($items as $s) {
            $w = 15 + $this->textW($s['name'], 11.5) + 18;
            if ($x > $x0 && $x + $w - 18 > $x0 + $maxW) {
                $x = $x0;
                $y += 18;
            }
            $o .= '<rect x="' . $this->f($x) . '" y="' . $this->f($y - 9) . '" width="10" height="10" rx="2" fill="' . $s['color'] . '"/>';
            $o .= $this->text($x + 15, $y, $s['name'], 11.5, self::INK2);
            $x += $w;
        }
        return [$o, $y - $y0 + 4];
    }

    private function barPath(float $x, float $y0, float $w, float $yv): string
    {
        $r = min(4, $w / 2, abs($y0 - $yv));
        if ($yv <= $y0) { // verso l'alto: arrotondata in cima, squadrata sulla base
            return 'M' . $this->f($x) . ',' . $this->f($y0) . ' V' . $this->f($yv + $r) . ' Q' . $this->f($x) . ',' . $this->f($yv) . ' ' . $this->f($x + $r) . ',' . $this->f($yv)
                . ' H' . $this->f($x + $w - $r) . ' Q' . $this->f($x + $w) . ',' . $this->f($yv) . ' ' . $this->f($x + $w) . ',' . $this->f($yv + $r) . ' V' . $this->f($y0) . ' Z';
        }
        return 'M' . $this->f($x) . ',' . $this->f($y0) . ' V' . $this->f($yv - $r) . ' Q' . $this->f($x) . ',' . $this->f($yv) . ' ' . $this->f($x + $r) . ',' . $this->f($yv)
            . ' H' . $this->f($x + $w - $r) . ' Q' . $this->f($x + $w) . ',' . $this->f($yv) . ' ' . $this->f($x + $w) . ',' . $this->f($yv - $r) . ' V' . $this->f($y0) . ' Z';
    }

    // ------------------------------------------------------------------ utilità

    private function svg(int $h, string $inner, int $yOffset = 0): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 ' . $yOffset . ' ' . self::W . ' ' . ($h - $yOffset) . '" width="' . self::W . '" height="' . ($h - $yOffset) . '" font-family="' . self::FONT . '" role="img">'
            . '<rect x="0" y="' . $yOffset . '" width="' . self::W . '" height="' . ($h - $yOffset) . '" fill="#ffffff"/>' . $inner . '</svg>';
    }

    private function text(float $x, float $y, string $s, float $size, string $color, string $anchor = 'start', int $weight = 400): string
    {
        return '<text x="' . $this->f($x) . '" y="' . $this->f($y) . '" font-size="' . $size . '" fill="' . $color . '" text-anchor="' . $anchor . '"' . ($weight !== 400 ? ' font-weight="' . $weight . '"' : '') . '>' . $this->x($s) . '</text>';
    }

    private function wrapText(float $x, float $y, string $s, float $size, string $color, int $maxChars, int $maxLines, string $anchor = 'start'): string
    {
        $words = preg_split('/\s+/u', trim($s)) ?: [];
        $lines = [];
        $cur = '';
        foreach ($words as $w) {
            if ($cur !== '' && mb_strlen($cur . ' ' . $w) > $maxChars) {
                $lines[] = $cur;
                $cur = $w;
            } else {
                $cur = $cur === '' ? $w : $cur . ' ' . $w;
            }
        }
        if ($cur !== '') {
            $lines[] = $cur;
        }
        if (count($lines) > $maxLines) {
            $lines = array_slice($lines, 0, $maxLines);
            $lines[$maxLines - 1] = rtrim(mb_substr($lines[$maxLines - 1], 0, $maxChars - 1)) . '…';
        }
        $o = '';
        foreach ($lines as $i => $l) {
            $o .= $this->text($x, $y + $i * ($size + 3), $l, $size, $color, $anchor);
        }
        return $o;
    }

    private function textW(string $s, float $size): float
    {
        return mb_strlen($s) * $size * 0.56;
    }

    private function niceScale(float $min, float $max): array
    {
        if ($max - $min < 1e-9) {
            $max = $min + 1;
        }
        $raw = ($max - $min) / 4;
        $mag = 10 ** floor(log10($raw));
        $step = $mag * (($raw / $mag) <= 1 ? 1 : (($raw / $mag) <= 2 ? 2 : (($raw / $mag) <= 2.5 ? 2.5 : (($raw / $mag) <= 5 ? 5 : 10))));
        $lo = floor($min / $step) * $step;
        $hi = ceil($max / $step) * $step;
        if ($min < 0 && -$min < 0.12 * $step) {
            $lo = $min * 1.4; // valore negativo trascurabile: nessuna tacca dedicata, solo lo spazio per disegnarlo
        }
        $ticks = [];
        for ($t = ceil($lo / $step - 1e-9) * $step; $t <= $hi + $step / 2; $t += $step) {
            $ticks[] = round($t, 10);
        }
        return [$lo, $hi, $ticks];
    }

    private function fmtVal(float $v, string $unit): string
    {
        return match ($unit) {
            'pct' => IR_Format::num($v, 1) . '%',
            'x' => IR_Format::num($v, 2),
            'gg' => IR_Format::num($v, 0) . ' gg',
            'eur' => $this->fmtShort($v, 'eur') . ' €',
            default => IR_Format::num($v, 2),
        };
    }

    /** Importi compatti: 3,67 mln · 402 mila · 950. */
    private function fmtShort(float $v, string $unit): string
    {
        if ($unit === 'pct') {
            return IR_Format::num($v, 1) . '%';
        }
        if ($unit === 'x') {
            return IR_Format::num($v, 2);
        }
        $a = abs($v);
        $sign = $v < 0 ? '−' : '';
        if ($a >= 1e6) {
            return $sign . IR_Format::num($a / 1e6, $a >= 1e7 ? 1 : 2) . ' mln';
        }
        if ($a >= 1e3) {
            return $sign . IR_Format::num($a / 1e3, 0) . ' mila';
        }
        return $sign . IR_Format::num($a, 0);
    }

    private function fmtAxis(float $v, string $unit): string
    {
        if ($unit === 'pct') {
            return IR_Format::num($v, fmod($v, 1.0) == 0.0 ? 0 : 1) . '%';
        }
        if ($unit === 'x') {
            return IR_Format::num($v, fmod($v, 1.0) == 0.0 ? 0 : 1);
        }
        $a = abs($v);
        $sign = $v < 0 ? '−' : '';
        if ($a >= 1e6) {
            return $sign . IR_Format::num($a / 1e6, fmod($a / 1e6, 1.0) == 0.0 ? 0 : 1) . ' mln';
        }
        if ($a >= 1e3) {
            return $sign . IR_Format::num($a / 1e3, 0) . 'k';
        }
        return $sign . IR_Format::num($a, 0);
    }

    private function f(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.') ?: '0';
    }

    private function x(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
