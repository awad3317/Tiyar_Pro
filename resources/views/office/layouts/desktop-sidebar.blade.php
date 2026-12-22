@php
    $sbOffice = auth('office')->user();
    $sbOfficeId = (int) ($sbOffice?->id ?? 0);
    $sbProfile = $sbOffice ? $sbOffice->getResolvedProfile() : [];
    $sbBrandIcon = $sbProfile['icon_url'] ?? $sbProfile['logo_url'] ?? asset('icons/icon-192.png');

    $sbHasOutgoing = $sbOffice && $sbOffice->hasFeature('outgoing_parcels');
    $sbHasSentShipments = $sbOffice && $sbOffice->hasFeature('sent_shipments');
    $sbHasExternalLinks = $sbOffice && $sbOffice->hasFeature('external_partner_links');
    $sbHasVip = $sbOffice && $sbOffice->hasFeature('vip_customers_tab');
    $sbHasBulkWhatsapp = $sbOffice && $sbOffice->hasFeature('bulk_whatsapp_tab');

    $sbIsDashboard = request()->routeIs('office.dashboard');
    $sbIsIncoming = request()->routeIs('office.parcels.*');
    $sbIsOutgoing = request()->routeIs('office.outgoing-parcels.*');
    $sbIsTransit = request()->routeIs('office.transit-parcels.*') || request()->is('office/transit-parcels*');
    $sbIsShipmentsSent = request()->routeIs('office.shipments.sent.*');
    $sbIsShipmentsReceived = request()->routeIs('office.shipments.received.*');
    $sbIsExternalLinks = request()->routeIs('office.external-partner-links.*');
    $sbIsVip = request()->routeIs('office.favorite_customers.*');
    $sbIsBulkWhatsapp = request()->routeIs('office.bulk_whatsapp.*');
    $sbIsWhatsapp = request()->routeIs('office.whatsapp.*');

    $sbTransitCount = null;
    if (isset($inTransitCount)) {
        $sbTransitCount = (int) $inTransitCount;
    } elseif (isset($transitParcels) && is_countable($transitParcels)) {
        $sbTransitCount = count($transitParcels);
    }

    $sbPendingShipmentsCount = null;
    if (isset($pendingReceivedShipmentsCount)) {
        $sbPendingShipmentsCount = (int) $pendingReceivedShipmentsCount;
    } elseif ($sbOffice && class_exists(\App\Services\ShipmentService::class)) {
        try {
            $sbPendingShipmentsCount = \App\Services\ShipmentService::countPendingReceivedShipments($sbOffice);
        } catch (\Throwable $e) {
            $sbPendingShipmentsCount = null;
        }
    }
@endphp

