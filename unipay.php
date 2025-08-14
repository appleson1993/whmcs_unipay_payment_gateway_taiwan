<?php
/**
 * WHMCS Gateway Module: PAYUNi UPP (Unipay)
 * Offsite redirect (Form Post) with background Notify callback
 *
 * Requires PHP 7.1+
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/**
 * Module meta data
 */
function unipay_MetaData()
{
    return [
        'DisplayName' => 'PAYUNi UPP (Unipay)',
        'APIVersion'  => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    ];
}

/**
 * Module configuration
 */
function unipay_config()
{
    return [
        'FriendlyName' => [
            'Type' => 'System',
            'Value' => 'PAYUNi UPP (Unipay)'
        ],
        'merID' => [
            'FriendlyName' => 'MerID (商店代號)',
            'Type' => 'text',
            'Size' => '30',
            'Description' => 'PAYUNi 商店代號',
        ],
        'hashKey' => [
            'FriendlyName' => 'Hash Key',
            'Type' => 'password',
            'Size' => '64',
        ],
        'hashIV' => [
            'FriendlyName' => 'Hash IV',
            'Type' => 'password',
            'Size' => '32',
        ],
        'mode' => [
            'FriendlyName' => '環境',
            'Type' => 'dropdown',
            'Options' => [
                'prod|正式 (api.payuni.com.tw)',
                'sandbox|測試 (sandbox-api.payuni.com.tw)'
            ],
            'Default' => 'sandbox',
            'Description' => '建議先以測試環境驗證交易流程',
        ],
        'debug' => [
            'FriendlyName' => '除錯日誌',
            'Type' => 'yesno',
            'Description' => '記錄交易/回呼資料於 WHMCS Log Transaction',
        ],
    ];
}

/**
 * Generate payment link (auto redirect form)
 */
