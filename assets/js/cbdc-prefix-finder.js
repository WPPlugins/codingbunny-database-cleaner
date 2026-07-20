(function () {
    "use strict";

    var cfg = window.cbdcPrefixFinder || {};
    var i18n = cfg.i18n || {};

    function el(id) {
        return document.getElementById(id);
    }

    function setLoading(spinnerId, show) {
        var spinner = el(spinnerId);
        if (spinner) {
            spinner.style.display = show ? "block" : "none";
        }
    }

    function scoreClass(score) {
        if (score >= 75) {
            return "cbdc-pf-score cbdc-pf-score--high";
        }
        if (score >= 50) {
            return "cbdc-pf-score cbdc-pf-score--medium";
        }
        return "cbdc-pf-score cbdc-pf-score--low";
    }

    function typeLabel(type) {
        if (type === "theme") {
            return i18n.theme || "Theme";
        }
        if (type === "known") {
            return i18n.known || "Known software";
        }
        if (type === "plugin") {
            return i18n.plugin || "Plugin";
        }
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

        if (nameInput) {
            nameInput.value = itemName || "";
        }
        if (pluginSelect && pluginOrThemeName) {
            pluginSelect.value = pluginOrThemeName;
        }
        if (notesInput) {
            notesInput.value = notes || "";
        }

        var form = nameInput ? nameInput.closest(".cbdc-report-form") : null;
        if (form && form.scrollIntoView) {
            form.scrollIntoView({ behavior: "smooth", block: "start" });
        }
        if (nameInput && nameInput.focus) {
            nameInput.focus({ preventScroll: true });
        }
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

    function toneForResults(data) {
        var results = data.results || [];
        if (results.length === 0) {
            return "warning";
        }
        return data.strong_match ? "clean" : "info";
    }

    function renderResults(data) {
        var container = el("cbdc-pf-results");
        var aiBlock = el("cbdc-pf-ai-block");
        if (!container) {
            return;
        }

        container.innerHTML = "";

        var results = data.results || [];
        var tone = toneForResults(data);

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

        if (results.length === 0) {
            text.textContent = i18n.noResults || "No matching plugin or theme found locally.";
            body.appendChild(text);
        } else {
            var sentences = [];
            var introTemplate = i18n.narrativeIntro || 'Here is what I found for the prefix "%s":';
            sentences.push(introTemplate.replace("%s", "<strong>" + escapeHtml(data.prefix) + "</strong>"));

            var actionsRow = document.createElement("div");
            actionsRow.className = "cbdc-pf-narrative__actions";
            var canFillForm = !!el("cbdc_report_name");

            results.forEach(function (row, index) {
                var lead = 0 === index ? i18n.narrativeMostLikely || "The most likely match is the" : i18n.narrativeAlternative || "Another possibility is the";

                var installedText = row.installed
                    ? i18n.narrativeInstalled || "which is currently installed on this site"
                    : i18n.narrativeNotInstalled || "which does not appear to be installed here";

                var scoreLabel = (i18n.narrativeWithScore || "with a match confidence of") + ' <span class="' + scoreClass(row.score) + '">' + row.score + "%</span>";

                sentences.push(
                    lead +
                        ' <span class="cbdc-pf-type-badge cbdc-pf-type-' +
                        escapeHtml(row.type) +
                        '">' +
                        escapeHtml(typeLabel(row.type)) +
                        "</span> <strong>" +
                        escapeHtml(row.name) +
                        "</strong>, " +
                        installedText +
                        ", " +
                        scoreLabel +
                        "."
                );

                if (canFillForm) {
                    var notes = typeLabel(row.type) + ": " + row.name + " — " + row.score + "%";
                    var label = formatTemplate(i18n.reportMatchFor, row.name) || i18n.reportMatch || "Report this match";
                    actionsRow.appendChild(makeReportButton(label, data.prefix, row.name, notes));
                }
            });

            text.innerHTML = sentences.join(" ");
            body.appendChild(text);

            if (actionsRow.children.length) {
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
                "The code scan ran out of time before checking every installed plugin and theme, so the real match may be missing from this list.";
            partialNotice.appendChild(partialText);

            container.appendChild(partialNotice);
        }

        if (aiBlock) {
            aiBlock.style.display = data.strong_match ? "none" : "block";
        }
    }

    function renderAiResult(data) {
        var container = el("cbdc-pf-ai-result");
        if (!container) {
            return;
        }

        container.innerHTML = "";

        var wrap = document.createElement("div");
        wrap.className = "cbdc-pf-ai-guess";

        if (data.provider_label) {
            var providerLine = document.createElement("p");
            providerLine.className = "cbdc-pf-ai-provider";
            providerLine.textContent = (i18n.aiAnswerFrom || "Answer from") + " " + data.provider_label;
            wrap.appendChild(providerLine);
        }

        var title = document.createElement("p");
        title.innerHTML =
            '<span class="cbdc-pf-type-badge cbdc-pf-type-' +
            escapeHtml(data.origin_type || "unknown") +
            '">' +
            escapeHtml(typeLabel(data.origin_type)) +
            "</span> <strong>" +
            escapeHtml(data.name) +
            "</strong>";
        wrap.appendChild(title);

        var conf = document.createElement("p");
        conf.className = "cbdc-pf-ai-confidence";
        conf.innerHTML =
            (i18n.aiConfidence || "AI confidence") + ': <span class="' + scoreClass(data.confidence) + '">' + data.confidence + "%</span>";
        wrap.appendChild(conf);

        if (data.reasoning) {
            var reasoning = document.createElement("p");
            reasoning.className = "cbdc-pf-ai-reasoning";
            reasoning.textContent = data.reasoning;
            wrap.appendChild(reasoning);
        }

        if (el("cbdc_report_name")) {
            var notes =
                (i18n.aiAnswerFrom || "Answer from") +
                (data.provider_label ? " " + data.provider_label : "") +
                " — " +
                typeLabel(data.origin_type) +
                " — " +
                (i18n.aiConfidence || "AI confidence") +
                ": " +
                data.confidence +
                "%";
            var actions = document.createElement("p");
            actions.className = "cbdc-pf-ai-actions";
            var aiLabel = formatTemplate(i18n.reportAiGuessFor, data.name) || i18n.reportAiGuess || "Report this AI guess";
            actions.appendChild(makeReportButton(aiLabel, getPrefix(), data.name, notes));
            wrap.appendChild(actions);
        }

        container.appendChild(wrap);
    }

    function showError(containerId, message) {
        var container = el(containerId);
        if (!container) {
            return;
        }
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

    function doScan() {
        var prefix = getPrefix();
        var resultsEl = el("cbdc-pf-results");
        var aiBlock = el("cbdc-pf-ai-block");
        var aiResult = el("cbdc-pf-ai-result");

        if (!prefix) {
            showError("cbdc-pf-results", i18n.enterPrefix);
            return;
        }

        if (aiBlock) {
            aiBlock.style.display = "none";
        }
        if (aiResult) {
            aiResult.innerHTML = "";
        }
        if (resultsEl) {
            resultsEl.innerHTML = "";
        }

        setLoading("cbdc-pf-spinner", true);

        var body = new URLSearchParams();
        body.append("action", "cbdc_pf_scan");
        body.append("nonce", cfg.nonce);
        body.append("prefix", prefix);

        fetch(cfg.ajaxUrl, {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: body.toString(),
        })
            .then(function (r) {
                return r.json();
            })
            .then(function (json) {
                setLoading("cbdc-pf-spinner", false);
                if (json && json.success) {
                    renderResults(json.data);
                } else {
                    showError("cbdc-pf-results", json && json.data ? json.data.message : null);
                }
            })
            .catch(function () {
                setLoading("cbdc-pf-spinner", false);
                showError("cbdc-pf-results", i18n.genericError);
            });
    }

    function doAiGuess() {
        var prefix = getPrefix();
        if (!prefix) {
            showError("cbdc-pf-ai-result", i18n.enterPrefix);
            return;
        }

        var aiResult = el("cbdc-pf-ai-result");
        if (aiResult) {
            aiResult.innerHTML = "";
        }

        setLoading("cbdc-pf-ai-spinner", true);

        var providerSelect = el("cbdc-pf-provider");
        var provider = providerSelect ? providerSelect.value : cfg.defaultProvider || "openai";

        var body = new URLSearchParams();
        body.append("action", "cbdc_pf_ai_guess");
        body.append("nonce", cfg.nonce);
        body.append("prefix", prefix);
        body.append("provider", provider);

        fetch(cfg.ajaxUrl, {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: body.toString(),
        })
            .then(function (r) {
                return r.json();
            })
            .then(function (json) {
                setLoading("cbdc-pf-ai-spinner", false);
                if (json && json.success) {
                    renderAiResult(json.data);
                } else {
                    showError("cbdc-pf-ai-result", json && json.data ? json.data.message : null);
                }
            })
            .catch(function () {
                setLoading("cbdc-pf-ai-spinner", false);
                showError("cbdc-pf-ai-result", i18n.genericError);
            });
    }

    function toggleProviderFields() {
        var select = el("cbdc-pf-provider");
        if (!select) {
            return;
        }
        var selected = select.value;
        document.querySelectorAll(".cbdc-pf-provider-fields").forEach(function (block) {
            block.style.display = block.getAttribute("data-provider") === selected ? "" : "none";
        });
    }

    document.addEventListener("DOMContentLoaded", function () {
        var scanBtn = el("cbdc-pf-scan-btn");
        var aiBtn = el("cbdc-pf-ai-btn");
        var input = el("cbdc-pf-prefix-input");
        var providerSelect = el("cbdc-pf-provider");

        if (scanBtn) {
            scanBtn.addEventListener("click", doScan);
        }

        if (input) {
            input.addEventListener("keydown", function (e) {
                if (e.key === "Enter") {
                    e.preventDefault();
                    doScan();
                }
            });
        }

        if (aiBtn) {
            aiBtn.addEventListener("click", doAiGuess);
        }

        if (providerSelect) {
            providerSelect.addEventListener("change", toggleProviderFields);
            toggleProviderFields();
        }
    });
})();