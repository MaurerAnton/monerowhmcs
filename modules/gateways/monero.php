<?php
/**
 * Monero Payment Gateway for WHMCS
 *
 * Compatible with WHMCS v8.9.0+
 * Updated from monero-integrations/monerowhmcs
 *
 * @version 2.0.0
 * @license MIT
 */
if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

function monero_MetaData()
{
    return array(
        'DisplayName' => 'Monero (XMR)',
        'APIVersion'  => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    );
}

function monero_config()
{
    return array(
        'FriendlyName' => array(
            'Type'  => 'System',
            'Value' => 'Monero (XMR)',
        ),
        'address' => array(
            'FriendlyName' => 'Monero Address',
            'Type'         => 'text',
            'Size'         => '106',
            'Default'      => '',
            'Description'  => 'Your primary Monero address (used for validation only)',
        ),
        'secretkey' => array(
            'FriendlyName' => 'Module Secret Key',
            'Type'         => 'text',
            'Default'      => '',
            'Description'  => 'Enter a unique random key to verify callbacks',
        ),
        'daemon_host' => array(
            'FriendlyName' => 'Wallet RPC Host',
            'Type'         => 'text',
            'Default'      => '127.0.0.1',
            'Description'  => 'Hostname of the Monero wallet-rpc daemon',
        ),
        'daemon_port' => array(
            'FriendlyName' => 'Wallet RPC Port',
            'Type'         => 'text',
            'Default'      => '18083',
            'Description'  => 'Port of the Monero wallet-rpc daemon (default: 18083)',
        ),
        'daemon_user' => array(
            'FriendlyName' => 'Wallet RPC Username',
            'Type'         => 'text',
            'Default'      => '',
            'Description'  => 'Username for wallet-rpc authentication (leave blank if none)',
        ),
        'daemon_pass' => array(
            'FriendlyName' => 'Wallet RPC Password',
            'Type'         => 'password',
            'Default'      => '',
            'Description'  => 'Password for wallet-rpc authentication',
        ),
        'discount_percentage' => array(
            'FriendlyName' => 'Discount Percentage',
            'Type'         => 'text',
            'Default'      => '0',
            'Description'  => 'Percentage discount for paying with Monero (0-100)',
        ),
        'confirmations' => array(
            'FriendlyName' => 'Confirmations Required',
            'Type'         => 'text',
            'Default'      => '10',
            'Description'  => 'Number of confirmations before accepting payment (0 for mempool)',
        ),
    );
}

/**
 * Get XMR price in various fiat currencies.
 */
function monero_retrieve_price_list($currencies = 'BTC,USD,EUR,CAD,INR,GBP,BRL,AUD,JPY,CNY')
{
    // Primary API
    $source = 'https://min-api.cryptocompare.com/data/price?fsym=XMR&tsyms=' . $currencies;

    // Fallback API
    $fallback = 'https://api.coingecko.com/api/v3/simple/price?ids=monero&vs_currencies=' . strtolower(str_replace(',', '%2C', $currencies));

    $result = monero_fetch_url($source);
    if ($result === false) {
        $result = monero_fetch_url($fallback);
        if ($result !== false) {
            $data = json_decode($result, true);
            if (isset($data['monero'])) {
                $prices = array();
                foreach (explode(',', $currencies) as $c) {
                    $prices[strtoupper($c)] = $data['monero'][strtolower($c)] ?? 0;
                }
                return json_encode($prices);
            }
        }
        return false;
    }
    return $result;
}

function monero_fetch_url($url)
{
    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt_array($ch, array(
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => true,
        ));
        $result = curl_exec($ch);
        curl_close($ch);
        return $result !== false ? $result : false;
    }

    if (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(array('http' => array('timeout' => 20)));
        $result = @file_get_contents($url, false, $ctx);
        return $result !== false ? $result : false;
    }

    return false;
}

function monero_retrieve_price($currency)
{
    $xmr_price = monero_retrieve_price_list('BTC,USD,EUR,CAD,INR,GBP,BRL,AUD,JPY,CNY');
    if ($xmr_price === false) {
        return 0;
    }
    $price = json_decode($xmr_price, true);
    if (!isset($price) || !is_array($price)) {
        return 0;
    }
    if ($currency === 'XMR') {
        return 1;
    }
    return $price[$currency] ?? 0;
}

/**
 * Convert fiat amount to XMR.
 */
function monero_changeto($amount, $currency)
{
    $xmr_live_price = monero_retrieve_price($currency);
    if ($xmr_live_price <= 0) {
        return 0;
    }
    $new_amount = $amount / $xmr_live_price;
    return round($new_amount, 12);
}

/**
 * Convert XMR atomic units to fiat.
 */
function xmr_to_fiat($amount_atomic, $currency)
{
    $xmr_live_price = monero_retrieve_price($currency);
    $amount_xmr = $amount_atomic / 1000000000000;
    $new_amount = $amount_xmr * $xmr_live_price;
    return round($new_amount, 2);
}

/**
 * Generate the payment form for the invoice.
 */
function monero_link($params)
{
    $gatewaymodule = "monero";
    $gateway = getGatewayVariables($gatewaymodule);
    if (!$gateway["type"]) {
        die("Module not activated");
    }

    $invoiceid = (int) $params['invoiceid'];
    $amount    = (float) $params['amount'];
    $discount  = (int) $gateway['discount_percentage'];
    $discount  = max(0, min(100, $discount));
    $amount    = $amount * ((100 - $discount) / 100);
    $currency  = $params['currency'];
    $systemurl = $params['systemurl'];

    $amount_xmr = monero_changeto($amount, $currency);

    $form  = '<form action="' . $systemurl . 'modules/gateways/monero/createinvoice.php" method="POST">';
    $form .= '<input type="hidden" name="_token" value="' . generate_token('payment') . '" />';
    $form .= '<input type="hidden" name="invoice_id" value="' . $invoiceid . '" />';
    $form .= '<input type="hidden" name="systemURL" value="' . $systemurl . '" />';
    $form .= '<input type="hidden" name="amount_xmr" value="' . $amount_xmr . '" />';
    $form .= '<input type="hidden" name="amount" value="' . $amount . '" />';
    $form .= '<input type="hidden" name="currency" value="' . $currency . '" />';
    $form .= '<input type="hidden" name="client_id" value="' . $params['clientdetails']['id'] . '" />';
    $form .= '<input type="submit" class="btn btn-success" value="' . $params['langpaynow'] . '" />';
    $form .= '</form>';
    $form .= '<p><small>' . number_format($amount_xmr, 12) . ' XMR';
    if ($amount > 0) {
        $form .= ' (' . number_format($amount, 2) . ' ' . $currency . ')';
    }
    $form .= '</small></p>';
    if ($discount > 0) {
        $form .= '<p><small><em>' . $discount . '% discount applied for paying with Monero.</em></small></p>';
    }
    return $form;
}
