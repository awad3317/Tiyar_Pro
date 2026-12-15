@extends('office.layouts.app')

@section('title', 'حملة واتساب جماعية')

@section('shell-class', 'bg-slate-50')

@section('alpine', 'bulkWhatsAppPage()')

@section('content')
<main class="flex-1 p-3.5 lg:p-6 space-y-3.5 pb-24 lg:pb-8 lg:max-w-3xl">

    {{-- 1. رأس الصفحة + لوحة متابعة الحملة الحية --}}
    <div class="bg-white lg:dark:bg-[#24303F] rounded-2xl border border-slate-200/90 lg:dark:border-slate-700/60 p-3.5 shadow-xs space-y-3">
        <div class="flex items-center justify-between gap-2">
            <div class="flex items-center gap-2.5 min-w-0">
                <div class="w-10 h-10 rounded-xl bg-emerald-50 lg:dark:bg-emerald-500/15 text-emerald-600 lg:dark:text-emerald-400 flex items-center justify-center shrink-0">
                    <span class="material-symbols-outlined text-xl">perm_phone_msg</span>
                </div>
                <div class="min-w-0">
                    <div class="flex items-center gap-1.5">
                        <h2 class="text-sm font-extrabold text-slate-800 lg:dark:text-slate-100 truncate">حملة واتساب الجماعية</h2>
                        <span class="px-1.5 py-0.5 rounded-md text-[10px] font-extrabold flex items-center gap-1"
                              :class="queueStats.is_wa_online
                                  ? 'bg-emerald-50 text-emerald-700 border border-emerald-200 lg:dark:bg-emerald-500/15 lg:dark:text-emerald-300'
                                  : 'bg-rose-50 text-rose-700 border border-rose-200 lg:dark:bg-rose-500/15 lg:dark:text-rose-300'">
                            <span class="w-1.5 h-1.5 rounded-full" :class="queueStats.is_wa_online ? 'bg-emerald-500 animate-pulse' : 'bg-rose-500'"></span>
                            <span x-text="queueStats.is_wa_online ? 'متصل' : 'غير متصل'"></span>
                        </span>
                    </div>
                    <p class="text-[11px] text-slate-400 truncate">حدّد الأرقام من جوالك دفعة واحدة وسيُرسلها السيرفر تلقائياً بحماية ضد الحظر</p>
                </div>
            </div>

            <div class="flex items-center gap-1.5 shrink-0">
                <template x-if="!queueStats.is_wa_online">
                    <a href="{{ route('office.whatsapp.index') }}"
                       class="px-2.5 py-1.5 rounded-xl bg-rose-600 text-white text-[11px] font-extrabold">
                        ربط واتساب
                    </a>
                </template>
                <button type="button"
                        @click="refreshQueueStats(true)"
                        :disabled="refreshingStats"
                        title="تحديث حالة الحملة"
                        class="w-8 h-8 rounded-xl bg-slate-50 lg:dark:bg-[#1A222C] border border-slate-200 lg:dark:border-slate-700 flex items-center justify-center text-slate-500 hover:text-primary transition-colors">
                    <span class="material-symbols-outlined text-base" :class="refreshingStats && 'animate-spin'">refresh</span>
                </button>
            </div>
        </div>

        {{-- عدادات الحملة الثلاثة --}}
        <div class="grid grid-cols-3 gap-2 text-center">
            <div class="rounded-xl p-2.5 bg-emerald-50/70 border border-emerald-200/70 lg:dark:bg-emerald-500/10 lg:dark:border-emerald-500/30">
                <p class="text-[10px] font-bold text-emerald-700 lg:dark:text-emerald-300">تم الإرسال ✓</p>
                <p class="text-base font-black font-mono text-emerald-800 lg:dark:text-emerald-200 mt-0.5" x-text="queueStats.sent_count || 0"></p>
            </div>
            <div class="rounded-xl p-2.5 bg-amber-50/70 border border-amber-200/70 lg:dark:bg-amber-500/10 lg:dark:border-amber-500/30">
                <p class="text-[10px] font-bold text-amber-700 lg:dark:text-amber-300">في الطابور الآمن</p>
                <p class="text-base font-black font-mono text-amber-800 lg:dark:text-amber-200 mt-0.5" x-text="queueStats.pending_count || 0"></p>
            </div>
            <div class="rounded-xl p-2.5 bg-slate-50 border border-slate-200/80 lg:dark:bg-[#1A222C] lg:dark:border-slate-700">
                <p class="text-[10px] font-bold text-slate-500 lg:dark:text-slate-400">تعذّر / غير مسجل</p>
                <p class="text-base font-black font-mono text-slate-700 lg:dark:text-slate-200 mt-0.5" x-text="queueStats.failed_count || 0"></p>
            </div>
        </div>

        <template x-if="queueStats.pending_count > 0">
            <div class="rounded-xl bg-amber-50/80 lg:dark:bg-amber-500/10 border border-amber-200/80 lg:dark:border-amber-500/30 px-3 py-2.5 text-[11px] font-bold text-amber-900 lg:dark:text-amber-200 flex items-center justify-between gap-2">
                <div class="flex items-center gap-2 min-w-0">
                    <span class="material-symbols-outlined text-base text-amber-600 shrink-0">schedule_send</span>
                    <span class="leading-snug" x-text="'السيرفر يرسل حالياً بالخلفية (المتبقي ~' + formatDuration(queueStats.remaining_minutes) + ') — يمكنك إغلاق الجوال بأمان.'"></span>
                </div>
                <button type="button"
                        @click="cancelPendingQueue()"
                        :disabled="cancellingPending"
                        class="px-2.5 py-1 rounded-lg bg-white hover:bg-rose-50 text-rose-600 border border-rose-200 text-[10px] font-extrabold shrink-0 transition-colors">
                    <span x-text="cancellingPending ? 'جاري...' : 'إيقاف المتبقي'"></span>
                </button>
            </div>
        </template>
    </div>

    {{-- 2. بطاقة تأكيد نجاح آخر دفعة --}}
    <template x-if="lastBatchReport">
        <div class="rounded-2xl bg-emerald-600 text-white p-4 shadow-md space-y-2">
            <div class="flex items-start justify-between gap-2">
                <div class="flex items-center gap-2">
                    <span class="material-symbols-outlined text-2xl">verified</span>
                    <div>
                        <h3 class="text-sm font-extrabold" x-text="'تمت جدولة ' + lastBatchReport.queued_count + ' رقم بنجاح!'"></h3>
                        <p class="text-[11px] text-emerald-100 font-bold">كل عميل تصله صيغة متغيرة فريدة مع محاكاة الكتابة البشرية لمنع الحظر</p>
                    </div>
                </div>
                <button type="button" @click="lastBatchReport = null" class="text-white/80 hover:text-white text-sm font-bold px-1">✕</button>
            </div>
            <p class="text-[11px] bg-white/15 rounded-xl px-3 py-2 font-bold"
               x-text="'الوقت التقريبي لإتمام الإرسال بأمان: ~ ' + formatDuration(lastBatchReport.estimated_minutes) + ' (تلقائياً من السيرفر).'"></p>
        </div>
    </template>

    {{-- 3. الزر الرئيسي السريع: اختيار الأرقام من جهات اتصال الجوال --}}
    <div class="bg-white lg:dark:bg-[#24303F] rounded-2xl border border-slate-200/90 lg:dark:border-slate-700/60 p-4 shadow-xs space-y-3">

        <template x-if="supportsContactPicker">
            <div class="space-y-2.5">
                <button type="button"
                        @click="pickMultipleContacts()"
                        :disabled="isPicking || isSubmitting"
                        class="w-full py-3.5 px-4 rounded-2xl bg-emerald-600 hover:bg-emerald-700 active:scale-[0.99] text-white font-extrabold text-sm shadow-md shadow-emerald-600/20 flex items-center justify-center gap-2.5 transition-all disabled:opacity-50">
                    <span class="material-symbols-outlined text-xl">contacts</span>
                    <span x-text="selectedList.length > 0 ? 'إضافة المزيد من جهات اتصال الجوال (+)' : 'اختيار الأرقام من جهات اتصال الجوال'"></span>
                </button>

                <label class="flex items-center gap-2 px-1 cursor-pointer select-none">
                    <input type="checkbox"
                           x-model="firstPhonePerContactOnly"
                           class="w-4 h-4 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500">
                    <span class="text-[11px] font-bold text-slate-600 lg:dark:text-slate-300">
                        أخذ الرقم الأول فقط لكل اسم (موصى به لمنع تكرار الإرسال لمن لديه شريحتان)
                    </span>
                </label>
            </div>
        </template>

        <template x-if="!supportsContactPicker">
            <div class="rounded-xl bg-amber-50 lg:dark:bg-amber-500/10 border border-amber-200 lg:dark:border-amber-500/30 p-3 text-xs font-bold text-amber-800 lg:dark:text-amber-300 flex items-center gap-2">
                <span class="material-symbols-outlined text-lg shrink-0">smartphone</span>
                <span>افتح هذه الصفحة من جوال الأندرويد لاختيار عشرات الأسماء بضغطة واحدة من جهات الاتصال، أو الصق الأرقام بالأسفل.</span>
            </div>
        </template>

        {{-- لصق قائمة أرقام دفعة واحدة --}}
        <div class="pt-2 border-t border-slate-100 lg:dark:border-slate-700/60 space-y-2">
            <div class="flex items-center justify-between">
                <button type="button"
                        @click="showPasteBox = !showPasteBox"
                        class="text-xs font-extrabold text-slate-600 lg:dark:text-slate-300 hover:text-primary flex items-center gap-1">
                    <span class="material-symbols-outlined text-base text-secondary" x-text="showPasteBox ? 'expand_less' : 'content_paste'"></span>
                    <span>لصق قائمة أرقام أو كتابة يدوية</span>
                </button>

                <button type="button"
                        @click="pasteAndExtract()"
                        :disabled="isSubmitting"
                        class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 lg:dark:bg-slate-800 lg:dark:hover:bg-slate-700 text-slate-700 lg:dark:text-slate-200 text-[11px] font-extrabold inline-flex items-center gap-1 transition-colors">
                    <span class="material-symbols-outlined text-[14px]">content_paste_go</span>
                    <span>لصق فوري من الحافظة</span>
                </button>
            </div>

            <div x-show="showPasteBox || !supportsContactPicker" x-cloak class="space-y-2">
                <textarea x-model="rawPasteText"
                          rows="3"
                          dir="ltr"
                          placeholder="الصق هنا أي نص يحتوي على أرقام (حتى 200 رقم بالدفعة) مثل:&#10;771234567&#10;+967 781 152 674"
                          class="w-full rounded-xl border border-slate-200 lg:dark:border-slate-700 bg-slate-50 focus:bg-white lg:dark:bg-[#1A222C] p-3 text-xs font-mono font-bold text-slate-800 lg:dark:text-slate-100 outline-none focus:border-secondary transition-colors"></textarea>

                <button type="button"
                        @click="extractFromRawText()"
                        :disabled="!rawPasteText.trim() || isSubmitting"
                        class="w-full py-2 rounded-xl bg-slate-800 hover:bg-slate-900 lg:dark:bg-amber-500 lg:dark:text-slate-950 text-white text-xs font-extrabold transition-colors disabled:opacity-40">
                    استخراج وإضافة الأرقام للقائمة
                </button>
            </div>
        </div>
    </div>

    {{-- 4. قائمة الأرقام المحددة وزر الإرسال الآمن --}}
    <div class="bg-white lg:dark:bg-[#24303F] rounded-2xl border border-slate-200/90 lg:dark:border-slate-700/60 p-3.5 shadow-xs space-y-3">
        <div class="flex items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <span class="text-xs font-extrabold text-slate-800 lg:dark:text-slate-100">الأرقام المحددة للإرسال</span>
                <span class="px-2 py-0.5 rounded-lg text-xs font-mono font-black"
                      :class="selectedList.length > 0 ? 'bg-emerald-100 text-emerald-800 lg:dark:bg-emerald-500/20 lg:dark:text-emerald-300' : 'bg-slate-100 text-slate-500 lg:dark:bg-slate-800'"
                      x-text="selectedList.length + ' / ' + maxBatchSize"></span>
            </div>

            <template x-if="selectedList.length > 0">
                <button type="button"
                        @click="clearAll()"
                        :disabled="isSubmitting"
                        class="px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 lg:dark:bg-rose-500/15 lg:dark:text-rose-300 text-[11px] font-extrabold transition-colors">
                    مسح الكل
                </button>
            </template>
        </div>

        <template x-if="selectedList.length === 0">
            <div class="py-7 text-center text-slate-400 space-y-1">
                <span class="material-symbols-outlined text-4xl text-slate-300 lg:dark:text-slate-600">contact_phone</span>
                <p class="text-xs font-bold text-slate-500 lg:dark:text-slate-300">لم يتم تحديد أي أرقام بعد</p>
                <p class="text-[11px]">اضغط الزر الأخضر أعلاه لتحديد الأسماء من جوالك دفعة واحدة</p>
            </div>
        </template>

        <template x-if="selectedList.length > 0">
            <div class="space-y-2.5">
                <div class="rounded-xl bg-slate-50 lg:dark:bg-[#1A222C] border border-slate-200/70 lg:dark:border-slate-700 px-3 py-2 text-[10px] font-bold text-slate-500 lg:dark:text-slate-400 flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-sm text-emerald-600 shrink-0">shield</span>
                    <span>أسماء جهات الاتصال تظهر هنا لمراجعتك فقط ولن تُرسل في الرسالة؛ كما يتم تلقائياً استبعاد أي رقم سبق إرسال الحملة له.</span>
                </div>

                <template x-if="selectedList.length > 10">
                    <input type="text"
                           x-model="filterTerm"
                           placeholder="بحث سريع داخل الأرقام المحددة..."
                           class="w-full py-1.5 px-3 rounded-xl border border-slate-200 lg:dark:border-slate-700 bg-slate-50 lg:dark:bg-[#1A222C] text-xs font-bold outline-none focus:border-secondary">
                </template>

                <div class="max-h-64 overflow-y-auto divide-y divide-slate-100 lg:dark:divide-slate-700/60 border border-slate-100 lg:dark:border-slate-700/60 rounded-xl">
                    <template x-for="(item, idx) in filteredSelectedList" :key="item.phone">
                        <div class="px-3 py-2 flex items-center justify-between gap-2 hover:bg-slate-50/80 lg:dark:hover:bg-slate-800/40">
                            <div class="flex items-center gap-2 min-w-0">
                                <span class="text-[10px] font-mono font-bold text-slate-400 w-6 shrink-0" x-text="(idx + 1) + '.'"></span>
                                <span class="text-xs font-mono font-extrabold text-slate-800 lg:dark:text-slate-100 dir-ltr" x-text="item.phone"></span>
                                <template x-if="item.label">
                                    <span class="text-[11px] font-bold text-slate-400 truncate" x-text="'• ' + item.label"></span>
                                </template>
                            </div>
                            <button type="button"
                                    @click="removePhone(item.phone)"
                                    :disabled="isSubmitting"
                                    title="إزالة الرقم"
                                    class="w-6 h-6 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-600 lg:dark:bg-rose-500/15 lg:dark:text-rose-400 flex items-center justify-center text-xs font-bold shrink-0">
                                ✕
                            </button>
                        </div>
                    </template>
                </div>

                <div class="rounded-xl bg-emerald-50/70 lg:dark:bg-emerald-500/10 border border-emerald-200/80 lg:dark:border-emerald-500/30 p-3 text-[11px] font-bold text-emerald-900 lg:dark:text-emerald-200 space-y-1">
                    <div class="flex items-center justify-between">
                        <span>حماية عدم الحظر:</span>
                        <span class="font-extrabold">تنويع تلقائي + محاكاة كتابة + استراحة كل 12 رسالة</span>
                    </div>
                    <div class="flex items-center justify-between">
                        <span>الوقت التقريبي لإتمام الدفعة بأمان:</span>
                        <span class="font-mono font-black" x-text="'~ ' + estimateBatchDuration(selectedList.length)"></span>
                    </div>
                </div>

                <button type="button"
                        @click="submitBatch()"
                        :disabled="isSubmitting || selectedList.length === 0"
                        class="w-full py-3.5 px-4 rounded-2xl bg-primary hover:bg-slate-800 lg:dark:bg-amber-500 lg:dark:hover:bg-amber-400 text-secondary lg:dark:text-slate-950 font-extrabold text-sm shadow-lg flex items-center justify-center gap-2 transition-all active:scale-[0.99] disabled:opacity-50">
                    <template x-if="isSubmitting">
                        <span class="w-4 h-4 border-2 border-current border-t-transparent rounded-full animate-spin"></span>
                    </template>
                    <template x-if="!isSubmitting">
                        <span class="material-symbols-outlined text-xl">send</span>
                    </template>
                    <span x-text="isSubmitting ? 'جاري جدولة الحملة الآمنة...' : ('بدء إرسال الحملة بأمان لـ (' + selectedList.length + ') رقم')"></span>
                </button>
            </div>
        </template>
    </div>

    {{-- 5. بطاقة الرسالة الثابتة المعتمدة + معاينة التنويع الذكي ضد الحظر --}}
    <div class="bg-white lg:dark:bg-[#24303F] rounded-2xl border border-slate-200/90 lg:dark:border-slate-700/60 p-3.5 shadow-xs space-y-2.5">
        <div class="flex items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <span class="material-symbols-outlined text-lg text-emerald-600">verified_user</span>
                <div>
                    <h3 class="text-xs font-extrabold text-slate-800 lg:dark:text-slate-100">الرسالة الثابتة المعتمدة (رحلة الزاجل رقم 2)</h3>
                    <p class="text-[10px] text-slate-400">مثبّتة ومحمية تلقائياً بـ 5 طبقات ضد الحظر (بدون المساس بالتواريخ أو الأرقام)</p>
                </div>
            </div>

            <button type="button"
                    @click="showMessagePreview = !showMessagePreview"
                    class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 lg:dark:bg-slate-800 text-slate-700 lg:dark:text-slate-200 text-[11px] font-extrabold shrink-0">
                <span x-text="showMessagePreview ? 'إخفاء النص' : 'معاينة النص'"></span>
            </button>
        </div>

        <div x-show="showMessagePreview" x-cloak class="space-y-2 pt-1">
            <div class="rounded-xl bg-[#E7FFDB] dark:bg-emerald-950/50 border border-emerald-200 dark:border-emerald-800/60 p-3 text-xs text-slate-800 dark:text-slate-100 whitespace-pre-line leading-relaxed font-bold"
                 x-text="sampleVariant"></div>

            <div class="flex items-center justify-between gap-2">
                <span class="text-[10px] font-bold text-slate-400">كل رقم يستلم صياغة وترحيباً وبصمة مخفية مختلفة تلقائياً</span>
                <button type="button"
                        @click="loadNewSampleVariant()"
                        :disabled="loadingVariant"
                        class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 text-[10px] font-extrabold inline-flex items-center gap-1">
                    <span class="material-symbols-outlined text-[13px]" :class="loadingVariant && 'animate-spin'">autorenew</span>
                    <span>معاينة صيغة أخرى</span>
                </button>
            </div>
        </div>
    </div>

