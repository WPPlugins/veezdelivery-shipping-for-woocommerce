/**
 * checkout.js - VeezDelivery WooCommerce Real-Time Chilean RUT Validator & Formatter
 *
 * Compatible with React 18 / Gutenberg WooCommerce Checkout Blocks and Classic Checkout.
 */
(function() {
    'use strict';

    /**
     * Limpia caracteres no permitidos en el RUT
     */
    function cleanRut(rut) {
        if (!rut || typeof rut !== 'string') return '';
        var raw = rut.trim().replace(/^[cC][lL]/i, '');
        return raw.replace(/[^0-9kK]/g, '').toUpperCase().slice(0, 9);
    }

    /**
     * Validación matemática de RUT chileno mediante algoritmo Módulo 11
     */
    function validateRut(rut) {
        var clean = cleanRut(rut);
        if (clean.length < 7 || clean.length > 9) return false;
        
        var body = clean.slice(0, -1);
        var dv = clean.slice(-1).toUpperCase();
        
        if (!/^\d+$/.test(body) || parseInt(body, 10) === 0) return false;

        var sum = 0;
        var mul = 2;
        for (var i = body.length - 1; i >= 0; i--) {
            sum += parseInt(body.charAt(i), 10) * mul;
            mul = mul === 7 ? 2 : mul + 1;
        }
        var mod = 11 - (sum % 11);
        var expected_dv = '';
        if (mod === 11) {
            expected_dv = '0';
        } else if (mod === 10) {
            expected_dv = 'K';
        } else {
            expected_dv = mod.toString();
        }
        
        return dv === expected_dv;
    }

    /**
     * Formatea el RUT con puntos y guion (ej: 25.182.147-K)
     */
    function formatRut(rut) {
        var clean = cleanRut(rut);
        if (clean.length === 0) return '';
        if (clean.length === 1) return clean;
        
        var body = clean.slice(0, -1);
        var dv = clean.slice(-1).toUpperCase();
        
        var formatted = '';
        while (body.length > 3) {
            formatted = '.' + body.slice(-3) + formatted;
            body = body.slice(0, -3);
        }
        formatted = body + formatted + '-' + dv;
        return formatted;
    }

    /**
     * Detecta si un input del DOM corresponde al campo de RUT
     */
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

    /**
     * Actualiza el valor penetrando el Virtual DOM de React 18 / Controlled Inputs
     */
    function setNativeValue(element, value) {
        if (element.value === value) return;
        
        var valueSetter = Object.getOwnPropertyDescriptor(element, 'value') ? Object.getOwnPropertyDescriptor(element, 'value').set : null;
        var prototype = Object.getPrototypeOf(element);
        var prototypeValueSetter = Object.getOwnPropertyDescriptor(prototype, 'value') ? Object.getOwnPropertyDescriptor(prototype, 'value').set : null;

        if (prototypeValueSetter && valueSetter !== prototypeValueSetter) {
            prototypeValueSetter.call(element, value);
        } else if (valueSetter) {
            valueSetter.call(element, value);
        } else {
            element.value = value;
        }
        
        element.dispatchEvent(new Event('input', { bubbles: true }));
        element.dispatchEvent(new Event('change', { bubbles: true }));
    }

    /**
     * Muestra o remueve mensajes de error y bordes visuales
     */
    function showFeedback(inputEl, isValid, isBlur, customMsg) {
        var errId = 'veez_rut_error_' + (inputEl.id || 'billing_rut');
        var existingErr = document.getElementById(errId);

        if (isValid) {
            if (existingErr) existingErr.remove();
            inputEl.style.borderColor = '#10b981'; // Borde verde de confirmación
            inputEl.classList.remove('veez-rut-invalid');
            inputEl.classList.add('veez-rut-valid');
        } else {
            if (isBlur) {
                inputEl.style.borderColor = '#e2401c'; // Borde rojo de advertencia
                inputEl.classList.remove('veez-rut-valid');
                inputEl.classList.add('veez-rut-invalid');
                
                var msgText = customMsg || 'El RUT ingresado no es válido (ej: 12.345.678-9)';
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
    }

    // 1. Bloqueo físico de caracteres inválidos en keydown
    document.addEventListener('keydown', function(e) {
        if (!isRutField(e.target)) return;
        
        // Teclas permitidas de navegación y control
        if (e.key === 'Backspace' || e.key === 'Tab' || e.key === 'Enter' || 
            e.key === 'Delete' || e.key === 'ArrowLeft' || e.key === 'ArrowRight' || 
            e.key === 'Home' || e.key === 'End' ||
            e.ctrlKey || e.metaKey || e.altKey) {
            return;
        }
        
        // Permitir solo 0-9, k, K, punto y guion
        if (!/^[0-9kK\.\-]$/.test(e.key)) {
            e.preventDefault();
        }
    }, true);

    // 2. Sanitización y autoformateo dinámico en input
    document.addEventListener('input', function(e) {
        if (!isRutField(e.target)) return;
        var el = e.target;
        var val = el.value || '';
        
        // Remover caracteres extraños
        var cleaned = val.replace(/[^0-9kK\.\-]/g, '');
        if (val !== cleaned) {
            setNativeValue(el, cleaned);
        }
        
        var rawClean = cleanRut(el.value);
        // Si el usuario ingresó un RUT completo y válido (8-9 chars), autoformatear de inmediato
        if (rawClean.length >= 8 && validateRut(rawClean)) {
            var formatted = formatRut(rawClean);
            if (el.value !== formatted) {
                setNativeValue(el, formatted);
            }
            showFeedback(el, true, false);
        } else {
            // Limpiar error visual mientras escribe
            var errId = 'veez_rut_error_' + (el.id || 'billing_rut');
            var existingErr = document.getElementById(errId);
            if (existingErr) existingErr.remove();
            el.style.borderColor = '';
        }
    }, true);

    // 3. Formateo y validación definitiva al perder el foco (focusout / blur)
    document.addEventListener('focusout', function(e) {
        if (!isRutField(e.target)) return;
        var el = e.target;
        var val = (el.value || '').trim();
        if (val === '') {
            showFeedback(el, false, true, 'El RUT es un campo obligatorio.');
            return;
        }
        
        var isValid = validateRut(val);
        if (isValid) {
            var formatted = formatRut(val);
            setNativeValue(el, formatted);
            showFeedback(el, true, true);
        } else {
            showFeedback(el, false, true, 'El RUT ingresado no es válido (ej: 12.345.678-9)');
        }
    }, true);

    // 4. Interceptar envío en formularios que contengan RUT (Checkout y Mi Cuenta)
    document.addEventListener('submit', function(e) {
        var form = e.target;
        if (!form || !form.querySelectorAll) {
            return;
        }
        var rutInputs = form.querySelectorAll('input');
        for (var i = 0; i < rutInputs.length; i++) {
            if (isRutField(rutInputs[i])) {
                var el = rutInputs[i];
                var val = (el.value || '').trim();
                if (val === '') {
                    e.preventDefault();
                    e.stopPropagation();
                    el.focus();
                    showFeedback(el, false, true, 'El RUT es un campo obligatorio.');
                    return false;
                }
                if (!validateRut(val)) {
                    e.preventDefault();
                    e.stopPropagation();
                    el.focus();
                    showFeedback(el, false, true, 'El RUT ingresado no es válido (ej: 12.345.678-9)');
                    return false;
                }
            }
        }
    }, true);

})();
