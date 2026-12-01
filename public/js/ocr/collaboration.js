// Each field has its own Y.Doc. Laravel authorizes every read and commit.
window.OcrCollaboration = function (root, status, refresh, showPresence, fieldSaved) {
    const documents = new Map();
    const Y = window.OcrYjs;
    let socket, ready = false, reconnect, refreshTimer;
    const send = data => { if (ready) socket.send(JSON.stringify(data)); };
    const encode = bytes => btoa(Array.from(bytes, b => String.fromCharCode(b)).join(''));
    const decode = data => Uint8Array.from(atob(data), c => c.charCodeAt(0));
    const dirty = f => f.serial !== f.saved;
    const notify = () => send({type:'refresh'});
    // Quill.enable() rewrites contenteditable even when unchanged, which ends an IME
    // composition: Vietnamese input methods then insert tone keys as plain letters.
    const setEnabled = (q, on) => { if (q && q.isEnabled() !== on) q.enable(on); };
    const queueRefresh = () => {
        clearTimeout(refreshTimer);
        refreshTimer = setTimeout(() => {
            if ([...documents.values()].some(dirty) || document.activeElement?.closest('.ql-editor')) {
                queueRefresh();
            } else {
                refresh();
            }
        }, 450);
    };

    function flush(f) {
        clearTimeout(f.timer);
        if (!ready || !f.doc || f.sending || !dirty(f) || f.conflict) return;
        f.sending = true;
        send({type:'edit', field:f.id, serial:f.serial, epoch:f.epoch, update:encode(Y.encodeStateAsUpdate(f.doc))});
    }
    function receive(m) {
        if (m.type === 'presence') {
            if (!ready) {
                ready = true;
                for (const f of documents.values()) if (f.requested) send({type:'get', field:f.id});
                status('Đã kết nối cộng tác', false);
            }
            showPresence(m.users);
            return;
        }
        if (m.type === 'refresh' || m.type === 'changed') {
            for (const f of documents.values()) {
                if (f.requested && (!m.field || f.id === m.field)) send({type:'get', field:f.id});
            }
            queueRefresh();
            return;
        }
        const f = documents.get(m.field);
        if (!f) return;
        if (m.type === 'conflict' || (m.type === 'state' && f.doc && f.epoch !== m.epoch && dirty(f))) {
            f.conflict = true;
            setEnabled(f.q, false);
            status('Trường đã được thay bằng phiên bản khác. Sao chép phần đang sửa trước khi tải lại.', true);
            return;
        }
        if (m.type !== 'ack' && m.type !== 'state') return;
        if (!f.doc || (m.type === 'state' && f.epoch !== m.epoch)) {
            f.doc?.destroy();
            f.doc = new Y.Doc();
            f.epoch = m.epoch;
            f.text = f.doc.getText('text');
            Y.applyUpdate(f.doc, decode(m.update));
            f.q?.setContents(f.text.toDelta(), 'silent');
            f.text.observe(event => {
                if (event.transaction.origin !== 'editor') f.q?.updateContents(event.delta, 'silent');
            });
        } else {
            Y.applyUpdate(f.doc, decode(m.update));
        }
        setEnabled(f.q, !f.conflict);
        if (f.focusOnLoad && f.q) {
            f.q.focus();
            f.focusOnLoad = false;
        }
        if (m.type === 'ack') {
            f.saved = m.serial;
            f.sending = false;
            fieldSaved(f.id, f.text.toString().replace(/\n$/, ''), {ops:f.text.toDelta()});
            status('Đã lưu thay đổi cộng tác', false);
        }
        flush(f);
    }
    async function connect() {
        try {
            const res = await fetch(root.dataset.collabToken, {headers:{Accept:'application/json'}, cache:'no-store'});
            if (!res.ok) throw new Error();
            const {token} = await res.json();
            const url = new URL(root.dataset.collabUrl, location.href);
            if (url.protocol === 'http:') url.protocol = 'ws:';
            if (url.protocol === 'https:') url.protocol = 'wss:';
            socket = new WebSocket(url);
            socket.onopen = () => socket.send(JSON.stringify({token}));
            socket.onmessage = event => receive(JSON.parse(event.data));
            socket.onclose = retry;
        } catch { retry(); }
    }
    function retry() {
        ready = false;
        showPresence([]);
        for (const f of documents.values()) f.sending = false;
        status('Đang kết nối lại. Nội dung chưa gửi được giữ trong tab này.', true);
        clearTimeout(reconnect);
        reconnect = setTimeout(connect, 2500);
    }
    connect();
    window.addEventListener('beforeunload', e => {
        if ([...documents.values()].some(dirty)) { e.preventDefault(); e.returnValue = ''; }
    });
    return {
        notify, pending: () => [...documents.values()].some(dirty),
        detach: () => documents.forEach(f => { f.q = null; }),
        attach(id, q) {
            let f = documents.get(id);
            if (!f) {
                f = {id, serial:0, saved:0};
                documents.set(id, f);
            }
            f.q = q;
            if (f.doc) q.setContents(f.text.toDelta(), 'silent');
            setEnabled(q, Boolean(f.doc) && !f.conflict);
            q.container.tabIndex = 0;
            const request = () => {
                if (f.doc) return;
                f.requested = true;
                f.focusOnLoad = true;
                send({type:'get', field:id});
            };
            q.container.addEventListener('pointerdown', request);
            q.container.addEventListener('focusin', request);
            q.on('selection-change', range => {
                if (range) send({type:'focus', field:id, cursor:range.index});
            });
            q.on('text-change', (delta, old, source) => {
                if (f.q !== q || !f.doc || source !== 'user' || f.conflict) return;
                f.doc.transact(() => f.text.applyDelta(delta.ops), 'editor');
                f.serial++;
                status(ready ? 'Đang lưu…' : 'Chờ kết nối để lưu', false);
                clearTimeout(f.timer);
                f.timer = setTimeout(() => flush(f), 180);
            });
        },
    };
};
