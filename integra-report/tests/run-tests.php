<?php
/**
 * Test del motore di calcolo, senza WordPress e senza chiamate API.
 * Esecuzione: php tests/run-tests.php
 *
 * La fixture è un bilancio fittizio ma coerente (due esercizi che quadrano) più dati di
 * Centrale Rischi, scadenziari, INPS, budget, piano di ammortamento e piano investimenti.
 * I valori attesi sono calcolati a mano.
 */

require __DIR__ . '/bootstrap.php';

$fail = 0;
$ok = 0;
function check(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $ok;
    if ($cond) {
        $ok++;
        echo "  ✓ $label\n";
    } else {
        $fail++;
        echo "  ✗ $label" . ($detail ? " — $detail" : '') . "\n";
    }
}
function near(?float $a, float $b, float $eps = 0.005): bool
{
    return $a !== null && abs($a - $b) <= $eps;
}

function base_state(): array
{
    $state = IR_Store::default_state();
    $state['profile'] = array_merge($state['profile'], ['ragione_sociale' => 'Azienda Test S.r.l.', 'forma_giuridica' => 'S.r.l.', 'settore' => 'manifattura', 'dimensione' => 'piccola', 'finalita' => 'B']);
    $state['extraction']['candidates'] = require __DIR__ . '/fixture.php';
    $state['extraction']['info'] = [['id' => 'i1', 'field' => 'ragione_sociale', 'value' => 'AZIENDA TEST S.R.L.', 'file_id' => 'f24', 'slot' => 'A1', 'page' => 1, 'pos' => '', 'quote' => 'AZIENDA TEST S.R.L.']];
    $state['files'] = [['id' => 'f24', 'slot' => 'B1', 'name' => 'bilancio2024.pdf', 'stored' => 'x.pdf', 'ext' => 'pdf', 'size' => 1, 'uploaded_at' => time(), 'extraction' => ['status' => 'done']]];
    $state['sections_selected'] = ['S1', 'S3', 'S4', 'S5', 'S7', 'S9', 'S12', 'S13', 'S14', 'S17', 'S21'];
    return $state;
}

echo "Calcolo su bilancio coerente\n";
$state = base_state();
$res = IR_Dataset::resolve($state);
$calc = (new IR_Calculator($state, $res))->run();
$N = fn($id) => $calc['nodes'][$id]['value'] ?? null;

check('periodi annuali come stringhe', $calc['periods']['annual'] === ['2023', '2024']);
check('tutti i controlli di quadratura superati', count(array_filter($calc['checks'], fn($c) => $c['ok'] !== true)) === 0);
check('EBIT 2024 = 170.000', near($N('EBIT@2024'), 170000));
check('EBITDA 2024 = 210.000', near($N('EBITDA@2024'), 210000));
check('PFN 2024 = 200.000', near($N('PFN@2024'), 200000));
check('ROE 2024 = 40,0% (utile / PN medio)', near($N('ROE@2024'), 40.0));
check('ROI 2024 = 170.000 / 465.000', near($N('ROI@2024'), 170000 / 465000 * 100));
check('PN medio 2023 senza esercizio precedente = valore di fine esercizio, con nota', near($N('PN_MEDIO@2023'), 200000) && str_contains($calc['nodes']['PN_MEDIO@2023']['note'], 'non disponibile'));
check('DSO 2024 = 350.000 / 1.500.000 × 365', near($N('DSO@2024'), 350000 / 1500000 * 365));
check("Z'-Score 2024 ≈ 2,572 (modello manifatturiero)", near($N('ZSCORE@2024'), 2.572, 0.002) && $calc['zmodel'] === 'Z1');
check('DSCR = (230.000 − 50.000 − 20.000) / 118.000', near($N('DSCR@prosp'), 160000 / 118000));
check('Stress −30%: DSCR = (161.000 − 70.000) / 118.000', near($N('STRESS_DSCR@S2'), 91000 / 118000));
check('ZES: credito netto 214.560 € (esempio della metodologia)', near($N('ZES_NETTO@2025'), 214560));
check('CCII: segnale INPS attivo, fornitori nessun segnale', ($calc['nodes']['CCII_INPS@2025-06-30']['eval']['level'] ?? '') === 'bad' && ($calc['nodes']['CCII_FORN@2025-06-30']['eval']['level'] ?? '') === 'good');
check('Rating BBB (mediana A, −1 classe per segnale CCII)', ($calc['nodes']['RATING@2024']['display'] ?? '') === 'BBB');

echo "Errori e casi limite\n";
$s = base_state();
foreach ($s['extraction']['candidates'] as &$c) {
    if ($c['code'] === 'CE_B7' && $c['period'] === '2024') {
        $c['value'] = 310000;
    }
}
unset($c);
$c2 = (new IR_Calculator($s, IR_Dataset::resolve($s)))->run();
check('un valore letto male fa fallire la quadratura dei costi esterni', count(array_filter($c2['checks'], fn($c) => $c['ok'] === false && str_starts_with($c['id'], 'Q_CE_EST'))) === 1);

$s = base_state();
$x = $s['extraction']['candidates'][0];
$x['id'] = 'cX';
$x['value'] += 1000;
$s['extraction']['candidates'][] = $x;
$r = IR_Dataset::resolve($s);
check('fonti discordanti → conflitto', IR_Dataset::summary($r)['conflitti'] === 1);
$c3 = (new IR_Calculator($s, $r))->run();
check('un conflitto rende non valutabili gli indicatori che ne dipendono', $c3['nodes']['AI@2024']['value'] === null && str_contains($c3['nodes']['AI@2024']['missing'][0], 'conflitto'));
$s['overrides'][$x['code'] . '@' . $x['period']] = ['type' => 'choice', 'candidate' => 'cX', 'by' => 't', 'at' => time()];
check('la scelta del consulente risolve il conflitto', IR_Dataset::summary(IR_Dataset::resolve($s))['conflitti'] === 0);

$s = base_state();
$s['extraction']['candidates'] = array_values(array_filter($s['extraction']['candidates'], fn($c) => $c['code'] !== 'SP_D7'));
$c4 = (new IR_Calculator($s, IR_Dataset::resolve($s)))->run();
check('dato mancante → non valutabile con motivo, nessuna stima', $c4['nodes']['DPO@2024']['value'] === null && str_contains($c4['nodes']['DPO@2024']['missing'][0], 'non presente'));

$s = base_state();
$s['overrides']['SP_D7@2024'] = ['type' => 'manual', 'value' => 225000, 'note' => 'NI pag. 12', 'by' => 't', 'at' => time()];
$r = IR_Dataset::resolve($s);
check('correzione manuale applicata e tracciata', $r['SP_D7@2024']['value'] == 225000 && $r['SP_D7@2024']['status'] === 'manual');

$s = base_state();
foreach ($s['extraction']['candidates'] as &$c) {
    if ($c['code'] === 'SP_CIV' && $c['period'] === '2024') {
        $c['value'] += 300000; // PFN di fine esercizio negativa, PFN media ancora positiva
    }
}
unset($c);
$c5 = (new IR_Calculator($s, IR_Dataset::resolve($s)))->run();
check('cassa netta (PFN negativa): effetto leva non applicabile, con motivo', $c5['nodes']['PFN@2024']['value'] < 0 && $c5['nodes']['ROD@2024']['value'] !== null && $c5['nodes']['LEVA@2024']['value'] === null && str_contains((string) $c5['nodes']['LEVA@2024']['nv_reason'], 'cassa netta'));
check('con PFN positiva l\'effetto leva resta calcolato', $N('PFN@2024') > 0 && $N('LEVA@2024') !== null);

$en = IR_Catalog::enabled_sections(['A1', 'B1']);
check('§12 non selezionabile con il solo bilancio: nessuna verifica CCII sarebbe eseguibile', !$en['S12']['enabled'] && $en['S3']['enabled']);
check('§12 disponibile se c\'è almeno un documento che alimenta una verifica', IR_Catalog::enabled_sections(['B1', 'D3'])['S12']['enabled'] && IR_Catalog::enabled_sections(['B1', 'C1'])['S12']['enabled']);

echo "Testo, citazioni e controlli sui numeri\n";
$p = IR_Document::parse("## Titolo\nIl ROE è [[K:ROE@2024]], ricavi in crescita del 11,1% su 1.350.000 €.\n[[TABELLA:indici_reddituali]]\n- voce [[K:INESISTENTE@2024]]", $calc, $state, ['indici_reddituali', 'zscore']);
check('i segnaposto diventano riferimenti tracciati', ($p['blocks'][1]['inline'][1]['t'] ?? '') === 'ref');
check('i numeri scritti senza fonte vengono segnalati', count(array_filter($p['warnings'], fn($w) => str_contains($w, 'senza collegamento'))) === 2);
check('i riferimenti inesistenti vengono segnalati', count(array_filter($p['warnings'], fn($w) => str_contains($w, 'non valido'))) === 1);
check('le tabelle non collocate dal modello vengono aggiunte in coda', end($p['blocks'])['id'] === 'zscore');
check('controllo citazione: numero presente', IR_Extractor::citation_contains_number('1) ricavi delle vendite 1.500.000', 1500000));
check('controllo citazione: numero assente', !IR_Extractor::citation_contains_number('ricavi 1.530.000', 1350000));

$flag = fn(string $t) => count(array_filter(IR_Document::parse($t, $calc, $state, [])['warnings'], fn($w) => str_contains($w, 'senza collegamento')));
check('estremi di norme e atti non sono segnalati come numeri senza fonte', $flag('Atto del notaio, rep. n. 616.973, ai sensi della Legge 8 novembre 1991 n. 1.381 e del provvedimento n. 1.234/2019; iscrizione n. 12.345.') === 0);
check('importi, percentuali e quantità restano segnalati anche vicino a un riferimento normativo', $flag('Ai sensi dell\'art. 2086 il capitale è di L. 7.000.000, i ricavi 1.350.000 €, il margine 11,1% e le azioni sono n. 1.200.') === 4);
check('un importo in euro non è mai scambiato per un estremo normativo', $flag('rep. n. 616.973 euro') === 1);

echo "Anagrafica: una riga per campo, dalla fonte più autorevole\n";
$s = base_state();
$s['files'][] = ['id' => 'fA1', 'slot' => 'A1', 'name' => 'visura.pdf', 'stored' => 'v.pdf', 'ext' => 'pdf', 'size' => 1, 'uploaded_at' => time(), 'extraction' => ['status' => 'done']];
$mk = fn($id, $field, $value, $slot, $file) => ['id' => $id, 'field' => $field, 'value' => $value, 'file_id' => $file, 'slot' => $slot, 'page' => 1, 'pos' => '', 'quote' => $value];
$s['extraction']['info'] = [
    $mk('a2r', 'ragione_sociale', 'CONSOLIDA CONSORZIO S.C.R.L.', 'A2', 'fA2'),
    $mk('a2c', 'capitale_sociale', 'L. 7.000.000', 'A2', 'fA2'),
    $mk('b1r', 'ragione_sociale', 'CONSORZIO CONSOLIDA SOCIETA\' COOPERATIVA SOCIALE', 'B1', 'f24'),
    $mk('b1c', 'capitale_sociale', 'Euro 164.100', 'B1', 'f24'),
    $mk('a4r', 'ragione_sociale', 'Consorzio Consolida', 'A4', 'fA4'),
    $mk('a1r', 'ragione_sociale', 'CONSORZIO CONSOLIDA - SOCIETA\' COOPERATIVA SOCIALE', 'A1', 'fA1'),
    $mk('a1s', 'sede_legale', 'Lecco (LC), Via Belvedere 19', 'A1', 'fA1'),
    $mk('b1s', 'sede_legale', 'Via Belvedere 19, 23900 Lecco (LC)', 'B1', 'f24'),
    $mk('a2o', 'oggetto_sociale', 'non anagrafico', 'A2', 'fA2'),
];
$t = (new IR_Tables($s, $calc))->build('anagrafica');
$labels = array_column($t['rows'], 'label');
$byLabel = array_combine($labels, array_map(fn($r) => $r['cells'][0]['ref'], $t['rows']));
check('nessuna riga ripetuta', count($labels) === count(array_unique($labels)) && count($labels) === 3);
check('la visura prevale su bilancio, organigramma e atto costitutivo', $byLabel['Ragione sociale / denominazione'] === 'I:a1r' && $byLabel['Sede legale'] === 'I:a1s');
check('in assenza della visura vale il bilancio, non l\'atto costitutivo', $byLabel['Capitale sociale (deliberato/sottoscritto/versato)'] === 'I:b1c');

