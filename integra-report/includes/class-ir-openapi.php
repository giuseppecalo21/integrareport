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
 *  - dei dati di bilancio si usano solo due campi con un significato dichiarato (fatturato e
 *    patrimonio netto) e solo come fonte di controllo: se c'è il bilancio prevale il bilancio,
 *    se manca il dato resta "da verificare" finché il consulente non lo conferma;
 *  - le voci identificate da codici (IIC…) e gli indici già calcolati dalla banca dati non
 *    vengono usati: formule e significato non sono documentati nella risposta.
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

    /** Forma giuridica dettagliata (codici del Registro delle Imprese) → forme dell'interfaccia. */
    private const FORME = [
        'SR' => 'S.r.l.',
        'SP' => 'S.p.A.',
        'SN' => 'S.n.c.',
        'AS' => 'S.a.s.',
        'DI' => 'Ditta individuale',
    ];

    /**
     * Cariche: codice → [gruppo, descrizione italiana]. Per i codici non elencati si riporta la
     * descrizione fornita dalla banca dati, senza tradurla.
     */
    private const CARICHE = [
        'AUN' => ['amministratori', 'amministratore unico'],
        'SOU' => ['soci', 'socio unico'],
        'PP' => ['procure', 'procuratore speciale'],
        'PCS' => ['organo_controllo', 'presidente del collegio sindacale'],
        'SIE' => ['organo_controllo', 'sindaco effettivo'],
        'SIS' => ['organo_controllo', 'sindaco supplente'],
        'SDR' => ['organo_controllo', 'società di revisione'],
    ];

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
        ];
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
        $forma = self::FORME[$formCode] ?? '';
        if ($formCode !== '' || $formDesc !== '') {
            $txt = $forma !== '' ? $forma : $formDesc;
            $add("Forma giuridica: {$txt} (codice {$formCode}" . ($formDesc !== '' ? ", «{$formDesc}»" : '') . ')', 'forma_giuridica', $txt);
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
                [$grp, $ita] = self::CARICHE[$rc] ?? [self::role_group($rd), ''];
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

        // --- dati di bilancio sintetici: solo campi con significato dichiarato, come controllo
        $periods = [];
        $bsYear = is_string($eco['balanceSheetDate'] ?? null) && preg_match('/^(\d{4})/', $eco['balanceSheetDate'], $m) ? $m[1] : '';
        $turnYear = isset($eco['turnoverYear']) && preg_match('/^\d{4}$/', (string) $eco['turnoverYear']) ? (string) $eco['turnoverYear'] : $bsYear;
        if ($bsYear !== '' || $turnYear !== '') {
            $add('DATI DI BILANCIO SINTETICI' . ($bsYear !== '' ? ' (ultimo bilancio considerato dalla banca dati: esercizio chiuso il ' . $date($eco['balanceSheetDate']) . ')' : ''));
            $note = 'Dato della banca dati Openapi, non letto dal bilancio depositato: serve come controllo e va confermato con il bilancio.';
            $cand = static function (string $codeKey, string $period, float $value, string $text) use (&$cands, &$lines, $fid, $note) {
                $cands[] = [
                    'id' => 'c' . substr(md5($fid . $codeKey . $period), 0, 10), 'code' => $codeKey, 'period' => $period, 'raw' => $value, 'scale' => 1, 'value' => $value,
                    'stato' => 'rilevato', 'file_id' => $fid, 'slot' => self::SLOT, 'origine' => 'altro', 'page' => null, 'pos' => 'Riga ' . count($lines),
                    'quote' => mb_substr($text, 0, 200), 'aff' => 'media', 'note' => $note,
                ];
            };
            if ($turnYear !== '' && isset($eco['turnover']) && is_numeric($eco['turnover'])) {
                $t = "Fatturato dell'esercizio {$turnYear} (campo «turnover»): " . $eur($eco['turnover']);
                $add($t);
                $cand('CE_A1', $turnYear, (float) $eco['turnover'], $t);
                $periods[$turnYear] = true;
            }
            if ($bsYear !== '' && isset($eco['netWorth']) && is_numeric($eco['netWorth'])) {
                $t = "Patrimonio netto al 31/12 dell'esercizio {$bsYear} (campo «netWorth»): " . $eur($eco['netWorth']);
                if (($eco['balanceSheetDate'] ?? '') !== '' && !str_contains((string) $eco['balanceSheetDate'], '-12-31')) {
                    $t = "Patrimonio netto alla chiusura dell'esercizio " . $date($eco['balanceSheetDate']) . ' (campo «netWorth»): ' . $eur($eco['netWorth']);
                }
                $add($t);
                $cand('SP_PN', $bsYear, (float) $eco['netWorth'], $t);
                $periods[$bsYear] = true;
            }
            $add('La risposta contiene anche voci di bilancio identificate da codici e indici calcolati dalla banca dati con formule proprie: non sono utilizzati dal report.');
            $nowYear = (int) wp_date('Y', $at);
            if ($bsYear !== '' && (int) $bsYear < $nowYear - 2) {
                $warn[] = "L'ultimo bilancio considerato dalla banca dati è relativo all'esercizio {$bsYear}: i dati economici sono datati.";
            }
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
            $put('forma_giuridica', $forma);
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
            'profile' => $prop, 'periods' => array_keys($periods), 'updated' => $updated,
        ];
    }

    private static function role_group(string $desc): string
    {
        $d = strtolower($desc);
        return match (true) {
            str_contains($d, 'auditor') || str_contains($d, 'auditing') => 'organo_controllo',
            str_contains($d, 'representative') || str_contains($d, 'agent') || str_contains($d, 'attorney') || str_contains($d, 'proxy') => 'procure',
            str_contains($d, 'director') || str_contains($d, 'board') || str_contains($d, 'administrator') => 'amministratori',
            str_contains($d, 'owner') || str_contains($d, 'shareholder') || str_contains($d, 'partner') => 'soci',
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
