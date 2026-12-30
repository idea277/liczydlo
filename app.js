let currentSession = {
    eventKey: null,
    userName: null,
    isFounder: false,
    event: null,
    expenses: [],
    separateCurrencies: false
};

let managementParticipants = [];

function showScreen(screenId) {
    document.querySelectorAll('.screen').forEach(s => s.classList.remove('active'));
    document.getElementById(screenId).classList.add('active');
}

function showMessage(text, type = 'success') {
    const msg = document.getElementById('message');
    msg.textContent = text;
    msg.className = 'message ' + type;
    msg.style.display = 'block';
    
    setTimeout(() => {
        msg.style.display = 'none';
    }, 4000);
}

async function showValidationError(text) {
    showMessage(text, 'error');
    const formData = new FormData();
    formData.append('action', 'invalid_form');
    try {
        const response = await fetch('api.php', { method: 'POST', body: formData });
        const result = await response.json();
        showMessage(text + ' ' + result.message, 'error');
    } catch (error) {
        showMessage(text + ' Nie udało się zgłosić błędu do serwera.', 'error');
    }
}

let invalidFormPending = false;
document.addEventListener('invalid', () => {
    if (invalidFormPending) return;
    invalidFormPending = true;
    setTimeout(() => {
        invalidFormPending = false;
        showValidationError('Sprawdź wymagane pola formularza.');
    }, 0);
}, true);

function getCreationParticipantNames() {
    const founder = document.getElementById('founderName').value.trim();
    const names = document.getElementById('participants').value
        .split('\n')
        .map(name => name.trim())
        .filter(name => name.length > 0);

    return [...new Set([founder, ...names].filter(name => name.length > 0))];
}

function escapeHtml(value) {
    return value.replace(/[&<>"']/g, character => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;'
    })[character]);
}

function formatParticipantLabel(name, event) {
    const escapedName = escapeHtml(name);
    if (!event.familyMode) {
        return escapedName;
    }

    const parity = Number(event.participants[name]?.parity ?? 1);
    const formattedParity = new Intl.NumberFormat('pl-PL', {
        maximumFractionDigits: 8,
        useGrouping: false
    }).format(parity);
    return escapedName + ' (' + formattedParity + ')';
}

function renderParticipantParities() {
    const list = document.getElementById('participantParitiesList');
    const existingValues = {};
    list.querySelectorAll('input[data-participant-name]').forEach(input => {
        existingValues[input.dataset.participantName] = input.value;
    });

    const names = getCreationParticipantNames();
    document.getElementById('noParticipantsForParity').style.display = names.length ? 'none' : 'block';
    list.innerHTML = names.map(name => {
        const value = Object.prototype.hasOwnProperty.call(existingValues, name) ? existingValues[name] : '1';
        return '<div class="parity-row"><label for="parity-' + escapeHtml(name) + '">' +
            escapeHtml(name) + '</label><input type="text" inputmode="decimal" pattern="[0-9]+([.,][0-9]+)?" required ' +
            'id="parity-' + escapeHtml(name) + '" data-participant-name="' + escapeHtml(name) +
            '" value="' + escapeHtml(value) + '"></div>';
    }).join('');
}

function toggleFamilyMode() {
    const enabled = document.getElementById('familyMode').checked;
    document.getElementById('participantParities').style.display = enabled ? 'block' : 'none';
    if (enabled) {
        renderParticipantParities();
    }
}

document.getElementById('familyMode').addEventListener('change', toggleFamilyMode);
document.getElementById('founderName').addEventListener('input', () => {
    if (document.getElementById('familyMode').checked) renderParticipantParities();
});
document.getElementById('participants').addEventListener('input', () => {
    if (document.getElementById('familyMode').checked) renderParticipantParities();
});

