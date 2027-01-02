jQuery(document).ready(function($) {
    function updateMergeTooltip($btn) {
        var srcId   = $btn.attr('data-src-id');
        var srcName = $btn.attr('data-src-name') || ('#' + srcId);
        var tgtText = $('.merge-target-' + srcId + ' option:selected').text();
        $btn.attr('title', 'Disparaît (supprimé/désactivé) : ' + srcName + '  -->  Conservé : ' + tgtText);
    }

    $('.ac-merge-user-btn').each(function() {
        updateMergeTooltip($(this));
    });

    $(document).on('change', 'select[class*="merge-target-"]', function() {
        var $btn = $(this).closest('td').find('.ac-merge-user-btn');
        if ($btn.length) {
            updateMergeTooltip($btn);
        }
    });

    $(document).on('click', '.ac-merge-user-btn', function(e) {
        e.preventDefault();
        var srcId   = $(this).attr('data-src-id');
        var srcName = $(this).attr('data-src-name') || ('#' + srcId);
        var $sel    = $('.merge-target-' + srcId);
        var tgtId   = $sel.val();
        var tgtName = $sel.find('option:selected').text();
        if (!srcId || !tgtId) {
            return;
        }
        if (confirm('Attention : ' + srcName + ' va disparaître (supprimé/désactivé).\nToutes ses heures seront transférées vers ' + tgtName + '.\n\nConfirmer la fusion ?')) {
            $('#ac-merge-src').val(srcId);
            $('#ac-merge-tgt').val(tgtId);
            $('#ac-merge-form').submit();
        }
    });
});
