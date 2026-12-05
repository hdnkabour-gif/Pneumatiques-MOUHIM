# PNEU — commercial acceptance decision, 2026-12-05

Decision: **NO-GO for final commercial handover**. This is an evidence gate, not a claim that every partial item is defective.

Application base: 641dcf177b558b6af6417469a992cbb9daa64323. Only synthetic UAT harness/evidence changed. Existing successful checks were not rerun. JSONL PASS counts are subchecks, not completed UAT scenarios. Historical fixture/environment failures are retained and explained.

| ID | السيناريو | المتطلبات | الخطوات | المتوقع | الخطورة | الحالة | الدليل |
|---|---|---|---|---|---|---|---|
| PM-UAT-01 | الدخول والأدوار | حسابات TEST manager/vendeur/atelier | ادخل بكل دور؛ حاول رابط الإدارة مباشرة | الوظائف المصرح بها فقط؛ API ترفض غير المصرح | P0 | PASS | PN01 Actions and seller browser 403; exact-base CI all five roles login, direct management restrictions and role permissions; run 46764186046 |
| PM-UAT-02 | مخزون البداية | منتج جديد 10 وحدات | سجل رصيداً ابتدائياً وتحقق من الفرع والكمية | 10 وحدات، أثر تدقيق، دون حركة بيع | P1 | PARTIAL | PN02 كمية10 مثبتة لكن fixture PurchaseReceipt لا OpeningStock؛ يلزم اختبار الرصيد الافتتاحي الصحيح |
| PM-UAT-03 | بيع نقدي | 10 وحدات بسعر 500، صندوق مفتوح | بع وحدتين، اقبض 1000، راجع الفاتورة | رصيد 8؛ قبض 1000 مرة واحدة؛ الفاتورة متسقة | P0 | PASS | PN03 بيع 2×500، قبض1000، مخزون8 |
| PM-UAT-04 | بيع آجل | عميل وهمي بسقف ائتمان معتمد | بع 1000 دون قبض | دين 1000؛ لا زيادة نقدية؛ مخزون ينقص | P0 | PASS | PN04 دين1000 دون قبض |
| PM-UAT-05 | قبض جزئي | دين 1000 من PM04 | اقبض 300 ثم 700؛ افحص كشف الحساب | دين 700 ثم صفر، قبض 1000 إجمالاً | P0 | PASS | PN05 قبض300 ثم700، الدين700 ثم0 |
| PM-UAT-06 | سقف الائتمان | حد 1000؛ دين 900 | حاول بيع آجل 200 من جلستين | رفض تجاوز السقف أو مسار موافقة مصرح فقط؛ لا أثر جزئي | P0 | PASS | PN06 exact-900-plus-200 عمليتان متزامنتان تتطلبان موافقة؛ لا أثر جزئي |
| PM-UAT-07 | تكرار القبض | دين قائم 500 | أعد إرسال قبض 200 بعد انقطاع/نقر مزدوج | عملية واحدة، دين 300 لا 100 | P0 | PASS | PN07 concurrent-receipt-replay طلبان، وصل واحد، دين300 |
| PM-UAT-08 | بيع متزامن | آخر وحدة واحدة | حاول بيعها في جلستين | بيع واحد فقط؛ لا مخزون سالب | P0 | PASS | PN08 آخر وحدة: نجاح واحد ورفض الآخر؛ مخزون0 |
| PM-UAT-09 | إرجاع نقدي | بيع نقدي موثق 1000 | أرجع وحدة 500 عبر الدور المصرح | رد 500، تعديل مخزون وفق حالة السلعة، مرجع وأثر تدقيق | P0 | PARTIAL | PN09 رد500 ومخزون9؛ مراجعة التدقيق التفصيلية باقية |
| PM-UAT-10 | إرجاع بيع آجل/جزئي | فاتورة 1000، قبض 300 | أرجع 500 ثم افحص الدين والنقد | الدين 200 إذا خُصم الرد من الدين وفق السياسة؛ لا رد نقدي غير مستحق؛ تحقق من السياسة | P0 | PARTIAL | PN10 الدين200 ولا قبض جديد؛ اعتماد السياسة باقٍ |
| PM-UAT-11 | إرجاع مكرر/زائد | إرجاع سابق | كرر العملية أو تجاوز الكمية الأصلية | منع التكرار/الكمية الزائدة دون تغيير مالي | P0 | PASS | PN11 overreturn وduplicate-full-return مرفوضان دون أثر |
| PM-UAT-12 | انتقال مخزون | فرع A=10، B=0 | انقل 3 واتبع الاستلام وفق سير العمل | A=7، B=3 بعد الاستلام؛ إجمالي 10؛ لا تكرار | P0 | PASS | PN12 7/3, conserved 10; exact-base CI duplicate reception refused; locked status check before stock mutation in ReceiveTransferAction; run 46764186046 |
| PM-UAT-13 | pneu occasion / DOT | قطعة مستعملة ودفعة جديدة | بع قطعة محددة وراجع البيانات | هوية القطعة/الدفعة محفوظة؛ لا بيع مزدوج | P1 | PASS | PN13 DOT12/2025 وهوية القطعة محفوظة ومنع إعادة البيع |
| PM-UAT-14 | زيت باللتر/خدمة | برميل 20L؛ خدمة تركيب | استهلك 4L و/أو خدمة من السلة | 16L؛ احتساب التكلفة والحركات وفق الإعداد؛ VERIFY واجهة | P1 | PARTIAL | PN14 زيت20→16L؛ واجهة الخدمة والتكلفة باقية |
| PM-UAT-15 | إغلاق الصندوق | افتتاح 200، قبض 1000، رد 500 | أغلق مع عد نقدي 700 في سيناريو مستقل | متوقع 700؛ فرق موثق عند عدم التطابق؛ لا تعديل خفي | P0 | PASS | PN15 200+1000−500=700; exact-base CI count490 vs expected500 difference−10, reason required and owner-only reopen; run 46764186046 |
| PM-UAT-16 | صندوق مغلق | صندوق مغلق | حاول قبضاً أو تعديلاً من vendeur | منع أو فتح مصرح حسب السياسة؛ أثر تدقيق | P0 | PARTIAL | PN16 قبض البائع مرفوض في يوم مغلق؛ تدقيق الرفض باقٍ |
| PM-UAT-17 | أول ترقيم فاتورة | شركة TEST جديدة، رقم متفق عليه | حاول إصدار قبل الموافقة ثم بعد موافقة تجريبية؛ جلستان | منع قبل الاعتماد؛ أرقام فريدة دون تصادم؛ لا ترقيم CLIENT | P0 | PASS | PN17 منع قبل الموافقة، إصدار بعدها، رقمان متزامنان فريدان |
| PM-UAT-18 | الفاتورة والطباعة | فاتورة وهمية مختلطة سلع/خدمة | راجع الاسم، الكمية، HT/TVA/TTC، PDF/طباعة | مطابقة الحسابات والتقريب والترقيم؛ متطلبات محاسب معلقة | P1 | PARTIAL | PN18 PDF صالح؛ مراجعة الطباعة والضرائب والتقريب باقية |
| PM-UAT-19 | وثائق خاصة | وصل/ملف اصطناعي | افتح بالدور المصرح ثم دون جلسة وبدور آخر | وصول مصرح فقط؛ لا رابط عام؛ دليل منقح | P0 | PASS | PN19 guest302/storekeeper403/seller200؛ no-store وغير عام |
| PM-UAT-20 | تصدير ومطابقة | بيع/قبض/إرجاع ومخزون TEST | صدّر إن وجدت الوظيفة وقارن التقارير بالسجل | الأرقام تتطابق؛ الصلاحية محترمة؛ VERIFY صيغة التصدير | P1 | PASS | PN20 XLSX matched sales 4540/receipts 3740 MAD; exact-base AccountingExportTest validates VAT, worksheet totals and manager HTTP403 (owner only), CI 46764186046 |
| PM-UAT-21 | استرجاع أرشيف | أرشيف مشفر خارجي حديث من بيئة مصرح بها | Astra يسترجع إلى هدف معزول ويطابق أرصدة/ملفات | DB+ملفات سليمة؛ تطابق أرصدة؛ إثبات decrypt وrestore؛ ليس مجرد R2 read | P0 | BLOCKED | الأرشيف موجود ومتحقق البصمة؛ المفتاح الأصلي غير متاح بقناة آمنة |
| PM-UAT-22 | تجربة واجهة | PC + هاتف، FR/AR حسب المتاح | تنقل/بحث منتج/سلة/فاتورة، تحقق RTL ورسائل خطأ | لا تداخل أو اختفاء إجراءات أساسية؛ VERIFY اللغات | P2 | PARTIAL | UI smoke FR1440/FR390/AR390 PASS؛ دورة السلة والفاتورة غير مكتملة |

