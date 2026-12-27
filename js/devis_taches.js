jQuery(document).ready(function($) {
    $(document).on('click', '#ac-toggle-quick-task', function(e) {
        e.preventDefault();
        $('#ac-quick-task-box').slideToggle(150);
    });

    $(document).on('change', '.ac-section-task-select', function() {
        var $sel      = $(this);
        var taskId    = $sel.val();
        var sectionId = $sel.attr('data-section-id');
        if (!sectionId) {
            return;
        }

        $('select.ac-line-task-select[data-section-id="' + sectionId + '"]').each(function() {
            $(this).val(taskId).trigger('change');
        });
    });
});
