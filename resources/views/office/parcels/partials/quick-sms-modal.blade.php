@php
    $currentOffice = auth('office')->user();
    $isWaConnected = $currentOffice ? (\Illuminate\Support\Facades\Cache::get('whatsapp_status_office_' . $currentOffice->id) === 'online') : false;
    $hasParcelPhotoFeature = auth('office')->check() && auth('office')->user()->hasFeature('parcel_photo');
@endphp

{{-- منطق العملاء المميزين (لكل مكتب قائمته الخاصة، تخزين محلي في IndexedDB + مزامنة مع السيرفر) --}}
<script>
    window.mursalFavoritesMixin = () => ({
        hasVipFeature: {{ (auth('office')->check() && auth('office')->user()->hasFeature('vip_customers_tab')) ? 'true' : 'false' }},
        favorites: [],
        favSearchField: null,
        savingFavoritePhone: null,
        favOfficeId: {{ (int) ($currentOffice?->id ?? 0) }},
        favIsSyncing: false,
        favRoutes: {
            list: @json(route('office.api.favorite_customers.index')),
            store: @json(route('office.api.favorite_customers.store')),
        },

        get favStore() {
            return window.MURSAL_STORES?.favorites || 'favoriteCustomers';
        },

        favKey(phone) {
            return this.favOfficeId + ':' + phone;
        },

        async initFavorites() {
            if (!this.hasVipFeature) return;
            await this.loadLocalFavorites();
            this.syncFavorites();
            window.addEventListener('online', () => this.syncFavorites());
            if ('serviceWorker' in navigator) {
                navigator.serviceWorker.addEventListener('message', (event) => {
                    if (event.data?.type === 'TRIGGER_SYNC') {
                        this.syncFavorites();
                    }
                });
            }
        },

        async favDb() {
            if (!this.hasVipFeature || !window.MursalDB) return null;
            await window.MursalDB.open();
            return window.MursalDB;
        },

        async loadLocalFavorites() {
            if (!this.hasVipFeature) return;
            try {
                const db = await this.favDb();
                if (!db) return;

                await this.migrateLegacyFavorites(db);

                const rows = await db.getAll(this.favStore);
                this.favorites = rows
                    .filter((r) => r && r.office_id === this.favOfficeId && r.phone && r.name)
                    .sort((a, b) => String(a.name).localeCompare(String(b.name), 'ar'));
            } catch (e) {
                console.warn('Unable to load favorite customers from IndexedDB:', e);
            }
        },

        async migrateLegacyFavorites(db) {
            const legacyKey = 'mursal_favorite_customers_office_' + this.favOfficeId;
            const raw = localStorage.getItem(legacyKey);
            if (!raw) return;
            try {
                const legacy = JSON.parse(raw);
                if (Array.isArray(legacy) && legacy.length) {
                    await db.putMany(this.favStore, legacy
                        .filter((f) => f && f.phone && f.name)
                        .map((f) => this.favRecord(f.phone, f.name, !!f.synced)));
                }
            } catch (e) {
                console.warn('Legacy favorites migration skipped:', e);
            }
            localStorage.removeItem(legacyKey);
        },

        favRecord(phone, name, synced, id = null) {
            return {
                id: id || this.favKey(phone),
                office_id: this.favOfficeId,
                phone: String(phone),
                name: String(name),
                synced: !!synced,
                updated_at: new Date().toISOString(),
            };
        },

        async saveFavoriteLocal(record) {
            const db = await this.favDb();
            if (db) await db.put(this.favStore, record);
            this.favorites = [record, ...this.favorites.filter((f) => f.phone !== record.phone)];
        },

        favDigits(str) {
            return String(str || '')
                .replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d))
                .replace(/[۰-۹]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d))
                .replace(/\D/g, '');
        },

        favNormalizeName(str) {
            return String(str || '')
                .toLowerCase()
                .replace(/[\u200B-\u200F\uFEFF]/g, '')
                .replace(/[\u064B-\u0652\u0640]/g, '')
                .replace(/[أإآ]/g, 'ا')
                .replace(/ى/g, 'ي')
                .replace(/ة/g, 'ه')
                .replace(/\s+/g, ' ')
                .trim();
        },

        async syncFavorites() {
            if (!this.hasVipFeature || !navigator.onLine || this.favIsSyncing) return;
            this.favIsSyncing = true;

            try {
                const unsynced = this.favorites.filter((f) => !f.synced);
                for (const fav of unsynced) {
                    await this.pushFavoriteToServer(fav);
                }

                const res = await fetch(this.favRoutes.list, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!res.ok) return;
                const data = await res.json().catch(() => ({}));
                if (!Array.isArray(data.customers)) return;

                const merged = new Map();
                data.customers.forEach((c) => {
                    merged.set(String(c.phone), this.favRecord(c.phone, c.name, true, c.id));
                });
                this.favorites.filter((f) => !f.synced).forEach((f) => merged.set(f.phone, f));

                const finalList = Array.from(merged.values());
                const db = await this.favDb();
                if (db) {
                    const staleKeys = this.favorites
                        .filter((f) => !merged.has(f.phone))
                        .map((f) => f.id);
                    if (staleKeys.length) await db.deleteMany(this.favStore, staleKeys);
                    if (finalList.length) await db.putMany(this.favStore, finalList);
                }

                this.favorites = finalList.sort((a, b) => String(a.name).localeCompare(String(b.name), 'ar'));
            } catch (e) {
                console.warn('Favorite customers sync failed:', e);
            } finally {
                this.favIsSyncing = false;
            }
        },

        async pushFavoriteToServer(fav) {
            try {
                const res = await fetch(this.favRoutes.store, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify({ phone: fav.phone, name: fav.name }),
                });

                const db = await this.favDb();

                if (res.ok) {
                    const data = await res.json().catch(() => ({}));
                    const realId = data.customer?.id || fav.id;
                    const synced = { ...fav, id: realId, synced: true };
                    if (db) {
                        if (fav.id && fav.id !== realId) {
                            await db.delete(this.favStore, fav.id);
                        }
                        await db.put(this.favStore, synced);
                    }
                    this.favorites = this.favorites.map((f) => f.phone === fav.phone ? synced : f);
                    return true;
                }

                if (res.status === 422) {
                    if (db) await db.delete(this.favStore, fav.id);
                    this.favorites = this.favorites.filter((f) => f.phone !== fav.phone);
                }
            } catch (e) {
                console.warn('Favorite customer push failed (will retry when online):', e);
            }
            return false;
        },

        isFavoritePhone(phone) {
            const clean = this.favDigits(phone);
            return this.favorites.some((f) => f.phone === clean);
        },

        canAddFavorite(entry) {
            if (!this.hasVipFeature) return false;
            const phone = this.favDigits(entry?.phone);
            const name = String(entry?.recipientName || '').trim();
            return name.length >= 2 && /^7[01378]\d{7}$/.test(phone);
        },

        async addFavoriteFromEntry(entry) {
            if (!this.canAddFavorite(entry)) {
                this.showFeedback('لا يمكن إضافة عميل مميز بدون اسم ورقم صحيح.', true);
                return;
            }

            const phone = this.favDigits(entry.phone);
            const name = entry.recipientName.trim();
            const record = this.favRecord(phone, name, false);

            this.savingFavoritePhone = phone;
            try {
                await this.saveFavoriteLocal(record);
            } catch (e) {
                this.savingFavoritePhone = null;
                this.showFeedback('تعذر حفظ العميل على الجهاز.', true);
                return;
            }

            if (navigator.onLine) {
                await this.pushFavoriteToServer(record);
            } else if (window.MursalSync) {
                await window.MursalSync.enqueue(this.favRoutes.store, { phone, name });
            }

            this.savingFavoritePhone = null;
            this.showFeedback(navigator.onLine
                ? '⭐ تمت إضافة ' + name + ' إلى العملاء المميزين.'
                : '⭐ تم حفظ ' + name + ' على الجهاز وستتم مزامنته عند عودة الإنترنت.', false);
        },

        favoriteSuggestions(field) {
            if (!this.hasVipFeature || this.favSearchField !== field || this.favorites.length === 0) return [];

            const raw = String((field === 'phone' ? this.quickSms?.phone : this.quickSms?.recipientName) || '').trim();
            if (raw.length < 2) return [];

            const digits = this.favDigits(raw);
            const isDigitsOnly = digits.length > 0 && digits.length === raw.replace(/\s/g, '').length;
            const nameTerm = this.favNormalizeName(raw);

            const results = [];
            for (const fav of this.favorites) {
                const matched = isDigitsOnly
                    ? fav.phone.includes(digits)
                    : this.favNormalizeName(fav.name).includes(nameTerm);

                if (!matched) continue;
                if (fav.phone === digits && fav.name === (this.quickSms?.recipientName || '').trim()) continue;

                results.push(fav);
                if (results.length === 3) break;
            }
            return results;
        },

        selectFavorite(fav) {
            this.quickSms.phone = fav.phone;
            this.quickSms.recipientName = fav.name;
            this.favSearchField = null;
        },
    });
</script>

