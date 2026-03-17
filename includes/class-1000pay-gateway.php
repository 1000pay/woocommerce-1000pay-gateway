<?php
/**
 * 1000Pay WooCommerce Ödeme Geçidi
 *
 * – 3D Secure & 3D'siz ödeme
 * – Taksit (installment) desteği
 * – İade (refund)
 * – İptal (cancel/reverse)
 */

defined( 'ABSPATH' ) || exit;

class Milpay_Gateway extends WC_Payment_Gateway {

    /** @var string */
    const GATEWAY_ID = '1000pay';

    /** @var Milpay_API|null */
    private $api = null;

    public function __construct() {
        $this->id                 = self::GATEWAY_ID;
        $this->icon               = MILPAY_PLUGIN_URL . 'assets/images/logo.png';
        $this->has_fields         = true;
        $this->method_title       = '1000Pay Sanal POS';
        $this->method_description = '1000Pay ile kredi/banka kartı ile güvenli ödeme alın. 3D Secure, taksit, iade ve iptal desteği mevcuttur.';

        $this->supports = [
            'products',
            'refunds',
        ];

        $this->init_form_fields();
        $this->init_settings();

        // Ayarlar
        $this->title            = $this->get_option( 'title', '1000Pay ile Güvenli Ödeme' );
        $this->description      = $this->get_option( 'description', 'Kredi veya banka kartınızla güvenli ödeme yapın.' );
        $this->enabled          = $this->get_option( 'enabled' );

        // Kayıt kancaları
        add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [ $this, 'process_admin_options' ] );
        add_action( 'woocommerce_api_1000pay_callback', [ $this, 'handle_3ds_callback' ] );
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_checkout_assets' ] );

        // Not: milpay_get_tokenize_params ve milpay_get_installments AJAX handler'ları
        // artık 1000pay-woocommerce.php'de top-level fonksiyon olarak register edilmektedir.
        // Gateway instantiate edilmeden de çalışmaları için buradan kaldırıldı.

