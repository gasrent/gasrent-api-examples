<?php
// Top up the gasrent balance with TRX or USDT (TRC20): GET /api/v1/balance, POST /api/v1/topup, GET /api/v1/topup/{id}.
//
// Without --open it only reads: the balances and the top-ups that are still waiting.
// With --open it opens a top-up. That charges nothing by itself. You then send one transfer of the returned
// amount to the returned address within 20 minutes. This script never sends funds.
// Add --wait to poll until the top-up is credited or expires.
//
// Env: GASRENT_KEY, TOPUP_AMOUNT (whole units, minimum 1), TOPUP_CURRENCY (usdt or trx, default usdt), IDEMPOTENCY_KEY.
declare(strict_types=1);
require __DIR__ . '/client.php';

$balance = api('/balance?saved=0');
show('balances:', $balance['balances']);
echo 'unfinished top-ups: ', count(api('/topup')), "\n"; // pending, seen or cooling

if (!in_array('--open', $argv, true)) {
    echo "Run with --open (and TOPUP_AMOUNT) to open a top-up.\n";
    exit(0);
}

$amount = filter_var(env('TOPUP_AMOUNT'), FILTER_VALIDATE_INT);
if ($amount === false || $amount < 1) {
    fwrite(STDERR, "Set TOPUP_AMOUNT to a whole number, 1 or more\n");
    exit(1);
}
$currency = env('TOPUP_CURRENCY', 'usdt'); // usdt | trx

// amount_trx is a JSON integer in whole units of $currency, even for usdt.
// 8..128 chars. Reuse the same key to retry safely after a dropped connection.
$idempotencyKey = env('IDEMPOTENCY_KEY') ?? 'topup-' . uuid4();
try {
    $topup = api('/topup', 'POST', ['amount_trx' => $amount, 'currency' => $currency, 'idempotency_key' => $idempotencyKey]);
} catch (GasrentError $e) {
    if ($e->errorCode === 'too_many_topups') {
        fwrite(STDERR, "5 top-ups are already waiting for a transfer, wait for them to finish\n");
        exit(1);
    }
    throw $e;
}
echo "Send exactly {$topup['amount_trx']} ", strtoupper($topup['currency']), " (TRC20 for usdt) to {$topup['address']}\n";
echo "before {$topup['expires_at']} topup_id: {$topup['topup_id']}\n";

if (in_array('--wait', $argv, true)) {
    $deadline = strtotime($topup['expires_at']) + 600; // the window, plus the cooling period
    $last = '';
    while (time() < $deadline) {
        sleep(15);
        try {
            $t = api('/topup/' . rawurlencode($topup['topup_id']));
        } catch (GasrentError $e) {
            if (in_array($e->status, [429, 503], true)) {
                continue;
            }
            throw $e;
        } catch (RuntimeException) {
            continue; // network error, try again
        }
        // pending -> seen (on the network, waiting for confirmations) -> credited, or cooling -> expired
        if ($t['status'] !== $last) {
            echo 'status: ', $t['status'], ' ', $t['confirmations'] ?? '', "\n";
        }
        $last = $t['status'];
        if ($t['status'] === 'credited') {
            echo 'Credited, txid: ', $t['txid'] ?? '', "\n";
            exit(0);
        }
        if ($t['status'] === 'expired') {
            fwrite(STDERR, "Expired, not credited\n");
            exit(1);
        }
    }
    fwrite(STDERR, "Gave up waiting, check GET /api/v1/topup/{$topup['topup_id']}\n");
    exit(1);
}
