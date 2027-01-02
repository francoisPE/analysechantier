jQuery(document).ready(function($) {
    // 1. CSS strict identique à devis_tache.js (en-tête et corps)
    if ($('#ac-faf-tache-css').length === 0) {
        $('<style id="ac-faf-tache-css">'
            + '.ac-faf-table, .ac-faf-head-table { width: 100% !important; table-layout: fixed !important; }'
            + '.ac-faf-table td, .ac-faf-head-table th, .ac-faf-head-table td { box-sizing: border-box; }'
            + '.ac-faf-table .select2-container, .ac-faf-head-table .select2-container { width: 100% !important; max-width: 100% !important; min-width: 0 !important; display: block !important; }'
            + '.ac-faf-table .select2-selection--single, .ac-faf-head-table .select2-selection--single { width: 100% !important; overflow: hidden !important; }'
            + '.ac-faf-table .select2-selection__rendered, .ac-faf-head-table .select2-selection__rendered { display: block !important; overflow: hidden !important; text-overflow: ellipsis !important; white-space: nowrap !important; padding-right: 22px !important; }'
            + '.ac-faf-sticky-head.is-pinned { position: fixed !important; z-index: 150 !important; box-shadow: 0 3px 6px rgba(0,0,0,0.12); }'
            + '</style>'
        ).appendTo('head');
    }

    setTimeout(function() {
        $('.ac-faf-table .select2-container, .ac-faf-head-table .select2-container').css({ 'width': '100%', 'max-width': '100%' });
    }, 150);

    // 2. Mesure exacte identique à devis_tache.js (#id-top + div.tabs)
    function getDolibarrHeaderBottom() {
        var bottom = ($('#id-top').length > 0) ? ($('#id-top')[0].getBoundingClientRect().bottom || 0) : 0;
        var $tabs = $('div.tabs').first();
        if ($tabs.length > 0 && $tabs.is(':visible')) {
            var tabsRect = $tabs[0].getBoundingClientRect();
            if (tabsRect.bottom > bottom) {
                bottom = tabsRect.bottom;
            }
        }
        return Math.round(bottom);
    }

    // 3. Épinglage identique à devis_tache.js
    function syncStickyFafHeaders() {
        var stickyTop = getDolibarrHeaderBottom();

        $('.ac-faf-wrapper').each(function() {
            var $wrap   = $(this);
            var $head   = $wrap.find('.ac-faf-sticky-head').first();
            var $spacer = $wrap.find('.ac-faf-head-spacer').first();
            if ($spacer.length === 0) {
                $spacer = $('<div class="ac-faf-head-spacer" style="display:none;"></div>').insertAfter($head);
            }

            var wrapRect = this.getBoundingClientRect();
            var headH    = $head.outerHeight() || 80;

            if (wrapRect.top < stickyTop && wrapRect.bottom > (stickyTop + headH + 20)) {
                $spacer.css('height', headH + 'px').show();
                $head.addClass('is-pinned').css({
                    'top': stickyTop + 'px',
                    'left': Math.round(wrapRect.left) + 'px',
                    'width': Math.round(wrapRect.width) + 'px'
                });
            } else {
                $head.removeClass('is-pinned').css({ 'top': '', 'left': '', 'width': '' });
                $spacer.hide();
            }
        });
    }

    $(window).add('#id-right').on('scroll resize', syncStickyFafHeaders);
    document.addEventListener('scroll', syncStickyFafHeaders, true);
    syncStickyFafHeaders();

    // 4. Affectation en masse sur toute une facture fournisseur (hors lignes Frais généraux)
    $(document).on('change', 'select.ac-bulk-faf-select', function() {
        var val = $(this).val();
        if (!val || val === '0') {
            return;
        }
        var fid = $(this).attr('data-faf-id');
        $('.ac-faf-table[data-faf-id="' + fid + '"] select.ac-line-task-select').each(function() {
            if ($(this).attr('data-is-fg') === '1') {
                return;
            }
            $(this).val(val).trigger('change');
        });
    });

    // 5. Ouverture / fermeture du tiroir flottant de création rapide de tâche
    $(document).on('click', '#ac-toggle-quicktask-btn', function() {
        var $drawer = $('#ac-quicktask-drawer');
        $drawer.toggle();
        if ($drawer.is(':visible')) {
            $drawer.find('input[name="new_task_label"]').trigger('focus');
        }
    });

    $(document).on('click', '#ac-close-quicktask-btn', function() {
        $('#ac-quicktask-drawer').hide();
    });
});
