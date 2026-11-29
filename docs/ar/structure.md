# خريطة نظام المحاسبة

برنامج محاسبة سحابي للشركات الصغيرة والمتوسطة الناطقة بالعربية، في صفحة واحدة تُقرأ من أعلى إلى أسفل. المرجع هو الملفات الإنجليزية: [الخطة](../accounting-saas.md) بإصدارها 1.0، و[قاعدة البيانات](../database.md) بإصدارها 1.1، و[الاصطلاحات](../conventions.md). هذا الملف للفهم فقط ولا يغيّر شيئاً في الخطة. كل رقم وجدول وحالة فيه من هذه الملفات الثلاثة، وما لم تُجب عنه مكتوب في القسم الأخير «نقاط للمالك».

## 1. نظرة عامة

البرنامج يُباع بالاشتراك، وواجهته عربية من اليمين إلى اليسار. السوق الأول فلسطين: عملة الأساس الشيكل `ILS`، ومعها الدولار `USD` والدينار `JOD` لكل شركة جديدة. يبنيه مطوّر واحد متفرغ يعمل مع Claude في نحو 16 أسبوعاً.

### الحجم بنظرة

| البند | العدد |
| --- | --- |
| حزمة | 13 |
| جدولاً | 30 |
| شاشة | 56 |
| وحدات كود | 5 |
| مكوّناً مشتركاً | 14 |
| قاعدة ثابتة `R` | 12 |
| قاعدة تحقق `V` | 34 |
| بوابات للحزمة `G` | 7 |
| أسبوعاً تقريباً | 16 |

### ما في الإصدار الأول

| المجال | ما يحتويه |
| --- | --- |
| أساس الخدمة | الشركات وعزلها، المستخدمون والأدوار، أمان الحساب، إعدادات الشركة، سجل التدقيق، الاشتراكات، لوحة مالك المنصة |
| النواة المحاسبية | شجرة الحسابات، قيود اليومية ومحرك الترحيل، مراكز التكلفة في شجرة، العملات وأسعار الصرف، السنوات المالية والفترات مع الإقفال |
| النقد والبنوك | سندات القبض وسندات الصرف، الصناديق والحسابات البنكية، الشيكات الواردة والصادرة |
| العملاء والموردون | الطرف وحسابه، حد الائتمان وشروط الدفع، كشف الحساب، أعمار الديون |
| الفواتير المبسّطة | فواتير المبيعات والمشتريات ومرتجعاتها. السطر وصف وحساب وكمية وسعر وخصم وضريبة ومركز تكلفة اختياري، والسعر قد يُدخل شاملاً الضريبة. لا أصناف ولا مخزون. كل فاتورة تولّد قيدها بنفسها |
| الضرائب | النسب وحساباتها وتقرير الضريبة |
| التقارير | دفتر الأستاذ، ميزان المراجعة، قائمة الدخل، الميزانية العمومية، كشف الحساب، لوحة المعلومات |
| البيانات | استيراد الأرصدة الافتتاحية من Excel، وتصدير كل بيانات الشركة |

خارج الإصدار الأول: المخزون كله (الأصناف، الوحدات، المستودعات، حركات المخزون، تكلفة البضاعة المباعة، تقارير المخزون)، ونقاط البيع، والتصنيع، والرواتب، وأوامر البيع والشراء، وقوائم الأسعار.

لاحقاً، كحزم مستقلة: التسوية البنكية، القيود المتكررة، الموازنات، الأصول الثابتة، الفوترة الإلكترونية الحكومية، الواجهة الإنجليزية. والمخزون قد يعود وحدة اختيارية، لأن الفاتورة مصمَّمة ليُضاف إليها سطر صنف دون تغيير المحاسبة.

## 2. تصميم النظام

### 2.1 الطبقات

```mermaid
flowchart TD
  browser["المتصفح<br/>واجهة عربية من اليمين إلى اليسار"]
  subgraph spa["تطبيق React + TypeScript + Vite"]
    screens["features: مجلد لكل شاشة"]
    shared["components/shared: المكوّنات المشتركة الـ 14"]
    lib["lib: عميل الـ API، تنسيق المبالغ والتواريخ، الصلاحيات"]
  end
  subgraph api["Laravel API"]
    mw["Middleware<br/>Sanctum + TenantContext"]
    ctl["Controller<br/>صلاحية، خدمة واحدة، Resource"]
    svc["Service<br/>معاملة واحدة"]
    ps["PostingService<br/>البوابة الوحيدة إلى اليومية"]
    mw --> ctl --> svc --> ps
  end
  mysql[("MySQL 8<br/>30 جدولاً، decimal(18,4)")]
  redis[("Redis<br/>الذاكرة المؤقتة والطوابير")]
  jobs["مهام الطوابير<br/>تحمل رقم الشركة"]
  browser --> spa
  spa -- "/api/v1 · JSON · جلسة Sanctum" --> mw
  svc --> mysql
  ps -- "journal_entries + journal_lines" --> mysql
  svc -- "مهمة" --> redis
  redis --> jobs
  jobs --> mysql
```

الطلب ينزل من الشاشة إلى قاعدة البيانات عبر طبقة واحدة في كل مرة. الخط المتقطع عمل في الخلفية.

| الطبقة | الاختيار |
| --- | --- |
| الخلفية | Laravel API على PHP 8.3 |
| الواجهة | React + TypeScript + Vite |
| مكوّنات الواجهة | AlignUI، أي Tailwind CSS v4 مع Radix UI |
| قاعدة البيانات | MySQL 8، والمبالغ `decimal(18,4)` |
| تعدد الشركات | قاعدة بيانات واحدة مشتركة، وعمود `tenant_id` في كل جدول يخص شركة، يُصفّى تلقائياً |
| الدخول والصلاحيات | Sanctum، وأدوار وصلاحيات لكل شركة |
| العمل في الخلفية | Redis وطوابير Laravel |
| الاختبارات | Pest، و Playwright للشاشات الحرجة |

ما يلتزم به كل طلب:

- الشاشة لا تحسب شيئاً. كل مجموع يأتي من الـ API، والمبلغ نص بأربع خانات عشرية مثل `"1234.5000"`.
- الـ Controller يفعل ثلاثة أشياء: يتحقق من الصلاحية، يستدعي دالة خدمة واحدة، ويعيد Resource.
- كل كتابة تمرّ بدالة خدمة داخل معاملة واحدة في قاعدة البيانات.
- المسار الأساسي `/api/v1`، والرد JSON فقط. تغيير الحالة له مسار خاص به، مثل `POST /invoices/{id}/approve` و `POST /periods/{id}/lock`.
- المبلغ في PHP نص يُحسب بـ `bcmath` عبر الصنف `Money`، ولا يكون `float` أبداً.
- الذاكرة المؤقتة والطوابير على Redis. كل مهمة في الطابور تحمل رقم الشركة وتضبط `TenantContext` قبل أن تعمل.

### 2.2 عزل الشركات بـ `tenant_id`

كل الشركات في قاعدة بيانات واحدة، ويفصل بينها ثلاث طبقات. الثالثة، قاعدة البيانات نفسها، سند للفلتر الذي في الكود.

```mermaid
flowchart TD
  req["طلب من مستخدم داخل<br/>/api/v1/…"]
  mw["Middleware<br/>يضبط الشركة الحالية<br/>TenantContext"]
  model["النموذج<br/>BelongsToTenant<br/>where tenant_id = current"]
  db["MySQL<br/>مفتاح أجنبي مركّب<br/>(tenant_id, x_id)"]
  nf["سجل شركة أخرى<br/>404"]
  req -- "جلسة Sanctum" --> mw
  mw -- "الشركة من المستخدم" --> model
  model -- "استعلام مصفّى" --> db
  model -. "لا يُرى" .-> nf
```

الشركة تُحدَّد من المستخدم الداخل، لا من المدخلات. النموذج يصفّي كل استعلام، وقاعدة البيانات ترفض أي ربط بسجل شركة أخرى.

1. **الطلب.** الـ Middleware يضبط `TenantContext` من المستخدم الداخل. العمود `tenant_id` لا يُقبل من المدخلات أبداً.
2. **النموذج.** كل نموذج يخص شركة يستعمل `BelongsToTenant`: فلتر عام يضيف `where tenant_id = current` إلى كل استعلام، وعند الإنشاء يملأ `tenant_id` بنفسه.
3. **قاعدة البيانات.** في كل جدول يخص شركة مفتاح فريد `(tenant_id, id)`، والربط بين جدولين مفتاح أجنبي مركّب `(tenant_id, x_id)`. فترفض قاعدة البيانات نفسها صفاً يشير إلى سجل شركة أخرى.

- سجل شركة أخرى يُجاب عنه بـ `404` لا بـ `403`، حتى لا يُكشف وجوده.
- قواعد التحقق `exists` و `unique` تشمل الشركة دائماً.
- أربعة جداول عامة بلا `tenant_id`: `tenants` و `plans` و `sessions` و `password_reset_tokens`.
- العمودان `users.tenant_id` و `audit_logs.tenant_id` يقبلان NULL، لمالك المنصة ولأحداث المنصة.
- مسارات مالك المنصة تحت `/api/v1/platform`، ولها Middleware خاص، ولا تضبط سياق شركة أبداً.

### 2.3 الدخول والصلاحيات

- الدخول بجلسة Sanctum في cookie. الواجهة تطلب `/sanctum/csrf-cookie` أولاً، ثم يمرّ المستخدم بالتدفق `F1`: الدخول، ثم رمز التحقق الثنائي، ثم لوحة المعلومات.
- المستخدم ينتمي إلى شركة واحدة وله دور واحد، والبريد فريد على مستوى المنصة كلها.
- لكل شركة أربعة أدوار ثابتة في `roles`، وصلاحيات كل دور صفوف في `permissions`. لا أدوار مخصصة في الإصدار الأول.
- الصلاحية اسمها `resource.action`، مثل `journal.post`. الـ Policies تفحص الصلاحيات لا أسماء الأدوار.
- الزر الذي لا يسمح به الدور لا يظهر في الشاشة أصلاً.
- بعد محاولات دخول فاشلة كثيرة يُقفل الحساب إلى وقت محدد في `users.locked_until`.

ما يعنيه كل رمز في الرد:

| الرمز | متى |
| --- | --- |
| `200`، `201` | نجاح |
| `401` | لم يسجّل الدخول |
| `403` | داخل، لكن دوره لا يسمح |
| `404` | غير موجود، أو يخص شركة أخرى |
| `409` | الحالة تمنع: مرحَّل من قبل، الفترة مقفلة، الرقم مأخوذ. يأتي دائماً مع `code` |
| `422` | فشل التحقق من المدخلات. يأتي دائماً مع `errors` لكل حقل |
| `423` | الاشتراك منتهٍ أو موقوف، والشركة للقراءة فقط |
| `429` | محاولات كثيرة |

### 2.4 `PostingService`: البوابة الوحيدة إلى اليومية

كل مبلغ يدخل الدفاتر عبر خدمة واحدة. الفواتير والسندات وأحداث الشيكات لا تغيّر الأرصدة بنفسها: كل واحد منها ينتج قيد يومية، والخدمة ترفض أي قيد لا يتوازن، أو يقع في فترة مقفلة، أو يرحَّل على حساب رئيسي.

```mermaid
flowchart LR
  manual["قيد يومية يدوي"]
  opening["أرصدة افتتاحية"]
  invoice["اعتماد فاتورة أو مرتجع"]
  voucher["ترحيل سند قبض أو سند صرف"]
  cheque["حدث شيك"]
  closing["إغلاق سنة مالية"]
  reversal["عكس قيد"]
  ps["PostingService<br/>متوازن؟ فترة مفتوحة؟<br/>حساب فرعي نشط؟"]
  journal["journal_entries<br/>journal_lines"]
  manual ----> ps
  opening ----> ps
  invoice ----> ps
  voucher ----> ps
  cheque ----> ps
  closing ----> ps
  reversal ----> ps
  ps -- "يكتب في معاملة واحدة" --> journal
```

سبعة أنواع من المصادر وبوابة واحدة. لا شيء غير `PostingService` يكتب في `journal_entries` أو `journal_lines`.

ما تضمنه الخدمة لكل قيد:

