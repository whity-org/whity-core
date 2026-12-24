<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Proposals;

use PHPUnit\Framework\TestCase;
use Whity\Core\Proposals\Print\ProposalFacts;
use Whity\Sdk\I18n\ArabicMonths;

final class ProposalFactsTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function proposal(): array
    {
        return [
            'number' => 'PRP-0042', 'currency' => 'JOD', 'valid_until' => '2026-12-13', 'tax_bp' => 0, 'payment_terms' => [], 'deposit_bp' => 5000,
            'contracts' => [], 'items' => [], 'running_costs' => [], 'totals' => [], 'terms' => [],
        ];
    }

    public function testTheTermsNameTheMonthAsTheWorkspacesCountryDoes(): void
    {
        self::assertSame('يمكن قبول هذا العرض حتى 13 كانون الأول 2026.', ProposalFacts::terms(self::proposal(), ArabicMonths::forCountry('JO'))[0]['ar']);
        self::assertSame('يمكن قبول هذا العرض حتى 13 ديسمبر 2026.', ProposalFacts::terms(self::proposal(), ArabicMonths::forCountry('EG'))[0]['ar']);
    }

    /**
     * WHIT-1837: this is the hash an acceptance kept before the month names
     * followed the country. If it changes, every proposal accepted until now
     * says its content was altered.
     */
    public function testWhatWasSealedBeforeStillHashesTheSame(): void
    {
        self::assertSame('31d2821a375724b75287e31d440d53d8f6a60243bd6cf56f94aa61f675b61f8b', ProposalFacts::contentHash(self::proposal(), 7));
    }
}
