/**
 * Tiyar Local SMS Bridge (SMSGate Local HTTP Server Integration)
 * جسر الإرسال المحلي المباشر من الـ PWA إلى تطبيق «تيار SMS» على نفس الجوال
 * المسار: public/js/tiyar-local-sms.js
 *
 * مبادئ معمارية صارمة:
 * 1. Zero Breaking Changes لمكاتب httpSMS: عند إرجاع enabled: false تُمسح الإعدادات فوراً ولا يخرج أي طلب محلي.
 * 2. عدم تعطيل سرعة الـ PWA أو الأوفلاين: جميع الطلبات محمية بـ AbortController ومهلة زمنية قصيرة.
 */
(() => {
    const STORAGE_KEY = 'tiyar_local_sms_config';
    const WEBHOOK_STATUS_KEY = 'tiyar_local_sms_webhooks_linked';
    const DEFAULT_LOCAL_URL = 'http://127.0.0.1:8080';
    const CONFIG_ENDPOINT = '/office/local-sms/config';
    const WEBHOOK_EVENTS = ['sms:sent', 'sms:delivered', 'sms:failed', 'sms:cancelled'];

    let _inflightConfigSync = null;
    let _lastHealth = null;
    let _lastHealthCheckedAt = 0;

    function sleep(ms) {
        return new Promise((resolve) => setTimeout(resolve, ms));
    }

    function getCsrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    }

    function normalizeBaseUrl(rawUrl) {
        const cleaned = String(rawUrl || DEFAULT_LOCAL_URL).trim().replace(/\/+$/, '');
        return cleaned || DEFAULT_LOCAL_URL;
    }

    function encodeBasicAuth(username, password) {
        const pair = String(username || '') + ':' + String(password || '');
        try {
            return btoa(pair);
        } catch (_) {
            return btoa(unescape(encodeURIComponent(pair)));
        }
    }

    function fetchWithAbort(url, options = {}, timeoutMs = 4000) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), timeoutMs);
        return fetch(url, {
            ...options,
            signal: controller.signal,
        }).finally(() => clearTimeout(timer));
    }

    function getConfig() {
        try {
            const raw = localStorage.getItem(STORAGE_KEY);
            if (!raw) return null;
            const parsed = JSON.parse(raw);
            if (!parsed || parsed.enabled !== true || parsed.sms_provider !== 'tiyar_local') {
                localStorage.removeItem(STORAGE_KEY);
                return null;
            }
            return parsed;
        } catch (_) {
            try {
                localStorage.removeItem(STORAGE_KEY);
            } catch (_) {}
            return null;
        }
    }

    function clearConfig() {
        try {
            localStorage.removeItem(STORAGE_KEY);
        } catch (_) {}
        _lastHealth = false;
        window.dispatchEvent(new CustomEvent('tiyar-local-sms:config', {
            detail: { enabled: false, config: null },
        }));
    }

    function isEnabled() {
        return Boolean(getConfig());
    }

    function getLastHealth() {
        return _lastHealth;
    }

    function areWebhooksMarkedLinked(webhookUrl) {
        if (!webhookUrl) return false;
        try {
            return localStorage.getItem(WEBHOOK_STATUS_KEY) === String(webhookUrl).trim();
        } catch (_) {
            return false;
        }
    }

    function markWebhooksLinked(webhookUrl) {
        if (!webhookUrl) return;
        try {
            localStorage.setItem(WEBHOOK_STATUS_KEY, String(webhookUrl).trim());
        } catch (_) {}
    }

    async function updateParcelInMursalDb(parcelId, patch) {
        if (!parcelId || !window.MursalDB || !window.MURSAL_STORES?.parcels) return;
        try {
            await window.MursalDB.open();
            const allParcels = await window.MursalDB.getAll(window.MURSAL_STORES.parcels);
            const target = allParcels.find((p) => p && String(p.id) === String(parcelId));
            if (target) {
                const updated = { ...target, ...patch };
                await window.MursalDB.put(window.MURSAL_STORES.parcels, updated);
            }
        } catch (_) {
            // تجاهل أي خطأ في IndexedDB للحفاظ على سلاسة الواجهة
        }
    }

    /**
     * 1. مزامنة إعدادات البوابة المحلية من السيرفر وحفظها في localStorage.
     * عند enabled: false يمسح الإعدادات فوراً لضمان عدم إرسال أي طلب محلي لمكاتب httpSMS.
     */
    async function syncConfig(options = {}) {
        const force = Boolean(options && options.force);
        if (_inflightConfigSync && !force) {
            return _inflightConfigSync;
        }

        if (typeof navigator !== 'undefined' && navigator.onLine === false) {
            const cachedCfg = getConfig();
            window.dispatchEvent(new CustomEvent('tiyar-local-sms:config', {
                detail: { enabled: Boolean(cachedCfg), config: cachedCfg },
            }));
            return cachedCfg;
        }

        _inflightConfigSync = (async () => {
            try {
                const res = await fetchWithAbort(CONFIG_ENDPOINT, {
                    method: 'GET',
                    cache: 'no-store',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                }, 5000);

                if (!res.ok) {
                    return getConfig();
                }

                const data = await res.json().catch(() => null);
                if (data && data.enabled === true && data.sms_provider === 'tiyar_local') {
                    try {
                        localStorage.setItem(STORAGE_KEY, JSON.stringify(data));
                    } catch (_) {}

                    window.dispatchEvent(new CustomEvent('tiyar-local-sms:config', {
                        detail: { enabled: true, config: data },
                    }));

                    // فحص صامت غير معطّل لحالة الخادم المحلي على الجوال لتحديث مؤشر الحالة
                    checkHealth(1500).catch(() => {});

                    return data;
                }

                // المكتب يعمل على httpSMS أو غير مكتمل الإعدادات: مسح فوري صارم
                clearConfig();
                return null;
            } catch (_) {
                return getConfig();
            } finally {
                _inflightConfigSync = null;
            }
        })();

        return _inflightConfigSync;
    }

    /**
     * 2. فحص الاتصال بالخادم المحلي لتطبيق «تيار SMS» على نفس الجوال.
     */
    async function checkHealth(timeoutMs = 1500) {
        const cfg = getConfig();
        if (!cfg) {
            _lastHealth = false;
            return false;
        }

        const baseUrl = normalizeBaseUrl(cfg.url);
        try {
            const res = await fetchWithAbort(`${baseUrl}/health`, {
                method: 'GET',
            }, timeoutMs);

            const connected = Boolean(res && res.ok);
            _lastHealth = connected;
            _lastHealthCheckedAt = Date.now();

            window.dispatchEvent(new CustomEvent('tiyar-local-sms:health', {
                detail: { connected, checkedAt: _lastHealthCheckedAt },
            }));

            return connected;
        } catch (_) {
            _lastHealth = false;
            _lastHealthCheckedAt = Date.now();

            window.dispatchEvent(new CustomEvent('tiyar-local-sms:health', {
                detail: { connected: false, checkedAt: _lastHealthCheckedAt },
            }));

            return false;
        }
    }

    /**
     * إبلاغ سيرفر Laravel بنتيجة الإرسال المحلي (أو طلب تفعيل الـ Fallback السحابي تلقائياً).
     */
    async function reportResultToServer(parcelId, payload) {
        if (!parcelId) return null;
        try {
            const res = await fetchWithAbort(
                `/office/parcels/${encodeURIComponent(String(parcelId))}/local-sms-result`,
                {
                    method: 'POST',
                    cache: 'no-store',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': getCsrfToken(),
                    },
                    body: JSON.stringify(payload),
                },
                8000
            );
            const data = await res.json().catch(() => null);
            return data;
        } catch (_) {
            return null;
        }
    }

    /**
     * 3. إرسال رسالة SMS محلية واحدة عبر تطبيق «تيار SMS» وإبلاغ Laravel بالنتيجة.
     *
     * @param {{ parcel_id: string|number, to: string, message: string, sim_number?: number }} item
     * @returns {Promise<{ ok: boolean, sms_status: string, fallback_used: boolean, provider_message_id: string|null, message: string }>}
     */
    async function dispatchLocalSms(item) {
        if (!item || !item.parcel_id) {
            return {
                ok: false,
                sms_status: 'failed',
                fallback_used: false,
                provider_message_id: null,
                message: 'بيانات الطرد غير صالحة للإرسال المحلي.',
            };
        }

        const parcelId = String(item.parcel_id);
        let cfg = getConfig();
        if (!cfg && (typeof navigator === 'undefined' || navigator.onLine !== false)) {
            cfg = await syncConfig({ force: true });
        }

        // إذا لم تتوفر إعدادات محلية صالحة على المتصفح، نبلغ Laravel لتشغيل الخطة الاحتياطية إن وُجدت
        if (!cfg) {
            const srvFallback = await reportResultToServer(parcelId, {
                status: 'local_failed',
                fallback_to_cloud: true,
                error: 'إعدادات تطبيق تيار SMS المحلي غير متوفرة على هذا المتصفح.',
            });

            const fbUsed = Boolean(srvFallback?.fallback_used);
            const fbStatus = srvFallback?.sms_status || 'failed';
            const fbOk = Boolean(srvFallback?.success && fbUsed && fbStatus !== 'failed' && fbStatus !== 'failed_balance');
            const fbMsg = srvFallback?.message || 'تطبيق تيار SMS غير مشغّل على هذا الجوال. يرجى فتح التطبيق وتفعيل الخادم المحلي ثم إعادة الإرسال.';
            const fbFailureReason = fbOk ? null : fbMsg;

            await updateParcelInMursalDb(parcelId, {
                sms_status: fbStatus,
                sms_failure_reason: fbFailureReason,
            });

            window.dispatchEvent(new CustomEvent('tiyar-local-sms:parcel-updated', {
                detail: {
                    parcel_id: parcelId,
                    sms_status: fbStatus,
                    sms_failure_reason: fbFailureReason,
                    provider_message_id: null,
                    fallback_used: fbUsed,
                },
            }));

            return {
                ok: fbOk,
                sms_status: fbStatus,
                fallback_used: fbUsed,
                provider_message_id: null,
                message: fbMsg,
            };
        }

        const baseUrl = normalizeBaseUrl(cfg.url);
        const requestBody = {
            phoneNumbers: [String(item.to || '').trim()],
            textMessage: { text: String(item.message || '') },
            simNumber: Number(item.sim_number || cfg.sim_number || 1),
            withDeliveryReport: true,
        };

        try {
            const localRes = await fetchWithAbort(
                `${baseUrl}/messages`,
                {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Authorization': 'Basic ' + encodeBasicAuth(cfg.username, cfg.password),
                    },
                    body: JSON.stringify(requestBody),
                },
                4000
            );

            const localData = await localRes.json().catch(() => ({}));
            const providerMessageId = localData?.id ? String(localData.id).trim() : '';

            if ((localRes.status === 200 || localRes.status === 202) && providerMessageId !== '') {
                _lastHealth = true;
                window.dispatchEvent(new CustomEvent('tiyar-local-sms:health', {
                    detail: { connected: true, checkedAt: Date.now() },
                }));

                const srvData = await reportResultToServer(parcelId, {
                    status: 'sent',
                    provider_message_id: providerMessageId,
                });

                const finalStatus = srvData?.sms_status || 'sent';
                const finalMsg = srvData?.message || 'تم إرسال الرسالة محلياً عبر تطبيق تيار SMS.';

                await updateParcelInMursalDb(parcelId, {
                    sms_status: finalStatus,
                    sms_failure_reason: null,
                    sms_provider_message_id: providerMessageId,
                });

                window.dispatchEvent(new CustomEvent('tiyar-local-sms:parcel-updated', {
                    detail: {
                        parcel_id: parcelId,
                        sms_status: finalStatus,
                        sms_failure_reason: null,
                        provider_message_id: providerMessageId,
                        fallback_used: false,
                    },
                }));

                return {
                    ok: true,
                    sms_status: finalStatus,
                    fallback_used: false,
                    provider_message_id: providerMessageId,
                    message: finalMsg,
                };
            }

            const httpErrText = localData?.message || localData?.error || `HTTP ${localRes.status}`;
            throw new Error(`رفض الخادم المحلي الطلب (${httpErrText})`);
        } catch (err) {
            _lastHealth = false;
            window.dispatchEvent(new CustomEvent('tiyar-local-sms:health', {
                detail: { connected: false, checkedAt: Date.now() },
            }));

            const rawError = err?.message || String(err || 'Local server unreachable');
            const srvData = await reportResultToServer(parcelId, {
                status: 'local_failed',
                fallback_to_cloud: Boolean(cfg.has_cloud_fallback),
                error: String(rawError).slice(0, 480),
            });

            const fallbackUsed = Boolean(srvData?.fallback_used);
            const smsStatus = srvData?.sms_status || 'failed';
            const ok = Boolean(srvData?.success && fallbackUsed && smsStatus !== 'failed' && smsStatus !== 'failed_balance');
            const msg = srvData?.message || 'تطبيق تيار SMS غير مشغّل على هذا الجوال. يرجى فتح التطبيق وتفعيل الخادم المحلي ثم إعادة الإرسال.';
            const failureReason = ok ? null : msg;

            await updateParcelInMursalDb(parcelId, {
                sms_status: smsStatus,
                sms_failure_reason: failureReason,
            });

            window.dispatchEvent(new CustomEvent('tiyar-local-sms:parcel-updated', {
                detail: {
                    parcel_id: parcelId,
                    sms_status: smsStatus,
                    sms_failure_reason: failureReason,
                    provider_message_id: null,
                    fallback_used: fallbackUsed,
                },
            }));

            return {
                ok,
                sms_status: smsStatus,
                fallback_used: fallbackUsed,
                provider_message_id: null,
                message: msg,
            };
        }
    }

    /**
     * 4. معالجة مصفوفة طرود تسلسلياً (عنصراً تلو الآخر بفاصل 250ms) عبر dispatchLocalSms().
     */
    async function dispatchLocalSmsQueue(items) {
        const list = Array.isArray(items) ? items : [];
        const results = [];
        let sentCount = 0;
        let fallbackCount = 0;
        let failedCount = 0;

        for (let i = 0; i < list.length; i++) {
            if (i > 0) {
                await sleep(250);
            }
            const res = await dispatchLocalSms(list[i]);
            results.push(res);

            if (res.ok) {
                if (res.fallback_used) {
                    fallbackCount++;
                } else {
                    sentCount++;
                }
            } else {
                failedCount++;
            }
        }

        return {
            total: list.length,
            successCount: sentCount + fallbackCount,
            sentCount,
            fallbackCount,
            failedCount,
            results,
        };
    }

    /**
     * 5. تسجيل روابط الـ Webhook الأربعة في تطبيق «تيار SMS» المحلي بدون تكرار،
     * مع محاولة ضبط مفتاح التوقيع webhooks.signing_key تلقائياً عبر PATCH /settings بأمان.
     */
    async function registerWebhooks() {
        const cfg = ((typeof navigator === 'undefined' || navigator.onLine !== false)
            ? await syncConfig({ force: true })
            : null) || getConfig();

        if (!cfg || !cfg.webhook_url) {
            return {
                ok: false,
                message: 'بوابة تيار SMS المحلية غير مفعّلة لهذا المكتب.',
            };
        }

        const baseUrl = normalizeBaseUrl(cfg.url);
        const authHeader = 'Basic ' + encodeBasicAuth(cfg.username, cfg.password);
        const targetWebhookUrl = String(cfg.webhook_url).trim();

        // أ) جلب الـ Webhooks الحالية لمنع التكرار والتحقق من صحة الاتصال وبيانات الدخول
        let existingList = [];
        try {
            const getRes = await fetchWithAbort(
                `${baseUrl}/webhooks`,
                {
                    method: 'GET',
                    headers: {
                        'Accept': 'application/json',
                        'Authorization': authHeader,
                    },
                },
                4000
            );

            if (getRes.status === 401 || getRes.status === 403) {
                return {
                    ok: false,
                    message: 'بيانات الدخول (اسم المستخدم أو كلمة المرور) في إعدادات المكتب غير مطابقة لتطبيق تيار SMS.',
                };
            }

            if (!getRes.ok) {
                return {
                    ok: false,
                    message: `تعذر قراءة قائمة الـ Webhooks من التطبيق المحلي (HTTP ${getRes.status}).`,
                };
            }

            const rawJson = await getRes.json().catch(() => []);
            if (Array.isArray(rawJson)) {
                existingList = rawJson;
            } else if (Array.isArray(rawJson?.webhooks)) {
                existingList = rawJson.webhooks;
            }
        } catch (_) {
            _lastHealth = false;
            window.dispatchEvent(new CustomEvent('tiyar-local-sms:health', {
                detail: { connected: false, checkedAt: Date.now() },
            }));

            return {
                ok: false,
                message: 'تعذر الاتصال بتطبيق تيار SMS على هذا الجوال. تأكد من فتح التطبيق وتشغيل الخادم المحلي (Local Server).',
            };
        }

        _lastHealth = true;
        window.dispatchEvent(new CustomEvent('tiyar-local-sms:health', {
            detail: { connected: true, checkedAt: Date.now() },
        }));

        const registeredEventsSet = new Set(
            existingList
                .filter((w) => w && String(w.url || '').trim() === targetWebhookUrl)
                .map((w) => String(w.event || '').trim())
        );

        let createdCount = 0;
        let skippedCount = 0;

        // ب) تسجيل الأحداث الأربعة غير المسجلة بعد
        for (const ev of WEBHOOK_EVENTS) {
            if (registeredEventsSet.has(ev)) {
                skippedCount++;
                continue;
            }

            try {
                const postRes = await fetchWithAbort(
                    `${baseUrl}/webhooks`,
                    {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'Authorization': authHeader,
                        },
                        body: JSON.stringify({
                            url: targetWebhookUrl,
                            event: ev,
                        }),
                    },
                    4000
                );

                if (!postRes.ok) {
                    const errBody = await postRes.json().catch(() => ({}));
                    return {
                        ok: false,
                        message: errBody?.message || `تعذر تسجيل حدث (${ev}) في تطبيق تيار SMS (HTTP ${postRes.status}).`,
                    };
                }

                createdCount++;
            } catch (_) {
                return {
                    ok: false,
                    message: `انقطع الاتصال بتطبيق تيار SMS أثناء تسجيل الحدث (${ev}).`,
                };
            }
        }

        // ج) محاولة ضبط مفتاح التوقيع (webhooks.signing_key) تلقائياً عبر PATCH /settings بأمان تام دون كسر العملية
        let signingKeyApplied = false;
        const secret = String(cfg.webhook_secret || '').trim();

        if (secret !== '') {
            try {
                const patchRes = await fetchWithAbort(
                    `${baseUrl}/settings`,
                    {
                        method: 'PATCH',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'Authorization': authHeader,
                        },
                        body: JSON.stringify({
                            webhooks: {
                                signing_key: secret,
                            },
                        }),
                    },
                    3500
                );

                if (patchRes && patchRes.ok) {
                    signingKeyApplied = true;
                }
            } catch (_) {
                signingKeyApplied = false;
            }
        } else {
            signingKeyApplied = true;
        }

        markWebhooksLinked(targetWebhookUrl);

        const message = signingKeyApplied
            ? `تم ربط تقارير التسليم (${createdCount} جديد، ${skippedCount} مسجّل مسبقاً) وضبط مفتاح التوقيع تلقائياً بنجاح!`
            : `تم ربط أحداث تقارير التسليم بنجاح (${createdCount} جديد، ${skippedCount} مسجّل مسبقاً). يرجى نسخ مفتاح التوقيع ولصقه في إعدادات Webhooks داخل تطبيق تيار SMS.`;

        return {
            ok: true,
            createdCount,
            skippedCount,
            signingKeyApplied,
            manualSecretRequired: !signingKeyApplied && secret !== '',
            webhookSecret: secret,
            webhookUrl: targetWebhookUrl,
            message,
        };
    }

    // مزامنة تلقائية للإعدادات عند فتح أي صفحة مكتب وعند عودة الاتصال بالإنترنت
    function autoBootstrap() {
        const pathname = window.location?.pathname || '';
        if (!pathname.startsWith('/office') || pathname.startsWith('/office/login')) {
            return;
        }

        syncConfig().catch(() => {});

        window.addEventListener('online', () => {
            syncConfig({ force: true }).catch(() => {});
        });
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', autoBootstrap, { once: true });
        } else {
            autoBootstrap();
        }
    }

    window.TiyarLocalSms = {
        syncConfig,
        getConfig,
        clearConfig,
        isEnabled,
        getLastHealth,
        areWebhooksMarkedLinked,
        checkHealth,
        dispatchLocalSms,
        dispatchLocalSmsQueue,
        registerWebhooks,
    };
})();