- القيد متوازن: مجموع المدين يساوي مجموع الدائن بعملة الأساس، وأكبر من صفر.
- التاريخ داخل فترة مفتوحة من سنة مالية مفتوحة. عند الترحيل يُكتب `period_id` و `fiscal_year_id`، أما المسودة فبلا فترة.
- الترحيل على حسابات فرعية نشطة فقط.
- السطر مدين أو دائن، لا الاثنان معاً، ويحتفظ بعملته وسعر صرفه ومبلغه بعملة الأساس.
- السطر على حساب ذمم عميل أو مورد يسمّي الطرف في `partner_id`.
- فرق التقريب في قيد بعملة أجنبية يصير سطراً على الحساب `rounding`. فرق أكبر من `0.05` بعملة الأساس خطأ لا تقريب.
- رقم القيد يؤخذ من `document_sequences` داخل المعاملة نفسها، فلا فجوات في الأرقام.
- القيد المرحَّل لا يُعدَّل ولا يُحذف. يُعكس بقيد جديد، مرة واحدة، وفي فترة مفتوحة.

### 2.5 مسار طلب واحد: اعتماد فاتورة مبيعات

```mermaid
sequenceDiagram
  autonumber
  participant ui as الشاشة
  participant mw as Middleware
  participant ctl as Controller
  participant svc as خدمة الفواتير
  participant ps as PostingService
  participant db as MySQL
  ui->>mw: زر «اعتماد» — POST /api/v1/invoices/{id}/approve
  mw->>mw: جلسة Sanctum، ثم الشركة من المستخدم — TenantContext
  mw->>ctl: الطلب داخل سياق الشركة
  ctl->>ctl: الصلاحية، وإلا 403 — invoices.approve
  ctl->>svc: دالة خدمة واحدة
  rect rgba(128, 128, 128, 0.12)
  Note over svc,db: معاملة واحدة في قاعدة البيانات
  svc->>db: المجاميع من السطور، وتثبيت نسبة الضريبة — invoices · invoice_items
  svc->>db: رقم الفاتورة من سلسلة SI — document_sequences · SELECT … FOR UPDATE
  svc->>ps: قيد الفاتورة — type = sales_invoice
  ps->>ps: متوازن، فترة مفتوحة، حسابات فرعية نشطة
  ps->>db: رقم القيد من سلسلة JV، ثم القيد مرحَّلاً — journal_entries · journal_lines
  ps-->>svc: القيد
  svc->>db: الفاتورة تصير معتمدة وتحمل رقم قيدها — status = approved · journal_entry_id
  end
  svc-->>ctl: الفاتورة المعتمدة
  ctl-->>ui: الرد عبر Resource — 200 { "data": { … } }
```

اعتماد فاتورة مبيعات. الخطوات 6 إلى 12 معاملة واحدة: إن فشلت واحدة تراجعت كلها، ومعها الرقمان المأخوذان.

1. المستخدم يضغط «اعتماد» في شاشة الفاتورة، فترسل الواجهة `POST /api/v1/invoices/{id}/approve`.
2. الـ Middleware يتحقق من جلسة Sanctum، ويضبط `TenantContext` من المستخدم.
3. الطلب يصل إلى الـ Controller داخل سياق الشركة.
4. الـ Controller يفحص الصلاحية `invoices.approve`. من لا يملكها يأخذ `403`، وفاتورة شركة أخرى تأخذ `404`.
5. الـ Controller يستدعي دالة خدمة واحدة.
6. الخدمة تحسب المجاميع من السطور، وتنسخ نسبة الضريبة إلى كل سطر مرة أخيرة، وبعدها تُجمَّد.
7. الخدمة تأخذ رقم الفاتورة من `document_sequences` في السلسلة `SI`، بقفل `SELECT … FOR UPDATE`.
8. الخدمة تطلب من `PostingService` قيد الفاتورة، ونوعه `sales_invoice`.
9. `PostingService` تفحص: القيد متوازن، التاريخ في فترة مفتوحة، الحسابات فرعية ونشطة.
10. `PostingService` تأخذ رقم القيد من السلسلة `JV`، وتكتب القيد في `journal_entries` و `journal_lines` بالحالة `posted`.
11. القيد يعود إلى خدمة الفواتير.
12. الفاتورة تصير `approved`، وتحمل `journal_entry_id` و `approved_by` و `approved_at`.
13. الفاتورة المعتمدة تعود إلى الـ Controller.
14. الـ Controller يعيد `200` مع الفاتورة عبر Resource، وفيها كل المجاميع جاهزة للعرض.

الخطوات من 6 إلى 12 معاملة واحدة. إن فشلت خطوة تراجعت كلها، وعاد الرقمان إلى سلسلتيهما، وجاء الرد `409` مع `code` مثل `period_locked`. والفعل نفسه يُسجَّل في `audit_logs` بالحدث `approved`.

## 3. وحدات الكود

الخلفية خمس وحدات، وكل وحدة مجلد تحت `backend/app/Modules/`.

| الوحدة | ما تحتويه |
| --- | --- |
| `Core` | الشركات، المستخدمون، الإعدادات، التدقيق |
| `Accounting` | الحسابات، القيود، الفترات، العملات |
| `Trade` | الأطراف، الفواتير، السندات، الشيكات |
| `Reports` | التقارير. الخطة تسمّي الوحدة ولا تفصّل محتواها |
| `Platform` | الاشتراكات، لوحة مالك المنصة |

### 3.1 هيكل `backend/`

```
backend/app/Modules/<Module>/
  Models/  Enums/  Services/  Policies/
  Http/Controllers/  Http/Requests/  Http/Resources/
  routes.php
backend/app/Support/         Money, TenantContext, BelongsToTenant, AuditLogger, Sequence
backend/database/migrations  one migration per table, named by package order
backend/database/seeders
backend/lang/ar              validation and message texts
backend/tests/Feature/<Module>/   endpoint tests
backend/tests/Unit/<Module>/      service tests
backend/tests/Rules/              one file per fixed rule: R01Test.php … R12Test.php
backend/tests/Arch/               architecture tests
```

- `Support/` فيه الأدوات المشتركة الخمس: `Money` للمبالغ، `TenantContext` للشركة الحالية، `BelongsToTenant` لعزل النماذج، `AuditLogger` لسجل التدقيق، `Sequence` لأرقام المستندات.
- ملف ترحيل واحد لكل جدول في `database/migrations`، مسمّى بترتيب الحزم.
- المدخلات تُفحص في Form Request، والمخرجات تمرّ عبر API Resource يعدّد حقوله. النموذج لا يُعاد مباشرة.
- الحالات PHP backed enums، وتُخزَّن نصوصاً.
- لكل مسار أربعة اختبارات على الأقل بـ Pest: نجاح، تحقق، دور خاطئ، شركة أخرى.
- في `tests/Rules/` ملف لكل قاعدة ثابتة، من `R01Test.php` إلى `R12Test.php`.

