/**
 * SciFlow — panels (account, review, editorial actions).
 *
 * Any <form data-sf-ajax="action"> is posted to admin-ajax.php with the
 * SciFlow nonce. Options (data attributes on the form):
 *   data-sf-confirm="key"   ask for confirmation (string key in sciflowWorkflow.strings)
 *   data-sf-reload="1"      reload the page on success
 *   data-sf-nonce="account" use the account nonce (sign in / sign up)
 *   data-sf-check="reviewer-language" warn when the reviewer lacks the abstract language
 */
(function ($) {
    'use strict';

    var cfg = window.sciflowWorkflow || { strings: {} };
    var S = cfg.strings || {};

    function message($form, text, type) {
        var $box = $form.find('[data-sf-message]').first();
        if (!$box.length) {
            $box = $form.closest('[data-sf-account]').find('[data-sf-message]').first();
        }
        if (!$box.length) {
            $box = $('<div class="sf-toast sf-toast--inline" data-sf-message role="alert"></div>').prependTo($form);
        }
        $box.removeClass('is-error is-success').addClass(type === 'error' ? 'is-error' : 'is-success');
        if ($.isArray(text)) {
            $box.empty().append($('<ul>').append(text.map(function (t) { return $('<li>').text(t); })));
        } else {
            $box.text(text);
        }
        $box.prop('hidden', false);
    }

    $(document).on('submit', 'form[data-sf-ajax]', function (e) {
        e.preventDefault();
        var $form = $(this);
        var action = $form.data('sf-ajax');

        if ($form.data('sf-check') === 'reviewer-language') {
            var $opt = $form.find('select[name="reviewer_id"] option:selected');
            if (!$opt.val()) {
                message($form, S.pick_reviewer || 'Select a reviewer.', 'error');
                return;
            }
            if (String($opt.data('match')) === '0' && !window.confirm(S.language_warning)) {
                return;
            }
        }
        var confirmKey = $form.data('sf-confirm');
        if (confirmKey && !window.confirm(S[confirmKey] || S.confirm)) {
            return;
        }

        var nonce = $form.data('sf-nonce') === 'account' ? cfg.account_nonce : cfg.nonce;
        var data = $form.serialize() + '&action=' + encodeURIComponent(action) + '&nonce=' + encodeURIComponent(nonce);
        var $btn = $form.find('[type="submit"]').first();
        var label = $btn.html();
        $btn.prop('disabled', true).text(S.saving || '...');

        $.post(cfg.ajax_url, data).done(function (res) {
            var d = (res && res.data) || {};
            if (res && res.success) {
                message($form, d.message || 'OK', 'success');
                if (d.redirect) {
                    window.location.href = d.redirect;
                    return;
                }
                if ($form.data('sf-reload')) {
                    setTimeout(function () { window.location.reload(); }, 700);
                }
            } else {
                message($form, d.errors && d.errors.length ? d.errors : (d.message || 'Error'), 'error');
            }
        }).fail(function () {
            message($form, S.connection || 'Connection error.', 'error');
        }).always(function () {
            $btn.prop('disabled', false).html(label);
        });
    });

    // Account tabs.
    $(document).on('click', '[data-sf-account] [data-tab]', function () {
        var $wrap = $(this).closest('[data-sf-account]');
        var tab = $(this).data('tab');
        $wrap.find('[data-tab]').removeClass('is-active').attr('aria-selected', 'false');
        $(this).addClass('is-active').attr('aria-selected', 'true');
        $wrap.find('[data-panel]').prop('hidden', true);
        $wrap.find('[data-panel="' + tab + '"]').prop('hidden', false);
        $wrap.find('[data-sf-message]').prop('hidden', true);
    });

    // Delete a draft.
    $(document).on('click', '[data-sf-delete-draft]', function () {
        if (!window.confirm(S.confirm_delete)) {
            return;
        }
        var $btn = $(this);
        $.post(cfg.ajax_url, {
            action: 'sciflow_delete_draft',
            nonce: cfg.nonce,
            post_id: $btn.data('sf-delete-draft')
        }).done(function (res) {
            if (res && res.success) {
                $btn.closest('[data-sf-row]').fadeOut(200, function () { $(this).remove(); });
            } else {
                window.alert((res && res.data && res.data.message) || 'Error');
            }
        });
    });

    // Decision form: show the modality field only when accepting.
    function syncDecision($form) {
        var val = $form.find('input[name="decision"]:checked').val();
        $form.find('[data-sf-when-approve]').prop('hidden', val !== 'approve');
    }
    $(document).on('change', 'form[data-sf-ajax="sciflow_editorial_decision"] input[name="decision"]', function () {
        syncDecision($(this).closest('form'));
    });
    $('form[data-sf-ajax="sciflow_editorial_decision"]').each(function () { syncDecision($(this)); });

    // Editor list filters.
    var $filters = $('[data-sf-filters]');
    if ($filters.length) {
        var apply = function () {
            var q = ($filters.find('[data-filter="q"]').val() || '').toLowerCase();
            var conds = {};
            $filters.find('select[data-filter]').each(function () { conds[$(this).data('filter')] = $(this).val(); });
            var shown = 0;
            $('[data-sf-item]').each(function () {
                var $r = $(this), ok = true;
                if (q && String($r.data('search') || '').indexOf(q) === -1) { ok = false; }
                $.each(conds, function (k, v) {
                    if (v && String($r.data(k)) !== String(v)) { ok = false; }
                });
                $r.toggle(ok);
                if (ok) { shown++; }
            });
            $('[data-sf-count]').text(shown);
        };
        $filters.on('input change', 'input, select', apply);
        apply();
    }
})(jQuery);