// Tworzenie nowej imprezy
document.getElementById('createEventForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    
    const founder = document.getElementById('founderName').value.trim();
    const eventName = document.getElementById('eventName').value.trim();
    const pin = document.getElementById('founderPin').value;
    const multiCurrency = document.getElementById('multiCurrency').checked;
    const familyMode = document.getElementById('familyMode').checked;
    const participants = getCreationParticipantNames();
    const participantParities = {};

    if (familyMode) {
        for (const input of document.querySelectorAll('#participantParitiesList input[data-participant-name]')) {
            const parity = Number(input.value.replace(',', '.'));
            if (!Number.isFinite(parity) || parity <= 0) {
                showValidationError('Parytet każdej osoby musi być większy od zera');
                return;
            }
            participantParities[input.dataset.participantName] = parity;
        }
    }
    
    const formData = new FormData();
    formData.append('action', 'create_event');
    formData.append('founder', founder);
    formData.append('eventName', eventName);
    formData.append('comment', document.getElementById('eventComment').value);
    formData.append('pin', pin);
    formData.append('multiCurrency', multiCurrency);
    formData.append('participants', JSON.stringify(participants));
    formData.append('familyMode', familyMode);
    formData.append('participantParities', JSON.stringify(participantParities));
    
    const response = await fetch('api.php', {
        method: 'POST',
        body: formData
    });
    
    const result = await response.json();
    
    if (result.success) {
        currentSession.eventKey = result.eventKey;
        currentSession.userName = result.userName;
        currentSession.isFounder = true;
        
        showMessage(result.message, 'success');
        loadExpenses();
    } else {
        showMessage(result.message, 'error');
    }
});

// Podgląd wydatków (bez logowania)
document.getElementById('viewExpensesForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    
    const founder = document.getElementById('viewFounder').value.trim();
    const eventName = document.getElementById('viewEventName').value.trim();
    
    const formData = new FormData();
    formData.append('action', 'check_event');
    formData.append('founder', founder);
    formData.append('eventName', eventName);
    
    const response = await fetch('api.php', {
        method: 'POST',
        body: formData
    });
    
    const result = await response.json();
    
    if (result.success) {
        displayReadOnlyExpenses(result.eventKey, result.event);
    } else {
        showMessage(result.message, 'error');
    }
});

async function displayReadOnlyExpenses(eventKey, event) {
    // Spróbuj obu trybów
    for (const separateMode of [false, true]) {
        const formData = new FormData();
        formData.append('action', 'get_expenses');
        formData.append('eventKey', eventKey);
        formData.append('separateCurrencies', separateMode ? 'true' : 'false');
        
        const response = await fetch('api.php', {
            method: 'POST',
            body: formData
        });
        
        const result = await response.json();
        
        if (result.success && separateMode === false) {
            // Pierwsza próba - tryb unified
            const container = document.getElementById('viewExpensesResult');
            let html = '<div class="expenses-display">';
            html += '<h3>Impreza: ' + escapeHtml(event.eventName) + '</h3>';
            if (event.comment) html += '<p class="user-comment">' + escapeHtml(event.comment) + '</p>';
            
            // Przycisk przełączania (jeśli są różne waluty)
            if (result.hasMultipleCurrencies) {
                html += '<button class="btn btn-info" onclick="toggleReadOnlyMode(\'' + eventKey + '\', ' + !separateMode + ')">🔄 Rozlicz waluty osobno - nie przeliczaj</button>';
            }
            
            // Informacja o kursach (tylko dla użytych walut)
            if (result.hasMultipleCurrencies && result.rateInfo && !result.separateCurrencies) {
                html += '<div class="rate-info">';
                html += '<strong>Kursy walut (przeliczenie do PLN):</strong><br>';
                const usedCurrencies = result.currenciesUsed.filter(c => c !== 'PLN');
                const rateStrings = [];
                for (const curr of usedCurrencies) {
                    rateStrings.push(curr + '/PLN: ' + (1 / result.rates[curr]).toFixed(4));
                }
                html += rateStrings.join(' | ') + '<br>';
                html += '<small>Pobrano dnia ' + result.rateInfo.date + ' o godz. ' + result.rateInfo.time;
                html += ' ze strony ' + result.rateInfo.source + '</small>';
                html += '</div>';
            }
            
            if (result.separateCurrencies) {
                html += '<div class="currency-mode-info">Tryb: Rozliczanie osobne dla każdej waluty (bez przeliczania)</div>';
            }
            
            html += '<h4>Saldo uczestników:</h4>';
            
            for (const [name, balances] of Object.entries(result.balances)) {
                html += '<div class="balance-item">';
                html += '<span><strong>' + formatParticipantLabel(name, event) + ':</strong></span>';
                html += '<span>';
                
                if (result.separateCurrencies) {
                    // Pokaż każdą walutę osobno
                    let currencyBalances = [];
                    for (const [curr, val] of Object.entries(balances)) {
                        const colorClass = val > 0 ? 'balance-positive' : (val < 0 ? 'balance-negative' : 'balance-zero');
                        currencyBalances.push('<span class="' + colorClass + '">' + val.toFixed(2) + ' ' + curr + '</span>');
                    }
                    html += currencyBalances.join(' | ');
                } else {
                    const mainBalance = balances['PLN'];
                    const colorClass = mainBalance > 0 ? 'balance-positive' : (mainBalance < 0 ? 'balance-negative' : 'balance-zero');
                    html += '<span class="' + colorClass + '">' + mainBalance.toFixed(2) + ' PLN</span>';
                    
                    if (result.hasMultipleCurrencies) {
                        let currencies = [];
                        for (const [curr, val] of Object.entries(balances)) {
                            if (curr !== 'PLN') {
                                const colorClass2 = val > 0 ? 'balance-positive' : (val < 0 ? 'balance-negative' : 'balance-zero');
                                currencies.push('<span class="' + colorClass2 + '">' + val.toFixed(2) + ' ' + curr + '</span>');
                            }
                        }
                        if (currencies.length > 0) {
                            html += '<br><span class="currencies">(' + currencies.join(', ') + ')</span>';
                        }
                    }
                }
                html += '</span></div>';
            }
            
            html += '<h4>Wydatki:</h4>';
            if (result.expenses.length === 0) {
                html += '<p>Brak wydatków</p>';
            } else {
                for (const expense of result.expenses) {
                    html += '<div class="expense-item">';
                    html += '<div class="expense-header">';
                    html += '<span class="expense-name">' + escapeHtml(expense.name) + '</span>';
                    html += '<span class="expense-amount">' + expense.amount.toFixed(2) + ' ' + expense.currency + '</span>';
                    html += '</div>';
                    html += '<div class="expense-details">';
                    html += 'Zapłacił: <strong>' + formatParticipantLabel(expense.paidBy, event) + '</strong> | ';
                    html += 'Uczestnicy: ' + expense.participants.map(name => formatParticipantLabel(name, event)).join(', ');
                    html += ' | ' + expense.date;
                    html += '</div>';
                    if (expense.comment) html += '<p class="user-comment">' + escapeHtml(expense.comment) + '</p>';
                    html += '</div>';
                }
            }
            
            html += '</div>';
            container.innerHTML = html;
            break;
        }
    }
}

