<?php
/**
 * verify.php — Monero payment verification for WHMCS v8.9.0+
 */
include("../../../init.php");
include("../../../includes/functions.php");
include("../../../includes/gatewayfunctions.php");
include("../../../includes/invoicefunctions.php");

use WHMCS\Database\Capsule as Capsule;

$gatewaymodule = "monero";
$GATEWAY = getGatewayVariables($gatewaymodule);
if (!$GATEWAY["type"]) die("Module not activated");

require_once('library.php');

$link = $GATEWAY['daemon_host'] . ":" . $GATEWAY['daemon_port'] . "/json_rpc";

$post = filter_input_array(INPUT_POST, FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$invoice_id = $post['invoice_id'] ?? '';
$payment_id = $post['payment_id'] ?? '';
$amount_xmr = (float) ($post['amount_xmr'] ?? 0);
$amount     = (float) ($post['amount'] ?? 0);
$hash       = $post['hash'] ?? '';
$currency   = $post['currency'] ?? 'USD';

$secretKey = $GATEWAY['secretkey'] ?? '';
$monero_daemon = new Monero_rpc($link);

/**
 * Verify and process a Monero payment.
 */
function verify_payment(
    $monero_daemon, $payment_id, $amount, $amount_xmr, $invoice_id,
    $gatewaymodule, $hash, $secretKey, $currency
) {
    $check_mempool = true;

    // Validate invoice
    $invoice_id = checkCbInvoiceID($invoice_id, $gatewaymodule);

    if (empty($payment_id)) {
        return "Error: No payment ID.";
    }

    // Validate callback authenticity
    if ($hash !== md5($invoice_id . $payment_id . $amount_xmr . $secretKey)) {
        return "Hash Verification Failure";
    }

    $message = "Waiting for your payment...";

    // Check mempool (unconfirmed transactions)
    if ($check_mempool) {
        try {
            $pool_txs = $monero_daemon->get_transfers('pool', true);
            foreach ($pool_txs['pool'] ?? [] as $tx) {
                $result = handle_whmcs(
                    $invoice_id, $amount_xmr,
                    $tx['amount'] ?? 0,
                    $tx['txid'] ?? '',
                    $tx['payment_id'] ?? '',
                    $payment_id, $currency, $gatewaymodule
                );
                if ($result === 'completed') return "Payment has been received.";
            }
        } catch (Exception $e) {
            error_log("Monero WHMCS mempool check error: " . $e->getMessage());
        }
    }

    // Check confirmed payments
    try {
        $payments = $monero_daemon->get_payments($payment_id);
        foreach ($payments['payments'] ?? [] as $tx) {
            $result = handle_whmcs(
                $invoice_id, $amount_xmr,
                $tx['amount'] ?? 0,
                $tx['tx_hash'] ?? '',
                $tx['payment_id'] ?? '',
                $payment_id, $currency, $gatewaymodule
            );
            if ($result === 'completed') return "Payment has been received.";
        }
    } catch (Exception $e) {
        error_log("Monero WHMCS get_payments error: " . $e->getMessage());
    }

    // Also try bulk_payments (older wallets)
    try {
        $bulk = $monero_daemon->get_bulk_payments($payment_id, 0);
        foreach ($bulk['payments'] ?? [] as $tx) {
            $result = handle_whmcs(
                $invoice_id, $amount_xmr,
                $tx['amount'] ?? 0,
                $tx['tx_hash'] ?? '',
                $tx['payment_id'] ?? '',
                $payment_id, $currency, $gatewaymodule
            );
            if ($result === 'completed') return "Payment has been received.";
        }
    } catch (Exception $e) {
        // Silently continue — bulk_payments not always available
    }

    return $message;
}

/**
 * Handle a WHMCS payment: check existence, validate amount, add invoice payment.
 */
function handle_whmcs($invoice_id, $expected_xmr, $txn_amt, $txn_txid, $txn_payment_id, $payment_id, $currency, $gatewaymodule)
{
    $expected_atomic = (int)($expected_xmr * 1000000000000);

    // Check that payment IDs match
    if ($txn_payment_id !== $payment_id) {
        return 'skipped';
    }

    // Check if this transaction already exists in WHMCS
    try {
        $exists = Capsule::table('tblaccounts')
            ->where('transid', $txn_txid)
            ->exists();
    } catch (Exception $e) {
        $exists = false;
    }

    if ($exists) {
        return 'skipped';
    }

    // Amount check with 2% tolerance
    if ($txn_amt * 1.02 < $expected_atomic) {
        $received_xmr = $txn_amt / 1000000000000;
        return "Error: Amount {$received_xmr} XMR too small. Please send full amount.";
    }

    // Add the payment
    try {
        checkCbTransID($txn_txid);

        $fiat_paid = xmr_to_fiat($txn_amt, $currency);
        $fee = 0;

        addInvoicePayment(
            $invoice_id,
            $txn_txid,
            $fiat_paid,
            $fee,
            $gatewaymodule
        );

        logTransaction($gatewaymodule, array(
            'action'      => 'AddInvoicePayment',
            'invoiceid'   => $invoice_id,
            'transid'     => $txn_txid,
            'gateway'     => $gatewaymodule,
            'amount'      => $fiat_paid,
            'amount_xmr'  => $txn_amt / 1000000000000,
            'paymentid'   => $payment_id,
            'fees'        => $fee,
        ), "Success");

        return 'completed';
    } catch (Exception $e) {
        error_log("Monero WHMCS addInvoicePayment error: " . $e->getMessage());
        return "Error processing payment. Please contact support. TXID: {$txn_txid}";
    }
}

echo verify_payment($monero_daemon, $payment_id, $amount, $amount_xmr, $invoice_id, $gatewaymodule, $hash, $secretKey, $currency);
