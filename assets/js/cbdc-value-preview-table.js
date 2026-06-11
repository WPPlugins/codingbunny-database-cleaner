(function () {
    "use strict";

    const modal = document.getElementById("cbdc-table-rows-modal");
    const backdrop = modal && modal.querySelector(".cbdc-trm-backdrop");
    const btnClose = document.getElementById("cbdc-trm-close");
    const elTitle = document.getElementById("cbdc-trm-title");
    const elCount = document.getElementById("cbdc-trm-count");
    const elLoading = document.getElementById("cbdc-trm-loading");
    const elError = document.getElementById("cbdc-trm-error");
    const elWrap = document.getElementById("cbdc-trm-table-wrap");
    const elEmpty = document.getElementById("cbdc-trm-empty");
    const elThead = document.getElementById("cbdc-trm-thead");
    const elTbody = document.getElementById("cbdc-trm-tbody");
    const elPagination = document.getElementById("cbdc-trm-pagination");

    if (!modal) return;

    let currentTable = "";
    let currentPage = 1;
    let totalPages = 1;
    let totalRows = 0;

    function show(el) {
        el.style.display = "";
    }
    function hide(el) {
        el.style.display = "none";
    }

    function setState(state) {
        hide(elLoading);
        hide(elError);
        hide(elWrap);
        hide(elEmpty);

        if (state === "loading") show(elLoading);
        else if (state === "error") show(elError);
        else if (state === "rows") show(elWrap);
        else if (state === "empty") show(elEmpty);
    }

    function fetchPage(tableName, page) {
        setState("loading");
        hide(elPagination);
        elCount.textContent = "";

        const body = new URLSearchParams({
            action: "cbdc_fetch_table_rows",
            nonce: window.cbdcTableRows.nonce,
            table_name: tableName,
            paged: page,
        });

        fetch(window.cbdcTableRows.ajaxUrl, {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: body.toString(),
        })
            .then((r) => r.json())
            .then(handleResponse)
            .catch((err) => {
                setState("error");
                elError.textContent = "Request failed: " + err.message;
            });
    }

    function handleResponse(json) {
        if (!json.success) {
            setState("error");
            elError.textContent = json.data && json.data.message ? json.data.message : "Unknown error.";
            return;
        }

        const { table, columns, rows, total, paged, pages, per_page } = json.data;

        currentTable = table;
        currentPage = paged;
        totalPages = pages;
        totalRows = total;

        const start = (paged - 1) * per_page + 1;
        const end = Math.min(paged * per_page, total);
        elCount.textContent = total > 0 ? `${start}–${end} / ${total} rows` : "0 rows";

        if (rows.length === 0) {
            setState("empty");
            hide(elPagination);
            return;
        }

        const tr = document.createElement("tr");
        columns.forEach((col) => {
            const th = document.createElement("th");
            th.textContent = col;
            tr.appendChild(th);
        });
        elThead.innerHTML = "";
        elThead.appendChild(tr);

        elTbody.innerHTML = "";
        rows.forEach((row) => {
            const tr = document.createElement("tr");
            columns.forEach((col) => {
                const td = document.createElement("td");
                const val = row[col];

                if (val === null || val === undefined) {
                    td.className = "cbdc-trm-null";
                    td.textContent = "NULL";
                } else {
                    const inner = document.createElement("span");
                    inner.className = "cbdc-trm-cell-inner";
                    inner.textContent = String(val);
                    inner.title = String(val);
                    td.appendChild(inner);
                }
                tr.appendChild(td);
            });
            elTbody.appendChild(tr);
        });

        setState("rows");

        buildPagination(paged, pages);
    }

    function buildPagination(current, total) {
        elPagination.innerHTML = "";

        if (total < 2) {
            hide(elPagination);
            return;
        }

        elPagination.appendChild(makePageBtn("←", current - 1, current <= 1));

        const window_size = 2;
        const pages = new Set([1, total]);
        for (let i = Math.max(2, current - window_size); i <= Math.min(total - 1, current + window_size); i++) {
            pages.add(i);
        }
        const sorted = Array.from(pages).sort((a, b) => a - b);

        let prev = null;
        sorted.forEach((page) => {
            if (prev !== null && page - prev > 1) {
                const gap = document.createElement("span");
                gap.className = "cbdc-page-gap";
                gap.textContent = "…";
                elPagination.appendChild(gap);
            }

            if (page === current) {
                const span = document.createElement("span");
                span.className = "current";
                span.setAttribute("aria-current", "page");
                span.textContent = page;
                elPagination.appendChild(span);
            } else {
                elPagination.appendChild(makePageBtn(page, page, false));
            }
            prev = page;
        });

        elPagination.appendChild(makePageBtn("→", current + 1, current >= total));

        const form = document.createElement("form");
        form.className = "cbdc-page-jump";
        form.addEventListener("submit", (e) => {
            e.preventDefault();
            const val = parseInt(input.value, 10);
            if (val >= 1 && val <= totalPages) goToPage(val);
        });

        const label = document.createElement("label");
        label.className = "cbdc-page-jump-label";
        label.textContent = cbdcI18n("Go to page:");

        const input = document.createElement("input");
        input.type = "number";
        input.className = "cbdc-page-jump-input";
        input.value = current;
        input.min = 1;
        input.max = total;

        label.appendChild(input);
        form.appendChild(label);

        const btn = document.createElement("button");
        btn.type = "submit";
        btn.className = "button button-small cbdc-page-jump-btn";
        btn.textContent = cbdcI18n("Go");
        form.appendChild(btn);

        elPagination.appendChild(form);
        show(elPagination);
    }

    function makePageBtn(label, page, disabled) {
        const isArrow = label === "←" || label === "→";

        if (disabled) {
            const span = document.createElement("span");
            span.className = "cbdc-page-link cbdc-page-disabled";
            span.setAttribute("aria-disabled", "true");
            span.textContent = label;
            return span;
        }

        const a = document.createElement("a");
        a.href = "#";
        a.className = "cbdc-page-link" + (isArrow ? (label === "←" ? " cbdc-page-prev" : " cbdc-page-next") : "");
        a.textContent = label;

        if (isArrow) {
            a.setAttribute("aria-label", label === "←" ? "Previous page" : "Next page");
        }

        a.addEventListener("click", (e) => {
            e.preventDefault();
            goToPage(page);
        });
        return a;
    }

    function goToPage(page) {
        if (page < 1 || page > totalPages) return;
        fetchPage(currentTable, page);
    }

    function cbdcI18n(text) {
        return window.cbdcStrings && window.cbdcStrings[text] ? window.cbdcStrings[text] : text;
    }

    function openModal(tableName) {
        if (!tableName) return;
        currentTable = tableName;
        elTitle.textContent = tableName;
        modal.style.display = "flex";
        document.body.style.overflow = "hidden";
        btnClose.focus();
        fetchPage(tableName, 1);
    }

    function closeModal() {
        modal.style.display = "none";
        document.body.style.overflow = "";
        currentTable = "";
        elThead.innerHTML = "";
        elTbody.innerHTML = "";
        elPagination.innerHTML = "";
        setState("loading");
        hide(elPagination);
    }

    btnClose.addEventListener("click", closeModal);

    backdrop.addEventListener("click", closeModal);

    document.addEventListener("keydown", (e) => {
        if (e.key === "Escape" && modal.style.display !== "none") {
            closeModal();
        }
    });

    document.addEventListener("click", (e) => {
        const trigger = e.target.closest(".cbdc-table-rows-trigger");
        if (!trigger) return;
        e.preventDefault();
        const tableName = trigger.dataset.table || trigger.getAttribute("data-table");
        openModal(tableName);
    });
})();