async function toggleReadOnlyMode(eventKey, separateMode) {
    const formData = new FormData();
    formData.append('action', 'get_expenses');
    formData.append('eventKey', eventKey);
    formData.append('separateCurrencies', separateMode ? 'true' : 'false');
    
    const response = await fetch('api.php', {
        method: 'POST',
        body: formData
    });
    
    const result = await response.json();
    
    if (result.success) {
        const event = result.event;
        const container = document.getElementById('viewExpensesResult');
        let html = '<div class="expenses-display">';
        html += '<h3>Impreza: ' + escapeHtml(event.eventName) + '</h3>';
        if (event.comment) html += '<p class="user-comment">' + escapeHtml(event.comment) + '</p>';
        
        // Przycisk przełączania
        if (result.hasMultipleCurrencies) {
            const btnText = separateMode 
                ? '🔄 Rozlicz waluty razem - przeliczaj po kursie'
                : '🔄 Rozlicz waluty osobno - nie przeliczaj';
            html += '<button class="btn btn-info" onclick="toggleReadOnlyMode(\'' + eventKey + '\', ' + !separateMode + ')">' + btnText + '</button>';
        }
        
        // Informacja o kursach (tylko dla użytych walut, tylko w trybie unified)
        if (result.hasMultipleCurrencies && result.rateInfo && !result.separateCurrencies) {
            html += '<div class="rate-info">';
            html += '<strong>Kursy walut (przeliczenie do PLN):</strong><br>';
            const usedCurrencies = result.currenciesUsed.filter(c => c !== 'PLN');
            const rateStrings = [];
            for (const curr of usedCurrencies) {
                rateStrings.push(curr + '/PLN: ' + (1 / result.rates[curr]).toFixed(4));
            }
            html += rateStrings.join(' | ') + '<br>';
            html += '<small>Pobrano dnia ' + result.rateInfo.date + ' o godz. ' + result.rateInfo.time;
            html += ' ze strony ' + result.rateInfo.source + '</small>';
            html += '</div>';
        }
        
        if (result.separateCurrencies) {
            html += '<div class="currency-mode-info">Tryb: Rozliczanie osobne dla każdej waluty (bez przeliczania)</div>';
        }
        
        html += '<h4>Saldo uczestników:</h4>';
        
        for (const [name, balances] of Object.entries(result.balances)) {
            html += '<div class="balance-item">';
            html += '<span><strong>' + formatParticipantLabel(name, event) + ':</strong></span>';
            html += '<span>';
            
            if (result.separateCurrencies) {
                let currencyBalances = [];
                for (const [curr, val] of Object.entries(balances)) {
                    const colorClass = val > 0 ? 'balance-positive' : (val < 0 ? 'balance-negative' : 'balance-zero');
                    currencyBalances.push('<span class="' + colorClass + '">' + val.toFixed(2) + ' ' + curr + '</span>');
                }
                html += currencyBalances.join(' | ');
            } else {
                const mainBalance = balances['PLN'];
                const colorClass = mainBalance > 0 ? 'balance-positive' : (mainBalance < 0 ? 'balance-negative' : 'balance-zero');
                html += '<span class="' + colorClass + '">' + mainBalance.toFixed(2) + ' PLN</span>';
                
                if (result.hasMultipleCurrencies) {
                    let currencies = [];
                    for (const [curr, val] of Object.entries(balances)) {
                        if (curr !== 'PLN') {
                            const colorClass2 = val > 0 ? 'balance-positive' : (val < 0 ? 'balance-negative' : 'balance-zero');
                            currencies.push('<span class="' + colorClass2 + '">' + val.toFixed(2) + ' ' + curr + '</span>');
                        }
                    }
                    if (currencies.length > 0) {
                        html += '<br><span class="currencies">(' + currencies.join(', ') + ')</span>';
                    }
                }
            }
            html += '</span></div>';
        }
        
        html += '<h4>Wydatki:</h4>';
        if (result.expenses.length === 0) {
            html += '<p>Brak wydatków</p>';
        } else {
            for (const expense of result.expenses) {
                html += '<div class="expense-item">';
                html += '<div class="expense-header">';
                html += '<span class="expense-name">' + escapeHtml(expense.name) + '</span>';
                html += '<span class="expense-amount">' + expense.amount.toFixed(2) + ' ' + expense.currency + '</span>';
                html += '</div>';
                html += '<div class="expense-details">';
                html += 'Zapłacił: <strong>' + formatParticipantLabel(expense.paidBy, event) + '</strong> | ';
                html += 'Uczestnicy: ' + expense.participants.map(name => formatParticipantLabel(name, event)).join(', ');
                html += ' | ' + expense.date;
                html += '</div>';
                if (expense.comment) html += '<p class="user-comment">' + escapeHtml(expense.comment) + '</p>';
                html += '</div>';
            }
        }
        
        html += '</div>';
        container.innerHTML = html;
    }
}