### 3.2 هيكل `frontend/`

```
frontend/src/
  app/               providers, router, layout shell
  features/<area>/<screen>/   one folder per screen: Page.tsx, parts, api.ts, schema.ts
  components/ui/     AlignUI components
  components/shared/ the 14 shared components
  lib/               api client, money and date formatting, permissions
  locales/ar.json
```

- مجلد لكل شاشة تحت `features/`، فيه `Page.tsx` وأجزاؤها و `api.ts` و `schema.ts`.
- الاختيارات الافتراضية: React Router، و TanStack Query لبيانات الخادم، و React Hook Form مع Zod للنماذج، و `react-i18next` للنصوص، و Vitest لاختبارات الوحدة، و Playwright للشاشات الحرجة.
- كل النصوص العربية في `locales/ar.json`. لا نص عربي داخل المكوّنات.
- التنسيق بالخصائص المنطقية فقط، مثل `ms-` و `me-` و `start` و `end`. المبالغ والرموز والأرقام تُعرض من اليسار إلى اليمين داخل النص العربي.
- لكل شاشة أربع حالات: تحميل، فارغة مع الخطوة التالية، خطأ مع إعادة المحاولة، ثم البيانات.
- المجموع الجاري في نموذج يأتي من طلب `POST …/preview` إلى الخادم، لا من حساب في الشاشة.

المكوّنات المشتركة الـ 14 في `components/shared/`: `PageHeader`، `DataTable`، `FilterBar`، `FormField`، `MoneyInput`، `DateInput`، `EntityPicker`، `LinesEditor`، `TotalsPanel`، `StatusBadge`، `ConfirmDialog`، `Toast`، `StateBlock`، `PrintLayout`.

خمس شاشات هي النمط الذي تُنسخ عنه البقية. المالك يعتمد كل واحدة قبل أن تُنسخ.

| النوع | الشاشة النمط |
| --- | --- |
| قائمة | `S1-08` المستخدمون |
| نموذج بسيط | `S1-09` نموذج المستخدم |
| نموذج مستند بسطور | `S2-06` نموذج قيد اليومية |
| عرض مستند وطباعته | `S2-07` عرض قيد اليومية |
| تقرير | `S2-09` دفتر الأستاذ |

## 4. مخططات العلاقات

ثلاثون جدولاً في ثلاث مجموعات: النظام 13، المحاسبة 9، التجارة 8. المخططات الثلاثة الأولى منقولة كما هي من `docs/database.md`، والرابع يجمع الجداول كلها بعلاقاتها الرئيسية. الخط يصل جدولين، وشكل طرفه يقول كم صفاً في تلك الجهة. الجدول المرسوم بخط متقطع ضيف من مجموعة أخرى.

### 4.1 النظام

```mermaid
erDiagram
  tenants ||--o{ users : employs
  tenants ||--o{ branches : has
  tenants ||--o{ currencies : uses
  tenants ||--o{ roles : has
  tenants ||--o{ tenant_settings : configures
  tenants ||--o{ document_sequences : numbers
  tenants ||--o{ audit_logs : records
  tenants ||--o{ attachments : stores
  tenants ||--o{ subscriptions : subscribes
  plans ||--o{ subscriptions : priced_by
  roles ||--o{ permissions : grants
  roles |o--o{ users : given_to
  branches |o--o{ users : default_branch
  users |o--o{ sessions : signs_in
  users |o--o{ audit_logs : acts
  users ||--o{ attachments : uploads
  password_reset_tokens }o..o| users : resets_by_email
```

جداول النظام الـ 13. كل جدول يخص شركة يشير إلى `tenants`، وهذا الخط مرسوم هنا فقط.

### 4.2 المحاسبة

```mermaid
erDiagram
  currencies ||--o{ exchange_rates : rated_by
  currencies |o--o{ accounts : limits
  fiscal_years ||--|{ periods : divided_into
  fiscal_years |o--o| journal_entries : closed_by
  fiscal_years |o--o{ journal_entries : contains
  periods |o--o{ journal_entries : contains
  accounts |o--o{ accounts : parent_of
  cost_centers |o--o{ cost_centers : parent_of
  journal_entries ||--|{ journal_lines : has
  journal_entries |o--o| journal_entries : reverses
  accounts ||--o{ journal_lines : posted_to
  currencies ||--o{ journal_lines : in
  cost_centers |o--o{ journal_lines : tags
  partners |o--o{ journal_lines : subledger
  accounts ||--o{ taxes : output_tax
  accounts ||--o{ taxes : input_tax
```

جداول المحاسبة الـ 9، ومعها `partners` من مجموعة التجارة لأن سطر القيد يسمّي الطرف.

### 4.3 التجارة

```mermaid
erDiagram
  partners ||--o{ invoices : billed
  accounts |o--o{ partners : control_account
  invoices ||--|{ invoice_items : has
  invoices |o--o{ invoices : returned_by
  invoice_items |o--o{ invoice_items : returned_by
  accounts ||--o{ invoice_items : revenue_or_expense
  taxes |o--o{ invoice_items : taxed_by
  cost_centers |o--o{ invoice_items : tags
  accounts ||--o| cash_accounts : ledger_of
  partners |o--o{ vouchers : pays_or_receives
  accounts |o--o{ vouchers : counter_account
  cash_accounts |o--o{ vouchers : through
  vouchers |o--o| vouchers : reverses
  vouchers ||--o{ voucher_allocations : allocated
  invoices ||--o{ voucher_allocations : settled_by
  vouchers ||--o{ cheques : carries
  partners ||--o{ cheques : drawn_by_or_to
  cash_accounts |o--o{ cheques : bank
  cheques ||--|{ cheque_events : history
  cash_accounts |o--o{ cheque_events : bank
  journal_entries |o--o| invoices : posts
  journal_entries |o--o| vouchers : posts
  journal_entries |o--o| cheque_events : posts
```

جداول التجارة الـ 8. كل مستند يشير إلى القيد الذي رحّله في `journal_entries`.

### 4.4 الجداول الثلاثون معاً

