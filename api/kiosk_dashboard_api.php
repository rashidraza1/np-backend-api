<?php
require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

function clean_range($range) {
    $allowed = array('today', '7_days', '14_days', '30_days', '6_months', '1_year');
    return in_array($range, $allowed, true) ? $range : 'today';
}

function clean_transaction_type($type) {
    $allowed = array('cash', 'card', 'both');
    return in_array($type, $allowed, true) ? $type : 'both';
}

function range_start_date($range) {
    $today = new DateTime('today');
    switch ($range) {
        case '7_days':
            $today->modify('-6 days');
            break;
        case '14_days':
            $today->modify('-13 days');
            break;
        case '30_days':
            $today->modify('-29 days');
            break;
        case '6_months':
            $today->modify('-6 months');
            break;
        case '1_year':
            $today->modify('-1 year');
            break;
        case 'today':
        default:
            break;
    }
    return $today->format('Y-m-d');
}

function money_float($value) {
    if ($value === null || $value === '') return 0.0;
    return (float)$value;
}

function int_value($value) {
    if ($value === null || $value === '') return 0;
    return (int)$value;
}

function dashboard_date_expr() {
    return "DATE(COALESCE(tm.CreationDateTime, CONCAT(tm.TransactionDate, ' 00:00:00')))";
}

function dashboard_datetime_expr() {
    return "COALESCE(tm.CreationDateTime, CONCAT(tm.TransactionDate, ' 00:00:00'))";
}

function payment_subquery() {
    return "
        SELECT
            TransactionID,
            COUNT(*) AS details_count,
            SUM(CASE WHEN PaymentType = 1 THEN IFNULL(AmountPaid, 0) ELSE 0 END) AS cash_amount,
            SUM(CASE WHEN PaymentType = 2 THEN IFNULL(AmountPaid, 0) ELSE 0 END) AS card_amount
        FROM ps_transactions_details
        GROUP BY TransactionID
    ";
}

function sales_order_subquery() {
    return "
        SELECT
            TransactionID,
            GROUP_CONCAT(DISTINCT SalesOrderNumber ORDER BY SalesOrderNumber SEPARATOR ', ') AS SalesOrderNumber,
            GROUP_CONCAT(DISTINCT CompanyName ORDER BY CompanyName SEPARATOR ', ') AS CompanyName
        FROM ps_transactions_salesorders
        GROUP BY TransactionID
    ";
}

function transaction_base_sql($range) {
    $start = range_start_date($range);
    $dateExpr = dashboard_date_expr();
    $dateTimeExpr = dashboard_datetime_expr();
    $paymentSub = payment_subquery();
    $salesOrderSub = sales_order_subquery();

    $sql = "
        SELECT
            tm.TableID AS transaction_id,
            tm.TransactionDate AS transaction_date,
            {$dateTimeExpr} AS created_at,
            tm.TransactionReferenceNumber,
            tm.TotalAmountDue,
            tm.MobileNumber,
            tm.PaymentType AS master_payment_type,
            IFNULL(p.details_count, 0) AS details_count,
            CASE
                WHEN IFNULL(p.details_count, 0) > 0 THEN IFNULL(p.cash_amount, 0)
                WHEN tm.PaymentType = 1 THEN IFNULL(tm.TotalAmountDue, 0)
                ELSE 0
            END AS cash_amount,
            CASE
                WHEN IFNULL(p.details_count, 0) > 0 THEN IFNULL(p.card_amount, 0)
                WHEN tm.PaymentType = 2 THEN IFNULL(tm.TotalAmountDue, 0)
                ELSE 0
            END AS card_amount,
            IFNULL(so.SalesOrderNumber, tm.TransactionReferenceNumber) AS SalesOrderNumber,
            IFNULL(so.CompanyName, '') AS CompanyName
        FROM ps_transactions_master tm
        LEFT JOIN ({$paymentSub}) p ON p.TransactionID = tm.TableID
        LEFT JOIN ({$salesOrderSub}) so ON so.TransactionID = tm.TableID
        WHERE {$dateExpr} >= :start_date
    ";

    return array($sql, $start);
}

