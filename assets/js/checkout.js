/**
 * 1000Pay Checkout JavaScript
 *
 * Görevler:
 * 1. Kart numarası formatlamak
 * 2. BIN girilince taksit seçeneklerini çekmek ve tablo göstermek
 * 3. Form gönderiminde kart verisini 1000pay'e tokenize etmek
 * 4. cardToken'ı gizli alana yazıp orijinal kart alanlarını temizlemek
 */

(function ($) {
    'use strict';

    if (typeof milpayParams === 'undefined') return;

    var tokenizeParams   = milpayParams;
    var selectedInstallment = 1;
    var binDebounceTimer    = null;
    var lastBin             = '';

    // -----------------------------------------------------------------------
    // Kart Numarası Formatlama
    // -----------------------------------------------------------------------
    $(document).on('input', '#milpay_card_number', function () {
        var val = $(this).val().replace(/\D/g, '').substring(0, 16);
        var formatted = val.match(/.{1,4}/g);
        $(this).val(formatted ? formatted.join(' ') : val);

        var bin = val.substring(0, 6);
        if (bin.length >= 6 && bin !== lastBin) {
            lastBin = bin;
            clearTimeout(binDebounceTimer);
            binDebounceTimer = setTimeout(function () {
                fetchInstallments(bin);
            }, 400);
        }
        if (val.length < 6) {
            hideInstallments();
        }
    });

    // -----------------------------------------------------------------------
    // Taksit Seçenekleri
    // -----------------------------------------------------------------------
    function fetchInstallments(bin) {
        if (!milpayParams.showInstallments) return;

        $.ajax({
            url: milpayParams.installmentsAjax,
            type: 'POST',
            data: {
                action: 'milpay_get_installments',
                nonce:  milpayParams.nonce_installments,
                bin:    bin,
                amount: milpayParams.cartTotal,
            },
            success: function (response) {
                if (response.success) {
                    renderInstallments(response.data);
                } else {
                    hideInstallments();
                }
            },
            error: function () {
                hideInstallments();
            }
        });
    }

    function renderInstallments(data) {
        var pricing = data.loyaltyInstallmentPricing || [];
        if (!pricing.length) { hideInstallments(); return; }

        var html = '<table class="milpay-ins-table"><thead><tr>' +
            '<th></th>' +
            '<th>Taksit</th>' +
            '<th>Aylık</th>' +
            '<th>Toplam</th>' +
            '</tr></thead><tbody>';

        // Tek çekim
        html += buildInstallmentRow(1, 0, milpayParams.cartTotal, milpayParams.cartTotal, true);

        var seen = {};
        pricing.forEach(function (item) {
            var count = parseInt(item.installmentNumber, 10);
            if (count < 2 || seen[count]) return;
            if (!item.isActive) return;
            seen[count] = true;

            var total   = parseFloat(item.totalAmount) || milpayParams.cartTotal;
            var monthly = (total / count).toFixed(2);
            html += buildInstallmentRow(count, 0, monthly, total, false);
        });

        html += '</tbody></table>';

        $('#milpay-installments-table').html(html);
        $('#milpay-installments-wrapper').show();

        // İlk satırı seç
        $('.milpay-ins-table tbody tr:first').addClass('selected');
        selectedInstallment = 1;
        $('#milpay_installment_count').val(1);
    }

    function buildInstallmentRow(count, commission, monthly, total, isSingle) {
        var label = isSingle ? milpayParams.i18n.singlePayment : (count + ' Taksit');
        return '<tr class="milpay-ins-row" data-count="' + count + '">' +
            '<td><input type="radio" name="milpay_ins_radio" value="' + count + '"' + (isSingle ? ' checked' : '') + '></td>' +
            '<td>' + label + '</td>' +
            '<td>' + formatCurrency(monthly) + '</td>' +
            '<td>' + formatCurrency(total) + '</td>' +
            '</tr>';
    }

    function hideInstallments() {
        $('#milpay-installments-wrapper').hide();
        selectedInstallment = 1;
        $('#milpay_installment_count').val(1);
    }

    $(document).on('click', '.milpay-ins-row', function () {
        $('.milpay-ins-row').removeClass('selected');
        $(this).addClass('selected');
        var count = parseInt($(this).data('count'), 10);
        selectedInstallment = count;
        $('#milpay_installment_count').val(count);
        $(this).find('input[type=radio]').prop('checked', true);
    });

    // -----------------------------------------------------------------------
    // Kart Tokenizasyonu
    // -----------------------------------------------------------------------
    $(document).on('checkout_place_order', function () {
        // Seçili ödeme yöntemi bizim değilse devam et
        if ($('input[name="payment_method"]:checked').val() !== milpayParams.gatewayId) {
            return true;
        }

        // Token zaten varsa (önceki tokenizasyondan) devam et
        var existingToken = $('#milpay_card_token').val();
        if (existingToken) return true;

        var cardNumber  = $('#milpay_card_number').val().replace(/\s/g, '');
        var expireMonth = $('#milpay_expire_month').val().trim();
        var expireYear  = $('#milpay_expire_year').val().trim();
        var cvv         = $('#milpay_cvv').val().trim();

        if (!cardNumber || !expireMonth || !expireYear || !cvv) {
            return true; // PHP tarafı validate_fields yakalayacak
        }

        // Asenkron tokenizasyon için checkout'u durdur, token alındıktan sonra tekrar gönder
        tokenizeCard(cardNumber, expireMonth, expireYear, cvv, function (token) {
            if (token) {
                $('#milpay_card_token').val(token);
                // Kart verilerini temizle
                $('#milpay_card_number, #milpay_expire_month, #milpay_expire_year, #milpay_cvv').val('');
                // Formu yeniden gönder
                $('form.checkout').trigger('submit');
            } else {
                displayError(milpayParams.i18n.tokenizeError);
            }
        });

        return false; // İlk gönderimi durdur
    });

    function tokenizeCard(cardNumber, expireMonth, expireYear, cvv, callback) {
        // Yeni tokenizasyon parametrelerini al (imza tazeliği için)
        $.ajax({
            url: milpayParams.installmentsAjax,
            type: 'POST',
            data: {
                action: 'milpay_get_tokenize_params',
                nonce:  milpayParams.nonce_tokenize,
            },
            success: function (response) {
                if (!response.success) { callback(null); return; }

                var params = response.data;
                var formData = new FormData();
                formData.append('publicKey',      params.publicKey);
                formData.append('nonce',          params.nonce);
                formData.append('signature',      params.signature);
                formData.append('conversationId', params.conversationId);
                formData.append('merchantNumber', params.merchantNumber);
                formData.append('cardNumber',     cardNumber);
                formData.append('expireMonth',    expireMonth);
                formData.append('expireYear',     expireYear);
                formData.append('cvv',            cvv);

                fetch(params.endpoint, { method: 'POST', body: formData })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        if (data.isSucceed && data.cardToken) {
                            callback(data.cardToken);
                        } else {
                            console.error('1000Pay tokenize error:', data.errorMessage);
                            callback(null);
                        }
                    })
                    .catch(function (err) {
                        console.error('1000Pay tokenize fetch error:', err);
                        callback(null);
                    });
            },
            error: function () { callback(null); }
        });
    }

    // -----------------------------------------------------------------------
    // 3D Secure Modal
    // -----------------------------------------------------------------------

    function ensureModalExists() {
        if ($('#milpay-3ds-modal').length) return;
        $('body').append(
            '<div id="milpay-3ds-modal">' +
            '  <div class="milpay-modal-box">' +
            '    <div class="milpay-modal-header">' +
            '      <span>3D Güvenli Ödeme</span>' +
            '      <button class="milpay-modal-close" title="Kapat">&times;</button>' +
            '    </div>' +
            '    <div id="milpay-3ds-loading" class="milpay-modal-loading">Yükleniyor...</div>' +
            '    <iframe id="milpay-3ds-iframe" style="display:none"></iframe>' +
            '  </div>' +
            '</div>'
        );
    }

    function openModal(token) {
        ensureModalExists();
        $('#milpay-3ds-modal').addClass('milpay-modal-open');
        $('#milpay-3ds-loading').show();
        $('#milpay-3ds-iframe').hide().removeAttr('srcdoc');

        $.ajax({
            url:  milpayParams.installmentsAjax,
            type: 'POST',
            data: {
                action: 'milpay_get_3ds_content',
                nonce:  milpayParams.nonce_3ds,
                token:  token,
            },
            success: function (response) {
                if (!response.success || !response.data.html) {
                    closeModal();
                    displayError(milpayParams.i18n.tokenizeError);
                    return;
                }
                var $iframe = $('#milpay-3ds-iframe');
                $iframe.attr('srcdoc', response.data.html).show();
                $('#milpay-3ds-loading').hide();
            },
            error: function () {
                closeModal();
                displayError(milpayParams.i18n.tokenizeError);
            },
        });
    }

    function closeModal() {
        $('#milpay-3ds-modal').removeClass('milpay-modal-open');
        $('#milpay-3ds-iframe').removeAttr('srcdoc').hide();
    }

    // Kapat butonu
    $(document).on('click', '.milpay-modal-close', closeModal);

    // Modal dışına tıklayarak kapat
    $(document).on('click', '#milpay-3ds-modal', function (e) {
        if ($(e.target).is('#milpay-3ds-modal')) closeModal();
    });

    // WooCommerce process_payment'tan dönen hash redirect'i yakala
    // (window.location = '#milpay-3ds-TOKEN' hash değişimi tetikler)
    $(window).on('hashchange', function () {
        var hash  = window.location.hash;
        var match = hash.match(/^#milpay-3ds-([a-zA-Z0-9]+)$/);
        if (!match) return;
        // Hash'i URL'den temizle (sayfa yenileme olmadan)
        history.replaceState(null, '', window.location.pathname + window.location.search);
        openModal(match[1]);
    });

    // 3DS callback'ten gelen postMessage'ı yakala
    window.addEventListener('message', function (e) {
        if (!e.data) return;
        if (e.data.type === 'milpay_3ds_complete' || e.data.type === 'milpay_3ds_failed') {
            closeModal();
            window.location.href = e.data.url;
        }
    });

    // -----------------------------------------------------------------------
    // Yardımcı
    // -----------------------------------------------------------------------
    function formatCurrency(amount) {
        return parseFloat(amount).toLocaleString('tr-TR', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        }) + ' ' + milpayParams.currency;
    }

    function displayError(msg) {
        var $form = $('form.checkout');
        $form.find('.milpay-error').remove();
        $form.prepend('<div class="woocommerce-error milpay-error">' + msg + '</div>');
        $('html, body').animate({ scrollTop: $form.offset().top - 100 }, 400);
    }

    // -----------------------------------------------------------------------
    // Expire ay formatı: tek hane ise başına 0 ekle
    // -----------------------------------------------------------------------
    $(document).on('blur', '#milpay_expire_month', function () {
        var val = $(this).val().replace(/\D/g, '');
        if (val.length === 1) $(this).val('0' + val);
    });

    $(document).on('input', '#milpay_expire_month, #milpay_expire_year, #milpay_cvv', function () {
        $(this).val($(this).val().replace(/\D/g, ''));
    });

})(jQuery);
