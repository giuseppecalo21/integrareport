<?php
/**
 * Banca dati delle imprese (Openapi, servizi "Company").
 *
 * Con la partita IVA si interroga la banca dati e la risposta diventa un documento del report
 * (categoria A7): un testo leggibile, a righe numerate, che resta allegato e citabile come gli
 * altri documenti. Nessuna chiamata all'AI: la lettura dei campi è deterministica.
 *
 * Cosa entra nel report e cosa no:
 *  - anagrafica, sedi, soci, cariche, dipendenti e gruppo diventano informazioni qualitative con
 *    fonte "banca dati" (riga del documento A7); i documenti ufficiali (visura, bilancio)
 *    prevalgono sempre;
 *  - le voci di bilancio dell'ultimo esercizio (codici IIC/IPL) sono collegate alle voci del
 *    plugin secondo la legenda pubblicata da Openapi e controllate con 10 quadrature; se c'è il
 *    bilancio prevale il bilancio, se manca restano "da verificare" (conferma voce per voce o,
 *    con le quadrature superate, in blocco);
 *  - gli indici già calcolati dalla banca dati non vengono usati: le formule non sono documentate.
 *  - dei dati personali delle persone fisiche (codice fiscale, data e luogo di nascita, età,
 *    genere) non si conserva nulla: bastano nome e carica.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class IR_Openapi
{
    public const SLOT = 'A7';
    public const DEFAULT_URL = 'https://company.openapi.com';
    public const ENDPOINTS = [
        'IT-full' => 'Company Full (IT-full)',
        'IT-advanced' => 'Company Advanced (IT-advanced)',
    ];

    /**
     * Forma giuridica dettagliata (codici del Registro delle Imprese, legenda Openapi) → forme
     * dell'interfaccia. Le altre forme della legenda diventano "Altro", con la descrizione.
     */
    private const FORME = [
        'SR' => 'S.r.l.', 'SU' => 'S.r.l.', 'RR' => 'S.r.l.', 'RS' => 'S.r.l.s.',
        'SP' => 'S.p.A.', 'AU' => 'S.p.A.', 'AA' => 'S.a.p.a.', 'SN' => 'S.n.c.', 'AS' => 'S.a.s.', 'DI' => 'Ditta individuale',
        'SC' => 'Società cooperativa', 'CL' => 'Società cooperativa', 'CI' => 'Società cooperativa', 'PC' => 'Società cooperativa', 'PS' => 'Società cooperativa',
        'OO' => 'Società cooperativa', 'OC' => 'Società cooperativa', 'OS' => 'Società cooperativa', 'SG' => 'Società cooperativa',
        'CO' => 'Consorzio', 'CC' => 'Consorzio', 'CS' => 'Consorzio', 'CN' => 'Consorzio', 'SL' => 'Consorzio', 'SO' => 'Consorzio',
        'AE' => 'Consorzio', 'AN' => 'Consorzio', 'CF' => 'Consorzio', 'CM' => 'Consorzio', 'CR' => 'Consorzio', 'CZ' => 'Consorzio',
    ];

    /**
     * Voci di bilancio della banca dati → codici del plugin. La chiave è il numero del codice: la
     * legenda usa lo stesso numero per i bilanci di tipo IC (IIC…) e PL (IPL…). Le righe
     * aggregate "entro/oltre" (056, 057, 116, 117) non si usano: il motore ricava le quote dalle
     * righe "oltre" delle singole voci, come per il prospetto di Stato Patrimoniale.
     */
    private const BILANCIO = [
        '001' => 'SP_A', '011' => 'SP_BI', '018' => 'SP_BII', '038' => 'SP_BIII', '045' => 'SP_CI',
        '046' => 'SP_CII_CLIENTI', '058' => 'SP_CII_TOT', '327' => 'SP_CII_5TER',
        '047' => 'SP_CII_OLTRE_1', '049' => 'SP_CII_OLTRE_2', '051' => 'SP_CII_OLTRE_3', '053' => 'SP_CII_OLTRE_4', '199' => 'SP_CII_OLTRE_5',
        '181' => 'SP_CII_OLTRE_5BIS', '183' => 'SP_CII_OLTRE_5TER', '055' => 'SP_CII_OLTRE_5QUATER',
        '066' => 'SP_CIII', '070' => 'SP_CIV', '072' => 'SP_D_ATT', '074' => 'SP_TOT_ATT',
        '084' => 'SP_PN', '075' => 'SP_PN_I', '078' => 'SP_PN_IV', '080' => 'SP_PN_V', '081' => 'SP_PN_VI', '082' => 'SP_PN_VIII', '083' => 'SP_PN_IX',
        '088' => 'SP_B_FONDI', '089' => 'SP_C_TFR', '118' => 'SP_D_TOT',
        '329' => 'SP_D1', '330' => 'SP_D2', '331' => 'SP_D3', '332' => 'SP_D4', '094' => 'SP_D4_ENTRO', '095' => 'SP_D4_OLTRE',
        '333' => 'SP_D5', '096' => 'SP_D5_ENTRO', '097' => 'SP_D5_OLTRE', '335' => 'SP_D7', '337' => 'SP_D9', '338' => 'SP_D10', '339' => 'SP_D11',
        '340' => 'SP_D11BIS', '341' => 'SP_D12', '342' => 'SP_D13',
        '091' => 'SP_D1_OLTRE', '093' => 'SP_D2_OLTRE', '185' => 'SP_D3_OLTRE', '099' => 'SP_D6_OLTRE', '101' => 'SP_D7_OLTRE', '103' => 'SP_D8_OLTRE',
        '105' => 'SP_D9_OLTRE', '107' => 'SP_D10_OLTRE', '109' => 'SP_D11_OLTRE', '221' => 'SP_D11BIS_OLTRE', '111' => 'SP_D12_OLTRE', '113' => 'SP_D13_OLTRE', '115' => 'SP_D14_OLTRE',
        '119' => 'SP_E_PASS', '121' => 'SP_TOT_PASS',
        '124' => 'CE_A1', '125' => 'CE_A2', '126' => 'CE_A3', '127' => 'CE_A4', '128' => 'CE_A5', '130' => 'CE_A_TOT',
        '131' => 'CE_B6', '132' => 'CE_B7', '133' => 'CE_B8', '139' => 'CE_B9', '144' => 'CE_B10', '145' => 'CE_B11', '146' => 'CE_B12', '147' => 'CE_B13', '148' => 'CE_B14', '149' => 'CE_B_TOT',
        '150' => 'CE_C15', '158' => 'CE_C16', '159' => 'CE_C17', '190' => 'CE_C17BIS', '161' => 'CE_C_TOT', '170' => 'CE_D_TOT',
        '177' => 'CE_EBT', '178' => 'CE_20', '179' => 'CE_21',
    ];

    /**
     * Controlli di quadratura sulle voci della banca dati: [descrizione, addendi, totale].
     * Un addendo preceduto da "-" si sottrae. Servono a capire se i dati sono coerenti prima di usarli.
     */
    private const QUADRATURE = [
        ['Totale attivo = A + B + C + D dell\'attivo', ['001', '039', '071', '072'], '074'],
        ['B) Immobilizzazioni = B.I + B.II + B.III', ['011', '018', '038'], '039'],
        ['C.II) Crediti = somma dei crediti per voce', ['321', '322', '323', '324', '325', '326', '327', '328'], '058'],
        ['Totale passivo = A + B + C + D + E del passivo', ['084', '088', '089', '118', '119'], '121'],
        ['Totale attivo = totale passivo', ['074'], '121'],
        ['D) Debiti = quota entro + quota oltre', ['116', '117'], '118'],
        ['Differenza tra valore e costi della produzione = A − B', ['130', '-149'], '224'],
        ['Risultato prima delle imposte = (A − B) + C + D + E', ['224', '161', '170', '176'], '177'],
        ['Utile dell\'esercizio = risultato prima delle imposte − imposte', ['177', '-178'], '179'],
        ['Utile del Conto economico = utile dello Stato patrimoniale', ['179'], '083'],
    ];

    private static ?array $legenda = null;

    /** Tabelle della legenda Openapi (forme giuridiche e cariche in italiano). */
    public static function legenda(): array
    {
        if (self::$legenda === null) {
            $j = json_decode((string) @file_get_contents(IR_DIR . 'references/openapi-legenda.json'), true);
            self::$legenda = is_array($j) ? $j : ['forme' => [], 'ruoli' => []];
        }
        return self::$legenda;
    }

    private const DIMENSIONI = ['MICRO' => 'micro', 'SMALL' => 'piccola', 'MEDIUM' => 'media', 'LARGE' => 'grande', 'BIG' => 'grande'];

    // ------------------------------------------------------------------ impostazioni

    public static function token(): string
    {
        if (defined('INTEGRA_REPORT_OPENAPI_KEY') && INTEGRA_REPORT_OPENAPI_KEY) {
            return (string) INTEGRA_REPORT_OPENAPI_KEY;
        }
        return trim((string) get_option('ir_openapi_key', ''));
    }

    public static function configured(): bool
    {
        return self::token() !== '';
    }

    public static function endpoint(): string
    {
        $e = (string) get_option('ir_openapi_endpoint', 'IT-full');
        return isset(self::ENDPOINTS[$e]) ? $e : 'IT-full';
    }

    public static function base_url(): string
    {
        $u = rtrim(trim((string) get_option('ir_openapi_url', self::DEFAULT_URL)), '/');
        return preg_match('#^https://[^\s/]+#', $u) ? $u : self::DEFAULT_URL;
    }

    /** Prezzo di una chiamata in euro, IVA esclusa, come indicato nelle impostazioni. */
    public static function price(): float
    {
        return max(0.0, (float) get_option('ir_openapi_price', 0.30));
    }

    // ------------------------------------------------------------------ codice dell'impresa

    /** Partita IVA (11 cifre, con controllo della cifra finale) o codice fiscale (16 caratteri). */
    public static function normalize_code(string $raw): string
    {
        $s = strtoupper((string) preg_replace('/[\s.\-\/]/', '', $raw));
        if (preg_match('/^IT\d{11}$/', $s)) {
            $s = substr($s, 2);
        }
        if (preg_match('/^\d{11}$/', $s)) {
            if (!self::valid_piva($s)) {
                throw new RuntimeException("La partita IVA {$s} non è valida (cifra di controllo errata): ricontrolla il numero.");
            }
            return $s;
        }
        if (preg_match('/^[A-Z0-9]{16}$/', $s)) {
            return $s;
        }
        throw new RuntimeException('Indica una partita IVA (11 cifre) o un codice fiscale (16 caratteri).');
    }

    public static function valid_piva(string $p): bool
    {
        if (!preg_match('/^\d{11}$/', $p)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $d = (int) $p[$i];
            if ($i % 2 === 1) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
        }
        return (10 - $sum % 10) % 10 === (int) $p[10];
    }

    // ------------------------------------------------------------------ interrogazione

    /**
     * Interroga la banca dati e, se la risposta è pronta, la salva come documento A7 del report.
     * Con $requestId controlla una richiesta rimasta in elaborazione (nessun nuovo addebito).
     *
     * @return array{status:string, code:string, cached?:bool, id?:string, proposals?:array, warnings?:array}
     */
    public static function lookup(int $reportId, string $rawCode, bool $refresh = false, string $requestId = ''): array
    {
        if (!self::configured()) {
            throw new RuntimeException('Banca dati non collegata: inserisci il token Openapi nelle impostazioni del plugin.');
        }
        $endpoint = self::endpoint();
        $state = IR_Store::load($reportId);
        $pending = $state['openapi_pending'] ?? null;

        if ($requestId !== '') {
            if (!$pending || ($pending['id'] ?? '') !== $requestId) {
                throw new RuntimeException('Richiesta non trovata: avvia una nuova ricerca.');
            }
            $code = (string) $pending['code'];
            $body = self::request('/IT-check_id/' . rawurlencode($requestId));
            $cached = false;
            $charged = false;
        } else {
            $code = self::normalize_code($rawCode);
            $cacheKey = 'ir_oa_' . md5($endpoint . '|' . $code);
            $hit = $refresh ? false : get_transient($cacheKey);
            if (is_array($hit) && !empty($hit['data'])) {
                return self::finish($reportId, $hit['data'], (int) $hit['at'], true, $endpoint, $code);
            }
            $body = self::request('/' . $endpoint . '/' . rawurlencode($code));
            $cached = false;
            $charged = true;
        }

        $data = self::unwrap($body);
        if ($charged) {
            IR_Store::mutate($reportId, static function ($s) use ($endpoint, $code) {
                $s['spent_ext'][] = ['service' => 'openapi', 'endpoint' => $endpoint, 'code' => $code, 'eur' => self::price(), 'at' => time()];
                return $s;
            });
        }

        if ($data['pending']) {
            IR_Store::mutate($reportId, static function ($s) use ($data, $code) {
                $s['openapi_pending'] = ['id' => $data['id'], 'code' => $code, 'at' => time()];
                IR_Store::log($s, "Banca dati: richiesta per {$code} in elaborazione (id {$data['id']}).");
                return $s;
            });
            return ['status' => 'pending', 'id' => $data['id'], 'code' => $code];
        }

        $clean = self::minimize($data['data']);
        $at = time();
        if (IR_Claude::cache_days() > 0) {
            set_transient('ir_oa_' . md5($endpoint . '|' . $code), ['data' => $clean, 'at' => $at], IR_Claude::cache_days() * DAY_IN_SECONDS);
        }
        return self::finish($reportId, $clean, $at, $cached, $endpoint, $code);
    }

    private static function request(string $path): array
    {
        $res = wp_remote_get(self::base_url() . $path, [
            'timeout' => 40,
            'headers' => ['Authorization' => 'Bearer ' . self::token(), 'Accept' => 'application/json'],
        ]);
        if (is_wp_error($res)) {
            throw new RuntimeException('Banca dati non raggiungibile: ' . $res->get_error_message());
        }
        $status = (int) wp_remote_retrieve_response_code($res);
        $body = json_decode((string) wp_remote_retrieve_body($res), true);
        $msg = is_array($body) ? trim((string) ($body['message'] ?? $body['error'] ?? '')) : '';
        if ($status === 401 || $status === 403) {
            throw new RuntimeException('La banca dati ha rifiutato il token (HTTP ' . $status . '): verifica nella console Openapi che il token sia valido e abilitato al servizio ' . self::endpoint() . '.' . ($msg ? ' Messaggio: ' . $msg : ''));
        }
        if ($status >= 400 || !is_array($body)) {
            throw new RuntimeException('La banca dati ha risposto con un errore (HTTP ' . $status . ')' . ($msg ? ': ' . $msg : '.'));
        }
        if (array_key_exists('success', $body) && $body['success'] === false) {
            throw new RuntimeException('La banca dati non ha restituito dati' . ($msg ? ': ' . $msg : '.'));
        }
        return $body;
    }

    /** Estrae i dati dalla risposta, riconoscendo le richieste ancora in elaborazione. */
    public static function unwrap(array $body): array
    {
        $data = $body['data'] ?? null;
        if (is_array($data) && array_is_list($data)) {
            $data = $data[0] ?? null;
        }
        if (!is_array($data)) {
            throw new RuntimeException('Risposta della banca dati senza dati sull\'impresa.');
        }
        if (isset($data['state'], $data['id']) && !isset($data['companyDetails'])) {
            if (isset($data['data']) && is_array($data['data']) && isset($data['data']['companyDetails'])) {
                return ['pending' => false, 'data' => $data['data']];
            }
            return ['pending' => true, 'id' => (string) $data['id'], 'state' => (string) $data['state']];
        }
        if (!isset($data['companyDetails'])) {
            throw new RuntimeException('Risposta della banca dati non riconosciuta (manca la sezione companyDetails).');
        }
        return ['pending' => false, 'data' => $data];
    }

    /** Toglie i dati personali che il report non usa e i recapiti commerciali. */
    public static function minimize(array $d): array
    {
        unset($d['mail'], $d['contacts'], $d['webAndSocial']);
        foreach (($d['managers'] ?? []) as $i => $m) {
            $d['managers'][$i] = array_intersect_key($m, array_flip(['name', 'surname', 'companyName', 'roles', 'isLegalRepresentative']))
                + (!empty($m['companyName']) && isset($m['taxCode']) ? ['taxCode' => $m['taxCode']] : []);
        }
        foreach (($d['shareholders'] ?? []) as $i => $sh) {
            foreach (($sh['shareholdersInformation'] ?? []) as $j => $p) {
                if (empty($p['companyName'])) {
                    $d['shareholders'][$i]['shareholdersInformation'][$j] = array_intersect_key($p, array_flip(['name', 'surname', 'sinceDate']));
                }
            }
        }
        return $d;
    }

    // ------------------------------------------------------------------ documento A7

    /** Salva il documento nel report (sostituendo quello precedente) e restituisce le proposte per l'anagrafica. */
    private static function finish(int $reportId, array $data, int $at, bool $cached, string $endpoint, string $code): array
    {
        $fid = strtolower(wp_generate_password(12, false));
        $built = self::build($data, $at, $endpoint, $code, $fid);
        $dir = IR_Store::report_dir($reportId);
        $base = $fid . '-' . wp_generate_password(16, false);
        $txt = implode("\n", $built['lines']) . "\n";
        file_put_contents($dir . '/' . $base . '.txt', $txt);
        file_put_contents($dir . '/' . $base . '.json', wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $user = wp_get_current_user();
        $userName = $user && $user->exists() ? $user->display_name : 'utente';

        $state = IR_Store::mutate($reportId, static function ($s) use ($fid, $base, $txt, $built, $at, $cached, $endpoint, $code, $reportId, $userName) {
            foreach ($s['files'] as $f) {
                if ($f['slot'] === self::SLOT) {
                    @unlink(IR_Store::file_path($reportId, $f));
                    if (!empty($f['raw'])) {
                        @unlink(IR_Store::report_dir($reportId) . '/' . basename((string) $f['raw']));
                    }
                    foreach (['candidates', 'info', 'warnings'] as $k) {
                        $s['extraction'][$k] = array_values(array_filter($s['extraction'][$k], static fn($c) => $c['file_id'] !== $f['id']));
                    }
                    unset($s['extraction']['docs'][$f['id']]);
                }
            }
            $s['files'] = array_values(array_filter($s['files'], static fn($f) => $f['slot'] !== self::SLOT));
            // le conferme in blocco valevano per la scheda precedente: con i nuovi dati vanno ridate
            foreach ($s['overrides'] as $k => $ov) {
                if (($ov['type'] ?? '') === 'confirm' && str_starts_with((string) ($ov['note'] ?? ''), 'Confermato in blocco: voce della banca dati')) {
                    unset($s['overrides'][$k]);
                }
            }
            $s['files'][] = [
                'id' => $fid, 'slot' => self::SLOT, 'name' => 'banca-dati-' . $code . '-' . wp_date('Y-m-d', $at) . '.txt',
                'stored' => $base . '.txt', 'raw' => $base . '.json', 'size' => strlen($txt), 'ext' => 'txt',
                'uploaded_at' => $at, 'uploaded_by' => $userName, 'source' => 'openapi',
                'extraction' => ['status' => 'done', 'at' => time(), 'count' => count($built['candidates']), 'info' => count($built['info']), 'model' => 'Openapi ' . $endpoint, 'cached' => false],
            ];
            $s['extraction']['candidates'] = array_merge($s['extraction']['candidates'], $built['candidates']);
            $s['extraction']['info'] = array_merge($s['extraction']['info'], $built['info']);
            $s['extraction']['warnings'] = array_merge($s['extraction']['warnings'], array_map(static fn($w) => ['file_id' => $fid, 'msg' => $w], $built['warnings']));
            $s['extraction']['docs'][$fid] = [
                'file_id' => $fid, 'tipo' => $built['title'], 'match' => true, 'periodi' => $built['periods'], 'scala' => 'unita',
                'note' => 'Documento compilato dal plugin con i dati della banca dati, senza intervento dell\'AI.',
                'model' => 'Openapi ' . $endpoint, 'usage' => null, 'cached' => false, 'saved' => null, 'at' => time(),
                'checks' => $built['checks'], 'checks_ok' => $built['checks_ok'],
            ];
            unset($s['openapi_pending']);
            $s['kpi'] = null;
            if (!empty($s['report']['generated_at'])) {
                $s['report']['stale'] = true;
            }
            IR_Store::log($s, "Banca dati: scheda di {$code} acquisita" . ($cached ? ' (risposta già in memoria, nessun costo)' : '') . ': ' . count($built['info']) . ' informazioni, ' . count($built['candidates']) . ' dati di controllo.');
            return $s;
        });

        $proposals = [];
        foreach ($built['profile'] as $field => $p) {
            $p['field'] = $field;
            $p['current'] = (string) ($state['profile'][$field] ?? '');
            $p['same'] = mb_strtolower(trim($p['current'])) === mb_strtolower(trim($p['value']));
            $proposals[] = $p;
        }
        return [
            'status' => 'done', 'code' => $code, 'cached' => $cached, 'at' => $at, 'file_id' => $fid,
            'proposals' => $proposals, 'warnings' => $built['warnings'], 'updated' => $built['updated'],
            'periods' => $built['periods'], 'values' => count($built['candidates']), 'checks' => $built['checks'],
        ];
    }

    /**
     * Conferma in blocco i dati di bilancio che arrivano solo dalla banca dati. Ammessa solo se
     * le quadrature sulle voci della banca dati sono tutte superate; ogni conferma resta tracciata
     * con nome, data e nota, e si può annullare voce per voce.
     */
    public static function confirm_all(int $reportId, string $user): int
    {
        $n = 0;
        IR_Store::mutate($reportId, static function ($s) use ($user, &$n) {
            $file = null;
            foreach ($s['files'] as $f) {
                if ($f['slot'] === self::SLOT) {
                    $file = $f;
                }
            }
            $doc = $file ? ($s['extraction']['docs'][$file['id']] ?? null) : null;
            if (!$doc || empty($doc['checks_ok'])) {
                throw new RuntimeException('Conferma in blocco non disponibile: le quadrature sui dati della banca dati non risultano tutte superate. Verifica le voci una per una o carica il bilancio.');
            }
            $note = 'Confermato in blocco: voce della banca dati Openapi (scheda A7 del ' . wp_date('d/m/Y', (int) $file['uploaded_at']) . "), quadrature della banca dati superate ({$doc['checks']['passed']} su {$doc['checks']['total']}).";
            foreach (IR_Dataset::resolve($s) as $key => $e) {
                if (!empty($e['db_only']) && $e['status'] === 'to_verify') {
                    $s['overrides'][$key] = ['type' => 'confirm', 'by' => $user, 'at' => time(), 'note' => $note];
                    $n++;
                }
            }
            $s['kpi'] = null;
            IR_Store::log($s, "Confermati in blocco {$n} dati di bilancio della banca dati.");
            return $s;
        });
        return $n;
    }

    /**
     * Costruisce il documento (righe), le informazioni, i dati di controllo, le proposte per
     * l'anagrafica e gli avvisi. Funzione pura: nessun accesso a WordPress.
     */
    public static function build(array $d, int $at, string $endpoint, string $code, string $fid): array
    {
        $lines = [];
        $info = [];
        $cands = [];
        $warn = [];
        $add = static function (string $text, ?string $field = null, ?string $value = null) use (&$lines, &$info, $fid) {
            $lines[] = $text;
            if ($field !== null && trim((string) $value) !== '') {
                $n = count($lines);
                $info[] = [
                    'id' => 'i' . substr(md5($fid . $field . $n), 0, 10), 'field' => $field, 'value' => trim((string) $value),
                    'file_id' => $fid, 'slot' => self::SLOT, 'page' => null, 'pos' => 'Riga ' . $n, 'quote' => mb_substr($text, 0, 200),
                ];
            }
        };
        $s = static fn($v): string => is_scalar($v) ? trim((string) $v) : '';
        $date = static function ($v): string {
            return is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m) ? "{$m[3]}/{$m[2]}/{$m[1]}" : '';
        };
        $eur = static fn($v): string => number_format((float) $v, 0, ',', '.') . ' euro';
        // "all'08/03/2023", "al 15/03/2023": la preposizione segue la lettura del giorno
        $al = static fn(string $dt): string => preg_match('/^(01|08|11)\//', $dt) ? "all'{$dt}" : "al {$dt}";
        $addr = static function ($a) use ($s): string {
            if (!is_array($a)) {
                return '';
            }
            $prov = $s($a['province']['code'] ?? '');
            return trim($s($a['streetName'] ?? '') . ', ' . trim($s($a['zipCode'] ?? '') . ' ' . $s($a['town'] ?? '')) . ($prov !== '' ? " ({$prov})" : ''), ' ,');
        };

        $cd = $d['companyDetails'] ?? [];
        $label = self::ENDPOINTS[$endpoint] ?? $endpoint;
        $updated = $date($cd['lastUpdateDate'] ?? '');
        $title = "Estratto da banca dati del Registro delle Imprese (Openapi, servizio {$label}), consultato il " . wp_date('d/m/Y', $at);

        $add("ESTRATTO DA BANCA DATI — Openapi, servizio {$label}");
        $add('Consultazione del ' . wp_date('d/m/Y \a\l\l\e H:i', $at) . " — codice interrogato: {$code}");
        if ($updated !== '') {
            $add("Ultimo aggiornamento dichiarato dalla banca dati: {$updated}");
        }
        $add('Avvertenza: dati di una banca dati commerciale che elabora le informazioni del Registro delle Imprese e dei bilanci depositati. Non sostituiscono la visura camerale né il bilancio: in caso di differenza prevalgono i documenti ufficiali.');
        $add('');

        // --- anagrafica
        $add('ANAGRAFICA');
        $name = $s($cd['companyName'] ?? '');
        $add("Denominazione: {$name}", 'ragione_sociale', $name);
        $formCode = $s($d['legalForm']['detailedLegalForm']['code'] ?? '');
        $formDesc = $s($d['legalForm']['detailedLegalForm']['description'] ?? '');
        $formIt = (string) (self::legenda()['forme'][$formCode] ?? '');
        $forma = self::FORME[$formCode] ?? ($formIt !== '' ? 'Altro' : '');
        if ($formCode !== '' || $formDesc !== '') {
            $txt = $formIt !== '' ? mb_strtoupper(mb_substr($formIt, 0, 1)) . mb_substr($formIt, 1) : ($formDesc !== '' ? "«{$formDesc}»" : '');
            $add("Forma giuridica: {$txt} (codice {$formCode})", 'forma_giuridica', $txt);
        }
        if (($cf = $s($cd['taxCode'] ?? '')) !== '') {
            $add("Codice fiscale: {$cf}", 'codice_fiscale', $cf);
        }
        if (($pi = $s($cd['vatCode'] ?? '')) !== '') {
            $add("Partita IVA: {$pi}", 'partita_iva', $pi);
        }
        if (($rea = $s($cd['reaCode'] ?? '')) !== '') {
            $v = 'CCIAA ' . $s($cd['cciaa'] ?? '') . ", REA n. {$rea}";
            $add("Iscrizione: {$v}", 'rea', $v);
        }
        if (($pec = $s($d['pec'] ?? '')) !== '') {
            $add("PEC: {$pec}", 'pec', $pec);
        }
        $stCode = $s($d['companyStatus']['activityStatus']['code'] ?? '');
        if ($stCode !== '') {
            $st = $stCode === 'A' ? 'attiva' : $s($d['companyStatus']['activityStatus']['description'] ?? '') . " (codice {$stCode})";
            $add("Stato dell'attività: {$st}", 'stato_attivita', $st);
            if ($stCode !== 'A') {
                $warn[] = "La banca dati indica uno stato dell'attività diverso da «attiva»: {$st}. Verifica sulla visura.";
            }
        }
        $dates = $d['companyDates'] ?? [];
        if (($costit = $date($dates['incorporationDate'] ?? '')) !== '') {
            $add("Data di costituzione: {$costit}", 'data_costituzione', $costit);
        }
        if (($iscr = $date($dates['registrationDate'] ?? '')) !== '') {
            $add("Data di iscrizione al Registro delle Imprese: {$iscr}");
        }
        if (($inizio = $date($dates['startDate'] ?? '')) !== '') {
            $add("Data di inizio attività: {$inizio}");
        }
        $sede = $addr($d['address'] ?? null);
        if ($sede !== '') {
            $add("Sede legale: {$sede}", 'sede_legale', $sede);
        }
        $ul = [];
        $ulAddr = [];
        $sicilyUl = [];
        foreach (($d['allOffices'] ?? []) as $o) {
            if (($o['companyDetails']['officeType']['code'] ?? '') === 'SSL') {
                continue;
            }
            $a = $addr($o['address'] ?? null);
            if ($a === '') {
                continue;
            }
            $tipo = $s($o['companyDetails']['officeType']['code'] ?? '') === 'UL' ? 'unità locale' : ($s($o['companyDetails']['officeType']['description'] ?? '') ?: 'sede');
            $rea2 = $s($o['companyDetails']['reaCode'] ?? '');
            $ulAddr[] = $a;
            $ul[] = "{$tipo} in {$a}" . ($rea2 !== '' ? ' (REA ' . $s($o['companyDetails']['cciaa'] ?? '') . " {$rea2})" : '');
            if (self::is_sicily($o['address'] ?? null)) {
                $sicilyUl[] = $a;
            }
        }
        if ($ul) {
            $add('Altre sedi: ' . implode('; ', $ul), 'sedi_operative', implode('; ', $ul));
        }
        $ateco = $d['atecoClassification'] ?? [];
        $atecoCode = $s($ateco['ateco']['code'] ?? '');
        $atecoTxt = '';
        if ($atecoCode !== '') {
            $atecoTxt = $atecoCode . (($ad = $s($ateco['ateco']['description'] ?? '')) !== '' ? " — {$ad}" : '');
            $sec = $s($ateco['secondaryAteco'] ?? '');
            $v = "codice ATECO prevalente {$atecoTxt}" . ($sec !== '' ? "; secondario {$sec}" : '');
            $add('Attività (ATECO): ' . $v, 'ateco', $v);
            if (isset($ateco['ateco2022']['code'])) {
                $add('Codice ATECO 2022: ' . $s($ateco['ateco2022']['code']) . (($a22 = $s($ateco['ateco2022']['description'] ?? '')) !== '' ? " — {$a22}" : ''));
            }
        }
        $eco = $d['ecofin'] ?? [];
        if (isset($eco['shareCapital']) && is_numeric($eco['shareCapital'])) {
            $v = $eur($eco['shareCapital']);
            $add("Capitale sociale: {$v}", 'capitale_sociale', $v . ' (dato della banca dati)');
        }
        $add('');

        // --- soci
        $soci = [];
        $tot = 0.0;
        foreach (($d['shareholders'] ?? []) as $sh) {
            $pct = isset($sh['percentShare']) && is_numeric($sh['percentShare']) ? (float) $sh['percentShare'] : null;
            foreach (($sh['shareholdersInformation'] ?? []) as $p) {
                $who = $s($p['companyName'] ?? '') !== '' ? $s($p['companyName']) . (($t = $s($p['taxCode'] ?? '')) !== '' ? " (C.F. {$t})" : '') : trim($s($p['name'] ?? '') . ' ' . $s($p['surname'] ?? ''));
                if ($who === '') {
                    continue;
                }
                $since = $date($p['sinceDate'] ?? '');
                $soci[] = $who . ($pct !== null ? ' — ' . str_replace('.', ',', (string) round($pct, 2)) . '%' : '') . ($since !== '' ? " dal {$since}" : '');
            }
            $tot += (float) $pct;
        }
        if ($soci) {
            $add('COMPAGINE SOCIALE' . (count($soci) >= 10 ? ' (la banca dati riporta al massimo i primi 10 soci per quota)' : ''));
            $add('Soci: ' . implode('; ', $soci), 'soci', implode('; ', $soci));
            if (abs($tot - 100) > 0.5) {
                $warn[] = 'Le quote dei soci riportate dalla banca dati sommano a ' . str_replace('.', ',', (string) round($tot, 2)) . '%: l\'elenco potrebbe essere incompleto. Verifica sulla visura.';
            }
            $add('');
        }

        // --- cariche
        $groups = [];
        foreach (($d['managers'] ?? []) as $m) {
            $who = $s($m['companyName'] ?? '') !== '' ? $s($m['companyName']) . (($t = $s($m['taxCode'] ?? '')) !== '' ? " (C.F. {$t})" : '') : trim($s($m['name'] ?? '') . ' ' . $s($m['surname'] ?? ''));
            if ($who === '') {
                continue;
            }
            foreach (($m['roles'] ?? []) as $r) {
                $rc = $s($r['role']['code'] ?? '');
                $rd = $s($r['role']['description'] ?? '');
                $ita = (string) (self::legenda()['ruoli'][$rc] ?? '');
                $grp = self::role_group($ita !== '' ? $ita : $rd);
                $since = $date($r['roleStartDate'] ?? '');
                $groups[$grp][] = $who . ' — ' . ($ita !== '' ? $ita : "carica «{$rd}»") . " (codice {$rc})" . ($since !== '' ? " dal {$since}" : '') . (!empty($m['isLegalRepresentative']) ? ', legale rappresentante' : '');
            }
        }
        if ($groups) {
            $add('CARICHE');
            $titles = ['amministratori' => 'Organo amministrativo', 'organo_controllo' => 'Organo di controllo e revisione', 'procure' => 'Procuratori', 'soci' => 'Cariche dei soci', 'altro' => 'Altre cariche'];
            foreach ($titles as $g => $t) {
                if (!empty($groups[$g])) {
                    $add("{$t}: " . implode('; ', $groups[$g]), $g === 'soci' ? 'soci' : $g, implode('; ', $groups[$g]));
                }
            }
            $add('');
        }

        // --- dipendenti, dimensione, gruppo
        $emp = $d['employees'] ?? [];
        $size = $s($eco['enterpriseSize']['code'] ?? '');
        if (isset($emp['employee']) || $size !== '') {
            $add('DIPENDENTI E DIMENSIONE');
            if (isset($emp['employee']) && is_numeric($emp['employee'])) {
                $v = (int) $emp['employee'] . ' dipendenti secondo la banca dati' . (($r = $s($emp['employeeRange']['description'] ?? '')) !== '' ? " (fascia {$r})" : '') . ($updated !== '' ? ', dato aggiornato ' . $al($updated) : '') . '; il numero non corrisponde alle unità lavorative annue (ULA) della Racc. 2003/361/CE';
                $add("Personale: {$v}", 'addetti', $v);
            }
            $stat = $d['employeesStatistic'] ?? [];
            if (is_array($stat) && $stat) {
                $names = ['permanentContract' => 'tempo indeterminato', 'fixedTermContract' => 'tempo determinato', 'fullTimeContract' => 'tempo pieno', 'partialTimeContract' => 'tempo parziale', 'whiteCollar' => 'impiegati', 'blueCollar' => 'operai'];
                $parts = [];
                foreach ($stat as $k => $v) {
                    if (is_numeric($v)) {
                        $parts[] = ($names[$k] ?? $k) . ' ' . str_replace('.', ',', (string) $v);
                    }
                }
                if ($parts) {
                    $add('Composizione dei contratti (valori restituiti dalla banca dati senza unità di misura): ' . implode(', ', $parts));
                }
            }
            if ($size !== '') {
                $sizeLabel = isset(self::DIMENSIONI[$size]) ? mb_strtolower(IR_Catalog::DIMENSIONI[self::DIMENSIONI[$size]]) : $size;
                $add("Classe dimensionale attribuita dalla banca dati: {$sizeLabel} ({$size}); è una classificazione della banca dati, che non applica le regole della Racc. 2003/361/CE sulle imprese associate e collegate");
            }
            $add('');
        }
        $grp = $d['corporateGroups'] ?? null;
        if (is_array($grp) && array_key_exists('belongsToGroup', $grp)) {
            $add('GRUPPO');
            if ($grp['belongsToGroup']) {
                $v = 'appartiene a un gruppo secondo la banca dati' . (($gn = $s($grp['groupName'] ?? '')) !== '' ? " (gruppo «{$gn}»" . (($h = $s($grp['holdingCompanyName'] ?? '')) !== '' ? ", vertice indicato: {$h}" : '') . ')' : '');
                foreach (['hasForeignParents' => 'controllanti estere', 'hasForeignSubsidiaries' => 'controllate estere'] as $k => $l) {
                    if (array_key_exists($k, $grp)) {
                        $v .= '; ' . $l . ': ' . ($grp[$k] ? 'sì' : 'no');
                    }
                }
            } else {
                $v = 'non risulta appartenente a un gruppo secondo la banca dati';
            }
            $add("Gruppo: {$v}", 'gruppo', $v);
            $add('');
        }
        $flags = [];
        if (isset($d['foreignTrade'])) {
            $flags[] = 'esportatrice: ' . (!empty($d['foreignTrade']['isExporter']) ? 'sì' : 'no') . ', importatrice: ' . (!empty($d['foreignTrade']['isImporter']) ? 'sì' : 'no');
        }
        if (isset($d['innovativeSmeAndSu'])) {
            $flags[] = 'startup innovativa: ' . (!empty($d['innovativeSmeAndSu']['isInnovativeStartUp']) ? 'sì' : 'no') . ', PMI innovativa: ' . (!empty($d['innovativeSmeAndSu']['isInnovativeSme']) ? 'sì' : 'no');
        }
        if (isset($d['artisanBusinessRegistry'])) {
            $flags[] = 'iscritta all\'albo delle imprese artigiane: ' . (!empty($d['artisanBusinessRegistry']['belongsToArtisanBusinessRegistry']) ? 'sì' : 'no');
        }
        if (isset($d['soaCertification'])) {
            $flags[] = 'attestazione SOA: ' . (!empty($d['soaCertification']['hasSoaCertification']) ? 'sì' : 'no');
        }
        if ($flags) {
            $add('ALTRE CARATTERISTICHE');
            $add(ucfirst(implode('; ', $flags)));
            $add('');
        }

        // --- bilancio dell'ultimo esercizio: voci della legenda Openapi
        $periods = [];
        $checks = ['passed' => 0, 'total' => 0, 'failed' => []];
        $bsYear = is_string($eco['balanceSheetDate'] ?? null) && preg_match('/^(\d{4})/', $eco['balanceSheetDate'], $m) ? $m[1] : '';
        $vals = [];
        $prefix = [];
        foreach ($d as $group) {
            if (!is_array($group) || !array_is_list($group)) {
                continue;
            }
            foreach ($group as $it) {
                if (is_array($it) && isset($it['code'], $it['value']) && is_numeric($it['value']) && preg_match('/^I(IC|PL)C?(\d{3})$/', (string) $it['code'], $mm)) {
                    $vals[$mm[2]] = (float) $it['value'];
                    $prefix[$mm[2]] = (string) $it['code'];
                }
            }
        }
        $note = 'Voce di bilancio della banca dati Openapi (codice della legenda), non letta dal bilancio depositato: va confermata con il bilancio o in blocco se le quadrature sono superate.';
        $cand = static function (string $codeKey, string $period, float $value, string $text) use (&$cands, &$lines, $fid, $note) {
            $cands[] = [
                'id' => 'c' . substr(md5($fid . $codeKey . $period), 0, 10), 'code' => $codeKey, 'period' => $period, 'raw' => $value, 'scale' => 1, 'value' => $value,
                'stato' => 'rilevato', 'file_id' => $fid, 'slot' => self::SLOT, 'origine' => 'altro', 'page' => null, 'pos' => 'Riga ' . count($lines),
                'quote' => mb_substr($text, 0, 200), 'aff' => 'media', 'note' => $note,
            ];
        };
        $dict = IR_Catalog::data_dictionary();
        if ($vals && $bsYear !== '') {
            $add("BILANCIO DELL'ESERCIZIO {$bsYear} (chiuso il " . $date($eco['balanceSheetDate']) . '; voci restituite dalla banca dati, tra parentesi il codice della legenda Openapi)');
            foreach (self::BILANCIO as $num => $code) {
                if (!isset($vals[$num], $dict[$code])) {
                    continue;
                }
                $t = $dict[$code]['label'] . " [{$prefix[$num]}]: " . $eur($vals[$num]);
                $add($t);
                $cand($code, $bsYear, $vals[$num], $t);
            }
            $periods[$bsYear] = true;
            // quadrature sui dati della banca dati (tolleranza di 2 euro per gli arrotondamenti)
            foreach (self::QUADRATURE as [$label, $terms, $total]) {
                $need = array_merge([$total], array_map(static fn($x) => ltrim($x, '-'), $terms));
                if (array_diff(array_diff($need, ['176', '170', '001', '072']), array_keys($vals))) {
                    continue; // mancano voci essenziali: il controllo non è eseguibile
                }
                $sum = 0.0;
                foreach ($terms as $x) {
                    $sum += str_starts_with($x, '-') ? -($vals[substr($x, 1)] ?? 0) : ($vals[$x] ?? 0);
                }
                $checks['total']++;
                if (abs($sum - $vals[$total]) <= 2) {
                    $checks['passed']++;
                } else {
                    $checks['failed'][] = $label . ': differenza di ' . $eur($sum - $vals[$total]);
                }
            }
            $add("Controlli di quadratura sulle voci della banca dati: {$checks['passed']} superati su {$checks['total']}" . ($checks['failed'] ? '. Non superati: ' . implode('; ', $checks['failed']) : ''));
            if ($checks['failed']) {
                $warn[] = 'Le voci di bilancio della banca dati non quadrano (' . implode('; ', $checks['failed']) . '): non confermarle senza il bilancio depositato.';
            }
            if (abs($vals['176'] ?? 0) > 0) {
                $warn[] = 'Il bilancio della banca dati contiene la sezione E (proventi e oneri straordinari, schema anteriore al 2016) per ' . $eur($vals['176']) . ': il plugin non ha una voce corrispondente e il controllo sul risultato prima delle imposte segnalerà la differenza.';
            }
            $add('La risposta contiene anche indici e margini calcolati dalla banca dati con formule proprie: non sono utilizzati dal report.');
        } elseif ($bsYear !== '') {
            // senza voci di bilancio: fatturato e patrimonio netto, che hanno un significato dichiarato
            $add("DATI DI BILANCIO SINTETICI (esercizio chiuso il " . $date($eco['balanceSheetDate']) . ')');
            if (isset($eco['turnover']) && is_numeric($eco['turnover'])) {
                $t = "Fatturato dell'esercizio {$bsYear} (campo «turnover»): " . $eur($eco['turnover']);
                $add($t);
                $cand('CE_A1', $bsYear, (float) $eco['turnover'], $t);
                $periods[$bsYear] = true;
            }
            if (isset($eco['netWorth']) && is_numeric($eco['netWorth'])) {
                $t = "Patrimonio netto dell'esercizio {$bsYear} (campo «netWorth»): " . $eur($eco['netWorth']);
                $add($t);
                $cand('SP_PN', $bsYear, (float) $eco['netWorth'], $t);
                $periods[$bsYear] = true;
            }
        }
        if ($bsYear !== '' && (int) $bsYear < (int) wp_date('Y', $at) - 2) {
            $warn[] = "L'ultimo bilancio considerato dalla banca dati è relativo all'esercizio {$bsYear}: i dati economici sono datati.";
        }

        // --- coerenze e attualità
        if ($updated !== '' && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $cd['lastUpdateDate'], $m)) {
            $upd = gmmktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
            if ($at - $upd > 365 * DAY_IN_SECONDS) {
                $warn[] = "La banca dati dichiara l'ultimo aggiornamento " . $al($updated) . ', oltre un anno fa: anagrafica, soci e cariche potrebbero non essere attuali.';
            }
        }
        if ($name !== '' && $forma !== '') {
            $norm = strtoupper((string) preg_replace('/[^A-Za-z]/', '', $name));
            $nameForm = preg_match('/(SPA|SOCIETAPERAZIONI)$/', $norm) ? 'S.p.A.' : (preg_match('/(SRLS|SRLSEMPLIFICATA)$/', $norm) ? 'S.r.l.s.' : (preg_match('/(SRL|RESPONSABILITALIMITATA)$/', $norm) ? 'S.r.l.' : ''));
            if ($nameForm !== '' && $nameForm !== $forma && !($nameForm === 'S.r.l.s.' && $forma === 'S.r.l.')) {
                $warn[] = "La denominazione («{$name}») non è coerente con la forma giuridica indicata dalla banca dati ({$forma}): uno dei due dati potrebbe non essere aggiornato. Verifica sulla visura.";
            }
        }
        if ($sicilyUl && !self::is_sicily($d['address'] ?? null)) {
            $warn[] = 'La sede legale è fuori dalla Sicilia, ma la banca dati indica unità locali in Sicilia (' . implode('; ', $sicilyUl) . '): valuta la provincia da indicare per i capitoli dedicati alla Sicilia.';
        }

        // --- proposte per l'anagrafica del passo 1
        $prop = [];
        $put = static function (string $f, string $v, string $note = '') use (&$prop) {
            if (trim($v) !== '') {
                $prop[$f] = ['value' => $v, 'note' => $note];
            }
        };
        $put('ragione_sociale', $name);
        $put('partita_iva', $s($cd['vatCode'] ?? ''));
        if ($forma !== '') {
            $put('forma_giuridica', $forma, $forma === 'Altro' ? 'Forma indicata dalla banca dati: ' . $formIt . '.' : '');
        }
        $put('ateco', $atecoTxt);
        $put('sede_legale', $sede);
        if ($ul) {
            $put('sede_operativa', $ulAddr[0], count($ul) > 1 ? 'La banca dati indica ' . count($ul) . ' sedi oltre a quella legale: qui la prima.' : '');
        }
        $provName = $s($d['address']['province']['description'] ?? '');
        if ($provName !== '') {
            $match = '';
            foreach (IR_Catalog::PROVINCE as $p) {
                if (mb_strtolower($p) === mb_strtolower($provName)) {
                    $match = $p;
                }
            }
            $put('provincia', $match !== '' ? $match : 'Fuori Sicilia', $match !== '' ? '' : 'Sede legale in provincia di ' . mb_convert_case($provName, MB_CASE_TITLE) . '.');
        }
        if (isset(self::DIMENSIONI[$size])) {
            $put('dimensione', self::DIMENSIONI[$size], 'Classe attribuita dalla banca dati: non tiene conto di imprese associate e collegate (Racc. 2003/361/CE).');
        }
        $settore = self::settore_da_ateco($atecoCode);
        if ($settore !== '') {
            $put('settore', $settore, "Proposto in base alla divisione ATECO {$atecoCode}: verifica che il benchmark sia rappresentativo.");
        }

        return [
            'title' => $title, 'lines' => $lines, 'info' => $info, 'candidates' => $cands, 'warnings' => $warn,
            'profile' => $prop, 'periods' => array_map('strval', array_keys($periods)), 'updated' => $updated,
            'checks' => $checks, 'checks_ok' => $checks['total'] > 0 && !$checks['failed'],
        ];
    }

    /** Gruppo di una carica dalla sua descrizione (italiana dalla legenda, altrimenti quella originale). */
    private static function role_group(string $desc): string
    {
        $d = mb_strtolower($desc);
        $any = static fn(array $w) => (bool) array_filter($w, static fn($x) => str_contains($d, $x));
        return match (true) {
            $any(['sindac', 'revision', 'revisore', 'sorveglianza', 'comitato di controllo', 'auditor', 'auditing']) => 'organo_controllo',
            $any(['procurat', 'institore', 'mandatario', 'delegato alla firma', 'autorizzata alla firma', 'representative/agent', 'attorney']) => 'procure',
            str_starts_with($d, 'socio') || $any(['accomandatario', 'accomandante', 'sole owner', 'shareholder', 'partner']) => 'soci',
            $any(['amministrat', 'consiglier', 'consiglio d', 'presidente', 'liquidator', 'legale rappresentante', 'titolare', 'director', 'board', 'chairman']) => 'amministratori',
            default => 'altro',
        };
    }

    private static function is_sicily($address): bool
    {
        if (!is_array($address)) {
            return false;
        }
        $prov = mb_strtolower(trim((string) ($address['province']['description'] ?? '')));
        foreach (IR_Catalog::PROVINCE as $p) {
            if ($p !== 'Fuori Sicilia' && mb_strtolower($p) === $prov) {
                return true;
            }
        }
        return mb_strtolower((string) ($address['region']['description'] ?? '')) === 'sicilia';
    }

    /** Macro-settore dei benchmark dalla divisione ATECO (prime due cifre). Vuoto se non c'è una corrispondenza chiara. */
    public static function settore_da_ateco(string $code): string
    {
        if (!preg_match('/^(\d{2})/', $code, $m)) {
            return '';
        }
        $div = (int) $m[1];
        return match (true) {
            $div >= 1 && $div <= 3 => 'agricoltura',
            $div >= 10 && $div <= 33 => 'manifattura',
            $div >= 41 && $div <= 43 => 'costruzioni',
            $div === 46 => 'ingrosso',
            $div === 47 => 'dettaglio',
            $div >= 49 && $div <= 53 => 'trasporti',
            $div === 55 || $div === 56 => 'turismo',
            $div === 62 || $div === 63 => 'ict',
            $div >= 69 && $div <= 74 => 'servizi_prof',
            default => '',
        };
    }
}
