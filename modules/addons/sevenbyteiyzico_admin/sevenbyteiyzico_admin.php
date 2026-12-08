<?php
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }
require_once dirname(__DIR__, 2) . '/gateways/sevenbyteiyzico/lib/Support.php';
require_once dirname(__DIR__, 2) . '/gateways/sevenbyteiyzico/lib/Payments.php';

function sevenbyteiyzico_admin_config()
{
    return array(
        'name' => 'Iyzico Payment Module v1.0', 'description' => 'Payment reporting, configuration and transaction management by 7byte.dev',
        'version' => '1.0.0', 'author' => '7byte.dev', 'language' => 'english',
        'fields' => array(
            'credential_admin_ids' => array('FriendlyName' => 'Credential Manager Admin IDs', 'Type' => 'text', 'Size' => '50', 'Description' => 'Comma-separated WHMCS admin IDs allowed to change credentials, environment, and gateway configuration.'),
            'refund_admin_ids' => array('FriendlyName' => 'Refund Manager Admin IDs', 'Type' => 'text', 'Size' => '50', 'Description' => 'Comma-separated WHMCS admin IDs allowed to cancel or refund payments.'),
        ),
    );
}

function sevenbyteiyzico_admin_activate()
{
    try {
        sevenbyteiyzico_install_schema();
        $capsule = 'WHMCS\\Database\\Capsule';
        foreach (array('sandbox_enabled' => '1', 'live_enabled' => '0', 'installments' => '[1]', 'identity_field_id' => '0', 'commission_rates' => '{}') as $key => $value) {
            if (!$capsule::table(sevenbyteiyzico_table('settings'))->where('setting_key', $key)->exists()) {
                $capsule::table(sevenbyteiyzico_table('settings'))->insert(array('setting_key' => $key, 'setting_value' => $value, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')));
            }
        }
        return array('status' => 'success', 'description' => 'Iyzico Payment Module activated. Sandbox is enabled; live charging is disabled.');
    } catch (Throwable $e) { return array('status' => 'error', 'description' => $e->getMessage()); }
}

function sevenbyteiyzico_admin_deactivate() { return array('status' => 'success', 'description' => 'Module deactivated. Financial records were preserved.'); }

function sevenbyteiyzico_admin_output($vars)
{
    sevenbyteiyzico_install_schema();
    $lang = sevenbyteiyzico_admin_language();
    $strings = sevenbyteiyzico_admin_strings($lang);
    $action = isset($_REQUEST['action']) ? preg_replace('/[^a-z_]/', '', $_REQUEST['action']) : 'dashboard';
    $message = ''; $messageType = 'info';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (function_exists('check_token')) { check_token('WHMCS.admin.default'); }
        $postAction = isset($_POST['form_action']) ? $_POST['form_action'] : '';
        try {
            if ($postAction === 'connection_test') {
                sevenbyteiyzico_require_admin_capability(isset($vars['credential_admin_ids']) ? $vars['credential_admin_ids'] : '', 'credential');
                $env = isset($_POST['environment']) && $_POST['environment'] === 'live' ? 'live' : 'sandbox';
                $api = sevenbyteiyzico_api($env);
                $testResult = $api->request('/payment/iyzipos/installment', array('locale'=>'en','price'=>'1.00'));
                if (!isset($testResult['status']) || $testResult['status'] !== 'success') { throw new RuntimeException('iyzico non-charging installment service test failed. No payment was attempted.'); }
                $message = 'Connection test succeeded: iyzico accepted the authenticated installment inquiry. No payment was charged.'; $messageType = 'ok';
            } elseif ($postAction === 'settings') {
                sevenbyteiyzico_require_admin_capability(isset($vars['credential_admin_ids']) ? $vars['credential_admin_ids'] : '', 'credential');
                $apiKey = trim(isset($_POST['api_key']) ? $_POST['api_key'] : '');
                $secret = trim(isset($_POST['secret_key']) ? $_POST['secret_key'] : '');
                $env = isset($_POST['environment']) && $_POST['environment'] === 'live' ? 'live' : 'sandbox';
                if ($apiKey !== '') { sevenbyteiyzico_save_setting($env . '_api_key', sevenbyteiyzico_encrypt($apiKey)); }
                if ($secret !== '') { sevenbyteiyzico_save_setting($env . '_secret', sevenbyteiyzico_encrypt($secret)); }
                $inst = isset($_POST['installments']) && is_array($_POST['installments']) ? array_map('intval', $_POST['installments']) : array(1);
                $inst = array_values(array_unique(array_filter($inst, function ($n) { return in_array($n, array(1, 2, 3, 6, 9, 12), true); })));
                if (!in_array(1, $inst, true)) { array_unshift($inst, 1); }
                sevenbyteiyzico_save_setting('installments', json_encode($inst));
                sevenbyteiyzico_save_setting('identity_field_id', (string) max(0, (int) (isset($_POST['identity_field_id']) ? $_POST['identity_field_id'] : 0)));
                $rates = array();
                foreach (array(1, 2, 3, 6, 9, 12) as $n) { $value = isset($_POST['commission'][$n]) ? trim($_POST['commission'][$n]) : '0'; if (!preg_match('/^\d{1,3}(\.\d{1,4})?$/', $value) || (float) $value > 100) { throw new RuntimeException('Commission rate must be between 0 and 100'); } $rates[$n] = $value; }
                sevenbyteiyzico_save_setting('commission_rates', json_encode($rates));
                $live = isset($_POST['enable_live']) && $_POST['enable_live'] === '1';
                sevenbyteiyzico_save_setting('sandbox_enabled', $live ? '0' : '1');
                sevenbyteiyzico_save_setting('live_enabled', $live ? '1' : '0');
                $message = $live ? $strings['live_enabled'] : $strings['saved']; $messageType = $live ? 'warn' : 'ok';
            } elseif ($postAction === 'reverse') {
                sevenbyteiyzico_require_admin_capability(isset($vars['refund_admin_ids']) ? $vars['refund_admin_ids'] : '', 'refund');
                $message = sevenbyteiyzico_reverse((int) $_POST['transaction_id'], isset($_POST['operation']) ? $_POST['operation'] : '', trim(isset($_POST['amount']) ? $_POST['amount'] : ''), trim(isset($_POST['reason']) ? $_POST['reason'] : ''), isset($_SESSION['adminid']) ? (int) $_SESSION['adminid'] : null);
                $action = 'transactions';
            }
        } catch (Throwable $e) { $message = $e->getMessage(); $messageType = 'warn'; }
    }

    echo sevenbyteiyzico_admin_styles();
    echo '<div class="iyz">';
    $envRaw = sevenbyteiyzico_setting('sandbox_enabled', '1') === '1' ? 'sandbox' : (sevenbyteiyzico_setting('live_enabled', '0') === '1' ? 'live' : 'disabled');
    $badge = $envRaw === 'sandbox' ? '<span class="iyz-badge iyz-badge-sandbox">Sandbox</span>' : ($envRaw === 'live' ? '<span class="iyz-badge iyz-badge-live">Live</span>' : '<span class="iyz-badge iyz-badge-disabled">Disabled</span>');
    $logo = '<svg class="iyz-logo" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" aria-label="7byte.dev"><defs><linearGradient id="iyz7g" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#22d3ee"/><stop offset="1" stop-color="#2563eb"/></linearGradient></defs><rect width="32" height="32" rx="7" fill="#0d0e12"/><rect x="1" y="1" width="30" height="30" rx="6" fill="none" stroke="#23262f"/><text x="16.5" y="23.5" text-anchor="middle" font-family="&#39;JetBrains Mono&#39;,ui-monospace,&#39;DejaVu Sans Mono&#39;,monospace" font-weight="700" font-size="22" fill="url(#iyz7g)">7</text></svg>';
    echo '<div class="iyz-head">' . $logo . '<div><div class="iyz-title">Iyzico Payment Module</div><div class="iyz-sub">v1.0 &middot; 7byte.dev</div></div>' . $badge . '</div>';
    if ($message !== '') { echo '<div class="iyz-alert iyz-alert-' . $messageType . '">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</div>'; }
    $base = htmlspecialchars($vars['modulelink'], ENT_QUOTES, 'UTF-8');
    $cur = in_array($action, array('settings', 'transactions', 'detail'), true) ? ($action === 'detail' ? 'transactions' : $action) : 'dashboard';
    $tabs = array('dashboard' => $strings['dashboard'], 'settings' => $strings['settings'], 'transactions' => $strings['transactions']);
    echo '<div class="iyz-tabs">';
    foreach ($tabs as $k => $label) { echo '<a class="iyz-tab' . ($cur === $k ? ' on' : '') . '" href="' . $base . '&action=' . $k . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>'; }
    echo '</div>';

    if ($action === 'settings') {
        if (sevenbyteiyzico_admin_has_capability(isset($vars['credential_admin_ids']) ? $vars['credential_admin_ids'] : '')) { sevenbyteiyzico_render_settings($strings); }
        else { echo '<div class="iyz-alert iyz-alert-danger">Credential manager permission is required.</div>'; }
    } elseif ($action === 'transactions') { sevenbyteiyzico_render_transactions($strings, $base, sevenbyteiyzico_admin_has_capability(isset($vars['refund_admin_ids']) ? $vars['refund_admin_ids'] : '')); }
    elseif ($action === 'detail') { sevenbyteiyzico_render_detail($strings, isset($_GET['id']) ? (int) $_GET['id'] : 0, $base); }
    else { sevenbyteiyzico_render_dashboard($strings); }
    echo '</div>';
}

function sevenbyteiyzico_admin_has_capability($configuredIds)
{
    $adminId = isset($_SESSION['adminid']) ? (int) $_SESSION['adminid'] : 0;
    $capsule = 'WHMCS\\Database\\Capsule';
    $roleId = (int) $capsule::table('tbladmins')->where('id', $adminId)->value('roleid');
    if ($roleId === 1) { return true; }
    $allowed = array_filter(array_map('intval', explode(',', (string) $configuredIds)));
    return in_array($adminId, $allowed, true);
}

function sevenbyteiyzico_require_admin_capability($configuredIds, $capability)
{
    if (!sevenbyteiyzico_admin_has_capability($configuredIds)) { throw new RuntimeException('This admin account is not authorized for ' . $capability . ' actions'); }
}

function sevenbyteiyzico_save_setting($key, $value)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbyteiyzico_table('settings');
    $capsule::table($table)->updateOrInsert(array('setting_key' => $key), array('setting_value' => $value, 'updated_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s')));
}

