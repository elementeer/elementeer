<?php

declare(strict_types=1);

namespace Elementeer\MCP\Api;

/**
 * Registers all REST routes under /wp-json/elementeer/v1/
 */
final class Router {

    public const NAMESPACE = 'elementeer/v1';

    public const REST_NAMESPACE = 'elementeer-rest/v1';

    /**
     * Failed addon registration callbacks recorded during the most recent
     * Router::register() invocation.
     *
     * @var list<array{addon: string, status: string, error: string}>
     */
    private static array $failed_addon_registrations = [];

    /**
     * Return failed addon registrations recorded during Router::register().
     *
     * @return list<array{addon: string, status: string, error: string}>
     */
    public static function get_failed_addon_registrations(): array {
        return self::$failed_addon_registrations;
    }

    /**
     * Reset recorded addon registration failures (primarily for tests).
     */
    public static function reset_failed_addon_registrations(): void {
        self::$failed_addon_registrations = [];
    }

    /**
     * Produce a short, single-line error summary without stack traces or filesystem paths.
     */
    public static function sanitize_addon_error( \Throwable $e ): string {
        $raw = (string) $e->getMessage();

        // Drop stack trace headers and frames before taking the first non-empty line.
        $raw = (string) preg_replace( '/\bStack trace:.*$/is', '', $raw );
        $raw = (string) preg_replace( '/^\s*#\d+\s+.*$/m', '', $raw );

        $lines = preg_split( '/\r\n|\r|\n/', $raw ) ?: [];
        $clean = '';
        foreach ( $lines as $line ) {
            $trimmed = trim( $line );
            if ( '' !== $trimmed ) {
                $clean = $trimmed;
                break;
            }
        }

        // Strip inline frame markers if any remain on the first line.
        $clean = (string) preg_replace( '/\s*#0\s+.*$/', '', $clean );

        // Remove known WordPress/plugin base directory constants first.
        foreach ( [ 'ABSPATH', 'WP_CONTENT_DIR', 'WP_PLUGIN_DIR', 'ELEMENTEER_DIR' ] as $const ) {
            if ( defined( $const ) ) {
                $val = (string) constant( $const );
                if ( '' !== $val ) {
                    $clean = str_replace( $val, '[path]/', $clean );
                }
            }
        }

        // Strip "(include_path=...)" fragments and "in /path/file.php on line N" suffixes.
        $clean = (string) preg_replace( '/\s*\(include_path=[^)]*\)/i', '', $clean );
        $clean = (string) preg_replace(
            '/\s+in\s+(?:[A-Za-z]:)?[\\\\\/][^\s\'":]+(?:\s+on\s+line\s+\d+|:\d+)?/i',
            '',
            $clean
        );

        // Strip Windows drive paths, Unix absolute paths, and relative .php file paths.
        $clean = (string) preg_replace( '/[A-Za-z]:\\\\[^\s\'")>,;]+/', '[path]', $clean );
        $clean = (string) preg_replace( '/(?<![A-Za-z0-9._-])\/(?:[A-Za-z0-9._-]+\/)+[A-Za-z0-9._-]*/', '[path]', $clean );
        $clean = (string) preg_replace( '/[A-Za-z0-9._\/\\\\-]+\.php(?:\(\d+\)|:\d+)?/i', '[path]', $clean );

        // Collapse whitespace and trim.
        $clean = trim( (string) preg_replace( '/\s+/', ' ', $clean ) );

        $class_parts = explode( '\\', get_class( $e ) );
        $short_class = (string) end( $class_parts );
        $summary     = '' !== $clean ? "{$short_class}: {$clean}" : "{$short_class}: Registration failed";

        if ( strlen( $summary ) > 160 ) {
            $summary = rtrim( substr( $summary, 0, 157 ) ) . '...';
        }

        return $summary;
    }

    /**
     * Derive a safe, deterministic identifier for an addon registration callback.
     *
     * @param callable $callable
     * @param string   $fallback_key
     * @param string[] $added_slugs
     */
    private static function identify_addon_callback( callable $callable, string $fallback_key, array $added_slugs = [] ): string {
        if ( ! empty( $added_slugs ) ) {
            $id = (string) $added_slugs[0];
        } elseif ( is_array( $callable ) && 2 === count( $callable ) ) {
            $class = is_object( $callable[0] ) ? get_class( $callable[0] ) : (string) $callable[0];
            $id    = $class . '::' . (string) $callable[1];
        } elseif ( is_string( $callable ) ) {
            $id = $callable;
        } elseif ( $callable instanceof \Closure ) {
            $id = '' !== $fallback_key ? $fallback_key : 'closure';
        } elseif ( is_object( $callable ) ) {
            $id = get_class( $callable ) . '::__invoke';
        } else {
            $id = '' !== $fallback_key ? $fallback_key : 'unknown_addon';
        }

        $id = trim( (string) preg_replace( '/[\r\n]+/', ' ', $id ) );
        if ( strlen( $id ) > 120 ) {
            $id = substr( $id, 0, 120 );
        }

        return '' !== $id ? $id : 'unknown_addon';
    }

    /**
     * Log and record a failed addon registration callback.
     */
    private static function record_addon_failure( string $identifier, \Throwable $e ): void {
        $error = self::sanitize_addon_error( $e );

        error_log( sprintf(
            '[Elementeer Router] Addon registration "%s" failed: %s',
            $identifier,
            $error
        ) );

        self::$failed_addon_registrations[] = [
            'addon'  => $identifier,
            'status' => 'failed',
            'error'  => $error,
        ];
    }

