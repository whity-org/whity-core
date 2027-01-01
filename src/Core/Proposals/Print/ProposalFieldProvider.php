<?php

declare(strict_types=1);

namespace Whity\Core\Proposals\Print;

use PDO;
use Whity\Core\Document\Fields\FieldLabels;
use Whity\Core\Inventory\Print\InventoryPrintFields;
use Whity\Core\Money\AmountInWords;
use Whity\Core\Money\Currency;
use Whity\Core\Proposals\Proposals;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsService;

/**
 * A proposal as a record type for document templates (WHIT-1480, design
 * section 44 §10.1, PQ.18). Its tables repeat a row each: the options under
 * their phase (`proposal.rows.*`), the totals in their fixed order, each
 * phase, the running costs, the terms, and Annex A's scope
 * (`proposal.scope.*`). `…_ar` is the same in Arabic.
 *
 * Amounts inside the option table are without the currency, which is written
 * above it; every total carries it.
 *
 * A draft whose tax can't be used any more says so beside each total, in the
 * values: the words of a saved template are the workspace's and stay (WHIT-2334).
 *
 * Only the hash of the scope link is kept, so it prints only in the copy
 * issued while it is known ({@see withLink()}).
 *
 * Reading one needs `proposals:read`.
 *
 * @i18n-keys documents
 *   fields.proposal.record = Proposal
 *   fields.proposal.group = Proposal
 *   fields.proposal.lists = Proposal tables
 *   fields.proposal.number = Proposal number
 *   fields.proposal.title = What it is for
 *   fields.proposal.customer = Customer
 *   fields.proposal.contact = Contact person
 *   fields.proposal.issuedOn = Proposal date
 *   fields.proposal.issuedOnAr = Proposal date (Arabic)
 *   fields.proposal.validUntil = Valid until
 *   fields.proposal.validUntilAr = Valid until (Arabic)
 *   fields.proposal.currency = Currency
 *   fields.proposal.net = Price before tax
 *   fields.proposal.tax = Sales tax
 *   fields.proposal.total = Total with tax
 *   fields.proposal.totalWordsEn = Total in words (English)
 *   fields.proposal.totalWordsAr = Total in words (Arabic)
 *   fields.proposal.preparedBy = Prepared by
 *   fields.proposal.link = Link to the full scope
 *   fields.proposal.rowNumber = Number (a row each)
 *   fields.proposal.rowOption = Option (a row each)
 *   fields.proposal.rowOptionAr = Option in Arabic (a row each)
 *   fields.proposal.rowHours = Hours (a row each)
 *   fields.proposal.rowPrice = Price (a row each)
 *   fields.proposal.rowShared = Shared work (a row each)
 *   fields.proposal.rowCredit = Credit (a row each)
 *   fields.proposal.rowNet = Net price (a row each)
 *   fields.proposal.totalLabel = Total line (a row each)
 *   fields.proposal.totalLabelAr = Total line in Arabic (a row each)
 *   fields.proposal.totalAmount = Total line's amount (a row each)
 *   fields.proposal.phaseName = Phase (a row each)
 *   fields.proposal.phaseNameAr = Phase in Arabic (a row each)
 *   fields.proposal.phaseNet = Phase before tax (a row each)
 *   fields.proposal.phaseTax = Phase's tax (a row each)
 *   fields.proposal.phaseTotal = Phase with tax (a row each)
 *   fields.proposal.costProvider = Provider (a row each)
 *   fields.proposal.costItem = Outside service (a row each)
 *   fields.proposal.costItemAr = Outside service in Arabic (a row each)
 *   fields.proposal.costPrice = Provider's price (a row each)
 *   fields.proposal.costPriceAr = Provider's price in Arabic (a row each)
 *   fields.proposal.costChecked = Price checked on (a row each)
 *   fields.proposal.termNumber = Term number (a row each)
 *   fields.proposal.term = Term (a row each)
 *   fields.proposal.termAr = Term in Arabic (a row each)
 *   fields.proposal.scopePart = Scope part (a row each)
 *   fields.proposal.scopePartAr = Scope part in Arabic (a row each)
 *   fields.proposal.scopeText = Scope text (a row each)
 *   fields.proposal.scopeTextAr = Scope text in Arabic (a row each)
 *   fields.proposal.rowCount = Number of rows
 */
final class ProposalFieldProvider extends InventoryPrintFields
{
    public const RECORD_TYPE = 'proposals.proposal';

    /** @var array<string, string> "tenant:proposal" => the scope link, only while a copy is issued */
    private static array $links = [];

