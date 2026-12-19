# Thai Tik Massage - Site Ver 22.0

## Rilascio

Versione: 22.0

Data: 2026-12-20

Aggiornamento rispetto a Site Ver 21.0.

## Novità

- Le nuove fatture includono il bollo nel prezzo della prestazione, senza
  supplementi. L'XML espone il bollo virtuale di 2,00 euro e la relativa
  causale solo se la somma delle righe rilevanti supera 77,47 euro. La copia
  PDF riporta l'assolvimento virtuale e precisa che il bollo è compreso
  quando non addebitato a parte.
- Le fatture `RF19` datate dal 1° gennaio 2027 usano le nuove diciture
  fiscali nell'XML, nelle bozze e nel PDF. I documenti con data precedente
  mantengono i riferimenti alla L. 190/2014. Il tracciato `FPR12` e la natura
  `N2.2` restano invariati; ogni causale XML è separata e resta entro 200
  caratteri.
- L'export XML riporta Aruba PEC come `IdTrasmittente`. Il nome del file
  esportato usa il formato `IT01879020517_<progressivo>.xml`, con lo stesso
  progressivo alfanumerico riportato in `ProgressivoInvio`.
- Il generatore verifica indirizzo, CAP, comune e provincia del
  professionista senza sostituirli con segnaposto. Nell'export a lotti i
  motivi di scarto sono riportati in `scarti.csv`.

## Pubblicazione su Aruba

Fare un backup dei file e verificare nel database **del sito** che il
profilo del professionista abbia la sede fiscale corretta. Non servono
nuove migrazioni se il database di fatturazione è già in uso.

Caricare nella root del sito, nello stesso aggiornamento:

1. `fattura-normativa.php` (nuovo, da caricare per primo).
2. `fattura-xml-builder.php` e `fattura-cortesia-renderer.php`.
3. `fattura-da-pagamento.php`, `fattura-manuale.php` e `fatture-export-lotto.php`.

Non caricare test, fac-simile, documenti personali o backup. Il push su GitHub
non aggiorna il sito ospitato su Aruba né invia fatture allo SdI.

## Verifiche

```bash
php tests/fattura-xml-builder-test.php
php tests/invoice-renderer-test.php
php tests/admin-auth-test.php
git diff --check
```

Il test XML richiede l'estensione PHP DOM. Per il collaudo, verificare che un
trattamento da 60,00 euro o da 77,47 euro non riporti né `DatiBollo` né la
causale sul bollo; a 77,48 euro e a 100,00 euro il bollo è di 2,00 euro e il
totale non cambia. Verificare anche la corrispondenza tra nome file e
`ProgressivoInvio` e che la copia PDF non mostri un supplemento.

Sul pannello Fatturazione Elettronica Aruba verificare l'export di una
fattura reale non ancora trasmessa, senza premere **Invia** durante il
collaudo. Non caricare fac-simile e non reinviare fatture già trasmesse:
un nuovo export può assegnare un `ProgressivoInvio` diverso, ma non modifica
i file già prodotti o inviati.
