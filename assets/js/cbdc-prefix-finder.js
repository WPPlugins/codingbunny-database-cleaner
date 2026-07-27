(function () {
	"use strict";

	var cfg  = window.cbdcPrefixFinder || {};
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

	function sourceLabel(source) {
		if (source === "code")    return i18n.source_code    || "Code scan";
		if (source === "web")     return i18n.source_web     || "WordPress.org";
		if (source === "veloria") return i18n.source_veloria || "Remote code scan";
		if (source === "pattern") return i18n.source_pattern || "Local database";
		return source || "";
	}

	function buildReportNotes(prefix, row) {
		var template = i18n.reportNotesTemplate || 'Prefix "%1$s" matched "%2$s" with %3$s%% confidence.';

		return template
			.replace("%1$s", prefix)
			.replace("%2$s", row.name)
			.replace("%3$s", row.score);
	}

	function fillReportForm(itemName, pluginOrThemeName, notes) {
		var nameInput    = el("cbdc_report_name");
		var pluginSelect = el("cbdc_report_plugin");
		var notesInput   = el("cbdc_report_notes");

		if (nameInput)    nameInput.value   = itemName           || "";
		if (pluginSelect) pluginSelect.value = pluginOrThemeName || "";
		if (notesInput)   notesInput.value  = notes              || "";

		var form = nameInput ? nameInput.closest(".cbdc-report-form") : null;
		if (form && form.scrollIntoView) {
			form.scrollIntoView({ behavior: "smooth", block: "start" });
		}
		if (nameInput && nameInput.focus) {
			nameInput.focus({ preventScroll: true });
		}
	}

	function makeReportButton(prefix, row) {
		var label = i18n.reportMatch || "Report this match";
		var notes = buildReportNotes(prefix, row);

		var btn       = document.createElement("button");
		btn.type      = "button";
		btn.className = "button button-small cbdc-pf-report-btn";
		btn.textContent = label;
		btn.addEventListener("click", function () {
			fillReportForm(prefix, row.name, notes);
		});
		return btn;
	}

	var STAGE_ORDER = ["pattern", "code", "veloria", "web"];

	function stageEl(stageKey) {
		var wrap = el("cbdc-pf-stages");
		if (!wrap) return null;
		return wrap.querySelector('.cbdc-pf-stage[data-stage="' + stageKey + '"]');
	}

	function showStages() {
		var wrap = el("cbdc-pf-stages");
		if (wrap) wrap.style.display = "block";
	}

	function resetStages() {
		STAGE_ORDER.forEach(function (key) {
			setStage(key, "pending");
		});
	}

	var STAGE_ICONS = {
		pending: "dashicons-marker",
		running: "dashicons-update",
		ok:      "dashicons-yes-alt",
		error:   "dashicons-warning",
		skipped: "dashicons-minus",
	};

	function setStage(stageKey, status, detailText) {
		var li = stageEl(stageKey);
		if (!li) return;

		li.className = "cbdc-pf-stage is-" + status;

		var icon = li.querySelector(".cbdc-pf-stage__icon");
		if (icon) {
			icon.className = "cbdc-pf-stage__icon dashicons " + (STAGE_ICONS[status] || "dashicons-marker");
		}

		var detail = li.querySelector(".cbdc-pf-stage__detail");
		if (detail) {
			if (typeof detailText === "string") {
				detail.textContent = detailText;
			} else {
				var fallback =
					status === "pending" ? (i18n.stagePending || "") :
					status === "running" ? (i18n.stageRunning || "") :
					status === "skipped" ? (i18n.stageSkipped || "") :
					status === "error"   ? (i18n.stageErrorGeneric || "") :
					"";
				detail.textContent = fallback;
			}
		}
	}

	function countLabel(count) {
		if (!count) return i18n.stageNoneFound || "No matches found";
		var template = i18n.stageFoundCount || "%d match(es) found";
		return template.replace("%d", String(count));
	}

	function copyRow(row) {
		var copy = {};
		for (var k in row) {
			if (Object.prototype.hasOwnProperty.call(row, k)) copy[k] = row[k];
		}
		return copy;
	}

	var CORROBORATION_BONUS = 6;
	var CORROBORATION_CAP   = 99;

	function mergeResults(rows) {
		var byKey = {};

		rows.forEach(function (row) {
			if (!row || !row.name) return;

			var slug = (row.slug || "").trim().toLowerCase();
			var key  = slug ? "slug:" + slug : "name:" + row.name.toLowerCase();

			var entry = byKey[key];

			if (!entry) {
				byKey[key] = { row: row, sources: [row.source], installed: !!row.installed };
				return;
			}

			if (entry.sources.indexOf(row.source) === -1) {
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
			var entry         = byKey[key];
			var merged        = copyRow(entry.row);
			var extraSources  = entry.sources.length - 1;

			merged.installed = entry.installed;
			merged.sources   = entry.sources;

			if (extraSources > 0) {
				merged.score = Math.min(
					CORROBORATION_CAP,
					Math.round((merged.score + extraSources * CORROBORATION_BONUS) * 10) / 10
				);
			}

			return merged;
		});
	}

	function renderTable(prefix, allResults, partialScan) {
		var container = el("cbdc-pf-results");
		if (!container) return;

		container.innerHTML = "";

		if (!allResults || !allResults.length) {
			var p = document.createElement("p");
			p.className   = "cbdc-pf-error";
			p.textContent = i18n.noResults || "No matching plugin or theme found.";
			container.appendChild(p);
			return;
		}

		allResults.sort(function (a, b) { return b.score - a.score; });

		var heading = document.createElement("h3");
		heading.className   = "cbdc-pf-results-heading";
		heading.textContent = i18n.resultsHeading || "Top matches";
		container.appendChild(heading);

		var table = document.createElement("table");
		table.className = "widefat striped cbdc-pf-table";

		var thead = document.createElement("thead");
		var headerRow = document.createElement("tr");
		[
			i18n.colName      || "Name",
			i18n.colScore     || "Score",
			i18n.colSource    || "Source",
			i18n.colInstalled || "Installed",
			i18n.colActions   || "Actions",
		].forEach(function (text) {
			var th = document.createElement("th");
			th.textContent = text;
			headerRow.appendChild(th);
		});
		thead.appendChild(headerRow);
		table.appendChild(thead);

		var tbody = document.createElement("tbody");

		allResults.forEach(function (row) {
			var tr = document.createElement("tr");

			var tdName = document.createElement("td");
			tdName.textContent = row.name || "";
			tr.appendChild(tdName);

			var tdScore = document.createElement("td");
			var scoreBadge = document.createElement("span");
			scoreBadge.className   = scoreClass(row.score);
			scoreBadge.textContent = row.score + "%";
			tdScore.appendChild(scoreBadge);
			tr.appendChild(tdScore);

			var tdSource = document.createElement("td");
			tdSource.textContent = (row.sources && row.sources.length > 1)
				? row.sources.map(sourceLabel).join(" + ")
				: sourceLabel(row.source);
			tr.appendChild(tdSource);

			var tdInstalled = document.createElement("td");
			var installedBadge = document.createElement("span");
			installedBadge.className   = "cbdc-pf-installed-badge " + (row.installed ? "cbdc-pf-installed-badge--yes" : "cbdc-pf-installed-badge--no");
			installedBadge.textContent = row.installed ? (i18n.installed || "Yes") : (i18n.notInstalled || "No");
			tdInstalled.appendChild(installedBadge);
			tr.appendChild(tdInstalled);

			var tdActions = document.createElement("td");
			if (el("cbdc_report_name")) {
				tdActions.appendChild(makeReportButton(prefix, row));
			}
			tr.appendChild(tdActions);

			tbody.appendChild(tr);
		});

		table.appendChild(tbody);
		container.appendChild(table);

		if (partialScan) {
			var notice     = document.createElement("div");
			notice.className = "cbdc-ai-insight cbdc-ai-insight--warning cbdc-pf-partial-notice";

			var noticeIcon = document.createElement("span");
			noticeIcon.className = "cbdc-ai-insight__icon dashicons dashicons-warning";
			noticeIcon.setAttribute("aria-hidden", "true");
			notice.appendChild(noticeIcon);

			var noticeText = document.createElement("p");
			noticeText.className   = "cbdc-ai-insight__text";
			noticeText.textContent = i18n.partialScan || "The code scan ran out of time before checking every installed plugin and theme.";
			notice.appendChild(noticeText);

			container.appendChild(notice);
		}
	}

	function showError(message) {
		var container = el("cbdc-pf-results");
		if (!container) return;
		container.innerHTML = "";
		var p = document.createElement("p");
		p.className   = "cbdc-pf-error";
		p.textContent = message || i18n.genericError || "Something went wrong. Please try again.";
		container.appendChild(p);
	}

	function getPrefix() {
		var input = el("cbdc-pf-prefix-input");
		return input ? input.value.trim() : "";
	}

	function postAjax(action, prefix, extra) {
		var body = new URLSearchParams();
		body.append("action", action);
		body.append("nonce",  cfg.nonce);
		body.append("prefix", prefix);

		if (extra) {
			Object.keys(extra).forEach(function (key) {
				body.append(key, extra[key]);
			});
		}

		return fetch(cfg.ajaxUrl, {
			method:      "POST",
			credentials: "same-origin",
			headers:     { "Content-Type": "application/x-www-form-urlencoded" },
			body:        body.toString(),
		}).then(function (r) { return r.json(); });
	}

	function runCodeScan(prefix, offset, chunkCount, accumulated) {
		offset     = offset     || 0;
		chunkCount = chunkCount || 0;
		accumulated = accumulated || [];

		if (chunkCount >= MAX_CHUNKS) {
			return Promise.resolve({ matches: accumulated, partial: true });
		}

		return postAjax("cbdc_pf_deep_scan", prefix, { offset: offset }).then(function (json) {
			if (!json || !json.success) {
				var msg = json && json.data ? json.data.message : null;
				var err = new Error(msg || "cbdc_pf_deep_scan_failed");
				err.userMessage = msg;
				err.partialAccumulated = accumulated;
				throw err;
			}

			var data = json.data;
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
			.catch(function () {
				return null;
			})
			.then(function (json) {
				var matches      = [];
				var errorMessage = null;

				if (json && json.success) {
					matches      = json.data.matches || [];
					errorMessage = json.data.error || null;
				} else {
					errorMessage = (json && json.data && json.data.message) || i18n.stageErrorGeneric || null;
				}

				if (errorMessage) {
					setStage("veloria", "error", errorMessage);
				} else {
					setStage("veloria", "ok", countLabel(matches.length));
				}

				return matches;
			});
	}

	function doScan() {
		var prefix = getPrefix();

		if (!prefix) {
			showError(i18n.enterPrefix);
			return;
		}

		el("cbdc-pf-results").innerHTML = "";
		showStages();
		resetStages();
		setStage("pattern", "running");

		postAjax("cbdc_pf_scan", prefix)
			.then(function (json) {
				if (!json || !json.success) {
					setStage("pattern", "error");
					setStage("veloria", "skipped");
					setStage("code", "skipped");
					setStage("web", "skipped");
					showError(json && json.data ? json.data.message : null);
					return;
				}

				var patternResults = json.data.all_results || [];
				setStage("pattern", "ok", countLabel(patternResults.length));

				if (json.data.strong_match) {
					setStage("veloria", "skipped");
					setStage("code", "skipped");
					setStage("web", "skipped");
					renderTable(prefix, mergeResults(patternResults), false);
					return;
				}

				setStage("code", "running", "0%");

				return runCodeScan(prefix, 0, 0, []).then(function (codeOutcome) {
					var codeMatches = codeOutcome.matches || [];

					if (codeOutcome.partial) {
						setStage("code", "ok", (i18n.stagePartial || "") + " — " + countLabel(codeMatches.length));
					} else {
						setStage("code", "ok", countLabel(codeMatches.length));
					}

					setStage("veloria", "running");

					return runVeloriaScan(prefix).then(function (veloriaMatches) {
						setStage("web", "running");

						return postAjax("cbdc_pf_web_scan", prefix).then(function (webJson) {
							var webMatches = [];
							var webErrorMessage = null;

							if (webJson && webJson.success) {
								webMatches = webJson.data.matches || [];
								webErrorMessage = webJson.data.error || null;
							} else {
								webErrorMessage = webJson && webJson.data ? webJson.data.message : (i18n.stageErrorGeneric || null);
							}

							if (webErrorMessage) {
								setStage("web", "error", webErrorMessage);
							} else {
								setStage("web", "ok", countLabel(webMatches.length));
							}

							var combined = mergeResults(patternResults.concat(codeMatches, veloriaMatches, webMatches));
							renderTable(prefix, combined, !!codeOutcome.partial);
						});
					});
				}).catch(function (err) {
					var codeMatches = (err && err.partialAccumulated) || [];
					setStage("code", "error", (err && err.userMessage) || i18n.stageErrorGeneric);
					setStage("veloria", "skipped");
					setStage("web", "skipped");

					var combined = mergeResults(patternResults.concat(codeMatches));
					renderTable(prefix, combined, true);
				});
			})
			.catch(function () {
				setStage("pattern", "error");
				setStage("veloria", "skipped");
				setStage("code", "skipped");
				setStage("web", "skipped");
				showError(i18n.genericError);
			});
	}

	document.addEventListener("DOMContentLoaded", function () {
		var scanBtn = el("cbdc-pf-scan-btn");
		var input   = el("cbdc-pf-prefix-input");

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