<?php
/**
 * 1000Pay API İstemcisi
 *
 * Tüm HTTP isteklerini, imza üretimini ve endpoint çağrılarını yönetir.
 */

defined( 'ABSPATH' ) || exit;

class Milpay_API {

    /** @var string */
    private $public_key;

    /** @var string */
    private $private_key;

    /** @var string */
    private $merchant_number;

    /** @var string API base URL */
    private $base_url;

    /**
     * @param string $public_key
     * @param string $private_key
     * @param string $merchant_number
     * @param string $base_url  Varsayılan: test ortamı
     */
    public function __construct( $public_key, $private_key, $merchant_number, $base_url = 'https://testpf-api.1000pay.com' ) {
        $this->public_key      = $public_key;
        $this->private_key     = $private_key;
        $this->merchant_number = $merchant_number;
        $this->base_url        = rtrim( $base_url, '/' );
    }

    // -------------------------------------------------------------------------
    // İmza & Header Üretimi
    // -------------------------------------------------------------------------

    /**
     * Milisaniye bazlı nonce üretir.
     */
    private function generate_nonce(): string {
        return (string) (int) ( microtime( true ) * 1000 );
    }

    /**
     * İki aşamalı HMAC-SHA256 imzası üretir.
     *
     * Stage 1: securityData = base64( HMAC-SHA256( publicKey + nonce, rawKey ) )
     * Stage 2: signature    = base64( HMAC-SHA256( privateKey + conversationId + nonce + securityData, rawKey ) )
     *
     * rawKey = base64_decode( privateKey )
     *
     * @param  string $conversation_id  Sipariş numarası veya benzersiz ID
     * @param  string $nonce
     * @return array{ nonce: string, signature: string }
     */
    public function generate_signature( string $conversation_id, string $nonce ): array {
        $raw_key       = base64_decode( $this->private_key );
        $security_data = base64_encode( hash_hmac( 'sha256', $this->public_key . $nonce, $raw_key, true ) );
        $signature     = base64_encode( hash_hmac( 'sha256', $this->private_key . $conversation_id . $nonce . $security_data, $raw_key, true ) );

        return [
            'nonce'     => $nonce,
            'signature' => $signature,
        ];
    }

    /**
     * Tüm isteklerde kullanılan ortak header'ları döner.
     *
     * @param  string $conversation_id
     * @param  string $nonce            Aynı nonce hem header'da hem imzada kullanılmalı
     * @param  string $signature
     * @return array
     */
    private function build_headers( string $conversation_id, string $nonce, string $signature ): array {
        return [
            'PublicKey'           => $this->public_key,
            'Nonce'               => $nonce,
            'Signature'           => $signature,
            'ConversationId'      => $conversation_id,
            'MerchantNumber'      => $this->merchant_number,
            'ClientIpAddress'     => $this->get_server_ip(),
            'RequestId'           => wp_generate_uuid4(),
            'TransactionDateTime' => date( 'YmdHis' ),
        ];
    }

    // -------------------------------------------------------------------------
    // HTTP İstemcisi
    // -------------------------------------------------------------------------

