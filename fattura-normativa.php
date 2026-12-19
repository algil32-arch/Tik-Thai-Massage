<?php

function invoiceVirtualStampNotice(float $amount): string
{
    return 'Imposta di bollo di ' . number_format($amount, 2, ',', '') . ' euro assolta in modo virtuale ai sensi del D.M. 17/06/2014.';
}

/**
 * 'causale' entries are XML-safe (Latin-1, max 200 characters each).
 *
 * @return array{reference: string, draft: string, pdf: list<string>, causale: list<string>}
 */
function invoiceForfettarioNotices(string $documentDate): array
{
    if ($documentDate >= '2027-01-01') {
        $regime = 'Operazione effettuata in regime forfetario ai sensi degli artt. da 232 a 243 del D.Lgs. 117/2026 e dell’art. 157 del D.Lgs. 10/2026.';
        $vat = 'Operazione senza applicazione dell’IVA ai sensi dell’art. 234, comma 1, lett. a), D.Lgs. 117/2026.';
        $withholding = 'Compenso non soggetto a ritenuta d’acconto ai sensi dell’art. 235, comma 4, D.Lgs. 117/2026.';
        $sentences = [$regime, $vat, $withholding];

        return [
            'reference' => 'Non soggetto - artt. 232-243 D.Lgs. 117/2026 e art. 157 D.Lgs. 10/2026',
            'draft' => implode(' ', $sentences),
            'pdf' => $sentences,
            'causale' => array_map(static fn(string $text): string => str_replace('’', "'", $text), $sentences),
        ];
    }

    return [
        'reference' => 'L. 190/2014, art. 1, commi 54-89',
        'causale' => [
            "Operazione senza applicazione dell'IVA effettuata ai sensi dell'art. 1, commi da 54 a 89, L. 190/2014.",
            "Prestazione non soggetta a ritenuta d'acconto ai sensi dell'art. 1, comma 67, L. 190/2014.",
        ],
        'draft' => 'Operazione effettuata ai sensi dell’articolo 1, commi da 54 a 89, della Legge n. 190 del 2014 così come modificato dalla Legge n. 208 del 2015 e dalla Legge n. 145 del 2018. Prestazione non soggetta a ritenuta d’acconto ai sensi del comma 67 della citata Legge n. 190 del 2014.',
        'pdf' => [
            'Operazione senza applicazione dell’IVA, effettuata ai sensi dell’articolo 1, commi da 54 a 89, L. n. 190 del 2014',
            'così come modificato dalla L. n. 208 del 2015 e dalla L. n. 145 del 2018',
        ],
    ];
}
