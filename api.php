<?php
require_once 'config.php';
header('Content-Type: application/json; charset=utf-8');

$action = $_POST['action'] ?? '';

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
    $multiCurrency = isset($_POST['multiCurrency']) && $_POST['multiCurrency'] === 'true';
    
    if (empty($founder) || empty($eventName) || empty($pin) || empty($participants)) {
        echo json_encode(['success' => false, 'message' => 'Wszystkie pola są wymagane']);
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
    
    $events[$eventKey] = [
        'founder' => $founder,
        'eventName' => $eventName,
        'multiCurrency' => $multiCurrency,
        'created' => date('Y-m-d H:i:s'),
        'participants' => []
    ];
    
    // Dodaj założyciela
    $events[$eventKey]['participants'][$founder] = [
        'name' => $founder,
        'pin' => password_hash($pin, PASSWORD_DEFAULT),
        'isFounder' => true,
        'loggedIn' => true
    ];
    
    // Dodaj pozostałych uczestników
    foreach ($participants as $name) {
        $name = trim($name);
        if (!empty($name) && $name !== $founder) {
            $events[$eventKey]['participants'][$name] = [
                'name' => $name,
                'pin' => null,
                'isFounder' => false,
                'loggedIn' => false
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
        'event' => $events[$eventKey]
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
    $amount = floatval($_POST['amount']);
    $currency = $_POST['currency'];
    $participants = json_decode($_POST['participants'], true);
    
    if (empty($expenseName) || $amount <= 0) {
        echo json_encode(['success' => false, 'message' => 'Nieprawidłowe dane']);
        exit;
    }
    
    $expenses = loadExpenses($eventKey);
    
    $expense = [
        'id' => uniqid(),
        'name' => $expenseName,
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
            $numParticipants = count($participants);
            
            if ($numParticipants > 0) {
                $perPerson = $amount / $numParticipants;
                
                // Osoba która zapłaciła dostaje + całość
                $balances_by_currency[$currency][$paidBy] += $amount;
                
                // Każdy uczestnik płaci swój udział
                foreach ($participants as $participant) {
                    $balances_by_currency[$currency][$participant] -= $perPerson;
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
            'event' => $event,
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
            $numParticipants = count($participants);
            
            if ($numParticipants > 0) {
                // Konwertuj do PLN dla obliczeń
                $amount_pln = convertCurrency($amount, $expense['currency'], 'PLN', $rates);
                $perPerson_pln = $amount_pln / $numParticipants;
                
                // Osoba która zapłaciła dostaje + całość
                $balances[$paidBy] += $amount_pln;
                
                // Każdy uczestnik płaci swój udział
                foreach ($participants as $participant) {
                    $balances[$participant] -= $perPerson_pln;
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
            'event' => $event,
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