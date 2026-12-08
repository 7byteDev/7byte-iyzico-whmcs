<?php
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }
require_once __DIR__ . '/Support.php';
require_once __DIR__ . '/Iyzico.php';

function sevenbyteiyzico_invoice($invoiceId)
{
    $result = localAPI('GetInvoice', array('invoiceid' => (int) $invoiceId));
    if (!is_array($result) || $result['result'] !== 'success') { throw new RuntimeException('Invoice could not be loaded'); }
    $data = isset($result['invoice']) && is_array($result['invoice']) ? $result['invoice'] : $result;
    if (empty($data['userid']) || empty($data['balance']) || sevenbyteiyzico_cents($data['balance']) <= 0) { throw new RuntimeException('Invoice has no outstanding balance'); }
    $currency = isset($data['currencycode']) ? strtoupper($data['currencycode']) : '';
    if (!in_array($currency, array('TRY', 'USD', 'EUR', 'GBP'), true)) { throw new RuntimeException('This invoice currency is not supported by this module'); }
    return array('id' => (int) $invoiceId, 'client_id' => (int) $data['userid'], 'amount' => sevenbyteiyzico_money($data['balance']), 'currency' => $currency, 'data' => $data);
}

function sevenbyteiyzico_money($value)
{
    $string = trim((string) $value);
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $string)) { throw new RuntimeException('Invalid monetary amount'); }
    $parts = explode('.', $string, 2); $fraction = isset($parts[1]) ? str_pad($parts[1], 2, '0') : '00';
    $whole = ltrim($parts[0], '0');
    return ($whole === '' ? '0' : $whole) . '.' . $fraction;
}

function sevenbyteiyzico_cents($value)
{
    $parts = explode('.', sevenbyteiyzico_money($value));
    return ((int) $parts[0] * 100) + (int) $parts[1];
}

function sevenbyteiyzico_public_origin()
{
    $capsule = 'WHMCS\\Database\\Capsule';
    $url = (string) $capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
    if (!preg_match('~^https://[^/]+(?:/[^?#]*)?$~i', $url)) { throw new RuntimeException('WHMCS System URL must be configured with HTTPS'); }
    return rtrim($url, '/');
}

function sevenbyteiyzico_origin_path()
{
    $script = isset($_SERVER['SCRIPT_NAME']) ? str_replace('\\', '/', $_SERVER['SCRIPT_NAME']) : '';
    $needle = '/modules/gateways/sevenbyteiyzico/'; $pos = strpos($script, $needle);
    if ($pos === false) { throw new RuntimeException('Unable to determine WHMCS installation path'); }
    return substr($script, 0, $pos);
}

function sevenbyteiyzico_environment()
{
    $sandbox = sevenbyteiyzico_setting('sandbox_enabled', '1') === '1';
    $liveEnabled = sevenbyteiyzico_setting('live_enabled', '0') === '1';
    if ($sandbox) { return 'sandbox'; }
    if ($liveEnabled) { return 'live'; }
    throw new RuntimeException('Live payments are disabled. An administrator must explicitly enable the live environment.');
}