echo "Scadenze di crediti e debiti (caso imposte anticipate e comparativi)\n";
// Le quote entro/oltre lette dalla Nota Integrativa non comprendono le imposte anticipate (30.000):
// la quota entro va calcolata per differenza dal totale di Stato Patrimoniale.
$s = base_state();
foreach ($s['extraction']['candidates'] as &$c) {
    if ($c['code'] === 'SP_CII_ENTRO' && $c['period'] === '2024') {
        $c['value'] = 350000;
    }
}
unset($c);
$c5 = (new IR_Calculator($s, IR_Dataset::resolve($s)))->run();
$N5 = fn($id) => $c5['nodes'][$id]['value'] ?? null;
check('crediti entro = C.II totale − crediti oltre (include le voci non ripartite)', near($N5('CRED_ENTRO@2024'), 380000));
check('attivo riclassificato = totale attivo anche con tabella di Nota Integrativa incompleta', count(array_filter($c5['checks'], fn($c) => $c['ok'] !== true)) === 0);
check('autonomia finanziaria + indebitamento = 100%', near($N5('AUTONOMIA@2024') + $N5('INDEBITAMENTO@2024'), 100.0, 0.0001));

// Esercizio presente solo come colonna comparativa, con le righe "oltre" delle singole voci del prospetto.
$s = base_state();
$y22 = ['SP_BI'=>25000,'SP_BII'=>280000,'SP_BIII'=>10000,'SP_CI'=>140000,'SP_CII_TOT'=>360000,'SP_CII_OLTRE_5QUATER'=>15000,'SP_CII_OLTRE_1'=>0,'SP_CII_CLIENTI'=>320000,'SP_CIV'=>60000,'SP_D_ATT'=>5000,'SP_TOT_ATT'=>880000,
    'SP_PN'=>200000,'SP_B_FONDI'=>15000,'SP_C_TFR'=>55000,'SP_D_TOT'=>600000,'SP_D4_OLTRE'=>170000,'SP_D5_OLTRE'=>10000,'SP_D7_OLTRE'=>0,'SP_E_PASS'=>10000,'SP_TOT_PASS'=>880000,'SP_A'=>0,'SP_CIII'=>0];
foreach ($y22 as $k => $v) {
    $x = cand($k, 2022, $v, 'f23', 3);
    $x['origine'] = 'prospetto';
    $s['extraction']['candidates'][] = $x;
}
$c6 = (new IR_Calculator($s, IR_Dataset::resolve($s)))->run();
$q22 = array_values(array_filter($c6['checks'], fn($c) => in_array($c['id'], ['Q_ATT@2022', 'Q_PASS@2022'], true)));
check('esercizio comparativo: stato patrimoniale riclassificato calcolabile dalle righe "oltre" del prospetto', near($c6['nodes']['AC@2022']['value'], 550000) && near($c6['nodes']['PCNS@2022']['value'], 250000));
check('esercizio comparativo: quadrature di attivo e fonti superate', count($q22) === 2 && $q22[0]['ok'] === true && $q22[1]['ok'] === true);

// Quadratura fallita: il controllo indica la voce che coincide con la differenza.
$s = base_state();
foreach ($s['extraction']['candidates'] as &$c) {
    if ($c['code'] === 'SP_CII_TOT' && $c['period'] === '2024') {
        $c['value'] = 380000; // totale letto senza le imposte anticipate
    }
}
unset($c);
$s['extraction']['candidates'][] = cand('SP_CII_5TER', 2024, 20000, 'f24', 3);
$c7 = (new IR_Calculator($s, IR_Dataset::resolve($s)))->run();
$qa = array_values(array_filter($c7['checks'], fn($c) => $c['id'] === 'Q_ATT@2024'))[0];
check('quadratura fallita → indicata la possibile causa, senza modificare i valori', $qa['ok'] === false && str_contains($qa['note'], 'Imposte anticipate'));

echo "Fonti discordanti: regole contabili automatiche\n";
$s = base_state();
$s['extraction']['candidates'][] = cand('SP_D7', 2023, 235000, 'f24', 3);
$r = IR_Dataset::resolve($s);
check('saldo riesposto: prevale la colonna comparativa del bilancio più recente', $r['SP_D7@2023']['status'] === 'auto' && $r['SP_D7@2023']['value'] == 235000 && $r['SP_D7@2023']['auto']['rule'] === 'riesposto' && $r['SP_D7@2023']['auto']['discarded'][0]['value'] == 230000);
check('il dato riesposto non blocca il calcolo', IR_Dataset::summary($r)['conflitti'] === 0 && IR_Dataset::summary($r)['automatici'] === 1);
$s = base_state();
$a = cand('SP_D12', 2024, 31000, 'f24', 20);
$a['origine'] = 'nota_integrativa';
$s['extraction']['candidates'][] = $a;
foreach ($s['extraction']['candidates'] as &$c) {
    if ($c['code'] === 'SP_D12' && $c['value'] == 30000) {
        $c['origine'] = 'prospetto';
    }
}
unset($c);
$r = IR_Dataset::resolve($s);
check('a parità di bilancio il prospetto prevale sulla Nota Integrativa', $r['SP_D12@2024']['status'] === 'auto' && $r['SP_D12@2024']['value'] == 30000);
$s['overrides']['SP_D12@2024'] = ['type' => 'choice', 'candidate' => $a['id'], 'by' => 't', 'at' => time()];
check('la scelta del consulente prevale sulla regola automatica', IR_Dataset::resolve($s)['SP_D12@2024']['value'] == 31000);

echo "Schema funzionale e debiti verso imprese del gruppo\n";
$s = base_state();
$s['extraction']['candidates'][] = cand('SP_D11', 2024, 100000, 'f24', 3);
$c8 = (new IR_Calculator($s, IR_Dataset::resolve($s)))->run();
$N8 = fn($id) => $c8['nodes'][$id]['value'] ?? null;
check('schema funzionale: CCN commerciale + immobilizzazioni + raccordo = CIN = PN + PFN', near($N8('CCN_COMM@2024') + $N8('IMM_NETTE@2024') + $N8('ALTRE_NETTE@2024'), $N8('CIN@2024')) && near($N8('FONTI_FIN@2024'), $N8('CIN@2024')));
check('DPO verso terzi e DPO complessivo esposti entrambi', near($N8('DPO@2024'), 220000 / 1050000 * 365) && near($N8('DPO_TOT@2024'), 320000 / 1050000 * 365));
check('senza indicazione del consulente il ciclo di cassa usa il DPO verso terzi', near($N8('CCC@2024'), $N8('DSO@2024') + $N8('DIO@2024') - $N8('DPO@2024')));
$s['params']['infragruppo_commerciali'] = true;
$c9 = (new IR_Calculator($s, IR_Dataset::resolve($s)))->run();
check('debiti di gruppo commerciali: inclusi in CCN commerciale e ciclo di cassa', near($c9['nodes']['CCN_COMM@2024']['value'], 150000 + 350000 - 220000 - 100000) && near($c9['nodes']['CCC@2024']['value'], $N8('DSO@2024') + $N8('DIO@2024') - $N8('DPO_TOT@2024')));
$tf = (new IR_Tables($s, $c9))->build('sp_funzionale');
check('tabella dello schema funzionale con riga di raccordo e totale fonti', in_array('Altre attività / (passività) operative nette e fondi', array_column($tf['rows'], 'label'), true) && in_array('Totale fonti di finanziamento', array_column($tf['rows'], 'label'), true));
check('una PFN negativa (cassa netta) è sempre stampata con il segno meno', IR_Format::value(-4055625.0, 'eur') === '−4.055.625,00 €');

echo "Informazioni qualitative e pulizia del testo\n";
check('etichetta del campo rimossa dal valore estratto', IR_Extractor::clean_info_value('altro', 'Attività svolta: vendita di gas mediante condutture') === 'vendita di gas mediante condutture');
check('etichetta "Numero medio dipendenti 2024:" rimossa', IR_Extractor::clean_info_value('addetti', 'Numero medio dipendenti 2024: 14 (1 dirigente, 13 impiegati)') === '14 (1 dirigente, 13 impiegati)');
check('un valore con i due punti ma senza etichetta resta invariato', IR_Extractor::clean_info_value('sede_legale', 'Catania (CT): via Etnea 1') === 'Catania (CT): via Etnea 1');
$s = base_state();
$s['extraction']['candidates'][] = cand('SP_PN', 2022, 1, 'f22', 3);
$s['extraction']['info'] = [
    ['id' => 'a22', 'field' => 'addetti', 'value' => '15 dipendenti nel 2022', 'file_id' => 'f22', 'slot' => 'B1', 'page' => 9, 'pos' => '', 'quote' => 'Numero medio dipendenti 15'],
    ['id' => 'a24', 'field' => 'addetti', 'value' => '14 nel 2024, di cui 1 dirigente e 13 impiegati', 'file_id' => 'f24', 'slot' => 'B1', 'page' => 9, 'pos' => '', 'quote' => 'Numero medio 14'],
    ['id' => 'soc', 'field' => 'soci', 'value' => 'Catania Rete Gas S.p.A., socio unico al 100%', 'file_id' => 'f24', 'slot' => 'A1', 'page' => 2, 'pos' => '', 'quote' => 'socio unico'],
];
$ta = (new IR_Tables($s, $calc))->build('anagrafica');
check('tabella anagrafica: per gli addetti solo il dato più recente', count($ta['rows']) === 1 && $ta['rows'][0]['cells'][0]['ref'] === 'I:a24');
$p = IR_Document::parse("## 3.1 Compagine\n*\"La società è partecipata al 100% da un socio unico.\"*[[F:soc]] Il margine è del 12,5%.\n---\n```\nIl capitale è [[I:a24]].", $calc, $s, []);
$flat = json_encode($p['blocks'], JSON_UNESCAPED_UNICODE);
check('residui Markdown (asterischi, separatori, blocchi di codice) eliminati dal testo', !str_contains($flat, '*') && !str_contains($flat, '---') && !str_contains($flat, '`'));
check('il marcatore di fonte non è visibile ma resta tracciato', count(array_filter($p['blocks'][1]['inline'], fn($r) => $r['t'] === 'src' && $r['ref'] === 'I:soc')) === 1 && !str_contains($flat, '[[F:'));
check('un numero ripreso da un fatto documentato non è segnalato; uno senza fonte sì', count($p['warnings']) === 1 && str_contains($p['warnings'][0], '12,5'));

