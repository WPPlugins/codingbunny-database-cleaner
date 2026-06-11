(function () {
    "use strict";

    var i18n = window.cbdcData && window.cbdcData.noResultsFound ? window.cbdcData : { noResultsFound: "No results found.", autoloadUpdated: "Autoload updated" };

    var BULK_GROUPS = ["cron", "transient", "posttype", "posts", "comments", "termmeta", "commentmeta", "usermeta", "postmeta", "options", "tr", "oembed", "as", "logs"];

    function removeElement(el) {
        if (el && el.parentNode) {
            el.parentNode.removeChild(el);
        }
    }

    function onAutoloadSelectChange(e) {
        if (e.target && e.target.classList.contains("cbdc-autoload-select") && e.target.form) {
            e.target.form.submit();
        }
    }

    function initClientSearch() {
        var searchInput = document.getElementById("cbdc-search-input");
        if (!searchInput) {
            return;
        }

        var timer = null;

        searchInput.addEventListener("input", function () {
            clearTimeout(timer);
            timer = setTimeout(function () {
                var term = searchInput.value;
                var statusSelect = document.getElementById("cbdc-as-status-filter");
                var base = statusSelect ? statusSelect.getAttribute("data-redirect-base") : null;

                if (!base) {
                    return;
                }

                var url = base.replace(/([?&])cbdc_search=[^&]*/g, "").replace(/([?&])paged=[^&]*/g, "");
                var separator = url.indexOf("?") !== -1 ? "&" : "?";
                url = url + separator + "paged=1";

                if (term !== "") {
                    url = url + "&cbdc_search=" + encodeURIComponent(term);
                }

                window.location.href = url;
            }, 500);
        });
    }

    function initLogSearch() {
        var searchInput = document.getElementById("cbdc-log-search-input");
        if (!searchInput) {
            return;
        }

        var timer = null;

        searchInput.addEventListener("input", function () {
            clearTimeout(timer);
            timer = setTimeout(function () {
                var term = searchInput.value;
                var logTypeSelect = document.getElementById("cbdc-as-log-type-filter");
                var base = logTypeSelect ? logTypeSelect.getAttribute("data-redirect-base") : null;

                if (!base) {
                    return;
                }

                var url = base.replace(/([?&])cbdc_search=[^&]*/g, "").replace(/([?&])paged=[^&]*/g, "");
                var separator = url.indexOf("?") !== -1 ? "&" : "?";
                url = url + separator + "paged=1";

                if (term !== "") {
                    url = url + "&cbdc_search=" + encodeURIComponent(term);
                }

                window.location.href = url;
            }, 500);
        });
    }

    function dismissAutoloadNotices() {
        setTimeout(function () {
            document.querySelectorAll(".notice").forEach(function (el) {
                if (el.textContent.indexOf(i18n.autoloadUpdated) === -1) {
                    return;
                }

                el.style.transition = "opacity 0.2s";
                el.style.opacity = "0";

                setTimeout(function () {
                    el.style.transition = "max-height 0.2s, margin 0.2s, padding 0.2s";
                    el.style.overflow = "hidden";
                    el.style.maxHeight = "0";
                    el.style.marginTop = "0";
                    el.style.marginBottom = "0";
                    el.style.paddingTop = "0";
                    el.style.paddingBottom = "0";

                    setTimeout(function () {
                        removeElement(el);
                    }, 200);
                }, 200);
            });
        }, 2000);
    }

    function updateBulkButtonState(group) {
        var itemClass = ".cbdc-bulk-check-item-" + group;
        var bulkButton = document.getElementById("cbdc-bulk-delete-selected-" + group);
        var countSpan = document.getElementById("cbdc-bulk-selected-" + group + "-count");
        var checkboxes = Array.from(document.querySelectorAll(itemClass));
        var checkedCount = checkboxes.filter(function (cb) {
            return cb.checked;
        }).length;

        if (bulkButton) {
            bulkButton.disabled = checkedCount === 0;
        }

        if (countSpan) {
            countSpan.textContent = checkedCount > 0 ? "(" + checkedCount + ")" : "";
            countSpan.style.display = checkedCount > 0 ? "" : "none";
        }
    }

    function setupBulkCheckboxes(group) {
        var checkAll = document.getElementById("cbdc-bulk-check-all-" + group);
        var itemClass = ".cbdc-bulk-check-item-" + group;

        if (checkAll) {
            checkAll.addEventListener("change", function () {
                document.querySelectorAll(itemClass).forEach(function (box) {
                    box.checked = checkAll.checked;
                });
                updateBulkButtonState(group);
            });
        }

        document.querySelectorAll(itemClass).forEach(function (box) {
            box.addEventListener("change", function () {
                if (checkAll) {
                    var all = Array.from(document.querySelectorAll(itemClass));
                    checkAll.checked =
                        box.checked &&
                        all.every(function (b) {
                            return b.checked;
                        });
                }
                updateBulkButtonState(group);
            });
        });

        updateBulkButtonState(group);
    }

    function initTablesCheckboxes() {
        var checkAll = document.getElementById("cbdc-bulk-check-all-tables");
        if (!checkAll) {
            return;
        }

        function updateTablesBulkButtons() {
            var deletable   = document.querySelectorAll(".cbdc-bulk-check-item-tables-delete:checked").length;
            var optimizable = document.querySelectorAll(".cbdc-bulk-check-item-tables-optimize:checked").length;

            var btnDelete     = document.getElementById("cbdc-bulk-delete-selected-tables");
            var btnOptimize   = document.getElementById("cbdc-bulk-optimize-selected-tables");
            var countDelete   = document.getElementById("cbdc-bulk-selected-tables-count");
            var countOptimize = document.getElementById("cbdc-bulk-selected-tables-optimize-count");

            if (btnDelete) btnDelete.disabled = deletable === 0;
            if (countDelete) {
                countDelete.textContent = deletable > 0 ? "(" + deletable + ")" : "";
                countDelete.style.display = deletable > 0 ? "" : "none";
            }

            if (btnOptimize) btnOptimize.disabled = optimizable === 0;
            if (countOptimize) {
                countOptimize.textContent = optimizable > 0 ? "(" + optimizable + ")" : "";
                countOptimize.style.display = optimizable > 0 ? "" : "none";
            }
        }

        checkAll.addEventListener("change", function () {
            document.querySelectorAll(".cbdc-bulk-check-item-tables").forEach(function (cb) {
                cb.checked = checkAll.checked;
            });
            updateTablesBulkButtons();
        });

        document.querySelectorAll(".cbdc-bulk-check-item-tables").forEach(function (cb) {
            cb.addEventListener("change", function () {
                var all = Array.from(document.querySelectorAll(".cbdc-bulk-check-item-tables"));
                checkAll.checked = all.length > 0 && all.every(function (b) { return b.checked; });
                updateTablesBulkButtons();
            });
        });

        var optimizeForm = document.getElementById("cbdc-form-tables-optimize-bulk");
        if (optimizeForm) {
            optimizeForm.addEventListener("submit", function () {
                optimizeForm.querySelectorAll("input[name='items[]']").forEach(function (el) {
                    removeElement(el);
                });
                document.querySelectorAll(".cbdc-bulk-check-item-tables-optimize:checked").forEach(function (cb) {
                    var hidden = document.createElement("input");
                    hidden.type = "hidden";
                    hidden.name = "items[]";
                    hidden.value = cb.value;
                    optimizeForm.appendChild(hidden);
                });
            });
        }

        updateTablesBulkButtons();
    }

    function initEnhancedCleanupConfirm() {
        document.querySelectorAll(".cbdc-enhanced-cleanup-form").forEach(function (form) {
            form.addEventListener("submit", function (e) {
                var msg = form.getAttribute("data-confirm");
                if (msg && !window.confirm(msg)) {
                    e.preventDefault();
                }
            });
        });
    }

    function initAsStatusFilter() {
        var select = document.getElementById("cbdc-as-status-filter");
        if (!select) {
            return;
        }

        select.addEventListener("change", function () {
            var base = select.getAttribute("data-redirect-base");
            if (!base) {
                return;
            }
            var separator = base.indexOf("?") !== -1 ? "&" : "?";
            window.location.href = base + separator + "status=" + encodeURIComponent(select.value);
        });
    }

    function initAsLogTypeFilter() {
        var select = document.getElementById("cbdc-as-log-type-filter");
        if (!select) {
            return;
        }

        select.addEventListener("change", function () {
            var base = select.getAttribute("data-redirect-base");
            if (!base) {
                return;
            }
            var separator = base.indexOf("?") !== -1 ? "&" : "?";
            window.location.href = base + separator + "log_type=" + encodeURIComponent(select.value);
        });
    }

    function initAutoClean() {
        document.addEventListener("change", function (e) {
            var select = e.target;
            if (!select.classList.contains("cbdc-auto-clean-select")) {
                return;
            }

            var schedule = select.value;
            var previous = select.dataset.cbdcPreviousValue || schedule;

            if (schedule === "off") {
                if (!window.confirm(cbdcAutoClean.confirmOff)) {
                    select.value = previous;
                    return;
                }
            } else {
                var msg = cbdcAutoClean.confirmOn.replace("{schedule}", select.options[select.selectedIndex].text);
                if (!window.confirm(msg)) {
                    select.value = previous;
                    return;
                }
            }

            select.dataset.cbdcPreviousValue = schedule;

            var body = new URLSearchParams();
            body.append("action",    "cbdc_auto_clean_set_schedule");
            body.append("nonce",     select.dataset.cbdcAutoCleanNonce);
            body.append("meta_type", select.dataset.cbdcAutoCleanType);
            body.append("schedule",  schedule);

            fetch(cbdcAutoClean.ajaxUrl, {
                method:      "POST",
                credentials: "same-origin",
                headers:     { "Content-Type": "application/x-www-form-urlencoded" },
                body:        body.toString(),
            }).catch(function () {});
        });
    }

    document.addEventListener("DOMContentLoaded", function () {
        document.addEventListener("change", onAutoloadSelectChange);

        initClientSearch();
        initLogSearch();
        dismissAutoloadNotices();
        initEnhancedCleanupConfirm();
        initAsStatusFilter();
        initAsLogTypeFilter();
        initAutoClean();

        BULK_GROUPS.forEach(setupBulkCheckboxes);
        initTablesCheckboxes();
    });

})();