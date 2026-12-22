<?php

require_once dirname(__DIR__) . '/fattura-numerazione.php';

function assertInvoiceNumber(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

assertInvoiceNumber(
    nextInvoiceNumberFromExisting(['TS-2026-00001', 'TS-2026-00003', 'BOZZA-2026-00004'], '2026-10-15') === '4/2026',
    'Il nuovo progressivo non continua dopo il numero massimo dello stesso anno.'
);
assertInvoiceNumber(
    nextInvoiceNumberFromExisting(['TS-2025-00012', 'TS-2026-00002', 'TS-2026-00008-ANN-3'], '2026-10-15') === '9/2026',
    'Sono stati considerati numeri di un altro anno oppure è stato riutilizzato un progressivo archiviato.'
);
assertInvoiceNumber(
    nextInvoiceNumberFromExisting([], '2027-01-01') === '1/2027',
    'Il progressivo non riparte da 1 per un anno senza fatture.'
);

assertInvoiceNumber(
    nextInvoiceNumberFromExisting(['TS-2027-00003', '5/2027', '7/2026', '12/2027-ANN-4'], '2027-03-01') === '13/2027',
    'Il progressivo non considera insieme il vecchio formato TS e il nuovo N/AAAA.'
);
assertInvoiceNumber(parseInvoiceNumber('01/2027') === null, 'Un progressivo con zeri iniziali è stato accettato.');
assertInvoiceNumber(invoiceFileStem('1/2027') === '1-2027', 'Il nome file non sostituisce la barra.');
assertInvoiceNumber(
    normalizeChosenInvoiceNumber(' 3/2027 ', '2027-05-10') === '3/2027',
    'Un numero scelto valido non è stato accettato.'
);
foreach (['3/2026', 'abc', '0/2027'] as $badNumber) {
    try {
        normalizeChosenInvoiceNumber($badNumber, '2027-05-10');
        throw new RuntimeException('Numero scelto non valido accettato: ' . $badNumber);
    } catch (InvalidArgumentException) {
    }
}

try {
    nextInvoiceNumberFromExisting([], 'invalid');
    throw new RuntimeException('Una data di emissione non valida è stata accettata.');
} catch (InvalidArgumentException) {
}

echo "Invoice numbering checks passed.\n";