echo "Modello del documento ed esportazione Word\n";
$state['kpi'] = $calc;
$state['kpi']['approved_by'] = 'operatore_wp';
$state['kpi']['approved_at'] = time();
$state['profile']['finalita'] = 'C'; // richiede anche S18 e S22, non presenti
$state['sections_selected'] = ['S1', 'S3', 'S5', 'S8', 'S9', 'S20'];
$state['extraction']['docs']['f24'] = ['file_id' => 'f24', 'tipo' => "bilancio d'esercizio al 31/12/2024 (Stato Patrimoniale, Conto Economico, Rendiconto Finanziario e Nota Integrativa) - scala unità", 'match' => false, 'periodi' => ['2024'], 'scala' => 'unita', 'note' => ''];
$num = IR_Document::numbering($state);
check('numerazione progressiva: il capitolo senza indicatori calcolabili non lascia buchi', $num === ['S1' => 1, 'S3' => 2, 'S5' => 3, 'S9' => 4, 'S20' => 5]);
$tb = new IR_Tables($state, $calc);
$secs = [];
foreach (['S0', 'S1', 'S3', 'S5', 'S9', 'S20'] as $sid) {
    $tables = $sid === 'S0' ? [] : $tb->for_section($sid);
    $n = IR_Catalog::sections()[$sid]['n'] ?? 0;
    $pp = IR_Document::parse("## {$n}.1 Commento\nValore [[K:EBITDA@2024]] e dato [[V:CE_A1@2024]].⟦C:0⟧ Norma citata.⟦C:1⟧ Quota 77,7%.", $calc, $state, array_keys($tables));
    $secs[$sid] = ['status' => 'ok', 'title' => "§$n. vecchio titolo", 'blocks' => $pp['blocks'], 'warnings' => $pp['warnings'], 'tables' => $tables, 'citations' => [
        ['src' => ['kind' => 'file', 'file_id' => 'f24'], 'title' => '', 'cited_text' => 'passo del bilancio', 'page_start' => 3, 'page_end' => 3],
        ['src' => ['kind' => 'norm'], 'title' => 'Riferimento normativo interno (aggiornato a maggio 2026)', 'cited_text' => '### DISCLAIMER OBBLIGATORIO NEL REPORT Quando il report contiene stime', 'page_start' => null, 'page_end' => null],
    ]];
}
$secs['S8'] = ['status' => 'skipped', 'reason' => 'nessun indicatore calcolabile con i documenti forniti', 'at' => time()];
$state['report'] = ['sections' => $secs, 'generated_at' => time()];
$model = IR_Document::build($state);
check('titoli dei capitoli rinumerati in sequenza', array_column($model['sections'], 'title') === ['Sommario esecutivo', '1. Profilo Aziendale e Governance', '2. Riclassificazione di Bilancio (SP Finanziario + Funzionale)', '3. Analisi per Indici', '4. Posizione Finanziaria Netta e Sostenibilità del Debito', '5. Opportunità di Finanza Agevolata Regionale (Sicilia)']);
check('intestazioni dei paragrafi riallineate al nuovo numero', $model['sections'][5]['blocks'][0]['inline'][0]['v'] === '5.1 Commento');
check('finalità in copertina adeguata quando mancano analisi obbligatorie', $model['meta']['perimetro_parziale'] && str_contains($model['meta']['finalita'], 'perimetro parziale') && str_contains(json_encode($model['premessa'], JSON_UNESCAPED_UNICODE), 'Adeguatezza degli Assetti'));

$read = function (string $kind) use ($state): array {
    $path = (new IR_Docx($state, $kind))->build();
    $zip = new ZipArchive();
    $zip->open($path);
    $ok = true;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        if (str_starts_with($zip->getNameIndex($i), 'word/media/')) {
            continue; // immagini dei grafici
        }
        $dom = new DOMDocument();
        if (!@$dom->loadXML($zip->getFromIndex($i))) {
            $ok = false;
        }
    }
    $xml = $zip->getFromName('word/document.xml') . $zip->getFromName('word/header1.xml') . $zip->getFromName('docProps/core.xml');
    $zip->close();
    @unlink($path);
    return [$ok, $xml, html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $xml)), ENT_QUOTES | ENT_XML1)];
};
[$okC, $xmlC, $txtC] = $read('cliente');
[$okA, $xmlA, $txtA] = $read('audit');
check('report cliente e fascicolo di audit: XML ben formato', $okC && $okA);
$leaks = array_filter(['bilancio2024.pdf', 'operatore_wp', 'Tester', 'non corrisponde pienamente', 'Riferimento normativo interno', 'DISCLAIMER OBBLIGATORIO', 'Checklist delle operazioni', 'Appendice C', 'formule_kpi', 'skill report-consulenza', 'vecchio titolo', '§'], fn($t) => str_contains($txtC, $t));
check('report cliente: nessun nome di file, utente, avviso di lavorazione o materiale interno', !$leaks, implode(', ', $leaks));
check('report cliente: nessun collegamento interno né marcatore di citazione', !str_contains($xmlC, 'w:anchor=') && !preg_match('/\[\d+\]/', $txtC) && !str_contains($xmlC, 'w:highlight'));
check('report cliente: documenti elencati in modo formale', str_contains($txtC, "Bilancio d'esercizio al 31/12/2024 (Stato Patrimoniale, Conto Economico, Rendiconto Finanziario e Nota Integrativa)") && !str_contains($txtC, 'scala unità'));
check('report cliente: appendice contabile e numerazione senza buchi', str_contains($txtC, 'Appendice — Prospetti contabili riclassificati e indici') && str_contains($txtC, '5. Opportunità di Finanza Agevolata') && !str_contains($txtC, '20.1'));
check('fascicolo di audit: checklist, controlli, tracciabilità e solo citazioni di documenti del cliente', str_contains($txtA, 'Checklist delle operazioni') && str_contains($txtA, 'bilancio2024.pdf') && str_contains($txtA, 'Controlli di quadratura') && str_contains($txtA, 'passo del bilancio') && !str_contains($txtA, 'DISCLAIMER OBBLIGATORIO'));
preg_match_all('/w:anchor="([^"]+)"/', $xmlA, $a);
preg_match_all('/w:name="([^"]+)"/', $xmlA, $b);
check('fascicolo di audit: ogni collegamento interno ha la sua voce di tracciabilità', !array_diff(array_unique($a[1]), $b[1]) && count($a[1]) > 50);
$src = file_get_contents(IR_DIR . 'includes/class-ir-calculator.php') . file_get_contents(IR_DIR . 'includes/class-ir-tables.php');
check('DSCR: flusso operativo = approccio 2 CNDCEC, budget di tesoreria = approccio 1', str_contains($src, 'flusso operativo (approccio 2 CNDCEC)') && str_contains($src, 'budget di tesoreria (approccio 1 CNDCEC)') && !str_contains($src, 'Approccio 1 CNDCEC'));
$norm = IR_Context::norm_reference();
check('quadro normativo: niente deduzioni IRAP superate, Transizione 5.0 chiusa, iperammortamento presente', !str_contains($norm, '7.500') && !str_contains($norm, '13.500') && str_contains($norm, 'risorse ESAURITE') && str_contains($norm, 'Iperammortamento 2026-2028'));
$prem = json_encode($model['premessa'], JSON_UNESCAPED_UNICODE);
check('premessa: informativa sull\'uso dell\'intelligenza artificiale (art. 13 L. 132/2025)', str_contains($prem, '23 settembre 2025, n. 132') && str_contains($prem, 'per leggere i documenti'));
check('quadro normativo di lavoro privo di istruzioni operative e disclaimer', !str_contains(IR_Context::norm_reference(), 'DISCLAIMER') && !str_contains(IR_Context::norm_reference(), 'Quando produci') && str_contains(IR_Context::norm_reference(), 'ZES UNICA'));
$dims = IR_Context::dimension_refs($calc);
check('dati dimensionali (ricavi, attivo, patrimonio netto) disponibili per ogni capitolo', in_array('K:RICAVI@2024', $dims, true) && in_array('V:SP_TOT_ATT@2024', $dims, true) && in_array('K:PN@2024', $dims, true));

echo "PDF generato sul server\n";
if (is_file(IR_DIR . 'vendor/autoload.php')) {
    require_once IR_DIR . 'vendor/autoload.php';
    require_once IR_DIR . 'includes/class-ir-pdf.php';
    $pdfObj = new IR_Pdf($state);
    $html = $pdfObj->html();
    $pdfLeaks = array_filter(['bilancio2024.pdf', 'operatore_wp', 'Tester', 'Riferimento normativo interno', 'DISCLAIMER OBBLIGATORIO', 'Checklist delle operazioni', 'vecchio titolo'], fn($t) => str_contains($html, $t));
    check('PDF: nessun nome di file, utente o materiale interno', !$pdfLeaks, implode(', ', $pdfLeaks));
    $bin = $pdfObj->render();
    check('PDF: copertina con logo Integra, cruscotto e grafici vettoriali', str_starts_with($bin, '%PDF-') && strlen($bin) > 50000 && substr_count($html, 'data:image/svg+xml') >= 5 && str_contains($html, 'data:image/png;base64') && str_contains($html, 'Cruscotto di sintesi'));
} else {
    echo "  (saltato: esegui composer install per provare il PDF)\n";
}

echo "Contesto globale e stesura dei capitoli\n";
IR_Claude::$reply = json_encode([
    'qualifica_dimensionale' => ['esito' => 'non_pmi', 'motivazione' => 'Il capitale è interamente detenuto, tramite il socio unico, da un ente pubblico (art. 3, par. 4, Racc. 2003/361/CE).', 'strumenti_preclusi' => ['Garanzia MCC'], 'strumenti_accessibili' => ['ZES Unica'], 'verifiche_necessarie' => []],
    'controllo_pubblico' => ['presente' => 'si', 'descrizione' => 'Socio unico controllato da un Comune.'],
    'rapporti_di_gruppo' => ['rilevanti' => true, 'descrizione' => 'Debiti verso la controllante.', 'avvertenze_sugli_indici' => ['Il DPO verso terzi non comprende i debiti verso la controllante.']],
    'settore' => ['descrizione' => 'Vendita di gas.', 'dinamiche_fisiologiche' => 'Fatturazione su cicli di lettura.', 'benchmark_rappresentativo' => 'no', 'motivazione_benchmark' => 'Il commercio al dettaglio incassa a vista.'],
    'avvertenze_generali' => [],
], JSON_UNESCAPED_UNICODE);
$ctx = IR_Context::generate($state, $calc);
$state['report']['context'] = $ctx;
check('scheda di inquadramento generata con output strutturato', $ctx['status'] === 'ok' && IR_Claude::$calls[0]['schema'] !== null && str_contains(IR_Claude::$calls[0]['content'][0]['text'], 'Ricavi delle vendite'));
IR_Claude::$calls = [];
IR_Claude::$reply = "## 5.1 Profilo di ammissibilità\nTesto.";
$w = IR_Writer::write_section(1, $state, $calc, 'S20');
$sent = IR_Claude::$calls[0]['content'];
$prompt = end($sent)['text'];
check('finanza agevolata: ricavi e totale attivo arrivano al capitolo', str_contains($prompt, '[[K:RICAVI@2024]]') && str_contains($prompt, '[[V:SP_TOT_ATT@2024]]'));
check('finanza agevolata: la qualifica "non PMI" è vincolante per il capitolo', str_contains($prompt, 'NON rientra nella definizione di PMI') && str_contains($prompt, 'Garanzia MCC'));
check('il quadro normativo interno non è più un documento citabile', count(array_filter($sent, fn($b) => $b['type'] === 'document' && str_contains($b['title'] ?? '', 'normativo'))) === 0 && str_contains($prompt, 'ZES UNICA') && !str_contains($prompt, 'DISCLAIMER OBBLIGATORIO'));
check('titolo e scaletta con la numerazione definitiva', $w['title'] === '5. Opportunità di Finanza Agevolata Regionale (Sicilia)' && str_contains($prompt, '- 5.1 Profilo di ammissibilità') && !str_contains($prompt, '20.1'));
check('i fatti sono forniti come appunti da riformulare, con marcatore di fonte', str_contains($prompt, 'fatto da riformulare') || str_contains($prompt, 'identificativo [[I:i1]]'));
$mb = IR_Document::build($state);
$bench = array_values(array_filter($mb['sections'], fn($x) => $x['id'] === 'S5'))[0]['tables']['benchmark'] ?? null;
check('benchmark non rappresentativo: avvertenza sotto la tabella', $bench && str_contains(implode(' ', $bench['notes']), 'non è pienamente rappresentativo'));