        // Admin sipariş sayfasında İptal & İade butonları
        // Not: milpay_cancel_order ve milpay_refund_order AJAX handler'ları
        // 1000pay-woocommerce.php'de top-level fonksiyon olarak register edilmiştir.
        add_action( 'woocommerce_order_item_add_action_buttons', [ $this, 'add_admin_action_buttons' ] );
    }

    // -------------------------------------------------------------------------
    // Admin Ayarları
    // -------------------------------------------------------------------------

    public function init_form_fields(): void {
        $this->form_fields = [
            'enabled' => [
                'title'   => 'Etkin',
                'type'    => 'checkbox',
                'label'   => '1000Pay ödeme yöntemini etkinleştir',
                'default' => 'yes',
            ],
            'title' => [
                'title'       => 'Başlık',
                'type'        => 'text',
                'description' => 'Ödeme sayfasında görünen başlık.',
                'default'     => '1000Pay ile Güvenli Ödeme',
            ],
            'description' => [
                'title'   => 'Açıklama',
                'type'    => 'textarea',
                'default' => 'Kredi veya banka kartınızla güvenli ödeme yapın.',
            ],
            'api_settings_title' => [
                'title' => 'API Bilgileri',
                'type'  => 'title',
            ],
            'base_url' => [
                'title'       => 'API Base URL',
                'type'        => 'text',
                'description' => 'Test: https://testpf-api.1000pay.com | Prod: Canlı ortam URL\'si',
                'default'     => 'https://testpf-api.1000pay.com',
            ],
            'callback_base_url' => [
                'title'       => 'Callback Base URL (Override)',
                'type'        => 'text',
                'description' => 'Boş bırakılırsa site URL\'si kullanılır. Yerel geliştirmede ngrok/tünel URL\'si girin (örn: https://acritical-beckett-finickingly.ngrok-free.dev). Banka bu adrese OTP sonucunu gönderir.',
                'default'     => '',
                'placeholder' => 'https://your-ngrok-url.ngrok-free.dev',
            ],
            'public_key' => [
                'title'       => 'Public Key',
                'type'        => 'text',
                'description' => '1000Pay merchant panelinden alınan public key.',
                'default'     => '',
            ],
            'private_key' => [
                'title'       => 'Private Key',
                'type'        => 'password',
                'description' => '1000Pay merchant panelinden alınan private key. Kimseyle paylaşmayın.',
                'default'     => '',
            ],
            'merchant_number' => [
                'title'   => 'Merchant Number',
                'type'    => 'text',
                'default' => '',
            ],
            'payment_settings_title' => [
                'title' => 'Ödeme Ayarları',
                'type'  => 'title',
            ],
            'use_3d' => [
                'title'   => '3D Secure',
                'type'    => 'checkbox',
                'label'   => '3D Secure ödemelerini etkinleştir (önerilir)',
                'default' => 'yes',
            ],
            'payment_channel' => [
                'title'       => 'Payment Channel',
                'type'        => 'select',
                'options'     => [
                    'WEB'    => 'WEB',
                    'MOBILE' => 'MOBILE',
                    'PF'     => 'PF',
                ],
                'default'     => 'WEB',
                'description' => 'API\'ye gönderilecek kanal kodu.',
            ],
            'installment_settings_title' => [
                'title' => 'Taksit Ayarları',
                'type'  => 'title',
            ],
            'show_installments' => [
                'title'   => 'Taksit Tablosu',
                'type'    => 'checkbox',
                'label'   => 'Ödeme formunda taksit seçeneklerini göster',
                'default' => 'yes',
            ],
            'max_installment' => [
                'title'       => 'Maksimum Taksit',
                'type'        => 'select',
                'options'     => [
                    '1'  => 'Taksit yok (tek çekim)',
                    '2'  => '2 Taksit',
                    '3'  => '3 Taksit',
                    '6'  => '6 Taksit',
                    '9'  => '9 Taksit',
                    '12' => '12 Taksit',
                    '18' => '18 Taksit',
                ],
                'default'     => '12',
            ],
            'debug_settings_title' => [
                'title' => 'Hata Ayıklama',
                'type'  => 'title',
            ],
            'debug' => [
                'title'   => 'Debug Log',
                'type'    => 'checkbox',
                'label'   => 'WooCommerce log\'larına API istek/yanıtlarını kaydet',
                'default' => 'yes',
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // API Nesnesi
    // -------------------------------------------------------------------------

    private function get_api(): Milpay_API {
        if ( $this->api === null ) {
            $this->api = new Milpay_API(
                $this->get_option( 'public_key' ),
                $this->get_option( 'private_key' ),
                $this->get_option( 'merchant_number' ),
                $this->get_option( 'base_url', 'https://testpf-api.1000pay.com' )
            );
        }
        return $this->api;
    }

    // -------------------------------------------------------------------------
    // Ödeme Formu (Checkout Sayfası)
    // -------------------------------------------------------------------------

    public function payment_fields(): void {
        if ( $this->description ) {
            echo '<p class="milpay-description">' . esc_html( $this->description ) . '</p>';
        }
        ?>
        <div id="milpay-checkout-form" class="milpay-checkout-form">

            <div class="milpay-field-row">
                <label for="milpay_card_holder"><?php esc_html_e( 'Kart Üzerindeki İsim', '1000pay-woocommerce' ); ?> <span class="required">*</span></label>
                <input type="text" id="milpay_card_holder" name="milpay_card_holder"
                       placeholder="Ad Soyad" autocomplete="cc-name" />
            </div>

            <div class="milpay-field-row">
                <label for="milpay_card_number"><?php esc_html_e( 'Kart Numarası', '1000pay-woocommerce' ); ?> <span class="required">*</span></label>
                <input type="text" id="milpay_card_number" name="milpay_card_number"
                       placeholder="•••• •••• •••• ••••"
                       maxlength="19" autocomplete="cc-number" inputmode="numeric" />
            </div>

            <div class="milpay-field-row milpay-field-row--half">
                <div>
                    <label for="milpay_expire_month"><?php esc_html_e( 'Son Kullanma', '1000pay-woocommerce' ); ?> <span class="required">*</span></label>
                    <div class="milpay-expiry">
                        <input type="text" id="milpay_expire_month" name="milpay_expire_month"
                               placeholder="AA" maxlength="2" inputmode="numeric" autocomplete="cc-exp-month" />
                        <span>/</span>
                        <input type="text" id="milpay_expire_year" name="milpay_expire_year"
                               placeholder="YY" maxlength="2" inputmode="numeric" autocomplete="cc-exp-year" />
                    </div>
                </div>
                <div>
                    <label for="milpay_cvv"><?php esc_html_e( 'CVV/CVC', '1000pay-woocommerce' ); ?> <span class="required">*</span></label>
                    <input type="text" id="milpay_cvv" name="milpay_cvv"
                           placeholder="•••" maxlength="4" inputmode="numeric" autocomplete="cc-csc" />
                </div>
            </div>

            <?php if ( $this->get_option( 'show_installments' ) === 'yes' ) : ?>
            <div id="milpay-installments-wrapper" class="milpay-installments-wrapper" style="display:none">
                <label><?php esc_html_e( 'Taksit Seçeneği', '1000pay-woocommerce' ); ?></label>
                <div id="milpay-installments-table"></div>
            </div>
            <?php endif; ?>

            <!-- Sunucuya gönderilecek gizli alanlar -->
            <input type="hidden" id="milpay_card_token"       name="milpay_card_token" />
            <input type="hidden" id="milpay_installment_count" name="milpay_installment_count" value="1" />
        </div>
        <?php
    }

    // -------------------------------------------------------------------------
    // Frontend Scriptleri
    // -------------------------------------------------------------------------

    public function enqueue_checkout_assets(): void {
        if ( ! is_checkout() ) {
            return;
        }

        wp_enqueue_style(
            'milpay-checkout',
            MILPAY_PLUGIN_URL . 'assets/css/checkout.css',
            [],
            MILPAY_VERSION
        );

        wp_enqueue_script(
            'milpay-checkout',
            MILPAY_PLUGIN_URL . 'assets/js/checkout.js',
            [ 'jquery' ],
            MILPAY_VERSION,
            true
        );

        // WC sepet toplam tutarı
        $cart_total = WC()->cart ? (float) WC()->cart->get_total( 'edit' ) : 0;

        // Tokenizasyon için yeni bir conversationId oluştur (siparişten önce; geçici)
        $temp_conv_id = (string) wp_rand( 100000000, 999999999 );
        $token_params = $this->get_api()->get_tokenize_params( $temp_conv_id );

        wp_localize_script( 'milpay-checkout', 'milpayParams', [
            'gatewayId'         => self::GATEWAY_ID,
            'tokenizeEndpoint'  => $token_params['endpoint'],
            'publicKey'         => $token_params['publicKey'],
            'merchantNumber'    => $token_params['merchantNumber'],
            'nonce'             => $token_params['nonce'],
            'signature'         => $token_params['signature'],
            'conversationId'    => $token_params['conversationId'],
            'installmentsAjax'  => admin_url( 'admin-ajax.php' ),
            'nonce_installments'=> wp_create_nonce( 'milpay_installments' ),
            'nonce_tokenize'    => wp_create_nonce( 'milpay_tokenize_params' ),
            'nonce_3ds'         => wp_create_nonce( 'milpay_get_3ds' ),
            'cartTotal'         => $cart_total,
            'showInstallments'  => $this->get_option( 'show_installments' ) === 'yes',
            'maxInstallment'    => (int) $this->get_option( 'max_installment', 12 ),
            'currency'          => get_woocommerce_currency(),
            'i18n' => [
                'tokenizeError'   => 'Kart bilgileri doğrulanamadı. Lütfen kontrol edip tekrar deneyiniz.',
                'singlePayment'   => 'Tek Çekim',
                'installmentFmt'  => '%d Taksit',
                'monthlyFmt'      => 'Aylık %s',
                'totalFmt'        => 'Toplam %s',
            ],
        ] );

    }

    // -------------------------------------------------------------------------
    // NOT: ajax_get_installments, filter_installments, ajax_get_tokenize_params
    // metodları 1000pay-woocommerce.php'deki top-level fonksiyonlara taşındı.
    // Gateway instantiate edilmeden de çalışabilmeleri için bu değişiklik gerekti.
    // -------------------------------------------------------------------------

    // -------------------------------------------------------------------------
    // Alan Doğrulama
    // -------------------------------------------------------------------------

    public function validate_fields(): bool {
        // Block Checkout onPaymentSetup'ta tokenize eder; bu metot sadece Classic Checkout'ta çalışır.
        // Block Checkout için WC kendi validasyonunu yapar, bu metot atlanır.
        $post_data  = $this->get_post_data();
        $card_token = sanitize_text_field( $post_data['milpay_card_token'] ?? '' );

        if ( empty( $card_token ) ) {
            wc_add_notice( 'Kart bilgileri eksik. Lütfen kart numaranızı girerek tekrar deneyiniz.', 'error' );
            return false;
        }

        return true;
    }

    // -------------------------------------------------------------------------
    // Ödeme İşleme
    // -------------------------------------------------------------------------

    public function process_payment( $order_id ): array {
        $order = wc_get_order( $order_id );

        /*
         * Block Checkout, payment_data'yı $_POST['payment_data'] içine dizer
         * (WooCommerce Store API aracılığıyla). Classic Checkout ise doğrudan
         * $_POST kullanır. Her iki kaynaktan da okuyabilmek için yardımcı:
         */
        $post_data   = $this->get_post_data();
        $card_token  = sanitize_text_field( $post_data['milpay_card_token'] ?? '' );
        $installment = (int) ( $post_data['milpay_installment_count'] ?? 1 );
        $card_holder = sanitize_text_field( $post_data['milpay_card_holder'] ?? '' );

        $use_3d  = $this->get_option( 'use_3d' ) === 'yes';
        $conv_id = (string) $order_id;

        if ( empty( $card_token ) ) {
            wc_add_notice( 'Kart bilgileri alınamadı. Lütfen tekrar deneyiniz.', 'error' );
            return [ 'result' => 'failure' ];
        }

        $amount   = (float) $order->get_total();
        $currency = get_woocommerce_currency();

        $customer_name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
        $customer_phone = preg_replace( '/\D/', '', $order->get_billing_phone() );

        // Fatura adres bilgilerini extraParameters olarak gönder
        $extra = array_filter( [
            'firstName'   => $order->get_billing_first_name(),
            'lastName'    => $order->get_billing_last_name(),
            'address'     => $order->get_billing_address_1(),
            'address2'    => $order->get_billing_address_2(),
            'city'        => $order->get_billing_city(),
            'state'       => $order->get_billing_state(),
            'postalCode'  => $order->get_billing_postcode(),
            'country'     => $order->get_billing_country(),
            'phone'       => $customer_phone,
            'email'       => $order->get_billing_email(),
        ], fn( $v ) => $v !== '' && $v !== null );

        $base_params = [
            'amount'                          => $amount,
            'pointAmount'                     => 0,
            'cardToken'                       => $card_token,
            'currency'                        => $currency,
            'paymentType'                     => 'Auth',
            'installmentCount'                => $installment,
            'threeDSessionId'                 => '',
            'originalOrderId'                 => (string) $order_id,
            'languageCode'                    => 'TR',
            'cardHolderName'                  => $card_holder ?: $customer_name,
            'description'                     => sprintf( 'WooCommerce Sipariş #%d', $order_id ),
            'callbackUrl'                     => $this->get_callback_url( $order_id ),
            'paymentChannel'                  => $this->get_option( 'payment_channel', 'WEB' ),
            'paymentSource'                   => 'web',
            'merchantCustomerEmail'           => $order->get_billing_email(),
            'merchantCustomerName'            => $customer_name,
            'merchantCustomerIp'              => $this->get_client_ip(),
            'merchantCustomerPhoneCode'       => '90',
            'merchantCustomerPhoneNumber'     => $customer_phone,
            'merchantCustomerCity'            => $order->get_billing_city(),
            'merchantCustomerCountry'         => $order->get_billing_country(),
            'merchantCustomerIdentityNumber'  => '',
            'extraParameters'                 => empty( $extra ) ? new stdClass() : (object) $extra,
        ];

        if ( $use_3d ) {
            return $this->process_3d_payment( $order, $conv_id, $base_params );
        } else {
            return $this->process_direct_payment( $order, $conv_id, $base_params );
        }
    }

    // -------------------------------------------------------------------------
    // 3D Secure Ödeme Akışı
    // -------------------------------------------------------------------------

    private function process_3d_payment( WC_Order $order, string $conv_id, array $params ): array {
        $api = $this->get_api();

        // 1. 3DS oturumu oluştur — sadece API dokümantasyonundaki alanlar
        $session_result = $api->get_3ds_session( [
            'amount'           => $params['amount'],
            'pointAmount'      => 0,
            'cardToken'        => $params['cardToken'],
            'currency'         => $params['currency'],
            'paymentType'      => $params['paymentType'],
            'installmentCount' => $params['installmentCount'],
            'languageCode'     => $params['languageCode'],
        ], $conv_id );

        if ( ! $session_result['success'] ) {
            $order->add_order_note( '3DS oturumu oluşturulamadı: ' . $session_result['error'] );
            wc_add_notice( 'Ödeme başlatılamadı: ' . $session_result['error'], 'error' );
            return [ 'result' => 'failure' ];
        }

        $three_d_session_id = $session_result['data']['threeDSessionId'] ?? '';

        // 2. 3DS sayfasını başlat → htmlContent al (form-data ile gönderilir)
        $init_result = $api->init_3ds(
            $three_d_session_id,
            $params['callbackUrl'],
            $params['merchantCustomerIp'],
            $conv_id,
            $params['languageCode']
        );

        if ( ! $init_result['success'] ) {
            $order->add_order_note( '3DS başlatılamadı: ' . $init_result['error'] );
            wc_add_notice( '3D Secure başlatılamadı: ' . $init_result['error'], 'error' );
            return [ 'result' => 'failure' ];
        }

        $html_content = $init_result['data']['htmlContent'] ?? '';

        // 3. Provision için gerekli parametreleri hazırla (3DS sonrası kullanılacak)
        $provision_params = array_merge( $params, [
            'integrationMode' => 'API',
            'threeDSessionId' => $three_d_session_id,
            'isOnUsPayment'   => false,
        ] );

        $token = wp_generate_password( 32, false );
        set_transient( 'milpay_3ds_' . $token, [
            'three_d_session_id' => $three_d_session_id,
            'order_id'           => $order->get_id(),
            'conv_id'            => $conv_id,
            'provision_params'   => $provision_params,
            'html_content'       => $html_content,
        ], 30 * MINUTE_IN_SECONDS );

        // Siparişe geçici bilgi ekle (callback'te kullanmak için)
        $order->update_meta_data( '_milpay_3ds_token', $token );
        $order->update_meta_data( '_milpay_3ds_session_id', $three_d_session_id );
        $order->update_meta_data( '_milpay_conv_id', $conv_id );
        $order->update_meta_data( '_milpay_modal', '1' );
        $order->save();

        // 4. Modal açmak için hash redirect — window.location = '#milpay-3ds-TOKEN'
        //    Tarayıcı sayfayı terk etmez; checkout.js hash değişikliğini yakalayıp modal açar.
        return [
            'result'   => 'success',
            'redirect' => '#milpay-3ds-' . $token,
        ];
    }

    // -------------------------------------------------------------------------
    // 3D'siz (Direct) Ödeme
    // -------------------------------------------------------------------------

    private function process_direct_payment( WC_Order $order, string $conv_id, array $params ): array {
        $result = $this->get_api()->provision( $params, $conv_id );

        if ( $result['success'] ) {
            return $this->complete_order( $order, $result['data'] );
        }

        $order->add_order_note( 'Ödeme başarısız: ' . $result['error'] );
        wc_add_notice( 'Ödeme işlemi başarısız: ' . $result['error'], 'error' );
        return [ 'result' => 'failure' ];
    }

    // -------------------------------------------------------------------------
    // 3DS Callback (Banka OTP sonrası)
    // -------------------------------------------------------------------------

    public function handle_3ds_callback(): void {
        $order_id = isset( $_GET['order_id'] ) ? (int) $_GET['order_id'] : 0;
        $order    = wc_get_order( $order_id );

        if ( ! $order ) {
            wp_die( 'Geçersiz sipariş.' );
        }

        $is_modal           = $order->get_meta( '_milpay_modal' ) === '1';
        $token              = $order->get_meta( '_milpay_3ds_token' );
        $three_d_session_id = $order->get_meta( '_milpay_3ds_session_id' );
        $conv_id            = $order->get_meta( '_milpay_conv_id' );

        if ( empty( $token ) || empty( $three_d_session_id ) ) {
            $order->add_order_note( '3DS callback: oturum verisi bulunamadı.' );
            $this->finish_callback( $order, false, $is_modal );
            return;
        }

        $transient = get_transient( 'milpay_3ds_' . $token );
        if ( ! $transient ) {
            $order->add_order_note( '3DS callback: transient süresi dolmuş.' );
            $this->finish_callback( $order, false, $is_modal );
            return;
        }

        $api = $this->get_api();

        // 3DS sonucunu sorgula
        $result_data = $api->get_3ds_result( [
            'threeDSessionId'       => $three_d_session_id,
            'languageCode'          => 'TR',
            'merchantCustomerEmail' => $order->get_billing_email(),
            'merchantCustomerIp'    => $this->get_client_ip(),
        ], $conv_id );

        if ( ! $result_data['success'] ) {
            $order->add_order_note( '3DS sonuç sorgusu başarısız: ' . $result_data['error'] );
            $this->finish_callback( $order, false, $is_modal );
            return;
        }

        $three_d_data   = $result_data['data'];
        $md_status      = (int) ( $three_d_data['mdStatus'] ?? -1 );
        $is_successful  = $md_status === 1;
        $is_half_secure = in_array( $md_status, [ 2, 3, 4 ], true );

        if ( ! $is_successful && ! $is_half_secure ) {
            $order->add_order_note( "3DS doğrulama başarısız. mdStatus={$md_status}" );
            wc_add_notice( '3D Secure doğrulama başarısız. Lütfen tekrar deneyiniz.', 'error' );
            $this->finish_callback( $order, false, $is_modal );
            return;
        }

        // Provision'ı çağır
        $provision_params = $transient['provision_params'];
        $prov_result      = $api->provision( $provision_params, $conv_id );

        delete_transient( 'milpay_3ds_' . $token );

        if ( $prov_result['success'] ) {
            $redirect_url = $this->complete_order( $order, $prov_result['data'] )['redirect'];
            $this->finish_callback( $order, true, $is_modal, $redirect_url );
            return;
        }

        $order->add_order_note( '3D Provision başarısız: ' . $prov_result['error'] );
        wc_add_notice( 'Ödeme işlemi tamamlanamadı: ' . $prov_result['error'], 'error' );
        $this->finish_callback( $order, false, $is_modal );
    }

    /**
     * Callback akışını tamamlar: modal → postMessage, klasik → wp_redirect.
     */
    private function finish_callback( WC_Order $order, bool $success, bool $is_modal, string $redirect_url = '' ): void {
        if ( ! $success ) {
            $order->update_status( 'failed', '3D Secure ödeme başarısız.' );
            $redirect_url = wc_get_checkout_url();
        }

        if ( $is_modal ) {
            $this->render_postmessage_page( $redirect_url, ! $success );
        } else {
            wp_redirect( $redirect_url );
            exit;
        }
    }

    /**
     * Modal mode: iframe içinden parent window'a postMessage gönderir, ardından sayfayı kapatır.
     */
    private function render_postmessage_page( string $url, bool $is_failure = false ): void {
        $type     = $is_failure ? 'milpay_3ds_failed' : 'milpay_3ds_complete';
        $safe_url = addslashes( $url );
        ?>
        <!DOCTYPE html>
        <html><head><meta charset="utf-8"></head>
        <body>
        <script>
        window.parent.postMessage({ type: '<?php echo $type; ?>', url: '<?php echo $safe_url; ?>' }, '*');
        </script>
        </body></html>
        <?php
        exit;
    }

    // -------------------------------------------------------------------------
    // Sipariş Tamamlama
    // -------------------------------------------------------------------------

    private function complete_order( WC_Order $order, array $data ): array {
        $order_id_1000pay = $data['orderId']       ?? '';
        $provision_no     = $data['provisionNumber'] ?? '';
        $final_amount     = $data['finalAmount']   ?? $order->get_total();
        $masked_card      = $data['maskedCardNumber'] ?? '';
        $card_brand       = $data['cardBrand']     ?? '';

        // Metadata kaydet (iade/iptal için orderId gerekli)
        $order->update_meta_data( '_milpay_order_id',       $order_id_1000pay );
        $order->update_meta_data( '_milpay_provision_no',   $provision_no );
        $order->update_meta_data( '_milpay_final_amount',   $final_amount );
        $order->update_meta_data( '_milpay_masked_card',    $masked_card );
        $order->update_meta_data( '_milpay_card_brand',     $card_brand );
        $order->save();

        $note = sprintf(
            '1000Pay ödemesi başarılı. OrderID: %s | Provizon No: %s | Kart: %s (%s) | Tutar: %s %s',
            $order_id_1000pay,
            $provision_no,
            $masked_card,
            $card_brand,
            $final_amount,
            get_woocommerce_currency()
        );
        $order->add_order_note( $note );
        $order->payment_complete( $order_id_1000pay );

        WC()->cart->empty_cart();

        return [
            'result'   => 'success',
            'redirect' => $this->get_return_url( $order ),
        ];
    }

    // -------------------------------------------------------------------------
    // İade (Refund)
    // -------------------------------------------------------------------------

    public function process_refund( $order_id, $amount = null, $reason = '' ) {
        $order          = wc_get_order( $order_id );
        $milpay_order   = $order->get_meta( '_milpay_order_id' );
        $conv_id        = (string) wp_rand( 100000000, 999999999 );

        if ( empty( $milpay_order ) ) {
            return new WP_Error( 'milpay_refund', '1000Pay sipariş ID\'si bulunamadı. İade yapılamaz.' );
        }

        $params = [
            'orderId'                     => $milpay_order,
            'originalOrderId'             => (string) $order_id,
            'amount'                      => (string) $amount,
            'languageCode'                => 'TR',
            'paymentChannel'              => $this->get_option( 'payment_channel', 'WEB' ),
            'merchantCustomerEmail'       => $order->get_billing_email(),
            'merchantCustomerIp'          => $this->get_client_ip(),
            'merchantCustomerPhoneCode'   => '90',
            'merchantCustomerPhoneNumber' => preg_replace( '/\D/', '', $order->get_billing_phone() ),
            'reason'                      => $reason ?: 'WooCommerce iade',
        ];

        $result = $this->get_api()->refund( $params, $conv_id );

        if ( $result['success'] ) {
            $remaining = $result['data']['remainingAmount'] ?? 0;
            $order->add_order_note( sprintf(
                '1000Pay iade başarılı. Tutar: %s %s | Kalan: %s | Provizon: %s',
                $amount,
                get_woocommerce_currency(),
                $remaining,
                $result['data']['provisionNumber'] ?? '-'
            ) );
            return true;
        }

        $error_msg = '1000Pay iade hatası: ' . $result['error'];
        $order->add_order_note( $error_msg );
        return new WP_Error( 'milpay_refund', $error_msg );
    }

    // -------------------------------------------------------------------------
    // İptal (Cancel/Reverse) – Admin Butonu
    // -------------------------------------------------------------------------

    public function add_admin_action_buttons( WC_Order $order ): void {
        if ( $order->get_payment_method() !== self::GATEWAY_ID ) {
            return;
        }

        $milpay_order = $order->get_meta( '_milpay_order_id' );
        if ( empty( $milpay_order ) ) {
            return;
        }

        $order_id     = $order->get_id();
        $status       = $order->get_status();
        $can_cancel   = in_array( $status, [ 'processing', 'on-hold' ], true );
        $can_refund   = in_array( $status, [ 'processing', 'completed' ], true );
        $max_refund   = number_format( (float) $order->get_total(), 2, '.', '' );
        $cancel_nonce = wp_create_nonce( 'milpay_cancel_' . $order_id );
        $refund_nonce = wp_create_nonce( 'milpay_refund_' . $order_id );
        $ajax_url     = esc_js( admin_url( 'admin-ajax.php' ) );
        ?>

        <?php if ( $can_cancel ) : ?>
        <button type="button" class="button" onclick="milpayOpenModal('cancel')">
            1000Pay İptal
        </button>
        <?php endif; ?>

        <?php if ( $can_refund ) : ?>
        <button type="button" class="button" onclick="milpayOpenModal('refund')">
            1000Pay İade
        </button>
        <?php endif; ?>

        <!-- 1000Pay Admin Modal -->
        <div id="milpay-admin-modal" style="display:none;position:fixed;inset:0;z-index:999999;background:rgba(0,0,0,.55);align-items:center;justify-content:center;">
            <div style="background:#fff;border-radius:6px;width:440px;max-width:96vw;box-shadow:0 6px 32px rgba(0,0,0,.3);">

                <div style="padding:14px 18px;border-bottom:1px solid #ddd;display:flex;justify-content:space-between;align-items:center;">
                    <strong id="milpay-modal-title" style="font-size:1em;"></strong>
                    <button type="button" onclick="milpayCloseModal()" style="background:none;border:none;font-size:1.4em;cursor:pointer;color:#666;line-height:1;padding:0 4px;">&times;</button>
                </div>

                <div style="padding:18px;">

                    <!-- İptal alanları -->
                    <div id="milpay-cancel-fields">
                        <table class="form-table" style="margin:0;">
                            <tr>
                                <th style="width:40%;padding:6px 0;font-weight:600;">TC Kimlik No<br><small style="font-weight:normal;color:#888;">(opsiyonel)</small></th>
                                <td style="padding:6px 0;">
                                    <input type="text" id="milpay-cancel-tc" maxlength="11" inputmode="numeric"
                                           style="width:100%;" placeholder="11 haneli TC Kimlik No">
                                </td>
                            </tr>
                            <tr>
                                <th style="padding:6px 0;font-weight:600;">İptal Nedeni</th>
                                <td style="padding:6px 0;">
                                    <input type="text" id="milpay-cancel-reason" style="width:100%;" value="Admin iptal">
                                </td>
                            </tr>
                        </table>
                    </div>

                    <!-- İade alanları -->
                    <div id="milpay-refund-fields" style="display:none;">
                        <table class="form-table" style="margin:0;">
                            <tr>
                                <th style="width:40%;padding:6px 0;font-weight:600;">İade Tutarı (<?php echo esc_html( get_woocommerce_currency() ); ?>)</th>
                                <td style="padding:6px 0;">
                                    <input type="number" id="milpay-refund-amount" step="0.01" min="0.01"
                                           max="<?php echo esc_attr( $max_refund ); ?>"
                                           style="width:100%;" value="<?php echo esc_attr( $max_refund ); ?>">
                                </td>
                            </tr>
                            <tr>
                                <th style="padding:6px 0;font-weight:600;">TC Kimlik No<br><small style="font-weight:normal;color:#888;">(opsiyonel)</small></th>
                                <td style="padding:6px 0;">
                                    <input type="text" id="milpay-refund-tc" maxlength="11" inputmode="numeric"
                                           style="width:100%;" placeholder="11 haneli TC Kimlik No">
                                </td>
                            </tr>
                            <tr>
                                <th style="padding:6px 0;font-weight:600;">İade Nedeni</th>
                                <td style="padding:6px 0;">
                                    <input type="text" id="milpay-refund-reason" style="width:100%;" value="Müşteri talebi">
                                </td>
                            </tr>
                        </table>
                    </div>

                    <div id="milpay-modal-error" style="display:none;margin-top:10px;padding:8px 12px;background:#fef2f2;border-left:4px solid #dc2626;color:#dc2626;font-size:.9em;"></div>
                </div>

                <div style="padding:12px 18px;border-top:1px solid #ddd;display:flex;justify-content:flex-end;gap:8px;">
                    <button type="button" class="button" onclick="milpayCloseModal()">Vazgeç</button>
                    <button type="button" id="milpay-modal-submit" class="button button-primary" onclick="milpaySubmitAction()">Onayla</button>
                </div>
            </div>
        </div>

        <script>
        (function() {
            var _mode = '';
            var _orderId   = <?php echo (int) $order_id; ?>;
            var _cancelNonce = '<?php echo esc_js( $cancel_nonce ); ?>';
            var _refundNonce = '<?php echo esc_js( $refund_nonce ); ?>';
            var _ajaxUrl = '<?php echo $ajax_url; ?>';

            window.milpayOpenModal = function(mode) {
                _mode = mode;
                var isCancel = mode === 'cancel';
                document.getElementById('milpay-modal-title').textContent = isCancel ? '1000Pay – İptal' : '1000Pay – İade';
                document.getElementById('milpay-cancel-fields').style.display = isCancel ? '' : 'none';
                document.getElementById('milpay-refund-fields').style.display = isCancel ? 'none' : '';
                document.getElementById('milpay-modal-submit').textContent = isCancel ? 'İptal Et' : 'İade Et';
                document.getElementById('milpay-modal-submit').disabled = false;
                document.getElementById('milpay-modal-error').style.display = 'none';
                document.getElementById('milpay-admin-modal').style.display = 'flex';
            };

            window.milpayCloseModal = function() {
                document.getElementById('milpay-admin-modal').style.display = 'none';
            };

            window.milpaySubmitAction = function() {
                var btn = document.getElementById('milpay-modal-submit');
                btn.disabled = true;
                var params;

                if (_mode === 'cancel') {
                    params = new URLSearchParams({
                        action:          'milpay_cancel_order',
                        order_id:        _orderId,
                        nonce:           _cancelNonce,
                        identity_number: document.getElementById('milpay-cancel-tc').value.trim(),
                        reason:          document.getElementById('milpay-cancel-reason').value.trim() || 'Admin iptal',
                    });
                } else {
                    var amount = parseFloat(document.getElementById('milpay-refund-amount').value);
                    if (!amount || amount <= 0) {
                        milpayShowErr('Geçerli bir tutar giriniz.');
                        btn.disabled = false;
                        return;
                    }
                    params = new URLSearchParams({
                        action:          'milpay_refund_order',
                        order_id:        _orderId,
                        nonce:           _refundNonce,
                        amount:          amount,
                        identity_number: document.getElementById('milpay-refund-tc').value.trim(),
                        reason:          document.getElementById('milpay-refund-reason').value.trim() || 'Müşteri talebi',
                    });
                }

                fetch(_ajaxUrl, { method: 'POST', body: params })
                    .then(function(r) { return r.json(); })
                    .then(function(res) {
                        if (res.success) {
                            location.reload();
                        } else {
                            milpayShowErr(res.data && res.data.message ? res.data.message : 'İşlem başarısız.');
                            btn.disabled = false;
                        }
                    })
                    .catch(function() { milpayShowErr('Bağlantı hatası.'); btn.disabled = false; });
            };

            function milpayShowErr(msg) {
                var el = document.getElementById('milpay-modal-error');
                el.textContent = msg;
                el.style.display = '';
            }

            // Modal dışına tıklayarak kapat
            document.getElementById('milpay-admin-modal').addEventListener('click', function(e) {
                if (e.target === this) milpayCloseModal();
            });
        })();
        </script>
        <?php
    }

    public function ajax_cancel_order(): void {
        $order_id = (int) ( $_POST['order_id'] ?? 0 );
        check_ajax_referer( 'milpay_cancel_' . $order_id, 'nonce' );

        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_send_json_error( [ 'message' => 'Yetki yok.' ] );
        }

        $order        = wc_get_order( $order_id );
        $milpay_order = $order->get_meta( '_milpay_order_id' );
        $conv_id      = (string) wp_rand( 100000000, 999999999 );
        $reason       = sanitize_text_field( $_POST['reason'] ?? 'Admin iptal' );
        $identity_no  = sanitize_text_field( $_POST['identity_number'] ?? '' );

        $params = [
            'orderId'                        => $milpay_order,
            'languageCode'                   => 'TR',
            'paymentChannel'                 => $this->get_option( 'payment_channel', 'WEB' ),
            'merchantCustomerEmail'          => $order->get_billing_email(),
            'merchantCustomerIp'             => $this->get_client_ip(),
            'merchantCustomerPhoneCode'      => '90',
            'merchantCustomerPhoneNumber'    => preg_replace( '/\D/', '', $order->get_billing_phone() ),
            'merchantCustomerIdentityNumber' => $identity_no,
            'reason'                         => $reason ?: 'Admin iptal',
        ];

        $result = $this->get_api()->cancel( $params, $conv_id );

        if ( $result['success'] ) {
            $order->update_status( 'cancelled', '1000Pay üzerinden iptal edildi. Provizon: ' . ( $result['data']['provisionNumber'] ?? '-' ) );
            wp_send_json_success();
        } else {
            wp_send_json_error( [ 'message' => '1000Pay iptal hatası: ' . $result['error'] ] );
        }
    }

    public function ajax_refund_order(): void {
        $order_id = (int) ( $_POST['order_id'] ?? 0 );
        check_ajax_referer( 'milpay_refund_' . $order_id, 'nonce' );

        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_send_json_error( [ 'message' => 'Yetki yok.' ] );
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

        $params = [
            'orderId'                        => $milpay_order,
            'originalOrderId'                => (string) $order_id,
            'amount'                         => (string) $amount,
            'languageCode'                   => 'TR',
            'paymentChannel'                 => $this->get_option( 'payment_channel', 'WEB' ),
            'merchantCustomerEmail'          => $order->get_billing_email(),
            'merchantCustomerIp'             => $this->get_client_ip(),
            'merchantCustomerPhoneCode'      => '90',
            'merchantCustomerPhoneNumber'    => preg_replace( '/\D/', '', $order->get_billing_phone() ),
            'merchantCustomerIdentityNumber' => $identity_no,
            'reason'                         => $reason ?: 'Müşteri talebi',
        ];

        $result = $this->get_api()->refund( $params, $conv_id );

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

    // -------------------------------------------------------------------------
    // Yardımcı Metodlar
    // -------------------------------------------------------------------------

    private function get_callback_url( int $order_id ): string {
        $base = rtrim( $this->get_option( 'callback_base_url', '' ), '/' );
        if ( empty( $base ) ) {
            $base = rtrim( home_url(), '/' );
        }
        return add_query_arg(
            [ 'order_id' => $order_id ],
            $base . '/wc-api/1000pay_callback/'
        );
    }

    private function redirect_to_failure( WC_Order $order ): void {
        $order->update_status( 'failed', '3D Secure ödeme başarısız.' );
        wp_redirect( wc_get_checkout_url() );
        exit;
    }

    /**
     * Classic Checkout: $_POST doğrudan kullanılır.
     * Block Checkout  : veriler $_POST['payment_data'] içinde dizi olarak gelir.
     * Her iki durumu da şeffaf şekilde ele alır.
     *
     * @return array
     */
    public function get_post_data(): array {
        // Block Checkout (Store API)
        if ( ! empty( $_POST['payment_data'] ) && is_array( $_POST['payment_data'] ) ) {
            $merged = [];
            foreach ( $_POST['payment_data'] as $item ) {
                if ( isset( $item['key'], $item['value'] ) ) {
                    $merged[ sanitize_key( $item['key'] ) ] = $item['value'];
                }
            }
            if ( ! empty( $merged ) ) {
                return $merged;
            }
        }
        // Classic Checkout
        return $_POST;
    }

    private function get_client_ip(): string {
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
}