function sevenbyteiyzico_admin_language()
{
    $language = isset($_SESSION['adminlang']) ? strtolower((string) $_SESSION['adminlang']) : 'en';
    if (substr($language,0,2)==='tr' || strpos($language,'turk')===0) { return 'tr'; }
    if (substr($language,0,2)==='de' || strpos($language,'german')===0) { return 'de'; }
    return 'en';
}
function sevenbyteiyzico_admin_strings($lang)
{
    $data = array(
        'en' => array('dashboard'=>'Dashboard','settings'=>'Gateway Settings','transactions'=>'Transaction History','environment'=>'Environment','saved'=>'Settings saved.','live_enabled'=>'Live mode enabled. Verify credentials and merchant-side 3DS before accepting payments.','volume'=>'Successful payment volume','count'=>'Successful transactions','pending'=>'Pending payments','commission'=>'Estimated merchant commission','configure'=>'Save settings','sandbox'=>'Sandbox credentials','live'=>'Production credentials','identity'=>'Required identity custom field ID','installments'=>'Allowed installment counts','single'=>'Commission (%)','transaction'=>'Transaction ID','client'=>'Client','invoice'=>'Invoice','amount'=>'Invoice amount','paid'=>'Customer paid','status'=>'Status','date'=>'Date','empty'=>'No transactions found.','open'=>'Open invoice','op'=>'Action','refund'=>'Refund','cancel'=>'Cancel','partial'=>'Partial refund amount','reason'=>'Reason','go'=>'Submit reversal','notice'=>'Checkout Form 3DS enforcement depends on iyzico merchant settings. Verify it with the merchant before live use.','apikey'=>'API key','secret'=>'Secret key (leave blank to keep saved key)','save'=>'Save'),
        'tr' => array('dashboard'=>'Ana Sayfa','settings'=>'Ödeme Ayarları','transactions'=>'Ödeme Geçmişi','environment'=>'Ortam','saved'=>'Ayarlar kaydedildi.','live_enabled'=>'Canlı mod açıldı. Canlı tahsilattan önce bilgileri ve iyzico panelindeki 3DS ayarını doğrulayın.','volume'=>'Başarılı ödeme hacmi','count'=>'Başarılı işlem','pending'=>'Bekleyen ödeme','commission'=>'Tahmini üye işyeri komisyonu','configure'=>'Ayarları Kaydet','sandbox'=>'Test bilgileri','live'=>'Canlı bilgiler','identity'=>'Kimlik özel alan ID','installments'=>'İzin verilen taksit sayıları','single'=>'Komisyon (%)','transaction'=>'İşlem No','client'=>'Müşteri','invoice'=>'Fatura','amount'=>'Fatura tutarı','paid'=>'Müşterinin ödediği','status'=>'Durum','date'=>'Tarih','empty'=>'İşlem bulunamadı.','open'=>'Faturayı aç','op'=>'İşlem','refund'=>'İade','cancel'=>'İptal','partial'=>'Kısmi iade tutarı','reason'=>'Açıklama','go'=>'İade/iptal gönder','notice'=>'Checkout Form 3DS zorunluluğu iyzico üye işyeri ayarına bağlıdır. Canlı kullanım öncesi doğrulayın.','apikey'=>'API anahtarı','secret'=>'Gizli anahtar (kayıtlı anahtar kalsın istiyorsanız boş bırakın)','save'=>'Kaydet'),
        'de' => array('dashboard'=>'Übersicht','settings'=>'Gateway-Einstellungen','transactions'=>'Transaktionsverlauf','environment'=>'Umgebung','saved'=>'Einstellungen gespeichert.','live_enabled'=>'Live-Modus aktiviert. Zugangsdaten und 3DS-Einstellung vor Live-Zahlungen prüfen.','volume'=>'Erfolgreiches Zahlungsvolumen','count'=>'Erfolgreiche Transaktionen','pending'=>'Ausstehende Zahlungen','commission'=>'Geschätzte Händlerprovision','configure'=>'Einstellungen speichern','sandbox'=>'Sandbox-Zugangsdaten','live'=>'Produktionszugangsdaten','identity'=>'ID des Identitätsfeldes','installments'=>'Erlaubte Raten','single'=>'Provision (%)','transaction'=>'Transaktions-ID','client'=>'Kunde','invoice'=>'Rechnung','amount'=>'Rechnungsbetrag','paid'=>'Kundenzahlung','status'=>'Status','date'=>'Datum','empty'=>'Keine Transaktionen gefunden.','open'=>'Rechnung öffnen','op'=>'Aktion','refund'=>'Erstattung','cancel'=>'Stornieren','partial'=>'Teilbetrag','reason'=>'Grund','go'=>'Aktion senden','notice'=>'3DS-Erzwingung im Checkout Form hängt von den iyzico-Händlereinstellungen ab. Vor Livebetrieb prüfen.','apikey'=>'API-Schlüssel','secret'=>'Geheimschlüssel (leer lassen, um gespeichert zu behalten)','save'=>'Speichern'),
    );
    $languageFile = __DIR__ . '/lang/' . ($lang === 'tr' ? 'turkish' : ($lang === 'de' ? 'german' : 'english')) . '.php';
    $moduleLanguage = is_file($languageFile) ? include $languageFile : array();
    return array_merge($data[$lang], is_array($moduleLanguage) ? $moduleLanguage : array());
}

