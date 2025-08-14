<?php
/**
 * WHMCS Callback for PAYUNi UPP (Unipay)
 */

use WHMCS\Billing\Invoice;
use WHMCS\Database\Capsule;

require_once __DIR__ . '/../unipay/unipay_init.php';

// WHMCS bootstrap
$whmcsRoot = dirname(dirname(dirname(__DIR__)));
require_once $whmcsRoot . '/init.php';
require_once $whmcsRoot . '/includes/gatewayfunctions.php';
require_once $whmcsRoot . '/includes/invoicefunctions.php';

$gatewayModule = 'unipay';
$gatewayParams = getGatewayVariables($gatewayModule);
if (!$gatewayParams['type']) {
    die('Module Not Activated');
}

$mode    = ($gatewayParams['mode'] ?? 'sandbox') === 'prod' ? 'prod' : 'sandbox';
$debug   = !empty($gatewayParams['debug']);
$merID   = trim($gatewayParams['merID'] ?? '');
$hashKey = trim($gatewayParams['hashKey'] ?? '');
$hashIV  = trim($gatewayParams['hashIV'] ?? '');

// helper: decrypt and verify
$decrypt = function(array $post) use ($hashKey, $hashIV) {
    if (!isset($post['EncryptInfo'], $post['HashInfo'])) {
        throw new Exception('missing fields');
    }
    $encrypt = $post['EncryptInfo'];
    $hash    = $post['HashInfo'];
    $calc    = strtoupper(hash('sha256', $hashKey . $encrypt . $hashIV));
    if ($calc !== $hash) {
        throw new Exception('hash mismatch');
    }
    list($encData, $tagB64) = explode(':::', hex2bin($encrypt), 2);
    $plain = openssl_decrypt($encData, 'aes-256-gcm', trim($hashKey), 0, trim($hashIV), base64_decode($tagB64));
    parse_str($plain, $arr);
    return $arr;
};

$type = $_GET['type'] ?? '';

