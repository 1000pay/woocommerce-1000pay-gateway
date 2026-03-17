/**
 * 1000Pay – WooCommerce Block Checkout Ödeme Bileşeni
 *
 * Klasik checkout ile aynı tokenizasyon akışı:
 *  1. Müşteri kart bilgilerini doldurur
 *  2. "Siparişi Tamamla" tıklandığında onPaymentSetup devreye girer
 *  3. Taze imza alınır, kart 1000pay'e tokenize edilir
 *  4. Token PHP process_payment'a iletilir
 */

( function () {
    'use strict';

    /* ---------- WP/WC bağımlılıkları ---------- */
    var registerPaymentMethod = window.wc.wcBlocksRegistry.registerPaymentMethod;
    var getSetting            = window.wc.wcSettings.getSetting;
    var el                    = window.wp.element.createElement;
    var useState              = window.wp.element.useState;
    var useEffect             = window.wp.element.useEffect;
    var useRef                = window.wp.element.useRef;
    var useSelect             = window.wp.data.useSelect;
    var decodeEntities        = window.wp.htmlEntities.decodeEntities;

    /* ---------- PHP'den gelen veriler ---------- */
    var cfg = getSetting( '1000pay_data', {} );

    /* ============================================================
     * Kart Formu Bileşeni
     * ============================================================ */
    function MilpayCardForm( props ) {
        var eventRegistration = props.eventRegistration;
        var emitResponse      = props.emitResponse;

        /* --- Sepet toplamı (wp/data store) --- */
        var cartTotals = useSelect( function ( select ) {
            return select( 'wc/store/cart' ).getCartTotals();
        }, [] );

        var cartTotal = 0;
        if ( cartTotals && cartTotals.total_price ) {
            var minorUnit = parseInt( cartTotals.currency_minor_unit || 2, 10 );
            cartTotal = parseInt( cartTotals.total_price, 10 ) / Math.pow( 10, minorUnit );
        }

        /* --- Form state --- */
        var s_ch  = useState( '' ); var cardHolder  = s_ch[0];  var setCardHolder  = s_ch[1];
        var s_cn  = useState( '' ); var cardNumber  = s_cn[0];  var setCardNumber  = s_cn[1];
        var s_em  = useState( '' ); var expireMonth = s_em[0];  var setExpireMonth = s_em[1];
        var s_ey  = useState( '' ); var expireYear  = s_ey[0];  var setExpireYear  = s_ey[1];
        var s_cv  = useState( '' ); var cvv         = s_cv[0];  var setCvv         = s_cv[1];
        var s_ins = useState( 1  ); var installment = s_ins[0]; var setInstallment = s_ins[1];
        var s_tbl = useState( [] ); var instList    = s_tbl[0]; var setInstList    = s_tbl[1];

        /* Ref: onPaymentSetup closure state'e kapanmalı */
        var latestRef = useRef( {} );
        latestRef.current = { cardHolder, cardNumber, expireMonth, expireYear, cvv, installment };

        /* ---- Taksit: BIN girilince sorgula ---- */
        useEffect( function () {
            var raw = cardNumber.replace( /\s/g, '' );
            if ( raw.length < 6 ) { setInstList( [] ); setInstallment( 1 ); return; }
            var bin   = raw.substring( 0, 6 );
            var timer = setTimeout( function () { fetchInstallments( bin, cartTotal ); }, 450 );
            return function () { clearTimeout( timer ); };
        }, [ cardNumber, cartTotal ] );

        function fetchInstallments( bin, amount ) {
            if ( ! cfg.showInstallments ) return;
            var body = new URLSearchParams( {
                action: 'milpay_get_installments',
                nonce:  cfg.nonce_installments,
                bin:    bin,
                amount: amount,
            } );
            fetch( cfg.installmentsAjax, {
                method:  'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body:    body.toString(),
            } )
                .then( function ( r ) { return r.json(); } )
                .then( function ( data ) {
                    if ( data.success && data.data && data.data.loyaltyInstallmentPricing ) {
                        var max      = cfg.maxInstallment || 12;
                        var filtered = data.data.loyaltyInstallmentPricing.filter( function ( i ) {
                            return i.isActive && parseInt( i.installmentNumber, 10 ) <= max;
                        } );
                        setInstList( filtered );
                    } else {
                        setInstList( [] );
                    }
                } )
                .catch( function () { setInstList( [] ); } );
        }

        /* ---- onPaymentSetup: sipariş gönderilmeden önce tokenize et ---- */
        useEffect( function () {
            var unsubscribe = eventRegistration.onPaymentSetup( function () {
                var snap = latestRef.current;
                var raw  = snap.cardNumber.replace( /\s/g, '' );

                if ( ! raw || ! snap.expireMonth || ! snap.expireYear || ! snap.cvv ) {
                    return {
                        type:    emitResponse.responseTypes.ERROR,
                        message: 'Lütfen tüm kart bilgilerini eksiksiz doldurunuz.',
                    };
                }

                return tokenizeCard( raw, snap.expireMonth, snap.expireYear, snap.cvv )
                    .then( function ( token ) {
                        return {
                            type: emitResponse.responseTypes.SUCCESS,
                            meta: {
                                paymentMethodData: {
                                    milpay_card_token:        token,
                                    milpay_card_holder:       snap.cardHolder,
                                    milpay_installment_count: String( snap.installment ),
                                },
                            },
                        };
                    } )
                    .catch( function ( err ) {
                        /* tokenizeCard içindeki Promise.reject buraya düşer */
                        console.error( '[1000Pay] onPaymentSetup hatası:', err );
                        return {
                            type:    emitResponse.responseTypes.ERROR,
                            message: err.message || 'Kart bilgileri doğrulanamadı. Lütfen kontrol edip tekrar deneyiniz.',
                        };
                    } );
            } );
            return unsubscribe;
        }, [ eventRegistration.onPaymentSetup ] );

        /* ---- Tokenizasyon (taze imza alıp 1000pay'e POST et) ---- */
        function tokenizeCard( raw, month, year, cvvVal ) {

            /* Adım 1: WordPress AJAX → taze imza / endpoint parametreleri al */
            return fetch( cfg.installmentsAjax, {
                method:  'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body:    new URLSearchParams( {
                    action: 'milpay_get_tokenize_params',
                    nonce:  cfg.nonce_tokenize,
                } ).toString(),
            } )
                .then( function ( r ) { return r.json(); } )
                .then( function ( res ) {

                    /* --- AJAX başarısız --- */
                    if ( ! res.success ) {
                        console.error( '[1000Pay] Tokenize params AJAX başarısız:', res );
                        return Promise.reject( new Error(
                            'Ödeme başlatılamadı (AJAX). Lütfen sayfayı yenileyip tekrar deneyiniz.'
                        ) );
                    }

                    var p = res.data;

                    /* --- API anahtarları eksik --- */
                    if ( ! p.endpoint || ! p.publicKey || ! p.merchantNumber ) {
                        console.error( '[1000Pay] API yapılandırması eksik. WooCommerce → Ödemeler → 1000Pay ayarlarını kontrol edin.', p );
                        return Promise.reject( new Error(
                            'Ödeme altyapısı yapılandırılmamış. Lütfen site yöneticinizle iletişime geçin.'
                        ) );
                    }

                    /* Adım 2: Kart verisi doğrudan 1000pay tokenizasyon endpoint'ine gider */
                    var fd = new FormData();
                    fd.append( 'publicKey',      p.publicKey );
                    fd.append( 'nonce',          p.nonce );
                    fd.append( 'signature',      p.signature );
                    fd.append( 'conversationId', p.conversationId );
                    fd.append( 'merchantNumber', p.merchantNumber );
                    fd.append( 'cardNumber',     raw );
                    fd.append( 'expireMonth',    month );
                    fd.append( 'expireYear',     year );
                    fd.append( 'cvv',            cvvVal );

                    return fetch( p.endpoint, { method: 'POST', body: fd } )
                        .then( function ( r2 ) { return r2.json(); } )
                        .then( function ( td ) {
                            console.log( '[1000Pay] Tokenize yanıtı:', td );

                            if ( td.isSucceed && td.cardToken ) {
                                return td.cardToken;   /* başarı */
                            }

                            /* 1000pay hata mesajını kullanıcıya göster */
                            return Promise.reject( new Error(
                                td.errorMessage || 'Kart doğrulaması başarısız. Lütfen kart bilgilerinizi kontrol ediniz.'
                            ) );
                        } );
                } )
                .catch( function ( err ) {
                    /* Promise.reject ile fırlatılan hataları yukarıya taşı */
                    return Promise.reject( err );
                } );
        }

        /* ---- Kart numarası formatlama ---- */
        function onCardNumberChange( e ) {
            var val = e.target.value.replace( /\D/g, '' ).substring( 0, 16 );
            var grp = val.match( /.{1,4}/g );
            setCardNumber( grp ? grp.join( ' ' ) : val );
        }

        /* ---- Taksit tablosu ---- */
        function renderInstallments() {
            if ( ! cfg.showInstallments || ! instList.length ) return null;

            var rows = [];
            rows.push( buildRow( 1, cartTotal, cartTotal, true ) );
            var seen = {};
            instList.forEach( function ( item ) {
                var count = parseInt( item.installmentNumber, 10 );
                if ( count < 2 || seen[ count ] ) return;
                seen[ count ] = true;
                var tot     = parseFloat( item.totalAmount ) || cartTotal;
                var monthly = ( tot / count ).toFixed( 2 );
                rows.push( buildRow( count, monthly, tot, false ) );
            } );

            return el( 'div', { className: 'milpay-installments-wrapper' },
                el( 'label', null, 'Taksit Seçeneği' ),
                el( 'table', { className: 'milpay-ins-table' },
                    el( 'thead', null,
                        el( 'tr', null,
                            el( 'th', null ),
                            el( 'th', null, 'Taksit' ),
                            el( 'th', null, 'Aylık' ),
                            el( 'th', null, 'Toplam' )
                        )
                    ),
                    el( 'tbody', null, rows )
                )
            );
        }

        function buildRow( count, monthly, total, isSingle ) {
            var label   = isSingle ? 'Tek Çekim' : ( count + ' Taksit' );
            var checked = installment === count;
            return el( 'tr', {
                key:       count,
                className: 'milpay-ins-row' + ( checked ? ' selected' : '' ),
                style:     { cursor: 'pointer' },
                onClick:   function () { setInstallment( count ); },
            },
                el( 'td', null,
                    el( 'input', {
                        type:     'radio',
                        name:     'milpay_blocks_ins',
                        value:    count,
                        checked:  checked,
                        onChange: function () { setInstallment( count ); },
                    } )
                ),
                el( 'td', null, label ),
                el( 'td', null, fmt( monthly ) ),
                el( 'td', null, fmt( total ) )
            );
        }

        /* ---- Ana form ---- */
        return el( 'div', { className: 'milpay-checkout-form' },

            cfg.description
                ? el( 'p', { className: 'milpay-description' }, decodeEntities( cfg.description ) )
                : null,

            /* Kart sahibi */
            el( 'div', { className: 'milpay-field-row' },
                el( 'label', null, 'Kart Üzerindeki İsim ', el( 'span', { className: 'required' }, '*' ) ),
                el( 'input', {
                    type:         'text',
                    className:    'milpay-input',
                    value:        cardHolder,
                    placeholder:  'Ad Soyad',
                    autoComplete: 'cc-name',
                    onChange:     function ( e ) { setCardHolder( e.target.value ); },
                } )
            ),

            /* Kart numarası */
            el( 'div', { className: 'milpay-field-row' },
                el( 'label', null, 'Kart Numarası ', el( 'span', { className: 'required' }, '*' ) ),
                el( 'input', {
                    type:         'text',
                    className:    'milpay-input',
                    value:        cardNumber,
                    placeholder:  '•••• •••• •••• ••••',
                    maxLength:    19,
                    autoComplete: 'cc-number',
                    inputMode:    'numeric',
                    onChange:     onCardNumberChange,
                } )
            ),

            /* Son kullanma & CVV */
            el( 'div', { className: 'milpay-field-row milpay-field-row--half' },
                el( 'div', null,
                    el( 'label', null, 'Son Kullanma ', el( 'span', { className: 'required' }, '*' ) ),
                    el( 'div', { className: 'milpay-expiry' },
                        el( 'input', {
                            type:         'text',
                            className:    'milpay-input',
                            value:        expireMonth,
                            placeholder:  'AA',
                            maxLength:    2,
                            inputMode:    'numeric',
                            autoComplete: 'cc-exp-month',
                            onChange:     function ( e ) {
                                setExpireMonth( e.target.value.replace( /\D/g, '' ) );
                            },
                            onBlur: function ( e ) {
                                var v = e.target.value.replace( /\D/g, '' );
                                if ( v.length === 1 ) setExpireMonth( '0' + v );
                            },
                        } ),
                        el( 'span', { className: 'milpay-expiry-sep' }, '/' ),
                        el( 'input', {
                            type:         'text',
                            className:    'milpay-input',
                            value:        expireYear,
                            placeholder:  'YY',
                            maxLength:    2,
                            inputMode:    'numeric',
                            autoComplete: 'cc-exp-year',
                            onChange:     function ( e ) {
                                setExpireYear( e.target.value.replace( /\D/g, '' ) );
                            },
                        } )
                    )
                ),
                el( 'div', null,
                    el( 'label', null, 'CVV/CVC ', el( 'span', { className: 'required' }, '*' ) ),
                    el( 'input', {
                        type:         'text',
                        className:    'milpay-input',
                        value:        cvv,
                        placeholder:  '•••',
                        maxLength:    4,
                        inputMode:    'numeric',
                        autoComplete: 'cc-csc',
                        onChange:     function ( e ) {
                            setCvv( e.target.value.replace( /\D/g, '' ) );
                        },
                    } )
                )
            ),

            /* Taksit tablosu */
            renderInstallments()
        );
    }

    /* ---------- Para formatlama ---------- */
    function fmt( amount ) {
        return parseFloat( amount ).toLocaleString( 'tr-TR', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        } ) + ' ' + ( cfg.currency || 'TRY' );
    }

    /* ============================================================
     * Ödeme Yöntemi Kaydı
     * ============================================================ */
    registerPaymentMethod( {
        name: '1000pay',

        label: el( 'span', { className: 'milpay-blocks-label' },
            decodeEntities( cfg.title || '1000Pay ile Güvenli Ödeme' )
        ),

        /* Ödeme formu (checkout sayfasında görünür) */
        content: el( MilpayCardForm, null ),

        /* Blok editöründe gösterilecek placeholder */
        edit: el( 'div', { className: 'milpay-blocks-edit-placeholder' },
            el( 'strong', null, '1000Pay ile Güvenli Ödeme' ),
            el( 'p', { style: { margin: '4px 0 0', fontSize: '12px', color: '#888' } },
                'Kart formu checkout sırasında yüklenir.'
            )
        ),

        canMakePayment: function () { return true; },

        ariaLabel: decodeEntities( cfg.title || '1000Pay ile Güvenli Ödeme' ),

        supports: {
            features: cfg.supports || [ 'products' ],
        },
    } );

} )();