{{-- القائمة الجانبية الثابتة لنسخة سطح المكتب فقط (لا تظهر إطلاقاً على الجوال < 1024px) --}}
<aside
    x-data="{
        officeId: {{ $sbOfficeId }},
        transitCount: {{ $sbTransitCount !== null ? $sbTransitCount : 0 }},
        pendingShipmentsCount: {{ $sbPendingShipmentsCount !== null ? $sbPendingShipmentsCount : 0 }},
        canInstallPwa: false,
        isStandalonePwa: false,
        hasNativeSmsSettings: Boolean(window.TiyarApp && typeof window.TiyarApp.openSmsSettings === 'function'),
        hasNativeAppUpdater: Boolean(window.TiyarApp && typeof window.TiyarApp.checkForUpdate === 'function'),
        sidebarCollapsed: document.documentElement.classList.contains('mursal-sidebar-collapsed'),

        toggleSidebar() {
            this.sidebarCollapsed = !this.sidebarCollapsed;
            document.documentElement.classList.toggle('mursal-sidebar-collapsed', this.sidebarCollapsed);
            try {
                localStorage.setItem('mursal_sidebar_collapsed', this.sidebarCollapsed ? '1' : '0');
            } catch (e) {}
        },

        init() {
            if ({{ $sbTransitCount === null ? 'true' : 'false' }}) {
                const st = parseInt(localStorage.getItem('mursal_transit_count_' + this.officeId) || '0', 10);
                this.transitCount = Number.isNaN(st) ? 0 : Math.max(0, st);
            }
            if ({{ $sbPendingShipmentsCount === null ? 'true' : 'false' }}) {
                const ss = parseInt(localStorage.getItem('mursal_shipments_pending_' + this.officeId) || '0', 10);
                this.pendingShipmentsCount = Number.isNaN(ss) ? 0 : Math.max(0, ss);
            }
            if (window.MursalDesktopPWA) {
                this.canInstallPwa = window.MursalDesktopPWA.canInstall();
                this.isStandalonePwa = window.MursalDesktopPWA.isStandalone();
            }
        }
    }"
    @transit-count-updated.window="transitCount = Math.max(0, parseInt($event.detail?.count || 0, 10) || 0)"
    @shipments-pending-updated.window="pendingShipmentsCount = Math.max(0, parseInt($event.detail?.count || 0, 10) || 0)"
    @mursal-pwa-state.window="canInstallPwa = Boolean($event.detail?.canInstall); isStandalonePwa = Boolean($event.detail?.isStandalone)"
    class="mursal-desktop-sidebar hidden lg:flex lg:flex-col lg:h-screen lg:sticky lg:top-0 bg-[#1C2434] text-slate-200 border-l border-slate-800/90 dark:border-slate-700/60 shrink-0 select-none z-40 transition-[width] duration-200 print:hidden">

    {{-- 1. هوية المكتب بالأعلى + زر طي/توسيع القائمة --}}
    <div class="p-4 border-b border-white/10 dark:border-slate-700/60">
        <div class="sb-header-row flex items-center justify-between gap-2.5">
            <div class="flex items-center gap-3 min-w-0 flex-1 sb-brand-wrap">
                <div class="w-10 h-10 rounded-xl bg-white/10 border border-white/15 p-1.5 flex items-center justify-center shrink-0 overflow-hidden">
                    <img src="{{ $sbBrandIcon }}"
                         alt="{{ $sbOffice?->name ?? 'مُرسَل' }}"
                         class="w-full h-full object-contain">
                </div>
                <div class="sb-expanded-only min-w-0 flex-1">
                    <h2 class="font-extrabold text-sm text-white truncate">{{ $sbOffice?->name ?? 'مكتب مُرسَل' }}</h2>
                    <p class="text-[11px] text-slate-400 truncate mt-0.5">{{ $sbOffice?->branch_name ?? 'المركز الرئيسي' }}</p>
                </div>
            </div>

            <button type="button"
                    @click="toggleSidebar()"
                    :title="sidebarCollapsed ? 'توسيع القائمة الجانبية' : 'طي القائمة الجانبية لتوسيع الجداول'"
                    aria-label="طي أو توسيع القائمة الجانبية"
                    class="w-8 h-8 rounded-lg bg-white/5 hover:bg-white/10 text-slate-300 hover:text-white border border-white/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#F59E0B] flex items-center justify-center shrink-0 transition-colors">
                <span class="material-symbols-outlined text-[18px]"
                      x-text="sidebarCollapsed ? 'keyboard_double_arrow_left' : 'keyboard_double_arrow_right'">keyboard_double_arrow_right</span>
            </button>
        </div>

        {{-- زر تثبيت البرنامج على الكمبيوتر (يظهر تلقائياً عندما يكون المتصفح جاهزاً للتثبيت) --}}
        <button type="button"
                x-show="canInstallPwa && !isStandalonePwa"
                x-cloak
                @click="window.MursalDesktopPWA && window.MursalDesktopPWA.promptInstall()"
                title="تثبيت البرنامج على الكمبيوتر"
                class="sb-nav-link mt-3 w-full py-2 px-3 rounded-xl bg-amber-500/15 hover:bg-amber-500/25 text-amber-300 border border-amber-500/30 text-xs font-extrabold flex items-center justify-center gap-2 transition-colors">
            <span class="material-symbols-outlined text-lg shrink-0">install_desktop</span>
            <span class="sb-expanded-only truncate">تثبيت البرنامج على الكمبيوتر</span>
        </button>
    </div>

    {{-- 2. أقسام النظام الرئيسية --}}
    <nav class="flex-1 overflow-y-auto no-scrollbar px-3 py-4 space-y-5 text-xs">

        {{-- المجموعة أ: نظرة عامة --}}
        <div class="space-y-1">
            <p class="sb-expanded-only px-3 text-[10px] font-extrabold text-slate-400/80 uppercase tracking-wider mb-1.5">نظرة عامة</p>

            <a href="{{ route('office.dashboard') }}"
               data-nav-label="الرئيسية"
               title="لوحة التحكم والبحث"
               class="sb-nav-link relative overflow-hidden flex items-center gap-3 px-3 py-2.5 rounded-xl transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#F59E0B]/80 {{ $sbIsDashboard ? 'bg-[#333A48] text-white border border-white/10 font-extrabold shadow-xs' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white font-bold border border-transparent' }}">
                @if ($sbIsDashboard)
                    <span class="absolute right-0 top-1.5 bottom-1.5 w-1 rounded-l-full bg-[#F59E0B]"></span>
                @endif
                <span class="material-symbols-outlined text-xl shrink-0 {{ $sbIsDashboard ? 'text-[#F59E0B]' : 'text-slate-400' }}">dashboard</span>
                <span class="sb-expanded-only flex-1 truncate">لوحة التحكم والبحث</span>
            </a>
        </div>

        {{-- المجموعة ب: حركة الطرود --}}
        <div class="space-y-1">
            <p class="sb-expanded-only px-3 text-[10px] font-extrabold text-slate-400/80 uppercase tracking-wider mb-1.5">إدارة الطرود والسندات</p>
            <div class="sb-collapsed-only hidden border-t border-white/10 mx-2 my-2"></div>

            <a href="{{ route('office.parcels.index') }}"
               data-nav-label="الطرود المستلمة"
               title="الطرود المستلمة"
               class="sb-nav-link relative overflow-hidden flex items-center gap-3 px-3 py-2.5 rounded-xl transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#F59E0B]/80 {{ $sbIsIncoming ? 'bg-[#333A48] text-white border border-white/10 font-extrabold shadow-xs' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white font-bold border border-transparent' }}">
                @if ($sbIsIncoming)
                    <span class="absolute right-0 top-1.5 bottom-1.5 w-1 rounded-l-full bg-[#F59E0B]"></span>
                @endif
                <span class="material-symbols-outlined text-xl shrink-0 {{ $sbIsIncoming ? 'text-[#F59E0B]' : 'text-sky-400' }}">move_to_inbox</span>
                <span class="sb-expanded-only flex-1 truncate">الطرود المستلمة</span>
                <span class="sb-expanded-only text-[9px] px-1.5 py-0.5 rounded {{ $sbIsIncoming ? 'bg-[#F59E0B]/20 text-amber-300' : 'bg-white/10 text-slate-300' }}">أوفلاين</span>
            </a>

            @if ($sbHasOutgoing)
                <a href="{{ route('office.outgoing-parcels.index') }}"
                   data-nav-label="الطرود المرسلة"
                   title="الطرود المرسلة والسندات"
                   class="sb-nav-link group relative overflow-hidden flex items-center gap-3 px-3 py-2.5 rounded-xl transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#F59E0B]/80 {{ $sbIsOutgoing ? 'bg-[#333A48] text-white border border-white/10 font-extrabold shadow-xs' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white font-bold border border-transparent' }}">
                    @if ($sbIsOutgoing)
                        <span class="absolute right-0 top-1.5 bottom-1.5 w-1 rounded-l-full bg-[#F59E0B]"></span>
                    @endif
                    <span class="material-symbols-outlined text-xl shrink-0 {{ $sbIsOutgoing ? 'text-[#F59E0B]' : 'text-amber-400' }}">outbox</span>
                    <span class="sb-expanded-only flex-1 truncate">الطرود المرسلة والسندات</span>
                    <span class="sb-expanded-only material-symbols-outlined text-sm {{ $sbIsOutgoing ? 'text-teal-300' : 'text-slate-400 group-hover:text-teal-300' }}" title="طباعة السندات">print</span>
                </a>
            @else
                <button type="button"
                        title="الطرود المرسلة (غير مفعّلة)"
                        @click="typeof showFeedback === 'function' && showFeedback('ميزة الطرود المرسلة غير مفعّلة لهذا المكتب، يرجى التواصل مع الإدارة لتفعيلها.', true)"
                        class="sb-nav-link w-full flex items-center gap-3 px-3 py-2.5 rounded-xl font-bold text-slate-500 hover:bg-white/[0.04] transition-colors text-right border border-transparent">
                    <span class="material-symbols-outlined text-xl shrink-0 text-slate-500">outbox</span>
                    <span class="sb-expanded-only flex-1 truncate">الطرود المرسلة</span>
                    <span class="sb-expanded-only material-symbols-outlined text-sm text-amber-500/80">lock</span>
                </button>
            @endif

            <a href="{{ route('office.transit-parcels.index') }}"
               data-nav-label="الطرود في الطريق"
               title="قادمة في الطريق"
               class="sb-nav-link relative overflow-hidden flex items-center gap-3 px-3 py-2.5 rounded-xl transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#F59E0B]/80 {{ $sbIsTransit ? 'bg-[#333A48] text-white border border-white/10 font-extrabold shadow-xs' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white font-bold border border-transparent' }}">
                @if ($sbIsTransit)
                    <span class="absolute right-0 top-1.5 bottom-1.5 w-1 rounded-l-full bg-[#F59E0B]"></span>
                @endif
                <span class="material-symbols-outlined text-xl shrink-0 {{ $sbIsTransit ? 'text-[#F59E0B]' : 'text-emerald-400' }}">local_shipping</span>
                <span class="sb-expanded-only flex-1 truncate">قادمة في الطريق</span>
                <span x-show="transitCount > 0"
                      x-cloak
                      class="sb-badge min-w-[22px] h-5 px-1.5 rounded-full text-[10px] font-black flex items-center justify-center {{ $sbIsTransit ? 'bg-[#F59E0B] text-slate-950' : 'bg-amber-500/20 text-amber-300' }}"
                      x-text="transitCount > 99 ? '99+' : transitCount"></span>
                <span x-show="transitCount === 0"
                      class="sb-expanded-only text-[9px] px-1.5 py-0.5 rounded {{ $sbIsTransit ? 'bg-[#F59E0B]/20 text-amber-300' : 'bg-white/10 text-slate-300' }}">أوفلاين</span>
            </a>
        </div>

        {{-- المجموعة ج: الكشوفات والشحنات --}}
        <div class="space-y-1">
            <p class="sb-expanded-only px-3 text-[10px] font-extrabold text-slate-400/80 uppercase tracking-wider mb-1.5">الكشوفات والشحنات</p>
            <div class="sb-collapsed-only hidden border-t border-white/10 mx-2 my-2"></div>

            @if ($sbHasSentShipments)
                <a href="{{ route('office.shipments.sent.index') }}"
                   data-nav-label="الشحنات المرسلة"
                   title="الشحنات المرسلة (A4)"
                   class="sb-nav-link relative overflow-hidden flex items-center gap-3 px-3 py-2.5 rounded-xl transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#F59E0B]/80 {{ $sbIsShipmentsSent ? 'bg-[#333A48] text-white border border-white/10 font-extrabold shadow-xs' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white font-bold border border-transparent' }}">
                    @if ($sbIsShipmentsSent)
                        <span class="absolute right-0 top-1.5 bottom-1.5 w-1 rounded-l-full bg-[#F59E0B]"></span>
                    @endif
                    <span class="material-symbols-outlined text-xl shrink-0 {{ $sbIsShipmentsSent ? 'text-[#F59E0B]' : 'text-amber-400' }}">outbound</span>
                    <span class="sb-expanded-only flex-1 truncate">الشحنات المرسلة (A4)</span>
                    <span class="sb-expanded-only text-[9px] px-1.5 py-0.5 rounded {{ $sbIsShipmentsSent ? 'bg-[#F59E0B]/20 text-amber-300' : 'bg-white/10 text-slate-300' }}">أوفلاين</span>
                </a>
            @else
                <button type="button"
                        title="الشحنات المرسلة (غير مفعّلة)"
                        @click="typeof showFeedback === 'function' && showFeedback('ميزة الشحنات المرسلة غير مفعّلة لهذا المكتب، يرجى التواصل مع الإدارة لتفعيلها.', true)"
                        class="sb-nav-link w-full flex items-center gap-3 px-3 py-2.5 rounded-xl font-bold text-slate-500 hover:bg-white/[0.04] transition-colors text-right border border-transparent">
                    <span class="material-symbols-outlined text-xl shrink-0 text-slate-500">outbound</span>
                    <span class="sb-expanded-only flex-1 truncate">الشحنات المرسلة</span>
                    <span class="sb-expanded-only material-symbols-outlined text-sm text-amber-500/80">lock</span>
                </button>
            @endif

            <a href="{{ route('office.shipments.received.index') }}"
               data-nav-label="الشحنات المستلمة"
               title="الشحنات المستلمة"
               class="sb-nav-link relative overflow-hidden flex items-center gap-3 px-3 py-2.5 rounded-xl transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#F59E0B]/80 {{ $sbIsShipmentsReceived ? 'bg-[#333A48] text-white border border-white/10 font-extrabold shadow-xs' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white font-bold border border-transparent' }}">
                @if ($sbIsShipmentsReceived)
                    <span class="absolute right-0 top-1.5 bottom-1.5 w-1 rounded-l-full bg-[#F59E0B]"></span>
                @endif
                <span class="material-symbols-outlined text-xl shrink-0 {{ $sbIsShipmentsReceived ? 'text-[#F59E0B]' : 'text-teal-400' }}">qr_code_scanner</span>
                <span class="sb-expanded-only flex-1 truncate">الشحنات المستلمة</span>
                <span x-show="pendingShipmentsCount > 0"
                      x-cloak
                      class="sb-badge min-w-[22px] h-5 px-1.5 rounded-full text-[10px] font-black flex items-center justify-center bg-rose-500 text-white"
                      x-text="pendingShipmentsCount > 99 ? '99+' : pendingShipmentsCount"></span>
            </a>

            @if ($sbHasExternalLinks)
                <a href="{{ route('office.external-partner-links.index') }}"
                   data-nav-label="روابط المكاتب الخارجية"
                   title="روابط المكاتب الخارجية"
                   class="sb-nav-link relative overflow-hidden flex items-center gap-3 px-3 py-2.5 rounded-xl transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#F59E0B]/80 {{ $sbIsExternalLinks ? 'bg-[#333A48] text-white border border-white/10 font-extrabold shadow-xs' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white font-bold border border-transparent' }}">
                    @if ($sbIsExternalLinks)
                        <span class="absolute right-0 top-1.5 bottom-1.5 w-1 rounded-l-full bg-[#F59E0B]"></span>
                    @endif
                    <span class="material-symbols-outlined text-xl shrink-0 {{ $sbIsExternalLinks ? 'text-[#F59E0B]' : 'text-violet-400' }}">add_link</span>
                    <span class="sb-expanded-only flex-1 truncate">روابط المكاتب الخارجية</span>
                </a>
            @endif
        </div>

        {{-- المجموعة د: العملاء والإعدادات --}}
        <div class="space-y-1">
            <p class="sb-expanded-only px-3 text-[10px] font-extrabold text-slate-400/80 uppercase tracking-wider mb-1.5">العملاء والإعدادات</p>
            <div class="sb-collapsed-only hidden border-t border-white/10 mx-2 my-2"></div>

            @if ($sbHasVip)
                <a href="{{ route('office.favorite_customers.index') }}"
                   data-nav-label="العملاء المميزين"
                   title="العملاء المميزون"
                   class="sb-nav-link relative overflow-hidden flex items-center gap-3 px-3 py-2.5 rounded-xl transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#F59E0B]/80 {{ $sbIsVip ? 'bg-[#333A48] text-white border border-white/10 font-extrabold shadow-xs' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white font-bold border border-transparent' }}">
                    @if ($sbIsVip)
                        <span class="absolute right-0 top-1.5 bottom-1.5 w-1 rounded-l-full bg-[#F59E0B]"></span>
                    @endif
                    <span class="material-symbols-outlined text-xl shrink-0 {{ $sbIsVip ? 'text-[#F59E0B]' : 'text-amber-300' }}">stars</span>
                    <span class="sb-expanded-only flex-1 truncate">العملاء المميزون</span>
                    <span class="sb-expanded-only text-[9px] px-1.5 py-0.5 rounded {{ $sbIsVip ? 'bg-[#F59E0B]/20 text-amber-300' : 'bg-white/10 text-slate-300' }}">أوفلاين</span>
                </a>
            @endif

            @if ($sbHasBulkWhatsapp)
                <a href="{{ route('office.bulk_whatsapp.index') }}"
                   data-nav-label="واتساب جماعي"
                   title="إرسال واتساب جماعي سريع"
                   class="sb-nav-link relative overflow-hidden flex items-center gap-3 px-3 py-2.5 rounded-xl transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#F59E0B]/80 {{ $sbIsBulkWhatsapp ? 'bg-[#333A48] text-white border border-white/10 font-extrabold shadow-xs' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white font-bold border border-transparent' }}">
                    @if ($sbIsBulkWhatsapp)
                        <span class="absolute right-0 top-1.5 bottom-1.5 w-1 rounded-l-full bg-[#F59E0B]"></span>
                    @endif
                    <span class="material-symbols-outlined text-xl shrink-0 {{ $sbIsBulkWhatsapp ? 'text-[#F59E0B]' : 'text-emerald-400' }}">perm_phone_msg</span>
                    <span class="sb-expanded-only flex-1 truncate">واتساب جماعي سريع</span>
                </a>
            @endif

            <a href="{{ route('office.whatsapp.index') }}"
               data-nav-label="إعدادات الواتساب"
               title="إعدادات الواتساب"
               class="sb-nav-link relative overflow-hidden flex items-center gap-3 px-3 py-2.5 rounded-xl transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#F59E0B]/80 {{ $sbIsWhatsapp ? 'bg-[#333A48] text-white border border-white/10 font-extrabold shadow-xs' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white font-bold border border-transparent' }}">
                @if ($sbIsWhatsapp)
                    <span class="absolute right-0 top-1.5 bottom-1.5 w-1 rounded-l-full bg-[#F59E0B]"></span>
                @endif
                <span class="material-symbols-outlined text-xl shrink-0 {{ $sbIsWhatsapp ? 'text-[#F59E0B]' : 'text-emerald-400' }}">chat</span>
                <span class="sb-expanded-only flex-1 truncate">إعدادات الواتساب</span>
            </a>

            <button type="button"
                    x-show="hasNativeSmsSettings"
                    x-cloak
                    style="display: none;"
                    @click="window.TiyarApp?.openSmsSettings?.()"
                    title="إعدادات بوابة SMS"
                    class="sb-nav-link w-full text-right relative overflow-hidden flex items-center gap-3 px-3 py-2.5 rounded-xl transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#F59E0B]/80 text-slate-300 hover:bg-white/[0.06] hover:text-white font-bold border border-transparent">
                <span class="material-symbols-outlined text-xl shrink-0 text-sky-400">sms</span>
                <span class="sb-expanded-only flex-1 truncate">إعدادات بوابة SMS</span>
            </button>

            <button type="button"
                    x-show="hasNativeAppUpdater"
                    x-cloak
                    style="display: none;"
                    @click="window.TiyarApp?.checkForUpdate?.()"
                    title="تحديث التطبيق"
                    class="sb-nav-link w-full text-right relative overflow-hidden flex items-center gap-3 px-3 py-2.5 rounded-xl transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#F59E0B]/80 text-slate-300 hover:bg-white/[0.06] hover:text-white font-bold border border-transparent">
                <span class="material-symbols-outlined text-xl shrink-0 text-emerald-400">system_update</span>
                <span class="sb-expanded-only flex-1 truncate">تحديث التطبيق</span>
            </button>
        </div>
    </nav>

    {{-- 3. شريط حالة الاتصال والمزامنة واختصارات الكيبورد أسفل القائمة --}}
    <div class="sb-footer p-4 border-t border-white/10 dark:border-slate-700/60 bg-[#161D2A] space-y-2.5">
        <div class="sb-status-row flex items-center justify-between gap-2">
            <div class="flex items-center gap-2 min-w-0">
                <span class="w-2.5 h-2.5 rounded-full shrink-0"
                      :title="isOnline ? 'متصل وجاهز للمزامنة' : 'وضع أوفلاين (حفظ محلي)'"
                      :class="isOnline ? 'bg-emerald-500 animate-pulse' : 'bg-[#F59E0B]'"></span>
                <span class="sb-expanded-only text-[11px] font-extrabold truncate"
                      :class="isOnline ? 'text-emerald-400' : 'text-amber-400'"
                      x-text="isOnline ? 'متصل وجاهز للمزامنة' : 'وضع أوفلاين (حفظ محلي)'"></span>
            </div>

            <button type="button"
                    @click="(typeof syncData === 'function') ? syncData() : window.location.reload()"
                    title="مزامنة وتحديث الآن"
                    class="px-2.5 py-1 rounded-lg bg-white/10 hover:bg-white/15 text-[10px] font-extrabold text-slate-200 border border-white/10 inline-flex items-center gap-1 transition-colors shrink-0">
                <span class="material-symbols-outlined text-sm"
                      :class="typeof isSyncing !== 'undefined' && isSyncing ? 'animate-spin text-[#F59E0B]' : ''">sync</span>
                <span class="sb-expanded-only">مزامنة</span>
            </button>
        </div>

        <template x-if="typeof syncQueue !== 'undefined' && syncQueue.length > 0">
            <div class="sb-expanded-only rounded-lg bg-amber-500/15 border border-amber-500/30 px-2.5 py-1.5 text-[10px] font-bold text-amber-300 flex items-center justify-between">
                <span>عمليات بانتظار المزامنة:</span>
                <span class="font-mono font-black" x-text="syncQueue.length"></span>
            </div>
        </template>

        <div class="sb-expanded-only flex items-center justify-between text-[10px] text-slate-400 pt-1 border-t border-white/10">
            <span class="inline-flex items-center gap-1">
                <kbd class="px-1.5 py-0.5 rounded bg-[#24303F] border border-slate-700 font-mono text-[9px] text-slate-300">Alt+N</kbd>
                <span>إضافة سريعة</span>
            </span>
            <span class="inline-flex items-center gap-1">
                <kbd class="px-1.5 py-0.5 rounded bg-[#24303F] border border-slate-700 font-mono text-[9px] text-slate-300">/</kbd>
                <span>بحث فوري</span>
            </span>
        </div>
    </div>
</aside>
