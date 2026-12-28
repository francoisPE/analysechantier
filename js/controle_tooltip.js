jQuery(document).ready(function($) {
    // 1. Gestion de l'infobulle flottante AJAX (controle.php, index.php, chantier_recap.php)
    var $tooltip = $('<div id="ac-controle-tooltip"></div>').css({
        position: 'absolute',
        display: 'none',
        zIndex: 9999,
        backgroundColor: '#ffffff',
        border: '1px solid #888',
        borderRadius: '4px',
        boxShadow: '0 4px 12px rgba(0,0,0,0.18)',
        padding: '8px 12px',
        minWidth: '220px',
        maxWidth: '420px',
        fontSize: '12px',
        color: '#222'
    }).appendTo('body');

    var cache = {};
    var hideTimer = null;

    $tooltip.on('mouseenter', function() {
        clearTimeout(hideTimer);
    }).on('mouseleave', function() {
        $tooltip.fadeOut(120);
    });

    function resolveCellMeta($td) {
        var $table  = $td.closest('table');
        var ajaxUrl = $table.attr('data-ajax-url');
        if (!ajaxUrl) {
            return null;
        }

        // Mode 1 : attributs explicites sur la cellule (index.php et chantier_recap.php)
        var directType = $td.attr('data-tt-type');
        if (directType) {
            return {
                ajaxUrl: ajaxUrl,
                type: directType,
                title: $td.attr('data-tt-title') || directType,
                projetId: parseInt($td.attr('data-tt-projet') || '0', 10),
                mois: $td.attr('data-tt-mois') || '',
                taskId: $td.attr('data-tt-task') || ''
            };
        }

        // Mode 2 : matrice controle.php (lecture de data-tt-type sur le <th> de même index)
        var projetId = parseInt($table.attr('data-projet-id') || '0', 10);
        if (projetId <= 0) {
            return null;
        }

        var $tr = $td.closest('tr');
        if ($tr.hasClass('liste_total') || $tr.hasClass('liste_titre')) {
            return null;
        }

        var colIdx  = $td.index();
        var $th     = $table.find('tr.liste_titre').last().find('th').eq(colIdx);
        var colType = $th.attr('data-tt-type');
        if (!colType) {
            return null;
        }

        var $firstTd = $tr.find('td').first();
        var mois     = $firstTd.attr('data-ym') || $.trim($firstTd.text());
        if (!/^\d{4}-\d{2}$/.test(mois)) {
            return null;
        }

        var rawVal = $.trim($td.text()).replace(/[^\d,-]/g, '').replace(',', '.');
        if (Math.abs(parseFloat(rawVal) || 0) < 0.005) {
            return null;
        }

        return {
            ajaxUrl: ajaxUrl,
            type: colType,
            title: $.trim($th.text()),
            projetId: projetId,
            mois: mois,
            taskId: ''
        };
    }

    function renderTooltip(meta, items, pageX, pageY) {
        var html = '<div style="font-weight:bold; border-bottom:1px solid #ddd; padding-bottom:4px; margin-bottom:6px;">'
                 + $('<div>').text(meta.title + ' (' + meta.mois + ')').html()
                 + '</div>';

        if (!items || items.length === 0) {
            html += '<div class="opacitymedium">Aucun justificatif trouvé.</div>';
        } else {
            html += '<ul style="margin:0; padding-left:16px; max-height:220px; overflow-y:auto;">';
            for (var i = 0; i < items.length; i++) {
                html += '<li style="margin-bottom:3px;"><a href="' + items[i].url + '" target="_blank">'
                      + $('<div>').text(items[i].label).html()
                      + '</a></li>';
            }
            html += '</ul>';
        }

        $tooltip.html(html).css({
            left: Math.min(pageX + 12, $(window).width() - 440) + 'px',
            top: (pageY + 12) + 'px'
        }).stop(true, true).fadeIn(100);
    }

    $(document).on('mouseenter', 'table.liste td', function(e) {
        var $td  = $(this);
        var meta = resolveCellMeta($td);
        if (!meta) {
            return;
        }

        clearTimeout(hideTimer);
        $td.css('cursor', 'help');

        var cacheKey = meta.type + '|' + meta.projetId + '|' + meta.mois + '|' + meta.taskId;
        if (cache[cacheKey]) {
            renderTooltip(meta, cache[cacheKey], e.pageX, e.pageY);
            return;
        }

        var reqData = { type: meta.type, projet_id: meta.projetId, mois: meta.mois };
        if (meta.taskId !== '') {
            reqData.task_id = meta.taskId;
        }

        $.ajax({
            url: meta.ajaxUrl,
            method: 'GET',
            dataType: 'json',
            data: reqData
        }).done(function(resp) {
            var items = (resp && resp.items) ? resp.items : [];
            cache[cacheKey] = items;
            renderTooltip(meta, items, e.pageX, e.pageY);
        });
    }).on('mouseleave', 'table.liste td', function() {
        hideTimer = setTimeout(function() {
            $tooltip.fadeOut(120);
        }, 220);
    });

    // 2. Boutons dépliables de chantier_recap.php (mois antérieurs et devis par tâche)
    $(document).on('click', '#ac-toggle-months', function(e) {
        e.preventDefault();
        var $btn = $(this);
        var exp  = $btn.attr('data-expanded') === '1';
        if (!exp) {
            $('.ac-col-prev-month').show();
            $btn.attr('data-expanded', '1').text('-');
        } else {
            $('.ac-col-prev-month').hide();
            $btn.attr('data-expanded', '0').text('+');
        }
    });

    $(document).on('click', '.ac-toggle-devis', function(e) {
        e.preventDefault();
        var $btn   = $(this);
        var target = $btn.attr('data-target');
        var exp    = $btn.attr('data-expanded') === '1';
        if (!exp) {
            $('.' + target).show();
            $btn.attr('data-expanded', '1').text('-');
        } else {
            $('.' + target).hide();
            $btn.attr('data-expanded', '0').text('+');
        }
    });
});
