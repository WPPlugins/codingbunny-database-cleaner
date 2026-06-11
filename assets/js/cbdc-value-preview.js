(function () {
    "use strict";

    const IDS = {
        overlay: "cbdc-preview-modal",
        close: "cbdc-preview-modal-close",
        entity: "cbdc-preview-modal-entity",
        title: "cbdc-preview-modal-title",
        type: "cbdc-preview-modal-type",
        idWrap: "cbdc-preview-modal-id-wrap",
        idVal: "cbdc-preview-modal-id",
        value: "cbdc-preview-modal-value",
    };

    const el = {};
    document.addEventListener("DOMContentLoaded", function () {
        Object.keys(IDS).forEach(function (k) {
            el[k] = document.getElementById(IDS[k]);
        });
    });

    function openModal() {
        el.overlay.style.display = "flex";
        document.body.style.overflow = "hidden";
        el.close.focus();
    }

    function closeModal() {
        el.overlay.style.display = "none";
        document.body.style.overflow = "";
    }

    function setLoading(key, entity) {
        el.entity.textContent = entity;
        el.title.textContent = key;
        el.type.textContent = "…";
        el.idWrap.style.display = "none";
        el.value.textContent = "Loading…";
    }

    function populateModal(data) {
        el.entity.textContent = data.entity;
        el.title.textContent = data.key;
        el.type.textContent = data.type;

        if (data.id && parseInt(data.id, 10) > 0) {
            el.idVal.textContent = data.id;
            el.idWrap.style.display = "";
        } else {
            el.idWrap.style.display = "none";
        }

        el.value.textContent = data.value;
    }

    function showError(msg) {
        el.value.textContent = "Error: " + msg;
        el.type.textContent = "—";
    }

    function fetchValue(entity, key, id, siteId) {
        var body = new URLSearchParams({
            action: "cbdc_preview_value",
            nonce: window.cbdcPreviewNonce || "",
            entity: entity,
            key: key,
            id: id,
            site_id: siteId,
        });

        fetch(window.ajaxurl, { method: "POST", body: body })
            .then(function (r) {
                return r.json();
            })
            .then(function (res) {
                if (res.success) {
                    populateModal(res.data);
                } else {
                    showError((res.data && res.data.message) || "Unknown error");
                }
            })
            .catch(function () {
                showError("Request failed.");
            });
    }

    document.addEventListener("click", function (e) {
        var trigger = e.target.closest(".cbdc-preview-trigger");
        if (trigger) {
            e.preventDefault();
            var key = trigger.dataset.key || "";
            var entity = trigger.dataset.entity || "option";
            var id = trigger.dataset.id || 0;
            var siteId = trigger.dataset.siteId || 1;
            if (!key) return;

            if (entity === "as_log") {
                var message = trigger.dataset.message || "";
                openModal();
                populateModal({ entity: entity, key: key, type: "log", id: id, value: message });
                return;
            }

            setLoading(key, entity);
            openModal();
            fetchValue(entity, key, id, siteId);
            return;
        }

        if (e.target.id === IDS.close) {
            closeModal();
            return;
        }

        if (e.target.id === IDS.overlay) {
            closeModal();
        }
    });

    document.addEventListener("keydown", function (e) {
        if (e.key === "Escape" && el.overlay && el.overlay.style.display === "flex") {
            closeModal();
        }
    });
})();