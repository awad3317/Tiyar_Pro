@php
    $barOffice = $office ?? $currentOffice ?? auth('office')->user();
    $initialLocalSmsEnabled = (bool) ($barOffice && method_exists($barOffice, 'usesLocalSms') && $barOffice->usesLocalSms());
    $initialSimNumber = (int) ($barOffice?->local_sms_sim ?: 1);
    $initialHasCloudFallback = ! empty($barOffice?->httpsms_api_key) && ! empty($barOffice?->httpsms_from_phone);
    $initialWebhookUrl = $initialLocalSmsEnabled ? route('webhooks.tiyar-sms', $barOffice->id) : '';
    $initialWebhookSecret = $initialLocalSmsEnabled ? (string) ($barOffice->local_sms_webhook_secret ?? '') : '';
@endphp

<!-- بطاقة حالة وإعدادات تطبيق «تيار SMS» المحلي — تظهر حصرياً لمكاتب tiyar_local داخل إعدادات الواتساب ولا تظهر أبداً لمكاتب httpsms -->
<div x-data="{
        enabled: {{ $initialLocalSmsEnabled ? 'true' : 'false' }},
        serverLocalSmsEnabled: {{ $initialLocalSmsEnabled ? 'true' : 'false' }},
        fallbackWebhookUrl: @js($initialWebhookUrl),
        fallbackWebhookSecret: @js($initialWebhookSecret),
        checking: {{ $initialLocalSmsEnabled ? 'true' : 'false' }},
        connected: false,
        healthReason: '',
        linkingWebhooks: false,
        webhooksLinked: false,
        simNumber: {{ $initialSimNumber }},
        hasCloudFallback: {{ $initialHasCloudFallback ? 'true' : 'false' }},
        manualSecretBox: false,
        webhookSecret: '',
        secretCopied: false,
        hasNativeSmsSettings: Boolean(window.TiyarApp && typeof window.TiyarApp.openSmsSettings === 'function'),
        hasNativeWebhookBridge: Boolean(window.TiyarApp && typeof window.TiyarApp.registerWebhooks === 'function'),

        initBar() {
            const applyCfg = (cfg) => {
                if (cfg && cfg.enabled === true && cfg.sms_provider === 'tiyar_local') {
                    this.enabled = true;
                    this.simNumber = Number(cfg.sim_number || 1);
                    this.hasCloudFallback = Boolean(cfg.has_cloud_fallback);
                    this.webhooksLinked = Boolean(window.TiyarLocalSms?.areWebhooksMarkedLinked?.(cfg.webhook_url));
                    const lastHealth = window.TiyarLocalSms?.getLastHealth?.();
                    if (typeof lastHealth === 'boolean') {
                        this.connected = lastHealth;
                        this.healthReason = window.TiyarLocalSms?.getLastHealthReason?.() || '';
                        this.checking = false;
                    } else {
                        this.recheckHealth(false);
                    }
                } else if (this.hasNativeWebhookBridge && this.serverLocalSmsEnabled && this.fallbackWebhookUrl) {
                    // داخل التطبيق المدمج: السماح بربط الـ Webhooks حتى لو كانت بيانات HTTP المحلية (username/password) فارغة
                    this.enabled = true;
                    this.webhooksLinked = Boolean(window.TiyarLocalSms?.areWebhooksMarkedLinked?.(this.fallbackWebhookUrl));
                    const lastHealth = window.TiyarLocalSms?.getLastHealth?.();
                    if (typeof lastHealth === 'boolean') {
                        this.connected = lastHealth;
                        this.healthReason = window.TiyarLocalSms?.getLastHealthReason?.() || '';
                        this.checking = false;
                    } else {
                        this.recheckHealth(false);
                    }
                } else {
                    this.enabled = false;
                    this.checking = false;
                    this.connected = false;
                    this.healthReason = '';
                    this.manualSecretBox = false;
                }
            };

            const cached = window.TiyarLocalSms?.getConfig?.();
            if (cached) {
                applyCfg(cached);
            } else if (this.enabled && window.TiyarLocalSms) {
                this.recheckHealth(false);
            }

            window.addEventListener('tiyar-local-sms:config', (ev) => {
                const detail = ev.detail || {};
                if (detail.enabled && detail.config) {
                    applyCfg(detail.config);
                } else {
                    applyCfg(null);
                }
            });

            window.addEventListener('tiyar-local-sms:health', (ev) => {
                const detail = ev.detail || {};
                this.connected = Boolean(detail.connected);
                this.healthReason = detail.connected ? '' : String(detail.reason || '');
                this.checking = false;
            });

            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'visible' && this.enabled && window.TiyarLocalSms) {
                    window.TiyarLocalSms.checkHealth(1500).catch(() => {});
                }
            });
        },

        async recheckHealth(manual = false) {
            if (!window.TiyarLocalSms || !this.enabled) return;
            this.checking = true;
            try {
                if (manual && navigator.onLine) {
                    await window.TiyarLocalSms.syncConfig({ force: true }).catch(() => {});
                }
                const ok = await window.TiyarLocalSms.checkHealth(1500);
                this.connected = ok;
                this.healthReason = ok ? '' : (window.TiyarLocalSms.getLastHealthReason?.() || 'التطبيق مغلق');

                if (manual) {
                    window.dispatchEvent(new CustomEvent('office-toast', {
                        detail: {
                            message: ok
                                ? 'تطبيق تيار SMS متصل وجاهز للإرسال (شريحة ' + this.simNumber + ') ✓'
                                : 'تعذر الاتصال بتطبيق تيار SMS: ' + this.healthReason,
                            type: ok ? 'success' : 'error'
                        }
                    }));
                }
            } finally {
                this.checking = false;
            }
        },

        async linkWebhooks() {
            if (!window.TiyarLocalSms || this.linkingWebhooks) return;
            this.linkingWebhooks = true;
            this.manualSecretBox = false;
            try {
                const res = await window.TiyarLocalSms.registerWebhooks(
                    (this.hasNativeWebhookBridge && this.fallbackWebhookUrl)
                        ? {
                            webhook_url: this.fallbackWebhookUrl,
                            webhook_secret: this.fallbackWebhookSecret,
                        }
                        : undefined
                );
                if (res && res.ok) {
                    this.connected = true;
                    this.healthReason = '';
                    this.webhooksLinked = true;
                    if (res.manualSecretRequired && res.webhookSecret) {
                        this.webhookSecret = res.webhookSecret;
                        this.manualSecretBox = true;
                        window.dispatchEvent(new CustomEvent('office-toast', {
                            detail: { message: res.message, type: 'warning' }
                        }));
                    } else {
                        window.dispatchEvent(new CustomEvent('office-toast', {
                            detail: { message: res.message || 'تم ربط تقارير التسليم في تطبيق تيار SMS بنجاح!', type: 'success' }
                        }));
                    }
                } else {
                    window.dispatchEvent(new CustomEvent('office-toast', {
                        detail: { message: res?.message || 'تعذر ربط تقارير التسليم مع تطبيق تيار SMS.', type: 'error' }
                    }));
                }
            } finally {
                this.linkingWebhooks = false;
            }
        },

        copySigningKey() {
            if (!this.webhookSecret) return;
            navigator.clipboard?.writeText(this.webhookSecret);
            this.secretCopied = true;
            setTimeout(() => { this.secretCopied = false; }, 2200);
        }
    }"
    x-init="initBar()"
    x-show="enabled"
    x-cloak
    @if (! $initialLocalSmsEnabled) style="display: none;" @endif
    class="bg-white lg:dark:bg-[#24303F] rounded-2xl border border-slate-200/80 lg:border-gray-200 lg:dark:border-slate-700/60 shadow-sm overflow-hidden lg:max-w-2xl print:hidden">

    <!-- رأس البطاقة وحالة الاتصال بتطبيق تيار SMS -->
    <div class="p-4 flex items-center justify-between gap-3">
        <div class="flex items-center gap-3 min-w-0">
            <div class="w-11 h-11 rounded-xl flex items-center justify-center transition-colors shrink-0"
                 :class="connected
                     ? 'bg-emerald-50 text-emerald-600 lg:dark:bg-emerald-500/15 lg:dark:text-emerald-400'
                     : (checking
                         ? 'bg-slate-100 text-slate-400 lg:dark:bg-slate-800'
                         : 'bg-amber-50 text-amber-600 lg:dark:bg-amber-500/15 lg:dark:text-amber-400')">
                <span class="material-symbols-outlined text-2xl"
                      :class="checking ? 'animate-spin' : ''"
                      x-text="checking ? 'sync' : (connected ? 'sms' : 'sms_failed')"></span>
            </div>

            <div class="min-w-0">
                <div class="flex items-center gap-1.5 flex-wrap">
                    <p class="text-sm font-extrabold text-slate-800 lg:dark:text-slate-100"
                       x-text="checking
                           ? 'جاري فحص تطبيق تيار SMS...'
                           : (connected ? 'تيار SMS: متصل على هذا الجوال' : 'تيار SMS: غير متصل')"></p>

                    <span class="px-2 py-0.5 rounded-md text-[10px] font-extrabold bg-slate-100 text-slate-700 lg:dark:bg-slate-800 lg:dark:text-slate-300 border border-slate-200/80 lg:dark:border-slate-700"
                          x-text="'شريحة ' + simNumber"></span>

                    <template x-if="!checking && !connected && hasCloudFallback">
                        <span class="px-2 py-0.5 rounded-md text-[10px] font-extrabold bg-sky-50 text-sky-700 border border-sky-200/80 lg:dark:bg-sky-500/15 lg:dark:text-sky-300 lg:dark:border-sky-500/30">
                            البديل السحابي جاهز
                        </span>
                    </template>
                </div>

                <p class="text-[11px] font-bold mt-0.5"
                   :class="connected
                       ? 'text-emerald-600 lg:dark:text-emerald-400'
                       : (checking ? 'text-slate-400' : 'text-rose-500 lg:dark:text-rose-400')"
                   x-text="checking
                       ? (hasNativeSmsSettings ? 'يتم التحقق من بوابة SMS المدمجة في التطبيق...' : 'يتم التحقق من الخادم المحلي (127.0.0.1:8080)...')
                       : (connected
                           ? 'الإرسال المباشر عبر شريحة الجوال جاهز ويعمل حتى بدون إنترنت'
                           : (healthReason || 'تأكد من فتح تطبيق تيار SMS وتفعيل الخادم المحلي'))"></p>
            </div>
        </div>

        <!-- زر تحديث وتشخيص الحالة -->
        <button type="button"
                @click="recheckHealth(true)"
                :disabled="checking"
                title="إعادة فحص وتشخيص الاتصال بتطبيق تيار SMS"
                class="w-8 h-8 rounded-lg bg-slate-50 border border-slate-200 lg:dark:bg-[#1A222C] lg:dark:border-slate-700 flex items-center justify-center text-slate-400 hover:text-primary lg:dark:hover:text-amber-400 hover:border-primary/30 transition-colors disabled:opacity-50 shrink-0">
            <span class="material-symbols-outlined text-base" :class="checking ? 'animate-spin' : ''">refresh</span>
        </button>
    </div>

    <!-- زر ربط تقارير التسليم (Webhook) + إعدادات بوابة SMS داخل تطبيق أندرويد -->
    <div class="border-t border-slate-100 lg:dark:border-slate-700/60 p-3 flex flex-col gap-2.5">
        <button type="button"
                x-show="hasNativeSmsSettings"
                x-cloak
                style="display: none;"
                @click="window.TiyarApp?.openSmsSettings?.()"
                class="w-full flex items-center justify-center gap-2 py-2.5 px-3 rounded-xl bg-sky-50 hover:bg-sky-100 text-sky-700 border border-sky-200/80 lg:dark:bg-sky-500/15 lg:dark:hover:bg-sky-500/25 lg:dark:text-sky-300 lg:dark:border-sky-500/30 text-xs font-extrabold transition-colors">
            <span class="material-symbols-outlined text-base">settings</span>
            <span>إعدادات بوابة SMS</span>
        </button>

        <button type="button"
                @click="linkWebhooks()"
                :disabled="linkingWebhooks"
                class="w-full flex items-center justify-center gap-2 py-2.5 px-3 rounded-xl bg-primary hover:bg-slate-800 text-secondary lg:dark:bg-amber-500 lg:dark:hover:bg-amber-400 lg:dark:text-slate-950 text-xs font-extrabold transition-colors disabled:opacity-60 shadow-xs">
            <template x-if="linkingWebhooks">
                <span class="w-3.5 h-3.5 border-2 border-current border-t-transparent rounded-full animate-spin"></span>
            </template>
            <template x-if="!linkingWebhooks">
                <span class="material-symbols-outlined text-base" x-text="webhooksLinked ? 'verified' : 'webhook'"></span>
            </template>
            <span x-text="linkingWebhooks ? 'جاري ربط تقارير التسليم...' : 'ربط تقارير التسليم (Webhook)'"></span>
        </button>

        <!-- صندوق نسخ مفتاح التوقيع اليدوي (يظهر فقط إن لم يدعم إصدار التطبيق PATCH /settings تلقائياً) -->
        <div x-show="manualSecretBox && webhookSecret"
             x-cloak
             class="rounded-xl bg-amber-50/70 lg:dark:bg-[#1A222C] border border-amber-300 lg:dark:border-amber-500/40 p-2.5 text-[11px] space-y-1.5">
            <div class="flex items-center justify-between gap-2">
                <p class="font-extrabold text-slate-800 lg:dark:text-slate-100">
                    انسخ مفتاح التوقيع والصقه في إعدادات تطبيق «تيار SMS» (Webhooks → Signing Key):
                </p>
                <button type="button"
                        @click="manualSecretBox = false"
                        class="text-slate-400 hover:text-slate-600 text-xs font-bold px-1">✕</button>
            </div>
            <div class="flex items-center gap-1.5">
                <input type="text"
                       readonly
                       :value="webhookSecret"
                       dir="ltr"
                       class="flex-1 rounded-lg bg-white lg:dark:bg-slate-900 border border-slate-200 lg:dark:border-slate-700 px-2.5 py-1.5 font-mono text-[11px] text-slate-700 lg:dark:text-slate-200 select-all outline-none">
                <button type="button"
                        @click="copySigningKey()"
                        class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[11px] shrink-0 transition">
                    <span x-text="secretCopied ? 'تم النسخ ✓' : 'نسخ المفتاح'"></span>
                </button>
            </div>
        </div>
    </div>
</div>