    private const HEAD = [
        'number' => ['fields.proposal.number', 'Proposal number', 'PRP-0042'],
        'title' => ['fields.proposal.title', 'What it is for', 'Ordering app'],
        'customer' => ['fields.proposal.customer', 'Customer', 'Example Bakery'],
        'contact' => ['fields.proposal.contact', 'Contact person', 'Ibrahim Mansour'],
        'issued_on' => ['fields.proposal.issuedOn', 'Proposal date', '3 December 2026'],
        'issued_on_ar' => ['fields.proposal.issuedOnAr', 'Proposal date (Arabic)', '2026-12-03'],
        'valid_until' => ['fields.proposal.validUntil', 'Valid until', '13 December 2026'],
        'valid_until_ar' => ['fields.proposal.validUntilAr', 'Valid until (Arabic)', '2026-12-13'],
        'currency' => ['fields.proposal.currency', 'Currency', 'JOD'],
        'net' => ['fields.proposal.net', 'Price before tax', 'JOD 1,375.000'],
        'tax' => ['fields.proposal.tax', 'Sales tax', 'JOD 220.000'],
        'total' => ['fields.proposal.total', 'Total with tax', 'JOD 1,595.000'],
        'total_words_en' => ['fields.proposal.totalWordsEn', 'Total in words (English)', 'One thousand five hundred ninety-five Jordanian dinars'],
        'total_words_ar' => ['fields.proposal.totalWordsAr', 'Total in words (Arabic)', 'ألف وخمسمئة وخمسة وتسعون دينارًا أردنيًا'],
        'prepared_by' => ['fields.proposal.preparedBy', 'Prepared by', 'Amro Saleh'],
        'link' => ['fields.proposal.link', 'Link to the full scope', 'https://app.whity.dev/proposal-scope/…'],
    ];

    private const LISTS = [
        'rows.*.no' => ['fields.proposal.rowNumber', 'Number (a row each)', '1'],
        'rows.*.option' => ['fields.proposal.rowOption', 'Option (a row each)', 'App foundation'],
        'rows.*.option_ar' => ['fields.proposal.rowOptionAr', 'Option in Arabic (a row each)', 'أساس التطبيق'],
        'rows.*.hours' => ['fields.proposal.rowHours', 'Hours (a row each)', '30'],
        'rows.*.price' => ['fields.proposal.rowPrice', 'Price (a row each)', '1,005.000'],
        'rows.*.shared' => ['fields.proposal.rowShared', 'Shared work (a row each)', '−402.000'],
        'rows.*.credit' => ['fields.proposal.rowCredit', 'Credit (a row each)', '−603.000'],
        'rows.*.net' => ['fields.proposal.rowNet', 'Net price (a row each)', '402.000'],
        'rows.count' => ['fields.proposal.rowCount', 'Number of rows', '5'],
        'totals.*.label' => ['fields.proposal.totalLabel', 'Total line (a row each)', 'Price before tax'],
        'totals.*.label_ar' => ['fields.proposal.totalLabelAr', 'Total line in Arabic (a row each)', 'السعر قبل الضريبة'],
        'totals.*.amount' => ['fields.proposal.totalAmount', "Total line's amount (a row each)", 'JOD 1,375.000'],
        'totals.count' => ['fields.proposal.rowCount', 'Number of rows', '5'],
        'phases.*.name' => ['fields.proposal.phaseName', 'Phase (a row each)', 'First launch'],
        'phases.*.name_ar' => ['fields.proposal.phaseNameAr', 'Phase in Arabic (a row each)', 'الإطلاق الأول'],
        'phases.*.net' => ['fields.proposal.phaseNet', 'Phase before tax (a row each)', 'JOD 1,107.000'],
        'phases.*.tax' => ['fields.proposal.phaseTax', "Phase's tax (a row each)", 'JOD 177.120'],
        'phases.*.total' => ['fields.proposal.phaseTotal', 'Phase with tax (a row each)', 'JOD 1,284.120'],
        'phases.count' => ['fields.proposal.rowCount', 'Number of rows', '2'],
        'costs.*.provider' => ['fields.proposal.costProvider', 'Provider (a row each)', 'Example Hosting'],
        'costs.*.item' => ['fields.proposal.costItem', 'Outside service (a row each)', 'Server'],
        'costs.*.item_ar' => ['fields.proposal.costItemAr', 'Outside service in Arabic (a row each)', 'خادم'],
        'costs.*.price' => ['fields.proposal.costPrice', "Provider's price (a row each)", 'USD 9.00 a month'],
        'costs.*.price_ar' => ['fields.proposal.costPriceAr', "Provider's price in Arabic (a row each)", 'USD 9.00 في الشهر'],
        'costs.*.checked' => ['fields.proposal.costChecked', 'Price checked on (a row each)', '1 December 2026'],
        'costs.count' => ['fields.proposal.rowCount', 'Number of rows', '2'],
        'terms.*.no' => ['fields.proposal.termNumber', 'Term number (a row each)', '1'],
        'terms.*.text' => ['fields.proposal.term', 'Term (a row each)', 'Each phase is its own contract.'],
        'terms.*.text_ar' => ['fields.proposal.termAr', 'Term in Arabic (a row each)', 'كل مرحلة عقد مستقل.'],
        'terms.count' => ['fields.proposal.rowCount', 'Number of rows', '6'],
        'scope.*.part' => ['fields.proposal.scopePart', 'Scope part (a row each)', 'Includes'],
        'scope.*.part_ar' => ['fields.proposal.scopePartAr', 'Scope part in Arabic (a row each)', 'يشمل'],
        'scope.*.text' => ['fields.proposal.scopeText', 'Scope text (a row each)', 'Sign-in by phone; a basket; order history'],
        'scope.*.text_ar' => ['fields.proposal.scopeTextAr', 'Scope text in Arabic (a row each)', 'الدخول برقم الهاتف؛ سلة؛ سجل الطلبات'],
        'scope.count' => ['fields.proposal.rowCount', 'Number of rows', '12'],
    ];