function sevenbyteiyzico_initialize_attempt(array $invoice)
{
    $env = sevenbyteiyzico_environment();
    $capsule = 'WHMCS\\Database\\Capsule'; $attemptTable = sevenbyteiyzico_table('attempts');
    $ref = bin2hex(random_bytes(20));
    $conversation = 'whmcs-' . $invoice['id'] . '-' . bin2hex(random_bytes(8));
    $table = $attemptTable;
    $capsule::connection()->transaction(function () use ($capsule,$invoice,$attemptTable,$ref,$conversation,$env) {
        $invoiceRow = $capsule::table('tblinvoices')->where('id',$invoice['id'])->lockForUpdate()->first();
        if (!$invoiceRow) { throw new RuntimeException('Invoice no longer exists'); }
        $open = $capsule::table($attemptTable)->where('invoice_id',$invoice['id'])->whereIn('status',array('initializing','pending_authentication','pending_review','reconciliation_required'))->lockForUpdate()->first();
        if ($open) { throw new RuntimeException('An earlier payment attempt is still open or requires reconciliation. Do not start another charge until its result is resolved.'); }
        $capsule::table($attemptTable)->insert(array('invoice_id'=>$invoice['id'],'client_id'=>$invoice['client_id'],'attempt_ref'=>$ref,'conversation_id'=>$conversation,'environment'=>$env,'currency'=>$invoice['currency'],'expected_amount'=>$invoice['amount'],'status'=>'initializing','created_at'=>date('Y-m-d H:i:s'),'updated_at'=>date('Y-m-d H:i:s')));
    });
    $api = sevenbyteiyzico_api($env);
    $clientResult = localAPI('GetClientsDetails', array('clientid' => $invoice['client_id'], 'stats' => false));
    if (!is_array($clientResult) || (isset($clientResult['result']) && $clientResult['result'] !== 'success')) { throw new RuntimeException('Client billing details could not be loaded'); }
    $client = isset($clientResult['client']) && is_array($clientResult['client']) ? $clientResult['client'] : $clientResult;
    $name = trim((isset($client['firstname']) ? $client['firstname'] : '') . ' ' . (isset($client['lastname']) ? $client['lastname'] : ''));
    $address = trim((isset($client['address1']) ? $client['address1'] : '') . ' ' . (isset($client['address2']) ? $client['address2'] : ''));
    $city = isset($client['city']) ? trim($client['city']) : ''; $country = isset($client['country']) ? trim($client['country']) : '';
    $parts = preg_split('/\s+/', $name, 2); $first = isset($parts[0]) ? $parts[0] : ''; $last = isset($parts[1]) ? $parts[1] : '';
    if ($first === '' || $last === '' || empty($client['email']) || empty($client['phonenumber']) || $address === '' || $city === '' || $country === '') { throw new RuntimeException('Complete your name, email, phone, and billing address in your client profile before paying'); }
    $buyer = array('id' => 'whmcs-' . $invoice['client_id'], 'name' => $first, 'surname' => $last,
        'identityNumber' => sevenbyteiyzico_identity($invoice['client_id']), 'email' => isset($client['email']) ? $client['email'] : '',
        'gsmNumber' => $client['phonenumber'], 'registrationAddress' => $address, 'city' => $city, 'country' => $country,
        'zipCode' => isset($client['postcode']) ? $client['postcode'] : '', 'ip' => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '');
    $billing = array('address' => $address, 'contactName' => $name, 'city' => $city, 'country' => $country, 'zipCode' => isset($client['postcode']) ? $client['postcode'] : '');
    $callback = sevenbyteiyzico_public_origin() . sevenbyteiyzico_origin_path() . '/modules/gateways/sevenbyteiyzico/callback.php';
    $payload = array('locale' => 'tr', 'conversationId' => $conversation, 'price' => $invoice['amount'], 'paidPrice' => $invoice['amount'], 'currency' => $invoice['currency'], 'basketId' => 'WHMCS-' . $invoice['id'], 'paymentGroup' => 'PRODUCT', 'callbackUrl' => $callback,
        'enabledInstallments' => sevenbyteiyzico_installments($invoice['currency']), 'buyer' => $buyer, 'billingAddress' => $billing, 'shippingAddress' => $billing,
        'basketItems' => array(array('id' => 'invoice-' . $invoice['id'], 'price' => $invoice['amount'], 'name' => 'WHMCS Invoice ' . $invoice['id'], 'category1' => 'Digital Services', 'itemType' => 'VIRTUAL')));
    try { $result = $api->initialize($payload); } catch (Throwable $e) { $capsule::table($table)->where('attempt_ref', $ref)->update(array('status' => 'reconciliation_required', 'updated_at' => date('Y-m-d H:i:s'))); throw $e; }
    if (isset($result['status']) && $result['status'] === 'success' && !empty($result['token'])) {
        $url = isset($result['paymentPageUrl']) ? $result['paymentPageUrl'] : '';
        if (!$url || !preg_match('#^https://(sandbox-api|api|cpp)\.iyzipay\.com/#', $url)) { throw new RuntimeException('iyzico returned an untrusted hosted checkout URL'); }
        $capsule::table($table)->where('attempt_ref', $ref)->update(array('status' => 'pending_authentication', 'checkout_token' => $result['token'], 'provider_url' => $url, 'updated_at' => date('Y-m-d H:i:s')));
        return $url;
    }
    $capsule::table($table)->where('attempt_ref', $ref)->update(array('status' => 'failed', 'updated_at' => date('Y-m-d H:i:s')));
    throw new RuntimeException('Checkout could not be initialized: ' . (isset($result['errorMessage']) ? strip_tags($result['errorMessage']) : 'Provider rejected the request'));
}

