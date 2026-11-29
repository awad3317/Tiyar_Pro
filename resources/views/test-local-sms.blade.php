<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>اختبار الاتصال المحلي - SMSGate</title>
    <link href="https://fonts.googleapis.com/css2?family=Almarai:wght@400;700;800&display=swap" rel="stylesheet">
    <script src="{{ asset('js/tailwind.js') }}"></script>
    <style>
        body {
            font-family: 'Almarai', system-ui, -apple-system, sans-serif;
        }
        .dir-ltr {
            direction: ltr;
        }
    </style>
</head>
<body class="bg-slate-100 text-slate-900 min-h-screen py-4 px-3 sm:py-8">

    <main class="max-w-md mx-auto bg-white rounded-2xl shadow-md border border-slate-200 overflow-hidden">
        <!-- ترويسة الصفحة -->
        <header class="bg-slate-900 text-white px-4 py-4">
            <div class="flex items-center justify-between gap-2">
                <div>
                    <h1 class="text-base font-extrabold">اختبار الاتصال المحلي بـ SMSGate</h1>
                    <p class="text-[11px] text-slate-300 mt-0.5">اتصال مباشر من المتصفح (PWA) إلى نفس الجوال بدون السيرفر</p>
                </div>
                <span class="px-2 py-1 rounded-lg bg-amber-500/20 border border-amber-400/30 text-amber-300 text-[10px] font-bold shrink-0">
                    صفحة مؤقتة
                </span>
            </div>
        </header>

        <!-- حقول الإعدادات والرسالة -->
        <div class="p-4 space-y-3.5 text-xs">
            <div>
                <label for="serverUrl" class="block font-bold text-slate-700 mb-1">رابط السيرفر المحلي</label>
                <input id="serverUrl"
                       type="url"
                       value="http://127.0.0.1:8080"
                       autocomplete="off"
                       class="w-full rounded-xl border border-slate-300 bg-slate-50 focus:bg-white focus:border-amber-500 px-3 py-2.5 font-mono text-xs dir-ltr text-left outline-none transition">
            </div>

            <div class="grid grid-cols-2 gap-2.5">
                <div>
                    <label for="username" class="block font-bold text-slate-700 mb-1">اسم المستخدم</label>
                    <input id="username"
                           type="text"
                           value="sms"
                           autocomplete="off"
                           class="w-full rounded-xl border border-slate-300 bg-slate-50 focus:bg-white focus:border-amber-500 px-3 py-2.5 font-mono text-xs dir-ltr text-left outline-none transition">
                </div>

                <div>
                    <label for="password" class="block font-bold text-slate-700 mb-1">كلمة المرور</label>
                    <input id="password"
                           type="text"
                           value=""
                           placeholder="كلمة مرور SMSGate"
                           autocomplete="off"
                           class="w-full rounded-xl border border-slate-300 bg-slate-50 focus:bg-white focus:border-amber-500 px-3 py-2.5 font-mono text-xs dir-ltr text-left outline-none transition">
                </div>
            </div>

            <div class="grid grid-cols-3 gap-2.5">
                <div class="col-span-2">
                    <label for="phone" class="block font-bold text-slate-700 mb-1">رقم الجوال</label>
                    <input id="phone"
                           type="tel"
                           value="+967781152674"
                           autocomplete="off"
                           class="w-full rounded-xl border border-slate-300 bg-slate-50 focus:bg-white focus:border-amber-500 px-3 py-2.5 font-mono text-xs dir-ltr text-left outline-none transition">
                </div>

                <div>
                    <label for="simNumber" class="block font-bold text-slate-700 mb-1">رقم الشريحة (SIM)</label>
                    <select id="simNumber"
                            class="w-full rounded-xl border border-slate-300 bg-slate-50 focus:bg-white focus:border-amber-500 px-2.5 py-2.5 font-bold text-xs outline-none transition">
                        <option value="1" selected>شريحة 1</option>
                        <option value="2">شريحة 2</option>
                    </select>
                </div>
            </div>

            <div>
                <label for="message" class="block font-bold text-slate-700 mb-1">نص الرسالة</label>
                <textarea id="message"
                          rows="2"
                          class="w-full rounded-xl border border-slate-300 bg-slate-50 focus:bg-white focus:border-amber-500 px-3 py-2 font-bold text-xs outline-none transition">تجربة ارسال مباشر من PWA</textarea>
            </div>

            <!-- أزرار الاختبار المباشر من المتصفح -->
            <div class="space-y-2 pt-1">
                <button id="btnHealth"
                        type="button"
                        onclick="checkHealth()"
                        class="w-full py-3 px-4 rounded-xl bg-sky-600 hover:bg-sky-700 active:scale-[0.99] text-white font-extrabold text-xs shadow-sm transition disabled:opacity-60">
                    1. فحص الاتصال (Health)
                </button>

                <button id="btnSend"
                        type="button"
                        onclick="sendLocalSms()"
                        class="w-full py-3 px-4 rounded-xl bg-emerald-600 hover:bg-emerald-700 active:scale-[0.99] text-white font-extrabold text-xs shadow-sm transition disabled:opacity-60">
                    2. تجربة إرسال رسالة محلية (POST)
                </button>
            </div>

            <!-- مربع النتائج (Log Box) -->
            <div class="pt-2">
                <div class="flex items-center justify-between mb-1.5">
                    <span class="font-extrabold text-slate-700">سجل النتائج (Log Box)</span>
                    <div class="flex items-center gap-1.5">
                        <button type="button"
                                onclick="copyLog()"
                                class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-[11px] transition">
                            نسخ
                        </button>
                        <button type="button"
                                onclick="clearLog()"
                                class="px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 font-bold text-[11px] transition">
                            مسح
                        </button>
                    </div>
                </div>

                <pre id="logBox"
                     class="w-full min-h-[190px] max-h-[360px] overflow-auto rounded-xl bg-slate-950 text-emerald-300 border border-slate-800 p-3 font-mono text-[11px] leading-relaxed dir-ltr text-left whitespace-pre-wrap break-words">Ready. اضغط أحد الزرين لبدء الفحص المباشر...</pre>
            </div>
        </div>
    </main>

    <script>
        const logBox = document.getElementById('logBox');
        const btnHealth = document.getElementById('btnHealth');
        const btnSend = document.getElementById('btnSend');

        function getBaseUrl() {
            const raw = (document.getElementById('serverUrl').value || '').trim();
            return raw.replace(/\/+$/, '');
        }

        function encodeBasicAuth(username, password) {
            const pair = username + ':' + password;
            try {
                return btoa(pair);
            } catch (_) {
                return btoa(unescape(encodeURIComponent(pair)));
            }
        }

        function writeLog(title, detailsObj, isError = false) {
            const now = new Date().toLocaleTimeString('en-GB', { hour12: false });
            logBox.className = 'w-full min-h-[190px] max-h-[360px] overflow-auto rounded-xl bg-slate-950 border p-3 font-mono text-[11px] leading-relaxed dir-ltr text-left whitespace-pre-wrap break-words ' +
                (isError ? 'text-rose-300 border-rose-800/70' : 'text-emerald-300 border-slate-800');

            const lines = [`[${now}] ${title}`, '----------------------------------------'];
            for (const [key, val] of Object.entries(detailsObj)) {
                if (typeof val === 'object' && val !== null) {
                    lines.push(`${key}:\n${JSON.stringify(val, null, 2)}`);
                } else {
                    lines.push(`${key}: ${val}`);
                }
            }
            logBox.textContent = lines.join('\n');
        }

        function clearLog() {
            logBox.className = 'w-full min-h-[190px] max-h-[360px] overflow-auto rounded-xl bg-slate-950 text-slate-300 border border-slate-800 p-3 font-mono text-[11px] leading-relaxed dir-ltr text-left whitespace-pre-wrap break-words';
            logBox.textContent = 'تم مسح السجل.';
        }

        async function copyLog() {
            try {
                await navigator.clipboard.writeText(logBox.textContent || '');
            } catch (_) {}
        }

        function setBusy(busy) {
            btnHealth.disabled = busy;
            btnSend.disabled = busy;
        }

        async function formatBodyText(rawText) {
            if (!rawText) return '(empty body)';
            try {
                return JSON.stringify(JSON.parse(rawText), null, 2);
            } catch (_) {
                return rawText;
            }
        }

        async function checkHealth() {
            const url = getBaseUrl() + '/health';
            const startedAt = performance.now();
            setBusy(true);
            writeLog('جاري إرسال طلب GET /health ...', { URL: url, Origin: window.location.origin });

            try {
                const res = await fetch(url, {
                    method: 'GET',
                });
                const durationMs = Math.round(performance.now() - startedAt);
                const rawBody = await res.text();
                const formattedBody = await formatBodyText(rawBody);

                writeLog(
                    res.ok ? 'SUCCESS - فحص الاتصال نجح' : 'HTTP ERROR - استجاب السيرفر بحالة غير ناجحة',
                    {
                        Method: 'GET',
                        URL: url,
                        'HTTP Status': `${res.status} ${res.statusText || ''}`.trim(),
                        'Duration (ms)': durationMs,
                        'Response Body': formattedBody,
                    },
                    !res.ok
                );
            } catch (err) {
                const durationMs = Math.round(performance.now() - startedAt);
                writeLog(
                    'FETCH FAILED - تعذر الوصول أو تم الحظر (CORS / Mixed Content / Offline)',
                    {
                        Method: 'GET',
                        URL: url,
                        'Page Protocol': window.location.protocol,
                        'Duration (ms)': durationMs,
                        'err.name': err?.name || 'UnknownError',
                        'err.message': err?.message || String(err),
                    },
                    true
                );
            } finally {
                setBusy(false);
            }
        }

        async function sendLocalSms() {
            const url = getBaseUrl() + '/messages';
            const username = document.getElementById('username').value || '';
            const password = document.getElementById('password').value || '';
            const phone = (document.getElementById('phone').value || '').trim();
            const simNumber = Number(document.getElementById('simNumber').value || 1);
            const message = document.getElementById('message').value || '';

            const payload = {
                phoneNumbers: [phone],
                textMessage: { text: message },
                simNumber: Number(simNumber),
                withDeliveryReport: true,
            };

            const startedAt = performance.now();
            setBusy(true);
            writeLog('جاري إرسال طلب POST /messages ...', {
                URL: url,
                Payload: payload,
            });

            try {
                const res = await fetch(url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Authorization': 'Basic ' + encodeBasicAuth(username, password),
                    },
                    body: JSON.stringify(payload),
                });

                const durationMs = Math.round(performance.now() - startedAt);
                const rawBody = await res.text();
                const formattedBody = await formatBodyText(rawBody);

                writeLog(
                    res.ok ? 'SUCCESS - تم قبول طلب الإرسال من SMSGate' : 'HTTP ERROR - رفض السيرفر المحلي الطلب',
                    {
                        Method: 'POST',
                        URL: url,
                        'HTTP Status': `${res.status} ${res.statusText || ''}`.trim(),
                        'Duration (ms)': durationMs,
                        'Response Body': formattedBody,
                    },
                    !res.ok
                );
            } catch (err) {
                const durationMs = Math.round(performance.now() - startedAt);
                writeLog(
                    'FETCH FAILED - فشل الإرسال المباشر (CORS / Mixed Content / Network)',
                    {
                        Method: 'POST',
                        URL: url,
                        'Page Protocol': window.location.protocol,
                        'Duration (ms)': durationMs,
                        'err.name': err?.name || 'UnknownError',
                        'err.message': err?.message || String(err),
                    },
                    true
                );
            } finally {
                setBusy(false);
            }
        }
    </script>
</body>
</html>
