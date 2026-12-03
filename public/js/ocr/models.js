document.addEventListener('DOMContentLoaded', function () {
    const pageEl = document.getElementById('ocr-models-page');
    if (!pageEl) return;

    const storeUrl = pageEl.dataset.storeUrl || '';
    const updateTpl = pageEl.dataset.updateTemplate || '';
    const testTpl = pageEl.dataset.testTemplate || '';
    const healthUrl = pageEl.dataset.healthUrl || '';
    const verifyUrl = pageEl.dataset.verifyUrl || '';
    const csrfToken = pageEl.dataset.csrf || '';
    let editingModelId = null;

    const healthPillBtn = document.getElementById('ocr-btn-check-health');
    const healthPillText = document.getElementById('ocr-health-pill-text');
    const healthBannerEl = document.getElementById('ocr-health-banner');
    const tmOfflineWarn = document.getElementById('ocr-tm-offline-warn');
    const mfVerifyBtn = document.getElementById('ocr-mf-verify-btn');
    const mfVerifyResult = document.getElementById('ocr-mf-verify-result');
    const tmVerifyBtn = document.getElementById('ocr-tm-verify-btn');
    const tmVerifyResult = document.getElementById('ocr-tm-verify-result');

    const formModalEl = document.getElementById('ocrModelFormModal');
    const testModalEl = document.getElementById('ocrModelTestModal');
    const formEl = document.getElementById('ocr-model-form');
    const methodEl = document.getElementById('ocr-mf-method');
    const titleEl = document.getElementById('ocr-mf-title');

    const nameEl = document.getElementById('ocr-mf-name');
    const kindEl = document.getElementById('ocr-mf-kind');
    const providerEl = document.getElementById('ocr-mf-provider');
    const endpointEl = document.getElementById('ocr-mf-endpoint');
    const modelNameEl = document.getElementById('ocr-mf-model-name');
    const modelLabelEl = document.getElementById('ocr-mf-model-label');
    const languageEl = document.getElementById('ocr-mf-language');
    const resultTypeEl = document.getElementById('ocr-mf-result-type');
    const promptEl = document.getElementById('ocr-mf-prompt');
    const promptLabelEl = document.getElementById('ocr-mf-prompt-label');
    const promptColEl = document.getElementById('ocr-mf-prompt-col');
    const tempEl = document.getElementById('ocr-mf-temp');
    const tempColEl = document.getElementById('ocr-mf-temp-col');
    const secretEl = document.getElementById('ocr-mf-secret');
    const secretHintEl = document.getElementById('ocr-mf-secret-hint');
    const clearWrapEl = document.getElementById('ocr-mf-clear-secret-wrap');
    const clearCbEl = document.getElementById('ocr-mf-clear-secret');
    const rateEl = document.getElementById('ocr-mf-rate');
    const fallbackEl = document.getElementById('ocr-mf-fallback');
    const enabledEl = document.getElementById('ocr-mf-enabled');

    const endpointGrp = document.getElementById('ocr-mf-endpoint-group');
    const llamaGrp = document.getElementById('ocr-mf-llama-group');
    const promptGrp = document.getElementById('ocr-mf-prompt-group');

    const DEFAULT_PROMPT = 'Chỉ chép lại đúng chữ viết tay tiếng Việt trong ảnh, giữ nguyên chính tả và từ địa phương, không sửa, không giải thích, ô trống trả chuỗi rỗng.';
    const SECRET_CRYPTO_NOTE = 'Mã hoá trong DB bằng APP_KEY, chỉ hiện 4 ký tự cuối.';

    function syncProviderFields() {
        const p = providerEl.value;
        const isLlama = p === 'llamaparse';
        const isLocalOpenAi = p === 'local_openai';
        endpointGrp.classList.remove('d-none');
        llamaGrp.classList.toggle('d-none', !isLlama);
        promptGrp.classList.remove('d-none');

        if (isLlama) {
            modelLabelEl.textContent = 'Tier (agentic / cost_effective / fast)';
            modelNameEl.placeholder = 'agentic';
            endpointEl.placeholder = 'https://api.cloud.llamaindex.ai';
            promptLabelEl.textContent = 'Custom Prompt (LlamaParse Agentic)';
            tempColEl.classList.add('d-none');
            promptColEl.classList.remove('col-md-9');
            promptColEl.classList.add('col-12');
        } else {
            modelLabelEl.textContent = 'Mã Model';
            modelNameEl.placeholder = isLocalOpenAi ? 'PaddleOCR-VL' : 'gemini-3.8-flash';
            endpointEl.placeholder = isLocalOpenAi
                ? 'http://127.0.0.1:8000/v1'
                : 'https://generativelanguage.googleapis.com/v1beta/openai';
            promptLabelEl.textContent = isLocalOpenAi ? 'System Prompt (OpenAI Schema)' : 'System Prompt (VLM)';
            tempColEl.classList.remove('d-none');
            promptColEl.classList.remove('col-12');
            promptColEl.classList.add('col-md-9');
        }
    }
    providerEl.addEventListener('change', syncProviderFields);

    const PRESETS = {
        llamaparse_agentic: {
            name: 'LlamaParse (Online)',
            kind: 'online',
            provider: 'llamaparse',
            endpoint: 'https://api.cloud.llamaindex.ai',
            model_name: 'agentic',
            language: 'vi',
            result_type: 'markdown',
            temperature: 0,
            system_prompt: DEFAULT_PROMPT,
            rate_limit_per_min: 30
        },
        gemini38: {
            name: 'Gemini 3.8 Flash (Online)',
            kind: 'online',
            provider: 'openai_compatible',
            endpoint: 'https://generativelanguage.googleapis.com/v1beta/openai',
            model_name: 'gemini-3.8-flash',
            temperature: 0,
            system_prompt: DEFAULT_PROMPT,
            rate_limit_per_min: 30
        },
        paddleocr_vl: {
            name: 'PaddleOCR-VL (Local OpenAI Schema)',
            kind: 'local',
            provider: 'local_openai',
            endpoint: 'http://127.0.0.1:8000/v1',
            model_name: 'PaddleOCR-VL',
            temperature: 0,
            system_prompt: DEFAULT_PROMPT,
            rate_limit_per_min: ''
        },
        local_vlm: {
            name: 'LLM OCR Local (Ollama / vLLM)',
            kind: 'local',
            provider: 'local_openai',
            endpoint: 'http://127.0.0.1:11434/v1',
            model_name: 'qwen2.5vl:7b',
            temperature: 0,
            system_prompt: DEFAULT_PROMPT,
            rate_limit_per_min: ''
        }
    };

    function applyPreset(key) {
        const p = PRESETS[key];
        if (!p) return;
        nameEl.value = p.name;
        kindEl.value = p.kind;
        providerEl.value = p.provider;
        endpointEl.value = p.endpoint;
        modelNameEl.value = p.model_name;
        languageEl.value = p.language || 'vi';
        resultTypeEl.value = p.result_type || 'markdown';
        tempEl.value = p.temperature;
        promptEl.value = p.system_prompt;
        rateEl.value = p.rate_limit_per_min;
        syncProviderFields();
    }

    document.querySelectorAll('.ocr-preset-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            applyPreset(btn.dataset.preset);
        });
    });

    document.querySelectorAll('.ocr-model-switch').forEach(function (cb) {
        cb.addEventListener('change', function () {
            const labelEl = document.querySelector('[data-status-label="' + cb.dataset.modelId + '"]');
            if (labelEl) {
                labelEl.className = 'form-check-label small fw-semibold text-muted';
                labelEl.textContent = cb.checked ? 'Đang kiểm tra...' : 'Đang tắt...';
            }
            cb.classList.remove('is-error');
            cb.classList.add('is-checking');
            cb.disabled = true;
            cb.form?.submit();
        });
    });

    document.querySelectorAll('.ocr-delete-model-form').forEach(function (form) {
        form.addEventListener('submit', function (ev) {
            if (!window.confirm(form.dataset.confirm || 'Xóa mô hình này?')) {
                ev.preventDefault();
            }
        });
    });

    function syncHealthUi(health, showBanner) {
        const ok = Boolean(health && health.ok);
        if (healthPillBtn && healthPillText) {
            healthPillBtn.classList.toggle('is-online', ok);
            healthPillBtn.classList.toggle('is-offline', !ok);
            healthPillText.textContent = ok ? 'Dịch vụ OCR sẵn sàng' : 'Chưa kết nối dịch vụ OCR';
            healthPillBtn.title = ok
                ? ('Kết nối OK (' + (health.base_url || '') + ') - Bấm để kiểm tra lại')
                : ((health?.error || 'Chưa kết nối dịch vụ OCR') + ' - Bấm để kiểm tra lại');
        }
        if (tmOfflineWarn) {
            tmOfflineWarn.classList.toggle('d-none', ok);
        }
        if (healthBannerEl && showBanner) {
            healthBannerEl.innerHTML = '';
            healthBannerEl.className = 'alert mb-3 d-flex flex-wrap justify-content-between align-items-center gap-2 ' + (ok ? 'alert-success' : 'alert-warning');
            const left = document.createElement('div');
            const title = document.createElement('strong');
            title.textContent = ok
                ? 'Kết nối dịch vụ OCR nội bộ OK: '
                : 'Dịch vụ OCR nội bộ chưa kết nối: ';
            const msg = document.createElement('span');
            msg.className = 'small';
            if (ok) {
                const d = health.detail || {};
                msg.textContent = (health.base_url || '') +
                    (health.latency_ms !== undefined ? (' · ' + health.latency_ms + ' ms') : '') +
                    (d.templates_loaded !== undefined ? (' · ' + d.templates_loaded + ' mẫu') : '') +
                    ' · OpenCV: ' + (d.cv2 ? 'OK' : 'Không') +
                    ' · LlamaParse SDK: ' + (d.llama_sdk ? 'OK' : 'Không');
            } else {
                msg.textContent = (health?.base_url || '') + ' · ' + (health?.error || 'Không thể kết nối');
            }
            left.appendChild(title);
            left.appendChild(msg);
            healthBannerEl.appendChild(left);

            const closeBtn = document.createElement('button');
            closeBtn.type = 'button';
            closeBtn.className = 'btn-close btn-sm';
            closeBtn.addEventListener('click', function () {
                healthBannerEl.classList.add('d-none');
            });
            healthBannerEl.appendChild(closeBtn);
        }
    }

    async function runHealthCheck() {
        if (healthPillBtn) healthPillBtn.disabled = true;
        try {
            const res = await fetch(healthUrl, { headers: { 'Accept': 'application/json' } });
            const data = await res.json();
            syncHealthUi(data, true);
        } catch (err) {
            syncHealthUi({ ok: false, base_url: '', error: err.message || 'Lỗi mạng' }, true);
        } finally {
            if (healthPillBtn) healthPillBtn.disabled = false;
        }
    }

    healthPillBtn?.addEventListener('click', runHealthCheck);
    document.querySelectorAll('.ocr-trigger-health-check').forEach(function (btn) {
        btn.addEventListener('click', runHealthCheck);
    });

    function buildStepLine(label, ok, detailText, skipped) {
        const row = document.createElement('div');
        row.className = 'd-flex align-items-start gap-2 small';
        const icon = document.createElement('i');
        if (skipped) {
            icon.className = 'bi bi-dash-circle text-muted mt-1';
        } else {
            icon.className = ok ? 'bi bi-check-circle-fill text-success mt-1' : 'bi bi-x-circle-fill text-danger mt-1';
        }
        const txtWrap = document.createElement('div');
        const strong = document.createElement('strong');
        strong.textContent = label + ': ';
        const span = document.createElement('span');
        span.textContent = detailText;
        txtWrap.appendChild(strong);
        txtWrap.appendChild(span);
        row.appendChild(icon);
        row.appendChild(txtWrap);
        return row;
    }

    function renderVerifyResult(containerEl, data) {
        if (!containerEl) return;
        containerEl.innerHTML = '';
        const overallOk = Boolean(data && data.success);
        containerEl.className = 'p-3 rounded-3 border d-flex flex-column gap-2 ' + (overallOk ? 'bg-success-subtle border-success-subtle' : 'bg-danger-subtle border-danger-subtle');

        const svc = data?.service || {};
        const svcOk = Boolean(svc.ok);
        const svcDetail = svcOk
            ? ('Kết nối OK tới ' + (svc.base_url || '') + (svc.latency_ms !== undefined ? (' (' + svc.latency_ms + ' ms)') : ''))
            : (svc.error || 'Chưa kết nối được tới dịch vụ OCR nội bộ');
        containerEl.appendChild(buildStepLine('Bước 1 · Dịch vụ OCR nội bộ', svcOk, svcDetail, false));

        const mod = data?.model || {};
        const modOk = Boolean(mod.ok);
        const modLat = mod.latency_ms ? (' (' + mod.latency_ms + ' ms)') : '';
        const modDetail = (mod.message || (modOk ? 'Hợp lệ' : 'Thất bại')) + modLat;
        containerEl.appendChild(buildStepLine('Bước 2 · API Key & Mô hình', modOk, modDetail, Boolean(mod.skipped)));

        if (data?.warning) {
            const warn = document.createElement('div');
            warn.className = 'small text-warning-emphasis fw-semibold mt-1';
            warn.textContent = 'Lưu ý: ' + data.warning;
            containerEl.appendChild(warn);
        }

        syncHealthUi(svc, false);
    }

    async function postVerifyPayload(payload) {
        const res = await fetch(verifyUrl, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken
            },
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (!res.ok) {
            throw new Error(data.message || ('HTTP ' + res.status));
        }
        return data;
    }

    function openCreateModal(presetKey) {
        editingModelId = null;
        formEl.action = storeUrl;
        methodEl.disabled = true;
        titleEl.textContent = 'Thêm Mô Hình OCR';
        formEl.reset();
        secretEl.value = '';
        clearCbEl.checked = false;
        clearWrapEl.classList.add('d-none');
        secretHintEl.textContent = SECRET_CRYPTO_NOTE + ' Để trống nếu là mô hình Local.';
        enabledEl.checked = true;
        if (mfVerifyResult) {
            mfVerifyResult.classList.add('d-none');
            mfVerifyResult.innerHTML = '';
        }
        if (presetKey) applyPreset(presetKey);
        syncProviderFields();
        if (typeof bootstrap !== 'undefined') {
            bootstrap.Modal.getOrCreateInstance(formModalEl).show();
        }
    }

    function openEditModal(data) {
        editingModelId = data.id || null;
        formEl.action = updateTpl.replace('__ID__', String(data.id));
        methodEl.disabled = false;
        methodEl.value = 'PUT';
        titleEl.textContent = 'Chỉnh Sửa Mô Hình OCR';
        if (mfVerifyResult) {
            mfVerifyResult.classList.add('d-none');
            mfVerifyResult.innerHTML = '';
        }
        nameEl.value = data.name || '';
        kindEl.value = data.kind || 'online';
        providerEl.value = data.provider || 'openai_compatible';
        endpointEl.value = data.endpoint || '';
        modelNameEl.value = data.model_name || '';
        languageEl.value = data.language || 'vi';
        resultTypeEl.value = data.result_type || 'markdown';
        tempEl.value = data.temperature ?? 0;
        promptEl.value = data.system_prompt || DEFAULT_PROMPT;
        rateEl.value = data.rate_limit_per_min || '';
        fallbackEl.value = data.fallback_model_id ? String(data.fallback_model_id) : '';
        enabledEl.checked = Boolean(data.enabled);
        secretEl.value = '';
        clearCbEl.checked = false;
        if (data.masked_secret) {
            clearWrapEl.classList.remove('d-none');
            secretHintEl.textContent = 'Đã lưu khóa (' + data.masked_secret + '). ' + SECRET_CRYPTO_NOTE + ' Để trống nếu giữ nguyên.';
        } else {
            clearWrapEl.classList.add('d-none');
            secretHintEl.textContent = (data.provider === 'llamaparse'
                ? 'Dán LlamaCloud API key (llx-...). '
                : 'Dán API key nếu cần. ') + SECRET_CRYPTO_NOTE;
        }
        syncProviderFields();
        if (typeof bootstrap !== 'undefined') {
            bootstrap.Modal.getOrCreateInstance(formModalEl).show();
        }
    }

    document.getElementById('ocr-btn-add-model')?.addEventListener('click', function () {
        openCreateModal('gemini38');
    });

    document.querySelectorAll('.ocr-btn-edit-model').forEach(function (btn) {
        btn.addEventListener('click', function () {
            openEditModal(JSON.parse(btn.dataset.model));
        });
    });

    mfVerifyBtn?.addEventListener('click', async function () {
        if (!mfVerifyResult) return;
        mfVerifyBtn.disabled = true;
        mfVerifyResult.className = 'p-3 rounded-3 border bg-light small text-muted';
        mfVerifyResult.textContent = 'Đang kiểm tra 2 bước (dịch vụ OCR nội bộ + API key)...';
        mfVerifyResult.classList.remove('d-none');

        try {
            const data = await postVerifyPayload({
                model_id: editingModelId,
                kind: kindEl.value,
                provider: providerEl.value,
                endpoint: endpointEl.value,
                model_name: modelNameEl.value,
                language: languageEl.value,
                result_type: resultTypeEl.value,
                secret: secretEl.value,
                clear_secret: clearCbEl.checked ? 1 : 0
            });
            renderVerifyResult(mfVerifyResult, data);
        } catch (err) {
            mfVerifyResult.className = 'alert alert-danger mb-0 small';
            mfVerifyResult.textContent = err.message || 'Không thể kiểm tra cấu hình.';
        } finally {
            mfVerifyBtn.disabled = false;
        }
    });

    async function verifyModelRow(modelId, triggerBtn, isAuto) {
        const badgeEl = document.querySelector('[data-verify-badge="' + modelId + '"]');
        const switchEl = document.querySelector('.ocr-model-switch[data-model-id="' + modelId + '"]');
        const labelEl = document.querySelector('[data-status-label="' + modelId + '"]');
        if (triggerBtn) triggerBtn.disabled = true;
        if (switchEl && switchEl.checked) {
            switchEl.classList.remove('is-error');
            switchEl.classList.add('is-checking');
        }
        if (badgeEl) {
            badgeEl.className = 'small mt-1 text-muted ocr-verify-badge';
            badgeEl.textContent = 'Đang kiểm tra kết nối...';
        }
        try {
            const data = await postVerifyPayload({ model_id: modelId });
            syncHealthUi(data.service || {}, !isAuto && !data.service?.ok);
            const ok = Boolean(data.success);
            const detailMsg = (!data.service?.ok)
                ? 'Dịch vụ OCR nội bộ chưa kết nối'
                : (data.model?.message || (ok ? 'Kết nối OK' : 'Không kết nối được'));
            const latTxt = data.model?.latency_ms ? (' (' + data.model.latency_ms + 'ms)') : '';

            if (switchEl && switchEl.checked) {
                switchEl.classList.remove('is-checking');
                switchEl.classList.toggle('is-error', !ok);
                if (labelEl) {
                    labelEl.className = 'form-check-label small fw-semibold ' + (ok ? 'text-success' : 'text-danger');
                    labelEl.textContent = ok ? 'Đang bật' : 'Lỗi kết nối';
                }
            }

            if (badgeEl) {
                badgeEl.className = 'small mt-1 ocr-verify-badge ' + (ok ? 'text-success' : 'text-danger');
                badgeEl.textContent = (ok ? '✓ ' : '✗ ') + (ok && isAuto ? 'Đã kết nối' : detailMsg) + latTxt;
                badgeEl.title = detailMsg;
            }
        } catch (err) {
            if (switchEl && switchEl.checked) {
                switchEl.classList.remove('is-checking');
                switchEl.classList.add('is-error');
                if (labelEl) {
                    labelEl.className = 'form-check-label small fw-semibold text-danger';
                    labelEl.textContent = 'Lỗi kết nối';
                }
            }
            if (badgeEl) {
                badgeEl.className = 'small mt-1 text-danger ocr-verify-badge';
                badgeEl.textContent = '✗ ' + (err.message || 'Lỗi kiểm tra kết nối');
            }
        } finally {
            if (triggerBtn) triggerBtn.disabled = false;
        }
    }

    document.querySelectorAll('.ocr-btn-verify-row').forEach(function (btn) {
        btn.addEventListener('click', function () {
            verifyModelRow(Number(btn.dataset.modelId), btn, false);
        });
    });

    // Tự động kiểm tra kết nối các mô hình Local đang bật khi mở trang để báo lỗi thật ngay lập tức
    document.querySelectorAll('.ocr-model-switch[data-auto-verify="1"]').forEach(function (sw) {
        const modelId = Number(sw.dataset.modelId);
        if (modelId > 0) {
            verifyModelRow(modelId, null, true);
        }
    });

    // Modal Thử Nghiệm OCR
    let activeTestId = null;
    const tmNameEl = document.getElementById('ocr-tm-name');
    const tmForm = document.getElementById('ocr-test-model-form');
    const tmFile = document.getElementById('ocr-tm-file');
    const tmResult = document.getElementById('ocr-tm-result');
    const tmSubmit = document.getElementById('ocr-tm-submit');

    document.querySelectorAll('.ocr-btn-test-model').forEach(function (btn) {
        btn.addEventListener('click', function () {
            activeTestId = btn.dataset.modelId;
            tmNameEl.textContent = btn.dataset.modelName || '';
            tmResult.classList.add('d-none');
            tmResult.innerHTML = '';
            if (tmVerifyResult) {
                tmVerifyResult.classList.add('d-none');
                tmVerifyResult.innerHTML = '';
            }
            tmFile.value = '';
            if (typeof bootstrap !== 'undefined') {
                bootstrap.Modal.getOrCreateInstance(testModalEl).show();
            }
        });
    });

    tmVerifyBtn?.addEventListener('click', async function () {
        if (!activeTestId || !tmVerifyResult) return;
        tmVerifyBtn.disabled = true;
        tmVerifyResult.className = 'p-3 rounded-3 border bg-light small text-muted';
        tmVerifyResult.textContent = 'Đang kiểm tra 2 bước (dịch vụ OCR nội bộ + API key)...';
        tmVerifyResult.classList.remove('d-none');
        try {
            const data = await postVerifyPayload({ model_id: Number(activeTestId) });
            renderVerifyResult(tmVerifyResult, data);
        } catch (err) {
            tmVerifyResult.className = 'alert alert-danger mb-0 small';
            tmVerifyResult.textContent = err.message || 'Không thể kiểm tra.';
        } finally {
            tmVerifyBtn.disabled = false;
        }
    });

    tmForm?.addEventListener('submit', async function (ev) {
        ev.preventDefault();
        if (!activeTestId || !tmFile.files || !tmFile.files[0]) return;
        tmSubmit.disabled = true;
        tmResult.className = 'p-3 rounded-3 border bg-light small text-muted';
        tmResult.textContent = 'Đang gửi ảnh tới mô hình OCR...';
        tmResult.classList.remove('d-none');

        try {
            const fd = new FormData();
            fd.append('file', tmFile.files[0]);
            const res = await fetch(testTpl.replace('__ID__', String(activeTestId)), {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: fd
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.message || 'Thử nghiệm thất bại (HTTP ' + res.status + ')');
            }
            tmResult.className = 'p-3 rounded-3 border bg-white';
            const pre = document.createElement('div');
            pre.className = 'fw-semibold mb-2';
            pre.textContent = data.text || '(Ô trống / không phát hiện chữ)';
            const meta = document.createElement('div');
            meta.className = 'small text-muted';
            const confTxt = (data.conf !== null && data.conf !== undefined)
                ? Math.round(data.conf * 100) + '%'
                : 'Không trả độ tin cậy';
            meta.textContent = 'Độ tin cậy: ' + confTxt + (data.latency_ms ? ' · ' + data.latency_ms + ' ms' : '');
            tmResult.innerHTML = '';
            tmResult.appendChild(pre);
            tmResult.appendChild(meta);
        } catch (err) {
            tmResult.className = 'alert alert-danger mb-0 small';
            tmResult.textContent = err.message || 'Lỗi kết nối dịch vụ OCR.';
        } finally {
            tmSubmit.disabled = false;
        }
    });
});