// Logowanie istniejącego uczestnika
document.getElementById('loginForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    
    const founder = document.getElementById('loginFounder').value.trim();
    const eventName = document.getElementById('loginEventName').value.trim();
    const userName = document.getElementById('loginUserName').value.trim();
    const pin = document.getElementById('loginPin').value;
    
    const formData = new FormData();
    formData.append('action', 'login');
    formData.append('founder', founder);
    formData.append('eventName', eventName);
    formData.append('userName', userName);
    formData.append('pin', pin);
    
    const response = await fetch('api.php', {
        method: 'POST',
        body: formData
    });
    
    const result = await response.json();
    
    if (result.success) {
        currentSession.eventKey = result.eventKey;
        currentSession.userName = result.userName;
        currentSession.isFounder = result.isFounder;
        
        showMessage(result.message, 'success');
        loadExpenses();
    } else {
        showMessage(result.message, 'error');
    }
});

// Rejestracja nowego uczestnika
async function loadAvailableParticipants() {
    const founder = document.getElementById('regFounder').value.trim();
    const eventName = document.getElementById('regEventName').value.trim();
    
    const formData = new FormData();
    formData.append('action', 'check_event');
    formData.append('founder', founder);
    formData.append('eventName', eventName);
    
    const response = await fetch('api.php', {
        method: 'POST',
        body: formData
    });
    
    const result = await response.json();
    
    if (result.success) {
        const available = [];
        for (const [name, participant] of Object.entries(result.event.participants)) {
            if (!participant.loggedIn) {
                available.push(name);
            }
        }
        
        if (available.length === 0) {
            showMessage('Wszyscy uczestnicy już się zarejestrowali', 'error');
            return;
        }
        
        const container = document.getElementById('participantsList');
        let html = '';
        for (const name of available) {
            html += '<button class="btn btn-secondary" style="margin: 5px;" onclick="selectParticipant(\'' + name + '\', \'' + founder + '\', \'' + eventName + '\')">' + name + '</button>';
        }
        container.innerHTML = html;
        
        document.getElementById('availableParticipants').style.display = 'block';
    } else {
        showMessage(result.message, 'error');
    }
}

