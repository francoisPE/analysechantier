$(document).ready(function() {
    // 1. Filtrage dynamique sur la page Orphelins
    $(document).on("change", "select[name='projet_id']", function() {
        var projId = $(this).val();
        var container = $(this).closest(".div-table-responsive");
        var tasksByProject = container.data("tasks") || {};
        var taskSelects = container.find("select[name^='line_task']");

        taskSelects.empty();
        taskSelects.append('<option value="0">-- Choisir la tâche --</option>');

        if (projId > 0 && tasksByProject[projId]) {
            $.each(tasksByProject[projId], function(index, task) {
                taskSelects.append($("<option></option>").attr("value", task.id).text(task.label));
            });
        }
        taskSelects.trigger("change");
    });

    // Fonction utilitaire de sauvegarde AJAX + rafraichissement du recapitulatif
    function saveFormAjax(form, isOrphelinPage) {
        var url = form.attr("action") || window.location.href;
        var formData = form.serialize() + "&ajax=1";
        var submitBtn = form.find("input[type='submit'], button[type='submit']");
        var originalText = submitBtn.val() || submitBtn.text();

        submitBtn.prop("disabled", true);
        if (submitBtn.is("input")) submitBtn.val("Enregistrement...");
        else submitBtn.text("Enregistrement...");

        $.ajax({
            type: "POST",
            url: url,
            data: formData,
            dataType: "json",
            success: function(response) {
                if (response && response.status === "ok") {
                    if (typeof $.jnotify === "function") {
                        $.jnotify(response.message, "ok");
                    }

                    if (isOrphelinPage) {
                        var parentProjectBox = form.closest(".cadre-projet-orphelin");
                        form.fadeOut(300, function() {
                            $(this).remove();
                            if (parentProjectBox.length > 0 && parentProjectBox.find("form").length === 0) {
                                parentProjectBox.fadeOut(200, function() { $(this).remove(); });
                            }
                        });
                    } else {
                        form.find("table").css("outline", "2px solid #28a745");
                        setTimeout(function() {
                            form.find("table").css("outline", "none");
                        }, 1000);

                        if ($("#recap-container").length > 0) {
                            $("#recap-container").css("opacity", "0.5").load(window.location.href + " #recap-container > *", function() {
                                $(this).css("opacity", "1");
                            });
                        }
                    }
                } else {
                    var errMsg = (response && response.message) ? response.message : "Erreur lors de l'enregistrement.";
                    if (typeof $.jnotify === "function") {
                        $.jnotify(errMsg, "error", true);
                    } else {
                        alert(errMsg);
                    }
                }
            },
            error: function() {
                alert("Erreur de communication avec le serveur.");
            },
            complete: function() {
                submitBtn.prop("disabled", false);
                if (submitBtn.is("input")) submitBtn.val(originalText);
                else submitBtn.text(originalText);
            }
        });
    }

    // 2. Interception de la soumission des formulaires
    $(document).on("submit", "form.ajax-save-form", function(e) {
        e.preventDefault();
        var isOrphelin = $(this).hasClass("is-orphelin-form");
        saveFormAjax($(this), isOrphelin);
    });

    // 3. Bouton "Affecter tout" (Devis & Factures Fournisseurs)
    $(document).on("click", ".btn-assign-all-devis", function(e) {
        e.preventDefault();
        var form = $(this).closest("form");
        var taskId = form.find(".assign-all-devis").val();
        if (taskId !== "") {
            form.find("select[name^='dev_line_task']").val(taskId);
            form.submit();
        } else {
            alert("Veuillez d'abord sélectionner une tâche dans la liste.");
        }
    });

    // 4. Bouton "Affecter section" (Chapitres/Titres de Devis)
    $(document).on("click", ".btn-assign-section-devis", function(e) {
        e.preventDefault();
        var currentRow = $(this).closest("tr");
        var taskId = currentRow.find(".assign-section-devis").val();
        if (taskId !== "") {
            var nextRows = currentRow.nextAll("tr");
            nextRows.each(function() {
                if ($(this).hasClass("row-titre-devis")) {
                    return false;
                }
                $(this).find("select[name^='dev_line_task']").val(taskId);
            });
            $(this).closest("form").submit();
        } else {
            alert("Veuillez d'abord sélectionner une tâche pour cette section.");
        }
    });

    // 5. Affecter tout un Tiers a un Projet (Orphelins Bloc 1)
    $(document).on("click", ".btn-assign-tiers-projet", function(e) {
        e.preventDefault();
        var form = $(this).closest("form");
        var projId = form.find(".select-tiers-projet").val();
        if (projId > 0) {
            form.find("select[name^='fac_projet']").val(projId).trigger("change");
            form.submit();
        } else {
            alert("Veuillez d'abord sélectionner un projet pour ce tiers.");
        }
    });

    // 6. Affecter toutes les lignes d'un Tiers a une Tache (Orphelins Bloc 2)
    $(document).on("click", ".btn-assign-tiers-task", function(e) {
        e.preventDefault();
        var form = $(this).closest("form");
        var taskId = form.find(".select-tiers-task").val();
        if (taskId !== "") {
            form.find("select[name^='line_task']").val(taskId);
            form.submit();
        } else {
            alert("Veuillez d'abord sélectionner une tâche pour ce tiers.");
        }
    });
});
