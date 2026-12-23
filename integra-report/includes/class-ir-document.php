<?php
/**
 * Modello del documento finale, condiviso dal visualizzatore web e dall'esportazione .docx.
 * Contiene: parti fisse del template (premessa, checklist, fonti, disclaimer), le sezioni
 * generate e il parser del testo con segnaposto.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class IR_Document
{
    private const NUM_PATTERN = '/(€\s?\d[\d.,]*)|(\b\d{1,3}(?:\.\d{3})+(?:,\d+)?\b)|(\b\d+,\d+\b)|(\b\d+(?:,\d+)?\s?%)|(\b\d+(?:,\d+)?\s?x\b)'
        // interi senza separatore (tranne gli anni) e numeri seguiti da un'unità di misura
        . '|(?<![\d.,\/])(?!(?:19|20)\d{2}\b)\d{4,}(?![\d\/]|[.,]\d)|(?<![\d.,\/])\d+(?=\s+(?:giorni|volte|mila|milioni|miliardi|euro|dipendenti|addetti)\b)/u';

    /**
     * Converte il testo del modello in blocchi con elementi inline.
     * @return array{blocks:array, warnings:array}
     */
    public static function parse(string $text, array $calc, array $state, array $tableIds): array
    {
        $warnings = [];
        $blocks = [];
        $placed = [];
        self::$factNumbers = self::fact_numbers($state);
        $lines = preg_split('/\r\n|\n/', $text);
        $para = [];
        $list = null;

        $flushPara = function () use (&$para, &$blocks, $calc, $state, &$warnings) {
            if ($para) {
                $blocks[] = ['type' => 'p', 'inline' => self::inline(implode(' ', $para), $calc, $state, $warnings)];
                $para = [];
            }
        };
        $flushList = function () use (&$list, &$blocks) {
            if ($list) {
                $blocks[] = $list;
                $list = null;
            }
        };

        foreach ($lines as $raw) {
            $line = trim($raw);
            // residui di formattazione che non devono arrivare al lettore
            if (preg_match('/^(```.*|[-*_]{3,}|={3,})$/u', $line)) {
                $line = '';
            }
            $line = preg_replace('/^>\s*/u', '', $line);
            if ($line === '') {
                $flushPara();
                $flushList();
                continue;
            }
            if (preg_match('/^\[\[TABELLA:([a-z_]+)\]\]$/', $line, $m)) {
                $flushPara();
                $flushList();
                if (in_array($m[1], $tableIds, true) && !in_array($m[1], $placed, true)) {
                    $blocks[] = ['type' => 'table', 'id' => $m[1]];
                    $placed[] = $m[1];
                }
                continue;
            }
            if (preg_match('/^#{2,4}\s+(.+)$/', $line, $m)) {
                $flushPara();
                $flushList();
                $blocks[] = ['type' => 'h2', 'inline' => self::inline(trim($m[1], '# '), $calc, $state, $warnings)];
                continue;
            }
            if (preg_match('/^[-*•]\s+(.+)$/u', $line, $m)) {
                $flushPara();
                if (!$list || $list['type'] !== 'ul') {
                    $flushList();
                    $list = ['type' => 'ul', 'items' => []];
                }
                $list['items'][] = self::inline($m[1], $calc, $state, $warnings);
                continue;
            }
            if (preg_match('/^\d+[.)]\s+(.+)$/', $line, $m)) {
                $flushPara();
                if (!$list || $list['type'] !== 'ol') {
                    $flushList();
                    $list = ['type' => 'ol', 'items' => []];
                }
                $list['items'][] = self::inline($m[1], $calc, $state, $warnings);
                continue;
            }
            $flushList();
            $para[] = $line;
        }
        $flushPara();
        $flushList();

        foreach ($tableIds as $tid) {
            if (!in_array($tid, $placed, true)) {
                $blocks[] = ['type' => 'table', 'id' => $tid];
            }
        }
        return ['blocks' => $blocks, 'warnings' => array_values(array_unique($warnings))];
    }

    /** Numeri dei fatti documentati, per fatto: valgono solo nel paragrafo che cita quel fatto. */
    private static array $factNumbers = [];

    private static function norm_number(string $n): string
    {
        return preg_replace('/[\s€x]/u', '', $n);
    }

    private static function fact_numbers(array $state): array
    {
        $set = [];
        foreach ($state['extraction']['info'] ?? [] as $i) {
            if (preg_match_all(self::NUM_PATTERN, $i['value'], $m)) {
                foreach ($m[0] as $n) {
                    $set[$i['id']][self::norm_number($n)] = true;
                }
            }
        }
        return $set;
    }

    /** Elimina i residui di sintassi Markdown da un tratto di testo semplice. */
    public static function clean_text(string $t): string
    {
        $t = str_replace(['`', '⟦', '⟧'], '', $t);
        $t = preg_replace('/(?<![\p{L}\p{N}])[*_]+(?=[\p{L}\p{N}"«“(])|(?<=[\p{L}\p{N}"»”).,;:!?])[*_]+(?![\p{L}\p{N}])/u', '', $t);
        $t = preg_replace('/\*+/u', '', $t);
        return preg_replace('/^#{1,6}\s+/u', '', $t);
    }

    private static function inline(string $s, array $calc, array $state, array &$warnings): array
    {
        $runs = [];
        $bold = false;
        // numeri ammessi in questo paragrafo: quelli dei fatti che il paragrafo cita
        $known = [];
        if (preg_match_all('/\[\[[FI]:([^\]]+)\]\]/', $s, $fm)) {
            foreach ($fm[1] as $fid) {
                $known += self::$factNumbers[trim($fid)] ?? [];
            }
        }
        $parts = preg_split('/(\[\[(?:K|V|I|F):[^\]]+\]\]|⟦C:\d+⟧|\*\*)/u', $s, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        foreach ($parts as $part) {
            if ($part === '**') {
                $bold = !$bold;
                continue;
            }
            if (preg_match('/^⟦C:(\d+)⟧$/u', $part, $m)) {
                $runs[] = ['t' => 'cite', 'c' => (int) $m[1]];
                continue;
            }
            if (preg_match('/^\[\[F:([^\]]+)\]\]$/', $part, $m)) {
                // marcatore di fonte di un fatto riformulato: invisibile al lettore, serve alla tracciabilità
                $ref = 'I:' . trim($m[1]);
                if (self::ref_display($ref, $calc, $state) !== null) {
                    $runs[] = ['t' => 'src', 'ref' => $ref];
                }
                continue;
            }
            if (preg_match('/^\[\[(K|V|I):([^\]]+)\]\]$/', $part, $m)) {
                $ref = $m[1] . ':' . trim($m[2]);
                $v = self::ref_display($ref, $calc, $state);
                if ($v === null) {
                    $runs[] = ['t' => 'bad', 'v' => '[riferimento non valido]', 'b' => $bold];
                    $warnings[] = "Riferimento non valido nel testo: {$ref}";
                } else {
                    $runs[] = ['t' => 'ref', 'ref' => $ref, 'v' => $v, 'b' => $bold];
                }
                continue;
            }
            // testo semplice: segnala numeri non collegati a una fonte
            $part = self::clean_text($part);
            $offset = 0;
            if (preg_match_all(self::NUM_PATTERN, $part, $mm, PREG_OFFSET_CAPTURE)) {
                foreach ($mm[0] as [$match, $pos]) {
                    if (isset($known[self::norm_number($match)])) {
                        continue; // numero contenuto in un fatto documentato
                    }
                    if (self::is_reference_number($part, $pos, $match)) {
                        continue; // estremi di norme, atti e registri: non sono dati da tracciare
                    }
                    if ($pos > $offset) {
                        $runs[] = ['t' => 'text', 'v' => substr($part, $offset, $pos - $offset), 'b' => $bold];
                    }
                    $runs[] = ['t' => 'flag', 'v' => $match, 'b' => $bold];
                    $warnings[] = "Numero scritto nel testo senza collegamento a una fonte: \"{$match}\" — verificare.";
                    $offset = $pos + strlen($match);
                }
            }
            if ($offset < strlen($part)) {
                $runs[] = ['t' => 'text', 'v' => substr($part, $offset), 'b' => $bold];
            }
        }
        return $runs;
    }

    /** Parole che introducono un numero identificativo (articolo, repertorio, protocollo, iscrizione…). */
    private const REF_BEFORE = '/(?<![\p{L}])(?:artt?\.|articol[oi]|commi|comma|rep\.|repertorio|racc\.|raccolta|prot\.|protocollo|albo|registro|runts|rea|iscrizione|matricola|pratica)(?:\s*(?:n\.|nr\.|num\.|numero)?|\s+[\p{L}\s]{0,30}?(?:n\.|nr\.|num\.|numero))\s*$/iu';
    /** Atto normativo seguito dal suo numero: "Legge 8 novembre 1991 n. 381", "D.Lgs. n. 14/2019". */
    private const LAW_BEFORE = '/(?<![\p{L}])(?:legge|l\.|d\.\s?lgs\.|d\.\s?l\.|d\.\s?p\.\s?r\.|dpr|d\.\s?m\.|decreto|regolamento|reg\.|direttiva|circolare|delibera|determina)[^.;:()€%]{0,40}?(?:n\.|nr\.|num\.|numero)\s*$/iu';

    /**
     * Vero se il numero è l'estremo di una norma, di un atto o di un registro (art. 2086,
     * rep. n. 616.973, n. 1.234/2019) e non un dato quantitativo. Criterio prudente: importi in
     * euro, percentuali e multipli restano sempre segnalati, e l'abbreviazione "L." da sola non
     * basta (può indicare lire).
     */
    private static function is_reference_number(string $text, int $pos, string $match): bool
    {
        if (preg_match('/[€%x]/u', $match)) {
            return false;
        }
        $after = substr($text, $pos + strlen($match), 12);
        if (preg_match('/^\/(?:\d{4}|\d{2})(?!\d)/', $after)) {
            return true; // forma numero/anno
        }
        if (preg_match('/^\s*(?:€|euro\b|eur\b|%|lire\b)/iu', $after)) {
            return false;
        }
        $before = substr($text, max(0, $pos - 80), min(80, $pos));
        if (!mb_check_encoding($before, 'UTF-8')) {
            $before = mb_substr(mb_convert_encoding($before, 'UTF-8', 'UTF-8'), 1);
        }
        return (bool) (preg_match(self::REF_BEFORE, $before) || preg_match(self::LAW_BEFORE, $before));
    }

    public static function ref_display(string $ref, array $calc, array $state): ?string
    {
        if (str_starts_with($ref, 'K:')) {
            $n = $calc['nodes'][substr($ref, 2)] ?? null;
            if (!$n) {
                return null;
            }
            return $n['value'] === null ? 'non valutabile' : ($n['display'] ?? IR_Format::value($n['value'], $n['unit']));
        }
        if (str_starts_with($ref, 'V:')) {
            $e = $calc['data'][substr($ref, 2)] ?? null;
            if (!$e) {
                return null;
            }
            return $e['value'] === null ? 'non disponibile' : IR_Format::value($e['value'], $e['unit']);
        }
        if (str_starts_with($ref, 'I:')) {
            foreach ($state['extraction']['info'] ?? [] as $i) {
                if ('I:' . $i['id'] === $ref) {
                    return $i['value'];
                }
            }
        }
        return null;
    }

    private static function p(string $text): array
    {
        return ['type' => 'p', 'inline' => [['t' => 'text', 'v' => $text]]];
    }

    private static function ul(array $items): array
    {
        return ['type' => 'ul', 'items' => array_map(static fn($t) => is_array($t) ? $t : [['t' => 'text', 'v' => $t]], $items)];
    }

    private static function link(string $label, string $url): array
    {
        return [['t' => 'link', 'v' => $label, 'href' => $url]];
    }

    /**
     * Numerazione progressiva dei capitoli effettivamente presenti nel report: i capitoli non
     * selezionati o esclusi (analitici senza indicatori calcolabili) non lasciano buchi.
     * @return array<string,int> id sezione => numero
     */
    public static function numbering(array $state): array
    {
        $calc = $state['kpi'] ?? null;
        $tb = $calc ? new IR_Tables($state, $calc) : null;
        $map = [];
        $n = 0;
        foreach (IR_Catalog::sections() as $sid => $s) {
            if (!in_array($sid, $state['sections_selected'] ?? [], true)) {
                continue;
            }
            if (($state['report']['sections'][$sid]['status'] ?? '') === 'skipped') {
                continue;
            }
            if ($tb && $s['kind'] === 'analitica' && $sid !== 'S22' && !$tb->for_section($sid)) {
                continue;
            }
            $map[$sid] = ++$n;
        }
        return $map;
    }

    public static function section_title(string $sid, ?int $num): string
    {
        if ($sid === 'S0') {
            return 'Sommario esecutivo';
        }
        $s = IR_Catalog::sections()[$sid];
        return ($num ? $num . '. ' : '') . $s['title'];
    }

    /** Riallinea al numero definitivo le intestazioni "N.M Titolo" scritte durante la stesura. */
    private static function renumber_blocks(array $blocks, int $num, array $hiddenCites): array
    {
        $fix = static function (array $inline) use ($hiddenCites): array {
            $out = [];
            foreach ($inline as $r) {
                if (($r['t'] ?? '') === 'cite' && isset($hiddenCites[$r['c']])) {
                    continue;
                }
                if (($r['t'] ?? '') === 'text') {
                    $r['v'] = self::clean_text($r['v']);
                }
                $out[] = $r;
            }
            return $out;
        };
        foreach ($blocks as &$b) {
            if (isset($b['inline'])) {
                $b['inline'] = $fix($b['inline']);
                if ($b['type'] === 'h2' && $num && isset($b['inline'][0]) && ($b['inline'][0]['t'] ?? '') === 'text') {
                    $b['inline'][0]['v'] = preg_replace('/^\s*§?\s*\d+\.(\d+)/u', $num . '.$1', $b['inline'][0]['v']);
                }
            }
            if (isset($b['items'])) {
                $b['items'] = array_map($fix, $b['items']);
            }
        }
        unset($b);
        return $blocks;
    }

    /** Descrizione formale di un documento caricato, senza nome del file. */
    public static function formal_doc_name(array $state, array $file): string
    {
        $doc = $state['extraction']['docs'][$file['id']] ?? null;
        $tipo = trim((string) ($doc['tipo'] ?? ''));
        $tipo = trim(preg_replace('/\s*[-—–]\s*(scala|importi)\b.*$/iu', '', $tipo), " .\t\n");
        if ($tipo !== '' && mb_strlen($tipo) <= 260) {
            return mb_strtoupper(mb_substr($tipo, 0, 1)) . mb_substr($tipo, 1);
        }
        return IR_Catalog::documents()[$file['slot']]['name'] ?? 'Documento aziendale';
    }

    /** Dicitura dei documenti non ancora consegnabili (copertina, intestazione). */
    public const DRAFT = 'BOZZA — NON DEFINITIVA';

    /**
     * Capitoli scritti su dati che nel frattempo sono cambiati. Ogni capitolo conserva l'impronta
     * dei valori con cui è stato scritto; per i report precedenti alla 1.6 vale il vecchio avviso unico.
     * @return array<int, array{id:string, title:string}>
     */
    public static function outdated(array $state): array
    {
        if (empty($state['kpi'])) {
            return [];
        }
        $catalog = IR_Catalog::sections();
        $out = [];
        foreach (array_merge(['S0'], array_keys($catalog)) as $sid) {
            $sec = $state['report']['sections'][$sid] ?? null;
            if (!$sec || !in_array($sec['status'] ?? '', ['ok', 'skipped'], true) || ($sid !== 'S0' && !in_array($sid, $state['sections_selected'], true))) {
                continue;
            }
            $old = isset($sec['sig']) ? $sec['sig'] !== IR_Writer::signature($state, $state['kpi'], $sid) : !empty($state['report']['stale']);
            if ($old) {
                $out[] = ['id' => $sid, 'title' => $sid === 'S0' ? 'Sommario esecutivo' : "§{$catalog[$sid]['n']} {$catalog[$sid]['title']}"];
            }
        }
        return $out;
    }

    /**
     * Motivi per cui il documento non è consegnabile: finché ce n'è almeno uno, PDF e Word per il
     * cliente escono contrassegnati come bozza.
     * @return string[]
     */
    public static function issues(array $state): array
    {
        $out = [];
        if (empty($state['kpi'])) {
            $out[] = 'dati o parametri sono cambiati: gli indicatori vanno ricalcolati e approvati di nuovo';
        } elseif (empty($state['kpi']['approved_at'])) {
            $out[] = 'il cruscotto degli indicatori non è stato approvato dopo l\'ultimo calcolo';
        }
        $unread = count(array_filter($state['files'] ?? [], static fn($f) => ($f['extraction']['status'] ?? 'pending') !== 'done'));
        if ($unread) {
            $out[] = $unread === 1 ? 'un documento caricato non è stato letto: leggilo oppure rimuovilo' : "{$unread} documenti caricati non sono stati letti: leggili oppure rimuovili";
        }
        if (IR_Openapi::identity_mismatch($state)) {
            $out[] = 'le schede della banca dati e l\'anagrafica non riguardano la stessa impresa (partita IVA o codice fiscale diversi)';
        }
        if ($n = count(self::pending($state))) {
            $out[] = $n === 1 ? 'manca un capitolo previsto' : "mancano {$n} capitoli previsti";
        }
        if ($n = count(self::outdated($state))) {
            $out[] = $n === 1 ? 'un capitolo è stato scritto su dati poi modificati' : "{$n} capitoli sono stati scritti su dati poi modificati";
        }
        return $out;
    }

    /** Modello completo del report. */
    public static function build(array $state): array
    {
        $profile = $state['profile'];
        $calc = $state['kpi'] ?? ['nodes' => [], 'data' => [], 'checks' => [], 'periods' => ['annual' => []]];
        IR_Params::pin($calc['params'] ?? null); // soglie e parametri del calcolo approvato, non quelli correnti
        $issues = self::issues($state);
        $report = $state['report'] ?? ['sections' => []];
        $catalog = IR_Catalog::sections();
        $finDef = IR_Catalog::finalita()[$profile['finalita']] ?? null;
        $fin = $finDef['label'] ?? '';
        $finTxt = $fin . ($profile['finalita_altro'] ? ' — ' . $profile['finalita_altro'] : '');
        $periods = $calc['periods']['annual'] ?? [];
        $periodTxt = $periods ? (count($periods) > 1 ? 'esercizi ' . reset($periods) . '-' . end($periods) : 'esercizio ' . reset($periods)) : ($profile['esercizi'] ?: 'n.d.');
        $date = IR_Format::date_it((int) ($report['generated_at'] ?? time()));

        // grafici: solo valori già calcolati dal motore, disegnati in SVG
        $charts = !empty($calc['nodes']) ? new IR_Charts($state, $calc) : null;

        // sezioni in ordine, con numerazione progressiva
        $numbering = self::numbering($state);
        $order = array_merge(['S0'], array_values(array_filter(array_keys($catalog), static fn($s) => in_array($s, $state['sections_selected'], true))));
        $sections = [];
        $n = 0;
        $citeBase = 0; // le citazioni hanno numerazione unica in tutto il documento
        foreach ($order as $sid) {
            $sec = $report['sections'][$sid] ?? null;
            if (!$sec || ($sec['status'] ?? '') !== 'ok') {
                continue;
            }
            $num = $sid === 'S0' ? null : ++$n;
            // le citazioni che non puntano a un documento del cliente non vengono mai esposte
            $hidden = [];
            foreach ($sec['citations'] as $ci => $c) {
                if (!in_array($c['src']['kind'] ?? '', ['file', 'interview'], true)) {
                    $hidden[$ci] = true;
                    $sec['citations'][$ci]['hidden'] = true;
                }
            }
            $tables = $sec['tables'];
            if (isset($tables['benchmark']) && ($note = IR_Context::benchmark_note($state)) && !in_array($note, $tables['benchmark']['notes'], true)) {
                $tables['benchmark']['notes'][] = $note;
            }
            $blocks = self::renumber_blocks($sec['blocks'], (int) $num, $hidden);
            if ($charts) {
                $blocks = self::place_charts($blocks, $charts->forSection($sid));
            }
            $sections[] = ['id' => $sid, 'num' => $num, 'title' => self::section_title($sid, $num), 'blocks' => $blocks, 'tables' => $tables, 'citations' => $sec['citations'], 'warnings' => $sec['warnings'], 'cite_base' => $citeBase];
            $citeBase += count($sec['citations']);
        }

        // perimetro: analisi richieste dalla finalità ma non presenti nel report
        $present = array_column($sections, 'id');
        $missing = [];
        foreach ($finDef['mandatory'] ?? [] as $sid) {
            if (!in_array($sid, $present, true)) {
                $missing[] = $catalog[$sid]['title'];
            }
        }
        $coverFin = $finTxt;
        if ($missing && $present) {
            $coverFin = 'Analisi economico-finanziaria — perimetro parziale rispetto alla finalità «' . $fin . '»';
        }

        $meta = [
            'ragione_sociale' => $profile['ragione_sociale'],
            'forma' => $profile['forma_giuridica'],
            'piva' => $profile['partita_iva'],
            'data' => $date,
            'periodo' => $periodTxt,
            'finalita' => $coverFin,
            'bozza' => (bool) $issues,
            'bozza_motivi' => $issues,
            'finalita_dichiarata' => $finTxt,
            'perimetro_parziale' => (bool) ($missing && $present),
            'sottotitolo' => !empty($finDef['checkup']) ? 'Check-up Economico-Finanziario' : 'Analisi Economico-Finanziaria e Strategica',
            'cover_kpis' => self::cover_kpis($calc),
            'cover_summary' => self::cover_summary($calc),
            'logo' => self::logo_url(),
            'studio' => (string) get_option('ir_studio', 'Integra'),
            'sito' => (string) get_option('ir_sito', ''),
            'consulente' => (string) get_option('ir_consulente', ''),
        ];

        $premessa = [
            self::p("Il presente Report di Consulenza è stato redatto nell'ambito di un'analisi economico-finanziaria e strategica della società {$profile['ragione_sociale']}, con finalità: " . rtrim($finTxt, '. ') . '.'),
        ];
        if ($missing && $present) {
            $premessa[] = self::p('Rispetto al perimetro previsto per questa finalità, il report non comprende le seguenti analisi: ' . implode('; ', $missing) . '. Il documento copre pertanto solo in parte tale perimetro e non può essere utilizzato come valutazione completa ai fini della finalità indicata.');
        }
        $checkup = !empty($finDef['checkup']);
        $dbDates = [];
        $hasDocs = false;
        $interview = trim((string) ($state['interview']['text'] ?? '')) !== '';
        foreach ($state['files'] as $f) {
            if (IR_Openapi::is_db_slot($f['slot'] ?? '')) {
                $dbDates[] = IR_Format::date_it((int) ($f['uploaded_at'] ?? 0));
            } else {
                $hasDocs = true;
            }
        }
        if ($checkup) {
            $premessa[] = self::p('Il check-up è stato condotto sui dati del Registro delle Imprese e sui bilanci depositati dall\'impresa, nella forma elaborata da una banca dati commerciale' . ($dbDates ? ' consultata il ' . implode(' e il ', array_unique($dbDates)) : '') . ($periods ? ', per ' . $periodTxt : '') . '. ' . ($hasDocs || $interview
                ? 'A questi si aggiungono i documenti e le informazioni forniti dall\'impresa, indicati nella sezione "Documentazione esaminata e perimetro dell\'analisi".'
                : 'Non sono stati esaminati documenti interni: il quadro descrive l\'impresa come appare dai dati pubblici dell\'ultimo bilancio disponibile e non la situazione dell\'esercizio in corso.'));
            $premessa[] = self::p('I valori di bilancio sono stati sottoposti, esercizio per esercizio, a controlli di quadratura (totali dell\'attivo e del passivo, risultato operativo, risultato prima delle imposte, utile) prima di essere utilizzati. Dove la banca dati riporta voci accorpate, il dettaglio non ricavabile con certezza è indicato come non valutabile.');
            $premessa[] = ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => 'Approfondimenti possibili']]];
            $premessa[] = self::p('Con la documentazione interna dell\'impresa l\'analisi può essere estesa a: andamento dei rapporti bancari (Centrale Rischi), indicatori della crisi d\'impresa previsti dal Codice della crisi, sostenibilità prospettica del debito (DSCR), gestione del circolante su scadenziari di clienti e fornitori, situazione economica dell\'esercizio in corso e adeguatezza degli assetti organizzativi.');
        }
        $scope = array_diff($present, ['S0']) ?: $state['sections_selected'];
        $has = static fn(string ...$s): bool => (bool) array_intersect($s, $scope);
        $altman = $has('S7') || ($has('S21') && isset($calc['nodes']['RATING_ZSCORE_Z1@' . ($calc['periods']['last'] ?? '')]));
        $reserve = $calc['approved_reserve'] ?? null;
        $premessa = array_merge($premessa, [
            self::p($checkup ? "Le fonti utilizzate sono riportate nella sezione \"Documentazione esaminata e perimetro dell'analisi\"." : "L'analisi è stata condotta sulla base della documentazione fornita dalla committente e delle informazioni rese disponibili durante l'attività consulenziale. L'elenco dei documenti esaminati è riportato nella sezione \"Documentazione esaminata e perimetro dell'analisi\"."),
            ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => 'Metodologia applicata']]],
            self::p("L'analisi si articola in sezioni modulari, ciascuna sviluppata solo qualora la documentazione necessaria fosse disponibile e di qualità adeguata. Le formule e i criteri di calcolo applicati seguono:"),
            self::ul(array_values(array_filter([
                'gli schemi di bilancio civilistico italiani (artt. 2424 e 2425 del Codice Civile);',
                "i principi contabili nazionali emanati dall'OIC, con particolare riferimento all'OIC 12 (composizione e schemi del bilancio)" . ($has('S6') ? " e all'OIC 10 (rendiconto finanziario)" : '') . ';',
                !$has('S12', 'S18') ? '' : "gli indicatori della crisi d'impresa previsti dal Codice della Crisi d'Impresa e dell'Insolvenza (D.Lgs. 14/2019 e successive modificazioni), con riferimento agli artt. 3 e 25-novies;",
                !$altman ? '' : "la metodologia Altman per lo Z-Score di previsione dell'insolvenza, nelle versioni per società non quotate (Z' per imprese manifatturiere, Z'' per imprese di servizi e commercio);",
                !$has('S12', 'S13', 'S14') ? '' : 'le linee guida CNDCEC per il calcolo del DSCR a 12 mesi prospettico;',
                !$has('S17', 'S20') ? '' : 'la normativa specifica per la Regione Siciliana in materia di agevolazioni (ZES Unica, IRFIS, leggi regionali vigenti);',
                'soglie di valutazione e parametri di confronto orientativi, definiti dal modello di analisi: non sono limiti di legge né statistiche ufficiali di settore, salvo dove indicato.',
            ]))),
            ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => 'Tracciabilità dei dati e dei calcoli']]],
            self::p($checkup
                ? "Ogni dato numerico è stato tratto dalle fonti indicate, con registrazione della fonte e della voce di riferimento; ogni indicatore è stato calcolato con formula esplicita, senza stime né arrotondamenti intermedi. I valori riclassificati dalla banca dati sono stati ricondotti alle voci dello schema civilistico e sottoposti a controlli di quadratura. Il dettaglio di formule, fonti e controlli è conservato nel fascicolo di lavoro dello studio."
                : "Ogni dato numerico è stato tratto dai documenti esaminati, con registrazione del documento, della pagina e del passaggio di riferimento; ogni indicatore è stato calcolato con formula esplicita, senza stime né arrotondamenti intermedi. I valori dei prospetti contabili sono quelli degli schemi ufficiali di bilancio; per gli esercizi i cui saldi sono stati riesposti nel bilancio successivo sono stati utilizzati i saldi riesposti. Gli schemi riclassificati sono stati sottoposti a controlli di quadratura con i totali di bilancio. Il dettaglio di formule, fonti e controlli è conservato nel fascicolo di lavoro dello studio."),
            // informativa al cliente: art. 13 L. 132/2025
            ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => 'Uso dell\'intelligenza artificiale']]],
            self::p('Ai sensi dell\'art. 13 della Legge 23 settembre 2025, n. 132, si informa che per la redazione del report è stato utilizzato un sistema di intelligenza artificiale generativa, con funzione strumentale e di supporto: '
                . ($hasDocs ? 'per leggere i documenti e rilevarne i dati, e per predisporre i testi di commento.' : 'per predisporre i testi di commento.')
                . ' Gli indicatori non sono calcolati dall\'intelligenza artificiale, ma con le formule indicate in questo documento. I dati utilizzati sono stati approvati dal consulente, a cui restano affidati la valutazione professionale e la responsabilità del contenuto.'),
            ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => 'Limitazioni']]],
            self::p("Per ogni indicatore o sezione che non è stato possibile sviluppare per assenza o incompletezza di documentazione è riportata la dicitura \"Dato non valutabile per assenza di documentazione specifica\" oppure \"non valutabile\". Nessun dato è stato inventato, stimato per analogia o desunto in via presuntiva."),
            ...($reserve ? [self::p('Una parte dei valori è stata utilizzata con riserva, in presenza di ' . implode(' e ', $reserve['issues']) . ': le conclusioni che ne dipendono vanno considerate provvisorie fino alla verifica sui documenti ufficiali.')] : []),
            self::p('Il presente report ha valore esclusivamente consulenziale e gestionale. Non costituisce certificazione di bilancio, revisione legale dei conti, parere legale o fiscale vincolante. Le valutazioni espresse sono frutto di analisi tecnica condotta in buona fede sulla base delle informazioni disponibili alla data di emissione.'),
        ]);

        return [
            'meta' => $meta,
            'dashboard' => $charts && $sections ? $charts->dashboard() : [],
            'premessa' => $premessa,
            'sections' => $sections,
            'documentazione' => self::documentazione($state, $sections, $missing),
            'appendice' => self::appendice_contabile($state),
            'pending' => self::pending($state),
            'outdated' => self::outdated($state),
            'checklist' => self::checklist($state, $sections),
            'fonti' => self::fonti($has, $altman),
            'disclaimer' => self::disclaimer($state),
            'appendices' => self::appendices($state, $sections),
        ];
    }

    /**
     * Tre numeri chiave per la copertina, presi dal motore di calcolo: ricavi (con variazione),
     * EBITDA margin e rating interno (o utile, se il rating non è calcolabile).
     * @return array<int, array{label:string, value:string, note:string}>
     */
    public static function cover_kpis(array $calc): array
    {
        $last = $calc['periods']['last'] ?? null;
        $years = $calc['periods']['annual'] ?? [];
        if (!$last) {
            return [];
        }
        $v = static fn(string $k, string $p) => is_numeric($calc['nodes']["$k@$p"]['value'] ?? null) ? (float) $calc['nodes']["$k@$p"]['value'] : null;
        $eur = static function (float $x): string {
            $a = abs($x);
            $s = $x < 0 ? '−' : '';
            return $a >= 1e6 ? $s . IR_Format::num($a / 1e6, 2) . ' mln €' : ($a >= 1e3 ? $s . IR_Format::num($a / 1e3, 0) . ' mila €' : $s . IR_Format::num($a, 0) . ' €');
        };
        $prev = count($years) > 1 ? (string) $years[count($years) - 2] : null;
        $out = [];
        if (($r = $v('RICAVI', $last)) !== null) {
            $note = "Esercizio {$last}";
            if ($prev && ($rp = $v('RICAVI', $prev)) !== null && $rp > 0) {
                $d = ($r - $rp) / $rp * 100;
                $note .= ' · ' . ($d >= 0 ? '+' : '−') . IR_Format::num(abs($d), 1) . "% sul {$prev}";
            }
            $out[] = ['label' => 'Ricavi', 'value' => $eur($r), 'note' => $note];
        }
        if (($m = $v('EBITDA_M', $last)) !== null) {
            $out[] = ['label' => 'EBITDA margin', 'value' => IR_Format::num($m, 1) . '%', 'note' => "Esercizio {$last}"];
        }
        $scale = IR_Params::get()['rating']['scala'] ?? [];
        // con meno di tre indicatori la lettera in copertina darebbe un'impressione di completezza che non ha
        $cov = count(array_filter($calc['nodes'], static fn($n) => str_starts_with((string) ($n['key'] ?? ''), 'RATING_') && (string) $n['period'] === (string) $last));
        if (($rt = $v('RATING', $last)) !== null && $cov >= 3 && isset($scale[(int) round($rt)])) {
            $out[] = ['label' => 'Rating interno', 'value' => (string) $scale[(int) round($rt)], 'note' => "Da AAA a D, su {$cov} indicatori. Non è un rating bancario"];
        } elseif (($u = $v('UTILE', $last)) !== null) {
            $out[] = ['label' => 'Utile netto', 'value' => $eur($u), 'note' => "Esercizio {$last}"];
        }
        return array_slice($out, 0, 3);
    }

    /**
     * Giudizio sintetico per la copertina: quanti indicatori dell'ultimo esercizio il motore giudica
     * adeguati, da tenere sotto osservazione o critici (stesse soglie della pagella del cruscotto).
     */
    public static function cover_summary(array $calc): array
    {
        $last = $calc['periods']['last'] ?? null;
        $out = ['good' => 0, 'warn' => 0, 'bad' => 0];
        foreach (['EBITDA_M', 'ROS', 'ROE', 'ROA', 'CR', 'QR', 'AUTONOMIA', 'MS_SECONDARIO', 'COPERTURA_OF', 'PFN_EBITDA', 'ZSCORE', 'DSO'] as $k) {
            $n = $calc['nodes']["$k@$last"] ?? null;
            $lv = $n['eval']['level'] ?? null;
            if ($n && is_numeric($n['value']) && isset($out[$lv])) {
                $out[$lv]++;
            }
        }
        // chi legge solo la copertina deve sapere che cosa il conteggio non comprende
        $nv = [];
        foreach (['PFN_EBITDA@' . $last => 'PFN/EBITDA', 'DSCR@prosp' => 'DSCR prospettico'] as $id => $lbl) {
            if (!is_numeric($calc['nodes'][$id]['value'] ?? null)) {
                $nv[] = $lbl;
            }
        }
        $note = $nv ? 'Sintesi parziale: non ' . (count($nv) > 1 ? 'valutabili ' : 'valutabile ') . implode(' e ', $nv) . '.' : '';
        return array_sum($out) >= 3 ? $out + ['year' => (string) $last, 'note' => $note] : [];
    }

    /** Logo Integra compreso nel plugin: versione per sfondo chiaro, senza trasparenza. */
    public const LOGO = 'assets/img/logo-integra.png';

    /** Logo impostato dallo studio (indirizzo dalla Libreria media), se valido. */
    private static function custom_logo(): string
    {
        $u = trim((string) get_option('ir_logo', ''));
        return preg_match('#^https?://#', $u) && preg_match('/\.(png|jpe?g)(\?.*)?$/i', $u) ? $u : '';
    }

    /** Logo in copertina: quello delle impostazioni oppure, se non indicato, il logo Integra. */
    public static function logo_url(): string
    {
        return self::custom_logo() ?: IR_URL . self::LOGO;
    }

    /**
     * Lo stesso logo come file locale con le sue dimensioni, per Word e PDF. Null se il logo
     * impostato non si trova sul server: in copertina compare allora il nome dello studio.
     */
    public static function logo_file(): ?array
    {
        $url = self::custom_logo();
        if ($url === '') {
            $path = IR_DIR . self::LOGO;
        } elseif (function_exists('attachment_url_to_postid') && ($aid = (int) attachment_url_to_postid($url))) {
            $path = (string) get_attached_file($aid);
        } else {
            return null;
        }
        $info = is_file($path) ? @getimagesize($path) : false;
        if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            return null;
        }
        return ['path' => $path, 'w' => (int) $info[0], 'h' => (int) $info[1], 'ext' => $info[2] === IMAGETYPE_PNG ? 'png' : 'jpg'];
    }

    /** Inserisce ogni grafico subito dopo la tabella a cui si riferisce, altrimenti in fondo al capitolo. */
    public static function place_charts(array $blocks, array $charts): array
    {
        foreach ($charts as $c) {
            $pos = null;
            foreach ($blocks as $i => $b) {
                if ($c['anchor'] && ($b['type'] ?? '') === 'table' && ($b['id'] ?? '') === $c['anchor']) {
                    $pos = $i + 1;
                    // dopo eventuali altri grafici già inseriti dopo la stessa tabella
                    while (isset($blocks[$pos]) && ($blocks[$pos]['type'] ?? '') === 'chart') {
                        $pos++;
                    }
                    break;
                }
            }
            if ($pos === null) {
                $blocks[] = $c;
            } else {
                array_splice($blocks, $pos, 0, [$c]);
            }
        }
        return $blocks;
    }

    /**
     * Capitoli richiesti ma non presenti nel documento per un problema tecnico: errore di
     * generazione oppure stesura mai eseguita (lavoro interrotto). Sono diversi dai capitoli
     * esclusi per mancanza di dati ("skipped"), che sono un esito legittimo.
     * @return array<int, array{id:string, title:string, status:string, error:string}>
     */
    public static function pending(array $state): array
    {
        $catalog = IR_Catalog::sections();
        $secs = $state['report']['sections'] ?? [];
        $out = [];
        foreach (array_merge(['S0'], array_keys($catalog)) as $sid) {
            if ($sid !== 'S0' && !in_array($sid, $state['sections_selected'], true)) {
                continue;
            }
            $st = $secs[$sid]['status'] ?? 'missing';
            if ($st === 'ok' || $st === 'skipped') {
                continue;
            }
            $out[] = [
                'id' => $sid,
                'title' => $sid === 'S0' ? 'Sommario esecutivo' : "§{$catalog[$sid]['n']} {$catalog[$sid]['title']}",
                'status' => $st === 'error' ? 'error' : 'missing',
                'error' => $st === 'error' ? (string) ($secs[$sid]['error'] ?? '') : '',
            ];
        }
        return $out;
    }

    /** Sezione destinata al cliente: documenti esaminati (descrizione formale) e perimetro dell'analisi. */
    private static function documentazione(array $state, array $sections, array $missing): array
    {
        $b = [];
        $b[] = ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => 'Documenti esaminati']]];
        $items = [];
        foreach ($state['files'] as $f) {
            if (($f['extraction']['status'] ?? '') === 'error') {
                continue;
            }
            $items[self::formal_doc_name($state, $f)] = true;
        }
        if (trim((string) ($state['interview']['text'] ?? '')) !== '') {
            $items['Intervista al management' . (!empty($state['interview']['date']) ? ' del ' . $state['interview']['date'] : '')] = true;
        }
        $b[] = $items ? self::ul(array_keys($items)) : self::p('Nessun documento.');

        $limited = [];
        foreach ($sections as $s) {
            if ($s['id'] === 'S0') {
                continue;
            }
            $nv = [];
            foreach ($s['tables'] as $t) {
                foreach ($t['rows'] as $r) {
                    foreach ($r['cells'] as $c) {
                        if ($c['v'] === 'n.v.') {
                            $nv[$r['label']] = true;
                        }
                    }
                }
            }
            if ($nv) {
                $limited[] = $s['title'] . ' — indicatori non valutabili per assenza di documentazione specifica: ' . implode(', ', array_slice(array_keys($nv), 0, 8)) . (count($nv) > 8 ? ' e altri' : '') . '.';
            }
        }
        if ($limited || $missing) {
            $b[] = ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => "Limiti del perimetro dell'analisi"]]];
            if ($missing) {
                $b[] = self::p('Analisi previste dalla finalità del report e non comprese nel presente documento: ' . implode('; ', $missing) . '.');
            }
            if ($limited) {
                $b[] = self::ul($limited);
            }
        }
        return $b;
    }

    /** Appendice contabile del report per il cliente: prospetti riclassificati e indici. */
    private static function appendice_contabile(array $state): array
    {
        if (empty($state['kpi'])) {
            return [];
        }
        $tb = new IR_Tables($state, $state['kpi']);
        $out = [];
        foreach (['sp_finanziario', 'sp_funzionale', 'ce_va', 'rendiconto', 'indici_reddituali', 'indici_liquidita', 'indici_solidita', 'indici_finanziari'] as $tid) {
            $t = $tb->build($tid);
            if ($t) {
                // le formule restano nei capitoli; qui solo le avvertenze che servono a leggere i valori
                $t['notes'] = [];
                foreach ($t['rows'] as $r) {
                    $ref = (string) (end($r['cells'])['ref'] ?? '');
                    $note = str_starts_with($ref, 'K:') ? trim((string) ($state['kpi']['nodes'][substr($ref, 2)]['note'] ?? '')) : '';
                    if ($note !== '') {
                        $t['notes'][] = $r['label'] . ': ' . $note;
                    }
                }
                $out[] = $t;
            }
        }
        return $out;
    }

    private static function checklist(array $state, array $sections): array
    {
        $docs = IR_Catalog::documents();
        $catalog = IR_Catalog::sections();
        $b = [];
        $b[] = ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => 'Documenti ricevuti e analizzati']]];
        $items = [];
        foreach ($state['files'] as $f) {
            $st = $f['extraction']['status'] ?? 'pending';
            $note = $st === 'done' ? 'estratto' : ($st === 'error' ? 'non leggibile: ' . ($f['extraction']['error'] ?? '') : 'non elaborato');
            $doc = $state['extraction']['docs'][$f['id']] ?? null;
            if ($doc && !$doc['match']) {
                $note .= ' — il contenuto non corrisponde pienamente alla categoria dichiarata';
            }
            $items[] = "{$f['slot']} — " . ($docs[$f['slot']]['name'] ?? '') . ": {$f['name']} (caricato il " . IR_Format::date_it((int) ($f['uploaded_at'] ?? 0)) . "; {$note})";
        }
        $b[] = $items ? self::ul($items) : self::p('Nessun documento caricato.');

        $done = [];
        $partial = [];
        foreach ($sections as $s) {
            if ($s['id'] === 'S0') {
                continue;
            }
            $nv = [];
            foreach ($s['tables'] as $t) {
                foreach ($t['rows'] as $r) {
                    foreach ($r['cells'] as $c) {
                        if ($c['v'] === 'n.v.') {
                            $nv[$r['label']] = true;
                        }
                    }
                }
            }
            if ($nv || $s['warnings']) {
                $lim = [];
                if ($nv) {
                    $lim[] = 'indicatori non valutabili: ' . implode(', ', array_slice(array_keys($nv), 0, 8)) . (count($nv) > 8 ? '…' : '');
                }
                if ($s['warnings']) {
                    $lim[] = count($s['warnings']) . ' avvisi di controllo sul testo';
                }
                $partial[] = $s['title'] . ' — Limitazione: ' . implode('; ', $lim);
            } else {
                $done[] = $s['title'];
            }
        }
        $b[] = ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => 'Analisi completate']]];
        $b[] = $done ? self::ul($done) : self::p('Nessuna.');
        $b[] = ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => 'Analisi parziali (limitate da documentazione incompleta)']]];
        $b[] = $partial ? self::ul($partial) : self::p('Nessuna.');

        $not = [];
        $enabled = IR_Catalog::enabled_sections(IR_Store::available_slots($state));
        foreach ($catalog as $sid => $s) {
            if (in_array($sid, $state['sections_selected'], true)) {
                $r = $state['report']['sections'][$sid] ?? null;
                if ($r && ($r['status'] ?? '') === 'skipped') {
                    $not[] = "{$s['title']} — Motivo: {$r['reason']}; sezione esclusa per non presentare un capitolo privo di contenuti valutabili";
                }
                continue;
            }
            if (!$enabled[$sid]['enabled']) {
                $miss = array_map(static fn($g) => implode(' oppure ', $g), $enabled[$sid]['missing']);
                $not[] = "{$s['title']} — Motivo: documentazione mancante (" . implode('; ', $miss) . ')';
            } else {
                $not[] = "{$s['title']} — Motivo: non selezionata per la finalità del report";
            }
        }
        $b[] = ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => 'Analisi non effettuate']]];
        $b[] = $not ? self::ul($not) : self::p('Nessuna.');

        if ($issues = self::issues($state)) {
            $b[] = ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => 'Documento in bozza']]];
            $b[] = self::p('PDF e Word per il cliente escono contrassegnati come bozza per questi motivi:');
            $b[] = self::ul($issues);
        }

        $pending = self::pending($state);
        if ($pending) {
            $b[] = ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => 'Capitoli non generati (documento incompleto)']]];
            $b[] = self::p('I capitoli seguenti erano previsti ma non sono presenti nel documento per un problema tecnico in fase di stesura. Vanno rigenerati prima della consegna del report.');
            $b[] = self::ul(array_map(static fn($p) => $p['title'] . ' — ' . ($p['status'] === 'error' ? 'Errore di generazione: ' . ($p['error'] !== '' ? $p['error'] : 'causa non registrata') : 'Stesura non eseguita (elaborazione interrotta)'), $pending));
        }

        $b[] = ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => 'Intervista al management']]];
        $b[] = trim((string) $state['interview']['text']) !== ''
            ? self::p('Effettuata' . ($state['interview']['date'] ? ' in data ' . $state['interview']['date'] : '') . '. Le note sono state utilizzate come fonte e citate nel testo ove pertinenti.')
            : self::p('Non effettuata.');

        $kpi = $state['kpi'] ?? null;
        if ($kpi) {
            $b[] = ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => 'Validazione dei dati']]];
            $ok = 0;
            $ko = 0;
            foreach ($kpi['checks'] as $c) {
                if ($c['ok'] === true) {
                    $ok++;
                } elseif ($c['ok'] === false) {
                    $ko++;
                }
            }
            $manual = 0;
            foreach ($kpi['data'] as $e) {
                if ($e['status'] === 'manual') {
                    $manual++;
                }
            }
            $b[] = self::ul([
                "Controlli di quadratura superati: {$ok}; non superati: {$ko}.",
                "Dati inseriti o corretti manualmente dal consulente (con nota motivata): {$manual}.",
                ...(!empty($kpi['approved_reserve']) ? ['Approvazione con riserva, in presenza di ' . implode(' e ', $kpi['approved_reserve']['issues']) . '. Motivazione: ' . $kpi['approved_reserve']['note']] : []),
                'Cruscotto KPI approvato da ' . ($kpi['approved_by'] ?? 'n.d.') . (isset($kpi['approved_at']) ? ' il ' . IR_Format::date_it((int) $kpi['approved_at']) : '') . '.',
                'Parametri del modello di calcolo: ' . ($kpi['params_version'] ?? IR_Params::get()['versione']) . '.',
            ]);
        }
        return $b;
    }

    /** Solo le fonti dei capitoli presenti nel documento. */
    private static function fonti(callable $has, bool $altman): array
    {
        $L = static fn($label, $url) => self::link($label, $url);
        $h = static fn(string $t) => ['type' => 'h2', 'inline' => [['t' => 'text', 'v' => $t]]];
        $ul = static fn(array $items) => self::ul(array_values(array_filter($items)));
        $metodi = array_filter([
            $altman ? 'Altman E.I. (1968), "Financial Ratios, Discriminant Analysis and the Prediction of Corporate Bankruptcy", Journal of Finance, 23(4), 589-609.' : '',
            $altman ? 'Altman E.I. (1983), "Corporate Financial Distress: A Complete Guide to Predicting, Avoiding, and Dealing with Bankruptcy", Wiley.' : '',
            $has('S12', 'S13', 'S14') ? 'CNDCEC, documenti tecnici su indicatori della crisi e DSCR.' : '',
        ]);
        return array_merge([
            $h('Normativa di riferimento'),
            $ul([
                $L('Codice Civile — artt. 2086, 2423-ter, 2424, 2425, 2435-bis, 2435-ter', 'https://www.normattiva.it/uri-res/N2Ls?urn:nir:stato:codice.civile'),
                !$has('S12', 'S13', 'S18') ? '' : $L("Codice della Crisi d'Impresa e dell'Insolvenza — D.Lgs. 14/2019", 'https://www.normattiva.it/uri-res/N2Ls?urn:nir:stato:decreto.legislativo:2019-01-12;14'),
                !$has('S19') ? '' : $L('TUIR — DPR 917/1986', 'https://www.normattiva.it/uri-res/N2Ls?urn:nir:stato:decreto.del.presidente.della.repubblica:1986-12-22;917'),
                !$has('S19') ? '' : $L('D.Lgs. 446/1997 — IRAP', 'https://www.normattiva.it/uri-res/N2Ls?urn:nir:stato:decreto.legislativo:1997-12-15;446'),
            ]),
            $h('Principi contabili'),
            $ul([$L('OIC — Organismo Italiano di Contabilità', 'https://www.fondazioneoic.eu/'), $has('S6') ? 'OIC 10 — Rendiconto finanziario' : '', "OIC 12 — Composizione e schemi del bilancio d'esercizio"]),
        ], $metodi ? [$h('Metodologie applicate'), self::ul(array_values($metodi))] : [], $has('S17', 'S20') ? [
            $h('Agevolazioni e finanza pubblica'),
            self::ul([
                $L('Agenzia delle Entrate — Credito d\'imposta ZES Unica', 'https://www.agenziaentrate.gov.it/portale/credito-d-imposta-per-investimenti-nella-zes-unica-2026'),
                $L('IRFIS-FinSicilia', 'https://www.irfis.it/'),
                $L('Portale IncentiviSicilia', 'https://incentivisicilia.it/'),
                $L('Invitalia', 'https://www.invitalia.it/'),
                $L('Carta degli aiuti a finalità regionale 2022-2027', 'https://politichecoesione.governo.it/it/strategia-2021-2027/la-carta-degli-aiuti-di-stato-a-finalita-regionale/'),
            ]),
        ] : [], [
            $h('Banche dati e fonti istituzionali'),
            $ul([
                $L('Registro Imprese / Telemaco', 'https://www.registroimprese.it/'),
                !$has('S11', 'S12') ? '' : $L("Banca d'Italia — Centrale dei Rischi", 'https://www.bancaditalia.it/servizi-cittadino/servizi/accesso-cr'),
            ]),
        ]);
    }

    private static function disclaimer(array $state): array
    {
        $docs = trim((string) ($state['interview']['text'] ?? '')) !== '' || (bool) array_filter($state['files'], static fn($f) => !IR_Openapi::is_db_slot($f['slot'] ?? ''));
        $b = [
            self::p($docs || !$state['files']
                ? 'Il presente report è stato redatto sulla base della documentazione fornita dalla committente e delle informazioni rese disponibili durante l\'attività consulenziale. Il consulente declina ogni responsabilità per eventuali inesattezze derivanti da:'
                : 'Il presente report è stato redatto sui dati di una banca dati commerciale che elabora informazioni pubbliche del Registro delle Imprese, senza esaminare documenti interni dell\'impresa. In caso di differenza prevalgono il bilancio depositato e la visura. Il consulente declina ogni responsabilità per eventuali inesattezze derivanti da:'),
            self::ul($docs || !$state['files']
                ? ['documentazione fornita non veritiera o non aggiornata;', 'omissioni informative da parte della committente;', 'eventi posteriori alla data di emissione del documento.']
                : ['dati della banca dati errati, incompleti o non aggiornati;', 'riclassificazioni eseguite dalla banca dati;', 'eventi posteriori alla data del bilancio o alla data di emissione del documento.']),
            self::p('Il report ha valore esclusivamente consulenziale e gestionale. Non sostituisce:'),
            self::ul(['la revisione legale dei conti ex D.Lgs. 39/2010 e successive modificazioni;', 'la certificazione del bilancio;', 'il parere legale qualificato di un professionista abilitato (avvocato, dottore commercialista, esperto contabile);', 'il rating creditizio formale attribuibile da banche o agenzie di rating regolamentate.']),
        ];
        if (array_intersect(['S17', 'S20'], $state['sections_selected'])) {
            $b[] = self::p('Le stime relative a crediti d\'imposta, agevolazioni regionali e altre forme di finanza agevolata contenute nel presente report sono basate sulla normativa vigente alla data di emissione del documento (riportata in copertina). Tali strumenti sono soggetti a continui aggiornamenti, modifiche normative, vincoli di dotazione finanziaria e meccanismi di riparto che possono comportare scostamenti significativi tra il beneficio teorico calcolato e quello effettivamente fruito. Per la presentazione effettiva di domande di accesso a tali agevolazioni si raccomanda di consultare un professionista abilitato e di verificare puntualmente bandi, scadenze e requisiti sui portali istituzionali competenti.');
        }
        $b[] = self::p('Le valutazioni espresse riflettono il giudizio professionale del consulente alla data di emissione e non costituiscono garanzia o promessa di risultati futuri.');
        $b[] = self::p('Documento riservato. La diffusione, riproduzione e distribuzione del presente report a soggetti terzi rispetto alla committente è subordinata ad autorizzazione scritta del consulente redattore.');
        $c = trim((string) get_option('ir_consulente', ''));
        if ($c !== '') {
            $b[] = self::p($c);
        }
        return $b;
    }

    /** Riferimenti usati nel documento (per le appendici), in ordine di comparsa. */
    public static function used_refs(array $model): array
    {
        $refs = [];
        $walkInline = static function (array $inline) use (&$refs) {
            foreach ($inline as $r) {
                if (in_array($r['t'] ?? '', ['ref', 'src'], true)) {
                    $refs[$r['ref']] = true;
                }
            }
        };
        foreach ($model['sections'] as $s) {
            foreach ($s['blocks'] as $b) {
                if (isset($b['inline'])) {
                    $walkInline($b['inline']);
                }
                foreach ($b['items'] ?? [] as $it) {
                    $walkInline($it);
                }
            }
            foreach ($s['tables'] as $t) {
                foreach ($t['rows'] as $row) {
                    foreach ($row['cells'] as $c) {
                        if (!empty($c['ref'])) {
                            $refs[$c['ref']] = true;
                        }
                    }
                }
            }
        }
        return array_keys($refs);
    }

    /** Chiusura transitiva dei riferimenti: ogni indicatore porta con sé i suoi ingressi. */
    public static function closure(array $refs, array $calc): array
    {
        $out = [];
        $queue = $refs;
        while ($queue) {
            $r = array_shift($queue);
            if (isset($out[$r])) {
                continue;
            }
            $out[$r] = true;
            if (str_starts_with($r, 'K:')) {
                foreach ($calc['nodes'][substr($r, 2)]['inputs'] ?? [] as $in) {
                    if (!empty($in['ref'])) {
                        $queue[] = $in['ref'];
                    }
                }
            }
        }
        $k = array_values(array_filter(array_keys($out), static fn($r) => str_starts_with($r, 'K:')));
        $v = array_values(array_filter(array_keys($out), static fn($r) => str_starts_with($r, 'V:')));
        $i = array_values(array_filter(array_keys($out), static fn($r) => str_starts_with($r, 'I:')));
        return array_merge($k, $v, $i);
    }

    private static function file_label(array $state, ?string $file_id): string
    {
        foreach ($state['files'] as $f) {
            if ($f['id'] === $file_id) {
                return $f['slot'] . ' — ' . (IR_Catalog::documents()[$f['slot']]['name'] ?? '') . ' — file "' . $f['name'] . '"';
            }
        }
        return 'documento non più presente';
    }

    private static function input_value(array $in, array $calc): string
    {
        if (!empty($in['param'])) {
            $v = (float) $in['value'];
            return abs($v) < 1 && $v != 0.0 ? IR_Format::num($v * 100, 4) . '%' : IR_Format::num($v, 2);
        }
        if (!empty($in['ref']) && str_starts_with($in['ref'], 'K:')) {
            $n = $calc['nodes'][substr($in['ref'], 2)] ?? null;
            return $n && $n['value'] !== null ? ($n['display'] ?? IR_Format::value($n['value'], $n['unit'])) : 'non disponibile';
        }
        if (!empty($in['ref']) && str_starts_with($in['ref'], 'V:')) {
            $e = $calc['data'][substr($in['ref'], 2)] ?? null;
            return $e && $e['value'] !== null ? IR_Format::value($e['value'], $e['unit']) : 'non disponibile';
        }
        return ($in['value'] ?? null) === null ? 'non disponibile' : IR_Format::num((float) $in['value'], 2);
    }

    /**
     * Appendici di tracciabilità, in forma indipendente dal formato di uscita: le stesse voci
     * alimentano il file Word, il visualizzatore e la stampa.
     * A = calcoli; B = dati estratti; C = citazioni documentali.
     * Ogni riga di dettaglio è ['k' => etichetta, 'v' => testo, 'style' => ''|'i'|'muted'].
     */
    public static function appendices(array $state, array $sections): array
    {
        $calc = $state['kpi'] ?? ['nodes' => [], 'data' => []];
        $refs = self::closure(self::used_refs(['sections' => $sections]), $calc);
        $A = [];
        $B = [];
        foreach ($refs as $r) {
            if (str_starts_with($r, 'K:')) {
                $n = $calc['nodes'][substr($r, 2)] ?? null;
                if (!$n) {
                    continue;
                }
                $inputs = [];
                foreach ($n['inputs'] as $in) {
                    $inputs[] = [
                        'sym' => $in['sym'],
                        'value' => self::input_value($in, $calc),
                        'ref' => !empty($in['ref']) ? $in['ref'] : null,
                        'desc' => !empty($in['param']) ? ' (parametro del modello — ' . $in['param'] . ')' : ' — ' . $in['label'],
                    ];
                }
                $lines = [];
                if ($n['value'] === null) {
                    $lines[] = ['k' => 'Non valutabile', 'v' => $n['nv_reason'] ?: implode('; ', $n['missing']), 'style' => ''];
                }
                if ($n['eval']) {
                    $lines[] = ['k' => 'Valutazione', 'v' => $n['eval']['text'] . ' — ' . $n['eval']['soglia'] . ' (fonte: ' . $n['eval']['fonte'] . ')', 'style' => ''];
                }
                if ($n['note']) {
                    $lines[] = ['k' => 'Nota', 'v' => $n['note'], 'style' => ''];
                }
                $A[] = [
                    'ref' => $r,
                    'label' => $n['label'] . ' — ' . IR_Format::period_label($n['period']),
                    'value' => $n['value'] === null ? 'non valutabile' : ($n['display'] ?? IR_Format::value($n['value'], $n['unit'])),
                    'formula' => $n['formula'],
                    'inputs' => $inputs,
                    'lines' => $lines,
                ];
            } elseif (str_starts_with($r, 'V:')) {
                $e = $calc['data'][substr($r, 2)] ?? null;
                if (!$e) {
                    continue;
                }
                $lines = [];
                $s = $e['source'];
                if (!empty($s['manual'])) {
                    $lines[] = ['k' => '', 'v' => 'Inserito manualmente da ' . $s['by'] . ' il ' . IR_Format::date_it((int) $s['at']) . '. Motivazione: ' . $s['note'], 'style' => ''];
                } elseif ($s) {
                    $pos = $s['page'] ? 'pag. ' . $s['page'] : ($s['pos'] ?: 'posizione n.d.');
                    if ($s['page'] && $s['pos']) {
                        $pos .= ', ' . $s['pos'];
                    }
                    $lines[] = ['k' => 'Fonte', 'v' => self::file_label($state, $s['file_id']) . ' — ' . $pos, 'style' => ''];
                    $lines[] = ['k' => 'Citazione', 'v' => '«' . $s['quote'] . '»', 'style' => 'i'];
                    $extra = 'Affidabilità: ' . $s['aff'];
                    if ($s['stato'] === 'assente') {
                        $extra .= ' — voce non presente nel prospetto (valore zero per omissione ex art. 2423-ter c.c.)';
                    }
                    if ($s['scale'] != 1) {
                        $extra .= ' — valore stampato ' . IR_Format::num($s['raw'], 2) . ' × ' . IR_Format::num($s['scale'], 0) . ' (scala del documento)';
                    }
                    if ($e['confirmations'] > 1) {
                        $extra .= ' — confermato da ' . $e['confirmations'] . ' fonti concordi';
                    }
                    if ($e['status'] === 'chosen') {
                        $extra .= ' — scelto dal consulente tra fonti discordanti';
                    }
                    if (!empty($e['verified'])) {
                        $extra .= ' — verificato da ' . $e['verified']['by'] . ' il ' . IR_Format::date_it((int) $e['verified']['at']);
                    }
                    if ($s['note']) {
                        $extra .= ' — ' . $s['note'];
                    }
                    $lines[] = ['k' => '', 'v' => $extra, 'style' => 'muted'];
                }
                $B[] = [
                    'ref' => $r,
                    'label' => $e['label'] . ' — ' . IR_Format::period_label($e['period']),
                    'value' => $e['value'] === null ? 'non disponibile' : IR_Format::value($e['value'], $e['unit']),
                    'lines' => $lines,
                ];
            } elseif (str_starts_with($r, 'I:')) {
                foreach ($state['extraction']['info'] ?? [] as $i) {
                    if ('I:' . $i['id'] !== $r) {
                        continue;
                    }
                    $pos = $i['page'] ? 'pag. ' . $i['page'] : ($i['pos'] ?: 'posizione n.d.');
                    $B[] = [
                        'ref' => $r,
                        'label' => IR_Catalog::info_fields()[$i['field']] ?? $i['field'],
                        'value' => $i['value'],
                        'lines' => [
                            ['k' => 'Fonte', 'v' => self::file_label($state, $i['file_id']) . ' — ' . $pos, 'style' => ''],
                            ['k' => 'Citazione', 'v' => '«' . $i['quote'] . '»', 'style' => 'i'],
                        ],
                    ];
                }
            }
        }

        $C = [];
        foreach ($sections as $s) {
            foreach ($s['citations'] as $ci => $c) {
                $src = match ($c['src']['kind'] ?? '') {
                    'file' => self::file_label($state, $c['src']['file_id']),
                    'interview' => 'Note dell\'intervista al management',
                    'norm' => 'Riferimento normativo interno (aggiornato a maggio 2026)',
                    default => $c['title'],
                };
                $pg = !empty($c['page_start']) ? ' — pag. ' . $c['page_start'] . ((!empty($c['page_end']) && $c['page_end'] != $c['page_start']) ? '-' . $c['page_end'] : '') : '';
                $C[] = ['n' => $s['cite_base'] + $ci + 1, 'source' => $src . $pg, 'text' => '«' . trim($c['cited_text']) . '»'];
            }
        }

        return [
            'refs' => $refs,
            'calc' => [
                'title' => 'Appendice A — Tracciabilità dei calcoli',
                'intro' => 'Per ogni indicatore citato nel report: formula applicata, valori utilizzati (con collegamento alla rispettiva fonte), risultato ed eventuale soglia di valutazione. I calcoli sono eseguiti senza arrotondamenti intermedi; i valori sono esposti con ' . IR_Format::rounding_note('eur') . ', percentuali e indici con 1-2 decimali.',
                'entries' => $A,
            ],
            'data' => [
                'title' => 'Appendice B — Registro dei dati estratti',
                'intro' => 'Per ogni dato utilizzato: documento di provenienza, pagina o posizione, citazione testuale, livello di affidabilità ed eventuali interventi manuali del consulente.',
                'entries' => $B,
            ],
            'cites' => [
                'title' => 'Appendice C — Citazioni documentali',
                'intro' => 'Passaggi dei documenti a supporto delle affermazioni qualitative, numerati come nel testo.',
                'entries' => $C,
            ],
        ];
    }
}
