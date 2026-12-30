<?php
require_once 'config.php';
header('Content-Type: application/json; charset=utf-8');

$action = $_POST['action'] ?? '';

// Blokada opiera się wyłącznie na adresie połączenia, nie na nagłówkach klienta.
$rateDirectory = DATA_DIR . '/rate_limits';
if (!is_dir($rateDirectory) && !mkdir($rateDirectory, 0700, true) && !is_dir($rateDirectory)) {
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'Nie działa zabezpieczenie żądań']);
    exit;
}
$rateFile = fopen($rateDirectory . '/' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown') . '.json', 'c+');
if ($rateFile === false || !flock($rateFile, LOCK_EX)) {
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'Nie działa zabezpieczenie żądań']);
    exit;
}
$rateState = json_decode(stream_get_contents($rateFile), true) ?: ['failures' => 0, 'until' => 0];
$wait = $rateState['until'] - time();
if ($wait > 0) {
    http_response_code(429);
    header('Retry-After: ' . $wait);
    echo json_encode(['success' => false, 'message' => "Zbyt wiele błędów. Spróbuj ponownie za $wait s."]);
    flock($rateFile, LOCK_UN);
    fclose($rateFile);
    exit;
}
ob_start(function ($output) use ($rateFile, $rateState) {
    $result = json_decode($output, true);
    if (is_array($result) && isset($result['success'])) {
        if ($result['success'] === false) {
            $failures = min((int)$rateState['failures'] + 1, 30);
            $duration = 10 * (4 ** ($failures - 1));
            $rateState = ['failures' => $failures, 'until' => time() + $duration];
            $result['message'] = ($result['message'] ?? 'Nieprawidłowe dane') .
                ". Kolejna próba możliwa za $duration s.";
            $output = json_encode($result, JSON_UNESCAPED_UNICODE);
        } else {
            $rateState = ['failures' => 0, 'until' => 0];
        }
        rewind($rateFile);
        if (!ftruncate($rateFile, 0) || fwrite($rateFile, json_encode($rateState)) === false || !fflush($rateFile)) {
            error_log('Nie udało się zapisać blokady żądań');
            http_response_code(503);
            $output = json_encode(['success' => false, 'message' => 'Nie udało się zapisać zabezpieczenia żądań']);
        }
    }
    flock($rateFile, LOCK_UN);
    fclose($rateFile);
    return $output;
});

$requiredFields = [
    'create_event' => ['founder', 'eventName', 'pin', 'participants'],
    'check_event' => ['founder', 'eventName'],
    'update_participants' => ['eventKey', 'founder', 'pin', 'eventName', 'participants'],
    'login' => ['founder', 'eventName', 'userName', 'pin'],
    'register_participant' => ['founder', 'eventName', 'userName', 'pin'],
    'add_expense' => ['eventKey', 'userName', 'expenseName', 'amount', 'currency', 'participants'],
    'update_expense_comment' => ['eventKey', 'userName', 'pin', 'expenseId', 'comment'],
    'get_expenses' => ['eventKey'],
    'delete_expense' => ['eventKey', 'userName', 'expenseId']
];
foreach ($_POST as $value) {
    if (!is_string($value)) {
        echo json_encode(['success' => false, 'message' => 'Nieprawidłowe dane']);
        exit;
    }
}
foreach ($requiredFields[$action] ?? [] as $field) {
    if (!isset($_POST[$field]) || $_POST[$field] === '') {
        // Pusty komentarz oznacza jego usunięcie.
        if ($field === 'comment' && isset($_POST[$field])) continue;
        echo json_encode(['success' => false, 'message' => 'Wszystkie wymagane pola muszą być uzupełnione']);
        exit;
    }
}
if (isset($_POST['eventKey']) && !preg_match('/^[a-f0-9]{32}$/D', $_POST['eventKey'])) {
    echo json_encode(['success' => false, 'message' => 'Nieprawidłowe dane imprezy']);
    exit;
}
if ($action === 'invalid_form') {
    echo json_encode(['success' => false, 'message' => 'Nieprawidłowe dane w formularzu']);
    exit;
}

function validText($value, $maxLength) {
    return is_string($value) && preg_match('//u', $value) === 1 &&
        preg_match_all('/./us', $value) <= $maxLength;
}

function publicEvent($event) {
    foreach ($event['participants'] as &$participant) {
        unset($participant['pin']);
    }
    return $event;
}

