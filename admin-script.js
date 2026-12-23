jQuery(function ($) {
    'use strict';

    const T0 = tugaimcoData.i18n || {};
    function T(key, vars) {
        let s = T0[key] !== undefined ? T0[key] : key;
        if (vars) { Object.keys(vars).forEach(function (k) { s = s.split('{' + k + '}').join(String(vars[k])); }); }
        return s;
    }

    /* ---------- téma + záložky ---------- */
    const $app = $('#tugaimco_app');
    function applyTheme() {
        let th = tugaimcoData.theme;
        if (th === 'auto') { th = (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light'; }
        $app.attr('data-theme', th);
    }
    applyTheme();

    $('.tgi-tab').on('click', function () {
        const t = $(this).data('tab');
        $('.tgi-tab').removeClass('is-active'); $(this).addClass('is-active');
        $('.tgi-panel').removeClass('is-active').filter('[data-panel="' + t + '"]').addClass('is-active');
        if (t === 'backup') { bkRefresh(); }
        if (t === 'dups') { dupRefresh(); }
        try { sessionStorage.setItem('tugaimco_tab', t); } catch (e) { /* ignore */ }
    });
    try { const st = sessionStorage.getItem('tugaimco_tab'); if (st) { $('.tgi-tab[data-tab="' + st + '"]').trigger('click'); } } catch (e) { /* ignore */ }

    /* ---------- spoločné ---------- */
    function api(action, data) {
        return $.post(tugaimcoData.ajax_url, $.extend({ action: 'tugaimco_' + action, nonce: tugaimcoData.nonce }, data || {}));
    }
    function errText(res) {
        return (res && res.data && res.data.msg) ? res.data.msg : (res && typeof res.data === 'string' ? res.data : T('unknown_err'));
    }
    function fmtBytes(n) {
        if (n === null || n === undefined) { return T('unknown'); }
        const u = ['B', 'KB', 'MB', 'GB', 'TB'];
        let i = 0;
        while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
        return n.toFixed(i ? 1 : 0) + ' ' + u[i];
    }
    function logTo($log, text, cls) {
        const time = new Date().toLocaleTimeString();
        const color = { ok: 'var(--log-text)', warn: '#f0b849', err: '#ff7b6e' }[cls] || 'var(--log-text)';
        $log.append($('<div>').css('color', color).text('[' + time + '] ' + text));
        const buf = $log.data('buf') || []; buf.push('[' + time + '] ' + text); if (buf.length > 20000) { buf.shift(); } $log.data('buf', buf);
        while ($log.children().length > 600) { $log.children().first().remove(); }
        $log[0].scrollTop = $log[0].scrollHeight;
    }

    function saveLog($log, name) {
        const blob = new Blob([($log.data('buf') || []).join('\n') + '\n'], { type: 'text/plain;charset=utf-8' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob); a.download = name + '-' + new Date().toISOString().replace(/[:.]/g, '-') + '.log';
        document.body.appendChild(a); a.click(); document.body.removeChild(a);
        setTimeout(function () { URL.revokeObjectURL(a.href); }, 2000);
    }
    $('#tugaimco_savelog').on('click', function () { saveLog($('#tugaimco_log'), 'tugak-konverzia'); });
    $('#tugaimco_bk_savelog').on('click', function () { saveLog($('#tugaimco_bk_log'), 'tugak-zaloha'); });


    /* ---------- vlastné okno (nahrádza confirm/prompt; v dizajne pluginu, ovládateľné klávesnicou) ---------- */
    /**
     * tgiModal({ title, text, danger, input:{value}, typed:'SLOVO', buttons:[{label, kind, value}] }) -> Promise
     * Zruší sa (null) cez Späť, Escape alebo klik mimo okna. Bez `buttons` sú to Späť a Potvrdiť.
     * Pri `input` sa vráti zadaný text, pri `typed` je Potvrdiť aktívne až po napísaní presného slova.
     */
    function tgiModal(o) {
        return new Promise(function (resolve) {
            const prev = document.activeElement;
            const id = 'tugaimco_m' + Date.now();
            // pripojené k <body> (nad bočným menu a lištou WordPressu), téma pluginu sa prenesie atribútom data-theme
            const $ov = $('<div class="tgi-app tgi-modal">').attr('data-theme', $app.attr('data-theme'));
            const $box = $('<div class="tgi-modal-box" tabindex="-1">').attr('role', 'dialog').attr('aria-modal', 'true').attr('aria-labelledby', id + 't').attr('aria-describedby', id + 'd');
            $box.append($('<h3 class="tgi-modal-title">').attr('id', id + 't').text(o.title || ''));
            $box.append($('<p class="tgi-modal-text">').attr('id', id + 'd').text(o.text || ''));
            let $in = null;
            if (o.input || o.typed) {
                $in = $('<input type="text" class="tgi-modal-input" autocomplete="off" spellcheck="false">').attr('aria-labelledby', id + 'd').val(o.input ? (o.input.value || '') : '');
                $box.append($in);
            }
            const btns = o.buttons || [{ label: T('m_back'), value: null }, { label: T('m_ok'), kind: o.danger ? 'danger' : 'primary', value: true }];
            const $actions = $('<div class="tgi-modal-actions">');
            const $btn = [];
            let done = false;
            function close(v) {
                if (done) { return; }
                done = true;
                $(document).off('keydown.tgimodal');
                $ov.remove();
                $('body').removeClass('tgi-modal-open');
                if (prev && prev.focus) { try { prev.focus(); } catch (e) { /* ignore */ } }
                resolve(v === undefined ? null : v);
            }
            btns.forEach(function (b) {
                const $b = $('<button type="button" class="tgi-btn">').addClass(b.kind || '').text(b.label).on('click', function () {
                    if (b.value === true && $in) { close(o.input ? $in.val() : $in.val()); return; }
                    close(b.value);
                });
                $btn.push($b);
                $actions.append($b);
            });
            $box.append($actions);
            $ov.append($box);
            $ov.on('mousedown', function (e) { if (e.target === $ov[0]) { close(null); } });
            const $ok = $btn[btns.length - 1];
            if (o.typed) {
                $ok.prop('disabled', true);
                $in.on('input', function () { $ok.prop('disabled', $in.val().trim() !== o.typed); });
            }
            $(document).on('keydown.tgimodal', function (e) {
                if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(null); return; }
                if (e.key === 'Enter' && $in && $in.is(':focus') && !$ok.prop('disabled')) { e.preventDefault(); $ok.trigger('click'); return; }
                if (e.key === 'Tab') {
                    const f = $box.find('input, button').filter(':not(:disabled)').toArray();
                    if (!f.length) { e.preventDefault(); return; }
                    const i = f.indexOf(document.activeElement);
                    e.preventDefault();
                    f[(i + (e.shiftKey ? f.length - 1 : 1)) % f.length].focus();
                }
            });
            $('body').append($ov).addClass('tgi-modal-open');
            // pri nebezpečnej akcii je predvolene vybraté bezpečné tlačidlo (Späť)
            const first = $in ? $in : (o.danger ? $btn[0] : $ok);
            first.trigger('focus');
        });
    }

    /* =====================  KONVERZIA  ===================== */
    let jobId = null, running = false, stopFlag = false;
    let dupRunning = false, dupStop = false, dupMerged = 0, dupLastBackup = 0;
    let bkJob = null, bkRunning = false, bkEst = 0, bkInflight = false;
    const log = function (t, c) { logTo($('#tugaimco_log'), t, c); };

    function settings() {
        return {
            max_width: $('#tugaimco_max_width').val(),
            max_height: $('#tugaimco_max_height').val(),
            quality: $('#tugaimco_quality').val(),
            only_attached: $('#tugaimco_only_attached').is(':checked') ? 'true' : 'false',
            force_webp: $('#tugaimco_force_webp').is(':checked') ? 'true' : 'false',
            mode: $('input[name="tugaimco_cleanup_mode"]:checked').val()
        };
    }

    function setRunning(on) {
        running = on;
        $('#tugaimco_progress_wrap').show();
        $('#tugaimco_start_btn, #tugaimco_analyze_btn, #tugaimco_resume_btn, #tugaimco_rollback_btn, #tugaimco_purge_btn, #tugaimco_finalize_btn, #tugaimco_bk_btn, #tugaimco_dup_scan_btn, #tugaimco_dup_merge_btn, #tugaimco_dup_undo_btn, #tugaimco_dup_purge_btn').prop('disabled', on);
        $('#tugaimco_cancel_btn').toggle(on).prop('disabled', false);
        if (on) { $('#tugaimco_cancel_job_btn').hide(); }
    }

    function chip(num, label, cls) {
        return $('<div>').addClass('tgi-chip ' + (cls || '')).append($('<b>').text(num)).append($('<span>').text(label));
    }

    function renderStatus(d) {
        const $b = $('#tugaimco_status_box').empty();
        if (!d.webp) { $b.append($('<div>').addClass('tgi-line bad').text(T('st_nowebp'))); }
        $b.append(chip(d.candidates, T('st_pending') + ' (' + T('st_images') + ')'));
        $b.append(chip(fmtBytes(d.free), T('st_free')));
        if (d.converted || d.converting) { $b.append($('<div>').addClass('tgi-line warn').text(T('st_inprogress', { n: d.converted + d.converting }))); }
        if (d.kept) { $b.append($('<div>').addClass('tgi-line').text(T('st_kept', { n: d.kept }))); $b.append($('<div>').addClass('tgi-line warn').text(T('st_kept_note'))); }
        if (d.cleaned) { $b.append($('<div>').addClass('tgi-line').text(T('st_cleaned', { n: d.cleaned }))); }
        if (d.legacy) { $b.append($('<div>').addClass('tgi-line warn').text(T('st_legacy', { n: d.legacy }))); }
        if (d.job) { $b.append($('<div>').addClass('tgi-line warn').text(T('st_job', { a: d.job.type, b: T('ph_' + d.job.phase), c: d.job.age }))); }
        if (d.paths && d.paths.backup) { $('#tugaimco_backup_path').text(d.paths.backup); }

        jobId = d.job ? d.job.id : null;
        const blocked = running || bkRunning;
        $('#tugaimco_resume_btn').toggle(!!d.job && !blocked);
        $('#tugaimco_cancel_job_btn').toggle(!!d.job && !blocked);
        $('#tugaimco_rollback_btn').toggle((d.converted + d.converting + d.cleaned + d.kept) > 0 && !blocked);
        $('#tugaimco_finalize_btn').toggle(d.kept > 0 && !d.converted && !d.converting && !blocked);
        $('#tugaimco_purge_btn').toggle(d.cleaned > 0 && !d.converted && !d.converting && !blocked);
        $('#tugaimco_start_btn').prop('disabled', !d.webp || blocked);
        $('#tugaimco_dup_resume, #tugaimco_dup_cancel_job').toggle(!!d.job && !blocked && !dupRunning);
    }

    function refresh() {
        return api('preflight', { only_attached: settings().only_attached }).done(function (res) {
            if (res.success) { renderStatus(res.data); }
        });
    }

    function progress(pct, phase, stats) {
        $('#tugaimco_progress_bar').css('width', Math.max(0, Math.min(100, pct)) + '%');
        let t = T('ph_' + phase) + ' – ' + pct + '%';
        if (stats) { t += ' (' + T('prog_stats', { a: stats.ok, b: stats.skipped, c: stats.failed }) + ')'; }
        $('#tugaimco_status_text').text(t);
    }

    function finish(msg, cls) {
        setRunning(false);
        if (msg) { log(msg, cls); }
        refresh();
    }

    function tick(fails) {
        if (stopFlag) { finish(T('l_paused'), 'warn'); return; }
        api('step', { job_id: jobId }).done(function (res) {
            if (!res.success) {
                finish(errText(res), 'err');
                if (res.data && res.data.gone) { jobId = null; }
                return;
            }
            const d = res.data;
            (d.msgs || []).forEach(function (m) { log(m[0], m[1]); });
            progress(d.pct, d.phase, d.stats);
            if (d.done) { $('#tugaimco_progress_bar').css('width', '100%'); finish(null); return; }
            setTimeout(function () { tick(0); }, d.delay_ms || 300);
        }).fail(function () {
            if (fails < 5) {
                log(T('l_retry', { a: fails + 1, b: 5 }), 'warn');
                setTimeout(function () { tick(fails + 1); }, 3000 * (fails + 1));
            } else {
                finish(T('l_noserver'), 'err');
            }
        });
    }

    function runLoop() { stopFlag = false; setRunning(true); tick(0); }

    function cancelJob() {
        return api('cancel').done(function (res) {
            if (res.success) { jobId = null; log(T('l_job_cancelled'), 'warn'); } else { log(errText(res), 'err'); }
        }).fail(function () { log(T('l_noserver'), 'err'); }).always(refresh);
    }

    /** Existuje rozpracovaná úloha: pokračovať v nej, alebo ju zrušiť a ísť ďalej (next). */
    function jobChoice(next) {
        tgiModal({
            title: T('t_job'), text: T('c_job_exists'),
            buttons: [
                { label: T('m_back'), value: null },
                { label: T('btn_job_restart'), value: 'restart' },
                { label: T('btn_job_resume'), kind: 'primary', value: 'resume' }
            ]
        }).then(function (v) {
            if (v === 'resume') { if (jobId) { log(T('l_resume')); runLoop(); } }
            else if (v === 'restart') { cancelJob().always(function () { next(); }); }
        });
    }

    function startJob(type, extra) {
        $('#tugaimco_log').empty();
        $('#tugaimco_progress_bar').css('width', '0%');
        setRunning(true);
        $('#tugaimco_status_text').text(T('starting'));
        api('start', $.extend({ type: type }, settings(), extra || {})).done(function (res) {
            if (!res.success) {
                if (res.data && res.data.job) {
                    // blokuje ju rozpracovaná úloha: ponúknuť pokračovanie alebo zrušenie, nie slepú uličku
                    finish(null);
                    refresh().always(function () { jobChoice(function () { startJob(type, extra); }); });
                    return;
                }
                finish(errText(res), 'err');
                return;
            }
            jobId = res.data.job_id;
            log(T('l_job_started', { a: type, b: res.data.total }));
            runLoop();
        }).fail(function () { finish(T('l_startfail'), 'err'); });
    }

    $('#tugaimco_analyze_btn').on('click', function (e) {
        e.preventDefault();
        const $b = $(this).prop('disabled', true);
        $('#tugaimco_progress_wrap').show();
        log(T('l_analyzing'));
        api('analyze', settings()).done(function (res) {
            if (res.success) { (res.data.msgs || []).forEach(function (m) { log(m[0], m[1]); }); log(T('l_analysis')); }
            else { log(errText(res), 'err'); }
        }).fail(function () { log(T('l_noserver'), 'err'); }).always(function () { $b.prop('disabled', false); refresh(); });
    });
    $('#tugaimco_start_btn').on('click', function (e) {
        e.preventDefault();
        const s = settings();
        const go = function () {
            tgiModal({ title: T('t_start'), text: T('c_start') }).then(function (ok) {
                if (!ok) { return; }
                if (s.mode === 'delete') {
                    tgiModal({ title: T('t_delete'), text: T('c_delete'), typed: T('c_delete_word'), danger: true }).then(function (v) {
                        if (v) { startJob('convert', { confirm_delete: 'yes' }); }
                    });
                } else { startJob('convert', {}); }
            });
        };
        if (jobId && !running) { jobChoice(go); } else { go(); }
    });
    $('#tugaimco_resume_btn').on('click', function (e) {
        e.preventDefault();
        if (!jobId) { return; }
        log(T('l_resume'));
        runLoop();
    });
    $('#tugaimco_cancel_btn').on('click', function (e) {
        e.preventDefault();
        stopFlag = true;
        $(this).prop('disabled', true);
        log(T('l_stopping'), 'warn');
    });
    $('#tugaimco_cancel_job_btn').on('click', function (e) {
        e.preventDefault();
        tgiModal({ title: T('t_cancel_job'), text: T('c_cancel_job') }).then(function (ok) { if (ok) { cancelJob(); } });
    });
    $('#tugaimco_rollback_btn').on('click', function (e) {
        e.preventDefault();
        tgiModal({ title: T('t_rollback'), text: T('c_rollback') }).then(function (ok) { if (ok) { startJob('rollback'); } });
    });
    $('#tugaimco_finalize_btn').on('click', function (e) {
        e.preventDefault();
        tgiModal({ title: T('t_finalize'), text: T('c_finalize') }).then(function (ok) { if (ok) { startJob('finalize'); } });
    });
    $('#tugaimco_purge_btn').on('click', function (e) {
        e.preventDefault();
        tgiModal({ title: T('t_purge'), text: T('c_purge'), danger: true }).then(function (ok) { if (ok) { startJob('purge'); } });
    });


    /* =====================  DUPLICATES  ===================== */
    const dlog = function (t, c) { logTo($('#tugaimco_dup_log'), t, c); };
    $('#tugaimco_dup_savelog').on('click', function () { saveLog($('#tugaimco_dup_log'), 'tugak-duplicates'); });

    function dupSetRunning(on) {
        dupRunning = on;
        $('#tugaimco_dup_progress').show();
        $('#tugaimco_dup_scan_btn, #tugaimco_dup_merge_btn, #tugaimco_dup_undo_btn, #tugaimco_dup_purge_btn, #tugaimco_dup_resume, #tugaimco_dup_cancel_job, #tugaimco_start_btn, #tugaimco_resume_btn, #tugaimco_rollback_btn, #tugaimco_purge_btn, #tugaimco_finalize_btn, #tugaimco_bk_btn').prop('disabled', on);
        $('#tugaimco_dup_stop').toggle(on).prop('disabled', false);
    }
    function dupFinish(msg, cls) {
        dupSetRunning(false);
        if (msg) { dlog(msg, cls); }
        refresh(); dupRefresh();
    }
    function dupTick(fails) {
        if (dupStop) { dupFinish(T('l_paused'), 'warn'); return; }
        api('step', { job_id: jobId }).done(function (res) {
            if (!res.success) { dupFinish(errText(res), 'err'); if (res.data && res.data.gone) { jobId = null; } return; }
            const d = res.data;
            (d.msgs || []).forEach(function (m) { dlog(m[0], m[1]); });
            $('#tugaimco_dup_bar').css('width', Math.max(0, Math.min(100, d.pct)) + '%');
            $('#tugaimco_dup_status').text(T('ph_' + d.phase) + ' – ' + d.pct + '%');
            if (d.done) { $('#tugaimco_dup_bar').css('width', '100%'); dupFinish(null); return; }
            setTimeout(function () { dupTick(0); }, d.delay_ms || 300);
        }).fail(function () {
            if (fails < 5) { dlog(T('l_retry', { a: fails + 1, b: 5 }), 'warn'); setTimeout(function () { dupTick(fails + 1); }, 3000 * (fails + 1)); }
            else { dupFinish(T('l_noserver'), 'err'); }
        });
    }
    function dupLoop() { dupStop = false; dupSetRunning(true); dupTick(0); }
    function dupStart(type, extra) {
        $('#tugaimco_dup_log').empty(); $('#tugaimco_dup_bar').css('width', '0%');
        dupSetRunning(true); $('#tugaimco_dup_status').text(T('starting'));
        api('start', $.extend({ type: type }, extra || {})).done(function (res) {
            if (!res.success) {
                dupFinish(errText(res), 'err');
                return;
            }
            jobId = res.data.job_id;
            dlog(T('l_job_started', { a: type, b: res.data.total }));
            dupLoop();
        }).fail(function () { dupFinish(T('l_startfail'), 'err'); });
    }
    function dupRender(d) {
        dupMerged = d.merged || 0;
        dupLastBackup = d.last_backup || 0;
        $('#tugaimco_dup_undo_btn, #tugaimco_dup_purge_btn').toggle(dupMerged > 0 && !dupRunning);
        $('#tugaimco_dup_info').text(d.time ? T('dup_last', { t: new Date(d.time * 1000).toLocaleString(), n: d.images }) + (dupMerged ? ' ' + T('dup_merged', { n: dupMerged }) : '') : (dupMerged ? T('dup_merged', { n: dupMerged }) : ''));
        const $l = $('#tugaimco_dup_list').empty();
        if (!d.time) { $l.append($('<em>').text(T('dup_empty'))); $('#tugaimco_dup_merge_btn').prop('disabled', true); return; }
        if (!d.groups.length) { $l.append($('<em>').text(T('dup_none'))); $('#tugaimco_dup_merge_btn').prop('disabled', true); return; }
        [['exact', 'dup_k_exact', 'dup_k_exact_d'], ['pair', 'dup_k_pair', 'dup_k_pair_d'], ['similar', 'dup_k_similar', 'dup_k_similar_d']].forEach(function (k) {
            const gs = d.groups.filter(function (g) { return g.kind === k[0]; });
            if (!gs.length) { return; }
            $l.append($('<div class="tgi-dup-kind">').append($('<h3>').text(T(k[1]) + ' (' + gs.length + ')')).append($('<p class="tgi-muted">').text(T(k[2]))));
            gs.forEach(function (g) {
                const $ul = $('<ul>');
                g.ids.forEach(function (id) {
                    const keep = String(id) === String(g.canon);
                    $ul.append($('<li>').toggleClass('keep', keep).text('#' + id + ' – ' + g.files[id] + ' (' + (keep ? T('dup_keep') : T('dup_remove')) + ')'));
                });
                const $cb = $('<input type="checkbox" class="tgi-dup-cb">').attr('data-key', g.key).prop('checked', g.kind === 'exact');
                $l.append($('<div class="tgi-dup-group">').append($cb).append($('<div>').append($ul).append($('<small class="tgi-muted">').text(T('dup_frees', { s: fmtBytes(g.save) })))));
            });
        });
        $('#tugaimco_dup_merge_btn').prop('disabled', dupRunning);
    }
    function dupRefresh() {
        return api('dup_report').done(function (res) { if (res.success) { dupRender(res.data); } });
    }
    $('#tugaimco_dup_scan_btn').on('click', function (e) { e.preventDefault(); dupStart('dscan'); });
    $('#tugaimco_dup_merge_btn').on('click', function (e) {
        e.preventDefault();
        const keys = $('.tgi-dup-cb:checked').map(function () { return $(this).attr('data-key'); }).get();
        if (!keys.length) { $('#tugaimco_dup_progress').show(); dlog(T('dup_nosel'), 'warn'); return; }
        const fresh = dupLastBackup && (Date.now() / 1000 - dupLastBackup) < 86400;
        const note = dupLastBackup ? T('dup_bk_last', { t: new Date(dupLastBackup * 1000).toLocaleString() }) : T('dup_bk_none');
        const go = function () { dupStart('merge', { groups: JSON.stringify(keys) }); };
        if (fresh) {
            tgiModal({ title: T('t_dmerge'), text: T('c_dmerge') + ' ' + note }).then(function (ok) { if (ok) { go(); } });
        } else {
            tgiModal({
                title: T('t_dmerge'), text: T('c_dmerge') + ' ' + note,
                buttons: [
                    { label: T('m_back'), value: null },
                    { label: T('dup_merge_anyway'), value: 'go' },
                    { label: T('dup_bk_first'), kind: 'primary', value: 'bk' }
                ]
            }).then(function (v) {
                if (v === 'go') { go(); }
                else if (v === 'bk') { $('.tgi-tab[data-tab="backup"]').trigger('click'); $('#tugaimco_bk_db_btn').trigger('click'); }
            });
        }
    });
    $('#tugaimco_dup_undo_btn').on('click', function (e) {
        e.preventDefault();
        tgiModal({ title: T('t_dundo'), text: T('c_dundo') }).then(function (ok) { if (ok) { dupStart('unmerge'); } });
    });
    $('#tugaimco_dup_purge_btn').on('click', function (e) {
        e.preventDefault();
        tgiModal({ title: T('t_dpurge'), text: T('c_dpurge'), danger: true }).then(function (ok) { if (ok) { dupStart('mpurge'); } });
    });
    $('#tugaimco_dup_resume').on('click', function (e) { e.preventDefault(); if (jobId) { dlog(T('l_resume')); $('#tugaimco_dup_progress').show(); dupLoop(); } });
    $('#tugaimco_dup_stop').on('click', function (e) { e.preventDefault(); dupStop = true; $(this).prop('disabled', true); dlog(T('l_stopping'), 'warn'); });
    $('#tugaimco_dup_cancel_job').on('click', function (e) {
        e.preventDefault();
        tgiModal({ title: T('t_cancel_job'), text: T('c_cancel_job') }).then(function (ok) { if (ok) { cancelJob().always(dupRefresh); } });
    });

    /* =====================  ZÁLOHY  ===================== */
    const bkLog = function (t, c) { logTo($('#tugaimco_bk_log'), t, c); };

    function bkSetRunning(on) {
        bkRunning = on;
        $('#tugaimco_bk_progress').show();
        $('#tugaimco_bk_btn, #tugaimco_bk_db_btn, #tugaimco_start_btn, #tugaimco_resume_btn, #tugaimco_rollback_btn, #tugaimco_purge_btn, #tugaimco_finalize_btn').prop('disabled', on);
        $('#tugaimco_bk_resume').hide();
        $('#tugaimco_bk_cancel').toggle(on);
    }

    function bkRender(d) {
        bkEst = d.estimate;
        $('#tugaimco_bk_dir').text(d.dir);
        bkJob = d.job ? d.job.id : null;
        $('#tugaimco_bk_resume').toggle(!!d.job && !bkRunning);
        $('#tugaimco_bk_cancel').toggle(!!d.job);
        const $l = $('#tugaimco_bk_list').empty();
        if (!d.exports.length) { $l.append($('<em>').text(T('bk_empty'))); return; }
        const $t = $('<table class="tgi-table">');
        $t.append($('<tr>').append($('<th>').text(T('bk_col_date')), $('<th>').text(T('bk_col_size')), $('<th>').text(T('bk_col_content')), $('<th>')));
        d.exports.forEach(function (e) {
            const $links = $('<span>');
            for (let i = 0; i < (e.parts || 1); i++) {
                const url = tugaimcoData.ajax_url + '?action=tugaimco_bk_download&id=' + encodeURIComponent(e.id) + '&part=' + i + '&nonce=' + encodeURIComponent(tugaimcoData.nonce);
                $links.append($('<a class="tgi-btn small primary">').attr('href', url).attr('title', fmtBytes((e.psizes || [])[i] || e.size)).text(T('bk_download') + (e.parts > 1 ? ' ' + (i + 1) + '/' + e.parts : '')), ' ');
            }
            if (e.parts > 1) {
                const $all = $('<button type="button" class="tgi-btn small">').attr('title', fmtBytes(e.size)).text(T('bk_dl_all')).on('click', function () {
                    const $b = $(this).prop('disabled', true);
                    let n = 0;
                    (function next() {
                        if (n >= e.parts) { $b.prop('disabled', false); return; }
                        const u = tugaimcoData.ajax_url + '?action=tugaimco_bk_download&id=' + encodeURIComponent(e.id) + '&part=' + n + '&nonce=' + encodeURIComponent(tugaimcoData.nonce);
                        $('<iframe style="display:none">').attr('src', u).appendTo('body').each(function () { const f = this; setTimeout(function () { $(f).remove(); }, 60000); });
                        n++;
                        setTimeout(next, 2500);
                    })();
                });
                $links.append($all, ' ');
            }
            const $del = $('<button type="button" class="tgi-btn small danger">').text(T('bk_delete')).on('click', function () {
                tgiModal({ title: T('t_bk_delete'), text: T('bk_delete_c'), danger: true }).then(function (ok) {
                    if (ok) { api('bk_delete', { id: e.id }).always(bkRefresh); }
                });
            });
            $t.append($('<tr>').append(
                $('<td>').text(new Date(e.created * 1000).toLocaleString()),
                $('<td>').text(fmtBytes(e.size)),
                $('<td>').text(e.dbonly ? T('bk_content_db') : T('bk_content', { n: e.files })).append(e.hasdb ? $('<div class="tgi-muted">').text(T('bk_hasdb')) : ''),
                $('<td class="tgi-right">').append($links, $del)
            ));
        });
        $l.append($t);
    }

    function bkRefresh() {
        return api('bk_info').done(function (res) { if (res.success) { bkRender(res.data); } });
    }

    let liveT = null, liveStart = 0, liveInfo = '';
    function liveEl() {
        let $l = $('#tugaimco_bk_live');
        if (!$l.length) { $l = $('<div id="tugaimco_bk_live" class="tgi-live"></div>').appendTo('#tugaimco_bk_log'); }
        return $l;
    }
    function liveRender() {
        const s = Math.floor((Date.now() - liveStart) / 1000);
        const $l = liveEl();
        $l.empty().append($('<span class="tgi-dots"></span>').text('● ● ●')).append(document.createTextNode(' ' + s + ' s' + (liveInfo ? ' · ' + liveInfo : '')));
        const el = $('#tugaimco_bk_log')[0]; if (el) { el.scrollTop = el.scrollHeight; }
    }
    function liveStartTimer() { liveStart = Date.now(); clearInterval(liveT); liveRender(); liveT = setInterval(liveRender, 1000); }
    function liveStop() { clearInterval(liveT); liveT = null; $('#tugaimco_bk_live').remove(); }

    function bkProgress(pct, phase) {
        $('#tugaimco_bk_bar').css('width', Math.max(0, Math.min(100, pct)) + '%');
        $('#tugaimco_bk_text').text(T('bk_ph_' + phase) + ' – ' + pct + '%');
    }

    function bkFinish(msg, cls) {
        liveStop(); liveInfo = '';
        bkSetRunning(false);
        $('#tugaimco_start_btn').prop('disabled', false);
        if (msg) { bkLog(msg, cls); }
        bkRefresh();
    }

    function bkTick(fails) {
        if (!bkRunning) { return; }
        bkInflight = true;
        liveStartTimer();
        api('bk_step', { job_id: bkJob }).always(function () { bkInflight = false; }).done(function (res) {
            if (!res.success) { liveStop(); bkFinish(errText(res), 'err'); if (res.data && res.data.gone) { bkJob = null; } return; }
            const d = res.data;
            liveStop();
            (d.msgs || []).forEach(function (m) { bkLog(m[0], m[1]); });
            if (d.live && d.live.cur) { bkLog(d.live.added + '/' + d.live.files + ' · ' + d.live.cur + ' · ' + d.live.mb + ' MB / ' + (d.live.ms / 1000).toFixed(1) + ' s'); liveInfo = d.live.added + '/' + d.live.files + ' · ' + d.live.cur + ' · ' + d.live.mb + ' MB / ' + (d.live.ms / 1000).toFixed(1) + ' s'; } else { liveInfo = ''; }
            if (d.done) { $('#tugaimco_bk_bar').css('width', '100%'); $('#tugaimco_bk_text').text(T('bk_done')); bkFinish(null); return; }
            bkProgress(d.pct, d.phase);
            setTimeout(function () { bkTick(0); }, d.delay_ms || 300);
        }).fail(function () {
            liveStop();
            if (fails < 5) {
                bkLog(T('l_retry', { a: fails + 1, b: 5 }), 'warn');
                setTimeout(function () { bkTick(fails + 1); }, 3000 * (fails + 1));
            } else { bkFinish(T('l_noserver'), 'err'); }
        });
    }

    $('#tugaimco_bk_rename').on('click', function (e) {
        e.preventDefault();
        if (bkRunning) { $('#tugaimco_bk_name_msg').text(T('bk_name_locked')); return; }
        tgiModal({ title: T('t_bk_name'), text: T('bk_name_prompt'), input: { value: '' } }).then(function (v) {
            if (v === null) { return; }
            api('bk_setname', { name: v }).done(function (res) {
                if (res.success) { $('#tugaimco_bk_dir').text(res.data.dir); $('#tugaimco_bk_name_msg').text(''); }
                else { $('#tugaimco_bk_name_msg').text(errText(res)); }
            }).fail(function () { $('#tugaimco_bk_name_msg').text(T('s_err')); });
        });
    });

    function bkStartRun() {
            $('#tugaimco_bk_log').empty();
            $('#tugaimco_bk_bar').css('width', '0%');
            $('#tugaimco_bk_text').text(T('starting'));
            bkSetRunning(true);
            api('bk_start').done(function (res) {
                if (!res.success) { bkFinish(errText(res), 'err'); return; }
                bkJob = res.data.job_id;
                bkTick(0);
            }).fail(function () { bkFinish(T('l_startfail'), 'err'); });
    }
    $('#tugaimco_bk_btn').on('click', function (e) {
        e.preventDefault();
        tgiModal({ title: T('t_bk'), text: T('bk_confirm', { a: bkEst }) }).then(function (ok) { if (ok) { bkStartRun(); } });
    });
    $('#tugaimco_bk_db_btn').on('click', function (e) {
        e.preventDefault();
        tgiModal({ title: T('t_bk_db'), text: T('bk_db_confirm') }).then(function (ok) {
            // the server streams the file as an attachment: the page stays where it is
            if (ok) { window.location.href = tugaimcoData.ajax_url + '?action=tugaimco_bk_db&nonce=' + encodeURIComponent(tugaimcoData.nonce); }
        });
    });
    $('#tugaimco_bk_resume').on('click', function (e) {
        e.preventDefault();
        if (!bkJob) { return; }
        bkSetRunning(true);
        bkLog(T('l_resume'));
        bkTick(0);
    });
    $('#tugaimco_bk_cancel').on('click', function (e) {
        e.preventDefault();
        bkRunning = false; // žiadny ďalší krok sa nespustí; server pri zrušení počká na dobeh rozbehnutého kroku
        $(this).prop('disabled', true);
        function doCancel(tries) {
            if (bkInflight && tries < 40) { setTimeout(function () { doCancel(tries + 1); }, 300); return; }
            api('bk_cancel').always(function (res) {
                bkSetRunning(false);
                $('#tugaimco_bk_cancel').prop('disabled', false);
                bkLog(res && res.data && res.data.msg ? res.data.msg : '', 'warn');
                bkRefresh();
            });
        }
        doCancel(0);
    });

    /* =====================  NASTAVENIA  ===================== */
    $('#tugaimco_set_save, #tugaimco_data_save').on('click', function (e) {
        e.preventDefault();
        const $m = $(this).next().text('');
        api('save_settings', { lang: $('#tugaimco_set_lang').val(), theme: $('#tugaimco_set_theme').val(), intensity: $('#tugaimco_set_int').val(), part_mb: $('#tugaimco_set_part').val(), purge: $('#tugaimco_set_purge').is(':checked') ? '1' : '0' }).done(function (res) {
            if (res.success) { tugaimcoData.theme = res.data && res.data.theme ? res.data.theme : tugaimcoData.theme; applyTheme(); try { sessionStorage.setItem('tugaimco_tab', 'settings'); } catch (x) { /* ignore */ }
                if (running || bkRunning) { $m.text(T('s_saved') + ' ' + T('s_reload')); } else { $m.text(T('s_saved')); setTimeout(function () { const u = location.href.replace(/([?&])tugaimco_r=\d+&?/, '$1').replace(/[?&]$/, ''); location.href = u + (u.indexOf('?') < 0 ? '?' : '&') + 'tugaimco_r=' + Date.now(); }, 400); } }
            else { $m.text(errText(res)); }
        }).fail(function () { $m.text(T('s_err')); });
    });

    $(window).on('beforeunload', function () {
        if (running || bkRunning) { return T('leave_warn'); }
    });

    refresh();
});