echo "Costi: modello per documento, memoria delle estrazioni, stima di spesa\n";
check('documenti semplici (visura, statuto, organigramma) → modello economico', IR_Catalog::is_simple_slot('A1') && IR_Catalog::is_simple_slot('A2') && IR_Catalog::is_simple_slot('A4') && IR_Claude::model_for_slot('A2') === 'claude-sonnet-5-5');
check('documenti numerici (bilancio, Centrale Rischi, scadenziari) → modello di estrazione', !IR_Catalog::is_simple_slot('B1') && !IR_Catalog::is_simple_slot('C1') && !IR_Catalog::is_simple_slot('D5') && IR_Claude::model_for_slot('B1') === 'claude-opus-5-5');
$GLOBALS['opts']['ir_model_extract_simple'] = 'inherit';
check('"come l\'estrazione" disattiva la distinzione', IR_Claude::model_for_slot('A2') === IR_Claude::model('extract'));
unset($GLOBALS['opts']['ir_model_extract_simple']);

check('capitoli analitici (riclassificazioni, indici, DSCR) → modello economico', IR_Claude::model_for_section('S3') === 'claude-sonnet-5-5' && IR_Claude::model_for_section('S5') === 'claude-sonnet-5-5' && IR_Claude::model_for_section('S13') === 'claude-sonnet-5-5');
check('sommario, capitoli qualitativi, rating e raccomandazioni → modello di stesura', array_unique(array_map([IR_Claude::class, 'model_for_section'], ['S0', 'S1', 'S2', 'S18', 'S20', 'S21', 'S22'])) === ['claude-opus-5-5']);
$GLOBALS['opts']['ir_model_write_analytic'] = 'inherit';
check('"come la stesura" disattiva la distinzione', IR_Claude::model_for_section('S3') === IR_Claude::model('write'));
unset($GLOBALS['opts']['ir_model_write_analytic']);

$content = [['type' => 'document', 'source' => ['data' => base64_encode('PDF-A')]], ['type' => 'text', 'text' => 'istruzioni']];
$k1 = IR_Claude::cache_key('claude-opus-5-5', 'high', 'sys', $content, ['a' => 1]);
$content2 = $content;
$content2[0]['source']['data'] = base64_encode('PDF-B');
check('impronta: cambia con il file, con il modello e con le istruzioni', $k1 !== IR_Claude::cache_key('claude-opus-5-5', 'high', 'sys', $content2, ['a' => 1]) && $k1 !== IR_Claude::cache_key('claude-sonnet-5-5', 'high', 'sys', $content, ['a' => 1]) && $k1 !== IR_Claude::cache_key('claude-opus-5-5', 'high', 'sys2', $content, ['a' => 1]) && $k1 === IR_Claude::cache_key('claude-opus-5-5', 'high', 'sys', $content, ['a' => 1]));
$kt = 'test' . bin2hex(random_bytes(8));
check('memoria: risposta assente prima del salvataggio', IR_Claude::cache_get($kt) === null);
IR_Claude::cache_put($kt, ['text' => '{}', 'blocks' => [], 'usage' => ['input' => 10, 'output' => 5, 'cache_read' => 0, 'cache_write' => 0], 'model' => 'claude-opus-5-5', 'stop_reason' => 'end_turn']);
check('memoria: risposta riletta identica', (IR_Claude::cache_get($kt)['usage']['input'] ?? null) === 10);
$GLOBALS['opts']['ir_cache_days'] = 0;
check('memoria disattivabile dalle impostazioni', IR_Claude::cache_get($kt) === null);
unset($GLOBALS['opts']['ir_cache_days']);
@unlink(IR_Store::base_dir() . '/cache/' . $kt . '.json');

check('costo: 1M ingresso + 1M uscita su Opus = 24 $', near(IR_Claude::cost(['input' => 1000000, 'output' => 1000000], 'claude-opus-5-5'), 24.0));
check('costo: lettura e scrittura in cache su Sonnet', near(IR_Claude::cost(['cache_read' => 1000000, 'cache_write' => 1000000], 'claude-sonnet-5-5'), 0.10 + 2.5));
check('costo: modello senza prezzo noto → non stimato', IR_Claude::cost(['input' => 1], 'modello-ignoto') === null);
$sp = base_state();
IR_Claude::log_spend($sp, 'extract', 'claude-opus-5-5', ['input' => 500000, 'output' => 50000]);
IR_Claude::log_spend($sp, 'extract', 'claude-opus-5-5', ['input' => 500000, 'output' => 50000]);
IR_Claude::log_spend($sp, 'write', 'claude-sonnet-5-5', ['input' => 100000, 'output' => 100000]);
IR_Claude::log_spend($sp, 'extract', 'claude-opus-5-5', ['input' => 250000, 'output' => 0], true);
IR_Claude::log_spend($sp, 'write', 'modello-ignoto', ['input' => 1, 'output' => 1]);
$rc = IR_Claude::report_cost($sp);
check('registro di spesa: somma cumulativa per fase, rielaborazioni comprese', near($rc['extract'], 6.0) && near($rc['write'], 1.2) && near($rc['usd'], 7.2) && $rc['calls'] === 4);
check('registro di spesa: risparmio della memoria e modelli senza prezzo tenuti distinti', near($rc['saved_usd'], 1.0) && $rc['saved_calls'] === 1 && $rc['unknown'] === ['modello-ignoto']);

echo "Documento: checklist, appendici, capitoli non generati\n";
$model = IR_Document::build($state);
$ap = $model['appendices'];
$nCites = array_sum(array_map(fn($x) => count($x['citations']), $model['sections']));
check('il modello condiviso contiene le tre appendici', count($ap['calc']['entries']) > 10 && count($ap['data']['entries']) > 10 && count($ap['cites']['entries']) === $nCites);
check('le citazioni hanno numerazione unica e progressiva', array_column($ap['cites']['entries'], 'n') === range(1, $nCites) && $model['sections'][2]['cite_base'] === count($model['sections'][0]['citations']) + count($model['sections'][1]['citations']));
check('ogni riferimento del testo ha la sua voce in appendice', !array_diff(IR_Document::used_refs($model), array_merge(array_column($ap['calc']['entries'], 'ref'), array_column($ap['data']['entries'], 'ref'))));
check('report completo: nessun capitolo in sospeso', $model['pending'] === []);

$bad = $state;
$bad['report']['sections']['S3'] = ['status' => 'error', 'error' => 'Servizio sovraccarico (529)', 'at' => time()];
unset($bad['report']['sections']['S5'], $bad['report']['sections']['S0']);
$bad['report']['sections']['S8'] = ['status' => 'skipped', 'reason' => 'nessun indicatore calcolabile', 'at' => time()];
$mb = IR_Document::build($bad);
$txt = json_encode($mb['checklist'], JSON_UNESCAPED_UNICODE);
check('capitolo in errore: escluso dal testo ma riportato nella checklist con il motivo', !in_array('S3', array_column($mb['sections'], 'id'), true) && str_contains($txt, 'Errore di generazione: Servizio sovraccarico (529)'));
check('capitolo mai scritto (lavoro interrotto) e sommario mancante: riportati nella checklist', str_contains($txt, '§5 Analisi per Indici — Stesura non eseguita') && str_contains($txt, 'Sommario esecutivo — Stesura non eseguita'));
check('i capitoli da completare sono esattamente quelli in errore o mancanti', array_column($mb['pending'], 'id') === ['S0', 'S3', 'S5']);
check('un capitolo escluso per mancanza di dati non è un errore', !in_array('S8', array_column($mb['pending'], 'id'), true) && str_contains($txt, 'sezione esclusa per non presentare'));
file_put_contents(sys_get_temp_dir() . '/ir-test-model.json', json_encode(['ok' => $model, 'bad' => $mb], JSON_UNESCAPED_UNICODE));


