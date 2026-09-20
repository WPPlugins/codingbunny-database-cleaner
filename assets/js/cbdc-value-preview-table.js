(function () {
    "use strict";

    var IDS = {
        modal: "cbdc-table-rows-modal",
        close: "cbdc-trm-close",
        title: "cbdc-trm-title",
        count: "cbdc-trm-count",
        loading: "cbdc-trm-loading",
        error: "cbdc-trm-error",
        wrap: "cbdc-trm-table-wrap",
        empty: "cbdc-trm-empty",
        thead: "cbdc-trm-thead",
        tbody: "cbdc-trm-tbody",
        pagination: "cbdc-trm-pagination"
    };

    var FOCUSABLE = 'a[href], button:not([disabled]), textarea, input, select, [tabindex]:not([tabindex="-1"])';
    var WINDOW_SIZE = 2;

    var DEFAULT_STRINGS = {
        trmRows: "rows",
        trmNoRows: "0 rows",
        trmUnknownError: "Unknown error.",
        trmRequestFailed: "Request failed.",
        trmMissingConfig: "The row viewer is not configured.",
        trmNull: "NULL",
        trmGoToPage: "Go to page:",
        trmGo: "Go",
        trmPreviousPage: "Previous page",
        trmNextPage: "Next page"
    };

    var el = null;
    var isOpen = false;
    var lastFocus = null;
    var controller = null;
    var sequence = 0;
    var currentTable = "";
    var totalPages = 1;

    function bag(name) {
        var value = window[name];

        return value && "object" === typeof value ? value : {};
    }

    function t(key) {
        var sources = [bag("cbdcTableRows").i18n || {}, bag("cbdcData"), bag("cbdcStrings")];
        var i;

        for (i = 0; i < sources.length; i++) {
            if (sources[i] && "string" === typeof sources[i][key] && "" !== sources[i][key]) {
                return sources[i][key];
            }
        }

        return Object.prototype.hasOwnProperty.call(DEFAULT_STRINGS, key) ? DEFAULT_STRINGS[key] : key;
    }

    function formatNumber(value) {
        try {
            return Number(value).toLocaleString();
        } catch (error) {
            return String(value);
        }
    }

    function elements() {
        if (el && el.modal && document.body.contains(el.modal)) {
            return el;
        }

        var found = {};
        var key;

        for (key in IDS) {
            if (Object.prototype.hasOwnProperty.call(IDS, key)) {
                found[key] = document.getElementById(IDS[key]);
            }
        }

        if (!found.modal) {
            el = null;

            return null;
        }

        found.backdrop = found.modal.querySelector(".cbdc-trm-backdrop");
        el = found;

        return el;
    }

    function show(node) {
        if (node) {
            node.style.display = "";
        }
    }

    function hide(node) {
        if (node) {
            node.style.display = "none";
        }
    }

    function setState(state) {
        var nodes = elements();

        if (!nodes) {
            return;
        }

        hide(nodes.loading);
        hide(nodes.error);
        hide(nodes.wrap);
        hide(nodes.empty);

        if ("loading" === state) {
            show(nodes.loading);
        } else if ("error" === state) {
            show(nodes.error);
        } else if ("rows" === state) {
            show(nodes.wrap);
        } else if ("empty" === state) {
            show(nodes.empty);
        }
    }

    function showError(message) {
        var nodes = elements();

        setState("error");

        if (nodes && nodes.error) {
            nodes.error.textContent = message;
        }
    }

    function abortPending() {
        if (controller) {
            controller.abort();
            controller = null;
        }
    }

    function fetchPage(tableName, page) {
        var nodes = elements();

        if (!nodes) {
            return;
        }

        var config = bag("cbdcTableRows");
        var url = config.ajaxUrl || window.ajaxurl || "";
        var nonce = config.nonce || "";

        setState("loading");
        hide(nodes.pagination);
        nodes.count.textContent = "";

        if ("" === url || "" === nonce || "undefined" === typeof window.fetch) {
            showError(t("trmMissingConfig"));

            return;
        }

        abortPending();

        var ticket = ++sequence;
        var body = new URLSearchParams();

        body.append("action", "cbdc_fetch_table_rows");
        body.append("nonce", nonce);
        body.append("table_name", tableName);
        body.append("paged", String(page));

        var options = {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: body.toString()
        };

        if ("undefined" !== typeof window.AbortController) {
            controller = new window.AbortController();
            options.signal = controller.signal;
        }

        window
            .fetch(url, options)
            .then(function (response) {
                return response.json().catch(function () {
                    return null;
                });
            })
            .then(function (payload) {
                if (ticket !== sequence || !isOpen) {
                    return;
                }

                handleResponse(payload);
            })
            .catch(function (error) {
                if (ticket !== sequence || !isOpen || (error && "AbortError" === error.name)) {
                    return;
                }

                showError(t("trmRequestFailed"));
            });
    }

    function handleResponse(payload) {
        var nodes = elements();

        if (!nodes) {
            return;
        }

        if (!payload || true !== payload.success) {
            showError(payload && payload.data && payload.data.message ? String(payload.data.message) : t("trmUnknownError"));

            return;
        }

        var data = payload.data || {};
        var columns = Array.isArray(data.columns) ? data.columns : [];
        var rows = Array.isArray(data.rows) ? data.rows : [];
        var total = parseInt(data.total, 10) || 0;
        var paged = Math.max(1, parseInt(data.paged, 10) || 1);
        var pages = Math.max(1, parseInt(data.pages, 10) || 1);
        var perPage = Math.max(1, parseInt(data.per_page, 10) || 1);

        currentTable = data.table ? String(data.table) : currentTable;
        totalPages = pages;

        if (total > 0) {
            var start = (paged - 1) * perPage + 1;
            var end = Math.min(paged * perPage, total);

            nodes.count.textContent = formatNumber(start) + "–" + formatNumber(end) + " / " + formatNumber(total) + " " + t("trmRows");
        } else {
            nodes.count.textContent = t("trmNoRows");
        }

        if (0 === rows.length || 0 === columns.length) {
            nodes.thead.innerHTML = "";
            nodes.tbody.innerHTML = "";
            setState("empty");
            hide(nodes.pagination);

            return;
        }

        renderHead(nodes.thead, columns);
        renderBody(nodes.tbody, columns, rows);
        setState("rows");
        buildPagination(paged, pages);
    }

    function renderHead(thead, columns) {
        var row = document.createElement("tr");

        columns.forEach(function (column) {
            var th = document.createElement("th");

            th.textContent = column;
            row.appendChild(th);
        });

        thead.innerHTML = "";
        thead.appendChild(row);
    }

    function renderBody(tbody, columns, rows) {
        var fragment = document.createDocumentFragment();

        rows.forEach(function (row) {
            var tr = document.createElement("tr");

            columns.forEach(function (column) {
                var td = document.createElement("td");
                var value = row ? row[column] : null;

                if (null === value || "undefined" === typeof value) {
                    td.className = "cbdc-trm-null";
                    td.textContent = t("trmNull");
                } else {
                    var inner = document.createElement("span");

                    inner.className = "cbdc-trm-cell-inner";
                    inner.textContent = String(value);
                    inner.title = String(value);
                    td.appendChild(inner);
                }

                tr.appendChild(td);
            });

            fragment.appendChild(tr);
        });

        tbody.innerHTML = "";
        tbody.appendChild(fragment);
    }

    function makePageBtn(label, page, disabled) {
        var isArrow = "←" === label || "→" === label;

        if (disabled) {
            var span = document.createElement("span");

            span.className = "cbdc-page-link cbdc-page-disabled";
            span.setAttribute("aria-disabled", "true");
            span.textContent = label;

            return span;
        }

        var link = document.createElement("a");

        link.href = "#";
        link.className = "cbdc-page-link" + (isArrow ? ("←" === label ? " cbdc-page-prev" : " cbdc-page-next") : "");
        link.textContent = String(label);

        if (isArrow) {
            link.setAttribute("aria-label", "←" === label ? t("trmPreviousPage") : t("trmNextPage"));
        }

        link.addEventListener("click", function (event) {
            event.preventDefault();
            goToPage(page);
        });

        return link;
    }

    function buildJumpForm(current, total) {
        var form = document.createElement("form");
        var label = document.createElement("label");
        var input = document.createElement("input");
        var button = document.createElement("button");

        form.className = "cbdc-page-jump";
        label.className = "cbdc-page-jump-label";
        label.textContent = t("trmGoToPage");

        input.type = "number";
        input.className = "cbdc-page-jump-input";
        input.value = String(current);
        input.min = "1";
        input.max = String(total);

        button.type = "submit";
        button.className = "button button-small cbdc-page-jump-btn";
        button.textContent = t("trmGo");

        form.addEventListener("submit", function (event) {
            event.preventDefault();

            var target = parseInt(input.value, 10);

            if (target >= 1 && target <= totalPages) {
                goToPage(target);
            }
        });

        label.appendChild(input);
        form.appendChild(label);
        form.appendChild(button);

        return form;
    }

    function buildPagination(current, total) {
        var nodes = elements();

        if (!nodes) {
            return;
        }

        nodes.pagination.innerHTML = "";

        if (total < 2) {
            hide(nodes.pagination);

            return;
        }

        nodes.pagination.appendChild(makePageBtn("←", current - 1, current <= 1));

        var pages = [1, total];
        var i;

        for (i = Math.max(2, current - WINDOW_SIZE); i <= Math.min(total - 1, current + WINDOW_SIZE); i++) {
            pages.push(i);
        }

        pages = pages
            .filter(function (page, index, list) {
                return page >= 1 && page <= total && list.indexOf(page) === index;
            })
            .sort(function (a, b) {
                return a - b;
            });

        var previous = null;

        pages.forEach(function (page) {
            if (null !== previous && page - previous > 1) {
                var gap = document.createElement("span");

                gap.className = "cbdc-page-gap";
                gap.textContent = "…";
                nodes.pagination.appendChild(gap);
            }

            if (page === current) {
                var span = document.createElement("span");

                span.className = "current";
                span.setAttribute("aria-current", "page");
                span.textContent = String(page);
                nodes.pagination.appendChild(span);
            } else {
                nodes.pagination.appendChild(makePageBtn(page, page, false));
            }

            previous = page;
        });

        nodes.pagination.appendChild(makePageBtn("→", current + 1, current >= total));
        nodes.pagination.appendChild(buildJumpForm(current, total));
        show(nodes.pagination);
    }

    function goToPage(page) {
        if (page < 1 || page > totalPages || "" === currentTable) {
            return;
        }

        fetchPage(currentTable, page);
    }

    function openModal(tableName) {
        var nodes = elements();

        if (!nodes || !tableName) {
            return;
        }

        lastFocus = document.activeElement;
        currentTable = tableName;
        totalPages = 1;

        nodes.title.textContent = tableName;
        nodes.modal.style.display = "flex";
        nodes.modal.removeAttribute("aria-hidden");
        document.body.style.overflow = "hidden";
        isOpen = true;

        if (nodes.close) {
            nodes.close.focus();
        }

        fetchPage(tableName, 1);
    }

    function closeModal() {
        var nodes = elements();

        abortPending();
        sequence++;
        isOpen = false;
        currentTable = "";
        totalPages = 1;

        if (!nodes) {
            return;
        }

        nodes.modal.style.display = "none";
        nodes.modal.setAttribute("aria-hidden", "true");
        document.body.style.overflow = "";
        nodes.thead.innerHTML = "";
        nodes.tbody.innerHTML = "";
        nodes.pagination.innerHTML = "";
        nodes.count.textContent = "";
        setState("loading");
        hide(nodes.pagination);

        if (lastFocus && "function" === typeof lastFocus.focus && document.body.contains(lastFocus)) {
            lastFocus.focus();
        }

        lastFocus = null;
    }

    function trapFocus(event) {
        var nodes = elements();

        if (!nodes || "Tab" !== event.key) {
            return;
        }

        var focusable = Array.prototype.filter.call(nodes.modal.querySelectorAll(FOCUSABLE), function (node) {
            return null !== node.offsetParent;
        });

        if (0 === focusable.length) {
            return;
        }

        var first = focusable[0];
        var last = focusable[focusable.length - 1];

        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();

            return;
        }

        if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }

    document.addEventListener("click", function (event) {
        var target = event.target;

        if (!target || "function" !== typeof target.closest) {
            return;
        }

        var trigger = target.closest(".cbdc-table-rows-trigger");

        if (trigger) {
            event.preventDefault();
            openModal(trigger.dataset.table || trigger.getAttribute("data-table") || "");

            return;
        }

        if (!isOpen) {
            return;
        }

        if (target.id === IDS.close || target.closest("#" + IDS.close)) {
            closeModal();

            return;
        }

        if (target.classList && target.classList.contains("cbdc-trm-backdrop")) {
            closeModal();
        }
    });

    document.addEventListener("keydown", function (event) {
        if (!isOpen) {
            return;
        }

        if ("Escape" === event.key || "Esc" === event.key) {
            closeModal();

            return;
        }

        trapFocus(event);
    });
})();