    /** @param \Closure(): Proposals $proposals built when first needed */
    public function __construct(
        PDO $db,
        private readonly \Closure $proposals,
        ?SettingsService $settings = null,
        ?FieldLabels $labels = null,
    ) {
        parent::__construct($db, $settings, $labels);
    }

    /**
     * Runs $issue with the proposal's scope link known to this provider; it is
     * forgotten afterwards, whatever happens.
     *
     * @template T
     * @param callable(): T $issue
     * @return T
     */
    public static function withLink(int $tenantId, int $proposalId, string $link, callable $issue): mixed
    {
        $key = $tenantId . ':' . $proposalId;
        self::$links[$key] = $link;
        try {
            return $issue();
        } finally {
            unset(self::$links[$key]);
        }
    }

    public function recordType(): string
    {
        return self::RECORD_TYPE;
    }

    public function recordLabel(): string
    {
        return $this->labels->get('fields.proposal.record', 'Proposal');
    }

    public function groups(int $tenantId): array
    {
        return [
            ['group' => $this->labels->get('fields.proposal.group', 'Proposal'), 'items' => $this->items('proposal', self::HEAD, $tenantId)],
            ['group' => $this->labels->get('fields.proposal.lists', 'Proposal tables'), 'items' => $this->items('proposal', self::LISTS, $tenantId)],
        ];
    }

