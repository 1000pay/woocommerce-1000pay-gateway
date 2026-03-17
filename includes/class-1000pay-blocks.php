<?php
/**
 * 1000Pay – WooCommerce Blocks (Gutenberg Checkout) Entegrasyonu
 *
 * AbstractPaymentMethodType:
 *   – is_active()                    → gateway etkin mi?
 *   – get_payment_method_script_handles() → JS dosyalarını kaydet/döndür
 *   – get_payment_method_data()      → JS'e aktarılacak veriler (getSetting)
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

class Milpay_Blocks_Integration extends AbstractPaymentMethodType {

    /** WC gateway ID ile birebir aynı olmalı */
    protected $name = '1000pay';

    // -------------------------------------------------------------------------

    public function initialize(): void {
        $this->settings = get_option( 'woocommerce_1000pay_settings', [] );
    }

    // -------------------------------------------------------------------------

    public function is_active(): bool {
        /*
         * settings DB'den ham okunur; form_fields default değerleri burada uygulanmaz.
         * İlk kurulumda settings [] boş gelir → 'enabled' key'i yoktur → false dönerdi.
         * Bu durumda gateway form_fields default'una ('yes') düşüyoruz.
         */
        return ( $this->settings['enabled'] ?? 'yes' ) === 'yes';
    }

    // -------------------------------------------------------------------------

    public function get_payment_method_script_handles(): array {
        wp_register_script(
            'milpay-blocks-checkout',
            MILPAY_PLUGIN_URL . 'assets/js/blocks-checkout.js',
            [
                'wc-blocks-registry', // registerPaymentMethod
                'wc-settings',        // getSetting
                'wp-element',         // createElement, useState, useEffect, useRef
                'wp-data',            // useSelect (sepet toplamı)
                'wp-html-entities',   // decodeEntities
            ],
            MILPAY_VERSION,
            true
        );

        // Klasik checkout ile aynı CSS
        if ( ! wp_style_is( 'milpay-checkout', 'registered' ) ) {
            wp_register_style(
                'milpay-checkout',
                MILPAY_PLUGIN_URL . 'assets/css/checkout.css',
                [],
                MILPAY_VERSION
            );
        }
        wp_enqueue_style( 'milpay-checkout' );

        return [ 'milpay-blocks-checkout' ];
    }

    // -------------------------------------------------------------------------

    public function get_payment_method_data(): array {
        // Tokenizasyon parametrelerini API sınıfı üzerinden oluştur.
        // Reflection yerine API'yi doğrudan ayarlardan örnek alıyoruz.
        $token_params = [];
        if ( class_exists( 'Milpay_API' ) ) {
            try {
                $api = new Milpay_API(
                    $this->settings['public_key']      ?? '',
                    $this->settings['private_key']     ?? '',
                    $this->settings['merchant_number'] ?? '',
                    $this->settings['base_url']        ?? 'https://testpf-api.1000pay.com'
                );
                $token_params = $api->get_tokenize_params( (string) wp_rand( 100000000, 999999999 ) );
            } catch ( \Throwable $e ) {
                // API anahtarları henüz girilmemişse boş bırak
            }
        }

        return [
            /* Görünen başlık / açıklama */
            'title'              => $this->settings['title']       ?? '1000Pay ile Güvenli Ödeme',
            'description'        => $this->settings['description'] ?? '',

            /* Taksit ayarları */
            'showInstallments'   => ( $this->settings['show_installments'] ?? 'yes' ) === 'yes',
            'maxInstallment'     => (int) ( $this->settings['max_installment'] ?? 12 ),

            /* AJAX uç noktaları */
            'installmentsAjax'   => admin_url( 'admin-ajax.php' ),
            'nonce_installments' => wp_create_nonce( 'milpay_installments' ),
            'nonce_tokenize'     => wp_create_nonce( 'milpay_tokenize_params' ),

            /* 1000Pay tokenizasyon */
            'tokenizeEndpoint'   => $token_params['endpoint']       ?? '',
            'publicKey'          => $token_params['publicKey']      ?? '',
            'merchantNumber'     => $token_params['merchantNumber'] ?? '',
            'tokenNonce'         => $token_params['nonce']          ?? '',
            'signature'          => $token_params['signature']      ?? '',
            'conversationId'     => $token_params['conversationId'] ?? '',

            /* Diğer */
            'currency'           => get_woocommerce_currency(),
            'supports'           => $this->get_supported_features(),
        ];
    }
}
