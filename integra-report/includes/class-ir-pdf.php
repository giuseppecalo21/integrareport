<?php
/**
 * Report per il cliente in PDF, generato sul server con Dompdf (nessuna dipendenza dal browser).
 *
 * Usa lo stesso modello del file Word e del visualizzatore (IR_Document::build): stessi testi,
 * stesse tabelle, stessi grafici. Come il .docx per il cliente, non contiene nomi di file,
 * operatori, evidenziazioni di lavoro, citazioni interne o appendici di audit.
 *
 * Impaginazione: copertina a tutta pagina, indice, cruscotto di sintesi, capitoli che iniziano
 * a pagina nuova, intestazione e piè di pagina con numero di pagina (dalla seconda pagina).
 */

if (!defined('ABSPATH')) {
    exit;
}

final class IR_Pdf
{
    private const BLUE = '#009FE3';
    private const GRAY = '#706F6F';
    private const TEXT = '#222222';
    private const LEVEL = ['good' => '#0AAC23', 'warn' => '#E39A00', 'bad' => '#DC3C3D'];

    private array $state;
    private array $model;

    public function __construct(array $state)
    {
        $this->state = $state;
        $this->model = IR_Document::build($state);
    }

    public static function available(): bool
    {
        return class_exists('\\Dompdf\\Dompdf');
    }

    public function filename(): string
    {
        $name = sanitize_file_name($this->state['profile']['ragione_sociale'] ?: 'Azienda');
        return 'Report_Consulenziale_' . $name . '_' . wp_date('Y-m-d') . '.pdf';
    }

