<?php
/**
 * Plugin Name: 1000Pay WooCommerce Ödeme Geçidi
 * Plugin URI:  https://developer.1000pay.com/
 * Description: 1000Pay Sanal POS entegrasyonu – 3D Secure, Taksit, İade ve İptal desteği.
 * Version:     1.0.0
 * Author:      1000Pay
 * Text Domain: 1000pay-woocommerce
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * WC requires at least: 5.0
 * WC tested up to: 9.0
 */

defined( 'ABSPATH' ) || exit;

define( 'MILPAY_VERSION',     '1.0.0' );
define( 'MILPAY_PLUGIN_FILE', __FILE__ );
define( 'MILPAY_PLUGIN_DIR',  plugin_dir_path( __FILE__ ) );
define( 'MILPAY_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );

/**
 * WooCommerce yoksa eklentiyi devre dışı bırak.
 */
/*
 * ── Classic Gateway ──────────────────────────────────────────────────────────
 * Priority 11 → WooCommerce'in kendi plugins_loaded (10) hook'u çalıştıktan
 * SONRA çalışır. WC_Payment_Gateway bu noktada hazırdır.
 */
add_action( 'plugins_loaded', 'milpay_init', 11 );
function milpay_init() {
    if ( ! class_exists( 'WooCommerce' ) ) {
        add_action( 'admin_notices', function () {
            echo '<div class="error"><p><strong>1000Pay:</strong> WooCommerce etkin değil. Lütfen önce WooCommerce\'i etkinleştirin.</p></div>';
        } );
        return;
    }

    require_once MILPAY_PLUGIN_DIR . 'includes/class-1000pay-api.php';
    require_once MILPAY_PLUGIN_DIR . 'includes/class-1000pay-gateway.php';

    add_filter( 'woocommerce_payment_gateways', 'milpay_add_gateway' );

    /*
     * ── AJAX Handler'ları ──────────────────────────────────────────────────────
     *
     * KRİTİK SORUN & ÇÖZÜM:
     * AJAX handler'ları gateway constructor'ında register edilirse ÇALIŞMAZ.
     *
     * Neden? admin-ajax.php işlenirken WooCommerce payment gateway'lerini
     * otomatik olarak instantiate ETMEZ. Constructor hiç çalışmaz →
     * wp_ajax_* hook'ları hiç register edilmez → WordPress handler bulamaz →
     * 400 Bad Request döner.
     *
     * Çözüm: Handler'ları burada, milpay_init() içinde — sınıf yüklendikten
     * hemen sonra — bağımsız fonksiyon olarak register ediyoruz.
     * Bu sayede admin-ajax.php isteğinde de kesinlikle bulunurlar.
     */
    add_action( 'wp_ajax_nopriv_milpay_get_tokenize_params', 'milpay_ajax_tokenize_params' );
    add_action( 'wp_ajax_milpay_get_tokenize_params',        'milpay_ajax_tokenize_params' );

    add_action( 'wp_ajax_nopriv_milpay_get_installments',   'milpay_ajax_installments' );
    add_action( 'wp_ajax_milpay_get_installments',           'milpay_ajax_installments' );

    add_action( 'wp_ajax_nopriv_milpay_get_3ds_content', 'milpay_ajax_get_3ds_content' );
    add_action( 'wp_ajax_milpay_get_3ds_content',        'milpay_ajax_get_3ds_content' );

    // Admin AJAX: İptal ve İade (gateway instantiate edilmeden çalışması için top-level)
    add_action( 'wp_ajax_milpay_cancel_order', 'milpay_ajax_cancel_order' );
    add_action( 'wp_ajax_milpay_refund_order', 'milpay_ajax_refund_order' );
}

/**
 * AJAX: Tokenizasyon parametrelerini döndür (kart verisi hiç sunucuya uğramaz).
 * Hem Classic hem Block Checkout kullanır.
 */
function milpay_ajax_tokenize_params(): void {
    check_ajax_referer( 'milpay_tokenize_params', 'nonce' );

    $settings = get_option( 'woocommerce_1000pay_settings', [] );
    $api      = new Milpay_API(
        $settings['public_key']      ?? '',
        $settings['private_key']     ?? '',
        $settings['merchant_number'] ?? '',
        $settings['base_url']        ?? 'https://testpf-api.1000pay.com'
    );

    $conv = (string) wp_rand( 100000000, 999999999 );
    wp_send_json_success( $api->get_tokenize_params( $conv ) );
}

/**
 * AJAX: 3DS modal için HTML içeriğini döndür.
 */
function milpay_ajax_get_3ds_content(): void {
    check_ajax_referer( 'milpay_get_3ds', 'nonce' );

    $token = sanitize_text_field( $_POST['token'] ?? '' );
    $data  = get_transient( 'milpay_3ds_' . $token );

    if ( ! $data ) {
        wp_send_json_error( [ 'message' => 'Oturum sona ermiş.' ] );
        return;
    }

    wp_send_json_success( [ 'html' => $data['html_content'] ?? '' ] );
}

/**
 * Yardımcı: İstemci IP'sini döndür.
 */
function milpay_get_client_ip(): string {
    foreach ( [ 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR' ] as $key ) {
        if ( ! empty( $_SERVER[ $key ] ) ) {
            $ip = trim( explode( ',', $_SERVER[ $key ] )[0] );
            if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
                return $ip;
            }
        }
    }
    return '127.0.0.1';
}

/**
 * AJAX: Admin – 1000Pay İptal (reverse).
 */
function milpay_ajax_cancel_order(): void {
    $order_id = (int) ( $_POST['order_id'] ?? 0 );
    check_ajax_referer( 'milpay_cancel_' . $order_id, 'nonce' );

    if ( ! current_user_can( 'edit_shop_orders' ) ) {
        wp_send_json_error( [ 'message' => 'Yetki yok.' ] );
        return;
    }

    $order        = wc_get_order( $order_id );
    $milpay_order = $order->get_meta( '_milpay_order_id' );
    $conv_id      = (string) wp_rand( 100000000, 999999999 );
    $reason       = sanitize_text_field( $_POST['reason'] ?? 'Admin iptal' );
    $identity_no  = sanitize_text_field( $_POST['identity_number'] ?? '' );

    $settings = get_option( 'woocommerce_1000pay_settings', [] );
    $api      = new Milpay_API(
        $settings['public_key']      ?? '',
        $settings['private_key']     ?? '',
        $settings['merchant_number'] ?? '',
        $settings['base_url']        ?? 'https://testpf-api.1000pay.com'
    );

    $params = [
        'orderId'                        => $milpay_order,
        'originalOrderId'                => (string) $order_id,
        'languageCode'                   => 'TR',
        'paymentChannel'                 => $settings['payment_channel'] ?? 'WEB',
        'merchantCustomerEmail'          => $order->get_billing_email(),
        'merchantCustomerIp'             => milpay_get_client_ip(),
        'merchantCustomerPhoneCode'      => '90',
        'merchantCustomerPhoneNumber'    => preg_replace( '/\D/', '', $order->get_billing_phone() ),
        'merchantCustomerIdentityNumber' => $identity_no,
        'reason'                         => $reason ?: 'Admin iptal',
    ];

    $result = $api->cancel( $params, $conv_id );

    if ( $result['success'] ) {
        $order->update_status( 'cancelled', '1000Pay üzerinden iptal edildi. Provizon: ' . ( $result['data']['provisionNumber'] ?? '-' ) );
        wp_send_json_success();
    } else {
        wp_send_json_error( [ 'message' => '1000Pay iptal hatası: ' . $result['error'] ] );
    }
}

/**
 * AJAX: Admin – 1000Pay İade (return).
 */
function milpay_ajax_refund_order(): void {
    $order_id = (int) ( $_POST['order_id'] ?? 0 );
    check_ajax_referer( 'milpay_refund_' . $order_id, 'nonce' );

    if ( ! current_user_can( 'edit_shop_orders' ) ) {
        wp_send_json_error( [ 'message' => 'Yetki yok.' ] );
        return;
    }

    $order        = wc_get_order( $order_id );
    $milpay_order = $order->get_meta( '_milpay_order_id' );
    $conv_id      = (string) wp_rand( 100000000, 999999999 );
    $amount       = (float) ( $_POST['amount'] ?? 0 );
    $reason       = sanitize_text_field( $_POST['reason'] ?? 'Müşteri talebi' );
    $identity_no  = sanitize_text_field( $_POST['identity_number'] ?? '' );

    if ( empty( $milpay_order ) ) {
        wp_send_json_error( [ 'message' => '1000Pay sipariş ID\'si bulunamadı.' ] );
        return;
    }

    if ( $amount <= 0 ) {
        wp_send_json_error( [ 'message' => 'Geçersiz iade tutarı.' ] );
        return;
    }

    $settings = get_option( 'woocommerce_1000pay_settings', [] );
    $api      = new Milpay_API(
        $settings['public_key']      ?? '',
        $settings['private_key']     ?? '',
        $settings['merchant_number'] ?? '',
        $settings['base_url']        ?? 'https://testpf-api.1000pay.com'
    );

    $params = [
        'orderId'                        => $milpay_order,
        'originalOrderId'                => (string) $order_id,
        'amount'                         => (string) $amount,
        'languageCode'                   => 'TR',
        'paymentChannel'                 => $settings['payment_channel'] ?? 'WEB',
        'merchantCustomerEmail'          => $order->get_billing_email(),
        'merchantCustomerIp'             => milpay_get_client_ip(),
        'merchantCustomerPhoneCode'      => '90',
        'merchantCustomerPhoneNumber'    => preg_replace( '/\D/', '', $order->get_billing_phone() ),
        'merchantCustomerIdentityNumber' => $identity_no,
        'reason'                         => $reason ?: 'Müşteri talebi',
    ];

    $result = $api->refund( $params, $conv_id );

    if ( $result['success'] ) {
        $remaining = $result['data']['remainingAmount'] ?? 0;
        $order->add_order_note( sprintf(
            '1000Pay iade başarılı. Tutar: %s %s | Kalan: %s | Provizon: %s',
            $amount,
            get_woocommerce_currency(),
            $remaining,
            $result['data']['provisionNumber'] ?? '-'
        ) );
        wp_send_json_success( [ 'message' => 'İade başarılı.' ] );
    } else {
        wp_send_json_error( [ 'message' => '1000Pay iade hatası: ' . $result['error'] ] );
    }
}

/**
 * AJAX: BIN ve tutara göre taksit seçeneklerini döndür.
 * Hem Classic hem Block Checkout kullanır.
 */
function milpay_ajax_installments(): void {
    check_ajax_referer( 'milpay_installments', 'nonce' );

    $bin    = sanitize_text_field( $_POST['bin']    ?? '' );
    $amount = (float)             ( $_POST['amount'] ?? 0 );
    $conv   = (string) wp_rand( 100000000, 999999999 );

    $settings = get_option( 'woocommerce_1000pay_settings', [] );
    $api      = new Milpay_API(
        $settings['public_key']      ?? '',
        $settings['private_key']     ?? '',
        $settings['merchant_number'] ?? '',
        $settings['base_url']        ?? 'https://testpf-api.1000pay.com'
    );

    $result = $api->get_installments( $bin, $amount, $conv );

    if ( ! $result['success'] ) {
        wp_send_json_error( [ 'message' => $result['error'] ] );
        return;
    }

    // Maksimum taksit filtreleme
    $max  = (int) ( $settings['max_installment'] ?? 12 );
    $data = $result['data'];
    if ( ! empty( $data['loyaltyInstallmentPricing'] ) ) {
        $data['loyaltyInstallmentPricing'] = array_values( array_filter(
            $data['loyaltyInstallmentPricing'],
            fn( $item ) => (int) ( $item['installmentNumber'] ?? 0 ) <= $max
        ) );
    }

    wp_send_json_success( $data );
}

/*
 * ── Block Checkout Entegrasyonu ──────────────────────────────────────────────
 *
 * KRİTİK: Bu hook DOSYA YÜKLENİRKEN (top-level) register edilmeli.
 *
 * Neden? woocommerce_blocks_loaded, WooCommerce'in kendi plugins_loaded
 * callback'i (priority 10) içinde tetiklenir. Eğer bu hook'u milpay_init
 * (priority 11) içinde register edersek, hook çoktan geçmiş olur ve
 * callback'imiz hiç çalışmaz → Block Checkout ödeme yöntemi görmez.
 */
add_action( 'woocommerce_blocks_loaded', 'milpay_register_blocks_integration' );

function milpay_register_blocks_integration() {
    // AbstractPaymentMethodType → WC Blocks >= 7.6 (WC 8.x ile birlikte gelir)
    if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
        return;
    }

    // Blocks sınıfı new Milpay_API() kullandığından API sınıfının yüklü olması gerekir.
    // milpay_init (priority 11) bu noktada henüz çalışmamış olabilir → require_once ile güvenli.
    require_once MILPAY_PLUGIN_DIR . 'includes/class-1000pay-api.php';
    require_once MILPAY_PLUGIN_DIR . 'includes/class-1000pay-blocks.php';

    add_action(
        'woocommerce_blocks_payment_method_type_registration',
        function ( \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry ) {
            $registry->register( new Milpay_Blocks_Integration() );
        }
    );
}

