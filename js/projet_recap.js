jQuery(document).ready(function($) {
    // 1. Dépliage / Repliage des colonnes mois n-1 .. mois n-6
    $(document).on('click', '#ac-toggle-months', function(e) {
        e.preventDefault();
        var $btn = $(this);
        var expanded = $btn.attr('data-expanded') === '1';
        if (expanded) {
            $('.ac-col-prev-month').hide();
            $btn.attr('data-expanded', '0').text('+');
        } else {
            $('.ac-col-prev-month').show();
            $btn.attr('data-expanded', '1').text('-');
        }
    });

    // 2. Dépliage / Repliage des lignes de devis (non affectés ou par tâche)
    $(document).on('click', '.ac-toggle-devis', function(e) {
        e.preventDefault();
        var $btn = $(this);
        var targetClass = $btn.attr('data-target');
        var expanded = $btn.attr('data-expanded') === '1';
        if (expanded) {
            $('.' + targetClass).hide();
            $btn.attr('data-expanded', '0').text('+');
        } else {
            $('.' + targetClass).show();
            $btn.attr('data-expanded', '1').text('-');
        }
    });
});