    public function values(int $tenantId, int $callerId, callable $hasPermission, ?string $recordId): ?array
    {
        $id = $recordId !== null ? self::digits($recordId) : null;
        if ($id === null || !$hasPermission(CorePermissions::PROPOSALS_READ)) {
            return null;
        }
        try {
            $p = ($this->proposals)()->get($tenantId, $id);
        } catch (ProposalsRejectedException) {
            return null;
        }
        $currency = (string) $p['currency'];
        $total = (int) $p['totals']['total_minor'];
        $issued = $p['sent_at'] ?? $p['created_at'];
        $customer = $p['company_name'] ?? $p['contact_name'];
        $months = $this->arabicMonths($tenantId);
        $none = $p['tax_over'] ? ProposalFacts::withoutTax((string) $p['language']) : null;
        $tax = static fn (int $minor): ?string => $none['tax'] ?? self::money($minor, $currency);
        $withTax = static function (int $minor) use ($none, $currency): ?string {
            $amount = self::money($minor, $currency);

            return $amount === null || $none === null ? $amount : $amount . ' ' . $none['amount'];
        };
        $values = [
            'proposal.number' => $p['number'],
            'proposal.title' => self::text($p['title']),
            'proposal.customer' => self::text($customer),
            'proposal.contact' => $customer === $p['contact_name'] ? null : self::text($p['contact_name']),
            'proposal.issued_on' => self::date($issued),
            'proposal.issued_on_ar' => self::date($issued, $months),
            'proposal.valid_until' => self::date($p['valid_until']),
            'proposal.valid_until_ar' => self::date($p['valid_until'], $months),
            'proposal.currency' => $currency,
            'proposal.net' => self::money((int) $p['totals']['net_minor'], $currency),
            'proposal.tax' => $tax((int) $p['totals']['tax_minor']),
            'proposal.total' => $withTax($total),
            'proposal.total_words_en' => AmountInWords::write($total, $currency, 'en'),
            'proposal.total_words_ar' => AmountInWords::write($total, $currency, 'ar'),
            'proposal.prepared_by' => self::text($p['created_by_name']),
            'proposal.link' => self::$links[$tenantId . ':' . $id] ?? null,
        ];

        $options = [];
        $phases = [];
        $scope = [];
        $number = 0;
        foreach ($p['contracts'] as $contract) {
            $name = ProposalFacts::both($contract['names']);
            $name = $name['en'] === '' ? ['en' => (string) $p['title'], 'ar' => (string) $p['title']] : $name;
            $phases[] = [
                'name' => $name['en'], 'name_ar' => $name['ar'], 'net' => self::money((int) $contract['totals']['net_minor'], $currency),
                'tax' => $tax((int) $contract['totals']['tax_minor']), 'total' => $withTax((int) $contract['totals']['total_minor']),
            ];
            if (count($p['contracts']) > 1) {
                $options[] = ['option' => $name['en'], 'option_ar' => $name['ar']];
                $scope[] = ['part' => 'Phase', 'part_ar' => 'المرحلة', 'text' => $name['en'], 'text_ar' => $name['ar']];
            }
            foreach ($p['items'] as $item) {
                if ($item['contract'] !== $contract['key']) {
                    continue;
                }
                ++$number;
                $v = $item['version'];
                $option = ProposalFacts::both($v['names']);
                $options[] = [
                    'no' => (string) $number, 'option' => $option['en'], 'option_ar' => $option['ar'],
                    'hours' => $v['pricing'] === 'hours' ? ProposalFacts::hours((int) $item['minutes']) : null,
                    'price' => self::plain((int) $item['list_price_minor'], $currency),
                    'shared' => $item['reuse_minor'] > 0 ? self::plain(-(int) $item['reuse_minor'], $currency) : null,
                    'credit' => $item['credit_minor'] > 0 ? self::plain(-(int) $item['credit_minor'], $currency) : null,
                    'net' => self::plain((int) $item['price_minor'], $currency),
                ];
                $summary = ProposalFacts::both($v['summary']);
                $scope[] = [
                    'part' => 'Option ' . $number, 'part_ar' => 'البند ' . $number,
                    'text' => $option['en'] . ($summary['en'] !== '' ? ': ' . self::inline($summary['en'], 'en') : ''),
                    'text_ar' => $option['ar'] . ($summary['ar'] !== '' ? ': ' . self::inline($summary['ar'], 'ar') : ''),
                ];
                foreach ([['includes', 'Includes', 'يشمل'], ['excludes', 'Not included', 'لا يشمل'], ['limits', 'Accepted limits', 'حدود مقبولة']] as [$field, $en, $ar]) {
                    $text = ProposalFacts::both($v[$field]);
                    if ($text['en'] !== '') {
                        $scope[] = ['part' => $en, 'part_ar' => $ar, 'text' => self::inline($text['en'], 'en'), 'text_ar' => self::inline($text['ar'], 'ar')];
                    }
                }
            }
        }
        $costs = [];
        foreach ($p['running_costs'] as $cost) {
            $item = ProposalFacts::both($cost['items']);
            $price = ProposalFacts::runningCost($cost);
            $years = ProposalFacts::overTime($cost);
            if ($years !== null) {
                $price = ['en' => $price['en'] . '. ' . $years['en'], 'ar' => $price['ar'] . '. ' . $years['ar']];
            }
            $costs[] = [
                'provider' => $cost['provider'], 'item' => $item['en'], 'item_ar' => $item['ar'], 'price' => $price['en'], 'price_ar' => $price['ar'],
                'checked' => $cost['provider_quoted'] ? null : self::date($cost['checked_on']),
            ];
        }
        // The providers together, where there is more than one to add up.
        foreach (count($costs) > 1 ? $p['cost_plan'] : [] as $total) {
            $years = ProposalFacts::overTime($total);
            if ($years !== null) {
                $costs[] = [
                    'provider' => null, 'item' => $total['complete'] ? 'All of them' : 'All that have a price', 'item_ar' => $total['complete'] ? 'جميعها' : 'كل ما له سعر',
                    'price' => $years['en'], 'price_ar' => $years['ar'], 'checked' => null,
                ];
            }
        }
        if ($costs === []) {
            $costs[] = ['item' => 'No outside services are needed', 'item_ar' => 'لا حاجة إلى خدمات خارجية'];
        }
        $totals = array_map(static fn (array $t): array => ['label' => $t['en'], 'label_ar' => $t['ar'], 'amount' => self::money($t['minor'], $currency)], ProposalFacts::totals($p['totals'], (int) $p['tax_bp'], $none !== null));
        if ($none !== null) {
            $totals[] = ['label' => $none['note']['en'], 'label_ar' => $none['note']['ar'], 'amount' => null];
        }
        $terms = [];
        foreach (ProposalFacts::terms($p, $months) as $i => $term) {
            $terms[] = ['no' => (string) ($i + 1), 'text' => self::inline($term['en'], 'en'), 'text_ar' => self::inline($term['ar'], 'ar')];
        }
        foreach (['rows' => $options, 'totals' => $totals, 'phases' => $phases, 'costs' => $costs, 'terms' => $terms, 'scope' => $scope] as $list => $rows) {
            $columns = array_map(static fn (string $path): string => substr($path, strlen($list) + 3), array_filter(array_keys(self::LISTS), static fn (string $path): bool => str_starts_with($path, $list . '.*.')));
            foreach ($rows as $i => $row) {
                foreach ($columns as $column) {
                    $values['proposal.' . $list . '.' . ($i + 1) . '.' . $column] = str_ends_with($column, '_ar') ? self::rightToLeft($row[$column] ?? null) : $row[$column] ?? null;
                }
            }
            $values['proposal.' . $list . '.count'] = (string) count($rows);
        }

        return ['label' => ($p['number'] ?? 'Draft proposal') . ' · ' . $customer, 'values' => $values];
    }

