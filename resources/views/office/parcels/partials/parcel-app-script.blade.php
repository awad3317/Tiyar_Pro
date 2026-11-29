<script>
    (() => {
        /* ------------------------------------------------------------------
         | 1. الإعدادات والمسارات الخاصة بموديول الطرود
         * ----------------------------------------------------------------*/
        const ROUTES = {
            list: @json(route('office.api.parcels')),
            sync: @json(route('office.api.parcels.sync')),
            updateParcel: (id) => `{{ url('/office/api/parcels') }}/${id}`,
            login: @json(route('office.login')),
            resendSms: (id) => `{{ url('/office/api/parcels') }}/${id}/resend-sms`,
            markManualSms: (id) => `{{ url('/office/api/parcels') }}/${id}/mark-manual-sms`,
            resendWhatsapp: (id) => `{{ url('/office/api/parcels') }}/${id}/resend-whatsapp`,
            quickSendSms: @json(route('office.parcels.quick_send_sms')),
            quickSendSingle: @json(route('office.parcels.quick_send_single')),
            smsGatewayStatus: @json(route('office.sms_gateway.status')),
            smsGatewayConfirmRecharge: @json(route('office.sms_gateway.confirm_recharge')),
        };

        // القواعد مستوردة من الباك إند مباشرة
        const STATUS_LABELS = @json(\App\Enums\ParcelStatus::labels());
        const TRANSITIONS = @json(\App\Enums\ParcelStatus::transitionMap());

        const STATUS_BADGES = {
            in_office: 'bg-amber-100 text-amber-800 lg:dark:bg-amber-500/15 lg:dark:text-amber-400',
            delivered: 'bg-emerald-100 text-emerald-800 lg:dark:bg-emerald-500/15 lg:dark:text-emerald-400',
            returned: 'bg-rose-100 text-rose-800 lg:dark:bg-rose-500/15 lg:dark:text-rose-400',
        };

        const ACTIONS = {
            delivered: {
                label: () => 'تسليم',
                icon: 'check_circle',
                classes: 'flex-1 bg-emerald-600 text-white',
            },
            in_office: {
                label: () => 'إرجاع للمكتب',
                icon: 'undo',
                classes: 'flex-1 border border-amber-300 text-amber-700 bg-amber-50 lg:dark:bg-amber-500/15 lg:dark:text-amber-300 lg:dark:border-amber-500/30',
            },
            returned: {
                label: (p) => 'إرجاع إلى ' + (p.source_office_name || 'المكتب المرسل'),
                icon: 'assignment_return',
                classes: 'border border-rose-200 text-rose-600 lg:dark:border-rose-500/30 lg:dark:text-rose-400 lg:dark:bg-rose-500/10',
            },
        };

        const FILTERS = [
            { key: 'all', label: 'الكل' },
            ...Object.entries(STATUS_LABELS).map(([key, label]) => ({ key, label })),
        ];

        const dateFormatter = new Intl.DateTimeFormat('ar-u-nu-latn', { dateStyle: 'medium', timeStyle: 'short' });

        /* ------------------------------------------------------------------
         | 2. طلبات الشبكة المباشرة الخاصة بالطرود
         * ----------------------------------------------------------------*/
        const ParcelApi = {
            get csrfToken() {
                return document.querySelector('meta[name="csrf-token"]')?.content;
            },

            async fetchParcels() {
                const res = await fetch(ROUTES.list, { headers: { Accept: 'application/json' } });
                if (res.status === 401 || res.status === 419) {
                    const err = new Error('AUTH_EXPIRED');
                    err.status = res.status;
                    throw err;
                }
                if (!res.ok) throw new Error(`Fetch parcels failed (${res.status})`);
                return res.json();
            },

            async updateParcel(parcelId, payload) {
                const res = await fetch(ROUTES.updateParcel(parcelId), {
                    method: 'PUT',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken,
                    },
                    body: JSON.stringify(payload),
                });
                const data = await res.json().catch(() => ({}));
                if (res.status === 401 || res.status === 419) {
                    const err = new Error('AUTH_EXPIRED');
                    err.status = res.status;
                    throw err;
                }
                if (!res.ok) {
                    const err = new Error(data.message || `تعذر حفظ التعديلات (رمز: ${res.status})`);
                    err.status = res.status;
                    err.data = data;
                    throw err;
                }
                return data;
            },

            async resendSms(parcelId) {
                const res = await fetch(ROUTES.resendSms(parcelId), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken,
                    },
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok) {
                    const err = new Error(data.message || `تعذر الإرسال (رمز: ${res.status})`);
                    err.data = data;
                    err.status = res.status;
                    throw err;
                }
                return data;
            },

            async getSmsGatewayStatus() {
                const res = await fetch(ROUTES.smsGatewayStatus, {
                    headers: { 'Accept': 'application/json' },
                });
                if (!res.ok) throw new Error(`Status check failed (${res.status})`);
                return res.json();
            },

            async confirmSmsRecharge() {
                const res = await fetch(ROUTES.smsGatewayConfirmRecharge, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken,
                    },
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok) {
                    throw new Error(data.message || `تعذر تأكيد الشحن (${res.status})`);
                }
                return data;
            },

            async resendWhatsapp(parcelId) {
                const controller = new AbortController();
                const timer = setTimeout(() => controller.abort(), 7500);
                try {
                    const res = await fetch(ROUTES.resendWhatsapp(parcelId), {
                        method: 'POST',
                        signal: controller.signal,
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': this.csrfToken,
                        },
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok) {
                        const err = new Error(data.message || `تعذر إرسال الواتساب (رمز: ${res.status})`);
                        err.status = res.status;
                        err.offline = Boolean(data.offline);
                        throw err;
                    }
                    return data;
                } finally {
                    clearTimeout(timer);
                }
            },

            async quickSendSms(items) {
                const res = await fetch(ROUTES.quickSendSms, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken,
                    },
                    body: JSON.stringify({ items }),
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok) {
                    throw new Error(data.message || `تعذر إرسال الدفعة (رمز: ${res.status})`);
                }
                if (Array.isArray(data.local_sms_queue) && data.local_sms_queue.length > 0 && window.TiyarLocalSms) {
                    data.local_sms_summary = await window.TiyarLocalSms.dispatchLocalSmsQueue(data.local_sms_queue);
                }
                return data;
            },

            async quickSendSingle(phone, description, channel = 'whatsapp', recipientName = null, codAmount = null, sourceRegion = null, slotNumber = null) {
                const res = await fetch(ROUTES.quickSendSingle, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken,
                    },
                    body: JSON.stringify({
                        phone,
                        description,
                        channel,
                        recipient_name: recipientName || null,
                        cod_amount: (codAmount && codAmount > 0) ? codAmount : null,
                        source_region: sourceRegion || null,
                        slot_number: slotNumber || null
                    }),
                });
                const data = await res.json().catch(() => ({}));
                if (res.status === 401 || res.status === 419) {
                    const err = new Error('AUTH_EXPIRED');
                    err.status = res.status;
                    throw err;
                }
                if (!res.ok) {
                    throw new Error(data.message || `تعذر الإرسال (رمز: ${res.status})`);
                }
                return data;
            },
        };

        /* ------------------------------------------------------------------
         | 3. مكوّن Alpine لصفحة الطرود
         * ----------------------------------------------------------------*/
        window.parcelApp = () => ({
            ...officeShell(),

            parcels: [],
            syncQueue: [],
            search: new URLSearchParams(window.location.search).get('q') || '',
            filter: 'all',
            filters: FILTERS,
            desktopView: localStorage.getItem('mursal_incoming_desktop_view') === 'cards' ? 'cards' : 'table',
            isDesktopViewport: window.matchMedia ? window.matchMedia('(min-width: 1024px)').matches : (window.innerWidth >= 1024),
            isLoading: true,
            clientReady: false,
            isSyncing: false,

            // إعدادات العرض التدريجي الذكي في الشاشة (Capped DOM Rendering)
            pageSize: 25,
            prefetchBeforeEnd: 5, // عند الوصول للطرد 20 (قبل نهاية الـ 25 بـ 5 طرود) يتم جلب الـ 25 التالية تلقائياً
            visibleLimit: 25,
            _scrollObserver: null,

            // كاش محسوب في دورة واحدة لعدادات التبويبات وحالة الانتظار (O(1) Lookup)
            statusCounts: { all: 0, in_office: 0, delivered: 0, returned: 0 },
            pendingIdsMap: {},

            // قائمة الإرسال التدريجي الحية
            streamingQueue: [],
            streamingIdCounter: 0,

            normalizeText(str) {
                if (!str) return '';
                const arabicDigits = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
                const persianDigits = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
                let normalized = String(str)
                    .replace(/[٠-٩]/g, d => arabicDigits.indexOf(d))
                    .replace(/[۰-۹]/g, d => persianDigits.indexOf(d))
                    .replace(/[\u200B-\u200D\uFEFF\u200E\u200F]/g, '');
                return normalized;
            },

            get detectedParcelsCount() {
                const text = this.normalizeText(this.quickSms?.rawText || '');
                return (text.match(/(7[01378]\d{7})/g) || []).length;
            },

            handleTextInput(event) {
                if (event && event.target && event.target.value !== undefined) {
                    this.quickSms.rawText = event.target.value;
                }
                const raw = this.quickSms?.rawText || '';
                const matches = [...this.normalizeText(raw).matchAll(/(7[01378]\d{7})/g)];
                if (matches.length > 15) {
                    const cutoffIndex = matches[15].index;
                    this.quickSms.rawText = raw.substring(0, cutoffIndex).trimEnd();
                    if (event && event.target) {
                        event.target.value = this.quickSms.rawText;
                    }
                    this.showFeedback('تم الوصول للحد الأقصى (15 طرداً) لكل إرسالية. يرجى إرسال الباقي في كشف منفصل.', true);
                }
            },

            // تتبع حالة رسائل SMS و WhatsApp بشكل مستقل غير معطّل لبقية الطرود
            sendingSmsId: null,
            sendingWhatsappId: null,
            sendingWhatsappIds: {},
            _waDirectFallbackUntil: 0,
            _actionsCache: {},

            // حالة بوابة الرسائل SMS ورصيد الشريحة
            smsGateway: {
                outOfBalance: false,
                failedTodayCount: 0,
                showDialog: false,
                bannerDismissed: false,
                isRecharging: false,
                data: null,
            },
            _smsCheckTimer: null,

            // مودال تأكيد الإرجاع للمكتب المرسل
            returnModal: {
                open: false,
                parcel: null,
            },

            // مودال تأكيد إلغاء التسليم (إرجاع للمكتب الحالي)
            undoDeliveryModal: {
                open: false,
                parcel: null,
            },

            // مودال تأكيد التسليم
            deliveryModal: {
                open: false,
                parcel: null,
            },

            // مودال تعديل بيانات الطرد (في المكتب فقط)
            editModal: {
                open: false,
                submitting: false,
                error: '',
                parcel: null,
                form: {
                    package_type: '',
                    receipt_number: '',
                    recipient_name: '',
                    recipient_phone: '',
                    cod_amount: '',
                    source_region: '',
                    slot_number: '',
                },
            },

            async init() {
                if (window.matchMedia) {
                    const mq = window.matchMedia('(min-width: 1024px)');
                    const syncMq = (e) => {
                        this.isDesktopViewport = Boolean(e.matches);
                        this.$nextTick(() => this.refreshScrollObserver());
                    };
                    if (typeof mq.addEventListener === 'function') {
                        mq.addEventListener('change', syncMq);
                    } else if (typeof mq.addListener === 'function') {
                        mq.addListener(syncMq);
                    }
                }

                try {
                    // 1. فتح قاعدة البيانات الموحدة بإصدارها الأحدث
                    await window.MursalDB.open();

                    // 2. إعادة ضبط نافذة العرض عند الكتابة في البحث لنتائج فورية
                    this.$watch('search', () => {
                        this.resetVisibleWindow();
                    });

                    // مراقبة أي تغير في الطابور أو الطرود لتحديث الكاش بدورة واحدة فقط
                    this.$watch('syncQueue', () => {
                        this.recomputePendingIds();
                    });
                    this.$watch('parcels', () => {
                        this.recomputeStatusCounts();
                    });

                    // 3. تهيئة المراقب الذكي لتحميل الـ 25 طرد التالية عند الوصول للطرد 20
                    this.initInfiniteScroll();

                    // 4. مراقبة الاتصال وبدء المزامنة فور عودة الشبكة
                    this.watchConnection(() => this.syncData());

                    // 5. تحميل البيانات المخزنة محلياً للعرض الفوري
                    await this.loadLocal();
                } finally {
                    this.clientReady = true;
                    if (!this.isOnline || this.parcels.length > 0) {
                        this.isLoading = false;
                    }
                }

                // مزامنة إعدادات بوابة «تيار SMS» المحلية والاستماع لتحديثات الإرسال المحلي اللحظية
                if (window.TiyarLocalSms) {
                    window.TiyarLocalSms.syncConfig().catch(() => {});
                }

                window.addEventListener('tiyar-local-sms:parcel-updated', (ev) => {
                    const d = ev.detail || {};
                    if (!d.parcel_id) return;
                    let touched = false;
                    const nextList = this.parcels.map((p) => {
                        if (String(p.id) === String(d.parcel_id)) {
                            touched = true;
                            return {
                                ...p,
                                sms_status: d.sms_status || p.sms_status,
                                sms_failure_reason: d.sms_failure_reason ?? null,
                                sms_provider_message_id: d.provider_message_id || p.sms_provider_message_id || null,
                            };
                        }
                        return p;
                    });
                    if (touched) {
                        this.parcels = this.sortParcels(nextList);
                    }
                });

                // 6. مزامنة البيانات وتحديث القائمة في حال توفر اتصال
                if (this.isOnline) {
                    if (this.parcels.length === 0) {
                        try {
                            await this.syncData();
                        } finally {
                            this.isLoading = false;
                        }
                    } else {
                        this.syncData();
                    }
                    this.checkSmsGatewayStatus();
                } else {
                    this.isLoading = false;
                }

                // 7. الاستماع لأمر الـ Service Worker للمزامنة بالخلفية
                if ('serviceWorker' in navigator) {
                    navigator.serviceWorker.addEventListener('message', (event) => {
                        if (event.data?.type === 'TRIGGER_SYNC') {
                            this.syncData();
                        }
                    });
                }
            },

            // ---------- العرض التدريجي الذكي (Capped DOM Rendering) ----------

            initInfiniteScroll() {
                if ('IntersectionObserver' in window) {
                    this._scrollObserver = new IntersectionObserver((entries) => {
                        if (entries.some((entry) => entry.isIntersecting)) {
                            this.loadMoreParcels();
                        }
                    }, {
                        root: null,
                        rootMargin: '0px 0px 450px 0px',
                        threshold: 0,
                    });
                }

                // مستمع تمرير خفيف كطبقة أمان إضافية لجميع متصفحات الجوال والكمبيوتر
                const onScrollCheck = () => {
                    if (!this.hasMoreParcels) return;
                    const container = this.$refs?.parcelsContainer;
                    if (container) {
                        const itemSelector = (window.innerWidth >= 1024 && this.desktopView === 'table')
                            ? 'tr[data-incoming-row]'
                            : 'article';
                        const cards = container.querySelectorAll(itemSelector);
                        const triggerIndex = Math.max(0, cards.length - (this.prefetchBeforeEnd + 1));
                        const triggerCard = cards[triggerIndex];
                        if (triggerCard) {
                            const rect = triggerCard.getBoundingClientRect();
                            if (rect.top <= window.innerHeight + 150) {
                                this.loadMoreParcels();
                                return;
                            }
                        }
                    }
                    if ((window.innerHeight + window.scrollY) >= (document.documentElement.scrollHeight - 650)) {
                        this.loadMoreParcels();
                    }
                };

                window.addEventListener('scroll', onScrollCheck, { passive: true });
                this.$nextTick(() => this.refreshScrollObserver());
            },

            refreshScrollObserver() {
                if (!this._scrollObserver) return;
                this._scrollObserver.disconnect();

                if (!this.hasMoreParcels) return;

                const container = this.$refs?.parcelsContainer;
                if (container) {
                    const itemSelector = (window.innerWidth >= 1024 && this.desktopView === 'table')
                        ? 'tr[data-incoming-row]'
                        : 'article';
                    const cards = container.querySelectorAll(itemSelector);
                    if (cards.length > 0) {
                        // مراقبة الطرد رقم 20 (أي قبل نهاية الدفعة الحالية بـ 5 طرود)
                        const triggerIndex = Math.max(0, cards.length - (this.prefetchBeforeEnd + 1));
                        const triggerCard = cards[triggerIndex];
                        if (triggerCard) {
                            this._scrollObserver.observe(triggerCard);
                        }
                    }
                }

                if (this.$refs?.loadMoreSentinel) {
                    this._scrollObserver.observe(this.$refs.loadMoreSentinel);
                }
            },

            setDesktopView(mode) {
                const next = mode === 'cards' ? 'cards' : 'table';
                this.desktopView = next;
                document.documentElement.setAttribute('data-desktop-view', next);
                try {
                    localStorage.setItem('mursal_incoming_desktop_view', next);
                } catch (_) {}
                this.$nextTick(() => this.refreshScrollObserver());
            },

            loadMoreParcels() {
                const total = this.filteredParcels.length;
                if (this.visibleLimit >= total) return;

                this.visibleLimit = Math.min(this.visibleLimit + this.pageSize, total);
                this.$nextTick(() => this.refreshScrollObserver());
            },

            setFilter(filterKey) {
                if (this.filter === filterKey) return;
                this.filter = filterKey;
                this.resetVisibleWindow();
            },

            resetVisibleWindow() {
                this.visibleLimit = this.pageSize;
                if (window.scrollY > 180) {
                    window.scrollTo({ top: 0, behavior: 'instant' });
                }
                this.$nextTick(() => this.refreshScrollObserver());
            },

            // ---------- إدارة مودال الإرجاع ----------

            openReturnModal(parcel) {
                this.returnModal.parcel = parcel;
                this.returnModal.open = true;
            },

            closeReturnModal() {
                this.returnModal.open = false;
                this.returnModal.parcel = null;
            },

            async confirmReturn() {
                const parcel = this.returnModal.parcel;
                if (!parcel) return;

                this.closeReturnModal();
                await this.executeStatusChange(parcel, 'returned');
            },

            // ---------- إدارة مودال إلغاء التسليم ----------

            openUndoDeliveryModal(parcel) {
                this.undoDeliveryModal.parcel = parcel;
                this.undoDeliveryModal.open = true;
            },

            closeUndoDeliveryModal() {
                this.undoDeliveryModal.open = false;
                this.undoDeliveryModal.parcel = null;
            },

            async confirmUndoDelivery() {
                const parcel = this.undoDeliveryModal.parcel;
                if (!parcel) return;

                this.closeUndoDeliveryModal();
                await this.executeStatusChange(parcel, 'in_office');
            },

            // ---------- إدارة مودال تأكيد التسليم ----------

            openDeliveryModal(parcel) {
                this.deliveryModal.parcel = parcel;
                this.deliveryModal.open = true;
            },

            closeDeliveryModal() {
                this.deliveryModal.open = false;
                this.deliveryModal.parcel = null;
            },

            async confirmDelivery() {
                const parcel = this.deliveryModal.parcel;
                if (!parcel) return;

                this.closeDeliveryModal();
                await this.executeStatusChange(parcel, 'delivered');
            },

            // ---------- إدارة مودال تعديل بيانات الطرد (في المكتب فقط) ----------

            openEditModal(parcel) {
                if (!parcel || parcel.status !== 'in_office') {
                    this.showFeedback('يمكن تعديل الطرد فقط عندما تكون حالته «في المكتب».', true);
                    return;
                }
                if (parcel.is_local_temp || String(parcel.id || '').startsWith('temp-')) {
                    this.showFeedback('هذا الطرد بانتظار المزامنة؛ يرجى المزامنة مع السيرفر أولاً قبل تعديله.', true);
                    return;
                }

                this.editModal.parcel = parcel;
                this.editModal.error = '';
                this.editModal.submitting = false;
                this.editModal.form = {
                    package_type: parcel.package_type || '',
                    receipt_number: parcel.receipt_number || '',
                    recipient_name: parcel.recipient_name || '',
                    recipient_phone: parcel.recipient_phone || '',
                    cod_amount: (parcel.cod_amount !== null && parcel.cod_amount !== undefined && Number(parcel.cod_amount) > 0) ? String(parcel.cod_amount) : '',
                    source_region: parcel.source_region || '',
                    slot_number: parcel.slot_number || '',
                };
                this.editModal.open = true;
            },

            closeEditModal() {
                if (this.editModal.submitting) return;
                this.editModal.open = false;
                this.editModal.parcel = null;
                this.editModal.error = '';
            },

            async submitEditParcel() {
                const parcel = this.editModal.parcel;
                if (!parcel || this.editModal.submitting) return;

                if (parcel.status !== 'in_office') {
                    this.editModal.error = 'لا يمكن تعديل الطرد إلا عندما تكون حالته «في المكتب» فقط.';
                    return;
                }

                const cleanPackage = String(this.editModal.form.package_type || '').trim();
                if (!cleanPackage) {
                    this.editModal.error = 'يرجى إدخال نوع الطرد.';
                    return;
                }

                let cleanPhone = this.normalizeText(this.editModal.form.recipient_phone || '').replace(/[^\d]/g, '');
                if (cleanPhone.startsWith('00967')) cleanPhone = cleanPhone.slice(5);
                else if (cleanPhone.startsWith('967') && cleanPhone.length === 12) cleanPhone = cleanPhone.slice(3);
                else if (cleanPhone.startsWith('0') && cleanPhone.length === 10) cleanPhone = cleanPhone.slice(1);

                if (!/^7[01378]\d{7}$/.test(cleanPhone)) {
                    this.editModal.error = 'رقم هاتف المستلم غير صالح. يجب أن يبدأ بـ 7 ويتكون من 9 أرقام.';
                    return;
                }

                const cleanReceipt = this.normalizeText(this.editModal.form.receipt_number || '').trim();
                const cleanName = String(this.editModal.form.recipient_name || '').trim();
                const cleanRegion = String(this.editModal.form.source_region || '').trim();
                const cleanSlot = this.normalizeText(this.editModal.form.slot_number || '').trim();
                const rawCod = this.normalizeText(this.editModal.form.cod_amount ?? '').trim();
                const codVal = rawCod !== '' && !isNaN(Number(rawCod)) && Number(rawCod) > 0 ? Number(rawCod) : null;

                const payload = {
                    package_type: cleanPackage,
                    receipt_number: cleanReceipt || null,
                    recipient_name: cleanName || null,
                    recipient_phone: cleanPhone,
                    cod_amount: codVal,
                    source_region: cleanRegion || null,
                    slot_number: cleanSlot || null,
                };

                this.editModal.error = '';
                this.editModal.submitting = true;

                const applyLocalUpdate = async (updatedFields, enqueueOffline = false) => {
                    const updatedParcel = { ...parcel, ...updatedFields };
                    this.parcels = this.parcels.map((p) => (p.id === parcel.id ? updatedParcel : p));
                    if (window.MursalDB) {
                        await window.MursalDB.put(window.MURSAL_STORES.parcels, updatedParcel).catch(() => {});
                    }
                    if (enqueueOffline && window.MursalSync) {
                        await window.MursalSync.enqueue(ROUTES.updateParcel(parcel.id), payload, 'PUT');
                        this.syncQueue = await window.MursalDB.getAll(window.MURSAL_STORES.queue);
                        this.recomputePendingIds();
                    }
                };

                try {
                    if (!this.isOnline) {
                        await applyLocalUpdate(payload, true);
                        this.editModal.submitting = false;
                        this.closeEditModal();
                        this.showFeedback('تم حفظ التعديل محلياً — ستتم المزامنة تلقائياً عند توفر الإنترنت.', false);
                        return;
                    }

                    const res = await ParcelApi.updateParcel(parcel.id, payload);
                    const serverParcel = res?.parcel || payload;
                    await applyLocalUpdate(serverParcel, false);
                    this.editModal.submitting = false;
                    this.closeEditModal();
                    this.showFeedback(res?.message || 'تم تعديل بيانات الطرد بنجاح.', false);
                } catch (err) {
                    if (err.message === 'AUTH_EXPIRED') {
                        this.editModal.submitting = false;
                        this.closeEditModal();
                        this.handleSessionExpired();
                        return;
                    }
                    if (!err.status) {
                        await applyLocalUpdate(payload, true);
                        this.editModal.submitting = false;
                        this.closeEditModal();
                        this.showFeedback('تعذر الاتصال بالخادم، تم حفظ التعديل محلياً للمزامنة التلقائية.', false);
                        return;
                    }
                    this.editModal.error = err.message || 'تعذر حفظ التعديلات.';
                    this.editModal.submitting = false;
                }
            },

            // ---------- إرسال رسائل SMS ----------

            async resendSms(parcel) {
                if (this.sendingSmsId) return;

                const isLocalSmsMode = Boolean(window.TiyarLocalSms && window.TiyarLocalSms.isEnabled());

                // لمكاتب httpSMS السحابية فقط: يتطلب الإرسال اتصالاً نشطاً بالإنترنت
                if (!isLocalSmsMode) {
                    if (typeof window.requireOnlineAction === 'function') {
                        if (!window.requireOnlineAction('يتطلب إرسال الـ SMS اتصالاً نشطاً بالإنترنت.')) return;
                    } else if (!this.isOnline) {
                        this.showFeedback('يتطلب إرسال الـ SMS اتصالاً نشطاً بالإنترنت.', true);
                        return;
                    }
                }

                // مسار الإرسال المحلي المباشر 100% أوفلاين (بدون المرور بـ Laravel) لمكاتب tiyar_local
                const sendResendOfflineLocally = async () => {
                    const directRes = await window.TiyarLocalSms.sendOfflineParcelSms(parcel);
                    if (directRes.ok) {
                        parcel.sms_status = 'sent';
                        parcel.sms_failure_reason = null;
                        if (directRes.provider_message_id) {
                            parcel.sms_provider_message_id = directRes.provider_message_id;
                        }
                        if (window.MursalDB) {
                            await window.MursalDB.put(window.MURSAL_STORES.parcels, parcel).catch(() => {});
                        }
                        await window.TiyarLocalSms.enqueueDeferredLocalResult(parcel.id, directRes.provider_message_id);
                        if (window.MursalDB) {
                            this.syncQueue = await window.MursalDB.getAll(window.MURSAL_STORES.queue);
                            this.recomputePendingIds();
                        }
                        this.parcels = this.sortParcels(this.parcels);
                        this.showFeedback(directRes.message || 'تم إرسال رسالة الـ SMS محلياً من شريحة الجوال بنجاح!', false);
                    } else {
                        parcel.sms_status = 'failed';
                        parcel.sms_failure_reason = directRes.message || 'تعذر الإرسال المحلي عبر تطبيق تيار SMS.';
                        if (window.MursalDB) {
                            await window.MursalDB.put(window.MURSAL_STORES.parcels, parcel).catch(() => {});
                        }
                        this.parcels = this.sortParcels(this.parcels);
                        this.showFeedback(directRes.message || 'تعذر إرسال رسالة الـ SMS محلياً.', true);
                    }
                };

                this.sendingSmsId = parcel.id;
                try {
                    // إذا كان الإنترنت مقطوعاً أو الطرد مؤقتاً أوفلاين والمكتب على tiyar_local، نرسل فوراً عبر 127.0.0.1:8080
                    if (isLocalSmsMode && (!navigator.onLine || !this.isOnline || String(parcel.id || '').startsWith('temp-'))) {
                        await sendResendOfflineLocally();
                        return;
                    }

                    const response = await ParcelApi.resendSms(parcel.id);

                    // إذا كان المكتب مفعّلاً على بوابة «تيار SMS» المحلية، ننفذ الإرسال المحلي ونحدّث الحالة فوراً حسب النتيجة الفعلية
                    if (response && response.local_sms?.required && window.TiyarLocalSms) {
                        parcel.sms_status = 'pending';
                        parcel.sms_failure_reason = null;
                        const localRes = await window.TiyarLocalSms.dispatchLocalSms(response.local_sms);
                        parcel.sms_status = localRes.sms_status || (localRes.ok ? 'sent' : 'failed');
                        parcel.sms_failure_reason = localRes.ok ? null : (localRes.message || 'تعذر إرسال الرسالة محلياً.');
                        if (localRes.provider_message_id) {
                            parcel.sms_provider_message_id = localRes.provider_message_id;
                        }
                        if (window.MursalDB) {
                            await window.MursalDB.put(window.MURSAL_STORES.parcels, parcel);
                        }
                        this.parcels = this.sortParcels(this.parcels);
                        this.showFeedback(localRes.message || response.message || 'تمت معالجة طلب الإرسال المحلي.', !localRes.ok);
                    } else {
                        // مسار httpSMS السحابي الحالي بدون أي تغيير
                        parcel.sms_status = 'sent';
                        parcel.sms_failure_reason = null;
                        if (window.MursalDB) {
                            await window.MursalDB.put(window.MURSAL_STORES.parcels, parcel);
                        }
                        this.parcels = this.sortParcels(this.parcels);
                        this.showFeedback(response.message || 'تم إعادة إرسال رسالة الـ SMS بنجاح!', false);
                    }

                    setTimeout(async () => {
                        await this.checkSmsGatewayStatus();
                        if (typeof this.refreshFromServer === 'function') {
                            await this.refreshFromServer();
                        }
                    }, 7000);
                } catch (err) {
                    // عند تعذر الوصول لـ Laravel (انقطاع الشبكة المفاجئ / Lie-Fi) في وضع tiyar_local، نرسل الرسالة محلياً فوراً
                    if (isLocalSmsMode && !err.status) {
                        await sendResendOfflineLocally();
                        return;
                    }

                    if (err.data && err.data.sms_out_of_balance) {
                        this.handleSmsOutOfBalance(err.data.sms_status_data);
                    }
                    if (!err.status && typeof window.notifyNetworkError === 'function') {
                        window.notifyNetworkError('تعذر الاتصال بالخادم، يرجى التأكد من الاتصال بالإنترنت والمحاولة مجدداً.');
                    } else {
                        this.showFeedback(err.message || 'تعذر إرسال رسالة SMS.', true);
                    }
                } finally {
                    this.sendingSmsId = null;
                }
            },

            isSendingWhatsapp(parcelId) {
                return Boolean(this.sendingWhatsappIds[parcelId]) || this.sendingWhatsappId === parcelId;
            },

            async resendWhatsapp(parcel) {
                if (!parcel || this.isSendingWhatsapp(parcel.id)) return;

                if (typeof window.requireOnlineAction === 'function') {
                    if (!window.requireOnlineAction('يتطلب إرسال الواتساب اتصالاً نشطاً بالإنترنت.')) return;
                } else if (!this.isOnline) {
                    this.showFeedback('يتطلب إرسال الواتساب اتصالاً نشطاً بالإنترنت.', true);
                    return;
                }

                this.sendingWhatsappIds = { ...this.sendingWhatsappIds, [parcel.id]: true };
                try {
                    const response = await ParcelApi.resendWhatsapp(parcel.id);
                    this._waDirectFallbackUntil = 0;
                    this.showFeedback(response.message || 'تم إرسال إشعار الواتساب بنجاح!', false);
                } catch (err) {
                    if (!err.status && typeof window.notifyNetworkError === 'function') {
                        window.notifyNetworkError('تعذر الاتصال بالخادم، يرجى التأكد من الاتصال بالإنترنت والمحاولة مجدداً.');
                    } else {
                        this.showFeedback(err.message || 'تعذر إرسال إشعار الواتساب.', true);
                    }
                } finally {
                    const nextMap = { ...this.sendingWhatsappIds };
                    delete nextMap[parcel.id];
                    this.sendingWhatsappIds = nextMap;
                }
            },

            formatWhatsAppPayload(parcel, preparedTemplate) {
                const text = (preparedTemplate || '')
                    .replace('{package}', parcel.package_type || 'طرد')
                    .replace('{receipt}', parcel.receipt_number || '')
                    .replace('{recipient}', parcel.recipient_name || 'العميل')
                    .replace(/\{region\}|\{source_region\}/g, parcel.source_region || '')
                    .replace(/\{slot\}|\{slot_number\}/g, parcel.slot_number || '');

                let cleanPhone = String(parcel.recipient_phone || '').replace(/\D/g, '').replace(/^0+/, '');
                if (!cleanPhone.startsWith('967')) {
                    cleanPhone = '967' + cleanPhone;
                }

                const encodedText = encodeURIComponent(text);
                return {
                    phone: cleanPhone,
                    encodedText,
                    webUrl: `https://wa.me/${cleanPhone}?text=${encodedText}`,
                    protocolUrl: `whatsapp://send?phone=${cleanPhone}&text=${encodedText}`,
                };
            },

            getWhatsAppDirectUrl(parcel, preparedTemplate) {
                return this.formatWhatsAppPayload(parcel, preparedTemplate).webUrl;
            },

            openWhatsAppDirect(url, protocolUrl = null) {
                const isMobileDevice = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent || '');

                if (isMobileDevice) {
                    const win = window.open(url, '_blank');
                    if (!win || win.closed || typeof win.closed === 'undefined') {
                        window.location.href = url;
                    }
                    return;
                }

                // على الكمبيوتر: نعيد استخدام تبويب واحد بدلاً من فتح عشرات التبويبات ولا نخرج من تطبيق مُرسَل أبداً
                const win = window.open(url, 'mursal_whatsapp_direct', 'noopener');
                if ((!win || win.closed || typeof win.closed === 'undefined') && protocolUrl) {
                    const a = document.createElement('a');
                    a.href = protocolUrl;
                    a.style.display = 'none';
                    document.body.appendChild(a);
                    a.click();
                    setTimeout(() => a.remove(), 150);
                }
            },

            async handleWhatsAppClick(parcel, preparedTemplate, hasConfiguredGateway = true) {
                if (!parcel || this.isSendingWhatsapp(parcel.id)) return;

                const waPayload = this.formatWhatsAppPayload(parcel, preparedTemplate);
                const gatewayTemporarilyDown = Date.now() < this._waDirectFallbackUntil;

                // إذا كان الجهاز أوفلاين أو البوابة غير مفعلة/متوقفة مؤقتاً، نفتح واتساب فوراً (0ms) بدون انتظار الشبكة
                if (!this.isOnline || !hasConfiguredGateway || gatewayTemporarilyDown) {
                    this.openWhatsAppDirect(waPayload.webUrl, waPayload.protocolUrl);
                    return;
                }

                // إرسال متوازٍ سريع عبر السيرفر بدون تعطيل بقية أزرار الطرود في الجدول
                this.sendingWhatsappIds = { ...this.sendingWhatsappIds, [parcel.id]: true };
                try {
                    const response = await ParcelApi.resendWhatsapp(parcel.id);
                    if (response && response.success) {
                        this._waDirectFallbackUntil = 0;
                        this.showFeedback(response.message || 'تم إرسال إشعار الواتساب تلقائياً بنجاح!', false);
                    } else {
                        this._waDirectFallbackUntil = Date.now() + 90000;
                        this.openWhatsAppDirect(waPayload.webUrl, waPayload.protocolUrl);
                        this.showFeedback('تعذر الإرسال التلقائي، تم فتح واتساب للمراسلة المباشرة.', false);
                    }
                } catch (err) {
                    console.warn('WhatsApp API not reachable, falling back to direct link:', err);
                    if (err.offline || !err.status || err.status >= 500 || err.status === 422) {
                        this._waDirectFallbackUntil = Date.now() + 90000;
                    }
                    this.openWhatsAppDirect(waPayload.webUrl, waPayload.protocolUrl);
                    this.showFeedback('تعذر الإرسال عبر السيرفر، تم فتح واتساب للمراسلة المباشرة.', false);
                } finally {
                    const nextMap = { ...this.sendingWhatsappIds };
                    delete nextMap[parcel.id];
                    this.sendingWhatsappIds = nextMap;
                }
            },

            // ---------- الإرسال التدريجي الفردي (Streaming Dispatch) ----------

            addToStreamingQueue(phone, description, recipientName = '', codAmount = null, sourceRegion = '', slotNumber = '') {
                const id = ++this.streamingIdCounter;
                const parsedCod = (codAmount !== null && codAmount !== '' && !isNaN(codAmount)) ? parseFloat(codAmount) : null;
                const cleanRegion = String(sourceRegion || this.quickSms?.sourceRegion || '').trim();
                const cleanSlot = String(slotNumber || '').trim();
                const entry = {
                    id,
                    phone,
                    description,
                    recipientName: (recipientName || '').trim(),
                    codAmount: (parsedCod && parsedCod > 0) ? parsedCod : null,
                    sourceRegion: cleanRegion || null,
                    slotNumber: cleanSlot || null,
                    channel: this.quickSms?.channel || 'whatsapp',
                    status: 'pending',   // pending | success | failed
                    message: '',
                    smsSent: false,
                    whatsappSent: false,
                };
                this.streamingQueue.unshift(entry);
                this.dispatchSingle(entry);
                return entry;
            },

            async dispatchSingle(entry) {
                const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
                
                // استخدام الرابط المباشر كـ Fallback لو كان ROUTES غير معرف
                const url = (typeof ROUTES !== 'undefined' && ROUTES.quickSendSingle) 
                            ? ROUTES.quickSendSingle 
                            : '/office/parcels/quick-send-single';

                const payload = {
                    phone: entry.phone,
                    description: entry.description,
                    recipient_name: entry.recipientName || null,
                    cod_amount: (entry.codAmount && entry.codAmount > 0) ? entry.codAmount : null,
                    source_region: entry.sourceRegion || null,
                    slot_number: entry.slotNumber || null,
                    channel: entry.channel || this.quickSms?.channel || 'whatsapp'
                };

                // إذا كان الجهاز غير متصل بالإنترنت حالياً:
                if (!navigator.onLine || !this.isOnline) {
                    await this.handleOfflineSingleDispatch(entry, payload);
                    return;
                }

                try {
                    const response = await fetch(url, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': token || ''
                        },
                        body: JSON.stringify(payload)
                    });

                    const data = await response.json().catch(() => ({}));

                    // البحث عن العنصر في المصفوفة بواسطة الـ id
                    const targetIndex = this.streamingQueue.findIndex(item => item.id === entry.id);

                    if (targetIndex !== -1) {
                        if (response.ok && (data.success === true || data.status === 'success')) {
                            // تحديث مباشر داخل المصفوفة
                            this.streamingQueue[targetIndex].status = 'success';
                            this.streamingQueue[targetIndex].smsSent = Boolean(data.sms_sent);
                            this.streamingQueue[targetIndex].whatsappSent = Boolean(data.whatsapp_sent);
                            this.streamingQueue[targetIndex].whatsappQueued = Boolean(data.whatsapp_queued);
                        } else {
                            this.streamingQueue[targetIndex].status = 'failed';
                            this.streamingQueue[targetIndex].error = data.message || 'فشل الإرسال';
                        }
                        
                        // 👈 السطر السحري لإجبار Alpine على تحديث الشاشة والعدادات فوراً
                        this.streamingQueue = [...this.streamingQueue];
                    }

                    // التحقق مما إذا كان السيرفر أرجع أن رصيد SMS منتهي
                    if (data && data.sms_out_of_balance) {
                        this.handleSmsOutOfBalance(data.sms_status_data);
                    }

                    // تحديث جدول الطرود بالصفحة فوراً بدون إعادة تحميل كامل القائمة من السيرفر
                    if (response.ok) {
                        if (data.parcel && window.MursalDB) {
                            await window.MursalDB.put(window.MURSAL_STORES.parcels, data.parcel);
                            const exists = this.parcels.some((p) => p.id === data.parcel.id);
                            if (!exists) {
                                this.parcels = [data.parcel, ...this.parcels];
                                this.recomputeStatusCounts();
                                this.$nextTick(() => this.refreshScrollObserver());
                            } else {
                                const idx = this.parcels.findIndex((p) => p.id === data.parcel.id);
                                if (idx !== -1) {
                                    this.parcels[idx] = data.parcel;
                                    this.parcels = [...this.parcels];
                                }
                            }
                        } else if (typeof this.refreshFromServer === 'function') {
                            this.refreshFromServer();
                        }

                        // تنفيذ الإرسال المحلي لتطبيق «تيار SMS» وتحديث الطرد في الواجهة و MursalDB فوراً حسب النتيجة
                        if (data.local_sms?.required && window.TiyarLocalSms) {
                            const localRes = await window.TiyarLocalSms.dispatchLocalSms(data.local_sms);
                            const updatedStatus = localRes.sms_status || (localRes.ok ? 'sent' : 'failed');
                            const updatedReason = localRes.ok ? null : (localRes.message || 'تعذر إرسال الرسالة محلياً.');

                            const pIdx = this.parcels.findIndex((p) => String(p.id) === String(data.local_sms.parcel_id));
                            if (pIdx !== -1) {
                                const nextParcel = {
                                    ...this.parcels[pIdx],
                                    sms_status: updatedStatus,
                                    sms_failure_reason: updatedReason,
                                    sms_provider_message_id: localRes.provider_message_id || this.parcels[pIdx].sms_provider_message_id || null,
                                };
                                this.parcels[pIdx] = nextParcel;
                                this.parcels = this.sortParcels(this.parcels);
                                if (window.MursalDB) {
                                    await window.MursalDB.put(window.MURSAL_STORES.parcels, nextParcel).catch(() => {});
                                }
                            }

                            const qIdx = this.streamingQueue.findIndex((item) => item.id === entry.id);
                            if (qIdx !== -1) {
                                this.streamingQueue[qIdx].smsSent = Boolean(localRes.ok);
                                this.streamingQueue = [...this.streamingQueue];
                            }

                            if (!localRes.ok) {
                                this.showFeedback(localRes.message, true);
                            }
                        }
                    }

                    // جدولة فحص حالة البوابة بعد 7 ثوانٍ لرصد نتيجة الـ Webhook
                    if (data.sms_sent || payload.channel === 'sms' || payload.channel === 'both') {
                        this.scheduleSmsStatusCheck(7000);
                    }

                } catch (err) {
                    console.warn('Streaming dispatch online error, handling offline fallback:', err);
                    await this.handleOfflineSingleDispatch(entry, payload);
                }
            },

            async handleOfflineSingleDispatch(entry, payload) {
                const tempId = 'temp-' + Date.now() + '-' + Math.random().toString(36).substr(2, 6);
                const wantsSms = payload.channel === 'sms' || payload.channel === 'both';
                const isLocalSmsMode = Boolean(wantsSms && window.TiyarLocalSms && window.TiyarLocalSms.isEnabled());

                const localParcel = {
                    id: tempId,
                    recipient_phone: entry.phone,
                    recipient_name: entry.recipientName || null,
                    package_type: entry.description || 'طرد',
                    cod_amount: payload.cod_amount,
                    source_region: payload.source_region || null,
                    slot_number: payload.slot_number || null,
                    status: 'in_office',
                    sms_status: isLocalSmsMode ? 'pending' : null,
                    sms_failure_reason: null,
                    sms_provider_message_id: null,
                    created_at: new Date().toISOString(),
                    is_local_temp: true,
                };

                // في مكاتب tiyar_local نرسل الـ SMS فوراً من شريحة الجوال عبر 127.0.0.1:8080 حتى بدون إنترنت 100%
                let localSmsResult = null;
                if (isLocalSmsMode) {
                    localSmsResult = await window.TiyarLocalSms.sendOfflineParcelSms(localParcel);
                    if (localSmsResult.ok) {
                        localParcel.sms_status = 'sent';
                        localParcel.sms_failure_reason = null;
                        localParcel.sms_provider_message_id = localSmsResult.provider_message_id || null;
                    } else {
                        localParcel.sms_status = 'failed';
                        localParcel.sms_failure_reason = localSmsResult.message || 'تطبيق تيار SMS غير مشغّل على هذا الجوال.';
                    }
                }

                // 1. الحفظ في IndexedDB (MursalDB)
                if (window.MursalDB) {
                    await window.MursalDB.put(window.MURSAL_STORES.parcels, localParcel);
                }

                // 2. الإضافة إلى قائمة الطرود المعروضة فوراً
                this.parcels = this.sortParcels([localParcel, ...this.parcels]);
                this.recomputeStatusCounts();
                this.$nextTick(() => this.refreshScrollObserver());

                // 3. الإضافة إلى طابور المزامنة MursalSync (مع تمرير already_sent_locally عند نجاح الإرسال المحلي لمنع التكرار)
                if (window.MursalSync) {
                    const url = (typeof ROUTES !== 'undefined' && ROUTES.quickSendSingle) 
                                ? ROUTES.quickSendSingle 
                                : '/office/parcels/quick-send-single';
                    const syncPayload = {
                        ...payload,
                        _temp_parcel_id: tempId,
                    };
                    if (localSmsResult && localSmsResult.ok) {
                        syncPayload.already_sent_locally = true;
                        syncPayload.sms_provider_message_id = localSmsResult.provider_message_id || null;
                    }
                    await window.MursalSync.enqueue(url, syncPayload);
                    this.syncQueue = await window.MursalDB.getAll(window.MURSAL_STORES.queue);
                    this.recomputePendingIds();
                }

                // 4. تحديث حالة العنصر في القائمة الحية
                const targetIndex = this.streamingQueue.findIndex(item => item.id === entry.id);
                if (targetIndex !== -1) {
                    this.streamingQueue[targetIndex].status = 'success';
                    this.streamingQueue[targetIndex].smsSent = Boolean(localSmsResult?.ok);
                    this.streamingQueue[targetIndex].message = localSmsResult?.ok
                        ? 'تم الحفظ وإرسال SMS محلياً (بدون إنترنت)'
                        : 'تم الحفظ محلياً (بانتظار المزامنة)';
                    this.streamingQueue = [...this.streamingQueue];
                }

                if (isLocalSmsMode && localSmsResult && !localSmsResult.ok) {
                    this.showFeedback(localSmsResult.message, true);
                }
            },

            async retryStreamingEntry(entry) {
                entry.status = 'pending';
                entry.message = '';
                await this.dispatchSingle(entry);
            },

            get streamingSentCount() {
                return (this.streamingQueue || []).filter(e => e.status === 'success').length;
            },
            get streamingPendingCount() {
                return (this.streamingQueue || []).filter(e => e.status === 'pending').length;
            },
            get streamingFailedCount() {
                return (this.streamingQueue || []).filter(e => e.status === 'failed').length;
            },

            // ---------- تحميل ومزامنة البيانات ----------

            isTodayParcel(p) {
                if (!p || !p.created_at) return false;
                const d = new Date(p.created_at);
                if (isNaN(d.getTime())) return false;
                const now = new Date();
                return d.getFullYear() === now.getFullYear()
                    && d.getMonth() === now.getMonth()
                    && d.getDate() === now.getDate();
            },

            isTodayFailedSms(p) {
                if (!p || p.status !== 'in_office') return false;
                if (p.sms_status !== 'failed_balance' && p.sms_status !== 'failed') return false;
                return this.isTodayParcel(p);
            },

            isManualSmsFallbackNeeded(p) {
                if (!p || p.status !== 'in_office') return false;
                return ['failed', 'failed_balance'].includes(p.sms_status);
            },

            sendManualDeviceSms(parcel, preparedSmsTemplate) {
                if (!parcel) return;

                // 1. إرسال طلب خلفية مضمون (keepalive: true) لتحديث حالة الطرد في السيرفر حتى مع مغادرة المتصفح لتطبيق الرسائل
                const markUrl = ROUTES.markManualSms(parcel.id);
                if (this.isOnline) {
                    fetch(markUrl, {
                        method: 'POST',
                        keepalive: true,
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': ParcelApi.csrfToken || '',
                        },
                        body: JSON.stringify({ manual: true }),
                    }).catch(() => {});
                } else if (window.MursalSync) {
                    window.MursalSync.enqueue(markUrl, { manual: true });
                }

                // 2. تحديث واجهة الطرد محلياً بشكل فوري (Optimistic UI Update)
                parcel.sms_status = 'sent';
                parcel.sms_failure_reason = null;
                if (window.MursalDB) {
                    window.MursalDB.put(window.MURSAL_STORES.parcels, parcel).catch(() => {});
                }
                this.parcels = this.sortParcels(this.parcels);

                // 3. تجهيز نص الرسالة المختصر والخالي من الإيموجي وفتح تطبيق الرسائل الافتراضي في أندرويد
                const message = String(preparedSmsTemplate || '')
                    .replace(/\{package\}|\{package_type\}/g, parcel.package_type || 'طرد')
                    .replace(/\{receipt\}|\{receipt_number\}/g, parcel.receipt_number || '')
                    .replace(/\{recipient\}|\{recipient_name\}/g, parcel.recipient_name || 'العميل')
                    .replace(/\{region\}|\{source_region\}/g, parcel.source_region || '')
                    .replace(/\{slot\}|\{slot_number\}/g, parcel.slot_number || '')
                    .replace(/[\u{1F300}-\u{1FAFF}\u{2600}-\u{27BF}]/gu, '')
                    .trim();

                const cleanPhone = String(parcel.recipient_phone || '').replace(/[^\d+]/g, '');
                const encodedMessage = encodeURIComponent(message);

                window.location.href = `sms:${cleanPhone}?body=${encodedMessage}`;
            },

            sortParcels(list) {
                return [...list].sort((a, b) => {
                    const aFailed = this.isTodayFailedSms(a) ? 0 : 1;
                    const bFailed = this.isTodayFailedSms(b) ? 0 : 1;
                    if (aFailed !== bFailed) {
                        return aFailed - bFailed;
                    }
                    return new Date(b.created_at || 0) - new Date(a.created_at || 0);
                });
            },

            async loadLocal() {
                const [localParcels, queue] = await Promise.all([
                    window.MursalDB.getAll(window.MURSAL_STORES.parcels),
                    window.MursalDB.getAll(window.MURSAL_STORES.queue),
                ]);
                this.parcels = this.sortParcels(localParcels);
                this.syncQueue = queue;
                this.recomputeStatusCounts();
                this.recomputePendingIds();
                this.$nextTick(() => this.refreshScrollObserver());
            },

            async syncData() {
                if (this.authRequired) return;
                if (this.isSyncing) {
                    this._needsResync = true;
                    return;
                }

                this.isSyncing = true;
                this._needsResync = false;
                try {
                    // مزامنة الطابور
                    await window.MursalSync.process(() => this.handleSessionExpired());

                    // قراءة الطابور بعد التفريغ مباشرة
                    this.syncQueue = await window.MursalDB.getAll(window.MURSAL_STORES.queue);
                    this.recomputePendingIds();

                    // تحديث القائمة من السيرفر
                    if (this.isOnline && !this.authRequired) {
                        await this.refreshFromServer();
                    }
                } catch (e) {
                    console.warn('Sync failed:', e);
                } finally {
                    this.isSyncing = false;
                    // تأكيد تحديث الطابور بعد كل العمليات
                    this.syncQueue = await window.MursalDB.getAll(window.MURSAL_STORES.queue);
                    this.recomputePendingIds();

                    // إذا أضيفت عملية جديدة أثناء انشغال المزامنة الحالية، نبدأ دورة مزامنة فورية لرفعها للسيرفر
                    if (this._needsResync && this.isOnline && !this.authRequired) {
                        this._needsResync = false;
                        this.syncData();
                    }
                }
            },

            async refreshFromServer() {
                try {
                    const serverParcels = await ParcelApi.fetchParcels();
                    const pendingUpdates = await window.MursalDB.getAll(window.MURSAL_STORES.queue);

                    // دمج التعديلات المعلقة محلياً مع بيانات السيرفر لضمان عدم اختفاء التعديلات
                    const pendingMap = new Map();
                    const pendingLocalSmsSentMap = new Map();
                    const pendingLocalSnapshots = [];
                    pendingUpdates.forEach((item) => {
                        if (item.payload?._local_incoming_snapshot) {
                            pendingLocalSnapshots.push(item.payload._local_incoming_snapshot);
                        }
                        const smsResMatch = String(item.endpoint || '').match(/\/office\/parcels\/([^/?#]+)\/local-sms-result/i);
                        if (smsResMatch && smsResMatch[1] && item.payload?.status === 'sent') {
                            pendingLocalSmsSentMap.set(decodeURIComponent(smsResMatch[1]), item.payload.provider_message_id || null);
                        }
                        const updates = item.payload?.updates || [];
                        updates.forEach((u) => pendingMap.set(u.id, u));
                    });

                    const merged = serverParcels.map((p) => {
                        let nextP = p;
                        const local = pendingMap.get(p.id);
                        if (local) {
                            nextP = { ...nextP, status: local.status, delivered_at: local.delivered_at };
                        }
                        if (pendingLocalSmsSentMap.has(String(p.id)) && nextP.sms_status !== 'delivered') {
                            nextP = {
                                ...nextP,
                                sms_status: 'sent',
                                sms_failure_reason: null,
                                sms_provider_message_id: pendingLocalSmsSentMap.get(String(p.id)) || nextP.sms_provider_message_id || null,
                            };
                        }
                        return nextP;
                    });
                    pendingLocalSnapshots.forEach((snap) => {
                        const local = pendingMap.get(snap.id);
                        merged.unshift(local ? { ...snap, status: local.status, delivered_at: local.delivered_at } : snap);
                    });

                    await window.MursalDB.clear(window.MURSAL_STORES.parcels);
                    await window.MursalDB.putMany(window.MURSAL_STORES.parcels, merged);
                    this.parcels = this.sortParcels(merged);
                    this.recomputeStatusCounts();
                    this.$nextTick(() => this.refreshScrollObserver());
                } catch (error) {
                    if (error.message === 'AUTH_EXPIRED') {
                        this.handleSessionExpired();
                        return;
                    }
                    console.info('تعذر جلب البيانات من السيرفر، يتم الاعتماد على البيانات المحلية.');
                }
            },

            // ---------- تعديل الحالة والمزامنة ----------

            async changeStatus(parcel, status) {
                if (!this.canTransition(parcel, status)) return;

                if (status === 'returned') {
                    this.openReturnModal(parcel);
                    return;
                }

                if (status === 'in_office') {
                    this.openUndoDeliveryModal(parcel);
                    return;
                }

                if (status === 'delivered') {
                    this.openDeliveryModal(parcel);
                    return;
                }

                await this.executeStatusChange(parcel, status);
            },

            async executeStatusChange(parcel, status) {
                const delivered_at = status === 'delivered' ? new Date().toISOString() : null;
                const updatedParcel = { ...parcel, status, delivered_at };

                // 1. تحديث تفاؤلي فوري في الذاكرة والمصفوفة وتحديث العدادات بدورة واحدة
                Object.assign(parcel, { status, delivered_at });
                this.parcels = this.parcels.map((p) => (p.id === parcel.id ? { ...p, status, delivered_at } : p));
                this.recomputeStatusCounts();

                // 2. تحديث التخزين المحلي للطرود
                try {
                    await window.MursalDB.put(window.MURSAL_STORES.parcels, updatedParcel);
                } catch (error) {
                    console.warn('IndexedDB write error:', error);
                }

                // 3. إضافة الحركة لطابور المزامنة
                await window.MursalSync.enqueue(ROUTES.sync, {
                    updates: [{ id: parcel.id, status, delivered_at }]
                });

                // 4. قراءة حالة الطابور الحالية وتحديث كاش المعلقات
                this.syncQueue = await window.MursalDB.getAll(window.MURSAL_STORES.queue);
                this.recomputePendingIds();
                this.$nextTick(() => this.refreshScrollObserver());

                // 5. إذا كان النت متاحاً، ابدأ المزامنة مباشرة وانتظر اكتمالها
                if (this.isOnline) {
                    await this.syncData();
                }
            },

            recomputePendingIds() {
                const map = {};
                const queue = this.syncQueue || [];
                for (let i = 0; i < queue.length; i++) {
                    const transitId = queue[i].payload?._transit_parcel_id;
                    if (transitId) {
                        map['temp-transit-' + transitId] = true;
                    }
                    const tempParcelId = queue[i].payload?._temp_parcel_id;
                    if (tempParcelId) {
                        map[tempParcelId] = true;
                    }
                    const smsResMatch = String(queue[i].endpoint || '').match(/\/office\/parcels\/([^/?#]+)\/local-sms-result/i);
                    if (smsResMatch && smsResMatch[1]) {
                        map[decodeURIComponent(smsResMatch[1])] = true;
                    }
                    const updates = queue[i].payload?.updates || [];
                    for (let j = 0; j < updates.length; j++) {
                        const id = updates[j].id;
                        if (id) map[id] = true;
                    }
                }
                this.pendingIdsMap = map;
            },

            recomputeStatusCounts() {
                const counts = { all: this.parcels.length, in_office: 0, delivered: 0, returned: 0 };
                for (let i = 0; i < this.parcels.length; i++) {
                    const st = this.parcels[i].status;
                    counts[st] = (counts[st] || 0) + 1;
                }
                this.statusCounts = counts;
            },

            isPending(id) {
                return Boolean(this.pendingIdsMap[id]);
            },

            // ---------- القواعد والمساعدات ----------

            canTransition(parcel, status) {
                return (TRANSITIONS[parcel.status] || []).includes(status);
            },

            timeAgo(dateStr) {
                if (!dateStr) return '';
                const date = new Date(dateStr);
                const now = new Date();
                const diffSec = Math.floor((now - date) / 1000);

                if (diffSec < 60) return 'الآن';
                const diffMin = Math.floor(diffSec / 60);
                if (diffMin < 60) return `منذ ${diffMin} دقيقة`;
                const diffHours = Math.floor(diffMin / 60);
                if (diffHours < 24) return `منذ ${diffHours} ساعة`;
                const diffDays = Math.floor(diffHours / 24);
                if (diffDays === 1) return 'منذ يوم';
                if (diffDays === 2) return 'منذ يومين';
                if (diffDays >= 3 && diffDays <= 10) return `منذ ${diffDays} أيام`;
                if (diffDays > 10) return `منذ ${diffDays} يوماً`;
                return `منذ ${diffDays} يوم`;
            },

            actionsFor(parcel) {
                if (!parcel) return [];
                const st = parcel.status || '';
                const srcKey = st === 'in_office' ? (parcel.source_office_name || '') : '';
                const cacheKey = st + '|' + srcKey;
                if (this._actionsCache[cacheKey]) {
                    return this._actionsCache[cacheKey];
                }
                const built = (TRANSITIONS[st] || [])
                    .filter((status) => ACTIONS[status])
                    .map((status) => ({
                        status,
                        label: ACTIONS[status].label(parcel),
                        icon: ACTIONS[status].icon,
                        classes: ACTIONS[status].classes,
                    }));
                this._actionsCache[cacheKey] = built;
                return built;
            },

            statusLabel(status) {
                return STATUS_LABELS[status] ?? status;
            },

            statusBadge(status) {
                return STATUS_BADGES[status] ?? 'bg-slate-100 text-slate-600';
            },

            cardBorder(status) {
                const borders = {
                    in_office: 'border-amber-300 lg:border-gray-200 lg:dark:border-slate-700/60 lg:border-r-4 lg:border-r-amber-400 lg:dark:border-r-amber-400',
                    delivered: 'border-emerald-300 lg:border-gray-200 lg:dark:border-slate-700/60 lg:border-r-4 lg:border-r-emerald-500 lg:dark:border-r-emerald-500',
                    returned:  'border-rose-300 lg:border-gray-200 lg:dark:border-slate-700/60 lg:border-r-4 lg:border-r-rose-400 lg:dark:border-r-rose-400',
                };
                return borders[status] ?? 'border-slate-200/80 lg:dark:border-slate-700/60';
            },

            rowAccentDot(status) {
                const dots = {
                    in_office: 'bg-amber-400',
                    delivered: 'bg-emerald-500',
                    returned:  'bg-rose-400',
                };
                return dots[status] ?? 'bg-slate-300';
            },

            formatDate(value) {
                const date = value ? new Date(value) : null;
                return date && !isNaN(date) ? dateFormatter.format(date) : '';
            },

            countFor(filterKey) {
                return this.statusCounts[filterKey] ?? 0;
            },

            matchesSearch(parcel, normalizedTerm = null) {
                const term = normalizedTerm !== null
                    ? normalizedTerm
                    : this.normalizeText(this.search).trim().toLowerCase();
                if (!term) return true;

                return [parcel.recipient_phone, parcel.package_type, parcel.receipt_number, parcel.recipient_name, parcel.source_region, parcel.slot_number]
                    .some((value) => String(value ?? '').toLowerCase().includes(term));
            },

            get filteredParcels() {
                const term = this.normalizeText(this.search).trim().toLowerCase();
                const activeFilter = this.filter;

                if (activeFilter === 'all' && !term) {
                    return this.parcels;
                }

                return this.parcels.filter((p) =>
                    (activeFilter === 'all' || p.status === activeFilter) && this.matchesSearch(p, term)
                );
            },

            get visibleParcels() {
                return this.filteredParcels.slice(0, this.visibleLimit);
            },

            get hasMoreParcels() {
                return this.visibleLimit < this.filteredParcels.length;
            },

            // ---------- إدارة ومراقبة بوابة الـ SMS ورصيد الشريحة ----------

            async checkSmsGatewayStatus() {
                if (!this.isOnline) return;
                try {
                    const res = await ParcelApi.getSmsGatewayStatus();
                    if (res && res.success) {
                        this.smsGateway.outOfBalance = Boolean(res.out_of_balance);
                        this.smsGateway.failedTodayCount = res.failed_today_count || 0;
                        this.smsGateway.data = res.data || null;

                        if (res.out_of_balance) {
                            if (!this.smsGateway.bannerDismissed) {
                                this.smsGateway.showDialog = true;
                            }
                        } else {
                            this.smsGateway.showDialog = false;
                            this.smsGateway.bannerDismissed = false;
                        }
                    }
                } catch (e) {
                    console.warn('checkSmsGatewayStatus error:', e);
                }
            },

            handleSmsOutOfBalance(cacheData = null) {
                this.smsGateway.outOfBalance = true;
                this.smsGateway.showDialog = true;
                this.smsGateway.bannerDismissed = false;
                if (cacheData) {
                    this.smsGateway.data = cacheData;
                }
                this.checkSmsGatewayStatus();
            },

            scheduleSmsStatusCheck(delay = 7000) {
                if (this._smsCheckTimer) {
                    clearTimeout(this._smsCheckTimer);
                }
                this._smsCheckTimer = setTimeout(() => {
                    this.checkSmsGatewayStatus();
                }, delay);
            },

            dismissSmsDialog() {
                this.smsGateway.showDialog = false;
                this.smsGateway.bannerDismissed = true;
            },

            openSmsDialog() {
                this.smsGateway.showDialog = true;
                this.smsGateway.bannerDismissed = false;
            },

            async confirmRecharge() {
                if (this.smsGateway.isRecharging) return;
                if (typeof window.requireOnlineAction === 'function') {
                    if (!window.requireOnlineAction('يتطلب إعادة الإرسال وجود اتصال نشط بالإنترنت.')) return;
                } else if (!this.isOnline) {
                    this.showFeedback('يتطلب إعادة الإرسال وجود اتصال نشط بالإنترنت.', true);
                    return;
                }

                this.smsGateway.isRecharging = true;

                try {
                    const res = await ParcelApi.confirmSmsRecharge();

                    // مسار بوابة «تيار SMS» المحلية: معالجة طابور local_sms_queue تسلسلياً وتحديث الواجهة و MursalDB فوراً
                    if (Array.isArray(res.local_sms_queue) && res.local_sms_queue.length > 0 && window.TiyarLocalSms) {
                        this.smsGateway.outOfBalance = false;
                        this.smsGateway.showDialog = false;
                        this.showFeedback(res.message || 'جاري إعادة إرسال رسائل اليوم عبر تطبيق تيار SMS...', 'info');

                        const queuedIds = new Set(res.local_sms_queue.map((q) => String(q.parcel_id)));
                        for (let i = 0; i < this.parcels.length; i++) {
                            const p = this.parcels[i];
                            if (queuedIds.has(String(p.id))) {
                                p.sms_status = 'pending';
                                p.sms_failure_reason = null;
                                if (window.MursalDB) {
                                    await window.MursalDB.put(window.MURSAL_STORES.parcels, p).catch(() => {});
                                }
                            }
                        }
                        this.parcels = this.sortParcels(this.parcels);

                        const summary = await window.TiyarLocalSms.dispatchLocalSmsQueue(res.local_sms_queue);
                        this.smsGateway.isRecharging = false;

                        if (summary.failedCount > 0) {
                            this.showFeedback(
                                `تم إرسال ${summary.successCount} رسالة وتعذّر ${summary.failedCount} — تأكد من تشغيل تطبيق تيار SMS ورصيد الشريحة.`,
                                'warning'
                            );
                        } else {
                            this.showFeedback(`تمت إعادة إرسال رسائل ${summary.successCount} طرد عبر تطبيق تيار SMS بنجاح!`, false);
                        }

                        setTimeout(async () => {
                            await this.checkSmsGatewayStatus();
                            if (typeof this.refreshFromServer === 'function') {
                                await this.refreshFromServer();
                            }
                        }, 6000);
                        return;
                    }

                    // إخفاء الشريط الأحمر فوراً واعتبار طرود اليوم الفاشلة مرسلة (وإن فشلت بسبب الرصيد سيعيدها الويب هوك ويظهر الشريط مجدداً)
                    this.smsGateway.outOfBalance = false;
                    this.smsGateway.showDialog = false;
                    this.showFeedback(res.message || 'تم بدء إعادة إرسال رسائل اليوم...', false);

                    for (let i = 0; i < this.parcels.length; i++) {
                        const p = this.parcels[i];
                        if (this.isTodayFailedSms(p)) {
                            p.sms_status = 'sent';
                            p.sms_failure_reason = null;
                            if (window.MursalDB) {
                                await window.MursalDB.put(window.MURSAL_STORES.parcels, p);
                            }
                        }
                    }
                    this.parcels = this.sortParcels(this.parcels);

                    // عمل فحص تلقائي بعد 7 ثوانٍ وبعد 15 ثانية للتأكد من عدم تجدد خطأ نفاد الرصيد
                    setTimeout(async () => {
                        await this.checkSmsGatewayStatus();
                        if (typeof this.refreshFromServer === 'function') {
                            await this.refreshFromServer();
                        }
                    }, 7000);

                    setTimeout(async () => {
                        await this.checkSmsGatewayStatus();
                        if (typeof this.refreshFromServer === 'function') {
                            await this.refreshFromServer();
                        }
                        this.smsGateway.isRecharging = false;
                    }, 15000);

                } catch (err) {
                    this.smsGateway.isRecharging = false;
                    if (!err.status && typeof window.notifyNetworkError === 'function') {
                        window.notifyNetworkError('تعذر الاتصال بالخادم، يرجى التأكد من الاتصال بالإنترنت والمحاولة مجدداً.');
                    } else {
                        this.showFeedback(err.message || 'تعذر إعادة إرسال الرسائل.', true);
                    }
                }
            },
        });
    })();
</script>