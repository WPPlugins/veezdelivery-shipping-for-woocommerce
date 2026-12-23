/**
 * checkout.js - VeezDelivery WooCommerce Country-Aware Tax ID / RUT Validator & Formatter
 *
 * Compatible with React 18 / Gutenberg WooCommerce Checkout Blocks and Classic Checkout.
 * - For Chile (CL): enforces Chilean RUT formatting (12.345.678-9) and Modulo-11 validation.
 * - For any other country: allows standard alphanumeric tax/identity documents (3..24 chars).
 */
(function() {
    'use strict';

    var cfg = (typeof window !== 'undefined' && window.veezCheckoutConfig) ? window.veezCheckoutConfig : {};

    function getActiveCountryCode() {
        var countryEl = document.getElementById('billing_country') ||
            document.getElementById('shipping-country') ||
            document.getElementById('billing-country') ||
            document.querySelector('select[name="billing_country"], select[id*="billing-country"], select[id*="shipping-country"]');
        if (countryEl && countryEl.value) {
            return String(countryEl.value).trim().toUpperCase();
        }
        return cfg.baseCountry ? String(cfg.baseCountry).trim().toUpperCase() : '';
    }

    function isChileActive() {
        return getActiveCountryCode() === 'CL';
    }

    function cleanRut(rut) {
        if (!rut || typeof rut !== 'string') return '';
        var raw = rut.trim().replace(/^[cC][lL]/i, '');
        return raw.replace(/[^0-9kK]/g, '').toUpperCase().slice(0, 9);
    }

    function validateRut(rut) {
        var clean = cleanRut(rut);
        if (clean.length < 7 || clean.length > 9) return false;
        var body = clean.slice(0, -1), dv = clean.slice(-1).toUpperCase();
        if (!/^\d+$/.test(body) || parseInt(body, 10) === 0) return false;
        var sum = 0, mul = 2;
        for (var i = body.length - 1; i >= 0; i--) {
            sum += parseInt(body.charAt(i), 10) * mul;
            mul = mul === 7 ? 2 : mul + 1;
        }
        var mod = 11 - (sum % 11);
        var expected_dv = mod === 11 ? '0' : (mod === 10 ? 'K' : mod.toString());
        return dv === expected_dv;
    }

    function formatRut(rut) {
        var clean = cleanRut(rut);
        if (clean.length <= 1) return clean;
        var body = clean.slice(0, -1), dv = clean.slice(-1).toUpperCase(), formatted = '';
        while (body.length > 3) { formatted = '.' + body.slice(-3) + formatted; body = body.slice(0, -3); }
        return body + formatted + '-' + dv;
    }

    function validateScopeRule(val, formatType, minLen, maxLen) {
        var raw = String(val || '').trim().toUpperCase();
        if (!raw) return false;
        var fmt = String(formatType || 'alphanumeric_hyphen').toLowerCase();
        var min = Math.max(4, Math.min(20, parseInt(minLen, 10) || 4));
        var max = Math.max(min, Math.min(24, parseInt(maxLen, 10) || 24));
        if (fmt === 'digits') {
            if (/[^0-9.\s-]/.test(raw)) return false;
            var d = raw.replace(/\D+/g, '');
            return d.length >= min && d.length <= max && /[1-9]/.test(d);
        }
        if (fmt === 'alphanumeric') {
            if (/[^A-Z0-9.\s]/.test(raw)) return false;
            var a = raw.replace(/[^A-Z0-9]/g, '');
            return a.length >= min && a.length <= max && !/^0+$/.test(a);
        }
        if (/[^A-Z0-9.\-\s/]/.test(raw)) return false;
        var ah = raw.replace(/[^A-Z0-9]/g, '');
        return ah.length >= min && ah.length <= max && !/^0+$/.test(ah);
    }

    function validateUniversalTaxId(val) {
        if (!val || typeof val !== 'string') return false;
        var activeCc = getActiveCountryCode();
        var baseCc = cfg.baseCountry ? String(cfg.baseCountry).trim().toUpperCase() : '';
        if (baseCc && activeCc === baseCc && cfg.formatType) {
            var okPersonal = validateScopeRule(val, cfg.formatType, cfg.minLength, cfg.maxLength);
            var cRule = cfg.companyRule && typeof cfg.companyRule === 'object' ? cfg.companyRule : null;
            var okCompany = cRule ? validateScopeRule(val, cRule.formatType, cRule.minLength, cRule.maxLength) : false;
            return okPersonal || okCompany;
        }
        var cleaned = val.trim().toUpperCase().replace(/[^A-Z0-9]/g, '');
        return cleaned.length >= 4 && cleaned.length <= 24 && !/^0+$/.test(cleaned);
    }

    function isRutField(el) {
        if (!el || el.tagName !== 'INPUT') return false;
        var id = (el.id || '').toLowerCase();
        var name = (el.name || '').toLowerCase();
        var autocomplete = (el.getAttribute('autocomplete') || '').toLowerCase();

        return id.indexOf('rut') !== -1 ||
               name.indexOf('rut') !== -1 ||
               autocomplete.indexOf('rut') !== -1 ||
               id === 'billing_rut';
    }

    function setNativeValue(element, value) {
        if (element.value === value) return;

        var valueSetter = Object.getOwnPropertyDescriptor(element, 'value') ? Object.getOwnPropertyDescriptor(element, 'value').set : null;
        var prototype = Object.getPrototypeOf(element);
        var prototypeValueSetter = Object.getOwnPropertyDescriptor(prototype, 'value') ? Object.getOwnPropertyDescriptor(prototype, 'value').set : null;

        if (prototypeValueSetter && valueSetter !== prototypeValueSetter) prototypeValueSetter.call(element, value);
        else if (valueSetter) valueSetter.call(element, value);
        else element.value = value;
        element.dispatchEvent(new Event('input', { bubbles: true }));
        element.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function clearFeedback(inputEl) {
        var errId = 'veez_rut_error_' + (inputEl.id || 'billing_rut');
        var existingErr = document.getElementById(errId);
        if (existingErr) existingErr.remove();
        inputEl.style.borderColor = '';
        inputEl.classList.remove('veez-rut-invalid');
        inputEl.classList.remove('veez-rut-valid');
    }

    function showFeedback(inputEl, isValid, isBlur, customMsg) {
        var errId = 'veez_rut_error_' + (inputEl.id || 'billing_rut');
        var existingErr = document.getElementById(errId);

        if (isValid) {
            if (existingErr) existingErr.remove();
            inputEl.style.borderColor = '#10b981';
            inputEl.classList.remove('veez-rut-invalid');
            inputEl.classList.add('veez-rut-valid');
        } else if (isBlur) {
            inputEl.style.borderColor = '#e2401c';
            inputEl.classList.remove('veez-rut-valid');
            inputEl.classList.add('veez-rut-invalid');

            var msgText = customMsg || (isChileActive()
                ? (cfg.msgRutInvalid || 'El RUT ingresado no es válido (ej: 12.345.678-9)')
                : (cfg.msgTaxIdInvalid || 'Ingresa una identificación tributaria válida (mínimo 3 caracteres).'));
            if (existingErr) {
                existingErr.textContent = msgText;
            } else {
                var errDiv = document.createElement('div');
                errDiv.id = errId;
                errDiv.className = 'veez-rut-error-notice';
                errDiv.style.cssText = 'color: #e2401c; font-size: 12px; margin-top: 4px; font-weight: 500; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; display: block;';
                errDiv.textContent = msgText;

                var parent = inputEl.closest('.wc-block-components-text-input') || inputEl.parentNode;
                if (parent) {
                    parent.appendChild(errDiv);
                } else {
                    inputEl.insertAdjacentElement('afterend', errDiv);
                }
            }
        }
    }

    // 1. Filtrado de teclado (solo estricto 0-9kK.- en Chile; alfanumérico en otros países)
    document.addEventListener('keydown', function(e) {
        if (!isRutField(e.target)) return;

        if (e.key === 'Backspace' || e.key === 'Tab' || e.key === 'Enter' ||
            e.key === 'Delete' || e.key === 'ArrowLeft' || e.key === 'ArrowRight' ||
            e.key === 'Home' || e.key === 'End' ||
            e.ctrlKey || e.metaKey || e.altKey) {
            return;
        }

        if (isChileActive()) {
            if (!/^[0-9kK\.\-]$/.test(e.key)) {
                e.preventDefault();
            }
        } else if (!/^[a-zA-Z0-9\.\-\s]$/.test(e.key)) {
            e.preventDefault();
        }
    }, true);

    // 2. Sanitización y autoformateo dinámico en input
    document.addEventListener('input', function(e) {
        if (!isRutField(e.target)) return;
        var el = e.target;
        var val = el.value || '';

        if (isChileActive()) {
            var cleaned = val.replace(/[^0-9kK\.\-]/g, '');
            if (val !== cleaned) {
                setNativeValue(el, cleaned);
            }

            var rawClean = cleanRut(el.value);
            if (rawClean.length >= 8 && validateRut(rawClean)) {
                var formatted = formatRut(rawClean);
                if (el.value !== formatted) {
                    setNativeValue(el, formatted);
                }
                showFeedback(el, true, false);
            } else {
                clearFeedback(el);
            }
        } else {
            var cleanedAny = val.replace(/[^a-zA-Z0-9\.\-\s]/g, '').slice(0, 24);
            if (val !== cleanedAny) {
                setNativeValue(el, cleanedAny);
            }
            if (cleanedAny.trim() === '') {
                clearFeedback(el);
            } else if (validateUniversalTaxId(cleanedAny)) {
                showFeedback(el, true, false);
            } else {
                clearFeedback(el);
            }
        }
    }, true);

    // 3. Validación al perder el foco (focusout / blur)
    document.addEventListener('focusout', function(e) {
        if (!isRutField(e.target)) return;
        var el = e.target;
        var val = (el.value || '').trim();

        if (isChileActive()) {
            if (val === '') {
                showFeedback(el, false, true, cfg.msgRutRequired || 'El RUT es un campo obligatorio.');
                return;
            }
            if (validateRut(val)) {
                setNativeValue(el, formatRut(val));
                showFeedback(el, true, true);
            } else {
                showFeedback(el, false, true, cfg.msgRutInvalid || 'El RUT ingresado no es válido (ej: 12.345.678-9)');
            }
        } else {
            if (val === '') {
                if (cfg.taxIdRequired) {
                    showFeedback(el, false, true, cfg.msgRutRequired || 'El documento de identidad del destinatario es obligatorio.');
                } else {
                    clearFeedback(el);
                }
                return;
            }
            if (validateUniversalTaxId(val)) {
                showFeedback(el, true, true);
            } else {
                showFeedback(el, false, true, cfg.msgTaxIdInvalid || 'Ingresa una identificación tributaria válida (mínimo 3 caracteres).');
            }
        }
    }, true);

    // 4. Interceptar envío en formularios (Checkout y Mi Cuenta)
    document.addEventListener('submit', function(e) {
        var form = e.target;
        if (!form || !form.querySelectorAll) return;

        var clMode = isChileActive();
        var rutInputs = form.querySelectorAll('input');
        for (var i = 0; i < rutInputs.length; i++) {
            if (isRutField(rutInputs[i])) {
                var el = rutInputs[i];
                var val = (el.value || '').trim();

                if (clMode) {
                    if (val === '') {
                        e.preventDefault();
                        e.stopPropagation();
                        el.focus();
                        showFeedback(el, false, true, cfg.msgRutRequired || 'El RUT es un campo obligatorio.');
                        return false;
                    }
                    if (!validateRut(val)) {
                        e.preventDefault();
                        e.stopPropagation();
                        el.focus();
                        showFeedback(el, false, true, cfg.msgRutInvalid || 'El RUT ingresado no es válido (ej: 12.345.678-9)');
                        return false;
                    }
                } else if (val === '' && cfg.taxIdRequired) {
                    e.preventDefault();
                    e.stopPropagation();
                    el.focus();
                    showFeedback(el, false, true, cfg.msgRutRequired || 'El documento de identidad del destinatario es obligatorio.');
                    return false;
                } else if (val !== '' && !validateUniversalTaxId(val)) {
                    e.preventDefault();
                    e.stopPropagation();
                    el.focus();
                    showFeedback(el, false, true, cfg.msgTaxIdInvalid || 'Ingresa una identificación tributaria válida (mínimo 3 caracteres).');
                    return false;
                }
            }
        }
    }, true);

})();
