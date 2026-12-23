/**
 * checkout.js - VeezDelivery WooCommerce Dynamic Country-Rules Validator & Formatter
 *
 * Compatible with React 18 / Gutenberg WooCommerce Checkout Blocks and Classic Checkout.
 * Driven 100% by `country_rules` (`checksumAlgorithm`, `formatType`, `minLength`, `maxLength`)
 * synchronized from VeezDelivery — zero hardcoded country codes.
 */
(function() {
    'use strict';

    var cfg = (typeof window !== 'undefined' && window.veezCheckoutConfig) ? window.veezCheckoutConfig : {};
    var ALPHA_MOD23_TABLE = 'TRWAGMYFPDXBNJZSQVHLCKE';
    var ENTITY_MOD10_LETTERS = 'JABCDEFGHI';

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

    function isOrgCountryActive() {
        var activeCc = getActiveCountryCode();
        var baseCc = cfg.baseCountry ? String(cfg.baseCountry).trim().toUpperCase() : '';
        return !baseCc || !activeCc || activeCc === baseCc;
    }

    function digitsOnly(v) { return String(v || '').replace(/\D+/g, ''); }
    function alnumUpper(v) { return String(v || '').trim().toUpperCase().replace(/[^A-Z0-9]/g, ''); }
    function weightedSum(d, w) {
        var s = 0;
        for (var i = 0; i < w.length; i++) s += parseInt(d.charAt(i), 10) * w[i];
        return s;
    }

    function isValidYymmdd(str) {
        if (!/^\d{6}$/.test(str)) return false;
        var mm = parseInt(str.slice(2, 4), 10), dd = parseInt(str.slice(4, 6), 10);
        return mm >= 1 && mm <= 12 && dd >= 1 && dd <= [31, 29, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][mm - 1];
    }

    function matchesPrefixes(clean, rule) {
        if (Array.isArray(rule.allowedPrefixes) && rule.allowedPrefixes.length > 0) {
            var ok = false;
            for (var i = 0; i < rule.allowedPrefixes.length; i++) {
                if (clean.indexOf(String(rule.allowedPrefixes[i]).toUpperCase()) === 0) { ok = true; break; }
            }
            if (!ok) return false;
        }
        if (Array.isArray(rule.disallowedPrefixes) && rule.disallowedPrefixes.length > 0) {
            for (var j = 0; j < rule.disallowedPrefixes.length; j++) {
                if (clean.indexOf(String(rule.disallowedPrefixes[j]).toUpperCase()) === 0) return false;
            }
        }
        return true;
    }

    function validateMod11DvK(raw) {
        if (/[^0-9kK.\-\s]/.test(raw)) return false;
        var clean = String(raw || '').trim().replace(/[^0-9kK]/g, '').toUpperCase();
        if (clean.length < 2 || clean.length > 9) return false;
        var body = clean.slice(0, -1), dv = clean.slice(-1);
        if (!/^\d+$/.test(body) || parseInt(body, 10) === 0) return false;
        var sum = 0, mul = 2;
        for (var i = body.length - 1; i >= 0; i--) { sum += parseInt(body.charAt(i), 10) * mul; mul = mul === 7 ? 2 : mul + 1; }
        var mod = 11 - (sum % 11);
        return dv === (mod === 11 ? '0' : (mod === 10 ? 'K' : String(mod)));
    }

    function formatMod11DvK(raw) {
        var clean = String(raw || '').trim().replace(/[^0-9kK]/g, '').toUpperCase().slice(0, 9);
        if (clean.length <= 1) return clean;
        var body = clean.slice(0, -1), dv = clean.slice(-1), formatted = '';
        while (body.length > 3) { formatted = '.' + body.slice(-3) + formatted; body = body.slice(0, -3); }
        return body + formatted + '-' + dv;
    }

    function validateScopeRule(val, rule) {
        if (!rule || typeof rule !== 'object') return false;
        var raw = String(val || '').trim().toUpperCase();
        if (!raw) return false;
        var algo = String(rule.checksumAlgorithm || 'none').toLowerCase();
        var fmt = String(rule.formatType || 'alphanumeric_hyphen').toLowerCase();
        var min = Math.max(4, Math.min(20, parseInt(rule.minLength, 10) || 4));
        var max = Math.max(min, Math.min(24, parseInt(rule.maxLength, 10) || 24));
        var d = digitsOnly(raw), a = alnumUpper(raw);

        if (algo === 'mod11_dv_k') return validateMod11DvK(raw);
        if (algo === 'mod11_weights_5432765432') {
            if (/[^0-9.\-\s]/.test(raw)) return false;
            var shortMax = parseInt(rule.allowShortDigitsUpTo, 10) || 0;
            if (shortMax > 0 && d.length >= min && d.length <= shortMax) return parseInt(d, 10) > 0;
            if (d.length !== 11 || !matchesPrefixes(d, rule)) return false;
            var sum = weightedSum(d, [5, 4, 3, 2, 7, 6, 5, 4, 3, 2]);
            var rem1 = rule.rem1Digit !== undefined ? parseInt(rule.rem1Digit, 10) : (fmt === 'alphanumeric_hyphen' ? 9 : 0);
            if (rem1 === 0) { var diff = 11 - (sum % 11); return (diff === 10 ? 0 : (diff === 11 ? 1 : diff)) === parseInt(d.charAt(10), 10); }
            var rem = sum % 11;
            return (rem === 0 ? 0 : (rem === 1 ? rem1 : 11 - rem)) === parseInt(d.charAt(10), 10);
        }
        if (algo === 'mod11_weights_41_3') {
            if (/[^0-9.\-\s]/.test(raw) || d.length !== 10 || !matchesPrefixes(d, rule)) return false;
            var r41 = weightedSum(d, [41, 37, 29, 23, 19, 17, 13, 7, 3]) % 11;
            return (r41 <= 1 ? r41 : 11 - r41) === parseInt(d.charAt(9), 10);
        }
        if (algo === 'mod11_double_11') {
            if (/[^0-9.\-\s]/.test(raw) || d.length !== 11 || /^(\d)\1{10}$/.test(d)) return false;
            var r1 = (weightedSum(d, [10, 9, 8, 7, 6, 5, 4, 3, 2]) * 10) % 11;
            var r2 = (weightedSum(d, [11, 10, 9, 8, 7, 6, 5, 4, 3, 2]) * 10) % 11;
            return (r1 === 10 ? 0 : r1) === parseInt(d.charAt(9), 10) && (r2 === 10 ? 0 : r2) === parseInt(d.charAt(10), 10);
        }
        if (algo === 'mod11_double_14') {
            if (/[^0-9.\-\s/]/.test(raw) || d.length !== 14 || /^(\d)\1{13}$/.test(d)) return false;
            var s1 = weightedSum(d, [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]);
            var s2 = weightedSum(d, [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]);
            return (s1 % 11 < 2 ? 0 : 11 - (s1 % 11)) === parseInt(d.charAt(12), 10) && (s2 % 11 < 2 ? 0 : 11 - (s2 % 11)) === parseInt(d.charAt(13), 10);
        }
        if (algo === 'mod10_weights_2987634') {
            if (/[^0-9.\-\s]/.test(raw) || d.length < 7 || d.length > 8 || parseInt(d, 10) === 0) return false;
            var p = d.padStart(8, '0');
            return ((10 - (weightedSum(p, [2, 9, 8, 7, 6, 3, 4]) % 10)) % 10) === parseInt(p.charAt(7), 10);
        }
        if (algo === 'mod11_weights_43298765432') {
            var dept = parseInt(d.slice(0, 2), 10);
            if (/[^0-9.\-\s]/.test(raw) || d.length !== 12 || dept < 1 || dept > 21 || d.slice(2, 8) === '000000' || d.slice(8, 10) !== '00') return false;
            var ru = weightedSum(d, [4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]) % 11;
            return ru !== 1 && (ru === 0 ? 0 : 11 - ru) === parseInt(d.charAt(11), 10);
        }
        if (algo === 'mod23_alpha') {
            if (!/^([0-9]{8}|[XYZ][0-9]{7})[A-Z]$/.test(a)) return false;
            var m = a.replace(/^X/, '0').replace(/^Y/, '1').replace(/^Z/, '2');
            return ALPHA_MOD23_TABLE.charAt(parseInt(m.slice(0, 8), 10) % 23) === m.charAt(8);
        }
        if (algo === 'mod10_entity_alnum') {
            if (!/^[ABCDEFGHJNPQRSUVW]\d{7}[0-9A-J]$/.test(a)) return false;
            var es = 0;
            for (var k = 0; k < 7; k++) { var n = parseInt(a.charAt(k + 1), 10); es += k % 2 === 1 ? n : Math.floor((n * 2) / 10) + ((n * 2) % 10); }
            var cd = (10 - (es % 10)) % 10, cl = ENTITY_MOD10_LETTERS.charAt(cd);
            if ('KPQRSNW'.indexOf(a.charAt(0)) !== -1) return a.charAt(8) === cl;
            if ('ABEH'.indexOf(a.charAt(0)) !== -1) return a.charAt(8) === String(cd);
            return a.charAt(8) === String(cd) || a.charAt(8) === cl;
        }
        if (algo === 'alnum_date_yymmdd') {
            var mx = raw.replace(/[^A-Z0-9Ñ&]/g, '');
            if (min === 12 && max === 12) return /^[A-Z&Ñ]{3}\d{6}[A-Z0-9]{3}$/.test(mx) && isValidYymmdd(mx.slice(3, 9));
            if (/^[A-Z&Ñ]{4}\d{6}[A-Z0-9]{3}$/.test(mx)) return isValidYymmdd(mx.slice(4, 10));
            return max >= 18 && /^[A-Z]{4}\d{6}[HMX][A-Z]{5}[A-Z0-9]\d$/.test(mx) && isValidYymmdd(mx.slice(4, 10));
        }

        if (fmt === 'digits') return !/[^0-9.\s-]/.test(raw) && d.length >= min && d.length <= max && /[1-9]/.test(d) && matchesPrefixes(d, rule);
        if (fmt === 'alphanumeric') return !/[^A-Z0-9.\s]/.test(raw) && a.length >= min && a.length <= max && !/^0+$/.test(a) && matchesPrefixes(a, rule);
        return !/[^A-Z0-9.\-\s/]/.test(raw) && a.length >= min && a.length <= max && !/^0+$/.test(a) && matchesPrefixes(a, rule);
    }

    function getEffectivePersonalRule() {
        if (cfg.personalRule && typeof cfg.personalRule === 'object') return cfg.personalRule;
        return {
            formatType: cfg.formatType || 'alphanumeric_hyphen',
            checksumAlgorithm: cfg.checksumAlgorithm || 'none',
            minLength: cfg.minLength || 4,
            maxLength: cfg.maxLength || 24
        };
    }

    function validateTaxId(val) {
        if (!val || typeof val !== 'string') return false;
        if (isOrgCountryActive() && (cfg.personalRule || cfg.formatType)) {
            var pOk = validateScopeRule(val, getEffectivePersonalRule());
            var cOk = cfg.companyRule ? validateScopeRule(val, cfg.companyRule) : false;
            return pOk || cOk;
        }
        var cleaned = alnumUpper(val);
        return cleaned.length >= 4 && cleaned.length <= 24 && !/^0+$/.test(cleaned);
    }

    function formatIfApplicable(val) {
        if (!isOrgCountryActive()) return val;
        var pRule = getEffectivePersonalRule();
        if (pRule.checksumAlgorithm === 'mod11_dv_k' && validateMod11DvK(val)) {
            return formatMod11DvK(val);
        }
        return val;
    }

    function isRutField(el) {
        if (!el || el.tagName !== 'INPUT') return false;
        var id = (el.id || '').toLowerCase(), name = (el.name || '').toLowerCase(), ac = (el.getAttribute('autocomplete') || '').toLowerCase();
        return id.indexOf('rut') !== -1 || name.indexOf('rut') !== -1 || ac.indexOf('rut') !== -1 || id === 'billing_rut';
    }

    function setNativeValue(element, value) {
        if (element.value === value) return;
        var desc = Object.getOwnPropertyDescriptor(element, 'value');
        var protoDesc = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(element), 'value');
        if (protoDesc && protoDesc.set && (!desc || desc.set !== protoDesc.set)) protoDesc.set.call(element, value);
        else if (desc && desc.set) desc.set.call(element, value);
        else element.value = value;
        element.dispatchEvent(new Event('input', { bubbles: true }));
        element.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function clearFeedback(inputEl) {
        var existingErr = document.getElementById('veez_rut_error_' + (inputEl.id || 'billing_rut'));
        if (existingErr) existingErr.remove();
        inputEl.style.borderColor = '';
        inputEl.classList.remove('veez-rut-invalid', 'veez-rut-valid');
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
            var msgText = customMsg || cfg.msgTaxIdInvalid || cfg.msgRutInvalid || 'Ingresa un documento válido.';
            if (existingErr) existingErr.textContent = msgText;
            else {
                var errDiv = document.createElement('div');
                errDiv.id = errId;
                errDiv.className = 'veez-rut-error-notice';
                errDiv.style.cssText = 'color: #e2401c; font-size: 12px; margin-top: 4px; font-weight: 500; display: block;';
                errDiv.textContent = msgText;
                var parent = inputEl.closest('.wc-block-components-text-input') || inputEl.parentNode;
                if (parent) parent.appendChild(errDiv);
                else inputEl.insertAdjacentElement('afterend', errDiv);
            }
        }
    }

    document.addEventListener('input', function(e) {
        if (!isRutField(e.target)) return;
        var el = e.target, val = el.value || '';
        var cleaned = val.replace(/[^a-zA-Z0-9Ññ&.\-\s/]/g, '').slice(0, 24);
        if (val !== cleaned) setNativeValue(el, cleaned);
        if (cleaned.trim() === '') { clearFeedback(el); return; }
        if (validateTaxId(cleaned)) {
            var formatted = formatIfApplicable(cleaned);
            if (el.value !== formatted) setNativeValue(el, formatted);
            showFeedback(el, true, false);
        } else {
            clearFeedback(el);
        }
    }, true);

    document.addEventListener('focusout', function(e) {
        if (!isRutField(e.target)) return;
        var el = e.target, val = (el.value || '').trim();
        if (val === '') {
            if (cfg.taxIdRequired !== false) showFeedback(el, false, true, cfg.msgRutRequired || 'Este campo es obligatorio.');
            else clearFeedback(el);
            return;
        }
        if (validateTaxId(val)) {
            var formatted = formatIfApplicable(val);
            if (el.value !== formatted) setNativeValue(el, formatted);
            showFeedback(el, true, true);
        } else {
            showFeedback(el, false, true, cfg.msgTaxIdInvalid || cfg.msgRutInvalid);
        }
    }, true);

    document.addEventListener('submit', function(e) {
        var form = e.target;
        if (!form || !form.querySelectorAll) return;
        var inputs = form.querySelectorAll('input');
        for (var i = 0; i < inputs.length; i++) {
            if (isRutField(inputs[i])) {
                var el = inputs[i], val = (el.value || '').trim();
                if (val === '' && cfg.taxIdRequired !== false) {
                    e.preventDefault(); e.stopPropagation(); el.focus();
                    showFeedback(el, false, true, cfg.msgRutRequired || 'Este campo es obligatorio.');
                    return false;
                }
                if (val !== '' && !validateTaxId(val)) {
                    e.preventDefault(); e.stopPropagation(); el.focus();
                    showFeedback(el, false, true, cfg.msgTaxIdInvalid || cfg.msgRutInvalid);
                    return false;
                }
            }
        }
    }, true);
})();
