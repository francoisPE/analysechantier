jQuery(document).ready(function($) {
    // 1. CSS strict pour empêcher Select2 de faire déborder les colonnes (en-tête, corps et sticky)
    if ($('#ac-devis-tache-css').length === 0) {
        $('<style id="ac-devis-tache-css">'
            + '.ac-propal-table, .ac-propal-head-table, .ac-section-sticky-table { width: 100% !important; table-layout: fixed !important; margin: 0 !important; }'
            + '.ac-propal-table td, .ac-propal-head-table th, .ac-propal-head-table td, .ac-section-sticky-table td { box-sizing: border-box; }'
            + '.ac-propal-table .select2-container, .ac-propal-head-table .select2-container, .ac-section-sticky-table .select2-container { width: 100% !important; max-width: 100% !important; min-width: 0 !important; display: block !important; }'
            + '.ac-propal-table .select2-selection--single, .ac-propal-head-table .select2-selection--single, .ac-section-sticky-table .select2-selection--single { width: 100% !important; overflow: hidden !important; }'
            + '.ac-propal-table .select2-selection__rendered, .ac-propal-head-table .select2-selection__rendered, .ac-section-sticky-table .select2-selection__rendered { display: block !important; overflow: hidden !important; text-overflow: ellipsis !important; white-space: nowrap !important; padding-right: 22px !important; }'
            + '.ac-quote-sticky-head.is-pinned { position: fixed !important; z-index: 150 !important; box-shadow: 0 3px 6px rgba(0,0,0,0.12); }'
            + '.ac-section-sticky-bar { display: none; background: #dbe6f2; border-top: 1px solid #c3d3e6; font-weight: bold; }'
            + '</style>'
        ).appendTo('head');
    }

    setTimeout(function() {
        $('.ac-propal-table .select2-container, .ac-propal-head-table .select2-container').css({ 'width': '100%', 'max-width': '100%' });
    }, 150);

    // Applique une valeur à toutes les lignes d'une section (et ses sous-sections)
    function applySelectToSection($wrap, sectionId, targetSelectClass, val) {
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
            if ($tr.hasClass('ac-section-title-row')) {
                var nextLvl = parseInt($tr.attr('data-section-level') || '0', 10);
                if (nextLvl <= baseLvl) {
                    break;
                }
            }
            $tr.find('select.' + targetSelectClass).val(val).trigger('change');
            $tr = $tr.next('tr');
        }
    }

    // Clone propre d'un <select> sans résidus Select2 pour le bandeau sticky de section
    function cloneCleanSelect($origSelect, extraClass) {
        if ($origSelect.length === 0) {
            return '';
        }
        var $clone = $origSelect.clone(false)
            .removeAttr('id name data-select2-id aria-hidden tabindex')
            .removeClass('select2-hidden-accessible ac-bulk-section-select ac-bulk-section-st-select')
            .addClass(extraClass)
            .css({ 'width': '100%', 'max-width': '100%' });
        $clone.find('option').removeAttr('data-select2-id');
        $clone.val('0');
        return $clone.prop('outerHTML');
    }
    // Ajoute le bandeau sticky de section (Titre + Sélecteur Tâche + Sélecteur ST)
    $('.ac-quote-wrapper').each(function() {
        var $wrap = $(this);
        var $head = $wrap.find('.ac-quote-sticky-head').first();
        if ($head.find('.ac-section-sticky-bar').length === 0) {
            var taskSelHtml = cloneCleanSelect($wrap.find('select.ac-bulk-section-select').first(), 'ac-sticky-section-select');
            var stSelHtml   = cloneCleanSelect($wrap.find('select.ac-bulk-section-st-select').first(), 'ac-sticky-section-st-select');
            var barHtml = '<div class="ac-section-sticky-bar">'
                + '<table class="noborder centpercent ac-section-sticky-table">'
                + '<colgroup><col style="width:60%;"><col style="width:20%;"><col style="width:20%;"></colgroup>'
                + '<tr>'
                + '<td style="background:#dbe6f2 !important; padding:6px 8px; white-space:normal; word-break:break-word;"><span class="ac-section-sticky-title"></span></td>'
                + '<td style="background:#dbe6f2 !important; padding:4px 6px;">' + taskSelHtml + '</td>'
                + '<td style="background:#dbe6f2 !important; padding:4px 6px;">' + stSelHtml + '</td>'
                + '</tr></table></div>';
            $head.append(barHtml);
        }
    });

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
                        var curT  = $(this).find('select.ac-bulk-section-select').val() || '0';
                        var curS  = $(this).find('select.ac-bulk-section-st-select').val() || '0';
                        while (activeTitles.length > 0 && activeTitles[activeTitles.length - 1].lvl >= lvl) {
                            activeTitles.pop();
                        }
                        activeTitles.push({ id: secId, lvl: lvl, txt: txt, valT: curT, valS: curS });
                    }
                });
                if (activeTitles.length > 0) {
                    var lastSec    = activeTitles[activeTitles.length - 1];
                    var breadcrumb = activeTitles.map(function(item) { return item.txt; }).join(' › ');
                    $secBar.find('.ac-section-sticky-title').text(breadcrumb);
                    var $stSelT = $secBar.find('select.ac-sticky-section-select');
                    var $stSelS = $secBar.find('select.ac-sticky-section-st-select');
                    if ($stSelT.attr('data-active-section-id') !== lastSec.id) {
                        $stSelT.attr('data-active-section-id', lastSec.id).val(lastSec.valT);
                    }
                    if ($stSelS.attr('data-active-section-id') !== lastSec.id) {
                        $stSelS.attr('data-active-section-id', lastSec.id).val(lastSec.valS);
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
    document.addEventListener('scroll', syncStickyQuoteHeaders, true);
    syncStickyQuoteHeaders();

    // Affectation en masse Tâche / ST sur tout un devis
    $(document).on('change', 'select.ac-bulk-propal-select', function() {
        var val = $(this).val();
        if (!val || val === '0') return;
        var pid = $(this).attr('data-propal-id');
        $('.ac-propal-table[data-propal-id="' + pid + '"] select.ac-line-task-select').each(function() {
            $(this).val(val).trigger('change');
        });
    });

    $(document).on('change', 'select.ac-bulk-propal-st-select', function() {
        var val = $(this).val();
        if (!val || val === '0') return;
        var pid = $(this).attr('data-propal-id');
        $('.ac-propal-table[data-propal-id="' + pid + '"] select.ac-line-st-select').each(function() {
            $(this).val(val).trigger('change');
        });
    });

    // Affectation en masse Tâche / ST sur une section (depuis la ligne de titre ou le bandeau sticky)
    $(document).on('change', 'select.ac-bulk-section-select, select.ac-sticky-section-select', function() {
        var val   = $(this).val();
        var secId = $(this).attr('data-section-id') || $(this).attr('data-active-section-id');
        if (!val || val === '0' || !secId) return;

        var $wrap = $(this).closest('.ac-quote-wrapper');
        $wrap.find('select.ac-bulk-section-select[data-section-id="' + secId + '"]').val(val).trigger('change.select2');
        $wrap.find('select.ac-sticky-section-select[data-active-section-id="' + secId + '"]').val(val);
        applySelectToSection($wrap, secId, 'ac-line-task-select', val);
    });

    $(document).on('change', 'select.ac-bulk-section-st-select, select.ac-sticky-section-st-select', function() {
        var val   = $(this).val();
        var secId = $(this).attr('data-section-id') || $(this).attr('data-active-section-id');
        if (!val || val === '0' || !secId) return;

        var $wrap = $(this).closest('.ac-quote-wrapper');
        $wrap.find('select.ac-bulk-section-st-select[data-section-id="' + secId + '"]').val(val).trigger('change.select2');
        $wrap.find('select.ac-sticky-section-st-select[data-active-section-id="' + secId + '"]').val(val);
        applySelectToSection($wrap, secId, 'ac-line-st-select', val);
    });

    // Tiroir flottant de création rapide de tâche
    $(document).on('click', '#ac-toggle-quicktask-btn', function() {
        var $drawer = $('#ac-quicktask-drawer');
        $drawer.toggle();
        if ($drawer.is(':visible')) $drawer.find('input[name="new_task_label"]').trigger('focus');
    });
    $(document).on('click', '#ac-close-quicktask-btn', function() {
        $('#ac-quicktask-drawer').hide();
    });
});
