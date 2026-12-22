<?php

require_once dirname(__DIR__) . '/fattura-emissione.php';

function assertEmission(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$draft = [
    'id' => 7,
    'stato' => 'bozza',
    'tipo_documento' => 'TD01',
    'natura_iva' => 'N2.2',
    'bollo_virtuale' => 1,
    'bollo_addebitato' => 0,
    'importo_bollo' => 2,
    'importo_netto' => 80,
    'iva_totale' => 0,
    'importo_totale' => 80,
    'note' => 'Voucher regalo [voucher:12]',
    'cliente_nome' => 'Anna',
    'cliente_cognome' => 'Rossi',
    'cliente_cf' => 'RSSNNA80A41H501U',
    'cliente_indirizzo' => 'Via Garibaldi 4',
    'cliente_cap' => '20100',
    'cliente_citta' => 'Milano',
    'cliente_provincia' => 'MI',
    'fornitore_nome' => 'Tik',
    'fornitore_cognome' => 'Thai',
    'fornitore_piva' => '12345678901',
    'fornitore_regime_fiscale' => 'RF19',
    'fornitore_indirizzo' => 'Via Roma 10',
    'fornitore_cap' => '00185',
    'fornitore_citta' => 'Roma',
    'fornitore_provincia' => 'RM',
];
$lines = [[
    'descrizione' => 'Voucher regalo massaggio',
    'quantita' => 1,
    'prezzo_unitario' => 80,
    'iva_percentuale' => 0,
    'importo_netto' => 80,
    'importo_iva' => 0,
]];

$data = draftEmissionData($draft, $lines, '1/2027', '2027-01-05');
assertEmission($data['modalita_pagamento'] === 'MP08', 'Il voucher pagato con carta online non usa MP08.');
assertEmission(
    draftEmissionData(array_merge($draft, ['note' => '']), $lines, '1/2027', '2027-01-05')['modalita_pagamento'] === 'MP05',
    'Una bozza manuale non mantiene MP05.'
);

$xmlChecked = class_exists(DOMDocument::class);
if ($xmlChecked) {
    $xpath = new DOMXPath((function (string $xml): DOMDocument {
        $document = new DOMDocument();
        assertEmission($document->loadXML($xml), 'L’XML della bozza emessa non è valido.');
        return $document;
    })(buildFatturaElettronicaXml($data)));
    assertEmission($xpath->evaluate('string(//DatiGeneraliDocumento/Numero)') === '1/2027', 'Il numero scelto non è nell’XML.');
    assertEmission($xpath->evaluate('string(//DatiGeneraliDocumento/Data)') === '2027-01-05', 'La data di emissione non è nell’XML.');
    assertEmission($xpath->evaluate('string(//DettaglioPagamento/ModalitaPagamento)') === 'MP08', 'La modalità di pagamento XML non è MP08.');
    assertEmission($xpath->evaluate('string(//DettaglioLinee/Natura)') === 'N2.2', 'La natura IVA della riga non è stata riportata.');
}

final class EmissionFakeStatement extends PDOStatement
{
    public function __construct(private readonly mixed $result)
    {
    }

    public function execute(?array $params = null): bool
    {
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->result;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->result;
    }
}

final class EmissionFakePdo extends PDO
{
    public function __construct(private readonly array $invoice, private readonly int $duplicates)
    {
    }

    public function inTransaction(): bool
    {
        return true;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_contains($query, 'COUNT(*)')) {
            return new EmissionFakeStatement($this->duplicates);
        }
        if (str_contains($query, 'FOR UPDATE')) {
            return new EmissionFakeStatement($this->invoice);
        }
        throw new RuntimeException('Query inattesa: nessun documento deve essere generato in questo test.');
    }
}

$today = date('Y-m-d');
$todayNumber = '1/' . substr($today, 0, 4);
foreach ([
    'bozza già emessa' => [new EmissionFakePdo(array_merge($draft, ['stato' => 'emessa']), 0), $todayNumber, $today],
    'numero duplicato' => [new EmissionFakePdo($draft, 1), $todayNumber, $today],
    'anno diverso' => [new EmissionFakePdo($draft, 0), '1/1999', $today],
    'data futura' => [new EmissionFakePdo($draft, 0), '1/2999', '2999-01-01'],
] as $case => [$pdo, $number, $date]) {
    try {
        emitDraftInvoice($pdo, 7, $number, $date);
        throw new RuntimeException('Emissione non bloccata: ' . $case);
    } catch (InvoiceEmissionError) {
    }
}

echo $xmlChecked
    ? "Invoice emission checks passed.\n"
    : "Invoice emission checks passed; XML assertions skipped because the PHP DOM extension is unavailable.\n";