    public function records(int $tenantId, int $callerId, callable $hasPermission, string $query, int $limit): array
    {
        if (!$hasPermission(CorePermissions::PROPOSALS_READ)) {
            return [];
        }
        $q = trim($query);
        $rows = $this->rows(
            "SELECT p.id, p.number, p.title, c.name FROM prop_proposals p JOIN contacts c ON c.tenant_id = p.tenant_id AND c.id = p.contact_id
              WHERE p.tenant_id = :tenant_id
                AND (:q = '' OR LOWER(COALESCE(p.number, '')) LIKE :like_number OR LOWER(p.title) LIKE :like_title OR LOWER(c.name) LIKE :like_name)
              ORDER BY p.id DESC LIMIT " . max(1, min($limit, 50)),
            [':tenant_id' => $tenantId, ':q' => $q, ':like_number' => '%' . mb_strtolower($q) . '%', ':like_title' => '%' . mb_strtolower($q) . '%', ':like_name' => '%' . mb_strtolower($q) . '%']
        );

        return array_map(static fn (array $r): array => ['id' => (string) $r['id'], 'label' => ($r['number'] ?? 'Draft') . ' · ' . $r['title'] . ' · ' . $r['name']], $rows);
    }

    /** "1,005.000" or "−402.000": an amount whose currency is written above the table. */
    private static function plain(int $minor, string $currency): string
    {
        $exponent = Currency::exponentFor($currency);
        $divisor = 10 ** $exponent;
        $size = abs($minor);

        return ($minor < 0 ? "\u{2212}" : '') . number_format(intdiv($size, $divisor), 0, '.', ',')
            . ($exponent === 0 ? '' : '.' . str_pad((string) ($size % $divisor), $exponent, '0', STR_PAD_LEFT));
    }

    /**
     * Arabic that keeps its own order wherever it is printed: beside the English
     * one, a number or a full stop would otherwise move to the wrong end.
     */
    private static function rightToLeft(?string $text): ?string
    {
        return $text === null || $text === '' ? $text : "\u{2067}" . $text . "\u{2069}";
    }

    /** A list written a line each, as one run of text: a table cell has no line breaks on paper. */
    private static function inline(string $text, string $lang): string
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim((string) preg_replace('/^\s*[-*•–]\s+/u', '', $line));
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        $out = '';
        foreach ($lines as $i => $line) {
            // A line that already ends a sentence needs no separator.
            $out .= ($i === 0 ? '' : (preg_match('/[.:;،؛!?؟]$/u', $lines[$i - 1]) === 1 ? ' ' : ($lang === 'ar' ? '؛ ' : '; '))) . $line;
        }

        return $out;
    }
}
