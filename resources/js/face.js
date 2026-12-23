// Face codes for the customer panel (quick requests) and the customer page
// (staff capture a face). Human (https://github.com/vladmandic/human) runs in
// the browser: its models are served from /models/human, nothing leaves the
// page but the face code and, when asked, one small face photo.
//
// window.FaceKit
//   await FaceKit.ready()             load the models (once)
//   await FaceKit.start(video)        camera on in this <video>
//   await FaceKit.read(video)         { ok, why, embedding, box, score } for the closest face
//   FaceKit.photo(video, box)         small JPEG of that face (data URL)
//   FaceKit.same(a, b)                similarity 0–1 (above 0.5: the same person)
//   FaceKit.stop(video)               camera off

let human = null;
let loading = null;

const config = (base) => ({
    modelBasePath: base,
    backend: 'webgl',
    debug: false,
    warmup: 'none',
    cacheSensitivity: 0,
    filter: { enabled: true, equalization: true, flip: false },
    face: {
        enabled: true,
        detector: { rotation: true, maxDetected: 3, minConfidence: 0.5, return: false },
        mesh: { enabled: true },
        iris: { enabled: false },
        attention: { enabled: false },
        emotion: { enabled: false },
        description: { enabled: true },
        antispoof: { enabled: false },
        liveness: { enabled: false },
    },
    body: { enabled: false },
    hand: { enabled: false },
    object: { enabled: false },
    gesture: { enabled: false },
    segmentation: { enabled: false },
});

const FaceKit = {
    /** Models path: <meta name="face-models"> or /models/human/. */
    base() {
        return document.querySelector('meta[name="face-models"]')?.content || '/models/human/';
    },

    supported() {
        return !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia) && window.isSecureContext !== false;
    },

    async ready() {
        if (human) return human;
        if (!loading) {
            loading = (async () => {
                const { Human } = await import('@vladmandic/human');
                const h = new Human(config(this.base()));
                await h.load();
                human = h;
                return h;
            })().catch((e) => { loading = null; throw e; });
        }
        return loading;
    },

    async start(video) {
        if (video.srcObject) return true;
        const stream = await navigator.mediaDevices.getUserMedia({
            audio: false,
            video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } },
        });
        video.srcObject = stream;
        video.muted = true;
        video.setAttribute('playsinline', '');
        await video.play().catch(() => {});
        return true;
    },

    stop(video) {
        const stream = video?.srcObject;
        if (stream) stream.getTracks().forEach((t) => t.stop());
        if (video) video.srcObject = null;
    },

    /**
     * The closest face in the camera, good enough for a face code:
     * big enough (near the tablet), looking at it, clear.
     * why: none | far | turned | unclear
     */
    async read(video, { minSize = 0.18 } = {}) {
        if (!human || !video || video.readyState < 2 || !video.videoWidth) return { ok: false, why: 'none' };
        const result = await human.detect(video);
        const faces = (result.face || []).filter((f) => f.boxScore >= 0.5);
        if (!faces.length) return { ok: false, why: 'none' };
        const face = faces.reduce((a, b) => (b.box[2] * b.box[3] > a.box[2] * a.box[3] ? b : a));
        const size = face.box[2] / video.videoWidth;
        if (size < minSize) return { ok: false, why: 'far', box: face.box };
        const angle = face.rotation?.angle || {};
        if (Math.abs(angle.yaw || 0) > 0.45 || Math.abs(angle.pitch || 0) > 0.45) return { ok: false, why: 'turned', box: face.box };
        if (!face.embedding || face.embedding.length < 128 || face.faceScore < 0.6) return { ok: false, why: 'unclear', box: face.box };
        return { ok: true, embedding: Array.from(face.embedding), box: face.box, score: face.faceScore, size };
    },

    /** The face (with a little room around it), 160 px, JPEG. */
    photo(video, box, px = 160) {
        const [x, y, w, h] = box;
        const side = Math.max(w, h) * 1.4;
        const cx = x + w / 2;
        const cy = y + h / 2;
        const sx = Math.max(0, cx - side / 2);
        const sy = Math.max(0, cy - side / 2);
        const sw = Math.min(side, video.videoWidth - sx);
        const sh = Math.min(side, video.videoHeight - sy);
        const canvas = document.createElement('canvas');
        canvas.width = px;
        canvas.height = px;
        canvas.getContext('2d').drawImage(video, sx, sy, sw, sh, 0, 0, px, px);
        return canvas.toDataURL('image/jpeg', 0.8);
    },

    same(a, b) {
        if (!human || !a || !b) return 0;
        return human.match.similarity(a, b);
    },
};

window.FaceKit = FaceKit;
export default FaceKit;
