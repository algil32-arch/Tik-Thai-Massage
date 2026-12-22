<?php
require_once dirname(__DIR__) . '/voucher-invoice.php';

$checks = 0;
function checkVoucherInvoice(string $label, $expected, $actual): void
{
    global $checks;
    if ($expected !== $actual) {
        throw new RuntimeException($label . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual));
    }
    $checks++;
}

$voucher = [
    'id' => 7,
    'id_studio' => 2,
    'service_name' => 'Massaggio Thai tradizionale',
    'duration_minutes' => 60,
    'recipient_name' => 'Anna Bianchi',
    'total_sessions' => 3,
    'amount' => '170.00',
    'voucher_code' => 'TTM-ABC123',
    'transaction_id' => 'tx-99',
    'paid_at' => '2026-12-20 18:45:00',
    'customer_data' => json_encode([
        'name' => 'Mario De Rossi', 'email' => 'mario@example.com', 'phone' => '333 1234567',
        'customer_type' => 'privato', 'ragione_sociale' => '', 'codice_fiscale' => 'drsmra80a01h501u',
        'partita_iva' => '', 'codice_destinatario' => '', 'pec' => '',
        'indirizzo' => 'Via Roma 1', 'citta' => 'Roma', 'cap' => '00136',
    ]),
];

$private = voucherInvoicePrefill($voucher);
checkVoucherInvoice('Private buyer type', 'privato', $private['tipo_cliente']);
checkVoucherInvoice('First word is the first name', 'Mario', $private['nome']);
checkVoucherInvoice('Remaining words are the surname', 'De Rossi', $private['cognome']);
checkVoucherInvoice('Tax code uppercased', 'DRSMRA80A01H501U', $private['codice_fiscale']);
checkVoucherInvoice('Rome postal code infers province', 'RM', $private['provincia']);
checkVoucherInvoice('Studio of the voucher', '2', $private['studio_id']);
checkVoucherInvoice('Payment and service date from payment', ['2026-12-20', '2026-12-20'],
    [$private['data_pagamento'], $private['data_prestazione']]);
checkVoucherInvoice('Amount paid online', '170.00', $private['imponibile']);
checkVoucherInvoice('Description identifies voucher and sessions',
    'Voucher regalo TTM-ABC123 - Massaggio Thai tradizionale 60 min - 3 sedute', $private['descrizione']);
checkVoucherInvoice('Note keeps the SumUp transaction', true, str_contains($private['note'], 'transazione tx-99'));

$voucher['total_sessions'] = 1;
$voucher['customer_data'] = json_encode([
    'name' => 'Laura Verdi', 'email' => 'amministrazione@example.com', 'phone' => '',
    'customer_type' => 'azienda', 'ragione_sociale' => 'Benessere Srl', 'codice_fiscale' => '',
    'partita_iva' => '12345678901', 'codice_destinatario' => 'abc1234', 'pec' => '',
    'indirizzo' => 'Corso Italia 5', 'citta' => 'Milano', 'cap' => '20122',
]);
$company = voucherInvoicePrefill($voucher);
checkVoucherInvoice('Company buyer data', ['azienda', 'Benessere Srl', '12345678901', 'ABC1234'],
    [$company['tipo_cliente'], $company['ragione_sociale'], $company['partita_iva'], $company['codice_destinatario']]);
checkVoucherInvoice('Province left to the admin outside Rome', '', $company['provincia']);
checkVoucherInvoice('Singular session label', true, str_ends_with($company['descrizione'], '1 seduta'));
checkVoucherInvoice('Reference used to link the invoice', '[voucher:7]', voucherInvoiceReference(7));

final class VoucherLockStatement extends PDOStatement
{
    public function __construct(private mixed $value) {}
    public function execute(?array $params = null): bool { return true; }
    public function fetchColumn(int $column = 0): mixed { return $this->value; }
}

final class VoucherLockPdo extends PDO
{
    public array $queries = [];
    public function __construct(private mixed $lockedVoucher, private mixed $existingInvoice, private bool $transaction = true) {}
    public function inTransaction(): bool { return $this->transaction; }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = preg_replace('/\s+/', ' ', trim($query));
        return new VoucherLockStatement(str_contains($query, 'gift_vouchers') ? $this->lockedVoucher : $this->existingInvoice);
    }
}

$lockPdo = new VoucherLockPdo(7, false);
checkVoucherInvoice('Free voucher can be invoiced', null, voucherInvoiceLockForCreation($lockPdo, 7));
checkVoucherInvoice('Voucher row is locked before checking invoices', [true, true],
    [str_contains($lockPdo->queries[0], 'gift_vouchers') && str_ends_with($lockPdo->queries[0], 'FOR UPDATE'),
     str_contains($lockPdo->queries[1], 'fatture') && str_ends_with($lockPdo->queries[1], 'LOCK IN SHARE MODE')]);
checkVoucherInvoice('Invoice committed by a concurrent save blocks the second one',
    'Esiste già una fattura per questo voucher: BOZZA-2026-00012.',
    voucherInvoiceLockForCreation(new VoucherLockPdo(7, 'BOZZA-2026-00012'), 7));
checkVoucherInvoice('Voucher no longer paid online is rejected', 'Il voucher selezionato non risulta pagato online.',
    voucherInvoiceLockForCreation(new VoucherLockPdo(false, false), 7));
try {
    voucherInvoiceLockForCreation(new VoucherLockPdo(7, false, false), 7);
    checkVoucherInvoice('Lock outside a transaction is refused', true, false);
} catch (LogicException) {
    checkVoucherInvoice('Lock outside a transaction is refused', true, true);
}

echo $checks . " voucher invoice checks passed.\n";
