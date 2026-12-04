<?php

declare(strict_types=1);

namespace Tests\Unit\Module;

use App\Support\Module\ConfigScope;
use App\Support\Module\ModuleConfigSchema;
use Illuminate\Container\Container;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ModuleConfigSchemaTest extends TestCase
{
    private ModuleConfigSchema $schema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->schema = new ModuleConfigSchema(
            new Factory(new Translator(new ArrayLoader(), 'en'), new Container()),
        );
    }

    public function test_it_normalises_and_orders_fields(): void
    {
        $fields = $this->schema->normalize([
            ['name' => 'second', 'type' => 'text', 'order' => 2],
            ['name' => 'first', 'type' => 'text', 'order' => 1, 'required' => true],
        ], ConfigScope::Server);

        self::assertSame(['first', 'second'], array_column($fields, 'name'));
        self::assertTrue($fields[0]['required']);
    }

    public function test_a_dynamic_select_without_options_accepts_the_value(): void
    {
        $fields = $this->schema->normalize([
            ['name' => 'region', 'type' => 'select', 'options_source' => 'listRegions'],
        ], ConfigScope::Product);

        self::assertNull($this->schema->validate($fields, ['region' => 'offline-value'], 'module_config'));
    }

    public function test_a_static_select_still_validates_its_options(): void
    {
        $fields = $this->schema->normalize([
            ['name' => 'region', 'type' => 'select', 'options' => ['eu' => 'Europe']],
        ], ConfigScope::Product);

        self::assertNull($this->schema->validate($fields, ['region' => 'eu'], 'module_config'));
        self::assertNotNull($this->schema->validate($fields, ['region' => 'mars'], 'module_config'));
    }

    public function test_a_dynamic_select_with_options_validates_the_value(): void
    {
        $fields = $this->schema->normalize([
            ['name' => 'region', 'type' => 'select', 'options_source' => 'listRegions', 'options' => ['eu' => 'Europe']],
        ], ConfigScope::Product);

        self::assertNull($this->schema->validate($fields, ['region' => 'eu'], 'module_config'));
        self::assertNotNull($this->schema->validate($fields, ['region' => 'mars'], 'module_config'));
    }

    public function test_it_rejects_duplicate_fields(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->schema->normalize([
            ['name' => 'endpoint'],
            ['name' => 'endpoint'],
        ], ConfigScope::Server);
    }

    public function test_it_rejects_unknown_types(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->schema->normalize([
            ['name' => 'endpoint', 'type' => 'hologram'],
        ], ConfigScope::Server);
    }

    public function test_server_scope_rejects_secrets_and_gateway_scope_allows_them(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->schema->normalize([
            ['name' => 'api_key', 'type' => 'password'],
        ], ConfigScope::Server);
    }

    public function test_gateway_scope_marks_password_fields_secret(): void
    {
        $fields = $this->schema->normalize([
            ['name' => 'api_key', 'type' => 'password'],
        ], ConfigScope::Gateway);

        self::assertTrue($fields[0]['secret']);
        self::assertSame(['api_key'], $this->schema->secretNames($fields));
    }

    public function test_it_validates_required_and_url_fields(): void
    {
        $fields = $this->schema->normalize([
            ['name' => 'endpoint', 'type' => 'url', 'required' => true],
        ], ConfigScope::Server);

        self::assertNotNull($this->schema->validate($fields, [], 'settings'));
        self::assertNull($this->schema->validate($fields, ['endpoint' => 'https://api.example/v1'], 'settings'));
        self::assertNotNull($this->schema->validate($fields, ['endpoint' => 'not-a-url'], 'settings'));
    }

    public function test_it_validates_dotted_fields_in_flat_and_nested_shape(): void
    {
        $fields = $this->schema->normalize([
            ['name' => 'limits.quota_bytes', 'type' => 'bytes', 'required' => true],
        ], ConfigScope::Product);

        self::assertNull($this->schema->validate($fields, ['limits.quota_bytes' => '1024'], 'module_config'));
        self::assertNull($this->schema->validate(
            $fields,
            ['module_config' => ['limits' => ['quota_bytes' => '1024']]],
            'module_config',
        ));
        self::assertNotNull($this->schema->validate(
            $fields,
            ['module_config' => ['limits' => ['quota_bytes' => 'abc']]],
            'module_config',
        ));
    }

    public function test_visible_if_controls_required_validation(): void
    {
        $fields = $this->schema->normalize([
            ['name' => 'mode', 'type' => 'select', 'options' => ['test' => 'Test', 'live' => 'Live']],
            ['name' => 'token', 'type' => 'text', 'required' => true, 'visible_if' => ['field' => 'mode', 'equals' => 'live']],
        ], ConfigScope::Gateway);

        self::assertNull($this->schema->validate($fields, ['mode' => 'test'], 'gateway'));
        self::assertNotNull($this->schema->validate($fields, ['mode' => 'live'], 'gateway'));
        self::assertNull($this->schema->validate($fields, ['mode' => 'live', 'token' => 'abc'], 'gateway'));
    }

    public function test_a_blank_secret_keeps_the_stored_value(): void
    {
        $fields = $this->schema->normalize([
            ['name' => 'api_key', 'type' => 'password', 'required' => true],
        ], ConfigScope::Gateway);

        self::assertNull($this->schema->validate($fields, ['api_key' => ''], 'gateway', ['api_key' => 'old']));
        self::assertNull($this->schema->validate($fields, [], 'gateway', ['api_key' => 'old']));
        self::assertNotNull($this->schema->validate($fields, [], 'gateway'));
        self::assertNull($this->schema->validate($fields, ['api_key' => 'new'], 'gateway'));
    }

    public function test_select_and_boolean_validation(): void
    {
        $fields = $this->schema->normalize([
            ['name' => 'region', 'type' => 'select', 'options' => ['eu' => 'EU', 'us' => 'US']],
            ['name' => 'enabled', 'type' => 'bool'],
        ], ConfigScope::Server);

        self::assertNull($this->schema->validate($fields, ['region' => 'eu', 'enabled' => '1'], 'settings'));
        self::assertNotNull($this->schema->validate($fields, ['region' => 'mars'], 'settings'));
        self::assertNotNull($this->schema->validate($fields, ['enabled' => 'maybe'], 'settings'));
    }

    public function test_extract_coerces_and_stores_nested_values(): void
    {
        $fields = $this->schema->normalize([
            ['name' => 'limits.quota_bytes', 'type' => 'bytes'],
            ['name' => 'enabled', 'type' => 'bool'],
            ['name' => 'mode', 'type' => 'text'],
        ], ConfigScope::Product);

        $values = $this->schema->extract($fields, [
            'limits' => ['quota_bytes' => '2048'],
            'enabled' => '1',
        ], [], true);

        self::assertSame(2048, data_get($values, 'limits.quota_bytes'));
        self::assertTrue(data_get($values, 'enabled'));
        self::assertArrayNotHasKey('mode', $values);
    }

    public function test_extract_omits_a_blank_secret_and_defaults_a_missing_boolean(): void
    {
        $fields = $this->schema->normalize([
            ['name' => 'api_key', 'type' => 'password'],
            ['name' => 'enabled', 'type' => 'bool'],
        ], ConfigScope::Gateway);

        $values = $this->schema->extract($fields, ['api_key' => ''], ['api_key' => 'old']);

        self::assertArrayNotHasKey('api_key', $values);
        self::assertFalse($values['enabled']);
    }

    public function test_it_masks_secrets_and_keeps_other_values(): void
    {
        $fields = $this->schema->normalize([
            ['name' => 'api_key', 'type' => 'password'],
            ['name' => 'region', 'type' => 'text'],
        ], ConfigScope::Gateway);

        $masked = $this->schema->mask($fields, ['api_key' => 'secret', 'region' => 'eu']);

        self::assertNull($masked['api_key']);
        self::assertSame('eu', $masked['region']);
    }

    public function test_a_read_only_field_is_neither_validated_nor_taken_from_the_form(): void
    {
        $fields = $this->schema->normalize([
            ['name' => 'locked', 'label' => 'Locked', 'type' => 'bool', 'read_only' => true],
            ['name' => 'region', 'label' => 'Region', 'type' => 'text', 'required' => true, 'read_only' => true],
            ['name' => 'note', 'label' => 'Note', 'type' => 'text'],
        ], ConfigScope::Server);

        // Nothing posted for either read-only field: no error, and the disabled
        // checkbox is not turned into false.
        self::assertNull($this->schema->validate($fields, ['settings' => ['note' => 'x']], 'settings', ['locked' => true, 'region' => 'eu']));
        self::assertSame(['note' => 'x'], $this->schema->extract($fields, ['note' => 'x'], ['locked' => true, 'region' => 'eu']));

        // A forged value is not taken either.
        self::assertSame(['note' => 'y'], $this->schema->extract($fields, ['note' => 'y', 'locked' => '0', 'region' => 'us'], ['locked' => true, 'region' => 'eu']));
    }
}
