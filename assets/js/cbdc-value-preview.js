(function () {
    "use strict";

    var IDS = {
        overlay: "cbdc-preview-modal",
        close: "cbdc-preview-modal-close",
        entity: "cbdc-preview-modal-entity",
        title: "cbdc-preview-modal-title",
        type: "cbdc-preview-modal-type",
        idWrap: "cbdc-preview-modal-id-wrap",
        idVal: "cbdc-preview-modal-id",
        value: "cbdc-preview-modal-value"
    };

    var FOCUSABLE = 'a[href], button:not([disabled]), textarea, input, select, [tabindex]:not([tabindex="-1"])';

    var DEFAULT_STRINGS = {
        previewLoading: "Loading…",
        previewUnknownError: "Unknown error",
        previewRequestFailed: "Request failed.",
        previewErrorPrefix: "Error: ",
        previewEmptyValue: "(empty)",
        previewTypeLog: "log",
        previewTypeUnknown: "—"
    };

    var el = null;
    var isOpen = false;
    var lastFocus = null;
    var controller = null;
    var sequence = 0;

    function bag(name) {
        var value = window[name];

        return value && "object" === typeof value ? value : {};
    }

    function t(key) {
        var sources = [bag("cbdcValuePreview").i18n || {}, bag("cbdcData"), bag("cbdcStrings")];
        var i;

        for (i = 0; i < sources.length; i++) {
            if (sources[i] && "string" === typeof sources[i][key] && "" !== sources[i][key]) {
                return sources[i][key];
            }
        }

        return Object.prototype.hasOwnProperty.call(DEFAULT_STRINGS, key) ? DEFAULT_STRINGS[key] : key;
    }

    function elements() {
        if (el && el.overlay && document.body.contains(el.overlay)) {
            return el;
        }

        var found = {};
        var key;

        for (key in IDS) {
            if (Object.prototype.hasOwnProperty.call(IDS, key)) {
                found[key] = document.getElementById(IDS[key]);
            }
        }

        el = found.overlay ? found : null;

        return el;
    }

    function abortPending() {
        if (controller) {
            controller.abort();
            controller = null;
        }
    }

    function openModal() {
        var nodes = elements();

        if (!nodes) {
            return false;
        }

        lastFocus = document.activeElement;
        nodes.overlay.style.display = "flex";
        nodes.overlay.removeAttribute("aria-hidden");
        document.body.style.overflow = "hidden";
        isOpen = true;

        if (nodes.close) {
            nodes.close.focus();
        }

        return true;
    }

    function closeModal() {
        var nodes = elements();

        abortPending();
        isOpen = false;

        if (!nodes) {
            return;
        }

        nodes.overlay.style.display = "none";
        nodes.overlay.setAttribute("aria-hidden", "true");
        document.body.style.overflow = "";

        if (lastFocus && "function" === typeof lastFocus.focus && document.body.contains(lastFocus)) {
            lastFocus.focus();
        }

        lastFocus = null;
    }

    function setLoading(key, entity) {
        var nodes = elements();

        if (!nodes) {
            return;
        }

        nodes.entity.textContent = entity;
        nodes.title.textContent = key;
        nodes.type.textContent = "…";
        nodes.idWrap.style.display = "none";
        nodes.value.textContent = t("previewLoading");
    }

    function populateModal(data) {
        var nodes = elements();

        if (!nodes) {
            return;
        }

        var id = parseInt(data.id, 10);
        var value = "undefined" === typeof data.value || null === data.value ? "" : String(data.value);

        nodes.entity.textContent = data.entity || "";
        nodes.title.textContent = data.key || "";
        nodes.type.textContent = data.type || t("previewTypeUnknown");

        if (id > 0) {
            nodes.idVal.textContent = String(id);
            nodes.idWrap.style.display = "";
        } else {
            nodes.idWrap.style.display = "none";
        }

        nodes.value.textContent = "" !== value ? value : t("previewEmptyValue");
    }

    function showError(message) {
        var nodes = elements();

        if (!nodes) {
            return;
        }

        nodes.value.textContent = t("previewErrorPrefix") + message;
        nodes.type.textContent = t("previewTypeUnknown");
    }

    function ajaxUrl() {
        var config = bag("cbdcValuePreview");

        return config.ajaxUrl || window.ajaxurl || "";
    }

    function ajaxNonce() {
        var config = bag("cbdcValuePreview");

        return config.nonce || window.cbdcPreviewNonce || "";
    }

    function fetchValue(entity, key, id, siteId) {
        var url = ajaxUrl();

        if ("" === url || "undefined" === typeof window.fetch) {
            showError(t("previewRequestFailed"));
            return;
        }

        abortPending();

        var ticket = ++sequence;
        var options = {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/x-www-form-urlencoded" }
        };

        if ("undefined" !== typeof window.AbortController) {
            controller = new window.AbortController();
            options.signal = controller.signal;
        }

        var body = new URLSearchParams();

        body.append("action", "cbdc_preview_value");
        body.append("nonce", ajaxNonce());
        body.append("entity", entity);
        body.append("key", key);
        body.append("id", String(id));
        body.append("site_id", String(siteId));

        options.body = body.toString();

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

                if (payload && true === payload.success) {
                    populateModal(payload.data || {});
                    return;
                }

                showError(
                    payload && payload.data && payload.data.message ? String(payload.data.message) : t("previewUnknownError")
                );
            })
            .catch(function (error) {
                if (ticket !== sequence || !isOpen || (error && "AbortError" === error.name)) {
                    return;
                }

                showError(t("previewRequestFailed"));
            });
    }

    function logMessage(trigger) {
        if (trigger.dataset.message) {
            return trigger.dataset.message;
        }

        var title = trigger.getAttribute("title");

        if (title) {
            return title;
        }

        return trigger.textContent || "";
    }

    function trapFocus(event) {
        var nodes = elements();

        if (!nodes || !isOpen || "Tab" !== event.key) {
            return;
        }

        var focusable = Array.prototype.filter.call(nodes.overlay.querySelectorAll(FOCUSABLE), function (node) {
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

        var trigger = target.closest(".cbdc-preview-trigger");

        if (trigger) {
            event.preventDefault();

            var key = trigger.dataset.key || "";
            var entity = trigger.dataset.entity || "option";
            var id = trigger.dataset.id || trigger.dataset.logId || 0;
            var siteId = trigger.dataset.siteId || 1;

            if ("" === key) {
                return;
            }

            if ("as_log" === entity) {
                abortPending();
                sequence++;

                if (openModal()) {
                    populateModal({
                        entity: entity,
                        key: key,
                        type: t("previewTypeLog"),
                        id: id,
                        value: logMessage(trigger)
                    });
                }

                return;
            }

            setLoading(key, entity);

            if (openModal()) {
                fetchValue(entity, key, id, siteId);
            }

            return;
        }

        if (target.id === IDS.close || target.closest("#" + IDS.close)) {
            closeModal();
            return;
        }

        if (target.id === IDS.overlay) {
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