echo "Banca dati imprese (Openapi)\n";
check('partita IVA: prefisso IT e spazi tolti, cifra di controllo verificata', IR_Openapi::normalize_code(' IT 123 456 789 03 ') === '12345678903' && IR_Openapi::valid_piva('12485671007') && !IR_Openapi::valid_piva('12345678901'));
$thrown = false;
try { IR_Openapi::normalize_code('12345678901'); } catch (RuntimeException $e) { $thrown = str_contains($e->getMessage(), 'cifra di controllo'); }
check('partita IVA con cifra di controllo errata: rifiutata prima della chiamata a pagamento', $thrown);
check('codice fiscale di 16 caratteri accettato', IR_Openapi::normalize_code('rssmra80a01h501u') === 'RSSMRA80A01H501U');
$pend = IR_Openapi::unwrap(['data' => ['state' => 'PENDING', 'id' => '66a8ed9b'], 'success' => true]);
check('richiesta asincrona in elaborazione riconosciuta', $pend['pending'] === true && $pend['id'] === '66a8ed9b');
$body = json_decode(file_get_contents(__DIR__ . '/openapi-full.json'), true);
$oa = IR_Openapi::minimize(IR_Openapi::unwrap($body)['data']);
$json = json_encode($oa);
check('dati personali tolti: codici fiscali e date di nascita delle persone, recapiti', !str_contains($json, 'RSSMRA80A01H501U') && !str_contains($json, '1980-01-01') && !isset($oa['contacts'], $oa['mail'], $oa['webAndSocial']));
check('codice fiscale delle società (soci, cariche) conservato', str_contains($json, '01234567897'));
$at = mktime(10, 0, 0, 12, 21, 2026);
$b = IR_Openapi::build($oa, $at, 'IT-full', '12345678903', 'fa7');
$txt = implode("\n", $b['lines']);
$byField = [];
foreach ($b['info'] as $i) { $byField[$i['field']] = $i; }
check('informazioni anagrafiche con fonte (riga del documento A7)', $byField['ragione_sociale']['value'] === 'ESEMPIO SPA' && $byField['ragione_sociale']['slot'] === 'A7' && preg_match('/^Riga \d+$/', $byField['ragione_sociale']['pos']) && str_contains($byField['ragione_sociale']['quote'], 'ESEMPIO SPA'));
check('la citazione corrisponde alla riga indicata', $b['lines'][(int) substr($byField['partita_iva']['pos'], 5) - 1] === $byField['partita_iva']['quote']);
check('soci, cariche, procure, dipendenti, gruppo e sedi diventano informazioni', isset($byField['soci'], $byField['amministratori'], $byField['procure'], $byField['addetti'], $byField['gruppo'], $byField['sedi_operative']));
check('cariche: codice noto tradotto, codice ignoto con la descrizione originale', str_contains($byField['amministratori']['value'], 'MARIO ROSSI — amministratore unico (codice AUN)') && str_contains($byField['amministratori']['value'], 'carica «Chairman of the board» (codice XYZ)'));
check('dipendenti: precisato che non sono ULA', str_contains($byField['addetti']['value'], '15 dipendenti') && str_contains($byField['addetti']['value'], 'ULA'));
check('il documento non contiene dati personali né recapiti', !str_contains($txt, 'RSSMRA') && !str_contains($txt, '1980') && !str_contains($txt, 'example.com'));
check('voci di bilancio con il codice della legenda; indici della banca dati non usati', str_contains($txt, "A.1) Ricavi delle vendite e delle prestazioni [IIC124]: 4.432.761 euro") && !str_contains($txt, '83,3') && str_contains($txt, 'non sono utilizzati dal report'));
$cc = [];
foreach ($b['candidates'] as $c) { $cc[$c['code'] . '@' . $c['period']] = $c; }
check('bilancio della banca dati: voci di SP e CE dell\'esercizio 2021, con fonte A7', count($cc) === 85 && $cc['CE_A1@2021']['value'] == 4432761 && $cc['SP_PN@2021']['value'] == 563473 && $cc['CE_C17BIS@2021']['value'] == -3950 && $cc['SP_D5_OLTRE@2021']['value'] == 38777 && $cc['SP_PN@2021']['slot'] === 'A7');
check('righe aggregate entro/oltre della banca dati non usate (il motore usa le righe delle singole voci)', !isset($cc['SP_CII_OLTRE@2021'], $cc['SP_D_OLTRE@2021'], $cc['SP_D_ENTRO@2021']) && isset($cc['SP_CII_OLTRE_5BIS@2021'], $cc['SP_D12_OLTRE@2021']));
check('quadrature sulle voci della banca dati: 10 su 10', $b['checks_ok'] && $b['checks']['passed'] === 10 && $b['checks']['total'] === 10);
$sq = IR_Store::default_state();
$sq['profile']['settore'] = 'ict';
$sq['extraction']['candidates'] = $b['candidates'];
foreach (array_keys(IR_Dataset::resolve($sq)) as $k) { $sq['overrides'][$k] = ['type' => 'confirm', 'by' => 'T', 'at' => 1]; }
$cq = (new IR_Calculator($sq, IR_Dataset::resolve($sq)))->run();
check('motore del plugin sui soli dati della banca dati: tutte le quadrature superate', count($cq['checks']) >= 8 && !array_filter($cq['checks'], fn($c) => $c['ok'] !== true));
check('EBITDA calcolato dal plugin = EBITDA dichiarato dalla banca dati (714.856)', near($cq['nodes']['EBITDA@2021']['value'] ?? null, 714856));
$bad = $oa;
foreach ($bad['liabilitiesAggregateValues'] as &$x) { if ($x['code'] === 'IIC089') { $x['value'] += 1000; } }
unset($x);
$bb = IR_Openapi::build($bad, $at, 'IT-full', '12345678903', 'fbad');
check('voce alterata: quadrature non superate, avviso e niente conferma in blocco', !$bb['checks_ok'] && str_contains(implode(' ', $bb['warnings']), 'non quadrano'));
$few = array_diff_key($oa, array_flip(['productionCosts', 'revenuesFinancialCharges', 'annualResult', 'incomeStatementAggregateValues', 'productionValue', 'assetsAggregateValues', 'intangibleFixedAssets', 'tangibleFixedAssets', 'cashEquivalents', 'credits', 'financialFixedAssets', 'financialAssets', 'inventory', 'debts', 'liabilitiesAggregateValues', 'netWorth', 'riskProvisions', 'adjustments']));
$bf = IR_Openapi::build($few, $at, 'IT-advanced', '12345678903', 'ffew');
check('senza voci di bilancio (es. Company Advanced): solo fatturato e patrimonio netto', array_column($bf['candidates'], 'code') === ['CE_A1', 'SP_PN'] && !$bf['checks_ok']);
$lf = static function (string $code) use ($oa, $at) { $o = $oa; $o['legalForm']['detailedLegalForm']['code'] = $code; $x = IR_Openapi::build($o, $at, 'IT-full', '1', 'f'); return [$x['profile']['forma_giuridica']['value'] ?? '', array_values(array_filter($x['info'], fn($i) => $i['field'] === 'forma_giuridica'))[0]['value'] ?? '']; };
check('forme giuridiche dalla legenda: S.r.l. con unico socio, consorzio, fondazione (Altro)', $lf('SU') === ['S.r.l.', 'Società a responsabilità limitata con unico socio'] && $lf('CO')[0] === 'Consorzio' && $lf('FO') === ['Altro', 'Fondazione']);
$w = implode(' | ', $b['warnings']);
check('avvisi: dati non aggiornati da oltre un anno e bilancio datato', str_contains($w, 'oltre un anno fa') && str_contains($w, "all'esercizio 2021") && str_contains($w, "aggiornamento all'08/03/2023"));
check('avviso: denominazione «SPA» incoerente con la forma S.r.l.', str_contains($w, 'non è coerente con la forma giuridica'));
check('avviso: unità locale in Sicilia con sede legale altrove', str_contains($w, 'unità locali in Sicilia') && str_contains($w, 'CATANIA'));
$pp = $b['profile'];
check('proposte per il passo 1: forma, provincia, ATECO, settore, dimensione', $pp['forma_giuridica']['value'] === 'S.r.l.' && $pp['provincia']['value'] === 'Fuori Sicilia' && str_starts_with($pp['ateco']['value'], '6201') && $pp['settore']['value'] === 'ict' && $pp['dimensione']['value'] === 'piccola' && $pp['partita_iva']['value'] === '12345678903');
check('settore dai codici ATECO: solo corrispondenze chiare', IR_Openapi::settore_da_ateco('10.71.10') === 'manifattura' && IR_Openapi::settore_da_ateco('47.11') === 'dettaglio' && IR_Openapi::settore_da_ateco('64.19') === '');

$sdb = IR_Store::default_state();
$sdb['files'] = [['id' => 'fa7', 'slot' => 'A7', 'name' => 'banca-dati.txt', 'stored' => 'x.txt', 'ext' => 'txt', 'size' => 1, 'uploaded_at' => $at, 'extraction' => ['status' => 'done']]];
$sdb['extraction']['candidates'] = $b['candidates'];
$sdb['extraction']['info'] = $b['info'];
$r = IR_Dataset::resolve($sdb);
check('dato presente solo nella banca dati: da verificare', $r['CE_A1@2021']['status'] === 'to_verify' && !empty($r['CE_A1@2021']['db_only']));
$sdb['overrides']['CE_A1@2021'] = ['type' => 'confirm', 'by' => 'Tester', 'at' => time()];
check('confermato dal consulente: utilizzabile', IR_Dataset::resolve($sdb)['CE_A1@2021']['status'] === 'ok');
unset($sdb['overrides']['CE_A1@2021']);
$sdb['extraction']['candidates'][] = cand('CE_A1', 2021, 4432761, 'fb21', 4, 'rilevato', 'media');
$sdb['extraction']['candidates'][] = cand('SP_PN', 2021, 563000, 'fb21', 3);
$r = IR_Dataset::resolve($sdb);
check('banca dati e bilancio concordi: confermato da 2 fonti, citato il bilancio', $r['CE_A1@2021']['status'] === 'ok' && $r['CE_A1@2021']['confirmations'] === 2 && $r['CE_A1@2021']['source']['file_id'] === 'fb21');
check('banca dati e bilancio discordi: prevale il bilancio, con la regola tracciata', $r['SP_PN@2021']['status'] === 'auto' && $r['SP_PN@2021']['value'] == 563000 && $r['SP_PN@2021']['auto']['rule'] === 'banca_dati' && $r['SP_PN@2021']['auto']['discarded'][0]['value'] == 563473);
$en = IR_Catalog::enabled_sections(IR_Store::available_slots($sdb));
check('la scheda A7 sblocca il profilo aziendale (§1) anche senza visura', $en['S1']['enabled'] && $en['S20']['enabled']);
$sdb['files'][] = ['id' => 'fvis', 'slot' => 'A1', 'name' => 'visura.pdf', 'stored' => 'v.pdf', 'ext' => 'pdf', 'size' => 1, 'uploaded_at' => $at - 86400, 'extraction' => ['status' => 'done']];
$sdb['extraction']['info'][] = ['id' => 'ivis', 'field' => 'ragione_sociale', 'value' => 'ESEMPIO S.R.L.', 'file_id' => 'fvis', 'slot' => 'A1', 'page' => 1, 'pos' => '', 'quote' => 'ESEMPIO S.R.L.'];
$rs = array_values(array_filter(IR_Context::infos($sdb), fn($i) => $i['field'] === 'ragione_sociale'));
check('anagrafica: la visura prevale sulla banca dati anche se caricata prima', count($rs) === 1 && $rs[0]['id'] === 'ivis');
$sdb['spent_ext'] = [['service' => 'openapi', 'eur' => 0.30, 'at' => $at], ['service' => 'openapi', 'eur' => 0.30, 'at' => $at]];
$rc = IR_Claude::report_cost($sdb);
check('spesa della banca dati registrata a parte, in euro', $rc['db_calls'] === 2 && near($rc['db_eur'], 0.60));


