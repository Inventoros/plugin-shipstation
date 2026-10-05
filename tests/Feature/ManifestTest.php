<?php

declare(strict_types=1);

namespace Inventoros\Plugins\ShipStation\Tests\Feature;

use App\Services\Plugins\PluginRequirements;
use Inventoros\Plugins\ShipStation\ShipStationPlugin;
use Inventoros\Plugins\ShipStation\Tests\TestCase;

final class ManifestTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/plugin.json'), true);
        $this->assertIsArray($manifest, 'plugin.json must be a JSON object');

        return $manifest;
    }

    public function test_the_folder_is_named_after_the_slug(): void
    {
        $this->assertSame(ShipStationPlugin::SLUG, basename(dirname(__DIR__, 2)));
        $this->assertMatchesRegularExpression('/^[a-z0-9][a-z0-9-]{0,63}$/', ShipStationPlugin::SLUG, 'marketplace slug rule');
    }

    public function test_the_manifest_has_the_required_fields_and_a_semantic_version(): void
    {
        $manifest = $this->manifest();

        foreach (['name', 'description', 'version', 'author', 'requires', 'requires_php', 'main_file'] as $field) {
            $this->assertNotEmpty($manifest[$field] ?? null, "plugin.json needs \"{$field}\"");
        }

        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/', $manifest['version']);
        $this->assertSame('Inventoros\\Plugins\\ShipStation', $manifest['inventoros']['namespace']);
        $this->assertSame('plg_shipstation_', $manifest['inventoros']['table_prefix']);
    }

    public function test_this_inventoros_meets_the_declared_requirements(): void
    {
        PluginRequirements::assertMet($this->manifest(), 'ShipStation');
        $this->addToAssertionCount(1);
    }

    public function test_the_ui_bundle_is_built(): void
    {
        $ui = $this->manifest()['ui'];
        $dist = dirname(__DIR__, 2).'/dist/';

        $this->assertFileExists($dist.$ui['entry'], 'run: cd ui && npm ci && npm run build');
        foreach ($ui['styles'] as $style) {
            $this->assertFileExists($dist.$style);
        }
    }

    public function test_every_route_is_in_the_plugin_namespace(): void
    {
        $ours = 0;

        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            $controller = (string) ($route->getAction('controller') ?? '');
            $isOurs = str_starts_with($name, 'plg.shipstation.') || str_starts_with($controller, 'Inventoros\\Plugins\\ShipStation\\');

            if (! $isOurs) {
                continue;
            }

            $ours++;
            $this->assertStringStartsWith('plg.shipstation.', $name, "{$route->uri()} is named in the plugin namespace");
            $this->assertMatchesRegularExpression('#^(p/shipstation(/|$)|api/v1/plugins/shipstation/|webhooks/plugins/shipstation/)#', $route->uri(), "{$name} sits under the plugin's URI prefixes");
        }

        $this->assertGreaterThanOrEqual(17, $ours, 'three pages, thirteen actions and the webhook inbox');
    }

    public function test_every_translation_key_the_server_names_exists_in_english(): void
    {
        $messages = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/ui/src/locales/en.json'), true);
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/src/ShipStationPlugin.php');

        preg_match_all("/'(?:label_key|title_key)' => '([^']+)'/", $source, $keys);
        $this->assertNotEmpty($keys[1]);

        foreach ($keys[1] as $key) {
            $this->assertStringStartsWith('plugins.shipstation.', $key);
            $relative = substr($key, strlen('plugins.shipstation.'));
            $this->assertIsString(data_get($messages, $relative), "{$key} is missing from ui/src/locales/en.json");
        }

        foreach (['view', 'manage'] as $ability) {
            $this->assertIsString(data_get($messages, "permissions.{$ability}.label"), "role editor label of shipstation.{$ability}");
            $this->assertIsString(data_get($messages, "permissions.{$ability}.description"));
        }
    }

    public function test_every_locale_has_the_same_keys_as_english(): void
    {
        $flatten = static function (array $tree, string $prefix = '') use (&$flatten): array {
            $keys = [];
            foreach ($tree as $key => $value) {
                $keys = array_merge($keys, is_array($value) ? $flatten($value, $prefix.$key.'.') : [$prefix.$key]);
            }

            return $keys;
        };

        $root = dirname(__DIR__, 2);
        $english = $flatten(json_decode((string) file_get_contents($root.'/ui/src/locales/en.json'), true));
        $server = array_keys(require $root.'/lang/en/messages.php');
        sort($english);
        sort($server);

        foreach (glob($root.'/ui/src/locales/*.json') as $file) {
            $keys = $flatten(json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR));
            sort($keys);
            $this->assertSame($english, $keys, basename($file).' has the same keys as en.json');
        }

        foreach (glob($root.'/lang/*/messages.php') as $file) {
            $keys = array_keys(require $file);
            sort($keys);
            $this->assertSame($server, $keys, $file.' has the same keys as lang/en');
        }
    }

    public function test_every_table_the_plugin_creates_carries_its_prefix(): void
    {
        foreach (glob(dirname(__DIR__, 2).'/database/migrations/*.php') as $file) {
            $this->assertStringContainsString('_plg_shipstation_', basename($file), 'migration file names carry the prefix');

            preg_match_all("/Schema::create\\('([^']+)'/", (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $table) {
                $this->assertStringStartsWith('plg_shipstation_', $table);
            }
        }
    }
}
