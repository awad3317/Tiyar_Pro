/**
 * Tiyar Local SMS Bridge (SMSGate Local HTTP Server Integration — Online + 100% Offline)
 * جسر الإرسال المحلي المباشر من الـ PWA إلى تطبيق «تيار SMS» على نفس الجوال
 * المسار: public/js/tiyar-local-sms.js
 *
 * مبادئ معمارية صارمة:
 * 1. Zero Breaking Changes لمكاتب httpSMS: عند إرجاع enabled: false تُمسح الإعدادات فوراً ولا يخرج أي طلب محلي.
 * 2. يعمل 100% أوفلاين (بدون إنترنت) لمكاتب tiyar_local عبر 127.0.0.1:8080 مع مزامنة النتيجة تلقائياً عند عودة الشبكة.
 */
(() => {
    const STORAGE_KEY = 'tiyar_local_sms_config';
    const WEBHOOK_STATUS_KEY = 'tiyar_local_sms_webhooks_linked';
    const DEFAULT_LOCAL_URL = 'http://127.0.0.1:8080';
    const CONFIG_ENDPOINT = '/office/local-sms/config';
    const WEBHOOK_EVENTS = ['sms:sent', 'sms:delivered', 'sms:failed', 'sms:cancelled'];
    const DEFAULT_SMS_TEMPLATE = "عميلنا العزيز،\nمكتب: {office} ({branch})\nتم استلام طردكم: {package}\nيرجى التوجه للفرع للاستلام. شكراً لتعاملكم معنا.";

    let _inflightConfigSync = null;
    let _lastHealth = null;
    let _lastHealthReason = '';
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

    /**
     * ترميز Basic Auth مع تطبيق trim() صارم على اسم المستخدم وكلمة المرور لمنع أخطاء المسافات الخفية.
     */
    function encodeBasicAuth(username, password) {
        const cleanUser = String(username ?? '').trim();
        const cleanPass = String(password ?? '').trim();
        const pair = cleanUser + ':' + cleanPass;
        try {
            return btoa(pair);
        } catch (_) {
            return btoa(unescape(encodeURIComponent(pair)));
        }
    }

    function hasNativeSmsBridge() {
        return Boolean(
            typeof window !== 'undefined' &&
            window.TiyarApp &&
            typeof window.TiyarApp.sendSms === 'function'
        );
    }

    function hasNativeGatewayStatusBridge() {
        return Boolean(
            typeof window !== 'undefined' &&
            window.TiyarApp &&
            typeof window.TiyarApp.getGatewayStatus === 'function'
        );
    }

    function hasNativeWebhookBridge() {
        return Boolean(
            typeof window !== 'undefined' &&
            window.TiyarApp &&
            typeof window.TiyarApp.registerWebhooks === 'function'
        );
    }

    /**
     * استدعاء جسر أندرويد المدمج (window.TiyarApp.sendSms) وإرجاع نتيجة موحّدة.
     */
    function callNativeSendSms({ id = null, phone, message, simNumber = null, withDeliveryReport = true }) {
        try {
            const payload = {
                id: id ? String(id) : null,
                phone: String(phone || '').trim(),
                message: String(message || ''),
                simNumber: (simNumber !== null && simNumber !== undefined && Number(simNumber) > 0)
                    ? Number(simNumber)
                    : null,
                withDeliveryReport: Boolean(withDeliveryReport),
            };
            const rawResult = window.TiyarApp.sendSms(JSON.stringify(payload));
            const parsed = (typeof rawResult === 'string') ? JSON.parse(rawResult) : rawResult;

            if (parsed && parsed.ok === true) {
                return {
                    ok: true,
                    id: parsed.id ? String(parsed.id).trim() : '',
                };
            }

            return {
                ok: false,
                error: (parsed && parsed.error)
                    ? String(parsed.error)
                    : 'تعذر الإرسال عبر بوابة تيار SMS المدمجة في التطبيق.',
            };
        } catch (err) {
            return {
                ok: false,
                error: err?.message ? String(err.message) : 'خطأ في جسر الإرسال المدمج بالتطبيق.',
            };
        }
    }

    async function finalizeLocalSendSuccess(parcelId, providerMessageId) {
        let srvData = null;
        if (typeof navigator === 'undefined' || navigator.onLine !== false) {
            srvData = await reportResultToServer(parcelId, {
                status: 'sent',
                provider_message_id: providerMessageId || null,
            });
        }

        // إذا انقطع الإنترنت لحظة تأكيد النتيجة، نضعها في طابور MursalSync ليتم إبلاغ Laravel تلقائياً عند عودة الشبكة
        if (!srvData) {
            await enqueueDeferredLocalResult(parcelId, providerMessageId || null);
        }

        const finalStatus = srvData?.sms_status || 'sent';
        const finalMsg = srvData?.message || 'تم إرسال الرسالة محلياً عبر تطبيق تيار SMS.';

        await updateParcelInMursalDb(parcelId, {
            sms_status: finalStatus,
            sms_failure_reason: null,
            sms_provider_message_id: providerMessageId || null,
        });

        window.dispatchEvent(new CustomEvent('tiyar-local-sms:parcel-updated', {
            detail: {
                parcel_id: parcelId,
                sms_status: finalStatus,
                sms_failure_reason: null,
                provider_message_id: providerMessageId || null,
                fallback_used: false,
            },
        }));

        return {
            ok: true,
            sms_status: finalStatus,
            fallback_used: false,
            provider_message_id: providerMessageId || null,
            message: finalMsg,
        };
    }

    async function finalizeLocalSendFailure(parcelId, rawError, fallbackToCloud) {
        const srvData = await reportResultToServer(parcelId, {
            status: 'local_failed',
            fallback_to_cloud: Boolean(fallbackToCloud),
            error: String(rawError || 'Local server unreachable').slice(0, 480),
        });

        const fallbackUsed = Boolean(srvData?.fallback_used);
        const smsStatus = srvData?.sms_status || 'failed';
        const ok = Boolean(srvData?.success && fallbackUsed && smsStatus !== 'failed' && smsStatus !== 'failed_balance');
        const msg = srvData?.message || (
            String(rawError || '').includes('401')
                ? 'رفض تطبيق تيار SMS الاتصال (401): تأكد من تطابق اسم المستخدم وكلمة المرور.'
                : 'تطبيق تيار SMS غير مشغّل على هذا الجوال. يرجى فتح التطبيق وتفعيل الخادم المحلي ثم إعادة الإرسال.'
        );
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

    function normalizeDigits(str) {
        const ar = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        const fa = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        return String(str ?? '')
            .replace(/[٠-٩]/g, (d) => ar.indexOf(d))
            .replace(/[۰-۹]/g, (d) => fa.indexOf(d));
    }

    /**
     * تنسيق رقم الجوال اليمني بالصيغة الدولية الموحدة (+967 + آخر 9 أرقام).
     */
    function formatYemeniPhone(phone) {
        const digits = normalizeDigits(phone).replace(/[^0-9]/g, '');
        const lastNine = digits.length >= 9 ? digits.slice(-9) : digits;
        return '+967' + lastNine;
    }

    /**
     * تجهيز نص رسالة وصول الطرد محلياً (أوفلاين) بنفس منطق الباك-إند تماماً.
     */
    function composeLocalSmsBody(parcel = {}, cfg = null) {
        const activeCfg = cfg || getConfig() || {};
        const template = (activeCfg.sms_template && String(activeCfg.sms_template).trim() !== '')
            ? String(activeCfg.sms_template)
            : DEFAULT_SMS_TEMPLATE;

        const officeName = String(activeCfg.office_name ?? '');
        const branchName = String(activeCfg.branch_name ?? '');
        const packageType = String(parcel.package_type ?? parcel.description ?? 'طرد').trim() || 'طرد';
        const receiptNumber = String(parcel.receipt_number ?? '');
        const recipientName = String(parcel.recipient_name ?? parcel.recipientName ?? '');
        const sourceRegion = String(parcel.source_region ?? parcel.sourceRegion ?? '');
        const slotNumber = String(parcel.slot_number ?? parcel.slotNumber ?? '');

        const replacements = {
            '{office}': officeName,
            '{branch}': branchName,
            '{package}': packageType,
            '{receipt}': receiptNumber,
            '{recipient}': recipientName,
            '{region}': sourceRegion,
            '{source_region}': sourceRegion,
            '{slot}': slotNumber,
            '{slot_number}': slotNumber,
        };

        let smsBody = template;
        for (const [token, value] of Object.entries(replacements)) {
            smsBody = smsBody.split(token).join(value);
        }

        return smsBody.split(' ()').join('');
    }

    function fetchWithAbort(url, options = {}, timeoutMs = 4000) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), timeoutMs);
        return fetch(url, {
            ...options,
            signal: controller.signal,
        }).finally(() => clearTimeout(timer));
    }

    function sanitizeConfigObject(data) {
        if (!data || typeof data !== 'object') return null;
        return {
            ...data,
            url: normalizeBaseUrl(data.url),
            username: String(data.username ?? '').trim(),
            password: String(data.password ?? '').trim(),
            sim_number: Number(data.sim_number || 1),
            office_name: String(data.office_name ?? ''),
            branch_name: String(data.branch_name ?? ''),
            sms_template: (data.sms_template && String(data.sms_template).trim() !== '')
                ? String(data.sms_template)
                : DEFAULT_SMS_TEMPLATE,
        };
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
            return sanitizeConfigObject(parsed);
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
        _lastHealthReason = '';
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

    function getLastHealthReason() {
        return _lastHealthReason;
    }

    function emitHealthState(connected, reason = '', status = null) {
        _lastHealth = Boolean(connected);
        _lastHealthReason = connected ? '' : String(reason || '');
        _lastHealthCheckedAt = Date.now();

        window.dispatchEvent(new CustomEvent('tiyar-local-sms:health', {
            detail: {
                connected: _lastHealth,
                reason: _lastHealthReason,
                status,
                checkedAt: _lastHealthCheckedAt,
            },
        }));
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
            if (cachedCfg) {
                checkHealth(1500).catch(() => {});
            }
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

                const rawData = await res.json().catch(() => null);
                if (rawData && rawData.enabled === true && rawData.sms_provider === 'tiyar_local') {
                    const cleanData = sanitizeConfigObject(rawData);
                    try {
                        localStorage.setItem(STORAGE_KEY, JSON.stringify(cleanData));
                    } catch (_) {}

                    window.dispatchEvent(new CustomEvent('tiyar-local-sms:config', {
                        detail: { enabled: true, config: cleanData },
                    }));

                    // فحص صامت غير معطّل لحالة الخادم المحلي على الجوال لتحديث مؤشر الحالة
                    checkHealth(1500).catch(() => {});

                    return cleanData;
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
     * 2. فحص الاتصال بالخادم المحلي لتطبيق «تيار SMS» على نفس الجوال مع Basic Auth ومسارات بديلة وتشخيص السبب.
     */
    async function checkHealth(timeoutMs = 1500) {
        // داخل تطبيق أندرويد المدمج: قراءة حالة البوابة مباشرة من الجسر الأصلي بدون طلب HTTP محلي أو اشتراط بيانات دخول
        if (hasNativeGatewayStatusBridge()) {
            try {
                const rawStatus = window.TiyarApp.getGatewayStatus();
                const parsed = (typeof rawStatus === 'string') ? JSON.parse(rawStatus) : rawStatus;
                if (parsed && typeof parsed.running === 'boolean') {
                    if (parsed.running) {
                        emitHealthState(true, '', 200);
                        return true;
                    }
                    emitHealthState(false, 'بوابة تيار SMS متوقفة — افتح «إعدادات بوابة SMS» لتشغيلها', null);
                    return false;
                }
            } catch (_) {
                // العودة للفحص عبر HTTP إن تعذر قراءة الحالة من الجسر
            }
        }

        const cfg = getConfig();
        if (!cfg) {
            _lastHealth = false;
            _lastHealthReason = '';
            return false;
        }

        const baseUrl = normalizeBaseUrl(cfg.url);
        const authHeader = 'Basic ' + encodeBasicAuth(cfg.username, cfg.password);
        const headers = {
            'Accept': 'application/json',
            'Authorization': authHeader,
        };

        // المسار الأساسي /health، وإذا أعاد 404 نجرّب /messages?limit=1 ثم /
        const probePaths = ['/health', '/messages?limit=1', '/'];
        let lastStatus = null;

        try {
            for (let i = 0; i < probePaths.length; i++) {
                const res = await fetchWithAbort(`${baseUrl}${probePaths[i]}`, {
                    method: 'GET',
                    headers,
                }, timeoutMs);

                lastStatus = res.status;

                if (res.ok || res.status === 200) {
                    emitHealthState(true, '', res.status);
                    return true;
                }

                // تطبيق تيار SMS (SMSGate) قد يرجع 500/503 من /health عند وجود رسائل فاشلة في آخر ساعة (checks["messages:failed"]) رغم أن الخادم المحلي يعمل 100%
                if (res.status === 500 || res.status === 503) {
                    const bodyJson = await res.json().catch(() => null);
                    if (bodyJson && typeof bodyJson === 'object' && ('checks' in bodyJson || 'status' in bodyJson)) {
                        emitHealthState(true, '', res.status);
                        return true;
                    }
                }

                if (res.status === 401 || res.status === 403) {
                    emitHealthState(false, '401 كلمة مرور أو اسم مستخدم خاطئ', res.status);
                    return false;
                }

                // إذا لم يكن 404 نتوقف ولا نكرر على المسارات البديلة
                if (res.status !== 404) {
                    emitHealthState(false, `خطأ HTTP ${res.status}`, res.status);
                    return false;
                }
            }

            emitHealthState(false, `404 المسار غير مدعوم في إصدار التطبيق`, lastStatus || 404);
            return false;
        } catch (err) {
            const isTimeout = err?.name === 'AbortError';
            const reason = isTimeout
                ? 'انتهت المهلة (التطبيق مغلق أو متوقف بالخلفية)'
                : 'التطبيق مغلق أو الخادم المحلي غير مفعّل';
            emitHealthState(false, reason, null);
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
            if (!res.ok && res.status >= 500) {
                return null;
            }
            const data = await res.json().catch(() => null);
            return data;
        } catch (_) {
            return null;
        }
    }

    /**
     * جدولة نتيجة الإرسال المحلي في طابور MursalSync ليتم إبلاغ Laravel بها فور عودة الإنترنت.
     */
    async function enqueueDeferredLocalResult(parcelId, providerMessageId) {
        if (!parcelId || !window.MursalSync || !window.MursalDB) return;
        const idStr = String(parcelId);

        // إذا كان الطرد نفسه أُنشئ أوفلاين (temp-...) ولم يُرفع للسيرفر بعد، نحدّث عنصر الإنشاء في الطابور لمنع الإرسال المزدوج
        if (idStr.startsWith('temp-') && window.MURSAL_STORES?.queue) {
            try {
                await window.MursalDB.open();
                const queue = await window.MursalDB.getAll(window.MURSAL_STORES.queue);
                for (let i = queue.length - 1; i >= 0; i--) {
                    const qItem = queue[i];
                    if (qItem && qItem.payload && qItem.payload._temp_parcel_id === idStr) {
                        await window.MursalDB.put(window.MURSAL_STORES.queue, {
                            ...qItem,
                            payload: {
                                ...qItem.payload,
                                already_sent_locally: true,
                                sms_provider_message_id: providerMessageId || null,
                            },
                        });
                        window.dispatchEvent(new CustomEvent('mursal-queue-updated'));
                        return;
                    }
                }
            } catch (_) {}
            return;
        }

        try {
            await window.MursalSync.enqueue(
                `/office/parcels/${encodeURIComponent(idStr)}/local-sms-result`,
                {
                    status: 'sent',
                    provider_message_id: providerMessageId || null,
                },
                'POST'
            );
            window.dispatchEvent(new CustomEvent('mursal-queue-updated'));
        } catch (_) {}
    }

    /**
     * 3-أ. إرسال محلي خالص 100% أوفلاين (بدون المرور بسيرفر Laravel) لطرد باستخدام قالب المكتب المحفوظ في localStorage.
     * يُستخدم في زر «إعادة SMS» وفي «إرسال سريع» عند انقطاع الإنترنت أو تعذر الوصول للسيرفر.
     */
    async function sendOfflineParcelSms(parcel = {}, cfgOverride = null) {
        const cfg = cfgOverride || getConfig();
        if (!cfg) {
            return {
                ok: false,
                provider_message_id: null,
                to: null,
                sms_body: null,
                message: 'إعدادات تيار SMS غير محفوظة محلياً بعد — يرجى فتح الصفحة بالإنترنت مرة واحدة لمزامنتها.',
            };
        }

        const rawPhone = parcel.recipient_phone || parcel.phone || '';
        const to = formatYemeniPhone(rawPhone);
        const smsBody = composeLocalSmsBody(parcel, cfg);
        const simNumber = Number(parcel.sim_number || cfg.sim_number || 1);

        // داخل تطبيق أندرويد المدمج: الإرسال المباشر عبر window.TiyarApp.sendSms دون طلب HTTP محلي
        if (hasNativeSmsBridge()) {
            const nativeRes = callNativeSendSms({
                id: null,
                phone: to,
                message: smsBody,
                simNumber,
                withDeliveryReport: true,
            });

            if (nativeRes.ok) {
                emitHealthState(true, '', 200);
                return {
                    ok: true,
                    provider_message_id: nativeRes.id || null,
                    to,
                    sms_body: smsBody,
                    message: 'تم إرسال رسالة الـ SMS محلياً من شريحة الجوال بنجاح!',
                };
            }

            emitHealthState(false, nativeRes.error, null);
            return {
                ok: false,
                provider_message_id: null,
                to,
                sms_body: smsBody,
                message: nativeRes.error || 'تعذر الإرسال عبر بوابة تيار SMS المدمجة في التطبيق.',
            };
        }

        const baseUrl = normalizeBaseUrl(cfg.url);

        try {
            const localRes = await fetchWithAbort(
                `${baseUrl}/messages`,
                {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Authorization': 'Basic ' + encodeBasicAuth(cfg.username, cfg.password),
                    },
                    body: JSON.stringify({
                        phoneNumbers: [to],
                        textMessage: { text: smsBody },
                        simNumber,
                        withDeliveryReport: true,
                    }),
                },
                4000
            );

            if (localRes.status === 401 || localRes.status === 403) {
                emitHealthState(false, '401 كلمة مرور أو اسم مستخدم خاطئ', localRes.status);
                return {
                    ok: false,
                    provider_message_id: null,
                    to,
                    sms_body: smsBody,
                    message: 'رفض تطبيق تيار SMS الطلب (401): تأكد من تطابق اسم المستخدم وكلمة المرور.',
                };
            }

            const localData = await localRes.json().catch(() => ({}));
            const providerMessageId = localData?.id ? String(localData.id).trim() : '';

            if ((localRes.status === 200 || localRes.status === 202) && providerMessageId !== '') {
                emitHealthState(true, '', localRes.status);
                return {
                    ok: true,
                    provider_message_id: providerMessageId,
                    to,
                    sms_body: smsBody,
                    message: 'تم إرسال رسالة الـ SMS محلياً من شريحة الجوال بنجاح!',
                };
            }

            const errDetail = localData?.message || localData?.error || `HTTP ${localRes.status}`;
            emitHealthState(false, `خطأ HTTP ${localRes.status}`, localRes.status);
            return {
                ok: false,
                provider_message_id: null,
                to,
                sms_body: smsBody,
                message: `تعذر الإرسال عبر تطبيق تيار SMS (${errDetail}).`,
            };
        } catch (err) {
            const isTimeout = err?.name === 'AbortError';
            emitHealthState(
                false,
                isTimeout ? 'انتهت المهلة (التطبيق مغلق أو متوقف بالخلفية)' : 'التطبيق مغلق أو الخادم المحلي غير مفعّل',
                null
            );
            return {
                ok: false,
                provider_message_id: null,
                to,
                sms_body: smsBody,
                message: 'تطبيق تيار SMS غير مشغّل على هذا الجوال. يرجى فتح التطبيق وتفعيل الخادم المحلي ثم إعادة الإرسال.',
            };
        }
    }

    /**
     * 3-ب. إرسال رسالة SMS محلية واحدة (القادمة من رد السيرفر) وإبلاغ Laravel بالنتيجة (أو جدولتها إذا انقطع الإنترنت).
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

        // داخل تطبيق أندرويد المدمج: الإرسال المباشر عبر window.TiyarApp.sendSms مع نفس عقد التأكيد والبديل السحابي
        if (hasNativeSmsBridge()) {
            const nativeSim = Number(item.sim_number || cfg?.sim_number || 1) || null;
            const nativeRes = callNativeSendSms({
                id: null,
                phone: String(item.to || '').trim(),
                message: String(item.message || ''),
                simNumber: nativeSim,
                withDeliveryReport: true,
            });

            if (nativeRes.ok) {
                emitHealthState(true, '', 200);
                return finalizeLocalSendSuccess(parcelId, nativeRes.id || null);
            }

            emitHealthState(false, nativeRes.error, null);
            return finalizeLocalSendFailure(
                parcelId,
                nativeRes.error,
                cfg ? Boolean(cfg.has_cloud_fallback) : true
            );
        }

        // إذا لم تتوفر إعدادات محلية صالحة على المتصفح، نبلغ Laravel لتشغيل الخطة الاحتياطية إن وُجدت
        if (!cfg) {
            return finalizeLocalSendFailure(
                parcelId,
                'إعدادات تطبيق تيار SMS المحلي غير متوفرة على هذا المتصفح.',
                true
            );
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

            if (localRes.status === 401 || localRes.status === 403) {
                emitHealthState(false, '401 كلمة مرور أو اسم مستخدم خاطئ', localRes.status);
                throw new Error('401 كلمة مرور أو اسم مستخدم تيار SMS غير مطابق');
            }

            const localData = await localRes.json().catch(() => ({}));
            const providerMessageId = localData?.id ? String(localData.id).trim() : '';

            if ((localRes.status === 200 || localRes.status === 202) && providerMessageId !== '') {
                emitHealthState(true, '', localRes.status);
                return finalizeLocalSendSuccess(parcelId, providerMessageId);
            }

            const httpErrText = localData?.message || localData?.error || `HTTP ${localRes.status}`;
            emitHealthState(false, `خطأ HTTP ${localRes.status}`, localRes.status);
            throw new Error(`رفض الخادم المحلي الطلب (${httpErrText})`);
        } catch (err) {
            if (_lastHealth !== false || !_lastHealthReason) {
                const isTimeout = err?.name === 'AbortError';
                emitHealthState(
                    false,
                    isTimeout ? 'انتهت المهلة (التطبيق مغلق أو متوقف بالخلفية)' : 'التطبيق مغلق أو الخادم المحلي غير مفعّل',
                    null
                );
            }

            const rawError = err?.message || String(err || 'Local server unreachable');
            return finalizeLocalSendFailure(parcelId, rawError, Boolean(cfg.has_cloud_fallback));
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
    async function registerWebhooks(overrides = {}) {
        const cfg = ((typeof navigator === 'undefined' || navigator.onLine !== false)
            ? await syncConfig({ force: true })
            : null) || getConfig();

        const useNativeBridge = hasNativeWebhookBridge();
        const targetWebhookUrl = String(
            cfg?.webhook_url || (useNativeBridge ? overrides?.webhook_url : '') || ''
        ).trim();
        const secret = String(
            cfg?.webhook_secret || (useNativeBridge ? overrides?.webhook_secret : '') || ''
        ).trim();

        // داخل تطبيق أندرويد المدمج: تسجيل الـ Webhooks عبر الجسر الأصلي دون الحاجة لاسم المستخدم أو كلمة المرور
        if (useNativeBridge) {
            if (!targetWebhookUrl) {
                return {
                    ok: false,
                    message: 'بوابة تيار SMS المحلية غير مفعّلة لهذا المكتب.',
                };
            }

            try {
                const raw = window.TiyarApp.registerWebhooks(JSON.stringify({
                    url: targetWebhookUrl,
                    secret,
                    events: WEBHOOK_EVENTS,
                }));
                const parsed = (typeof raw === 'string') ? JSON.parse(raw) : raw;

                if (parsed && parsed.ok === true) {
                    const registeredCount = Array.isArray(parsed.registered)
                        ? parsed.registered.length
                        : (typeof parsed.registered === 'number' && Number.isFinite(parsed.registered)
                            ? parsed.registered
                            : WEBHOOK_EVENTS.length);

                    emitHealthState(true, '', 200);
                    markWebhooksLinked(targetWebhookUrl);

                    return {
                        ok: true,
                        createdCount: registeredCount,
                        skippedCount: 0,
                        registered: parsed.registered ?? registeredCount,
                        signingKeyApplied: true,
                        manualSecretRequired: false,
                        webhookSecret: secret,
                        webhookUrl: targetWebhookUrl,
                        message: `تم ربط تقارير التسليم (${registeredCount} أحداث) عبر تطبيق تيار SMS بنجاح!`,
                    };
                }

                return {
                    ok: false,
                    message: (parsed && parsed.error)
                        ? String(parsed.error)
                        : 'تعذر ربط تقارير التسليم عبر بوابة تيار SMS المدمجة في التطبيق.',
                };
            } catch (err) {
                return {
                    ok: false,
                    message: err?.message
                        ? String(err.message)
                        : 'تعذر استدعاء جسر ربط تقارير التسليم داخل التطبيق.',
                };
            }
        }

        if (!cfg || !targetWebhookUrl) {
            return {
                ok: false,
                message: 'بوابة تيار SMS المحلية غير مفعّلة لهذا المكتب.',
            };
        }

        const baseUrl = normalizeBaseUrl(cfg.url);
        const authHeader = 'Basic ' + encodeBasicAuth(cfg.username, cfg.password);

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
                emitHealthState(false, '401 كلمة مرور أو اسم مستخدم خاطئ', getRes.status);
                return {
                    ok: false,
                    message: 'بيانات الدخول (اسم المستخدم أو كلمة المرور) في إعدادات المكتب غير مطابقة لتطبيق تيار SMS.',
                };
            }

            if (!getRes.ok) {
                emitHealthState(false, `خطأ HTTP ${getRes.status}`, getRes.status);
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
            emitHealthState(false, 'التطبيق مغلق أو الخادم المحلي غير مفعّل', null);
            return {
                ok: false,
                message: 'تعذر الاتصال بتطبيق تيار SMS على هذا الجوال. تأكد من فتح التطبيق وتشغيل الخادم المحلي (Local Server).',
            };
        }

        emitHealthState(true, '', 200);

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
        getLastHealthReason,
        areWebhooksMarkedLinked,
        formatYemeniPhone,
        composeLocalSmsBody,
        checkHealth,
        sendOfflineParcelSms,
        enqueueDeferredLocalResult,
        dispatchLocalSms,
        dispatchLocalSmsQueue,
        registerWebhooks,
    };
})();
