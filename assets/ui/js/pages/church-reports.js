// /assets/ui/js/pages/church-reports.js
// Church Reports (modules/church_reports/index.php): start a report, and its
// worksheet: a grid you move through and paste into like a spreadsheet, the
// words, Refresh, the AI and Save. The page is rendered on the server, so a
// change reloads it and the toast is carried across.
(function () {
    'use strict';

    var API = '/api/church_reports_api.php';
    var HOME = '/modules/church_reports/';
    var FLASH = 'hod-cr-flash';
    var form = document.getElementById('cr-form');
    var dirty = false;

    function go(url, message) {
        dirty = false;
        try { if (message) window.sessionStorage.setItem(FLASH, message); } catch (e) { /* private mode */ }
        window.location.assign(url);
    }

    try {
        var waiting = window.sessionStorage.getItem(FLASH);
        if (waiting) {
            window.sessionStorage.removeItem(FLASH);
            HOD.toast(waiting, 'success');
        }
    } catch (e) { /* storage blocked */ }

    /* ---- New report ---- */

    HOD.actions.on('cr.kind', function (select) {
        var month = select.value === 'month';
        var year = document.getElementById('cr-year');
        document.getElementById('cr-new-form').querySelector('[data-month]').hidden = !month;
        year.value = year.getAttribute(month ? 'data-month-year' : 'data-year');   // the period just ended
    });
    HOD.actions.on('cr.open', function (button) {
        HOD.busy(button, true);
        HOD.api(API, { action: 'create', data: {
            kind: button.getAttribute('data-kind'), year: button.getAttribute('data-year'), month: button.getAttribute('data-month')
        } }).then(function (res) { go(HOME + '?id=' + res.data.id); }).catch(function () { HOD.busy(button, false); });
    });

    /* ---- A new report is written by itself, once ---- */

    var auto = document.getElementById('cr-auto');
    if (auto) {
        // Tried from this tab already and it failed: the plain words are there, so leave it.
        var tried = 'hod-cr-auto-' + auto.getAttribute('data-id') + '-' + auto.getAttribute('data-version');
        var again = false;
        try {
            again = window.sessionStorage.getItem(tried) === '1';
            window.sessionStorage.setItem(tried, '1');
        } catch (e) { /* storage blocked */ }
        if (!again) {
            auto.hidden = false;
            if (form) form.inert = true;   // nothing typed meanwhile can be lost
            var pageActions = document.querySelectorAll('[data-action="cr.write"], [data-action="cr.refresh"]');
            pageActions.forEach(function (b) { b.disabled = true; });
            HOD.api(API, { action: 'write', data: { id: auto.getAttribute('data-id'), version: auto.getAttribute('data-version'), only: '' } }).then(function () {
                go(window.location.pathname + window.location.search, 'Your report is written.');
            }).catch(function () {
                auto.hidden = true;
                if (form) form.inert = false;
                pageActions.forEach(function (b) { b.disabled = false; });
            });
        }
    }

    HOD.actions.on('cr.create', function (f) {
        var button = document.querySelector('button[form="cr-new-form"]');
        HOD.form.clearErrors(f);
        HOD.busy(button, true);
        HOD.api(API, { action: 'create', data: HOD.form.values(f) }).then(function (res) {
            go(HOME + '?id=' + res.data.id, res.data.new ? 'Report ready.' : 'This report was already started.');
        }).catch(function (err) {
            HOD.busy(button, false);
            if (err && err.field) {
                var e = {};
                e[err.field] = err.message;
                HOD.form.setErrors(f, e);
            }
        });
    });

    if (!form) return;

    /* ---- The worksheet ---- */

    var note = form.querySelector('[data-dirty]');
    function touch() {
        dirty = true;
        note.textContent = 'Not saved yet';
    }
    function mark(cell) {
        if (cell.hasAttribute('data-app')) {
            cell.classList.toggle('is-typed', cell.value.replace(/[,\s]/g, '') !== cell.getAttribute('data-app'));
        }
    }
    form.addEventListener('input', function (e) {
        touch();
        if (e.target.classList.contains('cr-cell')) mark(e.target);
    });
    form.addEventListener('change', touch);
    window.addEventListener('beforeunload', function (e) {
        if (dirty) { e.preventDefault(); e.returnValue = ''; }
    });

    // The inputs of a table as rows, for moving and pasting.
    function rowsOf(cell) {
        return Array.prototype.map.call(cell.closest('table').tBodies[0].rows, function (tr) {
            return Array.prototype.map.call(tr.cells, function (td) { return td.querySelector('.cr-cell'); });
        });
    }
    function place(rows, cell) {
        for (var r = 0; r < rows.length; r++) {
            var c = rows[r].indexOf(cell);
            if (c >= 0) return [r, c];
        }
        return null;
    }

    form.addEventListener('keydown', function (e) {
        var cell = e.target;
        if (!cell.classList || !cell.classList.contains('cr-cell') || cell.tagName === 'TEXTAREA' || e.isComposing) return;
        var step = { ArrowDown: 1, ArrowUp: -1, Enter: e.shiftKey ? -1 : 1 }[e.key];
        if (!step || (cell.type === 'date' && e.key !== 'Enter')) return;
        e.preventDefault();   // Enter moves on; it never saves by accident
        var rows = rowsOf(cell);
        var at = place(rows, cell);
        for (var r = at[0] + step; rows[r]; r += step) {
            if (rows[r][at[1]]) {
                rows[r][at[1]].focus();
                if (rows[r][at[1]].select) rows[r][at[1]].select();
                return;
            }
        }
    });

    form.addEventListener('paste', function (e) {
        var cell = e.target;
        if (!cell.classList || !cell.classList.contains('cr-cell') || cell.tagName === 'TEXTAREA') return;
        var text = (e.clipboardData || window.clipboardData).getData('text').replace(/\r/g, '').replace(/\n$/, '');
        if (!/[\t\n]/.test(text)) return;   // one value: the browser's own paste
        e.preventDefault();
        var at = place(rowsOf(cell), cell);
        var sheet = cell.closest('[data-sheet]');
        text.split('\n').forEach(function (line, i) {
            var rows = rowsOf(cell);
            if (!rows[at[0] + i] && sheet.getAttribute('data-kind') === 'list') {
                addRow(sheet.getAttribute('data-sheet'));
                rows = rowsOf(cell);
            }
            line.split('\t').forEach(function (value, j) {
                var target = (rows[at[0] + i] || [])[at[1] + j];
                if (target) {
                    target.value = value.trim();
                    mark(target);
                }
            });
        });
        touch();
    });

    function addRow(table) {
        var body = form.querySelector('[data-sheet="' + table + '"]').tBodies[0];
        body.appendChild(form.querySelector('template[data-row-for="' + table + '"]').content.cloneNode(true));
        return body.rows[body.rows.length - 1];
    }
    HOD.actions.on('cr.addRow', function (button) {
        addRow(button.getAttribute('data-table')).querySelector('.cr-cell').focus();
        touch();
    });
    HOD.actions.on('cr.removeRow', function (button) {
        var row = button.closest('tr');
        var next = row.nextElementSibling || row.previousElementSibling;
        row.remove();
        if (next) next.querySelector('.cr-cell').focus();
        touch();
    });

    function payload() {
        var out = { cover: {}, sections: {}, figures: {} };
        form.querySelectorAll('[data-cover]').forEach(function (el) { out.cover[el.getAttribute('data-cover')] = el.value; });
        form.querySelectorAll('[data-section]').forEach(function (el) {
            out.sections[el.getAttribute('data-section')] = {
                on: el.querySelector('[data-on]').checked ? '1' : '0',
                heading: el.querySelector('[data-heading]').value,
                body: el.querySelector('[data-body]').value
            };
        });
        form.querySelectorAll('[data-sheet]').forEach(function (sheet) {
            var list = sheet.getAttribute('data-kind') === 'list';
            var rows = list ? [] : {};
            Array.prototype.forEach.call(sheet.tBodies[0].rows, function (tr) {
                var row = {};
                var key = '';
                tr.querySelectorAll('.cr-cell').forEach(function (c) {
                    row[c.getAttribute('data-c')] = c.value;
                    key = c.getAttribute('data-r');
                });
                if (list) rows.push(row); else if (key) rows[key] = row;
            });
            out.figures[sheet.getAttribute('data-sheet')] = rows;
        });
        return JSON.stringify(out);
    }

    function call(action, data) {
        data.id = form.getAttribute('data-id');
        data.version = form.getAttribute('data-version');
        return HOD.api(API, { action: action, data: data }).then(function (res) {
            if (res.data && res.data.version) form.setAttribute('data-version', res.data.version);
            return res;
        });
    }
    function save() {
        return call('save', { payload: payload() }).then(function (res) {
            dirty = false;
            note.textContent = '';
            return res;
        });
    }
    // Save first when something was typed, so nothing is lost by the reload.
    function after(button, action, data) {
        HOD.busy(button, true);
        (dirty ? save() : Promise.resolve()).then(function () { return call(action, data); }).then(function (res) {
            go(window.location.pathname + window.location.search, res.message);
        }).catch(function () { HOD.busy(button, false); });
    }

    HOD.actions.on('cr.save', function () {
        var button = form.querySelector('button[type="submit"]');
        HOD.busy(button, true);
        save().then(function (res) {
            go(HOME + '?id=' + form.getAttribute('data-id'), res.message);
        }).catch(function () { HOD.busy(button, false); });
    });

    HOD.actions.on('cr.refresh', function (button) { after(button, 'refresh', {}); });

    HOD.actions.on('cr.write', function (button) {
        var only = button.getAttribute('data-only') || '';
        HOD.confirm(only ? {
            title: 'Write this section?', confirmLabel: 'Write section',
            message: 'The AI replaces the words here. It sees totals and event titles, never names.'
        } : {
            title: 'Write the words?', confirmLabel: 'Write words',
            message: 'The AI fills every section you have not written yourself. It sees totals and event titles, never names.'
        }).then(function (yes) { if (yes) after(button, 'write', { only: only }); });
    });

    HOD.actions.on('cr.delete', function (button) {
        HOD.confirm({
            title: 'Delete this report?', confirmLabel: 'Delete report', tone: 'danger',
            message: button.getAttribute('data-name') + ' goes, with everything typed into it.'
        }).then(function (yes) {
            if (!yes) return;
            HOD.busy(button, true);
            call('delete', {}).then(function (res) { go(HOME, res.message); }).catch(function () { HOD.busy(button, false); });
        });
    });
})();
