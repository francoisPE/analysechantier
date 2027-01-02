jQuery(document).ready(function($) {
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
    var hoverTimer = null;
    var activeReq = null;

    $tooltip.on('mouseenter', function() {
        clearTimeout(hideTimer);
        clearTimeout(hoverTimer);
    }).on('mouseleave', function() {
        hideTimer = setTimeout(function() {
            $tooltip.hide();
        }, 300);
    });

    function parseAmount(txt) {
        var cleaned = String(txt || '').replace(/[\s\u00a0\u202f€]/g, '').replace(',', '.');
        var num = parseFloat(cleaned);
        return isNaN(num) ? 0 : num;
    }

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

        if (Math.abs(parseAmount($td.text())) < 0.005) {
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

    function positionTooltip($td, pageX, pageY) {
        var off     = $td.offset();
        var leftPos = off ? off.left : (pageX - 10);
        var topPos  = off ? (off.top + $td.outerHeight() - 1) : (pageY + 4);
        var maxLeft = $(window).scrollLeft() + $(window).width() - 440;

        $tooltip.css({
            left: Math.max(10, Math.min(leftPos, maxLeft)) + 'px',
            top: topPos + 'px'
        });
    }

    function renderTooltip($td, meta, items, pageX, pageY) {
        var html = '<div style="font-weight:bold; border-bottom:1px solid #ddd; padding-bottom:4px; margin-bottom:6px;">'
                 + $('<div>').text(meta.title + ' (' + meta.mois + ')').html()
                 + '</div>';

        if (!items || items.length === 0) {
            html += '<div class="opacitymedium">Aucun justificatif non nul.</div>';
        } else {
            html += '<ul style="margin:0; padding-left:16px; max-height:220px; overflow-y:auto;">';
            for (var i = 0; i < items.length; i++) {
                html += '<li style="margin-bottom:3px;"><a href="' + items[i].url + '" target="_blank">'
                      + $('<div>').text(items[i].label).html()
                      + '</a></li>';
            }
            html += '</ul>';
        }

        positionTooltip($td, pageX, pageY);
        $tooltip.html(html).show();
    }

    $(document).on('mouseenter', 'table.liste td', function(e) {
        var $td  = $(this);
        var meta = resolveCellMeta($td);
        if (!meta) {
            return;
        }

        clearTimeout(hideTimer);
        clearTimeout(hoverTimer);
        $td.css('cursor', 'help');

        var cacheKey = meta.type + '|' + meta.projetId + '|' + meta.mois + '|' + meta.taskId;
        if (cache[cacheKey]) {
            renderTooltip($td, meta, cache[cacheKey], e.pageX, e.pageY);
            return;
        }

        hoverTimer = setTimeout(function() {
            positionTooltip($td, e.pageX, e.pageY);
            $tooltip.html('<div class="opacitymedium">Chargement...</div>').show();

            if (activeReq && activeReq.readyState !== 4) {
                activeReq.abort();
            }

            var reqData = { type: meta.type, projet_id: meta.projetId, mois: meta.mois };
            if (meta.taskId !== '') {
                reqData.task_id = meta.taskId;
            }

            activeReq = $.ajax({
                url: meta.ajaxUrl,
                method: 'GET',
                dataType: 'json',
                data: reqData
            }).done(function(resp) {
                var items = (resp && resp.items) ? resp.items : [];
                cache[cacheKey] = items;
                renderTooltip($td, meta, items, e.pageX, e.pageY);
            });
        }, 120);
    }).on('mouseleave', 'table.liste td', function() {
        clearTimeout(hoverTimer);
        hideTimer = setTimeout(function() {
            $tooltip.hide();
        }, 350);
    });

    // Boutons dépliables de chantier_recap.php
    $(document).on('click', '#ac-toggle-months', function(e) {
        e.preventDefault();
        var $btn = $(this);
        var exp  = $btn.attr('data-expanded') === '1';
        $('.ac-col-prev-month').toggle(!exp);
        $btn.attr('data-expanded', exp ? '0' : '1').text(exp ? '+' : '-');
    });

    $(document).on('click', '.ac-toggle-devis', function(e) {
        e.preventDefault();
        var $btn   = $(this);
        var target = $btn.attr('data-target');
        var exp    = $btn.attr('data-expanded') === '1';
        $('.' + target).toggle(!exp);
        $btn.attr('data-expanded', exp ? '0' : '1').text(exp ? '+' : '-');
    });
});
