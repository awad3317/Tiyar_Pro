/**
 * Mursal Parcel Photo Capture & Client-Side Canvas Compressor
 * وحدة التقاط وضغط صور الطرود على جهاز المستخدم (Offline-First / Low-Memory Safe)
 * المسار: public/js/parcel-photo-capture.js
 */
(() => {
    const activeEntries = new Set();

    function revokePreviewUrl(url) {
        if (typeof url === 'string' && url.startsWith('blob:') && typeof URL !== 'undefined' && typeof URL.revokeObjectURL === 'function') {
            try {
                URL.revokeObjectURL(url);
            } catch (_) {}
        }
    }

    function computeScaledDimensions(srcW, srcH, maxDim = 1024) {
        const limit = Math.max(128, Number(maxDim) || 1024);
        let width = Math.max(1, Math.round(srcW));
        let height = Math.max(1, Math.round(srcH));

        if (width > limit || height > limit) {
            if (width >= height) {
                height = Math.max(1, Math.round((height * limit) / width));
                width = limit;
            } else {
                width = Math.max(1, Math.round((width * limit) / height));
                height = limit;
            }
        }

        return { width, height };
    }

    function dataUrlToBlob(dataUrl, fallbackMime = 'image/jpeg') {
        const parts = String(dataUrl || '').split(',');
        if (parts.length < 2) {
            return new Blob([], { type: fallbackMime });
        }
        const mimeMatch = parts[0].match(/:(.*?);/);
        const mime = mimeMatch ? mimeMatch[1] : fallbackMime;
        const binStr = atob(parts[1]);
        const len = binStr.length;
        const bytes = new Uint8Array(len);
        for (let i = 0; i < len; i++) {
            bytes[i] = binStr.charCodeAt(i);
        }
        return new Blob([bytes], { type: mime });
    }

    function canvasToJpegBlob(canvas, quality = 0.72) {
        const q = Math.min(0.95, Math.max(0.3, Number(quality) || 0.72));
        return new Promise((resolve, reject) => {
            if (typeof canvas.toBlob === 'function') {
                canvas.toBlob((blob) => {
                    if (blob && blob.size > 0) {
                        resolve(blob);
                        return;
                    }
                    try {
                        resolve(dataUrlToBlob(canvas.toDataURL('image/jpeg', q), 'image/jpeg'));
                    } catch (err) {
                        reject(err);
                    }
                }, 'image/jpeg', q);
                return;
            }

            try {
                resolve(dataUrlToBlob(canvas.toDataURL('image/jpeg', q), 'image/jpeg'));
            } catch (err) {
                reject(err);
            }
        });
    }

    async function loadDrawableFromBlob(blob) {
        if (typeof createImageBitmap === 'function') {
            try {
                const bitmap = await createImageBitmap(blob);
                return {
                    drawable: bitmap,
                    width: bitmap.width,
                    height: bitmap.height,
                    cleanup: () => {
                        try {
                            if (typeof bitmap.close === 'function') bitmap.close();
                        } catch (_) {}
                    },
                };
            } catch (_) {
                // ننتقل للخطة البديلة عبر HTMLImageElement في المتصفحات القديمة
            }
        }

        return new Promise((resolve, reject) => {
            const tempUrl = URL.createObjectURL(blob);
            const img = new Image();
            img.onload = () => {
                revokePreviewUrl(tempUrl);
                const w = img.naturalWidth || img.width || 0;
                const h = img.naturalHeight || img.height || 0;
                if (w <= 0 || h <= 0) {
                    reject(new Error('تعذر قراءة أبعاد الصورة المختارة.'));
                    return;
                }
                resolve({
                    drawable: img,
                    width: w,
                    height: h,
                    cleanup: () => {},
                });
            };
            img.onerror = () => {
                revokePreviewUrl(tempUrl);
                reject(new Error('تعذر قراءة ملف الصورة المختار.'));
            };
            img.src = tempUrl;
        });
    }

    /**
     * ضغط وتصغير صورة الطرد من عنصر <video> أو File/Blob إلى image/jpeg خفيف (~60-125 KB)
     */
    async function compressParcelImage(source, { maxDim = 1024, quality = 0.72, previousPreviewUrl = null } = {}) {
        if (!source) {
            throw new Error('لم يتم تمرير مصدر صالح للصورة.');
        }

        const isVideoElement = Boolean(
            (typeof HTMLVideoElement !== 'undefined' && source instanceof HTMLVideoElement)
            || (source && source.tagName === 'VIDEO')
            || (source && typeof source.videoWidth === 'number' && typeof source.videoHeight === 'number' && !(source instanceof Blob))
        );

        let drawable = null;
        let srcW = 0;
        let srcH = 0;
        let cleanupDrawable = () => {};

        if (isVideoElement) {
            srcW = Number(source.videoWidth || 0);
            srcH = Number(source.videoHeight || 0);
            if (srcW <= 0 || srcH <= 0) {
                throw new Error('الكاميرا قيد التجهيز، يرجى الانتظار لحظة ثم الضغط على زر الالتقاط.');
            }
            drawable = source;
        } else if (typeof Blob !== 'undefined' && source instanceof Blob) {
            if (source.type && !String(source.type).toLowerCase().startsWith('image/')) {
                throw new Error('يرجى اختيار ملف صورة صالح فقط.');
            }
            const loaded = await loadDrawableFromBlob(source);
            drawable = loaded.drawable;
            srcW = loaded.width;
            srcH = loaded.height;
            cleanupDrawable = loaded.cleanup;
        } else {
            throw new Error('نوع مصدر الصورة غير مدعوم.');
        }

        const { width, height } = computeScaledDimensions(srcW, srcH, maxDim);
        const canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;

        try {
            const ctx = canvas.getContext('2d', { alpha: false });
            if (!ctx) {
                throw new Error('تعذر تهيئة محرك ضغط الصور على هذا الجهاز.');
            }

            // خلفية بيضاء لضمان عدم تحول الصور الشفافة (PNG) إلى خلفية سوداء عند التحويل إلى JPEG
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, width, height);
            ctx.drawImage(drawable, 0, 0, width, height);

            const blob = await canvasToJpegBlob(canvas, quality);

            if (previousPreviewUrl) {
                revokePreviewUrl(previousPreviewUrl);
            }

            const previewUrl = (typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function')
                ? URL.createObjectURL(blob)
                : '';

            const sizeKb = Math.max(1, Math.round(blob.size / 1024));

            return {
                blob,
                previewUrl,
                sizeKb,
                width,
                height,
            };
        } finally {
            cleanupDrawable();
            canvas.width = 0;
            canvas.height = 0;
        }
    }

    /**
     * معالجة اختيار صورة من المعرض عبر <input type="file" accept="image/*"> وضغطها بنفس آلية Canvas
     */
    async function compressFromFileInput(inputOrEvent, options = {}) {
        const input = (inputOrEvent && inputOrEvent.target) ? inputOrEvent.target : inputOrEvent;
        const file = input?.files?.[0] || null;
        if (input && 'value' in input) {
            input.value = '';
        }
        if (!file) {
            return null;
        }
        return compressParcelImage(file, options);
    }

    function stopEntry(entry, notifyAutoStop = false) {
        if (!entry) return;
        activeEntries.delete(entry);

        if (entry.stream && typeof entry.stream.getTracks === 'function') {
            entry.stream.getTracks().forEach((track) => {
                try {
                    track.stop();
                } catch (_) {}
            });
        }

        if (entry.videoEl) {
            try {
                entry.videoEl.pause?.();
                entry.videoEl.srcObject = null;
            } catch (_) {}
        }

        if (notifyAutoStop && typeof entry.onAutoStop === 'function') {
            try {
                entry.onAutoStop();
            } catch (_) {}
        }
    }

    /**
     * تشغيل كاميرا WebRTC الخلفية داخل عنصر <video playsinline muted autoplay>
     */
    async function startCamera(videoEl, { onAutoStop = null } = {}) {
        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
            throw new Error('الكاميرا المباشرة غير مدعومة في هذا المتصفح، يمكنك اختيار صورة من المعرض.');
        }

        stopAllCameras(false);

        let stream = null;
        try {
            stream = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: { ideal: 'environment' },
                    width: { ideal: 1280 },
                    height: { ideal: 960 },
                },
                audio: false,
            });
        } catch (err) {
            if (err && (err.name === 'OverconstrainedError' || err.name === 'ConstraintNotSatisfiedError')) {
                stream = await navigator.mediaDevices.getUserMedia({ video: true, audio: false });
            } else if (err && (err.name === 'NotAllowedError' || err.name === 'PermissionDeniedError')) {
                throw new Error('يرجى السماح بصلاحية الكاميرا للتصوير السريع، أو اختيار صورة من المعرض.');
            } else {
                throw new Error('تعذر تشغيل الكاميرا على هذا الجهاز، تأكد من عدم انشغالها بتطبيق آخر.');
            }
        }

        const entry = { stream, videoEl: videoEl || null, onAutoStop };
        activeEntries.add(entry);

        if (videoEl) {
            videoEl.muted = true;
            videoEl.playsInline = true;
            videoEl.setAttribute?.('playsinline', '');
            videoEl.setAttribute?.('muted', '');
            videoEl.srcObject = stream;
            await videoEl.play?.().catch(() => {});
        }

        return stream;
    }

    function stopCamera(stream = null, videoEl = null) {
        let matched = false;
        for (const entry of Array.from(activeEntries)) {
            if ((stream && entry.stream === stream) || (videoEl && entry.videoEl === videoEl)) {
                stopEntry(entry, false);
                matched = true;
            }
        }

        if (!matched) {
            if (stream && typeof stream.getTracks === 'function') {
                stream.getTracks().forEach((track) => {
                    try {
                        track.stop();
                    } catch (_) {}
                });
            }
            if (videoEl) {
                try {
                    videoEl.pause?.();
                    videoEl.srcObject = null;
                } catch (_) {}
            }
        }
    }

    function stopAllCameras(notifyAutoStop = true) {
        for (const entry of Array.from(activeEntries)) {
            stopEntry(entry, notifyAutoStop);
        }
    }

    // إيقاف فوري لجميع مسارات الكاميرا عند انتقال التطبيق أو المتصفح إلى الخلفية لحماية البطارية والخصوصية
    if (typeof document !== 'undefined' && typeof document.addEventListener === 'function') {
        document.addEventListener('visibilitychange', () => {
            if (document.hidden && activeEntries.size > 0) {
                stopAllCameras(true);
            }
        });
    }

    if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
        window.addEventListener('pagehide', () => {
            if (activeEntries.size > 0) {
                stopAllCameras(true);
            }
        });
    }

    window.MursalParcelPhoto = {
        compressParcelImage,
        compressFromFileInput,
        startCamera,
        stopCamera,
        stopAllCameras,
        revokePreviewUrl,
    };
})();
