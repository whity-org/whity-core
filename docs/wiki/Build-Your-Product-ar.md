<div dir="rtl" lang="ar">

# ابنِ منتجك على Whity

[English](Build-Your-Product.md)

يتولّى Whity تسجيل الدخول والأشخاص والأدوار والملفات والإشعارات والإعدادات والتطبيق الذي يجمعها. أما أنت فتكتب ما يميّز منتجك، في مستودع (repository) واحد، وتضع عليه علامتك. ولا تحتاج إلى نسخة من شيفرة Whity.

تحتاج إلى [Docker](https://docs.docker.com/get-docker/) مفتوحًا ويعمل، وإلى [Node.js](https://nodejs.org/en/download) بالإصدار 22.18 أو أحدث. ولا يلزمك تثبيت PHP، مع أن شيفرة الـ API تُكتب به، والشاشات تُكتب بـ React.

تصل بك الخطوات من 1 إلى 3 إلى أول تعديل لك في نحو 10 دقائق، معظمها تنزيل واحد.

ستتكرر معك ثلاث كلمات:

- **الإضافة (plugin):** الجزء الذي تكتبه أنت. تضيف إلى Whity جداول وواجهة API وشاشات.
- **الهوية البصرية (skin):** علامتك: الألوان والخطوط والشعار والكلمات.
- **مساحة العمل (workspace):** المكان الخاص بكل عميل.

## 1. أنشئه

<div dir="ltr">

```bash
npm install -g @whity/cli
whity new Learnco --record Course
cd learnco
```

</div>

يثبّت السطر الأول الأمر `whity`، وتحتاج إليه مرة واحدة فقط. ويحمل المجلد اسم المنتج بحروف صغيرة.

الخيار <code dir="ltr">--record</code> هو اسم الشيء الذي يحفظه منتجك. ومنه تأتي أسماء الجدول والـ API والشاشة وبند القائمة في المثال، فلا يبقى شيء تعيد تسميته لاحقًا. وإن لم تكتبه سألك الأمر عنه. أما الاسم العربي في القائمة فكلمة عامة هي «العناصر»، وتغيّرها في الخطوة 3.

ينتج عن ذلك إضافة فيها جدول وثلاثة مسارات API وشاشة، وهوية بصرية، والملف `product.json`، وبيانات تجريبية، واختبارات، وملفات تشغّل الفحوص على GitHub. وكلها لك، غيّر فيها ما تشاء.

## 2. شغّله

<div dir="ltr">

```bash
whity dev
```

</div>

يشغّل هذا الأمر Whity حقيقيًا على حاسوبك: التطبيق ومهامه في الخلفية وقاعدة بيانات Postgres من الإصدار الرسمي، وتطبيق الويب مع أدوات بنائه. ثم ينشئ الجداول، ويضيف ما في `sample-data.json`، ويعرض العنوان وبيانات الدخول. تستغرق المرة الأولى من 3 إلى 10 دقائق، معظمها تنزيل واحد، وما بعدها أقل من دقيقة. ثم يمكنك كتابة أوامر أخرى، ويبقى المنتج يعمل.

افتح العنوان (وهو `http://localhost:3200` لأول منتج لك) وسجّل الدخول بالبريد وكلمة المرور المعروضين. تصل مباشرة إلى شاشتك أنت، وفيها ثلاثة سجلات تجريبية. هذا Whity كامل مع خادم ويب للتطوير، فأوقفه حين لا تستخدمه.

| الأمر | ما يفعله |
|---|---|
| `whity dev` | يشغّله، أو يحدّثه إن كان يعمل (جداول أو مكتبات جديدة) |
| `whity dev --logs` | يعرض السجلات أولًا بأول |
| `whity dev --stop` | يوقفه وتبقى البيانات |
| `whity dev --reset` | يحذف البيانات ويبدأ من جديد |

لكل منتج نسخته المستقلة على Docker وبياناته ومنفذه، فيمكنك تشغيل أكثر من منتج معًا. وكلمات المرور هذه لحاسوبك وحده، فالمنفذ غير مفتوح لغيره.

## 3. عدّله

جرّب الآن: افتح `plugin/LearncoPlugin.php`، وابحث عن <code dir="ltr">'en' =&gt; 'Courses'</code>، واجعلها <code dir="ltr">'en' =&gt; 'Our courses'</code>، ثم احفظ الملف وأعد تحميل الصفحة. يظهر الاسم الجديد في القائمة. وبجانبه الاسم العربي بعد <code dir="ltr">'ar' =&gt;</code>.

كل ما تحفظه يظهر بعد إعادة تحميل الصفحة، دون إعادة تشغيل:

| لتغيير | عدّل |
|---|---|
| الاسم والصفحة الرئيسية وبنود القائمة المخفية وأي إعداد | [`product.json`](Product-File.md) |
| علامتك: الألوان والخطوط والشعار والقائمة وصفحة الدخول والكلمات | <code dir="ltr">plugin/skin/</code> ([ضع علامتك على منتجك](Brand-Your-Product.md)) |
| شاشة | <code dir="ltr">plugin/web/screens/</code> ([شاشات الويب](Plugin-Web-Extensions.md)) |
| ما يفعله الـ API | <code dir="ltr">plugin/Api/</code> |
| المسارات والصلاحيات وبنود القائمة | `plugin/<Name>Plugin.php` ([كيف تعمل الإضافة](Plugin-Development-ar.md)) |

**لإضافة جدول:** أضف صنفًا (class) إلى <code dir="ltr">plugin/Migrations/</code>، واذكره في <code dir="ltr">getMigrations()</code>، واذكر الجدول في <code dir="ltr">getTables()</code>، ثم شغّل `whity dev` من جديد. واجعل فيه عمود `tenant_id`، فبيانات كل مساحات العمل في قاعدة واحدة، و`WorkspaceTables` هو ما يُبقي كل مساحة عند صفوفها.

**لإضافة شاشة ثانية:** أضف بندًا إلى <code dir="ltr">getFrontendFeatures()</code>، وأضف المكوّن بالمعرّف نفسه في `plugin/web/whity-web-extension.tsx`.

**لإضافة مكتبة npm:** ضعها في `plugin/web/package.json` مع ملفه `package-lock.json`. ولا تضع فيه React ولا Next ولا <code dir="ltr">@whity/&#42;</code>، فهي من Whity نفسه. ثم أوقف `whity dev` وشغّله من جديد.

## 4. اختبره

إن لم يكن PHP على حاسوبك، فشغّل الاختبارات داخل Docker (على Windows، في Git Bash، وضع `MSYS_NO_PATHCONV=1` قبل الأمر):

<div dir="ltr">

```bash
docker run --rm -v "$PWD:/app" composer:2 sh -c "composer install && composer test"
```

</div>

وإن كان لديك PHP وComposer، فالأمران `composer install` ثم `composer test`. ينتهي الاختبار بكلمة `OK`.

ومن بين الاختبارات فحص من Whity نفسه يتأكد من أن لا جدول ولا استعلام يصل إلى صفوف مساحة عمل أخرى. وتعمل الاختبارات نفسها على GitHub مع كل طلب دمج (pull request).

## 5. افحصه

<div dir="ltr">

```bash
whity check
```

</div>

يبني هذا الأمر الصورتين (images) اللتين يُنشر بهما منتجك، على الإصدار المذكور في `product.json`: صورة التطبيق وفيها إضافتك و`product.json`، وصورة الويب وفيها شاشاتك بعد فحص أنواعها وبنائها. ثم يحمّل الإضافة في صورة التطبيق، ويذكر لك كل ما سيرفضه ذلك الإصدار أو يتجاهله دون تنبيه: بندًا في القائمة، أو هوية بصرية، أو إعدادًا، أو جدولًا ناقصًا. يحتاج إلى [Git](https://git-scm.com/downloads)، ويستغرق بناء صورة الويب من 5 إلى 15 دقيقة. وينتهي حين يقول `It fits Whity`.

ولتسأل السؤال نفسه عن إصدار آخر اكتب `whity check --whity v0.2.41`، ومع <code dir="ltr">--save</code> ينقل المنتج إليه إن نجح الفحص. لا يشغّل هذا الأمر اختباراتك ولا قاعدة بيانات، فتلك مهمة `composer test` و`whity dev`.

## 6. انشره

يبني GitHub الصورتين عنك، فيحتاج المنتج إلى مستودع هناك. أنشئ مستودعًا فارغًا على GitHub، ثم نفّذ هذه الأوامر داخل مجلد المنتج، وضع عنوانك مكان هذا العنوان:

<div dir="ltr">

```bash
git init -b main
git add .
git commit -m "First version"
git remote add origin https://github.com/acme/learnco.git
git push -u origin main
```

</div>

في بقية هذه الخطوة، `acme/learnco` مثال على حسابك ومستودعك.

يشغّل <code dir="ltr">.github/workflows/images.yml</code> الفحص مع كل طلب دمج. وعلى الفرع `main` ومع وسوم مثل `v1.2.0` يرفع الصورتين أيضًا إلى حزم مستودعك: <code dir="ltr">ghcr.io/&lt;owner&gt;/&lt;repo&gt;</code> و`ghcr.io/<owner>/<repo>/web`، موسومتين برقم الإيداع (commit) ومعه `latest` أو وسم الإصدار. ولإصدار نسخة:

<div dir="ltr">

```bash
git tag v1.2.0
git push origin v1.2.0
```

</div>

ولتشغيلهما على خادم، [ثبّت Whity](Whity-CLI-ar.md) بالإصدار المذكور في `product.json`، وضع هذا الملف `docker-compose.override.yml` بجانب الملف `docker-compose.yml` في مجلد Whity على الخادم:

<div dir="ltr">

```yaml
x-product: &product
  image: ghcr.io/acme/learnco:v1.2.0
services:
  frankenphp: *product
  queue-worker: *product
  events-relay: *product
  scheduler: *product
  health-watch: *product
  web:
    image: ghcr.io/acme/learnco/web:v1.2.0
```

</div>

يجعل GitHub الحزم الجديدة خاصة. لذلك سجّل دخول Docker على الخادم أولًا بالأمر `docker login ghcr.io`: اسمك في GitHub، و[رمز وصول](https://docs.github.com/en/packages/working-with-a-github-packages-registry/working-with-the-container-registry#authenticating-to-the-container-registry) (token) يحق له قراءة الحزم. أو اجعل الحزمتين عامتين على GitHub.

ثم أنشئ جداول منتجك وشغّله، من المجلد نفسه:

<div dir="ltr">

```bash
docker compose pull
docker compose run --rm frankenphp php bin/whity-cli migrate run
docker compose up -d
```

</div>

في المرة الأولى، سجّل الدخول و[أنشئ مساحة عمل لمن سيستخدمون منتجك](Whity-CLI-ar.md#بعد-تسجيل-الدخول) (الخطوة 3 هناك)، ثم افتح شاشتك فيها. أما مساحة العمل System التي تبدأ فيها فهي لإدارة Whity وحدها، ولا يستطيع منتجك أن يحفظ فيها سجلات.

نفّذ الأوامر الثلاثة من جديد كلما غيّرت الإصدار. ومن دون السطر الثاني تفتح شاشاتك، لكن الجداول التي تعتمد عليها غير موجودة.

أما <code dir="ltr">.github/workflows/whity-update.yml</code> فيبحث كل يوم عن إصدار أحدث من Whity. إن نجح المنتج في الفحص والاختبارات عليه، فتح طلب دمج ينقل المنتج إليه، وإن لم ينجح، فشل التشغيل وذكر السبب. ولكي يعمل، فعّل في GitHub الخيار **Settings › Actions › General › Allow GitHub Actions to create and approve pull requests**.

يستدعي الملفان ملفات محفوظة في مستودع Whity عند الوسم `product-v1`، ويحتاجان إلى Whity 0.2.41 أو أحدث. ولا ينتقل هذا الوسم إلا مع إصدار جديد من Whity، فيصلك الإصلاح دون أن تعدّل شيئًا. وإن أردت أن تقرّر كل تغيير بنفسك، فضع رقم إيداع كاملًا من whity-core مكان `product-v1`، ويأتي الأمر `whity` الذي يشغّلانه من الإيداع نفسه دائمًا:

<div dir="ltr">

```yaml
uses: whity-org/whity-core/.github/workflows/product-images.yml@<40-character commit>
```

</div>

وهذا ما يحق لهما في مستودعك: الفحص يقرأ فقط. ومهمة الرفع تكتب في الحزم. والمهمة التي تفتح طلب التحديث تكتب في المستودع، ولا تشغّل شيئًا من شيفرتك.

وإن كانت مكتبة شاشاتك في مستودع حزم npm خاص (private registry)، فهي تحتاج إلى رمز وصول: ضعه في `PLUGIN_NPM_TOKEN` للأمر `whity check`، ومرّره إلى الملفين سرًّا (secret) باسم `plugin_npm_token`.

## ما يجدر بك معرفته

- يحدّد `product.json` القيم الافتراضية. وما يحفظه المسؤول في «الإعدادات» هو الذي يسري، ولا يمحوه أي تحديث. ويحتاج هذا الملف إلى Whity 0.2.41 أو أحدث، والإصدارات الأقدم تتجاهله.
- القيمة <code dir="ltr">"whity"</code> في `product.json` هي الإصدار الذي تبني عليه. وللانتقال إلى إصدار أحدث، شغّل `whity check --whity <release> --save`، ثم `composer update`، ثم `whity dev`.
- المنتج المبني على Whity 0.2.40 أو أقدم له ملف `plugin/themes/brand.json` بدلًا من الهوية البصرية، لأن تلك الإصدارات لا تعرفها. ولنقله، انظر [ضع علامتك على منتجك](Brand-Your-Product.md).
- تحويل المستندات إلى PDF يحتاج إلى خدمة الطباعة في Whity، ولا يشغّلها `whity dev`.
- الأمر <code dir="ltr">whity dev --core &lt;path&gt;</code> يعمل على نسخة من شيفرة Whity بدلًا من إصدار منشور، وهو لمن يعمل على Whity نفسه.

الصفحات الأخرى التي تشير إليها هذه الصفحة بالإنجليزية، ما عدا [تثبيت Whity](Whity-CLI-ar.md) و[كيف تعمل الإضافة](Plugin-Development-ar.md).

</div>
