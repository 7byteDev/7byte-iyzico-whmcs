<?php
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }

class SevenbyteIyzicoApi
{
    private $baseUrl; private $apiKey; private $secret;
    public function __construct($environment, $apiKey, $secret)
    {
        $this->baseUrl = $environment === 'live' ? 'https://api.iyzipay.com' : 'https://sandbox-api.iyzipay.com';
        $this->apiKey = $apiKey; $this->secret = $secret;
    }
    public function request($path, array $payload)
    {
        if (!function_exists('curl_init')) { throw new RuntimeException('PHP cURL extension is required'); }
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) { throw new RuntimeException('Could not encode iyzico request'); }
        $rnd = bin2hex(random_bytes(16));
        $mac = hash_hmac('sha256', $rnd . $path . $body, $this->secret);
        $auth = base64_encode('apiKey:' . $this->apiKey . '&randomKey:' . $rnd . '&signature:' . $mac);
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, array(
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => array('Authorization: IYZWSv2 ' . $auth, 'Content-Type: application/json', 'Accept: application/json', 'x-iyzi-rnd: ' . $rnd),
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        ));
        $response = curl_exec($ch); $error = curl_error($ch); $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($response === false) { throw new RuntimeException('iyzico request outcome is uncertain: ' . $error); }
        $decoded = json_decode($response, true);
        if (!is_array($decoded)) { throw new RuntimeException('iyzico returned an invalid response (HTTP ' . $status . ')'); }
        $decoded['_httpStatus'] = $status;
        return $decoded;
    }
    public function initialize(array $payload) { return $this->request('/payment/iyzipos/checkoutform/initialize/auth/ecom', $payload); }
    public function retrieve($token) { return $this->request('/payment/iyzipos/checkoutform/auth/ecom/detail', array('locale' => 'en', 'token' => $token)); }
    public function verifyCheckoutSignature(array $result)
    {
        if (empty($result['signature'])) { return false; }
        $fields = array('paymentStatus', 'paymentId', 'currency', 'basketId', 'conversationId', 'paidPrice', 'price', 'token');
        $values = array();
        foreach ($fields as $field) { $values[] = isset($result[$field]) ? $this->signatureValue($result[$field], in_array($field, array('price', 'paidPrice'), true)) : ''; }
        return hash_equals(hash_hmac('sha256', implode(':', $values), $this->secret), strtolower($result['signature']));
    }
    public function verifyRefundSignature(array $result)
    {
        if (empty($result['signature'])) { return false; }
        $values = array(
            isset($result['paymentId']) ? (string) $result['paymentId'] : '',
            isset($result['price']) ? $this->signatureValue($result['price'], true) : '',
            isset($result['currency']) ? (string) $result['currency'] : '',
            isset($result['conversationId']) ? (string) $result['conversationId'] : '',
        );
        return hash_equals(hash_hmac('sha256', implode(':', $values), $this->secret), strtolower($result['signature']));
    }
    private function signatureValue($value, $decimal)
    {
        $string = (string) $value;
        if (!$decimal || strpos($string, '.') === false) { return $string; }
        return rtrim(rtrim($string, '0'), '.');
    }
}

function sevenbyteiyzico_api($environment)
{
    $storedKey = sevenbyteiyzico_setting($environment . '_api_key', '');
    $encrypted = sevenbyteiyzico_setting($environment . '_secret', '');
    if (!$storedKey || !$encrypted) { throw new RuntimeException('The selected iyzico environment has no API credentials'); }
    return new SevenbyteIyzicoApi($environment, sevenbyteiyzico_decrypt($storedKey), sevenbyteiyzico_decrypt($encrypted));
}
