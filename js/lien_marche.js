jQuery(document).ready(function($) {
    var $wrapper    = $('#ac-links-wrapper');
    var $btnUnlock  = $('#ac-btn-unlock-links');
    var $btnEditRef = $('#ac-btn-toggle-refs');
    var $btnSaveRef = $('#ac-btn-save-refs');
    var $statusBar  = $('#ac-links-status-bar');
    if ($wrapper.length === 0) return;

    var ajaxUrl     = $wrapper.attr('data-ajax-url');
    var ajaxRefsUrl = $wrapper.attr('data-ajax-refs-url');
    var token       = $wrapper.attr('data-token') || '';
    var msgAdded    = $wrapper.attr('data-msg-added') || 'Lien ajouté';
    var msgRemoved  = $wrapper.attr('data-msg-removed') || 'Lien supprimé';
    var msgError    = $wrapper.attr('data-msg-error') || 'Erreur lors de la mise à jour';
    var iconLinked  = $('#ac-tpl-icon-linked').html();
    var iconUnlink  = $('#ac-tpl-icon-unlinked').html();
    var isUnlocked  = false;
    var isEditRef   = false;

    function setBannerWarning(text) {
        $statusBar.removeClass('opacitymedium').css({
            'color': '#856404', 'background-color': '#fff3cd', 'border': '1px solid #ffeeba',
            'padding': '6px 10px', 'border-radius': '4px', 'margin-bottom': '10px'
        }).text(text);
    }

    function resetBanner() {
        $statusBar.addClass('opacitymedium').removeAttr('style').css('margin-bottom', '10px').text($statusBar.attr('data-msg-readonly'));
    }

    function updateLockState(unlocked) {
        if (!unlocked && isUnlocked) {
            window.location.reload();
            return;
        }
        isUnlocked = unlocked;
        $btnUnlock.attr('data-unlocked', unlocked ? '1' : '0').text(unlocked ? $btnUnlock.attr('data-label-lock') : $btnUnlock.attr('data-label-unlock'));
        $('.ac-link-cell').css('cursor', unlocked ? 'pointer' : 'default');
        if (unlocked) setBannerWarning($statusBar.attr('data-msg-edit'));
        else if (!isEditRef) resetBanner();
    }

    function updateRefEditState(editing) {
        isEditRef = editing;
        $btnEditRef.attr('data-editing', editing ? '1' : '0').text(editing ? $btnEditRef.attr('data-label-cancel') : $btnEditRef.attr('data-label-edit'));
        if (editing) {
            $('.ac-refclient-view').hide();
            $('.ac-refclient-input').show();
            $btnSaveRef.show();
            setBannerWarning($statusBar.attr('data-msg-ref'));
        } else {
            $('.ac-refclient-input').each(function() {
                $(this).val($(this).attr('data-orig-val') || '');
            }).hide();
            $('.ac-refclient-view').show();
            $btnSaveRef.hide();
            if (isUnlocked) setBannerWarning($statusBar.attr('data-msg-edit'));
            else resetBanner();
        }
    }

    $btnUnlock.on('click', function(e) { e.preventDefault(); updateLockState(!isUnlocked); });
    $btnEditRef.on('click', function(e) { e.preventDefault(); updateRefEditState(!isEditRef); });

    $btnSaveRef.on('click', function(e) {
        e.preventDefault();
        if ($btnSaveRef.data('busy')) return;
        var payload = [];
        $('.ac-refclient-input').each(function() {
            var $inp = $(this);
            var cur  = $.trim($inp.val());
            var orig = $.trim($inp.attr('data-orig-val') || '');
            if (cur !== orig) {
                payload.push({ doc_type: $inp.attr('data-doc-type'), doc_id: $inp.attr('data-doc-id'), ref_client: cur });
            }
        });
        if (payload.length === 0) { updateRefEditState(false); return; }

        $btnSaveRef.data('busy', true).css('opacity', '0.5');
        $.ajax({
            url: ajaxRefsUrl, method: 'POST', dataType: 'json',
            data: { token: token, refs_json: JSON.stringify(payload) }
        }).done(function(resp) {
            if (resp && resp.status === 'ok') {
                $('.ac-refclient-input').each(function() {
                    var $inp = $(this);
                    var val  = $.trim($inp.val());
                    $inp.attr('data-orig-val', val);
                    var $view = $inp.siblings('.ac-refclient-view');
                    if (val !== '') $view.html($inp.attr('data-bold') === '1' ? '<strong>' + $('<div>').text(val).html() + '</strong>' : $('<div>').text(val).html());
                    else $view.html('<span class="opacitymedium">-</span>');
                });
                updateRefEditState(false);
                if (typeof $.jnotify === 'function') $.jnotify(resp.updated + ' référence(s) client mise(s) à jour.', 'ok');
            } else {
                alert((resp && resp.message) ? resp.message : msgError);
            }
        }).fail(function() { alert(msgError); })
          .always(function() { $btnSaveRef.data('busy', false).css('opacity', '1'); });
    });

    $wrapper.on('click', '.ac-link-cell', function() {
        if (!isUnlocked) return;
        var $cell = $(this);
        if ($cell.data('busy')) return;
        var nextLink = ($cell.attr('data-linked') === '1') ? 0 : 1;
        $cell.data('busy', true).css('opacity', '0.4');
        $.ajax({
            url: ajaxUrl, method: 'POST', dataType: 'json',
            data: { token: token, doc_type: $cell.attr('data-doc-type'), doc_id: $cell.attr('data-doc-id'), col_type: $cell.attr('data-col-type') || 'commande', cde_id: $cell.attr('data-cde-id'), linked: nextLink }
        }).done(function(resp) {
            if (resp && resp.status === 'ok') {
                $cell.attr('data-linked', nextLink ? '1' : '0').html(nextLink ? iconLinked : iconUnlink).css('background-color', nextLink ? '#eaf7ed' : '');
                if (typeof $.jnotify === 'function') $.jnotify(nextLink ? msgAdded : msgRemoved, 'ok');
            } else { alert((resp && resp.message) ? resp.message : msgError); }
        }).fail(function() { alert(msgError); })
          .always(function() { $cell.data('busy', false).css('opacity', '1'); });
    });
});
