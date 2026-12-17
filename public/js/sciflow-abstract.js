/**
 * SciFlow — structured abstract form.
 * Strings come from wp_localize_script('sciflow-abstract', 'sciflowAbstract').
 */
(function ($) {
    'use strict';

    var cfg = window.sciflowAbstract || { strings: {} };
    var S = cfg.strings || {};
    var SECTIONS = ['introducao', 'metodologia', 'resultados', 'conclusoes'];

    function t(key, fallback) {
        return S[key] || fallback || key;
    }
    function fmt(str) {
        var args = Array.prototype.slice.call(arguments, 1);
        var i = 0;
        return String(str).replace(/%(\d+\$)?[sd]/g, function (m, pos) {
            var idx = pos ? parseInt(pos, 10) - 1 : i++;
            return args[idx] !== undefined ? args[idx] : m;
        });
    }
    function esc(v) {
        return String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    function escTitle(v) {
        return esc(v).replace(/&lt;(\/?)(i|em)&gt;/gi, '<$1$2>');
    }
    function plain(html) {
        var div = document.createElement('div');
        div.innerHTML = html || '';
        return (div.textContent || '').replace(/[\s ]+/g, ' ').trim();
    }
    function number(n) {
        try { return n.toLocaleString(cfg.locale || undefined); } catch (e) { return String(n); }
    }

    var $root = $('#sf-abstract');
    if (!$root.length) {
        return;
    }
    var MIN = parseInt($root.data('min'), 10) || 0;
    var MAX = parseInt($root.data('max'), 10) || 0;
    var TITLE_MAX = parseInt($root.data('title-max'), 10) || 180;
    var MAX_AUTHORS = parseInt($root.data('max-authors'), 10) || 8;
    var $form = $('#sf-abstract-form');

    // ─── Sections ───

    function editor(key) {
        return (window.tinymce && tinymce.get('sciflow_section_' + key)) || null;
    }
    function sectionHtml(key) {
        var ed = editor(key);
        return ed ? ed.getContent() : ($('#sciflow_section_' + key).val() || '');
    }
    function sectionChars(key) {
        return plain(sectionHtml(key)).length;
    }

    function updateCounters() {
        var total = 0;
        SECTIONS.forEach(function (key) {
            var n = sectionChars(key);
            total += n;
            $('.sf-section[data-section="' + key + '"] [data-section-count]').text(number(n));
        });
        $('#sf-total-count').text(number(total));
        var pct = MAX ? Math.min(100, Math.round(total / MAX * 100)) : 0;
        var $wrap = $('#sf-total').removeClass('is-short is-ok is-over');
        var state = '';
        if (total > MAX) {
            $wrap.addClass('is-over');
            state = fmt(t('over', 'Excedeu %s caracteres'), number(total - MAX));
        } else if (total >= MIN) {
            $wrap.addClass('is-ok');
            state = t('ok', 'Dentro do limite');
        } else {
            $wrap.addClass('is-short');
            state = fmt(t('short', 'Faltam %s caracteres'), number(MIN - total));
        }
        $('#sf-total-fill').css('width', pct + '%');
        $('#sf-total-state').text(state);

        var title = plain($('#sf-title').val());
        var $tc = $('#sf-title-counter').toggleClass('is-over', title.length > TITLE_MAX);
        $tc.find('[data-count]').text(title.length);
        return total;
    }

    $(document).on('sciflow-section-change', updateCounters);
    $('#sf-title').on('input change', updateCounters);
    $(window).on('load', updateCounters);
    setTimeout(updateCounters, 800);

    // Title italic helper.
    $('#sf-title').on('paste', function (e) {
        var data = (e.originalEvent.clipboardData || window.clipboardData);
        if (!data) { return; }
        e.preventDefault();
        var text = data.getData('text').replace(/[\r\n]+/g, ' ').trim();
        var el = this, s = el.selectionStart, en = el.selectionEnd;
        el.value = el.value.slice(0, s) + text + el.value.slice(en);
        el.setSelectionRange(s + text.length, s + text.length);
        updateCounters();
    });
    $('#sf-title-italic').on('click', function () {
        var el = document.getElementById('sf-title');
        var s = el.selectionStart, e = el.selectionEnd;
        var sel = el.value.substring(s, e);
        if (!sel) {
            window.alert(t('select_italic', 'Selecione o texto que deve ficar em itálico.'));
            return;
        }
        var wrapped = /^<i>.*<\/i>$/.test(sel) ? sel.slice(3, -4) : '<i>' + sel + '</i>';
        el.value = el.value.slice(0, s) + wrapped + el.value.slice(e);
        el.focus();
        el.setSelectionRange(s, s + wrapped.length);
        updateCounters();
    });

    // ─── Authors ───

    var $authors = $('#sf-authors');

    function renumberAuthors() {
        var $rows = $authors.find('[data-author]');
        $rows.each(function (i) {
            var $row = $(this);
            $row.find('[data-author-label]').text(i === 0 ? t('first_author', 'Autor principal') : fmt(t('author_n', 'Autor %d'), i + 1));
            $row.find('input[name="presenting"]').val(i);
            $row.find('[data-move="up"]').prop('disabled', i === 0);
            $row.find('[data-move="down"]').prop('disabled', i === $rows.length - 1);
            $row.find('[data-remove]').prop('disabled', $rows.length === 1);
        });
        $('#sf-add-author').prop('disabled', $rows.length >= MAX_AUTHORS);
        $('#sf-authors-count').text(fmt(t('authors_count', '%1$d de %2$d autores'), $rows.length, MAX_AUTHORS));
        if (!$authors.find('input[name="presenting"]:checked').length) {
            $rows.first().find('input[name="presenting"]').prop('checked', true);
        }
    }

    $('#sf-add-author').on('click', function () {
        var $rows = $authors.find('[data-author]');
        if ($rows.length >= MAX_AUTHORS) {
            return;
        }
        var $clone = $rows.last().clone();
        $clone.find('input.sf-input').val('').removeClass('is-invalid');
        $clone.find('input[name="presenting"]').prop('checked', false);
        $authors.append($clone);
        renumberAuthors();
        $clone.find('[data-field="name"]').trigger('focus');
    });

    $authors.on('click', '[data-remove]', function () {
        if ($authors.find('[data-author]').length <= 1) { return; }
        $(this).closest('[data-author]').remove();
        renumberAuthors();
    });
    $authors.on('click', '[data-move]', function () {
        var $row = $(this).closest('[data-author]');
        var checked = $row.find('input[name="presenting"]').prop('checked');
        if ($(this).data('move') === 'up') {
            $row.prev('[data-author]').before($row);
        } else {
            $row.next('[data-author]').after($row);
        }
        $row.find('input[name="presenting"]').prop('checked', checked);
        renumberAuthors();
    });
    renumberAuthors();

    // ─── Serialization ───

    function collect(mode) {
        if (window.tinymce) { tinymce.triggerSave(); }
        var data = $form.serializeArray().filter(function (f) {
            return f.name.indexOf('sections[') !== 0 && f.name !== 'presenting';
        });
        SECTIONS.forEach(function (key) {
            data.push({ name: 'sections[' + key + ']', value: sectionHtml(key) });
        });
        $authors.find('[data-author]').each(function (i) {
            var $row = $(this);
            ['name', 'email', 'institution', 'country'].forEach(function (f) {
                data.push({ name: 'authors[' + i + '][' + f + ']', value: $row.find('[data-field="' + f + '"]').val() || '' });
            });
            if ($row.find('input[name="presenting"]').prop('checked')) {
                data.push({ name: 'presenting', value: i });
            }
        });
        data.push({ name: 'mode', value: mode });
        data.push({ name: 'action', value: 'sciflow_save_abstract' });
        data.push({ name: 'nonce', value: cfg.nonce });
        return $.param(data);
    }

    // ─── Client-side checks (the server validates again) ───

    function clientErrors() {
        var errs = [];
        $form.find('.is-invalid').removeClass('is-invalid');
        if (!$('#sf-language').val()) { errs.push(t('err_language')); $('#sf-language').addClass('is-invalid'); }
        if ($('#sf-area').length && !$('#sf-area').val()) { errs.push(t('err_area')); $('#sf-area').addClass('is-invalid'); }
        if ($form.find('input[name="modality"]').length && !$form.find('input[name="modality"]:checked').length) { errs.push(t('err_modality')); }
        var title = plain($('#sf-title').val());
        if (!title) { errs.push(t('err_title')); $('#sf-title').addClass('is-invalid'); }
        else if (title.length > TITLE_MAX) { errs.push(fmt(t('err_title_max'), TITLE_MAX)); $('#sf-title').addClass('is-invalid'); }
        var emails = {};
        $authors.find('[data-author]').each(function (i) {
            var $row = $(this), bad = false;
            ['name', 'institution', 'country'].forEach(function (f) {
                var $in = $row.find('[data-field="' + f + '"]');
                if (!$.trim($in.val())) { $in.addClass('is-invalid'); bad = true; }
            });
            var $em = $row.find('[data-field="email"]');
            var em = $.trim($em.val()).toLowerCase();
            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em) || emails[em]) { $em.addClass('is-invalid'); bad = true; }
            emails[em] = true;
            if (bad) { errs.push(fmt(t('err_author'), i === 0 ? t('first_author') : fmt(t('author_n'), i + 1))); }
        });
        SECTIONS.forEach(function (key) {
            if (!sectionChars(key)) { errs.push(fmt(t('err_section'), $('.sf-section[data-section="' + key + '"] .sf-label').first().text().replace('*', '').trim())); }
        });
        var total = updateCounters();
        if (total < MIN || total > MAX) { errs.push(fmt(t('err_total'), number(MIN), number(MAX), number(total))); }
        var kws = [];
        $form.find('.sf-keyword').each(function () { var v = $.trim($(this).val()); if (v) { kws.push(v.toLowerCase()); } });
        if (kws.length < 3 || kws.length > 5) { errs.push(t('err_keywords')); }
        else if (kws.filter(function (v, i) { return kws.indexOf(v) !== i; }).length) { errs.push(t('err_keywords_dup')); }
        if (!$form.find('input[name="consent"]').prop('checked')) { errs.push(t('err_consent')); }
        return errs;
    }

    function showErrors(list, heading) {
        var $box = $('#sf-errors');
        if (!list || !list.length) { $box.prop('hidden', true).empty(); return; }
        var html = '<strong>' + esc(heading || t('fix_fields')) + '</strong><ul>';
        list.forEach(function (e) { html += '<li>' + esc(e) + '</li>'; });
        $box.html(html + '</ul>').prop('hidden', false);
        $('html, body').animate({ scrollTop: $box.offset().top - 120 }, 250);
    }

    function toast(msg) {
        var $t = $('#sf-toast').text(msg).prop('hidden', false);
        clearTimeout(toast.timer);
        toast.timer = setTimeout(function () { $t.prop('hidden', true); }, 6000);
    }

    function busy($btn, on) {
        if (on) {
            $btn.data('label', $btn.text()).prop('disabled', true).text(t('saving', 'Enviando...'));
        } else {
            $btn.prop('disabled', false).text($btn.data('label') || $btn.text());
        }
    }

    function send(mode, $btn) {
        busy($btn, true);
        return $.post(cfg.ajax_url, collect(mode)).always(function () { busy($btn, false); }).done(function (res) {
            if (res && res.success) {
                showErrors([]);
                if (res.data.post_id) {
                    $('#sf-post-id').val(res.data.post_id);
                    if (window.history && history.replaceState) {
                        var url = new URL(window.location.href);
                        url.searchParams.set('edit_id', res.data.post_id);
                        history.replaceState(null, '', url.toString());
                    }
                }
                if (res.data.redirect) {
                    toast(res.data.message);
                    window.location.href = res.data.redirect;
                } else {
                    toast(res.data.message);
                }
            } else {
                var d = (res && res.data) || {};
                showErrors(d.errors && d.errors.length ? d.errors : [d.message || t('error')], d.errors ? d.message : null);
            }
        }).fail(function () {
            showErrors([t('connection', 'Erro de conexão. Tente novamente.')]);
        });
    }

    // ─── Actions ───

    $('#sf-save-draft').on('click', function () {
        send('draft', $(this));
    });

    $form.on('submit', function (e) {
        e.preventDefault();
        var errs = clientErrors();
        if (errs.length) { showErrors(errs); return; }
        showErrors([]);

        var langLabel = $('#sf-language option:selected').text();
        var areaLabel = $('#sf-area option:selected').text();
        var modality = $form.find('input[name="modality"]:checked').closest('.sf-choice').find('strong').text();
        var authors = [], affs = [], presenting = '';
        $authors.find('[data-author]').each(function () {
            var $r = $(this);
            var aff = $.trim($r.find('[data-field="institution"]').val()) + ', ' + $.trim($r.find('[data-field="country"]').val());
            var idx = affs.indexOf(aff);
            if (idx === -1) { affs.push(aff); idx = affs.length - 1; }
            var name = $.trim($r.find('[data-field="name"]').val());
            authors.push(esc(name) + '<sup>' + (idx + 1) + '</sup>');
            if ($r.find('input[name="presenting"]').prop('checked')) { presenting = name; }
        });
        var html = '<dl class="sf-meta">'
            + '<dt>' + esc(t('language')) + '</dt><dd>' + esc(langLabel) + '</dd>'
            + (areaLabel && $('#sf-area').length ? '<dt>' + esc(t('area')) + '</dt><dd>' + esc(areaLabel) + '</dd>' : '')
            + (modality ? '<dt>' + esc(t('modality')) + '</dt><dd>' + esc(modality) + '</dd>' : '')
            + '<dt>' + esc(t('presenter')) + '</dt><dd>' + esc(presenting) + '</dd>'
            + '</dl>'
            + '<h3 class="sf-preview-title">' + escTitle($('#sf-title').val()) + '</h3>'
            + '<p class="sf-preview-authors">' + authors.join(', ') + '</p>'
            + '<ol class="sf-preview-affs">' + affs.map(function (a) { return '<li>' + esc(a) + '</li>'; }).join('') + '</ol>';
        SECTIONS.forEach(function (key) {
            var label = $('.sf-section[data-section="' + key + '"] .sf-label').first().text().replace('*', '').trim();
            html += '<p><strong>' + esc(label) + ':</strong> ' + sectionHtml(key).replace(/<\/?p[^>]*>/g, ' ') + '</p>';
        });
        var kws = [];
        $form.find('.sf-keyword').each(function () { var v = $.trim($(this).val()); if (v) { kws.push(esc(v)); } });
        html += '<p><strong>' + esc(t('keywords')) + ':</strong> ' + kws.join('; ') + '</p>';
        html += '<p class="sf-help">' + esc(fmt(t('chars_total'), number(updateCounters()))) + '</p>';

        $('#sf-preview-body').html(html);
        $('#sf-preview').prop('hidden', false);
        $('body').addClass('sf-modal-open');
        $('#sf-preview-confirm').trigger('focus');
    });

    function closePreview() {
        $('#sf-preview').prop('hidden', true);
        $('body').removeClass('sf-modal-open');
    }
    $('#sf-preview-back').on('click', closePreview);
    $(document).on('keydown', function (e) { if (e.key === 'Escape') { closePreview(); } });

    $('#sf-preview-confirm').on('click', function () {
        var $btn = $(this);
        send('submit', $btn).always(closePreview);
    });
})(jQuery);