let selectedParticipant = null;
let selectedFounder = null;
let selectedEventName = null;

function selectParticipant(name, founder, eventName) {
    selectedParticipant = name;
    selectedFounder = founder;
    selectedEventName = eventName;
    
    document.getElementById('setPinSection').style.display = 'block';
    showMessage('Wybrano: ' + name + '. Teraz ustaw swój PIN.', 'success');
}

async function registerWithPin() {
    const pin = document.getElementById('regPin').value;
    
    if (pin.length !== 4 || !/^\d+$/.test(pin)) {
        showValidationError('PIN musi mieć 4 cyfry');
        return;
    }
    
    const formData = new FormData();
    formData.append('action', 'register_participant');
    formData.append('founder', selectedFounder);
    formData.append('eventName', selectedEventName);
    formData.append('userName', selectedParticipant);
    formData.append('pin', pin);
    
    const response = await fetch('api.php', {
        method: 'POST',
        body: formData
    });
    
    const result = await response.json();
    
    if (result.success) {
        currentSession.eventKey = result.eventKey;
        currentSession.userName = result.userName;
        currentSession.isFounder = false;
        
        showMessage(result.message, 'success');
        loadExpenses();
    } else {
        showMessage(result.message, 'error');
    }
}

// Przełączanie trybu rozliczania walut
function toggleCurrencyMode() {
    currentSession.separateCurrencies = !currentSession.separateCurrencies;
    loadExpenses();
}