function unipay_link($params)
{
    $gatewayName = 'unipay';

    // Config
    $merID   = trim($params['merID'] ?? '');
    $hashKey = trim($params['hashKey'] ?? '');
    $hashIV  = trim($params['hashIV'] ?? '');
    $modeOpt = $params['mode'] ?? 'sandbox';
    $mode    = ($modeOpt === 'prod') ? 'prod' : 'sandbox';
    $debug   = !empty($params['debug']);

    if ($merID === '' || $hashKey === '' || $hashIV === '') {
        return '<div class="alert alert-danger">Unipay 未設定金鑰或商店代號。</div>';
    }

    // Ensure storage table exists
    unipay_ensure_table();

    // Invoice
    $invoiceId = (string) $params['invoiceid'];
    $amountDec = (float) $params['amount'];
    // PAYUNi 要求整數金額（TWD），四捨五入
    $tradeAmt  = (int) round($amountDec);
    $description = '訂單編號 #' . $invoiceId;
    // if (!empty($params['description'])) {
    //     $description = mb_substr($params['description'], 0, 550);
    // }

    // Check if a pay code/account already exists for this invoice
    $codeRow = Capsule::table('mod_unipay_codes')->where('invoiceid', (int)$invoiceId)->first();

    // URLs
    $systemUrl = rtrim($params['systemurl'], '/');
    $callback  = $systemUrl . '/modules/gateways/callback/unipay.php';
    $returnUrl = $callback . '?type=return&invoiceid=' . urlencode($invoiceId);
    $notifyUrl = $callback . '?type=notify'; // 背景通知
    $backUrl   = $systemUrl . '/viewinvoice.php?id=' . urlencode($invoiceId);
    $relayUrl  = $callback . '?type=relay';

    // If code already exists, show it and block further redirection/change
    if ($codeRow) {
        $lines = [];
        // if (!empty($codeRow->payment_type)) {
        //     $lines[] = '支付工具：' . htmlspecialchars((string)$codeRow->payment_type );
        // }
        if (!empty($codeRow->bank_type)) {
            $lines[] = '銀行代碼：' . htmlspecialchars((string)$codeRow->bank_type);
        }
        if (!empty($codeRow->store)) {
            $lines[] = '超商通路：' . htmlspecialchars((string)$codeRow->store);
        }
        if (!empty($codeRow->pay_no)) {
            $lines[] = '繳費代碼/虛擬帳號：' . htmlspecialchars((string)$codeRow->pay_no);
        }
        if (!empty($codeRow->expire_date)) {
            $lines[] = '繳費截止：' . htmlspecialchars((string)$codeRow->expire_date);
        }

        $html  = '<div class="alert alert-info" style="margin-top:10px">';
        $html .= '<strong>已取得繳費資訊</strong><br>' . implode('<br>', $lines);
        $html .= '<br><small>已產生繳費資訊，為避免重複取號，請勿更換付款方式或再次前往支付頁。</small>';
        $html .= '</div>';

        // Try hide payment method changer (best-effort, theme-dependent)
        $html .= '<style>.payment-methods,.payment-update,.payment-change{display:none!important;}</style>';
        return $html;
    }

    // Build unique MerTradeNo to avoid PAYUNi 10-minute duplicate check causing immediate return
    $merTradeNo = 'I' . preg_replace('/\D+/', '', $invoiceId) . 'T' . substr((string) time(), -8);

    // Assemble EncryptInfo (query string)
    $encryptInfoQS = http_build_query([
        'MerID'      => $merID,
        'MerTradeNo' => $merTradeNo,
        'TradeAmt'   => $tradeAmt,
        'Timestamp'  => time(),
        'ProdDesc'   => $description,
        'ReturnURL'  => $returnUrl,
        'NotifyURL'  => $notifyUrl,
        'BackURL'    => $backUrl,
    ]);

    // Encrypt (AES-256-GCM) and hash
    $encryptStr = unipay_encrypt($encryptInfoQS, $hashKey, $hashIV);
    $hashInfo   = strtoupper(hash('sha256', $hashKey . $encryptStr . $hashIV));

    $version = '1.0';
    // Relay endpoint (server-side lock and forward to PAYUNi)
    $action  = $relayUrl;

    if ($debug && function_exists('logTransaction')) {
        logTransaction('PAYUNi UPP (Unipay)', [
            'action' => 'link',
            'endpoint' => $action,
            'MerID' => $merID,
            'Version' => $version,
            'EncryptInfo(raw)' => $encryptInfoQS,
        ], 'Info');
    }

    // Render a manual submit form to avoid redirect loop on returning to invoice page
    $html  = '<form method="post" action="' . htmlspecialchars($action) . '" id="unipay_form">';
    $html .= '<input type="hidden" name="invoiceid" value="' . htmlspecialchars($invoiceId) . '">';
    $html .= '<input type="hidden" name="mode" value="' . htmlspecialchars($mode) . '">';
    $html .= '<input type="hidden" name="MerID" value="' . htmlspecialchars($merID) . '">';
    $html .= '<input type="hidden" name="Version" value="' . $version . '">';
    $html .= '<input type="hidden" name="EncryptInfo" value="' . htmlspecialchars($encryptStr) . '">';
    $html .= '<input type="hidden" name="HashInfo" value="' . htmlspecialchars($hashInfo) . '">';
    $html .= '<button type="submit" class="btn btn-primary">前往 PAYUNi 支付</button>';
    $html .= '</form>';
    $html .= '<p style="color:white;margin:15px">注意: 如果以選擇超商或ATM付款跳轉回來此頁，請刷新網頁獲得繳費單號。<p>';
    $html .= '<button onclick="location.reload();" class="btn btn-primary">刷新網頁</button>';

    return $html;
}

/**
 * AES-256-GCM encryption used by PAYUNi SDK
 * Returns hex string of: bin2hex(encrypted . ':::' . base64_encode(tag))
 */
function unipay_encrypt(string $plainQuery, string $key, string $iv): string
{
    $tag = '';
    $encrypted = openssl_encrypt($plainQuery, 'aes-256-gcm', trim($key), 0, trim($iv), $tag);
    return trim(bin2hex($encrypted . ':::' . base64_encode($tag)));
}

/**
 * Ensure storage table exists for code/account info
 */
function unipay_ensure_table(): void
{
    try {
        if (!Capsule::schema()->hasTable('mod_unipay_codes')) {
            Capsule::schema()->create('mod_unipay_codes', function ($table) {
                $table->increments('id');
                $table->integer('invoiceid')->unique();
                $table->string('payment_type', 16)->nullable();
                $table->string('pay_no', 64)->nullable();
                $table->string('bank_type', 16)->nullable();
                $table->string('store', 32)->nullable();
                $table->string('expire_date', 32)->nullable();
                $table->string('trade_no', 32)->nullable();
                $table->timestamps();
            });
        }
    } catch (\Throwable $e) {
        // Silent fail; gateway can still work without table
    }
}
