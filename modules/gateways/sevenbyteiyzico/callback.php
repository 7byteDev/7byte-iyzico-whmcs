<?php
require_once __DIR__ . '/lib/Support.php';
function sevenbyteiyzico_callback_main()
{
    sevenbyteiyzico_bootstrap(); require_once __DIR__ . '/lib/Payments.php'; sevenbyteiyzico_install_schema();
    $token = isset($_POST['token']) ? trim((string) $_POST['token']) : (isset($_GET['token']) ? trim((string) $_GET['token']) : '');
    if ($token === '' || strlen($token) > 128) { http_response_code(400); exit('Invalid payment callback'); }
    try {
        $status = sevenbyteiyzico_finalize_token($token);
        $capsule = 'WHMCS\\Database\\Capsule'; $attempt = $capsule::table(sevenbyteiyzico_table('attempts'))->where('checkout_token', $token)->first();
        if (function_exists('logTransaction')) { logTransaction('sevenbyteiyzico', array('token' => '[redacted]', 'attempt' => $attempt->attempt_ref, 'status' => $status), $status); }
        $systemUrl = sevenbyteiyzico_public_origin() . sevenbyteiyzico_origin_path();
        header('Cache-Control: no-store, private'); header('Location: ' . $systemUrl . '/viewinvoice.php?id=' . (int) $attempt->invoice_id, true, 303); exit;
    } catch (Throwable $e) {
        http_response_code(202);
        echo 'Payment status is being verified. Please refresh the invoice shortly. Reference: ' . htmlspecialchars(substr(hash('sha256', $token), 0, 12), ENT_QUOTES, 'UTF-8');
    }
}
sevenbyteiyzico_callback_main();