    /**
     * Invoke callbacks hooked to elementeer_register_addons with per-callback
     * Throwable isolation so one broken addon cannot abort REST registration.
     */
    private static function dispatch_addon_registrations( \Elementeer\MCP\Addons\Registry $registry ): void {
        self::$failed_addon_registrations = [];

        $hook_name             = 'elementeer_register_addons';
        $hook                  = $GLOBALS['wp_filter'][ $hook_name ] ?? null;
        $callbacks_by_priority = null;

        if ( is_object( $hook ) && property_exists( $hook, 'callbacks' ) && is_array( $hook->callbacks ) ) {
            $callbacks_by_priority = $hook->callbacks;
        } elseif ( is_array( $hook ) ) {
            $callbacks_by_priority = $hook;
        }

        if ( null === $callbacks_by_priority || [] === $callbacks_by_priority ) {
            try {
                do_action( $hook_name, $registry );
            } catch ( \Throwable $e ) {
                self::record_addon_failure( $hook_name, $e );
            }
            return;
        }

        if ( ! isset( $GLOBALS['wp_actions'] ) || ! is_array( $GLOBALS['wp_actions'] ) ) {
            $GLOBALS['wp_actions'] = [];
        }
        $GLOBALS['wp_actions'][ $hook_name ] = (int) ( $GLOBALS['wp_actions'][ $hook_name ] ?? 0 ) + 1;

        if ( ! isset( $GLOBALS['wp_current_filter'] ) || ! is_array( $GLOBALS['wp_current_filter'] ) ) {
            $GLOBALS['wp_current_filter'] = [];
        }
        $GLOBALS['wp_current_filter'][] = $hook_name;

        ksort( $callbacks_by_priority, SORT_NUMERIC );

        try {
            foreach ( $callbacks_by_priority as $entries ) {
                if ( ! is_array( $entries ) ) {
                    continue;
                }
                foreach ( $entries as $callback_key => $entry ) {
                    $callable = is_array( $entry ) ? ( $entry['function'] ?? null ) : null;
                    if ( ! is_callable( $callable ) ) {
                        continue;
                    }

                    $accepted_args = ( is_array( $entry ) && isset( $entry['accepted_args'] ) )
                        ? (int) $entry['accepted_args']
                        : 1;
                    $args          = $accepted_args <= 0 ? [] : [ $registry ];
                    $before_slugs  = array_keys( $registry->get_addons() );

                    try {
                        call_user_func_array( $callable, $args );
                    } catch ( \Throwable $e ) {
                        $after_slugs = array_keys( $registry->get_addons() );
                        $added_slugs = array_values( array_diff( $after_slugs, $before_slugs ) );
                        $identifier  = self::identify_addon_callback( $callable, (string) $callback_key, $added_slugs );
                        self::record_addon_failure( $identifier, $e );
                    }
                }
            }
        } finally {
            array_pop( $GLOBALS['wp_current_filter'] );
        }
    }

    /**
     * Additively attach failed addon registration entries to GET /addons/detailed
     * without altering healthy addon entries or existing client contracts.
     *
     * @param mixed $response
     * @return mixed
     */
    private static function augment_addons_detailed_response( $response ) {
        if ( \is_wp_error( $response ) || ! ( $response instanceof \WP_REST_Response ) ) {
            return $response;
        }

        $data = $response->get_data();
        if ( ! is_array( $data ) ) {
            return $response;
        }

        $data['failed_addons'] = self::$failed_addon_registrations;

        if ( method_exists( $response, 'set_data' ) ) {
            $response->set_data( $data );
        } else {
            $response->data = $data;
        }

        return $response;
    }

    /**
     * Turn a Throwable raised inside an Elementeer REST callback into a JSON
     * error envelope (ELM-API-002). Runs after WordPress validated the request
     * and checked the route permission, so no check is bypassed.
     *
     * Filter: rest_dispatch_request.
     *
     * @param mixed           $dispatch_result Non-null when another filter already handled the request.
     * @param \WP_REST_Request $request
     * @param string          $route           Matched route regex.
     * @param array           $handler         Matched handler (callback, args, ...).
     * @return mixed
     */
    public static function guard_dispatch( $dispatch_result, $request, $route, $handler ) {
        if ( null !== $dispatch_result ) {
            return $dispatch_result;
        }

        $route = (string) $route;
        if ( ! str_starts_with( $route, '/' . self::NAMESPACE ) && ! str_starts_with( $route, '/' . self::REST_NAMESPACE ) ) {
            return null;
        }

        $callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
        if ( ! is_callable( $callback ) ) {
            return null;
        }

        try {
            return call_user_func( $callback, $request );
        } catch ( \Throwable $e ) {
            $debug   = defined( 'WP_DEBUG' ) && WP_DEBUG;
            $message = $e->getMessage();
            if ( ! $debug && defined( 'ABSPATH' ) && '' !== (string) ABSPATH ) {
                $message = str_replace( (string) ABSPATH, '', $message );
            }

            $data = [
                'status'          => 500,
                'route'           => $route,
                'exception_class' => get_class( $e ),
            ];
            if ( $debug ) {
                $data['file'] = $e->getFile();
                $data['line'] = $e->getLine();
            }

            return new \WP_Error( 'elementeer_exception', $message, $data );
        }
    }

