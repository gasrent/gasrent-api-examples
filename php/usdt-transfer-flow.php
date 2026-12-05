<?php
// Scenario: buy energy before broadcasting a signed USDT (TRC20) transfer.
//
//   1. POST /api/v1/energy       how much energy the transfer needs and how much the sender already has
//   2. POST /api/v1/quote        price of the missing energy (nothing is charged)
//   3. POST /api/v1/order        buy it, with an idempotency key
//   4. GET  /api/v1/order/{id}   poll until status is Filled (or Cancelled), with a timeout
//   5. broadcast your signed transaction(s) to a Tron node
//
// Without --execute it stops after step 2: nothing is bought and nothing is broadcast.
// With --execute it spends TRX from your gasrent balance and broadcasts the signed transaction.
//
// The energy goes to the SENDER address, because the sender pays for the transfer.
//
// Env: GASRENT_KEY, SENDER_ADDRESS, RECIPIENT_ADDRESS (or RECIPIENT_ADDRESSES, comma separated, 1 to 20),
//      SIGNED_TX_FILE (JSON of one signed transaction, or a list of them, in the same order as the recipients),
//      optional: DURATION (default 15m), ORDER_TIMEOUT_SEC (default 300), MAX_PRICE_TRX (abort above it),
//      IDEMPOTENCY_KEY, TRON_NODE (default https://api.trongrid.io), TRONGRID_KEY.
//
// A signed Tron transaction expires. Build it with a long expiration and sign it offline. This script
// refuses to buy energy when the transaction would expire before the order timeout.
declare(strict_types=1);
require __DIR__ . '/client.php';

const MIN_ENERGY = 30000;   // smallest energy order
const MAX_ENERGY = 4000000; // largest energy order

function fail(string $msg): never
{
    fwrite(STDERR, $msg . "\n");
    exit(1);
}

$execute = in_array('--execute', $argv, true);
$sender = env('SENDER_ADDRESS');
$recipients = array_values(array_filter(array_map('trim', explode(',', env('RECIPIENT_ADDRESSES') ?? env('RECIPIENT_ADDRESS') ?? ''))));
if ($sender === null || $recipients === []) {
    fail('Set SENDER_ADDRESS and RECIPIENT_ADDRESS (or RECIPIENT_ADDRESSES)');
}
if (count($recipients) > 20) {
    fail('POST /api/v1/energy takes at most 20 recipients');
}
$duration = env('DURATION', '15m'); // 15m | 1h | 1d | 3d
$timeout = (int) env('ORDER_TIMEOUT_SEC', '300');
$maxPrice = env('MAX_PRICE_TRX') !== null ? (float) env('MAX_PRICE_TRX') : null;
$tronNode = rtrim((string) env('TRON_NODE', 'https://api.trongrid.io'), '/');

// ---- signed transactions -------------------------------------------------
function loadSignedTxs(bool $execute, int $recipientCount): array
{
    $path = env('SIGNED_TX_FILE');
    if ($path === null) {
        if ($execute) {
            fail('Set SIGNED_TX_FILE to broadcast');
        }
        return [];
    }
    $parsed = json_decode((string) file_get_contents($path), false, 512, JSON_THROW_ON_ERROR); // objects, so {} stays {}
    $txs = is_array($parsed) ? $parsed : [$parsed];
    foreach ($txs as $tx) {
        if (empty($tx->txID) || empty($tx->raw_data->expiration) || empty($tx->signature)) {
            fail('SIGNED_TX_FILE must hold signed transactions (txID, raw_data, signature)');
        }
    }
    if (count($txs) !== $recipientCount) {
        fail('Got ' . count($txs) . " signed transaction(s) for $recipientCount recipient(s)");
    }
    return $txs;
}

function assertNotExpired(array $txs, int $marginSec): void
{
    foreach ($txs as $tx) {
        if ($tx->raw_data->expiration / 1000 - time() < $marginSec) {
            fail("Transaction {$tx->txID} expires too soon. Rebuild it with a longer expiration and sign it again.");
        }
    }
}

// ---- gasrent calls with small retries ------------------------------------
// Transient: 429 rate_limited, 503 unavailable / offers_rejected, or a network error.
function transient(Throwable $e): bool
{
    return $e instanceof GasrentError ? in_array($e->status, [429, 503], true) : $e instanceof RuntimeException;
}

function withRetry(callable $fn, int $attempts = 5)
{
    for ($i = 1; ; $i++) {
        try {
            return $fn();
        } catch (RuntimeException $e) {
            if (!transient($e) || $i >= $attempts) {
                throw $e;
            }
            sleep(2 * $i);
        }
    }
}

function estimate(string $sender, array $recipients): array
{
    $body = ['from_address' => $sender] + (count($recipients) === 1 ? ['to_address' => $recipients[0]] : ['to_addresses' => $recipients]);
    try {
        return withRetry(fn () => api('/energy', 'POST', $body));
    } catch (GasrentError $e) {
        // The sender holds no USDT yet, or is not activated yet: ask for a prepared estimate instead.
        if (in_array($e->errorCode, ['insufficient_usdt', 'inactive_address'], true)) {
            echo "estimate: {$e->errorCode}, retrying with prepare: true\n";
            return withRetry(fn () => api('/energy', 'POST', $body + ['prepare' => true]));
        }
        throw $e;
    }
}