    private static function e(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** Cartella scrivibile per la cache dei caratteri di Dompdf. */
    private static function font_dir(): string
    {
        $up = wp_upload_dir();
        $dir = trailingslashit($up['basedir']) . 'integra-report/pdf-fonts';
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        return $dir;
    }

    /** Genera il PDF e restituisce il contenuto binario. */
    public function render(): string
    {
        if (!self::available()) {
            throw new RuntimeException('Libreria PDF non disponibile: installa il pacchetto completo del plugin (cartella vendor/).');
        }
        $fontDir = self::font_dir();
        $opt = new \Dompdf\Options();
        $opt->set('fontDir', $fontDir);
        $opt->set('fontCache', $fontDir);
        $opt->set('tempDir', $fontDir);
        $opt->set('chroot', [rtrim(IR_DIR, '/'), $fontDir]);
        $opt->set('isRemoteEnabled', false);
        $opt->set('isPhpEnabled', false);
        $opt->set('isFontSubsettingEnabled', true);
        $opt->set('defaultFont', 'IntegraSans');
        $opt->set('dpi', 96);
        $pdf = new \Dompdf\Dompdf($opt);
        $pdf->setPaper('A4', 'portrait');
        $pdf->loadHtml($this->html(), 'UTF-8');
        $pdf->render();

        // intestazione e piè di pagina dalla seconda pagina (la copertina resta pulita)
        $m = $this->model['meta'];
        $head = 'REPORT DI CONSULENZA  •  ' . $m['ragione_sociale'] . '  •  ' . $m['periodo'];
        $foot = ($m['studio'] ?: 'Integra') . ($m['sito'] ? '  |  ' . $m['sito'] : '') . '  |  Emesso il ' . $m['data'];
        $canvas = $pdf->getCanvas();
        $canvas->page_script(static function ($pageNumber, $pageCount, $canvas, $fontMetrics) use ($head, $foot) {
            if ($pageNumber === 1) {
                return;
            }
            $font = $fontMetrics->getFont('IntegraSans') ?: $fontMetrics->getFont('helvetica');
            $w = $canvas->get_width();
            $h = $canvas->get_height();
            $gray = [0.44, 0.435, 0.435];
            $blue = [0, 0.62, 0.89];
            $size = 7.5;
            $tw = $fontMetrics->getTextWidth($head, $font, $size);
            $canvas->text($w - 56.7 - $tw, 30, $head, $font, $size, $gray);
            $canvas->line(56.7, 42, $w - 56.7, 42, $blue, 0.6);
            $canvas->line(56.7, $h - 40, $w - 56.7, $h - 40, [0.85, 0.85, 0.85], 0.5);
            $canvas->text(56.7, $h - 32, $foot, $font, $size, $gray);
            $pg = 'Pagina ' . $pageNumber . ' di ' . $pageCount;
            $canvas->text($w - 56.7 - $fontMetrics->getTextWidth($pg, $font, $size), $h - 32, $pg, $font, $size, $gray);
        });
        return (string) $pdf->output();
    }

    // ------------------------------------------------------------------ HTML

    public function html(): string
    {
        $m = $this->model;
        $font = static fn(string $f) => 'file://' . IR_DIR . 'assets/fonts/' . $f;
        $css = '
@font-face { font-family: "IntegraSans"; font-weight: normal; src: url("' . $font('LiberationSans-Regular.ttf') . '") format("truetype"); }
@font-face { font-family: "IntegraSans"; font-weight: bold; src: url("' . $font('LiberationSans-Bold.ttf') . '") format("truetype"); }
@font-face { font-family: "IntegraSans"; font-style: italic; src: url("' . $font('LiberationSans-Italic.ttf') . '") format("truetype"); }
@font-face { font-family: "IntegraSans"; font-weight: bold; font-style: italic; src: url("' . $font('LiberationSans-BoldItalic.ttf') . '") format("truetype"); }
@page { margin: 62px 56.7px 60px 56.7px; }
@page :first { margin: 0; }
body { font-family: "IntegraSans", sans-serif; font-size: 10.5pt; color: ' . self::TEXT . '; line-height: 1.45; }
h1 { font-size: 20pt; color: ' . self::GRAY . '; margin: 0 0 14px; padding-top: 10px; border-top: 3px solid ' . self::BLUE . '; page-break-after: avoid; }
h2 { font-size: 13pt; color: ' . self::BLUE . '; margin: 18px 0 6px; page-break-after: avoid; }
p { margin: 0 0 8px; text-align: justify; }
ul, ol { margin: 0 0 8px 0; padding-left: 20px; }
li { margin-bottom: 3px; }
a { color: ' . self::BLUE . '; text-decoration: none; }
.sec { page-break-before: always; }
.cover { position: relative; width: 210mm; height: 296mm; }
.band { position: absolute; left: 0; top: 0; width: 22mm; height: 296mm; background: ' . self::BLUE . '; }
.band2 { position: absolute; left: 22mm; top: 0; width: 3mm; height: 296mm; background: #7FCFF1; }
.orb1 { position: absolute; right: -60mm; top: -50mm; width: 150mm; height: 150mm; border-radius: 75mm; background: #E6F6FD; }
.orb2 { position: absolute; right: 18mm; top: 52mm; width: 34mm; height: 34mm; border-radius: 17mm; background: #CDEEFB; }
.cover-body { position: absolute; left: 42mm; top: 92mm; right: 22mm; color: ' . self::GRAY . '; }
.c-t { font-size: 40pt; font-weight: bold; letter-spacing: 6px; color: ' . self::GRAY . '; }
.c-s { font-size: 16pt; color: ' . self::BLUE . '; margin: 4px 0 40px; }
.c-l { font-size: 9pt; font-weight: bold; letter-spacing: 2px; }
.c-n { font-size: 22pt; font-weight: bold; color: ' . self::TEXT . '; margin: 4px 0 2px; }
.c-meta { margin-top: 34px; font-size: 10pt; }
.c-p { color: ' . self::BLUE . '; font-style: italic; }
.cover-foot { position: absolute; left: 42mm; bottom: 22mm; right: 22mm; font-size: 8.5pt; color: ' . self::GRAY . '; border-top: 1px solid #ddd; padding-top: 8px; }
.toc { list-style: none; padding: 0; margin: 10px 0 0; }
.toc li { padding: 7px 0; border-bottom: 1px solid #eee; font-size: 11pt; }
.toc .n { color: ' . self::BLUE . '; font-weight: bold; display: inline-block; width: 26px; }
.lead { color: ' . self::BLUE . '; font-size: 12.5pt; margin: -4px 0 14px; }
table.tiles { width: 100%; border-collapse: separate; border-spacing: 6px; margin: 0 -6px; }
table.tiles td { width: 25%; vertical-align: top; background: #F4F8FB; border-top: 4px solid ' . self::BLUE . '; padding: 9px 10px 10px; }
.t-l { font-size: 8.5pt; color: ' . self::GRAY . '; }
.t-v { font-size: 16pt; font-weight: bold; color: ' . self::TEXT . '; margin: 2px 0; }
.t-s { font-size: 7.8pt; color: ' . self::GRAY . '; }
.t-e { font-size: 8pt; font-weight: bold; color: ' . self::GRAY . '; margin-top: 4px; }
.dot { font-size: 10pt; }
table.split { width: 100%; border-collapse: collapse; margin-top: 4px; }
table.split td { vertical-align: middle; }
.chart { page-break-inside: avoid; margin: 16px 0 10px; }
.chart-t { font-weight: bold; color: ' . self::GRAY . '; font-size: 10.5pt; }
.chart-s { color: ' . self::GRAY . '; font-size: 8.5pt; margin-bottom: 4px; }
.chart img { width: 100%; }
.note { font-size: 8pt; color: ' . self::GRAY . '; font-style: italic; margin-top: 2px; }
.tbl { margin: 14px 0 6px; }
.tbl-t { font-weight: bold; color: ' . self::GRAY . '; margin-bottom: 4px; page-break-after: avoid; }
table.data { width: 100%; border-collapse: collapse; font-size: 8.6pt; }
table.data th { background: ' . self::BLUE . '; color: #fff; text-align: right; padding: 4px 6px; font-weight: bold; }
table.data th:first-child, table.data td:first-child { text-align: left; }
table.data td { border: 0.6px solid #ccc; padding: 3px 6px; text-align: right; }
table.data tr { page-break-inside: avoid; }
table.data tr.alt td { background: #F4F4F4; }
table.data tr.tot td { background: #E6F6FD; font-weight: bold; }
table.data td.l-good { background: #E5F5E5; } table.data td.l-bad { background: #FFE5E5; } table.data td.l-warn { background: #FFF4D6; }
thead { display: table-header-group; }
';

        $toc = [];
        if (!empty($m['dashboard'])) {
            $toc[] = ['', $m['dashboard']['title']];
        }
        $toc[] = ['', 'Premessa metodologica'];
        foreach ($m['sections'] as $s) {
            $toc[] = $s['num'] ? [(string) $s['num'], preg_replace('/^\d+\.\s*/', '', $s['title'])] : ['', $s['title']];
        }
        $toc[] = ['', "Documentazione esaminata e perimetro dell'analisi"];
        if ($m['appendice']) {
            $toc[] = ['', 'Appendice — Prospetti contabili riclassificati e indici'];
        }
        $toc[] = ['', 'Fonti normative e bibliografia'];
        $toc[] = ['', 'Disclaimer professionale'];

        $h = '<!doctype html><html lang="it"><head><meta charset="utf-8"><style>' . $css . '</style></head><body>';
        $h .= $this->cover();
        $h .= '<div class="sec"><h1>Indice</h1><ul class="toc">' . implode('', array_map(fn($t) => '<li><span class="n">' . self::e($t[0]) . '</span>' . self::e($t[1]) . '</li>', $toc)) . '</ul></div>';
        if (!empty($m['dashboard'])) {
            $h .= $this->dashboard($m['dashboard']);
        }
        $h .= '<div class="sec"><h1>Premessa metodologica</h1>' . $this->blocks($m['premessa']) . '</div>';
        foreach ($m['sections'] as $s) {
            $h .= '<div class="sec"><h1>' . self::e($s['title']) . '</h1>' . $this->blocks($s['blocks'], $s['tables'], $s['charts'] ?? []) . '</div>';
        }
        $h .= '<div class="sec"><h1>Documentazione esaminata e perimetro dell\'analisi</h1>' . $this->blocks($m['documentazione']) . '</div>';
        if ($m['appendice']) {
            $h .= '<div class="sec"><h1>Appendice — Prospetti contabili riclassificati e indici</h1><p>Prospetti riclassificati e indicatori calcolati sui bilanci degli esercizi esaminati. Importi in euro.</p>';
            foreach ($m['appendice'] as $t) {
                $h .= $this->table($t);
            }
            $h .= '</div>';
        }
        $h .= '<div class="sec"><h1>Fonti normative e bibliografia</h1>' . $this->blocks($m['fonti']) . '</div>';
        $h .= '<div class="sec"><h1>Disclaimer professionale</h1>' . $this->blocks($m['disclaimer']) . '</div>';
        return $h . '</body></html>';
    }

    private function cover(): string
    {
        $m = $this->model['meta'];
        return '<div class="cover"><div class="orb1"></div><div class="orb2"></div><div class="band"></div><div class="band2"></div>'
            . '<div class="cover-body"><div class="c-t">REPORT</div><div class="c-s">Analisi Economico-Finanziaria e Strategica</div>'
            . '<div class="c-l">PREPARATO PER</div><div class="c-n">' . self::e($m['ragione_sociale'] ?: '—') . '</div>'
            . '<div>' . self::e($m['forma']) . ($m['piva'] ? '  |  P.IVA ' . self::e($m['piva']) : '') . '</div>'
            . '<div class="c-meta"><div>' . self::e($m['data']) . '</div><div class="c-p">Periodo di riferimento: ' . self::e($m['periodo']) . '</div><div>Finalità: ' . self::e($m['finalita']) . '</div></div></div>'
            . '<div class="cover-foot">Documento riservato — Versione 1.0 — Rev. del ' . self::e($m['data']) . ($m['studio'] ? '<br>' . self::e($m['studio']) . ($m['sito'] ? '  |  ' . self::e($m['sito']) : '') : '') . '</div></div>';
    }

    private function dashboard(array $d): string
    {
        $h = '<div class="sec"><h1>' . self::e($d['title']) . '</h1><div class="lead">' . self::e($d['subtitle']) . '</div>';
        if ($d['tiles']) {
            $h .= '<table class="tiles">';
            foreach (array_chunk($d['tiles'], 4) as $row) {
                $h .= '<tr>';
                for ($i = 0; $i < 4; $i++) {
                    $t = $row[$i] ?? null;
                    if (!$t) {
                        $h .= '<td style="background:none;border:0"></td>';
                        continue;
                    }
                    $c = $t['level'] ? self::LEVEL[$t['level']] : self::BLUE;
                    $h .= '<td style="border-top-color:' . $c . '"><div class="t-l">' . self::e($t['label']) . '</div><div class="t-v">' . self::e($t['value']) . '</div>'
                        . ($t['sub'] ? '<div class="t-s">' . self::e($t['sub']) . '</div>' : '')
                        . ($t['level'] ? '<div class="t-e"><span class="dot" style="color:' . $c . '">●</span> ' . self::e($t['level_text']) . '</div>' : '') . '</td>';
                }
                $h .= '</tr>';
            }
            $h .= '</table>';
        }
        if (!empty($d['outcome']) && ($png = IR_Chart_Render::png($d['outcome'], 3))) {
            $o = $d['outcome'];
            $list = '';
            foreach (array_slice($d['attention'], 0, 9) as $a) {
                $list .= '<li>' . self::e($a['label']) . ': <b>' . self::e($a['value']) . '</b></li>';
            }
            $h .= '<div class="chart"><div class="chart-t">' . self::e($o['title']) . '</div><div class="chart-s">' . self::e($o['subtitle']) . '</div>'
                . '<table class="split"><tr><td style="width:52%"><img style="width:100%" src="data:image/png;base64,' . base64_encode($png['data']) . '"></td>'
                . '<td style="padding-left:14px"><div style="color:' . self::BLUE . ';font-weight:bold;margin-bottom:6px">Indicatori da tenere sotto osservazione</div>'
                . ($list ? '<ul style="font-size:8.8pt">' . $list . '</ul>' : '<p>Nessun indicatore sotto la soglia di attenzione.</p>') . '</td></tr></table></div>';
        }
        foreach ($d['charts'] as $spec) {
            $h .= $this->chart($spec);
        }
        return $h . '<div class="note">' . self::e($d['note']) . '</div></div>';
    }

    private function chart(array $spec): string
    {
        $png = IR_Chart_Render::png($spec, 3);
        if (!$png) {
            return '';
        }
        $width = round($png['w'] / (IR_Chart_Render::W + 16) * 100, 2);
        return '<div class="chart"><div class="chart-t">' . self::e($spec['title']) . '</div>'
            . (!empty($spec['subtitle']) ? '<div class="chart-s">' . self::e($spec['subtitle']) . '</div>' : '')
            . '<img style="width:' . $width . '%" src="data:image/png;base64,' . base64_encode($png['data']) . '" alt="' . self::e($spec['title']) . '">'
            . (!empty($spec['note']) ? '<div class="note">' . self::e($spec['note']) . '</div>' : '') . '</div>';
    }

    private function inline(array $runs): string
    {
        $o = '';
        foreach ($runs as $r) {
            $b = !empty($r['b']);
            $t = match ($r['t']) {
                'text', 'ref', 'flag' => self::e($r['v']),
                'bad' => 'dato non disponibile',
                'link' => '<a href="' . self::e($r['href']) . '">' . self::e($r['v']) . '</a>',
                default => '', // citazioni e marcatori di fonte: solo nel fascicolo di audit
            };
            $o .= $b && $t !== '' ? '<b>' . $t . '</b>' : $t;
        }
        return $o;
    }

    private function blocks(array $blocks, array $tables = [], array $charts = []): string
    {
        $o = '';
        foreach ($blocks as $b) {
            switch ($b['type']) {
                case 'h2':
                    $o .= '<h2>' . $this->inline($b['inline']) . '</h2>';
                    break;
                case 'p':
                    $o .= '<p>' . $this->inline($b['inline']) . '</p>';
                    break;
                case 'ul':
                case 'ol':
                    $o .= '<' . $b['type'] . '>' . implode('', array_map(fn($i) => '<li>' . $this->inline($i) . '</li>', $b['items'])) . '</' . $b['type'] . '>';
                    break;
                case 'table':
                    if (isset($tables[$b['id']])) {
                        $o .= $this->table($tables[$b['id']]);
                        foreach ($charts[$b['id']] ?? [] as $spec) {
                            $o .= $this->chart($spec);
                        }
                    }
                    break;
            }
        }
        return $o;
    }

    private function table(array $t): string
    {
        $o = '<div class="tbl"><div class="tbl-t">' . self::e($t['title']) . '</div><table class="data"><thead><tr>';
        foreach ($t['columns'] as $c) {
            $o .= '<th>' . self::e($c) . '</th>';
        }
        $o .= '</tr></thead><tbody>';
        foreach ($t['rows'] as $i => $r) {
            $cls = !empty($r['total']) ? 'tot' : ($i % 2 ? 'alt' : '');
            $o .= '<tr class="' . $cls . '"><td>' . self::e($r['label']) . '</td>';
            foreach ($r['cells'] as $c) {
                $o .= '<td' . (!empty($c['level']) ? ' class="l-' . $c['level'] . '"' : '') . '>' . str_replace(' ', '&nbsp;', self::e($c['v'])) . '</td>';
            }
            $o .= '</tr>';
        }
        $o .= '</tbody></table>';
        foreach ($t['notes'] as $n) {
            $o .= '<div class="note">' . self::e($n) . '</div>';
        }
        return $o . '</div>';
    }
}
