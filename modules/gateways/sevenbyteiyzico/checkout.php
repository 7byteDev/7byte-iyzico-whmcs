<?php
require_once __DIR__ . '/lib/Support.php';
try {
    sevenbyteiyzico_bootstrap();
    require_once __DIR__ . '/lib/Payments.php';
    sevenbyteiyzico_install_schema();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('Method not allowed'); }
    $invoiceId = isset($_POST['invoiceid']) ? (int) $_POST['invoiceid'] : 0;
    $invoice = sevenbyteiyzico_invoice($invoiceId);
    $guard = hash_hmac('sha256', $invoiceId . '|' . $invoice['client_id'], sevenbyteiyzico_local_key());
    if (empty($_POST['guard']) || !hash_equals($guard, (string) $_POST['guard'])) { http_response_code(403); exit('Invalid checkout request'); }
    if (empty($_SESSION['uid']) || (int) $_SESSION['uid'] !== $invoice['client_id']) { http_response_code(403); exit('Please sign in as the invoice owner to continue'); }
    $url = sevenbyteiyzico_initialize_attempt($invoice);
    header('Cache-Control: no-store, private'); header('Location: ' . $url, true, 303); exit;
} catch (Throwable $e) {
    http_response_code(400);
    echo htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
}