function sevenbyteiyzico_status_pill($status)
{
    $map = array('paid'=>'ok','refunded'=>'muted','partially_refunded'=>'warn','reconciliation_required'=>'danger','pending_review'=>'warn','pending_authentication'=>'info','failed'=>'danger','processing'=>'info','complete'=>'ok');
    $cls = isset($map[$status]) ? $map[$status] : 'muted';
    $label = ucwords(str_replace('_', ' ', (string) $status));
    return '<span class="iyz-pill iyz-pill-' . $cls . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
}

function sevenbyteiyzico_render_settings($s)
{
    $rates = json_decode(sevenbyteiyzico_setting('commission_rates', '{}'), true); if (!is_array($rates)) { $rates = array(); }
    $environment = sevenbyteiyzico_setting('sandbox_enabled', '1') === '1' ? 'sandbox' : 'live';
    $liveOn = sevenbyteiyzico_setting('live_enabled', '0') === '1';
    echo '<div class="iyz-panel"><h2>' . htmlspecialchars($s['settings'], ENT_QUOTES, 'UTF-8') . '</h2>';
    echo '<div class="iyz-alert iyz-alert-warn">' . htmlspecialchars($s['notice'], ENT_QUOTES, 'UTF-8') . '</div>';
    echo '<form method="post" class="iyz-form">';
    if (function_exists('generate_token')) { echo generate_token('form'); }
    echo '<div class="iyz-field"><label>Environment for supplied credentials</label><select name="environment" class="iyz-input"><option value="sandbox"' . ($environment==='sandbox'?' selected':'') . '>' . htmlspecialchars($s['sandbox'],ENT_QUOTES,'UTF-8') . '</option><option value="live"' . ($environment==='live'?' selected':'') . '>' . htmlspecialchars($s['live'],ENT_QUOTES,'UTF-8') . '</option></select></div>';
    echo '<div class="iyz-two"><div class="iyz-field"><label>' . htmlspecialchars($s['apikey'],ENT_QUOTES,'UTF-8') . '</label><input class="iyz-input" type="password" name="api_key" autocomplete="new-password" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;"></div>';
    echo '<div class="iyz-field"><label>' . htmlspecialchars($s['secret'],ENT_QUOTES,'UTF-8') . '</label><input class="iyz-input" type="password" name="secret_key" autocomplete="new-password" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;"></div></div>';
    echo '<div class="iyz-field"><label>' . htmlspecialchars($s['identity'],ENT_QUOTES,'UTF-8') . '</label><input class="iyz-input" type="number" min="0" name="identity_field_id" value="' . (int) sevenbyteiyzico_setting('identity_field_id', '0') . '"><div class="iyz-help">Identity is sent only when the selected iyzico flow requires it. Set the ID to 0 only if your merchant flow permits it.</div></div>';
    echo '<div class="iyz-field"><label>' . htmlspecialchars($s['installments'],ENT_QUOTES,'UTF-8') . ' <span class="iyz-help" style="display:inline;font-weight:400">(TRY only &middot; commission % is an estimate for reporting)</span></label><div class="iyz-inst">';
    $enabled = sevenbyteiyzico_installments();
    foreach (array(1,2,3,6,9,12) as $n) { echo '<label><input type="checkbox" name="installments[]" value="' . $n . '"' . (in_array($n,$enabled,true)?' checked':'') . '> ' . $n . 'x <input type="number" min="0" max="100" step="0.0001" name="commission[' . $n . ']" value="' . htmlspecialchars(isset($rates[$n])?$rates[$n]:'0',ENT_QUOTES,'UTF-8') . '" aria-label="commission ' . $n . '"> %</label>'; }
    echo '</div></div>';
    echo '<label class="iyz-live"><input type="checkbox" name="enable_live" value="1"' . ($liveOn?' checked':'') . '> <span>I explicitly enable <strong>LIVE</strong> charging (disables sandbox). Verify credentials, currencies and merchant-side 3DS first.</span></label>';
    echo '<div class="iyz-btns"><button class="iyz-btn iyz-btn-primary" type="submit" name="form_action" value="settings">' . htmlspecialchars($s['save'],ENT_QUOTES,'UTF-8') . '</button> <button class="iyz-btn iyz-btn-ghost" type="submit" name="form_action" value="connection_test">Test connection (no charge)</button></div>';
    echo '</form></div>';
    $cbBase = sevenbyteiyzico_public_origin();
    echo '<div class="iyz-panel"><h3>Callback URLs</h3><div class="iyz-urls"><div><span class="iyz-help">iyzico Checkout Form</span><br><code>' . htmlspecialchars($cbBase . '/modules/gateways/sevenbyteiyzico/callback.php',ENT_QUOTES,'UTF-8') . '</code></div><div style="margin-top:12px"><span class="iyz-help">WHMCS gateway route</span><br><code>' . htmlspecialchars($cbBase . '/modules/gateways/callback/sevenbyteiyzico.php',ENT_QUOTES,'UTF-8') . '</code></div></div></div>';
}

