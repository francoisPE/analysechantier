jQuery(document).ready(function($) {
    var $box = $('#ac-progress-box');
    if ($box.length === 0) {
        return;
    }

    var stepUrl      = $box.attr('data-step-url');
    var year         = parseInt($box.attr('data-year') || '0', 10);
    var projectId    = parseInt($box.attr('data-project-id') || '0', 10);
    var statusFilter = $box.attr('data-status-filter') || '';
    var showAll      = parseInt($box.attr('data-show-all') || '0', 10);
    var selfUrl      = $box.attr('data-self-url') || '';
    var msgNoData    = $box.attr('data-msg-no-data') || '';
    var msgNoAnomaly = $box.attr('data-msg-no-anomaly') || '';
    var msgShowAll   = $box.attr('data-msg-show-all') || '';

    var $bar = $('#ac-progress-bar');
    var $pct = $('#ac-progress-pct');
    var $lbl = $('#ac-progress-label');
    var $res = $('#ac-results-container');
    var $sum = $('#ac-summary-box');

    $.getJSON(stepUrl, { step: 'list', year: year, project_id: projectId, status_filter: statusFilter })
    .done(function(data) {
        var projects  = Array.isArray(data && data.projects) ? data.projects : new Array();
        var hasCompta = (data && data.has_compta) ? 1 : 0;
        var total     = projects.length;

        if (total === 0) {
            $box.hide();
            $res.html('<div class="opacitymedium">' + $('<div>').text(msgNoData).html() + '</div>');
            return;
        }

        var idx = 0;
        var shown = 0;
        var hiddenOk = 0;

        function nextProject() {
            if (idx >= total) {
                $bar.css('width', '100%');
                $pct.text('100 %');
                setTimeout(function() { $box.fadeOut(200); }, 300);

                if (!showAll && hiddenOk > 0) {
                    var link = selfUrl + '?year=' + year + '&status_filter=' + encodeURIComponent(statusFilter) + '&show_all=1';
                    $sum.html('<div class="info" style="margin-bottom:10px;"><strong>' + shown + '</strong> chantier(s) avec anomalie affiché(s) — <strong>' + hiddenOk + '</strong> chantier(s) conforme(s) masqué(s). <a href="' + link + '">' + $('<div>').text(msgShowAll).html() + '</a></div>');
                }
                if (shown === 0) {
                    $res.html('<div class="opacitymedium">' + $('<div>').text(!showAll ? msgNoAnomaly : msgNoData).html() + '</div>');
                }
                return;
            }

            var proj   = projects[idx];
            var pctVal = Math.round((idx / total) * 100);
            $bar.css('width', pctVal + '%');
            $pct.text(pctVal + ' %');
            $lbl.text('Analyse chantier ' + (idx + 1) + ' / ' + total + ' : ' + proj.ref + ' - ' + proj.titre);

            $.getJSON(stepUrl, { step: 'compute', year: year, project_id: proj.id, has_compta: hasCompta, show_all: showAll })
            .done(function(resp) {
                if (resp && resp.show && resp.html) {
                    $res.append(resp.html);
                    shown++;
                } else if (!showAll) {
                    hiddenOk++;
                }
            })
            .always(function() {
                idx++;
                nextProject();
            });
        }

        nextProject();
    })
    .fail(function() {
        $lbl.text('Erreur lors du chargement des chantiers.');
    });
});
