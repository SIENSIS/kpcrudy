/* kpcrudy: comportament de les llistes i formularis (Config\Kpcrudy::$assetsMode). */
(function () {
    if (window.kpcrudyReady) { return; }
    window.kpcrudyReady = true;

    /**
     * Demana confirmació. Abans de window.confirm() s'envia l'esdeveniment
     * cancel·lable "kpcrudy:confirm" (al document): si un listener el cancel·la
     * (preventDefault), mostra el seu propi diàleg i crida detail.proceed() si
     * l'usuari accepta. Exemple amb SweetAlert2:
     *
     *   document.addEventListener('kpcrudy:confirm', function (e) {
     *       e.preventDefault();
     *       Swal.fire({ text: e.detail.message, showCancelButton: true })
     *           .then(function (r) { if (r.isConfirmed) { e.detail.proceed(); } });
     *   });
     */
    function confirmThen(message, element, proceed) {
        var event = new CustomEvent('kpcrudy:confirm', {
            cancelable: true,
            detail: { message: message, element: element, proceed: proceed }
        });

        if (!document.dispatchEvent(event)) {
            return false;
        }

        return window.confirm(message);
    }

    document.addEventListener('click', function (e) {
        var el = e.target.closest('[data-kp-confirm]');
        if (!el) { return; }

        // Ja confirmat per un diàleg propi: segueix l'acció
        if (el.hasAttribute('data-kp-confirmed')) {
            el.removeAttribute('data-kp-confirmed');
            return;
        }

        var ok = confirmThen(el.getAttribute('data-kp-confirm'), el, function () {
            el.setAttribute('data-kp-confirmed', '1');
            el.click();
        });

        if (!ok) {
            e.preventDefault();
            e.stopPropagation();
        }
    });

    // Menú d'accions "⋯" (rowActionsMenu()): en obrir-ne un es tanquen els altres, i
    // un clic fora el tanca
    document.addEventListener('click', function (e) {
        document.querySelectorAll('.kpcrudy details.kp-menu[open]').forEach(function (menu) {
            if (!menu.contains(e.target)) { menu.removeAttribute('open'); }
        });
    });

    // La llista d'un menú obert es col·loca amb position: fixed al costat del botó (a sota,
    // o a sobre si no hi cap), perquè el .table-responsive de la llista (overflow: auto)
    // no la retalli ni faci aparèixer una barra de desplaçament a la taula. Segueix el
    // desplaçament i la mida de la finestra, i Escape el tanca. Estils per CSSOM (CSP).
    var MENU_GAP = 4;
    var MENU_MARGIN = 8;
    var MENU_PROPS = ['position', 'top', 'left', 'right', 'bottom', 'marginTop', 'maxHeight', 'overflowY'];

    function menuParts(menu) {
        var summary = null;
        var list = null;

        Array.prototype.forEach.call(menu.children, function (child) {
            if (child.tagName === 'SUMMARY') { summary = child; }
            if (child.classList.contains('kp-menu-list')) { list = child; }
        });

        return { summary: summary, list: list };
    }

    function placeMenu(menu) {
        var parts = menuParts(menu);
        if (!parts.summary || !parts.list) { return; }

        var list = parts.list;
        var box = parts.summary.getBoundingClientRect();
        var viewWidth = document.documentElement.clientWidth;
        var viewHeight = document.documentElement.clientHeight;

        list.style.position = 'fixed';
        list.style.right = 'auto';
        list.style.bottom = 'auto';
        list.style.marginTop = '0';
        list.style.maxHeight = '';
        list.style.overflowY = '';

        var width = list.offsetWidth;
        var height = list.offsetHeight;
        var below = viewHeight - box.bottom - MENU_GAP - MENU_MARGIN;
        var above = box.top - MENU_GAP - MENU_MARGIN;
        var up = height > below && above > below;
        var room = Math.max(up ? above : below, 80);

        if (height > room) {
            list.style.maxHeight = room + 'px';
            list.style.overflowY = 'auto';
        }

        var top = up ? box.top - MENU_GAP - Math.min(height, room) : box.bottom + MENU_GAP;
        var left = Math.max(Math.min(box.right - width, viewWidth - width - MENU_MARGIN), MENU_MARGIN);

        list.style.top = Math.round(top) + 'px';
        list.style.left = Math.round(left) + 'px';
        list.setAttribute('data-kp-placement', up ? 'top' : 'bottom');
    }

    function resetMenu(menu) {
        var list = menuParts(menu).list;
        if (!list) { return; }

        MENU_PROPS.forEach(function (property) { list.style[property] = ''; });
        list.removeAttribute('data-kp-placement');
    }

    function openMenus() {
        return document.querySelectorAll('.kpcrudy details.kp-menu[open]');
    }

    // L'esdeveniment toggle no puja: s'escolta en la fase de captura
    document.addEventListener('toggle', function (e) {
        var menu = e.target;
        if (!menu || menu.tagName !== 'DETAILS' || !menu.classList.contains('kp-menu') || !menu.closest('.kpcrudy')) { return; }

        if (menu.open) {
            openMenus().forEach(function (other) {
                if (other !== menu) { other.removeAttribute('open'); }
            });
            placeMenu(menu);
        } else {
            resetMenu(menu);
        }
    }, true);

    function followMenus() {
        openMenus().forEach(placeMenu);
    }

    window.addEventListener('resize', followMenus);
    document.addEventListener('scroll', followMenus, true);

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') { return; }

        openMenus().forEach(function (menu) {
            var inside = menu.contains(document.activeElement);
            menu.removeAttribute('open');
            var summary = menuParts(menu).summary;
            if (inside && summary) { summary.focus(); }
        });
    });

    // Relacions amb cerca AJAX (setRelation(..., ['ajax' => true])): el camp visible
    // cerca a base/lookup i el camp ocult guarda l'id triat. Els camps N-N
    // (setRelationNN(..., ['ajax' => true]), data-kp-multiple) guarden cada valor triat
    // en una etiqueta amb el seu camp ocult "nom[]".
    var lookupTimer = null;

    function lookupChosen(box) {
        return Array.prototype.map.call(box.querySelectorAll('.kp-lookup-chip'), function (chip) {
            return chip.getAttribute('data-id');
        });
    }

    function lookupAddChip(box, id, text) {
        var max = parseInt(box.getAttribute('data-kp-max') || '0', 10);
        var chosen = lookupChosen(box);

        if (chosen.indexOf(id) !== -1 || (max > 0 && chosen.length >= max)) { return; }

        var chip = document.createElement('li');
        chip.className = 'kp-lookup-chip';
        chip.setAttribute('data-id', id);

        var label = document.createElement('span');
        label.textContent = text;

        var remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'kp-lookup-chip-remove';
        remove.setAttribute('data-kp-chip-remove', '');
        remove.setAttribute('aria-label', (box.getAttribute('data-kp-remove') || '{0}').replace('{0}', text));
        remove.textContent = '\u00d7';

        var hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = box.getAttribute('data-kp-multiple');
        hidden.value = id;

        chip.appendChild(label);
        chip.appendChild(remove);
        chip.appendChild(hidden);
        box.querySelector('.kp-lookup-chips').appendChild(chip);
    }

    function lookupClose(box) {
        var list = box.querySelector('.kp-lookup-list');
        list.hidden = true;
        list.innerHTML = '';
        box.querySelector('[data-kp-lookup-text]').setAttribute('aria-expanded', 'false');
    }

    function lookupShow(box, results) {
        var list = box.querySelector('.kp-lookup-list');
        list.innerHTML = '';

        results.forEach(function (item) {
            var option = document.createElement('button');
            option.type = 'button';
            option.className = 'kp-lookup-item';
            option.setAttribute('role', 'option');
            option.setAttribute('data-id', item.id);
            option.textContent = item.text;
            list.appendChild(option);
        });

        if (!results.length) {
            var empty = document.createElement('div');
            empty.className = 'kp-lookup-empty';
            empty.textContent = box.getAttribute('data-kp-empty') || '';
            list.appendChild(empty);
        }

        list.hidden = false;
        box.querySelector('[data-kp-lookup-text]').setAttribute('aria-expanded', 'true');
    }

    document.addEventListener('input', function (e) {
        if (!e.target.matches('[data-kp-lookup-text]')) { return; }

        var input = e.target;
        var box = input.closest('[data-kp-lookup]');
        var text = input.value.trim();
        var min = parseInt(box.getAttribute('data-kp-min') || '0', 10);

        // Escriure anul·la la tria anterior: només val un element de la llista
        // (als camps N-N, els valors triats es mantenen com a etiquetes)
        var single = box.querySelector('[data-kp-lookup-value]');
        if (single) { single.value = ''; }
        clearTimeout(lookupTimer);

        if (text.length < min || text === '') {
            lookupClose(box);
            return;
        }

        lookupTimer = setTimeout(function () {
            var url = box.getAttribute('data-kp-lookup') + '&q=' + encodeURIComponent(text);

            lookupChosen(box).forEach(function (id) {
                url += '&exclude%5B%5D=' + encodeURIComponent(id);
            });

            fetch(url, {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (response) {
                return response.ok ? response.json() : { results: [] };
            }).then(function (data) {
                lookupShow(box, data.results || []);
            }).catch(function () {
                lookupClose(box);
            });
        }, 250);
    });

    document.addEventListener('click', function (e) {
        var item = e.target.closest('.kp-lookup-item');

        if (item) {
            var box = item.closest('[data-kp-lookup]');

            if (box.hasAttribute('data-kp-multiple')) {
                lookupAddChip(box, item.getAttribute('data-id'), item.textContent);
                box.querySelector('[data-kp-lookup-text]').value = '';
                lookupClose(box);
                box.querySelector('[data-kp-lookup-text]').focus();
                return;
            }

            box.querySelector('[data-kp-lookup-value]').value = item.getAttribute('data-id');
            box.querySelector('[data-kp-lookup-text]').value = item.textContent;
            lookupClose(box);
            return;
        }

        var remove = e.target.closest('[data-kp-chip-remove]');

        if (remove) {
            var chips = remove.closest('[data-kp-lookup]');
            remove.closest('.kp-lookup-chip').remove();
            chips.querySelector('[data-kp-lookup-text]').focus();
            return;
        }

        document.querySelectorAll('.kpcrudy [data-kp-lookup]').forEach(function (box) {
            if (!box.contains(e.target)) { lookupClose(box); }
        });
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && e.target.matches('[data-kp-lookup-text]')) {
            lookupClose(e.target.closest('[data-kp-lookup]'));
        }

        // Camps N-N: retrocés en el quadre buit treu l'última etiqueta; Enter no envia el formulari
        if (e.target.matches('[data-kp-multiple] [data-kp-lookup-text]')) {
            var box = e.target.closest('[data-kp-lookup]');

            if (e.key === 'Backspace' && e.target.value === '') {
                var chips = box.querySelectorAll('.kp-lookup-chip');
                if (chips.length) { chips[chips.length - 1].remove(); }
            }

            if (e.key === 'Enter') {
                e.preventDefault();
                var first = box.querySelector('.kp-lookup-item');
                if (first) { first.click(); }
            }
        }
    });

    // Tancar avisos sense el JavaScript del framework (temes w3css i tailwind)
    document.addEventListener('click', function (e) {
        var el = e.target.closest('[data-kp-dismiss]');
        var box = el ? el.closest('[data-kp-alert]') : null;
        if (box) { box.remove(); }
    });

    document.addEventListener('change', function (e) {
        if (e.target.matches('[data-kp-check-all]')) {
            e.target.form.querySelectorAll('input[name="ids[]"]').forEach(function (box) {
                box.checked = e.target.checked;
            });
        }

        // Desplegables que envien el formulari en canviar (p. ex. "per pàgina")
        if (e.target.matches('[data-kp-autosubmit]') && e.target.form) {
            e.target.form.submit();
        }
    });

    // Colors de les mostres (kp-swatch): sense style="" per a la CSP
    function paintSwatches() {
        document.querySelectorAll('.kpcrudy [data-kp-color]').forEach(function (el) {
            el.style.backgroundColor = el.getAttribute('data-kp-color');
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', paintSwatches);
    } else {
        paintSwatches();
    }

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form.matches('[data-kp-bulk]') || e.submitter && e.submitter.hasAttribute('formaction')) { return; }

        var select = form.querySelector('select[name="action"]');
        var option = select.options[select.selectedIndex];
        var submitter = e.submitter;

        if (!select.value) { e.preventDefault(); return; }
        if (!form.querySelector('input[name="ids[]"]:checked')) {
            e.preventDefault();
            window.alert(form.getAttribute('data-kp-bulk'));
            return;
        }

        // Accions de descàrrega (exportar): per GET, sense consumir el token CSRF.
        // Retorna false si ha fet la descàrrega (el formulari no s'ha d'enviar).
        function submitOrDownload() {
            if (!option.dataset.url) { return true; }

            var params = new URLSearchParams();
            form.querySelectorAll('input[name="ids[]"]:checked').forEach(function (box) { params.append('ids[]', box.value); });
            if (form.querySelector('input[name="trash"]')) { params.append('trash', '1'); }
            // La URL pot portar ja paràmetres (p. ex. la signatura)
            window.location.href = option.dataset.url + (option.dataset.url.indexOf('?') === -1 ? '?' : '&') + params.toString();

            return false;
        }

        if (form.hasAttribute('data-kp-confirmed')) {
            form.removeAttribute('data-kp-confirmed');
        } else if (option.dataset.confirm) {
            var ok = confirmThen(option.dataset.confirm, form, function () {
                if (submitOrDownload()) {
                    form.setAttribute('data-kp-confirmed', '1');
                    form.requestSubmit(submitter || undefined);
                }
            });

            if (!ok) {
                e.preventDefault();
                return;
            }
        }

        if (!submitOrDownload()) {
            e.preventDefault();
        }
    });
})();
