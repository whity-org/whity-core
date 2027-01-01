<?php

declare(strict_types=1);

namespace Whity\Core\Import\Sources;

use Whity\Core\Import\ImportKinds;
use Whity\Core\RBAC\CorePermissions;

/**
 * Every export "Bring in from…" knows (WHIT-1585): HubSpot's contacts,
 * companies and deals; Odoo's contacts, products and invoices; QuickBooks'
 * customers, suppliers, products and services, chart of accounts and open
 * invoices. The headings are the ones each tool writes in its own export, in
 * English, with the other names they have gone by.
 */
final class SourceFiles
{
    /** @var array<string, SourceFile>|null */
    private static ?array $all = null;

    /** @return array<string, SourceFile> keyed by `{source}.{file}` */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }
        $out = [];
        foreach ([...self::hubspot(), ...self::odoo(), ...self::quickbooks()] as $file) {
            $out[$file->source . '.' . $file->file] = $file;
        }

        return self::$all = $out;
    }

    public static function get(string $source, string $file): ?SourceFile
    {
        return self::all()[$source . '.' . $file] ?? null;
    }

    public static function register(ImportKinds $kinds): void
    {
        foreach (self::all() as $file) {
            $kinds->register($file->toKind());
        }
    }

    /** The route pattern's alternatives: `contacts|companies|…`. */
    public static function filePattern(): string
    {
        $files = [];
        foreach (self::all() as $file) {
            $files[$file->file] = true;
        }

        return implode('|', array_keys($files));
    }

    // ── HubSpot ──────────────────────────────────────────────────────────

    /** @return list<SourceFile> */
    private static function hubspot(): array
    {
        return [
            self::contactFile('hubspot', 'contacts',
                ['en' => 'HubSpot contacts', 'ar' => 'جهات اتصال HubSpot'],
                ['en' => 'People from HubSpot’s contacts export, as customers. Their company is linked when you brought it in first.', 'ar' => 'الأشخاص من تصدير جهات الاتصال في HubSpot، كعملاء. تُربط شركتهم إن أدخلتها أولًا.'],
                [
                    'id' => self::t('Record ID', 'رقم السجل في HubSpot', 'record id', 'contact id', 'hubspot id'),
                    'first_name' => self::t('First name', 'الاسم الأول', 'first name', 'firstname'),
                    'last_name' => self::t('Last name', 'اسم العائلة', 'last name', 'lastname'),
                    'email' => self::t('Email', 'البريد الإلكتروني', 'email', 'email address'),
                    'phone' => self::t('Phone', 'الهاتف', 'phone number', 'phone'),
                    'mobile' => self::t('Mobile', 'الجوال', 'mobile phone number', 'mobile phone', 'mobile'),
                    'company' => self::t('Company', 'الشركة', 'company name', 'associated company', 'company'),
                    'job_title' => self::t('Job title', 'المسمى الوظيفي', 'job title'),
                    'website' => self::t('Website', 'الموقع الإلكتروني', 'website url', 'website'),
                    'address' => self::t('Street address', 'العنوان', 'street address', 'address'),
                    'city' => self::t('City', 'المدينة', 'city'),
                    'country' => self::t('Country', 'الدولة', 'country/region', 'country'),
                ],
                ['first_name'], 'id', 'email', ['role' => 'customer', 'contact_kind' => 'person']),
            self::contactFile('hubspot', 'companies',
                ['en' => 'HubSpot companies', 'ar' => 'شركات HubSpot'],
                ['en' => 'Companies from HubSpot’s companies export, as customers. Bring them in before the contacts and deals.', 'ar' => 'الشركات من تصدير الشركات في HubSpot، كعملاء. أدخلها قبل جهات الاتصال والصفقات.'],
                [
                    'id' => self::t('Record ID', 'رقم السجل في HubSpot', 'record id', 'company id', 'hubspot id'),
                    'name' => self::t('Company name', 'اسم الشركة', 'company name', 'name'),
                    'website' => self::t('Website', 'الموقع الإلكتروني', 'company domain name', 'website url', 'website', 'domain'),
                    'phone' => self::t('Phone', 'الهاتف', 'phone number', 'phone'),
                    'address' => self::t('Street address', 'العنوان', 'street address', 'address'),
                    'city' => self::t('City', 'المدينة', 'city'),
                    'country' => self::t('Country', 'الدولة', 'country/region', 'country'),
                    'notes' => self::t('Notes', 'ملاحظات', 'description', 'about us', 'industry'),
                ],
                ['name'], 'id', 'name', ['role' => 'customer', 'contact_kind' => 'company']),
            new SourceFile(
                source: 'hubspot',
                file: 'deals',
                record: 'deal',
                label: ['en' => 'HubSpot deals', 'ar' => 'صفقات HubSpot'],
                description: ['en' => 'Open deals from HubSpot’s deals export, into your pipeline at the stage with the same name. Closed deals stay out.', 'ar' => 'الصفقات المفتوحة من تصدير الصفقات في HubSpot، إلى مسار مبيعاتك في المرحلة التي تحمل الاسم نفسه. الصفقات المغلقة لا تدخل.'],
                targets: [
                    'id' => self::t('Record ID', 'رقم السجل في HubSpot', 'record id', 'deal id', 'hubspot id'),
                    'title' => self::t('Deal name', 'اسم الصفقة', 'deal name', 'name', 'title'),
                    'stage' => self::t('Deal stage', 'مرحلة الصفقة', 'deal stage', 'stage'),
                    'amount' => self::t('Amount', 'المبلغ', 'amount', 'deal amount', 'value'),
                    'currency' => self::t('Currency', 'العملة', 'currency', 'deal currency code', 'currency code'),
                    'close_date' => self::t('Close date', 'تاريخ الإغلاق', 'close date', 'expected close date'),
                    'company' => self::t('Company', 'الشركة', 'associated company', 'company name', 'company'),
                    'contact' => self::t('Contact', 'جهة الاتصال', 'associated contact', 'contact', 'contact email'),
                ],
                required: ['title'],
                idTarget: 'id',
                fallbackIdTarget: 'title',
                permissions: [CorePermissions::DEALS_WRITE],
                defaults: ['dates' => 'mdy'],
                words: [
                    'title' => ['en' => 'Bring in deals from HubSpot', 'ar' => 'إدخال الصفقات من HubSpot'],
                    'create' => ['en' => 'New deals', 'ar' => 'صفقات جديدة'],
                    'run' => ['en' => 'Bring in {count} deals', 'ar' => 'إدخال الصفقات ({count})'],
                ],
                back: ['href' => '/sales/deals', 'label' => ['en' => 'Go to deals', 'ar' => 'الذهاب إلى الصفقات']],
            ),
        ];
    }

    // ── Odoo ─────────────────────────────────────────────────────────────

    /** @return list<SourceFile> */
    private static function odoo(): array
    {
        return [
            self::contactFile('odoo', 'contacts',
                ['en' => 'Odoo contacts', 'ar' => 'جهات اتصال Odoo'],
                ['en' => 'Customers and suppliers from Odoo’s contacts export. Companies and people are told apart by “Is a Company”.', 'ar' => 'العملاء والموردون من تصدير جهات الاتصال في Odoo. تُميَّز الشركات عن الأشخاص بعمود «Is a Company».'],
                [
                    'id' => self::t('ID', 'المعرّف في Odoo', 'id', 'external id'),
                    'name' => self::t('Name', 'الاسم', 'name', 'display name', 'complete name'),
                    'email' => self::t('Email', 'البريد الإلكتروني', 'email'),
                    'phone' => self::t('Phone', 'الهاتف', 'phone'),
                    'mobile' => self::t('Mobile', 'الجوال', 'mobile'),
                    'tax_number' => self::t('Tax ID', 'الرقم الضريبي', 'tax id', 'vat', 'tin'),
                    'is_company' => self::t('Is a company', 'شركة؟', 'is a company', 'company type'),
                    'company' => self::t('Related company', 'الشركة التابع لها', 'related company', 'parent', 'company'),
                    'job_title' => self::t('Job position', 'المنصب', 'job position', 'job title', 'function'),
                    'website' => self::t('Website', 'الموقع الإلكتروني', 'website', 'website link'),
                    'address' => self::t('Street', 'العنوان', 'street', 'street2', 'address'),
                    'city' => self::t('City', 'المدينة', 'city'),
                    'country' => self::t('Country', 'الدولة', 'country'),
                    'customer_rank' => self::t('Customer rank', 'ترتيب العميل', 'customer rank', 'is a customer', 'customer'),
                    'supplier_rank' => self::t('Vendor rank', 'ترتيب المورد', 'supplier rank', 'vendor rank', 'is a vendor', 'vendor', 'supplier'),
                    'notes' => self::t('Notes', 'ملاحظات', 'notes', 'internal notes', 'comment'),
                ],
                ['name'], 'id', 'name', ['role' => null, 'contact_kind' => null]),
            new SourceFile(
                source: 'odoo',
                file: 'products',
                record: 'item',
                label: ['en' => 'Odoo products', 'ar' => 'منتجات Odoo'],
                description: ['en' => 'Products from Odoo’s products export, matched by Internal Reference. Services stay services.', 'ar' => 'المنتجات من تصدير المنتجات في Odoo، تُطابَق بالمرجع الداخلي. الخدمات تبقى خدمات.'],
                targets: self::itemTargets([
                    'id' => ['id', 'external id'],
                    'name' => ['name', 'product name'],
                    'sku' => ['internal reference', 'default code', 'reference'],
                    'barcode' => ['barcode'],
                    'sale_price' => ['sales price', 'sale price', 'list price'],
                    'cost' => ['cost', 'standard price'],
                    'type' => ['product type', 'type'],
                    'unit' => ['unit of measure', 'uom'],
                    'description' => ['description', 'sales description', 'description for customers'],
                ]),
                required: ['name'],
                idTarget: 'id',
                fallbackIdTarget: 'name',
                permissions: [CorePermissions::INVENTORY_WRITE],
                defaults: [],
                words: self::itemWords('Odoo'),
                back: ['href' => '/inventory', 'label' => ['en' => 'Go to stock', 'ar' => 'الذهاب إلى المخزون']],
            ),
            new SourceFile(
                source: 'odoo',
                file: 'invoices',
                record: 'invoice',
                label: ['en' => 'Odoo invoices', 'ar' => 'فواتير Odoo'],
                description: ['en' => 'Unpaid customer invoices and vendor bills from Odoo’s invoices export, as drafts for what is still owed.', 'ar' => 'فواتير العملاء وفواتير الموردين غير المدفوعة من تصدير الفواتير في Odoo، كمسودات لما بقي مستحقًا.'],
                targets: self::invoiceTargets([
                    'id' => ['id', 'external id'],
                    'number' => ['number', 'name', 'invoice number', 'reference'],
                    'contact' => ['partner', 'customer', 'vendor', 'invoice partner display name'],
                    'issue_date' => ['invoice/bill date', 'invoice date', 'bill date', 'date'],
                    'due_date' => ['due date', 'invoice date due'],
                    'total' => ['total', 'total signed', 'amount total', 'total in currency'],
                    'amount_due' => ['amount due', 'amount due signed', 'amount residual', 'residual'],
                    'status' => ['status', 'state', 'payment status'],
                    'move_type' => ['type', 'move type'],
                ]),
                required: ['number', 'contact'],
                idTarget: 'id',
                fallbackIdTarget: 'number',
                permissions: [CorePermissions::INVOICES_WRITE],
                defaults: ['dates' => 'mdy', 'tax' => 'standard'],
                words: self::invoiceWords('Odoo'),
                back: ['href' => '/money/invoices', 'label' => ['en' => 'Go to invoices', 'ar' => 'الذهاب إلى الفواتير']],
            ),
        ];
    }

    // ── QuickBooks ───────────────────────────────────────────────────────

    /** @return list<SourceFile> */
    private static function quickbooks(): array
    {
        $party = [
            'phone' => self::t('Phone', 'الهاتف', 'phone', 'phone numbers', 'main phone', 'phone number'),
            'mobile' => self::t('Mobile', 'الجوال', 'mobile', 'mobile phone'),
            'email' => self::t('Email', 'البريد الإلكتروني', 'email', 'main email'),
            'tax_number' => self::t('Tax number', 'الرقم الضريبي', 'tax id', 'business id no', 'tax registration number', 'trn', 'vat'),
            'address' => self::t('Address', 'العنوان', 'street address', 'billing address', 'address', 'billing street'),
            'city' => self::t('City', 'المدينة', 'city', 'billing city'),
            'country' => self::t('Country', 'الدولة', 'country', 'billing country'),
            'website' => self::t('Website', 'الموقع الإلكتروني', 'website'),
            'notes' => self::t('Notes', 'ملاحظات', 'notes'),
            'payment_terms' => self::t('Terms', 'شروط الدفع', 'terms', 'payment terms'),
        ];

        return [
            self::contactFile('quickbooks', 'customers',
                ['en' => 'QuickBooks customers', 'ar' => 'عملاء QuickBooks'],
                ['en' => 'Customers from QuickBooks’ customer list export, matched by their QuickBooks name.', 'ar' => 'العملاء من تصدير قائمة العملاء في QuickBooks، يُطابَقون باسمهم في QuickBooks.'],
                [
                    'name' => self::t('Customer', 'العميل', 'customer', 'customer name', 'display name', 'name'),
                    'company' => self::t('Company', 'الشركة', 'company', 'company name'),
                    'contact_person' => self::t('Full name', 'الشخص المسؤول', 'full name', 'contact', 'contact name'),
                ] + $party,
                ['name'], 'name', 'name', ['role' => 'customer', 'contact_kind' => 'company']),
            self::contactFile('quickbooks', 'suppliers',
                ['en' => 'QuickBooks suppliers', 'ar' => 'موردو QuickBooks'],
                ['en' => 'Suppliers from QuickBooks’ supplier (vendor) list export, matched by their QuickBooks name.', 'ar' => 'الموردون من تصدير قائمة الموردين في QuickBooks، يُطابَقون باسمهم في QuickBooks.'],
                [
                    'name' => self::t('Supplier', 'المورد', 'supplier', 'vendor', 'supplier name', 'vendor name', 'display name', 'name'),
                    'company' => self::t('Company', 'الشركة', 'company', 'company name'),
                    'contact_person' => self::t('Full name', 'الشخص المسؤول', 'full name', 'contact', 'contact name'),
                ] + $party,
                ['name'], 'name', 'name', ['role' => 'supplier', 'contact_kind' => 'company']),
            new SourceFile(
                source: 'quickbooks',
                file: 'items',
                record: 'item',
                label: ['en' => 'QuickBooks products and services', 'ar' => 'منتجات وخدمات QuickBooks'],
                description: ['en' => 'Products and services from QuickBooks’ export, matched by SKU, or by name when there is none.', 'ar' => 'المنتجات والخدمات من تصدير QuickBooks، تُطابَق برمز الصنف، أو بالاسم إن لم يكن.'],
                targets: self::itemTargets([
                    'name' => ['product/service name', 'product/service', 'name', 'item name', 'item'],
                    'sku' => ['sku'],
                    'type' => ['type', 'item type'],
                    'description' => ['sales description', 'description'],
                    'sale_price' => ['sales price / rate', 'sales price/rate', 'sales price', 'rate', 'price'],
                    'cost' => ['purchase cost', 'cost'],
                    'unit' => ['unit', 'unit of measure'],
                ]),
                required: ['name'],
                idTarget: 'name',
                fallbackIdTarget: 'name',
                permissions: [CorePermissions::INVENTORY_WRITE],
                defaults: [],
                words: self::itemWords('QuickBooks'),
                back: ['href' => '/inventory', 'label' => ['en' => 'Go to stock', 'ar' => 'الذهاب إلى المخزون']],
            ),
            new SourceFile(
                source: 'quickbooks',
                file: 'accounts',
                record: 'account',
                label: ['en' => 'QuickBooks chart of accounts', 'ar' => 'دليل حسابات QuickBooks'],
                description: ['en' => 'Accounts from QuickBooks’ chart of accounts export, matched by number, then by name. Accounts you already have stay as they are.', 'ar' => 'الحسابات من تصدير دليل الحسابات في QuickBooks، تُطابَق بالرقم ثم بالاسم. الحسابات الموجودة لديك تبقى كما هي.'],
                targets: [
                    'number' => self::t('Account number', 'رقم الحساب', 'number', 'account number', 'account no', 'acct no', 'code'),
                    'name' => self::t('Account', 'الحساب', 'account', 'full name', 'account name', 'name'),
                    'type' => self::t('Type', 'النوع', 'type', 'account type'),
                    'detail_type' => self::t('Detail type', 'النوع التفصيلي', 'detail type'),
                    'description' => self::t('Description', 'الوصف', 'description'),
                ],
                required: ['name', 'type'],
                idTarget: 'name',
                fallbackIdTarget: 'name',
                permissions: [CorePermissions::ACCOUNTING_SETTINGS],
                defaults: [],
                words: [
                    'title' => ['en' => 'Bring in your chart of accounts from QuickBooks', 'ar' => 'إدخال دليل الحسابات من QuickBooks'],
                    'create' => ['en' => 'New accounts', 'ar' => 'حسابات جديدة'],
                    'run' => ['en' => 'Bring in {count} accounts', 'ar' => 'إدخال الحسابات ({count})'],
                ],
                back: ['href' => '/money/accounts', 'label' => ['en' => 'Go to accounts', 'ar' => 'الذهاب إلى الحسابات']],
            ),
            new SourceFile(
                source: 'quickbooks',
                file: 'open_invoices',
                record: 'invoice',
                label: ['en' => 'QuickBooks open invoices', 'ar' => 'فواتير QuickBooks المفتوحة'],
                description: ['en' => 'QuickBooks’ Open Invoices report, as drafts for what each customer still owes.', 'ar' => 'تقرير الفواتير المفتوحة في QuickBooks، كمسودات لما بقي على كل عميل.'],
                targets: self::invoiceTargets([
                    'number' => ['num', 'no', 'invoice no', 'invoice number', 'number'],
                    'contact' => ['customer', 'name', 'customer name'],
                    'issue_date' => ['date', 'invoice date', 'transaction date'],
                    'due_date' => ['due date'],
                    'total' => ['amount', 'total', 'total amount'],
                    'amount_due' => ['open balance', 'balance', 'balance due', 'amount due'],
                    'move_type' => ['transaction type', 'type'],
                ]),
                required: ['number', 'contact'],
                idTarget: 'number',
                fallbackIdTarget: 'number',
                permissions: [CorePermissions::INVOICES_WRITE],
                defaults: ['dates' => 'mdy', 'tax' => 'standard'],
                words: self::invoiceWords('QuickBooks'),
                back: ['href' => '/money/invoices', 'label' => ['en' => 'Go to invoices', 'ar' => 'الذهاب إلى الفواتير']],
            ),
        ];
    }

    // ── shapes ───────────────────────────────────────────────────────────

    /**
     * @param array{en: string, ar: string} $label
     * @param array{en: string, ar: string} $description
     * @param array<string, array{en: string, ar: string, names: list<string>}> $targets
     * @param list<string> $required
     * @param array<string, string|null> $defaults `role` (customer, supplier, or null for the file's columns), `contact_kind`
     */
    private static function contactFile(string $source, string $file, array $label, array $description, array $targets, array $required, string $id, string $fallback, array $defaults): SourceFile
    {
        $tool = ['hubspot' => 'HubSpot', 'odoo' => 'Odoo', 'quickbooks' => 'QuickBooks'][$source];
        $what = ['contacts' => ['contacts', 'جهات الاتصال'], 'companies' => ['companies', 'الشركات'], 'customers' => ['customers', 'العملاء'], 'suppliers' => ['suppliers', 'الموردين']][$file];

        return new SourceFile(
            source: $source,
            file: $file,
            record: 'contact',
            label: $label,
            description: $description,
            targets: $targets,
            required: $required,
            idTarget: $id,
            fallbackIdTarget: $fallback,
            permissions: [CorePermissions::CONTACTS_IMPORT],
            defaults: $defaults,
            words: [
                'title' => ['en' => 'Bring in ' . $what[0] . ' from ' . $tool, 'ar' => 'إدخال ' . $what[1] . ' من ' . $tool],
                'create' => ['en' => 'New contacts', 'ar' => 'جهات اتصال جديدة'],
                'run' => ['en' => 'Bring in {count} contacts', 'ar' => 'إدخال جهات الاتصال ({count})'],
            ],
            back: ['href' => '/contacts', 'label' => ['en' => 'Go to contacts', 'ar' => 'الذهاب إلى جهات الاتصال']],
        );
    }

    /**
     * @param array<string, list<string>> $names target => the tool's headings
     * @return array<string, array{en: string, ar: string, names: list<string>}>
     */
    private static function itemTargets(array $names): array
    {
        $labels = [
            'id' => ['ID', 'المعرّف في الأداة'],
            'name' => ['Name', 'الاسم'],
            'sku' => ['SKU', 'رمز الصنف'],
            'barcode' => ['Barcode', 'الباركود'],
            'sale_price' => ['Sale price', 'سعر البيع'],
            'cost' => ['Purchase price', 'سعر الشراء'],
            'type' => ['Product or service', 'منتج أو خدمة'],
            'unit' => ['Unit', 'الوحدة'],
            'description' => ['Description', 'الوصف'],
        ];
        $out = [];
        foreach ($names as $key => $headings) {
            $out[$key] = ['en' => $labels[$key][0], 'ar' => $labels[$key][1], 'names' => $headings];
        }

        return $out;
    }

    /**
     * @param array<string, list<string>> $names
     * @return array<string, array{en: string, ar: string, names: list<string>}>
     */
    private static function invoiceTargets(array $names): array
    {
        $labels = [
            'id' => ['ID', 'المعرّف في الأداة'],
            'number' => ['Invoice number', 'رقم الفاتورة'],
            'contact' => ['Customer or supplier', 'العميل أو المورد'],
            'issue_date' => ['Invoice date', 'تاريخ الفاتورة'],
            'due_date' => ['Due date', 'تاريخ الاستحقاق'],
            'total' => ['Total', 'الإجمالي'],
            'amount_due' => ['Still owed', 'المتبقي'],
            'status' => ['Status', 'الحالة'],
            'move_type' => ['Invoice or bill', 'فاتورة مبيعات أو مشتريات'],
        ];
        $out = [];
        foreach ($names as $key => $headings) {
            $out[$key] = ['en' => $labels[$key][0], 'ar' => $labels[$key][1], 'names' => $headings];
        }

        return $out;
    }

    /** @return array{title: array{en: string, ar: string}, create: array{en: string, ar: string}, run: array{en: string, ar: string}} */
    private static function itemWords(string $tool): array
    {
        return [
            'title' => ['en' => 'Bring in products from ' . $tool, 'ar' => 'إدخال المنتجات من ' . $tool],
            'create' => ['en' => 'New items', 'ar' => 'أصناف جديدة'],
            'run' => ['en' => 'Bring in {count} items', 'ar' => 'إدخال الأصناف ({count})'],
        ];
    }

    /** @return array{title: array{en: string, ar: string}, create: array{en: string, ar: string}, run: array{en: string, ar: string}} */
    private static function invoiceWords(string $tool): array
    {
        return [
            'title' => ['en' => 'Bring in open invoices from ' . $tool, 'ar' => 'إدخال الفواتير المفتوحة من ' . $tool],
            'create' => ['en' => 'New draft invoices', 'ar' => 'مسودات فواتير جديدة'],
            'run' => ['en' => 'Bring in {count} invoices', 'ar' => 'إدخال الفواتير ({count})'],
        ];
    }

    /** @return array{en: string, ar: string, names: list<string>} */
    private static function t(string $en, string $ar, string ...$names): array
    {
        return ['en' => $en, 'ar' => $ar, 'names' => array_values($names)];
    }
}
