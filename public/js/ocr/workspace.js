document.addEventListener('DOMContentLoaded', function () {
    const root = document.getElementById('ocr-workspace-root');
    if (!root) return;

    const csrfToken = root.dataset.csrf;
    const dataUrl = root.dataset.dataUrl;
    const saveFieldTemplate = root.dataset.saveFieldTemplate;
    const approvePageTemplate = root.dataset.approvePageTemplate;
    const assignPageTemplate = root.dataset.assignPageTemplate;
    const marksUrl = root.dataset.marksUrl;
    const markCommentTemplate = root.dataset.markCommentTemplate;
    const markResolveTemplate = root.dataset.markResolveTemplate;
    const markDeleteTemplate = root.dataset.markDeleteTemplate;
    const reocrUrl = root.dataset.reocrUrl;
    const extractFieldsUrl = root.dataset.extractFieldsUrl || '';
    const saveTemplateUrl = root.dataset.saveTemplateUrl || '';
    const applyResultTemplate = root.dataset.applyResultTemplate;
    const lowConfThreshold = parseFloat(root.dataset.lowConfThreshold || '0.8');
    let canApprove = root.dataset.canApprove === '1';
    const canSync = root.dataset.canSync === '1';

    const titleEl = document.getElementById('ocr-ws-form-title');
    const metaEl = document.getElementById('ocr-ws-form-meta');
    const statusBadgeEl = document.getElementById('ocr-ws-form-status-badge');
    const saveIndicatorEl = document.getElementById('ocr-ws-save-indicator');
    const savePageBtn = document.getElementById('ocr-btn-save-page');
    const reocrModelSelect = document.getElementById('ocr-reocr-model');
    const reocrPageBtn = document.getElementById('ocr-btn-reocr-page');
    const assignBannerEl = document.getElementById('ocr-assign-banner');
    const freeformExtractBannerEl = document.getElementById('ocr-freeform-extract-banner');
    const extractFieldsBtn = document.getElementById('ocr-btn-extract-fields');
    const saveTemplateBtn = document.getElementById('ocr-btn-save-template');
    const saveTemplateConfirmBtn = document.getElementById('ocr-save-tpl-confirm-btn');
    const saveTemplateErrorEl = document.getElementById('ocr-save-tpl-error');
    const saveTplIdInput = document.getElementById('ocr-save-tpl-id');
    const saveTplTitleInput = document.getElementById('ocr-save-tpl-title');
    const saveTplAudienceInput = document.getElementById('ocr-save-tpl-audience');
    const fieldsContainer = document.getElementById('ocr-fields-container');
    const pageIndicatorEl = document.getElementById('ocr-page-indicator');
    const pageSelectEl = document.getElementById('ocr-page-select');
    const scopePageBtn = document.getElementById('ocr-scope-page-btn');
    const scopeAllBtn = document.getElementById('ocr-scope-all-btn');
    const zoomPctEl = document.getElementById('ocr-zoom-pct');
    const konvaWrap = document.getElementById('ocr-konva-wrap');
    const konvaEmpty = document.getElementById('ocr-konva-empty');
    const markMapTrack = document.getElementById('ocr-mark-map-track');
    const markMapTitle = document.getElementById('ocr-mark-map-title');
    const markToolbar = document.getElementById('ocr-mark-toolbar');
    const markNoteInput = document.getElementById('ocr-mark-note-input');
    const regionOcrRow = document.getElementById('ocr-region-ocr-row');
    const regionFieldSelect = document.getElementById('ocr-region-field-select');
    const regionOcrBtn = document.getElementById('ocr-btn-reocr-region');
    const marqueeBtn = document.getElementById('ocr-marquee-btn');
    const toggleBoxesEl = document.getElementById('ocr-toggle-boxes');
    const variantSelect = document.getElementById('ocr-variant-select');

    const STATUS_LABELS = {
        pending: 'Chờ OCR',
        processing: 'Đang OCR',
        ready: 'Đang đối soát',
        needs_review: 'Cần hỏi lại',
        approved: 'Đã duyệt',
        error: 'Lỗi xử lý',
        edited: 'Đã sửa'
    };

    const DEMO_SUGGESTIONS = {
        'thăm': ['thâm', 'thắm'],
        'trăng': ['trắng'],
        'bui': ['bụi'],
        'gội': ['giội']
    };

    let state = {
        form: null,
        template: null,
        pages: [],
        fields: [],
        marks: [],
        linkedForms: {},
        currentPageNo: 1,
        pageScope: 'page',
        filter: 'all',
        activeFieldId: null,
        activeWordIndices: new Set(),
        textSelection: false,
        variant: 'aligned',
        showBoxes: true,
        marqueeMode: false,
        rotation: 0,
        scale: 1,
        imgW: 1241,
        imgH: 1754,
        pendingMarkTarget: null,
        pendingRegionTarget: null
    };

    const quillInstances = new Map();
    const rosterInputs = new Map();
    // Roster rows the reviewer opened by hand ("Thêm dòng"), and whether empty rows are all shown.
    const rosterRevealedRows = new Set();
    const rosterDeletedRows = new Set();
    let rosterShowEmptyRows = false;
    const checkboxSelections = new Map();
    const saveTimers = new Map();
    const dirtyFields = new Set();
    const failedSaveFields = new Set();
    let hasSavedOnce = false;
    let lastSaveWasError = false;
    let peers = [];
    const peerColor = id => ['#9d174d','#075985','#7c3aed','#047857'][id % 4];
    const collab = root.dataset.collabUrl ? window.OcrCollaboration(root, setSaveStatus, () => loadWorkspaceData(), users => {
        peers = users.filter(u => String(u.id) !== root.dataset.userId);
        document.getElementById('ocr-presence').textContent = peers.map(u => u.name).join(', ');
        document.querySelectorAll('.ocr-peer-cursor').forEach(el => el.remove());
        peers.forEach(u => {
            const q = quillInstances.get(u.field);
            const bounds = q?.getBounds(Math.min(u.cursor || 0, Math.max(0,q.getLength()-1)));
            if (!bounds) return;
            const cursor = document.createElement('span');
            cursor.className = 'ocr-peer-cursor';
            cursor.style.cssText = 'position:absolute;pointer-events:none;font-size:10px;border-left:2px solid;padding-left:2px';
            cursor.style.left = bounds.left+'px';
            cursor.style.top = bounds.top+'px';
            cursor.style.color = peerColor(u.id);
            cursor.textContent = u.name;
            q.container.appendChild(cursor);
        });
        renderKonvaOverlays();
    }, (id,value,value_delta) => {
        const field = state.fields.find(f => f.id === id);
        if (field) Object.assign(field, {value,value_delta,status:'edited'});
        updateFilterCounts();
    }) : null;

    // Đăng ký Quill 2 Blots dùng tag tách biệt để không đè thuộc tính nhau
    if (typeof Quill !== 'undefined') {
        const Inline = Quill.import('blots/inline');

        class OcrWordBlot extends Inline {
            static create(value) {
                const node = super.create();
                node.setAttribute('data-w', String(value));
                return node;
            }
            static formats(node) {
                return node.getAttribute('data-w');
            }
        }
        OcrWordBlot.blotName = 'ocrword';
        OcrWordBlot.tagName = 'SPAN';
        OcrWordBlot.className = 'ocr-w-token';

        class OcrLowConfBlot extends Inline {
            static create(value) {
                const node = super.create();
                if (value) node.classList.add('ocr-lowconf');
                return node;
            }
            static formats(node) {
                return node.classList.contains('ocr-lowconf') ? true : undefined;
            }
        }
        OcrLowConfBlot.blotName = 'lowconf';
        OcrLowConfBlot.tagName = 'MARK';
        OcrLowConfBlot.className = 'ocr-lowconf';

        Quill.register(OcrWordBlot, true);
        Quill.register(OcrLowConfBlot, true);
    }

    // Split.js nhớ độ rộng theo người dùng
    if (typeof Split !== 'undefined') {
        let initialSizes = [48, 52];
        try {
            const saved = localStorage.getItem('ocr_ws_split_sizes');
            if (saved) {
                const parsed = JSON.parse(saved);
                if (Array.isArray(parsed) && parsed.length === 2) {
                    initialSizes = parsed;
                }
            }
        } catch (_) {}

        Split(['#ocr-ws-left', '#ocr-ws-right'], {
            sizes: initialSizes,
            minSize: [320, 360],
            gutterSize: 16,
            onDragEnd: function (sizes) {
                try {
                    localStorage.setItem('ocr_ws_split_sizes', JSON.stringify(sizes));
                } catch (_) {}
                resizeKonvaStage();
            }
        });
    }

    // Khởi tạo Konva Stage
    let stage = null;
    let layer = null;
    let contentGroup = null;
    let imageNode = null;
    let dimGroup = null;
    let overlayGroup = null;
    let marqueeRectNode = null;
    let isDrawingMarquee = false;
    let marqueeStart = null;
    let isPanning = false;
    let panLastPos = null;
    let pressStart = null;
    // Clickable overlay boxes in template pixels, in drawing order (last drawn is on top).
    // Hits are found geometrically instead of through Konva's hit canvas: browsers that
    // randomise canvas pixel reads against fingerprinting (Brave Shields) break that lookup.
    let hitTargets = [];

    if (typeof Konva !== 'undefined') {
        const rect = konvaWrap.getBoundingClientRect();
        stage = new Konva.Stage({
            container: 'ocr-konva-container',
            width: Math.max(300, Math.floor(rect.width || 620)),
            height: Math.max(400, Math.floor(rect.height || 540))
        });
        layer = new Konva.Layer();
        contentGroup = new Konva.Group();
        imageNode = new Konva.Image({ x: 0, y: 0 });
        dimGroup = new Konva.Group({ listening: false });
        overlayGroup = new Konva.Group();
        marqueeRectNode = new Konva.Rect({
            visible: false,
            stroke: '#4f46e5',
            strokeWidth: 2,
            dash: [6, 4],
            fill: 'rgba(79, 70, 229, 0.12)',
            listening: false
        });

        contentGroup.add(imageNode);
        contentGroup.add(dimGroup);
        contentGroup.add(overlayGroup);
        contentGroup.add(marqueeRectNode);
        layer.add(contentGroup);
        stage.add(layer);

        setupKonvaInteractions();
    }

    function resizeKonvaStage() {
        if (!stage || !konvaWrap) return;
        const r = konvaWrap.getBoundingClientRect();
        if (r.width > 50 && r.height > 50) {
            stage.width(Math.floor(r.width));
            stage.height(Math.floor(r.height));
            layer.batchDraw();
        }
    }

    window.addEventListener('resize', resizeKonvaStage);

    function screenToTemplate(stagePt) {
        if (!contentGroup) return { x: 0, y: 0 };
        const inv = contentGroup.getAbsoluteTransform().copy().invert();
        return inv.point(stagePt);
    }

    // Zooming out stops at 25%, or lower when a large page would not fit whole at 25%
    // (phone-scanned PDFs can declare pages several times the size of A4).
    function minZoom() {
        if (!stage) return 0.25;
        const isRotated = state.rotation % 180 !== 0;
        const effW = isRotated ? state.imgH : state.imgW;
        const effH = isRotated ? state.imgW : state.imgH;
        const fit = Math.min((stage.width() - 32) / effW, (stage.height() - 32) / effH);
        return Math.max(0.02, Math.min(0.25, fit));
    }

    function applyZoomAndCenterOn(tplX, tplY, targetScale) {
        if (!stage || !contentGroup) return;
        const clamped = Math.max(minZoom(), Math.min(3.0, targetScale));
        state.scale = clamped;
        const theta = (state.rotation * Math.PI) / 180;
        const dx = tplX - state.imgW / 2;
        const dy = tplY - state.imgH / 2;
        const rx = dx * Math.cos(theta) - dy * Math.sin(theta);
        const ry = dx * Math.sin(theta) + dy * Math.cos(theta);

        contentGroup.offset({ x: state.imgW / 2, y: state.imgH / 2 });
        contentGroup.rotation(state.rotation);
        contentGroup.scale({ x: clamped, y: clamped });
        contentGroup.position({
            x: stage.width() / 2 - rx * clamped,
            y: stage.height() / 2 - ry * clamped
        });
        zoomPctEl.textContent = Math.round(clamped * 100) + '%';
        layer.batchDraw();
    }

    function fitToWidthTop() {
        if (!stage) return;
        const isRotated = state.rotation % 180 !== 0;
        const effW = isRotated ? state.imgH : state.imgW;
        const effH = isRotated ? state.imgW : state.imgH;
        const scaleW = (stage.width() - 28) / effW;
        const targetScale = Math.max(Math.min(0.35, scaleW), Math.min(1.2, scaleW));
        state.scale = targetScale;
        contentGroup.offset({ x: state.imgW / 2, y: state.imgH / 2 });
        contentGroup.rotation(state.rotation);
        contentGroup.scale({ x: targetScale, y: targetScale });
        contentGroup.position({
            x: stage.width() / 2,
            y: (effH * targetScale) / 2 + 12
        });
        zoomPctEl.textContent = Math.round(targetScale * 100) + '%';
        layer.batchDraw();
    }

    function fitToContainer() {
        if (!stage) return;
        const isRotated = state.rotation % 180 !== 0;
        const effW = isRotated ? state.imgH : state.imgW;
        const effH = isRotated ? state.imgW : state.imgH;
        const scaleX = (stage.width() - 32) / effW;
        const scaleY = (stage.height() - 32) / effH;
        const fitScale = Math.max(minZoom(), Math.min(1.5, Math.min(scaleX, scaleY)));
        applyZoomAndCenterOn(state.imgW / 2, state.imgH / 2, fitScale);
    }

    function setupKonvaInteractions() {
        stage.on('wheel', function (e) {
            e.evt.preventDefault();
            const pointer = stage.getPointerPosition();
            if (!pointer) return;
            const tplPt = screenToTemplate(pointer);
            const factor = e.evt.deltaY > 0 ? 0.9 : 1.1;
            const nextScale = Math.max(minZoom(), Math.min(3.0, state.scale * factor));
            const theta = (state.rotation * Math.PI) / 180;
            const dx = tplPt.x - state.imgW / 2;
            const dy = tplPt.y - state.imgH / 2;
            const rx = dx * Math.cos(theta) - dy * Math.sin(theta);
            const ry = dx * Math.sin(theta) + dy * Math.cos(theta);

            state.scale = nextScale;
            contentGroup.scale({ x: nextScale, y: nextScale });
            contentGroup.position({
                x: pointer.x - rx * nextScale,
                y: pointer.y - ry * nextScale
            });
            zoomPctEl.textContent = Math.round(nextScale * 100) + '%';
            layer.batchDraw();
        });

        stage.on('mousedown touchstart', function (e) {
            const pointer = stage.getPointerPosition();
            if (!pointer) return;
            const wantsMarquee = state.marqueeMode || e.evt.shiftKey;

            if (wantsMarquee) {
                isDrawingMarquee = true;
                marqueeStart = screenToTemplate(pointer);
                marqueeRectNode.setAttrs({
                    x: marqueeStart.x,
                    y: marqueeStart.y,
                    width: 0,
                    height: 0,
                    visible: true
                });
                layer.batchDraw();
            } else {
                isPanning = true;
                panLastPos = pointer;
                pressStart = { x: pointer.x, y: pointer.y };
            }
        });

        stage.on('mousemove touchmove', function () {
            const pointer = stage.getPointerPosition();
            if (!pointer) return;

            if (isDrawingMarquee && marqueeStart) {
                const cur = screenToTemplate(pointer);
                marqueeRectNode.setAttrs({
                    x: Math.min(marqueeStart.x, cur.x),
                    y: Math.min(marqueeStart.y, cur.y),
                    width: Math.abs(cur.x - marqueeStart.x),
                    height: Math.abs(cur.y - marqueeStart.y)
                });
                layer.batchDraw();
            } else if (isPanning && panLastPos) {
                const dx = pointer.x - panLastPos.x;
                const dy = pointer.y - panLastPos.y;
                contentGroup.position({
                    x: contentGroup.x() + dx,
                    y: contentGroup.y() + dy
                });
                panLastPos = pointer;
                layer.batchDraw();
            }
        });

        stage.on('mouseup touchend', function (e) {
            if (isDrawingMarquee) {
                isDrawingMarquee = false;
                const box = {
                    x: marqueeRectNode.x(),
                    y: marqueeRectNode.y(),
                    w: marqueeRectNode.width(),
                    h: marqueeRectNode.height()
                };

                if (box.w >= 6 && box.h >= 6) {
                    handleLeftMarqueeSelection(box, e.evt);
                } else {
                    marqueeRectNode.visible(false);
                    layer.batchDraw();
                }
            }
            const pointer = stage.getPointerPosition();
            const start = pressStart;
            isPanning = false;
            panLastPos = null;
            pressStart = null;
            // A press that barely moved is a click; anything longer was a pan of the image.
            if (start && pointer && Math.hypot(pointer.x - start.x, pointer.y - start.y) < 5) {
                handleOverlayClick(screenToTemplate(pointer));
            }
        });
    }

    function handleOverlayClick(pt) {
        // The smallest box under the pointer is the most specific: a word inside its field,
        // a short answer inside a larger neighbouring box.
        let best = null;
        for (const t of hitTargets) {
            const [x, y, w, h] = t.box;
            if (pt.x < x || pt.x > x + w || pt.y < y || pt.y > y + h) continue;
            if (!best || w * h <= best.box[2] * best.box[3]) best = t;
        }
        if (!best) return;
        focusFieldCard(best.fieldId, true);
        if (best.wordIdx !== undefined) {
            // A doubtful (orange) word is picked alone, to correct it.
            selectWordsInQuill(best.fieldId, [best.wordIdx]);
            return;
        }
        // Elsewhere on an answer, or on the current highlight, the line of text under the pointer is selected.
        const field = state.fields.find(f => f.id === best.fieldId);
        const onLine = (field?.words || []).map(function (w, i) {
            const wb = resolveWordBoxPx(w, field);
            return wb && pt.y >= wb[1] && pt.y <= wb[1] + wb[3] ? i : null;
        }).filter(i => i !== null);
        if (onLine.length) selectWordsInQuill(best.fieldId, onLine);
    }

    function boxesIntersect(a, b) {
        if (!a || !b) return false;
        const ax2 = a[0] + a[2], ay2 = a[1] + a[3];
        const bx2 = b[0] + b[2], by2 = b[1] + b[3];
        return a[0] < bx2 && ax2 > b[0] && a[1] < by2 && ay2 > b[1];
    }

    function questionNumber(field) {
        const m = /^Câu\s+(\d+)/i.exec(field.question || '');
        return m ? Number(m[1]) : 0;
    }

    // Fields a drawn region can be read into: this page's, then those of the neighbouring pages, since a table
    // that breaks across pages can have rows filed under the wrong one. The server moves the field to this page.
    // `continued` is the previous page's last question: the one that runs on to the top of this page.
    function getRegionFieldGroups() {
        const editable = state.fields.filter(f => f.type !== 'signature');
        const here = editable.filter(f => f.page_no === state.currentPageNo);
        const elsewhere = editable.filter(f => f.page_no !== state.currentPageNo && (
            here.length === 0 || f.id === state.activeFieldId || Math.abs(f.page_no - state.currentPageNo) === 1
        ));
        const previous = elsewhere.filter(f => f.page_no === state.currentPageNo - 1);
        const lastQuestion = Math.max(0, ...previous.map(questionNumber));
        const continued = lastQuestion > 0 ? previous.filter(f => questionNumber(f) === lastQuestion) : [];
        return { here, continued, elsewhere: elsewhere.filter(f => !continued.includes(f)) };
    }

    function formatRegionFieldLabel(field) {
        let label = field.label || field.field_key;
        if (field.table_id || Array.isArray(field.rows)) {
            // A table cell's label opens with the whole question; only its row and column tell cells apart.
            label = label.split(' — ').pop();
        }
        const raw = (field.page_no !== state.currentPageNo ? 'Tr.' + field.page_no + ' · ' : '')
            + (field.question ? field.question + ' · ' : '') + label;
        return raw.length > 42 ? raw.slice(0, 41) + '…' : raw;
    }

    function resolveFieldBoxPx(field) {
        if (!field) return null;
        if (field.ocr_model?.provider === 'llamaparse' && !['signature', 'checkbox_group', 'checkbox_other'].includes(field.type)) {
            const grounded = unionBoxes((field.words || []).map(w => resolveWordBoxPx(w, field)).filter(Boolean));
            // Old LlamaParse results have no grounding: fall back to the template region.
            if (grounded) return grounded;
        }
        if (Array.isArray(field.bbox_norm) && field.bbox_norm.length === 4) {
            return [
                field.bbox_norm[0] * state.imgW,
                field.bbox_norm[1] * state.imgH,
                field.bbox_norm[2] * state.imgW,
                field.bbox_norm[3] * state.imgH
            ];
        }
        if (field.bbox_source === 'none') {
            return null;
        }
        if (state.variant !== 'original' && Array.isArray(field.bbox) && field.bbox.length === 4) {
            return field.bbox;
        }
        return null;
    }

    function resolveWordBoxPx(word, field) {
        if (!word) return null;
        if (word.grounding && word.variant !== state.variant) return null;
        if (field?.ocr_model?.provider === 'llamaparse' && !word.grounding) return null;
        if (Array.isArray(word.bbox_norm) && word.bbox_norm.length === 4) {
            return [
                word.bbox_norm[0] * state.imgW,
                word.bbox_norm[1] * state.imgH,
                word.bbox_norm[2] * state.imgW,
                word.bbox_norm[3] * state.imgH
            ];
        }
        if (field && field.bbox_source === 'none') {
            return null;
        }
        if (state.variant !== 'original' && Array.isArray(word.bbox) && word.bbox.length === 4) {
            return word.bbox;
        }
        return null;
    }

    function handleLeftMarqueeSelection(rectObj, nativeEvent) {
        const rx = Math.max(0, Math.min(state.imgW - 1, rectObj.x));
        const ry = Math.max(0, Math.min(state.imgH - 1, rectObj.y));
        const rw = Math.max(0, Math.min(state.imgW - rx, rectObj.x + rectObj.w - rx));
        const rh = Math.max(0, Math.min(state.imgH - ry, rectObj.y + rectObj.h - ry));
        if (rw < 6 || rh < 6) {
            if (marqueeRectNode) {
                marqueeRectNode.visible(false);
                layer?.batchDraw();
            }
            return;
        }

        const selBox = [rx, ry, rw, rh];
        const pageFields = state.fields.filter(f => f.page_no === state.currentPageNo);

        let matchedField = null;
        let matchedWords = [];

        if (state.variant !== 'original') {
            for (const f of pageFields) {
                const words = Array.isArray(f.words) ? f.words : [];
                const hits = [];
                words.forEach(function (w, idx) {
                    const wb = resolveWordBoxPx(w, f);
                    if (wb && boxesIntersect(selBox, wb)) {
                        hits.push({ idx: idx, word: w });
                    }
                });
                if (hits.length > 0) {
                    matchedField = f;
                    matchedWords = hits;
                    break;
                }
            }

            if (!matchedField) {
                matchedField = pageFields.find(f => {
                    const fb = resolveFieldBoxPx(f);
                    return fb && boxesIntersect(selBox, fb);
                }) || null;
            }

            if (matchedField) {
                focusFieldCard(matchedField.id, true);
                if (matchedWords.length > 0) {
                    selectWordsInQuill(matchedField.id, matchedWords.map(m => m.idx));
                }
            }
        }

        const regionFields = getRegionFieldGroups();
        const editableOptions = [...regionFields.here, ...regionFields.continued, ...regionFields.elsewhere];
        const activeEditable = editableOptions.find(f => f.id === state.activeFieldId) || null;
        const targetField = (matchedField && matchedField.type !== 'signature')
            ? matchedField
            : (activeEditable || editableOptions[0] || null);

        if (regionFieldSelect) {
            regionFieldSelect.innerHTML = '';
            const addFieldOptions = function (parent, fields) {
                fields.forEach(function (f) {
                    const opt = document.createElement('option');
                    opt.value = String(f.id);
                    opt.textContent = formatRegionFieldLabel(f);
                    parent.appendChild(opt);
                });
            };
            const addFieldGroup = function (label, fields) {
                if (fields.length === 0) return;
                const group = document.createElement('optgroup');
                group.label = label;
                addFieldOptions(group, fields);
                regionFieldSelect.appendChild(group);
            };
            addFieldGroup('Nối từ trang ' + (state.currentPageNo - 1) + ' sang', regionFields.continued);
            addFieldGroup('Trang ' + state.currentPageNo, regionFields.here);
            addFieldGroup('Trang khác (OCR xong sẽ chuyển về trang ' + state.currentPageNo + ')', regionFields.elsewhere);
            if (targetField) {
                regionFieldSelect.value = String(targetField.id);
            }
        }

        state.pendingRegionTarget = {
            page_no: state.currentPageNo,
            variant: state.variant,
            region: [Math.round(rx), Math.round(ry), Math.round(rw), Math.round(rh)],
            image_width: state.imgW,
            image_height: state.imgH
        };

        if (regionOcrRow) {
            const canReocrRegion = Boolean(reocrUrl && reocrModelSelect && reocrModelSelect.value && editableOptions.length > 0);
            regionOcrRow.classList.toggle('d-none', !canReocrRegion);
        }

        if (nativeEvent) {
            state.pendingMarkTarget = {
                field_id: targetField ? targetField.id : (matchedField ? matchedField.id : null),
                bbox: [Math.round(rx), Math.round(ry), Math.round(rw), Math.round(rh)],
                char_range: null
            };
            showMarkToolbarAt(nativeEvent.clientX || 320, nativeEvent.clientY || 220);
        }
    }

    function selectWordsInQuill(fieldId, wordIndices) {
        const q = quillInstances.get(fieldId);
        if (!q || !wordIndices || wordIndices.length === 0) return;

        const field = state.fields.find(f => f.id === fieldId);
        const plain = q.getText().replace(/\n$/, '');
        const spans = wordIndices.map(i => field?.words?.[i]).filter(w =>
            Number.isInteger(w?.start) && plain.startsWith(w.text, w.start));
        if (spans.length === wordIndices.length && plain === String(field?.value ?? field?.ocr_text ?? '')) {
            const start = Math.min(...spans.map(w => w.start));
            const end = Math.max(...spans.map(w => w.start + w.text.length));
            q.setSelection(start, end - start, 'api');
            return;
        }
        const targetSet = new Set(wordIndices.map(String));
        const delta = q.getContents();
        let offset = 0;
        let minStart = null;
        let maxEnd = null;

        for (const op of delta.ops) {
            const text = typeof op.insert === 'string' ? op.insert : '';
            const len = text.length;
            const wAttr = op.attributes && op.attributes.ocrword ? String(op.attributes.ocrword) : null;
            if (wAttr && targetSet.has(wAttr)) {
                if (minStart === null) minStart = offset;
                maxEnd = offset + len;
            }
            offset += len;
        }

        if (minStart !== null && maxEnd !== null && maxEnd > minStart) {
            q.setSelection(minStart, maxEnd - minStart, 'api');
        }
    }

    function renderKonvaOverlays() {
        if (!overlayGroup || !dimGroup) return;
        overlayGroup.destroyChildren();
        dimGroup.destroyChildren();
        hitTargets = [];

        if (!state.showBoxes) {
            layer.batchDraw();
            return;
        }

        const pageFields = state.fields.filter(f => f.page_no === state.currentPageNo);
        const redMarkedFieldIds = new Set(
            state.marks.filter(m => m.color === 'red' && !m.resolved_at && m.field_id).map(m => m.field_id)
        );

        for (const f of pageFields) {
            const words = Array.isArray(f.words) ? f.words : [];
            const hasLowWord = words.some(w => w.conf !== null && w.conf !== undefined && w.conf < lowConfThreshold);
            const isActive = f.id === state.activeFieldId;

            let stroke = '#9c9bae';
            let dash = [];
            let fill = 'rgba(255,255,255,0)';
            let strokeWidth = 1.5;

            if (isActive) {
                stroke = '#4f46e5';
                fill = 'rgba(79, 70, 229, 0.10)';
                strokeWidth = 2.5;
            } else if (redMarkedFieldIds.has(f.id) || f.status === 'needs_review') {
                stroke = '#b42318';
                strokeWidth = 2;
            } else if (f.status === 'approved') {
                stroke = '#1f7a4d';
                strokeWidth = 2;
            } else if (hasLowWord || (f.ocr_conf !== null && f.ocr_conf < lowConfThreshold)) {
                stroke = '#b45309';
                dash = [6, 4];
                strokeWidth = 2;
            }

            const hasActiveWordBox = isActive && state.textSelection &&
                [...state.activeWordIndices].some(i => resolveWordBoxPx(words[i], f));
            const fieldBox = hasActiveWordBox ? null : resolveFieldBoxPx(f);
            const hiddenFieldBox = hasActiveWordBox ? resolveFieldBoxPx(f) : null;
            if (hiddenFieldBox) {
                // Still clickable while a selection is shown, so another line can be picked.
                hitTargets.push({ box: hiddenFieldBox, fieldId: f.id });
            }
            const drawn = new Set();
            if (fieldBox) {
                const fieldRect = new Konva.Rect({
                    x: fieldBox[0],
                    y: fieldBox[1],
                    width: fieldBox[2],
                    height: fieldBox[3],
                    stroke: peers.some(p => p.field === f.id) ? peerColor(peers.find(p => p.field === f.id).id) : stroke,
                    strokeWidth: strokeWidth,
                    dash: dash,
                    fill: fill,
                    cornerRadius: 3,
                    listening: false
                });
                hitTargets.push({ box: fieldBox, fieldId: f.id });
                overlayGroup.add(fieldRect);
            }

            const activeBoxes = [];
            words.forEach(function (w, wIdx) {
                const wb = resolveWordBoxPx(w, f);
                if (!wb) return;
                const isLow = w.conf !== null && w.conf !== undefined && w.conf < lowConfThreshold;
                const isWordActive = isActive && state.activeWordIndices.has(wIdx);
                if (!isLow && !isWordActive) return;
                if (isWordActive) {
                    // Drawn below as one box per line of the selection.
                    activeBoxes.push(wb);
                    hitTargets.push({ box: wb, fieldId: f.id });
                    return;
                }

                const boxKey = wb.join(',') + '/' + isWordActive;
                if (drawn.has(boxKey)) return;
                drawn.add(boxKey);
                const wRect = new Konva.Rect({
                    x: wb[0],
                    y: wb[1],
                    width: wb[2],
                    height: wb[3],
                    fill: isWordActive ? 'rgba(79, 70, 229, 0.28)' : 'rgba(245, 170, 40, 0.36)',
                    stroke: isWordActive ? '#4f46e5' : '#b45309',
                    strokeWidth: isWordActive ? 2.5 : 1,
                    cornerRadius: 2,
                    listening: false
                });
                hitTargets.push({ box: wb, fieldId: f.id, wordIdx: wIdx });
                overlayGroup.add(wRect);
            });
            groupBoxesByLine(activeBoxes).forEach(function (lb) {
                overlayGroup.add(new Konva.Rect({
                    x: lb[0],
                    y: lb[1],
                    width: lb[2],
                    height: lb[3],
                    fill: 'rgba(79, 70, 229, 0.22)',
                    stroke: '#4f46e5',
                    strokeWidth: 2.5,
                    cornerRadius: 3,
                    listening: false
                }));
            });
        }

        for (const m of state.marks) {
            if (m.resolved_at || !Array.isArray(m.bbox) || m.bbox.length !== 4) continue;
            const markField = state.fields.find(f => f.id === m.field_id);
            if (markField && markField.page_no !== state.currentPageNo) continue;
            const colorMap = { red: '#b42318', orange: '#f2a33a', green: '#1f7a4d', purple: '#8b6fd6' };
            overlayGroup.add(new Konva.Rect({
                x: m.bbox[0],
                y: m.bbox[1],
                width: m.bbox[2],
                height: m.bbox[3],
                stroke: colorMap[m.color] || '#b42318',
                strokeWidth: 2,
                fill: 'rgba(224, 88, 74, 0.14)',
                listening: false
            }));
        }

        layer.batchDraw();
    }

    function loadCurrentPageImage(preserveTransform) {
        const page = state.pages.find(p => p.page_no === state.currentPageNo) || state.pages[0];
        if (!page) {
            konvaEmpty.classList.remove('d-none');
            return;
        }
        state.currentPageNo = page.page_no;
        const totalP = Math.max(1, state.pages.length);
        if (pageIndicatorEl) {
            pageIndicatorEl.textContent = 'Trang ' + state.currentPageNo + ' / ' + totalP;
        }
        if (pageSelectEl) {
            pageSelectEl.value = String(state.currentPageNo);
        }
        if (scopePageBtn) {
            scopePageBtn.textContent = 'Trang ' + state.currentPageNo;
        }

        const assignPageInput = document.getElementById('ocr-assign-page-no');
        if (assignPageInput) assignPageInput.value = String(state.currentPageNo);

        if (assignBannerEl) {
            if (page.needs_assignment) {
                assignBannerEl.classList.remove('d-none');
                assignBannerEl.classList.add('d-flex');
            } else {
                assignBannerEl.classList.add('d-none');
                assignBannerEl.classList.remove('d-flex');
            }
        }

        const url = state.variant === 'original' ? page.original_url : page.aligned_url;
        const prevW = state.imgW;
        const prevH = state.imgH;
        const img = new window.Image();
        const variant = state.variant;
        const current = () => state.currentPageNo === page.page_no && state.variant === variant;
        img.onload = function () {
            if (!current()) return;
            konvaEmpty.classList.add('d-none');
            state.imgW = img.naturalWidth || 1241;
            state.imgH = img.naturalHeight || 1754;
            if (imageNode) {
                imageNode.image(img);
                imageNode.width(state.imgW);
                imageNode.height(state.imgH);
            }
            if (!preserveTransform || prevW !== state.imgW || prevH !== state.imgH) {
                fitToWidthTop();
            }
            const field = state.fields.find(f => f.id === state.activeFieldId && f.page_no === page.page_no);
            if (field && state.textSelection && state.activeWordIndices.size) {
                focusKonvaOnField(field, [...state.activeWordIndices], true);
            } else {
                renderKonvaOverlays();
            }
        };
        img.onerror = function () {
            if (!current()) return;
            const sub = konvaEmpty.querySelector('.small');
            if (sub) {
                sub.textContent = state.variant === 'original'
                    ? 'Không tải được Ảnh gốc (PDF đang chờ render hoặc dịch vụ OCR tạm ngưng). Thử chuyển sang "Ảnh đã căn".'
                    : 'Hãy tải ảnh phiếu lên hoặc kiểm tra tiến độ xử lý.';
            }
            konvaEmpty.classList.remove('d-none');
        };
        img.src = url + (url.includes('?') ? '&' : '?') + '_t=' + Date.now();
    }

    function unionBoxes(boxes) {
        if (!boxes.length) return null;
        const x = Math.min(...boxes.map(b => b[0]));
        const y = Math.min(...boxes.map(b => b[1]));
        return [x, y, Math.max(...boxes.map(b => b[0] + b[2])) - x,
            Math.max(...boxes.map(b => b[1] + b[3])) - y];
    }

    function sameLine(a, b) {
        const overlap = Math.min(a[1] + a[3], b[1] + b[3]) - Math.max(a[1], b[1]);
        return overlap > 0.5 * Math.min(a[3], b[3]);
    }

    // One box per visual line: a selected phrase reads as a single highlight on each line it spans.
    function groupBoxesByLine(boxes) {
        const lines = [];
        boxes.slice().sort((a, b) => (a[1] + a[3] / 2) - (b[1] + b[3] / 2)).forEach(function (b) {
            const line = lines.find(l => sameLine(l, b));
            if (line) {
                const u = unionBoxes([line, b]);
                line.splice(0, 4, ...u);
            } else {
                lines.push(b.slice());
            }
        });
        return lines;
    }

    function focusKonvaOnField(field, indices = [], textSelection = false) {
        if (!field || !stage) return;
        state.activeFieldId = field.id;
        state.activeWordIndices = new Set(indices);
        state.textSelection = textSelection;
        const selected = indices.map(i => field.words?.[i]).filter(Boolean);
        const variant = selected.find(w => w?.grounding)?.variant;
        if (variant && variant !== state.variant) {
            state.variant = variant;
            variantSelect.value = variant;
            loadCurrentPageImage(true);
            return;
        }
        const boxes = selected.map(w => resolveWordBoxPx(w, field)).filter(Boolean);
        const targetBox = (textSelection && unionBoxes(boxes)) || resolveFieldBoxPx(field);
        if (Array.isArray(targetBox) && targetBox.length === 4 && contentGroup) {
            const [bx, by, bw, bh] = targetBox;
            const tr = contentGroup.getAbsoluteTransform();
            const pts = [
                tr.point({ x: bx, y: by }),
                tr.point({ x: bx + bw, y: by }),
                tr.point({ x: bx + bw, y: by + bh }),
                tr.point({ x: bx, y: by + bh })
            ];
            const minX = Math.min(...pts.map(p => p.x));
            const minY = Math.min(...pts.map(p => p.y));
            const maxX = Math.max(...pts.map(p => p.x));
            const maxY = Math.max(...pts.map(p => p.y));
            const inView = minX >= 16 && minY >= 16 && maxX <= stage.width() - 16 && maxY <= stage.height() - 16;

            if (!inView) {
                applyZoomAndCenterOn(bx + bw / 2, by + bh / 2, state.scale);
            }
        }
        renderKonvaOverlays();
    }

    function focusFieldCard(fieldId, scrollIntoView) {
        state.activeFieldId = fieldId;
        const field = state.fields.find(f => f.id === fieldId);
        if (field && field.page_no !== state.currentPageNo) {
            state.currentPageNo = field.page_no;
            loadCurrentPageImage(false);
            if (state.pageScope === 'page') {
                renderFields();
            }
        }
        document.querySelectorAll('.ocr-field-card').forEach(el => {
            el.classList.toggle('is-active', Number(el.dataset.fieldId) === fieldId);
        });
        const card = document.querySelector('.ocr-field-card[data-field-id="' + fieldId + '"]');
        if (card && scrollIntoView) {
            card.scrollIntoView({ behavior: 'smooth', block: 'center' });
            card.classList.add('is-flash');
            setTimeout(() => card.classList.remove('is-flash'), 700);
        }
        if (field) {
            focusKonvaOnField(field);
        }
    }

    function selectedWordIndices(q, range, field) {
        const indices = new Set();
        const length = Math.max(1, range.length);
        const text = q.getText();
        const words = field.words || [];
        // Persisted or collaborative deltas can contain old indices or only plain text.
        if (words.some(w => w.grounding) && text.replace(/\n$/, '') === String(field.value ?? field.ocr_text ?? '')) {
            words.forEach((w, i) => {
                if (Number.isInteger(w.start) && w.start < range.index + length &&
                    w.start + w.text.length > range.index && text.startsWith(w.text, w.start)) indices.add(i);
            });
        } else {
            for (const op of q.getContents(range.index, length).ops) {
                const id = op.attributes?.ocrword;
                const word = words[id];
                if (word && typeof op.insert === 'string' && word.text.includes(op.insert)) indices.add(Number(id));
            }
        }
        return Array.from(indices);
    }

    function isValidDeltaForText(delta, expectedText) {
        if (!delta || !Array.isArray(delta.ops) || delta.ops.length === 0) return false;
        let joined = '';
        for (const op of delta.ops) {
            if (!op || typeof op.insert !== 'string') return false;
            joined += op.insert;
        }
        return joined.replace(/\n$/, '').normalize('NFC') === expectedText.normalize('NFC');
    }

    function buildInitialDelta(field) {
        const text = String(field.value ?? field.ocr_text ?? '');
        if (isValidDeltaForText(field.value_delta, text)) {
            return field.value_delta;
        }
        const words = Array.isArray(field.words) ? field.words : [];
        if (!text || words.length === 0) {
            return { ops: [{ insert: text }] };
        }

        const ops = [];
        let cursor = 0;
        words.forEach(function (w, idx) {
            const token = String(w.text || '');
            if (!token) return;
            const foundAt = Number.isInteger(w.start) ? w.start : text.indexOf(token, cursor);
            if (foundAt < cursor || !text.startsWith(token, foundAt)) return;
            if (foundAt > cursor) {
                ops.push({ insert: text.slice(cursor, foundAt) });
            }
            const attrs = { ocrword: String(idx) };
            if (w.conf !== null && w.conf !== undefined && w.conf < lowConfThreshold && field.status !== 'approved') {
                attrs.lowconf = true;
            }
            ops.push({ insert: token, attributes: attrs });
            cursor = foundAt + token.length;
        });

        if (cursor < text.length) {
            ops.push({ insert: text.slice(cursor) });
        }
        return { ops: ops };
    }

    function syncSavePillVisual(isError) {
        if (!savePageBtn) return;
        const hasError = Boolean(isError || failedSaveFields.size > 0);
        const hasDirty = dirtyFields.size > 0 || saveTimers.size > 0;
        const iconEl = savePageBtn.querySelector('[data-role="save-icon"]');
        savePageBtn.classList.toggle('is-error', hasError);
        savePageBtn.classList.toggle('is-dirty', !hasError && hasDirty);
        savePageBtn.classList.toggle('is-saved', !hasError && !hasDirty && hasSavedOnce);
        savePageBtn.classList.toggle('is-idle', !hasError && !hasDirty && !hasSavedOnce);
        if (iconEl) {
            iconEl.className = 'bi ' + (hasError
                ? 'bi-exclamation-triangle-fill'
                : (hasDirty ? 'bi-arrow-repeat' : 'bi-cloud-check'));
        }
    }

    function setSaveStatus(text, isError) {
        lastSaveWasError = Boolean(isError);
        if (saveIndicatorEl) {
            saveIndicatorEl.textContent = text;
        }
        syncSavePillVisual(lastSaveWasError);
    }

    async function readErrorMessage(res, fallback) {
        try {
            const payload = await res.json();
            return (payload && payload.message) ? String(payload.message) : fallback;
        } catch (_err) {
            return fallback;
        }
    }

    const fieldRequests = new Map();
    function persistField(fieldId, payload) {
        const previous = fieldRequests.get(fieldId) || Promise.resolve();
        const request = previous.then(() => sendField(fieldId, payload));
        fieldRequests.set(fieldId, request);
        request.finally(() => { if (fieldRequests.get(fieldId) === request) fieldRequests.delete(fieldId); });
        return request;
    }

    async function sendField(fieldId, payload) {
        if (payload.status === 'approved' && collab) {
            if (collab.pending()) { setSaveStatus('Chờ lưu các thay đổi trước khi duyệt.', true); return; }
            payload = {status:'approved'};
        }
        const url = saveFieldTemplate.replace('__FIELD__', String(fieldId));
        setSaveStatus('Đang lưu…', false);

        try {
            const res = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.message || 'Lưu thất bại');
            }

            const target = state.fields.find(f => f.id === fieldId);
            if (target && data.field) {
                Object.assign(target, data.field);
            }
            failedSaveFields.delete(fieldId);
            if (!saveTimers.has(fieldId)) {
                dirtyFields.delete(fieldId);
            }
            hasSavedOnce = true;
            if (data.form_status && state.form) {
                state.form.status = data.form_status;
                updateFormStatusBadge();
        updateFreeformActionControls();
            }
            collab?.notify();
            updateCardVisualState(fieldId);
            updateFilterCounts();
            renderKonvaOverlays();
            renderMarkMap();
            setSaveStatus('Đã tự lưu ' + new Date().toLocaleTimeString('vi-VN'), false);
            return true;
        } catch (err) {
            failedSaveFields.add(fieldId);
            dirtyFields.add(fieldId);
            updateCardVisualState(fieldId);
            setSaveStatus((err.message || 'Lỗi khi lưu') + ' · Thử lại', true);
            return false;
        }
    }

    function setBtnIconLabel(btn, iconClass, label) {
        btn.textContent = '';
        const icon = document.createElement('i');
        icon.className = 'bi ' + iconClass;
        btn.appendChild(icon);
        btn.appendChild(document.createTextNode(' ' + label));
    }

    function formatFieldDisplayValue(field, rawText) {
        const text = String(rawText ?? '').trim();
        if (!text) return '(trống)';
        if (!Array.isArray(field?.options) || field.options.length === 0) return text;
        const labelByValue = new Map();
        field.options.forEach(function (opt) {
            if (opt && typeof opt === 'object' && opt.value !== undefined) {
                labelByValue.set(String(opt.value), String(opt.label ?? opt.value));
            }
        });
        if (labelByValue.size === 0) return text;
        return text
            .split(/[,;|]+/)
            .map(part => part.trim())
            .filter(Boolean)
            .map(part => labelByValue.get(part) || part)
            .join(', ');
    }

    function updateSavePageButton() {
        if (!savePageBtn) return;
        const count = dirtyFields.size;
        if (failedSaveFields.size > 0) {
            syncSavePillVisual(true);
            return;
        }
        if (count > 0 || saveTimers.size > 0) {
            if (saveIndicatorEl && !lastSaveWasError) {
                saveIndicatorEl.textContent = count > 1 ? 'Đang lưu (' + count + ')…' : 'Đang lưu…';
            }
            syncSavePillVisual(false);
            return;
        }
        syncSavePillVisual(lastSaveWasError);
    }

    function hasOpenRedMark(fieldId) {
        return state.marks.some(m => m.field_id === fieldId && m.color === 'red' && !m.resolved_at);
    }

    function applyFieldStatusBadge(statusEl, field, isDirty, hasRed, hasLowWord, words) {
        statusEl.removeAttribute('title');
        if (failedSaveFields.has(field.id)) {
            statusEl.className = 'ocr-badge ocr-badge-error';
            statusEl.textContent = 'Chưa lưu (lỗi)';
        } else if (isDirty) {
            statusEl.className = 'ocr-badge ocr-badge-dirty';
            statusEl.textContent = 'Đang lưu…';
        } else if (hasRed || field.status === 'needs_review') {
            statusEl.className = 'ocr-badge ocr-badge-needs_review';
            statusEl.textContent = 'Cần hỏi lại';
        } else if (field.status === 'approved') {
            statusEl.className = 'ocr-badge ocr-badge-approved';
            statusEl.textContent = 'Đã duyệt';
            if (field.reviewer?.name) statusEl.title = 'Duyệt bởi ' + field.reviewer.name;
        } else if (field.status === 'edited') {
            statusEl.className = 'ocr-badge ocr-badge-edited';
            statusEl.textContent = 'Đã sửa · Chờ duyệt';
        } else if (hasLowWord) {
            const lowCount = words.filter(w => w.conf !== null && w.conf < lowConfThreshold).length;
            statusEl.className = 'ocr-badge ocr-badge-warning';
            statusEl.textContent = lowCount + ' từ không chắc';
        } else {
            statusEl.className = 'ocr-badge d-none';
            statusEl.textContent = '';
        }
    }

    function updateCardVisualState(fieldId) {
        updateSavePageButton();
        const card = fieldsContainer?.querySelector('.ocr-field-card[data-field-id="' + fieldId + '"]');
        const field = state.fields.find(f => f.id === fieldId);
        if (!card || !field) return;

        const isDirty = dirtyFields.has(fieldId);
        const isFailed = failedSaveFields.has(fieldId);
        const words = Array.isArray(field.words) ? field.words : [];
        const hasLowWord = words.some(w => w.conf !== null && w.conf !== undefined && w.conf < lowConfThreshold && field.status !== 'approved');
        const hasRed = hasOpenRedMark(field.id);

        card.classList.toggle('is-dirty', isDirty && !isFailed);
        card.classList.toggle('is-red', isFailed || (!isDirty && (hasRed || field.status === 'needs_review')));
        card.classList.toggle('is-approved', !isDirty && !isFailed && !hasRed && field.status === 'approved');
        card.classList.toggle('is-edited', !isDirty && !isFailed && !hasRed && field.status === 'edited');
        card.classList.toggle('is-uncertain', !isDirty && !isFailed && !hasRed && field.status !== 'approved' && field.status !== 'edited' && (hasLowWord || (field.ocr_conf !== null && field.ocr_conf < lowConfThreshold)));

        const statusEl = card.querySelector('[data-role="status-badge"]');
        if (statusEl) {
            applyFieldStatusBadge(statusEl, field, isDirty, hasRed, hasLowWord, words);
        }

        const retryBtn = card.querySelector('[data-role="retry-save-btn"]');
        if (retryBtn) {
            retryBtn.classList.toggle('d-none', !isFailed);
            retryBtn.disabled = false;
        }

        const approveBtn = card.querySelector('[data-role="approve-btn"]');
        if (approveBtn) {
            approveBtn.className = 'btn btn-sm ' + (field.status === 'approved' ? 'btn-outline-secondary' : 'btn-success');
            approveBtn.title = field.status === 'approved' ? 'Trường đã được duyệt' : 'Duyệt trường này (Ctrl+Enter)';
            setBtnIconLabel(
                approveBtn,
                field.status === 'approved' ? 'bi-check2-all' : 'bi-check2',
                field.status === 'approved' ? 'Đã duyệt' : 'Duyệt'
            );
        }
    }

    async function saveFieldNow(fieldId, forceSave = false) {
        if (!fieldId) return true;
        if (saveTimers.has(fieldId)) {
            clearTimeout(saveTimers.get(fieldId).timer);
            saveTimers.delete(fieldId);
        }
        const field = state.fields.find(f => f.id === fieldId);
        if (!field) {
            dirtyFields.delete(fieldId);
            failedSaveFields.delete(fieldId);
            updateSavePageButton();
            return true;
        }
        if (field.status === 'approved' && !dirtyFields.has(fieldId) && !failedSaveFields.has(fieldId) && !forceSave) {
            return true;
        }
        const q = quillInstances.get(fieldId);
        if (q) {
            return persistField(fieldId, {
                value: q.getText().replace(/\n$/, ''),
                value_delta: q.getContents(),
                status: 'edited'
            });
        }
        const selectedSet = checkboxSelections.get(fieldId);
        if (selectedSet) {
            return persistField(fieldId, {
                value: Array.from(selectedSet).join(', '),
                status: 'edited'
            });
        }
        const rInp = rosterInputs.get(fieldId);
        if (rInp) {
            return persistField(fieldId, {
                value: rInp.value,
                status: 'edited'
            });
        }
        dirtyFields.delete(fieldId);
        failedSaveFields.delete(fieldId);
        updateCardVisualState(fieldId);
        return true;
    }

    async function flushPendingSaves() {
        const ids = new Set([...saveTimers.keys(), ...dirtyFields.keys(), ...failedSaveFields.keys()]);
        const promises = [...ids].map(id => saveFieldNow(id, false)).concat([...fieldRequests.values()]);
        if (promises.length === 0) return true;
        const results = await Promise.all(promises);
        return !results.includes(false);
    }

    function scheduleFieldSave(fieldId, q) {
        clearTimeout(saveTimers.get(fieldId)?.timer);
        dirtyFields.add(fieldId);
        updateCardVisualState(fieldId);
        const save = () => saveFieldNow(fieldId, false);
        saveTimers.set(fieldId, {save, timer:setTimeout(save, 1200)});
    }

    async function approveField(field) {
        if (!canApprove) {
            setSaveStatus('Chỉ Quản trị viên mới có quyền duyệt trường OCR.', true);
            return false;
        }
        if ((saveTimers.has(field.id) || dirtyFields.has(field.id)) && !await saveFieldNow(field.id, false)) return false;
        return persistField(field.id, {status:'approved'});
    }

    // `below`: place the toolbar under clientY so it does not cover the selected text.
    function showMarkToolbarAt(clientX, clientY, below = false) {
        if (!markToolbar) return;
        markToolbar.classList.remove('d-none');
        const tw = markToolbar.offsetWidth || 360;
        const th = markToolbar.offsetHeight || 96;
        markToolbar.style.left = Math.max(12, Math.min(window.innerWidth - tw - 12, clientX - 100)) + 'px';
        markToolbar.style.top = Math.max(70, Math.min(window.innerHeight - th - 12, below ? clientY + 8 : clientY - 52)) + 'px';
    }

    function hideMarkToolbar() {
        if (markToolbar) {
            markToolbar.classList.add('d-none');
        }
        if (regionOcrRow) {
            regionOcrRow.classList.add('d-none');
        }
        if (markNoteInput) markNoteInput.value = '';
        state.pendingRegionTarget = null;
        if (marqueeRectNode) {
            marqueeRectNode.visible(false);
            layer?.batchDraw();
        }
    }

    function updateFormStatusBadge() {
        if (!statusBadgeEl || !state.form) return;
        statusBadgeEl.className = 'ocr-badge ocr-badge-' + state.form.status;
        statusBadgeEl.textContent = STATUS_LABELS[state.form.status] || state.form.status;
    }

    function getScopedFields() {
        if (state.pageScope === 'page') {
            return state.fields.filter(f => f.page_no === state.currentPageNo);
        }
        return state.fields;
    }

    function updateFilterCounts() {
        const scoped = getScopedFields();
        const total = scoped.length;
        const approved = scoped.filter(f => f.status === 'approved' && !hasOpenRedMark(f.id)).length;
        const review = total - approved;
        const allEl = document.getElementById('ocr-count-all');
        const revEl = document.getElementById('ocr-count-review');
        const appEl = document.getElementById('ocr-count-approved');
        if (allEl) allEl.textContent = String(total);
        if (revEl) revEl.textContent = String(review);
        if (appEl) appEl.textContent = String(approved);
    }

    function renderMarkMap() {
        if (!markMapTrack) return;
        markMapTrack.innerHTML = '';
        const total = Math.max(1, state.fields.length);
        if (markMapTitle) {
            markMapTitle.textContent = 'Bản đồ dấu trên ' + Math.max(1, state.pages.length) + ' trang';
        }

        state.fields.forEach(function (f, idx) {
            const marksOnField = state.marks.filter(m => m.field_id === f.id && !m.resolved_at);
            const hasLow = Array.isArray(f.words) && f.words.some(w => w.conf !== null && w.conf < lowConfThreshold && f.status !== 'approved');
            let pinColor = null;
            if (marksOnField.some(m => m.color === 'red')) pinColor = 'red';
            else if (marksOnField.length > 0) pinColor = marksOnField[0].color;
            else if (hasLow) pinColor = 'yellow';

            if (!pinColor) return;
            const pin = document.createElement('button');
            pin.type = 'button';
            pin.className = 'ocr-mark-pin is-' + pinColor;
            pin.style.left = Math.min(97, Math.max(1, (idx / total) * 96 + 1)) + '%';
            pin.title = (f.question || f.field_key) + ' (Trang ' + f.page_no + ')';
            pin.addEventListener('click', function () {
                focusFieldCard(f.id, true);
            });
            markMapTrack.appendChild(pin);
        });
    }

    // First money/count number in a handwritten value ("252.000 đồng" → 252000); null when there is none.
    function parseHandwrittenNumber(value) {
        const m = String(value || '').match(/\d{1,3}(?:[.,\s]\d{3})+(?!\d)|\d+/);
        if (!m) return null;
        const n = Number(m[0].replace(/\D+/g, ''));
        return Number.isFinite(n) && n < 1e12 ? n : null;
    }

    function renderRosterTable() {
        fieldsContainer.innerHTML = '';
        const rows = (state.template && state.template.schema && Array.isArray(state.template.schema.rows))
            ? state.template.schema.rows
            : [];
        const unitAmount = Number((state.template && state.template.schema && state.template.schema.unit_amount) || 42000);
        const fieldByKey = new Map(state.fields.map(f => [f.field_key, f]));
        // Re-rendering ("Thêm dòng") must keep what was just typed: saves update state.fields only after the server answers.
        const liveValues = new Map();
        rosterInputs.forEach((inp, id) => liveValues.set(id, inp.value));
        rosterInputs.clear();
        const valueOf = f => (rosterInputs.has(f.id) ? rosterInputs.get(f.id).value
            : (liveValues.has(f.id) ? liveValues.get(f.id) : (f.value || '')));
        const hasTextIn = f => String(valueOf(f)).trim() !== '';

        const rowInfos = rows.map(function (r, idx) {
            const stt = r.stt || (idx + 1);
            const prefix = 'row_' + String(stt).padStart(2, '0');
            const textFields = ['ho_ten', 'chuc_vu_don_vi', 'so_dien_thoai'].map(k => fieldByKey.get(prefix + '.' + k));
            const sigField = fieldByKey.get(prefix + '.ky_nhan');
            return {
                r: r,
                stt: stt,
                textFields: textFields,
                sigField: sigField,
                signed: sigField ? valueOf(sigField) === 'signed' : Boolean(r.signed)
            };
        });
        // The whole roster is read by LlamaParse: a row is filled when it has text (OCR'd or typed), and
        // "signed" is what LlamaParse saw in its "Ký nhận" cell. A row nobody filled in is not paid.
        const rowHasText = info => info.textFields.some(f => f && hasTextIn(f));
        const isFilled = rowHasText;
        const isSigned = info => info.signed && isFilled(info);
        const isVisible = info => rosterShowEmptyRows || rosterRevealedRows.has(info.stt)
            || (isFilled(info) && !rosterDeletedRows.has(info.stt));
        const visibleRows = rowInfos.filter(isVisible);
        const hiddenRows = rowInfos.filter(i => !isVisible(i));
        const emptyCount = rowInfos.filter(i => !isFilled(i)).length;

        const card = document.createElement('div');
        card.className = 'ocr-field-card';
        card.innerHTML =
            '<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">' +
                '<span class="fw-bold" data-roster-title></span>' +
                '<span class="small text-muted">Định mức ' + unitAmount.toLocaleString('vi-VN') + ' đ/người</span>' +
            '</div>' +
            '<div class="d-flex align-items-center flex-wrap gap-2 mb-2">' +
                '<button type="button" class="btn btn-sm btn-outline-primary" data-roster-action="add"' + (hiddenRows.length ? '' : ' disabled') + '>+ Thêm dòng</button>' +
                (emptyCount > 0
                    ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-roster-action="toggle-empty">' +
                        (rosterShowEmptyRows ? 'Ẩn dòng trống' : 'Hiện cả ' + emptyCount + ' dòng trống') + '</button>'
                    : '') +
                '<span class="small text-muted">Chỉ hiện dòng LlamaParse đọc được chữ; dòng trống được ẩn. Bấm ô Ký nhận để sửa.</span>' +
            '</div>';

        const inputHtml = function (f, extraClass, fallback) {
            if (!f) return '<input type="text" class="form-control form-control-sm ' + extraClass + '" value="' + escapeAttr(fallback || '') + '" disabled>';
            return '<input type="text" class="form-control form-control-sm ocr-roster-input ' + extraClass + '" data-field-id="' + f.id + '" value="' +
                escapeAttr(valueOf(f)) + '">';
        };
        const setSignButton = function (btn, info) {
            const signed = isSigned(info);
            const editable = Boolean(info.sigField) && isFilled(info);
            btn.className = 'ocr-badge ocr-roster-sign ' + (signed ? 'ocr-badge-approved' : 'ocr-badge-pending');
            btn.textContent = signed ? 'Đã ký' : 'Chưa ký';
            btn.disabled = !editable;
            btn.title = !info.sigField ? '' : (editable ? 'Bấm để đổi Đã ký / Chưa ký' : 'Nhập họ tên trước khi đánh dấu đã ký');
        };

        const wrap = document.createElement('div');
        wrap.className = 'table-responsive';
        const tbl = document.createElement('table');
        tbl.className = 'ocr-roster-table';
        tbl.innerHTML = '<thead><tr><th>STT</th><th>Họ và tên</th><th>Chức vụ / Đơn vị</th><th>SĐT</th><th>Mã phiếu</th><th>Số tiền</th><th>Ký nhận</th><th></th></tr></thead>';
        const tbody = document.createElement('tbody');

        visibleRows.forEach(function (info) {
            const r = info.r;
            const stt = info.stt;
            const [nameField, roleField, phoneField] = info.textFields;
            const code = r.ma_phieu || ('B3-' + String(stt).padStart(2, '0'));
            const linked = state.linkedForms ? state.linkedForms[code] : null;
            const nameValue = nameField ? String(valueOf(nameField)) : '';
            const nameMismatch = linked && linked.name && nameValue && linked.name.trim().toLowerCase() !== nameValue.trim().toLowerCase();
            const tr = document.createElement('tr');
            tr.dataset.rosterStt = String(stt);
            if (!isFilled(info)) tr.className = 'table-light';
            tr.innerHTML =
                '<td class="mono">' + escapeHtml(stt) + '</td>' +
                '<td>' + inputHtml(nameField, '', r.ho_ten) +
                    (nameMismatch ? '<div class="text-danger small mt-1">Khác tên phiếu ' + escapeHtml(code) + ': ' + escapeHtml(linked.name) + '</div>' : '') + '</td>' +
                '<td>' + inputHtml(roleField, '', r.chuc_vu_don_vi) + '</td>' +
                '<td>' + inputHtml(phoneField, 'mono', r.so_dien_thoai) + '</td>' +
                '<td class="mono">' + (linked ? '<a href="' + escapeAttr(linked.url) + '" class="fw-semibold">' + escapeHtml(code) + '</a>' : escapeHtml(code)) + '</td>' +
                '<td class="mono text-end">' + unitAmount.toLocaleString('vi-VN') + '</td>' +
                '<td><button type="button" data-roster-sign="' + escapeAttr(stt) + '"></button></td>' +
                '<td><button type="button" class="btn btn-sm btn-link text-danger p-0" data-roster-delete="' + escapeAttr(stt) + '" title="Xóa dòng ' + escapeAttr(stt) + '" aria-label="Xóa dòng ' + escapeAttr(stt) + '"><i class="bi bi-x-lg"></i></button></td>';
            setSignButton(tr.querySelector('[data-roster-sign]'), info);
            tbody.appendChild(tr);
        });
        if (visibleRows.length === 0) {
            const tr = document.createElement('tr');
            tr.innerHTML = '<td colspan="8" class="text-center text-muted py-4">LlamaParse chưa đọc được dòng nào có chữ. Bấm <strong>+ Thêm dòng</strong> để nhập tay.</td>';
            tbody.appendChild(tr);
        }
        tbl.appendChild(tbody);
        wrap.appendChild(tbl);
        card.appendChild(wrap);

        // Footer of the paper list (totals, date, sign-offs): editable here, since the roster view replaces the field cards.
        const footerFields = state.fields.filter(f => !/^row_\d+\./.test(f.field_key));
        if (footerFields.length > 0) {
            const footerBox = document.createElement('div');
            footerBox.className = 'mt-3';
            footerBox.innerHTML = '<div class="fw-bold mb-2">Phần cuối danh sách</div>';
            const grid = document.createElement('div');
            grid.className = 'row g-2';
            footerFields.forEach(function (f) {
                const col = document.createElement('div');
                const label = '<label class="form-label small text-muted mb-1">' + escapeHtml(f.label || f.field_key) + '</label>';
                if (f.type === 'signature') {
                    col.className = 'col-md-4';
                    col.innerHTML = label + '<div><button type="button" class="ocr-badge ocr-roster-sign" data-footer-sign="' + f.id + '" title="Bấm để đổi Đã ký / Chưa ký"></button></div>';
                } else {
                    col.className = f.type === 'text_block' ? 'col-12' : 'col-md-4';
                    col.innerHTML = label + inputHtml(f, f.type === 'money' || f.type === 'number' ? 'mono' : '', '');
                }
                grid.appendChild(col);
            });
            footerBox.appendChild(grid);
            card.appendChild(footerBox);
        }

        const summary = document.createElement('div');
        card.appendChild(summary);
        const titleEl = card.querySelector('[data-roster-title]');

        // Recomputed on every keystroke so the totals follow what the reviewer types.
        function updateSummary() {
            const filledCount = rowInfos.filter(isFilled).length;
            titleEl.textContent = 'Bảng danh sách ký nhận (' + filledCount + '/' + rows.length + ' dòng có dữ liệu)';
            const signedCount = rowInfos.filter(isSigned).length;
            card.querySelectorAll('[data-roster-sign]').forEach(function (btn) {
                const info = rowInfos.find(i => String(i.stt) === btn.dataset.rosterSign);
                if (info) setSignButton(btn, info);
            });
            const totalMoney = signedCount * unitAmount;
            const paperMoney = ['tong_so_tien', 'tong_cong']
                .map(k => fieldByKey.get(k))
                .filter(Boolean)
                .map(f => parseHandwrittenNumber(valueOf(f)))
                .find(n => n !== null && n > 0);
            const peopleField = fieldByKey.get('tong_so_nguoi');
            const paperPeople = peopleField ? parseHandwrittenNumber(valueOf(peopleField)) : null;
            const issues = [];
            if (paperMoney !== undefined && paperMoney !== totalMoney) {
                issues.push('tổng tiền viết tay là ' + paperMoney.toLocaleString('vi-VN') + ' đ');
            }
            if (paperPeople !== null && paperPeople > 0 && paperPeople !== filledCount) {
                issues.push('ghi ' + paperPeople + ' người nhưng có ' + filledCount + ' dòng có dữ liệu');
            }
            summary.className = 'p-3 rounded-3 mt-3 ' + (issues.length ? 'ocr-badge-needs_review' : 'ocr-badge-approved');
            summary.innerHTML = '<strong>Tổng tự tính:</strong> ' + signedCount + ' người có ký nhận × ' + unitAmount.toLocaleString('vi-VN') +
                ' đ = <strong>' + totalMoney.toLocaleString('vi-VN') + ' đ</strong>' +
                (issues.length ? ' · <span class="fw-bold">Lệch: ' + escapeHtml(issues.join('; ')) + '</span>' : '');
        }

        fieldsContainer.appendChild(card);

        card.querySelector('[data-roster-action="add"]')?.addEventListener('click', function () {
            const next = hiddenRows[0];
            if (!next) return;
            rosterDeletedRows.delete(next.stt);
            rosterRevealedRows.add(next.stt);
            // An empty row's "signed" can only be left over from an older OCR run: start the new row unsigned.
            if (!rowHasText(next) && next.sigField && next.sigField.value === 'signed') {
                next.sigField.value = '';
                persistField(next.sigField.id, {value: '', status: 'edited'});
            }
            renderRosterTable();
            fieldsContainer.querySelector('tr[data-roster-stt="' + next.stt + '"] .ocr-roster-input:not([disabled])')?.focus();
        });
        card.querySelector('[data-roster-action="toggle-empty"]')?.addEventListener('click', function () {
            rosterShowEmptyRows = !rosterShowEmptyRows;
            renderRosterTable();
        });

        card.querySelectorAll('[data-roster-sign]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const info = rowInfos.find(i => String(i.stt) === btn.dataset.rosterSign);
                if (!info || !info.sigField || btn.disabled) return;
                info.signed = !isSigned(info);
                info.sigField.value = info.signed ? 'signed' : '';
                persistField(info.sigField.id, {value: info.sigField.value, status: 'edited'});
                updateSummary();
            });
        });
        card.querySelectorAll('[data-footer-sign]').forEach(function (btn) {
            const f = state.fields.find(x => String(x.id) === btn.dataset.footerSign);
            if (!f) return;
            const paint = function () {
                const signed = f.value === 'signed';
                btn.classList.toggle('ocr-badge-approved', signed);
                btn.classList.toggle('ocr-badge-pending', !signed);
                btn.textContent = signed ? 'Đã ký' : 'Chưa ký';
            };
            paint();
            btn.addEventListener('click', function () {
                f.value = f.value === 'signed' ? '' : 'signed';
                persistField(f.id, {value: f.value, status: 'edited'});
                paint();
            });
        });
        card.querySelectorAll('[data-roster-delete]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const info = rowInfos.find(i => String(i.stt) === btn.dataset.rosterDelete);
                if (!info) return;
                const hasData = rowHasText(info) || info.signed;
                if (hasData && !window.confirm('Xóa dữ liệu dòng ' + info.stt + ' (họ tên, chức vụ, SĐT, ký nhận)?')) return;
                info.textFields.concat([info.sigField]).forEach(function (f) {
                    if (!f) return;
                    const inp = rosterInputs.get(f.id);
                    const hadValue = String(f.value || '') !== '' || Boolean(inp && inp.value !== '');
                    if (inp) inp.value = '';
                    if (hadValue) {
                        f.value = '';
                        persistField(f.id, {value: '', status: 'edited'});
                    }
                    dirtyFields.delete(f.id);
                });
                info.signed = false;
                rosterRevealedRows.delete(info.stt);
                rosterDeletedRows.add(info.stt);
                updateSavePageButton();
                renderRosterTable();
            });
        });

        card.querySelectorAll('.ocr-roster-input').forEach(function (inp) {
            const fId = Number(inp.dataset.fieldId);
            if (!fId || inp.disabled) return;
            rosterInputs.set(fId, inp);
            inp.addEventListener('input', function () {
                dirtyFields.add(fId);
                updateSavePageButton();
                setSaveStatus('Có thay đổi chưa lưu…', false);
                updateSummary();
            });
            inp.addEventListener('change', function () {
                saveFieldNow(fId, true);
            });
        });
        updateSummary();
    }

    function renderFields() {
        collab?.detach();
        quillInstances.clear();
        rosterInputs.clear();
        checkboxSelections.clear();
        fieldsContainer.innerHTML = '';
        updateFilterCounts();
        renderMarkMap();
        updateSavePageButton();

        if (state.template && state.template.kind === 'roster') {
            renderRosterTable();
            return;
        }

        const scopedFields = getScopedFields();
        const visibleFields = scopedFields.filter(function (f) {
            const redOpen = hasOpenRedMark(f.id);
            if (state.filter === 'approved') return f.status === 'approved' && !redOpen;
            if (state.filter === 'review') return f.status !== 'approved' || redOpen;
            return true;
        });

        if (visibleFields.length === 0) {
            const msg = state.pageScope === 'page'
                ? 'Không có trường nào khớp bộ lọc trên Trang ' + state.currentPageNo + '.'
                : 'Không có trường nào phù hợp bộ lọc hiện tại.';
            fieldsContainer.innerHTML = '<div class="text-center py-5 text-muted">' + escapeHtml(msg) + '</div>';
            return;
        }

        visibleFields.forEach(function (field) {
            const words = Array.isArray(field.words) ? field.words : [];
            const hasLowWord = words.some(w => w.conf !== null && w.conf !== undefined && w.conf < lowConfThreshold && field.status !== 'approved');
            const fieldMarks = state.marks.filter(m => m.field_id === field.id);
            const hasRed = fieldMarks.some(m => m.color === 'red' && !m.resolved_at);

            const card = document.createElement('div');
            card.className = 'ocr-field-card';
            card.dataset.fieldId = String(field.id);
            const isDirty = dirtyFields.has(field.id);
            const isFailed = failedSaveFields.has(field.id);
            if (field.id === state.activeFieldId) card.classList.add('is-active');
            if (isFailed) card.classList.add('is-red');
            else if (isDirty) card.classList.add('is-dirty');
            else if (hasRed || field.status === 'needs_review') card.classList.add('is-red');
            else if (field.status === 'approved') card.classList.add('is-approved');
            else if (field.status === 'edited') card.classList.add('is-edited');
            else if (hasLowWord || (field.ocr_conf !== null && field.ocr_conf < lowConfThreshold)) card.classList.add('is-uncertain');

            // Header thẻ trường
            const header = document.createElement('div');
            header.className = 'd-flex flex-wrap justify-content-between align-items-center gap-2';

            const titleWrap = document.createElement('div');
            titleWrap.className = 'd-flex align-items-center gap-2';
            const titleText = document.createElement('span');
            titleText.className = 'fw-semibold';
            titleText.textContent = (field.question ? field.question + ' · ' : '') + (field.label || field.field_key);
            titleWrap.appendChild(titleText);

            if (field.verbatim) {
                const vBadge = document.createElement('span');
                vBadge.className = 'ocr-badge ocr-badge-pending';
                vBadge.style.fontSize = '11px';
                vBadge.textContent = 'Ghi nguyên văn';
                titleWrap.appendChild(vBadge);
            }

            if (field.ocr_model && field.ocr_model.name) {
                const mBadge = document.createElement('span');
                mBadge.className = 'ocr-badge ' + (field.ocr_model.kind === 'online' ? 'ocr-badge-online' : 'ocr-badge-pending');
                mBadge.style.fontSize = '11px';
                mBadge.textContent = field.ocr_model.name;
                titleWrap.appendChild(mBadge);
            }

            const rightBadges = document.createElement('div');
            rightBadges.className = 'd-flex align-items-center gap-2';
            if (field.ocr_conf !== null && field.ocr_conf !== undefined) {
                const confSpan = document.createElement('span');
                confSpan.className = 'small text-muted';
                confSpan.textContent = Math.round(field.ocr_conf * 100) + '%';
                rightBadges.appendChild(confSpan);
            }

            const statusBadge = document.createElement('span');
            statusBadge.dataset.role = 'status-badge';
            applyFieldStatusBadge(statusBadge, field, isDirty, hasRed, hasLowWord, words);
            rightBadges.appendChild(statusBadge);

            header.appendChild(titleWrap);
            header.appendChild(rightBadges);
            card.appendChild(header);

            // Chỉ hiện dòng câu hỏi in bổ sung nếu prompt thực sự khác label (tránh lặp 2 lần cùng câu hỏi)
            if (field.prompt && field.prompt.trim() !== '' && field.prompt.trim() !== String(field.label || '').trim()) {
                const locked = document.createElement('div');
                locked.className = 'ocr-locked-prompt';
                locked.innerHTML = '<i class="bi bi-lock mt-1"></i><span>' + escapeHtml(field.prompt) + '</span>';
                card.appendChild(locked);
            }

            // Vùng nội dung theo kiểu trường
            if (field.type === 'signature') {
                const inkVal = field.ink_ratios && typeof field.ink_ratios.ink === 'number' ? field.ink_ratios.ink : 0;
                const hasSig = inkVal > 0.05 || field.value === 'signed';
                const sigRow = document.createElement('div');
                sigRow.className = 'd-flex align-items-center justify-content-between';
                sigRow.innerHTML = '<span class="ocr-badge ' + (hasSig ? 'ocr-badge-approved' : 'ocr-badge-pending') + '">' + (hasSig ? 'Có chữ ký' : 'Chưa có chữ ký') + '</span>' +
                    '<span class="small text-muted">Không OCR chữ ký</span>';
                card.appendChild(sigRow);
            } else if ((field.type === 'checkbox_group' || field.type === 'checkbox_other') && Array.isArray(field.options)) {
                const choiceRow = document.createElement('div');
                choiceRow.className = 'ocr-choice-row';
                const selectedSet = new Set(String(field.value || '').split(',').map(s => s.trim()).filter(Boolean));
                checkboxSelections.set(field.id, selectedSet);
                const inkMap = field.ink_ratios || {};

                field.options.forEach(function (opt) {
                    const optVal = String(opt.value || opt);
                    const optLabel = String(opt.label || opt);
                    const ratio = typeof inkMap[optVal] === 'number' ? inkMap[optVal] : null;
                    const pill = document.createElement('label');
                    pill.className = 'ocr-choice-pill' + (selectedSet.has(optVal) ? ' is-checked' : '');

                    const cb = document.createElement('input');
                    cb.type = 'checkbox';
                    cb.className = 'form-check-input mt-0';
                    cb.checked = selectedSet.has(optVal);
                    cb.addEventListener('change', function () {
                        if (cb.checked) selectedSet.add(optVal);
                        else selectedSet.delete(optVal);
                        pill.classList.toggle('is-checked', cb.checked);
                        persistField(field.id, { value: Array.from(selectedSet).join(', '), status: 'edited' });
                    });

                    pill.appendChild(cb);
                    const lblSpan = document.createElement('span');
                    lblSpan.textContent = optLabel;
                    pill.appendChild(lblSpan);

                    if (ratio !== null) {
                        const pctSpan = document.createElement('span');
                        pctSpan.className = 'small ' + (ratio >= 0.06 && ratio <= 0.15 ? 'text-warning fw-bold' : 'text-muted');
                        pctSpan.textContent = Math.round(ratio * 100) + '%';
                        pill.appendChild(pctSpan);
                    }
                    choiceRow.appendChild(pill);
                });
                card.appendChild(choiceRow);
            } else if (typeof Quill !== 'undefined') {
                const quillWrap = document.createElement('div');
                quillWrap.className = 'ocr-quill-wrap ' + (field.type === 'text_block' ? 'ocr-quill-block' : 'ocr-quill-line');
                const editorDiv = document.createElement('div');
                quillWrap.appendChild(editorDiv);
                card.appendChild(quillWrap);

                const q = new Quill(editorDiv, {
                    theme: 'snow',
                    placeholder: 'Chưa có nội dung — bấm để gõ...',
                    modules: { toolbar: false }
                });
                q.setContents(buildInitialDelta(field), 'api');
                quillInstances.set(field.id, q);
                collab?.attach(field.id, q);

                const suggestContainer = document.createElement('div');
                suggestContainer.className = 'ocr-suggestion-row d-none';
                card.appendChild(suggestContainer);

                const locationNote = document.createElement('small');
                locationNote.className = 'text-muted';
                card.appendChild(locationNote);

                q.on('selection-change', function (range) {
                    if (!range) {
                        if (!collab && (dirtyFields.has(field.id) || saveTimers.has(field.id))) {
                            saveFieldNow(field.id, false);
                        }
                        return;
                    }
                    state.activeFieldId = field.id;
                    document.querySelectorAll('.ocr-field-card').forEach(el => {
                        el.classList.toggle('is-active', Number(el.dataset.fieldId) === field.id);
                    });

                    const indices = selectedWordIndices(q, range, field);
                    if (field.page_no !== state.currentPageNo) {
                        state.currentPageNo = field.page_no;
                        loadCurrentPageImage(false);
                    }
                    focusKonvaOnField(field, indices, true);
                    if (field.ocr_model?.provider === 'llamaparse') {
                        const located = indices.map(i => words[i]).filter(w => w?.grounding);
                        if (!located.length) {
                            locationNote.textContent = 'Đang hiển thị khung câu hỏi. Muốn tô đúng từng chữ đã chọn, hãy OCR lại trang bằng LlamaParse.';
                        } else if (located.some(w => !['word', 'gap'].includes(w.grounding))) {
                            locationNote.textContent = 'Đang tô vùng dòng, ô hoặc đoạn chứa chữ mà LlamaParse xác định được.';
                        } else if (located.some(w => w.grounding === 'gap')) {
                            locationNote.textContent = 'Một số chữ LlamaParse không trả tọa độ; vị trí được ước lượng giữa các chữ bên cạnh.';
                        } else {
                            locationNote.textContent = '';
                        }
                    }

                    // Gợi ý cho từ đang vàng nếu có
                    updateSuggestionBar(q, range, suggestContainer, field);

                    // Bôi đen chữ chỉ ghi nhớ đoạn chọn; thanh chọn màu mở bằng Alt+M để không che chữ khi đọc/sửa.
                    if (range.length > 0) {
                        const bounds = q.getBounds(range.index, range.length);
                        const edRect = editorDiv.getBoundingClientRect();
                        state.pendingRegionTarget = null;
                        if (regionOcrRow) regionOcrRow.classList.add('d-none');
                        state.pendingMarkTarget = {
                            field_id: field.id,
                            char_range: { index: range.index, length: range.length },
                            bbox: unionBoxes(indices.map(i => resolveWordBoxPx(words[i], field)).filter(Boolean)) || resolveFieldBoxPx(field),
                            anchor: { x: edRect.left + bounds.left, y: edRect.top + bounds.bottom }
                        };
                    } else if (state.pendingMarkTarget?.char_range) {
                        state.pendingMarkTarget = null;
                        hideMarkToolbar();
                    }
                });

                q.on('text-change', function (delta, oldDelta, source) {
                    if (source !== 'user' || collab) return;
                    const sel = q.getSelection();
                    if (sel) {
                        // Chỉ xoá gạch chân vàng nếu vị trí vừa sửa đang có lowconf (tránh đụng DOM khi gõ tiếng Việt)
                        const start = Math.max(0, sel.index - 1);
                        if (q.getFormat(start, 2).lowconf) {
                            q.formatText(start, 2, 'lowconf', false, 'api');
                        }
                    }
                    scheduleFieldSave(field.id, q);
                });
            }

            // Hiển thị các dấu màu & luồng bình luận gắn với trường
            fieldMarks.forEach(function (mark) {
                const mBox = document.createElement('div');
                mBox.className = 'ocr-comment-thread';
                const colorLabelMap = { red: 'Cần hỏi lại', orange: 'Nghi ngờ', green: 'Đã duyệt', purple: 'Từ địa phương' };
                const canManageMark = mark.color !== 'red' || canApprove;

                const topRow = document.createElement('div');
                topRow.className = 'd-flex justify-content-between align-items-center gap-2';

                const colorBadge = document.createElement('span');
                colorBadge.className = 'ocr-badge ocr-mark-badge-' + String(mark.color || 'orange');
                colorBadge.textContent = (colorLabelMap[mark.color] || mark.color) + (mark.resolved_at ? ' (Đã xử lý)' : '');
                topRow.appendChild(colorBadge);

                const actionGroup = document.createElement('div');
                actionGroup.className = 'd-flex align-items-center gap-1';
                if (canManageMark) {
                    const resolveBtn = document.createElement('button');
                    resolveBtn.type = 'button';
                    resolveBtn.className = 'btn btn-outline-secondary btn-sm py-0 px-2 ocr-resolve-mark-btn';
                    resolveBtn.style.cssText = 'min-height: 26px; font-size: 12px;';
                    resolveBtn.textContent = mark.resolved_at ? 'Mở lại' : 'Xong';
                    resolveBtn.addEventListener('click', async function () {
                        const res = await fetch(markResolveTemplate.replace('__MARK__', String(mark.id)), {
                            method: 'PATCH',
                            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken }
                        });
                        if (res.ok) {
                            const d = await res.json();
                            collab?.notify();
                            mark.resolved_at = d.resolved_at;
                            if (d.form_status && state.form) {
                                state.form.status = d.form_status;
                                updateFormStatusBadge();
        updateFreeformActionControls();
                            }
                            renderFields();
                            renderKonvaOverlays();
                        } else {
                            setSaveStatus(await readErrorMessage(res, 'Không cập nhật được dấu đánh dấu.'), true);
                        }
                    });
                    actionGroup.appendChild(resolveBtn);

                    const deleteBtn = document.createElement('button');
                    deleteBtn.type = 'button';
                    deleteBtn.className = 'btn btn-outline-danger btn-sm py-0 px-2 ocr-delete-mark-btn';
                    deleteBtn.style.cssText = 'min-height: 26px; font-size: 12px;';
                    deleteBtn.textContent = '×';
                    deleteBtn.title = 'Xóa dấu này';
                    deleteBtn.addEventListener('click', async function () {
                        const res = await fetch(markDeleteTemplate.replace('__MARK__', String(mark.id)), {
                            method: 'DELETE',
                            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken }
                        });
                        if (res.ok) {
                            const d = await res.json();
                            collab?.notify();
                            state.marks = state.marks.filter(x => x.id !== mark.id);
                            if (d.form_status && state.form) {
                                state.form.status = d.form_status;
                                updateFormStatusBadge();
        updateFreeformActionControls();
                            }
                            renderFields();
                            renderKonvaOverlays();
                        } else {
                            setSaveStatus(await readErrorMessage(res, 'Không xóa được dấu đánh dấu.'), true);
                        }
                    });
                    actionGroup.appendChild(deleteBtn);
                } else {
                    const waitNote = document.createElement('span');
                    waitNote.className = mark.resolved_at ? 'small text-success' : 'small text-muted';
                    waitNote.textContent = mark.resolved_at ? 'Quản trị viên đã xử lý' : 'Chờ Quản trị viên xử lý';
                    actionGroup.appendChild(waitNote);
                }
                topRow.appendChild(actionGroup);
                mBox.appendChild(topRow);

                (mark.comments || []).forEach(function (c) {
                    const line = document.createElement('div');
                    const author = document.createElement('strong');
                    author.textContent = (c.user ? c.user.name : 'Cán bộ') + ': ';
                    line.appendChild(author);
                    line.appendChild(document.createTextNode(String(c.body || '')));
                    mBox.appendChild(line);
                });

                const replyForm = document.createElement('form');
                replyForm.className = 'd-flex gap-1 mt-1';
                const replyInp = document.createElement('input');
                replyInp.type = 'text';
                replyInp.className = 'form-control form-control-sm';
                replyInp.placeholder = 'Trả lời ghi chú…';
                replyInp.style.minHeight = '30px';
                const replySubmit = document.createElement('button');
                replySubmit.type = 'submit';
                replySubmit.className = 'btn btn-primary btn-sm';
                replySubmit.style.minHeight = '30px';
                replySubmit.textContent = 'Gửi';
                replyForm.appendChild(replyInp);
                replyForm.appendChild(replySubmit);
                replyForm.addEventListener('submit', async function (ev) {
                    ev.preventDefault();
                    const body = replyInp.value.trim();
                    if (!body) return;
                    const res = await fetch(markCommentTemplate.replace('__MARK__', String(mark.id)), {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                        body: JSON.stringify({ body: body })
                    });
                    if (res.ok) {
                        const d = await res.json();
                        mark.comments = mark.comments || [];
                        collab?.notify();
                        mark.comments.push(d.comment);
                        renderFields();
                    } else {
                        setSaveStatus(await readErrorMessage(res, 'Không gửi được bình luận.'), true);
                    }
                });
                mBox.appendChild(replyForm);

                card.appendChild(mBox);
            });

            if (Array.isArray(field.model_results) && field.model_results.length >= 2 && applyResultTemplate) {
                const cmpWrap = document.createElement('div');
                cmpWrap.className = 'p-2 px-3 rounded-3 border bg-light d-flex flex-column gap-2 small';
                const cmpHead = document.createElement('div');
                cmpHead.className = 'fw-semibold text-primary d-flex align-items-center justify-content-between';
                cmpHead.innerHTML = '<span><i class="bi bi-layout-split me-1"></i>So sánh kết quả các mô hình (' + field.model_results.length + ')</span>';
                cmpWrap.appendChild(cmpHead);

                field.model_results.forEach(function (mr) {
                    const row = document.createElement('div');
                    row.className = 'p-2 rounded bg-white border d-flex flex-wrap justify-content-between align-items-start gap-2';

                    const left = document.createElement('div');
                    left.className = 'flex-grow-1';
                    const metaLine = document.createElement('div');
                    metaLine.className = 'd-flex flex-wrap align-items-center gap-2 mb-1';
                    const badge = document.createElement('span');
                    badge.className = 'ocr-badge ' + (mr.model_kind === 'online' ? 'ocr-badge-online' : 'ocr-badge-local');
                    badge.style.fontSize = '11px';
                    badge.textContent = mr.model_name || 'OCR';
                    metaLine.appendChild(badge);
                    if (mr.latency_ms) {
                        const lat = document.createElement('span');
                        lat.className = 'text-muted';
                        lat.style.fontSize = '11px';
                        lat.textContent = mr.latency_ms + ' ms';
                        metaLine.appendChild(lat);
                    }
                    const txt = document.createElement('div');
                    txt.style.whiteSpace = 'pre-wrap';
                    txt.textContent = formatFieldDisplayValue(field, mr.text);
                    left.appendChild(metaLine);
                    left.appendChild(txt);
                    row.appendChild(left);

                    const isCurrent = String(mr.text || '') === String(field.value || '');
                    if (isCurrent) {
                        const curBadge = document.createElement('span');
                        curBadge.className = 'ocr-badge ocr-badge-approved';
                        curBadge.style.fontSize = '11px';
                        curBadge.textContent = 'Đang dùng';
                        row.appendChild(curBadge);
                    } else {
                        const useBtn = document.createElement('button');
                        useBtn.type = 'button';
                        useBtn.className = 'btn btn-outline-primary btn-sm';
                        useBtn.style.minHeight = '28px';
                        useBtn.textContent = 'Dùng bản này';
                        useBtn.addEventListener('click', async function () {
                            useBtn.disabled = true;
                            const url = applyResultTemplate
                                .replace('__FIELD__', String(field.id))
                                .replace('__RESULT__', String(mr.id));
                            const res = await fetch(url, {
                                method: 'POST',
                                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken }
                            });
                            if (res.ok) {
                                await loadWorkspaceData();
                                collab?.notify();
                                setSaveStatus('Đã chọn bản từ ' + (mr.model_name || 'OCR'), false);
                            } else {
                                useBtn.disabled = false;
                            }
                        });
                        row.appendChild(useBtn);
                    }

                    cmpWrap.appendChild(row);
                });
                card.appendChild(cmpWrap);
            } else if (field.latest_suggestion && applyResultTemplate) {
                const sug = field.latest_suggestion;
                const sugBox = document.createElement('div');
                sugBox.className = 'p-2 px-3 rounded-3 border bg-light d-flex flex-wrap justify-content-between align-items-center gap-2 small';
                const sugTxt = document.createElement('div');
                sugTxt.innerHTML = '<strong>Gợi ý từ ' + escapeHtml(sug.model_name || 'OCR mới') + ':</strong> ' + escapeHtml(formatFieldDisplayValue(field, sug.text));
                const applyBtn = document.createElement('button');
                applyBtn.type = 'button';
                applyBtn.className = 'btn btn-outline-primary btn-sm';
                applyBtn.style.minHeight = '30px';
                applyBtn.textContent = 'Dùng bản này';
                applyBtn.addEventListener('click', async function () {
                    applyBtn.disabled = true;
                    const url = applyResultTemplate
                        .replace('__FIELD__', String(field.id))
                        .replace('__RESULT__', String(sug.id));
                    const res = await fetch(url, {
                        method: 'POST',
                        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken }
                    });
                    if (res.ok) {
                        await loadWorkspaceData();
                        collab?.notify();
                        setSaveStatus('Đã áp dụng gợi ý mới', false);
                    } else {
                        applyBtn.disabled = false;
                    }
                });
                sugBox.appendChild(sugTxt);
                sugBox.appendChild(applyBtn);
                card.appendChild(sugBox);
            }

            // Hộp nhập lý do nhanh khi bấm "Báo nghi vấn" (gắn dấu Đỏ chờ chuyên gia)
            const flagForm = document.createElement('form');
            flagForm.className = 'd-none p-2 rounded-3 border border-danger-subtle bg-danger-subtle bg-opacity-10 flex-wrap gap-1 align-items-center';
            flagForm.dataset.role = 'flag-composer';
            const setFlagFormOpen = function (open) {
                flagForm.classList.toggle('d-none', !open);
                flagForm.classList.toggle('d-flex', open);
                if (!open) flagInp.value = '';
                else flagInp.focus();
            };
            const flagInp = document.createElement('input');
            flagInp.type = 'text';
            flagInp.className = 'form-control form-control-sm flex-grow-1';
            flagInp.placeholder = 'Ghi rõ chỗ chữ mờ / nghi vấn để chuyên gia kiểm tra (tuỳ chọn)…';
            flagInp.style.minHeight = '30px';
            const flagSubmit = document.createElement('button');
            flagSubmit.type = 'submit';
            flagSubmit.className = 'btn btn-danger btn-sm';
            flagSubmit.style.minHeight = '30px';
            flagSubmit.textContent = 'Gửi chờ chuyên gia';
            const flagCancel = document.createElement('button');
            flagCancel.type = 'button';
            flagCancel.className = 'btn btn-outline-secondary btn-sm';
            flagCancel.style.minHeight = '30px';
            flagCancel.textContent = 'Hủy';
            flagForm.appendChild(flagInp);
            flagForm.appendChild(flagSubmit);
            flagForm.appendChild(flagCancel);

            flagCancel.addEventListener('click', function () {
                setFlagFormOpen(false);
            });
            flagInp.addEventListener('keydown', function (ev) {
                if (ev.key === 'Escape') {
                    setFlagFormOpen(false);
                }
            });
            flagForm.addEventListener('submit', async function (ev) {
                ev.preventDefault();
                if (!state.form) return;
                flagSubmit.disabled = true;
                try {
                    if (!collab && (dirtyFields.has(field.id) || saveTimers.has(field.id))) {
                        await saveFieldNow(field.id, false);
                    }
                    const res = await fetch(marksUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                        body: JSON.stringify({
                            form_id: state.form.id,
                            field_id: field.id,
                            bbox: null,
                            color: 'red',
                            comment: flagInp.value.trim()
                        })
                    });
                    if (!res.ok) {
                        setSaveStatus(await readErrorMessage(res, 'Không gửi được đánh dấu nghi vấn.'), true);
                        return;
                    }
                    const d = await res.json();
                    collab?.notify();
                    state.marks.unshift(d.mark);
                    if (d.form_status && state.form) {
                        state.form.status = d.form_status;
                        updateFormStatusBadge();
        updateFreeformActionControls();
                    }
                    setSaveStatus('Đã gắn dấu đỏ chờ Quản trị viên kiểm tra.', false);
                    renderFields();
                    renderKonvaOverlays();
                } finally {
                    flagSubmit.disabled = false;
                }
            });
            card.appendChild(flagForm);

            // Chân thẻ gọn: chỉ giữ Báo nghi vấn (nhẹ) + Duyệt (nút chính cho Quản trị viên), kèm Lưu lại chỉ khi lỗi mạng
            const foot = document.createElement('div');
            foot.className = 'd-flex flex-wrap justify-content-between align-items-center gap-2 small text-muted';
            const footPage = document.createElement('span');
            footPage.textContent = 'Trang ' + String(field.page_no ?? '');
            if (field.field_key) {
                footPage.title = 'Mã trường: ' + String(field.field_key);
            }
            foot.appendChild(footPage);

            const footActions = document.createElement('div');
            footActions.className = 'd-flex flex-wrap align-items-center gap-1';

            if (field.type !== 'signature') {
                const retryBtn = document.createElement('button');
                retryBtn.type = 'button';
                retryBtn.dataset.role = 'retry-save-btn';
                retryBtn.className = 'btn btn-sm btn-outline-danger' + (isFailed ? '' : ' d-none');
                retryBtn.style.minHeight = '30px';
                retryBtn.title = 'Thử lưu lại trường này';
                setBtnIconLabel(retryBtn, 'bi-arrow-clockwise', 'Lưu lại');
                retryBtn.addEventListener('click', async function () {
                    retryBtn.disabled = true;
                    const ok = await saveFieldNow(field.id, true);
                    if (!ok) retryBtn.disabled = false;
                });
                footActions.appendChild(retryBtn);
            }

            if (marksUrl) {
                const flagBtn = document.createElement('button');
                flagBtn.type = 'button';
                flagBtn.dataset.role = 'flag-btn';
                flagBtn.className = 'btn btn-sm ' + (hasRed ? 'btn-danger' : 'btn-outline-secondary');
                flagBtn.style.minHeight = '30px';
                flagBtn.title = 'Đánh dấu nghi vấn (đỏ) chờ Quản trị viên kiểm tra';
                setBtnIconLabel(flagBtn, 'bi-flag', hasRed ? 'Báo thêm' : 'Báo nghi vấn');
                flagBtn.addEventListener('click', function () {
                    setFlagFormOpen(flagForm.classList.contains('d-none'));
                });
                footActions.appendChild(flagBtn);
            }

            if (canApprove) {
                const approveBtn = document.createElement('button');
                approveBtn.type = 'button';
                approveBtn.dataset.role = 'approve-btn';
                approveBtn.className = 'btn btn-sm ' + (field.status === 'approved' ? 'btn-outline-secondary' : 'btn-success');
                approveBtn.disabled = Boolean(field.review_blocked);
                approveBtn.style.minHeight = '30px';
                approveBtn.title = field.status === 'approved' ? 'Trường đã được duyệt' : 'Duyệt trường này (Ctrl+Enter)';
                setBtnIconLabel(
                    approveBtn,
                    field.status === 'approved' ? 'bi-check2-all' : 'bi-check2',
                    field.status === 'approved' ? 'Đã duyệt' : 'Duyệt'
                );
                approveBtn.addEventListener('click', async () => {
                    if (await approveField(field)) renderFields();
                });
                footActions.appendChild(approveBtn);
            }
            foot.appendChild(footActions);
            card.appendChild(foot);

            card.addEventListener('click', function (ev) {
                if (ev.target.closest('button, input, form, a, .ql-editor')) return;
                focusFieldCard(field.id, false);
            });

            fieldsContainer.appendChild(card);
        });
    }

    function updateSuggestionBar(q, range, container, field) {
        container.innerHTML = '';
        const text = q.getText();
        let left = range.index;
        while (left > 0 && !/\s/.test(text[left - 1])) left--;
        let right = range.index;
        while (right < text.length && !/\s/.test(text[right])) right++;
        const word = text.slice(left, right).trim();
        const fmt = q.getFormat(left, Math.max(1, right - left));

        if (!word || !fmt.lowconf) {
            container.classList.add('d-none');
            return;
        }

        const suggestions = DEMO_SUGGESTIONS[word.toLowerCase()] || [];
        container.classList.remove('d-none');
        const label = document.createElement('span');
        label.textContent = suggestions.length > 0 ? 'Gợi ý cho "' + word + '":' : 'Từ "' + word + '" có độ tin cậy thấp — gõ trực tiếp để sửa';
        container.appendChild(label);

        suggestions.forEach(function (sug) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'ocr-suggestion-btn';
            btn.textContent = sug;
            btn.addEventListener('click', function () {
                q.deleteText(left, right - left, 'user');
                q.insertText(left, sug, { ocrword: fmt.ocrword || null }, 'user');
                scheduleFieldSave(field.id, q);
                container.classList.add('d-none');
            });
            container.appendChild(btn);
        });
    }

    function escapeHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function escapeAttr(str) {
        return escapeHtml(str).replace(/'/g, '&#039;');
    }

    // Nút điều khiển Konva toolbar
    document.getElementById('ocr-zoom-in')?.addEventListener('click', () => applyZoomAndCenterOn(state.imgW / 2, state.imgH / 2, state.scale * 1.2));
    document.getElementById('ocr-zoom-out')?.addEventListener('click', () => applyZoomAndCenterOn(state.imgW / 2, state.imgH / 2, state.scale * 0.85));
    document.getElementById('ocr-fit-btn')?.addEventListener('click', fitToContainer);
    document.getElementById('ocr-rotate-btn')?.addEventListener('click', function () {
        state.rotation = (state.rotation + 90) % 360;
        fitToContainer();
    });
    marqueeBtn?.addEventListener('click', function () {
        state.marqueeMode = !state.marqueeMode;
        marqueeBtn.classList.toggle('btn-primary', state.marqueeMode);
        marqueeBtn.classList.toggle('btn-outline-secondary', !state.marqueeMode);
        if (stage) stage.container().style.cursor = state.marqueeMode ? 'crosshair' : 'grab';
    });
    if (toggleBoxesEl) state.showBoxes = toggleBoxesEl.checked;
    toggleBoxesEl?.addEventListener('change', function () {
        state.showBoxes = toggleBoxesEl.checked;
        renderKonvaOverlays();
    });
    variantSelect?.addEventListener('change', function () {
        state.variant = variantSelect.value;
        state.activeWordIndices.clear();
        state.textSelection = false;
        hideMarkToolbar();
        loadCurrentPageImage(true);
    });
    async function goToPage(pageNo) {
        const target = state.pages.find(p => p.page_no === pageNo);
        if (!target) return;
        await flushPendingSaves();
        hideMarkToolbar();
        state.currentPageNo = target.page_no;
        state.activeWordIndices.clear();
        state.textSelection = false;
        loadCurrentPageImage(false);
        if (state.pageScope === 'page') {
            const firstOnPage = state.fields.find(f => f.page_no === state.currentPageNo);
            if (firstOnPage) state.activeFieldId = firstOnPage.id;
            renderFields();
            if (fieldsContainer) fieldsContainer.scrollTop = 0;
        }
    }

    document.getElementById('ocr-prev-page')?.addEventListener('click', function () {
        const idx = state.pages.findIndex(p => p.page_no === state.currentPageNo);
        if (idx > 0) {
            goToPage(state.pages[idx - 1].page_no);
        }
    });
    document.getElementById('ocr-next-page')?.addEventListener('click', function () {
        const idx = state.pages.findIndex(p => p.page_no === state.currentPageNo);
        if (idx >= 0 && idx < state.pages.length - 1) {
            goToPage(state.pages[idx + 1].page_no);
        }
    });
    pageSelectEl?.addEventListener('change', function () {
        goToPage(Number(pageSelectEl.value));
    });

    // Chuyển phạm vi Trang này / Cả phiếu
    document.querySelectorAll('#ocr-page-scope-switch .ocr-scope-btn').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            await flushPendingSaves();
            document.querySelectorAll('#ocr-page-scope-switch .ocr-scope-btn').forEach(b => b.classList.remove('is-active'));
            btn.classList.add('is-active');
            state.pageScope = btn.dataset.scope || 'page';
            renderFields();
            if (fieldsContainer) fieldsContainer.scrollTop = 0;
        });
    });

    // Bộ lọc bên phải
    document.querySelectorAll('#ocr-right-filters .ocr-chip').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            await flushPendingSaves();
            document.querySelectorAll('#ocr-right-filters .ocr-chip').forEach(b => b.classList.remove('is-active'));
            btn.classList.add('is-active');
            state.filter = btn.dataset.filter || 'all';
            renderFields();
        });
    });

    // Thanh chọn màu nổi
    document.querySelectorAll('#ocr-mark-toolbar .ocr-swatch').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            if (!state.pendingMarkTarget || !state.form) return;
            const res = await fetch(marksUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({
                    form_id: state.form.id,
                    field_id: state.pendingMarkTarget.field_id,
                    char_range: state.pendingMarkTarget.char_range,
                    bbox: state.pendingMarkTarget.bbox,
                    color: btn.dataset.color,
                    comment: markNoteInput ? markNoteInput.value.trim() : ''
                })
            });
            if (res.ok) {
                const d = await res.json();
                collab?.notify();
                state.marks.unshift(d.mark);
                if (d.form_status && state.form) {
                    state.form.status = d.form_status;
                    updateFormStatusBadge();
        updateFreeformActionControls();
                }
                hideMarkToolbar();
                renderFields();
                renderKonvaOverlays();
            }
        });
    });
    document.getElementById('ocr-mark-close-btn')?.addEventListener('click', hideMarkToolbar);

    regionFieldSelect?.addEventListener('change', function () {
        if (state.pendingMarkTarget) {
            state.pendingMarkTarget.field_id = Number(regionFieldSelect.value || 0) || null;
        }
    });

    regionOcrBtn?.addEventListener('click', async function () {
        const targetFieldId = Number(regionFieldSelect?.value || 0);
        const pending = state.pendingRegionTarget;
        if (!reocrUrl || !reocrModelSelect || !reocrModelSelect.value) {
            setSaveStatus('Chưa có mô hình OCR đang bật để chạy lại.', true);
            return;
        }
        if (!targetFieldId || !pending || !Array.isArray(pending.region)) {
            setSaveStatus('Vui lòng chọn trường cần điền và khoanh vùng trên ảnh.', true);
            return;
        }

        const origHtml = regionOcrBtn.innerHTML;
        regionOcrBtn.disabled = true;
        regionOcrBtn.innerHTML = '<i class="bi bi-hourglass-split"></i> <span>Đang OCR…</span>';
        setSaveStatus('Đang OCR vùng vừa khoanh...', false);

        try {
            const res = await fetch(reocrUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({
                    model_id: Number(reocrModelSelect.value),
                    scope: 'field',
                    page_no: pending.page_no,
                    field_ids: [targetFieldId],
                    variant: pending.variant,
                    region: pending.region,
                    image_width: pending.image_width,
                    image_height: pending.image_height
                })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.message || 'OCR vùng khoanh thất bại (HTTP ' + res.status + ')');
            }

            hideMarkToolbar();
            state.activeFieldId = targetFieldId;
            await loadWorkspaceData();
            collab?.notify();
            focusFieldCard(targetFieldId, true);

            if (data.empty_region_result) {
                setSaveStatus('Vùng vừa khoanh không nhận được chữ mới (đã giữ nguyên nội dung cũ).', true);
            } else {
                let msg = 'Đã OCR vùng khoanh (' + (pending.variant === 'original' ? 'Ảnh gốc' : 'Ảnh đã căn') + ').';
                if (data.pii_redirected_count > 0) {
                    msg += ' (Trường PII xử lý bằng Local)';
                }
                setSaveStatus(msg, false);
            }
        } catch (err) {
            setSaveStatus(err.message || 'Lỗi khi OCR vùng vừa khoanh.', true);
        } finally {
            regionOcrBtn.disabled = false;
            regionOcrBtn.innerHTML = origHtml;
        }
    });

    async function runReocr(scope, fieldIds, triggerBtn) {
        if (!reocrUrl || !reocrModelSelect || !reocrModelSelect.value) {
            setSaveStatus('Chưa có mô hình OCR đang bật để chạy lại.', true);
            return;
        }
        await flushPendingSaves();
        if (triggerBtn) triggerBtn.disabled = true;
        setSaveStatus('Đang chạy OCR lại...', false);
        try {
            const payload = {
                model_id: Number(reocrModelSelect.value),
                scope: scope,
                page_no: state.currentPageNo
            };
            if (Array.isArray(fieldIds) && fieldIds.length > 0) {
                payload.field_ids = fieldIds;
            }
            const res = await fetch(reocrUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.message || 'OCR lại thất bại (HTTP ' + res.status + ')');
            }
            await loadWorkspaceData();
            collab?.notify();
            let msg = 'OCR lại xong: cập nhật ' + (data.updated_count || 0) + ' trường';
            if (data.suggestion_count > 0) {
                msg += ', ' + data.suggestion_count + ' gợi ý mới';
            }
            if (data.pii_redirected_count > 0) {
                msg += ' (' + data.pii_redirected_count + ' trường PII chuyển sang Local)';
            }
            setSaveStatus(msg, false);
        } catch (err) {
            setSaveStatus(err.message || 'Lỗi khi chạy OCR lại.', true);
        } finally {
            if (triggerBtn) triggerBtn.disabled = false;
        }
    }

    reocrPageBtn?.addEventListener('click', function () {
        runReocr('page', null, reocrPageBtn);
    });

    // Lưu ngay hoặc thử lại khi nhấn chỉ báo tự động lưu trên thanh công cụ
    savePageBtn?.addEventListener('click', async function () {
        if (collab?.pending()) {
            setSaveStatus('Đang đồng bộ tự động các chỉnh sửa…', false);
            return;
        }
        savePageBtn.disabled = true;
        try {
            if (dirtyFields.size > 0 || failedSaveFields.size > 0 || saveTimers.size > 0) {
                const ok = await flushPendingSaves();
                if (ok) {
                    setSaveStatus('Đã tự lưu ' + new Date().toLocaleTimeString('vi-VN'), false);
                }
            } else if (state.activeFieldId) {
                const active = state.fields.find(f => f.id === state.activeFieldId);
                if (active && active.status !== 'approved' && active.type !== 'signature') {
                    await saveFieldNow(active.id, true);
                } else {
                    setSaveStatus('Đã tự lưu tất cả chỉnh sửa', false);
                }
            } else {
                setSaveStatus('Đã tự lưu tất cả chỉnh sửa', false);
            }
        } finally {
            savePageBtn.disabled = false;
            updateSavePageButton();
        }
    });

    // Duyệt cả trang (chỉ Quản trị viên)
    document.getElementById('ocr-btn-approve-page')?.addEventListener('click', async function () {
        if (!canApprove) {
            setSaveStatus('Chỉ Quản trị viên mới có quyền duyệt trang OCR.', true);
            return;
        }
        if (collab?.pending()) { setSaveStatus('Chờ lưu các thay đổi trước khi duyệt.', true); return; }
        if (!await flushPendingSaves()) return;
        const url = approvePageTemplate.replace('__PAGE__', String(state.currentPageNo));
        const res = await fetch(url, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken }
        });
        if (res.ok) {
            await loadWorkspaceData();
            collab?.notify();
            setSaveStatus('Đã duyệt trang ' + state.currentPageNo, false);
        } else { setSaveStatus((await res.json()).message || 'Không duyệt được trang.', true); }
    });

    window.addEventListener('beforeunload', function (e) {
        if (dirtyFields.size > 0 || failedSaveFields.size > 0 || saveTimers.size > 0 || fieldRequests.size > 0) {
            e.preventDefault();
            e.returnValue = '';
        }
    });

    function updateFreeformActionControls() {
        const isFreeform = Boolean(state.form && state.form.template_id === 'freeform');
        const isLegacyBlob = isFreeform
            && state.fields.length > 0
            && state.fields.every(f => /^p\d+\.noi_dung$/.test(String(f.field_key || '')));
        const isAutoStructured = isFreeform && Boolean(state.template && state.template.is_auto_generated);

        if (freeformExtractBannerEl) {
            freeformExtractBannerEl.classList.toggle('d-none', !isLegacyBlob);
            freeformExtractBannerEl.classList.toggle('d-flex', isLegacyBlob);
        }
        if (saveTemplateBtn) {
            saveTemplateBtn.classList.toggle('d-none', !(canSync && saveTemplateUrl && isAutoStructured));
        }
    }

    extractFieldsBtn?.addEventListener('click', async function () {
        if (!extractFieldsUrl) return;
        await flushPendingSaves();
        extractFieldsBtn.disabled = true;
        setBtnIconLabel(extractFieldsBtn, 'bi-hourglass-split', 'Đang tách biểu mẫu…');
        setSaveStatus('Đang tự động phân tích cấu trúc biểu mẫu...', false);
        try {
            const res = await fetch(extractFieldsUrl, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken }
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.message || 'Không tách được biểu mẫu từ nội dung hiện tại.');
            }
            state.activeFieldId = null;
            await loadWorkspaceData();
            collab?.notify();
            setSaveStatus(data.message || 'Đã tách thành biểu mẫu có cấu trúc.', false);
        } catch (err) {
            setSaveStatus(err.message || 'Lỗi khi tách biểu mẫu.', true);
        } finally {
            extractFieldsBtn.disabled = false;
            setBtnIconLabel(extractFieldsBtn, 'bi-layout-text-window-reverse', 'Tách thành biểu mẫu');
        }
    });

    saveTemplateBtn?.addEventListener('click', function () {
        if (saveTemplateErrorEl) {
            saveTemplateErrorEl.classList.add('d-none');
            saveTemplateErrorEl.textContent = '';
        }
        const suggestedTitle = (state.template && state.template.title)
            ? String(state.template.title)
            : (state.form?.code || ('Mẫu phiếu #' + (state.form?.id || '')));
        if (saveTplTitleInput && !saveTplTitleInput.value.trim()) {
            saveTplTitleInput.value = suggestedTitle;
        }
        if (saveTplIdInput && !saveTplIdInput.value.trim()) {
            const slug = suggestedTitle
                .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
                .toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 40);
            saveTplIdInput.value = slug && slug !== 'freeform' && slug !== 'auto'
                ? slug
                : ('mau_ocr_' + (state.form?.id || '1'));
        }
    });

    saveTemplateConfirmBtn?.addEventListener('click', async function () {
        if (!saveTemplateUrl) return;
        const tplId = (saveTplIdInput?.value || '').trim();
        const title = (saveTplTitleInput?.value || '').trim();
        const audience = (saveTplAudienceInput?.value || '').trim();

        if (!tplId || !title) {
            if (saveTemplateErrorEl) {
                saveTemplateErrorEl.textContent = 'Vui lòng nhập đầy đủ mã loại phiếu và tên loại phiếu.';
                saveTemplateErrorEl.classList.remove('d-none');
            }
            return;
        }

        saveTemplateConfirmBtn.disabled = true;
        if (saveTemplateErrorEl) saveTemplateErrorEl.classList.add('d-none');
        try {
            const res = await fetch(saveTemplateUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify({ template_id: tplId, title: title, audience: audience || null })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.message || 'Không lưu được mẫu phiếu mới.');
            }
            const modalEl = document.getElementById('ocrSaveTemplateModal');
            if (modalEl && typeof bootstrap !== 'undefined') {
                bootstrap.Modal.getInstance(modalEl)?.hide();
            }
            await loadWorkspaceData();
            setSaveStatus(data.message || 'Đã lưu cấu trúc thành mẫu phiếu mới.', false);
        } catch (err) {
            if (saveTemplateErrorEl) {
                saveTemplateErrorEl.textContent = err.message || 'Lỗi khi lưu mẫu phiếu.';
                saveTemplateErrorEl.classList.remove('d-none');
            }
        } finally {
            saveTemplateConfirmBtn.disabled = false;
        }
    });

    // Gán lại trang
    document.getElementById('ocr-assign-save-btn')?.addEventListener('click', async function () {
        const tplId = document.getElementById('ocr-assign-template')?.value || '';
        const targetNo = Number(document.getElementById('ocr-assign-page-no')?.value || state.currentPageNo);
        const curPage = state.pages.find(p => p.page_no === state.currentPageNo);
        const url = assignPageTemplate.replace('__PAGE__', String(state.currentPageNo));

        const res = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
            body: JSON.stringify({
                template_id: tplId,
                target_page_no: targetNo,
                page_id: curPage ? curPage.id : null
            })
        });
        if (res.ok) {
            const modalEl = document.getElementById('ocrAssignPageModal');
            if (modalEl && typeof bootstrap !== 'undefined') {
                bootstrap.Modal.getInstance(modalEl)?.hide();
            }
            state.currentPageNo = targetNo;
            await loadWorkspaceData();
            collab?.notify();
        }
    });

    // Phím tắt đối soát: Ctrl+S lưu, Ctrl+Enter duyệt trường (Admin) hoặc lưu & nhảy (Manager), Alt+ArrowDown/Up nhảy chỗ vàng/đỏ
    document.addEventListener('keydown', function (e) {
        if (e.altKey && e.code === 'KeyM' && state.pendingMarkTarget?.anchor) {
            e.preventDefault();
            showMarkToolbarAt(state.pendingMarkTarget.anchor.x, state.pendingMarkTarget.anchor.y, true);
            markNoteInput?.focus();
            return;
        }
        if (e.key === 'Escape' && markToolbar && !markToolbar.classList.contains('d-none')) {
            hideMarkToolbar();
            return;
        }
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
            e.preventDefault();
            if (dirtyFields.size > 0 || failedSaveFields.size > 0 || saveTimers.size > 0) {
                flushPendingSaves();
            } else if (state.activeFieldId) {
                const active = state.fields.find(f => f.id === state.activeFieldId);
                if (active && active.status !== 'approved' && active.type !== 'signature') {
                    saveFieldNow(active.id, true);
                } else {
                    setSaveStatus('Đã tự lưu tất cả chỉnh sửa', false);
                }
            }
            return;
        }
        if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && state.activeFieldId) {
            e.preventDefault();
            const f = state.fields.find(x => x.id === state.activeFieldId);
            if (!f) return;
            const actionPromise = canApprove ? approveField(f) : saveFieldNow(f.id, f.status !== 'approved');
            actionPromise.then(ok => {
                    if (!ok) return;
                    const idx = state.fields.findIndex(x => x.id === f.id);
                    const next = state.fields.slice(idx + 1).find(x => x.status !== 'approved');
                    if (next) state.activeFieldId = next.id;
                    renderFields();
                    if (next) quillInstances.get(next.id)?.focus();
                });
        } else if (e.altKey && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
            e.preventDefault();
            const targets = state.fields.filter(f => {
                const hasLow = Array.isArray(f.words) && f.words.some(w => w.conf !== null && w.conf < lowConfThreshold && f.status !== 'approved');
                const hasRed = state.marks.some(m => m.field_id === f.id && m.color === 'red' && !m.resolved_at);
                return hasLow || hasRed || f.status === 'needs_review';
            });
            if (targets.length === 0) return;
            const curIdx = targets.findIndex(f => f.id === state.activeFieldId);
            const nextIdx = e.key === 'ArrowDown'
                ? (curIdx + 1) % targets.length
                : (curIdx - 1 + targets.length) % targets.length;
            const target = targets[nextIdx];
            focusFieldCard(target.id, true);
            quillInstances.get(target.id)?.focus();
        }
    });

    async function loadWorkspaceData() {
        const res = await fetch(dataUrl, { headers: { 'Accept': 'application/json' } });
        if (!res.ok) {
            fieldsContainer.innerHTML = '<div class="alert alert-danger m-3">Không tải được dữ liệu phiếu (HTTP ' + res.status + ').</div>';
            return;
        }
        const data = await res.json();
        if (data.permissions && typeof data.permissions.can_approve === 'boolean') {
            canApprove = data.permissions.can_approve;
        }
        state.form = data.form;
        state.template = data.template;
        state.pages = data.pages || [];
        state.fields = data.fields || [];
        state.marks = data.marks || [];
        state.linkedForms = data.linked_forms || {};

        if (titleEl && state.form) {
            titleEl.textContent = state.form.code || ('#OCR-' + state.form.id);
        }
        if (metaEl && state.form) {
            metaEl.textContent = (state.form.location ? ' · ' + state.form.location : '') + (state.template ? ' · ' + state.template.title : '');
        }
        updateFormStatusBadge();
        updateFreeformActionControls();

        if (pageSelectEl) {
            const totalP = Math.max(1, state.pages.length);
            pageSelectEl.innerHTML = '';
            (state.pages.length > 0 ? state.pages : [{ page_no: 1 }]).forEach(function (p) {
                const opt = document.createElement('option');
                opt.value = String(p.page_no);
                opt.textContent = 'Trang ' + p.page_no + ' / ' + totalP;
                pageSelectEl.appendChild(opt);
            });
            pageSelectEl.value = String(state.currentPageNo);
        }

        if (!state.activeFieldId && state.fields.length > 0) {
            const firstPageField = state.fields.find(f => f.page_no === state.currentPageNo) || state.fields[0];
            state.activeFieldId = firstPageField.id;
        }
        loadCurrentPageImage(false);
        renderFields();
    }

    loadWorkspaceData();
});