    /**
     * Genel HTTP isteği.
     *
     * @param  string $method          GET | POST
     * @param  string $endpoint        /v1/Payments/provision gibi
     * @param  array  $body            JSON body veya query params
     * @param  string $conversation_id
     * @return array{ success: bool, data: mixed, error: string }
     */
    public function request( string $method, string $endpoint, array $body, string $conversation_id ): array {
        $nonce     = $this->generate_nonce();
        $sig_data  = $this->generate_signature( $conversation_id, $nonce );
        $headers   = $this->build_headers( $conversation_id, $nonce, $sig_data['signature'] );

        $url     = $this->base_url . $endpoint;
        $args    = [
            'method'  => strtoupper( $method ),
            'headers' => array_merge( $headers, [ 'Content-Type' => 'application/json' ] ),
            'timeout' => 60,
        ];

        if ( $method === 'GET' && ! empty( $body ) ) {
            $url = add_query_arg( $body, $url );
        } elseif ( $method === 'POST' ) {
            $args['body'] = wp_json_encode( $body );
        }

        $this->log( "→ {$method} {$endpoint}" . ( ! empty( $body ) ? ' ' . wp_json_encode( $body ) : '' ) );

        $response = wp_remote_request( $url, $args );

        if ( is_wp_error( $response ) ) {
            $this->log( '← WP Error: ' . $response->get_error_message() );
            return [ 'success' => false, 'data' => null, 'error' => $response->get_error_message() ];
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        $this->log( "← HTTP {$code}: " . wp_json_encode( $body ) );

        $success = ( $code >= 200 && $code < 300 ) && isset( $body['isSucceed'] ) && $body['isSucceed'] === true;

        return [
            'success' => $success,
            'data'    => $body,
            'error'   => $success ? '' : ( $body['errorMessage'] ?? "HTTP {$code}" ),
        ];
    }

    // -------------------------------------------------------------------------
    // Tokenizasyon – Frontend parametrelerini döner (kart verisi tarayıcıdan gider)
    // -------------------------------------------------------------------------

    /**
     * Frontend JS'e gönderilecek tokenizasyon parametrelerini döner.
     * Kart numarası asla sunucuya uğramamalı; JS doğrudan /v1/Tokens'a POST eder.
     *
     * @param  string $conversation_id
     * @return array  JS'e localize edilecek parametreler
     */
    public function get_tokenize_params( string $conversation_id ): array {
        $nonce    = $this->generate_nonce();
        $sig_data = $this->generate_signature( $conversation_id, $nonce );

        return [
            'endpoint'       => $this->base_url . '/v1/Tokens',
            'publicKey'      => $this->public_key,
            'merchantNumber' => $this->merchant_number,
            'nonce'          => $nonce,
            'signature'      => $sig_data['signature'],
            'conversationId' => $conversation_id,
        ];
    }

    // -------------------------------------------------------------------------
    // Taksit Sorgulama
    // -------------------------------------------------------------------------

    /**
     * BIN numarasına ve tutara göre taksit seçeneklerini getirir.
     *
     * @param  string $bin_number  Kartın ilk 6-8 hanesi
     * @param  float  $amount      İşlem tutarı
     * @param  string $conversation_id
     * @return array
     */
    public function get_installments( string $bin_number, float $amount, string $conversation_id ): array {
        $params = [];
        if ( ! empty( $bin_number ) ) {
            $params['binNumber'] = $bin_number;
        }
        if ( $amount > 0 ) {
            $params['amount'] = $amount;
        }

        return $this->request( 'GET', '/v1/Installment', $params, $conversation_id );
    }

    // -------------------------------------------------------------------------
    // 3D Secure Akışı
    // -------------------------------------------------------------------------

    /**
     * Adım 1: 3DS oturumu oluştur → threeDSessionId döner.
     */
    public function get_3ds_session( array $params, string $conversation_id ): array {
        return $this->request( 'POST', '/v1/ThreeDS/getthreedsession', $params, $conversation_id );
    }

    /**
     * Adım 2: 3DS sayfasını başlat → htmlContent döner.
     *
     * /v1/ThreeDS/init3ds endpoint'i multipart form-data bekler.
     * Auth alanları (PublicKey, Nonce, Signature, ConversationId, MerchantNumber)
     * body'de form field olarak gönderilir — header'da değil.
     */
    public function init_3ds( string $three_d_session_id, string $callback_url, string $client_ip, string $conversation_id, string $language_code = 'TR' ): array {
        $nonce    = $this->generate_nonce();
        $sig_data = $this->generate_signature( $conversation_id, $nonce );

        // Form alanları: API dokümantasyonundaki pascal-case isimlere uygun
        $form = [
            'ThreeDSessionId' => $three_d_session_id,
            'CallbackUrl'     => $callback_url,
            'LanguageCode'    => $language_code,
            'ClientIpAddress' => $client_ip,
            'PublicKey'       => $this->public_key,
            'Nonce'           => $nonce,
            'Signature'       => $sig_data['signature'],
            'ConversationId'  => $conversation_id,
            'MerchantNumber'  => $this->merchant_number,
        ];

        $url  = $this->base_url . '/v1/ThreeDS/init3ds';
        $args = [
            'method'  => 'POST',
            'body'    => $form,   // WP → application/x-www-form-urlencoded
            'timeout' => 60,
        ];

        $this->log( "→ POST /v1/ThreeDS/init3ds threeDSessionId={$three_d_session_id}" );

        $response = wp_remote_request( $url, $args );

        if ( is_wp_error( $response ) ) {
            return [ 'success' => false, 'data' => null, 'error' => $response->get_error_message() ];
        }

        $code   = wp_remote_retrieve_response_code( $response );
        $parsed = json_decode( wp_remote_retrieve_body( $response ), true );

        $success = ( $code >= 200 && $code < 300 ) && isset( $parsed['isSucceed'] ) && $parsed['isSucceed'] === true;

        $this->log( "← HTTP {$code} init3ds isSucceed=" . ( $success ? 'true' : 'false' ) );

        return [
            'success' => $success,
            'data'    => $parsed,
            'error'   => $success ? '' : ( $parsed['errorMessage'] ?? "HTTP {$code}" ),
        ];
    }

    /**
     * Adım 3: 3DS doğrulama sonucunu sorgula.
     */
    public function get_3ds_result( array $params, string $conversation_id ): array {
        return $this->request( 'POST', '/v1/ThreeDS/getthreedsessionresult', $params, $conversation_id );
    }

    // -------------------------------------------------------------------------
    // Ödeme Provision
    // -------------------------------------------------------------------------

    /**
     * Ödeme provision (3D veya 3D'siz).
     */
    public function provision( array $params, string $conversation_id ): array {
        return $this->request( 'POST', '/v1/Payments/provision', $params, $conversation_id );
    }

    // -------------------------------------------------------------------------
    // İade & İptal
    // -------------------------------------------------------------------------

    /**
     * İade – /v1/Payments/return
     */
    public function refund( array $params, string $conversation_id ): array {
        return $this->request( 'POST', '/v1/Payments/return', $params, $conversation_id );
    }

    /**
     * İptal (reverse) – /v1/Payments/reverse  (aynı gün, gün sonu öncesi)
     */
    public function cancel( array $params, string $conversation_id ): array {
        return $this->request( 'POST', '/v1/Payments/reverse', $params, $conversation_id );
    }

    // -------------------------------------------------------------------------
    // İşlem Sorgulama
    // -------------------------------------------------------------------------

    /**
     * Ödeme durum sorgulama – timeout recovery için.
     */
    public function inquire( array $params, string $conversation_id ): array {
        return $this->request( 'POST', '/v1/Payments/inquire', $params, $conversation_id );
    }

    // -------------------------------------------------------------------------
    // BIN Sorgulama
    // -------------------------------------------------------------------------

    /**
     * Kart BIN bilgisi (banka adı, kart tipi, marka).
     */
    public function bin_info( string $bin_number, string $conversation_id ): array {
        return $this->request( 'POST', '/v1/Payments/bin-information', [ 'binNumber' => $bin_number ], $conversation_id );
    }

    // -------------------------------------------------------------------------
    // Yardımcı Metodlar
    // -------------------------------------------------------------------------

    private function get_server_ip(): string {
        return $_SERVER['SERVER_ADDR'] ?? '127.0.0.1';
    }

    private function log( string $message ): void {
        if ( defined( 'WC_LOG_DIR' ) ) {
            $logger  = wc_get_logger();
            $context = [ 'source' => '1000pay' ];
            $logger->debug( $message, $context );
        }
    }
}