function get_summary(PDO $pdo, $range) {
    list($baseSql, $startDate) = transaction_base_sql($range);
    $sql = "
        SELECT
            COUNT(*) AS txns,
            IFNULL(SUM(cash_amount + card_amount), 0) AS total,
            IFNULL(SUM(cash_amount), 0) AS cash,
            IFNULL(SUM(card_amount), 0) AS card,
            IFNULL(MAX(CASE WHEN cash_amount > 0 THEN cash_amount END), 0) AS cashHigh,
            IFNULL(MIN(CASE WHEN cash_amount > 0 THEN cash_amount END), 0) AS cashLow,
            IFNULL(MAX(CASE WHEN card_amount > 0 THEN card_amount END), 0) AS cardHigh,
            IFNULL(MIN(CASE WHEN card_amount > 0 THEN card_amount END), 0) AS cardLow
        FROM ({$baseSql}) x
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array(':start_date' => $startDate));
    $row = $stmt->fetch();

    return array(
        'total' => money_float($row['total'] ?? 0),
        'cash' => money_float($row['cash'] ?? 0),
        'card' => money_float($row['card'] ?? 0),
        'txns' => int_value($row['txns'] ?? 0),
        'cashHigh' => money_float($row['cashHigh'] ?? 0),
        'cashLow' => money_float($row['cashLow'] ?? 0),
        'cardHigh' => money_float($row['cardHigh'] ?? 0),
        'cardLow' => money_float($row['cardLow'] ?? 0),
    );
}

function get_hourly(PDO $pdo, $range) {
    list($baseSql, $startDate) = transaction_base_sql($range);
    $sql = "
        SELECT
            HOUR(created_at) AS hour_num,
            COUNT(*) AS transactions,
            IFNULL(SUM(cash_amount), 0) AS cash,
            IFNULL(SUM(card_amount), 0) AS card,
            IFNULL(SUM(cash_amount + card_amount), 0) AS total
        FROM ({$baseSql}) x
        GROUP BY HOUR(created_at)
        ORDER BY hour_num
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array(':start_date' => $startDate));
    $rows = $stmt->fetchAll();

    $map = array();
    foreach ($rows as $row) {
        $hour = (int)$row['hour_num'];
        $map[$hour] = array(
            'hour' => str_pad((string)$hour, 2, '0', STR_PAD_LEFT) . ':00',
            'transactions' => int_value($row['transactions'] ?? 0),
            'cash' => money_float($row['cash'] ?? 0),
            'card' => money_float($row['card'] ?? 0),
            'total' => money_float($row['total'] ?? 0),
        );
    }

    $result = array();
    for ($i = 0; $i < 24; $i++) {
        if (isset($map[$i])) {
            $result[] = $map[$i];
        } else {
            $result[] = array(
                'hour' => str_pad((string)$i, 2, '0', STR_PAD_LEFT) . ':00',
                'transactions' => 0,
                'cash' => 0,
                'card' => 0,
                'total' => 0,
            );
        }
    }
    return $result;
}