{{-- مودال الإرسال السريع التدريجي للـ SMS (شاشة كاملة تتكيف مع الكيبورد) --}}
<div x-data="{ 
        ...mursalFavoritesMixin(),
        hasPhotoFeature: {{ $hasParcelPhotoFeature ? 'true' : 'false' }},
        isClosing: false,
        isWaConnected: {{ $isWaConnected ? 'true' : 'false' }},
        waStatusChecked: false,
        supportsContactPicker: (typeof navigator !== 'undefined' && 'contacts' in navigator && 'ContactsManager' in window),
        isPickingContact: false,
        contactPhoneChoices: [],
        contactPickedName: '',

        submitQuickSmsEntry() {
            if (this.isClosing) return;
            const phone = this.normalizeText(this.quickSms.phone).replace(/\D/g, '');
            if (phone.length === 9 && /^7[01378]/.test(phone)) {
                const attachedBlob = (this.hasPhotoFeature && this.photoBlob) ? this.photoBlob : null;
                this.addToStreamingQueue(
                    phone,
                    this.quickSms.description || 'طرد',
                    this.quickSms.recipientName || '',
                    this.quickSms.codAmount || null,
                    this.quickSms.sourceRegion || '',
                    this.quickSms.slotNumber || '',
                    attachedBlob
                );
                this.quickSms.phone = '';
                this.quickSms.description = '';
                this.quickSms.recipientName = '';
                this.quickSms.codAmount = '';
                this.quickSms.slotNumber = '';
                if (this.hasPhotoFeature && typeof this.clearCapturedPhoto === 'function') {
                    this.clearCapturedPhoto();
                }
                this.$nextTick(() => document.getElementById('streaming-phone-input')?.focus());
            } else {
                this.showFeedback('أدخل رقم هاتف صالح', true);
                document.getElementById('streaming-phone-input')?.focus();
            }
        },

        @if($hasParcelPhotoFeature)
        cameraOpen: false,
        cameraStarting: false,
        isCompressingPhoto: false,
        cameraStream: null,
        photoBlob: null,
        photoPreviewUrl: null,
        photoSizeKb: 0,

        async toggleInlineCamera() {
            if (!this.hasPhotoFeature || this.isClosing) return;
            if (this.cameraOpen) {
                this.stopInlineCamera();
                return;
            }
            if (!window.MursalParcelPhoto) {
                this.showFeedback('تعذر تحميل أداة الكاميرا، يرجى تحديث الصفحة.', true);
                return;
            }
            this.cameraOpen = true;
            this.cameraStarting = true;
            await this.$nextTick();
            try {
                this.cameraStream = await window.MursalParcelPhoto.startCamera(this.$refs.parcelCameraVideo, {
                    onAutoStop: () => {
                        this.cameraOpen = false;
                        this.cameraStarting = false;
                        this.cameraStream = null;
                    },
                });
            } catch (err) {
                this.cameraOpen = false;
                this.cameraStream = null;
                this.showFeedback(err?.message || 'تعذر فتح الكاميرا.', true);
            } finally {
                this.cameraStarting = false;
            }
        },

        stopInlineCamera() {
            if (window.MursalParcelPhoto) {
                window.MursalParcelPhoto.stopCamera(this.cameraStream, this.$refs.parcelCameraVideo);
            }
            this.cameraStream = null;
            this.cameraOpen = false;
            this.cameraStarting = false;
        },

        async snapParcelPhoto() {
            if (!this.hasPhotoFeature || !this.cameraOpen || this.isCompressingPhoto || this.isClosing) return;
            if (!window.MursalParcelPhoto || !this.$refs.parcelCameraVideo) return;
            this.isCompressingPhoto = true;
            try {
                const compressed = await window.MursalParcelPhoto.compressParcelImage(this.$refs.parcelCameraVideo, {
                    maxDim: 1024,
                    quality: 0.72,
                    previousPreviewUrl: this.photoPreviewUrl,
                });
                this.photoBlob = compressed.blob;
                this.photoPreviewUrl = compressed.previewUrl;
                this.photoSizeKb = compressed.sizeKb;
            } catch (err) {
                this.showFeedback(err?.message || 'تعذر التقاط الصورة، حاول مجدداً.', true);
            } finally {
                this.isCompressingPhoto = false;
            }
        },

        async onGalleryPhotoSelected(event) {
            if (!this.hasPhotoFeature || this.isClosing || !window.MursalParcelPhoto) return;
            this.isCompressingPhoto = true;
            try {
                const compressed = await window.MursalParcelPhoto.compressFromFileInput(event, {
                    maxDim: 1024,
                    quality: 0.72,
                    previousPreviewUrl: this.photoPreviewUrl,
                });
                if (compressed) {
                    this.photoBlob = compressed.blob;
                    this.photoPreviewUrl = compressed.previewUrl;
                    this.photoSizeKb = compressed.sizeKb;
                }
            } catch (err) {
                this.showFeedback(err?.message || 'تعذر ضغط الصورة المختارة.', true);
            } finally {
                this.isCompressingPhoto = false;
            }
        },

        clearCapturedPhoto() {
            if (this.photoPreviewUrl && window.MursalParcelPhoto) {
                window.MursalParcelPhoto.revokePreviewUrl(this.photoPreviewUrl);
            }
            this.photoBlob = null;
            this.photoPreviewUrl = null;
            this.photoSizeKb = 0;
        },

        teardownPhotoCamera() {
            this.stopInlineCamera();
            this.clearCapturedPhoto();
        },
        @endif

        extractYemeniPhone(rawTel) {
            let digits = this.normalizeText(String(rawTel || '')).replace(/\D/g, '');
            if (!digits) return null;
            if (digits.startsWith('00967')) {
                digits = digits.slice(5);
            } else if (digits.startsWith('967') && digits.length >= 12) {
                digits = digits.slice(3);
            }
            if (digits.startsWith('0') && digits.length === 10) {
                digits = digits.slice(1);
            }
            if (digits.length > 9) {
                const last9 = digits.slice(-9);
                if (/^7[01378]\d{7}$/.test(last9)) {
                    digits = last9;
                }
            }
            return /^7[01378]\d{7}$/.test(digits) ? digits : null;
        },

        applyPickedContact(phone, name = '') {
            this.quickSms.phone = phone;
            if (name) {
                this.quickSms.recipientName = name;
            }
            this.contactPhoneChoices = [];
            this.contactPickedName = '';
            this.favSearchField = null;
            this.$nextTick(() => {
                if (this.$refs.streamingSlotInput) {
                    this.$refs.streamingSlotInput.focus();
                } else if (this.$refs.streamingDescInput) {
                    this.$refs.streamingDescInput.focus();
                    this.$refs.streamingDescInput.select?.();
                }
            });
        },

        async pickFromDeviceContacts() {
            if (!this.supportsContactPicker || this.isPickingContact || this.isClosing) return;
            this.isPickingContact = true;
            this.contactPhoneChoices = [];
            this.favSearchField = null;

            try {
                let props = ['name', 'tel'];
                if (typeof navigator.contacts.getProperties === 'function') {
                    const supported = await navigator.contacts.getProperties().catch(() => ['name', 'tel']);
                    if (Array.isArray(supported) && supported.length) {
                        props = ['name', 'tel'].filter((p) => supported.includes(p));
                        if (!props.includes('tel')) props = ['tel'];
                    }
                }

                const contacts = await navigator.contacts.select(props, { multiple: false });
                if (!Array.isArray(contacts) || contacts.length === 0) {
                    return;
                }

                const picked = contacts[0] || {};
                const rawName = Array.isArray(picked.name) ? (picked.name[0] || '') : (picked.name || '');
                const cleanName = String(rawName || '').trim();
                const rawTels = Array.isArray(picked.tel) ? picked.tel : (picked.tel ? [picked.tel] : []);

                if (rawTels.length === 0) {
                    this.showFeedback('جهة الاتصال المختارة لا تحتوي على رقم هاتف مسجّل.', true);
                    return;
                }

                const uniqueValidPhones = [];
                for (const t of rawTels) {
                    const valid = this.extractYemeniPhone(t);
                    if (valid && !uniqueValidPhones.includes(valid)) {
                        uniqueValidPhones.push(valid);
                    }
                }

                if (uniqueValidPhones.length === 0) {
                    this.showFeedback('الرقم المختار ليس رقم جوال يمني صالح (يجب أن يبدأ بـ 7 ويتكون من 9 أرقام).', true);
                    return;
                }

                if (uniqueValidPhones.length === 1) {
                    this.applyPickedContact(uniqueValidPhones[0], cleanName);
                    return;
                }

                // إذا كان للاسم أكثر من رقم يمني مختلف في الهاتف، نعرض قائمة سريعة للاختيار بلمسة واحدة
                this.contactPickedName = cleanName;
                this.contactPhoneChoices = uniqueValidPhones;
            } catch (err) {
                if (err?.name !== 'AbortError' && err?.name !== 'InvalidStateError') {
                    console.warn('Contact picker error:', err);
                    this.showFeedback('تعذر فتح جهات الاتصال على هذا الجهاز.', true);
                }
            } finally {
                this.isPickingContact = false;
            }
        },

        checkWhatsAppStatus() {
            if (!navigator.onLine) {
                this.waStatusChecked = true;
                return;
            }
            fetch('{{ route('office.whatsapp.status') }}?refresh=1', {
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            })
            .then(r => r.json())
            .then(data => {
                this.isWaConnected = !!(data.connected);
                this.waStatusChecked = true;
                // تحديث القناة بناءً على الحالة الحقيقية من السيرفر
                if (this.isWaConnected) {
                    // إذا الواتساب متصل والقناة الحالية SMS فقط، نرقّيها لـ both
                    if (quickSms.channel === 'sms') {
                        quickSms.channel = 'both';
                    }
                } else {
                    // إذا غير متصل، نرجّع القناة لـ sms
                    if (quickSms.channel === 'whatsapp' || quickSms.channel === 'both') {
                        quickSms.channel = 'sms';
                    }
                }
            })
            .catch(() => { this.waStatusChecked = true; });
        }
    }" 
    x-init="quickSms.channel = isWaConnected ? 'both' : 'sms'; checkWhatsAppStatus(); initFavorites(); $watch('quickSms.open', (val) => { if (!val && hasPhotoFeature && typeof teardownPhotoCamera === 'function') teardownPhotoCamera(); })"
    x-show="quickSms.open" 
    x-cloak 
    class="fixed inset-0 z-50 flex flex-col bg-white lg:dark:bg-slate-950/60"
    @open-quick-sms.window="isClosing = false; contactPhoneChoices = []; contactPickedName = ''; checkWhatsAppStatus(); loadLocalFavorites(); syncFavorites(); openQuickSmsModal()"
    @keydown.escape.window="if (quickSms.open && !isClosing && streamingPendingCount === 0) { if (hasPhotoFeature && typeof teardownPhotoCamera === 'function') teardownPhotoCamera(); resetQuickSms(); }">

    {{-- خلفية التعتيم للشاشات الكبيرة (Desktop) --}}
    <div class="fixed inset-0 bg-slate-950/60 backdrop-blur-sm transition-opacity md:block hidden"
        x-show="quickSms.open" @click="if (!isClosing && streamingPendingCount === 0) { if (hasPhotoFeature && typeof teardownPhotoCamera === 'function') teardownPhotoCamera(); resetQuickSms(); }">
    </div>

    {{-- بطاقة المودال: شاشة كاملة على الجوال (h-[100dvh]) وبطاقة مركزية على الديسكتوب --}}
    <div class="relative w-full h-[100dvh] md:h-auto md:max-h-[90vh] md:max-w-md md:rounded-3xl md:m-auto bg-white lg:dark:bg-[#24303F] lg:dark:border lg:dark:border-slate-700/60 shadow-2xl z-10 flex flex-col overflow-hidden"
        x-show="quickSms.open" x-transition:enter="ease-out duration-250"
        x-transition:enter-start="opacity-0 translate-y-full md:translate-y-4 md:scale-95"
        x-transition:enter-end="opacity-100 translate-y-0 md:scale-100" x-transition:leave="ease-in duration-200"
        x-transition:leave-start="opacity-100 translate-y-0 md:scale-100"
        x-transition:leave-end="opacity-0 translate-y-full md:translate-y-4 md:scale-95">

        {{-- ═══════════════════════════════════
        1. هيدر المودال الثابت بالأعلى
        ═══════════════════════════════════ --}}
        <div
            class="px-4 pt-2.5 pb-2 mb-1.5 flex items-center justify-between border-b border-slate-100 lg:dark:border-slate-700/60 bg-white/95 lg:dark:bg-[#24303F] backdrop-blur-sm shrink-0">
            <div class="flex items-center gap-2">
                <div
                    class="w-8 h-8 rounded-xl bg-secondary/10 border border-secondary/20 text-secondary flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-[17px]">bolt</span>
                </div>
                <div>
                    <h3 class="text-sm font-extrabold text-slate-800 lg:dark:text-slate-100 leading-tight">إرسال سريع</h3>
                    <p class="text-[10px] text-slate-400 leading-tight">إدخال مباشر بالخلفية</p>
                </div>
            </div>

            <div class="flex items-center gap-1.5">
                {{-- عداد مصغر --}}
                <template x-if="streamingQueue.length > 0">
                    <div class="flex items-center gap-1 px-2 py-0.5 rounded-lg bg-emerald-50 border border-emerald-100 lg:dark:bg-emerald-500/15 lg:dark:border-emerald-500/30">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"
                            :class="(streamingPendingCount > 0 || isClosing) && 'animate-pulse bg-amber-500'"></span>
                        <span class="text-[10px] font-extrabold text-emerald-700 lg:dark:text-emerald-400" x-text="streamingSentCount"></span>
                        <span class="text-[10px] text-slate-400">/</span>
                        <span class="text-[10px] font-bold text-slate-500 lg:dark:text-slate-300" x-text="streamingQueue.length"></span>
                    </div>
                </template>

                <button type="button" @click="if (!isClosing) { if (hasPhotoFeature && typeof teardownPhotoCamera === 'function') teardownPhotoCamera(); resetQuickSms(); }" :disabled="isClosing"
                    class="w-7 h-7 rounded-full bg-slate-100 hover:bg-slate-200 text-slate-400 hover:text-slate-600 lg:dark:bg-slate-800 lg:dark:hover:bg-slate-700 lg:dark:text-slate-300 flex items-center justify-center transition-colors disabled:opacity-40 disabled:cursor-not-allowed">
                    <span class="material-symbols-outlined text-[15px]">close</span>
                </button>
            </div>
        </div>

        {{-- اختيار قناة الإرسال (واتساب / SMS / كلاهما) --}}
        <div class="px-4 pb-0 mb-2 bg-white lg:dark:bg-[#24303F] shrink-0">
            <div class="flex p-0.5 bg-slate-100 lg:dark:bg-[#1A222C] rounded-xl border border-slate-200/80 lg:dark:border-slate-700/60">
                <button type="button" 
                    @click="if (isWaConnected) quickSms.channel = 'whatsapp'"
                    :disabled="!isWaConnected"
                    :class="{
                        'bg-white text-emerald-600 shadow-xs border border-emerald-100 lg:dark:bg-[#24303F] lg:dark:text-emerald-400 lg:dark:border-emerald-500/30 font-extrabold': quickSms.channel === 'whatsapp' && isWaConnected,
                        'text-slate-500 hover:text-slate-700 lg:dark:text-slate-400 lg:dark:hover:text-slate-200 font-bold': quickSms.channel !== 'whatsapp' && isWaConnected,
                        'opacity-40 cursor-not-allowed text-slate-400': !isWaConnected
                    }"
                    class="flex-1 py-1 px-2 rounded-lg text-xs flex items-center justify-center gap-1 transition-all"
                    :title="!isWaConnected ? 'خدمة الواتساب غير متصلة حالياً' : 'إرسال عبر الواتساب فقط'">
                    <span class="material-symbols-outlined text-[15px]">chat</span>
                    <span>واتساب</span>
                    <template x-if="!isWaConnected">
                        <span class="material-symbols-outlined text-[12px] text-slate-400">lock</span>
                    </template>
                </button>
                <button type="button" 
                    @click="quickSms.channel = 'sms'"
                    :class="quickSms.channel === 'sms' ? 'bg-white text-blue-600 shadow-xs border border-blue-100 lg:dark:bg-[#24303F] lg:dark:text-blue-400 lg:dark:border-blue-500/30 font-extrabold' : 'text-slate-500 hover:text-slate-700 lg:dark:text-slate-400 lg:dark:hover:text-slate-200 font-bold'"
                    class="flex-1 py-1 px-2 rounded-lg text-xs flex items-center justify-center gap-1 transition-all">
                    <span class="material-symbols-outlined text-[15px]">sms</span>
                    <span>SMS</span>
                </button>
                <button type="button" 
                    @click="if (isWaConnected) quickSms.channel = 'both'"
                    :disabled="!isWaConnected"
                    :class="{
                        'bg-white text-amber-600 shadow-xs border border-amber-100 lg:dark:bg-[#24303F] lg:dark:text-amber-400 lg:dark:border-amber-500/30 font-extrabold': quickSms.channel === 'both' && isWaConnected,
                        'text-slate-500 hover:text-slate-700 lg:dark:text-slate-400 lg:dark:hover:text-slate-200 font-bold': quickSms.channel !== 'both' && isWaConnected,
                        'opacity-40 cursor-not-allowed text-slate-400': !isWaConnected
                    }"
                    class="flex-1 py-1 px-2 rounded-lg text-xs flex items-center justify-center gap-1 transition-all"
                    :title="!isWaConnected ? 'خدمة الواتساب غير متصلة حالياً' : 'إرسال عبر الواتساب و SMS معاً'">
                    <span class="material-symbols-outlined text-[15px]">all_inclusive</span>
                    <span>كلاهما</span>
                    <template x-if="!isWaConnected">
                        <span class="material-symbols-outlined text-[12px] text-slate-400">lock</span>
                    </template>
                </button>
            </div>
            <template x-if="!isWaConnected">
                <p class="text-[10px] text-amber-600 lg:dark:text-amber-400 font-bold mt-1 px-1 flex items-center gap-1">
                    <span class="material-symbols-outlined text-[12px]">info</span>
                    <span>واتساب غير متصل (متاح SMS فقط). يمكنك ربط الجلسة من الإعدادات.</span>
                </p>
            </template>
        </div>

        {{-- ═══════════════════════════════════
        2. حقول الإدخال السريعة (تبقى واضحة أعلى الكيبورد)
        ═══════════════════════════════════ --}}
        <div class="px-4 pb-2 space-y-2 bg-white lg:dark:bg-[#24303F] shrink-0 border-b border-slate-100 lg:dark:border-slate-700/60">

            @php
                $hasSlotNumberFeature = auth('office')->check() && auth('office')->user()->hasFeature('parcel_slot_number');
            @endphp

            {{-- 1. حقل رقم الهاتف (+ رقم الخانة بجانبه عند تفعيل الميزة) --}}
            <div class="relative {{ $hasSlotNumberFeature ? 'grid grid-cols-12 gap-2' : '' }}">
                <div class="relative {{ $hasSlotNumberFeature ? 'col-span-8' : '' }}">
                    <label class="block text-[11px] font-bold text-slate-600 lg:dark:text-slate-300 mb-0.5">رقم الهاتف</label>
                    <div
                        class="relative rounded-2xl border border-slate-200 bg-slate-50/80 focus-within:bg-white lg:dark:bg-[#1A222C] lg:dark:border-slate-700 lg:dark:focus-within:bg-[#1A222C] focus-within:border-secondary focus-within:ring-2 focus-within:ring-secondary/20 transition-all">

                        {{-- زر اختيار رقم من جهات اتصال الهاتف (أندرويد PWA) + علم اليمن ومؤشر الحالة في الجهة اليمنى --}}
                        <div
                            class="absolute right-2 top-1/2 -translate-y-1/2 flex items-center gap-1 select-none z-10">

                            {{-- أيقونة جهات الاتصال (تظهر تلقائياً على جوالات الأندرويد الداعمة لـ Contact Picker API) --}}
                            <button type="button"
                                x-show="supportsContactPicker"
                                x-cloak
                                @mousedown.prevent
                                @click="pickFromDeviceContacts()"
                                :disabled="isClosing || isPickingContact"
                                title="اختيار رقم من جهات اتصال الهاتف"
                                class="w-7 h-7 rounded-xl bg-secondary/15 hover:bg-secondary/25 active:scale-95 text-amber-700 border border-secondary/30 flex items-center justify-center transition-all disabled:opacity-40">
                                <span class="material-symbols-outlined text-[16px]">contacts</span>
                            </button>

                            <span class="text-xs font-bold pointer-events-none px-0.5">🇾🇪</span>

                            {{-- علامة الصح أو الخطأ بجانب العلم مباشرة --}}
                            <template x-if="quickSms.phone.length === 9 && /^7[01378]/.test(normalizeText(quickSms.phone))">
                                <span
                                    class="material-symbols-outlined text-base text-emerald-500 flex items-center pointer-events-none">check_circle</span>
                            </template>
                            <template
                                x-if="quickSms.phone.length > 0 && (quickSms.phone.length < 9 || !/^7[01378]/.test(normalizeText(quickSms.phone)))">
                                <span
                                    class="material-symbols-outlined text-base text-rose-400 flex items-center pointer-events-none">error</span>
                            </template>
                        </div>

                        <input type="tel" id="streaming-phone-input" x-model="quickSms.phone" :disabled="isClosing"
                            @focus="favSearchField = 'phone'"
                            @blur="if (favSearchField === 'phone') favSearchField = null"
                            @input="contactPhoneChoices = []; favSearchField = 'phone'; quickSms.phone = normalizeText(quickSms.phone).replace(/\D/g, '').substring(0, 9)"
                            @keydown.enter.prevent="
                           if (!isClosing && quickSms.phone.length === 9 && /^7[01378]/.test(normalizeText(quickSms.phone))) {
                               favSearchField = null;
                               if ($refs.streamingSlotInput) {
                                   $refs.streamingSlotInput.focus();
                               } else {
                                   $refs.streamingDescInput.focus();
                               }
                           }
                        " dir="ltr" inputmode="numeric" maxlength="9" autocomplete="off"
                            :class="supportsContactPicker
                                ? '{{ $hasSlotNumberFeature ? 'pl-2.5 pr-[5.25rem]' : 'pl-4 pr-24' }}'
                                : '{{ $hasSlotNumberFeature ? 'px-3 pr-14' : 'px-4 pr-16' }}'"
                            class="w-full py-2 text-sm font-mono font-bold text-slate-800 lg:dark:text-slate-100 bg-transparent outline-none placeholder:text-slate-300 lg:dark:placeholder:text-slate-500 placeholder:font-normal disabled:opacity-50"
                            placeholder="7XXXXXXXX" />
                    </div>
                </div>

                @if($hasSlotNumberFeature)
                {{-- حقل رقم الخانة بجانب رقم الهاتف مباشرة --}}
                <div class="col-span-4">
                    <label class="block text-[11px] font-bold text-slate-600 lg:dark:text-slate-300 mb-0.5 flex items-center gap-0.5 truncate">
                        <span class="material-symbols-outlined text-[13px] text-indigo-500 lg:dark:text-indigo-400 shrink-0">grid_view</span>
                        <span class="truncate">رقم الخانة</span>
                    </label>
                    <div
                        class="relative rounded-2xl border border-slate-200 bg-slate-50/80 focus-within:bg-white lg:dark:bg-[#1A222C] lg:dark:border-slate-700 lg:dark:focus-within:bg-[#1A222C] focus-within:border-secondary focus-within:ring-2 focus-within:ring-secondary/20 transition-all">
                        <input type="text" x-ref="streamingSlotInput" x-model="quickSms.slotNumber" :disabled="isClosing"
                            @input="quickSms.slotNumber = normalizeText(quickSms.slotNumber).substring(0, 50)"
                            @keydown.enter.prevent="$refs.streamingDescInput.focus()"
                            dir="ltr" autocomplete="off" maxlength="50"
                            class="w-full py-2 px-2.5 text-sm font-mono font-bold text-center text-slate-800 lg:dark:text-slate-100 bg-transparent outline-none placeholder:text-slate-300 lg:dark:placeholder:text-slate-500 placeholder:font-normal disabled:opacity-50"
                            placeholder="مثال: 12" />
                    </div>
                </div>
                @endif

                @if(auth('office')->check() && auth('office')->user()->hasFeature('vip_customers_tab'))
                {{-- اقتراحات العملاء المميزين عند البحث بالرقم --}}
                <template x-if="favoriteSuggestions('phone').length > 0">
                    <div class="absolute left-0 right-0 top-full mt-1 z-30 bg-white lg:dark:bg-[#24303F] rounded-2xl border border-slate-200 lg:dark:border-slate-700/60 shadow-lg overflow-hidden">
                        <template x-for="fav in favoriteSuggestions('phone')" :key="'fp-' + fav.phone">
                            <button type="button" @mousedown.prevent
                                @click="selectFavorite(fav); $nextTick(() => { if ($refs.streamingSlotInput) { $refs.streamingSlotInput.focus(); } else { $refs.streamingDescInput.focus(); $refs.streamingDescInput.select(); } })"
                                class="w-full flex items-center gap-2 px-3 py-2 text-right hover:bg-amber-50 active:bg-amber-100 lg:dark:hover:bg-slate-700/50 border-b border-slate-50 lg:dark:border-slate-700/50 last:border-b-0 transition-colors">
                                <span class="material-symbols-outlined text-[16px] text-amber-500">star</span>
                                <span class="flex-1 truncate text-xs font-bold text-slate-700 lg:dark:text-slate-100" x-text="fav.name"></span>
                                <span class="text-xs font-mono font-bold text-slate-500 lg:dark:text-slate-400" dir="ltr" x-text="fav.phone"></span>
                            </button>
                        </template>
                    </div>
                </template>
                @endif

                {{-- قائمة سريعة لاختيار الرقم إذا كان لجهة الاتصال المختارة أكثر من رقم جوال يمني --}}
                <template x-if="contactPhoneChoices.length > 1">
                    <div @click.outside="contactPhoneChoices = []"
                         class="absolute left-0 right-0 top-full mt-1 z-30 bg-white lg:dark:bg-[#24303F] rounded-2xl border border-amber-300 lg:dark:border-amber-500/40 shadow-xl overflow-hidden">
                        <div class="px-3 py-1.5 bg-amber-50/80 border-b border-amber-100 flex items-center justify-between">
                            <span class="text-[11px] font-extrabold text-amber-900 truncate"
                                  x-text="contactPickedName ? ('اختر رقماً لـ: ' + contactPickedName) : 'اختر الرقم المطلوب'"></span>
                            <button type="button" @click="contactPhoneChoices = []" class="text-amber-700 text-xs font-bold px-1">✕</button>
                        </div>
                        <template x-for="num in contactPhoneChoices" :key="'cp-' + num">
                            <button type="button"
                                    @click="applyPickedContact(num, contactPickedName)"
                                    class="w-full flex items-center justify-between px-3.5 py-2.5 hover:bg-amber-50 active:bg-amber-100 border-b border-slate-100 last:border-b-0 transition-colors">
                                <span class="flex items-center gap-1.5 text-xs font-bold text-slate-700">
                                    <span class="material-symbols-outlined text-[16px] text-secondary">phone_iphone</span>
                                    <span x-text="contactPickedName || 'رقم جوال'"></span>
                                </span>
                                <span class="text-xs font-mono font-extrabold text-primary dir-ltr" x-text="num"></span>
                            </button>
                        </template>
                    </div>
                </template>
            </div>

            {{-- 2. صف نوع الطرد + اسم المستلم (اختياري) --}}
            <div class="relative grid grid-cols-2 gap-2">
                <div>
                    <label class="block text-[11px] font-bold text-slate-600 lg:dark:text-slate-300 mb-0.5">نوع الطرد</label>
                    <input type="text" x-ref="streamingDescInput" x-model="quickSms.description" :disabled="isClosing" @keydown.enter.prevent="submitQuickSmsEntry()" dir="rtl" autocomplete="off"
                        class="w-full py-2 px-3 text-xs font-bold text-slate-700 rounded-2xl border border-slate-200 bg-slate-50/80 focus-within:bg-white lg:dark:bg-[#1A222C] lg:dark:border-slate-700 lg:dark:text-slate-100 outline-none focus:border-secondary focus:ring-2 focus:ring-secondary/20 placeholder:text-slate-300 lg:dark:placeholder:text-slate-500 transition-all disabled:opacity-50"
                        placeholder="طرد" />
                </div>

                <div>
                    <label class="block text-[11px] font-bold text-slate-600 lg:dark:text-slate-300 mb-0.5">
                        اسم المستلم <span class="text-[10px] font-normal text-slate-400">(اختياري)</span>
                    </label>
                    <input type="text" x-ref="streamingRecipientInput" x-model="quickSms.recipientName" :disabled="isClosing"
                        @focus="favSearchField = 'name'"
                        @blur="if (favSearchField === 'name') favSearchField = null"
                        @input="favSearchField = 'name'"
                        @keydown.enter.prevent="submitQuickSmsEntry()" dir="rtl" autocomplete="off"
                        class="w-full py-2 px-3 text-xs font-bold text-slate-700 rounded-2xl border border-slate-200 bg-slate-50/80 focus-within:bg-white lg:dark:bg-[#1A222C] lg:dark:border-slate-700 lg:dark:text-slate-100 outline-none focus:border-secondary focus:ring-2 focus:ring-secondary/20 placeholder:text-slate-300 lg:dark:placeholder:text-slate-500 transition-all disabled:opacity-50"
                        placeholder="بدون اسم" />
                </div>

                @if(auth('office')->check() && auth('office')->user()->hasFeature('vip_customers_tab'))
                {{-- اقتراحات العملاء المميزين عند البحث بالاسم --}}
                <template x-if="favoriteSuggestions('name').length > 0">
                    <div class="absolute left-0 right-0 top-full mt-1 z-30 bg-white lg:dark:bg-[#24303F] rounded-2xl border border-slate-200 lg:dark:border-slate-700/60 shadow-lg overflow-hidden">
                        <template x-for="fav in favoriteSuggestions('name')" :key="'fn-' + fav.phone">
                            <button type="button" @mousedown.prevent
                                @click="selectFavorite(fav); $nextTick(() => { $refs.streamingDescInput.focus(); $refs.streamingDescInput.select(); })"
                                class="w-full flex items-center gap-2 px-3 py-2 text-right hover:bg-amber-50 active:bg-amber-100 lg:dark:hover:bg-slate-700/50 border-b border-slate-50 lg:dark:border-slate-700/50 last:border-b-0 transition-colors">
                                <span class="material-symbols-outlined text-[16px] text-amber-500">star</span>
                                <span class="flex-1 truncate text-xs font-bold text-slate-700 lg:dark:text-slate-100" x-text="fav.name"></span>
                                <span class="text-xs font-mono font-bold text-slate-500 lg:dark:text-slate-400" dir="ltr" x-text="fav.phone"></span>
                            </button>
                        </template>
                    </div>
                </template>
                @endif
            </div>

            {{-- 3. أزرار الاختصار السريع لنوع الطرد (مباشرة أسفل حقل نوع الطرد) --}}
            <div x-data="{
                catalog: {
                    'كيس': ['أبيض', 'أسود', 'أزرق', 'أحمر', 'بني', 'بنفسجي', 'أصفر', 'وردي', 'رمادي', 'شفاف'],
                    'ضرف': ['أبيض', 'كاكي'],
                    'كرتون': ['كاكي', 'أبيض']
                },
                sizes: ['كبير', 'وسط', 'صغير'],
                norm(str) {
                    return (str || '').replace(/[أإآ]/g, 'ا');
                },
                get activeCategory() {
                    const desc = (this.quickSms?.description || '').trim();
                    if (desc === 'ظرف' || desc.startsWith('ظرف ')) return 'ضرف';
                    return Object.keys(this.catalog).find(cat => desc === cat || desc.startsWith(cat + ' ')) || null;
                },
                get activeColor() {
                    if (!this.activeCategory) return null;
                    const parts = (this.quickSms?.description || '').trim().split(/\s+/);
                    if (parts.length < 2) return null;
                    const colors = this.catalog[this.activeCategory] || [];
                    return colors.find(c => this.norm(c) === this.norm(parts[1])) || null;
                },
                get activeSize() {
                    if (!this.activeColor) return null;
                    const parts = (this.quickSms?.description || '').trim().split(/\s+/);
                    if (parts.length < 3) return null;
                    return this.sizes.find(s => s === parts[2]) || null;
                }
            }" class="mt-1.5 mb-1 flex items-center gap-1.5 overflow-x-auto pb-0.5 scrollbar-none">

                {{-- المستوى 1: الفئات الرئيسية (كيس، ضرف، كرتون) --}}
                <template x-if="!activeCategory">
                    <div class="flex items-center gap-1.5 shrink-0">
                        <template x-for="cat in Object.keys(catalog)" :key="cat">
                            <button type="button" :disabled="isClosing" @click="
                                quickSms.description = cat + ' ';
                                $refs.streamingDescInput.focus();
                            " class="py-1 px-2.5 rounded-xl bg-slate-100 hover:bg-secondary/10 hover:text-secondary text-slate-700 lg:dark:bg-slate-800 lg:dark:text-slate-200 lg:dark:hover:bg-amber-500/20 lg:dark:hover:text-amber-300 text-[11px] font-bold shrink-0 transition-colors active:scale-95 disabled:opacity-40 flex items-center gap-1">
                                <span x-text="cat"></span>
                                <span class="text-[9px] text-slate-400">◀</span>
                            </button>
                        </template>
                    </div>
                </template>

                {{-- المستوى 2: اختيار اللون للفئة المختارة --}}
                <template x-if="activeCategory && !activeColor">
                    <div class="flex items-center gap-1.5 shrink-0">
                        <button type="button" :disabled="isClosing" @click="
                            quickSms.description = '';
                            $refs.streamingDescInput.focus();
                        " class="py-1 px-2 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-600 lg:dark:bg-rose-500/15 lg:dark:text-rose-400 text-[11px] font-bold shrink-0 transition-colors active:scale-95 disabled:opacity-40" title="تغيير النوع">
                            <span x-text="activeCategory + ' ✕'"></span>
                        </button>

                        <template x-for="color in catalog[activeCategory]" :key="color">
                            <button type="button" :disabled="isClosing" @click="
                                quickSms.description = activeCategory + ' ' + color;
                                $refs.streamingDescInput.focus();
                            " class="py-1 px-2.5 rounded-xl bg-slate-100 hover:bg-secondary/10 hover:text-secondary text-slate-700 lg:dark:bg-slate-800 lg:dark:text-slate-200 lg:dark:hover:bg-amber-500/20 lg:dark:hover:text-amber-300 text-[11px] font-bold shrink-0 transition-colors active:scale-95 disabled:opacity-40 flex items-center gap-1">
                                <span x-text="color"></span>
                                <span class="text-[9px] text-slate-400">◀</span>
                            </button>
                        </template>
                    </div>
                </template>

                {{-- المستوى 3: اختيار الحجم (كبير، وسط، صغير) بعد اختيار اللون --}}
                <template x-if="activeCategory && activeColor">
                    <div class="flex items-center gap-1.5 shrink-0">
                        <button type="button" :disabled="isClosing" @click="
                            quickSms.description = '';
                            $refs.streamingDescInput.focus();
                        " class="py-1 px-2 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-600 lg:dark:bg-rose-500/15 lg:dark:text-rose-400 text-[11px] font-bold shrink-0 transition-colors active:scale-95 disabled:opacity-40" title="تغيير الفئة">
                            <span x-text="activeCategory + ' ✕'"></span>
                        </button>

                        <button type="button" :disabled="isClosing" @click="
                            quickSms.description = activeCategory + ' ';
                            $refs.streamingDescInput.focus();
                        " class="py-1 px-2 rounded-xl bg-amber-50 hover:bg-amber-100 text-amber-700 lg:dark:bg-amber-500/15 lg:dark:text-amber-300 text-[11px] font-bold shrink-0 transition-colors active:scale-95 disabled:opacity-40" title="تغيير اللون">
                            <span x-text="activeColor + ' ✕'"></span>
                        </button>

                        <template x-for="size in sizes" :key="size">
                            <button type="button" :disabled="isClosing" @click="
                                quickSms.description = activeCategory + ' ' + activeColor + ' ' + size;
                                $refs.streamingDescInput.focus();
                            " :class="activeSize === size
                                ? 'bg-secondary text-white shadow-sm'
                                : 'bg-slate-100 hover:bg-secondary/10 hover:text-secondary text-slate-700 lg:dark:bg-slate-800 lg:dark:text-slate-200 lg:dark:hover:bg-amber-500/20 lg:dark:hover:text-amber-300'"
                            class="py-1 px-2.5 rounded-xl text-[11px] font-bold shrink-0 transition-colors active:scale-95 disabled:opacity-40">
                                <span x-text="size"></span>
                            </button>
                        </template>
                    </div>
                </template>
            </div>

            @php
                $hasSourceRegionFeature = auth('office')->check() && auth('office')->user()->hasFeature('parcel_source_region');
                $hasCodAmountFeature    = auth('office')->check() && auth('office')->user()->hasFeature('parcel_cod_amount');
            @endphp

            @if($hasSourceRegionFeature || $hasCodAmountFeature)
            {{-- 4. صف منطقة قدوم الطرد + المبلغ المطلوب عند التسليم (عمودين عند تفعيلهما معاً) --}}
            <div class="relative grid {{ ($hasSourceRegionFeature && $hasCodAmountFeature) ? 'grid-cols-2' : 'grid-cols-1' }} gap-2">
                @if($hasSourceRegionFeature)
                {{-- حقل اختيار المنطقة القادم منها الطرد (سليكت مع بحث بالكتابة) --}}
                <div x-data="{
                    regionOpen: false,
                    regionSearch: '',
                    defaultRegions: [
                        'صنعاء', 'عدن', 'تعز', 'حضرموت - المكلا', 'حضرموت - سيئون', 'إب', 'الحديدة',
                        'مأرب', 'ذمار', 'شبوة', 'لحج', 'أبين', 'الضالع', 'المهرة', 'البيضاء',
                        'حجة', 'عمران', 'صعدة', 'الجوف', 'المحويت', 'ريمة', 'سقطرى',
                        'الرياض', 'جدة', 'مكة المكرمة', 'شرورة'
                    ],
                    normRegion(s) {
                        return String(s || '').toLowerCase().replace(/[أإآ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي').trim();
                    },
                    get filteredRegions() {
                        const q = this.normRegion(this.regionSearch);
                        if (!q) return this.defaultRegions;
                        return this.defaultRegions.filter(r => this.normRegion(r).includes(q));
                    },
                    chooseRegion(val) {
                        quickSms.sourceRegion = val;
                        this.regionSearch = '';
                        this.regionOpen = false;
                    }
                }" class="relative min-w-0" @click.outside="regionOpen = false">
                    <label class="block text-[11px] font-bold text-slate-600 lg:dark:text-slate-300 mb-0.5 flex items-center justify-between gap-1">
                        <span class="flex items-center gap-0.5 truncate">
                            <span class="material-symbols-outlined text-[14px] text-purple-600 lg:dark:text-purple-400 shrink-0">location_on</span>
                            <span class="truncate">منطقة القدوم <span class="text-[10px] font-normal text-slate-400">(اختياري)</span></span>
                        </span>
                        <template x-if="quickSms.sourceRegion">
                            <button type="button" @click="quickSms.sourceRegion = ''; regionSearch = ''"
                                    class="text-[10px] font-bold text-rose-500 hover:text-rose-700 shrink-0">✕</button>
                        </template>
                    </label>

                    <div class="relative rounded-2xl border border-slate-200 bg-slate-50/80 focus-within:bg-white lg:dark:bg-[#1A222C] lg:dark:border-slate-700 lg:dark:focus-within:bg-[#1A222C] focus-within:border-secondary focus-within:ring-2 focus-within:ring-secondary/20 transition-all">
                        <input type="text"
                               :value="regionOpen ? regionSearch : (quickSms.sourceRegion || '')"
                               @focus="regionOpen = true; regionSearch = ''"
                               @input="regionOpen = true; regionSearch = $event.target.value; quickSms.sourceRegion = $event.target.value.trim()"
                               @keydown.enter.prevent="regionOpen = false"
                               :disabled="isClosing"
                               dir="rtl"
                               autocomplete="off"
                               placeholder="اختر المنطقة..."
                               class="w-full py-2 pr-3 pl-8 text-xs font-bold text-slate-800 lg:dark:text-slate-100 bg-transparent outline-none placeholder:text-slate-400 lg:dark:placeholder:text-slate-500 placeholder:font-normal disabled:opacity-50" />
                        <button type="button"
                                @click="regionOpen = !regionOpen; if (regionOpen) regionSearch = ''"
                                class="absolute left-2 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 flex items-center">
                            <span class="material-symbols-outlined text-base" x-text="regionOpen ? 'expand_less' : 'expand_more'"></span>
                        </button>
                    </div>

                    <div x-show="regionOpen"
                         x-cloak
                         x-transition
                         class="absolute left-0 right-0 top-full mt-1 z-30 max-h-44 overflow-y-auto bg-white lg:dark:bg-[#24303F] rounded-2xl border border-slate-200 lg:dark:border-slate-700/60 shadow-xl divide-y divide-slate-50 lg:dark:divide-slate-700/50">
                        <template x-for="reg in filteredRegions" :key="reg">
                            <button type="button"
                                    @mousedown.prevent
                                    @click="chooseRegion(reg)"
                                    :class="quickSms.sourceRegion === reg ? 'bg-purple-50 text-purple-800 lg:dark:bg-purple-500/20 lg:dark:text-purple-300 font-extrabold' : 'text-slate-700 hover:bg-slate-50 lg:dark:text-slate-200 lg:dark:hover:bg-slate-700/50 font-bold'"
                                    class="w-full px-3 py-2 text-right text-xs flex items-center justify-between transition-colors">
                                <span x-text="reg" class="truncate"></span>
                                <template x-if="quickSms.sourceRegion === reg">
                                    <span class="material-symbols-outlined text-sm text-purple-600 lg:dark:text-purple-400 shrink-0">check</span>
                                </template>
                            </button>
                        </template>

                        <template x-if="regionSearch.trim() !== '' && !filteredRegions.includes(regionSearch.trim())">
                            <button type="button"
                                    @mousedown.prevent
                                    @click="chooseRegion(regionSearch.trim())"
                                    class="w-full px-3 py-2 text-right text-xs font-extrabold text-secondary bg-amber-50/50 hover:bg-amber-50 lg:dark:bg-amber-500/15 lg:dark:hover:bg-amber-500/25 flex items-center gap-1">
                                <span class="material-symbols-outlined text-sm shrink-0">add_location_alt</span>
                                <span class="truncate" x-text="'اعتماد: ' + regionSearch.trim()"></span>
                            </button>
                        </template>
                    </div>
                </div>
                @endif

                @if($hasCodAmountFeature)
                {{-- حقل المبلغ المطلوب عند التسليم (اختياري) --}}
                <div class="relative min-w-0">
                    <label class="block text-[11px] font-bold text-amber-700 lg:dark:text-amber-400 mb-0.5 flex items-center justify-between gap-1">
                        <span class="flex items-center gap-0.5 truncate">
                            <span class="material-symbols-outlined text-[14px] text-amber-600 lg:dark:text-amber-400 shrink-0">payments</span>
                            <span class="truncate">مبلغ التسليم <span class="text-[10px] font-normal text-slate-400">(اختياري)</span></span>
                        </span>
                        <span class="text-[10px] font-mono text-amber-700 lg:dark:text-amber-300 font-bold shrink-0" x-show="quickSms.codAmount && Number(quickSms.codAmount) > 0" x-text="Number(quickSms.codAmount).toLocaleString('en-US')"></span>
                    </label>
                    <div class="relative rounded-2xl border border-slate-200 bg-slate-50/80 focus-within:bg-white lg:dark:bg-[#1A222C] lg:dark:border-slate-700 lg:dark:focus-within:bg-[#1A222C] focus-within:border-secondary focus-within:ring-2 focus-within:ring-secondary/20 transition-all">
                        <input type="number" step="any" min="0" inputmode="numeric"
                               x-ref="streamingCodInput"
                               x-model="quickSms.codAmount"
                               :disabled="isClosing"
                               @keydown.enter.prevent="submitQuickSmsEntry()"
                               dir="ltr"
                               class="w-full py-2 px-3 pl-9 text-xs font-mono font-bold text-slate-800 lg:dark:text-slate-100 bg-transparent outline-none placeholder:text-slate-300 lg:dark:placeholder:text-slate-500 placeholder:font-normal disabled:opacity-50"
                               placeholder="مثال: 5000" />
                        <span class="absolute left-2.5 top-1/2 -translate-y-1/2 text-[10px] font-bold text-slate-400 select-none pointer-events-none">ر.ي</span>
                    </div>
                </div>
                @endif
            </div>
            @endif

            @if($hasParcelPhotoFeature)
            {{-- شريط التصوير المدمج السريع للطرد (يظهر فقط للمكاتب المفعّلة لها parcel_photo) --}}
            <div x-show="hasPhotoFeature" class="space-y-1.5">
                <div class="flex items-center justify-between gap-1.5 px-2.5 py-1.5 rounded-2xl border border-slate-200/90 bg-slate-50/80 lg:dark:bg-[#1A222C] lg:dark:border-slate-700/80">
                    <div class="flex items-center gap-1.5 min-w-0">
                        <button type="button"
                                data-parcel-camera-toggle="true"
                                @click="toggleInlineCamera()"
                                :disabled="isClosing || isCompressingPhoto"
                                :class="cameraOpen
                                    ? 'bg-teal-600 text-white border-teal-600 shadow-xs'
                                    : (photoPreviewUrl
                                        ? 'bg-emerald-50 text-emerald-700 border-emerald-200 lg:dark:bg-emerald-500/15 lg:dark:text-emerald-300 lg:dark:border-emerald-500/30'
                                        : 'bg-white hover:bg-slate-100 text-slate-700 border-slate-200 lg:dark:bg-[#24303F] lg:dark:text-slate-200 lg:dark:border-slate-600')"
                                class="h-8 px-2.5 rounded-xl border text-[11px] font-extrabold inline-flex items-center gap-1 transition-all active:scale-95 disabled:opacity-50 shrink-0">
                            <span class="material-symbols-outlined text-[15px]" x-text="cameraOpen ? 'videocam_off' : 'photo_camera'"></span>
                            <span x-text="cameraOpen ? 'إغلاق الكاميرا' : (photoPreviewUrl ? 'إعادة تصوير' : 'تصوير الطرد')"></span>
                        </button>

                        <button type="button"
                                data-parcel-gallery-btn="true"
                                @click="$refs.parcelGalleryInput?.click()"
                                :disabled="isClosing || isCompressingPhoto"
                                title="اختيار صورة من المعرض"
                                class="h-8 px-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-100 text-slate-600 lg:dark:bg-[#24303F] lg:dark:border-slate-600 lg:dark:text-slate-300 text-[11px] font-bold inline-flex items-center gap-1 transition-all active:scale-95 disabled:opacity-50 shrink-0">
                            <span class="material-symbols-outlined text-[15px]">image</span>
                            <span class="hidden sm:inline">المعرض</span>
                        </button>

                        <input type="file"
                               x-ref="parcelGalleryInput"
                               accept="image/*"
                               class="hidden"
                               @change="onGalleryPhotoSelected($event)" />
                    </div>

                    {{-- المعاينة المصغرة وحجم الصورة بعد الضغط --}}
                    <template x-if="photoPreviewUrl">
                        <div class="flex items-center gap-1.5 bg-emerald-50/90 lg:dark:bg-emerald-500/15 border border-emerald-200 lg:dark:border-emerald-500/30 rounded-xl pl-1.5 pr-1 py-0.5 shrink-0">
                            <img :src="photoPreviewUrl"
                                 alt="صورة الطرد"
                                 class="w-7 h-7 rounded-lg object-cover border border-emerald-300/80 shrink-0" />
                            <div class="leading-tight">
                                <span class="block text-[10px] font-extrabold text-emerald-800 lg:dark:text-emerald-300">جاهزة</span>
                                <span class="block text-[9px] font-mono font-bold text-emerald-600 lg:dark:text-emerald-400 dir-ltr" x-text="photoSizeKb + ' KB'"></span>
                            </div>
                            <button type="button"
                                    @click="clearCapturedPhoto()"
                                    title="حذف الصورة المرفقة"
                                    class="w-5 h-5 rounded-full bg-rose-100 hover:bg-rose-200 text-rose-700 lg:dark:bg-rose-500/25 lg:dark:text-rose-300 text-[10px] font-black flex items-center justify-center transition-colors">
                                ✕
                            </button>
                        </div>
                    </template>

                    <template x-if="!photoPreviewUrl && !cameraOpen">
                        <span class="text-[10px] text-slate-400 truncate">تُضغط وتُرسل مع الواتساب</span>
                    </template>
                </div>

                {{-- نافذة معاينة الكاميرا المدمجة WebRTC (بدون مغادرة المودال) --}}
                <div x-show="cameraOpen"
                     x-cloak
                     class="relative w-full h-36 md:h-40 rounded-2xl overflow-hidden bg-slate-950 border border-slate-800 shadow-inner">
                    <video x-ref="parcelCameraVideo"
                           playsinline
                           muted
                           autoplay
                           class="w-full h-full object-cover"></video>

                    <div x-show="cameraStarting"
                         class="absolute inset-0 bg-slate-950/80 flex flex-col items-center justify-center text-white gap-1.5">
                        <span class="w-5 h-5 border-2 border-amber-400 border-t-transparent rounded-full animate-spin"></span>
                        <span class="text-[11px] font-bold text-slate-200">جاري تشغيل الكاميرا...</span>
                    </div>

                    <button type="button"
                            @click="stopInlineCamera()"
                            title="إغلاق الكاميرا"
                            class="absolute top-2 left-2 w-7 h-7 rounded-full bg-slate-900/75 hover:bg-slate-900 text-white text-xs font-bold flex items-center justify-center backdrop-blur-xs">
                        ✕
                    </button>

                    {{-- زر الالتقاط الدائري الفوري بلمسة واحدة --}}
                    <div class="absolute bottom-2 inset-x-0 flex items-center justify-center pointer-events-none">
                        <button type="button"
                                @click="snapParcelPhoto()"
                                :disabled="cameraStarting || isCompressingPhoto"
                                title="التقاط صورة الطرد"
                                class="pointer-events-auto w-12 h-12 rounded-full bg-white/95 hover:bg-white p-1 shadow-lg ring-2 ring-amber-400 active:scale-90 transition-all flex items-center justify-center disabled:opacity-50">
                            <span class="w-full h-full rounded-full flex items-center justify-center text-white transition-colors"
                                  :class="photoPreviewUrl ? 'bg-emerald-600' : 'bg-secondary'">
                                <span class="material-symbols-outlined text-[20px]">photo_camera</span>
                            </span>
                        </button>
                    </div>
                </div>
            </div>
            @endif

            {{-- 5. زر الإرسال/الإضافة البرتقالي الرئيسي أسفل حقل المبلغ مباشرة --}}
            <button type="button" @click="submitQuickSmsEntry()" :disabled="quickSms.phone.length < 9 || isClosing"
                class="w-full py-2.5 px-4 bg-secondary hover:bg-amber-500 active:scale-[0.98] text-white font-extrabold text-xs rounded-xl shadow-md shadow-secondary/20 flex items-center justify-center gap-1.5 transition-all disabled:opacity-30 disabled:cursor-not-allowed">
                <span class="material-symbols-outlined text-base">add_circle</span>
                <span>إضافة واعتماد الطرد (Enter)</span>
            </button>
        </div>


        {{-- ═══════════════════════════════════
        3. القائمة الحية (Scrollable Area)
        ═══════════════════════════════════ --}}
        <div class="flex-1 overflow-y-auto px-4 py-2.5 space-y-1.5 min-h-0 bg-slate-50/50 lg:dark:bg-[#1A222C]">
            {{-- حالة عدم وجود طرود --}}
            <div x-show="streamingQueue.length === 0"
                class="flex flex-col items-center justify-center h-full min-h-[140px] text-center text-slate-400">
                <span class="material-symbols-outlined text-3xl mb-1 text-slate-300 lg:dark:text-slate-600">playlist_add</span>
                <p class="text-xs font-bold text-slate-500 lg:dark:text-slate-300">القائمة فارغة حالياً</p>
                <p class="text-[10px] text-slate-400">الطرود التي تدخلها ستظهر هنا وتُرسل مباشرة</p>
            </div>

            {{-- بنود الطرود المضافة --}}
            <template x-for="entry in streamingQueue" :key="entry.id">
                <div class="flex items-center gap-2.5 bg-white lg:dark:bg-[#24303F] rounded-xl px-3 py-2 border shadow-2xs transition-all"
                    :class="{
                         'border-slate-100 lg:dark:border-slate-700/60': entry.status === 'pending',
                         'border-emerald-200 bg-emerald-50/30 lg:dark:border-emerald-500/30 lg:dark:bg-emerald-500/10': entry.status === 'success',
                         'border-rose-200 bg-rose-50/30 lg:dark:border-rose-500/30 lg:dark:bg-rose-500/10': entry.status === 'failed',
                     }">

                    {{-- أيقونة الحالة --}}
                    <div class="shrink-0 w-6 h-6 rounded-lg flex items-center justify-center" :class="{
                             'bg-amber-100': entry.status === 'pending',
                             'bg-emerald-100': entry.status === 'success',
                             'bg-rose-100': entry.status === 'failed',
                         }">
                        <template x-if="entry.status === 'pending'">
                            <span
                                class="w-3.5 h-3.5 border-2 border-amber-500 border-t-transparent rounded-full animate-spin"></span>
                        </template>
                        <template x-if="entry.status === 'success'">
                            <span class="material-symbols-outlined text-sm text-emerald-600">check_circle</span>
                        </template>
                        <template x-if="entry.status === 'failed'">
                            <span class="material-symbols-outlined text-sm text-rose-500">error</span>
                        </template>
                    </div>

                    {{-- رقم الهاتف --}}
                    <span class="text-xs font-mono font-bold text-slate-700 lg:dark:text-slate-100 dir-ltr shrink-0"
                        x-text="entry.phone"></span>

                    {{-- نوع الطرد واسم المستلم إن وُجد --}}
                    <span class="text-[11px] font-bold text-slate-500 lg:dark:text-slate-400 flex-1 truncate"
                        x-text="entry.recipientName ? (entry.description + ' • ' + entry.recipientName) : entry.description"></span>

                    @if($hasParcelPhotoFeature)
                    <template x-if="entry.hasPhoto">
                        <span title="مرفق صورة للطرد"
                              class="px-1.5 py-0.5 rounded-md bg-teal-50 text-teal-700 border border-teal-200 lg:dark:bg-teal-500/15 lg:dark:text-teal-300 lg:dark:border-teal-500/30 text-[10px] font-bold shrink-0 inline-flex items-center">
                            <span class="material-symbols-outlined text-[12px]">photo_camera</span>
                        </span>
                    </template>
                    @endif

                    @if(auth('office')->check() && auth('office')->user()->hasFeature('parcel_slot_number'))
                    <template x-if="entry.slotNumber">
                        <span class="px-1.5 py-0.5 rounded-md bg-indigo-50 text-indigo-700 border border-indigo-200 lg:dark:bg-indigo-500/15 lg:dark:text-indigo-300 lg:dark:border-indigo-500/30 text-[10px] font-bold font-mono shrink-0 flex items-center gap-0.5">
                            <span class="material-symbols-outlined text-[11px]">grid_view</span>
                            <span x-text="'#' + entry.slotNumber"></span>
                        </span>
                    </template>
                    @endif

                    @if(auth('office')->check() && auth('office')->user()->hasFeature('parcel_source_region'))
                    <template x-if="entry.sourceRegion">
                        <span class="px-1.5 py-0.5 rounded-md bg-purple-50 text-purple-700 border border-purple-200 lg:dark:bg-purple-500/15 lg:dark:text-purple-300 lg:dark:border-purple-500/30 text-[10px] font-bold shrink-0 flex items-center gap-0.5">
                            <span class="material-symbols-outlined text-[11px]">location_on</span>
                            <span x-text="entry.sourceRegion"></span>
                        </span>
                    </template>
                    @endif

                    @if(auth('office')->check() && auth('office')->user()->hasFeature('parcel_cod_amount'))
                    {{-- شارة المبلغ المطلوب عند التسليم في القائمة الحية --}}
                    <template x-if="entry.codAmount && Number(entry.codAmount) > 0">
                        <span class="px-1.5 py-0.5 rounded-md bg-amber-50 text-amber-700 border border-amber-200 lg:dark:bg-amber-500/15 lg:dark:text-amber-300 lg:dark:border-amber-500/30 text-[10px] font-bold font-mono shrink-0 flex items-center gap-0.5" dir="ltr">
                            <span>💰</span>
                            <span x-text="Number(entry.codAmount).toLocaleString('en-US')"></span>
                            <span>ر.ي</span>
                        </span>
                    </template>
                    @endif

                    {{-- زر إعادة المحاولة --}}
                    <template x-if="entry.status === 'failed'">
                        <button type="button" @click="retryStreamingEntry(entry)" :disabled="isClosing"
                            class="shrink-0 px-2 py-1 rounded-lg bg-rose-100 hover:bg-rose-200 text-rose-600 lg:dark:bg-rose-500/20 lg:dark:text-rose-400 text-[10px] font-bold flex items-center gap-0.5 disabled:opacity-40">
                            <span class="material-symbols-outlined text-xs">refresh</span>
                            <span>إعادة</span>
                        </button>
                    </template>

                    {{-- مؤشرات نجاح الإرسال (واتساب / SMS) --}}
                    <div class="shrink-0 flex items-center gap-1">
                        <template x-if="entry.status === 'success' && entry.whatsappSent">
                            <span class="px-1.5 py-0.5 rounded-md bg-emerald-50 text-emerald-700 border border-emerald-200 lg:dark:bg-emerald-500/15 lg:dark:text-emerald-400 lg:dark:border-emerald-500/30 text-[10px] font-bold">واتساب ✓</span>
                        </template>
                        <template x-if="entry.status === 'success' && entry.whatsappQueued && !entry.whatsappSent">
                            <span class="px-1.5 py-0.5 rounded-md bg-amber-50 text-amber-700 border border-amber-200 lg:dark:bg-amber-500/15 lg:dark:text-amber-300 lg:dark:border-amber-500/30 text-[10px] font-bold" title="سيُرسل إشعار الواتساب تلقائياً خلال دقائق لحماية رقم المكتب من الحظر">واتساب ⏳ مجدول</span>
                        </template>
                        <template x-if="entry.status === 'success' && entry.smsSent">
                            <span class="px-1.5 py-0.5 rounded-md bg-blue-50 text-blue-700 border border-blue-200 lg:dark:bg-blue-500/15 lg:dark:text-blue-400 lg:dark:border-blue-500/30 text-[10px] font-bold">SMS ✓</span>
                        </template>

                        @if(auth('office')->check() && auth('office')->user()->hasFeature('vip_customers_tab'))
                        {{-- إضافة كعميل مميز (يتطلب اسم + رقم) --}}
                        <template x-if="canAddFavorite(entry) && isFavoritePhone(entry.phone)">
                            <span class="w-6 h-6 rounded-md bg-amber-50 border border-amber-200 lg:dark:bg-amber-500/15 lg:dark:border-amber-500/30 text-amber-500 flex items-center justify-center" title="عميل مميز">
                                <span class="material-symbols-outlined text-[14px]" style="font-variation-settings: 'FILL' 1;">star</span>
                            </span>
                        </template>
                        <template x-if="canAddFavorite(entry) && !isFavoritePhone(entry.phone)">
                            <button type="button" @click="addFavoriteFromEntry(entry)"
                                :disabled="savingFavoritePhone === entry.phone"
                                class="w-6 h-6 rounded-md bg-slate-100 hover:bg-amber-100 hover:text-amber-600 text-slate-500 border border-slate-200 lg:dark:bg-slate-800 lg:dark:border-slate-700 lg:dark:text-slate-300 lg:dark:hover:bg-amber-500/20 lg:dark:hover:text-amber-300 flex items-center justify-center transition-colors active:scale-90 disabled:opacity-40"
                                title="إضافة كعميل مميز">
                                <span class="material-symbols-outlined text-[14px]">person_add</span>
                            </button>
                        </template>
                        @endif
                    </div>
                </div>
            </template>
        </div>

        {{-- ═══════════════════════════════════
        4. الفوتر الثابت بالأسفل (إغلاق وإنهاء مع لودنق 5 ثوانٍ)
        ═══════════════════════════════════ --}}
        <div class="p-3 border-t border-slate-100 lg:dark:border-slate-700/60 bg-white lg:dark:bg-[#24303F] shrink-0">
            <button type="button" :disabled="streamingPendingCount > 0 || isClosing" @click="
                        if (streamingPendingCount > 0 || isClosing) {
                            return;
                        }

                        // إذا لم يتم إدخال أي طرد، نغلق المودال فوراً بدون انتظار 5 ثوانٍ
                        if (streamingQueue.length === 0) {
                            if (hasPhotoFeature && typeof teardownPhotoCamera === 'function') teardownPhotoCamera();
                            resetQuickSms();
                            return;
                        }

                        // إيقاف الكاميرا فوراً قبل بدء مهلة الإغلاق
                        if (hasPhotoFeature && typeof teardownPhotoCamera === 'function') teardownPhotoCamera();

                        // تفعيل اللودنق لمدة 5 ثوانٍ لضمان وصول آخر رسالة SMS
                        isClosing = true;

                        setTimeout(() => {
                            // حفظ إحصائيات الإرسال قبل تصفير القائمة
                            const totalSent = streamingSentCount;
                            const totalSms = streamingQueue.filter(e => e.status === 'success' && e.smsSent).length;

                            // تحديث قائمة الطرود الرئيسية بالصفحة
                            if (typeof refreshFromServer === 'function' && isOnline) {
                                refreshFromServer();
                            }

                            // إغلاق المودال وتصفير الكشف وحالة اللودنق
                            isClosing = false;
                            resetQuickSms();
                            streamingQueue = [];
                            streamingIdCounter = 0;

                            // عرض رسالة التأكيد للمستخدم
                            if (totalSent > 0) {
                                showFeedback('✅ تم بنجاح تسجيل ' + totalSent + ' طرد وإرسال ' + totalSms + ' رسالة SMS للمستلمين.', false);
                            }
                        }, 5000);
                    "
                class="w-full py-2.5 px-4 font-extrabold text-xs rounded-xl flex items-center justify-center gap-2 transition-all active:scale-[0.98]"
                :class="(streamingPendingCount > 0 || isClosing)
                        ? 'bg-amber-50 text-amber-700 border border-amber-200 lg:dark:bg-amber-500/15 lg:dark:text-amber-300 lg:dark:border-amber-500/30 cursor-wait'
                        : 'bg-slate-900 hover:bg-slate-800 lg:dark:bg-amber-500 lg:dark:hover:bg-amber-400 text-white lg:dark:text-slate-950 shadow-sm'
                    ">

                {{-- أيقونة اللودنق أثناء إرسال الطرود أو أثناء مهلة الـ 5 ثوانٍ --}}
                <template x-if="streamingPendingCount > 0 || isClosing">
                    <span class="w-4 h-4 border-2 border-amber-600 border-t-transparent rounded-full animate-spin"></span>
                </template>

                {{-- أيقونة الإنهاء الطبيعية --}}
                <template x-if="streamingPendingCount === 0 && !isClosing">
                    <span class="material-symbols-outlined text-base">done_all</span>
                </template>

                {{-- النص المتغير حسب الحالة --}}
                <span x-text="
                    streamingPendingCount > 0
                        ? 'جارِ إرسال ' + streamingPendingCount + ' طرد...'
                        : (isClosing ? 'جاري إرسال رسائل SMS للعملاء...' : 'إنهاء الكشف وإغلاق')
                "></span>
            </button>
        </div>

    </div>
</div>