jQuery(document).ready(function($) {
    if (window.location.href.indexOf('/analysechantier/') === -1) {
        return;
    }

    function parseMontant(text) {
        if (!text) return 0;
        var cleaned = text.replace(/€/g, '')
                          .replace(/\s+/g, '')
                          .replace(/\u00a0/g, '')
                          .replace(/,/g, '.')
                          .replace(/[^0-9.-]/g, '');
        var val = parseFloat(cleaned);
        return isNaN(val) ? 0 : val;
    }

    function formatEcart(val) {
        return val.toFixed(2).replace('.', ',') + ' €';
    }

    function createBadge(reasons, urlControle, year) {
        var title = reasons.join(' | ');
        var targetUrl = urlControle + (year ? '?year=' + year : '');
        return ' <a href="' + targetUrl + '" class="ac-js-badge" title="' + title.replace(/"/g, '&quot;') + '">' +
               '<span class="badge badge-status8 marginleftonlyshort">!</span></a>';
    }

    var currentYear = $('input[name="year"]').val() || '';

    // 1. Badges dynamiques sur les tableaux de contrôle
    $('table.tagtable.liste[data-seuil]').each(function() {
        var $table      = $(this);
        var seuilEcart  = parseFloat($table.attr('data-seuil')) || 0.01;
        var urlControle = $table.attr('data-controle-url') || 'controle.php';
        var headers     = [];

        $table.find('tr.liste_titre').last().find('th').each(function(idx) {
            headers[idx] = $(this).text().trim();
        });

        var idxDispFac = headers.indexOf('FAC Dispatché');
        var idxOrphFac = headers.indexOf('FAC Orphelin');
        var idxTabFac  = headers.indexOf('llx_facture');
        var idxCptFac  = headers.indexOf('Compta FAC');

        var idxDispFaf = headers.indexOf('FAF Dispatché');
        var idxOrphFaf = headers.indexOf('FAF Orphelin');
        var idxTabFaf  = headers.indexOf('llx_facture_fourn');
        var idxCptFaf  = headers.indexOf('Compta FAF');

        if (idxDispFac !== -1 && idxTabFac !== -1) {
            var anyMonthAlertFac = false;
            var anyMonthAlertFaf = false;

            $table.find('tr.oddeven').each(function() {
                var $cells = $(this).find('td');
                if ($cells.length === 0) return;

                // VENTES (FAC)
                var dispFac = parseMontant($cells.eq(idxDispFac).text());
                var orphFac = idxOrphFac !== -1 ? parseMontant($cells.eq(idxOrphFac).text()) : 0;
                var tabFac  = parseMontant($cells.eq(idxTabFac).text());
                var cptFac  = idxCptFac !== -1 ? parseMontant($cells.eq(idxCptFac).text()) : 0;

                var reasonsFac = [];
                if (Math.abs(orphFac) >= seuilEcart) {
                    reasonsFac.push('FAC Orphelin non ventilé : ' + formatEcart(orphFac));
                }
                var diffTabFac = (dispFac + orphFac) - tabFac;
                if (Math.abs(diffTabFac) >= seuilEcart) {
                    reasonsFac.push('Écart vs llx_facture : ' + formatEcart(diffTabFac));
                }
                if (idxCptFac !== -1 && Math.abs(cptFac) >= seuilEcart && Math.abs(dispFac - cptFac) >= seuilEcart) {
                    reasonsFac.push('Écart vs Compta FAC : ' + formatEcart(dispFac - cptFac));
                }

                if (reasonsFac.length > 0) {
                    anyMonthAlertFac = true;
                    if ($cells.eq(idxDispFac).find('.ac-js-badge').length === 0) {
                        $cells.eq(idxDispFac).append(createBadge(reasonsFac, urlControle, currentYear));
                        $cells.eq(idxDispFac).css('background-color', '#fff4f4');
                    }
                }

                // ACHATS (FAF)
                if (idxDispFaf !== -1 && idxTabFaf !== -1) {
                    var dispFaf = parseMontant($cells.eq(idxDispFaf).text());
                    var orphFaf = idxOrphFaf !== -1 ? parseMontant($cells.eq(idxOrphFaf).text()) : 0;
                    var tabFaf  = parseMontant($cells.eq(idxTabFaf).text());
                    var cptFaf  = idxCptFaf !== -1 ? parseMontant($cells.eq(idxCptFaf).text()) : 0;

                    var reasonsFaf = [];
                    if (Math.abs(orphFaf) >= seuilEcart) {
                        reasonsFaf.push('FAF Orphelin non ventilé : ' + formatEcart(orphFaf));
                    }
                    var diffTabFaf = (dispFaf + orphFaf) - tabFaf;
                    if (Math.abs(diffTabFaf) >= seuilEcart) {
                        reasonsFaf.push('Écart vs llx_facture_fourn : ' + formatEcart(diffTabFaf));
                    }
                    if (idxCptFaf !== -1 && Math.abs(cptFaf) >= seuilEcart && Math.abs(dispFaf - cptFaf) >= seuilEcart) {
                        reasonsFaf.push('Écart vs Compta FAF : ' + formatEcart(dispFaf - cptFaf));
                    }

                    if (reasonsFaf.length > 0) {
                        anyMonthAlertFaf = true;
                        if ($cells.eq(idxDispFaf).find('.ac-js-badge').length === 0) {
                            $cells.eq(idxDispFaf).append(createBadge(reasonsFaf, urlControle, currentYear));
                            $cells.eq(idxDispFaf).css('background-color', '#fff4f4');
                        }
                    }
                }
            });

            // Ligne de Total Projet
            $table.find('tr.liste_total').each(function() {
                var $cells = $(this).find('td');
                if ($cells.length === 0) return;

                var dispFac = parseMontant($cells.eq(idxDispFac).text());
                var orphFac = idxOrphFac !== -1 ? parseMontant($cells.eq(idxOrphFac).text()) : 0;
                var tabFac  = parseMontant($cells.eq(idxTabFac).text());
                var diffTotFac = (dispFac + orphFac) - tabFac;

                if ((anyMonthAlertFac || Math.abs(diffTotFac) >= seuilEcart) && $cells.eq(idxDispFac).find('.ac-js-badge').length === 0) {
                    var msgFac = Math.abs(diffTotFac) >= seuilEcart ? ['Écart total vs llx_facture : ' + formatEcart(diffTotFac)] : ['Écart ou orphelins détectés sur un ou plusieurs mois'];
                    $cells.eq(idxDispFac).append(createBadge(msgFac, urlControle, currentYear));
                    $cells.eq(idxDispFac).css('background-color', '#fff4f4');
                }

                if (idxDispFaf !== -1 && idxTabFaf !== -1) {
                    var dispFaf = parseMontant($cells.eq(idxDispFaf).text());
                    var orphFaf = idxOrphFaf !== -1 ? parseMontant($cells.eq(idxOrphFaf).text()) : 0;
                    var tabFaf  = parseMontant($cells.eq(idxTabFaf).text());
                    var diffTotFaf = (dispFaf + orphFaf) - tabFaf;

                    if ((anyMonthAlertFaf || Math.abs(diffTotFaf) >= seuilEcart) && $cells.eq(idxDispFaf).find('.ac-js-badge').length === 0) {
                        var msgFaf = Math.abs(diffTotFaf) >= seuilEcart ? ['Écart total vs llx_facture_fourn : ' + formatEcart(diffTotFaf)] : ['Écart ou orphelins détectés sur un ou plusieurs mois'];
                        $cells.eq(idxDispFaf).append(createBadge(msgFaf, urlControle, currentYear));
                        $cells.eq(idxDispFaf).css('background-color', '#fff4f4');
                    }
                }
            });
        }
    });

    // 2. Mise en évidence des badges PHP sur tabs/index.php
    $('span.badge-status8').each(function() {
        var $cell = $(this).closest('td');
        if ($cell.length > 0 && $cell.closest('table.tagtable').length > 0) {
            $cell.css('background-color', '#fff4f4');
        }
    });
});
