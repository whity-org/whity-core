<div dir="rtl" lang="ar">

# كيف تكتب إضافة لـ Whity

[English](Plugin-Development.md)

هذا درس عملي تبني فيه إضافة (plugin) كاملة خطوة بخطوة. في نهايته تكون لديك إضافة اسمها `HelloWorld`، وهي:

- تجيب كل من سجّل الدخول على العنوان `GET /api/hello`،
- وتجيب المسؤولين وحدهم على العنوان `GET /api/hello/admin`،
- وتعلن صلاحيات بالصيغة المطلوبة `resource:action`،
- وتشغّل شيفرتك **قبل إنشاء أي مستخدم**، عبر الحدث `user.creating`،
- وتنشئ جدولًا في قاعدة البيانات.

**تريد أن تصنع منتجك الخاص؟ ابدأ من [ابنِ منتجك على Whity](Build-Your-Product-ar.md).** يكتب لك `whity new` إضافة تعمل، فيها جدول وواجهة API وشاشة واختبارات، ويشغّلها `whity dev` دون نسخة من شيفرة Whity. أما هذا الدرس فيشرح الأجزاء من الداخل، على نسخة من whity-core شغّلتها كما في [README](../../README.md#quick-start) (بالإنجليزية).

الإضافة المكتملة موجودة في [<code dir="ltr">plugins/HelloWorld/</code>](../../plugins/HelloWorld)، واختبارها في [`tests/Plugins/HelloWorldPluginTest.php`](../../tests/Plugins/HelloWorldPluginTest.php). ويمكنك نسخ كل مثال أدناه ولصقه كما هو.

**الخطوات من 1 إلى 7 هي الدرس.** تنشئ فيها ثلاثة ملفات، وترى الإضافة تجيب في الخطوة 5. وما بعدها مرجع تعود إليه عند الحاجة، وهو في [الصفحة الإنجليزية](Plugin-Development.md)، وتجد [قائمة به](#للرجوع-إليه-عند-الحاجة) في آخر هذه الصفحة. نفّذ كل الأوامر داخل المجلد `whity-core`، وعلى Windows في Git Bash. النسخة التي لديك فيها الإضافة المكتملة، فانقلها أولًا من مكانها. وفي نهاية الخطوة 7 تعيدها:

<div dir="ltr">

```bash
mv plugins/HelloWorld ../HelloWorld-finished
```

</div>

---

## كيف تعمل الإضافات، في دقيقة

الإضافة صنف (class) في PHP ينفّذ الواجهة [`Whity\Sdk\PluginInterface`](../../sdk/src/PluginInterface.php). وهذه الواجهة من حزمة مستقلة اسمها [`whity/plugin-sdk`](../../sdk/README.md). تعتمد الإضافة على هذه الحزمة وحدها، لا على whity-core، ولذلك تعمل في أي تطبيق مبني على Whity.

عند التشغيل يبحث [`PluginLoader`](../../src/Core/PluginLoader.php) في المجلد <code dir="ltr">plugins/</code> عن كل صنف ينفّذ الواجهة، وينشئ منه كائنًا، ويسجّل ما يقدّمه:

- **المسارات (routes)** في `Router`،
- **الصلاحيات (permissions)** في `PermissionRegistry`،
- **الخطافات (hooks)**، وهي دوال لك يستدعيها Whity حين يحدث شيء، في `HookManager`،
- **الترحيلات (migrations)**، وهي تغييراتك على جداول قاعدة البيانات، لدى الأداة التي تنفّذها.

**لا توجد خطوة تسجيل يدوية:** يكفي أن تضع الإضافة في <code dir="ltr">plugins/</code> ليجدها Whity.

ويمكن للإضافة أن تنفّذ أيضًا [`PluginRequirementsInterface`](../../sdk/src/PluginRequirementsInterface.php) لتقول أي إصدار من الـ SDK ومن Whity تحتاج إليه، وأي إضافات أخرى. إن لم يتحقق ذلك فلن تُحمَّل، ويظهر السبب في `GET /api/plugins`.

**انتبه للعلامة <code dir="ltr">^</code> قبل الإصدار 1.0:** <code dir="ltr">^0.2</code> تعني <code dir="ltr">&gt;=0.2.0 &lt;0.3.0</code>، لا «0.2 أو أحدث». فإن أردت الثانية، فاكتب <code dir="ltr">'&gt;=0.2 &lt;1.0'</code>.

والواجهة صغيرة. هذه هي الدوال التي عليك كتابتها، بصيغتها الدقيقة:

<div dir="ltr">

```php
public function getName(): string;
public function getVersion(): string;
public function getRoutes(): array;
public function getPermissions(): array;
public function getHooks(): array;
public function getMigrations(): array;
```

</div>

---

## الخطوة 1: أنشئ المجلد

توضع الإضافات في <code dir="ltr">plugins/</code>، بأحد شكلين:

1. **ملف واحد** مثل `plugins/ExamplePlugin.php`، ومساحة أسمائه (namespace) هي <code dir="ltr">Whity&#92;Plugins&#92;</code>.
2. **مجلد** مثل <code dir="ltr">plugins/HelloWorld/</code>، و**اسم المجلد هو بداية مساحة الأسماء**. فالملف `plugins/HelloWorld/HelloWorldPlugin.php` فيه الصنف `HelloWorld\HelloWorldPlugin`، والملف `plugins/HelloWorld/Migrations/Foo.php` فيه الصنف `HelloWorld\Migrations\Foo`.

نستخدم هنا المجلد، لأن الإضافات الحقيقية تحتاج عادةً إلى أكثر من ملف. أنشئ المجلدين:

<div dir="ltr">

```bash
mkdir -p plugins/HelloWorld/Migrations
```

</div>

وتضع فيهما الخطوات التالية ملفين:

- `HelloWorldPlugin.php`: الإضافة نفسها.
- `Migrations/CreateHelloGreetingsTable.php`: الجدول.

> **قاعدة الأسماء.** يأخذ Whity مساحة الأسماء من اسم المجلد. فيجب أن يبدأ كل صنف داخل <code dir="ltr">plugins/HelloWorld/</code> بـ <code dir="ltr">HelloWorld&#92;</code>، وإلا فلن يجده.

---

## الخطوة 2: اكتب الإضافة

أنشئ الملف `plugins/HelloWorld/HelloWorldPlugin.php`. يذكر هذا الملف ترحيلًا تضيفه في الخطوة 5، فلن تُحمَّل الإضافة قبلها:

<div dir="ltr">

```php
<?php

declare(strict_types=1);

namespace HelloWorld;

use HelloWorld\Migrations\CreateHelloGreetingsTable;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;
use Whity\Sdk\PluginInterface;

final class HelloWorldPlugin implements PluginInterface
{
    public function getName(): string
    {
        return 'HelloWorld';
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getRoutes(): array
    {
        return [
            [
                'method' => 'GET',
                'path' => '/api/hello',
                'handler' => [$this, 'hello'],
                'requiredRole' => null,
            ],
            [
                'method' => 'GET',
                'path' => '/api/hello/admin',
                'handler' => [$this, 'adminHello'],
                'requiredRole' => 'admin',
            ],
        ];
    }

    public function getPermissions(): array
    {
        return [
            'hello:view',
            'hello:manage',
        ];
    }

    public function getHooks(): array
    {
        return [
            Events::USER_CREATING => [
                'callback' => [$this, 'onUserCreating'],
                'priority' => 10,
            ],
        ];
    }

    public function getMigrations(): array
    {
        return [
            CreateHelloGreetingsTable::class,
        ];
    }

    public function hello(Request $request): Response
    {
        return Response::json([
            'message' => 'Hello, World!',
            'plugin' => $this->getName(),
            'version' => $this->getVersion(),
        ]);
    }

    public function adminHello(Request $request): Response
    {
        return Response::json([
            'message' => 'Hello, administrator!',
            'plugin' => $this->getName(),
        ]);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function onUserCreating(array $data, array $context): array
    {
        if (isset($data['email']) && is_string($data['email'])) {
            $data['email'] = strtolower(trim($data['email']));
        }

        $data['hello_world_greeted'] = true;

        return $data;
    }
}
```

</div>

### المسارات

تعيد <code dir="ltr">getRoutes()</code> قائمة، ولكل مسار فيها:

| المفتاح | النوع | ما هو |
|---|---|---|
| `method` | `string` | طريقة HTTP، مثل `GET` أو `POST`. |
| `path` | `string` | العنوان **من دون** رقم إصدار الـ API، مثل <code dir="ltr">/api/hello</code>، ويجيب على <code dir="ltr">/api/v1/hello</code>. |
| `handler` | `callable` | الدالة التي تجيب: `function(Request $request): Response`. ويصلح لها <code dir="ltr">[$this, 'method']</code>. |
| `requiredRole` | <code dir="ltr">?string</code> | اختياري. `null` لكل من سجّل الدخول إلى مساحة عمل، و<code dir="ltr">'admin'</code> لدور المسؤول وحده. |

تستقبل الدالة [`Request`](../../src/Core/Request.php) و**يجب أن تعيد** [`Response`](../../src/Core/Response.php). استخدم <code dir="ltr">Response::json($data)</code> للبيانات و<code dir="ltr">Response::error($message, $status)</code> للأخطاء. وإن رمت الدالة استثناءً أو أعادت شيئًا آخر، حوّله Whity إلى خطأ `500`، ولا يتوقف Whity ولا الإضافات الأخرى.

#### العنوان الذي تكتبه ليس العنوان الذي تستدعيه

يضيف Whity رقم إصدار الـ API بعد الجزء الأول من عنوانك:

| ما تكتبه في <code dir="ltr">getRoutes()</code> | ما تستدعيه |
|---|---|
| <code dir="ltr">/api/hello</code> | <code dir="ltr">/api/v1/hello</code> |
| <code dir="ltr">/api/acme/health</code> | <code dir="ltr">/api/v1/acme/health</code> |
| <code dir="ltr">/api/acme/items/{id}</code> | <code dir="ltr">/api/v1/acme/items/{id}</code> |

فاكتب العناوين **من دون** <code dir="ltr">/v1</code>. وإن كتبت <code dir="ltr">/api/v1/acme/health</code> بنفسك صار العنوان <code dir="ltr">/api/v1/v1/acme/health</code>.

**كيف تعرف أنك وقعت في هذا؟** تستدعي العنوان الذي كتبته، فيأتيك `404`، فتظن أن الإضافة لم تُحمَّل. قبل أن تبحث عن السبب افتح `GET /api/v1/plugins`: إن كانت إضافتك في القائمة فقد حُمِّلت، وكل ما في الأمر أن العنوان ينقصه <code dir="ltr">/v1</code>.

### من المتصل، وفي أي مساحة عمل

يخبرك الطلب بمن أرسله، سواء كان شخصًا أو مساعدًا (agent) أو Whity نفسه:

<div dir="ltr">

```php
$workspace = $request->getWorkspaceId(); // null when there is none
$language  = $request->getLanguage();    // 'ar', or 'en' by default
if ($request->isAgent()) {               // or getActorKind(): person, agent, system
    return Response::error('A person has to do this.', 403);
}
```

</div>

خذ مساحة العمل من <code dir="ltr">getWorkspaceId()</code>، لا من رقم في العنوان أو في محتوى الطلب. وفي نموذج عام لا يكون أحد قد سجّل الدخول، فتعيد <code dir="ltr">getActorKind()</code> القيمة `null`. عامل ذلك على أنه زائر مجهول، لا على أنه Whity نفسه.

### الصلاحيات

تعيد <code dir="ltr">getPermissions()</code> أسماء الصلاحيات، بالصيغة `resource:action`: الشيء، ثم نقطتان، ثم الفعل. وإضافتنا تعلن اثنتين:

<div dir="ltr">

```php
'hello:view'    // resource "hello", action "view"
'hello:manage'  // resource "hello", action "manage"
```

</div>

> **لا تستخدم النقطة** (`hello.view`)، فهي صيغة قديمة.

بعد ذلك يمنح المسؤول هذه الصلاحيات للأدوار. انظر [PERMISSION_SYSTEM.md](./PERMISSION_SYSTEM.md) (بالإنجليزية).

---

## الخطوة 3: كيف يجد Whity إضافتك

لا شيء تفعله في هذه الخطوة، فهي تشرح ما يفعله Whity بملفك. عند التشغيل:

1. يربط كل مجلد في <code dir="ltr">plugins/</code> بمساحة أسماء تحمل اسمه، دون أي تعديل في `composer.json`.
2. يقرأ ملفات PHP فيه، ويُبقي الأصناف التي تنفّذ `PluginInterface`، ويتجاوز غيرها مع تنبيه في السجل.
3. ينشئ الإضافة ويسجّل مساراتها وصلاحياتها وخطافاتها.

**وأثناء التطوير** يلاحظ Whity تغيّر ملفات الإضافة: ينهي الطلب الجاري بالشيفرة القديمة، ثم يبدأ بالجديدة. أما خارج التطوير فلا تعمل شيفرة تغيّرت على القرص إلا بعد إعادة التشغيل.

---

## الخطوة 4: شغّل شيفرتك قبل إنشاء مستخدم

الملف الذي كتبته في الخطوة 2 فيه هذا الخطاف، وهذه الخطوة تشرحه فقط. **الخطاف (hook)** دالة لك يستدعيها Whity حين يحدث شيء. وقبل إضافة أي مستخدم يطلق Whity الحدث `user.creating`.

هذا الحدث **للقراءة فقط**. تصل إلى دالتك القيمتان `email` و`role_id`، ويتجاهل Whity ما تعيده، فلا تستطيع الإضافة تغيير بريد المستخدم الجديد ولا دوره. لذلك لا أثر لتعديل البريد في مثالنا، فهو يريك شكل الدالة فقط. وإن أردت منع الإنشاء، فارمِ `Whity\Sdk\Hooks\HookVetoException`: لا يُحفظ شيء، ويحصل صاحب الطلب على `409` مع السبب. ولا تظهر كلمة المرور في أي خطاف.

تذكّر عند كتابة أي خطاف:

- **الصيغة** هي `function(array $data, array $context): array`، وفي <code dir="ltr">$context</code> القيمتان `tenant_id` و`timestamp`.
- **أعد المصفوفة دائمًا.**
- **الأولوية (`priority`)** ترتّب الدوال على الحدث نفسه: الرقم الأصغر أولًا، والقيمة المعتادة `10`.
- **القيم بسيطة:** نصوص وأرقام وقيم منطقية، لا كائنات.

> قائمة الأحداث كلها في [HOOK_SYSTEM.md](./HOOK_SYSTEM.md#events-fired-by-the-core) (بالإنجليزية). ولا تشترك في حدث ليس فيها، فلن تُستدعى دالتك أبدًا.

---

## الخطوة 5: أنشئ الجدول

**الترحيل (migration)** صنف صغير ينشئ جدولًا في قاعدة البيانات أو يغيّره. وفيه دالتان: <code dir="ltr">up()</code> تنفّذ التغيير، و<code dir="ltr">down()</code> تتراجع عنه.

أنشئ الملف `plugins/HelloWorld/Migrations/CreateHelloGreetingsTable.php`:

<div dir="ltr">

```php
<?php

declare(strict_types=1);

namespace HelloWorld\Migrations;

use Whity\Sdk\MigrationInterface;

final class CreateHelloGreetingsTable implements MigrationInterface
{
    public function up(\PDO $pdo): void
    {
        $pdo->exec('
            CREATE TABLE IF NOT EXISTS hello_greetings (
                id SERIAL PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                message VARCHAR(255) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT NOW()
            )
        ');

        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_hello_greetings_tenant_id ON hello_greetings(tenant_id)'
        );
    }

    public function down(\PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS hello_greetings');
    }
}
```

</div>

اكتب `IF NOT EXISTS` و`IF EXISTS` دائمًا، حتى يمكن تنفيذ الترحيل أكثر من مرة بأمان. وضع في كل جدول لبيانات العملاء عمود `tenant_id`.

### شاهده يعمل

أعد تشغيل Whity ليحمّل الإضافة الجديدة، وانتظر حتى يجيب من جديد، ثم نفّذ الترحيل:

<div dir="ltr">

```bash
docker compose restart frankenphp
docker compose up -d --wait frankenphp
docker compose exec -T frankenphp php public/index.php migrate run
```

</div>

سجّل الدخول بحساب المسؤول التجريبي واستدعِ عنوانك. لاحظ <code dir="ltr">/v1</code> فيه:

<div dir="ltr">

```bash
curl -c cookies.txt -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json' -d '{"email":"admin@example.com","password":"admin123"}' http://localhost:8000/api/v1/login
curl -b cookies.txt http://localhost:8000/api/v1/hello
```

</div>

يجيب <code dir="ltr">Hello, World!</code>. ومن دون ملف `cookies.txt` يجيب `401`، لأن مسارات الإضافات لمن سجّل الدخول، إلا إذا أعلنت المسار عامًا.

---

## الخطوة 6: اختبر الإضافة

الملف [`tests/Plugins/HelloWorldPluginTest.php`](../../tests/Plugins/HelloWorldPluginTest.php) يختبر الإضافة المكتملة، وهي تفعل أكثر من إضافتك. ضع مكان ما فيه هذا الاختبار الأقصر:

<div dir="ltr">

```php
<?php

declare(strict_types=1);

namespace Tests\Plugins;

use HelloWorld\HelloWorldPlugin;
use PHPUnit\Framework\TestCase;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;
use Whity\Sdk\Http\Request;
use Whity\Sdk\PluginInterface;

require_once dirname(__DIR__, 2) . '/plugins/HelloWorld/HelloWorldPlugin.php';

final class HelloWorldPluginTest extends TestCase
{
    public function testImplementsInterfaceAndExposesPublicRoute(): void
    {
        $plugin = new HelloWorldPlugin();
        $this->assertInstanceOf(PluginInterface::class, $plugin);

        $routes = $plugin->getRoutes();
        $this->assertSame('GET', $routes[0]['method']);
        $this->assertSame('/api/hello', $routes[0]['path']);
    }

    public function testUserCreatingHookNormalisesEmail(): void
    {
        $result = (new HelloWorldPlugin())->onUserCreating(
            ['email' => '  Alice@Example.COM ', 'password' => 'secret', 'role_id' => 2],
            ['tenant_id' => 1, 'timestamp' => time()]
        );

        $this->assertSame('alice@example.com', $result['email']);
        $this->assertTrue($result['hello_world_greeted']);
    }

    public function testLoaderDiscoversPluginAndRegistersRoute(): void
    {
        // Point the loader at the real plugins/ dir; assert only on HelloWorld
        // so the test tolerates other plugins being present.
        $loader = new PluginLoader(
            dirname(__DIR__, 2) . '/plugins',
            $router = new Router(''), // no /v1, so the paths are the ones you declared
            $permissions = new PermissionRegistry(),
            $hooks = new HookManager()
        );
        $loader->load();

        $this->assertNotNull($router->match(new Request('GET', '/api/hello')));
        $this->assertTrue($permissions->exists('hello:view'));
        $this->assertNotEmpty($hooks->getListeners('user.creating'));
    }
}
```

</div>

شغّله داخل Docker، دون PHP على حاسوبك (على Windows، في Git Bash، ضع `MSYS_NO_PATHCONV=1` قبل الأمر):

<div dir="ltr">

```bash
docker run --rm -v "$PWD:/app" -w /app php:8.4-cli php vendor/bin/phpunit tests/Plugins/HelloWorldPluginTest.php
```

</div>

ينتهي بكلمة `OK`. ومن دون اسم الملف يشغّل الأمر كل اختبارات Whity، وبعضها يحتاج إلى الإضافة المكتملة.

ثم افحص الشيفرة بأداة PHPStan، التي تكتشف الأخطاء دون تشغيلها:

<div dir="ltr">

```bash
docker run --rm -v "$PWD:/app" -w /app php:8.4-cli \
    php -d memory_limit=1G vendor/bin/phpstan analyse plugins/HelloWorld
```

</div>

---

## الخطوة 7: أوقف الإضافة وشغّلها

الإضافة تعمل لكل مساحات العمل، فلا يوقفها ولا يشغّلها إلا **مشغّل المنصة**، أي من سجّل الدخول إلى مساحة العمل System. ومسؤول أي مساحة أخرى يحصل على `403` مهما كانت صلاحياته.

سجّل الدخول إلى System. هذا الحساب موجود في بيئة التطوير، وقيمتاه `INITIAL_SYSTEM_ADMIN_EMAIL` و`INITIAL_SYSTEM_ADMIN_PASSWORD`:

<div dir="ltr">

```bash
curl -c operator.txt -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json' -d '{"email":"system@whity.local","password":"systemadmin123"}' http://localhost:8000/api/v1/login
```

</div>

اعرض الإضافات، ثم أوقف HelloWorld وشغّلها من جديد:

<div dir="ltr">

```bash
curl -b operator.txt http://localhost:8000/api/v1/plugins
curl -b operator.txt -H 'X-Requested-With: XMLHttpRequest' -X POST http://localhost:8000/api/v1/plugins/HelloWorld/disable
curl -b operator.txt -H 'X-Requested-With: XMLHttpRequest' -X POST http://localhost:8000/api/v1/plugins/HelloWorld/enable
```

</div>

حين توقفها تختفي مساراتها، فيجيب `GET /api/v1/hello` بـ `404`، وتتوقف خطافاتها. وحين تشغّلها يعود كل شيء. ويُحفظ اختيارك على القرص، فيبقى بعد إعادة التشغيل.

### أعد الإضافة المكتملة

<div dir="ltr">

```bash
rm -r plugins/HelloWorld
mv ../HelloWorld-finished plugins/HelloWorld
git checkout tests/Plugins/HelloWorldPluginTest.php
rm cookies.txt operator.txt
docker compose restart frankenphp
```

</div>

انتهى الدرس. ولنشر إضافة حقيقية، ضعها في مستودع خاص بها. انظر [Plugin-Distribution.md](./Plugin-Distribution.md) (بالإنجليزية).

---

## للرجوع إليه عند الحاجة

هذه المواضيع بالإنجليزية، وكل رابط يفتح موضعه مباشرة.

| أريد أن | الموضع |
|---|---|
| أتحقق من صلاحية داخل الدالة نفسها | <a href="Plugin-Development.md#checking-a-permission-inside-a-handler-sdk-116"><span dir="ltr">Checking a permission INSIDE a handler</span></a> |
| أصل إلى جداولي دون أن أكتب `tenant_id` بنفسي | <a href="Plugin-Development.md#declare-what-you-use-and-reach-your-tables-through-the-context-sdk-1151"><span dir="ltr">Declare what you use, and reach your tables through the context</span></a> |
| أكتب في السجل، وأبلّغ عن الأخطاء، وأحدّ عدد الطلبات | <a href="Plugin-Development.md#logs-errors-route-limits-and-install-callbacks-sdk-1152"><span dir="ltr">Logs, errors, route limits and install callbacks</span></a> |
| أضيف عمودًا إلى جدول نشرته | <a href="Plugin-Development.md#adding-a-column-later--dont-hand-write-the-driver-branch"><span dir="ltr">Adding a column later — don&#x27;t hand-write the driver branch</span></a> |
| أحفظ صفًّا أو أحدّثه، وأحصل على أرقام متسلسلة | <a href="Plugin-Development.md#step-5b--writes-upserts-and-numbering"><span dir="ltr">Writes: upserts and numbering</span></a> |
| أضيف شاشة | <a href="Plugin-Development.md#step-8--contribute-an-admin-screen-frontend-feature-descriptors-sdk-12"><span dir="ltr">Contribute an admin screen</span></a> |
| أتيح مساراتي للمساعدين عبر MCP | <a href="Plugin-Development.md#step-9--expose-plugin-routes-as-mcp-tools"><span dir="ltr">Expose plugin routes as MCP tools</span></a> |
| أشغّل عملًا في الخلفية أو في موعد محدد | <a href="Plugin-Development.md#step-10--run-work-in-the-background-async-jobs-sdk-128"><span dir="ltr">Run work in the background</span></a> |
| أسجّل أحداثي في سجل التدقيق | <a href="Plugin-Development.md#step-11--put-your-own-events-in-the-audit-trail-sdk-129"><span dir="ltr">Put your own events in the audit trail</span></a> |
| أصنع مستندًا PDF | <a href="Plugin-Development.md#step-12--turn-your-content-into-a-document-sdk-141"><span dir="ltr">Turn your content into a document</span></a> |
| أقدّم مساعدين جاهزين مع الإضافة | <a href="Plugin-Development.md#step-12a--ship-agent-presets-sdk-161"><span dir="ltr">Ship agent presets</span></a> |
| أضيف بطاقة إلى الصفحة الرئيسية | <a href="Plugin-Development.md#step-12b--add-a-card-to-the-home-page-sdk-162"><span dir="ltr">Add a card to the home page</span></a> |
| أستقبل نموذجًا من زائر لم يسجّل الدخول | <a href="Plugin-Development.md#step-12c--take-a-form-from-an-anonymous-visitor-sdk-167"><span dir="ltr">Take a form from an anonymous visitor</span></a> |
| أحفظ حقلًا بالعربية والإنجليزية | <a href="Plugin-Development.md#step-12d-2--keep-a-field-in-arabic-and-english-sdk-193"><span dir="ltr">Keep a field in Arabic and English</span></a> |
| أطبع تاريخًا بالعربية | <a href="Plugin-Development.md#step-12d-3--print-a-date-in-arabic-sdk-1262"><span dir="ltr">Print a date in Arabic</span></a> |
| أراجع كل شيء قبل النشر | <a href="Plugin-Development.md#checklist"><span dir="ltr">Checklist</span></a> |

وبقية المواضيع، مثل المخزون والمحاسبة والمحادثات والمتجر، في [الصفحة الإنجليزية](Plugin-Development.md).

</div>