function sevenbyteiyzico_identity($clientId)
{
    $field = (int) sevenbyteiyzico_setting('identity_field_id', '0');
    if ($field < 1) { throw new RuntimeException('Configure the required identity custom field before accepting payments'); }
    $result = localAPI('GetClientsDetails', array('clientid' => (int) $clientId, 'stats' => false));
    $custom = isset($result['customfields']) ? $result['customfields'] : array();
    foreach ($custom as $row) {
        if (isset($row['id']) && (int) $row['id'] === $field) {
            $value = preg_replace('/\s+/', '', (string) $row['value']);
            if ($value !== '') { return $value; }
        }
    }
    throw new RuntimeException('The required identity value is missing from your client profile');
}

function sevenbyteiyzico_installments($currency = 'TRY')
{
    if (strtoupper((string) $currency) !== 'TRY') { return array(1); }
    $raw = sevenbyteiyzico_setting('installments', '[1]'); $values = json_decode($raw, true);
    if (!is_array($values)) { $values = array(1); }
    $values = array_values(array_unique(array_filter(array_map('intval', $values), function ($n) { return in_array($n, array(1, 2, 3, 6, 9, 12), true); })));
    if (!in_array(1, $values, true)) { array_unshift($values, 1); }
    return $values;
}

function sevenbyteiyzico_finalize_token($token)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbyteiyzico_table('attempts');
    $attempt = $capsule::table($table)->where('checkout_token', $token)->first();
    if (!$attempt) { throw new RuntimeException('Unknown checkout reference'); }
    if ($attempt->status === 'paid') { return 'paid'; }
    $api = sevenbyteiyzico_api($attempt->environment); $result = $api->retrieve($token);
    if (!$api->verifyCheckoutSignature($result)) { $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'reconciliation_required', 'updated_at' => date('Y-m-d H:i:s'))); throw new RuntimeException('Provider result signature validation failed'); }
    $match = (string) $result['conversationId'] === (string) $attempt->conversation_id
        && (string) $result['currency'] === (string) $attempt->currency
        && sevenbyteiyzico_cents($result['price']) === sevenbyteiyzico_cents($attempt->expected_amount)
        && (string) $result['token'] === (string) $attempt->checkout_token;
    if (!$match) { $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'reconciliation_required', 'updated_at' => date('Y-m-d H:i:s'))); throw new RuntimeException('Provider result does not match the stored payment attempt'); }
    if (isset($result['fraudStatus']) && (string) $result['fraudStatus'] === '0') { $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'pending_review', 'safe_result' => sevenbyteiyzico_safe_json($result), 'updated_at' => date('Y-m-d H:i:s'))); return 'pending_review'; }
    if (isset($result['fraudStatus']) && (string) $result['fraudStatus'] === '-1') { $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'failed', 'updated_at' => date('Y-m-d H:i:s'))); return 'failed'; }
    if (strtoupper(isset($result['paymentStatus']) ? $result['paymentStatus'] : '') !== 'SUCCESS' || (isset($result['status']) && $result['status'] !== 'success') || empty($result['paymentId'])) { $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'failed', 'safe_result' => sevenbyteiyzico_safe_json($result), 'updated_at' => date('Y-m-d H:i:s'))); return 'failed'; }
    $invoice = sevenbyteiyzico_invoice($attempt->invoice_id);
    if ($invoice['client_id'] !== (int) $attempt->client_id || $invoice['currency'] !== (string) $attempt->currency || sevenbyteiyzico_cents($invoice['amount']) !== sevenbyteiyzico_cents($attempt->expected_amount)) {
        $transactionTable = sevenbyteiyzico_table('transactions');
        if (!empty($result['paymentId'])) {
            $capsule::table($transactionTable)->insertOrIgnore(array('attempt_id'=>$attempt->id,'invoice_id'=>$attempt->invoice_id,'client_id'=>$attempt->client_id,'payment_id'=>(string)$result['paymentId'],'environment'=>$attempt->environment,'currency'=>$attempt->currency,'invoice_amount'=>$attempt->expected_amount,'paid_price'=>isset($result['paidPrice'])?$result['paidPrice']:$attempt->expected_amount,'merchant_commission'=>null,'provider_merchant_commission'=>isset($result['merchantCommissionRateAmount'])?$result['merchantCommissionRateAmount']:null,'provider_fee'=>isset($result['iyziCommissionRateAmount'])?$result['iyziCommissionRateAmount']:null,'provider_fixed_fee'=>isset($result['iyziCommissionFee'])?$result['iyziCommissionFee']:null,'installment'=>isset($result['installment'])?(int)$result['installment']:1,'status'=>'reconciliation_required','last_four'=>isset($result['lastFourDigits'])?substr(preg_replace('/\D/','',$result['lastFourDigits']),-4):null,'safe_result'=>sevenbyteiyzico_safe_json($result),'created_at'=>date('Y-m-d H:i:s'),'updated_at'=>date('Y-m-d H:i:s')));
        }
        $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'reconciliation_required', 'payment_id'=>isset($result['paymentId'])?(string)$result['paymentId']:null,'safe_result' => sevenbyteiyzico_safe_json($result), 'updated_at' => date('Y-m-d H:i:s')));
        throw new RuntimeException('Invoice ownership, currency, or balance changed; reconcile the accepted payment');
    }
    $transactionTable = sevenbyteiyzico_table('transactions');
    $capsule::connection()->transaction(function () use ($capsule, $table, $transactionTable, $attempt, $result) {
        $locked = $capsule::table($table)->where('id', $attempt->id)->lockForUpdate()->first();
        if ($locked->status === 'paid') { return; }
        if ($capsule::table($transactionTable)->where('payment_id', (string) $result['paymentId'])->exists()) { return; }
        $installment = isset($result['installment']) ? (int) $result['installment'] : 1;
        $rates = json_decode(sevenbyteiyzico_setting('commission_rates', '{}'), true);
        $rate = is_array($rates) && isset($rates[$installment]) ? (float) $rates[$installment] : 0;
        $estimatedCommission = number_format(round(((float) $attempt->expected_amount * $rate) / 100, 2), 2, '.', '');
        $capsule::table($transactionTable)->insert(array('attempt_id' => $attempt->id, 'invoice_id' => $attempt->invoice_id, 'client_id' => $attempt->client_id, 'payment_id' => (string) $result['paymentId'], 'environment' => $attempt->environment, 'currency' => $attempt->currency, 'invoice_amount' => $attempt->expected_amount, 'paid_price' => isset($result['paidPrice']) ? $result['paidPrice'] : $attempt->expected_amount, 'merchant_commission' => $estimatedCommission, 'provider_merchant_commission' => isset($result['merchantCommissionRateAmount']) ? $result['merchantCommissionRateAmount'] : null, 'provider_fee' => isset($result['iyziCommissionRateAmount']) ? $result['iyziCommissionRateAmount'] : null, 'provider_fixed_fee' => isset($result['iyziCommissionFee']) ? $result['iyziCommissionFee'] : null, 'installment' => $installment, 'status' => 'processing', 'last_four' => isset($result['lastFourDigits']) ? substr(preg_replace('/\D/', '', $result['lastFourDigits']), -4) : null, 'safe_result' => sevenbyteiyzico_safe_json($result), 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')));
        checkCbInvoiceID((int) $attempt->invoice_id, 'sevenbyteiyzico');
        checkCbTransID((string) $result['paymentId']);
        addInvoicePayment((int) $attempt->invoice_id, (string) $result['paymentId'], (string) $attempt->expected_amount, 0, 'sevenbyteiyzico');
        $capsule::table($transactionTable)->where('payment_id', (string) $result['paymentId'])->update(array('status' => 'paid', 'updated_at' => date('Y-m-d H:i:s')));
        $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'paid', 'payment_id' => (string) $result['paymentId'], 'paid_price' => isset($result['paidPrice']) ? $result['paidPrice'] : null, 'provider_currency' => isset($result['currency']) ? $result['currency'] : null, 'fraud_status' => isset($result['fraudStatus']) ? (string) $result['fraudStatus'] : null, 'safe_result' => sevenbyteiyzico_safe_json($result), 'updated_at' => date('Y-m-d H:i:s')));
    });
    return 'paid';
}

function sevenbyteiyzico_safe_json(array $data)
{
    unset($data['token'], $data['identityNumber'], $data['buyer'], $data['paymentCard'], $data['cardToken'], $data['cardUserKey']);
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