// Ładowanie i wyświetlanie wydatków
async function loadExpenses() {
    const formData = new FormData();
    formData.append('action', 'get_expenses');
    formData.append('eventKey', currentSession.eventKey);
    formData.append('separateCurrencies', currentSession.separateCurrencies ? 'true' : 'false');
    
    const response = await fetch('api.php', {
        method: 'POST',
        body: formData
    });
    
    const result = await response.json();
    
    if (result.success) {
        currentSession.event = result.event;
        currentSession.expenses = result.expenses;
        displayExpenses(result);
        showScreen('expensesScreen');
    } else {
        showMessage(result.message, 'error');
    }
}
function displayExpenses(data) {
    document.getElementById('expensesTitle').textContent = data.event.eventName;
    document.getElementById('eventCommentDisplay').textContent = data.event.comment || '';
    document.getElementById('currentUser').textContent = currentSession.userName;
    document.getElementById('eventManagement').style.display = currentSession.isFounder ? 'block' : 'none';
    
    // Ukryj walutę jeśli nie multiCurrency
    document.getElementById('currencyGroup').style.display = data.event.multiCurrency ? 'block' : 'none';
    
    // Wyświetl saldo
    let balancesHtml = '';
    
    // Przycisk przełączania trybu (tylko dla wielu walut)
    if (data.hasMultipleCurrencies) {
        const btnText = currentSession.separateCurrencies 
            ? '🔄 Rozlicz waluty razem - przeliczaj po kursie'
            : '🔄 Rozlicz waluty osobno - nie przeliczaj';
        balancesHtml += '<button class="btn btn-info" onclick="toggleCurrencyMode()">' + btnText + '</button>';
        
        if (currentSession.separateCurrencies) {
            balancesHtml += '<div class="currency-mode-info">Tryb: Rozliczanie osobne dla każdej waluty (bez przeliczania)</div>';
        }
    }
    
    // Informacja o kursach walut (tylko dla użytych walut, tylko w trybie unified)
    if (data.hasMultipleCurrencies && data.rateInfo && !currentSession.separateCurrencies) {
        balancesHtml += '<div class="rate-info">';
        balancesHtml += '<strong>Kursy walut (przeliczenie do PLN):</strong><br>';
        const usedCurrencies = data.currenciesUsed.filter(c => c !== 'PLN');
        const rateStrings = [];
        for (const curr of usedCurrencies) {
            rateStrings.push(curr + '/PLN: ' + (1 / data.rates[curr]).toFixed(4));
        }
        balancesHtml += rateStrings.join(' | ') + '<br>';
        balancesHtml += '<small>Pobrano dnia ' + data.rateInfo.date + ' o godz. ' + data.rateInfo.time;
        balancesHtml += ' ze strony ' + data.rateInfo.source + '</small>';
        balancesHtml += '</div>';
    }
    
    for (const [name, balances] of Object.entries(data.balances)) {
        balancesHtml += '<div class="balance-item">';
        balancesHtml += '<span><strong>' + formatParticipantLabel(name, data.event) + ':</strong></span>';
        balancesHtml += '<span>';
        
        if (currentSession.separateCurrencies) {
            // Pokaż każdą walutę osobno
            let currencyBalances = [];
            for (const [curr, val] of Object.entries(balances)) {
                const colorClass = val > 0 ? 'balance-positive' : (val < 0 ? 'balance-negative' : 'balance-zero');
                currencyBalances.push('<span class="' + colorClass + '">' + val.toFixed(2) + ' ' + curr + '</span>');
            }
            balancesHtml += currencyBalances.join(' | ');
        } else {
            // Pokaż główną walutę (PLN) i inne w nawiasach
            const mainBalance = balances['PLN'];
            const colorClass = mainBalance > 0 ? 'balance-positive' : (mainBalance < 0 ? 'balance-negative' : 'balance-zero');
            balancesHtml += '<span class="' + colorClass + '">' + mainBalance.toFixed(2) + ' PLN</span>';
            
            if (data.hasMultipleCurrencies) {
                let currencies = [];
                for (const [curr, val] of Object.entries(balances)) {
                    if (curr !== 'PLN') {
                        const colorClass2 = val > 0 ? 'balance-positive' : (val < 0 ? 'balance-negative' : 'balance-zero');
                        currencies.push('<span class="' + colorClass2 + '">' + val.toFixed(2) + ' ' + curr + '</span>');
                    }
                }
                if (currencies.length > 0) {
                    balancesHtml += '<br><span class="currencies">(' + currencies.join(', ') + ')</span>';
                }
            }
        }
        
        balancesHtml += '</span></div>';
    }
    document.getElementById('balancesList').innerHTML = balancesHtml;

    
    // Wyświetl wydatki
    let expensesHtml = '';
    if (data.expenses.length === 0) {
        expensesHtml = '<p>Brak wydatków</p>';
    } else {
        for (const [index, expense] of data.expenses.entries()) {
            const canDelete = expense.paidBy === currentSession.userName || currentSession.isFounder;
            
            expensesHtml += '<div class="expense-item">';
            expensesHtml += '<div class="expense-header">';
            expensesHtml += '<span class="expense-name">' + escapeHtml(expense.name) + '</span>';
            expensesHtml += '<div>';
            expensesHtml += '<span class="expense-amount">' + expense.amount.toFixed(2) + ' ' + expense.currency + '</span>';
            if (canDelete) {
                expensesHtml += ' <button class="btn btn-danger" onclick="deleteExpense(\'' + expense.id + '\')">Usuń</button>';
            }
            expensesHtml += '</div>';
            expensesHtml += '</div>';
            expensesHtml += '<div class="expense-details">';
            expensesHtml += 'Zapłacił: <strong>' + formatParticipantLabel(expense.paidBy, data.event) + '</strong> | ';
            expensesHtml += 'Uczestnicy: ' + expense.participants.map(name => formatParticipantLabel(name, data.event)).join(', ');
            expensesHtml += ' | ' + expense.date;
            expensesHtml += '</div>';
            if (expense.comment) expensesHtml += '<p class="user-comment">' + escapeHtml(expense.comment) + '</p>';
            if (canDelete) {
                expensesHtml += '<button class="btn btn-info" type="button" onclick="editExpenseComment(' + index + ')">Edytuj komentarz</button>';
                expensesHtml += '<div id="expense-comment-edit-' + index + '" style="display:none;">' +
                    '<label for="expense-comment-' + index + '">Komentarz do wydatku (do 1000 znaków):</label>' +
                    '<textarea class="expense-comment-editor" id="expense-comment-' + index + '" maxlength="1000">' +
                    escapeHtml(expense.comment || '') + '</textarea>' +
                    '<button type="button" class="btn btn-primary" onclick="saveExpenseComment(' + index + ')">Zapisz komentarz</button></div>';
            }
            expensesHtml += '</div>';
        }
    }
    document.getElementById('expensesList').innerHTML = expensesHtml;
    
    // Checkboxy uczestników
    let participantsHtml = '';
    for (const name of Object.keys(data.event.participants)) {
        participantsHtml += '<label class="participant-checkbox">';
        participantsHtml += '<input type="checkbox" name="participant" value="' + escapeHtml(name) + '" checked> ' +
            formatParticipantLabel(name, data.event);
        participantsHtml += '</label>';
    }
    document.getElementById('participantsCheckboxes').innerHTML = participantsHtml;
}

