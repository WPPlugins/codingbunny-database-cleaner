(function () {
    "use strict";

    var cfg = window.cbdcPrefixFinder || {};
    var i18n = cfg.i18n || {};

    var MAX_CHUNKS = 200;

    function el(id) {
        return document.getElementById(id);
    }

    function scoreClass(score) {
        if (score >= 75) return "cbdc-pf-score cbdc-pf-score--high";
        if (score >= 50) return "cbdc-pf-score cbdc-pf-score--medium";
        return "cbdc-pf-score cbdc-pf-score--low";
    }

    function typeLabel(type) {
        if (type === "theme") return i18n.theme || "Theme";
        if (type === "known") return i18n.known || "Known software";
        if (type === "plugin") return i18n.plugin || "Plugin";
        return i18n.unknown || "Unknown";
    }

    function escapeHtml(str) {
        var div = document.createElement("div");
        div.textContent = str == null ? "" : String(str);
        return div.innerHTML;
    }

    function formatTemplate(template, value) {
        return (template || "%s").replace("%s", value);
    }

    function fillReportForm(itemName, pluginOrThemeName, notes) {
        var nameInput = el("cbdc_report_name");
        var pluginSelect = el("cbdc_report_plugin");
        var notesInput = el("cbdc_report_notes");

        if (nameInput) nameInput.value = itemName || "";
        if (pluginSelect && pluginOrThemeName) pluginSelect.value = pluginOrThemeName;
        if (notesInput) notesInput.value = notes || "";

        var form = nameInput ? nameInput.closest(".cbdc-report-form") : null;
        if (form && form.scrollIntoView) form.scrollIntoView({ behavior: "smooth", block: "start" });
        if (nameInput && nameInput.focus) nameInput.focus({ preventScroll: true });
    }

    function makeReportButton(label, itemName, pluginOrThemeName, notes) {
        var btn = document.createElement("button");
        btn.type = "button";
        btn.className = "button button-small cbdc-pf-report-btn";
        btn.textContent = label;
        btn.addEventListener("click", function () {
            fillReportForm(itemName, pluginOrThemeName, notes);
        });
        return btn;
    }

    var STEPS = ["pattern", "code", "web"];

    function showProgress() {
        var wrap = el("cbdc-pf-progress");
        if (wrap) wrap.style.display = "block";
    }

    function hideProgress() {
        var wrap = el("cbdc-pf-progress");
        if (wrap) wrap.style.display = "none";
    }

    function setProgressStep(stepKey, subFraction) {
        var index = STEPS.indexOf(stepKey);
        var fill = document.querySelector(".cbdc-pf-progress__fill");
        var label = el("cbdc-pf-progress-label");
        var stepSize = 100 / STEPS.length;
        var base = index * stepSize;
        var frac = typeof subFraction === "number" && isFinite(subFraction) ? Math.max(0, Math.min(1, subFraction)) : 1;
        var pct = base + stepSize * frac;

        if (fill) {
            fill.style.width = pct + "%";
        }
        if (label) {
            var text =
                stepKey === "pattern" ? i18n.stepPattern :
                stepKey === "code" ? i18n.stepCode :
                i18n.stepWeb;
            label.textContent = text || "";
        }
    }

    function toneForResult(data) {
        if (!data.result) return "warning";
        return data.strong_match ? "clean" : "info";
    }

    function renderResult(data) {
        var container = el("cbdc-pf-results");
        if (!container) return;

        container.innerHTML = "";

        var row = data.result;
        var tone = toneForResult(data);

        var insight = document.createElement("div");
        insight.className = "cbdc-ai-insight cbdc-ai-insight--" + tone;

        var icon = document.createElement("span");
        icon.className = "cbdc-ai-insight__icon dashicons dashicons-format-status";
        icon.setAttribute("aria-hidden", "true");
        insight.appendChild(icon);

        var body = document.createElement("div");
        body.className = "cbdc-ai-insight__body";

        var text = document.createElement("p");
        text.className = "cbdc-ai-insight__text";

        if (!row) {
            text.textContent = i18n.noResults || "No matching plugin or theme found, even after checking the source code and the WordPress.org repository.";
            body.appendChild(text);
        } else {
            var introTemplate = i18n.narrativeIntro || 'Here is what I found for the prefix "%s":';
            var intro = introTemplate.replace("%s", "<strong>" + escapeHtml(data.prefix) + "</strong>");

            var lead = i18n.narrativeMatch || "The most accurate match is the";

            var installedText = row.installed
                ? i18n.narrativeInstalled || "which is currently installed on this site"
                : i18n.narrativeNotInstalled || "which does not appear to be installed here";

            var scoreLabel = (i18n.narrativeWithScore || "with a match confidence of") +
                ' <span class="' + scoreClass(row.score) + '">' + row.score + "%</span>";

            var installedBadgeClass = row.installed ? "cbdc-pf-installed-badge--yes" : "cbdc-pf-installed-badge--no";
            var installedBadgeText = row.installed ? (i18n.installed || "Installed") : (i18n.notInstalled || "Not installed");

            var sentence =
                intro + " " + lead +
                ' <span class="cbdc-pf-type-badge cbdc-pf-type-' + escapeHtml(row.type) + '">' +
                escapeHtml(typeLabel(row.type)) +
                "</span> <strong>" + escapeHtml(row.name) + "</strong>, " +
                installedText + ", " + scoreLabel +
                ' <span class="cbdc-pf-installed-badge ' + installedBadgeClass + '">' + escapeHtml(installedBadgeText) + "</span>.";

            text.innerHTML = sentence;
            body.appendChild(text);

            if (el("cbdc_report_name")) {
                var actionsRow = document.createElement("div");
                actionsRow.className = "cbdc-pf-narrative__actions";

                var notes = typeLabel(row.type) + ": " + row.name + " — " + row.score + "%";
                var label = formatTemplate(i18n.reportMatchFor, row.name) || i18n.reportMatch || "Report this match";
                actionsRow.appendChild(makeReportButton(label, data.prefix, row.name, notes));

                body.appendChild(actionsRow);
            }
        }

        insight.appendChild(body);
        container.appendChild(insight);

        if (data.partial_scan) {
            var partialNotice = document.createElement("div");
            partialNotice.className = "cbdc-ai-insight cbdc-ai-insight--warning cbdc-pf-partial-notice";

            var partialIcon = document.createElement("span");
            partialIcon.className = "cbdc-ai-insight__icon dashicons dashicons-warning";
            partialIcon.setAttribute("aria-hidden", "true");
            partialNotice.appendChild(partialIcon);

            var partialText = document.createElement("p");
            partialText.className = "cbdc-ai-insight__text";
            partialText.textContent =
                i18n.partialScan ||
                "The code scan ran out of time before checking every installed plugin and theme, so a more accurate match may still exist.";
            partialNotice.appendChild(partialText);

            container.appendChild(partialNotice);
        }
    }

    function showError(containerId, message) {
        var container = el(containerId);
        if (!container) return;
        var p = document.createElement("p");
        p.className = "cbdc-pf-error";
        p.textContent = message || i18n.genericError || "Something went wrong. Please try again.";
        container.innerHTML = "";
        container.appendChild(p);
    }

    function getPrefix() {
        var input = el("cbdc-pf-prefix-input");
        return input ? input.value.trim() : "";
    }

    function postAjax(action, prefix, extra) {
        var body = new URLSearchParams();
        body.append("action", action);
        body.append("nonce", cfg.nonce);
        body.append("prefix", prefix);

        if (extra) {
            Object.keys(extra).forEach(function (key) {
                body.append(key, extra[key]);
            });
        }

        return fetch(cfg.ajaxUrl, {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: body.toString(),
        }).then(function (r) {
            return r.json();
        });
    }

    function runDeepScan(prefix, offset, chunkCount) {
        offset = offset || 0;
        chunkCount = chunkCount || 0;

        if (chunkCount >= MAX_CHUNKS) {
            return Promise.reject(new Error("cbdc_pf_too_many_chunks"));
        }

        return postAjax("cbdc_pf_deep_scan", prefix, { offset: offset }).then(function (json) {
            if (!json || !json.success) {
                var message = json && json.data ? json.data.message : null;
                var err = new Error(message || "cbdc_pf_deep_scan_failed");
                err.userMessage = message;
                throw err;
            }

            var data = json.data;

            if (data.finished) {
                return data;
            }

            var fraction = data.total ? data.next_offset / data.total : 0;
            setProgressStep("code", fraction);

            return runDeepScan(prefix, data.next_offset, chunkCount + 1);
        });
    }

    function doScan() {
        var prefix = getPrefix();

        if (!prefix) {
            showError("cbdc-pf-results", i18n.enterPrefix);
            return;
        }

        var resultsEl = el("cbdc-pf-results");
        if (resultsEl) resultsEl.innerHTML = "";

        showProgress();
        setProgressStep("pattern");

        postAjax("cbdc_pf_scan", prefix)
            .then(function (json) {
                if (!json || !json.success) {
                    hideProgress();
                    showError("cbdc-pf-results", json && json.data ? json.data.message : null);
                    return;
                }

                if (json.data.strong_match) {
                    hideProgress();
                    renderResult(json.data);
                    return;
                }

                setProgressStep("code", 0);
                return runDeepScan(prefix, 0, 0).then(function (data) {
                    hideProgress();
                    renderResult(data);
                });
            })
            .catch(function (err) {
                hideProgress();
                showError("cbdc-pf-results", (err && err.userMessage) || i18n.genericError);
            });
    }

    document.addEventListener("DOMContentLoaded", function () {
        var scanBtn = el("cbdc-pf-scan-btn");
        var input = el("cbdc-pf-prefix-input");

        if (scanBtn) scanBtn.addEventListener("click", doScan);

        if (input) {
            input.addEventListener("keydown", function (e) {
                if (e.key === "Enter") {
                    e.preventDefault();
                    doScan();
                }
            });
        }
    });
})();