function sevenbyteiyzico_render_dashboard($s)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbyteiyzico_table('transactions');
    $successful = $capsule::table($table)->where('status','paid')->get(); $count = count($successful); $volumes = array(); $commissions = array();
    foreach ($successful as $row) { $cur=$row->currency; $volumes[$cur]=(isset($volumes[$cur])?$volumes[$cur]:0)+(float)$row->invoice_amount; $commissions[$cur]=(isset($commissions[$cur])?$commissions[$cur]:0)+(float)$row->merchant_commission; }
    $pending = $capsule::table(sevenbyteiyzico_table('attempts'))->whereIn('status',array('pending_authentication','pending_review'))->count();
    echo '<div class="iyz-grid">';
    echo '<div class="iyz-card iyz-stat"><div class="k">' . htmlspecialchars($s['count'],ENT_QUOTES,'UTF-8') . '</div><div class="v">' . (int)$count . '</div></div>';
    echo '<div class="iyz-card iyz-stat"><div class="k">' . htmlspecialchars($s['pending'],ENT_QUOTES,'UTF-8') . '</div><div class="v">' . (int)$pending . '</div></div>';
    echo '<div class="iyz-card iyz-stat"><div class="k">' . htmlspecialchars($s['volume'],ENT_QUOTES,'UTF-8') . '</div>';
    if ($volumes) { echo '<div class="rows">'; foreach ($volumes as $c=>$a) { echo '<div><span>' . htmlspecialchars($c,ENT_QUOTES,'UTF-8') . '</span><span class="iyz-num">' . number_format($a,2) . '</span></div>'; } echo '</div>'; } else { echo '<div class="v iyz-dim">&mdash;</div>'; }
    echo '</div>';
    echo '<div class="iyz-card iyz-stat"><div class="k">' . htmlspecialchars($s['commission'],ENT_QUOTES,'UTF-8') . '</div>';
    if (array_filter($commissions)) { echo '<div class="rows">'; foreach ($commissions as $c=>$a) { echo '<div><span>' . htmlspecialchars($c,ENT_QUOTES,'UTF-8') . '</span><span class="iyz-num">' . number_format($a,2) . '</span></div>'; } echo '</div>'; } else { echo '<div class="v iyz-dim">&mdash;</div>'; }
    echo '</div>';
    echo '</div>';
    echo '<div class="iyz-panel"><h2>' . htmlspecialchars($s['transactions'],ENT_QUOTES,'UTF-8') . '</h2>'; sevenbyteiyzico_transaction_table($s, 5); echo '</div>';
}

