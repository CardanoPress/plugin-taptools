<?php

/**
 * @package ThemePlate
 */

namespace Tests\Integration;

use CardanoPress\Dependencies\GuzzleHttp\Handler\MockHandler;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use PBWebDev\CardanoPress\TapTools\Api;
use PBWebDev\CardanoPress\TapTools\Client;
use PBWebDev\CardanoPress\TapTools\Shortcode;
use ReflectionProperty;
use WP_UnitTestCase;

class ShortcodeTest extends WP_UnitTestCase
{
    private const UNIT = 'aabbcc544b4e';

    public static function set_up_before_class(): void
    {
        parent::set_up_before_class();

        if (! function_exists('cpTapTools')) {
            require_once dirname(__DIR__, 2) . '/cardanopress-taptools.php';
        }
    }

    /** @param array<int, Response> $queue */
    private function render_single_widget(array $queue): string
    {
        $post = self::factory()->post->create();

        update_post_meta($post, 'widget_display', 'single');
        update_post_meta($post, 'widget_token', self::UNIT);

        $shortcode = new Shortcode();
        $api = new ReflectionProperty(Shortcode::class, 'api');
        $client = new ReflectionProperty(Api::class, 'client');

        if (PHP_VERSION_ID < 80100) {
            $api->setAccessible(true);
            $client->setAccessible(true);
        }

        $handler = HandlerStack::create(new MockHandler($queue));
        $client->setValue($api->getValue($shortcode), new Client('tester', $handler));

        return $shortcode->doWidget(['id' => (string) $post]);
    }

    /** @return array<string, array{int, string}> */
    public function for_missing_price(): array
    {
        // Plain values: data providers run before the plugin, and with it the bundled Guzzle, is loaded.
        return [
            'failed price call' => [429, '{"error":"Too Many Requests"}'],
            'unit absent from prices' => [200, '{}'],
        ];
    }

    /** @dataProvider for_missing_price */
    public function test_single_widget_renders_nothing_without_a_price(int $status, string $body): void
    {
        $asset = new Response(200, [], '{"asset":{"symbol":"TKN"}}');
        $prices = new Response($status, [], $body);

        $this->assertSame('', trim($this->render_single_widget([$asset, $prices])));
    }

    public function test_single_widget_renders_the_price(): void
    {
        $asset = new Response(200, [], '{"asset":{"symbol":"TKN"}}');
        $prices = new Response(200, [], '{"' . self::UNIT . '":0.42}');

        $this->assertStringContainsString('<b>TKN</b>: 0.42', $this->render_single_widget([$asset, $prices]));
    }
}
