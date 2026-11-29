@php
    $barOffice = $currentOffice ?? auth('office')->user();
    $initialLocalSmsEnabled = (bool) ($barOffice && method_exists($barOffice, 'usesLocalSms') && $barOffice->usesLocalSms());
    $initialSimNumber = (int) ($barOffice?->local_sms_sim ?: 1);
    $initialHasCloudFallback = ! empty($barOffice?->httpsms_api_key) && ! empty($barOffice?->httpsms_from_phone);
@endphp

<!-- شريط حالة تطبيق «تيار SMS» المحلي — يظهر حصرياً لمكاتب tiyar_local ولا يظهر أبداً لمكاتب httpsms -->
<div x-data="{
        enabled: {{ $initialLocalSmsEnabled ? 'true' : 'false' }},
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
                const res = await window.TiyarLocalSms.registerWebhooks();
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
    class="px-3 pt-2.5 lg:px-6 lg:pt-3 print:hidden">

    <div class="rounded-xl border px-3 py-2 flex flex-wrap items-center justify-between gap-2 text-xs transition-colors shadow-2xs"
         :class="connected
             ? 'bg-emerald-50/80 border-emerald-200/90 text-emerald-900 dark:bg-emerald-500/10 dark:border-emerald-500/30 dark:text-emerald-200'
             : (checking
                 ? 'bg-slate-50 border-slate-200 text-slate-700 dark:bg-[#24303F] dark:border-slate-700/60 dark:text-slate-200'
                 : 'bg-amber-50/90 border-amber-200/90 text-amber-900 dark:bg-amber-500/10 dark:border-amber-500/30 dark:text-amber-200')">

        <!-- يمين الشريط: مؤشر الاتصال + سبب التشخيص عند الفشل + رقم الشريحة -->
        <div class="flex items-center gap-2 min-w-0">
            <span class="w-2.5 h-2.5 rounded-full shrink-0"
                  :class="checking
                      ? 'bg-amber-400 animate-pulse'
                      : (connected ? 'bg-emerald-500 ring-4 ring-emerald-500/20' : 'bg-rose-500 ring-4 ring-rose-500/20')"></span>

            <div class="flex items-center gap-1.5 flex-wrap min-w-0">
                <span class="font-extrabold truncate"
                      x-text="checking
                          ? 'جاري فحص تطبيق تيار SMS...'
                          : (connected
                              ? 'تيار SMS: متصل وجاهز (يعمل حتى بدون إنترنت)'
                              : ('تيار SMS غير متصل' + (healthReason ? ' — ' + healthReason : '')))"></span>

                <span class="px-1.5 py-0.5 rounded-md text-[10px] font-bold bg-white/80 dark:bg-slate-800/80 border border-black/5 dark:border-white/10"
                      x-text="'شريحة ' + simNumber"></span>

                <template x-if="!checking && !connected && hasCloudFallback">
                    <span class="px-1.5 py-0.5 rounded-md text-[10px] font-bold bg-sky-100/90 text-sky-800 dark:bg-sky-500/20 dark:text-sky-300">
                        البديل السحابي جاهز
                    </span>
                </template>
            </div>
        </div>

        <!-- يسار الشريط: فحص وتشخيص فوري + زر ربط تقارير التسليم (Webhook) -->
        <div class="flex items-center gap-1.5 shrink-0 mr-auto">
            <button type="button"
                    @click="recheckHealth(true)"
                    :disabled="checking"
                    title="إعادة فحص وتشخيص الاتصال بتطبيق تيار SMS"
                    class="w-7 h-7 rounded-lg bg-white/90 hover:bg-white dark:bg-slate-800 dark:hover:bg-slate-700 border border-slate-200/80 dark:border-slate-700 flex items-center justify-center text-slate-600 dark:text-slate-300 transition active:scale-95 disabled:opacity-50">
                <span class="material-symbols-outlined text-[15px]" :class="checking && 'animate-spin'">sync</span>
            </button>

            <button type="button"
                    @click="linkWebhooks()"
                    :disabled="linkingWebhooks"
                    class="h-7 px-2.5 rounded-lg bg-primary hover:bg-slate-800 text-secondary dark:bg-amber-500 dark:hover:bg-amber-400 dark:text-slate-950 font-extrabold text-[11px] inline-flex items-center gap-1 shadow-2xs transition active:scale-95 disabled:opacity-60">
                <template x-if="linkingWebhooks">
                    <span class="w-3 h-3 border-2 border-current border-t-transparent rounded-full animate-spin"></span>
                </template>
                <template x-if="!linkingWebhooks">
                    <span class="material-symbols-outlined text-[14px]" x-text="webhooksLinked ? 'verified' : 'webhook'"></span>
                </template>
                <span x-text="linkingWebhooks ? 'جاري الربط...' : 'ربط تقارير التسليم (Webhook)'"></span>
            </button>
        </div>
    </div>

    <!-- صندوق نسخ مفتاح التوقيع اليدوي (يظهر فقط إن لم يدعم إصدار التطبيق PATCH /settings تلقائياً) -->
    <div x-show="manualSecretBox && webhookSecret"
         x-cloak
         class="mt-1.5 rounded-xl bg-white dark:bg-[#24303F] border border-amber-300 dark:border-amber-500/40 p-2.5 text-[11px] space-y-1.5 shadow-xs">
        <div class="flex items-center justify-between gap-2">
            <p class="font-extrabold text-slate-800 dark:text-slate-100">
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
                   class="flex-1 rounded-lg bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 px-2.5 py-1.5 font-mono text-[11px] text-slate-700 dark:text-slate-200 select-all outline-none">
            <button type="button"
                    @click="copySigningKey()"
                    class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-[11px] shrink-0 transition">
                <span x-text="secretCopied ? 'تم النسخ ✓' : 'نسخ المفتاح'"></span>
            </button>
        </div>
    </div>
</div>