echo "Storico di bilancio e rischi (Openapi Risk)\n";
$rb = json_decode(file_get_contents(__DIR__ . '/openapi-risk.json'), true);
$rk = IR_Openapi::minimize_risk(IR_Openapi::unwrap_risk($rb)['data']);
check('Risk: altre imprese allo stesso indirizzo e sito web tolti', !isset($rk['risk_locator']) && !isset($rk['financial_details']['registry']['web_site']));
check('Risk: richiesta in elaborazione riconosciuta', IR_Openapi::unwrap_risk(['data' => ['id' => 'x1', 'state' => 'PENDING']])['pending'] === true);
$r8 = IR_Openapi::build_risk($rk, $at, '01234567890', 'fa8');
$c8 = [];
foreach ($r8['candidates'] as $c) { $c8[$c['code'] . '@' . $c['period']] = $c; }
check('Risk: tre esercizi, quadrature superate per ciascuno', $r8['periods'] === ['2024', '2023', '2022'] && $r8['checks_ok_periods'] === ['2024', '2023', '2022'] && $r8['checks']['passed'] === 24);
check('Risk: B.7 = servizi − godimento beni di terzi (2.548.234, come nel bilancio voce per voce)', near($c8['CE_B7@2024']['value'], 2548234) && str_contains($c8['CE_B7@2024']['quote'], '2.621.697') && near($c8['CE_B8@2024']['value'], 73463));
check('Risk: saldo finanziario C ricavato con la formula dichiarata', near($c8['CE_C_TOT@2024']['value'], -848) && str_contains($c8['CE_C_TOT@2024']['note'], 'risultato corrente'));
check('Risk: debiti totali, banche, tributari e previdenziali', near($c8['SP_D_TOT@2023']['value'], 1061017) && near($c8['SP_D4_ENTRO@2023']['value'], 1991) && near($c8['SP_D12@2022']['value'], 32180) && near($c8['SP_D12_OLTRE@2022']['value'], 4167));
check('Risk: fornitori non ricavati se i debiti oltre l\'esercizio non sono tutti attribuiti', !isset($c8['SP_D7@2024']) && str_contains(implode("\n", $r8['lines']), 'debiti verso fornitori (D.7)'));
check('Risk: crediti verso clienti solo se non ci sono crediti oltre l\'esercizio (2022 sì, 2024 no)', isset($c8['SP_CII_CLIENTI@2022']) && !isset($c8['SP_CII_CLIENTI@2024']));
$i8 = [];
foreach ($r8['info'] as $i) { $i8[$i['field']] = $i['value']; }
check('Risk: protesti, procedure e pregiudizievoli come informazione con fonte', str_contains($i8['protesti'] ?? '', 'nessun protesto') && str_contains($i8['protesti'], 'pregiudizievoli'));
check('Risk: capogruppo con patrimonio netto e risultato', str_contains($i8['gruppo'] ?? '', 'ACME HOLDING S.R.L.') && str_contains($i8['gruppo'], '312.324'));
check('Risk: variazioni anagrafiche (forma giuridica precedente)', str_contains($i8['altro'] ?? '', 'forma giuridica: società a responsabilità limitata (fino al 21/08/2023)'));
check('Risk: rating e confronto settoriale solo nella scheda, non tra le informazioni', str_contains(implode("\n", $r8['lines']), 'Rating della banca dati: B2') && !array_filter($r8['info'], fn($i) => str_contains($i['value'], 'B2')));

$s8 = IR_Store::default_state();
$s8['profile']['settore'] = 'ict';
$s8['files'] = [['id' => 'fa8', 'slot' => 'A8', 'name' => 'storico.txt', 'stored' => 'x.txt', 'ext' => 'txt', 'size' => 1, 'uploaded_at' => $at, 'extraction' => ['status' => 'done']]];
$s8['extraction']['candidates'] = $r8['candidates'];
$s8['extraction']['info'] = $r8['info'];
$en8 = IR_Catalog::enabled_sections(IR_Store::available_slots($s8));
check('la sola scheda A8 sblocca i capitoli di bilancio (§3, §5, §6, §16, §21)', $en8['S3']['enabled'] && $en8['S5']['enabled'] && $en8['S6']['enabled'] && $en8['S16']['enabled'] && $en8['S21']['enabled']);
foreach (array_keys(IR_Dataset::resolve($s8)) as $k) { $s8['overrides'][$k] = ['type' => 'confirm', 'by' => 'T', 'at' => 1]; }
$k8 = (new IR_Calculator($s8, IR_Dataset::resolve($s8)))->run();
$bad8 = array_filter($k8['checks'], fn($c) => $c['ok'] === false);
check('motore sui tre esercizi della banca dati: nessuna quadratura fallita', $k8['periods']['annual'] === ['2022', '2023', '2024'] && !$bad8, json_encode(array_column($bad8, 'label')));
check('indicatori su tre anni: EBITDA 2023 = 57.539 e 2022 = 306.455 (come dichiarato dalla banca dati)', near($k8['nodes']['EBITDA@2023']['value'] ?? null, 57539) && near($k8['nodes']['EBITDA@2022']['value'] ?? null, 306455));
$mix = IR_Store::default_state();
$mix['extraction']['candidates'] = [cand('CE_B7', 2024, 2548234, 'fa7', 1), cand('CE_B7', 2024, 2548000, 'fa8', 1)];
$mix['extraction']['candidates'][0]['slot'] = 'A7';
$mix['extraction']['candidates'][1]['slot'] = 'A8';
$rm = IR_Dataset::resolve($mix)['CE_B7@2024'];
check('A7 e A8 discordi: prevale il bilancio voce per voce (A7), resta da verificare', $rm['value'] == 2548234 && $rm['auto']['rule'] === 'banca_dati_dettaglio' && $rm['status'] === 'to_verify' && !empty($rm['db_only']));


echo "Grafici del report\n";
$ch8 = new IR_Charts($s8, $k8);
$dash8 = $ch8->dashboard();
check('cruscotto: riquadri, andamenti, margini, pagella e struttura', array_column($dash8, 'id') === ['dash-tiles', 'dash-trend', 'dash-margini', 'dash-pagella', 'dash-struttura']);
check('ogni grafico è un SVG ben formato con impronta', !array_filter($dash8, function ($c) { $d = new DOMDocument(); return !@$d->loadXML($c['svg']) || !preg_match('/^[a-f0-9]{12}$/', $c['hash']); }));
check('riquadri: valore e variazione sull\'esercizio precedente', str_contains($dash8[0]['svg'], '3,67 mln €') && str_contains($dash8[0]['svg'], '+6,8% sul 2023'));
check('pagella: giudizi con icona e testo, mai solo colore', str_contains($dash8[3]['svg'], 'Attenzione') && str_contains($dash8[3]['svg'], 'M5,9.2 L7.9,12'));
$s4 = $ch8->forSection('S4');
check('cascata dal valore della produzione all\'utile con le sole voci del motore', $s4[0]['id'] === 's4-ponte' && str_contains($s4[0]['svg'], '338 mila') && $s4[0]['anchor'] === 'ce_va');
$blk = IR_Document::place_charts([['type' => 'p', 'inline' => []], ['type' => 'table', 'id' => 'ce_va'], ['type' => 'p', 'inline' => []]], $s4);
check('grafici inseriti subito dopo la tabella di riferimento, nell\'ordine', array_column($blk, 'type') === ['p', 'table', 'chart', 'chart', 'p'] && $blk[2]['id'] === 's4-ponte');
$noz = (new IR_Charts($s8, $k8))->forSection('S7');
check('nessun grafico se l\'indicatore non è calcolabile (Z-Score senza riserve di utili)', $noz === []);
$stD = $state;
$stD['id'] = 4242;
$mD = IR_Document::build($stD);
$first = $mD['dashboard'][0];
@mkdir(dirname(IR_Docx::chart_png(4242, $first['id'], $first['hash'])), 0777, true);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
file_put_contents(IR_Docx::chart_png(4242, $first['id'], $first['hash']), $png);
$pathD = (new IR_Docx($stD, 'cliente'))->build();
$zD = new ZipArchive();
$zD->open($pathD);
$xmlD = $zD->getFromName('word/document.xml');
$relD = $zD->getFromName('word/_rels/document.xml.rels');
$okD = $zD->locateName('word/media/logo.png') !== false && $zD->locateName('word/media/grafico2.png') !== false && str_contains($xmlD, 'r:embed="rIdImg1"') && str_contains($xmlD, 'r:embed="rIdImg2"') && str_contains($relD, 'media/logo.png') && str_contains($relD, 'media/grafico2.png') && str_contains($zD->getFromName('[Content_Types].xml'), 'image/png');
$domD = new DOMDocument();
$okD = $okD && @$domD->loadXML($xmlD) && str_contains($xmlD, 'Cruscotto di sintesi');
$zD->close();
@unlink($pathD);
check('Word: logo Integra in copertina e cruscotto con l\'immagine del grafico, relazione e tipo di contenuto corretti', $okD);


echo "Copertina\n";
$ck = IR_Document::cover_kpis($k8);
check('copertina: tre numeri chiave; con due soli indicatori di rating compare l\'utile e non la lettera', array_column($ck, 'label') === ['Ricavi', 'EBITDA margin', 'Utile netto'] && $ck[0]['value'] === '3,67 mln €' && str_contains($ck[0]['note'], '+6,8% sul 2023') && $ck[2]['value'] === '338 mila €');
$cs = IR_Document::cover_summary($k8);
check('copertina: giudizio sintetico sugli indicatori dell\'ultimo esercizio', $cs['year'] === '2024' && $cs['good'] + $cs['warn'] + $cs['bad'] >= 3 && $cs['warn'] >= 1);
$integra = IR_URL . IR_Document::LOGO;
$lf = IR_Document::logo_file();
check('copertina: senza impostazioni compare il logo Integra compreso nel plugin', IR_Document::logo_url() === $integra && $lf && $lf['w'] > 3 * $lf['h']);
$GLOBALS['opts']['ir_logo'] = 'https://esempio.it/wp-content/uploads/logo.png';
check('copertina: logo accettato solo se PNG o JPG da indirizzo web', IR_Document::logo_url() === 'https://esempio.it/wp-content/uploads/logo.png');
$GLOBALS['opts']['ir_logo'] = 'javascript:alert(1)';
check('copertina: indirizzo del logo non valido scartato, resta il logo Integra', IR_Document::logo_url() === $integra);
$GLOBALS['opts']['ir_logo'] = 'https://esempio.it/altro-logo.png';
check('copertina: logo dello studio non trovato sul server, nessun marchio sbagliato in Word e PDF', IR_Document::logo_file() === null);
unset($GLOBALS['opts']['ir_logo']);

echo "Grafici aggiunti dalla versione 1.3\n";
$crf = $calc;
foreach (['RF_A' => 80000, 'RF_B' => -50000, 'RF_C' => -10000] as $k => $v) { $crf['nodes']["$k@2024"] = ['value' => $v]; }
$chx = new IR_Charts($state, $crf);
$extra = array_merge($chx->forSection('S5'), $chx->forSection('S6'), $chx->forSection('S10'), $chx->forSection('S13'), $chx->forSection('S14'));
$xids = array_column($extra, 'id');
check('grafici di redditività, rendiconto, ciclo di cassa, DSCR e stress', !array_diff(['s5-redditivita', 's6-flussi', 's10-ciclo', 's13-dscr', 's14-stress'], $xids), implode(', ', $xids));
check('SVG ben formati e identificativi accettati dal salvataggio delle immagini', !array_filter($extra, fn($c) => !@(new DOMDocument())->loadXML($c['svg']) || !@(new DOMDocument())->loadXML(IR_Charts::svg_for_pdf($c['svg'])) || !preg_match('/^[a-z0-9-]{1,40}$/', $c['id'])));
$cnv = $calc;
$cnv['nodes']['DSCR@prosp']['value'] = null;
check('DSCR non valutabile: nessun grafico', (new IR_Charts($state, $cnv))->forSection('S13') === []);

echo "Correzioni della versione 1.6 (documento, dati mancanti, concorrenza)\n";
$ckT = IR_Document::cover_kpis($calc);
check('copertina: la lettera del rating dichiara su quanti indicatori si basa', $ckT[2]['label'] === 'Rating interno' && preg_match('/su 5 indicatori/', $ckT[2]['note']) && str_contains($ckT[2]['note'], 'Non è un rating bancario'));

