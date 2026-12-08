<?php
define('WHMCS', true);
$cc_encryption_hash = 'unit-test-only-master-key';
require_once __DIR__ . '/../modules/gateways/sevenbyteiyzico/lib/Support.php';
require_once __DIR__ . '/../modules/gateways/sevenbyteiyzico/lib/Iyzico.php';
require_once __DIR__ . '/../modules/gateways/sevenbyteiyzico/lib/Payments.php';
function expect($condition, $message) { if (!$condition) { fwrite(STDERR, "FAIL: " . $message . "\n"); exit(1); } }

expect(sevenbyteiyzico_money('0012.3') === '12.30', 'money normalization preserves decimal scale');
expect(sevenbyteiyzico_money('100.00') === '100.00', 'whole amounts retain two decimals');
expect(sevenbyteiyzico_cents('0.09') === 9, 'cents conversion is integer based');
$rejected = false; try { sevenbyteiyzico_money('1.001'); } catch (RuntimeException $e) { $rejected = true; }
expect($rejected, 'amounts with excess precision are rejected');

$encrypted = sevenbyteiyzico_encrypt('secret test value');
expect(sevenbyteiyzico_decrypt($encrypted) === 'secret test value', 'credential encryption round-trip');
$tampered = base64_encode(substr(base64_decode($encrypted), 0, -1) . chr(ord(substr(base64_decode($encrypted), -1)) ^ 1));
$rejected = false; try { sevenbyteiyzico_decrypt($tampered); } catch (RuntimeException $e) { $rejected = true; }
expect($rejected, 'tampered encrypted credential is rejected');

$api = new SevenbyteIyzicoApi('sandbox', 'key', 'secret');
$result = array('paymentStatus'=>'SUCCESS','paymentId'=>'123456','currency'=>'TRY','basketId'=>'WHMCS-1','conversationId'=>'conv','paidPrice'=>'100.00','price'=>'100','token'=>'tok');
$signatureValues = array('SUCCESS','123456','TRY','WHMCS-1','conv','100','100','tok');
$result['signature'] = hash_hmac('sha256', implode(':', $signatureValues), 'secret');
expect($api->verifyCheckoutSignature($result), 'iyzico Checkout Form result signature verifies');
$result['currency'] = 'USD';
expect(!$api->verifyCheckoutSignature($result), 'modified provider result fails signature validation');
echo "All independent unit checks passed.\n";