function toggleEventManagement() {
    const form = document.getElementById('eventManagementForm');
    const opening = form.style.display === 'none';
    if (opening) {
        document.getElementById('managedEventName').value = currentSession.event.eventName;
        document.getElementById('managedEventComment').value = currentSession.event.comment || '';
        managementParticipants = Object.entries(currentSession.event.participants).map(([name, participant]) => ({
            name,
            parity: participant.parity || 1
        }));
        renderManagedParticipants();
    }
    form.style.display = opening ? 'block' : 'none';
}

function renderManagedParticipants() {
    const list = document.getElementById('manageParticipantsList');
    list.innerHTML = managementParticipants.map((participant, index) => {
        const isFounder = participant.name === currentSession.event.founder;
        let row = '<div class="managed-participant parity-row">';
        row += '<strong>' + escapeHtml(participant.name) + (isFounder ? ' (założyciel)' : '') + '</strong>';
        if (currentSession.event.familyMode) {
            row += '<label class="managed-parity-label" for="managed-parity-' + index + '">Parytet</label>';
            row += '<input type="text" inputmode="decimal" pattern="[0-9]+([.,][0-9]+)?" ' +
                'id="managed-parity-' + index + '" data-managed-parity="' + index + '" value="' +
                escapeHtml(String(participant.parity)) + '">';
        }
        if (!isFounder) {
            row += '<button class="btn btn-danger" type="button" data-remove-participant="' + index + '">Usuń</button>';
        }
        row += '</div>';
        return row;
    }).join('');

    list.querySelectorAll('[data-remove-participant]').forEach(button => {
        button.addEventListener('click', () => {
            managementParticipants.splice(Number(button.dataset.removeParticipant), 1);
            renderManagedParticipants();
        });
    });
    list.querySelectorAll('[data-managed-parity]').forEach(input => {
        input.addEventListener('input', () => {
            managementParticipants[Number(input.dataset.managedParity)].parity = input.value;
        });
    });
}

function addManagedParticipant() {
    const input = document.getElementById('newParticipantName');
    const name = input.value.trim();
    if (!name) {
        showValidationError('Wpisz imię uczestnika');
        return;
    }
    if (managementParticipants.some(participant => participant.name.toLowerCase() === name.toLowerCase())) {
        showValidationError('Taki uczestnik już istnieje');
        return;
    }
    managementParticipants.push({ name, parity: 1 });
    input.value = '';
    renderManagedParticipants();
}

async function saveEventParticipants() {
    const eventName = document.getElementById('managedEventName').value.trim();
    if (!eventName) {
        showValidationError('Nazwa imprezy jest wymagana');
        return;
    }

    for (const input of document.querySelectorAll('[data-managed-parity]')) {
        const parity = Number(input.value.replace(',', '.'));
        if (!Number.isFinite(parity) || parity <= 0) {
            showValidationError('Parytet każdej osoby musi być większy od zera');
            return;
        }
        managementParticipants[Number(input.dataset.managedParity)].parity = parity;
    }

    const participantNames = managementParticipants.map(participant => participant.name);
    const removedNames = Object.keys(currentSession.event.participants)
        .filter(name => !participantNames.includes(name));
    const removedPayers = [...new Set(currentSession.expenses
        .filter(expense => removedNames.includes(expense.paidBy))
        .map(expense => expense.paidBy))];

    if (removedPayers.length > 0 && !confirm(
        'Ta osoba dopisała wydatki, czy na pewno ją usunąć? Jej wydatki będą usunięte i wszystko przeliczone na nowo.'
    )) {
        return;
    }

    const founderPin = prompt('Podaj PIN założyciela, aby potwierdzić edycję:');
    if (founderPin === null) {
        return;
    }

    const formData = new FormData();
    formData.append('action', 'update_participants');
    formData.append('eventKey', currentSession.eventKey);
    formData.append('founder', currentSession.event.founder);
    formData.append('pin', founderPin);
    formData.append('eventName', eventName);
    formData.append('comment', document.getElementById('managedEventComment').value);
    formData.append('participants', JSON.stringify(managementParticipants));

    const response = await fetch('api.php', { method: 'POST', body: formData });
    const result = await response.json();

    if (result.success) {
        currentSession.eventKey = result.eventKey;
        showMessage(result.message, 'success');
        document.getElementById('eventManagementForm').style.display = 'none';
        await loadExpenses();
    } else {
        showMessage(result.message, 'error');
    }
}

