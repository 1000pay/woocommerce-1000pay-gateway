<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>3D Secure Doğrulama – <?php bloginfo( 'name' ); ?></title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            background: #f4f6f9;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: flex-start;
            min-height: 100vh;
            padding: 20px;
        }
        .milpay-3ds-header {
            width: 100%;
            max-width: 600px;
            background: #fff;
            padding: 16px 24px;
            border-radius: 8px 8px 0 0;
            border-bottom: 2px solid #1a73e8;
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .milpay-3ds-header img {
            height: 32px;
        }
        .milpay-3ds-header span {
            font-weight: 600;
            font-size: 1em;
            color: #333;
        }
        .milpay-3ds-container {
            width: 100%;
            max-width: 600px;
            background: #fff;
            border-radius: 0 0 8px 8px;
            box-shadow: 0 2px 12px rgba(0,0,0,0.08);
            overflow: hidden;
        }
        .milpay-3ds-iframe {
            width: 100%;
            min-height: 500px;
            border: none;
            display: block;
        }
        .milpay-3ds-loading {
            text-align: center;
            padding: 40px;
            color: #666;
        }
        .milpay-3ds-security-note {
            margin-top: 14px;
            font-size: 0.8em;
            color: #888;
            text-align: center;
        }
        .milpay-3ds-security-note::before {
            content: '🔒 ';
        }
    </style>
</head>
<body>

<div class="milpay-3ds-header">
    <span>3D Secure Banka Doğrulaması</span>
</div>

<div class="milpay-3ds-container">
    <div class="milpay-3ds-loading" id="milpay-loading">
        <p>Banka doğrulama sayfası yükleniyor...</p>
    </div>
    <iframe
        id="milpay-3ds-frame"
        class="milpay-3ds-iframe"
        style="display:none"
        title="3D Secure Doğrulama"
        sandbox="allow-forms allow-scripts allow-same-origin allow-top-navigation allow-popups"
    ></iframe>
</div>

<p class="milpay-3ds-security-note">
    Bankınızın güvenlik doğrulama sayfasındasınız. Lütfen gelen SMS kodunu giriniz.
</p>

<?php
/**
 * $data değişkeni milpay_handle_3ds_page() fonksiyonundan geliyor.
 * İçeriği: html_content, order_id, three_d_session_id
 */
$html_content = isset( $data['html_content'] ) ? $data['html_content'] : '';
$order_id     = isset( $data['order_id'] )     ? (int) $data['order_id'] : 0;
?>

<script>
(function(){
    var html = <?php echo wp_json_encode( $html_content ); ?>;

    var frame = document.getElementById('milpay-3ds-frame');
    var loading = document.getElementById('milpay-loading');

    if (!html) {
        loading.innerHTML = '<p style="color:#e2401c">3D Secure içeriği yüklenemedi. Lütfen geri dönüp tekrar deneyiniz.</p>' +
            '<a href="<?php echo esc_url( wc_get_checkout_url() ); ?>" style="display:inline-block;margin-top:12px;padding:8px 16px;background:#1a73e8;color:#fff;border-radius:4px;text-decoration:none">Geri Dön</a>';
        return;
    }

    // HTML içeriğini iframe'e yükle
    frame.onload = function(){
        loading.style.display = 'none';
        frame.style.display   = 'block';
    };

    // Blob URL yöntemi (cross-origin iframe sorunlarını önler)
    var blob = new Blob([html], {type: 'text/html'});
    frame.src = URL.createObjectURL(blob);

    // Fallback: Blob desteklenmiyorsa srcdoc kullan
    if (!window.URL || !window.URL.createObjectURL) {
        frame.removeAttribute('src');
        frame.srcdoc = html;
    }
})();
</script>

</body>
</html>
