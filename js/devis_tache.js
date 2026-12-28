jQuery(document).ready(function($) {
    // Ouverture / fermeture du tiroir flottant de création rapide de tâche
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
    // 1. CSS strict pour empêcher Select2 de faire déborder les colonnes
    if ($('#ac-devis-tache-css').length === 0) {
        $('<style id="ac-devis-tache-css">'
            + '.ac-propal-table, .ac-propal-head-table, .ac-section-sticky-table { width: 100% !important; table-layout: fixed !important; margin: 0 !important; }'
            + '.ac-propal-table td, .ac-propal-head-table th, .ac-section-sticky-table td { box-sizing: border-box; }'
            + '.ac-propal-table .select2-container, .ac-section-sticky-table .select2-container { width: 100% !important; max-width: 100% !important; min-width: 0 !important; display: block !important; }'
            + '.ac-propal-table .select2-selection--single, .ac-section-sticky-table .select2-selection--single { width: 100% !important; overflow: hidden !important; }'
            + '.ac-propal-table .select2-selection__rendered, .ac-section-sticky-table .select2-selection__rendered { display: block !important; overflow: hidden !important; text-overflow: ellipsis !important; white-space: nowrap !important; padding-right: 22px !important; }'
            + '.ac-quote-sticky-head.is-pinned { position: fixed !important; z-index: 150 !important; box-shadow: 0 3px 6px rgba(0,0,0,0.12); }'
            + '.ac-section-sticky-bar { display: none; background: #dbe6f2; border-top: 1px solid #c3d3e6; font-weight: bold; }'
            + '</style>'
        ).appendTo('head');
    }

    setTimeout(function() {
        $('.ac-propal-table .select2-container').css({ 'width': '100%', 'max-width': '100%' });
    }, 150);

    // Fonction d'affectation en masse sur une section donnée (par son data-section-id)
    function applyTaskToSection($wrap, sectionId, val) {
        if (!val || val === '0' || !sectionId) {
            return;
        }
        var $secTr = $wrap.find('tr.ac-section-title-row[data-section-id="' + sectionId + '"]').first();
        if ($secTr.length === 0) {
            return;
        }
        var baseLvl = parseInt($secTr.attr('data-section-level') || '0', 10);
        var $tr = $secTr.next('tr');
        while ($tr.length > 0) {
            var $secSel = $tr.find('select.ac-bulk-section-select');
            if ($secSel.length > 0) {
                var nextLvl = parseInt($secSel.attr('data-section-level') || '0', 10);
                if (nextLvl <= baseLvl) {
                    break;
                }
            }
            $tr.find('select.ac-line-task-select').val(val).trigger('change');
            $tr = $tr.next('tr');
        }
    }

    // Ajoute dans chaque bandeau sticky de devis une ligne alignée pour la section en cours + son sélecteur
    $('.ac-quote-wrapper').each(function() {
        var $wrap = $(this);
        var $head = $wrap.find('.ac-quote-sticky-head').first();
        if ($head.find('.ac-section-sticky-bar').length === 0) {
            var $firstSecSel = $wrap.find('select.ac-bulk-section-select').first();
            var selectHtml = '';
            if ($firstSecSel.length > 0) {
                var $cloneSel = $firstSecSel.clone(false)
                    .removeAttr('id name data-select2-id aria-hidden tabindex')
                    .removeClass('select2-hidden-accessible ac-bulk-section-select')
                    .addClass('ac-sticky-section-select')
                    .css({ 'width': '100%', 'max-width': '100%' });
                $cloneSel.find('option').removeAttr('data-select2-id');
                $cloneSel.val('0');
                selectHtml = $cloneSel.prop('outerHTML');
            }

            var barHtml = '<div class="ac-section-sticky-bar">'
                + '<table class="noborder centpercent ac-section-sticky-table">'
                + '<colgroup><col style="width:74%;"><col style="width:26%;"></colgroup>'
                + '<tr>'
                + '<td style="background:#dbe6f2 !important; padding:6px 8px; white-space:normal; word-break:break-word;"><span class="ac-section-sticky-title"></span></td>'
                + '<td style="background:#dbe6f2 !important; padding:4px 8px;">' + selectHtml + '</td>'
                + '</tr></table></div>';
            $head.append(barHtml);
        }
    });

    // 2. Mesure exacte du bas de l'en-tête fixe/sticky Dolibarr (#id-top + div.tabs)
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

    // 3. Épingle tout le div .ac-quote-sticky-head + met à jour le titre et le sélecteur de section active
    function syncStickyQuoteHeaders() {
        var stickyTop = getDolibarrHeaderBottom();

        $('.ac-quote-wrapper').each(function() {
            var $wrap   = $(this);
            var $head   = $wrap.find('.ac-quote-sticky-head').first();
            var $secBar = $head.find('.ac-section-sticky-bar').first();
            var $spacer = $wrap.find('.ac-quote-head-spacer').first();
            if ($spacer.length === 0) {
                $spacer = $('<div class="ac-quote-head-spacer" style="display:none;"></div>').insertAfter($head);
            }

            var wrapRect = this.getBoundingClientRect();
            var headH    = $head.outerHeight() || 80;

            if (wrapRect.top < stickyTop && wrapRect.bottom > (stickyTop + headH + 20)) {
                var activeTitles = [];
                var threshold = stickyTop + headH;
                $wrap.find('tr.ac-section-title-row').each(function() {
                    var trRect = this.getBoundingClientRect();
                    if (trRect.top < threshold) {
                        var secId = $(this).attr('data-section-id');
                        var lvl   = parseInt($(this).attr('data-section-level') || '0', 10);
                        var txt   = $.trim($(this).find('td').first().text());
                        var curV  = $(this).find('select.ac-bulk-section-select').val() || '0';
                        while (activeTitles.length > 0 && activeTitles[activeTitles.length - 1].lvl >= lvl) {
                            activeTitles.pop();
                        }
                        activeTitles.push({ id: secId, lvl: lvl, txt: txt, val: curV });
                    }
                });

                if (activeTitles.length > 0) {
                    var lastSec    = activeTitles[activeTitles.length - 1];
                    var breadcrumb = activeTitles.map(function(item) { return item.txt; }).join(' › ');
                    $secBar.find('.ac-section-sticky-title').text(breadcrumb);
                    var $stSel = $secBar.find('select.ac-sticky-section-select');
                    if ($stSel.attr('data-active-section-id') !== lastSec.id) {
                        $stSel.attr('data-active-section-id', lastSec.id).val(lastSec.val);
                    }
                    $secBar.show();
                } else {
                    $secBar.hide();
                }

                headH = $head.outerHeight() || 80;
                $spacer.css('height', headH + 'px').show();
                $head.addClass('is-pinned').css({
                    'top': stickyTop + 'px',
                    'left': Math.round(wrapRect.left) + 'px',
                    'width': Math.round(wrapRect.width) + 'px'
                });
            } else {
                $secBar.hide();
                $head.removeClass('is-pinned').css({ 'top': '', 'left': '', 'width': '' });
                $spacer.hide();
            }
        });
    }

    $(window).add('#id-right').on('scroll resize', syncStickyQuoteHeaders);
    syncStickyQuoteHeaders();

    // 4. Affectation en masse depuis le sélecteur sticky de section
    $(document).on('change', '.ac-sticky-section-select', function() {
        var val   = $(this).val();
        var secId = $(this).attr('data-active-section-id');
        if (!val || val === '0' || !secId) {
            return;
        }
        var $wrap = $(this).closest('.ac-quote-wrapper');
        $wrap.find('select.ac-bulk-section-select[data-section-id="' + secId + '"]').val(val);
        applyTaskToSection($wrap, secId, val);
    });

    // 5. Affectation en masse sur tout un devis
    $(document).on('change', '.ac-bulk-propal-select', function() {
        var val = $(this).val();
        if (!val || val === '0') {
            return;
        }
        var pid = $(this).attr('data-propal-id');
        $('.ac-propal-table[data-propal-id="' + pid + '"] select.ac-line-task-select').val(val).trigger('change');
    });

    // 6. Affectation en masse sur une section et ses sous-sections (depuis le tableau)
    $(document).on('change', '.ac-bulk-section-select', function() {
        var val   = $(this).val();
        var secId = $(this).attr('data-section-id');
        if (!val || val === '0' || !secId) {
            return;
        }
        var $wrap = $(this).closest('.ac-quote-wrapper');
        $wrap.find('select.ac-sticky-section-select[data-active-section-id="' + secId + '"]').val(val);
        applyTaskToSection($wrap, secId, val);
    });
});