</main>
@endsection

@push('scripts')
<script>
    function bulkWhatsAppPage() {
        return {
            ...(typeof officeShell === 'function' ? officeShell() : {}),

            maxBatchSize: {{ (int) $maxBatchSize }},
            supportsContactPicker: (typeof navigator !== 'undefined' && 'contacts' in navigator && 'ContactsManager' in window),
            firstPhonePerContactOnly: true,
            isPicking: false,
            isSubmitting: false,
            refreshingStats: false,
            cancellingPending: false,
            showPasteBox: false,
            showMessagePreview: false,
            loadingVariant: false,
            rawPasteText: '',
            filterTerm: '',
            selectedList: [],
            lastBatchReport: null,
            _statsInterval: null,

            sampleVariant: @js($sampleVariantText),
            queueStats: @js($queueStats),

            async init() {
                if (window.MursalDB) {
                    await window.MursalDB.open();
                    this.syncQueue = await window.MursalDB.getAll(window.MURSAL_STORES.queue);
                }
                if (typeof this.watchConnection === 'function') {
                    this.watchConnection(() => this.refreshQueueStats(false));
                }

                this._statsInterval = setInterval(() => {
                    if (navigator.onLine && document.visibilityState === 'visible' && this.queueStats.pending_count > 0) {
                        this.refreshQueueStats(false);
                    }
                }, 20000);
            },

            get filteredSelectedList() {
                const q = String(this.filterTerm || '').trim().toLowerCase();
                if (!q) return this.selectedList;
                return this.selectedList.filter((item) =>
                    item.phone.includes(q) || String(item.label || '').toLowerCase().includes(q)
                );
            },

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

            addNumbersToSelection(entries) {
                const existingSet = new Set(this.selectedList.map((i) => i.phone));
                let addedCount = 0;
                let duplicateCount = 0;
                let capped = false;

                for (const entry of entries) {
                    if (this.selectedList.length >= this.maxBatchSize) {
                        capped = true;
                        break;
                    }
                    const phone = entry.phone;
                    if (!phone) continue;
                    if (existingSet.has(phone)) {
                        duplicateCount++;
                        continue;
                    }
                    existingSet.add(phone);
                    this.selectedList.push({
                        phone,
                        label: String(entry.label || '').trim(),
                    });
                    addedCount++;
                }

                return { addedCount, duplicateCount, capped };
            },

            async pickMultipleContacts() {
                if (!this.supportsContactPicker || this.isPicking || this.isSubmitting) return;
                this.isPicking = true;

                try {
                    let props = ['name', 'tel'];
                    if (typeof navigator.contacts.getProperties === 'function') {
                        const supported = await navigator.contacts.getProperties().catch(() => ['name', 'tel']);
                        if (Array.isArray(supported) && supported.length) {
                            props = ['name', 'tel'].filter((p) => supported.includes(p));
                            if (!props.includes('tel')) props = ['tel'];
                        }
                    }

                    const contacts = await navigator.contacts.select(props, { multiple: true });
                    if (!Array.isArray(contacts) || contacts.length === 0) {
                        return;
                    }

                    const extracted = [];
                    let invalidContacts = 0;

                    for (const contact of contacts) {
                        const rawName = Array.isArray(contact?.name) ? (contact.name[0] || '') : (contact?.name || '');
                        const cleanLabel = String(rawName || '').trim();
                        const rawTels = Array.isArray(contact?.tel) ? contact.tel : (contact?.tel ? [contact.tel] : []);

                        const contactValidPhones = [];
                        for (const t of rawTels) {
                            const valid = this.extractYemeniPhone(t);
                            if (valid && !contactValidPhones.includes(valid)) {
                                contactValidPhones.push(valid);
                                if (this.firstPhonePerContactOnly) break;
                            }
                        }

                        if (contactValidPhones.length === 0) {
                            invalidContacts++;
                        } else {
                            for (const p of contactValidPhones) {
                                extracted.push({ phone: p, label: cleanLabel });
                            }
                        }
                    }

                    if (extracted.length === 0) {
                        this.showFeedback('الأسماء المختارة لا تحتوي على أرقام جوال يمنية صالحة (7XXXXXXXX).', true);
                        return;
                    }

                    const { addedCount, duplicateCount, capped } = this.addNumbersToSelection(extracted);

                    if (capped) {
                        this.showFeedback(`تم الوصول للحد الأقصى للدفعة (${this.maxBatchSize} رقم). أرسل هذه الدفعة ثم أضف الباقي.`, 'warning');
                    } else if (addedCount > 0) {
                        let msg = `تمت إضافة ${addedCount} رقم بنجاح (الإجمالي: ${this.selectedList.length}).`;
                        if (duplicateCount > 0) msg += ` تم تجاهل ${duplicateCount} مكرر.`;
                        if (invalidContacts > 0) msg += ` (${invalidContacts} بدون رقم يمني صالح).`;
                        this.showFeedback(msg, false);
                    } else if (duplicateCount > 0) {
                        this.showFeedback('جميع الأرقام المختارة موجودة بالفعل في القائمة.', 'info');
                    }
                } catch (err) {
                    if (err?.name !== 'AbortError' && err?.name !== 'InvalidStateError') {
                        console.warn('Multi contact picker error:', err);
                        this.showFeedback('تعذر فتح جهات الاتصال على هذا الجهاز.', true);
                    }
                } finally {
                    this.isPicking = false;
                }
            },

            async pasteAndExtract() {
                try {
                    if (navigator.clipboard && navigator.clipboard.readText) {
                        const clip = await navigator.clipboard.readText();
                        if (clip && clip.trim()) {
                            this.rawPasteText = clip;
                            this.extractFromRawText();
                            return;
                        }
                    }
                    this.showPasteBox = true;
                    this.showFeedback('الصق الأرقام في المربع النصي ثم اضغط (استخراج وإضافة).', 'info');
                } catch (_) {
                    this.showPasteBox = true;
                    this.showFeedback('الصق الأرقام يدوياً داخل المربع النصي.', 'info');
                }
            },

            extractFromRawText() {
                const normalized = this.normalizeText(this.rawPasteText || '');
                const tokens = normalized.split(/[\r\n,،;؛|\t]+/);
                const entries = [];

                for (const line of tokens) {
                    const matches = line.match(/(?:(?:\+|00)?967[\s\-]*)?0?7[01378](?:[\s\-]*\d){7}/g) || [];
                    for (const m of matches) {
                        const valid = this.extractYemeniPhone(m);
                        if (valid) {
                            entries.push({ phone: valid, label: '' });
                        }
                    }
                }

                if (entries.length === 0) {
                    this.showFeedback('لم يتم العثور على أرقام جوال يمنية صالحة في النص الملصق.', true);
                    return;
                }

                const { addedCount, duplicateCount, capped } = this.addNumbersToSelection(entries);
                this.rawPasteText = '';

                if (capped) {
                    this.showFeedback(`تمت إضافة ${addedCount} رقم والوصول للحد الأقصى (${this.maxBatchSize}).`, 'warning');
                } else if (addedCount > 0) {
                    this.showFeedback(`تم استخراج وإضافة ${addedCount} رقم بنجاح!`, false);
                } else if (duplicateCount > 0) {
                    this.showFeedback('الأرقام المستخرجة مضافة مسبقاً في القائمة.', 'info');
                }
            },

            removePhone(phone) {
                this.selectedList = this.selectedList.filter((item) => item.phone !== phone);
            },

            clearAll() {
                this.selectedList = [];
                this.filterTerm = '';
            },

            formatDuration(minutes) {
                const mins = Math.max(1, Number(minutes || 0));
                if (mins < 60) {
                    return mins + ' دقيقة';
                }
                const hrs = Math.floor(mins / 60);
                const rem = mins % 60;
                if (rem === 0) {
                    return hrs === 1 ? 'ساعة واحدة' : (hrs === 2 ? 'ساعتان' : hrs + ' ساعات');
                }
                const hrLabel = hrs === 1 ? 'ساعة' : (hrs === 2 ? 'ساعتان' : hrs + ' ساعات');
                return `${hrLabel} و ${rem} دقيقة`;
            },

            estimateBatchDuration(count) {
                const n = Number(count || 0);
                if (n <= 0) return '0 دقيقة';
                // متوسط 2.05 دقيقة بين كل رسالتين + متوسط 12.5 دقيقة استراحة كل 12 رسالة
                const breaks = Math.floor(Math.max(0, n - 1) / 12);
                const totalMinutes = Math.max(1, Math.round((n * 2.05) + (breaks * 12.5)));
                return this.formatDuration(totalMinutes);
            },

            async loadNewSampleVariant() {
                if (this.loadingVariant) return;
                this.loadingVariant = true;
                try {
                    const res = await fetch(@json(route('office.bulk_whatsapp.preview_variant')), {
                        cache: 'no-store',
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    });
                    const data = await res.json().catch(() => null);
                    if (res.ok && data?.variant) {
                        this.sampleVariant = data.variant;
                    }
                } catch (_) {
                } finally {
                    this.loadingVariant = false;
                }
            },

            async cancelPendingQueue() {
                if (this.cancellingPending || this.queueStats.pending_count === 0) return;
                if (!confirm('هل تريد إيقاف وإلغاء الرسائل المتبقية في الطابور حالياً؟')) return;

                this.cancellingPending = true;
                try {
                    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                    const res = await fetch(@json(route('office.bulk_whatsapp.cancel_pending')), {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': token,
                        },
                    });
                    const data = await res.json().catch(() => ({}));
                    if (res.ok && data.success) {
                        if (data.stats) this.queueStats = data.stats;
                        this.showFeedback(data.message || 'تم إلغاء الرسائل المعلقة.', 'info');
                    }
                } catch (_) {
                    this.showFeedback('تعذر الاتصال بالخادم.', true);
                } finally {
                    this.cancellingPending = false;
                }
            },

            async refreshQueueStats(manual = false) {
                if (!navigator.onLine) return;
                if (manual) this.refreshingStats = true;
                try {
                    const res = await fetch(@json(route('office.bulk_whatsapp.queue_status')), {
                        cache: 'no-store',
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });
                    const data = await res.json().catch(() => null);
                    if (res.ok && data?.stats) {
                        this.queueStats = data.stats;
                    }
                } catch (_) {
                } finally {
                    this.refreshingStats = false;
                }
            },

            async submitBatch() {
                if (this.isSubmitting || this.selectedList.length === 0) return;

                if (typeof window.requireOnlineAction === 'function') {
                    if (!window.requireOnlineAction('يتطلب جدولة حملة الواتساب اتصالاً نشطاً بالإنترنت.')) return;
                } else if (!navigator.onLine) {
                    this.showFeedback('يتطلب جدولة حملة الواتساب اتصالاً نشطاً بالإنترنت.', true);
                    return;
                }

                this.isSubmitting = true;
                this.lastBatchReport = null;

                try {
                    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                    const res = await fetch(@json(route('office.bulk_whatsapp.send')), {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': token,
                        },
                        body: JSON.stringify({
                            phones: this.selectedList.map((i) => i.phone),
                        }),
                    });

                    const data = await res.json().catch(() => ({}));

                    if (res.status === 401 || res.status === 419) {
                        this.handleSessionExpired();
                        return;
                    }

                    if (!res.ok || !data.success) {
                        if (data.offline) {
                            this.queueStats.is_wa_online = false;
                        }
                        this.showFeedback(data.message || 'تعذر جدولة الأرقام، يرجى التحقق من اتصال الواتساب.', true);
                        return;
                    }

                    if (data.stats) {
                        this.queueStats = data.stats;
                    }

                    this.lastBatchReport = {
                        queued_count: data.queued_count || this.selectedList.length,
                        estimated_minutes: data.estimated_minutes || 1,
                    };

                    this.selectedList = [];
                    this.filterTerm = '';
                    this.showFeedback(data.message || 'تمت جدولة الحملة بنجاح!', false);
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                } catch (err) {
                    console.error('Bulk WhatsApp send error:', err);
                    this.showFeedback('تعذر الاتصال بالخادم، يرجى التأكد من الإنترنت والمحاولة مجدداً.', true);
                } finally {
                    this.isSubmitting = false;
                }
            },
        };
    }
</script>
@endpush