## Release blockers

Original encrypted archives remain locally available and previously hash-verified. Real decryption/restore has NOT been performed: original secret material is not available through a secure execution channel. Never rotate keys, upload them or archives to GitHub, or claim a synthetic restore as the real restore.

Desktop/mobile business forms, printed documents and remaining role/audit criteria require completion. No production, OCR, Worker, merge or deployment changes were made. Final owner approval remains mandatory.

Worker candidate remains d6cec6a47dbdba128ae3d17cf4b6b0f33c728a22, separate railway.worker.json only. Proposed ALWAYS, one replica, max-time=3600 unchanged. Confirm custom path applicability before any approved execution; inspect queue immediately beforehand; observe normal 3600s recycle afterward. Not applied.

## Next checkpoint

Complete pending browser runs, record new evidence only, resolve secure key access, run existing restore tooling in isolated PostgreSQL18.7, reconcile original balances/files, then close the partial UAT criteria before requesting release approval.

## Checkpoint 35 — new targeted UI evidence
Run 47531858948 job 145710605670 at e7ce98e1205de973aa348e10e3e3cb0f07de3b0a: SUCCESS. 4 additional technical PASS record(s), not completed UAT scenarios. Source evidence: commercial-uat/evidence/ui-run-47531858948.jsonl. No production or release changes. Real restore still blocked. Verdict remains NO-GO.

