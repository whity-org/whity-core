<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;

/**
 * What people type when they half remember something, and the record they
 * wanted (WHIT-2300). Every person, company and record is made up.
 *
 * The workspace is a bakery on 31 December 2026 ({@see self::NOW}). A search
 * counts as found when the record stands among the first five results. If one
 * stops being found, mend the search, not the list.
 */
final class RealLifeSearches
{
    public const NOW    = '2026-12-31 09:00:00';
    public const TENANT = 1;
    public const ME     = 11;

    /** What was typed, and the record it means; null when nothing comes close. */
    public const SEARCHES = [
        // Typing mistakes.
        ['invioce nortwind', 'invoice:northwind'],
        ['sunris wedding', 'deal:wedding'],
        ['weding cake', 'deal:wedding'],
        ['holyday ibrahim', 'document:holiday'],
        ['staf hanbook', 'document:handbook'],
        ['buter', 'item:butter'],
        ['orbit reapirs', 'contact:orbit'],
        ['ahmed khalil', 'person:ahmad'],
        ['compalint form', 'form:complaint'],
        ['kichen', 'ou:kitchen'],
        // Any order.
        ['agreement lease', 'document:lease'],
        ['cake wedding sunrise', 'deal:wedding'],
        ['request holiday ibrahim', 'document:holiday'],
        ['khalil ahmad', 'person:ahmad'],
        ['flour white', 'item:flour'],
        ['ناصر عماد', 'person:emad'],
        ['بني سكر', 'item:sugar'],
        // Arabic for a record written in English, and the other way.
        ['فاتورة northwind', 'invoice:northwind'],
        ['عقد الايجار', 'document:lease'],
        ['زبدة', 'item:butter'],
        ['طحين', 'item:flour'],
        ['اجازة ibrahim', 'document:holiday'],
        ['صفقة sunrise', 'deal:wedding'],
        ['دليل الموظفين', 'document:handbook'],
        ['نموذج شكوى', 'form:complaint'],
        ['المطبخ', 'ou:kitchen'],
        ['oven maintenance contract', 'document:oven'],
        ['yeast', 'item:yeast'],
        ['ramadan offer', 'document:ramadan'],
        // Arabic as it is really typed.
        ['عقد صيانه الافران', 'document:oven'],
        ['عقد صيانة الفرن', 'document:oven'],
        ['خميره', 'item:yeast'],
        ['زبده ٥ كيلو', 'item:butter'],
        ['عرض رمظان', 'document:ramadan'],
        ['صيانة الأفرن', 'document:oven'],
        ['مطعم الزيتونه', 'contact:olive'],
        ['الزيتونة', 'contact:olive'],
        ['فاتورة الزيتونة', 'invoice:olive'],
        ['ليان', 'lead:layan'],
        ['كيك عيد ميلاد ليان', 'lead:layan'],
        ['حجز تذوق', 'booking:tasting'],
        // Simple descriptions.
        ['unpaid northwind', 'invoice:northwind'],
        ['unpaid last month', 'invoice:november'],
        ['غير مدفوعة الشهر الماضي', 'invoice:november'],
        ['فواتير نوفمبر', 'invoice:november'],
        ['paid invoice example cafe', 'invoice:cafe'],
        ['مدفوعة example cafe', 'invoice:cafe'],
        ['tasting january', 'booking:tasting'],
        ['موعد يناير', 'booking:tasting'],
        ['quote waiting for an answer', 'quote:sunrise'],
        ['عرض سعر sunrise', 'quote:sunrise'],
        ['bill from flour supplier', 'invoice:bill'],
        // What stands inside, not in the title.
        ['the guy who fixes ovens', 'contact:orbit'],
        ['مصلح الأفران', 'contact:orbit'],
        ['angry about bread', 'message:oven'],
        ['زبون زعلان من الخبز', 'message:late'],
        ['rent goes up', 'document:lease'],
        ['sick days', 'document:handbook'],
        ['no nuts', 'deal:wedding'],
        ['بدون مكسرات', 'message:nuts'],
        ['call back after new year', 'contact:cafe'],
        ['فحص العجانات', 'document:oven'],
        ['مورد الطحين', 'contact:mill'],
        // Numbers, addresses and codes.
        ['0114', 'invoice:northwind'],
        ['inv 114', 'invoice:northwind'],
        ['٠١١٤', 'invoice:northwind'],
        ['522', 'invoice:northwind'],
        ['BUT-5', 'item:butter'],
        ['but5', 'item:butter'],
        ['079 555 0142', 'contact:orbit'],
        ['orbit.example', 'contact:orbit'],
        // Nothing close: saying so is the right answer.
        ['zzzz', null],
        ['helicopter', null],
        ['طائرة مروحية', null],
    ];

