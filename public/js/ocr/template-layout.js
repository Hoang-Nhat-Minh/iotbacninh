(() => {
    const root = document.getElementById('ocr-layout-editor');
    if (!root) return;
    const canvas = root.querySelector('canvas');
    const context = canvas.getContext('2d');
    const select = root.querySelector('select');
    const save = root.querySelector('button');
    const status = root.querySelector('[role=status]');
    const boxes = new Map([...select.options].map(o => [o.value, JSON.parse(o.dataset.box)]));
    const changed = new Set();
    const img = new Image();
    canvas.width = Number(root.dataset.width);
    canvas.height = Number(root.dataset.height);
    const handle = () => 9 * canvas.width / canvas.clientWidth;
    let drag;
    function draw() {
        if (!img.naturalWidth) return;
        context.drawImage(img, 0, 0, canvas.width, canvas.height);
        boxes.forEach((box, key) => {
            if (!box) return;
            const [x,y,w,h] = box;
            const active = key === select.value;
            context.strokeStyle = active ? '#4338ca' : '#0f766e';
            context.lineWidth = active ? 5 : 2;
            context.strokeRect(x,y,w,h);
            if (active && save) {
                context.fillStyle = '#4338ca';
                context.fillRect(x+w-handle()/2, y+h-handle()/2, handle(), handle());
            }
        });
    }
    function point(e) {
        const bounds = canvas.getBoundingClientRect();
        return [Math.round(Math.max(0,Math.min(1,(e.clientX-bounds.left)/bounds.width))*canvas.width),
            Math.round(Math.max(0,Math.min(1,(e.clientY-bounds.top)/bounds.height))*canvas.height)];
    }
    select.addEventListener('change', draw);
    img.onload = draw;
    img.onerror = () => { status.textContent = 'Không tải được ảnh mẫu.'; };
    img.src = root.dataset.image;
    if (!save) return;
    canvas.onpointerdown = e => {
        if (!img.naturalWidth || !select.value || save.dataset.busy) return;
        const [x,y] = point(e);
        const box = boxes.get(select.value);
        let mode = 'draw';
        if (box) {
            const [a,b,w,h] = box;
            if (Math.abs(a+w-x) <= handle() && Math.abs(b+h-y) <= handle()) mode = 'resize';
            else if (x >= a && x <= a+w && y >= b && y <= b+h) mode = 'move';
        }
        drag = {x,y,box,mode,key:select.value};
        canvas.setPointerCapture(e.pointerId);
    };
    canvas.onpointermove = e => {
        if (!drag) return;
        const [x,y] = point(e);
        let next;
        if (drag.mode === 'move') {
            const [a,b,w,h] = drag.box;
            next = [Math.max(0,Math.min(canvas.width-w,a+x-drag.x)),Math.max(0,Math.min(canvas.height-h,b+y-drag.y)),w,h];
        } else {
            const [a,b] = drag.mode === 'resize' ? drag.box : [drag.x,drag.y];
            next = [Math.min(a,x),Math.min(b,y),Math.abs(x-a),Math.abs(y-b)];
        }
        if (!next[2] || !next[3]) return;
        boxes.set(drag.key,next);
        changed.add(drag.key);
        save.disabled = false;
        draw();
    };
    canvas.onpointerup = canvas.onpointercancel = () => { drag = null; };
    save.onclick = async () => {
        save.disabled = true;
        save.dataset.busy = '1';
        try {
            const result = await fetch(root.dataset.save, {method:'PUT',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':root.dataset.csrf},
                body:JSON.stringify({boxes:[...changed].map(id => ({id,bbox:boxes.get(id)}))})});
            if (!result.ok) throw new Error((await result.json()).message || 'Lưu khung thất bại.');
            location.assign((await result.json()).url);
        } catch (e) {
            status.textContent = e.message;
            delete save.dataset.busy;
            save.disabled = false;
        }
    };
})();
