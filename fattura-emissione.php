<?php

require_once __DIR__ . '/fattura-xml-builder.php';
require_once __DIR__ . '/fattura-cortesia-renderer.php';
require_once __DIR__ . '/fattura-numerazione.php';

final class InvoiceEmissionError extends RuntimeException
{
}

/**
 * Dati per XML FatturaPA e PDF di una bozza da emettere con numero e data
 * definitivi. $invoice e la riga di fatture con i campi cliente_* e
 * fornitore_* gia uniti; $lines sono le righe_fattura.
 */
function draftEmissionData(array $invoice, array $lines, string $number, string $issueDate): array
{
    $paymentMode = feInvoicePaymentMode(['note' => (string)($invoice['note'] ?? '')]);
    $nature = trim((string)($invoice['natura_iva'] ?? ''));
    $rows = array_map(static fn(array $line): array => [
        'descrizione' => (string)$line['descrizione'],
        'quantita' => (float)$line['quantita'],
        'prezzo_unitario' => (float)$line['prezzo_unitario'],
        'importo_netto' => (float)$line['importo_netto'],
        'iva_percentuale' => (float)$line['iva_percentuale'],
        'importo_iva' => (float)$line['importo_iva'],
        'natura' => (float)$line['iva_percentuale'] == 0.0 ? $nature : '',
    ], $lines);

    $data = [];
    foreach ([
        'cliente_nome', 'cliente_cognome', 'cliente_ragione_sociale', 'cliente_cf', 'cliente_piva',
        'cliente_codice_destinatario', 'cliente_pec', 'cliente_indirizzo', 'cliente_citta',
        'cliente_provincia', 'cliente_cap', 'fornitore_nome', 'fornitore_cognome',
        'fornitore_ragione_sociale', 'fornitore_piva', 'fornitore_cf', 'fornitore_email',
        'fornitore_indirizzo', 'fornitore_citta', 'fornitore_provincia', 'fornitore_cap',
        'fornitore_regime_fiscale', 'tipo_documento', 'natura_iva',
    ] as $field) {
        $data[$field] = (string)($invoice[$field] ?? '');
    }
    foreach (['bollo_virtuale', 'bollo_addebitato'] as $field) {
        $data[$field] = (int)($invoice[$field] ?? 0);
    }
    foreach (['importo_bollo', 'importo_netto', 'iva_totale', 'importo_totale'] as $field) {
        $data[$field] = (float)($invoice[$field] ?? 0);
    }

    return array_merge($data, [
        'id' => (int)$invoice['id'],
        'numero_fattura' => $number,
        'data_emissione' => $issueDate,
        'data_scadenza' => '',
        'righe' => $rows,
        'iva_percentuale' => (float)($rows[0]['iva_percentuale'] ?? 0),
        'modalita_pagamento' => $paymentMode,
        'modalita_pagamento_label' => feInvoicePaymentLabel($paymentMode),
    ]);
}

/**
 * Emette una bozza: assegna il numero scelto, genera XML FatturaPA, PDF
 * originale e copia di cortesia e porta la fattura allo stato "emessa".
 * Va chiamata dentro una transazione e con il lock di numerazione dell'anno.
 */
