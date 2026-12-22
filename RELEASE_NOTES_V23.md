# Thai Tik Massage - Site Ver 23.0

## Rilascio

Versione: 23.0

Data: 2026-12-23

Aggiornamento rispetto a Site Ver 22.0.

## Novità

### Agenda

- In **Gestione agenda** si possono inserire giornate singole di calendario
  per ciascun centro, in aggiunta ai turni settimanali fissi. Non sono
  ammesse date passate né sovrapposizioni con altri orari dello stesso giorno.
- Le giornate singole sono usate per gli slot prenotabili, per la convalida
  delle prenotazioni e sono mostrate nella pagina di prenotazione e negli
  orari dei centri.

### Fatture dei voucher regalo

- In **Gestione fatture** la sezione «Fatture da voucher regalo pagati
  online» elenca i voucher pagati senza fattura; in **Gestione voucher** il
  pulsante «Compila fattura» apre la fattura manuale già compilata con i dati
  di fatturazione del cliente.
- La fattura è collegata al voucher (`[voucher:N]` nelle note) e un lock in
  transazione impedisce di creare due fatture per lo stesso voucher.

### Emissione e numerazione

- Le bozze (fatture manuali e da voucher) si emettono con il pulsante
  **Emetti fattura**: viene proposto il numero successivo dell'anno, che si
  può modificare, insieme alla data di emissione (non futura). L'emissione
  genera XML FatturaPA, PDF originale e copia di cortesia e porta la fattura
  allo stato `emessa`.
- Nuovo formato di numerazione `N/AAAA` (es. `1/2027`). Il progressivo
  prosegue dopo eventuali numeri `TS-AAAA-NNNNN` dello stesso anno; i file
  usano il trattino (`1-2027.pdf`, `1-2027.xml`). Il cambio numero delle
  fatture non ancora inviate allo SdI accetta il nuovo formato.
- Nell'XML, anche nel lotto esportato, le fatture di voucher e appuntamenti
  pagati online riportano `ModalitaPagamento` **MP08** (carta di pagamento)
  invece di MP05 (bonifico). Le fatture manuali senza pagamento online
  restano MP05.

## Pubblicazione su Aruba

Fare un backup di file e database. In phpMyAdmin reimportare
`backend-aruba-agenda.sql` (idempotente: crea la tabella
`orari_studio_date`). Per le fatture non servono migrazioni.

Caricare nella root del sito, nello stesso aggiornamento:

1. Nuovi: `fattura-emissione.php`, `voucher-invoice.php`.
2. Fatture: `fattura-numerazione.php`, `fattura-xml-builder.php`,
   `fatture-admin.php`, `fattura-manuale.php`, `fattura-da-pagamento.php`,
   `fattura-pa-generator.php`, `invoice-generator.php`, `vouchers-admin.php`.
3. Agenda: `booking-admin.php`, `booking-slots.php`,
   `php-booking-backend.php`, `prenota-massaggio.html`, `studio-hours.js`.

Non caricare test, fac-simile, documenti personali o backup. Il push su GitHub
non aggiorna il sito ospitato su Aruba né invia fatture allo SdI.

Per trasmettere le fatture: esportare il lotto, estrarre lo zip e caricare
solo i file `.xml` in Aruba con **Carica fattura** (non «Importa», che è per
fatture già inviate). Controllare `scarti.csv` prima del caricamento.

## Verifiche

```bash
for t in tests/*-test.php; do php "$t"; done
node --test tests/*.test.cjs
git diff --check
```

Le verifiche XML richiedono l'estensione PHP DOM. Il test SEO «all HTML
pages define a title and meta description» fallisce già prima di questo
rilascio. Dopo la pubblicazione, emettere una bozza di prova e controllare
nell'XML `Numero` nel formato `N/AAAA` e `<ModalitaPagamento>MP08</ModalitaPagamento>`
per i voucher pagati online, senza premere **Invia** durante il collaudo.
Verificare con il commercialista il formato di numerazione e la gestione di
eventuali fatture già trasmesse con MP05.