```mermaid
erDiagram
  tenants ||--o{ users : employs
  tenants ||--o{ branches : has
  tenants ||--o{ currencies : uses
  tenants ||--o{ roles : has
  tenants ||--o{ tenant_settings : configures
  tenants ||--o{ document_sequences : numbers
  tenants ||--o{ audit_logs : records
  tenants ||--o{ attachments : stores
  tenants ||--o{ subscriptions : subscribes
  plans ||--o{ subscriptions : priced_by
  roles ||--o{ permissions : grants
  roles |o--o{ users : given_to
  users |o--o{ sessions : signs_in
  password_reset_tokens }o..o| users : resets_by_email
  currencies ||--o{ exchange_rates : rated_by
  fiscal_years ||--|{ periods : divided_into
  periods |o--o{ journal_entries : contains
  journal_entries ||--|{ journal_lines : has
  accounts ||--o{ journal_lines : posted_to
  cost_centers |o--o{ journal_lines : tags
  partners |o--o{ journal_lines : subledger
  accounts ||--o{ taxes : output_tax
  partners ||--o{ invoices : billed
  invoices ||--|{ invoice_items : has
  taxes |o--o{ invoice_items : taxed_by
  accounts ||--o| cash_accounts : ledger_of
  partners |o--o{ vouchers : pays_or_receives
  cash_accounts |o--o{ vouchers : through
  vouchers ||--o{ voucher_allocations : allocated
  invoices ||--o{ voucher_allocations : settled_by
  vouchers ||--o{ cheques : carries
  cheques ||--|{ cheque_events : history
  journal_entries |o--o| invoices : posts
  journal_entries |o--o| vouchers : posts
  journal_entries |o--o| cheque_events : posts
```

الجداول الثلاثون في مجموعاتها الثلاث، بالعلاقات الرئيسية فقط. خطوط `tenant_id` مرسومة لجداول النظام وحدها.

### 4.5 سطر لكل جدول: النظام

| الجدول | الصف الواحد هو | الحزمة |
| --- | --- | --- |
| `tenants` | شركة واحدة، وهي جذر العزل | `PK-01` |
| `users` | شخص واحد يسجّل الدخول. المستخدم لشركة واحدة، ومالك المنصة بلا شركة | `PK-01` |
| `branches` | فرع واحد للشركة. التسجيل ينشئ الفرع الافتراضي | `PK-01` |
| `roles` | واحد من الأدوار الأربعة الثابتة للشركة | `PK-02` |
| `permissions` | صلاحية واحدة ممنوحة لدور واحد، مثل `journal.post` للمحاسب | `PK-02` |
| `sessions` | جلسة دخول واحدة في المتصفح. جدول عام | `PK-01` |
| `password_reset_tokens` | طلب واحد معلّق لاستعادة كلمة المرور. جدول عام | `PK-01` |
| `audit_logs` | فعل واحد مسجّل: من فعل ماذا ومتى، والقيم قبل وبعد. لا يُعدَّل ولا يُحذف | `PK-03` |
| `tenant_settings` | إعداد واحد للشركة، مفتاح وقيمة | `PK-03` |
| `document_sequences` | الرقم التالي لنوع مستند واحد في سلسلة واحدة، أي سنة مالية واحدة | `PK-03` |
| `attachments` | ملف واحد مرفق بفاتورة أو سند أو قيد | `PK-07` |
| `plans` | باقة واحدة تبيعها المنصة. جدول عام | `PK-10` |
| `subscriptions` | مدة واحدة من اشتراك شركة في باقة. التجديد أو تغيير الباقة يضيف صفاً | `PK-10` |

### 4.6 سطر لكل جدول: المحاسبة

| الجدول | الصف الواحد هو | الحزمة |
| --- | --- | --- |
| `currencies` | عملة واحدة تستعملها الشركة | `PK-01` |
| `exchange_rates` | سعر الصرف لعملة أجنبية واحدة في تاريخ واحد | `PK-04` |
| `fiscal_years` | سنة مالية واحدة للشركة | `PK-04` |
| `periods` | شهر واحد من سنة مالية | `PK-04` |
| `accounts` | حساب واحد في شجرة الحسابات. الحسابات الفرعية وحدها تقبل السطور | `PK-04` |
| `cost_centers` | مركز تكلفة واحد، وسم اختياري على السطر، في شجرة | `PK-05` |
| `journal_entries` | رأس قيد يومية واحد. لا يكتبه إلا `PostingService` | `PK-05` |
| `journal_lines` | سطر واحد من قيد يومية، بعملته وسعر صرفه ومبلغه بعملة الأساس | `PK-05` |
| `taxes` | نسبة ضريبة واحدة مع حسابيها | `PK-06` |

### 4.7 سطر لكل جدول: التجارة

| الجدول | الصف الواحد هو | الحزمة |
| --- | --- | --- |
| `partners` | عميل واحد، أو مورد واحد، أو طرف هو الاثنان معاً | `PK-06` |
| `cash_accounts` | صندوق واحد أو حساب بنكي واحد، مربوط بحساب فرعي واحد في الشجرة | `PK-06` |
| `invoices` | فاتورة مبيعات أو فاتورة مشتريات أو مرتجع واحد | `PK-07` |
| `invoice_items` | سطر واحد في فاتورة: وصف، حساب، كمية، سعر، خصم، ضريبة | `PK-07` |
| `vouchers` | سند قبض واحد أو سند صرف واحد | `PK-08` |
| `voucher_allocations` | الجزء من سند واحد الذي يسدّد فاتورة واحدة | `PK-08` |
| `cheques` | شيك واحد، وارد من عميل أو صادر لمورد، وحالته الآن | `PK-08` |
| `cheque_events` | تغيّر واحد في حالة شيك، مع القيد الذي رحّله ذلك التغيّر | `PK-08` |

قواعد تسري على كل الجداول:

- المبالغ `decimal(18,4)`، وأسعار الصرف `decimal(18,8)`، والنسب `decimal(7,4)`. لا عمود `float` ولا `double`.
- لا حذف ناعم ولا عمود `deleted_at`. ما له تاريخ يُعطَّل بـ `is_active` ولا يُحذف.
- المفاتيح الأجنبية تمنع الحذف. الاستثناء سطور المسودة: `journal_lines` و `invoice_items` و `voucher_allocations` تُحذف مع مسودتها.
- رقم المستند فارغ ما دام مسودة، ويُعطى عند الترحيل أو الاعتماد.
- جدولان يُضاف إليهما فقط ولا يُعدَّل فيهما صف: `audit_logs` و `cheque_events`.

