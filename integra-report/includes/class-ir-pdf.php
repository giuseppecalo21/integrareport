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
        return ($this->model['meta']['bozza'] ? 'BOZZA_' : '') . 'Report_Consulenziale_' . $name . '_' . wp_date('Y-m-d') . '.pdf';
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
        $draft = $m['bozza'];
        $head = ($draft ? IR_Document::DRAFT . '  •  ' : '') . 'REPORT DI CONSULENZA  •  ' . $m['ragione_sociale'] . '  •  ' . $m['periodo'];
        $foot = ($m['studio'] ?: 'Integra') . ($m['sito'] ? '  |  ' . $m['sito'] : '') . '  |  Emesso il ' . $m['data'];
        $canvas = $pdf->getCanvas();
        $canvas->page_script(static function ($pageNumber, $pageCount, $canvas, $fontMetrics) use ($head, $foot, $draft) {
            $font = $fontMetrics->getFont('IntegraSans') ?: $fontMetrics->getFont('helvetica');
            $w = $canvas->get_width();
            $h = $canvas->get_height();
            if ($draft) {
                $canvas->save();
                $canvas->set_opacity(0.10);
                $canvas->text($w / 2 - 175, $h / 2 + 95, 'BOZZA', $font, 130, [0.86, 0.23, 0.24], 0.0, 0.0, -45);
                $canvas->restore();
            }
            if ($pageNumber === 1) {
                return;
            }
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
@page { margin: 56pt 56.7pt 52pt 56.7pt; }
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
.band { position: absolute; left: 0; top: 0; width: 7mm; height: 296mm; background: ' . self::BLUE . '; }
.orb1 { position: absolute; right: -45mm; top: -55mm; width: 130mm; height: 130mm; border-radius: 65mm; background: #EFF9FE; }
.orb2 { position: absolute; right: -30mm; top: -42mm; width: 74mm; height: 74mm; border-radius: 37mm; background: #DFF3FC; }
.c-logo { position: absolute; left: 26mm; top: 22mm; }
.c-studio { font-size: 16pt; font-weight: bold; color: ' . self::GRAY . '; }
.cover-body { position: absolute; left: 26mm; top: 78mm; right: 20mm; color: ' . self::GRAY . '; }
.c-k { font-size: 11pt; font-weight: bold; letter-spacing: 2px; color: ' . self::BLUE . '; margin-bottom: 26px; }
.c-draft { font-size: 13pt; font-weight: bold; color: #DC3C3D; margin-bottom: 14px; }
.c-l { font-size: 9pt; letter-spacing: 1px; color: #8A8A8A; }
.c-n { font-size: 30pt; font-weight: bold; color: #1B2747; line-height: 1.15; margin: 4px 0 8px; }
table.c-kpis { width: 100%; border-collapse: separate; border-spacing: 8px 0; margin: 38px -8px 0; }
table.c-kpis td { background: #F1F9FD; border: 1px solid #D6EEF9; padding: 12px 14px; vertical-align: top; }
.c-kl { font-size: 8.5pt; color: #4F6B7A; }
.c-kv { font-size: 19pt; font-weight: bold; color: #1B2747; }
.c-kn { font-size: 7.8pt; color: #6A7F8A; }
.c-sum { margin-top: 32px; }
.c-chips { margin-top: 8px; font-size: 11pt; font-weight: bold; color: #191919; }
.c-chips img { width: 15px; height: 15px; vertical-align: middle; }
.c-chips span { margin-right: 22px; }
.cover-foot { position: absolute; left: 26mm; bottom: 20mm; right: 20mm; font-size: 9pt; color: ' . self::GRAY . '; border-top: 1px solid #DDDDDD; padding-top: 10px; }
.cover-foot table { width: 100%; border-collapse: collapse; }
.cover-foot td { vertical-align: top; width: 50%; }
table.toc { width: 100%; border-collapse: collapse; margin-top: 10px; }
.toc td { padding: 7px 0; border-bottom: 1px solid #eee; font-size: 11pt; }
.toc td.n { color: ' . self::BLUE . '; font-weight: bold; width: 28px; }
.lead { color: ' . self::BLUE . '; font-size: 12.5pt; margin: -4px 0 14px; }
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
table.data td.txt, table.data th.txt { text-align: left; }
table.data tr { page-break-inside: avoid; }
table.data tr.alt td { background: #F4F4F4; }
table.data tr.tot td { background: #E6F6FD; font-weight: bold; }
table.data td.l-good { background: #E5F5E5; } table.data td.l-bad { background: #FFE5E5; } table.data td.l-warn { background: #FFF4D6; }
thead { display: table-header-group; }
';

        $toc = [];
        if (!empty($m['dashboard'])) {
            $toc[] = ['', 'Cruscotto di sintesi'];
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
        $h .= '<div class="sec"><h1>Indice</h1><table class="toc">' . implode('', array_map(fn($t) => '<tr><td class="n">' . self::e($t[0]) . '</td><td>' . self::e($t[1]) . '</td></tr>', $toc)) . '</table></div>';
        if (!empty($m['dashboard'])) {
            $h .= $this->dashboard($m['dashboard']);
        }
        $h .= '<div class="sec"><h1>Premessa metodologica</h1>' . $this->blocks($m['premessa']) . '</div>';
        foreach ($m['sections'] as $s) {
            $h .= '<div class="sec"><h1>' . self::e($s['title']) . '</h1>' . $this->blocks($s['blocks'], $s['tables']) . '</div>';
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

    private static function img(string $svg): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /** Copertina: stessi contenuti di quella a schermo e del file Word. */
    private function cover(): string
    {
        $m = $this->model['meta'];
        $logo = IR_Document::logo_file();
        $head = '<div class="c-studio">' . self::e($m['studio']) . '</div>';
        if ($logo) {
            $w = min(68.0, 15.5 * $logo['w'] / max(1, $logo['h'])); // millimetri
            $head = '<img style="width:' . round($w, 1) . 'mm" src="data:image/' . ($logo['ext'] === 'png' ? 'png' : 'jpeg') . ';base64,' . base64_encode((string) file_get_contents($logo['path'])) . '" alt="' . self::e($m['studio']) . '">';
        }
        $h = '<div class="cover"><div class="orb1"></div><div class="orb2"></div><div class="band"></div><div class="c-logo">' . $head . '</div>'
            . '<div class="cover-body">' . ($m['bozza'] ? '<div class="c-draft">' . self::e(IR_Document::DRAFT) . '</div>' : '') . '<div class="c-k">' . self::e(mb_strtoupper($m['sottotitolo'])) . '</div>'
            . '<div class="c-l">PREPARATO PER</div><div class="c-n">' . self::e($m['ragione_sociale'] ?: '—') . '</div>'
            . '<div>' . self::e($m['forma']) . ($m['piva'] ? ' · P.IVA ' . self::e($m['piva']) : '') . ' · ' . self::e(mb_strtoupper(mb_substr($m['periodo'], 0, 1)) . mb_substr($m['periodo'], 1)) . '</div>';
        if ($m['cover_kpis']) {
            $w = round(100 / count($m['cover_kpis']), 2);
            $h .= '<table class="c-kpis"><tr>' . implode('', array_map(static fn($k) => '<td style="width:' . $w . '%"><div class="c-kl">' . self::e($k['label']) . '</div><div class="c-kv">' . self::e($k['value']) . '</div><div class="c-kn">' . self::e($k['note']) . '</div></td>', $m['cover_kpis'])) . '</tr></table>';
        }
        $sum = $m['cover_summary'];
        if (!empty($sum['year'])) {
            $chips = '';
            foreach (['good' => 'adeguati', 'warn' => "da tenere d'occhio", 'bad' => 'critici'] as $lvl => $txt) {
                $chips .= '<span><img src="' . self::img(IR_Charts::status_icon($lvl)) . '" alt=""> ' . (int) $sum[$lvl] . ' ' . self::e($txt) . '</span> ';
            }
            $h .= '<div class="c-sum"><div class="c-l">' . self::e("GLI INDICATORI DELL'ESERCIZIO {$sum['year']} IN SINTESI") . '</div><div class="c-chips">' . $chips . '</div>' . (!empty($sum['note']) ? '<div class="c-kn">' . self::e($sum['note']) . '</div>' : '') . '</div>';
        }
        $sign = self::e($m['studio']) . ($m['sito'] ? ' · ' . self::e($m['sito']) : '') . (trim($m['consulente']) !== '' ? '<br>' . nl2br(self::e(trim($m['consulente']))) : '');
        return $h . '</div><div class="cover-foot"><table><tr><td><b>' . self::e($m['data']) . '</b><br>Finalità: ' . self::e($m['finalita']) . '<br>Documento riservato</td><td style="text-align:right">' . $sign . '</td></tr></table></div></div>';
    }

    private function dashboard(array $charts): string
    {
        $h = '<div class="sec"><h1>Cruscotto di sintesi</h1><p>' . self::e($this->model['meta']['ragione_sociale'] . " in sintesi: i numeri, gli andamenti e i giudizi principali dell'analisi, calcolati sui dati riportati nel documento.") . '</p>';
        return $h . implode('', array_map([$this, 'chart'], $charts)) . '</div>';
    }

    /** Grafico vettoriale: lo stesso disegno del visualizzatore, senza passare dal browser. */
    private function chart(array $c): string
    {
        return '<div class="chart"><div class="chart-t">' . self::e($c['title']) . '</div>'
            . (!empty($c['subtitle']) ? '<div class="chart-s">' . self::e($c['subtitle']) . '</div>' : '')
            . '<img src="' . self::img(IR_Charts::svg_for_pdf($c['svg'])) . '" alt="' . self::e($c['title']) . '">'
            . (!empty($c['note']) ? '<div class="note">' . self::e($c['note']) . '</div>' : '') . '</div>';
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

    private function blocks(array $blocks, array $tables = []): string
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
                    }
                    break;
                case 'chart':
                    $o .= $this->chart($b);
                    break;
            }
        }
        return $o;
    }

    private function table(array $t): string
    {
        $o = '<div class="tbl"><div class="tbl-t">' . self::e($t['title']) . '</div><table class="data"><thead><tr>';
        $textual = (bool) array_filter($t['rows'], static fn($r) => (bool) array_filter($r['cells'], static fn($c) => mb_strlen((string) $c['v']) > 24));
        foreach ($t['columns'] as $c) {
            $o .= '<th' . ($textual ? ' class="txt"' : '') . '>' . self::e($c) . '</th>';
        }
        $o .= '</tr></thead><tbody>';
        foreach ($t['rows'] as $i => $r) {
            $cls = !empty($r['total']) ? 'tot' : ($i % 2 ? 'alt' : '');
            $o .= '<tr class="' . $cls . '"><td>' . self::e($r['label']) . '</td>';
            foreach ($r['cells'] as $c) {
                // i valori brevi non vanno a capo; i testi descrittivi (es. anagrafica) sì, allineati a sinistra
                $long = mb_strlen((string) $c['v']) > 24;
                $cls = trim((!empty($c['level']) ? 'l-' . $c['level'] : '') . ($textual ? ' txt' : ''));
                $o .= '<td' . ($cls !== '' ? ' class="' . $cls . '"' : '') . '>' . ($long ? self::e($c['v']) : str_replace(' ', '&nbsp;', self::e($c['v']))) . '</td>';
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