$sr = base_state();
$sr['sections_selected'] = ['S3', 'S9'];
$sr['kpi'] = json_decode(json_encode($calc, JSON_PRESERVE_ZERO_FRACTION), true) + ['approved_at' => time(), 'approved_by' => 'T'];
$secOk = fn($st, $sid) => ['status' => 'ok', 'sig' => IR_Writer::signature($st, $st['kpi'], $sid), 'title' => 'x', 'text' => '', 'blocks' => [], 'warnings' => [], 'tables' => [], 'citations' => [], 'at' => time()];
$sr['report'] = ['generated_at' => time(), 'sections' => ['S0' => $secOk($sr, 'S0'), 'S3' => $secOk($sr, 'S3'), 'S9' => $secOk($sr, 'S9')]];
check('report completo, approvato e allineato: consegnabile', IR_Document::issues($sr) === [] && !IR_Document::build($sr)['meta']['bozza']);
$again = $sr;
$again['kpi'] = (new IR_Calculator($sr, IR_Dataset::resolve($sr)))->run() + ['approved_at' => time()];
$again['report']['stale'] = true;
check('ricalcolo con gli stessi dati: i capitoli restano validi', IR_Document::outdated($again) === []);
$chg = $sr;
foreach ($chg['extraction']['candidates'] as &$c) { if ($c['code'] === 'SP_CIV' && $c['period'] === '2024') { $c['value'] += 5000; } }
unset($c);
$chg['kpi'] = (new IR_Calculator($chg, IR_Dataset::resolve($chg)))->run() + ['approved_at' => time()];
check('dato cambiato dopo la stesura: capitoli segnalati e documento in bozza', array_column(IR_Document::outdated($chg), 'id') === ['S0', 'S3', 'S9'] && count(IR_Document::issues($chg)) === 1);
$nok = $sr; $nok['kpi'] = null;
check('indicatori da ricalcolare: bozza', count(IR_Document::issues($nok)) === 1 && IR_Document::build($nok)['meta']['bozza']);
$nap = $sr; unset($nap['kpi']['approved_at']);
check('cruscotto non approvato: bozza', count(IR_Document::issues($nap)) === 1);
$mis = $sr; unset($mis['report']['sections']['S9']);
check('capitolo mancante: bozza', count(IR_Document::issues($mis)) === 1);
$leg = $sr; foreach ($leg['report']['sections'] as &$x) { unset($x['sig']); } unset($x);
$legS = $leg; $legS['report']['stale'] = true;
check('report precedenti alla 1.6: vale il vecchio avviso', IR_Document::issues($leg) === [] && count(IR_Document::outdated($legS)) === 3);
$docx = static function (array $st, string $kind = 'cliente'): array { $st['id'] = 1; $w = new IR_Docx($st, $kind); $f = $w->build(); $z = new ZipArchive(); $z->open($f); $r = [$w->filename(), $z->getFromName('word/document.xml'), $z->getFromName('word/header1.xml')]; $z->close(); @unlink($f); return $r; };
$wb = $docx($mis); $wo = $docx($sr);
check('Word: bozza in copertina, intestazione e nome del file; definitivo senza scritta', str_starts_with($wb[0], 'BOZZA_') && str_contains($wb[1], IR_Document::DRAFT) && str_contains($wb[2], IR_Document::DRAFT) && !str_contains(implode('', $wo), 'BOZZA'));
if (class_exists('IR_Pdf')) { // senza composer install il PDF non si può provare
$pb = new IR_Pdf($mis); $po = new IR_Pdf($sr);
check('PDF: bozza in copertina e nome del file; definitivo senza scritta', str_starts_with($pb->filename(), 'BOZZA_') && str_contains($pb->html(), IR_Document::DRAFT) && !str_contains($po->filename() . $po->html(), 'BOZZA'));
}

$GLOBALS['opts']['ir_params_override'] = json_encode(['versione' => 'Nuovi parametri']);
$rf = new ReflectionProperty(IR_Params::class, 'cache'); $rf->setAccessible(true); $rf->setValue(null, null);
IR_Document::build($sr);
$pin = IR_Params::get()['versione'];
IR_Params::pin(null);
check('soglie e parametri del documento restano quelli del calcolo approvato', $pin === $calc['params_version'] && IR_Params::get()['versione'] === 'Nuovi parametri');
unset($GLOBALS['opts']['ir_params_override']); $rf->setValue(null, null);

$srs = $sr; $srs['kpi']['approved_reserve'] = ['issues' => ['un controllo di quadratura non superato'], 'note' => 'Nota interna riservata'];
$ms = IR_Document::build($srs);
check('approvazione con riserva: dichiarata al cliente, motivazione solo nella parte interna', str_contains(json_encode($ms['premessa'], JSON_UNESCAPED_UNICODE), 'utilizzata con riserva') && !str_contains(json_encode($ms['premessa'], JSON_UNESCAPED_UNICODE), 'Nota interna') && str_contains(json_encode($ms['checklist'], JSON_UNESCAPED_UNICODE), 'Nota interna riservata'));
$pj = json_encode([IR_Document::build($sr)['premessa'], IR_Document::build($sr)['fonti']], JSON_UNESCAPED_UNICODE);
check('premessa e fonti citano solo i metodi dei capitoli presenti', !str_contains($pj, 'Altman') && !str_contains($pj, 'ZES') && !str_contains($pj, 'CNDCEC') && str_contains($pj, 'OIC 12'));
$sdb = $sr; $sdb['files'] = [['id' => 'a7', 'slot' => 'A7', 'name' => 'x.txt', 'uploaded_at' => time(), 'extraction' => ['status' => 'done']]];
$dd = json_encode(IR_Document::build($sdb)['disclaimer'], JSON_UNESCAPED_UNICODE);
check('disclaimer del check-up: banca dati e non documenti della committente', str_contains($dd, 'banca dati commerciale') && !str_contains($dd, 'fornita dalla committente'));

$cit = [IR_Extractor::class, 'citation_contains_number'];
$okc = [['Crediti 1.234.567', 1234567], ['Crediti 1.234.567,89', 1234567.89], ['Totale 1 234 567 987 654', 987654], ['Perdita (12.500)', -12500], ['Perdita -12.500', -12500], ['Perdita - 12.500', -12500], ['Totale crediti - 12.500', 12500], ['Quota 1,5', 1.5], ['Cella 1234567.89', 1234567.89], ['Oneri (€ 300)', -300], ['Riserve 0', 0], ['Riserve —', 0], ['C.II.1 Clienti 350.000 300.000', 300000]];
$noc = [['Crediti 11.234.567', 1234567], ['Utile 12.500', -12500], ['Perdita (12.500)', 12500], ['Quota 15', 1.5], ['Totale 123.456', 1234], ['Totale 12.500,75', 12502]];
check('citazione: numero intero, decimali e segno devono coincidere', !array_filter($okc, fn($x) => !$cit($x[0], $x[1])) && !array_filter($noc, fn($x) => $cit($x[0], $x[1])), json_encode([array_values(array_filter($okc, fn($x) => !$cit($x[0], $x[1]))), array_values(array_filter($noc, fn($x) => $cit($x[0], $x[1])))]));

$cx = $calc;
foreach (['PFN_EBITDA@2024', 'DSCR@prosp', 'COPERTURA_SERV@2024'] as $k) { if (isset($cx['nodes'][$k])) { $cx['nodes'][$k]['value'] = null; } }
check('giudizio sul debito senza PFN/EBITDA né DSCR: avviso', count(IR_Writer::claims('Il debito appare pienamente sostenibile.', $cx)) === 1 && IR_Writer::claims('La sostenibilità del debito non è valutabile.', $cx) === [] && IR_Writer::claims('Il debito appare pienamente sostenibile.', $calc) === []);
check('PFN positiva descritta come cassa netta: avviso', count(IR_Writer::claims('L\'impresa presenta una cassa netta.', $calc)) === 1 && IR_Writer::claims('L\'impresa presenta un indebitamento netto.', $calc) === []);

$sm = base_state();
$sm['extraction']['candidates'] = array_values(array_filter($sm['extraction']['candidates'], fn($c) => !in_array($c['code'], ['SP_D_OLTRE', 'SP_D_ENTRO', 'SP_D7_OLTRE'], true)));
$tpl = $sm['extraction']['candidates'][0];
foreach (['SP_D4_OLTRE' => 100000, 'SP_D7' => 90000] as $k => $v) {
    $sm['extraction']['candidates'] = array_values(array_filter($sm['extraction']['candidates'], fn($c) => !($c['code'] === $k && $c['period'] === '2024')));
    $sm['extraction']['candidates'][] = ['id' => "z$k", 'code' => $k, 'period' => '2024', 'value' => $v, 'raw' => $v] + $tpl;
}
$cm = (new IR_Calculator($sm, IR_Dataset::resolve($sm)))->run();
$sc = array_values(array_filter($cm['checks'], fn($c) => $c['id'] === 'Q_SCAD_DEB@2024'));
check('scadenza di una voce non letta: segnalata, non trattata in silenzio come zero', $sc && $sc[0]['ok'] === null && str_contains($sc[0]['note'], 'D.7') && str_contains($cm['nodes']['DEB_OLTRE@2024']['note'], 'da verificare'));

$raw = json_decode(file_get_contents(__DIR__ . '/openapi-risk.json'), true);
$rk = IR_Openapi::minimize_risk(IR_Openapi::unwrap_risk($raw)['data'] + ['campo_nuovo' => ['x' => 1]]);
check('Risk: si conservano solo le sezioni usate', !isset($rk['risk_locator']) && !isset($rk['campo_nuovo']) && isset($rk['financial_report']));
unset($rk['financial_details']['negativities']['has_protests'], $rk['financial_details']['negativities']['has_foreclosures']);
$rk['financial_details']['negativities']['has_insolvency_procedures'] = null;
$rb = IR_Openapi::build_risk($rk, time(), '1', 'fx');
$pt = array_values(array_filter($rb['info'], fn($i) => $i['field'] === 'protesti'))[0]['value'];
check('Risk: un campo assente è «non disponibile», non «nessuno»', str_contains($pt, 'protesti: informazione non disponibile') && str_contains($pt, 'procedura concorsuale in corso: informazione non disponibile') && !str_contains($pt, 'nessun protesto') && str_contains($pt, 'nessuna procedura fallimentare') && str_contains(implode(' ', $rb['warnings']), 'non ha risposto su'), $pt);
unset($rk['financial_details']['negativities']);
check('Risk: sezione assente segnalata, nessun fatto negativo', !array_filter(IR_Openapi::build_risk($rk, time(), '1', 'fx')['info'], fn($i) => $i['field'] === 'protesti'));
$mn = new ReflectionMethod(IR_Openapi::class, 'checks_ok'); $mn->setAccessible(true);
check('conferma in blocco solo con un minimo di quadrature eseguite', !$mn->invoke(null, ['total' => 2, 'passed' => 2, 'failed' => []]) && $mn->invoke(null, ['total' => 8, 'passed' => 8, 'failed' => []]) && !$mn->invoke(null, ['total' => 8, 'passed' => 7, 'failed' => ['x']]));
check('documenti mai trattati come istruzioni, in tutte le richieste all\'AI', str_contains(IR_Extractor::system_prompt(), IR_Claude::DOC_RULE) && str_contains(IR_Writer::system_prompt(), IR_Claude::DOC_RULE) && str_contains(IR_Context::system_prompt(), IR_Claude::DOC_RULE));

