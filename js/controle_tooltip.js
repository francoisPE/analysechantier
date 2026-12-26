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

    $('table[data-projet-id]').each(function() {
        var $table   = $(this);
        var projetId = $table.attr('data-projet-id');
        var ajaxUrl  = $table.attr('data-ajax-url');
        var colMap   = {};

        $table.find('tr.liste_titre').eq(1).find('th').each(function(idx) {
            var txt = $.trim($(this).text());
            if (txt === 'Depuis Détails FAC/Tâches')  colMap[idx] = { type: 'disp_fac', label: 'Depuis Détails FAC/Tâches (Net)' };
            else if (txt === 'FAC Orphelins')          colMap[idx] = { type: 'orph_fac', label: 'FAC Orphelins À Ventiler' };
            else if (txt === 'Depuis FAC')             colMap[idx] = { type: 'tab_fac',  label: 'Depuis FAC' };
            else if (txt === 'Compta FAC')             colMap[idx] = { type: 'cpt_fac',  label: 'Compta FAC' };
            else if (txt === 'Pénalités')              colMap[idx] = { type: 'penalite', label: 'Pénalités (FAC)' };
            else if (txt === 'RG')                     colMap[idx] = { type: 'rg',       label: 'Retenue De Garantie (RG)' };
            else if (txt === 'CIE')                    colMap[idx] = { type: 'cie',      label: 'CIE (FAC & FAF)' };
            else if (txt === 'Révision')               colMap[idx] = { type: 'revision', label: 'Révision De Prix' };
            else if (txt === 'Prorata')                colMap[idx] = { type: 'prorata',  label: 'Prorata' };
            else if (txt === 'Wec / FAE')              colMap[idx] = { type: 'wec_fae',  label: 'Wec / FAE (Reliquat ≥ 95%)' };
            else if (txt === 'Détail Des FAF/Tâche')   colMap[idx] = { type: 'disp_faf', label: 'Détail Des FAF/Tâche' };
            else if (txt === 'FAF Orphelins')          colMap[idx] = { type: 'orph_faf', label: 'FAF Orphelins À Ventiler' };
            else if (txt === 'Depuis FAF')             colMap[idx] = { type: 'tab_faf',  label: 'Depuis FAF' };
            else if (txt === 'Compta FAF')             colMap[idx] = { type: 'cpt_faf',  label: 'Compta FAF' };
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