## 5. الشاشات والحزم والأدوار

### 5.1 الشاشات الـ 56 في خمس مجموعات

| المجموعة | الشاشات | العدد |
| --- | --- | --- |
| `S1` الأساس | الدخول، التسجيل، استعادة كلمة المرور، التحقق الثنائي، هيكل التطبيق، حسابي، المستخدمون، الأدوار، الفروع، إعدادات الشركة، سجل التدقيق، صفحات الخطأ | 14 |
| `S2` المحاسبة | شجرة الحسابات، قيود اليومية (قائمة ونموذج وعرض)، مراكز التكلفة، العملات وأسعار الصرف، السنوات المالية والفترات، دفتر الأستاذ | 9 |
| `S3` التجارة | الأطراف، الضرائب، الصناديق والحسابات البنكية، فواتير المبيعات والمشتريات، المرتجعات، السندات، الشيكات، كشف الحساب، أعمار الديون | 19 |
| `S4` التقارير | لوحة المعلومات، فهرس التقارير، ميزان المراجعة، قائمة الدخل، الميزانية العمومية، كشف الحساب، تقرير الضريبة | 7 |
| `S5` المنصة | الاشتراك، استيراد البيانات، تصدير البيانات، لوحة مالك المنصة، الشركات، تفاصيل الشركة، الباقات | 7 |
| **المجموع** | | **56** |

التدفقات الستة التي يمشيها المستخدم بين الشاشات، وعليها تُبنى الجولة اليدوية في كل حزمة:

| التدفق | المسار |
| --- | --- |
| `F1` الدخول | الدخول، ثم رمز التحقق الثنائي، ثم لوحة المعلومات |
| `F2` إعداد شركة جديدة | التسجيل، ثم إعدادات الشركة، ثم شجرة الحسابات، ثم السنة المالية، ثم المستخدمون، ثم استيراد الأرصدة الافتتاحية |
| `F3` من البيع إلى النقد | فاتورة مبيعات، ثم اعتماد، ثم طباعة، ثم سند قبض مقابل الفاتورة. وبالشيك: إيداع، ثم تحصيل أو ارتجاع |
| `F4` من الشراء إلى الدفع | فاتورة مشتريات، ثم اعتماد، ثم سند صرف |
| `F5` المرتجع | فتح الفاتورة، ثم نموذج المرتجع، ثم اعتماد |
| `F6` المحاسبة ونهاية الشهر | قيد يومية، ثم ترحيل، ثم دفتر الأستاذ، ثم ميزان المراجعة، ثم إقفال الفترة |

### 5.2 الحزم الـ 13 بالترتيب

كل حزمة شريحة كاملة: جداولها وخلفيتها وشاشاتها وأمانها واختباراتها. لا تبدأ حزمة قبل أن تجتاز التي قبلها بواباتها السبع.

| الحزمة | الاسم | الأسابيع | الجداول | الشاشات | في التقويم | الجداول التي تنشئها |
| --- | --- | --- | --- | --- | --- | --- |
| `PK-00` | الأساس والأتمتة: المشروع، الفحوص التلقائية، أسلوب التصميم، هيكل التطبيق | 1 | 0 | 2 | 1 | لا جداول |
| `PK-01` | الشركات والدخول | 1 | 6 | 2 | 2 | `tenants`، `currencies`، `branches`، `users`، `sessions`، `password_reset_tokens` |
| `PK-02` | المستخدمون والأدوار وأمان الحساب | 0.5 | 2 | 7 | 3 | `roles`، `permissions` |
| `PK-03` | الإعدادات والترقيم وسجل التدقيق | 0.5 | 3 | 3 | 3 | `tenant_settings`، `document_sequences`، `audit_logs` |
| `PK-04` | شجرة الحسابات والعملات والفترات المالية | 1.5 | 4 | 4 | 4–5 | `fiscal_years`، `periods`، `accounts`، `exchange_rates` |
| `PK-05` | اليومية ومحرك الترحيل | 2.5 | 3 | 5 | 5–7 | `cost_centers`، `journal_entries`، `journal_lines` |
| `PK-06` | الأطراف والضرائب والصناديق | 1 | 3 | 4 | 8 | `taxes`، `partners`، `cash_accounts` |
| `PK-07` | الفواتير والمرتجعات المبسّطة | 2 | 3 | 7 | 9–10 | `invoices`، `invoice_items`، `attachments` |
| `PK-08` | السندات والشيكات | 2 | 4 | 8 | 11–12 | `vouchers`، `voucher_allocations`، `cheques`، `cheque_events` |
| `PK-09` | التقارير ولوحة المعلومات | 2 | 0 | 7 | 13–14 | لا جداول |
| `PK-10` | الاشتراكات ومالك المنصة | 0.5 | 2 | 5 | 15 | `plans`، `subscriptions` |
| `PK-11` | استيراد البيانات وتصديرها | 0.5 | 0 | 2 | 15 | لا جداول |
| `PK-12` | الإطلاق | 1 | 0 | 0 | 16 | لا جداول |
| **المجموع** | | **16** | **30** | **56** | | |

- المراحل الثماني في كل حزمة: `P1` التعريف، `P2` قاعدة البيانات، `P3` الخلفية، `P4` الواجهة، `P5` الأمان، `P6` الاختبارات، `P7` التحقق، `P8` الإغلاق.
- البوابات السبع: `G1` الفحوص التلقائية، `G2` قاعدة بيانات نظيفة، `G3` عزل الشركات، `G4` الأدوار، `G5` جولة يدوية، `G6` الأرقام، `G7` لا تراجع.
- رمز الخطوة `PK-nn-Ps-tt`: الحزمة ثم المرحلة ثم الخطوة. مثلاً `PK-05-P3-03` هي الخطوة الثالثة في خلفية حزمة اليومية.
- حزمة قد تضيف عموداً إلى جدول سبقها: `PK-02` تضيف `users.role_id`، و `PK-05` تضيف `fiscal_years.closing_entry_id`، و `PK-06` تضيف `journal_lines.partner_id`.

المعالم الخمسة:

