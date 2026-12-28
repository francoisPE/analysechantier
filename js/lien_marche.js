jQuery(document).ready(function($) {
    $(document).on('click', '#ac-btn-unlock-links', function(e) {
        e.preventDefault();
        var $btn       = $(this);
        var $statusBar = $('#ac-links-status-bar');
        var unlocked   = $btn.attr('data-unlocked') === '1';

        var txtUnlock   = $btn.attr('data-label-unlock') || 'Corriger les liens';
        var txtLock     = $btn.attr('data-label-lock') || 'Verrouiller les liens';
        var msgReadOnly = $statusBar.attr('data-msg-readonly') || 'Mode lecture seule : cliquez sur Corriger les liens pour activer la modification.';
        var msgEditMode = $statusBar.attr('data-msg-edit') || 'Mode édition activé : cliquez sur une icône de lien pour ajouter ou supprimer immédiatement la liaison.';

        if (!unlocked) {
            $btn.attr('data-unlocked', '1').text(txtLock).removeClass('butAction').addClass('butActionDelete');
            $('.ac-link-cell').css('cursor', 'pointer');
            $statusBar.html('<span style="color:#b35900; font-weight:bold;">' + msgEditMode + '</span>');
        } else {
            $btn.attr('data-unlocked', '0').text(txtUnlock).removeClass('butActionDelete').addClass('butAction');
            $('.ac-link-cell').css('cursor', 'default');
            $statusBar.text(msgReadOnly);
        }
    });

    $(document).on('click', '.ac-links-matrix .ac-link-cell', function() {
        var $btn = $('#ac-btn-unlock-links');
        if ($btn.length === 0 || $btn.attr('data-unlocked') !== '1') {
            return;
        }

        var $td = $(this);
        if ($td.data('busy')) {
            return;
        }

        var $wrapper     = $('#ac-links-wrapper');
        var ajaxUrl      = $wrapper.attr('data-ajax-url');
        var iconLinked   = $('#ac-tpl-icon-linked').html() || '';
        var iconUnlinked = $('#ac-tpl-icon-unlinked').html() || '';
        var msgAdded     = $wrapper.attr('data-msg-added') || 'Lien ajouté avec succès.';
        var msgRemoved   = $wrapper.attr('data-msg-removed') || 'Lien supprimé avec succès.';
        var msgError     = $wrapper.attr('data-msg-error') || 'Erreur lors de la modification du lien.';

        var docType  = $td.attr('data-doc-type');
        var docId    = $td.attr('data-doc-id');
        var cdeId    = $td.attr('data-cde-id');
        var nextLink = ($td.attr('data-linked') === '1') ? 0 : 1;

        $td.data('busy', true).css('opacity', '0.4');

        var token = $wrapper.attr('data-token') || '';

        $.ajax({
            url: ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: { token: token, doc_type: docType, doc_id: docId, cde_id: cdeId, linked: nextLink }
        }).done(function(resp) {
            if (resp && resp.success) {
                $td.attr('data-linked', nextLink ? '1' : '0');
                $td.css('background-color', nextLink ? '#eaf7ed' : '');
                $td.html(nextLink ? iconLinked : iconUnlinked);
                if (typeof $.jnotify === 'function') {
                    $.jnotify(nextLink ? msgAdded : msgRemoved, 'ok');
                }
            } else if (typeof $.jnotify === 'function') {
                $.jnotify(msgError, 'error');
            }
        }).fail(function() {
            if (typeof $.jnotify === 'function') {
                $.jnotify(msgError, 'error');
            }
        }).always(function() {
            $td.data('busy', false).css('opacity', '1');
        });
    });
});