echo "Seconda revisione esterna (1.6.1)\n";
// conferme legate alle fonti
$cnd = static fn(string $f, float $v, string $slot = 'A7') => ['id' => $f . $v, 'code' => 'CE_A1', 'period' => '2024', 'value' => $v, 'raw' => $v, 'stato' => 'rilevato', 'aff' => 'media', 'file_id' => $f, 'slot' => $slot, 'origine' => 'altro', 'page' => null, 'quote' => ''];
$cs = $state; $cs['extraction']['candidates'] = [$cnd('f1', 1000.0)];
$cs['overrides'] = ['CE_A1@2024' => ['type' => 'confirm', 'by' => 'T', 'at' => 1, 'fp' => IR_Dataset::fingerprint($cs['extraction']['candidates'])]];
$c1 = IR_Dataset::resolve($cs)['CE_A1@2024'];
$cs2 = $cs; $cs2['extraction']['candidates'] = [$cnd('f2', 1500.0)];
$c2 = IR_Dataset::resolve($cs2)['CE_A1@2024'];
$cs3 = $cs2; $cs3['extraction']['candidates'] = [$cnd('f3', 1500.0, 'B1')];
$c3 = IR_Dataset::resolve($cs3)['CE_A1@2024'];
$cs4 = $cs2; unset($cs4['overrides']['CE_A1@2024']['fp']);
check('conferma: vale per le fonti confermate, decade se cambiano; quelle senza impronta restano valide', $c1['status'] === 'ok' && $c2['status'] === 'to_verify' && !isset($c2['verified']) && $c3['status'] === 'to_verify' && IR_Dataset::resolve($cs4)['CE_A1@2024']['status'] === 'ok');
// identità delle schede
$idf = static fn(array $a7, string $a8, string $piva) => IR_Openapi::identity_mismatch(['profile' => ['partita_iva' => $piva], 'files' => array_values(array_filter([
    $a7 ? ['slot' => 'A7', 'codes' => $a7] : null, $a8 ? ['slot' => 'A8', 'name' => "storico-rischi-{$a8}-2026-01-01.txt"] : null]))]);
check('schede di imprese diverse riconosciute; partita IVA e codice fiscale della stessa impresa no', $idf(['11111111111'], '22222222222', '') && $idf(['11111111111'], '', '33333333333') && !$idf(['11111111111', '22222222222'], '22222222222', '11111111111') && !$idf([], '22222222222', '11111111111'));
$sid = $sr; $sid['files'][] = ['id' => 'zz', 'slot' => 'B1', 'name' => 'x.pdf', 'extraction' => ['status' => 'pending']];
check('documento caricato e non letto: bozza', count(IR_Document::issues($sid)) === count(IR_Document::issues($sr)) + 1);
// capitoli con soli valori non valutabili
$cn = $calc; foreach ($cn['nodes'] as &$x) { $x['value'] = null; } unset($x); foreach ($cn['data'] as &$x) { $x['value'] = null; } unset($x); $cn['checks'] = [];
check('capitolo di calcolo con soli "n.v.": escluso', (new IR_Tables($state, $calc))->for_section('S3') !== [] && (new IR_Tables($state, $cn))->for_section('S3') === []);
// numeri nel testo
$ps = $state; $ps['extraction']['info'] = [['id' => 'fa', 'field' => 'altro', 'value' => 'ordini per 15000 euro e 1.200 clienti', 'file_id' => 'x', 'slot' => 'B1', 'page' => null]];
$wn = static fn(string $t) => count(IR_Document::parse($t, $calc, $ps, [])['warnings']);
check('numeri interi e con unità di misura segnalati; anni e norme no', $wn('Valore 15000 raggiunto.') === 1 && $wn('Incasso in 45 giorni.') === 1 && $wn('Circa 3 milioni di ricavi.') === 1 && $wn('Nel 2024 e nel 2025, art. 2086 c.c. e legge n. 14/2019.') === 0);
check('numero di un fatto: ammesso solo dove il fatto è citato', $wn('Ordini per 15000 euro [[F:fa]].') === 0 && $wn('Ordini per 15000 euro.') === 1 && $wn("Ha 1.200 clienti [[F:fa]].\n\nDeve 1.200 euro.") === 1);
// citazioni
check('citazione: due importi con centesimi diversi non coincidono; il trattino vale zero solo da solo', !$cit('Totale 1.233,50', 1234.20) && $cit('Totale 1.233,50', 1234.0) && $cit('Totale 1.233,50', 1233.0) && !$cit('Totale 1.233,01', 1234.0) && !$cit('Voce 5-bis', 0.0) && !$cit('Perdita -12.500', 0.0) && $cit('Rimanenze - 12.500', 0.0) && $cit('Rimanenze —', 0.0) && $cit('Rimanenze 0', 0.0));
// grafici
$gc = $calc; $gp = $calc['periods']['last'];
$gc['nodes']["CCC@$gp"]['formula'] = 'DSO + DIO − DPO complessivo'; $gc['nodes']["DPO_TOT@$gp"] = ['value' => 777.0, 'key' => 'DPO_TOT', 'period' => $gp] + $calc['nodes']["DPO@$gp"];
$rm = new ReflectionMethod(IR_Charts::class, 'cashCycle'); $rm->setAccessible(true);
check('ciclo di cassa: mostra il DPO usato nel calcolo', str_contains(json_encode($rm->invoke(new IR_Charts($state, $gc))), '777') && !str_contains(json_encode($rm->invoke(new IR_Charts($state, $calc))), '777'));
$rs = new ReflectionMethod(IR_Charts::class, 'structureRows'); $rs->setAccessible(true);
$g1 = $calc; $g1['nodes']["DI@$gp"]['value'] = null; $g2 = $calc; $g2['nodes']["PC@$gp"]['value'] = -5.0;
check('struttura patrimoniale: niente barra con parti mancanti o negative', count($rs->invoke(new IR_Charts($state, $calc), $gp)) === 2 && count($rs->invoke(new IR_Charts($state, $g1), $gp)) === 1 && count($rs->invoke(new IR_Charts($state, $g2), $gp)) === 1);
// approvazione, premessa, copertina, appendice
$qs = $sr; $qs['kpi']['checks'][] = ['id' => 'Q_SCAD_DEB@2024', 'label' => 'x', 'period' => '2024', 'ok' => null];
require_once IR_DIR . 'includes/class-ir-rest.php';
check('scadenze non lette: approvazione solo con riserva', count(IR_Rest::approval_issues($qs)) === count(IR_Rest::approval_issues($sr)) + 1);
$ck = $sdb; $ck['profile']['finalita'] = 'G'; $pj1 = json_encode(IR_Document::build($ck)['premessa'], JSON_UNESCAPED_UNICODE);
$ck['files'][] = ['id' => 'b1', 'slot' => 'B1', 'name' => 'x.pdf', 'uploaded_at' => time(), 'extraction' => ['status' => 'done']]; $pj2 = json_encode(IR_Document::build($ck)['premessa'], JSON_UNESCAPED_UNICODE);
check('check-up: "nessun documento interno" solo quando è vero', str_contains($pj1, 'Non sono stati esaminati documenti interni') && !str_contains($pj2, 'Non sono stati esaminati documenti interni'));
$cvn = $calc; $cvn['nodes']["PFN_EBITDA@$gp"]['value'] = null;
check('copertina: dichiara gli indicatori sul debito che mancano', str_contains(IR_Document::cover_summary($cvn)['note'], 'PFN/EBITDA') && !str_contains(IR_Document::cover_summary($calc)['note'], 'PFN/EBITDA'));
$apn = implode(' ', array_merge(...array_column(IR_Document::build($sr)['appendice'], 'notes')));
check('appendice: avvertenze sulle stime, senza ripetere le formule', str_contains($apn, 'Stima sui saldi di bilancio') && !str_contains($apn, '× 365'));

// lavori in background: archivio in memoria al posto dei metadati di WordPress
$GLOBALS['meta'] = []; $GLOBALS['post_opts'] = [];
function wp_cache_delete() {} function get_post_meta($i, $k) { return $GLOBALS['meta'][$i][$k] ?? ''; } function update_post_meta($i, $k, $v) { $GLOBALS['meta'][$i][$k] = stripslashes($v); }
function wp_slash($v) { return addslashes($v); } function get_the_title($i) { return ''; } function wp_update_post($a) {} function get_current_user_id() { return 0; }
function wp_generate_password($n) { return substr(bin2hex(random_bytes(32)), 0, $n); } function rest_url($p) { return $p; } function wp_remote_post() {}
function add_option($k, $v) { if (isset($GLOBALS['opts'][$k])) { return false; } $GLOBALS['opts'][$k] = $v; return true; } function update_option($k, $v) { $GLOBALS['opts'][$k] = $v; } function delete_option($k) { unset($GLOBALS['opts'][$k]); }
require IR_DIR . 'includes/class-ir-jobs.php';
$jb = $sr; $jb['report'] = null;
IR_Store::save(7, $jb);
IR_Claude::$reply = "## Paragrafo\nTesto di prova.";
IR_Jobs::start(7, 'write', ['S3', 'S0']);
IR_Jobs::run(7, IR_Store::job(7)['token']);
$st7 = IR_Store::load(7);
check('stesura in background: capitoli scritti con impronta e allineati', IR_Store::job(7)['status'] === 'done' && isset($st7['report']['sections']['S3']['sig']) && IR_Document::outdated($st7) === [] && !isset($GLOBALS['opts']['ir_job_lock_7']));
// mentre il capitolo viene scritto, l'utente annulla e avvia un nuovo lavoro
IR_Jobs::start(7, 'write', ['S9']);
$oldT = IR_Store::job(7)['token'];
IR_Claude::$during = static function () { $j = IR_Store::job(7); $j['status'] = 'cancelled'; IR_Store::save_job(7, $j); delete_option('ir_job_lock_7'); IR_Jobs::start(7, 'write', ['S3']); add_option('ir_job_lock_7', time()); };
IR_Jobs::run(7, $oldT);
IR_Claude::$during = null;
$j7 = IR_Store::job(7);
check('lavoro annullato e sostituito: il vecchio non salva nulla e non tocca quello nuovo', $j7['token'] !== $oldT && $j7['status'] === 'queued' && $j7['items'] === ['S3'] && isset($GLOBALS['opts']['ir_job_lock_7']) && !isset(IR_Store::load(7)['report']['sections']['S9']));
$hit = false;
try { IR_Jobs::start(7, 'write', ['S3'], false, function () use (&$hit) { $hit = true; }); $blocked = false; } catch (RuntimeException $e) { $blocked = true; }
check('nuova stesura rifiutata: il report esistente non viene azzerato', $blocked && !$hit);

// lo stesso lavoro ripreso da un secondo processo: il primo non salva più
$jb['report'] = null; IR_Store::save(8, $jb); IR_Jobs::start(8, 'write', ['S3']);
IR_Claude::$during = static function () { $j = IR_Store::job(8); $j['run'] = 'altro'; IR_Store::save_job(8, $j); };
IR_Jobs::run(8, IR_Store::job(8)['token']);
IR_Claude::$during = null;
check('stesso lavoro, secondo processo: il primo si ferma senza salvare', !isset(IR_Store::load(8)['report']['sections']['S3']) && IR_Store::job(8)['run'] === 'altro' && IR_Store::job(8)['status'] === 'running');

echo "\n$ok superati, $fail falliti\n";
exit($fail ? 1 : 0);