| المعلم | نهاية الأسبوع | ما يمكن عرضه |
| --- | --- | --- |
| `M1` الأساس | 3 | شركة تسجّل، وتضيف مستخدمين بأدوار، ولا شيء يتسرّب بين الشركات |
| `M2` الدفاتر | 7 | قيود يدوية ودفتر الأستاذ وميزان المراجعة، بتوقيع المحاسب القانوني |
| `M3` العمل اليومي | 12 | فواتير وسندات وشيكات، كل منها يرحّل قيده |
| `M4` القوائم | 14 | قائمة الدخل والميزانية العمومية وتقرير الضريبة، متطابقة فيما بينها |
| `M5` الإطلاق | 16 | شركة تجريبية تمسك دفاترها الحقيقية على البرنامج |

### 5.3 الأدوار وما يحق لكل دور

| الدور | ما يفعله |
| --- | --- |
| المالك `owner` | كل شيء، ومنه المستخدمون والإعدادات والاشتراك والتصدير |
| المحاسب `accountant` | الحسابات، القيود، الترحيل والعكس، إقفال الفترات، كل التقارير |
| مدخل البيانات `data_entry` | ينشئ الفواتير والسندات ويرى الأطراف. لا يرحّل قيوداً يدوية ولا يقفل فترات |
| المشاهد `viewer` | يقرأ التقارير والمستندات فقط، لمدقق خارجي أو شريك |
| مالك المنصة | أنت: الباقات والشركات والاشتراكات. لا يرى دفاتر أي شركة |

الصلاحيات كما في الاصطلاحات `C5`. مالك المنصة ليس في الجدول، لأن له مساراته الخاصة خارج الشركات.

| الصلاحية | المالك | المحاسب | مدخل البيانات | المشاهد |
| --- | --- | --- | --- | --- |
| `users.manage`، `roles.view`، `branches.manage`، `settings.manage`، `subscription.manage`، `data.export` | نعم | | | |
| `audit.view` | نعم | نعم | | |
| `data.import` | نعم | نعم | | |
| `accounts.manage`، `cost-centers.manage`، `currencies.manage`، `periods.manage`، `periods.lock`، `taxes.manage`، `cash-accounts.manage` | نعم | نعم | | |
| `journal.create`، `journal.post`، `journal.reverse` | نعم | نعم | | |
| `partners.manage` | نعم | نعم | | |
| `invoices.create`، `invoices.approve`، `vouchers.create`، `vouchers.post`، `cheques.manage` | نعم | نعم | نعم | |
| `accounts.view`، `journal.view`، `partners.view`، `invoices.view`، `vouchers.view`، `cheques.view` | نعم | نعم | الأطراف والفواتير والسندات والشيكات فقط | نعم |
| `reports.view` | نعم | نعم | | نعم |

مدخل البيانات يعتمد الفواتير ويرحّل السندات، لأن هذه المستندات تبني قيودها بنفسها. لكنه لا يمسّ القيود اليدوية ولا الفترات.

## 6. دورة حياة كل مستند

سبعة أشياء في البرنامج لها حالات. أسماء الحالات بالإنجليزية هي القيم المخزَّنة في قاعدة البيانات.

```mermaid
stateDiagram-v2
  direction LR
  state "مسودة" as draft
  state "مرحَّل" as posted
  state "معكوس" as reversed
  [*] --> draft : قيد يدوي
  [*] --> posted : قيد من مستند
  draft --> posted : ترحيل
  posted --> reversed : عكس بقيد جديد
```

قيد اليومية: المرحَّل لا يُعدَّل، يُعكس بقيد جديد.

```mermaid
stateDiagram-v2
  direction LR
  state "مسودة" as draft
  state "مرحَّل" as posted
  state "معكوس" as reversed
  [*] --> draft
  draft --> posted : ترحيل
  posted --> reversed : سند عاكس
```

السند: المرحَّل لا يُلغى إلا بسند عاكس.

```mermaid
stateDiagram-v2
  direction LR
  state "مسودة" as draft
  state "معتمدة" as approved
  state "مسدَّدة جزئياً" as partially_paid
  state "مسدَّدة" as paid
  state "ملغاة بمرتجع" as cancelled
  [*] --> draft
  draft --> approved : اعتماد
  approved --> partially_paid : سند يسدّد جزءاً
  partially_paid --> paid : اكتمال السداد
  approved --> cancelled : مرتجع كامل
```

الفاتورة: بعد الاعتماد لا يغيّر حالتها إلا خدمات السندات والمرتجعات والشيكات.

```mermaid
stateDiagram-v2
  direction LR
  state "في الصندوق" as in_hand
  state "مودَع" as deposited
  state "محصَّل" as collected
  state "مرتجع" as bounced
  [*] --> in_hand : استلام بسند قبض
  in_hand --> deposited : إيداع
  deposited --> collected : تحصيل
  deposited --> bounced : ارتجاع
```

الشيك الوارد: كل انتقال سطر في `cheque_events` مع قيده.

```mermaid
stateDiagram-v2
  direction LR
  state "مفتوحة" as open
  state "مقفلة" as locked
  [*] --> open
  open --> locked : إقفال
  locked --> open : فتح آخر فترة مقفلة
```

الفترة: المقفلة لا تقبل شيئاً.

```mermaid
stateDiagram-v2
  direction LR
  state "مفتوحة" as open
  state "مغلقة" as closed
  [*] --> open
  open --> closed : إغلاق السنة
```

السنة المالية: تُغلق حين تُقفل كل فتراتها ويتوازن ميزان المراجعة.

```mermaid
stateDiagram-v2
  direction LR
  state "تجريبي" as trial
  state "نشط" as active
  state "منتهٍ" as expired
  state "موقوف" as suspended
  [*] --> trial : تسجيل الشركة
  trial --> active
  active --> expired
  expired --> suspended
```

الاشتراك: المنتهي والموقوف يجعلان الشركة للقراءة فقط.