function sevenbyteiyzico_render_transactions($s, $base, $canReverse)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $query = $capsule::table(sevenbyteiyzico_table('transactions'));
    $search = trim(isset($_GET['search']) ? $_GET['search'] : ''); $status = trim(isset($_GET['status']) ? $_GET['status'] : '');
    $currency = strtoupper(trim(isset($_GET['currency']) ? $_GET['currency'] : '')); $environment = trim(isset($_GET['environment']) ? $_GET['environment'] : '');
    $from = trim(isset($_GET['from']) ? $_GET['from'] : ''); $to = trim(isset($_GET['to']) ? $_GET['to'] : '');
    if ($search !== '') { $query->where(function ($q) use ($search) { $q->where('payment_id','like','%' . substr($search,0,64) . '%'); if (ctype_digit($search)) { $q->orWhere('invoice_id',(int)$search)->orWhere('client_id',(int)$search); } }); }
    if ($status !== '' && in_array($status,array('paid','partially_refunded','refunded','reconciliation_required'),true)) { $query->where('status',$status); }
    if (in_array($currency,array('TRY','USD','EUR','GBP'),true)) { $query->where('currency',$currency); }
    if (in_array($environment,array('sandbox','live'),true)) { $query->where('environment',$environment); }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/',$from)) { $query->whereDate('created_at','>=',$from); }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/',$to)) { $query->whereDate('created_at','<=',$to); }
    $total = $query->count(); $page = max(1,(int)(isset($_GET['page'])?$_GET['page']:1)); $pages = max(1,(int)ceil($total/25)); $page=min($page,$pages);
    $sortKey = isset($_GET['sort']) ? $_GET['sort'] : 'created_at'; $sort = in_array($sortKey,array('created_at','invoice_amount','status'),true)?$sortKey:'created_at';
    $rows = $query->orderBy($sort,isset($_GET['direction']) && strtolower($_GET['direction'])==='asc'?'asc':'desc')->offset(($page-1)*25)->limit(25)->get();
    echo '<div class="iyz-panel"><h2>' . htmlspecialchars($s['transactions'],ENT_QUOTES,'UTF-8') . ' <span class="iyz-count">' . (int)$total . '</span></h2>';
    echo '<form method="get" class="iyz-filter"><input type="hidden" name="module" value="sevenbyteiyzico_admin"><input type="hidden" name="action" value="transactions"><input class="iyz-input" name="search" value="' . htmlspecialchars($search,ENT_QUOTES,'UTF-8') . '" placeholder="Payment, invoice, or client ID"><select class="iyz-input" name="status"><option value="">All statuses</option>';
    foreach (array('paid','partially_refunded','refunded','reconciliation_required') as $opt) { echo '<option' . ($status===$opt?' selected':'') . '>' . $opt . '</option>'; }
    echo '</select><select class="iyz-input" name="currency"><option value="">All currencies</option>';
    foreach (array('TRY','USD','EUR','GBP') as $opt) { echo '<option' . ($currency===$opt?' selected':'') . '>' . $opt . '</option>'; }
    echo '</select><select class="iyz-input" name="environment"><option value="">All environments</option><option value="sandbox"' . ($environment==='sandbox'?' selected':'') . '>Sandbox</option><option value="live"' . ($environment==='live'?' selected':'') . '>Live</option></select><input class="iyz-input" type="date" name="from" value="' . htmlspecialchars($from,ENT_QUOTES,'UTF-8') . '"><input class="iyz-input" type="date" name="to" value="' . htmlspecialchars($to,ENT_QUOTES,'UTF-8') . '"><button class="iyz-btn iyz-btn-ghost">Filter</button></form>';
    sevenbyteiyzico_render_rows($s,$rows,$base,false);
    if ($pages > 1) {
        echo '<div class="iyz-pager">';
        for ($i=1;$i<=$pages;$i++){ $url=$base.'&action=transactions&page='.$i.'&search='.rawurlencode($search).'&status='.rawurlencode($status).'&currency='.rawurlencode($currency).'&environment='.rawurlencode($environment).'&from='.rawurlencode($from).'&to='.rawurlencode($to); echo '<a' . ($i===$page?' class="on"':'') . ' href="' . htmlspecialchars($url,ENT_QUOTES,'UTF-8') . '">' . $i . '</a>'; }
        echo '</div>';
    }
    if ($canReverse) { echo '<div class="iyz-alert iyz-alert-info" style="margin-top:16px">Use the native WHMCS invoice transaction refund action. Addon-initiated reversals remain disabled until WHMCS exposes a verified ledger update path for this supported version.</div>'; }
    echo '</div>';
}

function sevenbyteiyzico_transaction_table($s, $limit, $canReverse = false)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $rows = $capsule::table(sevenbyteiyzico_table('transactions'))->orderBy('id','desc')->limit($limit)->get();
    sevenbyteiyzico_render_rows($s,$rows,'addonmodules.php?module=sevenbyteiyzico_admin',false);
}

