<?php

require_once dirname(__DIR__) . '/fattura-xml-builder.php';

function assertInvoiceXml(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

assertInvoiceXml(feSupplierVat(['fornitore_piva' => '12345678901']) === '12345678901', 'La partita IVA valida non viene accettata.');
assertInvoiceXml(feSupplierVat([]) === '18730391002', 'La partita IVA predefinita del professionista non viene usata quando il campo è vuoto.');
assertInvoiceXml(feSupplierTaxCode(['fornitore_cf' => 'SRBNTP85C69Z241F']) === 'SRBNTP85C69Z241F', 'Il codice fiscale del professionista non viene mantenuto.');
assertInvoiceXml(feSupplierTaxCode([]) === 'SRBNTP85C69Z241F', 'Il codice fiscale predefinito del professionista non viene usato quando manca.');
assertInvoiceXml(feSupplierEmail([]) === 'info@thaitikmassage.it', 'L’email predefinita del professionista non viene usata quando manca.');

assertInvoiceXml(feInvoicePaymentMode(['note' => 'Voucher [voucher:3]']) === 'MP08', 'Il voucher pagato online non usa MP08 (carta).');
assertInvoiceXml(feInvoicePaymentMode(['note' => 'RF19 [appuntamento:9]']) === 'MP08', 'L’appuntamento pagato online non usa MP08 (carta).');
assertInvoiceXml(feInvoicePaymentMode(['note' => 'Fattura manuale']) === 'MP05', 'Senza riferimento online la modalità predefinita non è MP05.');
assertInvoiceXml(feInvoicePaymentMode(['modalita_pagamento' => 'mp01', 'note' => '[voucher:3]']) === 'MP01', 'La modalità esplicita non ha la precedenza.');

$supplierSeat = [
    'fornitore_indirizzo' => 'Via Roma 10',
    'fornitore_cap' => '00185',
    'fornitore_citta' => 'Roma',
    'fornitore_provincia' => 'rm',
];
assertInvoiceXml(feSupplierSeat($supplierSeat) === [
    'indirizzo' => 'Via Roma 10',
    'cap' => '00185',
    'comune' => 'Roma',
    'provincia' => 'RM',
], 'La sede reale del professionista non viene mantenuta.');
foreach ([
    'indirizzo mancante' => ['fornitore_indirizzo' => ''],
    'indirizzo ND' => ['fornitore_indirizzo' => 'ND'],
    'indirizzo troppo lungo' => ['fornitore_indirizzo' => str_repeat('A', 61)],
    'CAP incompleto' => ['fornitore_cap' => '185'],
    'comune mancante' => ['fornitore_citta' => ''],
    'provincia non valida' => ['fornitore_provincia' => 'Roma'],
] as $case => $invalidSeat) {
    try {
        feSupplierSeat(array_replace($supplierSeat, $invalidSeat));
        throw new RuntimeException("Sede del professionista accettata con $case.");
    } catch (InvalidArgumentException) {
    }
}

foreach ([
    ['fornitore_piva' => '00000000000'],
    ['fornitore_piva' => '1234567890'],
] as $invalidSupplier) {
    try {
        feSupplierVat($invalidSupplier);
        throw new RuntimeException('Una partita IVA fornitore non valida è stata accettata.');
    } catch (InvalidArgumentException) {
    }
}
if (!class_exists(DOMDocument::class)) {
    echo "Supplier VAT checks passed; XML assertions skipped because the PHP DOM extension is unavailable.\n";
    exit(0);
}

$payload = [
    'fornitore_piva' => '12345678901',
    'fornitore_nome' => 'Tik',
    'fornitore_cognome' => 'Thai',
    'fornitore_regime_fiscale' => 'RF19',
    ...$supplierSeat,
    'cliente_nome' => 'Anna',
    'cliente_cognome' => 'Rossi',
    'line_descrizione' => 'Massaggio Thai',
    'line_quantita' => 1,
    'line_prezzo_unitario' => 35,
    'line_importo_netto' => 35,
    'line_importo_iva' => 0,
    'line_iva_percentuale' => 0,
    'natura_iva' => 'N2.2',
    'importo_totale' => 35,
    'data_emissione' => '2026-06-13',
    'numero_fattura' => 'TS-2026-00001',
];
$xml = buildFatturaElettronicaXml($payload);

$document = new DOMDocument();
assertInvoiceXml($document->loadXML($xml), 'L’XML prodotto non è valido.');
assertInvoiceXml(
    $document->documentElement?->namespaceURI === 'http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2',
    'Il namespace FatturaPA non è corretto.'
);
$xpath = new DOMXPath($document);
assertInvoiceXml($xpath->evaluate('string(//IdTrasmittente/IdPaese)') === 'IT'
    && $xpath->evaluate('string(//IdTrasmittente/IdCodice)') === '01879020517', 'Il trasmittente XML non è Aruba PEC.');
assertInvoiceXml($xpath->evaluate('string(//CedentePrestatore/DatiAnagrafici/IdFiscaleIVA/IdCodice)') === '12345678901', 'La partita IVA del cedente è stata sostituita.');
assertInvoiceXml(feArubaUploadFilename(35) === 'IT01879020517_0000Z.xml'
    && feArubaUploadFilename(36) === 'IT01879020517_00010.xml', 'Il nome file per Aruba non usa il progressivo alfanumerico previsto.');
foreach ([35, 36, 99999, 100000] as $invoiceId) {
    $progressiveDocument = new DOMDocument();
    $progressiveDocument->loadXML(buildFatturaElettronicaXml(array_replace($payload, ['id' => $invoiceId])));
    $progressive = (new DOMXPath($progressiveDocument))->evaluate('string(//ProgressivoInvio)');
    assertInvoiceXml(feArubaUploadFilename($invoiceId) === 'IT01879020517_' . $progressive . '.xml', "ID $invoiceId: ProgressivoInvio diverso dal suffisso del nome file.");
}
try {
    feArubaUploadFilename(36 ** 5);
    throw new RuntimeException('Il nome file per Aruba accetta un progressivo oltre il limite.');
} catch (InvalidArgumentException) {
}
assertInvoiceXml($document->getElementsByTagName('CedentePrestatore')->item(0)?->getElementsByTagName('CodiceFiscale')->item(0)?->textContent === 'SRBNTP85C69Z241F', 'Il codice fiscale del professionista non è riportato nel cedente.');
assertInvoiceXml($document->getElementsByTagName('Contatti')->item(0)?->getElementsByTagName('Email')->item(0)?->textContent === 'info@thaitikmassage.it', 'L’email del professionista non è riportata nei contatti del cedente.');
assertInvoiceXml($document->getElementsByTagName('ImponibileImporto')->item(0)?->textContent === '35.00', 'L’imponibile riepilogato non coincide con la riga da 35 euro.');
assertInvoiceXml($document->getElementsByTagName('ImponibileImposta')->length === 0, 'È presente il nodo riepilogo errato ImponibileImposta.');
assertInvoiceXml($document->getElementsByTagName('ImportoTotaleDocumento')->item(0)?->textContent === '35.00', 'Il totale documento non coincide con imponibile più imposta.');
assertInvoiceXml(strpos($xml, 'Professione esercitata ai sensi della Legge 14 gennaio 2013, n. 4') !== false, 'La frase obbligatoria non è inclusa nel file XML Aruba.');

$reference = $document->getElementsByTagName('RiferimentoNormativo')->item(0)?->textContent ?? '';
assertInvoiceXml($reference !== '' && strlen($reference) <= 100, 'Il riferimento normativo supera il limite di 100 caratteri o è vuoto.');

foreach ([
    '2026-12-31' => 'L. 190/2014, art. 1, commi 54-89',
    '2027-01-01' => 'Non soggetto - artt. 232-243 D.Lgs. 117/2026 e art. 157 D.Lgs. 10/2026',
    '2027-01-11' => 'Non soggetto - artt. 232-243 D.Lgs. 117/2026 e art. 157 D.Lgs. 10/2026',
] as $issueDate => $expectedReference) {
    $document = new DOMDocument();
    $xml = buildFatturaElettronicaXml(array_replace($payload, ['data_emissione' => $issueDate]));
    assertInvoiceXml($document->loadXML($xml), "$issueDate: XML non valido.");
    assertInvoiceXml($document->getElementsByTagName('RiferimentoNormativo')->item(0)?->textContent === $expectedReference, "$issueDate: riferimento forfettario errato.");
    assertInvoiceXml($document->getElementsByTagName('FormatoTrasmissione')->item(0)?->textContent === 'FPR12', "$issueDate: formato di trasmissione modificato.");
    $causali = array_map(static fn(DOMNode $node): string => $node->textContent, iterator_to_array($document->getElementsByTagName('Causale')));
    foreach ($causali as $causale) {
        assertInvoiceXml(strlen($causale) <= 200 && preg_match('/[^\x{20}-\x{7E}\x{A0}-\x{FF}]/u', $causale) === 0, "$issueDate: Causale non conforme al tracciato: $causale");
    }
    $causaleText = implode(' ', $causali);
    $is2027 = $issueDate >= '2027-01-01';
    assertInvoiceXml(str_contains($causaleText, 'art. 157 del D.Lgs. 10/2026') === $is2027 && str_contains($causaleText, 'art. 235, comma 4') === $is2027, "$issueDate: Causale forfettario non coerente con la data.");
}

$taxedLine = ['iva_percentuale' => 22, 'importo_netto' => 100, 'importo_iva' => 22];
$stampCases = [
    'forfettario 2027 con bollo incluso nei 100 euro' => [[
        'data_emissione' => '2027-01-15',
        'line_prezzo_unitario' => 100,
        'line_importo_netto' => 100,
        'importo_totale' => 100,
    ], true, '100.00'],
    'forfettario oltre soglia' => [[
        'line_prezzo_unitario' => 77.48,
        'line_importo_netto' => 77.48,
        'importo_totale' => 77.48,
    ], true, '77.48'],
    'forfettario alla soglia esatta' => [[
        'line_prezzo_unitario' => 77.47,
        'line_importo_netto' => 77.47,
        'importo_totale' => 77.47,
    ], false, '77.47'],
    'forfettario con bollo riaddebitato' => [[
        'line_prezzo_unitario' => 80,
        'line_importo_netto' => 80,
        'importo_totale' => 82,
        'bollo_addebitato' => 1,
    ], true, '82.00'],
    'interamente soggetta a IVA con indicazione di bollo preesistente' => [[
        'fornitore_regime_fiscale' => 'RF01',
        'natura_iva' => '',
        'righe' => [$taxedLine],
        'importo_totale' => 122,
        'bollo_virtuale' => 1,
        'importo_bollo' => 2,
    ], false, '122.00'],
    'mista con parte senza IVA sotto soglia' => [[
        'fornitore_regime_fiscale' => 'RF01',
        'righe' => [$taxedLine, ['natura' => 'N2.2', 'importo_netto' => 60]],
        'importo_totale' => 182,
    ], false, '182.00'],
    'mista con più righe senza IVA oltre soglia in somma' => [[
        'fornitore_regime_fiscale' => 'RF01',
        'righe' => [$taxedLine, ['natura' => 'N2.2', 'importo_netto' => 30], ['natura' => 'N4', 'importo_netto' => 47.48]],
        'importo_totale' => 199.48,
    ], true, '199.48'],
];
foreach ($stampCases as $case => [$overrides, $hasStamp, $total]) {
    $document = new DOMDocument();
    assertInvoiceXml($document->loadXML(buildFatturaElettronicaXml(array_replace($payload, $overrides))), "$case: XML non valido.");
    $xpath = new DOMXPath($document);
    $stampPath = '//DatiGeneraliDocumento/DatiBollo';
    assertInvoiceXml($xpath->evaluate("count($stampPath)") === ($hasStamp ? 1.0 : 0.0), "$case: presenza del bollo errata.");
    if ($hasStamp) {
        assertInvoiceXml($xpath->evaluate("string($stampPath/BolloVirtuale)") === 'SI', "$case: bollo virtuale non attivato.");
        assertInvoiceXml($xpath->evaluate("string($stampPath/ImportoBollo)") === '2.00', "$case: l'importo del bollo non è 2 euro.");
        assertInvoiceXml($xpath->evaluate("boolean($stampPath/following-sibling::ImportoTotaleDocumento/following-sibling::Causale)"), "$case: i campi del documento non rispettano l'ordine FatturaPA.");
    }
    assertInvoiceXml($xpath->evaluate("count(//Causale[contains(., 'D.M. 17/06/2014')])") === ($hasStamp ? 1.0 : 0.0), "$case: dicitura del bollo virtuale errata.");
    $stampIncluded = $hasStamp && (int)($overrides['bollo_addebitato'] ?? 0) !== 1;
    assertInvoiceXml($xpath->evaluate("count(//Causale[contains(., 'Compresa nel prezzo.')])") === ($stampIncluded ? 1.0 : 0.0), "$case: indicazione del bollo compreso nel prezzo errata.");
    assertInvoiceXml($xpath->evaluate('string(//ImportoTotaleDocumento)') === $total, "$case: totale documento modificato.");
    assertInvoiceXml($xpath->evaluate('string(//ImportoPagamento)') === $total, "$case: importo da pagare modificato.");
    if ($total === '100.00') {
        assertInvoiceXml($xpath->evaluate('count(//DettaglioLinee)') === 1.0
            && $xpath->evaluate('string(//DettaglioLinee/PrezzoUnitario)') === '100.00'
            && $xpath->evaluate('string(//DettaglioLinee/PrezzoTotale)') === '100.00'
            && $xpath->evaluate('string(//DettaglioLinee/AliquotaIVA)') === '0.00'
            && $xpath->evaluate('string(//DettaglioLinee/Natura)') === 'N2.2', "$case: la prestazione deve essere l'unica riga, senza IVA né supplemento.");
    }
}

echo "FatturaPA XML builder checks passed.\n";
