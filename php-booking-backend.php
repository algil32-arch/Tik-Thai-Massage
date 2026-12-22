<?php
/**
 * Booking backend for Aruba hosting
 * Handles booking requests with a MySQL database and supports a future admin dashboard.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
date_default_timezone_set('Europe/Rome');
require_once __DIR__ . '/app-config.php';
require_once __DIR__ . '/booking-mailer.php';
require_once __DIR__ . '/booking-slots.php';
require_once __DIR__ . '/sumup-client.php';
require_once __DIR__ . '/sumup-intents.php';
require_once __DIR__ . '/booking-voucher.php';

function apiResponse(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    $pdo = dbConnection();
} catch (Throwable $e) {
    apiResponse(500, [
        'success' => false,
        'message' => 'Database connection failed.',
    ]);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $mode = $_GET['mode'] ?? 'status';

    if ($mode === 'catalog') {
        $studios = $pdo->query('SELECT id, nome, indirizzo, citta, cap FROM studi WHERE attivo = 1 ORDER BY nome')->fetchAll();
        $services = $pdo->query(
            'SELECT id, id_studio, nome, durata_minuti, prezzo
             FROM servizi WHERE attivo = 1 ORDER BY id_studio, nome, durata_minuti'
        )->fetchAll();
        apiResponse(200, ['success' => true, 'studios' => $studios, 'services' => $services]);
    }

    if ($mode === 'hours') {
        $studios = $pdo->query('SELECT id, nome FROM studi WHERE attivo = 1 ORDER BY nome')->fetchAll();
        $hoursRows = $pdo->query(
            'SELECT id_studio, giorno_settimana, ora_inizio, ora_fine
             FROM orari_studio WHERE attivo = 1
             ORDER BY id_studio, giorno_settimana, ora_inizio'
        )->fetchAll();

        $hoursByStudio = [];
        foreach ($hoursRows as $hoursRow) {
            $hoursByStudio[(int)$hoursRow['id_studio']][] = [
                'weekday' => (int)$hoursRow['giorno_settimana'],
                'start' => substr((string)$hoursRow['ora_inizio'], 0, 5),
                'end' => substr((string)$hoursRow['ora_fine'], 0, 5),
            ];
        }

        $datesByStudio = [];
        try {
            $dateRows = $pdo->query(
                'SELECT id_studio, data_giorno, ora_inizio, ora_fine
                 FROM orari_studio_date WHERE attivo = 1 AND data_giorno >= CURDATE()
                 ORDER BY id_studio, data_giorno, ora_inizio'
            )->fetchAll();
            foreach ($dateRows as $dateRow) {
                $datesByStudio[(int)$dateRow['id_studio']][] = [
                    'date' => (string)$dateRow['data_giorno'],
                    'start' => substr((string)$dateRow['ora_inizio'], 0, 5),
                    'end' => substr((string)$dateRow['ora_fine'], 0, 5),
                ];
            }
        } catch (PDOException $e) {
            $datesByStudio = [];
        }

        foreach ($studios as $studioIndex => $studio) {
            $studios[$studioIndex]['hours'] = $hoursByStudio[(int)$studio['id']] ?? [];
            $studios[$studioIndex]['dates'] = $datesByStudio[(int)$studio['id']] ?? [];
        }

        apiResponse(200, ['success' => true, 'studios' => $studios]);
    }

    if ($mode === 'slots') {
        $studioId = (int)($_GET['studio_id'] ?? 0);
        $serviceId = (int)($_GET['service_id'] ?? 0);
        $date = (string)($_GET['date'] ?? '');
        $dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        if ($studioId < 1 || $serviceId < 0 || !$dateObject || $dateObject->format('Y-m-d') !== $date) {
            apiResponse(400, ['success' => false, 'message' => 'Studio e data validi sono obbligatori.']);
        }

        $studioStmt = $pdo->prepare(
            'SELECT id_professionista FROM studi WHERE id = :studio AND attivo = 1 LIMIT 1'
        );
        $studioStmt->execute([':studio' => $studioId]);
        $studio = $studioStmt->fetch();
        if (!$studio) {
            apiResponse(404, ['success' => false, 'message' => 'Studio non trovato.']);
        }
        $professionalId = (int)$studio['id_professionista'];

        $durationMinutes = BOOKING_MIN_TREATMENT_MINUTES;
        if ($serviceId > 0) {
            $serviceStmt = $pdo->prepare(
                'SELECT durata_minuti FROM servizi WHERE id = :service AND id_studio = :studio AND attivo = 1 LIMIT 1'
            );
            $serviceStmt->execute([':service' => $serviceId, ':studio' => $studioId]);
            $service = $serviceStmt->fetch();
            if (!$service) {
                apiResponse(404, ['success' => false, 'message' => 'Servizio non trovato per lo studio selezionato.']);
            }
            $durationMinutes = (int)$service['durata_minuti'];
        }

        expireSumUpPaymentIntents($pdo, $professionalId, $date);

        $scheduleRows = studioSchedulesForDate($pdo, $studioId, $date);

        $appointmentsStmt = $pdo->prepare(
            "SELECT ora_inizio, ora_fine FROM appuntamenti
             WHERE id_professionista = :professionista AND data_appuntamento = :date
               AND stato IN ('in_attesa', 'confermato')"
        );
        $appointmentsStmt->execute([':professionista' => $professionalId, ':date' => $date]);
        $appointments = $appointmentsStmt->fetchAll();
        $intentsStmt = $pdo->prepare(
            "SELECT ora_inizio, ora_fine FROM sumup_payment_intents
             WHERE id_professionista = :professionista AND data_appuntamento = :date AND status = 'pending'"
        );
        $intentsStmt->execute([':professionista' => $professionalId, ':date' => $date]);
        $occupiedSlots = array_merge(
            $appointments,
            $intentsStmt->fetchAll(),
            agendaBlocksForDate($pdo, $date)
        );

        $slotOptions = bookingSlotOptions(
            $date,
            $durationMinutes,
            $scheduleRows,
            $occupiedSlots,
            new DateTimeImmutable('now')
        );
        $availableSlots = array_values(array_map(
            static fn(array $option): string => $option['time'],
            array_filter($slotOptions, static fn(array $option): bool => $option['available'])
        ));

        apiResponse(200, [
            'success' => true,
            'studio_id' => $studioId,
            'service_id' => $serviceId > 0 ? $serviceId : null,
            'duration_minutes' => $durationMinutes,
            'date' => $date,
            'available_slots' => $availableSlots,
            'slot_options' => $slotOptions,
        ]);
    }

    apiResponse(200, [
        'success' => true,
        'message' => 'Booking backend ready.',
        'endpoints' => [
            'POST' => 'Create a booking request',
            'GET?mode=slots' => 'Check occupied time slots',
        ],
    ]);
}

if ($method !== 'POST') {
    apiResponse(405, [
        'success' => false,
        'message' => 'Method not allowed.',
    ]);
}

$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

$required = ['studio_id', 'service_id', 'date', 'time', 'name'];
foreach ($required as $field) {
    if (!isset($input[$field]) || trim((string)$input[$field]) === '') {
        apiResponse(400, [
            'success' => false,
            'message' => "Missing required field: {$field}",
        ]);
    }
}

$studioId = filter_var($input['studio_id'], FILTER_VALIDATE_INT);
$serviceId = filter_var($input['service_id'], FILTER_VALIDATE_INT);
$date = trim((string)$input['date']);
$time = trim((string)$input['time']);
$name = trim((string)$input['name']);
$email = trim((string)($input['email'] ?? ''));
$phone = trim((string)($input['phone'] ?? ''));
$paymentMethod = trim((string)($input['payment_method'] ?? 'studio'));
$customerType = trim((string)($input['customer_type'] ?? 'privato'));
$companyName = trim((string)($input['ragione_sociale'] ?? ''));
$taxCode = strtoupper(trim((string)($input['codice_fiscale'] ?? '')));
$vatNumber = trim((string)($input['partita_iva'] ?? ''));
$billingAddress = trim((string)($input['indirizzo'] ?? ''));
$billingCity = trim((string)($input['citta'] ?? ''));
$billingPostalCode = trim((string)($input['cap'] ?? ''));
$recipientCode = strtoupper(trim((string)($input['codice_destinatario'] ?? '')));
$pec = trim((string)($input['pec'] ?? ''));
$notes = trim((string)($input['notes'] ?? ''));

if (!in_array($paymentMethod, ['studio', 'online', 'voucher'], true)) {
    apiResponse(400, ['success' => false, 'message' => 'Modalità di pagamento non valida.']);
}
$billing = [
    'customer_type' => $customerType, 'ragione_sociale' => $companyName, 'codice_fiscale' => $taxCode,
    'partita_iva' => $vatNumber, 'indirizzo' => $billingAddress, 'citta' => $billingCity,
    'cap' => $billingPostalCode, 'codice_destinatario' => $recipientCode, 'pec' => $pec,
];
if ($paymentMethod !== 'voucher') {
    try {
        bookingBillingValidate($billing, true);
    } catch (InvalidArgumentException $e) {
        apiResponse(400, ['success' => false, 'message' => $e->getMessage()]);
    }
}

$dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
if (!$studioId || !$serviceId || !$dateObject || $dateObject->format('Y-m-d') !== $date || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time) !== 1
    || !bookingEmailValid($email, $paymentMethod)) {
    apiResponse(400, ['success' => false, 'message' => 'Controlla studio, servizio, data, orario ed email.']);
}

$studioStmt = $pdo->prepare('SELECT id, nome, id_professionista FROM studi WHERE id = :studio AND attivo = 1 LIMIT 1');
$studioStmt->execute([':studio' => $studioId]);
$studioRecord = $studioStmt->fetch();

if (!$studioRecord) {
    apiResponse(404, [
        'success' => false,
        'message' => 'Selected studio not found.',
    ]);
}

$serviceStmt = $pdo->prepare('SELECT id, nome, durata_minuti, prezzo FROM servizi WHERE id_studio = :studio AND id = :service AND attivo = 1 LIMIT 1');
$serviceStmt->execute([
    ':studio' => $studioRecord['id'],
    ':service' => $serviceId,
]);
$serviceRecord = $serviceStmt->fetch();

if (!$serviceRecord) {
    apiResponse(404, [
        'success' => false,
        'message' => 'Selected service not found for this studio.',
    ]);
}

$startDateTime = new DateTimeImmutable($date . ' ' . $time);
$endDateTime = $startDateTime->modify('+' . (int)$serviceRecord['durata_minuti'] . ' minutes');
if ($startDateTime <= new DateTimeImmutable('now')) {
    apiResponse(409, ['success' => false, 'message' => 'Non è possibile prenotare un orario passato.']);
}

$scheduleRows = studioSchedulesForDate($pdo, (int)$studioRecord['id'], $startDateTime->format('Y-m-d'));
$nameParts = preg_split('/\s+/', $name, 2);
$firstName = $nameParts[0] ?? '';
$lastName = $nameParts[1] ?? '';
$studioName = (string)$studioRecord['nome'];
$serviceName = (string)$serviceRecord['nome'];
$bookingId = null;
$checkoutId = null;
$paymentIntentToken = null;
$expiresAt = null;
$bookingVoucher = null;
$voucherRequestToken = '';
$voucherPayloadHash = '';
if ($paymentMethod === 'voucher') {
    try {
        $voucherCode = bookingVoucherCode($input['voucher_code'] ?? '');
        $voucherRequestToken = $input['voucher_request_token'] ?? '';
        if (!is_string($voucherRequestToken) || !preg_match('/^[a-f0-9]{64}$/', $voucherRequestToken)) {
            throw new InvalidArgumentException('Richiesta voucher non valida. Ricarica la pagina.');
        }
        $voucherPayloadHash = hash('sha256', json_encode([
            $studioId, $serviceId, $date, $time, $name, $email, $phone, $customerType,
            $companyName, $taxCode, $vatNumber, $billingAddress, $billingCity,
            $billingPostalCode, $recipientCode, $pec, $notes, $voucherCode,
        ], JSON_THROW_ON_ERROR));
    } catch (InvalidArgumentException $e) {
        apiResponse(400, ['success' => false, 'message' => $e->getMessage()]);
    }
}

expireSumUpPaymentIntents($pdo, (int)$studioRecord['id_professionista'], $date);

try {
    $pdo->beginTransaction();
    $lockProfessional = $pdo->prepare('SELECT id FROM professionisti WHERE id = :professional FOR UPDATE');
    $lockProfessional->execute([':professional' => $studioRecord['id_professionista']]);

    if ($paymentMethod === 'voucher') {
        $bookingVoucher = bookingVoucherByCode($pdo, $voucherCode, true);
        $previous = bookingVoucherPrevious($pdo, $voucherRequestToken, $voucherPayloadHash, (int)$bookingVoucher['id']);
        if ($previous) {
            $pdo->commit();
            apiResponse(200, [
                'success' => true, 'already_registered' => true,
                'message' => 'Richiesta già registrata: nessuna ulteriore seduta scalata.',
                'booking_id' => (int)$previous['appointment_id'],
                'voucher' => ['remaining_sessions' => (int)$bookingVoucher['remaining_sessions']],
                'data' => ['studio' => $studioName, 'service' => $serviceName, 'date' => $date, 'time' => $time, 'price' => 0],
            ]);
        }
        bookingVoucherValidate($bookingVoucher, $studioId, $serviceId, (int)$serviceRecord['durata_minuti'], $startDateTime, new DateTimeImmutable('now'));
        bookingBillingValidate($billing, bookingVoucherRequiresBilling($bookingVoucher));
        if (!bookingVoucherRequiresBilling($bookingVoucher)) {
            $customerType = 'privato';
            $companyName = $taxCode = $vatNumber = $billingAddress = $billingCity = $billingPostalCode = $recipientCode = $pec = '';
        }
    }

    $appointmentsStmt = $pdo->prepare(
        "SELECT ora_inizio, ora_fine FROM appuntamenti
         WHERE id_professionista = :professionista AND data_appuntamento = :date
           AND stato IN ('in_attesa', 'confermato')
         FOR UPDATE"
    );
    $appointmentsStmt->execute([
        ':professionista' => $studioRecord['id_professionista'],
        ':date' => $date,
    ]);
    $occupiedSlots = $appointmentsStmt->fetchAll();
    $intentsStmt = $pdo->prepare(
        "SELECT ora_inizio, ora_fine FROM sumup_payment_intents
         WHERE id_professionista = :professionista AND data_appuntamento = :date AND status = 'pending'
         FOR UPDATE"
    );
    $intentsStmt->execute([
        ':professionista' => $studioRecord['id_professionista'],
        ':date' => $date,
    ]);
    $occupiedSlots = array_merge(
        $occupiedSlots,
        $intentsStmt->fetchAll(),
        agendaBlocksForDate($pdo, $date)
    );
    $slotOptions = bookingSlotOptions(
        $date,
        (int)$serviceRecord['durata_minuti'],
        $scheduleRows,
        $occupiedSlots,
        new DateTimeImmutable('now')
    );
    $selectedSlot = null;
    foreach ($slotOptions as $option) {
        if ($option['time'] === $time) {
            $selectedSlot = $option;
            break;
        }
    }
    if ($selectedSlot === null || !$selectedSlot['available']) {
        $pdo->rollBack();
        apiResponse(409, [
            'success' => false,
            'message' => $selectedSlot['message'] ?? 'L’orario scelto non è disponibile. Seleziona uno degli orari proposti.',
        ]);
    }

    if ($paymentMethod === 'online') {
        $paymentIntentToken = bin2hex(random_bytes(32));
        $checkoutReference = 'intent-' . substr($paymentIntentToken, 0, 32);
        $checkout = createSumUpCheckout(
            (float)$serviceRecord['prezzo'],
            $checkoutReference,
            'Prenotazione online - ' . $serviceName
        );
        $checkoutId = (string)$checkout['id'];
        $expiresAt = new DateTimeImmutable('+' . SUMUP_INTENT_TTL_MINUTES . ' minutes');
        $customerData = json_encode([
            'nome' => $firstName,
            'cognome' => $lastName,
            'ragione_sociale' => $companyName !== '' ? $companyName : null,
            'email' => $email,
            'telefono' => $phone,
            'codice_fiscale' => $taxCode !== '' ? $taxCode : null,
            'partita_iva' => $vatNumber !== '' ? $vatNumber : null,
            'codice_destinatario' => $recipientCode !== '' ? $recipientCode : null,
            'pec' => $pec !== '' ? $pec : null,
            'indirizzo' => $billingAddress,
            'citta' => $billingCity,
            'cap' => $billingPostalCode,
            'tipo_cliente' => $customerType,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $intentStmt = $pdo->prepare(
            "INSERT INTO sumup_payment_intents
                (token, id_studio, id_professionista, id_servizio, data_appuntamento, ora_inizio, ora_fine,
                 amount, customer_data, note, status, sumup_checkout_id, sumup_checkout_reference, expires_at)
             VALUES
                (:token, :studio, :professionista, :servizio, :date, :time, :time_end,
                 :amount, :customer_data, :note, 'pending', :checkout, :reference, :expires_at)"
        );
        $intentStmt->execute([
            ':token' => $paymentIntentToken,
            ':studio' => $studioRecord['id'],
            ':professionista' => $studioRecord['id_professionista'],
            ':servizio' => $serviceRecord['id'],
            ':date' => $date,
            ':time' => $startDateTime->format('H:i:s'),
            ':time_end' => $endDateTime->format('H:i:s'),
            ':amount' => $serviceRecord['prezzo'],
            ':customer_data' => $customerData,
            ':note' => $notes !== '' ? $notes : null,
            ':checkout' => $checkoutId,
            ':reference' => $checkoutReference,
            ':expires_at' => $expiresAt->format('Y-m-d H:i:s'),
        ]);
    } else {
        $customerStmt = $pdo->prepare(
            'INSERT INTO clienti (nome, cognome, ragione_sociale, email, telefono, codice_fiscale, partita_iva, codice_destinatario, pec, indirizzo, citta, cap, tipo_cliente, created_at)
             VALUES (:nome, :cognome, :ragione_sociale, :email, :telefono, :codice_fiscale, :partita_iva, :codice_destinatario, :pec, :indirizzo, :citta, :cap, :tipo, NOW())'
        );
        $customerStmt->execute([
            ':nome' => $firstName,
            ':cognome' => $lastName,
            ':ragione_sociale' => $companyName !== '' ? $companyName : null,
            ':email' => $email !== '' ? $email : null,
            ':telefono' => $phone,
            ':codice_fiscale' => $taxCode !== '' ? $taxCode : null,
            ':partita_iva' => $vatNumber !== '' ? $vatNumber : null,
            ':codice_destinatario' => $recipientCode !== '' ? $recipientCode : null,
            ':pec' => $pec !== '' ? $pec : null,
            ':indirizzo' => $billingAddress,
            ':citta' => $billingCity,
            ':cap' => $billingPostalCode,
            ':tipo' => $customerType,
        ]);
        $customerId = (int)$pdo->lastInsertId();

        $bookingStmt = $pdo->prepare(
            "INSERT INTO appuntamenti
                (id_studio, id_professionista, id_cliente, id_servizio, data_appuntamento, ora_inizio, ora_fine,
                 stato, metodo_pagamento, stato_pagamento, note, created_at)
             VALUES
                (:studio, :professionista, :cliente, :servizio, :date, :time, :time_end,
                 'in_attesa', :payment_method, :payment_status, :note, NOW())"
        );
        $bookingStmt->execute([
            ':studio' => $studioRecord['id'],
            ':professionista' => $studioRecord['id_professionista'],
            ':cliente' => $customerId,
            ':servizio' => $serviceRecord['id'],
            ':date' => $date,
            ':time' => $startDateTime->format('H:i:s'),
            ':time_end' => $endDateTime->format('H:i:s'),
            ':payment_method' => $paymentMethod,
            ':payment_status' => $paymentMethod === 'voucher' ? 'pagato' : 'da_saldare',
            ':note' => $notes,
        ]);
        $bookingId = (int)$pdo->lastInsertId();
        if ($bookingVoucher !== null) {
            bookingVoucherDebit($pdo, (int)$bookingVoucher['id'], $bookingId, $voucherRequestToken, $voucherPayloadHash);
            $bookingVoucher['remaining_sessions']--;
        }
    }
    $pdo->commit();
} catch (InvalidArgumentException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    apiResponse(400, ['success' => false, 'message' => $e->getMessage()]);
} catch (SumUpApiException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    apiResponse(502, ['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($checkoutId !== null) {
        try {
            deactivateSumUpCheckout($checkoutId);
        } catch (Throwable $cleanupError) {
            error_log('Unable to deactivate orphan SumUp checkout: ' . $cleanupError->getMessage());
        }
    }
    error_log('Booking creation failed: ' . $e->getMessage());
    apiResponse(500, ['success' => false, 'message' => 'Non è stato possibile salvare la richiesta.']);
}

$notificationStatus = ['studio_sent' => false, 'customer_sent' => false];
if ($paymentMethod !== 'online') {
    $notificationStatus = sendBookingNotifications($bookingId, [
        'name' => $name,
        'studio' => $studioName,
        'service' => $serviceName,
        'date' => $date,
        'time' => $time,
        'price' => $bookingVoucher !== null ? 0 : $serviceRecord['prezzo'],
        'payment_method' => $paymentMethod,
        'voucher_code' => $bookingVoucher['voucher_code'] ?? null,
        'remaining_sessions' => $bookingVoucher['remaining_sessions'] ?? null,
        'notes' => $notes,
    ], $email);
}
$calendarSync = $paymentMethod !== 'online'
    ? googleCalendarSyncAfterBooking($pdo)
    : ['attempted' => false, 'success' => false];

apiResponse(201, [
    'success' => true,
    'message' => $paymentMethod === 'online'
        ? 'Checkout creato. Lo slot è riservato per 15 minuti; l’appuntamento sarà registrato solo dopo il pagamento.'
        : 'Prenotazione ricevuta con successo.',
    'booking_id' => $bookingId,
    'checkout_id' => $checkoutId ?? null,
    'payment_intent' => $paymentIntentToken,
    'expires_at' => $expiresAt?->format(DateTimeInterface::ATOM),
    'calendar_sync' => $calendarSync,
    'voucher' => $bookingVoucher !== null ? ['remaining_sessions' => (int)$bookingVoucher['remaining_sessions']] : null,
    'data' => [
        'studio' => $studioName,
        'service' => $serviceName,
        'date' => $date,
        'time' => $time,
        'name' => $name,
        'email' => $email,
        'price' => $bookingVoucher !== null ? 0 : (float)$serviceRecord['prezzo'],
    ],
    'notifications' => $notificationStatus,
]);