function milpay_add_gateway( $gateways ) {
    $gateways[] = 'Milpay_Gateway';
    return $gateways;
}

/**
 * HPOS (High-Performance Order Storage) ve Cart/Checkout Blocks uyumluluğu.
 * WooCommerce bu bildirimleri `before_woocommerce_init` hook'unda bekler.
 */
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        // HPOS – özel sipariş tabloları ile uyumlu
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            MILPAY_PLUGIN_FILE,
            true
        );
        // Cart/Checkout Blocks – Block Checkout destekleniyor
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'cart_checkout_blocks',
            MILPAY_PLUGIN_FILE,
            true
        );
    }
} );

/**
 * 3DS yönlendirme sayfası için rewrite kuralı ekle.
 * /1000pay-3ds/?token=XXX  →  3ds-page.php template'ini göster
 */
add_action( 'init', 'milpay_add_rewrite_rules' );
function milpay_add_rewrite_rules() {
    add_rewrite_rule( '^1000pay-3ds/?$', 'index.php?milpay_3ds=1', 'top' );
    add_filter( 'query_vars', function ( $vars ) {
        $vars[] = 'milpay_3ds';
        return $vars;
    } );
}

add_action( 'template_redirect', 'milpay_handle_3ds_page' );
function milpay_handle_3ds_page() {
    if ( ! get_query_var( 'milpay_3ds' ) ) {
        return;
    }
    $token = isset( $_GET['token'] ) ? sanitize_text_field( $_GET['token'] ) : '';
    if ( empty( $token ) ) {
        wp_die( 'Geçersiz istek.' );
    }
    $data = get_transient( 'milpay_3ds_' . $token );
    if ( ! $data ) {
        wp_die( '3D Secure oturumu sona ermiş veya geçersiz. Lütfen tekrar deneyiniz.' );
    }
    include MILPAY_PLUGIN_DIR . 'templates/3ds-page.php';
    exit;
}

/**
 * Eklenti etkinleştirildiğinde permalink önbelleğini temizle.
 */
register_activation_hook( __FILE__, function () {
    milpay_add_rewrite_rules();
    flush_rewrite_rules();
} );

register_deactivation_hook( __FILE__, function () {
    flush_rewrite_rules();
} );
