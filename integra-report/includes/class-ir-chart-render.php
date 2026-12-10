<?php
/**
 * Disegno dei grafici del report.
 *
 * Ogni grafico è descritto da una specifica (prodotta da IR_Charts a partire dai soli indicatori
 * già calcolati) e viene tradotto in una "scena" di primitive geometriche: rettangoli, linee,
 * poligoni, cerchi e testi. La stessa scena si esporta in SVG (visualizzatore web) e in PNG
 * (file Word e PDF), così le tre versioni del report mostrano lo stesso identico grafico.
 *
 * Il PNG è disegnato con GD in sovracampionamento (3×) e poi ridotto, per bordi e testi nitidi.
 * Il carattere è Liberation Sans, metricamente equivalente ad Arial (design system Integra).
 *
 * Regole grafiche (linee guida di visualizzazione dati): un solo asse per grafico, barre sottili
 * con estremità arrotondata e base squadrata, griglia leggera, etichette selettive, legenda per
 * due o più serie, testi sempre nei colori del testo (mai nel colore della serie), colori di stato
 * sempre accompagnati dalla parola che li spiega.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class IR_Chart_Render
{
    /** Serie categoriche, in ordine fisso (validate per daltonismo). */
    public const SERIES = ['#0a7fc0', '#f47230', '#00a383', '#7a5ad8'];
    public const INK = '#222222';
    public const INK2 = '#666666';
    public const GRID = '#e7e7e7';
    public const SURFACE = '#ffffff';
    public const STATUS = ['good' => '#0aac23', 'warn' => '#fbb315', 'bad' => '#dc3c3d'];
    public const ZONE = ['good' => '#d7f2dc', 'warn' => '#fdf0c8', 'bad' => '#f9d6d6'];

    public const W = 680; // larghezza logica (px): circa la larghezza utile della pagina A4

    private array $scene = [];
    private int $h = 0;

    // ------------------------------------------------------------------ misure del testo

    public static function font(bool $bold = false): string
    {
        return IR_DIR . 'assets/fonts/LiberationSans-' . ($bold ? 'Bold' : 'Regular') . '.ttf';
    }

    /** Larghezza del testo in px (misura reale con GD se disponibile). */
    public static function text_w(string $t, float $size, bool $bold = false): float
    {
        if ($t === '') {
            return 0;
        }
        if (function_exists('imagettfbbox') && is_file(self::font($bold))) {
            $b = @imagettfbbox($size * 0.75, 0, self::font($bold), $t);
            if ($b) {
                return (float) abs($b[2] - $b[0]); // GD lavora a 96 dpi: punti × 4/3 = px
            }
        }
        return mb_strlen($t) * $size * ($bold ? 0.58 : 0.54);
    }

    // ------------------------------------------------------------------ formattazione

    /** Importo in forma compatta per assi ed etichette ("1,25 mln", "850 mila"). */
    public static function compact(float $v, string $unit): string
    {
        $suffix = ['eur' => ' €', 'pct' => '%', 'x' => 'x', 'gg' => ' gg'][$unit] ?? '';
        if ($unit === 'eur') {
            $a = abs($v);
            if ($a >= 1e6) {
                return IR_Format::num($v / 1e6, $a >= 1e8 ? 0 : ($a >= 1e7 ? 1 : 2)) . ' mln €';
            }
            if ($a >= 1e3) {
                return IR_Format::num($v / 1e3, 0) . ' mila €';
            }
            return IR_Format::num($v, 0) . ' €';
        }
        $dec = match ($unit) {
            'pct' => 1,
            'gg' => 0,
            default => 2,
        };
        return IR_Format::num($v, $dec) . $suffix;
    }

    /** Valori "rotondi" per le tacche dell'asse. */
    private static function ticks(float $lo, float $hi, int $n = 5): array
    {
        if ($hi - $lo <= 0) {
            $hi = $lo + 1;
        }
        $raw = ($hi - $lo) / $n;
        $mag = 10 ** floor(log10($raw));
        $step = $mag;
        foreach ([1, 2, 2.5, 5, 10] as $m) {
            if ($m * $mag >= $raw) {
                $step = $m * $mag;
                break;
            }
        }
        $start = floor($lo / $step) * $step;
        $end = ceil($hi / $step) * $step;
        $out = [];
        for ($v = $start; $v <= $end + $step / 1000; $v += $step) {
            $out[] = abs($v) < $step / 1e6 ? 0.0 : round($v, 10);
        }
        return $out;
    }

    private static function axis_label(float $v, string $unit, float $step): string
    {
        if ($unit === 'eur') {
            $a = max(abs($v), $step);
            if ($a >= 1e6) {
                $dec = fmod($step / 1e6, 1.0) == 0.0 ? 0 : (fmod($step / 1e5, 1.0) == 0.0 ? 1 : 2);
                return $v == 0.0 ? '0' : IR_Format::num($v / 1e6, $dec) . ' mln';
            }
            if ($a >= 1e3) {
                return $v == 0.0 ? '0' : IR_Format::num($v / 1e3, 0) . ' mila';
            }
            return IR_Format::num($v, 0);
        }
        $dec = fmod($step, 1.0) == 0.0 ? 0 : (fmod($step * 10, 1.0) == 0.0 ? 1 : 2);
        return IR_Format::num($v, $dec) . (['pct' => '%', 'x' => 'x', 'gg' => ''][$unit] ?? '');
    }

    // ------------------------------------------------------------------ primitive della scena

    private function rect(float $x, float $y, float $w, float $h, string $fill, float $r = 0, string $round = 'all'): void
    {
        if ($w <= 0 || $h <= 0) {
            return;
        }
        $this->scene[] = ['rect', $x, $y, $w, $h, $fill, min($r, $w / 2, $h / 2), $round];
    }

    private function line(float $x1, float $y1, float $x2, float $y2, string $c, float $w = 1, bool $dash = false): void
    {
        $this->scene[] = ['line', $x1, $y1, $x2, $y2, $c, $w, $dash];
    }

    private function poly(array $pts, string $c, float $w = 2): void
    {
        if (count($pts) >= 2) {
            $this->scene[] = ['poly', $pts, $c, $w];
        }
    }

    private function polygon(array $pts, string $fill): void
    {
        $this->scene[] = ['polygon', $pts, $fill];
    }

    private function circle(float $cx, float $cy, float $r, string $fill, ?string $ring = self::SURFACE): void
    {
        $this->scene[] = ['circle', $cx, $cy, $r, $fill, $ring];
    }

    private function text(float $x, float $y, string $t, float $size = 11, string $c = self::INK, string $anchor = 'start', bool $bold = false): void
    {
        $this->scene[] = ['text', $x, $y, $t, $size, $c, $anchor, $bold];
    }

    /** Testo troncato con puntini se supera la larghezza disponibile. */
    private static function fit(string $t, float $maxW, float $size, bool $bold = false): string
    {
        if (self::text_w($t, $size, $bold) <= $maxW) {
            return $t;
        }
        while (mb_strlen($t) > 1 && self::text_w($t . '…', $size, $bold) > $maxW) {
            $t = mb_substr($t, 0, -1);
        }
        return rtrim($t) . '…';
    }

    /** Legenda orizzontale: quadratino colorato + nome (testo nel colore del testo). */
    private function legend(array $items, float $y, float $x0 = 0): float
    {
        $x = $x0;
        foreach ($items as [$name, $color]) {
            $w = 18 + self::text_w($name, 11) + 18;
            if ($x + $w > self::W && $x > $x0) {
                $x = $x0;
                $y += 18;
            }
            $this->rect($x, $y - 9, 10, 10, $color, 2);
            $this->text($x + 15, $y, $name, 11, self::INK2);
            $x += $w;
        }
        return $y + 10;
    }

    // ------------------------------------------------------------------ tipi di grafico

    /**
     * Colonne raggruppate (es. ricavi, EBITDA e utile per esercizio). Gestisce valori negativi.
     * @param array{categories:array, series:array, unit:string} $c
     */
    private function columns(array $c): void
    {
        $cats = $c['categories'];
        $series = $c['series'];
        $unit = $c['unit'];
        $y = 4;
        if (count($series) > 1) {
            // con più serie i valori dell'ultimo esercizio stanno nella legenda: sulle colonne si sovrapporrebbero
            $lastLbl = end($cats);
            $items = [];
            foreach ($series as $i => $s) {
                $lv = end($s['values']);
                $items[] = [$s['name'] . ($lv !== null && $lv !== false ? ' (' . $lastLbl . ': ' . self::compact($lv, $unit) . ')' : ''), self::SERIES[$i % 4]];
            }
            $y = $this->legend($items, 12) + 10;
        }
        $vals = [];
        foreach ($series as $s) {
            foreach ($s['values'] as $v) {
                if ($v !== null) {
                    $vals[] = $v;
                }
            }
        }
        $lo = min(0, min($vals));
        $hi = max(0, max($vals));
        $ticks = self::ticks($lo, $hi, 4);
        $step = count($ticks) > 1 ? $ticks[1] - $ticks[0] : 1;
        $lo = min($ticks);
        $hi = max($ticks);
        $axisW = 0;
        foreach ($ticks as $t) {
            $axisW = max($axisW, self::text_w(self::axis_label($t, $unit, $step), 10));
        }
        $left = $axisW + 10;
        $top = $y + 14;
        $plotH = 210;
        $bottom = $top + $plotH;
        $plotW = self::W - $left;
        $sy = fn(float $v): float => $bottom - ($v - $lo) / ($hi - $lo) * $plotH;
        foreach ($ticks as $t) {
            $this->line($left, $sy($t), self::W, $sy($t), $t == 0.0 ? '#bdbdbd' : self::GRID, 1);
            $this->text($left - 8, $sy($t) + 3.5, self::axis_label($t, $unit, $step), 10, self::INK2, 'end');
        }
        $band = $plotW / max(1, count($cats));
        $ns = count($series);
        $bw = min(28, ($band * 0.7 - ($ns - 1) * 4) / max(1, $ns));
        $groupW = $ns * $bw + ($ns - 1) * 4;
        $zero = $sy(0);
        $lastCat = count($cats) - 1;
        foreach ($cats as $ci => $cat) {
            $gx = $left + $ci * $band + ($band - $groupW) / 2;
            foreach ($series as $si => $s) {
                $v = $s['values'][$ci] ?? null;
                if ($v === null) {
                    continue;
                }
                $x = $gx + $si * ($bw + 4);
                $yv = $sy($v);
                if ($v >= 0) {
                    $this->rect($x, $yv, $bw, $zero - $yv, self::SERIES[$si % 4], 4, 'top');
                } else {
                    $this->rect($x, $zero, $bw, $yv - $zero, self::SERIES[$si % 4], 4, 'bottom');
                }
                // etichette solo sull'ultimo esercizio: il dettaglio completo è nella tabella
                if ($ci === $lastCat && $ns === 1) {
                    $this->text($x + $bw / 2, $v >= 0 ? $yv - 5 : $yv + 13, self::compact($v, $unit), 9.5, self::INK, 'middle', true);
                }
            }
            $this->text($left + $ci * $band + $band / 2, $bottom + 18, $cat, 11, self::INK2, 'middle');
        }
        $this->h = (int) ceil($bottom + 28);
    }

    /** Andamento nel tempo: linee da 2px con punti, valore all'estremità destra. */
    private function lines(array $c): void
    {
        $cats = $c['categories'];
        $series = $c['series'];
        $unit = $c['unit'];
        $y = 4;
        if (count($series) > 1) {
            $y = $this->legend(array_map(fn($s, $i) => [$s['name'], self::SERIES[$i % 4]], $series, array_keys($series)), 12) + 10;
        }
        $vals = [];
        foreach ($series as $s) {
            foreach ($s['values'] as $v) {
                if ($v !== null) {
                    $vals[] = $v;
                }
            }
        }
        $lo = min(0, min($vals));
        $hi = max(0, max($vals));
        $ticks = self::ticks($lo, $hi, 4);
        $step = count($ticks) > 1 ? $ticks[1] - $ticks[0] : 1;
        $lo = min($ticks);
        $hi = max($ticks);
        $axisW = 0;
        foreach ($ticks as $t) {
            $axisW = max($axisW, self::text_w(self::axis_label($t, $unit, $step), 10));
        }
        $left = $axisW + 10;
        $right = self::W - 70; // spazio per i valori finali
        $top = $y + 14;
        $plotH = 190;
        $bottom = $top + $plotH;
        $sy = fn(float $v): float => $bottom - ($v - $lo) / ($hi - $lo) * $plotH;
        foreach ($ticks as $t) {
            $this->line($left, $sy($t), $right + 20, $sy($t), $t == 0.0 ? '#bdbdbd' : self::GRID, 1);
            $this->text($left - 8, $sy($t) + 3.5, self::axis_label($t, $unit, $step), 10, self::INK2, 'end');
        }
        $n = count($cats);
        $pad = 30;
        $sx = fn(int $i): float => $n > 1 ? $left + $pad + $i * ($right - $left - 2 * $pad) / ($n - 1) : ($left + $right) / 2;
        foreach ($cats as $i => $cat) {
            $this->text($sx($i), $bottom + 18, $cat, 11, self::INK2, 'middle');
        }
        $ends = [];
        foreach ($series as $si => $s) {
            $col = self::SERIES[$si % 4];
            $seg = [];
            $last = null;
            foreach ($s['values'] as $i => $v) {
                if ($v === null) {
                    $this->poly($seg, $col, 2);
                    $seg = [];
                    continue;
                }
                $seg[] = [$sx($i), $sy($v)];
                $last = [$sx($i), $sy($v), $v];
            }
            $this->poly($seg, $col, 2);
            foreach ($s['values'] as $i => $v) {
                if ($v !== null) {
                    $this->circle($sx($i), $sy($v), 4.5, $col);
                }
            }
            if ($last) {
                $ends[] = ['y' => $last[1] + 4, 'x' => $last[0] + 10, 't' => self::compact($last[2], $unit)];
            }
        }
        // valori finali: se due etichette si sovrappongono, vale la legenda (nessuno spostamento)
        usort($ends, fn($a, $b) => $a['y'] <=> $b['y']);
        $prevY = -100;
        foreach ($ends as $e) {
            if ($e['y'] - $prevY >= 13) {
                $this->text($e['x'], $e['y'], $e['t'], 10, self::INK, 'start', true);
                $prevY = $e['y'];
            }
        }
        $this->h = (int) ceil($bottom + 28);
    }

    /** Barre orizzontali con valore all'estremità e linee di riferimento (soglie). */
    private function hbars(array $c): void
    {
        $rows = $c['rows'];
        $unit = $c['unit'];
        $labelW = 0;
        foreach ($rows as $r) {
            $labelW = max($labelW, self::text_w($r['label'], 11));
        }
        $labelW = min($labelW + 12, 260);
        $vals = array_merge(array_column($rows, 'value'), array_column($c['refs'] ?? [], 'value'));
        $lo = min(0, min($vals));
        $hi = max(0, max($vals));
        $ticks = self::ticks($lo, $hi, 4);
        $lo = min($ticks);
        $hi = max($ticks);
        $x0 = $labelW;
        $x1 = self::W - 70;
        $sx = fn(float $v): float => $x0 + ($v - $lo) / ($hi - $lo) * ($x1 - $x0);
        $top = !empty($c['refs']) ? 22 : 6;
        $rowH = 30;
        $bottom = $top + count($rows) * $rowH;
        $this->line($sx(0), $top - 4, $sx(0), $bottom, '#bdbdbd', 1);
        // soglie prima delle barre, così valori ed etichette restano leggibili sopra le linee
        $refs = $c['refs'] ?? [];
        usort($refs, fn($a, $b) => $a['value'] <=> $b['value']);
        foreach ($refs as $ri => $ref) {
            $x = $sx($ref['value']);
            $this->line($x, $top - 6, $x, $bottom + 2, '#777777', 1, true);
            $anchor = count($refs) > 1 ? ($ri === 0 ? 'end' : ($ri === count($refs) - 1 ? 'start' : 'middle')) : 'middle';
            $this->text($x + ($anchor === 'end' ? -4 : ($anchor === 'start' ? 4 : 0)), $top - 10, $ref['label'], 9.5, self::INK2, $anchor);
        }
        foreach ($rows as $i => $r) {
            $cy = $top + $i * $rowH + $rowH / 2;
            $this->text($labelW - 12, $cy + 4, self::fit($r['label'], $labelW - 12, 11), 11, self::INK, 'end');
            $v = $r['value'];
            $col = self::SERIES[($r['color'] ?? 0) % 4];
            $lbl = $r['display'] ?? self::compact($v, $unit);
            if ($v >= 0) {
                $this->rect($sx(0), $cy - 9, $sx($v) - $sx(0), 18, $col, 4, 'right');
                $lx = $sx($v) + 6;
            } else {
                $this->rect($sx($v), $cy - 9, $sx(0) - $sx($v), 18, $col, 4, 'left');
                $lx = $sx(0) + 6;
            }
            $this->rect($lx - 3, $cy - 8, self::text_w($lbl, 10.5, true) + 6, 16, self::SURFACE); // fondo: il valore resta leggibile sopra le soglie
            $this->text($lx, $cy + 4, $lbl, 10.5, self::INK, 'start', true);
        }
        $this->h = (int) ceil($bottom + 8);
    }

    /** Barre orizzontali in percentuale sul totale (composizione di impieghi o fonti). */
    private function stack100(array $c): void
    {
        $rows = $c['rows'];
        $names = [];
        foreach ($rows as $r) {
            foreach ($r['segments'] as $si => $s) {
                $names[$si] = $s['name'];
            }
        }
        $y = $this->legend(array_map(fn($n, $i) => [$n, self::SERIES[$i % 4]], $names, array_keys($names)), 12) + 12;
        $labelW = 0;
        foreach ($rows as $r) {
            $labelW = max($labelW, self::text_w($r['label'], 11, true));
        }
        $labelW += 14;
        $x0 = $labelW;
        $x1 = self::W;
        $rowH = 40;
        foreach ($rows as $ri => $r) {
            $cy = $y + $ri * $rowH + $rowH / 2;
            $this->text($labelW - 14, $cy + 4, $r['label'], 11, self::INK, 'end', true);
            $tot = array_sum(array_column($r['segments'], 'value'));
            $x = $x0;
            $n = count($r['segments']);
            // percentuali intere che sommano sempre a 100 (metodo dei resti maggiori)
            $raw = array_map(fn($sg) => $sg['value'] / $tot * 100, $r['segments']);
            $pcts = array_map('floor', $raw);
            $rest = $raw;
            foreach ($rest as $i => $v) {
                $rest[$i] = $v - $pcts[$i];
            }
            arsort($rest);
            foreach (array_slice(array_keys($rest), 0, (int) round(100 - array_sum($pcts))) as $i) {
                $pcts[$i]++;
            }
            foreach ($r['segments'] as $si => $s) {
                $w = ($x1 - $x0) * $s['value'] / $tot;
                $gap = $si < $n - 1 ? 2 : 0;
                $round = $n === 1 ? 'all' : ($si === 0 ? 'left' : ($si === $n - 1 ? 'right' : 'none'));
                $this->rect($x, $cy - 13, $w - $gap, 26, self::SERIES[$si % 4], 4, $round);
                $pct = (int) $pcts[$si] . '%';
                if (self::text_w($pct, 10.5, true) + 12 <= $w - $gap) {
                    $this->text($x + ($w - $gap) / 2, $cy + 4, $pct, 10.5, '#ffffff', 'middle', true);
                }
                $x += $w;
            }
        }
        $this->h = (int) ceil($y + count($rows) * $rowH + 4);
    }

    /**
     * Fasce di valutazione (verde, giallo, rosso) con il valore dell'azienda: una riga per
     * indicatore, ciascuna con la propria scala. Il colore della fascia è sempre accompagnato
     * dall'esito scritto a destra.
     */
    private function zones(array $c): void
    {
        $rows = $c['rows'];
        $labelW = 0;
        foreach ($rows as $r) {
            $labelW = max($labelW, self::text_w($r['label'], 11, true));
        }
        $labelW = min($labelW + 14, 230);
        $evalW = 92;
        $x0 = $labelW;
        $x1 = self::W - $evalW - 10;
        $rowH = !empty($c['markers_labels']) ? 58 : 50;
        $y = 4;
        foreach ($rows as $ri => $r) {
            $top = $y + $ri * $rowH;
            $cy = $top + 22;
            $vals = array_column($r['markers'], 'value');
            $th = [$r['good'], $r['bad']];
            $lo = min(0, min($vals), min($th));
            $hi = max(max($vals), max($th));
            $span = $hi - $lo ?: 1;
            $hi += $span * 0.25;
            if ($lo < 0) {
                $lo -= $span * 0.1;
            }
            $sx = fn(float $v): float => $x0 + ($v - $lo) / ($hi - $lo) * ($x1 - $x0);
            if ($r['dir'] === 'high') {
                $bands = [['bad', $lo, $r['bad']], ['warn', $r['bad'], $r['good']], ['good', $r['good'], $hi]];
            } else {
                $bands = [['good', $lo, $r['good']], ['warn', $r['good'], $r['bad']], ['bad', $r['bad'], $hi]];
            }
            $nb = count($bands);
            foreach ($bands as $bi => [$lvl, $a, $b]) {
                $round = $bi === 0 ? 'left' : ($bi === $nb - 1 ? 'right' : 'none');
                $this->rect($sx($a), $cy - 7, $sx($b) - $sx($a) - ($bi < $nb - 1 ? 2 : 0), 14, self::ZONE[$lvl], 4, $round);
            }
            // soglie sotto la fascia
            foreach ($th as $t) {
                $this->text($sx($t), $cy + 20, $r['fmt_th'][(string) $t] ?? self::compact($t, $r['unit']), 9, self::INK2, 'middle');
            }
            $this->text($labelW - 14, $cy + 4, self::fit($r['label'], $labelW - 14, 11, true), 11, self::INK, 'end', true);
            foreach ($r['markers'] as $m) {
                $mx = $sx($m['value']);
                $this->rect($mx - 2, $cy - 12, 4, 24, self::INK, 2);
                if (!empty($m['label'])) {
                    $this->text($mx, $cy - 16, $m['label'], 9.5, self::INK2, 'middle', true);
                }
            }
            $main = end($r['markers']);
            $lvl = $main['level'] ?? null;
            if ($lvl && isset(self::STATUS[$lvl])) {
                $this->circle($x1 + 18, $cy, 5, self::STATUS[$lvl], null);
                $this->text($x1 + 28, $cy - 2, $main['display'], 10.5, self::INK, 'start', true);
                $this->text($x1 + 28, $cy + 11, IR_Calculator::level_label($lvl), 9.5, self::INK2);
            } else {
                $this->text($x1 + 12, $cy + 4, $main['display'], 10.5, self::INK, 'start', true);
            }
        }
        $this->h = (int) ceil($y + count($rows) * $rowH);
    }

    /** Cascata: dal valore della produzione al risultato d'esercizio. */
    private function waterfall(array $c): void
    {
        $steps = $c['steps'];
        $unit = $c['unit'];
        $run = 0.0;
        $bars = [];
        foreach ($steps as $s) {
            if ($s['kind'] === 'total') {
                $bars[] = ['a' => 0.0, 'b' => $s['value'], 's' => $s];
                $run = $s['value'];
            } else {
                $bars[] = ['a' => $run, 'b' => $run + $s['value'], 's' => $s];
                $run += $s['value'];
            }
        }
        $vals = [];
        foreach ($bars as $b) {
            $vals[] = $b['a'];
            $vals[] = $b['b'];
        }
        $y = $this->legend([['Risultati intermedi', self::SERIES[0]], ['Componenti negative', self::SERIES[1]], ['Componenti positive', self::SERIES[2]]], 12) + 10;
        $ticks = self::ticks(min(0, min($vals)), max(0, max($vals)), 4);
        $step = count($ticks) > 1 ? $ticks[1] - $ticks[0] : 1;
        $lo = min($ticks);
        $hi = max($ticks);
        $axisW = 0;
        foreach ($ticks as $t) {
            $axisW = max($axisW, self::text_w(self::axis_label($t, $unit, $step), 10));
        }
        $left = $axisW + 10;
        $top = $y + 16;
        $plotH = 200;
        $bottom = $top + $plotH;
        $sy = fn(float $v): float => $bottom - ($v - $lo) / ($hi - $lo) * $plotH;
        foreach ($ticks as $t) {
            $this->line($left, $sy($t), self::W, $sy($t), $t == 0.0 ? '#bdbdbd' : self::GRID, 1);
            $this->text($left - 8, $sy($t) + 3.5, self::axis_label($t, $unit, $step), 10, self::INK2, 'end');
        }
        $band = (self::W - $left) / count($bars);
        $bw = min(34, $band * 0.62);
        foreach ($bars as $i => $b) {
            $x = $left + $i * $band + ($band - $bw) / 2;
            $isTot = $b['s']['kind'] === 'total';
            $col = $isTot ? self::SERIES[0] : ($b['b'] < $b['a'] ? self::SERIES[1] : self::SERIES[2]);
            $ya = $sy($b['a']);
            $yb = $sy($b['b']);
            $this->rect($x, min($ya, $yb), $bw, max(1, abs($ya - $yb)), $col, 3);
            if ($i < count($bars) - 1) {
                $this->line($x + $bw, $yb, $x + $band, $yb, '#9e9e9e', 1, true);
            }
            $lbl = self::compact($b['s']['value'], $unit);
            $up = $b['b'] >= $b['a'];
            $ty = $isTot ? ($b['b'] >= 0 ? $yb - 5 : $yb + 13) : ($up ? $yb - 5 : $yb + 13);
            $this->text($x + $bw / 2, $ty, $lbl, 9, self::INK, 'middle', $isTot);
            // etichetta della voce su due righe se necessario
            $words = explode(' ', $b['s']['label']);
            $lines = [''];
            foreach ($words as $w) {
                $try = trim(end($lines) . ' ' . $w);
                if (self::text_w($try, 9.5) > $band - 4 && end($lines) !== '') {
                    $lines[] = $w;
                } else {
                    $lines[count($lines) - 1] = $try;
                }
            }
            foreach (array_slice($lines, 0, 2) as $li => $l) {
                $this->text($x + $bw / 2, $bottom + 16 + $li * 12, $l, 9.5, self::INK2, 'middle');
            }
        }
        $this->h = (int) ceil($bottom + 42);
    }

    /** Anello con la distribuzione degli esiti (adeguato / attenzione / critico). */
    private function donut(array $c): void
    {
        $segs = array_values(array_filter($c['segments'], fn($s) => $s['value'] > 0));
        $tot = array_sum(array_column($segs, 'value'));
        $cx = 110;
        $cy = 104;
        $r1 = 92;
        $r0 = 62;
        $a = -M_PI / 2;
        $n = count($segs);
        foreach ($segs as $s) {
            $sweep = 2 * M_PI * $s['value'] / $tot;
            $gap = $n > 1 ? 0.03 : 0;
            $pts = [];
            $steps = max(8, (int) ceil($sweep / 0.05));
            for ($i = 0; $i <= $steps; $i++) {
                $t = $a + $gap / 2 + ($sweep - $gap) * $i / $steps;
                $pts[] = [$cx + $r1 * cos($t), $cy + $r1 * sin($t)];
            }
            for ($i = $steps; $i >= 0; $i--) {
                $t = $a + $gap / 2 + ($sweep - $gap) * $i / $steps;
                $pts[] = [$cx + $r0 * cos($t), $cy + $r0 * sin($t)];
            }
            $this->polygon($pts, $s['color']);
            $a += $sweep;
        }
        $this->text($cx, $cy + 6, (string) $tot, 28, self::INK, 'middle', true);
        $this->text($cx, $cy + 24, $c['center'] ?? 'indicatori', 10, self::INK2, 'middle');
        $y = $cy - (count($c['segments']) - 1) * 17 - 4;
        foreach ($c['segments'] as $s) {
            $this->circle(250, $y - 4, 6, $s['color'], null);
            $this->text(264, $y, (string) $s['value'], 15, self::INK, 'start', true);
            $this->text(264 + self::text_w((string) $s['value'], 15, true) + 8, $y, $s['name'], 12, self::INK2);
            $y += 34;
        }
        $this->h = 212;
    }

    // ------------------------------------------------------------------ costruzione ed esportazione

    /** @return array{w:int,h:int,scene:array} */
    public static function scene(array $spec): array
    {
        $r = new self();
        $kind = $spec['kind'];
        $r->$kind($spec);
        $w = $kind === 'donut' ? 440 : self::W;
        // margine perimetrale: nessun glifo o estremità arrotondata tocca il bordo dell'immagine
        $pad = 8;
        $scene = [];
        foreach ($r->scene as $p) {
            switch ($p[0]) {
                case 'rect':
                case 'circle':
                case 'text':
                    $p[1] += $pad;
                    $p[2] += $pad;
                    break;
                case 'line':
                    $p[1] += $pad;
                    $p[2] += $pad;
                    $p[3] += $pad;
                    $p[4] += $pad;
                    break;
                case 'poly':
                case 'polygon':
                    $p[1] = array_map(static fn($q) => [$q[0] + $pad, $q[1] + $pad], $p[1]);
                    break;
            }
            $scene[] = $p;
        }
        return ['w' => $w + 2 * $pad, 'h' => $r->h + 2 * $pad, 'scene' => $scene];
    }

    private static function attr(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function f(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    /** Percorso SVG di un rettangolo con alcuni angoli arrotondati. */
    private static function rect_path(float $x, float $y, float $w, float $h, float $r, string $round): string
    {
        $tl = $tr = $br = $bl = 0.0;
        switch ($round) {
            case 'top': $tl = $tr = $r; break;
            case 'bottom': $bl = $br = $r; break;
            case 'left': $tl = $bl = $r; break;
            case 'right': $tr = $br = $r; break;
            case 'none': break;
            default: $tl = $tr = $br = $bl = $r;
        }
        $f = [self::class, 'f'];
        return 'M' . $f($x + $tl) . ' ' . $f($y)
            . 'H' . $f($x + $w - $tr) . ($tr ? 'Q' . $f($x + $w) . ' ' . $f($y) . ' ' . $f($x + $w) . ' ' . $f($y + $tr) : '')
            . 'V' . $f($y + $h - $br) . ($br ? 'Q' . $f($x + $w) . ' ' . $f($y + $h) . ' ' . $f($x + $w - $br) . ' ' . $f($y + $h) : '')
            . 'H' . $f($x + $bl) . ($bl ? 'Q' . $f($x) . ' ' . $f($y + $h) . ' ' . $f($x) . ' ' . $f($y + $h - $bl) : '')
            . 'V' . $f($y + $tl) . ($tl ? 'Q' . $f($x) . ' ' . $f($y) . ' ' . $f($x + $tl) . ' ' . $f($y) : '') . 'Z';
    }

    public static function svg(array $spec, string $title = ''): string
    {
        $s = self::scene($spec);
        $f = [self::class, 'f'];
        $o = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $s['w'] . ' ' . $s['h'] . '" width="' . $s['w'] . '" height="' . $s['h'] . '" style="max-width:100%;height:auto" role="img" aria-label="' . self::attr($title) . '" font-family="Arial, \'Liberation Sans\', Helvetica, sans-serif">';
        foreach ($s['scene'] as $p) {
            switch ($p[0]) {
                case 'rect':
                    [, $x, $y, $w, $h, $fill, $r, $round] = $p;
                    $o .= $r > 0 && $round !== 'all'
                        ? '<path d="' . self::rect_path($x, $y, $w, $h, $r, $round) . '" fill="' . $fill . '"/>'
                        : '<rect x="' . $f($x) . '" y="' . $f($y) . '" width="' . $f($w) . '" height="' . $f($h) . '"' . ($r > 0 ? ' rx="' . $f($r) . '"' : '') . ' fill="' . $fill . '"/>';
                    break;
                case 'line':
                    [, $x1, $y1, $x2, $y2, $c, $w, $dash] = $p;
                    $o .= '<line x1="' . $f($x1) . '" y1="' . $f($y1) . '" x2="' . $f($x2) . '" y2="' . $f($y2) . '" stroke="' . $c . '" stroke-width="' . $f($w) . '"' . ($dash ? ' stroke-dasharray="4 3"' : '') . '/>';
                    break;
                case 'poly':
                    [, $pts, $c, $w] = $p;
                    $o .= '<polyline points="' . implode(' ', array_map(fn($q) => $f($q[0]) . ',' . $f($q[1]), $pts)) . '" fill="none" stroke="' . $c . '" stroke-width="' . $f($w) . '" stroke-linejoin="round" stroke-linecap="round"/>';
                    break;
                case 'polygon':
                    [, $pts, $fill] = $p;
                    $o .= '<polygon points="' . implode(' ', array_map(fn($q) => $f($q[0]) . ',' . $f($q[1]), $pts)) . '" fill="' . $fill . '"/>';
                    break;
                case 'circle':
                    [, $cx, $cy, $r, $fill, $ring] = $p;
                    $o .= '<circle cx="' . $f($cx) . '" cy="' . $f($cy) . '" r="' . $f($r) . '" fill="' . $fill . '"' . ($ring ? ' stroke="' . $ring . '" stroke-width="2"' : '') . '/>';
                    break;
                case 'text':
                    [, $x, $y, $t, $size, $c, $anchor, $bold] = $p;
                    $o .= '<text x="' . $f($x) . '" y="' . $f($y) . '" font-size="' . $f($size) . '" fill="' . $c . '"' . ($anchor !== 'start' ? ' text-anchor="' . $anchor . '"' : '') . ($bold ? ' font-weight="bold"' : '') . '>' . self::attr($t) . '</text>';
                    break;
            }
        }
        return $o . '</svg>';
    }

    public static function png_supported(): bool
    {
        return function_exists('imagecreatetruecolor') && function_exists('imagettftext') && is_file(self::font());
    }

    /**
     * PNG del grafico (GD, sovracampionamento 3× e riduzione alla scala richiesta).
     * @return array{data:string,w:int,h:int}|null  w/h in px logici
     */
    public static function png(array $spec, int $scale = 3): ?array
    {
        if (!self::png_supported()) {
            return null;
        }
        $s = self::scene($spec);
        $ss = $scale * 2; // disegno a doppia risoluzione, poi riduzione: bordi lisci
        $W = $s['w'] * $ss;
        $H = $s['h'] * $ss;
        $im = imagecreatetruecolor($W, $H);
        imagealphablending($im, true);
        $white = imagecolorallocate($im, 255, 255, 255);
        imagefilledrectangle($im, 0, 0, $W, $H, $white);
        $col = static function (string $hex) use ($im) {
            $hex = ltrim($hex, '#');
            return imagecolorallocate($im, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)));
        };
        $k = static fn(float $v): int => (int) round($v * $ss);
        $disc = static function (float $cx, float $cy, float $r, $c) use ($im, $ss) {
            $d = (int) round(2 * $r * $ss);
            if ($d > 0) {
                imagefilledellipse($im, (int) round($cx * $ss), (int) round($cy * $ss), $d, $d, $c);
            }
        };
        $thick = static function (float $x1, float $y1, float $x2, float $y2, float $w, $c) use ($im, $ss) {
            $dx = $x2 - $x1;
            $dy = $y2 - $y1;
            $len = sqrt($dx * $dx + $dy * $dy);
            if ($len == 0.0) {
                return;
            }
            $nx = -$dy / $len * $w / 2;
            $ny = $dx / $len * $w / 2;
            $pts = [($x1 + $nx) * $ss, ($y1 + $ny) * $ss, ($x2 + $nx) * $ss, ($y2 + $ny) * $ss, ($x2 - $nx) * $ss, ($y2 - $ny) * $ss, ($x1 - $nx) * $ss, ($y1 - $ny) * $ss];
            imagefilledpolygon($im, array_map(static fn($v) => (int) round($v), $pts), $c);
        };
        foreach ($s['scene'] as $p) {
            switch ($p[0]) {
                case 'rect':
                    [, $x, $y, $w, $h, $fill, $r, $round] = $p;
                    $c = $col($fill);
                    if ($r <= 0) {
                        imagefilledrectangle($im, $k($x), $k($y), $k($x + $w) - 1, $k($y + $h) - 1, $c);
                        break;
                    }
                    $corners = match ($round) {
                        'top' => ['tl', 'tr'],
                        'bottom' => ['bl', 'br'],
                        'left' => ['tl', 'bl'],
                        'right' => ['tr', 'br'],
                        'none' => [],
                        default => ['tl', 'tr', 'bl', 'br'],
                    };
                    imagefilledrectangle($im, $k($x + $r), $k($y), $k($x + $w - $r) - 1, $k($y + $h) - 1, $c);
                    imagefilledrectangle($im, $k($x), $k($y + $r), $k($x + $w) - 1, $k($y + $h - $r) - 1, $c);
                    $pos = ['tl' => [$x + $r, $y + $r], 'tr' => [$x + $w - $r, $y + $r], 'bl' => [$x + $r, $y + $h - $r], 'br' => [$x + $w - $r, $y + $h - $r]];
                    $sq = ['tl' => [$x, $y], 'tr' => [$x + $w - $r, $y], 'bl' => [$x, $y + $h - $r], 'br' => [$x + $w - $r, $y + $h - $r]];
                    foreach ($pos as $name => [$cx, $cy]) {
                        if (in_array($name, $corners, true)) {
                            $disc($cx, $cy, $r, $c);
                        } else {
                            [$sx, $sy] = $sq[$name];
                            imagefilledrectangle($im, $k($sx), $k($sy), $k($sx + $r) - 1, $k($sy + $r) - 1, $c);
                        }
                    }
                    break;
                case 'line':
                    [, $x1, $y1, $x2, $y2, $c, $w, $dash] = $p;
                    $cc = $col($c);
                    if ($dash) {
                        $len = sqrt(($x2 - $x1) ** 2 + ($y2 - $y1) ** 2);
                        for ($t = 0; $t < $len; $t += 7) {
                            $a = $t / $len;
                            $b = min($len, $t + 4) / $len;
                            $thick($x1 + ($x2 - $x1) * $a, $y1 + ($y2 - $y1) * $a, $x1 + ($x2 - $x1) * $b, $y1 + ($y2 - $y1) * $b, $w, $cc);
                        }
                    } else {
                        $thick($x1, $y1, $x2, $y2, $w, $cc);
                    }
                    break;
                case 'poly':
                    [, $pts, $c, $w] = $p;
                    $cc = $col($c);
                    for ($i = 1; $i < count($pts); $i++) {
                        $thick($pts[$i - 1][0], $pts[$i - 1][1], $pts[$i][0], $pts[$i][1], $w, $cc);
                    }
                    foreach ($pts as $q) {
                        $disc($q[0], $q[1], $w / 2, $cc);
                    }
                    break;
                case 'polygon':
                    [, $pts, $fill] = $p;
                    $flat = [];
                    foreach ($pts as $q) {
                        $flat[] = (int) round($q[0] * $ss);
                        $flat[] = (int) round($q[1] * $ss);
                    }
                    imagefilledpolygon($im, $flat, $col($fill));
                    break;
                case 'circle':
                    [, $cx, $cy, $r, $fill, $ring] = $p;
                    if ($ring) {
                        $disc($cx, $cy, $r + 2, $col($ring));
                    }
                    $disc($cx, $cy, $r, $col($fill));
                    break;
                case 'text':
                    [, $x, $y, $t, $size, $c, $anchor, $bold] = $p;
                    $font = self::font($bold);
                    $pt = $size * $ss * 0.75;
                    $bb = imagettfbbox($pt, 0, $font, $t);
                    $tw = abs($bb[2] - $bb[0]);
                    $tx = $x * $ss - ($anchor === 'middle' ? $tw / 2 : ($anchor === 'end' ? $tw : 0));
                    imagettftext($im, $pt, 0, (int) round($tx), (int) round($y * $ss), $col($c), $font, $t);
                    break;
            }
        }
        $outW = $s['w'] * $scale;
        $outH = $s['h'] * $scale;
        $out = imagecreatetruecolor($outW, $outH);
        imagecopyresampled($out, $im, 0, 0, 0, 0, $outW, $outH, $W, $H);
        imagedestroy($im);
        ob_start();
        imagepng($out, null, 9);
        $data = (string) ob_get_clean();
        imagedestroy($out);
        return ['data' => $data, 'w' => $s['w'], 'h' => $s['h']];
    }
}
