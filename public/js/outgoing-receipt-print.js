/**
 * Mursal Offline 80mm Thermal Outgoing Parcel Receipt Printer
 * يبني ويطبع سند الإرسال الحراري (80mm RTL) محلياً بالكامل من بيانات IndexedDB (MursalDB)
 * بدون أي اتصال بالسيرفر — مع دعم متصفحات الكمبيوتر/الجوال (iframe.srcdoc)
 * وجسر أندرويد المدمج (#mursal-native-print-root + window.TiyarApp.printPage()).
 *
 * عقد الترقيم المزدوج:
 * - الرقم المعروض بوضوح على السند: #{parcel.receipt_number} (تسلسلي لكل مكتب: 1، 2، 3...)
 * - الرمز المشفّر في الباركود والمرجع الفريد: parcel.global_receipt_code (مثل: O5-17)
 */
(() => {
    const CODE128_PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    const DEFAULT_TERMS = [
        '1- المكتب غير مسؤول عن الرسالة ما لم يتم المراجعة خلال خمسة أيام',
        '2- المكتب غير مسؤول عن الرسائل القابلة للكسر والتلف',
        '3- المكتب غير مسؤول عن أي تأخير بسبب حجز جمركي أو نقاط أمنية',
        '4- عزيزنا العميل أجور الإرسال لا يشمل حق الأمانات',
    ];

    const esc = (val) => {
        if (val === null || val === undefined) return '';
        return String(val)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    };

    const sanitizeHex = (color, fallback) => {
        const clean = String(color || '').trim();
        return /^#[0-9A-Fa-f]{6}$/.test(clean) ? clean : fallback;
    };

    const formatMoney = (amount) => {
        const num = Number(amount || 0);
        if (!Number.isFinite(num)) return '0';
        return Math.round(num).toLocaleString('en-US');
    };

    const formatDateAndTime = (isoOrStr) => {
        const d = isoOrStr ? new Date(isoOrStr) : new Date();
        const valid = Number.isNaN(d.getTime()) ? new Date() : d;
        const yyyy = valid.getFullYear();
        const mm = String(valid.getMonth() + 1).padStart(2, '0');
        const dd = String(valid.getDate()).padStart(2, '0');
        const hh = String(valid.getHours()).padStart(2, '0');
        const min = String(valid.getMinutes()).padStart(2, '0');
        return {
            dateStr: `${yyyy}/${mm}/${dd}`,
            timeStr: `${hh}:${min}`,
        };
    };

    /**
     * مولد باركود خطي Code 128B كمتجه SVG نقي 100% أوفلاين (بدون أي مكتبات خارجية).
     */
    function renderCode128Svg(rawCode, height = 34) {
        const text = String(rawCode || '0000').trim() || '0000';
        const startB = 104;
        const stop = 106;
        let checksum = startB;
        const encoded = [CODE128_PATTERNS[startB]];

        for (let i = 0; i < text.length; i++) {
            let val = text.charCodeAt(i) - 32;
            if (val < 0 || val > 95) val = 0;
            encoded.push(CODE128_PATTERNS[val]);
            checksum += val * (i + 1);
        }

        encoded.push(CODE128_PATTERNS[checksum % 103]);
        encoded.push(CODE128_PATTERNS[stop]);

        let modules = '';
        for (let pIdx = 0; pIdx < encoded.length; pIdx++) {
            const p = encoded[pIdx];
            let isBar = true;
            for (let k = 0; k < p.length; k++) {
                const w = parseInt(p[k], 10);
                modules += (isBar ? '1' : '0').repeat(w);
                isBar = !isBar;
            }
        }

        const totalUnits = modules.length;
        const barHeight = Math.max(10, Number(height) || 34);
        let rects = '';
        for (let m = 0; m < totalUnits; m++) {
            if (modules[m] === '1') {
                rects += `<rect x="${m}" y="0" width="1" height="${barHeight}" fill="#000000" />`;
            }
        }

        return `<svg xmlns="http://www.w3.org/2000/svg" class="barcode-svg" viewBox="0 0 ${totalUnits} ${barHeight}" preserveAspectRatio="none">${rects}</svg>`;
    }

    function buildThermalCss(primaryHex, secondaryHex, options = {}) {
        const rootSelector = options.rootSelector || '';
        const includePageRule = options.includePageRule !== false;
        const scope = (sel) => {
            if (!rootSelector) return sel;
            return sel.split(',').map((part) => `${rootSelector} ${part.trim()}`).join(', ');
        };
        const boxResetSelector = rootSelector
            ? `${rootSelector}, ${rootSelector} *, ${rootSelector} *::before, ${rootSelector} *::after`
            : '*, *::before, *::after';
        const baseContainerSelector = rootSelector || 'html, body';

        return `
            ${includePageRule ? '@page { size: 80mm auto; margin: 0; }' : ''}
            ${boxResetSelector} {
                box-sizing: border-box !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
                color-adjust: exact !important;
            }
            ${baseContainerSelector} {
                width: 100% !important;
                max-width: 100% !important;
                height: auto !important;
                min-height: 0 !important;
                margin: 0 !important;
                padding: 0 !important;
                overflow-x: hidden !important;
                background: #ffffff !important;
                color: #000000 !important;
                color-scheme: light !important;
                font-family: 'Almarai', 'Segoe UI', Tahoma, Arial, sans-serif;
                direction: ltr !important;
                line-height: 1.35;
            }
            ${scope('.dir-ltr')} { direction: ltr !important; unicode-bidi: isolate; }
            ${scope('.font-mono')} { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; }
            ${scope('.receipt')} {
                direction: rtl;
                text-align: right;
                width: 72mm;
                max-width: 100%;
                margin: 0 !important;
                padding: 2.5mm;
                border: 1px solid #000000;
                background: #ffffff;
                color: #000000;
                overflow: hidden;
            }
            ${scope('.rc-center')} { text-align: center; }
            ${scope('.rc-right')} { text-align: right; }
            ${scope('.rc-left')} { text-align: left; }
            ${scope('.rc-logo')} {
                width: 40px;
                max-width: 100%;
                height: 40px;
                object-fit: contain;
                margin: 0 auto 3px auto;
                display: block;
            }
            ${scope('.rc-office-name')} {
                margin: 0;
                font-size: 15px;
                font-weight: 800;
                color: ${primaryHex};
                line-height: 1.25;
                white-space: normal;
                word-break: break-word;
                overflow-wrap: anywhere;
            }
            ${scope('.rc-tagline')} {
                margin: 1px 0 0 0;
                font-size: 9.5px;
                font-weight: 700;
                color: #334155;
                white-space: normal;
                word-break: break-word;
                overflow-wrap: anywhere;
            }
            ${scope('.rc-phones')} {
                width: 100%;
                max-width: 100%;
                min-width: 0;
                margin-top: 4px;
                padding-top: 3px;
                border-top: 1px dashed #94a3b8;
                font-size: 9px;
                font-weight: 700;
                color: #0f172a;
                display: flex;
                flex-wrap: wrap;
                justify-content: center;
                gap: 2px 6px;
                white-space: normal;
                word-break: break-word;
                overflow-wrap: anywhere;
            }
            ${scope('.rc-phones > span')} {
                min-width: 0;
                max-width: 100%;
                white-space: normal;
                word-break: break-word;
                overflow-wrap: anywhere;
            }
            ${scope('.rc-address')} {
                width: 100%;
                max-width: 100%;
                margin: 2px 0 0 0;
                font-size: 9.5px;
                font-weight: 700;
                color: #1e293b;
                white-space: normal;
                word-break: break-word;
                overflow-wrap: anywhere;
            }
            ${scope('.rc-title-box')} {
                max-width: 100%;
                margin: 5px auto 4px auto;
                border: 1.6px solid ${primaryHex};
                border-radius: 5px;
                padding: 3px 10px;
                display: inline-block;
                background: #ffffff;
            }
            ${scope('.rc-title')} {
                font-size: 12.5px;
                font-weight: 800;
                color: ${primaryHex};
                line-height: 1.2;
            }
            ${scope('.rc-copy')} {
                font-size: 9px;
                font-weight: 700;
                color: #475569;
                margin-top: 1px;
            }
            ${scope('.rc-seq-row')} {
                width: 100%;
                max-width: 100%;
                min-width: 0;
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 4px;
                flex-wrap: wrap;
                padding: 4px 6px;
                margin: 4px 0 3px 0;
                border-radius: 4px;
                border: 1.5px solid #000000;
                background: #f8fafc;
            }
            ${scope('.rc-seq-label')} {
                min-width: 0;
                font-size: 10px;
                font-weight: 700;
                color: #334155;
            }
            ${scope('.rc-seq-badge')} {
                min-width: 0;
                flex-shrink: 0;
                font-size: 16px;
                font-weight: 900;
                color: #000000;
                line-height: 1.1;
                white-space: nowrap;
            }
            ${scope('.rc-meta-row')} {
                width: 100%;
                max-width: 100%;
                min-width: 0;
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 4px;
                flex-wrap: wrap;
                font-size: 9.5px;
                font-weight: 700;
                color: #1e293b;
                padding-bottom: 4px;
                border-bottom: 1.5px solid #000000;
            }
            ${scope('.rc-barcode-wrap')} {
                width: 100%;
                max-width: 100%;
                overflow: hidden;
                text-align: center;
                padding: 5px 0 4px 0;
                border-bottom: 1px dashed #64748b;
            }
            ${scope('.rc-barcode-wrap svg.barcode-svg')} {
                width: 100%;
                max-width: 64mm;
                height: 34px;
                display: block;
                margin: 0 auto;
            }
            ${scope('.rc-barcode-code')} {
                font-size: 9px;
                font-weight: 700;
                color: #334155;
                margin-top: 2px;
                letter-spacing: 0.4px;
                word-break: break-all;
            }
            ${scope('table.rc-table')} {
                width: 100%;
                max-width: 100%;
                table-layout: fixed;
                border-collapse: collapse;
                margin-top: 3px;
                font-size: 11px;
            }
            ${scope('table.rc-table tr')} {
                border-bottom: 1px dashed #cbd5e1;
            }
            ${scope('table.rc-table tr:last-child')} {
                border-bottom: none;
            }
            ${scope('table.rc-table td')} {
                width: 100%;
                padding: 4px 0;
                vertical-align: top;
                white-space: normal;
                word-break: break-word;
                overflow-wrap: anywhere;
            }
            ${scope('.rc-lbl')} {
                font-size: 9px;
                font-weight: 700;
                color: #475569;
                display: block;
            }
            ${scope('.rc-val')} {
                font-size: 11px;
                font-weight: 800;
                color: #000000;
                white-space: normal;
                word-break: break-word;
                overflow-wrap: anywhere;
            }
            ${scope('.rc-amount-box')} {
                width: 100%;
                max-width: 100%;
                min-width: 0;
                margin: 3px 0;
                padding: 4px 6px;
                border: 1.4px solid ${primaryHex};
                border-radius: 4px;
                background: #f8fafc;
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 4px;
                flex-wrap: wrap;
                font-size: 10.5px;
                font-weight: 800;
            }
            ${scope('.rc-amount-box > span')} {
                min-width: 0;
                white-space: normal;
                word-break: break-word;
                overflow-wrap: anywhere;
            }
            ${scope('.rc-phone-pill')} {
                display: inline-block;
                max-width: 100%;
                margin-top: 2px;
                padding: 1px 6px;
                border: 1px solid #334155;
                border-radius: 4px;
                font-size: 10px;
                font-weight: 800;
                color: #000000;
                background: #f8fafc;
                direction: ltr;
                unicode-bidi: isolate;
                word-break: break-all;
            }
            ${scope('.rc-delivery-box')} {
                width: 100%;
                max-width: 100%;
                margin-top: 4px;
                padding: 4px 6px;
                border: 1px solid #94a3b8;
                border-radius: 4px;
                background: #f8fafc;
                font-size: 10px;
                white-space: normal;
                word-break: break-word;
                overflow-wrap: anywhere;
            }
            ${scope('.rc-offline-note')} {
                width: 100%;
                max-width: 100%;
                margin-top: 4px;
                padding: 3px 5px;
                border: 1px dashed ${secondaryHex};
                border-radius: 4px;
                font-size: 9px;
                font-weight: 700;
                color: #0f172a;
                text-align: center;
                white-space: normal;
                word-break: break-word;
                overflow-wrap: anywhere;
            }
            ${scope('.rc-terms')} {
                width: 100%;
                max-width: 100%;
                min-width: 0;
                margin: 5px 0 0 0;
                padding: 4px 0 0 0;
                border-top: 1.5px solid ${primaryHex};
                list-style: none;
                font-size: 8.5px;
                font-weight: 700;
                color: #334155;
                line-height: 1.4;
                white-space: normal;
                word-break: break-word;
                overflow-wrap: anywhere;
            }
            ${scope('.rc-terms li')} {
                width: 100%;
                max-width: 100%;
                margin-bottom: 1.5px;
                white-space: normal;
                word-break: break-word;
                overflow-wrap: anywhere;
            }
            ${scope('.rc-footer')} {
                width: 100%;
                max-width: 100%;
                margin-top: 5px;
                padding-top: 4px;
                border-top: 1px dashed #94a3b8;
                font-size: 9px;
                font-weight: 700;
                color: #1e293b;
                text-align: center;
                white-space: normal;
                word-break: break-word;
                overflow-wrap: anywhere;
            }
            ${scope('.rc-footer-ref')} {
                margin-top: 2px;
                font-size: 8.5px;
                color: #64748b;
                word-break: break-all;
            }
            ${scope('.rc-slogan')} {
                font-size: 9.5px;
                font-weight: 800;
                color: ${primaryHex};
                margin: 2px 0;
                white-space: normal;
                word-break: break-word;
                overflow-wrap: anywhere;
            }
        `;
    }

    function buildReceiptSectionHtml(parcel, officeInfo = {}, options = {}) {
        const officeName = String(officeInfo?.name || 'مكتب مُرسَل').trim();
        const branchName = String(officeInfo?.branch_name || '').trim();
        const tagline1 = String(officeInfo?.tagline_primary || 'لإرسال واستقبال الطرود والرسائل').trim();
        const tagline2 = String(officeInfo?.tagline_secondary || 'من وإلى مختلف المحافظات').trim();
        const managerPhone = String(officeInfo?.complaints_phone || '').trim();
        const dispatchPhone1 = String(officeInfo?.dispatch_phone_1 || officeInfo?.phone || '').trim();
        const dispatchPhone2 = String(officeInfo?.dispatch_phone_2 || '').trim();
        const officeAddress = String(officeInfo?.address || officeInfo?.branch_address || (branchName ? `${officeName} - ${branchName}` : officeName)).trim();
        const receiptTitle = String(officeInfo?.receipt_title || 'سند إرسال').trim();
        const copyLabel = String(options?.copyLabel || 'خاص بالمكتب').trim();
        const slogan = String(officeInfo?.slogan || 'رسالتك في أيدٍ أمينة').trim();
        const footerText = String(officeInfo?.footer_text || 'نظام مُرسَل للطرود').trim();
        const terms = Array.isArray(officeInfo?.receipt_terms) && officeInfo.receipt_terms.length > 0
            ? officeInfo.receipt_terms
            : DEFAULT_TERMS;

        const logoUrl = officeInfo?.logo_url || officeInfo?.icon_url || null;
        const primaryHex = sanitizeHex(officeInfo?.primary_color, '#041627');
        const secondaryHex = sanitizeHex(officeInfo?.secondary_color, '#fe9d20');

        const officeId = Number(parcel?.office_id || officeInfo?.id || 0);
        const receiptNumber = String(parcel?.receipt_number || '—').trim();
        const globalReceiptCode = String(
            parcel?.global_receipt_code ||
            (officeId > 0 && receiptNumber !== '—' ? `O${officeId}-${receiptNumber}` : receiptNumber)
        ).trim();
        const offlinePrintedNumber = parcel?.offline_printed_number ? Number(parcel.offline_printed_number) : null;

        const { dateStr, timeStr } = formatDateAndTime(parcel?.created_at);

        const destination = String(
            parcel?.destination_label ||
            parcel?.destination ||
            parcel?.external_office_name ||
            '—'
        ).trim();
        const deliveryLoc = String(parcel?.delivery_location || destination || '—').trim();
        const deliveryPhone = String(parcel?.delivery_phone || '').trim();

        const isDeferred = String(parcel?.payment_type || '') === 'deferred';
        const rawCodAmount = Number(parcel?.cod_amount || 0);
        const formattedCod = formatMoney(rawCodAmount);
        const amountDisplay = isDeferred
            ? (rawCodAmount > 0 ? `آجل (${formattedCod} ر.ي)` : 'آجل')
            : (rawCodAmount > 0 ? `محاسب (${formattedCod} ر.ي)` : 'محاسب نقداً');

        const senderName = String(parcel?.sender_name || '—').trim();
        const senderPhone = String(parcel?.sender_phone || '').trim();
        const recipientName = String(parcel?.recipient_name || '').trim() || 'بدون اسم';
        const recipientPhone = String(parcel?.recipient_phone || '').trim();
        const packageType = String(parcel?.package_type || 'طرد').trim() || 'طرد';
        const parcelNotes = String(parcel?.notes || '').trim();

        const barcodeSvg = renderCode128Svg(globalReceiptCode, 34);

        const phonesHtml = [];
        if (managerPhone) {
            phonesHtml.push(`<span>الإدارة: <span class="font-mono dir-ltr">${esc(managerPhone)}</span></span>`);
        }
        if (dispatchPhone1) {
            phonesHtml.push(`<span>الإرسال: <span class="font-mono dir-ltr">${esc(dispatchPhone1)}</span></span>`);
        }
        if (dispatchPhone2) {
            phonesHtml.push(`<span class="font-mono dir-ltr">${esc(dispatchPhone2)}</span>`);
        }

        const logoHtml = logoUrl
            ? `<img src="${esc(logoUrl)}" alt="${esc(officeName)}" class="rc-logo">`
            : '';

        const collisionNoteHtml = (offlinePrintedNumber && String(offlinePrintedNumber) !== receiptNumber)
            ? `<div class="rc-offline-note">رقم الورقة الأولية: #${esc(offlinePrintedNumber)} — الرقم المعتمد: #${esc(receiptNumber)}</div>`
            : '';

        const termsHtml = terms.map((t) => `<li>${esc(t)}</li>`).join('');

        return {
            primaryHex,
            secondaryHex,
            receiptNumber,
            globalReceiptCode,
            officeName,
            sectionHtml: `<section class="receipt" dir="rtl">
                <div class="rc-center">
                    ${logoHtml}
                    <h1 class="rc-office-name">${esc(officeName)}</h1>
                    ${tagline1 ? `<p class="rc-tagline">${esc(tagline1)}</p>` : ''}
                    ${tagline2 ? `<p class="rc-tagline">${esc(tagline2)}</p>` : ''}
                    ${phonesHtml.length > 0 ? `<div class="rc-phones">${phonesHtml.join('')}</div>` : ''}
                    ${officeAddress ? `<p class="rc-address">${esc(officeAddress)}</p>` : ''}
                    <div class="rc-title-box">
                        <div class="rc-title">${esc(receiptTitle)}</div>
                        <div class="rc-copy">${esc(copyLabel)}</div>
                    </div>
                </div>

                <div class="rc-seq-row">
                    <span class="rc-seq-label">رقم السند</span>
                    <span class="rc-seq-badge font-mono dir-ltr">#${esc(receiptNumber)}</span>
                </div>

                <div class="rc-meta-row font-mono">
                    <span class="dir-ltr">${esc(dateStr)}</span>
                    <span class="dir-ltr">${esc(timeStr)}</span>
                </div>

                <div class="rc-barcode-wrap" title="الرمز العالمي للسند">
                    ${barcodeSvg}
                    <div class="rc-barcode-code font-mono dir-ltr">${esc(globalReceiptCode)}</div>
                </div>

                <table class="rc-table">
                    <tbody>
                        <tr>
                            <td class="rc-right">
                                <span class="rc-lbl">المحافظة / الوجهة:</span>
                                <span class="rc-val">${esc(destination)}</span>
                            </td>
                        </tr>
                        <tr>
                            <td>
                                <div class="rc-amount-box">
                                    <span>المبلغ / الدفع:</span>
                                    <span>${esc(amountDisplay)}</span>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <td class="rc-right">
                                <span class="rc-lbl">اسم المرسل:</span>
                                <span class="rc-val">${esc(senderName)}</span>
                                ${senderPhone ? `<div><span class="rc-phone-pill font-mono">${esc(senderPhone)}</span></div>` : ''}
                            </td>
                        </tr>
                        <tr>
                            <td class="rc-right">
                                <span class="rc-lbl">اسم المستلم:</span>
                                <span class="rc-val">${esc(recipientName)}</span>
                                ${recipientPhone ? `<div><span class="rc-phone-pill font-mono">${esc(recipientPhone)}</span></div>` : ''}
                            </td>
                        </tr>
                        <tr>
                            <td class="rc-right">
                                <span class="rc-lbl">نوع الرسالة:</span>
                                <span class="rc-val">${esc(packageType)}</span>
                                ${parcelNotes ? `<div style="margin-top:2px;font-size:10px;font-weight:700;color:#334155;">ملاحظة: ${esc(parcelNotes)}</div>` : ''}
                            </td>
                        </tr>
                    </tbody>
                </table>

                <div class="rc-delivery-box">
                    <span class="rc-lbl">موقع التسليم:</span>
                    <strong style="font-size:10.5px;color:#000000;">${esc(deliveryLoc)}</strong>
                    ${deliveryPhone ? `<div style="margin-top:2px;"><span class="rc-phone-pill font-mono">${esc(deliveryPhone)}</span></div>` : ''}
                </div>

                ${collisionNoteHtml}

                <ul class="rc-terms">
                    ${termsHtml}
                </ul>

                <div class="rc-footer">
                    <div>الموظف: <strong>${esc(officeName)}</strong></div>
                    ${slogan ? `<div class="rc-slogan">"${esc(slogan)}"</div>` : ''}
                    <div>${esc(footerText)}</div>
                    <div class="rc-footer-ref font-mono dir-ltr">المرجع: ${esc(globalReceiptCode)}</div>
                </div>
            </section>`,
        };
    }

    function buildHtml(parcel, officeInfo = {}, options = {}) {
        const built = buildReceiptSectionHtml(parcel, officeInfo, options);
        const css = buildThermalCss(built.primaryHex, built.secondaryHex, {
            includePageRule: true,
        });

        return `<!DOCTYPE html>
<html lang="ar" dir="ltr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>سند إرسال #${esc(built.receiptNumber)} - ${esc(built.officeName)}</title>
    <style>${css}</style>
</head>
<body>
    ${built.sectionHtml}
</body>
</html>`;
    }

    function printViaNativeWebView(built) {
        const prevRoot = document.getElementById('mursal-native-print-root');
        if (prevRoot) prevRoot.remove();
        const prevStyle = document.getElementById('mursal-native-print-style');
        if (prevStyle) prevStyle.remove();

        const scopedCss = buildThermalCss(built.primaryHex, built.secondaryHex, {
            rootSelector: '#mursal-native-print-root',
            includePageRule: false,
        });

        const styleEl = document.createElement('style');
        styleEl.id = 'mursal-native-print-style';
        styleEl.textContent = `
            @page { size: 80mm auto; margin: 0; }
            #mursal-native-print-root { display: none; }
            @media print {
                html, body {
                    width: 100% !important;
                    max-width: 100% !important;
                    height: auto !important;
                    min-height: 0 !important;
                    margin: 0 !important;
                    padding: 0 !important;
                    direction: ltr !important;
                    overflow-x: hidden !important;
                    background: #ffffff !important;
                    color: #000000 !important;
                    color-scheme: light !important;
                    -webkit-print-color-adjust: exact !important;
                    print-color-adjust: exact !important;
                }
                body > *:not(#mursal-native-print-root) { display: none !important; }
                #mursal-native-print-root {
                    display: block !important;
                }
                ${scopedCss}
            }
        `;

        const rootEl = document.createElement('div');
        rootEl.id = 'mursal-native-print-root';
        rootEl.innerHTML = built.sectionHtml;

        document.head.appendChild(styleEl);
        document.body.appendChild(rootEl);

        const cleanup = () => {
            rootEl.remove();
            styleEl.remove();
        };
        window.addEventListener('afterprint', cleanup, { once: true });

        setTimeout(() => {
            try {
                window.TiyarApp.printPage();
            } catch (err) {
                cleanup();
                console.warn('Native WebView receipt print error:', err);
            }
        }, 80);
    }

    function print(parcel, officeInfo = {}, options = {}) {
        if (!parcel) return false;
        const built = buildReceiptSectionHtml(parcel, officeInfo, options);

        // داخل تطبيق أندرويد المدمج (window.TiyarApp): الطباعة عبر WebView الرئيسي أونلاين وأوفلاين
        if (window.TiyarApp && typeof window.TiyarApp.printPage === 'function') {
            printViaNativeWebView(built);
            return true;
        }

        const html = buildHtml(parcel, officeInfo, options);

        let iframe = document.getElementById('outgoing-receipt-offline-print-iframe');
        if (iframe) {
            iframe.remove();
        }

        iframe = document.createElement('iframe');
        iframe.id = 'outgoing-receipt-offline-print-iframe';
        iframe.setAttribute('aria-hidden', 'true');
        iframe.style.cssText = 'position:fixed; top:0; left:0; width:800px; height:1000px; border:0; opacity:0; pointer-events:none; z-index:-1;';

        let printed = false;
        iframe.onload = () => {
            if (printed) return;
            printed = true;
            iframe.onload = null;
            setTimeout(() => {
                try {
                    if (iframe.contentWindow) {
                        iframe.contentWindow.focus();
                        iframe.contentWindow.print();
                    }
                } catch (err) {
                    console.warn('Offline outgoing receipt print error:', err);
                }
            }, 80);
        };

        // تعيين srcdoc قبل appendChild لمنع إطلاق onload مرتين في Chrome/Edge
        iframe.srcdoc = html;
        document.body.appendChild(iframe);
        return true;
    }

    window.MursalOutgoingReceiptPrint = {
        buildHtml,
        print,
        renderCode128Svg,
    };
    window.printOutgoingReceiptOffline = print;
})();
