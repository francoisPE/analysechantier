jQuery(document).ready(function($) {
    var tooltipCache = {};
    var hideTimer    = null;

    var $tooltip = $('<div id="ac-ctrl-tooltip"></div>').css({
        position: 'absolute',
        zIndex: 99999,
        background: '#222',
        color: '#fff',
        padding: '8px 12px',
        borderRadius: '4px',
        fontSize: '12px',
        boxShadow: '0 4px 12px rgba(0,0,0,0.3)',
        pointerEvents: 'auto',
        display: 'none',
        lineHeight: '1.6'
    }).appendTo('body');

    $tooltip.on('mouseenter', function() {
        if (hideTimer) clearTimeout(hideTimer);
    }).on('mouseleave', function() {
        hideTimer = setTimeout(function() { $tooltip.hide(); }, 200);
    });

    function renderTooltipHtml(items) {
        if (!items || items.length === 0) {
            return '<span style="color:#bbb;">Aucune pièce trouvée.</span>';
        }
        var links = [];
        $.each(items, function(_, item) {
            links.push('<a href="' + item.url + '" target="_blank" style="color:#7cc8ff; text-decoration:underline; display:block;">' + item.label + '</a>');
        });
        return links.join('');
    }

    $('table.tagtable.liste[data-projet-id]').each(function() {
        var $table   = $(this);
        var projetId = $table.attr('data-projet-id');
        var urlAjax  = $table.attr('data-ajax-url');
        var headers  = [];

        $table.find('tr.liste_titre').last().find('th').each(function(idx) {
            headers[idx] = $(this).text().trim();
        });

        var mapCols = [
            { idx: headers.indexOf('llx_facture'),       type: 'tab_fac' },
            { idx: headers.indexOf('Compta FAC'),        type: 'cpt_fac' },
            { idx: headers.indexOf('llx_facture_fourn'), type: 'tab_faf' },
            { idx: headers.indexOf('Compta FAF'),        type: 'cpt_faf' }
        ];

        $table.find('tr.oddeven').each(function() {
            var $cells = $(this).find('td');
            if ($cells.length === 0) return;

            var mois = $cells.eq(0).text().trim();
            if (!/^\d{4}-\d{2}$/.test(mois)) return;

            $.each(mapCols, function(_, col) {
                if (col.idx !== -1) {
                    $cells.eq(col.idx)
                          .attr('data-ac-type', col.type)
                          .attr('data-ac-projet', projetId)
                          .attr('data-ac-mois', mois)
                          .attr('data-ac-ajax', urlAjax)
                          .css('cursor', 'pointer');
                }
            });
        });
    });

    $(document).on('mouseenter', 'td[data-ac-type]', function() {
        if (hideTimer) clearTimeout(hideTimer);

        var $cell    = $(this);
        var type     = $cell.attr('data-ac-type');
        var projetId = $cell.attr('data-ac-projet');
        var mois     = $cell.attr('data-ac-mois');
        var urlAjax  = $cell.attr('data-ac-ajax');
        var cacheKey = type + '_' + projetId + '_' + mois;
        var offset   = $cell.offset();

        $tooltip.css({
            top: offset.top + $cell.outerHeight() + 2,
            left: Math.max(10, offset.left)
        }).show();

        if (tooltipCache[cacheKey]) {
            $tooltip.html(renderTooltipHtml(tooltipCache[cacheKey]));
        } else {
            $tooltip.html('Chargement...');
            $.getJSON(urlAjax, { type: type, projet_id: projetId, mois: mois }, function(data) {
                tooltipCache[cacheKey] = data.items || [];
                if ($tooltip.is(':visible')) {
                    $tooltip.html(renderTooltipHtml(tooltipCache[cacheKey]));
                }
            });
        }
    }).on('mouseleave', 'td[data-ac-type]', function() {
        hideTimer = setTimeout(function() { $tooltip.hide(); }, 250);
    });
});