try {
    if ($type === 'relay') {
        // Server-side throttling to avoid accidental double submit
        $invoiceId = (int) ($_POST['invoiceid'] ?? 0);
        if (!$invoiceId) { throw new Exception('missing invoice'); }

        $lockKey = 'unipay_lock_' . $invoiceId;
        // Use WHMCS tblconfiguration as simple KV or create our own table; here use our own table like codes table
        try {
            if (!Capsule::schema()->hasTable('mod_unipay_locks')) {
                Capsule::schema()->create('mod_unipay_locks', function ($table) {
                    $table->integer('invoiceid')->primary();
                    $table->integer('locked_at');
                });
            }
        } catch (\Throwable $e) {}

        $now = time();
        $row = null;
        try {
            $row = Capsule::table('mod_unipay_locks')->where('invoiceid', $invoiceId)->first();
        } catch (\Throwable $e) {}

        $cooldown = 30; // seconds
        if ($row && ($now - (int)$row->locked_at) < $cooldown) {
            $left = $cooldown - ($now - (int)$row->locked_at);
                echo '<div style="padding:16px;border:1px solid #ddd;margin:20px;font-family:sans-serif;">'
                    . '請稍候 ' . (int)$left . ' 秒後再試。'
                    . '<br><a href="' . htmlspecialchars($gatewayParams['systemurl']) . '/viewinvoice.php?id=' . (int)$invoiceId . '">返回發票</a>'
                    . '</div>';
            exit;
        }

        // set/update lock
        try {
            if ($row) {
                Capsule::table('mod_unipay_locks')->where('invoiceid', $invoiceId)->update(['locked_at' => $now]);
            } else {
                Capsule::table('mod_unipay_locks')->insert(['invoiceid' => $invoiceId, 'locked_at' => $now]);
            }
        } catch (\Throwable $e) {}

        // Forward to PAYUNi endpoint
        $modePost = ($_POST['mode'] ?? 'sandbox') === 'prod' ? 'prod' : 'sandbox';
        $endpoint = $modePost === 'prod' ? 'https://api.payuni.com.tw/api/upp' : 'https://sandbox-api.payuni.com.tw/api/upp';
        $fields = [
            'MerID' => $_POST['MerID'] ?? '',
            'Version' => $_POST['Version'] ?? '1.0',
            'EncryptInfo' => $_POST['EncryptInfo'] ?? '',
            'HashInfo' => $_POST['HashInfo'] ?? '',
        ];

        // Render relay form for POST forward
        echo '<html><body onload="document.getElementById(\'relay\').submit();">';
        echo '<form id="relay" method="post" action="' . htmlspecialchars($endpoint) . '">';
        foreach ($fields as $k=>$v) {
            echo '<input type="hidden" name="' . htmlspecialchars($k) . '" value="' . htmlspecialchars($v) . '">';
        }
        echo '<noscript><button type="submit">Continue</button></noscript>';
        echo '</form></body></html>';
        exit;
    }
    if ($type === 'return') {
        // 前景 Return：導回發票
        $invoiceId = (int) ($_GET['invoiceid'] ?? 0);
        if ($debug) {
            logTransaction('PAYUNi UPP (Unipay)', ['action' => 'return', 'get' => $_GET, 'post' => $_POST], 'Info');
        }
        $redir = 'viewinvoice.php?id=' . $invoiceId;
        if ($invoiceId) {
            header('Location: ' . $gatewayParams['systemurl'] . '/' . $redir);
        } else {
            echo 'OK';
        }
        exit;
    }

    // 背景 Notify：驗簽、更新發票
    $rawPost = $_POST;
    if ($debug) {
        logTransaction('PAYUNi UPP (Unipay)', ['action' => 'notify_raw', 'data' => $rawPost], 'Info');
    }

    $data = $decrypt($rawPost); // EncryptInfo decoded array

    // 基本欄位
    $merTradeNo  = $data['MerTradeNo'] ?? '';
    $tradeAmt    = (int) ($data['TradeAmt'] ?? 0);
    $tradeStatus = (string) ($data['TradeStatus'] ?? '');
    $status      = $data['Status'] ?? '';
    $message     = $data['Message'] ?? '';

    // 發票ID對應：我們送的是格式 I{invoice}T{timestamp}
    $invoiceId = 0;
    if (preg_match('/^I(\d+)T\d+$/', $merTradeNo, $m)) {
        $invoiceId = (int) $m[1];
    }

    // 檢查發票存在
    $invoiceId = checkCbInvoiceID($invoiceId, $gatewayModule);

    // 交易重複通知處理：以回傳中的 TradeNo 做為 txnid
    $transactionId = $data['TradeNo'] ?? ($data['PayNo'] ?? ('UNIPAY-' . ($data['Timestamp'] ?? time())));
    checkCbTransID($transactionId);

    // 若為取號（ATM/CVS），儲存繳費資訊供發票頁顯示並阻擋再次送單
    $paymentType = (int) ($data['PaymentType'] ?? 0);
    if (in_array($paymentType, [2,3,5,6,7,9,10,11], true)) {
        $toSave = [
            'invoiceid'   => $invoiceId,
            'payment_type'=> (string)$paymentType,
            'pay_no'      => (string)($data['PayNo'] ?? ''),
            'bank_type'   => (string)($data['BankType'] ?? ''),
            'store'       => (string)($data['Store'] ?? ''),
            'expire_date' => (string)($data['ExpireDate'] ?? ($data['PayTime'] ?? '')),
            'trade_no'    => (string)($data['TradeNo'] ?? ''),
            'updated_at'  => date('Y-m-d H:i:s'),
        ];
        try {
            if (Capsule::table('mod_unipay_codes')->where('invoiceid', $invoiceId)->exists()) {
                Capsule::table('mod_unipay_codes')->where('invoiceid', $invoiceId)->update($toSave);
            } else {
                $toSave['created_at'] = date('Y-m-d H:i:s');
                Capsule::table('mod_unipay_codes')->insert($toSave);
            }
        } catch (\Throwable $e) {
            // ignore DB persistence failure
        }
    }

    // 狀態判斷
    if ($status === 'SUCCESS' && (string)$tradeStatus === '1') {
        // 已付款
        addInvoicePayment($invoiceId, $transactionId, $tradeAmt, 0, $gatewayModule);
        logTransaction('PAYUNi UPP (Unipay)', ['action' => 'notify', 'decoded' => $data], 'Successful');
        echo 'SUCCESS';
        exit;
    }

    // 其他狀態：記錄資訊
    logTransaction('PAYUNi UPP (Unipay)', ['action' => 'notify', 'decoded' => $data], 'Info');
    echo 'SUCCESS'; // 仍回 SUCCESS，避免重送
    exit;
} catch (Throwable $e) {
    logTransaction('PAYUNi UPP (Unipay)', ['error' => $e->getMessage(), 'post' => $_POST], 'Error');
    echo 'FAIL';
    exit;
}