function toggleParticipants() {
    const allChecked = document.getElementById('allParticipants').checked;
    document.getElementById('participantsCheckboxes').style.display = allChecked ? 'none' : 'block';
}

// Dodawanie wydatku
document.getElementById('addExpenseForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    
    const expenseName = document.getElementById('expenseName').value.trim();
    const amount = parseFloat(document.getElementById('expenseAmount').value);
    const currency = document.getElementById('expenseCurrency').value;
    const allParticipants = document.getElementById('allParticipants').checked;
    
    let participants = [];
    if (allParticipants) {
        participants = Object.keys(currentSession.event.participants);
    } else {
        const checkboxes = document.querySelectorAll('input[name="participant"]:checked');
        checkboxes.forEach(cb => participants.push(cb.value));
    }
    
    if (participants.length === 0) {
        showValidationError('Wybierz co najmniej jednego uczestnika');
        return;
    }
    
    const formData = new FormData();
    formData.append('action', 'add_expense');
    formData.append('eventKey', currentSession.eventKey);
    formData.append('userName', currentSession.userName);
    formData.append('expenseName', expenseName);
    formData.append('comment', document.getElementById('expenseComment').value);
    formData.append('amount', amount);
    formData.append('currency', currency);
    formData.append('participants', JSON.stringify(participants));
    
    const response = await fetch('api.php', {
        method: 'POST',
        body: formData
    });
    
    const result = await response.json();
    
    if (result.success) {
        showMessage(result.message, 'success');
        document.getElementById('addExpenseForm').reset();
        document.getElementById('allParticipants').checked = true;
        toggleParticipants();
        loadExpenses();
    } else {
        showMessage(result.message, 'error');
    }
});

function editExpenseComment(index) {
    const editor = document.getElementById('expense-comment-edit-' + index);
    editor.style.display = editor.style.display === 'none' ? 'block' : 'none';
}

async function saveExpenseComment(index) {
    const pin = prompt('Podaj swój PIN, aby zapisać komentarz:');
    if (pin === null) return;
    const formData = new FormData();
    formData.append('action', 'update_expense_comment');
    formData.append('eventKey', currentSession.eventKey);
    formData.append('userName', currentSession.userName);
    formData.append('expenseId', currentSession.expenses[index].id);
    formData.append('pin', pin);
    formData.append('comment', document.getElementById('expense-comment-' + index).value);
    const response = await fetch('api.php', { method: 'POST', body: formData });
    const result = await response.json();
    showMessage(result.message, result.success ? 'success' : 'error');
    if (result.success) await loadExpenses();
}

async function deleteExpense(expenseId) {
    if (!confirm('Czy na pewno usunąć ten wydatek?')) {
        return;
    }
    
    const formData = new FormData();
    formData.append('action', 'delete_expense');
    formData.append('eventKey', currentSession.eventKey);
    formData.append('userName', currentSession.userName);
    formData.append('expenseId', expenseId);
    formData.append('isFounder', currentSession.isFounder);
    
    const response = await fetch('api.php', {
        method: 'POST',
        body: formData
    });
    
    const result = await response.json();
    
    if (result.success) {
        showMessage(result.message, 'success');
        loadExpenses();
    } else {
        showMessage(result.message, 'error');
    }
}

function logout() {
    currentSession = {
        eventKey: null,
        userName: null,
        isFounder: false,
        event: null,
        expenses: [],
        separateCurrencies: false
    };
    showScreen('startScreen');
}