function emitDraftInvoice(PDO $pdo, int $invoiceId, string $chosenNumber, string $issueDate): string
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('emitDraftInvoice richiede una transazione attiva.');
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $issueDate);
    if (!$date || $date->format('Y-m-d') !== $issueDate || $date > new DateTimeImmutable('today')) {
        throw new InvoiceEmissionError('Data di emissione non valida o futura.');
    }
    try {
        $number = normalizeChosenInvoiceNumber($chosenNumber, $issueDate);
    } catch (InvalidArgumentException $exception) {
        throw new InvoiceEmissionError($exception->getMessage());
    }

    $invoiceStmt = $pdo->prepare(
        "SELECT f.id, f.stato, f.tipo_documento, f.natura_iva, f.bollo_virtuale, f.bollo_addebitato,
                f.importo_bollo, f.importo_netto, f.iva_totale, f.importo_totale, f.note,
                c.nome AS cliente_nome, c.cognome AS cliente_cognome, c.ragione_sociale AS cliente_ragione_sociale,
                c.codice_fiscale AS cliente_cf, c.partita_iva AS cliente_piva,
                c.codice_destinatario AS cliente_codice_destinatario, c.pec AS cliente_pec,
                c.indirizzo AS cliente_indirizzo, c.citta AS cliente_citta,
                c.provincia AS cliente_provincia, c.cap AS cliente_cap,
                p.nome AS fornitore_nome, p.cognome AS fornitore_cognome,
                p.ragione_sociale AS fornitore_ragione_sociale, p.partita_iva AS fornitore_piva,
                p.codice_fiscale AS fornitore_cf, p.email AS fornitore_email,
                p.indirizzo AS fornitore_indirizzo, p.citta AS fornitore_citta,
                p.provincia AS fornitore_provincia, p.cap AS fornitore_cap,
                p.regime_fiscale AS fornitore_regime_fiscale
         FROM fatture f
         LEFT JOIN clienti c ON c.id = f.id_cliente
         LEFT JOIN professionisti p ON p.id = f.id_professionista
         WHERE f.id = :id
         FOR UPDATE"
    );
    $invoiceStmt->execute([':id' => $invoiceId]);
    $invoice = $invoiceStmt->fetch();
    if (!$invoice) {
        throw new InvoiceEmissionError('Fattura non trovata.');
    }
    if ((string)$invoice['stato'] !== 'bozza') {
        throw new InvoiceEmissionError('Solo le bozze possono essere emesse.');
    }

    $duplicateStmt = $pdo->prepare('SELECT COUNT(*) FROM fatture WHERE numero_fattura = :number AND id <> :id');
    $duplicateStmt->execute([':number' => $number, ':id' => $invoiceId]);
    if ((int)$duplicateStmt->fetchColumn() > 0 || invoiceNumberFilesExist($number)) {
        throw new InvoiceEmissionError('Il numero ' . $number . ' è già in uso.');
    }

    $linesStmt = $pdo->prepare(
        'SELECT descrizione, quantita, prezzo_unitario, iva_percentuale, importo_netto, importo_iva
         FROM righe_fattura WHERE id_fattura = :id ORDER BY id'
    );
    $linesStmt->execute([':id' => $invoiceId]);
    $lines = $linesStmt->fetchAll();
    if ($lines === []) {
        throw new InvoiceEmissionError('La bozza non ha righe: impossibile emetterla.');
    }

    $data = draftEmissionData($invoice, $lines, $number, $issueDate);
    try {
        $xml = buildFatturaElettronicaXml($data);
    } catch (InvalidArgumentException $exception) {
        throw new InvoiceEmissionError('Dati fiscali incompleti: ' . $exception->getMessage());
    }
    $pdfData = array_merge($data, ['modalita_pagamento' => $data['modalita_pagamento_label']]);
    $stem = invoiceFileStem($number);
    $files = [
        'originale' => ['documents/fatture/pdf/' . $stem . '.pdf', renderInvoiceCourtesyPdf($number, $pdfData)],
        'copia_di_cortesia' => ['documents/fatture/copie/' . $stem . '_copia_di_cortesia.pdf', renderInvoiceCourtesyPdf($number, $pdfData, true)],
        'xml' => ['documents/fatture/xml/' . $stem . '.xml', $xml],
    ];

    $written = [];
    try {
        foreach ($files as [$relativePath, $contents]) {
            $directory = dirname(__DIR__ . '/' . $relativePath);
            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new InvoiceEmissionError('Impossibile creare la cartella dei documenti fattura.');
            }
            if ($contents === '' || file_put_contents(__DIR__ . '/' . $relativePath, $contents) === false) {
                throw new InvoiceEmissionError('Impossibile salvare i documenti della fattura.');
            }
            $written[] = __DIR__ . '/' . $relativePath;
        }

        $pdo->prepare(
            "UPDATE fatture
             SET numero_fattura = :number, data_emissione = :issue_date, stato = 'emessa',
                 pdf_path = :pdf, xml_path = :xml
             WHERE id = :id"
        )->execute([
            ':number' => $number,
            ':issue_date' => $issueDate,
            ':pdf' => $files['originale'][0],
            ':xml' => $files['xml'][0],
            ':id' => $invoiceId,
        ]);
        $pdo->prepare('DELETE FROM documenti_fattura WHERE id_fattura = :id')->execute([':id' => $invoiceId]);
        $insertDocument = $pdo->prepare(
            'INSERT INTO documenti_fattura (id_fattura, tipo_documento, path_file, created_at)
             VALUES (:id, :type, :path, NOW())'
        );
        foreach ($files as $type => [$relativePath]) {
            $insertDocument->execute([':id' => $invoiceId, ':type' => $type, ':path' => $relativePath]);
        }
    } catch (Throwable $exception) {
        foreach ($written as $path) {
            if (is_file($path) && !unlink($path)) {
                error_log('Could not remove incomplete invoice file after emission failure: ' . $path);
            }
        }
        throw $exception;
    }

    return $number;
}
