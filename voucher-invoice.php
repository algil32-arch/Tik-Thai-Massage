<?php

final class VoucherInvoiceConflict extends RuntimeException
{
}

function voucherInvoiceReference(int $voucherId): string
{
    return '[voucher:' . $voucherId . ']';
}

/**
 * Voucher regalo pagato online e non ancora collegato a una fattura attiva.
 * Restituisce null se il voucher non e fatturabile da questo flusso.
 */
function voucherInvoiceSource(PDO $pdo, int $voucherId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT gv.id, gv.id_studio, gv.service_name, gv.duration_minutes, gv.recipient_name,
                gv.total_sessions, gv.amount, gv.customer_data, gv.voucher_code, gv.transaction_id, gv.paid_at
         FROM gift_vouchers gv
         WHERE gv.id = :id AND gv.status = 'paid' AND gv.source = 'online' AND gv.paid_at IS NOT NULL
         LIMIT 1"
    );
    $stmt->execute([':id' => $voucherId]);
    $voucher = $stmt->fetch();
    return $voucher ?: null;
}

function voucherInvoiceExisting(PDO $pdo, int $voucherId): ?string
{
    $stmt = $pdo->prepare(
        "SELECT numero_fattura FROM fatture
         WHERE note LIKE :reference AND stato <> 'annullata'
         LIMIT 1"
    );
    $stmt->execute([':reference' => '%' . voucherInvoiceReference($voucherId) . '%']);
    $number = $stmt->fetchColumn();
    return $number === false ? null : (string)$number;
}

/**
 * Da chiamare dentro la transazione che crea la bozza, prima di ogni altra
 * lettura: blocca la riga del voucher (FOR UPDATE) cosi' due salvataggi
 * concorrenti dello stesso voucher vengono serializzati, poi ricontrolla con
 * una lettura bloccante (dati gia' committati) che non esista una fattura
 * attiva. Restituisce un messaggio di errore oppure null se si puo' procedere.
 */
function voucherInvoiceLockForCreation(PDO $pdo, int $voucherId): ?string
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('voucherInvoiceLockForCreation richiede una transazione attiva.');
    }
    $lock = $pdo->prepare(
        "SELECT id FROM gift_vouchers
         WHERE id = :id AND status = 'paid' AND source = 'online' AND paid_at IS NOT NULL
         FOR UPDATE"
    );
    $lock->execute([':id' => $voucherId]);
    if ($lock->fetchColumn() === false) {
        return 'Il voucher selezionato non risulta pagato online.';
    }

    $existing = $pdo->prepare(
        "SELECT numero_fattura FROM fatture
         WHERE note LIKE :reference AND stato <> 'annullata'
         LIMIT 1
         LOCK IN SHARE MODE"
    );
    $existing->execute([':reference' => '%' . voucherInvoiceReference($voucherId) . '%']);
    $number = $existing->fetchColumn();
    return $number === false ? null : 'Esiste già una fattura per questo voucher: ' . $number . '.';
}

/**
 * Campi del form di fattura manuale ricavati dai dati inseriti
 * dall'acquirente al momento del pagamento online del voucher.
 */
function voucherInvoicePrefill(array $voucher): array
{
    $customer = json_decode((string)$voucher['customer_data'], true, 512, JSON_THROW_ON_ERROR);
    $text = static fn(string $key): string => trim((string)($customer[$key] ?? ''));
    $nameParts = preg_split('/\s+/u', $text('name'), 2) ?: [];
    $postalCode = $text('cap');
    $paidDate = (new DateTimeImmutable((string)$voucher['paid_at']))->format('Y-m-d');
    $sessions = (int)$voucher['total_sessions'];

    $description = sprintf(
        'Voucher regalo %s - %s %d min - %d %s',
        (string)$voucher['voucher_code'],
        (string)$voucher['service_name'],
        (int)$voucher['duration_minutes'],
        $sessions,
        $sessions === 1 ? 'seduta' : 'sedute'
    );
    $transaction = trim((string)($voucher['transaction_id'] ?? ''));

    return [
        'tipo_cliente' => $text('customer_type') === 'azienda' ? 'azienda' : 'privato',
        'nome' => (string)($nameParts[0] ?? ''),
        'cognome' => (string)($nameParts[1] ?? ''),
        'ragione_sociale' => $text('ragione_sociale'),
        'email' => $text('email'),
        'telefono' => $text('phone'),
        'codice_fiscale' => strtoupper($text('codice_fiscale')),
        'partita_iva' => $text('partita_iva'),
        'codice_destinatario' => strtoupper($text('codice_destinatario')),
        'pec' => $text('pec'),
        'indirizzo' => $text('indirizzo'),
        'citta' => $text('citta'),
        // Il form voucher non chiede la provincia: i CAP 00xxx sono tutti in provincia di Roma.
        'provincia' => preg_match('/^00\d{3}$/', $postalCode) === 1 ? 'RM' : '',
        'cap' => $postalCode,
        'studio_id' => (string)(int)$voucher['id_studio'],
        'data_pagamento' => $paidDate,
        'data_prestazione' => $paidDate,
        'descrizione' => preg_match('/^.{0,255}/us', $description, $match) === 1 ? $match[0] : '',
        'imponibile' => number_format((float)$voucher['amount'], 2, '.', ''),
        'applica_rivalsa' => '0',
        'note' => 'Acquisto voucher regalo ' . (string)$voucher['voucher_code']
            . ' per ' . (string)$voucher['recipient_name']
            . ', pagato online con carta (SumUp' . ($transaction !== '' ? ', transazione ' . $transaction : '') . ').',
    ];
}
