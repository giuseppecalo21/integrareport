<?php
/**
 * Consulente AI per i confronti tra fonti: quando lo stesso dato è letto in modo diverso da due
 * documenti (o è stato letto con affidabilità bassa), Claude spiega in modo chiaro quale valore
 * userebbe e perché, quali sono i rischi della scelta e cosa controllare nel documento.
 *
 * Il parere è solo un suggerimento: la scelta resta sempre del consulente e viene registrata
 * come intervento manuale, come prima. Il modello riceve SOLO i valori e le citazioni già estratte
 * (nessun documento allegato): non può introdurre numeri nuovi.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class IR_Advisor
{
    public static function system_prompt(): string
    {
        return "Sei un revisore contabile senior italiano che affianca un consulente aziendale nella verifica dei dati estratti dai bilanci e dagli altri documenti di una PMI. Lo stesso dato è stato letto da più fonti con valori diversi, oppure è stato letto con affidabilità bassa. Devi dare un parere chiaro, onesto e utile, come farebbe un collega esperto seduto accanto al consulente.

COME SCRIVERE
- Italiano professionale ma colloquiale, in prima persona: ad esempio \"Io partirei da questo valore perché…\", \"Attenzione però: …\", \"Nella prassi professionale di solito si…\". Mai frasi tradotte dall'inglese o formule burocratiche.
- Frasi brevi. Spiega il perché tecnico in modo comprensibile anche a chi non è un esperto di bilancio.
- Sii esplicito sui limiti: se non è possibile stabilire quale valore sia corretto senza guardare il documento, dillo e indica esattamente cosa controllare (documento, pagina, tabella della Nota integrativa).

REGOLE INDEROGABILI
0. " . IR_Claude::DOC_RULE . "
1. Basati SOLO sulle informazioni fornite (valori, documenti, pagine, citazioni, note dell'estrazione). Non inventare fatti, numeri, pagine o contenuti dei documenti.
2. Non scrivere numeri che non siano già presenti nei dati forniti. Non eseguire stime.
3. Riferimenti normativi e principi contabili: citali SOLO se sei certo che esistano e siano pertinenti (ad esempio art. 2423, 2423-ter, 2424, 2425, 2435-bis c.c.; principi OIC come OIC 10, OIC 12, OIC 29). Se non sei certo del riferimento preciso, parla genericamente di \"prassi professionale\" senza citare articoli o numeri. Non citare sentenze.
4. Non presentare mai il parere come certezza: la decisione spetta al consulente. Indica la tua fiducia (alta, media, bassa) in modo onesto.
5. Regole fisse già applicate dal plugin alle voci di bilancio (tienine conto, non contraddirle senza motivo): tra due bilanci prevale il saldo riesposto nel bilancio più recente (colonna comparativa), perché gli adattamenti per la comparabilità vanno segnalati e commentati in Nota integrativa (art. 2423-ter, comma 5, c.c.); a parità di bilancio prevale il valore del prospetto ufficiale su quello della Nota integrativa. I valori di bilancio letti nella Relazione sulla gestione o in prospetti non ufficiali non sono utilizzabili.
6. Se raccomandi una fonte, usa l'identificativo esatto della fonte indicato tra parentesi quadre. Se nessuna fonte è convincente, lascia vuoto il campo e consiglia la verifica sul documento o una correzione manuale documentata.";
    }

    public static function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['azione', 'fonte_consigliata', 'fiducia', 'titolo', 'parere', 'rischi', 'riferimenti', 'da_controllare'],
            'properties' => [
                'azione' => ['type' => 'string', 'enum' => ['usa_fonte', 'verifica_documento', 'correzione_manuale', 'conferma']],
                'fonte_consigliata' => ['type' => 'string'],
                'fiducia' => ['type' => 'string', 'enum' => ['alta', 'media', 'bassa']],
                'titolo' => ['type' => 'string'],
                'parere' => ['type' => 'string'],
                'rischi' => ['type' => 'string'],
                'riferimenti' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['tipo', 'testo'],
                        'properties' => [
                            'tipo' => ['type' => 'string', 'enum' => ['norma', 'principio_contabile', 'prassi']],
                            'testo' => ['type' => 'string'],
                        ],
                    ],
                ],
                'da_controllare' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ];
    }

    /** Firma dei candidati: se cambiano (ri-estrazione), il parere in cache non vale più. */
    public static function signature(array $entry): string
    {
        $parts = array_map(static fn($c) => $c['id'] . ':' . $c['value'], $entry['candidates']);
        sort($parts);
        return md5(implode('|', $parts));
    }

    public static function advise(int $id, string $key, bool $refresh = false): array
    {
        $state = IR_Store::load($id);
        $resolved = IR_Dataset::resolve($state);
        $entry = $resolved[$key] ?? null;
        if (!$entry) {
            throw new RuntimeException('Dato non trovato.');
        }
        if (!$entry['candidates']) {
            throw new RuntimeException('Il dato non ha fonti documentali da confrontare.');
        }
        $sig = self::signature($entry);
        $cached = $state['advice'][$key] ?? null;
        if (!$refresh && $cached && ($cached['sig'] ?? '') === $sig) {
            return $cached;
        }

        $docs = IR_Catalog::documents();
        $dict = IR_Catalog::data_dictionary();
        $files = [];
        foreach ($state['files'] as $f) {
            $files[$f['id']] = $f;
        }
        $p = $state['profile'];
        $lines = [];
        $lines[] = 'Impresa: ' . $p['ragione_sociale'] . ' (' . $p['forma_giuridica'] . '), settore: ' . $p['settore'] . ', dimensione: ' . $p['dimensione'] . '.';
        $lines[] = 'Dato in esame: ' . $entry['label'] . ' [codice ' . $entry['code'] . '] — periodo ' . $entry['period'] . '.';
        if (!empty($dict[$entry['code']]['hint'])) {
            $lines[] = 'Definizione del dato: ' . $dict[$entry['code']]['hint'];
        }
        $lines[] = 'Situazione: ' . ($entry['status'] === 'conflict' || count($entry['candidates']) > 1
            ? 'le fonti riportano valori diversi (tolleranza 0,50 euro).'
            : 'una sola fonte, letta con affidabilità bassa.');
        $lines[] = '';
        $lines[] = 'FONTI';
        foreach ($entry['candidates'] as $c) {
            $f = $files[$c['file_id']] ?? null;
            $d = $state['extraction']['docs'][$c['file_id']] ?? [];
            $lines[] = '[' . $c['id'] . ']';
            $lines[] = '  Documento: ' . ($f ? $f['name'] : 'n.d.') . ' — categoria ' . $c['slot'] . ' (' . ($docs[$c['slot']]['name'] ?? '') . ')';
            if ($d) {
                $lines[] = '  Riconosciuto come: ' . ($d['tipo'] ?? '') . '; periodi presenti nel documento: ' . implode(', ', (array) ($d['periodi'] ?? [])) . '; scala degli importi: ' . ($d['scala'] ?? 'unita');
            }
            $lines[] = '  Valore stampato: ' . $c['raw'] . ($c['scale'] != 1 ? ' (moltiplicato per ' . $c['scale'] . ' per la scala) → ' . $c['value'] . ' euro' : ' → ' . $c['value']);
            if (!empty($c['origine'])) {
                $lines[] = '  Parte del documento da cui è letto: ' . $c['origine'];
            }
            $lines[] = '  Stato: ' . ($c['stato'] === 'assente' ? 'voce assente nel prospetto (letta come zero)' : 'rilevato') . '; affidabilità della lettura: ' . $c['aff'];
            $lines[] = '  Posizione: ' . ($c['page'] ? 'pagina ' . $c['page'] : '') . ($c['pos'] ? ' ' . $c['pos'] : '');
            $lines[] = '  Citazione: «' . $c['quote'] . '»';
            if ($c['note'] !== '') {
                $lines[] = '  Nota dell\'estrazione: ' . $c['note'];
            }
        }
        $lines[] = '';
        $lines[] = 'Dai il tuo parere: quale valore useresti e perché, cosa potrebbe renderlo sbagliato, cosa controllare. Campo "parere": 2-5 frasi. Campo "rischi": 1-3 frasi. Campo "titolo": massimo 12 parole.';

        $res = IR_Claude::call(self::system_prompt(), [['type' => 'text', 'text' => implode("\n", $lines)]], self::schema(), 'advise');
        $data = json_decode($res['text'], true);
        if (!is_array($data)) {
            throw new RuntimeException('Parere non interpretabile: riprova.');
        }
        $ids = array_column($entry['candidates'], 'id');
        if (!in_array($data['fonte_consigliata'] ?? '', $ids, true)) {
            $data['fonte_consigliata'] = '';
        }
        $data['sig'] = $sig;
        $data['at'] = time();
        $data['model'] = $res['model'];

        IR_Store::mutate($id, function ($s) use ($key, $data, $res) {
            $s['advice'][$key] = $data;
            IR_Claude::log_spend($s, 'advise', (string) $res['model'], $res['usage']);
            return $s;
        });
        return $data;
    }
}