## Reconciled existing evidence — checkpoint 40
Exact original CI run [46764186046](https://github.com/hdnkabour-gif/Pneumatiques-MOUHIM/actions/runs/46764186046) at 641dcf177b558b6af6417469a992cbb9daa64323, job 143060362862, SUCCESS, inspected test source and named passing log records; no tests repeated. Promoted PM-UAT-01, PM-UAT-12, PM-UAT-15 based on combined already-executed UAT and exact-base CI. This is evidence reconciliation, not new execution. Remaining items not promoted. Commercial verdict remains NO-GO.

## Independent audit checkpoint 46 — 2026-12-05
PM02 fixture actually calls PurchaseReceipt, not OpeningStock; quantity 10 is proven but correct opening-stock movement/actor and no sale still need a targeted test. Candidate PNEU 0c55d01 encrypted restore + Pint SUCCESS run47547520547 (22 assertions); audit-only ab66f2e run47548760221 job145763328531 SUCCESS 24 assertions direct negative constraints, no application code difference. Prior 9 feature and 10 concurrency results retained at respective heads. New cash policy not merged or deployed.
Owner's established clean-start policy: no required migration of trial data; original archive restore remains untested, not falsely passed. New final CLIENT configured encrypted offsite backup/isolated restore required before real data. No production/merge/deploy. NO-GO.
