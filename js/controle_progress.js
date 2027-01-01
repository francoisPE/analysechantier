jQuery(document).ready(function($) {
    var $box = $('#ac-progress-box');
    if ($box.length === 0) {
        return;
    }

    if ($('#ac-progress-style').length === 0) {
        $('<style id="ac-progress-style">'
            + '@keyframes ac-stripes { 0% { background-position: 28px 0; } 100% { background-position: 0 0; } }'
            + '.ac-bar-working { background-image: linear-gradient(45deg, rgba(255,255,255,.22) 25%, transparent 25%, transparent 50%, rgba(255,255,255,.22) 50%, rgba(255,255,255,.22) 75%, transparent 75%, transparent); background-size: 28px 28px; animation: ac-stripes 0.8s linear infinite; }'
            + '</style>'
        ).appendTo('head');
    }

    var stepUrl      = $box.attr('data-step-url');
    var projectId    = parseInt($box.attr('data-project-id') || '0', 10);
    var statusFilter = $box.attr('data-status-filter') || '';
    var showAll      = parseInt($box.attr('data-show-all') || '0', 10);
    var selfUrl      = $box.attr('data-self-url') || '';
    var msgNoData    = $box.attr('data-msg-no-data') || 'Aucune donnée disponible.';
    var msgNoAnomaly = $box.attr('data-msg-no-anomaly') || 'Aucune anomalie détectée (tous les chantiers sont conformes).';
    var msgShowAll   = $box.attr('data-msg-show-all') || 'Afficher aussi les chantiers sans écart';

    var $bar = $('#ac-progress-bar').addClass('ac-bar-working');
    var $pct = $('#ac-progress-pct');
    var $lbl = $('#ac-progress-label');
    var $res = $('#ac-results-container');
    var $sum = $('#ac-summary-box');

    var colKeys = ['disp_fac', 'cotraitance_fac', 'cotraitance', 'penalite', 'cie', 'revision', 'autre_tiers', 'orph_fac', 'tab_fac', 'tab_fac_brouillon', 'tab_fac_autre_tiers', 'cpt_fac', 'wec_fae', 'rg', 'prorata', 'disp_faf', 'orph_faf', 'tab_faf', 'tab_faf_brouillon', 'cpt_faf'];

    function fmtEuro(val) {
        var n = Math.round((parseFloat(val) || 0) * 100) / 100;
        var parts = n.toFixed(2).split('.');
        parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
        return parts.join(',') + ' €';
    }

    function setProgress(val, htmlLabel) {
        var p = Math.max(0, Math.min(100, Math.round(val)));
        $bar.css('width', p + '%');
        $pct.text(p + ' %');
        if (htmlLabel !== undefined) {
            $lbl.html(htmlLabel);
        }
    }

    function buildTotalFooter(totals, hasCompta, marcHt) {
        var facBr = (Math.abs(totals.tab_fac_brouillon || 0) >= 0.005)
            ? '<br><span class="opacitymedium small"><em>+ ' + fmtEuro(totals.tab_fac_brouillon) + ' (brouillon)</em></span>'
            : '';
        var fafBr = (Math.abs(totals.tab_faf_brouillon || 0) >= 0.005)
            ? '<br><span class="opacitymedium small"><em>+ ' + fmtEuro(totals.tab_faf_brouillon) + ' (brouillon)</em></span>'
            : '';
        var totPctHtml = (marcHt > 0)
            ? '<strong>' + ((totals.disp_fac / marcHt) * 100).toFixed(1).replace('.', ',') + ' %</strong>'
            : '<span class="opacitymedium">-</span>';

        var tr = '<tr class="liste_total"><td><strong>Total</strong></td>';
        tr += '<td class="right" style="border-left:1px solid #ccc;"><strong>' + fmtEuro(totals.disp_fac) + '</strong></td>';
        tr += '<td class="right nowraponall">' + totPctHtml + '</td>';
        tr += '<td class="right"><strong>' + fmtEuro(totals.cotraitance_fac) + '</strong></td>';
        tr += '<td class="right"><strong>' + fmtEuro(totals.cotraitance) + '</strong></td>';
        tr += '<td class="right"><strong>' + fmtEuro(totals.penalite) + '</strong></td>';
        tr += '<td class="right"><strong>' + fmtEuro(totals.cie) + '</strong></td>';
        tr += '<td class="right"><strong>' + fmtEuro(totals.revision) + '</strong></td>';
        tr += '<td class="right"><strong>' + fmtEuro(totals.autre_tiers) + '</strong></td>';
        tr += '<td class="right"><strong>' + fmtEuro(totals.orph_fac) + '</strong></td>';
        tr += '<td class="right" style="border-left:1px dashed #ccc;"><strong>' + fmtEuro(totals.tab_fac) + '</strong>' + facBr + '</td>';
        tr += '<td class="right"><strong>' + fmtEuro(totals.tab_fac_autre_tiers) + '</strong></td>';
        tr += '<td class="right"><strong>' + (hasCompta ? fmtEuro(totals.cpt_fac) : '-') + '</strong></td><td></td>';
        tr += '<td class="right" style="border-left:1px solid #ccc;"><strong>' + fmtEuro(totals.wec_fae) + '</strong></td>';
        tr += '<td class="right"><strong>' + fmtEuro(totals.rg) + '</strong></td>';
        tr += '<td class="right"><strong>' + fmtEuro(totals.prorata) + '</strong></td>';
        tr += '<td class="right" style="border-left:1px solid #ccc;"><strong>' + fmtEuro(totals.disp_faf) + '</strong></td>';
        tr += '<td class="right"><strong>' + fmtEuro(totals.orph_faf) + '</strong></td>';
        tr += '<td class="right"><strong>' + fmtEuro(totals.tab_faf) + '</strong>' + fafBr + '</td>';
        tr += '<td class="right"><strong>' + (hasCompta ? fmtEuro(totals.cpt_faf) : '-') + '</strong></td><td></td></tr>';
        return tr;
    }
    setProgress(2, '<i class="fas fa-spinner fa-spin marginrightonly"></i>Recherche des chantiers et lignes mensuelles...');

    $.getJSON(stepUrl, { step: 'list', project_id: projectId, status_filter: statusFilter })
    .done(function(data) {
        var projects  = Array.isArray(data && data.projects) ? data.projects : new Array();
        var hasCompta = (data && data.has_compta) ? 1 : 0;

        var queue = new Array();
        for (var i = 0; i < projects.length; i++) {
            var pr = projects[i];
            var ms = Array.isArray(pr.months) ? pr.months : new Array();
            for (var j = 0; j < ms.length; j++) {
                queue.push({ proj: pr, ym: ms[j], isFirst: (j === 0), isLast: (j === ms.length - 1) });
            }
        }

        var totalRows = queue.length;
        if (totalRows === 0) {
            $box.hide();
            $res.html('<div class="opacitymedium">' + $('<div>').text(msgNoData).html() + '</div>');
            return;
        }

        var rIdx      = 0;
        var shownProj = 0;
        var hidOkProj = 0;
        var curTotals = {};
        var curHasPb  = false;

        function resetProjAcc() {
            curTotals = {};
            for (var k = 0; k < colKeys.length; k++) { curTotals[colKeys[k]] = 0; }
            curHasPb = false;
        }

        function processNextRow() {
            if (rIdx >= totalRows) {
                $bar.removeClass('ac-bar-working');
                setProgress(100, '<i class="fas fa-check marginrightonly"></i>Construction terminée (' + totalRows + ' ligne(s)).');
                setTimeout(function() { $box.fadeOut(250); }, 400);

                if (!showAll && hidOkProj > 0) {
                    var link = selfUrl + '?status_filter=' + encodeURIComponent(statusFilter) + '&show_all=1';
                    $sum.html('<div class="info" style="margin-bottom:10px;"><strong>' + shownProj + '</strong> chantier(s) avec anomalie affiché(s) — <strong>' + hidOkProj + '</strong> chantier(s) conforme(s) masqué(s). <a href="' + link + '">' + $('<div>').text(msgShowAll).html() + '</a></div>');
                }
                if (shownProj === 0) {
                    $res.html('<div class="opacitymedium">' + $('<div>').text(!showAll ? msgNoAnomaly : msgNoData).html() + '</div>');
                }
                return;
            }

            var item     = queue[rIdx];
            var pr       = item.proj;
            var pctVal   = Math.max(3, Math.round((rIdx / totalRows) * 100));
            var safeDesc = $('<div>').text(pr.ref + ' (' + item.ym + ')').html();
            setProgress(pctVal, '<i class="fas fa-spinner fa-spin marginrightonly"></i>Ligne <strong>' + (rIdx + 1) + ' / ' + totalRows + '</strong> : ' + safeDesc);

            var ensureHeader = item.isFirst
                ? $.getJSON(stepUrl, { step: 'header', project_id: pr.id }).done(function(hResp) {
                    resetProjAcc();
                    if (hResp && hResp.html) {
                        $res.append(hResp.html);
                    }
                })
                : $.Deferred().resolve().promise();

            ensureHeader.done(function() {
                $.getJSON(stepUrl, { step: 'row', project_id: pr.id, ym: item.ym, has_compta: hasCompta })
                .done(function(rResp) {
                    if (rResp && rResp.html) {
                        $('#ac-proj-table-' + pr.id + ' tbody').append(rResp.html);
                    }
                    if (rResp && rResp.values) {
                        for (var k = 0; k < colKeys.length; k++) {
                            var key = colKeys[k];
                            curTotals[key] += (parseFloat(rResp.values[key]) || 0);
                        }
                    }
                    if (rResp && rResp.has_problem) {
                        curHasPb = true;
                    }
                    if (item.isLast) {
                        var marcHt = parseFloat($('#ac-proj-table-' + pr.id + ' tbody td[data-market-ht]').first().attr('data-market-ht') || '0') || 0;
                        $('#ac-proj-table-' + pr.id + ' tfoot').html(buildTotalFooter(curTotals, hasCompta, marcHt));
                        if (!showAll && !curHasPb) {
                            $('#ac-proj-block-' + pr.id).remove();
                            hidOkProj++;
                        } else {
                            shownProj++;
                        }
                    }
                    rIdx++;
                    processNextRow();
                })
                .fail(function(jqXHR, textStatus) {
                    var snippet = (jqXHR.responseText || '').replace(/<[^>]*>/g, ' ').trim().substring(0, 120);
                    $bar.removeClass('ac-bar-working').css('background-color', '#b30000');
                    $lbl.html('<span style="color:#b30000; font-weight:bold;">Erreur ligne ' + safeDesc + ' (HTTP ' + jqXHR.status + ' / ' + textStatus + ') : ' + $('<div>').text(snippet).html() + '</span>');
                });
            });
        }

        processNextRow();
    })
    .fail(function(jqXHR, textStatus) {
        var snippet = (jqXHR.responseText || '').replace(/<[^>]*>/g, ' ').trim().substring(0, 120);
        $bar.removeClass('ac-bar-working').css('background-color', '#b30000');
        $lbl.html('<span style="color:#b30000; font-weight:bold;">Erreur récupération liste (HTTP ' + jqXHR.status + ' / ' + textStatus + ') : ' + $('<div>').text(snippet).html() + '</span>');
    });
});
