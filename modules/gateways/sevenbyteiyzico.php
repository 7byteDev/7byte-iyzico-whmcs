<?php
/**
 * Iyzico Payment Module v1.0
 * Copyright (c) 7byte.dev
 */
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }

function sevenbyteiyzico_MetaData()
{
    return array('DisplayName' => 'Iyzico Payment Module v1.0', 'APIVersion' => '1.1');
}

function sevenbyteiyzico_config()
{
    return array(
        'FriendlyName' => array('Type' => 'System', 'Value' => 'Pay with iyzico / iyzico ile Öde'),
        'instructions' => array('Type' => 'textarea', 'FriendlyName' => 'Customer instructions', 'Description' => 'Optional localized instructions shown on the invoice.'),
    );
}

function sevenbyteiyzico_link($params)
{
    $root = dirname(__FILE__) . '/sevenbyteiyzico/';
    require_once $root . 'lib/Support.php';
    $url = sevenbyteiyzico_module_url($params, 'checkout.php');
    $label = htmlspecialchars(sevenbyteiyzico_text('pay', $params), ENT_QUOTES, 'UTF-8');
    $invoice = (int) $params['invoiceid'];
    $token = hash_hmac('sha256', $invoice . '|' . (int) $params['clientdetails']['userid'], sevenbyteiyzico_local_key());
    return '<form method="post" action="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="invoiceid" value="' . $invoice . '"><input type="hidden" name="guard" value="' . $token . '"><button class="btn btn-primary" type="submit">' . $label . '</button></form>';
}

/** Native WHMCS refund action. WHMCS records its ledger entry after this succeeds. */
function sevenbyteiyzico_refund($params)
{
    require_once dirname(__FILE__) . '/sevenbyteiyzico/lib/Payments.php';
    try {
        $capsule = 'WHMCS\\Database\\Capsule';
        $row = $capsule::table(sevenbyteiyzico_table('transactions'))->where('payment_id', (string) $params['transid'])->first();
        if (!$row || !in_array($row->status, array('paid', 'partially_refunded'), true)) { throw new RuntimeException('Original payment was not found or is not refundable'); }
        if ((string) $row->currency !== strtoupper((string) $params['currency'])) { throw new RuntimeException('Refund currency does not match the original payment'); }
        $ledgerAmount = sevenbyteiyzico_money($params['amount']);
        if (sevenbyteiyzico_cents($ledgerAmount) <= 0 || sevenbyteiyzico_cents($ledgerAmount) > sevenbyteiyzico_cents($row->invoice_amount)) { throw new RuntimeException('Refund amount must be positive and within the original invoice payment'); }
        $providerAmount = sevenbyteiyzico_native_provider_refund_amount($ledgerAmount, $row);
        $ref = bin2hex(random_bytes(20));
        $capsule::connection()->transaction(function () use ($capsule, $row, $ref, $providerAmount, $ledgerAmount) {
            $locked = $capsule::table(sevenbyteiyzico_table('transactions'))->where('id',$row->id)->lockForUpdate()->first();
            if (!$locked || !in_array($locked->status,array('paid','partially_refunded'),true)) { throw new RuntimeException('Payment is no longer refundable'); }
            $reserved = sevenbyteiyzico_cents($capsule::table(sevenbyteiyzico_table('reversals'))->where('transaction_row_id',$row->id)->whereNotIn('status',array('failed'))->sum('ledger_amount'));
            if (sevenbyteiyzico_cents($ledgerAmount) > sevenbyteiyzico_cents($locked->invoice_amount) - $reserved) { throw new RuntimeException('Refund exceeds the remaining WHMCS refundable balance'); }
            $capsule::table(sevenbyteiyzico_table('reversals'))->insert(array('request_ref'=>$ref,'transaction_row_id'=>$row->id,'payment_id'=>$row->payment_id,'operation'=>'refund','amount'=>$providerAmount,'ledger_amount'=>$ledgerAmount,'currency'=>$row->currency,'status'=>'processing','admin_id'=>isset($_SESSION['adminid'])?(int)$_SESSION['adminid']:null,'reason'=>'Native WHMCS refund action','created_at'=>date('Y-m-d H:i:s'),'updated_at'=>date('Y-m-d H:i:s')));
        });
        $api = sevenbyteiyzico_api($row->environment);
        $result = $api->request('/v2/payment/refund', array('locale'=>'en','conversationId'=>$ref,'paymentId'=>$row->payment_id,'price'=>$providerAmount,'currency'=>$row->currency,'ip'=>isset($_SERVER['REMOTE_ADDR'])?$_SERVER['REMOTE_ADDR']:'127.0.0.1'));
        if (!$api->verifyRefundSignature($result) || !isset($result['status']) || $result['status'] !== 'success' || (string)$result['paymentId'] !== (string)$row->payment_id || (string)$result['currency'] !== (string)$row->currency || sevenbyteiyzico_cents($result['price']) !== sevenbyteiyzico_cents($providerAmount)) { throw new RuntimeException('iyzico refund result validation failed'); }
        $capsule::table(sevenbyteiyzico_table('reversals'))->where('request_ref',$ref)->update(array('status'=>'complete','provider_reference'=>isset($result['refundHostReference'])?$result['refundHostReference']:null,'safe_result'=>sevenbyteiyzico_safe_json($result),'updated_at'=>date('Y-m-d H:i:s')));
        $refunded = sevenbyteiyzico_cents($capsule::table(sevenbyteiyzico_table('reversals'))->where('transaction_row_id',$row->id)->whereIn('status',array('provider_succeeded','complete'))->sum('ledger_amount'));
        $status = $refunded >= sevenbyteiyzico_cents($row->invoice_amount) ? 'refunded' : 'partially_refunded';
        $capsule::table(sevenbyteiyzico_table('transactions'))->where('id',$row->id)->update(array('status'=>$status,'updated_at'=>date('Y-m-d H:i:s')));
        return array('status'=>'success','transid'=>isset($result['refundHostReference'])?$result['refundHostReference']:$ref,'fees'=>'0.00','rawdata'=>array('providerPaymentId'=>$row->payment_id,'providerRefund'=>$providerAmount,'whmcsLedgerRefund'=>$ledgerAmount,'currency'=>$row->currency,'reference'=>$ref));
    } catch (Throwable $e) {
        if (isset($ref)) { $capsule::table(sevenbyteiyzico_table('reversals'))->where('request_ref',$ref)->where('status','processing')->update(array('status'=>'reconciliation_required','updated_at'=>date('Y-m-d H:i:s'))); }
        return array('status'=>'error','rawdata'=>array('message'=>$e->getMessage()));
    }
}

function sevenbyteiyzico_native_provider_refund_amount($ledgerAmount, $transaction)
{
    $ledger = sevenbyteiyzico_cents($transaction->invoice_amount);
    if ($ledger <= 0) { throw new RuntimeException('Original invoice amount is invalid'); }
    $product = sevenbyteiyzico_cents($ledgerAmount) * sevenbyteiyzico_cents($transaction->paid_price);
    $whole = intdiv($product, $ledger); if (($product % $ledger) * 2 >= $ledger) { $whole++; }
    return number_format($whole / 100, 2, '.', '');
}
