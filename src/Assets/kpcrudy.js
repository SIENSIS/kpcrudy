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
            // Amb ajaxList() cal l'esdeveniment submit, que submit() no envia
            if (e.target.form.closest('[data-kp-ajax]') && e.target.form.requestSubmit) {
                e.target.form.requestSubmit();
            } else {
                e.target.form.submit();
            }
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

    // ------------------------------------------------------------------
    // Llistat amb AJAX (ajaxList()): la cerca, els filtres, l'ordre i la paginació demanen la
    // mateixa URL amb la capçalera X-Kpcrudy-Part i només se'n canvia la taula. Si alguna cosa
    // no va bé (error, sessió caducada, resposta que no és del CRUD), es navega a la URL.
    // Després de cada canvi s'envia "kpcrudy:loaded" (detail: url, root) des de la taula.
    // ------------------------------------------------------------------
    var LIST_PARAM = /^(page|per_page|q|sort|dir|kp_exp|kp_sig|f\[.*)$/;
    var ajaxLists = [];

    function ajaxList(element) {
        var root = element && element.closest ? element.closest('.kpcrudy[data-kp-ajax]') : null;
        if (!root || !window.fetch || !window.AbortController || !window.DOMParser) { return null; }

        for (var i = 0; i < ajaxLists.length; i++) {
            if (ajaxLists[i].root === root) { return ajaxLists[i]; }
        }

        var state = JSON.parse(root.getAttribute('data-kp-ajax'));
        var list = {
            root: root,
            state: state,
            options: { live: state.live, minChars: state.minChars, delay: state.delay },
            url: window.location.href.split('#')[0],
            abort: null,       // petició en curs
            liveUrl: null,     // última cerca escrita mentre n'hi ha una altra en curs
            liveTimer: null,
            liveEntry: false   // l'entrada actual de l'historial és d'una cerca mentre s'escriu
        };
        ajaxLists.push(list);

        return list;
    }

    // Només les URL d'aquesta mateixa pàgina amb paràmetres del llistat: una altra adreça, o
    // un paràmetre d'una acció pròpia, es navega com sempre
    function listUrl(href) {
        var url = new URL(href, window.location.href);
        if (url.origin !== window.location.origin || url.pathname !== window.location.pathname) { return null; }

        var known = true;
        url.searchParams.forEach(function (value, name) { known = known && LIST_PARAM.test(name); });
        url.hash = '';

        return known ? url.href : null;
    }

    function formUrl(form) {
        var url = new URL(form.action, window.location.href);
        var params = new URLSearchParams();

        new FormData(form).forEach(function (value, name) {
            if (typeof value === 'string' && value !== '') { params.append(name, value); }
        });
        url.search = params.toString();

        return listUrl(url.href);
    }

    function filterParams(href) {
        var pairs = [];
        new URL(href, window.location.href).searchParams.forEach(function (value, name) {
            if (name.indexOf('f[') === 0 && value !== '') { pairs.push(name + '=' + value); }
        });

        return pairs.sort().join('&');
    }

    function requestPart(url, part, signal) {
        return fetch(url, {
            credentials: 'same-origin',
            cache: 'no-store',
            signal: signal,
            headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest', 'X-Kpcrudy-Part': part }
        }).then(function (response) {
            if (!response.ok) { throw new Error('HTTP ' + response.status); }
            return response.text();
        }).then(function (html) {
            var fragment = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-kp-fragment]');
            if (!fragment) { throw new Error('Not a kpcrudy list'); }
            return fragment;
        });
    }

    function searchInput(list) {
        return list.root.querySelector('form[method="get"] input[name="q"]:not([type="hidden"])');
    }

    function filterForm(root) {
        return root.querySelector('[data-kp-filters] form');
    }

    function setHidden(form, pairs) {
        if (!form) { return; }

        form.querySelectorAll('input[type="hidden"]').forEach(function (input) {
            if (!input.closest('[data-kp-lookup]')) { input.remove(); }
        });
        pairs.slice().reverse().forEach(function (pair) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = pair[0];
            input.value = pair[1];
            form.insertBefore(input, form.firstChild);
        });
    }

    function clearFilters(form) {
        if (!form) { return; }

        form.querySelectorAll('input, select').forEach(function (field) {
            if (field.type !== 'hidden' || field.closest('[data-kp-lookup]')) { field.value = ''; }
        });
    }

    // Enllaços i botons de fora de la taula (exportar, treure els filtres, accions de capçalera amb
    // 'filtered'): es reconeixen per la URL que tenien, i així no depenen de les plantilles del tema
    function setLinks(root, from, to) {
        if (!from || !to || from === to) { return; }

        ['href', 'formaction'].forEach(function (name) {
            root.querySelectorAll('[' + name + ']').forEach(function (link) {
                if (link.getAttribute(name) === from) { link.setAttribute(name, to); }
            });
        });
    }

    function replacePanel(root, fragment) {
        var form = filterForm(root);
        var panel = filterForm(fragment);
        if (!form || !panel) { return false; }

        form.replaceWith(document.importNode(panel, true));
        root.querySelector('[data-kp-filters]').toggleAttribute('data-kp-deferred', fragment.querySelector('[data-kp-deferred]') !== null);

        return true;
    }

    // El servidor pot aplicar un filtre que la URL no porta (un valor per defecte del projecte):
    // el panell l'ha de mostrar. Només s'omplen els camps buits; si no es pot (l'opció no hi és, o
    // és una cerca de relació), es demana el panell sencer.
    function showDefaults(list) {
        var form = filterForm(list.root);
        if (!form) { return; }

        var missing = false;
        list.state.searchHidden.forEach(function (pair) {
            var field = pair[0].indexOf('f[') === 0 ? form.elements.namedItem(pair[0]) : null;
            if (!field || field.value !== '') { return; }

            if (field.type !== 'hidden') { field.value = pair[1]; }
            missing = missing || field.value !== pair[1];
        });
        if (!missing) { return; }

        var url = list.url;
        requestPart(url, 'filters').then(function (fragment) {
            if (list.url === url) { replacePanel(list.root, fragment); }
        }).catch(function () { /* el llistat ja és correcte: només falta el valor al panell */ });
    }

    // Posició de l'enllaç de la capçalera que té el focus, per tornar-l'hi amb la taula nova
    function focusedColumn(results) {
        var cell = document.activeElement && results.contains(document.activeElement) ? document.activeElement.closest('th') : null;

        return cell ? Array.prototype.indexOf.call(cell.parentNode.children, cell) : -1;
    }

    function showResults(list, fragment, url, source) {
        var root = list.root;
        var before = list.state;
        var after = JSON.parse(fragment.getAttribute('data-kp-fragment'));
        var results = root.querySelector('[data-kp-results]');
        var focused = results.contains(document.activeElement);
        var column = focusedColumn(results);

        results.innerHTML = fragment.querySelector('[data-kp-results]').innerHTML;

        // El panell de filtres: ve amb la resposta, es buida o ja és com l'ha deixat l'usuari
        if (!replacePanel(root, fragment) && source !== 'filters' && filterParams(url) !== filterParams(list.url)) {
            clearFilters(filterForm(root));
        }

        var input = searchInput(list);
        setHidden(input ? input.form : (root.querySelector('[data-kp-autosubmit]') || {}).form, after.searchHidden);
        setHidden(filterForm(root), after.filterHidden);
        setLinks(root, before.export, after.export);
        setLinks(root, before.reset, after.reset);
        after.actions.forEach(function (to, i) { setLinks(root, before.actions[i], to); });

        // El text que s'està escrivint no es toca
        if (input && (source === 'history' || document.activeElement !== input)) { input.value = after.q; }

        var perPage = root.querySelector('select[name="per_page"]');
        if (perPage) { perPage.value = String(after.perPage); }

        root.querySelectorAll('[data-kp-filter-count]').forEach(function (count) {
            count.textContent = after.filtersActive;
            count.hidden = after.filtersActive === 0;
        });

        var status = root.querySelector('[data-kp-status]');
        if (status) { status.textContent = after.status || ''; }

        list.state = after;
        list.url = url;
        showDefaults(list);
        paintSwatches();

        if (focused) {
            var head = column >= 0 ? results.querySelectorAll('thead th')[column] : null;
            var link = head ? head.querySelector('a') : null;

            if (link) {
                link.focus({ preventScroll: true });
            } else {
                results.setAttribute('tabindex', '-1');
                results.focus({ preventScroll: true });
            }
        }

        if (source === 'link' && results.getBoundingClientRect().top < 0) { results.scrollIntoView(); }

        results.dispatchEvent(new CustomEvent('kpcrudy:loaded', { bubbles: true, detail: { url: url, root: root } }));
    }

    // source: 'link', 'search', 'filters', 'live' (mentre s'escriu) o 'history' (enrere, endavant)
    function loadList(list, url, source) {
        clearTimeout(list.liveTimer);
        list.liveUrl = null;
        if (list.abort) { list.abort.abort(); }

        var abort = list.abort = new AbortController();
        var results = list.root.querySelector('[data-kp-results]');
        // Filtres diferents que no surten del panell (enrere, un enllaç): cal tornar-lo a pintar
        var filters = filterParams(url);
        var panel = source !== 'filters' && filters !== '' && filters !== filterParams(list.url) && filterForm(list.root);

        results.setAttribute('aria-busy', 'true');

        requestPart(url, panel ? 'results,filters' : 'results', abort.signal).then(function (fragment) {
            if (list.abort !== abort) { return; }

            if (source === 'live' && list.liveEntry) {
                window.history.replaceState({ kpcrudy: true }, '', url);
            } else if (source !== 'history' && url !== list.url) {
                window.history.pushState({ kpcrudy: true }, '', url);
            }
            list.liveEntry = source === 'live';

            showResults(list, fragment, url, source);
            list.abort = null;
            results.removeAttribute('aria-busy');

            // S'ha continuat escrivint mentre arribava la resposta
            if (list.liveUrl && list.liveUrl !== list.url) { loadList(list, list.liveUrl, 'live'); }
        }).catch(function () {
            // Anul·lada per una petició posterior: aquesta ja s'encarrega de la taula
            if (list.abort !== abort) { return; }
            if (url === window.location.href) { window.location.reload(); } else { window.location.assign(url); }
        });
    }

    // Opcions dels filtres que no s'han carregat amb la pàgina: es demanen en obrir el panell.
    // Només s'omplen els desplegables: el que l'usuari ja hagi triat o escrit es manté.
    function loadFilters(element) {
        var region = element && element.closest ? element.closest('[data-kp-filters][data-kp-deferred]') : null;
        var list = region ? ajaxList(region) : null;
        if (!list) { return; }

        region.removeAttribute('data-kp-deferred');
        region.setAttribute('aria-busy', 'true');

        requestPart(list.url, 'filters').then(function (fragment) {
            var form = filterForm(list.root);

            fragment.querySelectorAll('[data-kp-filters] select').forEach(function (source) {
                var select = form.elements.namedItem(source.name);
                if (!select || select.tagName !== 'SELECT') { return; }

                var value = select.value;
                select.innerHTML = source.innerHTML;
                select.value = value;
            });
            region.removeAttribute('aria-busy');
        }).catch(function () {
            // La pàgina sencera amb el panell obert
            var url = new URL(list.url);
            url.searchParams.set('kp_filters', '1');
            window.location.assign(url.href);
        });
    }

    // En obrir el panell o, si ja era obert (hi ha filtres actius), en acostar-s'hi. Amb
    // <details> es mira el clic: "toggle" també s'envia en carregar una pàgina amb el panell obert
    document.addEventListener('show.bs.collapse', function (e) { loadFilters(e.target); });
    document.addEventListener('click', function (e) {
        if (e.target.closest('summary')) { loadFilters(e.target); }
    });
    ['focusin', 'pointerover'].forEach(function (type) {
        document.addEventListener(type, function (e) {
            if (e.target.closest && e.target.closest('[data-kp-deferred] form')) { loadFilters(e.target); }
        });
    });

    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) { return; }

        var link = e.target.closest('[data-kp-results] a[href], [data-kp-filters] a[href]');
        var list = link && !link.target && !link.hasAttribute('download') ? ajaxList(link) : null;
        var url = list ? listUrl(link.href) : null;
        if (!url) { return; }

        e.preventDefault();
        loadList(list, url, 'link');
    });

    document.addEventListener('submit', function (e) {
        var form = e.target;
        var list = !e.defaultPrevented && form.getAttribute('method') === 'get' ? ajaxList(form) : null;
        var url = list ? formUrl(form) : null;
        if (!url) { return; }

        e.preventDefault();
        loadList(list, url, form.closest('[data-kp-filters]') ? 'filters' : 'search');
    });

    // Cerca mentre s'escriu (ajaxList(true, ['live' => true])). No hi ha mai més d'una petició
    // d'aquestes en curs: el servidor no en pot anul·lar cap, i amb taules grans s'acumularien
    function searchLive(input) {
        var list = input.matches && input.matches('input[name="q"]') ? ajaxList(input) : null;
        if (!list || !list.options.live || input !== searchInput(list)) { return; }

        clearTimeout(list.liveTimer);
        list.liveUrl = null;

        var length = input.value.trim().length;
        if (length > 0 && length < list.options.minChars) { return; }

        list.liveTimer = setTimeout(function () {
            var url = formUrl(input.form);
            if (!url) { return; }

            if (list.abort) {
                list.liveUrl = url;
            } else if (input.value.trim() !== list.state.q) {
                loadList(list, url, 'live');
            }
        }, list.options.delay);
    }

    document.addEventListener('input', function (e) {
        if (!e.isComposing) { searchLive(e.target); }
    });
    document.addEventListener('compositionend', function (e) { searchLive(e.target); });

    window.addEventListener('popstate', function () {
        document.querySelectorAll('.kpcrudy[data-kp-ajax]').forEach(function (root) {
            var list = ajaxList(root);
            var url = window.location.href.split('#')[0];
            // Un canvi de #ancora també envia popstate
            if (!list || (url === list.url && !list.abort)) { return; }

            if (listUrl(url)) { loadList(list, url, 'history'); } else { window.location.reload(); }
        });
    });

    // L'URL inicial s'ha de recordar abans que canviï
    function initAjaxLists() {
        document.querySelectorAll('.kpcrudy[data-kp-ajax]').forEach(ajaxList);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAjaxLists);
    } else {
        initAjaxLists();
    }
})();