function get_transactions(PDO $pdo, $range, $transactionType) {
    list($baseSql, $startDate) = transaction_base_sql($range);

    $filter = '';
    if ($transactionType === 'cash') {
        $filter = 'WHERE cash_amount > 0 AND card_amount = 0';
    } elseif ($transactionType === 'card') {
        $filter = 'WHERE card_amount > 0 AND cash_amount = 0';
    } else {
        $filter = '';
    }

    $sql = "
        SELECT * FROM ({$baseSql}) x
        {$filter}
        ORDER BY created_at DESC
        LIMIT 500
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array(':start_date' => $startDate));
    $rows = $stmt->fetchAll();

    $result = array();
    foreach ($rows as $row) {
        $cash = money_float($row['cash_amount'] ?? 0);
        $card = money_float($row['card_amount'] ?? 0);
        $createdAt = $row['created_at'] ?? '';
        $date = '';
        $time = '';
        if ($createdAt) {
            $ts = strtotime($createdAt);
            if ($ts) {
                $date = date('d-m-Y', $ts);
                $time = date('H:i:s', $ts);
            }
        }
        if (!$date && !empty($row['transaction_date'])) {
            $ts = strtotime($row['transaction_date']);
            $date = $ts ? date('d-m-Y', $ts) : $row['transaction_date'];
        }

        $type = 'Credit Card';
        if ($cash > 0 && $card > 0) $type = 'Split';
        elseif ($cash > 0) $type = 'Cash';

        $result[] = array(
            'id' => int_value($row['transaction_id']),
            'date' => $date,
            'time' => $time,
            'mobile' => (string)($row['MobileNumber'] ?? ''),
            'orderNo' => (string)($row['SalesOrderNumber'] ?? $row['TransactionReferenceNumber'] ?? ''),
            'company' => (string)($row['CompanyName'] ?? ''),
            'transactionType' => $type,
            'cash' => $cash,
            'card' => $card,
            'total' => $cash + $card,
        );
    }

    return $result;
}

function get_cassettes(PDO $pdo) {
    $capacity = 70;
    $colors = array('#22c55e', '#38bdf8', '#f59e0b', '#a78bfa');

    // Primary source: configured note routes / recycler cassettes.
    $sql = "
        SELECT denomination, NoteValue, IFNULL(RecycleCount, 0) AS notes, route, LastUpdated
        FROM ps_note_routes
        WHERE route > 0
        ORDER BY route ASC
        LIMIT 4
    ";
    $rows = $pdo->query($sql)->fetchAll();

    // Fallback: count note denominations currently stored in recycler.
    if (!$rows || count($rows) === 0) {
        $sqlFallback = "
            SELECT Denomination AS NoteValue, COUNT(*) AS notes
            FROM ps_denominations
            WHERE IFNULL(Status, 0) = 0
              AND IFNULL(CashBoxStatus, 0) = 0
              AND IFNULL(NoteStored, 0) = 1
            GROUP BY Denomination
            ORDER BY Denomination ASC
            LIMIT 4
        ";
        $rows = $pdo->query($sqlFallback)->fetchAll();
    }

    $result = array();
    foreach ($rows as $index => $row) {
        $noteValue = money_float($row['NoteValue'] ?? $row['denomination'] ?? 0);
        $notes = int_value($row['notes'] ?? $row['RecycleCount'] ?? 0);
        $result[] = array(
            'name' => 'Cassette ' . ($index + 1),
            'denom' => 'AED ' . rtrim(rtrim(number_format($noteValue, 2, '.', ''), '0'), '.'),
            'denominationValue' => $noteValue,
            'notes' => $notes,
            'capacity' => $capacity,
            'amount' => $noteValue * $notes,
            'color' => $colors[$index % count($colors)],
        );
    }

    // Ensure 4 boxes are always returned.
    while (count($result) < 4) {
        $idx = count($result);
        $defaults = array(5, 10, 50, 100);
        $noteValue = $defaults[$idx] ?? 0;
        $result[] = array(
            'name' => 'Cassette ' . ($idx + 1),
            'denom' => 'AED ' . $noteValue,
            'denominationValue' => $noteValue,
            'notes' => 0,
            'capacity' => $capacity,
            'amount' => 0,
            'color' => $colors[$idx % count($colors)],
        );
    }

    return $result;
}