function loadEvents() {
    if (!file_exists(EVENTS_FILE)) {
        file_put_contents(EVENTS_FILE, json_encode([]));
    }
    return json_decode(file_get_contents(EVENTS_FILE), true);
}

function saveEvents($events) {
    file_put_contents(EVENTS_FILE, json_encode($events, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

function getEventKey($founder, $eventName) {
    return md5(strtolower(trim($founder)) . '|' . strtolower(trim($eventName)));
}

function loadExpenses($eventKey) {
    $file = EXPENSES_DIR . '/' . $eventKey . '.json';
    if (!file_exists($file)) {
        return [];
    }
    return json_decode(file_get_contents($file), true);
}

function saveExpenses($eventKey, $expenses) {
    $file = EXPENSES_DIR . '/' . $eventKey . '.json';
    file_put_contents($file, json_encode($expenses, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

// Tworzenie nowej imprezy
if ($action === 'create_event') {
    $founder = trim($_POST['founder']);
    $eventName = trim($_POST['eventName']);
    $pin = trim($_POST['pin']);
    $participants = json_decode($_POST['participants'], true);
    $comment = $_POST['comment'] ?? '';
    $multiCurrency = isset($_POST['multiCurrency']) && $_POST['multiCurrency'] === 'true';
    $familyMode = isset($_POST['familyMode']) && $_POST['familyMode'] === 'true';
    $participantParities = json_decode($_POST['participantParities'] ?? '{}', true);
    
    if (empty($founder) || empty($eventName) || empty($pin) || !is_array($participants) || empty($participants) ||
        !validText($founder, 100) || !validText($comment, 1000)) {
        echo json_encode(['success' => false, 'message' => 'Wszystkie pola są wymagane']);
        exit;
    }

    foreach ($participants as $participantName) {
        if (!validText($participantName, 100)) {
            echo json_encode(['success' => false, 'message' => 'Nieprawidłowa lista uczestników']);
            exit;
        }
    }

    if ($familyMode && !is_array($participantParities)) {
        echo json_encode(['success' => false, 'message' => 'Nieprawidłowe parytety uczestników']);
        exit;
    }
    
    if (strlen($pin) !== 4 || !ctype_digit($pin)) {
        echo json_encode(['success' => false, 'message' => 'PIN musi mieć 4 cyfry']);
        exit;
    }
    
    $events = loadEvents();
    $eventKey = getEventKey($founder, $eventName);
    
    if (isset($events[$eventKey])) {
        echo json_encode(['success' => false, 'message' => 'Impreza o tej nazwie już istnieje']);
        exit;
    }

    $participantNames = array_unique(array_merge([$founder], array_map('trim', $participants)));
    if ($familyMode) {
        foreach ($participantNames as $name) {
            if ($name === '') {
                continue;
            }
            $parity = $participantParities[$name] ?? null;
            if (!is_numeric($parity) || !is_finite((float)$parity) || (float)$parity <= 0) {
                echo json_encode(['success' => false, 'message' => 'Parytet każdej osoby musi być liczbą większą od zera']);
                exit;
            }
        }
    }
    
    $events[$eventKey] = [
        'founder' => $founder,
        'eventName' => $eventName,
        'multiCurrency' => $multiCurrency,
        'familyMode' => $familyMode,
        'comment' => $comment,
        'created' => date('Y-m-d H:i:s'),
        'participants' => []
    ];
    
    // Dodaj założyciela
    $events[$eventKey]['participants'][$founder] = [
        'name' => $founder,
        'pin' => password_hash($pin, PASSWORD_DEFAULT),
        'isFounder' => true,
        'loggedIn' => true,
        'parity' => $familyMode ? (float)$participantParities[$founder] : 1
    ];
    
    // Dodaj pozostałych uczestników
    foreach ($participants as $name) {
        $name = trim($name);
        if (!empty($name) && $name !== $founder) {
            $events[$eventKey]['participants'][$name] = [
                'name' => $name,
                'pin' => null,
                'isFounder' => false,
                'loggedIn' => false,
                'parity' => $familyMode ? (float)$participantParities[$name] : 1
            ];
        }
    }
    
    saveEvents($events);
    
    echo json_encode([
        'success' => true,
        'message' => 'Impreza utworzona',
        'eventKey' => $eventKey,
        'userName' => $founder
    ]);
    exit;
}

// Sprawdzenie istnienia imprezy
if ($action === 'check_event') {
    $founder = trim($_POST['founder']);
    $eventName = trim($_POST['eventName']);
    
    $events = loadEvents();
    $eventKey = getEventKey($founder, $eventName);
    
    if (!isset($events[$eventKey])) {
        echo json_encode(['success' => false, 'message' => 'Nie znaleziono imprezy']);
        exit;
    }
    
    echo json_encode([
        'success' => true,
        'eventKey' => $eventKey,
        'event' => publicEvent($events[$eventKey])
    ]);
    exit;
}

// Edycja uczestników imprezy przez założyciela
if ($action === 'update_participants') {
    $eventKey = $_POST['eventKey'] ?? '';
    $founder = trim($_POST['founder'] ?? '');
    $pin = trim($_POST['pin'] ?? '');
    $eventName = trim($_POST['eventName'] ?? '');
    $submittedParticipants = json_decode($_POST['participants'] ?? '', true);
    $events = loadEvents();
    $comment = $_POST['comment'] ?? ($events[$eventKey]['comment'] ?? '');

    if (!isset($events[$eventKey]) ||
        strcasecmp($events[$eventKey]['founder'], $founder) !== 0 ||
        !password_verify($pin, $events[$eventKey]['participants'][$events[$eventKey]['founder']]['pin'] ?? '')) {
        echo json_encode(['success' => false, 'message' => 'Brak uprawnień do edycji imprezy']);
        exit;
    }

    if ($eventName === '' || !validText($comment, 1000)) {
        echo json_encode(['success' => false, 'message' => 'Nazwa imprezy jest wymagana']);
        exit;
    }

    if (!is_array($submittedParticipants)) {
        echo json_encode(['success' => false, 'message' => 'Nieprawidłowa lista uczestników']);
        exit;
    }

    $event = $events[$eventKey];
    $participantNames = [];
    $participantDetails = [];
    foreach ($submittedParticipants as $submittedParticipant) {
        if (!is_array($submittedParticipant) || !isset($submittedParticipant['name']) ||
            !is_string($submittedParticipant['name'])) {
            echo json_encode(['success' => false, 'message' => 'Nieprawidłowe dane uczestnika']);
            exit;
        }
        $name = trim($submittedParticipant['name']);
        if ($name === '' || (!isset($event['participants'][$name]) && !validText($name, 100)) || in_array($name, $participantNames, true)) {
            echo json_encode(['success' => false, 'message' => 'Imiona uczestników muszą być unikalne i niepuste']);
            exit;
        }
        $parity = $submittedParticipant['parity'] ?? 1;
        if (($event['familyMode'] ?? false) &&
            (!is_numeric($parity) || !is_finite((float)$parity) || (float)$parity <= 0)) {
            echo json_encode(['success' => false, 'message' => 'Parytet każdej osoby musi być liczbą większą od zera']);
            exit;
        }
        $participantNames[] = $name;
        $participantDetails[$name] = $submittedParticipant;
    }

    if (!in_array($event['founder'], $participantNames, true)) {
        echo json_encode(['success' => false, 'message' => 'Założyciela imprezy nie można usunąć']);
        exit;
    }

    $newEventKey = getEventKey($event['founder'], $eventName);
    if ($newEventKey !== $eventKey && isset($events[$newEventKey])) {
        echo json_encode(['success' => false, 'message' => 'Impreza o tej nazwie już istnieje']);
        exit;
    }

    $oldParticipants = $event['participants'];
    $removedNames = array_diff(array_keys($oldParticipants), $participantNames);
    $newParticipants = [];
    foreach ($participantNames as $name) {
        $parity = ($event['familyMode'] ?? false) ? (float)$participantDetails[$name]['parity'] : 1;
        if (isset($oldParticipants[$name])) {
            $newParticipants[$name] = $oldParticipants[$name];
        } else {
            $newParticipants[$name] = [
                'name' => $name,
                'pin' => null,
                'isFounder' => false,
                'loggedIn' => false
            ];
        }
        $newParticipants[$name]['parity'] = $parity;
    }

    $expenses = loadExpenses($eventKey);
    $retainedExpenses = [];
    $participantsChanged = count($removedNames) > 0 || count(array_diff($participantNames, array_keys($oldParticipants))) > 0;
    foreach ($expenses as $expense) {
        if (in_array($expense['paidBy'], $removedNames, true)) {
            continue;
        }
        if ($participantsChanged) {
            $expense['participants'] = $participantNames;
        }
        $retainedExpenses[] = $expense;
    }

    if ($newEventKey !== $eventKey) {
        $oldExpensesFile = EXPENSES_DIR . '/' . $eventKey . '.json';
        $newExpensesFile = EXPENSES_DIR . '/' . $newEventKey . '.json';
        if (file_exists($newExpensesFile)) {
            echo json_encode(['success' => false, 'message' => 'Nie można użyć tej nazwy imprezy']);
            exit;
        }
        if (file_exists($oldExpensesFile) && !rename($oldExpensesFile, $newExpensesFile)) {
            echo json_encode(['success' => false, 'message' => 'Nie udało się zmienić nazwy imprezy']);
            exit;
        }
        unset($events[$eventKey]);
    }

    $event['eventName'] = $eventName;
    $event['comment'] = $comment;
    $event['participants'] = $newParticipants;
    $events[$newEventKey] = $event;
    saveEvents($events);
    saveExpenses($newEventKey, $retainedExpenses);

    echo json_encode([
        'success' => true,
        'message' => 'Nazwa imprezy, uczestnicy i rozliczenia zostały zaktualizowane',
        'eventKey' => $newEventKey,
        'removedExpenses' => count($expenses) - count($retainedExpenses)
    ]);
    exit;
}

// Logowanie uczestnika
if ($action === 'login') {
    $founder = trim($_POST['founder']);
    $eventName = trim($_POST['eventName']);
    $userName = trim($_POST['userName']);
    $pin = trim($_POST['pin']);
    
    $events = loadEvents();
    $eventKey = getEventKey($founder, $eventName);
    
    if (!isset($events[$eventKey])) {
        echo json_encode(['success' => false, 'message' => 'Nie znaleziono imprezy']);
        exit;
    }
    
    if (!isset($events[$eventKey]['participants'][$userName])) {
        echo json_encode(['success' => false, 'message' => 'Uczestnik nie istnieje']);
        exit;
    }
    
    $participant = $events[$eventKey]['participants'][$userName];
    
    if ($participant['pin'] === null) {
        echo json_encode(['success' => false, 'message' => 'Najpierw ustaw PIN']);
        exit;
    }
    
    if (!password_verify($pin, $participant['pin'])) {
        echo json_encode(['success' => false, 'message' => 'Nieprawidłowy PIN']);
        exit;
    }
    
    echo json_encode([
        'success' => true,
        'message' => 'Zalogowano',
        'eventKey' => $eventKey,
        'userName' => $userName,
        'isFounder' => $participant['isFounder']
    ]);
    exit;
}

// Rejestracja nowego uczestnika (ustawienie PIN)
if ($action === 'register_participant') {
    $founder = trim($_POST['founder']);
    $eventName = trim($_POST['eventName']);
    $userName = trim($_POST['userName']);
    $pin = trim($_POST['pin']);
    
    if (strlen($pin) !== 4 || !ctype_digit($pin)) {
        echo json_encode(['success' => false, 'message' => 'PIN musi mieć 4 cyfry']);
        exit;
    }
    
    $events = loadEvents();
    $eventKey = getEventKey($founder, $eventName);
    
    if (!isset($events[$eventKey])) {
        echo json_encode(['success' => false, 'message' => 'Nie znaleziono imprezy']);
        exit;
    }
    
    if (!isset($events[$eventKey]['participants'][$userName])) {
        echo json_encode(['success' => false, 'message' => 'Uczestnik nie istnieje']);
        exit;
    }
    
    if ($events[$eventKey]['participants'][$userName]['loggedIn']) {
        echo json_encode(['success' => false, 'message' => 'Ten uczestnik już się zarejestrował']);
        exit;
    }
    
    $events[$eventKey]['participants'][$userName]['pin'] = password_hash($pin, PASSWORD_DEFAULT);
    $events[$eventKey]['participants'][$userName]['loggedIn'] = true;
    
    saveEvents($events);
    
    echo json_encode([
        'success' => true,
        'message' => 'Zarejestrowano',
        'eventKey' => $eventKey,
        'userName' => $userName
    ]);
    exit;
}

// Dodawanie wydatku
if ($action === 'add_expense') {
    $eventKey = $_POST['eventKey'];
    $userName = $_POST['userName'];
    $expenseName = trim($_POST['expenseName']);
    $rawAmount = $_POST['amount'] ?? '';
    $amount = is_numeric($rawAmount) ? (float)$rawAmount : 0;
    $currency = $_POST['currency'];
    $participants = json_decode($_POST['participants'], true);
    $comment = $_POST['comment'] ?? '';
    
    $events = loadEvents();
    if (empty($expenseName) || !validText($expenseName, 1000) || !validText($comment, 1000) ||
        !is_finite($amount) || $amount <= 0 || !isset($events[$eventKey]['participants'][$userName]) ||
        !is_array($participants) || count($participants) === 0 ||
        !in_array($currency, ['PLN', 'USD', 'EUR', 'GBP', 'CHF'], true)) {
        echo json_encode(['success' => false, 'message' => 'Nieprawidłowe dane']);
        exit;
    }
    foreach ($participants as $participant) {
        if (!is_string($participant) || !isset($events[$eventKey]['participants'][$participant])) {
            echo json_encode(['success' => false, 'message' => 'Nieprawidłowa lista uczestników']);
            exit;
        }
    }
    
    $expenses = loadExpenses($eventKey);
    
    $expense = [
        'id' => uniqid(),
        'name' => $expenseName,
        'comment' => $comment,
        'amount' => $amount,
        'currency' => $currency,
        'paidBy' => $userName,
        'participants' => $participants,
        'date' => date('Y-m-d H:i:s')
    ];
    
    $expenses[] = $expense;
    saveExpenses($eventKey, $expenses);
    
    echo json_encode(['success' => true, 'message' => 'Wydatek dodany']);
    exit;
}

if ($action === 'update_expense_comment') {
    $eventKey = $_POST['eventKey'] ?? '';
    $userName = $_POST['userName'] ?? '';
    $pin = $_POST['pin'] ?? '';
    $expenseId = $_POST['expenseId'] ?? '';
    $comment = $_POST['comment'] ?? '';
    $events = loadEvents();
    $participant = $events[$eventKey]['participants'][$userName] ?? null;
    if (!$participant || empty($participant['pin']) || !password_verify($pin, $participant['pin'])) {
        echo json_encode(['success' => false, 'message' => 'Nieprawidłowy PIN']);
        exit;
    }
    if (!validText($comment, 1000)) {
        echo json_encode(['success' => false, 'message' => 'Komentarz może mieć maksymalnie 1000 znaków']);
        exit;
    }
    $expenses = loadExpenses($eventKey);
    foreach ($expenses as &$expense) {
        if ($expense['id'] === $expenseId) {
            if ($expense['paidBy'] !== $userName && !$participant['isFounder']) {
                echo json_encode(['success' => false, 'message' => 'Brak uprawnień']);
                exit;
            }
            $expense['comment'] = $comment;
            unset($expense);
            saveExpenses($eventKey, $expenses);
            echo json_encode(['success' => true, 'message' => 'Komentarz zapisany']);
            exit;
        }
    }
    echo json_encode(['success' => false, 'message' => 'Nie znaleziono wydatku']);
    exit;
}

// Pobieranie wydatków i salda
if ($action === 'get_expenses') {
    $eventKey = $_POST['eventKey'];
    $separateCurrencies = isset($_POST['separateCurrencies']) && $_POST['separateCurrencies'] === 'true';
    
    $events = loadEvents();
    if (!isset($events[$eventKey])) {
        echo json_encode(['success' => false, 'message' => 'Nie znaleziono imprezy']);
        exit;
    }
    
    $event = $events[$eventKey];
    $expenses = loadExpenses($eventKey);
    
    $ratesData = getCurrencyRates();
    $rates = $ratesData['rates'];
    
    // Zbierz użyte waluty
    $currencies_used = [];
    foreach ($expenses as $expense) {
        $currencies_used[$expense['currency']] = true;
    }
    
    // Jeśli są wydatki tylko w PLN, nie traktuj jako multi-currency
    $hasMultipleCurrencies = count($currencies_used) > 1 || (count($currencies_used) === 1 && !isset($currencies_used['PLN']));
    
    if ($separateCurrencies && $hasMultipleCurrencies) {
        // TRYB: Rozliczenie osobne dla każdej waluty
        $balances_by_currency = [];
        
        // Inicjalizuj salda dla każdej waluty
        foreach (array_keys($currencies_used) as $currency) {
            $balances_by_currency[$currency] = [];
            foreach ($event['participants'] as $name => $participant) {
                $balances_by_currency[$currency][$name] = 0;
            }
        }
        
        // Oblicz salda osobno dla każdej waluty
        foreach ($expenses as $expense) {
            $currency = $expense['currency'];
            $paidBy = $expense['paidBy'];
            $amount = $expense['amount'];
            $participants = $expense['participants'];
            $totalParity = 0;
            foreach ($participants as $participant) {
                $parity = ($event['familyMode'] ?? false)
                    ? (float)($event['participants'][$participant]['parity'] ?? 1)
                    : 1;
                $totalParity += $parity;
            }
            
            if ($totalParity > 0) {
                
                // Osoba która zapłaciła dostaje + całość
                $balances_by_currency[$currency][$paidBy] += $amount;
                
                // Każdy uczestnik płaci swój udział
                foreach ($participants as $participant) {
                    $parity = ($event['familyMode'] ?? false)
                        ? (float)($event['participants'][$participant]['parity'] ?? 1)
                        : 1;
                    $balances_by_currency[$currency][$participant] -= $amount * $parity / $totalParity;
                }
            }
        }
        
        // Formatuj wynik
        $balances_multi = [];
        foreach ($event['participants'] as $name => $participant) {
            $balances_multi[$name] = [];
            foreach (array_keys($currencies_used) as $currency) {
                $balances_multi[$name][$currency] = round($balances_by_currency[$currency][$name], 2);
            }
        }
        
        echo json_encode([
            'success' => true,
            'event' => publicEvent($event),
            'expenses' => $expenses,
            'balances' => $balances_multi,
            'rates' => $rates,
            'rateInfo' => $ratesData,
            'separateCurrencies' => true,
            'currenciesUsed' => array_keys($currencies_used),
            'hasMultipleCurrencies' => $hasMultipleCurrencies
        ]);
        
    } else {
        // TRYB: Przeliczanie wszystkich walut do PLN
        $balances = [];
        
        foreach ($event['participants'] as $name => $participant) {
            $balances[$name] = 0;
        }
        
        foreach ($expenses as $expense) {
            $paidBy = $expense['paidBy'];
            $amount = $expense['amount'];
            $participants = $expense['participants'];
            $totalParity = 0;
            foreach ($participants as $participant) {
                $parity = ($event['familyMode'] ?? false)
                    ? (float)($event['participants'][$participant]['parity'] ?? 1)
                    : 1;
                $totalParity += $parity;
            }
            
            if ($totalParity > 0) {
                // Konwertuj do PLN dla obliczeń
                $amount_pln = convertCurrency($amount, $expense['currency'], 'PLN', $rates);
                
                // Osoba która zapłaciła dostaje + całość
                $balances[$paidBy] += $amount_pln;
                
                // Każdy uczestnik płaci swój udział
                foreach ($participants as $participant) {
                    $parity = ($event['familyMode'] ?? false)
                        ? (float)($event['participants'][$participant]['parity'] ?? 1)
                        : 1;
                    $balances[$participant] -= $amount_pln * $parity / $totalParity;
                }
            }
        }
        
        // Przygotuj saldo w różnych walutach
        $balances_multi = [];
        
        foreach ($balances as $name => $balance_pln) {
            $balances_multi[$name] = [
                'PLN' => round($balance_pln, 2)
            ];
            
            if ($hasMultipleCurrencies) {
                foreach (array_keys($currencies_used) as $currency) {
                    if ($currency !== 'PLN') {
                        $balances_multi[$name][$currency] = round(convertCurrency($balance_pln, 'PLN', $currency, $rates), 2);
                    }
                }
            }
        }
        
        echo json_encode([
            'success' => true,
            'event' => publicEvent($event),
            'expenses' => $expenses,
            'balances' => $balances_multi,
            'rates' => $rates,
            'rateInfo' => $ratesData,
            'separateCurrencies' => false,
            'currenciesUsed' => array_keys($currencies_used),
            'hasMultipleCurrencies' => $hasMultipleCurrencies
        ]);
    }
    
    exit;
}

// Usuwanie wydatku (tylko własne)
if ($action === 'delete_expense') {
    $eventKey = $_POST['eventKey'];
    $userName = $_POST['userName'];
    $expenseId = $_POST['expenseId'];
    $isFounder = isset($_POST['isFounder']) && $_POST['isFounder'] === 'true';
    
    $expenses = loadExpenses($eventKey);
    $newExpenses = [];
    
    foreach ($expenses as $expense) {
        if ($expense['id'] === $expenseId) {
            // Sprawdź uprawnienia
            if ($expense['paidBy'] !== $userName && !$isFounder) {
                echo json_encode(['success' => false, 'message' => 'Brak uprawnień']);
                exit;
            }
        } else {
            $newExpenses[] = $expense;
        }
    }
    
    saveExpenses($eventKey, $newExpenses);
    
    echo json_encode(['success' => true, 'message' => 'Wydatek usunięty']);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Nieznana akcja']);
?>