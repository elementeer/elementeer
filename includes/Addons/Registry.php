<?php

declare(strict_types=1);

namespace Elementeer\MCP\Addons;

use Elementeer\MCP\Api\AddonToolDescriptors;

/**
 * Addon Registry — allows external plugins to register as Elementeer add-ons.
 *
 * Registered addons are exposed via GET /addons/detailed and mount their REST
 * routes under the Elementeer namespace via the elementeer_register_addons hook.
 */
final class Registry {

    /**
     * @var array<string, array{
     *     label: string,
     *     version: string,
     *     capabilities: string[],
     *     controllers: array,
     *     registered_at: string,
     *     route_prefix: ?string,
     *     tools: list<array<string, mixed>>,
     *     tool_errors: list<array{code: string, message: string}>
     * }>
     */
    private array $addons = [];

    private static ?self $instance = null;

    public static function get_instance(): self {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Register an addon and validate any declared route_prefix and tool descriptors.
     *
     * @param string               $slug   Unique addon slug (e.g. 'voxel').
     * @param array<string, mixed> $config { label, version, capabilities, controllers, route_prefix, tools }
     */
    public function register(string $slug, array $config): void {
        if (isset($this->addons[$slug])) {
            error_log(sprintf('[Elementeer AddonRegistry] Addon "%s" already registered — skipping.', $slug));
            return;
        }

        if (!AddonToolDescriptors::is_valid_slug($slug)) {
            error_log(sprintf(
                '[Elementeer AddonRegistry] Invalid addon slug "%s" — skipping.',
                AddonToolDescriptors::sanitize_error_message($slug)
            ));
            return;
        }

        AddonToolDescriptors::clear_for_addon($slug);

        $routePrefixResult = AddonToolDescriptors::resolve_and_validate_route_prefix(
            $slug,
            $config,
            $this->addons
        );

        $routePrefix = null;
        $tools       = [];
        $toolErrors  = [];

        if (\is_wp_error($routePrefixResult)) {
            $this->record_tool_error($toolErrors, 'route_prefix', $slug, $routePrefixResult);
        } else {
            $routePrefix = $routePrefixResult;

            if (\array_key_exists('tools', $config)) {
                $registered = AddonToolDescriptors::register($slug, $config['tools'], $routePrefix);
                if (\is_wp_error($registered)) {
                    $this->record_tool_error($toolErrors, 'tool descriptors', $slug, $registered);
                } else {
                    $tools = $registered;
                }
            }
        }

        $label   = $config['label'] ?? $slug;
        $version = $config['version'] ?? '0.0.0';

        $this->addons[$slug] = [
            'label'         => sanitize_text_field(\is_scalar($label) ? (string) $label : $slug),
            'version'       => sanitize_text_field(\is_scalar($version) ? (string) $version : '0.0.0'),
            'capabilities'  => array_map('sanitize_text_field', (array) ($config['capabilities'] ?? [])),
            'controllers'   => \is_array($config['controllers'] ?? null) ? $config['controllers'] : [],
            'registered_at' => gmdate('c'),
            'route_prefix'  => $routePrefix,
            'tools'         => $tools,
            'tool_errors'   => $toolErrors,
        ];

        // Hook: fire so addon-specific bootstrap can run.
        if (\function_exists('do_action')) {
            do_action('elementeer_addon_registered', $slug, $this->addons[$slug]);
        }
    }

    /**
     * Sanitize, log, and append an addon registration validation error.
     *
     * @param list<array{code: string, message: string}> $toolErrors
     */
    private function record_tool_error(array &$toolErrors, string $subject, string $slug, \WP_Error $error): void {
        $sanitized    = AddonToolDescriptors::sanitize_error_message($error->get_error_message());
        $toolErrors[] = [
            'code'    => (string) $error->get_error_code(),
            'message' => $sanitized,
        ];
        error_log(sprintf(
            '[Elementeer AddonRegistry] Rejected %s for "%s": %s',
            $subject,
            $slug,
            $sanitized
        ));
    }

    /**
     * Gibt alle registrierten Addons zurück.
     *
     * @return array<string, array>
     */
    public function get_addons(): array {
        return $this->addons;
    }

    /**
     * Gibt ein einzelnes Addon zurück oder null.
     */
    public function get_addon(string $slug): ?array {
        return $this->addons[$slug] ?? null;
    }

    /**
     * Prüft ob mindestens ein Addon registriert ist.
     */
    public function has_addons(): bool {
        return !empty($this->addons);
    }

    /**
     * Gibt alle registrierten Capabilities über alle Addons zurück.
     *
     * @return string[]
     */
    public function get_all_capabilities(): array {
        $caps = [];
        foreach ($this->addons as $addon) {
            foreach ($addon['capabilities'] as $cap) {
                $caps[] = $cap;
            }
        }
        return array_unique($caps);
    }
}