function sevenbyteiyzico_render_rows($s,$rows,$base,$canReverse)
{
    echo '<div class="iyz-scroll"><table class="iyz-table"><thead><tr><th>' . htmlspecialchars($s['transaction'],ENT_QUOTES,'UTF-8') . '</th><th>' . htmlspecialchars($s['client'],ENT_QUOTES,'UTF-8') . '</th><th>' . htmlspecialchars($s['invoice'],ENT_QUOTES,'UTF-8') . '</th><th>' . htmlspecialchars($s['amount'],ENT_QUOTES,'UTF-8') . '</th><th>' . htmlspecialchars($s['paid'],ENT_QUOTES,'UTF-8') . '</th><th>Installments / env</th><th>' . htmlspecialchars($s['status'],ENT_QUOTES,'UTF-8') . '</th><th>' . htmlspecialchars($s['date'],ENT_QUOTES,'UTF-8') . '</th></tr></thead><tbody>';
    if (count($rows) === 0) { echo '<tr><td colspan="8"><div class="iyz-empty">' . htmlspecialchars($s['empty'],ENT_QUOTES,'UTF-8') . '</div></td></tr>'; }
    foreach ($rows as $row) {
        echo '<tr><td><a class="iyz-link iyz-mono" href="' . htmlspecialchars($base . '&action=detail&id=' . (int)$row->id,ENT_QUOTES,'UTF-8') . '">' . htmlspecialchars($row->payment_id,ENT_QUOTES,'UTF-8') . '</a></td>'
            . '<td><a class="iyz-link" href="clientssummary.php?userid=' . (int)$row->client_id . '">#' . (int)$row->client_id . '</a></td>'
            . '<td><a class="iyz-link" href="invoices.php?action=edit&id=' . (int)$row->invoice_id . '">#' . (int)$row->invoice_id . '</a></td>'
            . '<td class="iyz-num">' . htmlspecialchars($row->currency,ENT_QUOTES,'UTF-8') . ' ' . number_format((float)$row->invoice_amount,2) . '</td>'
            . '<td class="iyz-num">' . htmlspecialchars($row->currency,ENT_QUOTES,'UTF-8') . ' ' . number_format((float)$row->paid_price,2) . '</td>'
            . '<td>' . (int)$row->installment . 'x &middot; ' . htmlspecialchars($row->environment,ENT_QUOTES,'UTF-8') . '</td>'
            . '<td>' . sevenbyteiyzico_status_pill($row->status) . '</td>'
            . '<td class="iyz-dim">' . htmlspecialchars($row->created_at,ENT_QUOTES,'UTF-8') . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

function sevenbyteiyzico_render_detail($s,$id,$base)
{
    $capsule='WHMCS\\Database\\Capsule'; $row=$capsule::table(sevenbyteiyzico_table('transactions'))->where('id',$id)->first();
    if (!$row) { echo '<div class="iyz-alert iyz-alert-warn">Transaction not found.</div>'; return; }
    $c = htmlspecialchars($row->currency,ENT_QUOTES,'UTF-8');
    echo '<div class="iyz-panel"><div class="iyz-detail-head"><div><div class="iyz-help">Transaction</div><div class="iyz-mono iyz-detail-id">' . htmlspecialchars($row->payment_id,ENT_QUOTES,'UTF-8') . '</div></div>' . sevenbyteiyzico_status_pill($row->status) . '</div>';
    echo '<p><a class="iyz-link" href="' . htmlspecialchars($base.'&action=transactions',ENT_QUOTES,'UTF-8') . '">&larr; Back to history</a></p>';
    echo '<dl class="iyz-dl">'
        . '<dt>Invoice</dt><dd><a class="iyz-link" href="invoices.php?action=edit&id=' . (int)$row->invoice_id . '">#' . (int)$row->invoice_id . '</a></dd>'
        . '<dt>Client</dt><dd><a class="iyz-link" href="clientssummary.php?userid=' . (int)$row->client_id . '">#' . (int)$row->client_id . '</a></dd>'
        . '<dt>Invoice settlement</dt><dd class="iyz-num">' . $c . ' ' . htmlspecialchars($row->invoice_amount,ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>Provider payable</dt><dd class="iyz-num">' . $c . ' ' . htmlspecialchars($row->paid_price,ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>Estimated commission</dt><dd class="iyz-num">' . $c . ' ' . htmlspecialchars($row->merchant_commission,ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>Provider merchant commission</dt><dd class="iyz-num">' . $c . ' ' . htmlspecialchars($row->provider_merchant_commission,ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>iyzico rate fee</dt><dd class="iyz-num">' . $c . ' ' . htmlspecialchars($row->provider_fee,ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>iyzico fixed fee</dt><dd class="iyz-num">' . $c . ' ' . htmlspecialchars($row->provider_fixed_fee,ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>Installment</dt><dd>' . (int)$row->installment . 'x</dd>'
        . '<dt>Environment</dt><dd>' . htmlspecialchars($row->environment,ENT_QUOTES,'UTF-8') . '</dd>'
        . '<dt>Masked card</dt><dd class="iyz-mono">' . ($row->last_four ? '**** ' . htmlspecialchars($row->last_four,ENT_QUOTES,'UTF-8') : '<span class="iyz-dim">Unavailable</span>') . '</dd>'
        . '<dt>Created</dt><dd class="iyz-dim">' . htmlspecialchars($row->created_at,ENT_QUOTES,'UTF-8') . '</dd>'
        . '</dl></div>';
    $reversals=$capsule::table(sevenbyteiyzico_table('reversals'))->where('transaction_row_id',$id)->orderBy('id')->get();
    echo '<div class="iyz-panel"><h3>Reversals</h3><div class="iyz-scroll"><table class="iyz-table"><thead><tr><th>Operation</th><th>Provider amount</th><th>WHMCS amount</th><th>Status</th><th>Admin</th><th>Reference</th><th>Reason</th><th>Date</th></tr></thead><tbody>';
    if (!count($reversals)) { echo '<tr><td colspan="8"><div class="iyz-empty">None</div></td></tr>'; }
    foreach($reversals as $rev){ echo '<tr><td>'.htmlspecialchars($rev->operation,ENT_QUOTES,'UTF-8').'</td><td class="iyz-num">'.htmlspecialchars($rev->currency,ENT_QUOTES,'UTF-8').' '.htmlspecialchars($rev->amount,ENT_QUOTES,'UTF-8').'</td><td class="iyz-num">'.htmlspecialchars($rev->currency,ENT_QUOTES,'UTF-8').' '.htmlspecialchars($rev->ledger_amount,ENT_QUOTES,'UTF-8').'</td><td>'.sevenbyteiyzico_status_pill($rev->status).'</td><td>'.(int)$rev->admin_id.'</td><td class="iyz-mono">'.htmlspecialchars(substr($rev->provider_reference ? $rev->provider_reference : $rev->request_ref,0,8).'…',ENT_QUOTES,'UTF-8').'</td><td>'.htmlspecialchars($rev->reason,ENT_QUOTES,'UTF-8').'</td><td class="iyz-dim">'.htmlspecialchars($rev->created_at,ENT_QUOTES,'UTF-8').'</td></tr>'; }
    echo '</tbody></table></div></div>';
}

function sevenbyteiyzico_reverse($rowId, $operation, $amount, $reason, $adminId)
{
    throw new RuntimeException('Addon initiated reversals are disabled until the supported WHMCS transaction reversal API can be verified. Use the native WHMCS refund action; do not submit a second provider operation.');
}

function sevenbyteiyzico_admin_styles()
{
    return <<<'CSS'
<style>
@import url('https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@700&display=swap');
.iyz{--iyz-cyan:#0ea5c6;--iyz-violet:#6a5be0;--iyz-ink:#0f1b2d;--iyz-muted:#64748b;--iyz-line:#e6ecf3;--iyz-surface:#fff;--iyz-bg:#f6f9fc;--iyz-ok:#0f8a66;--iyz-okbg:#e6f6ef;--iyz-warn:#9a6a04;--iyz-warnbg:#fbf2d8;--iyz-danger:#d62a4d;--iyz-dangerbg:#fde7ec;--iyz-info:#1366d6;--iyz-infobg:#e8f1fd;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,Helvetica,Arial,sans-serif;color:var(--iyz-ink);line-height:1.45;max-width:1180px}
.iyz *{box-sizing:border-box}
.iyz a{text-decoration:none}
.iyz-head{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin:2px 0 20px}
.iyz-logo{width:44px;height:44px;border-radius:10px;flex:none;box-shadow:0 10px 22px -10px rgba(37,99,235,.6);display:block}
.iyz-title{font-size:21px;font-weight:800;line-height:1.1}
.iyz-sub{font-size:12.5px;color:var(--iyz-muted);margin-top:2px}
.iyz-badge{margin-left:auto;font-size:11.5px;font-weight:700;letter-spacing:.09em;padding:7px 14px;border-radius:999px;text-transform:uppercase}
.iyz-badge-sandbox{color:var(--iyz-warn);background:var(--iyz-warnbg)}
.iyz-badge-live{color:#fff;background:var(--iyz-danger);box-shadow:0 8px 18px -8px var(--iyz-danger)}
.iyz-badge-disabled{color:var(--iyz-muted);background:#eef2f7}
.iyz-tabs{display:flex;gap:6px;border-bottom:1px solid var(--iyz-line);margin-bottom:22px;flex-wrap:wrap}
.iyz-tab{padding:10px 18px;border-radius:10px 10px 0 0;color:var(--iyz-muted);font-weight:600;font-size:14px;border:1px solid transparent;border-bottom:none;position:relative;top:1px}
.iyz-tab:hover{color:var(--iyz-ink);background:#fff}
.iyz-tab.on{color:var(--iyz-cyan);background:var(--iyz-surface);border-color:var(--iyz-line);box-shadow:inset 0 -3px 0 var(--iyz-cyan)}
.iyz-alert{border-radius:12px;padding:12px 16px;margin-bottom:18px;font-size:14px;border:1px solid}
.iyz-alert-info{background:var(--iyz-infobg);border-color:#cfe0fb;color:#0d4ea6}
.iyz-alert-ok{background:var(--iyz-okbg);border-color:#bfe8d6;color:#0b6e51}
.iyz-alert-warn{background:var(--iyz-warnbg);border-color:#efdfab;color:#86600a}
.iyz-alert-danger{background:var(--iyz-dangerbg);border-color:#f6ccd6;color:#a11733}
.iyz-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:22px}
.iyz-card{background:var(--iyz-surface);border:1px solid var(--iyz-line);border-radius:16px;padding:16px 18px;box-shadow:0 14px 34px -26px rgba(20,48,92,.5)}
.iyz-stat .k{font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--iyz-muted)}
.iyz-stat .v{font-size:30px;font-weight:800;margin-top:7px;line-height:1;letter-spacing:-.01em}
.iyz-stat .rows{margin-top:9px;font-size:13.5px}
.iyz-stat .rows div{display:flex;justify-content:space-between;gap:12px;padding:4px 0;border-top:1px dashed var(--iyz-line)}
.iyz-stat .rows div:first-child{border-top:none}
.iyz-panel{background:var(--iyz-surface);border:1px solid var(--iyz-line);border-radius:16px;padding:20px 22px;box-shadow:0 14px 34px -26px rgba(20,48,92,.5);margin-bottom:20px}
.iyz-panel h2,.iyz-panel h3{margin:0 0 16px;font-size:16px;font-weight:700}
.iyz-count{display:inline-block;font-size:12px;font-weight:700;color:var(--iyz-cyan);background:var(--iyz-infobg);border-radius:999px;padding:2px 10px;vertical-align:middle;margin-left:6px}
.iyz-scroll{overflow-x:auto}
.iyz-table{width:100%;border-collapse:separate;border-spacing:0;font-size:13.5px;min-width:620px}
.iyz-table th{text-align:left;font-size:10.5px;letter-spacing:.06em;text-transform:uppercase;color:var(--iyz-muted);font-weight:700;padding:9px 12px;border-bottom:1px solid var(--iyz-line);white-space:nowrap}
.iyz-table td{padding:11px 12px;border-bottom:1px solid var(--iyz-line);vertical-align:middle}
.iyz-table tbody tr:last-child td{border-bottom:none}
.iyz-table tbody tr:hover{background:var(--iyz-bg)}
.iyz-num{font-variant-numeric:tabular-nums;white-space:nowrap}
.iyz-mono{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12.5px}
.iyz-dim{color:var(--iyz-muted)}
.iyz-pill{display:inline-block;font-size:11px;font-weight:700;padding:3px 10px;border-radius:999px;white-space:nowrap}
.iyz-pill-ok{color:var(--iyz-ok);background:var(--iyz-okbg)}
.iyz-pill-warn{color:var(--iyz-warn);background:var(--iyz-warnbg)}
.iyz-pill-danger{color:var(--iyz-danger);background:var(--iyz-dangerbg)}
.iyz-pill-info{color:var(--iyz-info);background:var(--iyz-infobg)}
.iyz-pill-muted{color:var(--iyz-muted);background:#eef2f7}
.iyz-empty{text-align:center;color:var(--iyz-muted);padding:26px 10px;font-size:14px}
.iyz-form label{font-weight:600;font-size:13px;display:block;margin-bottom:7px}
.iyz-field{margin-bottom:17px}
.iyz-two{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.iyz-input{width:100%;max-width:440px;border:1px solid var(--iyz-line);border-radius:10px;padding:9px 12px;font-size:14px;background:#fff;color:var(--iyz-ink)}
.iyz-input:focus{outline:none;border-color:var(--iyz-cyan);box-shadow:0 0 0 3px rgba(14,165,198,.16)}
.iyz-help{color:var(--iyz-muted);font-size:12px;margin-top:5px;font-weight:400}
.iyz-inst{display:flex;flex-wrap:wrap;gap:10px}
.iyz-inst label{display:flex;align-items:center;gap:7px;border:1px solid var(--iyz-line);border-radius:11px;padding:8px 12px;font-weight:600;font-size:13px;background:#fff;margin:0}
.iyz-inst input[type=number]{width:72px;border:1px solid var(--iyz-line);border-radius:8px;padding:4px 8px;font-size:13px}
.iyz-live{display:flex;align-items:flex-start;gap:10px;border:1px solid #f6ccd6;background:var(--iyz-dangerbg);border-radius:12px;padding:13px 15px;margin:4px 0 18px;font-weight:500;color:#7a1024;font-size:13.5px}
.iyz-live input{margin-top:3px}
.iyz-btns{display:flex;gap:10px;flex-wrap:wrap}
.iyz-btn{display:inline-flex;align-items:center;gap:8px;border:none;border-radius:11px;padding:10px 20px;font-weight:700;font-size:14px;cursor:pointer}
.iyz-btn-primary{background:linear-gradient(135deg,var(--iyz-cyan),var(--iyz-violet));color:#fff;box-shadow:0 12px 26px -12px var(--iyz-violet)}
.iyz-btn-primary:hover{filter:brightness(1.05)}
.iyz-btn-ghost{background:#fff;border:1px solid var(--iyz-line);color:var(--iyz-ink)}
.iyz-btn-ghost:hover{border-color:var(--iyz-cyan);color:var(--iyz-cyan)}
.iyz-urls code{display:inline-block;background:var(--iyz-bg);border:1px solid var(--iyz-line);border-radius:8px;padding:5px 10px;font-size:12.5px;word-break:break-all;margin-top:3px}
.iyz-filter{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:18px}
.iyz-filter .iyz-input{max-width:210px}
.iyz-pager{display:flex;gap:6px;flex-wrap:wrap;margin-top:16px}
.iyz-pager a{border:1px solid var(--iyz-line);border-radius:9px;padding:6px 12px;color:var(--iyz-ink);font-size:13px;font-weight:600}
.iyz-pager a:hover{border-color:var(--iyz-cyan);color:var(--iyz-cyan)}
.iyz-pager a.on{background:var(--iyz-cyan);color:#fff;border-color:var(--iyz-cyan)}
.iyz-link{color:var(--iyz-cyan);font-weight:600}
.iyz-link:hover{text-decoration:underline}
.iyz-detail-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:10px}
.iyz-detail-id{font-size:18px;font-weight:700;margin-top:3px}
.iyz-dl{display:grid;grid-template-columns:230px 1fr;gap:0;margin:0}
.iyz-dl dt{color:var(--iyz-muted);font-size:13px;padding:9px 0;border-bottom:1px solid var(--iyz-line);font-weight:600}
.iyz-dl dd{margin:0;padding:9px 0;border-bottom:1px solid var(--iyz-line);font-size:14px}
.iyz-dl dt:last-of-type,.iyz-dl dd:last-of-type{border-bottom:none}
@media(max-width:1100px){.iyz-grid{grid-template-columns:repeat(2,1fr)}}
@media(max-width:620px){.iyz-grid{grid-template-columns:1fr}.iyz-two{grid-template-columns:1fr}.iyz-dl{grid-template-columns:1fr}.iyz-dl dt{border-bottom:none;padding-bottom:0}.iyz-dl dd{padding-top:2px}}
</style>
CSS;
}
