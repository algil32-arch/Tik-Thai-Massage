<?php

function invoiceNumberLockName(string $issueDate): string
{
    $year = substr($issueDate, 0, 4);
    if (preg_match('/^\d{4}$/', $year) !== 1) {
        throw new InvalidArgumentException('Anno fattura non valido.');
    }
    return 'thaitik_invoice_number_' . $year;
}

function acquireInvoiceNumberLock(PDO $pdo, string $issueDate): string
{
    $lockName = invoiceNumberLockName($issueDate);
    $stmt = $pdo->prepare('SELECT GET_LOCK(:lock_name, 10)');
    $stmt->execute([':lock_name' => $lockName]);
    if ((int)$stmt->fetchColumn() !== 1) {
        throw new RuntimeException('Impossibile riservare il progressivo fattura. Riprova.');
    }
    return $lockName;
}

function releaseInvoiceNumberLock(PDO $pdo, string $lockName): void
{
    $stmt = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
    $stmt->execute([':lock_name' => $lockName]);
}

/**
 * Numero fiscale nel formato "progressivo/anno" (es. 1/2027). Restituisce
 * anno e progressivo, oppure null se il testo non e un numero valido.
 * Riconosce anche il vecchio formato TS-AAAA-NNNNN e, se $allowArchived,
 * i numeri archiviati con suffisso -ANN-ID dopo un annullamento.
 */
function parseInvoiceNumber(string $number, bool $allowArchived = false): ?array
{
    $archived = $allowArchived ? '(?:$|-ANN-)' : '$';
    if (preg_match('/^([1-9]\d{0,4})\/(\d{4})' . $archived . '/', $number, $matches) === 1) {
        return ['year' => $matches[2], 'progressive' => (int)$matches[1]];
    }
    if (preg_match('/^TS-(\d{4})-(\d{5})' . $archived . '/', $number, $matches) === 1 && (int)$matches[2] > 0) {
        return ['year' => $matches[1], 'progressive' => (int)$matches[2]];
    }
    return null;
}

function formatInvoiceNumber(int $progressive, string $year): string
{
    if ($progressive < 1 || $progressive > 99999 || preg_match('/^\d{4}$/', $year) !== 1) {
        throw new InvalidArgumentException('Progressivo o anno fattura non validi.');
    }
    return $progressive . '/' . $year;
}

/**
 * Nome usato per i file PDF/XML: la barra del numero non e ammessa nei
 * percorsi, quindi 1/2027 diventa 1-2027.
 */
function invoiceFileStem(string $number): string
{
    $stem = str_replace('/', '-', $number);
    if (preg_match('/^[A-Za-z0-9-]+$/', $stem) !== 1) {
        throw new InvalidArgumentException('Numero fattura non utilizzabile come nome file.');
    }
    return $stem;
}

function invoiceNumberFilesExist(string $number): bool
{
    $pathBase = __DIR__ . '/documents/fatture/';
    $stem = invoiceFileStem($number);
    return is_file($pathBase . 'pdf/' . $stem . '.pdf')
        || is_file($pathBase . 'xml/' . $stem . '.xml')
        || is_file($pathBase . 'copie/' . $stem . '_copia_di_cortesia.pdf');
}

/**
 * Valida un numero scelto dall'amministratore: formato N/AAAA (accettato
 * anche il vecchio TS-AAAA-NNNNN) con anno uguale a quello di emissione.
 */
function normalizeChosenInvoiceNumber(string $number, string $issueDate): string
{
    $number = strtoupper(trim($number));
    $parsed = parseInvoiceNumber($number);
    if ($parsed === null) {
        throw new InvalidArgumentException('Inserisci un numero nel formato progressivo/anno, ad esempio 1/' . substr($issueDate, 0, 4) . '.');
    }
    if ($parsed['year'] !== substr($issueDate, 0, 4)) {
        throw new InvalidArgumentException('L’anno del numero fattura deve coincidere con l’anno della data di emissione.');
    }
    return $number;
}

function nextInvoiceNumber(PDO $pdo, string $issueDate): string
{
    $year = substr($issueDate, 0, 4);
    $stmt = $pdo->prepare(
        'SELECT numero_fattura FROM fatture
         WHERE numero_fattura LIKE :legacy_prefix OR numero_fattura LIKE :year_suffix'
    );
    $stmt->execute([':legacy_prefix' => 'TS-' . $year . '-%', ':year_suffix' => '%/' . $year . '%']);
    return nextInvoiceNumberFromExisting($stmt->fetchAll(PDO::FETCH_COLUMN), $issueDate);
}

function nextInvoiceNumberFromExisting(array $existingNumbers, string $issueDate): string
{
    $year = substr($issueDate, 0, 4);
    if (preg_match('/^\d{4}$/', $year) !== 1) {
        throw new InvalidArgumentException('Anno fattura non valido.');
    }
    $highest = 0;
    foreach ($existingNumbers as $number) {
        $parsed = parseInvoiceNumber((string)$number, true);
        if ($parsed !== null && $parsed['year'] === $year) {
            $highest = max($highest, $parsed['progressive']);
        }
    }

    do {
        if ($highest >= 99999) {
            throw new RuntimeException('Progressivo fattura annuale esaurito.');
        }
        $highest++;
        $candidate = formatInvoiceNumber($highest, $year);
    } while (invoiceNumberFilesExist($candidate));

    return $candidate;
}
