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
                    <p class="text-[11px] text-slate-400 truncate">ابحث بكلمة (مثل: عسل) وحدّد براحتك دون أن ينحذف البحث</p>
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
                        <p class="text-[11px] text-emerald-100 font-bold">كل رسالة تخرج بصيغة متغيرة فريدة مع محاكاة الكتابة البشرية لمنع الحظر</p>
                    </div>
                </div>
                <button type="button" @click="lastBatchReport = null" class="text-white/80 hover:text-white text-sm font-bold px-1">✕</button>
            </div>
            <p class="text-[11px] bg-white/15 rounded-xl px-3 py-2 font-bold"
               x-text="'الوقت التقريبي لإتمام الإرسال بأمان: ~ ' + formatDuration(lastBatchReport.estimated_minutes) + ' (تلقائياً من السيرفر).'"></p>
        </div>
    </template>

    {{-- 3. دفتر أسماء الجوال الذكي داخل الصفحة (بحث ثابت لا ينحذف عند التحديد + تحديد الكل لنتائج البحث!) --}}
    <div class="bg-white lg:dark:bg-[#24303F] rounded-2xl border border-slate-200/90 lg:dark:border-slate-700/60 p-4 shadow-xs space-y-3">

        <div class="flex items-center justify-between gap-2">
            <div class="flex items-center gap-2 min-w-0">
                <span class="material-symbols-outlined text-lg text-emerald-600 shrink-0">person_search</span>
                <div class="min-w-0">
                    <h3 class="text-xs font-extrabold text-slate-800 lg:dark:text-slate-100 truncate">دفتر أسماء الجوال (بحث ثابت بدون حذف)</h3>
                    <p class="text-[10px] text-slate-400 truncate"
                       x-text="deviceContacts.length > 0 ? ('محفوظ على جهازك: ' + deviceContacts.length + ' جهة اتصال جاهزة للبحث الفوري') : 'اجلب أسماء الجوال مرة واحدة لتبحث بكلمة (عسل) وتحدد براحتك'"></p>
                </div>
            </div>

            {{-- استيراد ملف جهات اتصال .vcf كخيار إضافي لأي جوال --}}
            <input type="file" x-ref="vcfInput" accept=".vcf,text/vcard,text/x-vcard" class="hidden" @change="importVcfFile($event)">
        </div>

        {{-- الحالة أ: لم يتم جلب دفتر الأسماء بعد --}}
        <template x-if="deviceContacts.length === 0">
            <div class="space-y-2.5">
                <template x-if="supportsContactPicker">
                    <div class="space-y-2">
                        <button type="button"
                                @click="syncAllContactsFromPhone()"
                                :disabled="isPicking || isSubmitting"
                                class="w-full py-3.5 px-4 rounded-2xl bg-emerald-600 hover:bg-emerald-700 active:scale-[0.99] text-white font-extrabold text-xs sm:text-sm shadow-md shadow-emerald-600/20 flex items-center justify-center gap-2 transition-all disabled:opacity-50">
                            <span class="material-symbols-outlined text-xl">contacts</span>
                            <span>اختيار الأرقام من جهات اتصال الجوال</span>
                        </button>

                        <div class="rounded-xl bg-amber-50/90 lg:dark:bg-amber-500/10 border border-amber-200 lg:dark:border-amber-500/30 p-2.5 text-[11px] font-bold text-amber-900 lg:dark:text-amber-200 leading-relaxed">
                            💡 <span class="font-extrabold">نصيحة ذهبية لمنع حذف البحث في أندرويد:</span>
                            عند فتح شاشة أسماء الجوال، اضغط مربّع <span class="underline font-extrabold">(تحديد الكل ☑️)</span> بأعلى الشاشة مرة واحدة ثم (تم)، وستنتقل كل أسمائك هنا لتكتب مثلاً <span class="font-extrabold">«عسل»</span> وتحدد ما تشاء بدون أن ينمسح البحث نهائياً!
                        </div>
                    </div>
                </template>

                <div class="flex items-center gap-2">
                    <button type="button"
                            @click="$refs.vcfInput.click()"
                            class="flex-1 py-2.5 px-3 rounded-xl bg-slate-100 hover:bg-slate-200 lg:dark:bg-slate-800 lg:dark:hover:bg-slate-700 text-slate-700 lg:dark:text-slate-200 text-xs font-extrabold flex items-center justify-center gap-1.5 transition-colors">
                        <span class="material-symbols-outlined text-base">upload_file</span>
                        <span>أو استيراد ملف أسماء الجوال (.vcf)</span>
                    </button>
                </div>
            </div>
        </template>

        {{-- الحالة ب: دفتر الأسماء محمّل داخل الصفحة -> بحث ثابت لا ينحذف أبداً عند التأشير! --}}
        <template x-if="deviceContacts.length > 0">
            <div class="space-y-2.5">
                {{-- شريط البحث الثابت داخل أسماء الجوال --}}
                <div class="relative">
                    <span class="material-symbols-outlined text-lg text-slate-400 absolute right-3 top-1/2 -translate-y-1/2 pointer-events-none">search</span>
                    <input type="text"
                           x-model="contactSearch"
                           @input="contactsVisibleLimit = 80"
                           dir="rtl"
                           autocomplete="off"
                           placeholder="اكتب للبحث (مثلاً: عسل) وحدّد براحتك لن ينحذف البحث..."
                           class="w-full py-2.5 pr-10 pl-9 rounded-xl border-2 border-emerald-500/60 focus:border-emerald-600 bg-emerald-50/20 focus:bg-white lg:dark:bg-[#1A222C] text-xs font-extrabold text-slate-800 lg:dark:text-slate-100 outline-none transition-all">

                    <template x-if="contactSearch.length > 0">
                        <button type="button"
                                @click="contactSearch = ''; contactsVisibleLimit = 80"
                                title="مسح كلمة البحث فقط"
                                class="w-6 h-6 rounded-full bg-slate-200 hover:bg-slate-300 lg:dark:bg-slate-700 text-slate-700 lg:dark:text-slate-200 flex items-center justify-center text-xs font-bold absolute left-2.5 top-1/2 -translate-y-1/2">
                            ✕
                        </button>
                    </template>
                </div>

                {{-- أزرار تحديد كل نتائج البحث بضغطة واحدة --}}
                <div class="flex items-center justify-between gap-1.5 flex-wrap">
                    <div class="flex items-center gap-1.5 flex-wrap">
                        <button type="button"
                                @click="selectAllMatchingContacts()"
                                :disabled="matchingDeviceContacts.length === 0"
                                class="px-3 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-[11px] font-extrabold inline-flex items-center gap-1 shadow-2xs transition active:scale-95 disabled:opacity-40">
                            <span class="material-symbols-outlined text-[15px]">done_all</span>
                            <span x-text="contactSearch.trim()
                                ? ('تحديد كل نتائج «' + contactSearch.trim() + '» (' + matchingDeviceContacts.length + ')')
                                : ('تحديد الكل (' + matchingDeviceContacts.length + ')')"></span>
                        </button>

                        <button type="button"
                                @click="unselectMatchingContacts()"
                                :disabled="matchingDeviceContacts.length === 0"
                                class="px-2.5 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 lg:dark:bg-slate-800 text-slate-700 lg:dark:text-slate-200 text-[11px] font-bold transition">
                            إلغاء تحديد النتائج
                        </button>
                    </div>

                    <div class="flex items-center gap-1">
                        <template x-if="supportsContactPicker">
                            <button type="button"
                                    @click="syncAllContactsFromPhone()"
                                    :disabled="isPicking"
                                    title="تحديث أو إضافة أسماء جديدة من الجوال"
                                    class="px-2.5 py-1.5 rounded-xl bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-200 text-[10px] font-extrabold inline-flex items-center gap-1">
                                <span class="material-symbols-outlined text-[14px]">sync</span>
                                <span>تحديث من الجوال</span>
                            </button>
                        </template>
                        <button type="button"
                                @click="$refs.vcfInput.click()"
                                title="استيراد ملف أسماء .vcf"
                                class="px-2 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 lg:dark:bg-slate-800 text-slate-600 lg:dark:text-slate-300 text-[10px] font-bold">
                            .vcf
                        </button>
                    </div>
                </div>

                {{-- قائمة نتائج البحث في الأسماء مع مربعات تأشير لا تمسح البحث أبداً --}}
                <div class="max-h-72 overflow-y-auto divide-y divide-slate-100 lg:dark:divide-slate-700/60 border border-slate-200/80 lg:dark:border-slate-700 rounded-xl bg-slate-50/40 lg:dark:bg-[#1A222C]">
                    <template x-if="matchingDeviceContacts.length === 0">
                        <div class="py-6 text-center text-xs font-bold text-slate-400">
                            لا توجد أسماء مطابقة لـ «<span x-text="contactSearch"></span>»
                        </div>
                    </template>

                    <template x-for="c in visibleDeviceContacts" :key="c.key">
                        <div @mousedown.prevent
                             @click="toggleContactSelection(c)"
                             class="px-3 py-2.5 flex items-center justify-between gap-2.5 cursor-pointer select-none transition-colors"
                             :class="isPhoneSelected(c.phone)
                                 ? 'bg-emerald-50/90 hover:bg-emerald-100/70 lg:dark:bg-emerald-500/15'
                                 : 'bg-white hover:bg-slate-50 lg:dark:bg-[#24303F] lg:dark:hover:bg-slate-800/60'">
                            <div class="flex items-center gap-2.5 min-w-0">
                                <span class="w-5 h-5 rounded-md border flex items-center justify-center shrink-0 transition-colors"
                                      :class="isPhoneSelected(c.phone)
                                          ? 'bg-emerald-600 border-emerald-600 text-white'
                                          : 'bg-white lg:dark:bg-slate-800 border-slate-300 lg:dark:border-slate-600 text-transparent'">
                                    <span class="material-symbols-outlined text-[15px]">check</span>
                                </span>
                                <div class="min-w-0">
                                    <p class="text-xs font-extrabold text-slate-800 lg:dark:text-slate-100 truncate" x-text="c.name || 'بدون اسم'"></p>
                                    <p class="text-[11px] font-mono font-bold text-slate-500 lg:dark:text-slate-400 dir-ltr text-right" x-text="c.phone"></p>
                                </div>
                            </div>

                            <button type="button"
                                    @mousedown.prevent
                                    @click.stop="addDuplicateContact(c)"
                                    title="إضافة هذا الرقم مرة إضافية (تكرار)"
                                    class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-amber-100 text-slate-600 hover:text-amber-800 lg:dark:bg-slate-800 lg:dark:text-slate-300 text-[10px] font-extrabold shrink-0">
                                + تكرار
                            </button>
                        </div>
                    </template>

                    <template x-if="matchingDeviceContacts.length > contactsVisibleLimit">
                        <div class="p-2.5 text-center bg-white lg:dark:bg-[#24303F]">
                            <button type="button"
                                    @click="contactsVisibleLimit += 120"
                                    class="text-xs font-extrabold text-emerald-700 lg:dark:text-emerald-400 hover:underline">
                                <span x-text="'عرض المزيد من الأسماء (' + (matchingDeviceContacts.length - contactsVisibleLimit) + ' متبقي)...'"></span>
                            </button>
                        </div>
                    </template>
                </div>
            </div>
        </template>

        {{-- خيارات إضافية: اختيار فردي مباشر أو لصق قائمة أرقام --}}
        <div class="pt-2 border-t border-slate-100 lg:dark:border-slate-700/60 space-y-2">
            <div class="flex items-center justify-between gap-2 flex-wrap">
                <button type="button"
                        @click="showPasteBox = !showPasteBox"
                        class="text-xs font-extrabold text-slate-600 lg:dark:text-slate-300 hover:text-primary flex items-center gap-1">
                    <span class="material-symbols-outlined text-base text-secondary" x-text="showPasteBox ? 'expand_less' : 'content_paste'"></span>
                    <span>لصق قائمة أرقام أو كتابة يدوية</span>
                </button>

                <div class="flex items-center gap-1.5">
                    <template x-if="supportsContactPicker && deviceContacts.length > 0">
                        <button type="button"
                                @click="pickDirectToSelection()"
                                :disabled="isPicking || isSubmitting"
                                class="px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 text-[11px] font-extrabold inline-flex items-center gap-1">
                            <span class="material-symbols-outlined text-[14px]">person_add</span>
                            <span>إضافة سريعة من الجوال</span>
                        </button>
                    </template>

                    <button type="button"
                            @click="pasteAndExtract()"
                            :disabled="isSubmitting"
                            class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 lg:dark:bg-slate-800 lg:dark:hover:bg-slate-700 text-slate-700 lg:dark:text-slate-200 text-[11px] font-extrabold inline-flex items-center gap-1 transition-colors">
                        <span class="material-symbols-outlined text-[14px]">content_paste_go</span>
                        <span>لصق فوري</span>
                    </button>
                </div>
            </div>

            <div x-show="showPasteBox || (!supportsContactPicker && deviceContacts.length === 0)" x-cloak class="space-y-2">
                <textarea x-model="rawPasteText"
                          rows="3"
                          dir="ltr"
                          placeholder="الصق هنا أي قائمة أرقام بأي حجم (حتى الآلاف، ويقبل التكرار) مثل:&#10;771234567&#10;+967 781 152 674"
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
                <span class="px-2.5 py-0.5 rounded-lg text-xs font-mono font-black"
                      :class="selectedList.length > 0 ? 'bg-emerald-100 text-emerald-800 lg:dark:bg-emerald-500/20 lg:dark:text-emerald-300' : 'bg-slate-100 text-slate-500 lg:dark:bg-slate-800'"
                      x-text="selectedList.length + ' رقم'"></span>
            </div>

            <template x-if="selectedList.length > 0">
                <button type="button"
                        @click="clearAll()"
                        :disabled="isSubmitting"
                        class="px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 lg:dark:bg-rose-500/15 lg:dark:text-rose-300 text-[11px] font-extrabold transition-colors">
                    مسح المحدد
                </button>
            </template>
        </div>

        <template x-if="selectedList.length === 0">
            <div class="py-6 text-center text-slate-400 space-y-1">
                <span class="material-symbols-outlined text-4xl text-slate-300 lg:dark:text-slate-600">playlist_add_check</span>
                <p class="text-xs font-bold text-slate-500 lg:dark:text-slate-300">لم يتم تحديد أي أرقام بعد</p>
                <p class="text-[11px]">ابحث وحدد الأسماء من الأعلى أو الصق الأرقام للبدء</p>
            </div>
        </template>

        <template x-if="selectedList.length > 0">
            <div class="space-y-2.5">
                <template x-if="selectedList.length > 10">
                    <input type="text"
                           x-model="filterTerm"
                           @input="visibleLimit = 100"
                           placeholder="تصفية داخل الأرقام المحددة..."
                           class="w-full py-1.5 px-3 rounded-xl border border-slate-200 lg:dark:border-slate-700 bg-slate-50 lg:dark:bg-[#1A222C] text-xs font-bold outline-none focus:border-secondary">
                </template>

                <div class="max-h-56 overflow-y-auto divide-y divide-slate-100 lg:dark:divide-slate-700/60 border border-slate-100 lg:dark:border-slate-700/60 rounded-xl">
                    <template x-for="(item, idx) in visibleSelectedList" :key="item.uid">
                        <div class="px-3 py-2 flex items-center justify-between gap-2 hover:bg-slate-50/80 lg:dark:hover:bg-slate-800/40">
                            <div class="flex items-center gap-2 min-w-0">
                                <span class="text-[10px] font-mono font-bold text-slate-400 w-7 shrink-0" x-text="(idx + 1) + '.'"></span>
                                <span class="text-xs font-mono font-extrabold text-slate-800 lg:dark:text-slate-100 dir-ltr" x-text="item.phone"></span>
                                <template x-if="item.label">
                                    <span class="text-[11px] font-bold text-slate-400 truncate" x-text="'• ' + item.label"></span>
                                </template>
                            </div>
                            <button type="button"
                                    @click="removeItem(item.uid)"
                                    :disabled="isSubmitting"
                                    title="إزالة الرقم"
                                    class="w-6 h-6 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-600 lg:dark:bg-rose-500/15 lg:dark:text-rose-400 flex items-center justify-center text-xs font-bold shrink-0">
                                ✕
                            </button>
                        </div>
                    </template>

                    <template x-if="filteredSelectedList.length > visibleLimit">
                        <div class="p-2 text-center bg-slate-50/80 lg:dark:bg-[#1A222C]">
                            <button type="button"
                                    @click="visibleLimit += 150"
                                    class="text-[11px] font-extrabold text-emerald-700 lg:dark:text-emerald-400 hover:underline">
                                <span x-text="'عرض المزيد (' + (filteredSelectedList.length - visibleLimit) + ' رقم إضافي)...'"></span>
                            </button>
                        </div>
                    </template>
                </div>

                <div class="rounded-xl bg-emerald-50/70 lg:dark:bg-emerald-500/10 border border-emerald-200/80 lg:dark:border-emerald-500/30 p-3 text-[11px] font-bold text-emerald-900 lg:dark:text-emerald-200 space-y-1">
                    <div class="flex items-center justify-between">
                        <span>حماية عدم الحظر:</span>
                        <span class="font-extrabold">تنويع تلقائي + محاكاة كتابة + استراحة كل 20 رسالة</span>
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
        // قاعدة بيانات محلية معزولة على الهاتف لحفظ دفتر أسماء الجوال للبحث الفوري دون حذف البحث
        const ContactsCacheDB = {
            dbName: 'MursalBulkContactsCacheDB',
            storeName: 'contacts',
            open() {
                return new Promise((resolve, reject) => {
                    const req = indexedDB.open(this.dbName, 1);
                    req.onupgradeneeded = () => {
                        const db = req.result;
                        if (!db.objectStoreNames.contains(this.storeName)) {
                            db.createObjectStore(this.storeName, { keyPath: 'key' });
                        }
                    };
                    req.onsuccess = () => resolve(req.result);
                    req.onerror = () => reject(req.error);
                });
            },
            async loadAll() {
                try {
                    const db = await this.open();
                    return await new Promise((resolve) => {
                        const tx = db.transaction(this.storeName, 'readonly');
                        const req = tx.objectStore(this.storeName).getAll();
                        req.onsuccess = () => resolve(req.result || []);
                        req.onerror = () => resolve([]);
                    });
                } catch (_) {
                    return [];
                }
            },
            async saveAll(items) {
                try {
                    const db = await this.open();
                    await new Promise((resolve, reject) => {
                        const tx = db.transaction(this.storeName, 'readwrite');
                        const store = tx.objectStore(this.storeName);
                        items.forEach((item) => store.put(item));
                        tx.oncomplete = () => resolve();
                        tx.onerror = () => reject(tx.error);
                    });
                } catch (_) {}
            }
        };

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

            // دفتر الأسماء المحفوظ محلياً للبحث الثابت الذي لا ينحذف عند التأشير
            deviceContacts: [], // [{ key, name, searchKey, phone }]
            contactSearch: '',
            contactsVisibleLimit: 80,

            // الأرقام المحددة للإرسال
            filterTerm: '',
            visibleLimit: 100,
            _uidCounter: 0,
            selectedList: [], // [{ uid, phone, label }]
            selectedPhonesCountMap: {}, // { '771234567': count } للتحقق الفوري O(1)
            lastBatchReport: null,
            _statsInterval: null,

            sampleVariant: @js($sampleVariantText),
            queueStats: @js($queueStats),

            async init() {
                if (window.MursalDB) {
                    await window.MursalDB.open();
                    this.syncQueue = await window.MursalDB.getAll(window.MURSAL_STORES.queue);
                }

                // استرجاع دفتر الأسماء المحفوظ على الجهاز فوراً (<15ms)
                const cachedContacts = await ContactsCacheDB.loadAll();
                if (Array.isArray(cachedContacts) && cachedContacts.length > 0) {
                    this.deviceContacts = cachedContacts.sort((a, b) => String(a.name || '').localeCompare(String(b.name || ''), 'ar'));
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

            normalizeArabicSearch(str) {
                return this.normalizeText(String(str || ''))
                    .toLowerCase()
                    .replace(/[\u064B-\u065F\u0670\u0640]/g, '')
                    .replace(/[أإآٱ]/g, 'ا')
                    .replace(/ة/g, 'ه')
                    .replace(/ى/g, 'ي')
                    .replace(/\s+/g, ' ')
                    .trim();
            },

            get matchingDeviceContacts() {
                const q = this.normalizeArabicSearch(this.contactSearch);
                if (!q) return this.deviceContacts;
                return this.deviceContacts.filter((c) => c.searchKey.includes(q));
            },

            get visibleDeviceContacts() {
                return this.matchingDeviceContacts.slice(0, this.contactsVisibleLimit);
            },

            get filteredSelectedList() {
                const q = this.normalizeArabicSearch(this.filterTerm);
                if (!q) return this.selectedList;
                return this.selectedList.filter((item) =>
                    item.phone.includes(q) || this.normalizeArabicSearch(item.label).includes(q)
                );
            },

            get visibleSelectedList() {
                return this.filteredSelectedList.slice(0, this.visibleLimit);
            },

            rebuildSelectedCountMap() {
                const map = {};
                for (let i = 0; i < this.selectedList.length; i++) {
                    const p = this.selectedList[i].phone;
                    map[p] = (map[p] || 0) + 1;
                }
                this.selectedPhonesCountMap = map;
            },

            isPhoneSelected(phone) {
                return Boolean(this.selectedPhonesCountMap[phone] > 0);
            },

            toggleContactSelection(contact) {
                if (!contact || !contact.phone) return;
                if (this.isPhoneSelected(contact.phone)) {
                    // إلغاء تحديد هذا الرقم مع الإبقاء التام على كلمة البحث وموضع التمرير!
                    this.selectedList = this.selectedList.filter((item) => item.phone !== contact.phone);
                    this.rebuildSelectedCountMap();
                } else {
                    if (this.selectedList.length >= this.maxBatchSize) {
                        this.showFeedback(`تم الوصول للحد الأقصى للدفعة (${this.maxBatchSize} رقم).`, 'warning');
                        return;
                    }
                    this.selectedList.push({
                        uid: ++this._uidCounter,
                        phone: contact.phone,
                        label: contact.name || '',
                    });
                    this.selectedPhonesCountMap = {
                        ...this.selectedPhonesCountMap,
                        [contact.phone]: (this.selectedPhonesCountMap[contact.phone] || 0) + 1,
                    };
                }
            },

            addDuplicateContact(contact) {
                if (!contact || !contact.phone) return;
                if (this.selectedList.length >= this.maxBatchSize) {
                    this.showFeedback(`تم الوصول للحد الأقصى للدفعة (${this.maxBatchSize} رقم).`, 'warning');
                    return;
                }
                this.selectedList.push({
                    uid: ++this._uidCounter,
                    phone: contact.phone,
                    label: contact.name || '',
                });
                this.selectedPhonesCountMap = {
                    ...this.selectedPhonesCountMap,
                    [contact.phone]: (this.selectedPhonesCountMap[contact.phone] || 0) + 1,
                };
                this.showFeedback(`تمت إضافة تكرار للرقم ${contact.phone} (الإجمالي: ${this.selectedList.length}).`, 'info');
            },

            selectAllMatchingContacts() {
                const matches = this.matchingDeviceContacts;
                if (!matches.length) return;

                let added = 0;
                for (const c of matches) {
                    if (this.selectedList.length >= this.maxBatchSize) break;
                    if (!this.isPhoneSelected(c.phone)) {
                        this.selectedList.push({
                            uid: ++this._uidCounter,
                            phone: c.phone,
                            label: c.name || '',
                        });
                        this.selectedPhonesCountMap[c.phone] = 1;
                        added++;
                    }
                }
                this.rebuildSelectedCountMap();
                this.showFeedback(
                    added > 0
                        ? `تم تحديد ${added} اسم بنجاح (إجمالي المحدد: ${this.selectedList.length} رقم)!`
                        : 'جميع نتائج البحث الحالية محددة بالفعل.',
                    added > 0 ? 'success' : 'info'
                );
            },

            unselectMatchingContacts() {
                const matches = this.matchingDeviceContacts;
                if (!matches.length) return;
                const removeSet = new Set(matches.map((c) => c.phone));
                const before = this.selectedList.length;
                this.selectedList = this.selectedList.filter((item) => !removeSet.has(item.phone));
                this.rebuildSelectedCountMap();
                const removed = before - this.selectedList.length;
                if (removed > 0) {
                    this.showFeedback(`تم إلغاء تحديد ${removed} رقم.`, 'info');
                }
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

            async mergeIntoDeviceContactsPool(rawEntries) {
                const poolMap = new Map();
                for (const existing of this.deviceContacts) {
                    poolMap.set(existing.key, existing);
                }

                let newPoolCount = 0;
                for (const item of rawEntries) {
                    const phone = item.phone;
                    const name = String(item.label || '').trim();
                    if (!phone) continue;
                    const key = phone; // رقم فريد في دفتر البحث لسهولة التأشير
                    const record = {
                        key,
                        phone,
                        name: name || poolMap.get(key)?.name || phone,
                        searchKey: this.normalizeArabicSearch((name || '') + ' ' + phone),
                    };
                    if (!poolMap.has(key)) newPoolCount++;
                    poolMap.set(key, record);
                }

                const merged = Array.from(poolMap.values()).sort((a, b) =>
                    String(a.name || '').localeCompare(String(b.name || ''), 'ar')
                );
                this.deviceContacts = merged;
                await ContactsCacheDB.saveAll(merged);
                return { totalPool: merged.length, newPoolCount };
            },

            addNumbersToSelection(entries) {
                let addedCount = 0;
                let capped = false;

                for (const entry of entries) {
                    if (this.selectedList.length >= this.maxBatchSize) {
                        capped = true;
                        break;
                    }
                    const phone = entry.phone;
                    if (!phone) continue;

                    this.selectedList.push({
                        uid: ++this._uidCounter,
                        phone,
                        label: String(entry.label || '').trim(),
                    });
                    addedCount++;
                }

                this.rebuildSelectedCountMap();
                return { addedCount, capped };
            },

            async openNativeContactsPicker() {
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
                    return null;
                }

                const extracted = [];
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

                    for (const p of contactValidPhones) {
                        extracted.push({ phone: p, label: cleanLabel });
                    }
                }

                return { pickedRawCount: contacts.length, extracted };
            },

            /**
             * جلب أسماء الجوال لحفظها في دفتر البحث الذكي داخل الصفحة:
             * - إذا اختار المستخدم عدداً كبيراً (تحديد الكل من الجوال >= 25 اسم) نحفظها في دفتر البحث ليبحث بكلمة "عسل" ويحدد براحته دون تلوّث القائمة بكل أرقام هاتفه!
             * - وإذا اختار بضعة أسماء فقط (< 25) نحفظها في دفتر البحث ونضيفها أيضاً للمحدد مباشرة.
             */
            async syncAllContactsFromPhone() {
                if (!this.supportsContactPicker || this.isPicking || this.isSubmitting) return;
                this.isPicking = true;

                try {
                    const res = await this.openNativeContactsPicker();
                    if (!res) return;

                    if (res.extracted.length === 0) {
                        this.showFeedback('الأسماء المختارة لا تحتوي على أرقام جوال يمنية صالحة (7XXXXXXXX).', true);
                        return;
                    }

                    const { totalPool } = await this.mergeIntoDeviceContactsPool(res.extracted);

                    if (res.extracted.length < 25) {
                        this.addNumbersToSelection(res.extracted);
                        this.showFeedback(`تمت إضافة ${res.extracted.length} رقم وحفظها في دفتر البحث السريع!`, false);
                    } else {
                        this.showFeedback(`تم جلب وحفظ ${totalPool} اسم في الصفحة! الآن اكتب (عسل) في البحث وحدد براحتك بدون أن ينمسح البحث.`, false);
                    }
                } catch (err) {
                    if (err?.name !== 'AbortError' && err?.name !== 'InvalidStateError') {
                        console.warn('Contacts sync error:', err);
                        this.showFeedback('تعذر فتح جهات الاتصال على هذا الجهاز.', true);
                    }
                } finally {
                    this.isPicking = false;
                }
            },

            async pickDirectToSelection() {
                if (!this.supportsContactPicker || this.isPicking || this.isSubmitting) return;
                this.isPicking = true;
                try {
                    const res = await this.openNativeContactsPicker();
                    if (!res || res.extracted.length === 0) return;
                    await this.mergeIntoDeviceContactsPool(res.extracted);
                    const { addedCount } = this.addNumbersToSelection(res.extracted);
                    this.showFeedback(`تمت إضافة ${addedCount} رقم للقائمة المحددة.`, false);
                } catch (_) {
                } finally {
                    this.isPicking = false;
                }
            },

            decodeQuotedPrintableUtf8(input) {
                const cleaned = String(input || '').replace(/=\r?\n/g, '');
                const bytes = [];
                for (let i = 0; i < cleaned.length; i++) {
                    if (cleaned[i] === '=' && /^[0-9A-Fa-f]{2}$/.test(cleaned.slice(i + 1, i + 3))) {
                        bytes.push(parseInt(cleaned.slice(i + 1, i + 3), 16));
                        i += 2;
                    } else {
                        const encoded = new TextEncoder().encode(cleaned[i]);
                        for (const b of encoded) bytes.push(b);
                    }
                }
                try {
                    return new TextDecoder('utf-8').decode(new Uint8Array(bytes));
                } catch (_) {
                    return cleaned;
                }
            },

            async importVcfFile(event) {
                const file = event?.target?.files?.[0];
                if (!file) return;

                try {
                    const text = await file.text();
                    // دمج الأسطر الملتفة في صيغة Quoted-Printable داخل ملفات vCard
                    const unfolded = text.replace(/=\r?\n/g, '').replace(/\r?\n[ \t]/g, '');
                    const cards = unfolded.split(/BEGIN:VCARD/i);
                    const extracted = [];

                    for (const card of cards) {
                        if (!/END:VCARD/i.test(card)) continue;
                        let name = '';
                        const lines = card.split(/\r?\n/);
                        const phones = [];

                        for (const line of lines) {
                            if (/^FN[;:]/i.test(line)) {
                                const parts = line.split(':');
                                const meta = parts.shift() || '';
                                const rawVal = parts.join(':');
                                name = /QUOTED-PRINTABLE/i.test(meta)
                                    ? this.decodeQuotedPrintableUtf8(rawVal)
                                    : rawVal;
                                name = String(name || '').trim();
                            } else if (/^TEL[;:]/i.test(line)) {
                                const rawTel = line.split(':').slice(1).join(':');
                                const valid = this.extractYemeniPhone(rawTel);
                                if (valid && !phones.includes(valid)) {
                                    phones.push(valid);
                                    if (this.firstPhonePerContactOnly) break;
                                }
                            }
                        }

                        for (const p of phones) {
                            extracted.push({ phone: p, label: name });
                        }
                    }

                    if (extracted.length === 0) {
                        this.showFeedback('لم يتم العثور على أرقام جوال يمنية صالحة داخل الملف.', true);
                        return;
                    }

                    const { totalPool } = await this.mergeIntoDeviceContactsPool(extracted);
                    this.showFeedback(`تم استيراد ${totalPool} اسم بنجاح! ابحث الآن بكلمة (عسل) وحدد بضغطة زر.`, false);
                } catch (err) {
                    console.warn('VCF parse error:', err);
                    this.showFeedback('تعذر قراءة ملف جهات الاتصال (.vcf).', true);
                } finally {
                    event.target.value = '';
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

                const { addedCount, capped } = this.addNumbersToSelection(entries);
                this.rawPasteText = '';

                if (capped) {
                    this.showFeedback(`تمت إضافة ${addedCount} رقم والوصول للحد الأقصى (${this.maxBatchSize}).`, 'warning');
                } else if (addedCount > 0) {
                    this.showFeedback(`تم استخراج وإضافة ${addedCount} رقم بنجاح (الإجمالي: ${this.selectedList.length})!`, false);
                }
            },

            removeItem(uid) {
                this.selectedList = this.selectedList.filter((item) => item.uid !== uid);
                this.rebuildSelectedCountMap();
            },

            clearAll() {
                this.selectedList = [];
                this.selectedPhonesCountMap = {};
                this.filterTerm = '';
                this.visibleLimit = 100;
            },

            formatDuration(minutes) {
                const mins = Math.max(1, Number(minutes || 0));
                if (mins < 60) {
                    return mins + ' دقيقة';
                }
                const hrs = Math.floor(mins / 60);
                const rem = mins % 60;
                if (rem === 0) {
                    return hrs === 1 ? 'ساعة واحدة' : (hrs === 2 ? 'ساعتان' : hrs + ' ساعة');
                }
                const hrLabel = hrs === 1 ? 'ساعة' : (hrs === 2 ? 'ساعتان' : hrs + ' ساعة');
                return `${hrLabel} و ${rem} دقيقة`;
            },

            estimateBatchDuration(count) {
                const n = Number(count || 0);
                if (n <= 0) return '0 دقيقة';
                const breaks = Math.floor(Math.max(0, n - 1) / 20);
                const totalMinutes = Math.max(1, Math.round((n * 1.25) + (breaks * 7)));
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

                    this.clearAll();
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
