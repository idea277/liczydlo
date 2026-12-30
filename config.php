<?php
define('DATA_DIR', 'data');
define('EVENTS_FILE', DATA_DIR . '/events.json');
define('EXPENSES_DIR', DATA_DIR . '/expenses');

// Utwórz katalogi jeśli nie istnieją
if (!is_dir(DATA_DIR)) {
    mkdir(DATA_DIR, 0777, true);
}
if (!is_dir(EXPENSES_DIR)) {
    mkdir(EXPENSES_DIR, 0777, true);
}

// Funkcja do pobierania kursu walut z Stooq.pl
function getCurrencyRates() {
    $cache_file = DATA_DIR . '/currency_cache.json';
    $cache_time = 3600; // 1 godzina
    
    // Sprawdź czy mamy świeży cache
    if (file_exists($cache_file)) {
        $cache_data = json_decode(file_get_contents($cache_file), true);
        if (time() - $cache_data['timestamp'] < $cache_time) {
            return [
                'rates' => $cache_data['rates'],
                'source' => $cache_data['source'],
                'date' => $cache_data['date'],
                'time' => $cache_data['time']
            ];
        }
    }
    
    // Pobierz kursy z Stooq.pl
    $rates = ['PLN' => 1];
    $pairs = [
        'USD' => 'usdpln',
        'EUR' => 'eurpln',
        'GBP' => 'gbppln',
        'CHF' => 'chfpln'
    ];
    
    $success = true;
    foreach ($pairs as $currency => $symbol) {
        $url = "https://stooq.pl/q/l/?s={$symbol}&f=sd2t2ohlcv&h&e=csv";
        $csv = @file_get_contents($url);
        
        if ($csv) {
            $lines = explode("\n", trim($csv));
            if (count($lines) >= 2) {
                $data = str_getcsv($lines[1]);
                // Kolumna 4 (index 4) to Close (kurs zamknięcia)
                if (isset($data[4]) && is_numeric($data[4])) {
                    $rates[$currency] = 1 / floatval($data[4]); // Odwrotność bo mamy XXXPLN
                } else {
                    $success = false;
                    break;
                }
            } else {
                $success = false;
                break;
            }
        } else {
            $success = false;
            break;
        }
    }
    
    if ($success) {
        $cache_data = [
            'timestamp' => time(),
            'rates' => $rates,
            'source' => 'stooq.pl',
            'date' => date('Y-m-d'),
            'time' => date('H:i:s')
        ];
        
        // Zapisz cache
        file_put_contents($cache_file, json_encode($cache_data));
        
        return [
            'rates' => $rates,
            'source' => 'stooq.pl',
            'date' => date('Y-m-d'),
            'time' => date('H:i:s')
        ];
    }
    
    // Fallback - statyczne kursy
    return [
        'rates' => [
            'PLN' => 1,
            'USD' => 0.2475, // ~4.04 PLN
            'EUR' => 0.2340, // ~4.27 PLN
            'GBP' => 0.1990, // ~5.03 PLN
            'CHF' => 0.2200  // ~4.55 PLN
        ],
        'source' => 'kursy awaryjne (statyczne)',
        'date' => date('Y-m-d'),
        'time' => date('H:i:s')
    ];
}

// Funkcja do konwersji waluty
function convertCurrency($amount, $from, $to, $rates) {
    if ($from === $to) return $amount;
    
    // Konwertuj do PLN, potem do docelowej waluty
    $in_pln = $amount / $rates[$from];
    return $in_pln * $rates[$to];
}
?>