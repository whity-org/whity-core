<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\FormFieldsApiHandler;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRenderer;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\GuidedMode;
use Whity\Core\Form\PrefillResolver;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;

/**
 * The guided way to fill a form (WHIT-1688, beta): off until a workspace turns it
 * on, told to the fill pages through the render, and a choice may carry one of a
 * fixed set of icons. Example Bakery, invented.
 */
final class FormGuidedModeRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const OTHER_TENANT = 2;

    private PDO $pdo;
    private FormRepository $forms;
    private FormFieldRepository $fields;
    private SettingsService $settings;
    private FormRenderer $renderer;
    private int $formId;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (2, 'Northwind Mill', 'northwind-mill')");

        $this->forms = new FormRepository($this->pdo);
        $this->fields = new FormFieldRepository($this->pdo);
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->renderer = new FormRenderer($this->fields, new PrefillResolver($this->pdo), $this->settings);
        $this->formId = $this->forms->create(self::TENANT, 'supplier_request', ['en' => 'Supplier request'], null, null, null);

        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    /** @return array<string, mixed> */
    private function rendered(): array
    {
        return $this->renderer->render(self::TENANT, null, $this->forms->find(self::TENANT, $this->formId) ?? []);
    }

    public function testItIsOffUntilTheWorkspaceTurnsItOn(): void
    {
        self::assertFalse($this->rendered()['guided_mode']);

        $this->settings->setTenant(self::TENANT, SettingsRegistry::FORMS_GUIDED_MODE, 'true');

        self::assertTrue($this->rendered()['guided_mode']);
        // Per workspace: the other one still has it off.
        self::assertFalse(GuidedMode::on($this->settings, self::OTHER_TENANT));
    }

    public function testWithoutSettingsToAskItIsOff(): void
    {
        $renderer = new FormRenderer($this->fields, new PrefillResolver($this->pdo));
        $this->settings->setTenant(self::TENANT, SettingsRegistry::FORMS_GUIDED_MODE, 'true');

        self::assertFalse($renderer->render(self::TENANT, null, $this->forms->find(self::TENANT, $this->formId) ?? [])['guided_mode']);
    }

    public function testAChoiceKeepsAKnownIconAndDropsAnUnknownOne(): void
    {
        $api = new FormFieldsApiHandler($this->forms, $this->fields);
        $body = [
            'field_key' => 'organic',
            'field_type' => 'select',
            'label' => ['en' => 'Organic flour'],
            'options' => [
                ['value' => 'yes', 'label' => ['en' => 'Yes'], 'icon' => 'check'],
                ['value' => 'no', 'label' => ['en' => 'No'], 'icon' => 'rocket'],
                ['value' => 'n_a', 'label' => ['en' => 'N/A']],
            ],
        ];
        $response = $api->create(
            new Request('POST', '/api/forms/' . $this->formId . '/fields', [], json_encode($body, JSON_THROW_ON_ERROR)),
            ['id' => (string) $this->formId],
        );
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $options = $this->rendered()['fields'][0]['options'];
        self::assertSame('check', $options[0]['icon'] ?? null);
        self::assertArrayNotHasKey('icon', $options[1]);
        self::assertArrayNotHasKey('icon', $options[2]);
    }
}