| المستند | الجدول والعمود | ما يحكم الانتقال |
| --- | --- | --- |
| قيد يومية | `journal_entries.status` | القيد اليدوي يبدأ مسودة، وقد لا يتوازن ما دام مسودة. القيد الذي ينشئه مستند يولد مرحَّلاً. بعد الترحيل لا يتغيّر فيه إلا الحالة إلى معكوس والعمود `reversed_by_id` |
| فاتورة | `invoices.status` | المسودة وحدها تُعدَّل أو تُحذف. الاعتماد يعطيها رقمها ويرحّل قيدها. الرصيد المفتوح يساوي `total − paid_amount − returned_total`. الحالة `cancelled` تعني أنها أُرجعت كلها |
| سند | `vouchers.status` | الترحيل يعطيه رقمه ويرحّل قيده. السند العاكس يشير إلى الأصل في `reversal_of_id`، ويرفع `released_amount` في توزيعاته فتُعاد حسبة الفاتورة |
| شيك وارد | `cheques.status` | الاستلام قيده قيد سند القبض. الإيداع والتحصيل والارتجاع لكل منها قيد خاص وصف في `cheque_events`. ارتجاع الشيك يعيد حسبة المدفوع من الفاتورة |
| شيك صادر | `cheques.status` | حالاته `issued` و `cleared` و `returned`، وأحداثه بالأسماء نفسها |
| فترة | `periods.status` | الفترات تُقفل بالترتيب. لا تُفتح من جديد إلا آخر فترة مقفلة في سنة مفتوحة |
| سنة مالية | `fiscal_years.status` | تُغلق حين تُقفل كل فتراتها ويتوازن ميزان المراجعة. قيد إغلاقها ينقل الإيرادات والمصروفات إلى `retained_earnings` |
| اشتراك | `subscriptions.status` | التسجيل ينشئ اشتراكاً تجريبياً على الباقة الافتراضية. المنتهي والموقوف يجعلان الشركة للقراءة فقط، والرد `423`. التجديد يضيف صفاً ويبقي القديم |

حالة الشركة نفسها عمود آخر: `tenants.status` قيمته `active` أو `suspended`. الموقوفة هنا حظرها مالك المنصة حظراً كاملاً، فلا يدخلها أحد. وهذا غير الاشتراك الموقوف.

## 7. نقاط للمالك

ما لم تُجب عنه الملفات الثلاثة. أخذتُ في كل نقطة القراءة الأسلم، ولم أخترع شيئاً.

1. **الشاشات مذكورة بمجموعاتها لا بمفرداتها.** الخطة تعطي عدد كل مجموعة وأسماء أنواع الشاشات، ولا تعدّ الـ 56 شاشة واحدة واحدة. الرموز الوحيدة المذكورة هي الشاشات الخمس النمط. القائمة الكاملة تُكتب في `docs/screens/` في الخطوة `ST-03`.
2. **أي شاشة في أي حزمة.** الخطة تعطي عدد شاشات كل حزمة فقط، فالجدول هنا يذكر العدد ولا يسمّي الشاشات.
3. **أي جدول في أي وحدة كود.** الخطة تصف كل وحدة بكلمات عامة، ولا توزّع الجداول الثلاثين على الوحدات الخمس. جداول مثل `branches` و `document_sequences` و `attachments` و `taxes` و `cash_accounts` لم تُنسب صراحة. ومحتوى وحدة `Reports` غير مفصّل.
4. **القيد التلقائي لفاتورة المبيعات.** المصادر تسمّي الحسابات التي يمسّها القيد: حساب ذمم العميل، وحساب كل سطر، وحساب ضريبة المبيعات. أما القيد نفسه، مدينه ودائنه، فمكانه `docs/rules.md` الذي لم يُكتب بعد. لذلك لا يذكر المخطط سطور القيد.
5. **تسجيل الاعتماد في سجل التدقيق.** المصادر تقول إن كل تغيير حالة يُسجَّل، ولا تقول هل يُكتب السجل داخل معاملة الاعتماد نفسها أم بعدها.
6. **مكان فحص الاشتراك المنتهي.** الرد `423` محدد، لكن الطبقة التي تفحصه غير محددة، فلم يُرسم في مسار الطلب.
7. **انتقالات الفاتورة غير المذكورة.** الخطة ترسم سلسلة واحدة: مسودة، معتمدة، مسدَّدة جزئياً، مسدَّدة، أو ملغاة بمرتجع. لا تقول هل تنتقل المعتمدة إلى مسدَّدة مباشرة بسند واحد، ولا من أي حالة يصح المرتجع الكامل، ولا إلى أي حالة تعود الفاتورة حين يُعكس سندها أو يرتجع شيكها. قاعدة البيانات تقول فقط إن الحالة تُعاد حسبتها.
8. **مسار الشيك الصادر.** قاعدة البيانات تعطي حالاته الثلاث، والخطة ترسم مسار الشيك الوارد وحده. لذلك لا مخطط للشيك الصادر هنا. وكذلك لا تقول المصادر هل يُودَع الشيك المرتجع من جديد.
9. **انتقالات الاشتراك.** الخطة تعطي السلسلة: تجريبي، نشط، منتهٍ، موقوف، ولا تسمّي ما يسبّب كل انتقال، ولا طريق العودة من موقوف إلى نشط بعد الدفع. فالأسهم في المخطط بلا تسمية.
10. **فتح سنة مغلقة.** المصادر تذكر فتح آخر فترة مقفلة، ولا تذكر إعادة فتح سنة مالية بعد إغلاقها.
11. **صلاحيات مدخل البيانات.** الاصطلاحات تمنحه اعتماد الفواتير وترحيل السندات، وتقول إن هذه القراءة تنتظر تأكيدك في `ST-02`.
12. **مصطلحات عربية خارج المسرد.** المسرد `C9` لا يحوي أسماء الأدوار ولا بعض الحالات. استعملتُ: مالك، محاسب، مدخل بيانات، مشاهد، مالك المنصة؛ مسدَّدة جزئياً، مسدَّدة، ملغاة؛ مفتوحة؛ تجريبي، نشط، منتهٍ، موقوف. وسمّيتُ حالة السنة المالية «مغلقة» حتى لا تختلط بـ «مقفلة» التي خصّها المسرد بالفترة. إن أردت غيرها فلتُضف إلى المسرد أولاً.
13. **تداخل الأسبوع الخامس.** `PK-04` مدتها أسبوع ونصف وتنتهي في منتصف الأسبوع الخامس، وفيه تبدأ `PK-05`. التقويم المرسوم يتبع جدول الخطة: الأسابيع 4–5 ثم 5–7.
14. **مهام الطوابير.** الخطة تختار Redis وطوابير Laravel للعمل في الخلفية، وتذكر الفحص المحاسبي الليلي، ولا تعدّد المهام التي تُرسل إلى الطابور.