function tronPost(string $url, string $json): array
{
    $headers = ['Content-Type: application/json'];
    if ($k = env('TRONGRID_KEY')) {
        $headers[] = 'TRON-PRO-API-KEY: ' . $k;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("Request failed: $err");
    }
    curl_close($ch);
    $data = json_decode((string) $raw, true);
    return ['status' => $status, 'data' => is_array($data) ? $data : []];
}

function broadcast(string $node, object $tx): string
{
    $r = tronPost($node . '/wallet/broadcasttransaction', json_encode($tx, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    if ($r['status'] !== 200 || ($r['data']['result'] ?? null) !== true) {
        $msg = isset($r['data']['message']) ? (string) hex2bin((string) $r['data']['message']) : '';
        fail(trim('Broadcast failed: ' . ($r['data']['code'] ?? $r['status']) . ' ' . $msg));
    }
    return (string) ($r['data']['txid'] ?? $tx->txID);
}

function waitReceipt(string $node, string $txid, int $waitSec = 90): ?array
{
    $end = time() + $waitSec;
    while (time() < $end) {
        sleep(3);
        try {
            $r = tronPost($node . '/wallet/gettransactioninfobyid', json_encode(['value' => $txid]));
        } catch (RuntimeException) {
            continue;
        }
        if (!empty($r['data']['id'])) { // empty object until the transaction is in a block
            return $r['data'];
        }
    }
    return null;
}

// ---- main ----------------------------------------------------------------
$txs = loadSignedTxs($execute, count($recipients));

$est = estimate($sender, $recipients);
$missing = $est['required_energy'] - $est['available_energy'];
show('estimate:', array_intersect_key($est, array_flip(['required_energy', 'available_energy', 'required_bandwidth', 'available_bandwidth', 'active'])));
if ($est['available_bandwidth'] < $est['required_bandwidth']) {
    echo "note: not enough bandwidth, the sender burns TRX for the rest. See bandwidth.php to rent it.\n";
}

if ($missing <= 0) {
    echo "The sender already has enough energy, nothing to buy.\n";
} else {
    $volume = min(max($missing, MIN_ENERGY), MAX_ENERGY);
    $quote = withRetry(fn () => api('/quote', 'POST', [
        'volume' => $volume, 'duration' => $duration, 'address' => $sender, 'no_activation' => true]));
    show('quote:', $quote);
    if ($maxPrice !== null && (float) $quote['price_trx'] > $maxPrice) {
        fail("Quote {$quote['price_trx']} TRX is above MAX_PRICE_TRX, aborting");
    }
    if (!$execute) {
        fail('Dry run. Add --execute to buy the energy and broadcast.');
    }

    assertNotExpired($txs, $timeout + 30);

    $balance = withRetry(fn () => api('/balance?saved=0'));
    if ((float) $balance['balance'] < (float) $quote['price_trx']) {
        fail("TRX balance {$balance['balance']} is below the quote {$quote['price_trx']}. Top up first (topup.php).");
    }

    // 8..128 chars. Persist it with your job so a retry reuses the same key and never pays twice.
    $idempotencyKey = env('IDEMPOTENCY_KEY') ?? 'transfer-' . uuid4();
    echo "idempotency_key: $idempotencyKey\n";
    $body = ['address' => $sender, 'volume' => $volume, 'duration' => $duration, 'no_activation' => true,
        'idempotency_key' => $idempotencyKey];
    try {
        $order = withRetry(fn () => api('/order', 'POST', $body));
    } catch (GasrentError $e) {
        if ($e->errorCode === 'insufficient_balance') {
            fail('Not enough TRX on the gasrent balance');
        }
        if ($e->errorCode === 'inactive_address') {
            fail('The sender is not activated. Activate it first (POST /api/v1/activation).');
        }
        throw $e;
    }
    show('created:', $order);

    // Pending -> Filled | Cancelled. A webhook (order.filled) works too, see webhook.php.
    $deadline = time() + $timeout;
    $failures = 0;
    while ($order['status'] === 'Pending') {
        if (time() > $deadline) {
            fail("Timed out. Order {$order['order_id']} is still Pending, check it later. Nothing was broadcast.");
        }
        sleep(3);
        try {
            $order = api('/order/' . rawurlencode((string) $order['order_id']));
            $failures = 0;
        } catch (RuntimeException $e) {
            if (!transient($e) || ++$failures >= 5) {
                throw $e;
            }
        }
        echo 'status: ', $order['status'], "\n";
    }
    if ($order['status'] !== 'Filled') {
        fail('Order ' . $order['status'] . ': ' . json_encode($order) . '. Nothing was broadcast.');
    }
    echo 'Filled, delegation txid: ', $order['txid'] ?? '', "\n";
}

if (!$execute) {
    fail('Dry run. Nothing to buy. Add --execute to broadcast.');
}

// Broadcast right after the energy lands.
assertNotExpired($txs, 5);
foreach ($txs as $tx) {
    $txid = broadcast($tronNode, $tx);
    echo "broadcast ok: $txid\n";
    $info = waitReceipt($tronNode, $txid);
    if ($info === null) {
        echo "no receipt yet, check the transaction later\n";
    } else {
        $rc = $info['receipt'] ?? [];
        echo 'receipt: ', $rc['result'] ?? 'SUCCESS', ' energy_usage_total: ', $rc['energy_usage_total'] ?? 0,
            ' energy_fee: ', $rc['energy_fee'] ?? 0, "\n";
    }
}
