<?php
/**
 * library.php — Monero JSON-RPC 2.0 client for WHMCS
 *
 * Updated for PHP 8.x compatibility and WHMCS v8.9.0+
 *
 * @author Kacper Rowinski <krowinski@implix.com>, Serhack, cryptochangements
 * @license MIT
 */

class Monero_rpc
{
    protected $url = null;
    protected $is_debug = false;
    protected $username = '';
    protected $password = '';

    protected $curl_options = array(
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 8,
    );

    public function __construct($pUrl, $pUser = null, $pPass = null)
    {
        // Use constructor params if provided, otherwise fall back to WHMCS gateway config
        if ($pUrl && filter_var($pUrl, FILTER_VALIDATE_URL)) {
            $this->url = $pUrl;
        } else {
            $gatewayx = getGatewayVariables("monero");
            $host = $gatewayx['daemon_host'] ?? '127.0.0.1';
            $port = $gatewayx['daemon_port'] ?? '18083';
            $this->url = "http://{$host}:{$port}/json_rpc";
        }

        if ($pUser !== null && $pPass !== null) {
            $this->username = $pUser;
            $this->password = $pPass;
        } else {
            $gatewayx = getGatewayVariables("monero");
            $this->username = $gatewayx['daemon_user'] ?? '';
            $this->password = $gatewayx['daemon_pass'] ?? '';
        }

        $this->validate(!extension_loaded('curl'), 'The curl extension must be loaded!');
        $this->validate(!extension_loaded('json'), 'The json extension must be loaded!');
    }

    public function setDebug($pIsDebug)
    {
        $this->is_debug = !empty($pIsDebug);
        return $this;
    }

    public function setCurlOptions($pOptionsArray)
    {
        if (is_array($pOptionsArray)) {
            $this->curl_options = $pOptionsArray + $this->curl_options;
        }
        return $this;
    }

    private function request($pMethod, $pParams = null)
    {
        static $requestId = 0;
        $requestId++;

        $request = json_encode(array(
            'jsonrpc' => '2.0',
            'method'  => $pMethod,
            'params'  => $pParams ?? new stdClass(),
            'id'      => $requestId,
        ));

        $this->debug('Request: ' . $request);

        $responseMessage = $this->getResponse($request);
        $this->debug('Response: ' . $responseMessage);

        $responseDecoded = json_decode($responseMessage, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('JSON decode error: ' . json_last_error_msg() . ' - ' . $responseMessage);
        }

        if (empty($responseDecoded['id'])) {
            throw new RuntimeException('Invalid response data structure: ' . $responseMessage);
        }

        if ($responseDecoded['id'] != $requestId) {
            throw new RuntimeException("Request id {$requestId} differs from response id {$responseDecoded['id']}");
        }

        if (isset($responseDecoded['error'])) {
            $errorMsg = 'RPC Error: ' . $responseDecoded['error']['message'];
            if (isset($responseDecoded['error']['data'])) {
                $errorMsg .= "\n" . 'Data: ' . $responseDecoded['error']['data'];
            }
            throw new RuntimeException($errorMsg);
        }

        return $responseDecoded['result'];
    }

    protected function &getResponse(&$pRequest)
    {
        $ch = curl_init();
        if (!$ch) {
            throw new RuntimeException("Couldn't initialize cURL session");
        }

        curl_setopt($ch, CURLOPT_URL, $this->url);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $pRequest);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));
        curl_setopt($ch, CURLOPT_ENCODING, 'gzip,deflate');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        if ($this->username && $this->password) {
            curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_DIGEST);
            curl_setopt($ch, CURLOPT_USERPWD, $this->username . ':' . $this->password);
        }

        if (!curl_setopt_array($ch, $this->curl_options)) {
            throw new RuntimeException('Error setting curl options');
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_errno($ch);

        curl_close($ch);

        if ($curlError > 0) {
            throw new RuntimeException('cURL error ' . $curlError . ': Unable to connect to ' . $this->url);
        }

        if ($httpCode >= 400) {
            throw new RuntimeException("HTTP Error {$httpCode} from {$this->url}");
        }

        return $response;
    }

    public function validate($pFailed, $pErrMsg)
    {
        if ($pFailed) {
            throw new RuntimeException($pErrMsg);
        }
    }

    protected function debug($pMsg)
    {
        if (!$this->is_debug) return;
        error_log('[MoneroRPC] ' . $pMsg);
    }

    // ── Public API methods ──────────────────────────────────────────────────

    public function _run($method, $params = null)
    {
        return $this->request($method, $params);
    }

    public function getbalance()
    {
        return $this->_run('get_balance');
    }

    public function getheight()
    {
        return $this->_run('get_height');
    }

    public function address()
    {
        return $this->_run('get_address');
    }

    public function make_integrated_address($payment_id = '')
    {
        return $this->_run('make_integrated_address', array('payment_id' => $payment_id));
    }

    public function split_integrated_address($integrated_address)
    {
        return $this->_run('split_integrated_address', array('integrated_address' => $integrated_address));
    }

    public function get_transfers($type, $value)
    {
        return $this->_run('get_transfers', array($type => $value));
    }

    public function get_payments($payment_id)
    {
        return $this->_run('get_payments', array('payment_id' => $payment_id));
    }

    public function get_bulk_payments($payment_id, $min_block_height)
    {
        return $this->_run('get_bulk_payments', array(
            'payment_id'       => $payment_id,
            'min_block_height' => $min_block_height,
        ));
    }

    public function transfer($amount_xmr, $address, $ring_size = 16)
    {
        $amount_atomic = intval($amount_xmr * 1000000000000);
        return $this->_run('transfer', array(
            'destinations' => array(array('amount' => $amount_atomic, 'address' => $address)),
            'ring_size'    => $ring_size,
            'get_tx_key'   => true,
            'unlock_time'  => 0,
        ));
    }

    public function sweep_all($address, $params = array())
    {
        if (is_string($address)) {
            $params['address'] = $address;
        } else {
            $params = $address;
        }
        $p = array(
            'address'   => $params['address'] ?? '',
            'ring_size' => $params['ring_size'] ?? 16,
            'get_tx_key' => true,
        );
        $result = $this->_run('sweep_all', $p);
        $this->_run('store');
        return $result;
    }

    public function store()
    {
        return $this->_run('store');
    }
}
