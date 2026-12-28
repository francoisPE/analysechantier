jQuery(document).ready(function($) {
    // Affectation en masse sur tout un devis
    $(document).on('change', '.ac-bulk-propal-select', function() {
        var val = $(this).val();
        if (!val || val === '0') {
            return;
        }
        var pid = $(this).attr('data-propal-id');
        $('.ac-propal-table[data-propal-id="' + pid + '"] select.ac-line-task-select').val(val).trigger('change');
    });

    // Affectation en masse sur une section et ses sous-sections
    $(document).on('change', '.ac-bulk-section-select', function() {
        var val = $(this).val();
        if (!val || val === '0') {
            return;
        }
        var baseLvl = parseInt($(this).attr('data-section-level') || '0', 10);
        var $tr = $(this).closest('tr').next('tr');
        while ($tr.length > 0) {
            var $secSel = $tr.find('select.ac-bulk-section-select');
            if ($secSel.length > 0) {
                var nextLvl = parseInt($secSel.attr('data-section-level') || '0', 10);
                if (nextLvl <= baseLvl) {
                    break;
                }
            }
            $tr.find('select.ac-line-task-select').val(val).trigger('change');
            $tr = $tr.next('tr');
        }
    });
});
