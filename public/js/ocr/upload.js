document.addEventListener('DOMContentLoaded', function () {
    const configEl = document.getElementById('ocr-upload-config');
    if (!configEl) return;

    const uploadUrl = configEl.dataset.uploadUrl;
    const progressUrl = configEl.dataset.progressUrl;
    const defaultsUrl = configEl.dataset.defaultsUrl;
    const csrfToken = configEl.dataset.csrf;

    const dropzone = document.getElementById('ocr-dropzone');
    const fileInput = document.getElementById('ocr-file-input');
    const cameraInput = document.getElementById('ocr-camera-input');
    const browseBtn = document.getElementById('ocr-browse-btn');
    const cameraBtn = document.getElementById('ocr-toggle-camera-btn');
    const cameraBox = document.getElementById('ocr-camera-preview');
    const videoEl = document.getElementById('ocr-camera-video');
    const snapBtn = document.getElementById('ocr-camera-snap-btn');
    const templateSelect = document.getElementById('ocr-upload-template');
    const modelSelect = document.getElementById('ocr-upload-model');
    const saveDefaultsBtn = document.getElementById('ocr-save-defaults-btn');
    const resetDefaultsBtn = document.getElementById('ocr-reset-defaults-btn');
    const defaultsGlobalCb = document.getElementById('ocr-defaults-global');
    const defaultsStatusEl = document.getElementById('ocr-defaults-status');
    const queueList = document.getElementById('ocr-queue-list');
    const uploadFeedback = document.getElementById('ocr-upload-feedback');

    const selectAllCb = document.getElementById('ocr-select-all');
    const bulkBar = document.getElementById('ocr-bulk-bar');
    const bulkCountEl = document.getElementById('ocr-bulk-count');
    const bulkClearBtn = document.getElementById('ocr-bulk-clear-btn');
    const bulkDeleteBtn = document.getElementById('ocr-bulk-delete-btn');
    const bulkDeleteForm = document.getElementById('ocr-bulk-delete-form');
    const bulkDeleteInputs = document.getElementById('ocr-bulk-delete-inputs');

    let mediaStream = null;
    let pollTimer = null;
    let hadActiveJobs = configEl.dataset.hasActive === '1';

    function showFeedback(message, isError) {
        if (!uploadFeedback) return;
        uploadFeedback.className = 'alert ' + (isError ? 'alert-danger' : 'alert-success') + ' py-2 px-3 mb-0 small';
        uploadFeedback.textContent = message;
        uploadFeedback.classList.remove('d-none');
    }

    // Chọn nhiều phiếu để xóa hàng loạt
    function updateBulkBar() {
        const checkboxes = Array.from(document.querySelectorAll('.ocr-form-select-cb'));
        const checked = checkboxes.filter(cb => cb.checked);
        if (bulkCountEl) bulkCountEl.textContent = String(checked.length);
        if (bulkBar) bulkBar.classList.toggle('d-none', checked.length === 0);
        if (selectAllCb) {
            selectAllCb.checked = checkboxes.length > 0 && checked.length === checkboxes.length;
            selectAllCb.indeterminate = checked.length > 0 && checked.length < checkboxes.length;
        }
    }

    selectAllCb?.addEventListener('change', function () {
        document.querySelectorAll('.ocr-form-select-cb').forEach(function (cb) {
            cb.checked = selectAllCb.checked;
        });
        updateBulkBar();
    });

    document.querySelectorAll('.ocr-form-select-cb').forEach(function (cb) {
        cb.addEventListener('change', updateBulkBar);
    });

    bulkClearBtn?.addEventListener('click', function () {
        document.querySelectorAll('.ocr-form-select-cb').forEach(cb => { cb.checked = false; });
        updateBulkBar();
    });

    bulkDeleteBtn?.addEventListener('click', function () {
        const ids = Array.from(document.querySelectorAll('.ocr-form-select-cb:checked')).map(cb => cb.value);
        if (ids.length === 0 || !bulkDeleteForm || !bulkDeleteInputs) return;
        if (!window.confirm('Xóa vĩnh viễn ' + ids.length + ' phiếu đã chọn cùng toàn bộ ảnh và dữ liệu OCR?')) {
            return;
        }
        bulkDeleteInputs.innerHTML = '';
        ids.forEach(function (id) {
            const inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = 'form_ids[]';
            inp.value = id;
            bulkDeleteInputs.appendChild(inp);
        });
        bulkDeleteForm.submit();
    });

    async function sendFiles(fileList) {
        if (!fileList || fileList.length === 0) return;

        const formData = new FormData();
        const names = [];
        Array.from(fileList).forEach(function (file) {
            formData.append('files[]', file);
            names.push(file.name);
        });
        if (templateSelect && templateSelect.value) {
            formData.append('template_hint', templateSelect.value);
        }
        if (modelSelect && modelSelect.value) {
            formData.append('model_id', modelSelect.value);
        }

        const label = names.length === 1 ? names[0] : (names.length + ' tệp');
        showFeedback('Đang tải lên ' + label + '...', false);

        try {
            const response = await fetch(uploadUrl, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: formData
            });

            const data = await response.json();
            if (!response.ok || !data.success) {
                throw new Error(data.message || 'Tải lên thất bại (HTTP ' + response.status + ').');
            }

            hadActiveJobs = true;
            showFeedback(data.message || 'Đã tiếp nhận — đang cập nhật danh sách...', false);
            setTimeout(function () {
                window.location.reload();
            }, 900);
        } catch (err) {
            showFeedback(err.message || 'Không thể tải tệp lên máy chủ.', true);
        }
    }

    if (browseBtn && fileInput) {
        browseBtn.addEventListener('click', function (ev) {
            ev.stopPropagation();
            fileInput.click();
        });
        fileInput.addEventListener('change', function () {
            sendFiles(fileInput.files);
            fileInput.value = '';
        });
    }

    if (dropzone && fileInput) {
        dropzone.addEventListener('click', function (ev) {
            if (ev.target.closest('button')) return;
            fileInput.click();
        });
        dropzone.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' || ev.key === ' ') {
                ev.preventDefault();
                fileInput.click();
            }
        });
        ['dragenter', 'dragover'].forEach(function (evt) {
            dropzone.addEventListener(evt, function (e) {
                e.preventDefault();
                dropzone.classList.add('is-dragover');
            });
        });
        ['dragleave', 'drop'].forEach(function (evt) {
            dropzone.addEventListener(evt, function (e) {
                e.preventDefault();
                dropzone.classList.remove('is-dragover');
            });
        });
        dropzone.addEventListener('drop', function (e) {
            if (e.dataTransfer && e.dataTransfer.files) {
                sendFiles(e.dataTransfer.files);
            }
        });
    }

    if (cameraInput) {
        cameraInput.addEventListener('change', function () {
            sendFiles(cameraInput.files);
            cameraInput.value = '';
        });
    }

    if (cameraBtn && cameraBox) {
        cameraBtn.addEventListener('click', async function (ev) {
            ev.stopPropagation();
            const isMobile = /Android|iPhone|iPad/i.test(navigator.userAgent || '');
            if (isMobile && cameraInput) {
                cameraInput.click();
                return;
            }

            const willShow = cameraBox.classList.contains('d-none');
            cameraBox.classList.toggle('d-none');

            if (!willShow) {
                if (mediaStream) {
                    mediaStream.getTracks().forEach(t => t.stop());
                    mediaStream = null;
                }
                return;
            }

            if (navigator.mediaDevices && navigator.mediaDevices.getUserMedia && videoEl) {
                try {
                    mediaStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
                    videoEl.srcObject = mediaStream;
                    videoEl.classList.remove('d-none');
                } catch (_) {
                    // Trình duyệt không có camera: giữ khung minh họa và cho chọn tệp chụp
                }
            }
        });
    }

    if (snapBtn) {
        snapBtn.addEventListener('click', function () {
            if (videoEl && !videoEl.classList.contains('d-none') && videoEl.videoWidth > 0) {
                const canvas = document.createElement('canvas');
                canvas.width = videoEl.videoWidth;
                canvas.height = videoEl.videoHeight;
                canvas.getContext('2d').drawImage(videoEl, 0, 0);
                canvas.toBlob(function (blob) {
                    if (blob) {
                        const file = new File([blob], 'camera_' + Date.now() + '.png', { type: 'image/png' });
                        sendFiles([file]);
                    }
                }, 'image/png');
            } else if (cameraInput) {
                cameraInput.click();
            }
        });
    }

    function updateDefaultsUi(isCustom, statusText) {
        if (resetDefaultsBtn) {
            resetDefaultsBtn.classList.toggle('d-none', !isCustom);
        }
        if (defaultsStatusEl) {
            if (isCustom || statusText) {
                defaultsStatusEl.className = 'small ' + (isCustom ? 'text-primary' : 'text-muted');
                defaultsStatusEl.textContent = '';
                const icon = document.createElement('i');
                icon.className = 'bi bi-check2-circle';
                defaultsStatusEl.appendChild(icon);
                defaultsStatusEl.appendChild(document.createTextNode(' ' + (statusText || 'Đã áp dụng mặc định đã lưu')));
            } else {
                defaultsStatusEl.className = 'small text-muted d-none';
                defaultsStatusEl.textContent = '';
            }
        }
    }

    async function persistUploadDefaults(templateId, modelId) {
        if (!defaultsUrl) return;
        const applyGlobal = defaultsGlobalCb ? Boolean(defaultsGlobalCb.checked) : false;
        if (saveDefaultsBtn) saveDefaultsBtn.disabled = true;
        if (resetDefaultsBtn) resetDefaultsBtn.disabled = true;
        try {
            const response = await fetch(defaultsUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({
                    template_id: templateId || 'auto',
                    model_id: modelId ? Number(modelId) : null,
                    apply_global: applyGlobal
                })
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                throw new Error(data.message || 'Không lưu được cấu hình mặc định.');
            }
            const defs = data.defaults || {};
            if (templateSelect && defs.template_id) templateSelect.value = defs.template_id;
            if (modelSelect) modelSelect.value = defs.model_id ? String(defs.model_id) : '';
            updateDefaultsUi(Boolean(defs.is_custom), defs.is_custom ? 'Đã lưu mặc định' : 'Đã đặt về tự nhận diện');
            showFeedback(data.message || 'Đã cập nhật cấu hình mặc định.', false);
        } catch (err) {
            showFeedback(err.message || 'Không lưu được cấu hình mặc định.', true);
        } finally {
            if (saveDefaultsBtn) saveDefaultsBtn.disabled = false;
            if (resetDefaultsBtn) resetDefaultsBtn.disabled = false;
        }
    }

    saveDefaultsBtn?.addEventListener('click', function () {
        persistUploadDefaults(templateSelect ? templateSelect.value : 'auto', modelSelect ? modelSelect.value : null);
    });

    resetDefaultsBtn?.addEventListener('click', function () {
        if (templateSelect) templateSelect.value = 'auto';
        if (modelSelect) modelSelect.value = '';
        persistUploadDefaults('auto', null);
    });

    [templateSelect, modelSelect].forEach(function (sel) {
        sel?.addEventListener('change', function () {
            const hasSelection = (templateSelect && templateSelect.value !== 'auto') || (modelSelect && modelSelect.value !== '');
            if (resetDefaultsBtn && hasSelection) {
                resetDefaultsBtn.classList.remove('d-none');
            }
        });
    });

    function renderJobList(jobs) {
        if (!queueList || !Array.isArray(jobs)) return;
        queueList.innerHTML = '';

        if (jobs.length === 0) {
            queueList.innerHTML = '<div class="ocr-file-item"><span class="text-muted small">Hàng đợi đang trống</span><span class="small text-success">Sẵn sàng</span></div>';
            return;
        }

        jobs.slice(0, 6).forEach(function (job) {
            const row = document.createElement('div');
            row.className = 'ocr-file-item' + (job.status === 'failed' ? ' is-warn' : '');

            const info = document.createElement('div');
            info.className = 'min-w-0 flex-grow-1';

            const top = document.createElement('div');
            top.className = 'd-flex align-items-center justify-content-between gap-2';

            if (job.form && job.form.url) {
                const a = document.createElement('a');
                a.href = job.form.url;
                a.className = 'fw-semibold text-primary text-decoration-none text-truncate';
                a.style.maxWidth = '170px';
                a.textContent = job.form.label || ('Tác vụ #' + job.id);
                top.appendChild(a);
            } else {
                const sp = document.createElement('span');
                sp.className = 'mono fw-semibold';
                sp.textContent = 'Tác vụ #' + job.id;
                top.appendChild(sp);
            }

            const isActive = job.status === 'queued' || job.status === 'processing';
            const pct = isActive ? Math.max(5, Number(job.progress || 0)) : Number(job.progress || 0);

            const st = document.createElement('span');
            st.className = 'small text-nowrap';
            if (job.status === 'failed') {
                st.classList.add('text-danger', 'fw-semibold');
                st.textContent = 'Lỗi';
            } else if (job.status === 'completed') {
                st.classList.add('text-success');
                st.textContent = 'Xong';
            } else {
                st.classList.add('text-muted');
                st.textContent = pct + '%';
            }
            top.appendChild(st);
            info.appendChild(top);

            if (isActive) {
                const track = document.createElement('div');
                track.className = 'ocr-queue-progress';
                if (job.stage) track.title = job.stage;
                const fill = document.createElement('div');
                fill.style.width = pct + '%';
                track.appendChild(fill);
                info.appendChild(track);

                if (job.stage) {
                    const stageEl = document.createElement('div');
                    stageEl.className = 'small text-muted text-truncate mt-1';
                    stageEl.style.fontSize = '11px';
                    stageEl.textContent = job.stage;
                    info.appendChild(stageEl);
                }
            }

            if (job.status === 'failed' && job.error) {
                const errEl = document.createElement('div');
                errEl.className = 'small text-danger text-truncate';
                errEl.title = job.error;
                errEl.textContent = job.error;
                info.appendChild(errEl);
            }

            row.appendChild(info);

            if (job.delete_url) {
                const delBtn = document.createElement('button');
                delBtn.type = 'button';
                delBtn.className = 'btn btn-link btn-sm text-muted p-1';
                delBtn.style.minHeight = '28px';
                delBtn.title = 'Xóa khỏi hàng đợi';
                delBtn.innerHTML = '<i class="bi bi-x-lg"></i>';
                delBtn.addEventListener('click', async function () {
                    const r = await fetch(job.delete_url, {
                        method: 'DELETE',
                        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken }
                    });
                    if (r.ok) {
                        pollProgress();
                    }
                });
                row.appendChild(delBtn);
            }

            queueList.appendChild(row);
        });
    }

    async function pollProgress() {
        if (!progressUrl) return;
        try {
            const res = await fetch(progressUrl, { headers: { 'Accept': 'application/json' } });
            if (!res.ok) return;
            const data = await res.json();
            if (data.success) {
                renderJobList(data.jobs);
                // Cập nhật trực tiếp thanh tiến độ trên từng dòng phiếu đang OCR
                (data.jobs || []).forEach(function (job) {
                    if (!job.form || !job.form.id) return;
                    const bar = document.querySelector('[data-form-progress-bar="' + job.form.id + '"]');
                    const txt = document.querySelector('[data-form-progress-text="' + job.form.id + '"]');
                    const wrap = bar ? bar.closest('.ocr-progress-wrap') : null;
                    if (bar && (job.status === 'queued' || job.status === 'processing')) {
                        const pct = Math.max(10, Number(job.progress || 15));
                        bar.style.width = pct + '%';
                        bar.classList.add('is-running');
                        if (txt) {
                            const pageInfo = (Number(job.total_pages || 0) > 1 && Number(job.pages_done || 0) > 0)
                                ? ' (' + job.pages_done + '/' + job.total_pages + ')'
                                : '';
                            txt.textContent = 'OCR ' + pct + '%' + pageInfo;
                        }
                        if (wrap && job.stage) {
                            wrap.title = job.stage;
                        }
                    } else if (bar && job.status === 'completed') {
                        bar.style.width = '100%';
                        bar.classList.remove('is-running');
                        bar.classList.add('is-done');
                    }
                });
                if (data.active_count > 0) {
                    hadActiveJobs = true;
                } else if (hadActiveJobs) {
                    hadActiveJobs = false;
                    if (pollTimer) {
                        clearInterval(pollTimer);
                        pollTimer = null;
                    }
                    showFeedback('OCR đã xử lý xong — đang làm mới danh sách phiếu...', false);
                    setTimeout(function () {
                        window.location.reload();
                    }, 600);
                }
            }
        } catch (_) {
            // Bỏ qua lỗi mạng tạm thời khi polling
        }
    }

    function startPolling() {
        if (pollTimer) return;
        pollProgress();
        pollTimer = setInterval(pollProgress, 1500);
    }

    if (hadActiveJobs) {
        startPolling();
    }
});