    /**
     * Fill an empty workspace.
     *
     * @return array<string, array{0: string, 1: string}> by the names used above, the type and id a result carries
     */
    public static function seed(PDO $pdo): array
    {
        $add = static function (string $table, array $row) use ($pdo): int {
            $columns = array_keys($row);
            $stmt = $pdo->prepare("INSERT INTO {$table} (" . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ') RETURNING id');
            foreach ($row as $column => $value) {
                $stmt->bindValue(':' . $column, $value, match (true) {
                    is_int($value)  => PDO::PARAM_INT,
                    is_bool($value) => PDO::PARAM_BOOL,
                    default         => PDO::PARAM_STR,
                });
            }
            $stmt->execute();
            $id = (int) $stmt->fetchColumn();
            $stmt->closeCursor();

            return $id;
        };
        $t = ['tenant_id' => self::TENANT];
        $found = [];

        $add('tenants', ['id' => self::TENANT, 'name' => 'Example Bakery', 'slug' => 'example-bakery']);
        $role = $add('roles', ['name' => 'member', 'description' => '', 'tenant_id' => 0, 'created_at' => self::NOW]);
        foreach ([self::ME => ['rana', 'Rana Example'], 12 => ['ahmad', 'Ahmad Khalil'], 13 => ['ibrahim', 'Ibrahim Mansour'], 14 => ['awss', 'Awss Haddad'], 15 => ['emad', 'عماد ناصر']] as $id => [$key, $name]) {
            $add('profiles', ['id' => $id, 'display_name' => $name, 'password_hash' => 'x', 'two_factor_enabled' => false, 'two_factor_backup_codes_version' => 0, 'token_epoch' => 0, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
            $add('profile_emails', ['profile_id' => $id, 'email' => "{$key}@bakery.example", 'verified' => true, 'is_primary' => true, 'created_at' => self::NOW]);
            $add('memberships', $t + ['profile_id' => $id, 'role_id' => $role, 'status' => 'active', 'is_primary' => true, 'created_at' => self::NOW]);
            $found["person:{$key}"] = ['person', (string) $id];
        }

        foreach (['kitchen' => 'Kitchen', 'shop' => 'Shop', 'delivery' => 'Delivery'] as $slug => $name) {
            $found["ou:{$slug}"] = ['ou', (string) $add('organizational_units', $t + ['name' => $name, 'slug' => $slug, 'created_at' => self::NOW])];
        }

        $text = static fn (string $en, string $ar): string => (string) json_encode(['en' => $en, 'ar' => $ar], JSON_UNESCAPED_UNICODE);
        foreach (['complaint' => ['Customer complaint', 'شكوى زبون'], 'leave' => ['Leave request', 'طلب إجازة'], 'supplies' => ['Order supplies', 'طلب مستلزمات']] as $key => [$en, $ar]) {
            $found["form:{$key}"] = ['form', (string) $add('forms', $t + ['form_key' => $key, 'name' => $text($en, $ar), 'status' => 'published'])];
        }

        // What a document says stands in its values, as they were when it was issued, where its version prints them.
        $prints = (string) json_encode([['type' => 'paragraph', 'content' => [['type' => 'field', 'path' => 'text']]]]);
        $source = $add('document_sources', $t + ['kind' => 'template', 'blocks' => $prints]);
        $add('document_source_versions', $t + ['source_id' => $source, 'version' => 1, 'title' => 'Letter', 'blocks' => $prints]);
        foreach ([
            'lease'    => ['Shop lease agreement', 'Agreement', 'The rent goes up by 5% each year. The owner repairs the roof.', '2026-03-02'],
            'holiday'  => ['Holiday request, Ibrahim Mansour', 'Leave', 'Three days, from 4 to 6 January.', '2026-12-20'],
            'handbook' => ['Staff handbook', 'Policy', 'Breaks, uniforms, sick days and overtime.', '2026-10-11'],
            'oven'     => ['عقد صيانة الأفران', 'عقد', 'زيارة كل ثلاثة أشهر لفحص الأفران والعجانات.', '2026-06-15'],
            'ramadan'  => ['عروض رمضان', 'خطة', 'قطايف وكعك بأسعار خاصة طوال الشهر.', '2026-01-25'],
            'safety'   => ['Fire safety check', 'Report', 'Two extinguishers replaced.', '2026-09-08'],
            'letter'   => ['Letter to the city about parking', 'Letter', 'Delivery vans need ten minutes each morning.', '2026-08-19'],
            'recipe'   => ['Sourdough recipe', 'Recipe', 'Rest the dough for eighteen hours.', '2026-05-05'],
        ] as $key => [$title, $template, $inside, $day]) {
            $found["document:{$key}"] = ['document', (string) $add('documents', $t + ['template_name' => $template, 'title' => $title, 'created_by' => self::ME, 'created_at' => "{$day} 10:00:00", 'document_source_id' => $source, 'document_source_version' => 1, 'variable_data' => (string) json_encode([['text' => $inside]], JSON_UNESCAPED_UNICODE)])];
        }

        /** @var array<string, int> $contacts */
        $contacts = [];
        foreach ([
            'northwind' => ['Northwind', '', 'orders@northwind.example', '0795550111', 'Pays in 30 days.'],
            'orbit'     => ['Orbit Repairs', 'Sami Orbit', 'help@orbit.example', '0795550142', 'Fixes ovens and mixers. Comes the same day.'],
            'cafe'      => ['Example Café', 'Lina', 'lina@cafe.example', '0795550120', 'Call back after new year about the breakfast order.'],
            'sunrise'   => ['Sunrise Events', 'Maya', 'maya@sunrise.example', '0795550131', 'Plans weddings.'],
            'olive'     => ['مطعم الزيتونة', 'خالد', 'olive@restaurant.example', '0795550153', 'يطلب الخبز كل صباح.'],
            'mill'      => ['Green Valley Mill', '', 'sales@mill.example', '0795550164', 'Our flour supplier.'],
        ] as $key => [$name, $person, $email, $mobile, $notes]) {
            $contacts[$key] = $add('contacts', $t + ['name' => $name, 'contact_person' => $person, 'email' => $email, 'mobile' => $mobile, 'notes' => $notes, 'is_supplier' => in_array($key, ['mill', 'orbit'], true), 'kind' => 'company']);
            $found["contact:{$key}"] = ['contact', (string) $contacts[$key]];
        }

        foreach ([
            'northwind' => ['sale', 'INV-2026-0114', 'northwind', '2026-12-04', 'issued', 52200, 0, 'Flour and butter'],
            'cafe'      => ['sale', 'INV-2026-0098', 'cafe', '2026-10-12', 'paid', 18000, 18000, 'Birthday cakes'],
            'november'  => ['sale', 'INV-2026-0107', 'sunrise', '2026-11-18', 'issued', 9600, 0, 'Sample box'],
            'november2' => ['sale', 'INV-2026-0109', 'cafe', '2026-11-25', 'paid', 7500, 7500, 'Breakfast rolls'],
            'olive'     => ['sale', 'INV-2026-0120', 'olive', '2026-12-22', 'issued', 31000, 0, 'خبز الأسبوع'],
            'bill'      => ['purchase', 'BILL-2026-0031', 'mill', '2026-12-10', 'issued', 44000, 0, 'White flour, 20 sacks'],
        ] as $key => [$kind, $number, $contact, $day, $status, $total, $paid, $notes]) {
            $found["invoice:{$key}"] = [$kind === 'purchase' ? 'bill' : 'invoice', (string) $add('acc_invoices', $t + ['kind' => $kind, 'number' => $number, 'contact_id' => $contacts[$contact], 'issue_date' => $day, 'due_date' => date('Y-m-d', (int) strtotime("{$day} +30 days")), 'status' => $status, 'currency' => 'USD', 'total_minor' => $total, 'paid_minor' => $paid, 'notes' => $notes])];
        }

        $found['quote:sunrise'] = ['quote', (string) $add('sales_quotes', $t + ['number' => 'QT-0031', 'status' => 'sent', 'contact_id' => $contacts['sunrise'], 'issue_date' => '2026-12-15', 'valid_until' => '2027-01-15', 'currency' => 'USD', 'total_minor' => 64000])];
        $found['quote:cafe'] = ['quote', (string) $add('sales_quotes', $t + ['number' => 'QT-0027', 'status' => 'accepted', 'contact_id' => $contacts['cafe'], 'issue_date' => '2026-09-01', 'valid_until' => '2026-10-01', 'currency' => 'USD', 'total_minor' => 12000])];

        $pipeline = $add('crm_pipelines', $t + ['name' => 'Sales']);
        $stage = $add('crm_stages', $t + ['pipeline_id' => $pipeline, 'name' => 'New']);
        foreach (['wedding' => ['D-0012', 'Wedding cake, three layers', 'sunrise', 'White, no nuts.'], 'breakfast' => ['D-0009', 'Breakfast rolls every day', 'cafe', 'Eighty rolls before seven.']] as $key => [$number, $title, $contact, $note]) {
            $deal = $add('crm_deals', $t + ['number' => $number, 'title' => $title, 'pipeline_id' => $pipeline, 'stage_id' => $stage, 'currency' => 'USD', 'company_id' => $contacts[$contact], 'owner_profile_id' => self::ME]);
            $add('crm_activities', $t + ['kind' => 'note', 'deal_id' => $deal, 'body' => $note]);
            $found["deal:{$key}"] = ['deal', (string) $deal];
        }
        $found['lead:layan'] = ['lead', (string) $add('crm_leads', $t + ['name' => 'ليان حداد', 'interest' => 'كيك عيد ميلاد لثلاثين شخصًا', 'currency' => 'USD'])];
        $found['lead:omar'] = ['lead', (string) $add('crm_leads', $t + ['name' => 'Omar Example', 'interest' => 'Bread for a school', 'currency' => 'USD'])];

        $unit = $add('inv_units', $t + ['code' => 'box', 'name' => 'Box']);
        foreach (['butter' => ['Butter, 5 kg', 'زبدة ٥ كغم', 'BUT-5'], 'flour' => ['White flour', 'طحين أبيض', 'FLR-W'], 'yeast' => ['Dry yeast', 'خميرة جافة', 'YST-1'], 'sugar' => ['Brown sugar', 'سكر بني', 'SUG-B']] as $key => [$en, $ar, $sku]) {
            $item = $add('inv_items', $t + ['name' => $en, 'names' => $text($en, $ar), 'base_unit_id' => $unit]);
            $add('inv_variants', $t + ['item_id' => $item, 'sku' => $sku]);
            $found["item:{$key}"] = ['item', (string) $item];
        }

        $service = $add('calendar_services', $t + ['name' => $text('Cake tasting', 'تذوق الكيك'), 'duration_minutes' => 60]);
        foreach (['tasting' => ['Maya', '2027-01-08', 'Wedding of 120 people'], 'old' => ['Lina', '2026-11-03', '']] as $key => [$name, $day, $note]) {
            $found["booking:{$key}"] = ['booking', (string) $add('calendar_bookings', $t + ['service_id' => $service, 'profile_id' => 14, 'customer_name' => $name, 'customer_note' => $note, 'starts_at' => "{$day} 10:00:00", 'ends_at' => "{$day} 11:00:00", 'blocks_from' => "{$day} 10:00:00", 'blocks_until' => "{$day} 11:00:00", 'status' => 'confirmed', 'source' => 'staff'])];
        }

        foreach ([
            'oven' => ['Lina', 'lina@cafe.example', 'I am angry. The oven stopped again and the bread was late.'],
            'late' => ['خالد', 'olive@restaurant.example', 'أنا زعلان، وصل الخبز متأخرًا مرة أخرى.'],
            'nuts' => ['Maya', 'maya@sunrise.example', 'نريد الكيك بدون مكسرات من فضلكم.'],
        ] as $key => [$name, $address, $body]) {
            $conversation = $add('conversations', $t + ['channel' => 'email', 'contact_name' => $name, 'contact_address' => $address, 'status' => 'open']);
            $found["message:{$key}"] = ['message', (string) $add('messages', $t + ['conversation_id' => $conversation, 'kind' => 'inbound', 'body_text' => $body, 'status' => 'received'])];
        }
        SchemaFromMigrations::syncSequences($pdo);

        return $found;
    }
}
