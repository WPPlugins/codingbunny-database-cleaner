(function () {
    "use strict";

    var MAX_CHUNKS = 200;
    var STAGE_ORDER = ["pattern", "code", "veloria", "web"];

    var STAGE_ICONS = {
        pending: "dashicons-marker",
        running: "dashicons-update",
        ok: "dashicons-yes-alt",
        error: "dashicons-warning",
        skipped: "dashicons-minus"
    };

    var DEFAULT_STRINGS = {
        enterPrefix: "Please enter a prefix to search for.",
        noResults: "No matching plugin or theme found.",
        genericError: "Something went wrong. Please try again.",
        resultsHeading: "Top matches",
        colName: "Name",
        colScore: "Score",
        colSource: "Source",
        colInstalled: "Installed",
        colActions: "Actions",
        installed: "Yes",
        notInstalled: "No",
        source_pattern: "Local database",
        source_veloria: "Extended code search",
        source_code: "Code scan",
        source_web: "WordPress.org",
        reportMatch: "Report this match",
        scanning: "Scanning…",
        startScan: "Start scan",
        cancelScan: "Cancel",
        scanCancelled: "Scan cancelled.",
        stagePending: "Waiting…",
        stageRunning: "Scanning…",
        stageSkipped: "Skipped — an exact match was already found",
        stageDisabled: "Disabled on this site",
        stageNoConsent: "Not enabled — no consent given",
        consentSaveError: "The setting could not be saved.",
        stageCached: "Served from cache",
        stageErrorGeneric: "Could not complete this step",
        stageFoundCount: "%d match(es) found",
        stageNoneFound: "No matches found",
        stagePartial: "Stopped early (time limit) — not every plugin/theme was checked",
        partialScan: "The code scan ran out of time before checking every installed plugin and theme.",
        reportNotesTemplate: 'Prefix "%1$s" matched "%2$s" with %3$s%% confidence.'
    };

    var CORROBORATION_BONUS = 6;
    var CORROBORATION_CAP = 99;

    var controller = null;
    var running = false;

    function config() {
        var value = window.cbdcPrefixFinder;

        return value && "object" === typeof value ? value : {};
    }

    function t(key) {
        var strings = config().i18n;

        if (strings && "string" === typeof strings[key] && "" !== strings[key]) {
            return strings[key];
        }

        return Object.prototype.hasOwnProperty.call(DEFAULT_STRINGS, key) ? DEFAULT_STRINGS[key] : key;
    }

    function el(id) {
        return document.getElementById(id);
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

    function sourceLabel(source) {
        if ("code" === source) {
            return t("source_code");
        }

        if ("web" === source) {
            return t("source_web");
        }

        if ("veloria" === source) {
            return t("source_veloria");
        }

        if ("pattern" === source) {
            return t("source_pattern");
        }

        return source || "";
    }

    function buildReportNotes(prefix, row) {
        return t("reportNotesTemplate")
            .replace("%1$s", prefix)
            .replace("%2$s", row.name)
            .replace("%3$s", String(row.score))
            .replace("%%", "%");
    }

    function fillReportForm(itemName, pluginOrThemeName, notes) {
        var nameInput = el("cbdc_report_name");
        var pluginSelect = el("cbdc_report_plugin");
        var notesInput = el("cbdc_report_notes");

        if (nameInput) {
            nameInput.value = itemName || "";
        }

        if (pluginSelect) {
            pluginSelect.value = pluginOrThemeName || "";
        }

        if (notesInput) {
            notesInput.value = notes || "";
        }

        var form = nameInput && nameInput.closest ? nameInput.closest(".cbdc-report-form") : null;

        if (form && form.scrollIntoView) {
            form.scrollIntoView({ behavior: "smooth", block: "start" });
        }

        if (nameInput && nameInput.focus) {
            nameInput.focus({ preventScroll: true });
        }
    }

    function makeReportButton(prefix, row) {
        var notes = buildReportNotes(prefix, row);
        var btn = document.createElement("button");

        btn.type = "button";
        btn.className = "button button-small cbdc-pf-report-btn";
        btn.textContent = t("reportMatch");
        btn.addEventListener("click", function () {
            fillReportForm(prefix, row.name, notes);
        });

        return btn;
    }

    function stageEl(stageKey) {
        var wrap = el("cbdc-pf-stages");

        if (!wrap) {
            return null;
        }

        return wrap.querySelector('.cbdc-pf-stage[data-stage="' + stageKey + '"]');
    }

    function showStages() {
        var wrap = el("cbdc-pf-stages");

        if (wrap) {
            wrap.style.display = "block";
        }
    }

    function resetStages() {
        STAGE_ORDER.forEach(function (key) {
            setStage(key, "pending");
        });
    }

    function setStage(stageKey, status, detailText) {
        var li = stageEl(stageKey);

        if (!li) {
            return;
        }

        li.className = "cbdc-pf-stage is-" + status;

        var icon = li.querySelector(".cbdc-pf-stage__icon");

        if (icon) {
            icon.className = "cbdc-pf-stage__icon dashicons " + (STAGE_ICONS[status] || STAGE_ICONS.pending);
        }

        var detail = li.querySelector(".cbdc-pf-stage__detail");

        if (!detail) {
            return;
        }

        if ("string" === typeof detailText) {
            detail.textContent = detailText;

            return;
        }

        if ("pending" === status) {
            detail.textContent = t("stagePending");
        } else if ("running" === status) {
            detail.textContent = t("stageRunning");
        } else if ("skipped" === status) {
            detail.textContent = t("stageSkipped");
        } else if ("error" === status) {
            detail.textContent = t("stageErrorGeneric");
        } else {
            detail.textContent = "";
        }
    }

    function countLabel(count) {
        if (!count) {
            return t("stageNoneFound");
        }

        return t("stageFoundCount").replace("%d", String(count));
    }

    function copyRow(row) {
        var copy = {};
        var key;

        for (key in row) {
            if (Object.prototype.hasOwnProperty.call(row, key)) {
                copy[key] = row[key];
            }
        }

        return copy;
    }

    function mergeResults(rows) {
        var byKey = {};

        rows.forEach(function (row) {
            if (!row || !row.name) {
                return;
            }

            var slug = String(row.slug || "").trim().toLowerCase();
            var key = slug ? "slug:" + slug : "name:" + String(row.name).toLowerCase();
            var entry = byKey[key];

            if (!entry) {
                byKey[key] = { row: row, sources: [row.source], installed: !!row.installed };

                return;
            }

            if (-1 === entry.sources.indexOf(row.source)) {
                entry.sources.push(row.source);
            }

            if (row.installed) {
                entry.installed = true;
            }

            if (row.score > entry.row.score) {
                entry.row = row;
            }
        });

        return Object.keys(byKey).map(function (key) {
            var entry = byKey[key];
            var merged = copyRow(entry.row);
            var extraSources = entry.sources.length - 1;

            merged.installed = entry.installed;
            merged.sources = entry.sources;

            if (extraSources > 0) {
                merged.score = Math.min(CORROBORATION_CAP, Math.round((merged.score + extraSources * CORROBORATION_BONUS) * 10) / 10);
            }

            return merged;
        });
    }

    function clearResults() {
        var container = el("cbdc-pf-results");

        if (container) {
            container.innerHTML = "";
        }
    }

    function renderTable(prefix, allResults, partialScan) {
        var container = el("cbdc-pf-results");

        if (!container) {
            return;
        }

        container.innerHTML = "";

        if (!allResults || !allResults.length) {
            var empty = document.createElement("p");

            empty.className = "cbdc-pf-error";
            empty.textContent = t("noResults");
            container.appendChild(empty);

            return;
        }

        allResults.sort(function (a, b) {
            return b.score - a.score;
        });

        var heading = document.createElement("h3");

        heading.className = "cbdc-pf-results-heading";
        heading.textContent = t("resultsHeading");
        container.appendChild(heading);

        var table = document.createElement("table");

        table.className = "widefat striped cbdc-pf-table";

        var thead = document.createElement("thead");
        var headerRow = document.createElement("tr");

        [t("colName"), t("colScore"), t("colSource"), t("colInstalled"), t("colActions")].forEach(function (text) {
            var th = document.createElement("th");

            th.textContent = text;
            headerRow.appendChild(th);
        });

        thead.appendChild(headerRow);
        table.appendChild(thead);

        var tbody = document.createElement("tbody");
        var fragment = document.createDocumentFragment();
        var canReport = null !== el("cbdc_report_name");

        allResults.forEach(function (row) {
            var tr = document.createElement("tr");

            var tdName = document.createElement("td");

            tdName.textContent = row.name || "";
            tr.appendChild(tdName);

            var tdScore = document.createElement("td");
            var scoreBadge = document.createElement("span");

            scoreBadge.className = scoreClass(row.score);
            scoreBadge.textContent = row.score + "%";
            tdScore.appendChild(scoreBadge);
            tr.appendChild(tdScore);

            var tdSource = document.createElement("td");

            tdSource.textContent = row.sources && row.sources.length > 1 ? row.sources.map(sourceLabel).join(" + ") : sourceLabel(row.source);
            tr.appendChild(tdSource);

            var tdInstalled = document.createElement("td");
            var installedBadge = document.createElement("span");

            installedBadge.className = "cbdc-pf-installed-badge " + (row.installed ? "cbdc-pf-installed-badge--yes" : "cbdc-pf-installed-badge--no");
            installedBadge.textContent = row.installed ? t("installed") : t("notInstalled");
            tdInstalled.appendChild(installedBadge);
            tr.appendChild(tdInstalled);

            var tdActions = document.createElement("td");

            if (canReport) {
                tdActions.appendChild(makeReportButton(prefix, row));
            }

            tr.appendChild(tdActions);

            fragment.appendChild(tr);
        });

        tbody.appendChild(fragment);
        table.appendChild(tbody);
        container.appendChild(table);

        if (!partialScan) {
            return;
        }

        var notice = document.createElement("div");

        notice.className = "cbdc-ai-insight cbdc-ai-insight--warning cbdc-pf-partial-notice";

        var noticeIcon = document.createElement("span");

        noticeIcon.className = "cbdc-ai-insight__icon dashicons dashicons-warning";
        noticeIcon.setAttribute("aria-hidden", "true");
        notice.appendChild(noticeIcon);

        var noticeText = document.createElement("p");

        noticeText.className = "cbdc-ai-insight__text";
        noticeText.textContent = t("partialScan");
        notice.appendChild(noticeText);

        container.appendChild(notice);
    }

    function showError(message) {
        var container = el("cbdc-pf-results");

        if (!container) {
            return;
        }

        container.innerHTML = "";

        var p = document.createElement("p");

        p.className = "cbdc-pf-error";
        p.textContent = message || t("genericError");
        container.appendChild(p);
    }

    function getPrefix() {
        var input = el("cbdc-pf-prefix-input");

        return input ? input.value.trim() : "";
    }

    function setRunning(state) {
        var button = el("cbdc-pf-scan-btn");

        running = state;

        if (!button) {
            return;
        }

        button.textContent = state ? t("cancelScan") : t("startScan");
        button.classList.toggle("cbdc-pf-scanning", state);
    }

    function abortScan() {
        if (controller) {
            controller.abort();
            controller = null;
        }
    }

    function postAjax(action, prefix, extra) {
        var cfg = config();
        var url = cfg.ajaxUrl || window.ajaxurl || "";

        if ("" === url || "undefined" === typeof window.fetch) {
            return Promise.reject(new Error("cbdc_pf_not_configured"));
        }

        var body = new URLSearchParams();

        body.append("action", action);
        body.append("nonce", cfg.nonce || "");
        body.append("prefix", prefix);

        if (extra) {
            Object.keys(extra).forEach(function (key) {
                body.append(key, extra[key]);
            });
        }

        var options = {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: body.toString()
        };

        if (controller) {
            options.signal = controller.signal;
        }

        return window.fetch(url, options).then(function (response) {
            return response.json().catch(function () {
                return null;
            });
        });
    }

    function isAbort(error) {
        return error && ("AbortError" === error.name || "cbdc_pf_aborted" === error.message);
    }

    function stageDetailFor(json, fallbackCount) {
        if (json && json.data && json.data.skipped) {
            return config().remoteAvailable === false ? t("stageDisabled") : t("stageNoConsent");
        }

        if (json && json.data && json.data.cached) {
            return countLabel(fallbackCount) + " — " + t("stageCached");
        }

        return countLabel(fallbackCount);
    }

    function runCodeScan(prefix, offset, chunkCount, accumulated) {
        offset = offset || 0;
        chunkCount = chunkCount || 0;
        accumulated = accumulated || [];

        if (chunkCount >= MAX_CHUNKS) {
            return Promise.resolve({ matches: accumulated, partial: true });
        }

        return postAjax("cbdc_pf_deep_scan", prefix, { offset: offset }).then(function (json) {
            if (!json || true !== json.success) {
                var message = json && json.data ? json.data.message : null;
                var error = new Error(message || "cbdc_pf_deep_scan_failed");

                error.userMessage = message;
                error.partialAccumulated = accumulated;

                throw error;
            }

            var data = json.data || {};
            var merged = accumulated.concat(data.matches || []);

            if (data.finished) {
                return { matches: merged, partial: false };
            }

            var fraction = data.total ? data.next_offset / data.total : 0;

            setStage("code", "running", Math.round(fraction * 100) + "%");

            return runCodeScan(prefix, data.next_offset, chunkCount + 1, merged);
        });
    }

    function runVeloriaScan(prefix) {
        return postAjax("cbdc_pf_veloria_scan", prefix)
            .then(function (json) {
                var matches = [];
                var errorMessage = null;

                if (json && true === json.success) {
                    matches = (json.data && json.data.matches) || [];
                    errorMessage = (json.data && json.data.error) || null;
                } else {
                    errorMessage = (json && json.data && json.data.message) || t("stageErrorGeneric");
                }

                if (errorMessage) {
                    setStage("veloria", "error", errorMessage);
                } else {
                    setStage("veloria", "ok", stageDetailFor(json, matches.length));
                }

                return matches;
            })
            .catch(function (error) {
                if (isAbort(error)) {
                    throw error;
                }

                setStage("veloria", "error", t("stageErrorGeneric"));

                return [];
            });
    }

    function runWebScan(prefix) {
        return postAjax("cbdc_pf_web_scan", prefix)
            .then(function (json) {
                var matches = [];
                var errorMessage = null;

                if (json && true === json.success) {
                    matches = (json.data && json.data.matches) || [];
                    errorMessage = (json.data && json.data.error) || null;
                } else {
                    errorMessage = (json && json.data && json.data.message) || t("stageErrorGeneric");
                }

                if (errorMessage) {
                    setStage("web", "error", errorMessage);
                } else {
                    setStage("web", "ok", stageDetailFor(json, matches.length));
                }

                return matches;
            })
            .catch(function (error) {
                if (isAbort(error)) {
                    throw error;
                }

                setStage("web", "error", t("stageErrorGeneric"));

                return [];
            });
    }

    function skipRemainingStages() {
        setStage("veloria", "skipped");
        setStage("code", "skipped");
        setStage("web", "skipped");
    }

    function finishScan() {
        controller = null;
        setRunning(false);
    }

    function doScan() {
        var prefix = getPrefix();

        if (!prefix) {
            showError(t("enterPrefix"));

            return;
        }

        clearResults();
        showStages();
        resetStages();
        setStage("pattern", "running");

        controller = "undefined" !== typeof window.AbortController ? new window.AbortController() : null;
        setRunning(true);

        var patternResults = [];

        postAjax("cbdc_pf_scan", prefix)
            .then(function (json) {
                if (!json || true !== json.success) {
                    setStage("pattern", "error");
                    skipRemainingStages();
                    showError(json && json.data ? json.data.message : null);

                    return null;
                }

                patternResults = (json.data && json.data.all_results) || [];
                setStage("pattern", "ok", countLabel(patternResults.length));

                if (json.data && json.data.strong_match) {
                    skipRemainingStages();
                    renderTable(prefix, mergeResults(patternResults), false);

                    return null;
                }

                setStage("code", "running", "0%");

                return runCodeScan(prefix, 0, 0, []).then(function (codeOutcome) {
                    var codeMatches = codeOutcome.matches || [];

                    if (codeOutcome.partial) {
                        setStage("code", "ok", t("stagePartial") + " — " + countLabel(codeMatches.length));
                    } else {
                        setStage("code", "ok", countLabel(codeMatches.length));
                    }

                    setStage("veloria", "running");

                    return runVeloriaScan(prefix).then(function (veloriaMatches) {
                        setStage("web", "running");

                        return runWebScan(prefix).then(function (webMatches) {
                            var combined = mergeResults(patternResults.concat(codeMatches, veloriaMatches, webMatches));

                            renderTable(prefix, combined, !!codeOutcome.partial);
                        });
                    });
                });
            })
            .catch(function (error) {
                if (isAbort(error)) {
                    skipRemainingStages();
                    showError(t("scanCancelled"));

                    return;
                }

                if (error && error.partialAccumulated) {
                    setStage("code", "error", error.userMessage || t("stageErrorGeneric"));
                    setStage("veloria", "skipped");
                    setStage("web", "skipped");
                    renderTable(prefix, mergeResults(patternResults.concat(error.partialAccumulated)), true);

                    return;
                }

                setStage("pattern", "error");
                skipRemainingStages();
                showError(t("genericError"));
            })
            .then(finishScan, finishScan);
    }

    function onScanButton() {
        if (running) {
            abortScan();

            return;
        }

        doScan();
    }

    function initConsent() {
        var checkbox = el("cbdc-pf-consent");

        if (!checkbox) {
            return;
        }

        checkbox.addEventListener("change", function () {
            var granted = checkbox.checked;
            var feedback = el("cbdc-pf-consent-feedback");

            checkbox.disabled = true;

            if (feedback) {
                feedback.textContent = "";
            }

            var cfg = config();
            var url = cfg.ajaxUrl || window.ajaxurl || "";

            if ("" === url || "undefined" === typeof window.fetch) {
                checkbox.checked = !granted;
                checkbox.disabled = false;

                if (feedback) {
                    feedback.textContent = t("consentSaveError");
                }

                return;
            }

            var body = new URLSearchParams();

            body.append("action", "cbdc_pf_set_consent");
            body.append("nonce", cfg.nonce || "");
            body.append("consent", granted ? "1" : "0");

            window
                .fetch(url, {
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

                    var saved = !!(payload.data && payload.data.consent);

                    checkbox.checked = saved;

                    if (window.cbdcPrefixFinder && "object" === typeof window.cbdcPrefixFinder) {
                        window.cbdcPrefixFinder.remoteSearch = saved;
                    }
                })
                .catch(function (error) {
                    checkbox.checked = !granted;

                    if (feedback) {
                        feedback.textContent = error && error.message ? error.message : t("consentSaveError");
                    }
                })
                .then(function () {
                    checkbox.disabled = false;
                });
        });
    }

    function onReady(fn) {
        if ("loading" !== document.readyState) {
            fn();
        } else {
            document.addEventListener("DOMContentLoaded", fn);
        }
    }

    onReady(function () {
        var scanBtn = el("cbdc-pf-scan-btn");
        var input = el("cbdc-pf-prefix-input");

        if (scanBtn) {
            scanBtn.addEventListener("click", onScanButton);
        }

        if (input) {
            input.addEventListener("keydown", function (event) {
                if ("Enter" !== event.key) {
                    return;
                }

                event.preventDefault();

                if (!running) {
                    doScan();
                }
            });
        }

        initConsent();

        window.addEventListener("beforeunload", abortScan);
    });
})();