    public static function register(): void {
        add_filter( 'rest_dispatch_request', [ self::class, 'guard_dispatch' ], 10, 4 );

        $templates = new Templates();
        $theme_builder = new ThemeBuilder();
        $translation = new Translation();

        // Templates collection
        register_rest_route( self::NAMESPACE, '/templates', [
            [
                'methods'             => 'GET',
                'callback'            => [ $templates, 'list_templates' ],
                'permission_callback' => '__return_true', // Auth handled inside callback
                'args'                => [
                    'type'     => [
                        'type'              => 'string',
                        'enum'              => [ 'page', 'section', 'container', 'widget', 'popup', 'kit', 'global-widget' ],
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'status'   => [
                        'type'              => 'string',
                        'enum'              => [ 'publish', 'draft', 'private', 'trash' ],
                        'default'           => 'publish',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'search'   => [
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'category' => [
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'page'     => [
                        'type'    => 'integer',
                        'default' => 1,
                        'minimum' => 1,
                    ],
                    'per_page' => [
                        'type'    => 'integer',
                        'default' => 20,
                        'minimum' => 1,
                        'maximum' => 100,
                ],
                ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $templates, 'create_template' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'title'    => [
                        'type'              => 'string',
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'type'     => [
                        'type'              => 'string',
                        'enum'              => [ 'page', 'section', 'container', 'widget', 'popup', 'kit', 'global-widget' ],
                        'default'           => 'page',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'status'   => [
                        'type'              => 'string',
                        'enum'              => [ 'publish', 'draft', 'private', 'trash' ],
                        'default'           => 'draft',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'elementor_data' => [
                        'type'              => 'string',
                        'sanitize_callback' => 'wp_kses_post',
                    ],
                    'categories' => [
                        'type'    => 'array',
                        'items'   => [ 'type' => 'string' ],
                        'default' => [],
                    ],
                    'tags' => [
                        'type'    => 'array',
                        'items'   => [ 'type' => 'string' ],
                        'default' => [],
                    ],
                ],
            ],
        ] );

        // ------------------------------------------------------------------ //
        // Add‑ons detection
        // ------------------------------------------------------------------ //
        $addons = new Addons();
        register_rest_route( self::NAMESPACE, '/addons', [
            [
                'methods'             => 'GET',
                'callback'            => [ $addons, 'list_addons' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/addons/detailed', [
            [
                'methods'             => 'GET',
                'callback'            => static function ( \WP_REST_Request $request ) use ( $addons ) {
                    return self::augment_addons_detailed_response( $addons->list_detailed( $request ) );
                },
                'permission_callback' => '__return_true',
            ],
        ] );

        // ------------------------------------------------------------------ //
        // Add‑on‑specific operations
        // ------------------------------------------------------------------ //
        $addon_specific = new AddonSpecific();
        register_rest_route( self::NAMESPACE, '/addons/(?P<plugin_slug>(voxel|essential-addons|elementskit|powerpack|premium-addons|happy-addons|the-plus-addons|ultimate-addons))', [
            [
                'methods'             => 'GET',
                'callback'            => [ $addon_specific, 'get_addon' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'plugin_slug' => [ 'type' => 'string', 'required' => true ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/addons/(?P<plugin_slug>(voxel|essential-addons|elementskit|powerpack|premium-addons|happy-addons|the-plus-addons|ultimate-addons))/widgets', [
            [
                'methods'             => 'GET',
                'callback'            => [ $addon_specific, 'get_addon_widgets' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'plugin_slug' => [ 'type' => 'string', 'required' => true ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/addons/(?P<plugin_slug>(voxel|essential-addons|elementskit|powerpack|premium-addons|happy-addons|the-plus-addons|ultimate-addons))/post-types', [
            [
                'methods'             => 'GET',
                'callback'            => [ $addon_specific, 'get_addon_post_types' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'plugin_slug' => [ 'type' => 'string', 'required' => true ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/addons/(?P<plugin_slug>(voxel|essential-addons|elementskit|powerpack|premium-addons|happy-addons|the-plus-addons|ultimate-addons))/capabilities', [
            [
                'methods'             => 'GET',
                'callback'            => [ $addon_specific, 'get_addon_capabilities' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'plugin_slug' => [ 'type' => 'string', 'required' => true ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/addons/(?P<plugin_slug>(voxel|essential-addons|elementskit|powerpack|premium-addons|happy-addons|the-plus-addons|ultimate-addons))/widgets/(?P<widget_id>[a-zA-Z0-9_:-]+)/toggle', [
            [
                'methods'             => 'POST',
                'callback'            => [ $addon_specific, 'toggle_widget' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'plugin_slug' => [ 'type' => 'string', 'required' => true ],
                    'widget_id'   => [ 'type' => 'string', 'required' => true ],
                    'enable'      => [ 'type' => 'boolean' ],
                ],
            ],
        ] );
        // Single template
        register_rest_route( self::NAMESPACE, '/templates/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [ $templates, 'get_template' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
            [
                'methods'             => 'PATCH',
                'callback'            => [ $templates, 'update_template' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [ $templates, 'delete_template' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
        ] );

        // Duplicate
        register_rest_route( self::NAMESPACE, '/templates/(?P<id>\d+)/duplicate', [
            [
                'methods'             => 'POST',
                'callback'            => [ $templates, 'duplicate_template' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
        ] );

        // Template data
        register_rest_route( self::NAMESPACE, '/templates/(?P<id>\d+)/data', [
            [
                'methods'             => 'GET',
                'callback'            => [ $templates, 'get_template_data' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $templates, 'update_template_data' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/templates/(?P<id>\d+)/widgets/(?P<widget_id>[a-zA-Z0-9]+)', [
            [
                'methods'             => 'PATCH',
                'callback'            => [ $templates, 'patch_widget' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id'         => [ 'type' => 'integer', 'required' => true ],
                    'widget_id'  => [ 'type' => 'string', 'required' => true ],
                ],
            ],
        ] );

        // Theme Builder templates
        register_rest_route( self::NAMESPACE, '/theme-builder/templates', [
            [
                'methods'             => 'GET',
                'callback'            => [ $theme_builder, 'list_templates' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'type'   => [
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'status' => [
                        'type'    => 'string',
                        'default' => 'publish',
                    ],
                ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $theme_builder, 'create_template' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        register_rest_route( self::NAMESPACE, '/theme-builder/templates/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [ $theme_builder, 'get_template' ],
                'permission_callback' => '__return_true',
            ],
            [
                'methods'             => 'PATCH',
                'callback'            => [ $theme_builder, 'update_template' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        register_rest_route( self::NAMESPACE, '/theme-builder/templates/(?P<id>\d+)/conditions', [
            [
                'methods'             => 'GET',
                'callback'            => [ $theme_builder, 'get_conditions' ],
                'permission_callback' => '__return_true',
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $theme_builder, 'update_conditions' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // Pages — read Elementor data from any page/post
        $pages = new Pages();

        register_rest_route( self::NAMESPACE, '/pages', [
            [
                'methods'             => 'GET',
                'callback'            => [ $pages, 'list_pages' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'post_type' => [
                        'type'              => 'string',
                        'default'           => 'page',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'per_page' => [ 'type' => 'integer', 'default' => 50 ],
                    'page'     => [ 'type' => 'integer', 'default' => 1 ],
                ],
            ],
        ] );

        register_rest_route( self::NAMESPACE, '/pages/(?P<id>\d+)/data', [
            [
                'methods'             => 'GET',
                'callback'            => [ $pages, 'get_page_data' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id'      => [ 'type' => 'integer', 'required' => true ],
                    'extract' => [
                        'type'              => 'string',
                        'enum'              => [ 'all', 'section' ],
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'index'   => [ 'type' => 'integer', 'minimum' => 0 ],
                ],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $pages, 'update_page_data' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/pages/(?P<id>\d+)/status', [
            [
                'methods'             => 'PUT',
                'callback'            => [ $pages, 'update_page_status' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id'     => [ 'type' => 'integer', 'required' => true ],
                    'status' => [
                        'type'              => 'string',
                        'enum'              => [ 'publish', 'draft', 'pending', 'private' ],
                        'default'           => 'publish',
                        'sanitize_callback' => 'sanitize_key',
                    ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/pages/(?P<id>\d+)/widgets/(?P<widget_id>[a-zA-Z0-9]+)', [
            [
                'methods'             => 'PATCH',
                'callback'            => [ $pages, 'patch_widget' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id'         => [ 'type' => 'integer', 'required' => true ],
                    'widget_id'  => [ 'type' => 'string', 'required' => true ],
                ],
            ],
            [
                'methods'             => \WP_REST_Server::DELETABLE,
                'callback'            => [ $pages, 'remove_widget' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id'         => [ 'type' => 'integer', 'required' => true ],
                    'widget_id'  => [ 'type' => 'string', 'required' => true ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/pages/(?P<id>\d+)/widgets/batch', [
            [
                'methods'             => 'POST',
                'callback'            => [ $pages, 'patch_widgets_batch' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
        ] );

        // DELTA-003 — structural widget operations
        register_rest_route( self::NAMESPACE, '/pages/(?P<id>\d+)/widgets', [
            [
                'methods'             => 'POST',
                'callback'            => [ $pages, 'insert_widget' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/pages/(?P<id>\d+)/widgets/(?P<widget_id>[a-zA-Z0-9]+)/move', [
            [
                'methods'             => 'PUT',
                'callback'            => [ $pages, 'move_widget' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                    'widget_id' => [ 'type' => 'string', 'required' => true ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/pages/(?P<id>\d+)/widgets/clone', [
            [
                'methods'             => 'POST',
                'callback'            => [ $pages, 'clone_widget' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
        ] );

        // Translation coverage analysis
        register_rest_route( self::NAMESPACE, '/translation/coverage', [
            [
                'methods'             => 'GET',
                'callback'            => [ $translation, 'get_coverage' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // String translation (LANG-004)
        register_rest_route( self::NAMESPACE, '/translation/strings/untranslated', [
            [
                'methods'             => 'GET',
                'callback'            => [ $translation, 'get_untranslated_strings' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'target_language' => [
                        'type'              => 'string',
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ],
        ] );

        // Ally detection (ALLY-001)
        $ally = new \Elementeer\MCP\Api\Ally();
        register_rest_route( self::NAMESPACE, '/ally/status', [
            [
                'methods'             => 'GET',
                'callback'            => [ $ally, 'get_ally_status' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/ally/scan/results', [
            [
                'methods'             => 'GET',
                'callback'            => [ $ally, 'get_ally_scan_results' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/ally/scan/accessibility', [
            [
                'methods'             => 'GET',
                'callback'            => [ $ally, 'scan_accessibility' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'page_id'   => [
                        'type'     => 'integer',
                        'required' => false,
                    ],
                    'scan_type' => [
                        'type'     => 'string',
                        'required' => false,
                        'default'  => 'quick',
                        'enum'     => [ 'quick', 'full' ],
                    ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/ally/scan/trigger', [
            [
                'methods'             => 'POST',
                'callback'            => [ $ally, 'trigger_ally_scan' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/ally/fix/apply', [
            [
                'methods'             => 'POST',
                'callback'            => [ $ally, 'apply_ally_fix' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'scan_id'  => [
                        'type'     => 'integer',
                        'required' => true,
                    ],
                    'issue_id' => [
                        'type'     => 'string',
                        'required' => true,
                    ],
                     'fix_type' => [
                         'required' => false,
                         'default'  => 'basic',
                         'enum'     => [ 'basic', 'ai' ],
                     ],
                 ],
             ],
         ] );

        // ------------------------------------------------------------------ //
        // WCAG compliance scanning
        // ------------------------------------------------------------------ //
        register_rest_route( self::NAMESPACE, '/ally/wcag-scan', [
            [
                'methods'             => 'GET',
                'callback'            => [ $ally, 'wcag_scan' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'page_id' => [
                        'type'     => 'integer',
                        'required' => false,
                    ],
                    'level' => [
                        'type'     => 'string',
                        'required' => false,
                        'default'  => 'AA',
                        'enum'     => [ 'A', 'AA', 'AAA' ],
                    ],
                    'version' => [
                        'type'     => 'string',
                        'required' => false,
                        'default'  => '2.1',
                        'enum'     => [ '2.0', '2.1', '2.2' ],
                    ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/ally/wcag-auto-fix', [
            [
                'methods'             => 'POST',
                'callback'            => [ $ally, 'wcag_auto_fix' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'page_id' => [
                        'type'     => 'integer',
                        'required' => false,
                    ],
                    'fix_types' => [
                        'type'     => 'array',
                        'required' => false,
                        'default'  => [ 'alt_text', 'heading_order', 'color_contrast' ],
                        'items'    => [
                            'type' => 'string',
                            'enum' => [ 'alt_text', 'heading_order', 'color_contrast', 'form_labels', 'link_purpose' ],
                        ],
                    ],
                ],
            ],
        ] );

        // LMS integration (LMS-001, LMS-002)
        $lms = new \Elementeer\MCP\Api\Lms();
        register_rest_route( self::NAMESPACE, '/lms/status', [
            [
                'methods'             => 'GET',
                'callback'            => [ $lms, 'get_lms_status' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/lms/courses', [
            [
                'methods'             => 'GET',
                'callback'            => [ $lms, 'list_courses' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'page'     => [
                        'type'    => 'integer',
                        'default' => 1,
                        'minimum' => 1,
                    ],
                    'per_page' => [
                        'type'    => 'integer',
                        'default' => 20,
                        'minimum' => 1,
                        'maximum' => 100,
                    ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/lms/courses/(?P<course_id>\d+)/structure', [
            [
                'methods'             => 'GET',
                'callback'            => [ $lms, 'get_course_structure' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'course_id' => [
                        'type'    => 'integer',
                        'required' => true,
                    ],
                ],
            ],
        ] );

        // Charity integration (CHARITY-001, CHARITY-002)
        $charity = new \Elementeer\MCP\Api\Charity();
        register_rest_route( self::NAMESPACE, '/charity/status', [
            [
                'methods'             => 'GET',
                'callback'            => [ $charity, 'get_charity_status' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/charity/forms', [
            [
                'methods'             => 'GET',
                'callback'            => [ $charity, 'list_donation_forms' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'page'     => [
                        'type'    => 'integer',
                        'default' => 1,
                        'minimum' => 1,
                    ],
                    'per_page' => [
                        'type'    => 'integer',
                        'default' => 20,
                        'minimum' => 1,
                        'maximum' => 100,
                    ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/charity/stats', [
            [
                'methods'             => 'GET',
                'callback'            => [ $charity, 'get_donation_stats' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // Voxel integration (VOXEL-001 through VOXEL-006)
        $voxel = new \Elementeer\MCP\Api\Voxel();
        register_rest_route( self::NAMESPACE, '/voxel/status', [
            [
                'methods'             => 'GET',
                'callback'            => [ $voxel, 'get_voxel_status' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/voxel/post-types', [
            [
                'methods'             => 'GET',
                'callback'            => [ $voxel, 'list_post_types' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/voxel/post-types/(?P<post_type>[a-z0-9_-]+)', [
            [
                'methods'             => 'GET',
                'callback'            => [ $voxel, 'get_post_type' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'post_type' => [
                        'type'        => 'string',
                        'required'    => true,
                        'sanitize_callback' => 'sanitize_key',
                    ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/voxel/taxonomies', [
            [
                'methods'             => 'GET',
                'callback'            => [ $voxel, 'list_taxonomies' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/voxel/product-types', [
            [
                'methods'             => 'GET',
                'callback'            => [ $voxel, 'list_product_types' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/voxel/settings', [
            [
                'methods'             => 'GET',
                'callback'            => [ $voxel, 'get_settings' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/voxel/health', [
            [
                'methods'             => 'GET',
                'callback'            => [ $voxel, 'get_health' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // Booking & Events integration (BOOK-001, BOOK-002)
        $booking = new \Elementeer\MCP\Api\Booking();
        register_rest_route( self::NAMESPACE, '/booking/status', [
            [
                'methods'             => 'GET',
                'callback'            => [ $booking, 'get_booking_status' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/booking/list', [
            [
                'methods'             => 'GET',
                'callback'            => [ $booking, 'list_bookings' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'page'     => [
                        'type'    => 'integer',
                        'default' => 1,
                        'minimum' => 1,
                    ],
                    'per_page' => [
                        'type'    => 'integer',
                        'default' => 20,
                        'minimum' => 1,
                        'maximum' => 100,
                    ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/booking/stats', [
            [
                'methods'             => 'GET',
                'callback'            => [ $booking, 'get_booking_stats' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        // Site info
        register_rest_route( self::NAMESPACE, '/site', [
            [
                'methods'             => 'GET',
                'callback'            => [ new \Elementeer\MCP\Api\Site(), 'get_site_info' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // Site assessment — comprehensive snapshot for AI recommendation engine
        register_rest_route( self::NAMESPACE, '/site/assessment', [
            [
                'methods'             => 'GET',
                'callback'            => [ new \Elementeer\MCP\Api\Assessment(), 'get_assessment' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // Module wizards
        $wizards = new \Elementeer\MCP\Api\Wizards();
        register_rest_route( self::NAMESPACE, '/site/wizards/(?P<wizard_id>[a-zA-Z0-9_-]+)', [
            [
                'methods'             => 'GET',
                'callback'            => [ $wizards, 'get_wizard' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'wizard_id' => [
                        'type'              => 'string',
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ],
            ],
        ] );

        // Site settings — WordPress core settings (blogname, homepage, permalinks)
        $settings = new \Elementeer\MCP\Api\Settings();
        register_rest_route( self::NAMESPACE, '/site/settings', [
            [
                'methods'             => 'GET',
                'callback'            => [ $settings, 'get_site_settings' ],
                'permission_callback' => '__return_true',
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $settings, 'update_site_settings' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // SEO meta management
        $seo = new \Elementeer\MCP\Api\Seo();
        register_rest_route( self::NAMESPACE, '/site/seo/meta', [
            [
                'methods'             => 'GET',
                'callback'            => [ $seo, 'get_seo_meta' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'post_id' => [
                        'type'              => 'integer',
                        'required'          => true,
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $seo, 'update_seo_meta' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // Performance & cache management
        $performance = new \Elementeer\MCP\Api\Performance();
        register_rest_route( self::NAMESPACE, '/site/performance/flush-cache', [
            [
                'methods'             => 'POST',
                'callback'            => [ $performance, 'flush_elementor_cache' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/site/performance/report', [
            [
                'methods'             => 'GET',
                'callback'            => [ $performance, 'get_performance_report' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/site/performance/clean-database', [
            [
                'methods'             => 'POST',
                'callback'            => [ $performance, 'clean_database' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'preview' => [
                        'type'              => 'boolean',
                        'default'           => true,
                        'sanitize_callback' => 'rest_sanitize_boolean',
                    ],
                ],
            ],
        ] );

        // Site logo
        $logo = new \Elementeer\MCP\Api\Logo();
        register_rest_route( self::NAMESPACE, '/site/logo', [
            [
                'methods'             => 'GET',
                'callback'            => [ $logo, 'get_logo' ],
                'permission_callback' => '__return_true',
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $logo, 'set_logo' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // Global Styles — Elementor Kit colors + typography
        $gs = new \Elementeer\MCP\Api\GlobalStyles();
        register_rest_route( self::NAMESPACE, '/site/global-styles', [
            [
                'methods'             => 'GET',
                'callback'            => [ $gs, 'get_global_styles' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/site/global-styles/colors', [
            [
                'methods'             => 'PUT',
                'callback'            => [ $gs, 'set_colors' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/site/global-styles/typography', [
            [
                'methods'             => 'PUT',
                'callback'            => [ $gs, 'set_typography' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // Global CSS injection
        register_rest_route( self::NAMESPACE, '/site/global-css', [
            [
                'methods'             => 'PUT',
                'callback'            => [ $gs, 'set_global_css' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // Theme mode — dark, light, auto
        register_rest_route( self::NAMESPACE, '/site/theme-mode', [
            [
                'methods'             => 'PUT',
                'callback'            => [ $gs, 'set_theme_mode' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // Site context — user role + site purpose + brand notes
        $context = new \Elementeer\MCP\Api\SiteContext();
        register_rest_route( self::NAMESPACE, '/site/context', [
            [
                'methods'             => 'GET',
                'callback'            => [ $context, 'get_context' ],
                'permission_callback' => '__return_true',
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $context, 'set_context' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // Site Memory — persistent facts, preferences, rules
        $siteMemory = new \Elementeer\MCP\Api\SiteMemory();
        register_rest_route( self::NAMESPACE, '/site/memory', [
            [
                'methods'             => 'GET',
                'callback'            => [ $siteMemory, 'list_memory' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/site/memory/(?P<key>[a-zA-Z0-9_-]+)', [
            [
                'methods'             => 'PUT',
                'callback'            => [ $siteMemory, 'set_entry' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'key' => [ 'type' => 'string', 'required' => true ],
                ],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [ $siteMemory, 'delete_entry' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'key' => [ 'type' => 'string', 'required' => true ],
                ],
            ],
        ] );

        // Menus
        $menus = new Menus();
        
        // Content
        $content = new Content();
        
        // Media
        $media = new Media();
        
        // List menus
        register_rest_route( self::NAMESPACE, '/menus', [
            [
                'methods'             => 'GET',
                'callback'            => [ $menus, 'list_menus' ],
                'permission_callback' => '__return_true',
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $menus, 'create_menu' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // Single menu
        register_rest_route( self::NAMESPACE, '/menus/(?P<id>\d+)', [
            [
                'methods'             => 'DELETE',
                'callback'            => [ $menus, 'delete_menu' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
        ] );

        // Menu items
        register_rest_route( self::NAMESPACE, '/menus/(?P<menu_id>\d+)/items', [
            [
                'methods'             => 'GET',
                'callback'            => [ $menus, 'list_menu_items' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'menu_id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $menus, 'create_menu_item' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'menu_id' => [ 'type' => 'integer', 'required' => true ],
                    'label'   => [ 'type' => 'string', 'required' => true ],
                    'url'     => [ 'type' => 'string', 'required' => true ],
                    'parent'  => [ 'type' => 'integer' ],
                    'position' => [ 'type' => 'integer' ],
                ],
            ],
        ] );

        // Single menu item
        register_rest_route( self::NAMESPACE, '/menu-items/(?P<id>\d+)', [
            [
                'methods'             => 'PUT',
                'callback'            => [ $menus, 'update_menu_item' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id'      => [ 'type' => 'integer', 'required' => true ],
                    'menu_id' => [ 'type' => 'integer', 'required' => true ],
                    'label'   => [ 'type' => 'string' ],
                    'url'     => [ 'type' => 'string' ],
                    'parent'  => [ 'type' => 'integer' ],
                    'position' => [ 'type' => 'integer' ],
                ],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [ $menus, 'delete_menu_item' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
        ] );

        // Menu locations
        register_rest_route( self::NAMESPACE, '/menu-locations', [
            [
                'methods'             => 'GET',
                'callback'            => [ $menus, 'list_menu_locations' ],
                'permission_callback' => '__return_true',
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $menus, 'assign_menu_location' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'menu_id'  => [ 'type' => 'integer', 'required' => true ],
                    'location' => [ 'type' => 'string', 'required' => true ],
                ],
            ],
        ] );

        // ------------------------------------------------------------------ //
        // Content
        // ------------------------------------------------------------------ //

        // Create page
        register_rest_route( self::NAMESPACE, '/pages', [
            [
                'methods'             => 'POST',
                'callback'            => [ $content, 'create_page' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'title'           => [ 'type' => 'string', 'required' => true ],
                    'content'         => [ 'type' => 'string' ],
                    'status'          => [ 'type' => 'string', 'default' => 'draft' ],
                    'parent'          => [ 'type' => 'integer' ],
                    'elementor_ready' => [ 'type' => 'boolean', 'default' => false ],
                ],
            ],
        ] );

        // Create post
        register_rest_route( self::NAMESPACE, '/posts', [
            [
                'methods'             => 'POST',
                'callback'            => [ $content, 'create_post' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'title'       => [ 'type' => 'string', 'required' => true ],
                    'content'     => [ 'type' => 'string' ],
                    'status'      => [ 'type' => 'string', 'default' => 'draft' ],
                    'categories'  => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ],
                    'tags'        => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
                ],
            ],
        ] );

        // Update post meta
        register_rest_route( self::NAMESPACE, '/posts/(?P<id>\d+)/meta', [
            [
                'methods'             => 'PUT',
                'callback'            => [ $content, 'update_post_meta' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id'                => [ 'type' => 'integer', 'required' => true ],
                    'slug'              => [ 'type' => 'string' ],
                    'excerpt'           => [ 'type' => 'string' ],
                    'featured_image_id' => [ 'type' => 'integer' ],
                ],
            ],
        ] );

        // Delete post
        register_rest_route( self::NAMESPACE, '/posts/(?P<id>\d+)', [
            [
                'methods'             => 'DELETE',
                'callback'            => [ $content, 'delete_post' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id'    => [ 'type' => 'integer', 'required' => true ],
                    'force' => [ 'type' => 'boolean', 'default' => false ],
                ],
            ],
        ] );

        // List taxonomies
        register_rest_route( self::NAMESPACE, '/taxonomies', [
            [
                'methods'             => 'GET',
                'callback'            => [ $content, 'list_taxonomies' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // Manage terms for a taxonomy
        register_rest_route( self::NAMESPACE, '/terms/(?P<taxonomy>[a-zA-Z0-9_-]+)', [
            [
                'methods'             => 'POST',
                'callback'            => [ $content, 'manage_terms' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'taxonomy'    => [ 'type' => 'string', 'required' => true ],
                    'name'        => [ 'type' => 'string', 'required' => true ],
                    'slug'        => [ 'type' => 'string' ],
                    'parent'      => [ 'type' => 'integer' ],
                    'description' => [ 'type' => 'string' ],
                ],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $content, 'manage_terms' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'taxonomy'    => [ 'type' => 'string', 'required' => true ],
                    'id'          => [ 'type' => 'integer', 'required' => true ],
                    'name'        => [ 'type' => 'string' ],
                    'slug'        => [ 'type' => 'string' ],
                    'parent'      => [ 'type' => 'integer' ],
                    'description' => [ 'type' => 'string' ],
                ],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [ $content, 'manage_terms' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'taxonomy' => [ 'type' => 'string', 'required' => true ],
                    'id'       => [ 'type' => 'integer', 'required' => true ],
                    'force'    => [ 'type' => 'boolean', 'default' => false ],
                ],
            ],
        ] );

        // List post types
        register_rest_route( self::NAMESPACE, '/post-types', [
            [
                'methods'             => 'GET',
                'callback'            => [ $content, 'list_post_types' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // ------------------------------------------------------------------ //
        // Media
        // ------------------------------------------------------------------ //

        // List media
        register_rest_route( self::NAMESPACE, '/media', [
            [
                'methods'             => 'GET',
                'callback'            => [ $media, 'list_media' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'page'      => [ 'type' => 'integer', 'default' => 1, 'minimum' => 1 ],
                    'per_page'  => [ 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 100 ],
                    'search'    => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
                    'mime_type' => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
                ],
            ],
        ] );

        // Single media
        register_rest_route( self::NAMESPACE, '/media/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [ $media, 'get_media' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $media, 'update_media' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id'          => [ 'type' => 'integer', 'required' => true ],
                    'alt_text'    => [ 'type' => 'string' ],
                    'title'       => [ 'type' => 'string' ],
                    'caption'     => [ 'type' => 'string' ],
                    'description' => [ 'type' => 'string' ],
                ],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [ $media, 'delete_media' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id'    => [ 'type' => 'integer', 'required' => true ],
                    'force' => [ 'type' => 'boolean', 'default' => false ],
                ],
            ],
        ] );

        // ------------------------------------------------------------------ //
        // Stack Bootstrap
        // ------------------------------------------------------------------ //
        $stackBootstrap = new StackBootstrap();
        register_rest_route( self::NAMESPACE, '/stack-bootstrap', [
            [
                'methods'             => 'GET',
                'callback'            => [ $stackBootstrap, 'get_status' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/stack-bootstrap/plan', [
            [
                'methods'             => 'POST',
                'callback'            => [ $stackBootstrap, 'create_plan' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/stack-bootstrap/execute', [
            [
                'methods'             => 'POST',
                'callback'            => [ $stackBootstrap, 'execute_plan' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // ------------------------------------------------------------------ //
        // Diagnostics
        // ------------------------------------------------------------------ //
        $diagnostics = new Diagnostics();
        register_rest_route( self::NAMESPACE, '/diagnostics/system-status', [
            [
                'methods'             => 'GET',
                'callback'            => [ $diagnostics, 'get_system_status' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/diagnostics/run-scan', [
            [
                'methods'             => 'POST',
                'callback'            => [ $diagnostics, 'run_diagnostic_scan' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        register_rest_route( self::NAMESPACE, '/diagnostics/system', [
            [
                'methods'             => 'GET',
                'callback'            => [ $diagnostics, 'get_system' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/diagnostics/debug', [
            [
                'methods'             => 'GET',
                'callback'            => [ $diagnostics, 'get_debug' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/diagnostics/logs', [
            [
                'methods'             => 'GET',
                'callback'            => [ $diagnostics, 'get_logs' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/diagnostics/test', [
            [
                'methods'             => 'POST',
                'callback'            => [ $diagnostics, 'run_test' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // ------------------------------------------------------------------ //
        // Plugin Stack Context
        // ------------------------------------------------------------------ //
        $pluginStackContext = new PluginStackContext();
        register_rest_route( self::NAMESPACE, '/plugin-stack-context', [
            [
                'methods'             => 'GET',
                'callback'            => [ $pluginStackContext, 'get_context' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // ------------------------------------------------------------------ //
        // Change Sessions — cascade rollback across multiple writes
        // ------------------------------------------------------------------ //
        $sessions = new Sessions();
        register_rest_route( self::NAMESPACE, '/changes/sessions/begin', [
            [
                'methods'             => 'POST',
                'callback'            => [ $sessions, 'begin' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/changes/sessions/(?P<session_id>[a-zA-Z0-9-]+)/end', [
            [
                'methods'             => 'POST',
                'callback'            => [ $sessions, 'end' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/changes/sessions/(?P<session_id>[a-zA-Z0-9-]+)/restore', [
            [
                'methods'             => 'POST',
                'callback'            => [ $sessions, 'restore' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/changes/sessions/(?P<session_id>[a-zA-Z0-9-]+)', [
            [
                'methods'             => 'GET',
                'callback'            => [ $sessions, 'get_session' ],
                'permission_callback' => '__return_true',
            ],
        ] );

        // ------------------------------------------------------------------ //
        // Native Builder Introspection, Control Validation & Shell Ownership
        // ------------------------------------------------------------------ //
        $nativeBuilder = new NativeBuilderIntrospection();
        register_rest_route( self::NAMESPACE, '/native-builder/stack-versions', [
            [
                'methods'             => 'GET',
                'callback'            => [ $nativeBuilder, 'get_stack_versions' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/native-builder/widgets', [
            [
                'methods'             => 'GET',
                'callback'            => [ $nativeBuilder, 'list_widget_controls' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/native-builder/widgets/(?P<widget_type>[a-zA-Z0-9_-]+)/controls', [
            [
                'methods'             => 'GET',
                'callback'            => [ $nativeBuilder, 'get_widget_controls' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'widget_type' => [ 'type' => 'string', 'required' => true ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/native-builder/widgets/validate', [
            [
                'methods'             => 'POST',
                'callback'            => [ $nativeBuilder, 'validate_widget_controls_endpoint' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/native-builder/theme-builder', [
            [
                'methods'             => 'GET',
                'callback'            => [ $nativeBuilder, 'get_theme_builder_status' ],
                'permission_callback' => '__return_true',
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/native-builder/pages/(?P<id>\d+)/spec', [
            [
                'methods'             => 'GET',
                'callback'            => [ $nativeBuilder, 'get_page_native_spec' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
        ] );
        register_rest_route( self::NAMESPACE, '/pages/(?P<id>\d+)/shell', [
            [
                'methods'             => 'GET',
                'callback'            => [ $nativeBuilder, 'get_page_shell' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $nativeBuilder, 'update_page_shell' ],
                'permission_callback' => '__return_true',
                'args'                => [
                    'id' => [ 'type' => 'integer', 'required' => true ],
                ],
            ],
        ] );

        NativeBuilderIntrospection::register_rest_alias_routes( $nativeBuilder );

        do_action( 'elementeer_register_pro_routes' );
        self::dispatch_addon_registrations( \Elementeer\MCP\Addons\Registry::get_instance() );
    }
}
