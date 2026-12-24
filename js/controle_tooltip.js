jQuery(document).ready(function($) {
    var $tip = $('<div id="ac-ctrl-tooltip"></div>').css({
        position: 'absolute',
        zIndex: 9999,
        display: 'none',
        background: '#ffffff',
        border: '1px solid #bbb',
        borderRadius: '4px',
        padding: '8px 10px',
        boxShadow: '0 4px 12px rgba(0,0,0,0.18)',
        fontSize: '12px',
        minWidth: '210px',
        maxWidth: '340px',
        color: '#222'
    }).appendTo('body');

    var hideTimer = null;
    var cache = {};

    function cancelHide() {
        if (hideTimer) {
            clearTimeout(hideTimer);
            hideTimer = null;
        }
    }

    function scheduleHide() {
        cancelHide();
        hideTimer = setTimeout(function() {
            $tip.fadeOut(120);
        }, 220);
    }

    $tip.on('mouseenter', cancelHide).on('mouseleave', scheduleHide);

    function renderItems(title, items) {
        var html = '<div style="font-weight:bold; margin-bottom:5px; padding-bottom:4px; border-bottom:1px solid #eee; color:#333;">' + title + '</div>';
        if (!items || items.length === 0) {
            html += '<div style="color:#777; font-style:italic;">Aucune pièce trouvée</div>';
        } else {
            html += '<ul style="margin:0; padding-left:16px; list-style:disc;">';
            for (var i = 0; i < items.length; i++) {
                html += '<li style="margin:3px 0;"><a href="' + items[i].url + '" target="_blank" style="color:#0055aa; text-decoration:underline;">' + items[i].label + '</a></li>';
            }
            html += '</ul>';
        }
        $tip.html(html);
    }

    function showTooltipForCell($td, ajaxUrl, type, title, projetId, mois, taskId) {
        var key = type + '|' + projetId + '|' + mois + '|' + (taskId || '');
        var off = $td.offset();

        cancelHide();
        $tip.css({ top: off.top + $td.outerHeight() + 3, left: Math.max(10, off.left - 30) }).show();

        if (cache[key]) {
            renderItems(title, cache[key]);
            return;
        }

        $tip.html('<div style="color:#666;">Chargement...</div>');
        var params = { type: type, projet_id: projetId, mois: mois };
        if (taskId !== undefined && taskId !== null && taskId !== '') {
            params.task_id = taskId;
        }

        $.getJSON(ajaxUrl, params, function(resp) {
            cache[key] = (resp && resp.items) ? resp.items : [];
            renderItems(title, cache[key]);
        }).fail(function() {
            $tip.html('<div style="color:#c00;">Erreur de chargement</div>');
        });
    }

    // 1. Détection automatique sur toutes les colonnes chiffrées de tabs/controle.php
    $('table[data-projet-id]').each(function() {
        var $table   = $(this);
        var projetId = $table.attr('data-projet-id');
        var ajaxUrl  = $table.attr('data-ajax-url');
        var colMap   = {};

        $table.find('tr.liste_titre').eq(1).find('th').each(function(idx) {
            var txt = $.trim($(this).text());
            if (txt === 'FAC Dispatché')          colMap[idx] = { type: 'disp_fac', label: 'FAC Dispatché (Net)' };
            else if (txt === 'FAC Orphelin')      colMap[idx] = { type: 'orph_fac', label: 'FAC Orphelins à ventiler' };
            else if (txt === 'llx_facture')       colMap[idx] = { type: 'tab_fac',  label: 'Factures Clients (llx_facture)' };
            else if (txt === 'Compta FAC')        colMap[idx] = { type: 'cpt_fac',  label: 'Écritures Compta FAC' };
            else if (txt === 'Pénalités')         colMap[idx] = { type: 'penalite', label: 'Pénalités (FAC)' };
            else if (txt === 'RG')                colMap[idx] = { type: 'rg',       label: 'Retenue de Garantie (RG)' };
            else if (txt === 'CIE')               colMap[idx] = { type: 'cie',      label: 'CIE (FAC & FAF)' };
            else if (txt === 'Révision')          colMap[idx] = { type: 'revision', label: 'Révision de prix' };
            else if (txt === 'Prorata')           colMap[idx] = { type: 'prorata',  label: 'Prorata' };
            else if (txt === 'FAF Dispatché')     colMap[idx] = { type: 'disp_faf', label: 'FAF Dispatché' };
            else if (txt === 'FAF Orphelin')      colMap[idx] = { type: 'orph_faf', label: 'FAF Orphelins à ventiler' };
            else if (txt === 'llx_facture_fourn') colMap[idx] = { type: 'tab_faf',  label: 'Factures Fournisseurs (llx_facture_fourn)' };
            else if (txt === 'Compta FAF')        colMap[idx] = { type: 'cpt_faf',  label: 'Écritures Compta FAF' };
        });

        $table.find('tr.oddeven').each(function() {
            var $tr  = $(this);
            var mois = $.trim($tr.find('td').eq(0).text());
            if (!/^\d{4}-\d{2}$/.test(mois)) return;

            $tr.find('td').each(function(idx) {
                if (!colMap[idx]) return;
                var $td    = $(this);
                var rawNum = parseFloat($td.text().replace(/[^\d,-]/g, '').replace(',', '.')) || 0;
                if (Math.abs(rawNum) < 0.001) return;

                $td.css('cursor', 'help').attr('title', '');
                $td.on('mouseenter', function() {
                    showTooltipForCell($td, ajaxUrl, colMap[idx].type, colMap[idx].label + ' (' + mois + ')', projetId, mois, null);
                }).on('mouseleave', scheduleHide);
            });
        });
    });

    // 2. Détection générique sur toute cellule avec data-tt-type (tabs/index.php et tabs/projet_recap.php)
    $(document).on('mouseenter', 'td[data-tt-type]', function() {
        var $td      = $(this);
        var ajaxUrl  = $td.closest('table').attr('data-ajax-url');
        var type     = $td.attr('data-tt-type');
        var title    = $td.attr('data-tt-title') || 'Détail des pièces';
        var projetId = $td.attr('data-tt-projet');
        var mois     = $td.attr('data-tt-mois');
        var taskId   = $td.attr('data-tt-task');
        if (!ajaxUrl || !type || !mois) return;

        showTooltipForCell($td, ajaxUrl, type, title + ' (' + mois + ')', projetId, mois, taskId);
    }).on('mouseleave', 'td[data-tt-type]', scheduleHide);
    // 3. Dépliage / Repliage dans tabs/projet_recap.php (mois antérieurs et lignes de devis)
    $(document).on('click', '#ac-toggle-months', function(e) {
        e.preventDefault();
        var expanded = $(this).attr('data-expanded') === '1';
        $('.ac-col-prev-month').toggle(!expanded);
        $(this).attr('data-expanded', expanded ? '0' : '1').text(expanded ? '+' : '-');
    });

    $(document).on('click', '.ac-toggle-devis', function(e) {
        e.preventDefault();
        var target = $(this).attr('data-target');
        var expanded = $(this).attr('data-expanded') === '1';
        $('.' + target).toggle(!expanded);
        $(this).attr('data-expanded', expanded ? '0' : '1').text(expanded ? '+' : '-');
    });
});