function get_cash_box(PDO $pdo) {
    $capacity = 2000;
    $sql = "
        SELECT COUNT(*) AS notes, IFNULL(SUM(Denomination), 0) AS amount
        FROM ps_denominations
        WHERE IFNULL(Status, 0) = 0
          AND IFNULL(CashBoxStatus, 0) = 0
          AND IFNULL(Denomination, 0) >= 5
          AND IFNULL(NoteStored, 0) <> 1
    ";
    $row = $pdo->query($sql)->fetch();
    return array(
        'notes' => int_value($row['notes'] ?? 0),
        'capacity' => $capacity,
        'amount' => money_float($row['amount'] ?? 0),
    );
}

function get_coin_box(PDO $pdo) {
    $capacity = 2000;
    $sql = "
        SELECT COUNT(*) AS coins, IFNULL(SUM(Denomination), 0) AS amount
        FROM ps_denominations
        WHERE IFNULL(Status, 0) = 0
          AND IFNULL(CashBoxStatus, 0) = 0
          AND IFNULL(Denomination, 0) > 0
          AND IFNULL(Denomination, 0) < 5
    ";
    $row = $pdo->query($sql)->fetch();

    // If your coin box quantity is stored in a different table/device log, update only this function.
    return array(
        'coins' => int_value($row['coins'] ?? 0),
        'capacity' => $capacity,
        'amount' => money_float($row['amount'] ?? 0),
    );
}

function get_amount_in_hand(PDO $pdo) {
    $cassettes = get_cassettes($pdo);
    $cashBox = get_cash_box($pdo);
    $coinBox = get_coin_box($pdo);

    $total = 0;
    foreach ($cassettes as $cassette) {
        $total += money_float($cassette['amount'] ?? 0);
    }
    $total += money_float($cashBox['amount'] ?? 0);
    $total += money_float($coinBox['amount'] ?? 0);

    return array(
        'totalAmount' => $total,
        'cassettes' => $cassettes,
        'cashBox' => $cashBox,
        'coinBox' => $coinBox,
    );
}

function get_last_sync(PDO $pdo) {
    $queries = array(
        "SELECT MAX(CreationDateTime) AS dt FROM ps_transactions_master",
        "SELECT MAX(ModificationDateTime) AS dt FROM ps_kioskmachine",
        "SELECT MAX(LastUpdated) AS dt FROM ps_note_routes",
        "SELECT MAX(InDateTime) AS dt FROM ps_denominations",
    );

    $latest = null;
    foreach ($queries as $sql) {
        try {
            $row = $pdo->query($sql)->fetch();
            if (!empty($row['dt'])) {
                $ts = strtotime($row['dt']);
                if ($ts && ($latest === null || $ts > $latest)) {
                    $latest = $ts;
                }
            }
        } catch (Throwable $e) {
            // Ignore missing optional timestamps.
        }
    }

    return $latest ? date('H:i', $latest) : date('H:i');
}

try {
    $summaryRange = clean_range($_GET['summary_range'] ?? 'today');
    $transactionsRange = clean_range($_GET['transactions_range'] ?? 'today');
    $peakRange = clean_range($_GET['peak_range'] ?? 'today');
    $transactionType = clean_transaction_type($_GET['transaction_type'] ?? 'both');

    $summary = get_summary($pdo, $summaryRange);
    $salesFlow = get_hourly($pdo, $summaryRange);
    $peakHours = get_hourly($pdo, $peakRange);
    $transactions = get_transactions($pdo, $transactionsRange, $transactionType);
    $amountInHand = get_amount_in_hand($pdo);
    $lastSync = get_last_sync($pdo);

    echo json_encode(array(
        'success' => true,
        'generatedAt' => date('c'),
        'lastSync' => $lastSync,
        'summary' => $summary,
        'salesFlow' => $salesFlow,
        'peakHours' => $peakHours,
        'transactions' => $transactions,
        'amountInHand' => $amountInHand,
    ));
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(array(
        'success' => false,
        'message' => 'Dashboard API error.',
        'error' => $e->getMessage(),
    ));
}
