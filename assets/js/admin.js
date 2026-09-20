(function () {
    "use strict";

    var BULK_GROUPS = [
        "cron",
        "transient",
        "posttype",
        "posts",
        "comments",
        "termmeta",
        "commentmeta",
        "usermeta",
        "postmeta",
        "options",
        "term-relationships",
        "tr",
        "oembed",
        "as",
        "logs"
    ];

    var ITEM_PREFIX = "cbdc-bulk-check-item-";
    var ALL_PREFIX = "cbdc-bulk-check-all-";
    var SEARCH_DELAY = 500;

    var DEFAULT_STRINGS = {
        autoloadUpdated: "Autoload updated",
        noResultsFound: "No results found.",
        autoCleanSaveError: "The auto clean schedule could not be saved."
    };

    function bag(name) {
        var value = window[name];

        return value && "object" === typeof value ? value : {};
    }

    function t(key) {
        var sources = [bag("cbdcData"), bag("cbdcAutoClean"), bag("cbdcStrings")];
        var i;

        for (i = 0; i < sources.length; i++) {
            if ("string" === typeof sources[i][key] && "" !== sources[i][key]) {
                return sources[i][key];
            }
        }

        return Object.prototype.hasOwnProperty.call(DEFAULT_STRINGS, key) ? DEFAULT_STRINGS[key] : key;
    }

    function onReady(fn) {
        if ("loading" !== document.readyState) {
            fn();
        } else {
            document.addEventListener("DOMContentLoaded", fn);
        }
    }

    function removeElement(el) {
        if (el && el.parentNode) {
            el.parentNode.removeChild(el);
        }
    }

    function buildUrl(base, params) {
        var url;
        var key;
        var value;

        try {
            url = new URL(base, window.location.href);
        } catch (error) {
            return "";
        }

        for (key in params) {
            if (!Object.prototype.hasOwnProperty.call(params, key)) {
                continue;
            }

            value = params[key];

            if (null === value || "undefined" === typeof value || "" === value) {
                url.searchParams.delete(key);
            } else {
                url.searchParams.set(key, String(value));
            }
        }

        return url.href;
    }

    function navigate(href) {
        if ("" === href || href === window.location.href) {
            return;
        }

        window.location.href = href;
    }

    function filterParams(select) {
        var params = { paged: 1 };

        if (!select) {
            return params;
        }

        params[select.getAttribute("data-param") || "status"] = select.value;

        return params;
    }

    function groupFromClassList(classList) {
        var i;
        var name;

        if (!classList) {
            return "";
        }

        for (i = 0; i < classList.length; i++) {
            name = classList[i];

            if (0 === name.indexOf(ITEM_PREFIX)) {
                name = name.slice(ITEM_PREFIX.length);

                if (-1 !== BULK_GROUPS.indexOf(name)) {
                    return name;
                }
            }
        }

        return "";
    }

    function refreshBulkGroup(group) {
        var items = document.querySelectorAll("." + ITEM_PREFIX + group);
        var total = items.length;
        var checked = 0;
        var button = document.getElementById("cbdc-bulk-delete-selected-" + group);
        var counter = document.getElementById("cbdc-bulk-selected-" + group + "-count");
        var checkAll = document.getElementById(ALL_PREFIX + group);
        var i;

        for (i = 0; i < total; i++) {
            if (items[i].checked) {
                checked++;
            }
        }

        if (button) {
            button.disabled = 0 === checked;
        }

        if (counter) {
            counter.textContent = checked > 0 ? "(" + checked + ")" : "";
            counter.style.display = checked > 0 ? "" : "none";
        }

        if (checkAll) {
            checkAll.checked = total > 0 && checked === total;
            checkAll.indeterminate = checked > 0 && checked < total;
        }

        return checked;
    }

    function toggleBulkGroup(group, state) {
        var items = document.querySelectorAll("." + ITEM_PREFIX + group);
        var i;

        for (i = 0; i < items.length; i++) {
            if (!items[i].disabled) {
                items[i].checked = state;
            }
        }

        refreshBulkGroup(group);
    }

    function initBulkCheckboxes() {
        document.addEventListener("change", function (event) {
            var target = event.target;
            var group;

            if (!target || "checkbox" !== target.type) {
                return;
            }

            if (target.id && 0 === target.id.indexOf(ALL_PREFIX)) {
                group = target.id.slice(ALL_PREFIX.length);

                if (-1 !== BULK_GROUPS.indexOf(group)) {
                    toggleBulkGroup(group, target.checked);
                }

                return;
            }

            group = groupFromClassList(target.classList);

            if ("" !== group) {
                refreshBulkGroup(group);
            }
        });

        BULK_GROUPS.forEach(function (group) {
            if (document.querySelector("." + ITEM_PREFIX + group)) {
                refreshBulkGroup(group);
            }
        });
    }

    function initFilterSelect(selectId) {
        var select = document.getElementById(selectId);

        if (!select) {
            return;
        }

        select.addEventListener("change", function () {
            var base = select.getAttribute("data-redirect-base");

            if (!base) {
                return;
            }

            navigate(buildUrl(base, filterParams(select)));
        });
    }

    function initSearchInput(inputId, selectId) {
        var input = document.getElementById(inputId);

        if (!input) {
            return;
        }

        var initial = input.value;
        var timer = null;

        function run() {
            var select = document.getElementById(selectId);
            var base = select ? select.getAttribute("data-redirect-base") : null;

            if (!base) {
                return;
            }

            var params = filterParams(select);

            params.cbdc_search = input.value.trim();

            navigate(buildUrl(base, params));
        }

        input.addEventListener("input", function () {
            window.clearTimeout(timer);

            if (input.value === initial) {
                return;
            }

            timer = window.setTimeout(run, SEARCH_DELAY);
        });

        input.addEventListener("keydown", function (event) {
            if ("Enter" !== event.key) {
                return;
            }

            event.preventDefault();
            window.clearTimeout(timer);
            run();
        });

        window.addEventListener("beforeunload", function () {
            window.clearTimeout(timer);
        });
    }

    function collapseNotice(el) {
        el.style.transition = "opacity 0.2s";
        el.style.opacity = "0";

        window.setTimeout(function () {
            el.style.transition = "max-height 0.2s, margin 0.2s, padding 0.2s";
            el.style.overflow = "hidden";
            el.style.maxHeight = "0";
            el.style.marginTop = "0";
            el.style.marginBottom = "0";
            el.style.paddingTop = "0";
            el.style.paddingBottom = "0";

            window.setTimeout(function () {
                removeElement(el);
            }, 200);
        }, 200);
    }

    function dismissAutoloadNotices() {
        var needle = t("autoloadUpdated");
        var notices = document.querySelectorAll(".notice");
        var queue = [];
        var i;
        var notice;
        var delay;

        for (i = 0; i < notices.length; i++) {
            notice = notices[i];
            delay = parseInt(notice.getAttribute("data-cbdc-autodismiss") || "0", 10);

            if (delay > 0) {
                queue.push({ el: notice, delay: delay });
                continue;
            }

            if ("" !== needle && -1 !== notice.textContent.indexOf(needle)) {
                queue.push({ el: notice, delay: 2000 });
            }
        }

        queue.forEach(function (entry) {
            window.setTimeout(function () {
                collapseNotice(entry.el);
            }, entry.delay);
        });
    }

    function initLegacyAutoloadSelect() {
        document.addEventListener("change", function (event) {
            var target = event.target;

            if (!target || !target.classList || !target.classList.contains("cbdc-autoload-select")) {
                return;
            }

            if (target.form) {
                target.form.submit();
            }
        });
    }

    function initLegacyTablesCheckboxes() {
        var checkAll = document.getElementById("cbdc-bulk-check-all-tables");

        if (!checkAll) {
            return;
        }

        var items = ".cbdc-bulk-check-item-tables";
        var groups = [
            { suffix: "delete", cls: ".cbdc-bulk-check-item-tables-delete", button: "cbdc-bulk-delete-selected-tables", counter: "cbdc-bulk-selected-tables-count" },
            { suffix: "optimize", cls: ".cbdc-bulk-check-item-tables-optimize", button: "cbdc-bulk-optimize-selected-tables", counter: "cbdc-bulk-selected-tables-optimize-count" }
        ];

        function refresh() {
            groups.forEach(function (group) {
                var total = document.querySelectorAll(group.cls + ":checked").length;
                var button = document.getElementById(group.button);
                var counter = document.getElementById(group.counter);

                if (button) {
                    button.disabled = 0 === total;
                }

                if (counter) {
                    counter.textContent = total > 0 ? "(" + total + ")" : "";
                    counter.style.display = total > 0 ? "" : "none";
                }
            });

            var all = document.querySelectorAll(items);
            var checked = document.querySelectorAll(items + ":checked").length;

            checkAll.checked = all.length > 0 && checked === all.length;
            checkAll.indeterminate = checked > 0 && checked < all.length;
        }

        checkAll.addEventListener("change", function () {
            var all = document.querySelectorAll(items);
            var i;

            for (i = 0; i < all.length; i++) {
                all[i].checked = checkAll.checked;
            }

            refresh();
        });

        document.addEventListener("change", function (event) {
            var target = event.target;

            if (target && target.classList && target.classList.contains("cbdc-bulk-check-item-tables")) {
                refresh();
            }
        });

        var optimizeForm = document.getElementById("cbdc-form-tables-optimize-bulk");

        if (optimizeForm) {
            optimizeForm.addEventListener("submit", function () {
                var stale = optimizeForm.querySelectorAll("input[name='items[]']");
                var selected = document.querySelectorAll(".cbdc-bulk-check-item-tables-optimize:checked");
                var i;
                var hidden;

                for (i = 0; i < stale.length; i++) {
                    removeElement(stale[i]);
                }

                for (i = 0; i < selected.length; i++) {
                    hidden = document.createElement("input");
                    hidden.type = "hidden";
                    hidden.name = "items[]";
                    hidden.value = selected[i].value;
                    optimizeForm.appendChild(hidden);
                }
            });
        }

        refresh();
    }

    function initLegacyEnhancedCleanupConfirm() {
        var forms = document.querySelectorAll(".cbdc-enhanced-cleanup-form");
        var i;

        for (i = 0; i < forms.length; i++) {
            (function (form) {
                form.addEventListener("submit", function (event) {
                    var message = form.getAttribute("data-confirm");

                    if (message && !window.confirm(message)) {
                        event.preventDefault();
                    }
                });
            })(forms[i]);
        }
    }

    function autoCleanConfirm(select, schedule) {
        var config = bag("cbdcAutoClean");
        var message;

        if ("off" === schedule) {
            message = config.confirmOff || "";
        } else {
            message = config.confirmOn || "";

            if ("" !== message) {
                message = message.replace("{schedule}", select.options[select.selectedIndex].text);
            }
        }

        return "" === message || window.confirm(message);
    }

    function initAutoClean() {
        document.addEventListener("change", function (event) {
            var select = event.target;

            if (!select || !select.classList || !select.classList.contains("cbdc-auto-clean-select")) {
                return;
            }

            var config = bag("cbdcAutoClean");
            var ajaxUrl = config.ajaxUrl || window.ajaxurl || "";
            var schedule = select.value;
            var previous = select.dataset.cbdcPreviousValue || schedule;

            if (!autoCleanConfirm(select, schedule)) {
                select.value = previous;
                return;
            }

            if ("" === ajaxUrl || "undefined" === typeof window.fetch) {
                select.value = previous;
                window.alert(t("autoCleanSaveError"));
                return;
            }

            var body = new URLSearchParams();

            body.append("action", "cbdc_auto_clean_set_schedule");
            body.append("nonce", select.dataset.cbdcAutoCleanNonce || "");
            body.append("meta_type", select.dataset.cbdcAutoCleanType || "");
            body.append("schedule", schedule);

            select.disabled = true;

            window
                .fetch(ajaxUrl, {
                    method: "POST",
                    credentials: "same-origin",
                    headers: { "Content-Type": "application/x-www-form-urlencoded" },
                    body: body.toString()
                })
                .then(function (response) {
                    return response.json().catch(function () {
                        return null;
                    });
                })
                .then(function (payload) {
                    if (!payload || true !== payload.success) {
                        throw new Error(payload && payload.data && payload.data.message ? payload.data.message : "");
                    }

                    var saved = payload.data && payload.data.schedule ? String(payload.data.schedule) : schedule;

                    select.value = saved;
                    select.dataset.cbdcPreviousValue = saved;
                })
                .catch(function (error) {
                    select.value = previous;
                    select.dataset.cbdcPreviousValue = previous;
                    window.alert(error && error.message ? error.message : t("autoCleanSaveError"));
                })
                .then(function () {
                    select.disabled = false;
                });
        });
    }

    onReady(function () {
        initBulkCheckboxes();
        initFilterSelect("cbdc-as-status-filter");
        initFilterSelect("cbdc-as-log-type-filter");
        initSearchInput("cbdc-search-input", "cbdc-as-status-filter");
        initSearchInput("cbdc-log-search-input", "cbdc-as-log-type-filter");
        dismissAutoloadNotices();
        initLegacyAutoloadSelect();
        initLegacyEnhancedCleanupConfirm();
        initLegacyTablesCheckboxes();
        initAutoClean();
    });
})();