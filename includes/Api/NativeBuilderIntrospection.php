<?php

declare(strict_types=1);

namespace Elementeer\MCP\Api;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Elementeer\MCP\Auth\Manager as Auth;

/**
 * Native Builder Introspection, Pre-Write Control Validation, and Page Shell Ownership.
 *
 * Exposes additive routes under both `elementeer/v1` and `elementeer-rest/v1`:
 * - GET  /native-builder/stack-versions
 * - GET  /native-builder/widgets
 * - GET  /native-builder/widgets/{widget_type}/controls
 * - POST /native-builder/widgets/validate
 * - GET  /native-builder/theme-builder
 * - GET  /native-builder/pages/{id}/spec
 * - GET/PUT /pages/{id}/shell
 */
final class NativeBuilderIntrospection {

	private const BREAKPOINTS = [ 'desktop', 'tablet', 'mobile' ];

	private const SHELL_LAYOUTS = [ 'default', 'elementor_canvas', 'elementor_header_footer', 'theme' ];

	private const SHELL_OWNERS = [ 'theme', 'template', 'page', 'body' ];

	private const UNIVERSAL_CONTROL_KEYS = [
		'_id',
		'_element_id',
		'_css_classes',
		'custom_css',
		'__globals__',
		'__dynamic__',
		'hide_desktop',
		'hide_tablet',
		'hide_mobile',
		'_margin',
		'_padding',
		'_z_index',
		'_animation',
		'_background_background',
		'_background_color',
	];

	private Auth $auth;

	public function __construct() {
		$this->auth = Auth::get_instance();
	}

	/**
	 * Register additive `elementeer-rest/v1` aliases for all native builder
	 * introspection, validation, shell ownership, and Theme Builder routes.
	 */
	public static function register_rest_alias_routes( ?self $controller = null ): void {
		if ( ! \function_exists( 'register_rest_route' ) ) {
			return;
		}

		$ctrl = $controller ?? new self();
		$ns   = Router::REST_NAMESPACE;

		\register_rest_route( $ns, '/native-builder/stack-versions', [
			[
				'methods'             => 'GET',
				'callback'            => [ $ctrl, 'get_stack_versions' ],
				'permission_callback' => '__return_true',
			],
		] );

		\register_rest_route( $ns, '/native-builder/widgets', [
			[
				'methods'             => 'GET',
				'callback'            => [ $ctrl, 'list_widget_controls' ],
				'permission_callback' => '__return_true',
			],
		] );

		\register_rest_route( $ns, '/native-builder/widgets/(?P<widget_type>[a-zA-Z0-9_-]+)/controls', [
			[
				'methods'             => 'GET',
				'callback'            => [ $ctrl, 'get_widget_controls' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'widget_type' => [ 'type' => 'string', 'required' => true ],
				],
			],
		] );

		\register_rest_route( $ns, '/native-builder/widgets/validate', [
			[
				'methods'             => 'POST',
				'callback'            => [ $ctrl, 'validate_widget_controls_endpoint' ],
				'permission_callback' => '__return_true',
			],
		] );

		\register_rest_route( $ns, '/native-builder/theme-builder', [
			[
				'methods'             => 'GET',
				'callback'            => [ $ctrl, 'get_theme_builder_status' ],
				'permission_callback' => '__return_true',
			],
		] );

		\register_rest_route( $ns, '/native-builder/pages/(?P<id>\d+)/spec', [
			[
				'methods'             => 'GET',
				'callback'            => [ $ctrl, 'get_page_native_spec' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'id' => [ 'type' => 'integer', 'required' => true ],
				],
			],
		] );

		\register_rest_route( $ns, '/pages/(?P<id>\d+)/shell', [
			[
				'methods'             => 'GET',
				'callback'            => [ $ctrl, 'get_page_shell' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'id' => [ 'type' => 'integer', 'required' => true ],
				],
			],
			[
				'methods'             => 'PUT',
				'callback'            => [ $ctrl, 'update_page_shell' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'id' => [ 'type' => 'integer', 'required' => true ],
				],
			],
		] );
	}

	// ------------------------------------------------------------------ //
	// 1. Installed stack versions
	// ------------------------------------------------------------------ //

	public function get_stack_versions( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = $this->auth->authorize( $request, 'plugin-stack-context:read' );
		if ( \is_wp_error( $auth ) ) {
			return $auth;
		}

		return new WP_REST_Response( PluginStackContext::collect_stack_versions(), 200 );
	}

	// ------------------------------------------------------------------ //
	// 2. Widget control introspection + pre-write validation
	// ------------------------------------------------------------------ //

	public function list_widget_controls( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = $this->auth->authorize( $request, 'content-structure:read' );
		if ( \is_wp_error( $auth ) ) {
			return $auth;
		}

		$stack       = PluginStackContext::collect_stack_versions();
		$catalog     = self::get_widget_catalog( $stack );
		$widget_type = \sanitize_text_field( (string) ( $request->get_param( 'widget_type' ) ?? '' ) );
		$addon       = \sanitize_text_field( (string) ( $request->get_param( 'addon' ) ?? '' ) );

		if ( $widget_type !== '' ) {
			if ( ! isset( $catalog[ $widget_type ] ) ) {
				return new WP_Error(
					'UNKNOWN_WIDGET_CONTROL',
					\sprintf( 'Widget type "%s" is not known in the active stack.', $widget_type ),
					[ 'status' => 404, 'widgetType' => $widget_type ]
				);
			}
			return new WP_REST_Response( $catalog[ $widget_type ], 200 );
		}

		$widgets = [];
		foreach ( $catalog as $type => $entry ) {
			if ( $addon !== '' && ( $entry['addon'] ?? null ) !== $addon ) {
				continue;
			}
			$widgets[ $type ] = $entry;
		}

		return new WP_REST_Response( [
			'breakpoints'    => self::BREAKPOINTS,
			'stack_versions' => $stack,
			'widget_count'   => \count( $widgets ),
			'widgets'        => $widgets,
		], 200 );
	}

	public function get_widget_controls( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = $this->auth->authorize( $request, 'content-structure:read' );
		if ( \is_wp_error( $auth ) ) {
			return $auth;
		}

		$widget_type = \sanitize_text_field( (string) ( $request->get_param( 'widget_type' ) ?? '' ) );
		$stack       = PluginStackContext::collect_stack_versions();
		$catalog     = self::get_widget_catalog( $stack );

		if ( ! isset( $catalog[ $widget_type ] ) ) {
			return new WP_Error(
				'UNKNOWN_WIDGET_CONTROL',
				\sprintf( 'Widget type "%s" is not known in the active stack.', $widget_type ),
				[ 'status' => 404, 'widgetType' => $widget_type ]
			);
		}

		return new WP_REST_Response( $catalog[ $widget_type ], 200 );
	}

	public function validate_widget_controls_endpoint( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = $this->auth->authorize( $request, 'content-structure:read' );
		if ( \is_wp_error( $auth ) ) {
			return $auth;
		}

		$body        = $request->get_json_params() ?: [];
		$widget_type = \sanitize_text_field( (string) ( $body['widget_type'] ?? $body['widgetType'] ?? '' ) );
		$settings    = $body['settings'] ?? null;

		if ( $widget_type === '' || ! \is_array( $settings ) ) {
			return new WP_Error(
				'invalid_data',
				'widget_type (string) and settings (object) are required.',
				[ 'status' => 400 ]
			);
		}

		$stack  = isset( $body['stack_versions'] ) && \is_array( $body['stack_versions'] )
			? $body['stack_versions']
			: PluginStackContext::collect_stack_versions();

		$result = self::validate_widget_controls( $widget_type, $settings, $stack );
		if ( \is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( [
			'valid'       => true,
			'widget_type' => $widget_type,
			'checked'     => \array_keys( $settings ),
		], 200 );
	}

	/**
	 * Check whether a widget type is registered in the introspected catalog.
	 */
	public static function is_known_widget_type( string $widget_type, ?array $stack_versions = null ): bool {
		$catalog = self::get_widget_catalog( $stack_versions );
		return isset( $catalog[ $widget_type ] );
	}

	/**
	 * Pre-write validation for widget controls and version compatibility.
	 *
	 * Rejects unknown controls with WP_Error('UNKNOWN_WIDGET_CONTROL') and
	 * version/breakpoint/option-incompatible controls with WP_Error('INCOMPATIBLE_WIDGET_CONTROL').
	 *
	 * @param string     $widget_type    Widget/element type slug (e.g. 'heading', 'nav-menu', 'tp-navigation-menu').
	 * @param array      $settings       Settings key-value pairs to validate.
	 * @param array|null $stack_versions Optional stack versions snapshot (defaults to live detection).
	 * @return true|WP_Error
	 */
	public static function validate_widget_controls( string $widget_type, array $settings, ?array $stack_versions = null ): bool|WP_Error {
		$stack   = $stack_versions ?? PluginStackContext::collect_stack_versions();
		$catalog = self::get_widget_catalog( $stack );

		if ( ! isset( $catalog[ $widget_type ] ) ) {
			return new WP_Error(
				'UNKNOWN_WIDGET_CONTROL',
				\sprintf( 'Widget type "%s" is unknown and cannot be pre-validated.', $widget_type ),
				[
					'status'     => 422,
					'widgetType' => $widget_type,
				]
			);
		}

		$widget_spec = $catalog[ $widget_type ];
		$dep_check   = self::check_version_constraints( $widget_type, null, $widget_spec['minVersions'] ?? [], $stack );
		if ( \is_wp_error( $dep_check ) ) {
			return $dep_check;
		}

		$controls_by_key = self::index_controls_by_key( $widget_spec['controls'] ?? [] );

		foreach ( $settings as $raw_key => $value ) {
			$key = (string) $raw_key;
			if ( \in_array( $key, self::UNIVERSAL_CONTROL_KEYS, true ) ) {
				continue;
			}

			$breakpoint = 'desktop';
			$base_key   = $key;
			foreach ( [ '_tablet', '_mobile' ] as $suffix ) {
				if ( \str_ends_with( $key, $suffix ) ) {
					$breakpoint = \substr( $suffix, 1 );
					$base_key   = \substr( $key, 0, -\strlen( $suffix ) );
					break;
				}
			}

			$control = $controls_by_key[ $base_key ] ?? null;
			if ( $control === null ) {
				return new WP_Error(
					'UNKNOWN_WIDGET_CONTROL',
					\sprintf( 'Unknown control "%s" for widget "%s".', $key, $widget_type ),
					[
						'status'      => 422,
						'widgetType'  => $widget_type,
						'controlName' => $key,
					]
				);
			}

			if ( $breakpoint !== 'desktop' && empty( $control['responsive'] ) ) {
				return new WP_Error(
					'INCOMPATIBLE_WIDGET_CONTROL',
					\sprintf( 'Control "%s" on widget "%s" does not support breakpoint "%s".', $base_key, $widget_type, $breakpoint ),
					[
						'status'      => 422,
						'widgetType'  => $widget_type,
						'controlName' => $key,
						'breakpoint'  => $breakpoint,
					]
				);
			}

			$ctrl_dep_check = self::check_version_constraints(
				$widget_type,
				$key,
				$control['minVersions'] ?? [],
				$stack,
				$control['maxVersions'] ?? []
			);
			if ( \is_wp_error( $ctrl_dep_check ) ) {
				return $ctrl_dep_check;
			}

			$options = $control['options'] ?? null;
			if ( \is_array( $options ) && ! empty( $options ) && ( \is_string( $value ) || \is_int( $value ) ) ) {
				$str_val = (string) $value;
				$str_opts = \array_map( 'strval', $options );
				if ( $str_val !== '' && ! \str_starts_with( $str_val, 'globals/' ) && ! \in_array( $str_val, $str_opts, true ) ) {
					return new WP_Error(
						'INCOMPATIBLE_WIDGET_CONTROL',
						\sprintf(
							'Value "%s" is incompatible with control "%s" on widget "%s" (allowed: %s).',
							$str_val,
							$key,
							$widget_type,
							\implode( ', ', $str_opts )
						),
						[
							'status'         => 422,
							'widgetType'     => $widget_type,
							'controlName'    => $key,
							'value'          => $value,
							'allowedOptions' => $options,
						]
					);
				}
			}
		}

		return true;
	}

	/**
	 * Build the introspected widget control catalog covering core layout/typography/spacing/sizing,
	 * Nav Menu (`nav-menu`), third-party addon widgets (The Plus, Voxel, etc.), and live Elementor widgets.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_widget_catalog( ?array $stack_versions = null ): array {
		$stack = $stack_versions ?? PluginStackContext::collect_stack_versions();

		$shared_typography = self::typography_controls();
		$shared_spacing    = self::spacing_controls();
		$shared_sizing     = self::sizing_controls();
		$shared_layout     = [
			'alignment'  => self::make_control(
				'alignment',
				'align',
				'choose',
				'left',
				[ 'left', 'center', 'right', 'justify', 'flex-start', 'flex-end', 'space-between' ],
				true
			),
			'whiteSpace' => self::make_control(
				'whiteSpace',
				'white_space',
				'select',
				'normal',
				[ 'normal', 'nowrap', 'pre', 'pre-wrap', 'pre-line' ],
				true
			),
		];

		$common_style = \array_merge( $shared_typography, $shared_spacing, $shared_sizing, $shared_layout );

		$catalog = [
			'container' => [
				'widgetType'  => 'container',
				'category'    => 'layout',
				'addon'       => null,
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.6.0' ],
				'controls'    => \array_merge(
					[
						'content_width'        => self::make_control( 'content_width', 'content_width', 'select', 'boxed', [ 'boxed', 'full' ], false ),
						'flex_direction'       => self::make_control( 'flex_direction', 'flex_direction', 'choose', 'column', [ 'row', 'column', 'row-reverse', 'column-reverse' ], true ),
						'flex_justify_content' => self::make_control( 'flex_justify_content', 'flex_justify_content', 'select', 'flex-start', [ 'flex-start', 'center', 'flex-end', 'space-between', 'space-around', 'space-evenly' ], true ),
						'flex_align_items'     => self::make_control( 'flex_align_items', 'flex_align_items', 'select', 'stretch', [ 'flex-start', 'center', 'flex-end', 'stretch' ], true ),
						'flex_wrap'            => self::make_control( 'flex_wrap', 'flex_wrap', 'select', 'nowrap', [ 'nowrap', 'wrap' ], true ),
						'background_background' => self::make_control( 'background_background', 'background_background', 'choose', '', [ '', 'classic', 'gradient' ], false ),
						'background_color'      => self::make_control( 'background_color', 'background_color', 'color', '', [], false ),
					],
					$shared_spacing,
					$shared_sizing,
					$shared_layout
				),
			],
			'section' => [
				'widgetType'  => 'section',
				'category'    => 'layout',
				'addon'       => null,
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0' ],
				'controls'    => \array_merge(
					[
						'layout'        => self::make_control( 'layout', 'layout', 'select', 'boxed', [ 'boxed', 'full_width' ], false ),
						'content_width' => self::make_control( 'content_width', 'content_width', 'slider', [ 'unit' => 'px', 'size' => 1140 ], [], true ),
						'gap'           => $shared_spacing['flex_gap'],
					],
					$shared_spacing,
					$shared_sizing,
					$shared_layout
				),
			],
			'column' => [
				'widgetType'  => 'column',
				'category'    => 'layout',
				'addon'       => null,
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0' ],
				'controls'    => \array_merge(
					[
						'_column_size' => self::make_control( '_column_size', '_column_size', 'number', 100, [], false ),
						'_inline_size' => self::make_control( '_inline_size', '_inline_size', 'number', null, [], true ),
					],
					$shared_spacing,
					$shared_sizing,
					$shared_layout
				),
			],
			'heading' => [
				'widgetType'  => 'heading',
				'category'    => 'basic',
				'addon'       => null,
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0' ],
				'controls'    => \array_merge(
					[
						'title'       => self::make_control( 'title', 'title', 'textarea', 'Add Your Heading Text Here', [], false ),
						'header_size' => self::make_control( 'header_size', 'header_size', 'select', 'h2', [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'span', 'p' ], false ),
						'title_color' => self::make_control( 'title_color', 'title_color', 'color', '', [], false ),
						'link'        => self::make_control( 'link', 'link', 'url', [ 'url' => '' ], [], false ),
					],
					$common_style
				),
			],
			'text-editor' => [
				'widgetType'  => 'text-editor',
				'category'    => 'basic',
				'addon'       => null,
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0' ],
				'controls'    => \array_merge(
					[
						'editor'     => self::make_control( 'editor', 'editor', 'wysiwyg', '', [], false ),
						'text_color' => self::make_control( 'text_color', 'text_color', 'color', '', [], false ),
						'columns'    => self::make_control( 'columns', 'columns', 'select', '', [ '', '1', '2', '3', '4' ], true ),
					],
					$common_style
				),
			],
			'button' => [
				'widgetType'  => 'button',
				'category'    => 'basic',
				'addon'       => null,
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0' ],
				'controls'    => \array_merge(
					[
						'text'               => self::make_control( 'text', 'text', 'text', 'Click here', [], false ),
						'link'               => self::make_control( 'link', 'link', 'url', [ 'url' => '#' ], [], false ),
						'size'               => self::make_control( 'size', 'size', 'select', 'sm', [ 'xs', 'sm', 'md', 'lg', 'xl' ], false ),
						'button_type'        => self::make_control( 'button_type', 'button_type', 'select', '', [ '', 'info', 'success', 'warning', 'danger' ], false ),
						'button_text_color'  => self::make_control( 'button_text_color', 'button_text_color', 'color', '', [], false ),
						'background_color'   => self::make_control( 'background_color', 'background_color', 'color', '', [], false ),
					],
					$common_style
				),
			],
			'image' => [
				'widgetType'  => 'image',
				'category'    => 'basic',
				'addon'       => null,
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0' ],
				'controls'    => \array_merge(
					[
						'image'      => self::make_control( 'image', 'image', 'media', [ 'url' => '', 'id' => '' ], [], false ),
						'image_size' => self::make_control( 'image_size', 'image_size', 'select', 'large', [ 'thumbnail', 'medium', 'medium_large', 'large', 'full', 'custom' ], false ),
						'alt'        => self::make_control( 'alt', 'alt', 'text', '', [], false ),
						'caption'    => self::make_control( 'caption', 'caption', 'text', '', [], false ),
						'link_to'    => self::make_control( 'link_to', 'link_to', 'select', 'none', [ 'none', 'file', 'custom' ], false ),
					],
					$shared_spacing,
					$shared_sizing,
					$shared_layout
				),
			],
			'icon' => [
				'widgetType'  => 'icon',
				'category'    => 'basic',
				'addon'       => null,
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0' ],
				'controls'    => \array_merge(
					[
						'selected_icon' => self::make_control( 'selected_icon', 'selected_icon', 'icons', [ 'value' => 'fas fa-star', 'library' => 'fa-solid' ], [], false ),
						'view'          => self::make_control( 'view', 'view', 'select', 'default', [ 'default', 'stacked', 'framed' ], false ),
						'primary_color' => self::make_control( 'primary_color', 'primary_color', 'color', '', [], false ),
					],
					$shared_spacing,
					$shared_sizing,
					$shared_layout
				),
			],
			'spacer' => [
				'widgetType'  => 'spacer',
				'category'    => 'basic',
				'addon'       => null,
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0' ],
				'controls'    => \array_merge(
					[
						'space' => self::make_control( 'space', 'space', 'slider', [ 'unit' => 'px', 'size' => 50 ], [], true ),
					],
					$shared_sizing
				),
			],
			'divider' => [
				'widgetType'  => 'divider',
				'category'    => 'basic',
				'addon'       => null,
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0' ],
				'controls'    => \array_merge(
					[
						'style' => self::make_control( 'style', 'style', 'select', 'solid', [ 'solid', 'double', 'dotted', 'dashed', 'curly', 'curved', 'slashes', 'squared', 'wavy' ], false ),
						'color' => self::make_control( 'color', 'color', 'color', '#000000', [], false ),
					],
					$shared_spacing,
					$shared_sizing,
					$shared_layout
				),
			],
			'html' => [
				'widgetType'  => 'html',
				'category'    => 'general',
				'addon'       => null,
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0' ],
				'controls'    => [
					'html' => self::make_control( 'html', 'html', 'code', '', [], false ),
				],
			],
			'shortcode' => [
				'widgetType'  => 'shortcode',
				'category'    => 'general',
				'addon'       => null,
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0' ],
				'controls'    => [
					'shortcode' => self::make_control( 'shortcode', 'shortcode', 'text', '', [], false ),
				],
			],
			'nav-menu' => [
				'widgetType'  => 'nav-menu',
				'category'    => 'pro-elements',
				'addon'       => null,
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0', 'elementor_pro' => '3.0.0' ],
				'controls'    => \array_merge(
					[
						'menu'                        => self::make_control( 'menu', 'menu', 'select', '', self::get_available_menu_slugs(), false ),
						'layout'                      => self::make_control( 'layout', 'layout', 'select', 'horizontal', [ 'horizontal', 'vertical', 'dropdown' ], true ),
						'align_items'                 => self::make_control( 'align_items', 'align_items', 'choose', 'left', [ 'left', 'center', 'right', 'justify', 'flex-start', 'flex-end', 'space-between' ], true ),
						'breakpoint'                  => self::make_control( 'breakpoint', 'breakpoint', 'select', 'tablet', [ 'none', 'tablet', 'mobile' ], false ),
						'dropdown'                    => self::make_control( 'dropdown', 'dropdown', 'select', 'tablet', [ 'none', 'tablet', 'mobile' ], false ),
						'pointer'                     => self::make_control( 'pointer', 'pointer', 'select', 'underline', [ 'none', 'underline', 'overline', 'double-line', 'framed', 'background', 'text' ], false ),
						'submenu_indicator'           => self::make_control( 'submenu_indicator', 'submenu_indicator', 'select', 'classic', [ 'none', 'classic', 'chevron', 'angle', 'plus' ], false ),
						'padding_horizontal_menu_item' => self::make_control( 'padding_horizontal_menu_item', 'padding_horizontal_menu_item', 'slider', [ 'unit' => 'px', 'size' => 15 ], [], true ),
						'padding_vertical_menu_item'   => self::make_control( 'padding_vertical_menu_item', 'padding_vertical_menu_item', 'slider', [ 'unit' => 'px', 'size' => 13 ], [], true ),
						'menu_space_between'          => self::make_control( 'menu_space_between', 'menu_space_between', 'slider', [ 'unit' => 'px', 'size' => 0 ], [], true ),
						'color_menu_item'             => self::make_control( 'color_menu_item', 'color_menu_item', 'color', '', [], false ),
						'toggle_align'                => self::make_control( 'toggle_align', 'toggle_align', 'choose', 'center', [ 'left', 'center', 'right' ], true ),
					],
					$common_style
				),
			],
			// Third-party Addons: The Plus Addons
			'tp-navigation-menu' => [
				'widgetType'  => 'tp-navigation-menu',
				'category'    => 'theplus',
				'addon'       => 'the-plus-addons',
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0', 'the-plus-addons' => '5.0.0' ],
				'controls'    => \array_merge(
					[
						'menu_direction' => self::make_control( 'menu_direction', 'menu_direction', 'select', 'horizontal', [ 'horizontal', 'vertical' ], true ),
						'menu_type'      => self::make_control( 'menu_type', 'menu_type', 'select', 'standard', [ 'standard', 'mega_menu', 'custom' ], false ),
						'navbar_menu'    => self::make_control( 'navbar_menu', 'navbar_menu', 'select', '', self::get_available_menu_slugs(), false ),
						'res_breakpoint' => self::make_control( 'res_breakpoint', 'res_breakpoint', 'number', 991, [], false ),
					],
					$common_style
				),
			],
			'tp-heading-title' => [
				'widgetType'  => 'tp-heading-title',
				'category'    => 'theplus',
				'addon'       => 'the-plus-addons',
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0', 'the-plus-addons' => '5.0.0' ],
				'controls'    => \array_merge(
					[
						'title'         => self::make_control( 'title', 'title', 'text', '', [], false ),
						'heading_style' => self::make_control( 'heading_style', 'heading_style', 'select', 'style_1', [ 'style_1', 'style_2', 'style_4', 'style_5', 'style_6' ], false ),
						'title_tag'     => self::make_control( 'title_tag', 'title_tag', 'select', 'h2', [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'p' ], false ),
					],
					$common_style
				),
			],
			// Third-party Addons: Voxel
			'ts-post-feed' => [
				'widgetType'  => 'ts-post-feed',
				'category'    => 'voxel',
				'addon'       => 'voxel',
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0', 'voxel' => '1.0.0' ],
				'controls'    => \array_merge(
					[
						'ts_source'        => self::make_control( 'ts_source', 'ts_source', 'select', 'search-form', [ 'search-form', 'filters', 'manual' ], false ),
						'ts_post_type'     => self::make_control( 'ts_post_type', 'ts_post_type', 'select', '', [], false ),
						'ts_feed_columns'  => self::make_control( 'ts_feed_columns', 'ts_feed_columns', 'number', 3, [ 1, 2, 3, 4, 5, 6 ], true ),
						'ts_feed_card_gap' => self::make_control( 'ts_feed_card_gap', 'ts_feed_card_gap', 'slider', [ 'unit' => 'px', 'size' => 20 ], [], true ),
					],
					$shared_spacing,
					$shared_sizing
				),
			],
			'ts-navbar' => [
				'widgetType'  => 'ts-navbar',
				'category'    => 'voxel',
				'addon'       => 'voxel',
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0', 'voxel' => '1.0.0' ],
				'controls'    => \array_merge(
					[
						'ts_choose_menu'     => self::make_control( 'ts_choose_menu', 'ts_choose_menu', 'select', '', self::get_available_menu_slugs(), false ),
						'ts_navbar_orient'   => self::make_control( 'ts_navbar_orient', 'ts_navbar_orient', 'select', 'horizontal', [ 'horizontal', 'vertical' ], true ),
						'ts_navbar_justify'  => self::make_control( 'ts_navbar_justify', 'ts_navbar_justify', 'select', 'left', [ 'left', 'center', 'right', 'space-between' ], true ),
					],
					$common_style
				),
			],
			// Third-party Addons: Essential Addons & ElementsKit
			'eael-adv-accordion' => [
				'widgetType'  => 'eael-adv-accordion',
				'category'    => 'essential-addons-elementor',
				'addon'       => 'essential-addons',
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0', 'essential-addons' => '5.0.0' ],
				'controls'    => \array_merge(
					[
						'eael_accordion_type' => self::make_control( 'eael_accordion_type', 'eael_accordion_type', 'select', 'accordion', [ 'accordion', 'toggle' ], false ),
					],
					$common_style
				),
			],
			'elementskit-nav-menu' => [
				'widgetType'  => 'elementskit-nav-menu',
				'category'    => 'elementskit',
				'addon'       => 'elementskit',
				'compatible'  => true,
				'minVersions' => [ 'elementor' => '3.0.0', 'elementskit' => '3.0.0' ],
				'controls'    => \array_merge(
					[
						'elementskit_nav_menu'              => self::make_control( 'elementskit_nav_menu', 'elementskit_nav_menu', 'select', '', self::get_available_menu_slugs(), false ),
						'elementskit_nav_menu_position'     => self::make_control( 'elementskit_nav_menu_position', 'elementskit_nav_menu_position', 'select', 'elementskit-menu-po-left', [ 'elementskit-menu-po-left', 'elementskit-menu-po-center', 'elementskit-menu-po-right', 'elementskit-menu-po-justified' ], true ),
						'elementskit_nav_dropdown_open_on'  => self::make_control( 'elementskit_nav_dropdown_open_on', 'elementskit_nav_dropdown_open_on', 'select', 'hover', [ 'hover', 'click' ], false ),
					],
					$common_style
				),
			],
		];

		// Merge runtime Elementor widgets if loaded
		if ( \class_exists( '\\Elementor\\Plugin' ) && isset( \Elementor\Plugin::$instance->widgets_manager ) ) {
			$widget_types = \Elementor\Plugin::$instance->widgets_manager->get_widget_types();
			if ( \is_array( $widget_types ) ) {
				foreach ( $widget_types as $w_name => $widget_obj ) {
					if ( ! \is_object( $widget_obj ) || ! \method_exists( $widget_obj, 'get_controls' ) ) {
						continue;
					}
					$raw_controls = $widget_obj->get_controls();
					if ( ! \is_array( $raw_controls ) ) {
						continue;
					}
					if ( ! isset( $catalog[ $w_name ] ) ) {
						$catalog[ $w_name ] = [
							'widgetType'  => $w_name,
							'category'    => 'runtime',
							'addon'       => self::infer_addon_from_widget_name( $w_name ),
							'compatible'  => true,
							'minVersions' => [],
							'controls'    => [],
						];
					}
					foreach ( $raw_controls as $ctrl_name => $ctrl_def ) {
						if ( ! \is_array( $ctrl_def ) || isset( $catalog[ $w_name ]['controls'][ $ctrl_name ] ) ) {
							continue;
						}
						$is_resp = ! empty( $ctrl_def['responsive'] );
						$opts    = isset( $ctrl_def['options'] ) && \is_array( $ctrl_def['options'] ) ? \array_keys( $ctrl_def['options'] ) : [];
						$catalog[ $w_name ]['controls'][ $ctrl_name ] = self::make_control(
							(string) $ctrl_name,
							(string) $ctrl_name,
							(string) ( $ctrl_def['type'] ?? 'text' ),
							$ctrl_def['default'] ?? null,
							$opts,
							$is_resp
						);
					}
				}
			}
		}

		// Compute compatibility flags against current stack
		foreach ( $catalog as $type => &$entry ) {
			$check               = self::check_version_constraints( $type, null, $entry['minVersions'] ?? [], $stack );
			$entry['compatible'] = ! \is_wp_error( $check );
			if ( \is_wp_error( $check ) ) {
				$entry['incompatibilityReason'] = $check->get_error_message();
			}
		}
		unset( $entry );

		if ( \function_exists( 'apply_filters' ) ) {
			$filtered = \apply_filters( 'elementeer_native_widget_catalog', $catalog, $stack );
			if ( \is_array( $filtered ) ) {
				$catalog = $filtered;
			}
		}

		return $catalog;
	}

	/**
	 * Build a ResponsiveLayoutControls object matching contracts/v1/native-delivery.ts.
	 */
	public static function build_responsive_controls_snapshot( array $settings = [] ): array {
		$font_size = self::extract_responsive_measure( $settings, 'typography_font_size', [ 'unit' => 'px', 'size' => 16 ] );
		$line_h    = self::extract_responsive_measure( $settings, 'typography_line_height', [ 'unit' => 'em', 'size' => 1.5 ] );
		$letter_sp = self::extract_responsive_measure( $settings, 'typography_letter_spacing', [ 'unit' => 'px', 'size' => 0 ] );
		$weight    = self::extract_responsive_scalar( $settings, 'typography_font_weight', '400' );

		$gap     = self::extract_responsive_measure( $settings, 'flex_gap', [ 'unit' => 'px', 'size' => 16 ] );
		$padding = self::extract_responsive_box( $settings, 'padding', [ 'unit' => 'px', 'top' => 24, 'right' => 20, 'bottom' => 24, 'left' => 20, 'isLinked' => false ] );
		$margin  = self::extract_responsive_box( $settings, 'margin', [ 'unit' => 'px', 'top' => 0, 'right' => 0, 'bottom' => 0, 'left' => 0, 'isLinked' => true ] );

		$width      = self::extract_responsive_measure( $settings, 'width', [ 'unit' => '%', 'size' => 100 ] );
		$max_width  = self::extract_responsive_measure( $settings, 'max_width', [ 'unit' => 'px', 'size' => 1200 ] );
		$min_height = self::extract_responsive_measure( $settings, 'min_height', [ 'unit' => 'px', 'size' => 0 ] );

		$alignment   = self::extract_responsive_scalar( $settings, 'align', 'left' );
		$white_space = self::extract_responsive_scalar( $settings, 'white_space', 'normal' );

		return [
			'typography' => [
				'fontFamily'    => (string) ( $settings['typography_font_family'] ?? 'Inter' ),
				'fontSize'      => $font_size,
				'lineHeight'    => $line_h,
				'letterSpacing' => $letter_sp,
				'fontWeight'    => $weight,
			],
			'spacing' => [
				'gap'     => $gap,
				'padding' => $padding,
				'margin'  => $margin,
			],
			'sizing' => [
				'width'     => $width,
				'maxWidth'  => $max_width,
				'minHeight' => $min_height,
			],
			'alignment'  => $alignment,
			'whiteSpace' => $white_space,
		];
	}

	// ------------------------------------------------------------------ //
	// 3. Page Layout & Shell Background Ownership
	// ------------------------------------------------------------------ //

	public function get_page_shell( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = $this->auth->authorize( $request, 'content-structure:read' );
		if ( \is_wp_error( $auth ) ) {
			return $auth;
		}

		$id    = (int) $request->get_param( 'id' );
		$shell = self::read_shell_ownership( $id );
		if ( \is_wp_error( $shell ) ) {
			return $shell;
		}

		return new WP_REST_Response( $shell, 200 );
	}

	public function update_page_shell( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = $this->auth->authorize( $request, 'content-structure:write' );
		if ( \is_wp_error( $auth ) ) {
			return $auth;
		}

		$id        = (int) $request->get_param( 'id' );
		$protected = SiteMemory::refuseIfProtected( $id );
		if ( $protected !== null ) {
			return $protected;
		}

		$body  = $request->get_json_params() ?: [];
		$shell = self::write_shell_ownership( $id, $body );
		if ( \is_wp_error( $shell ) ) {
			return $shell;
		}

		return new WP_REST_Response( $shell, 200 );
	}

	/**
	 * Read normalized ShellOwnership for a page/post.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function read_shell_ownership( int $page_id ): array|WP_Error {
		$post = \get_post( $page_id );
		if ( ! $post || $post->post_status === 'trash' ) {
			return new WP_Error( 'not_found', 'Post not found.', [ 'status' => 404 ] );
		}

		$wp_template = (string) \get_post_meta( $page_id, '_wp_page_template', true );
		$page_layout = self::normalize_page_layout( $wp_template );

		$stored_shell = \get_post_meta( $page_id, '_elementeer_shell_ownership', true );
		$stored_shell = \is_array( $stored_shell ) ? $stored_shell : [];

		$page_settings = \get_post_meta( $page_id, '_elementor_page_settings', true );
		$page_settings = \is_array( $page_settings ) ? $page_settings : [];

		$kit_id       = (int) \get_option( 'elementor_active_kit', 0 );
		$kit_settings = $kit_id > 0 ? \get_post_meta( $kit_id, '_elementor_page_settings', true ) : [];
		$kit_settings = \is_array( $kit_settings ) ? $kit_settings : [];

		$page_bg = (string) ( $page_settings['background_color'] ?? '' );
		$body_bg = (string) ( $kit_settings['body_background_color'] ?? ( $kit_settings['background_color'] ?? '' ) );

		$default_owner = match ( $page_layout ) {
			'elementor_canvas'        => 'page',
			'elementor_header_footer' => 'template',
			default                   => 'theme',
		};
		$default_bg_owner = $page_bg !== '' ? 'page' : ( $body_bg !== '' ? 'body' : $default_owner );

		$owner            = self::valid_shell_owner( (string) ( $stored_shell['owner'] ?? '' ) ) ?? $default_owner;
		$background_owner = self::valid_shell_owner( (string) ( $stored_shell['backgroundOwner'] ?? '' ) ) ?? $default_bg_owner;

		$background_color = $stored_shell['backgroundColor'] ?? ( $page_bg !== '' ? $page_bg : ( $body_bg !== '' ? $body_bg : null ) );

		$css_reset = isset( $stored_shell['cssResetRequired'] )
			? (bool) $stored_shell['cssResetRequired']
			: ( $page_layout === 'elementor_canvas' || $background_owner === 'page' );

		$result = [
			'pageLayout'       => $page_layout,
			'owner'            => $owner,
			'backgroundOwner'  => $background_owner,
			'cssResetRequired' => $css_reset,
		];

		if ( \is_string( $background_color ) && $background_color !== '' ) {
			$result['backgroundColor'] = $background_color;
		}

		return $result;
	}

	/**
	 * Write and persist normalized ShellOwnership for a page/post.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function write_shell_ownership( int $page_id, array $payload ): array|WP_Error {
		$post = \get_post( $page_id );
		if ( ! $post || $post->post_status === 'trash' ) {
			return new WP_Error( 'not_found', 'Post not found.', [ 'status' => 404 ] );
		}

		$page_layout      = (string) ( $payload['pageLayout'] ?? $payload['page_layout'] ?? '' );
		$owner            = (string) ( $payload['owner'] ?? '' );
		$background_owner = (string) ( $payload['backgroundOwner'] ?? $payload['background_owner'] ?? '' );
		$background_color = $payload['backgroundColor'] ?? $payload['background_color'] ?? null;
		$css_reset        = $payload['cssResetRequired'] ?? $payload['css_reset_required'] ?? null;

		if ( ! \in_array( $page_layout, self::SHELL_LAYOUTS, true ) ) {
			return new WP_Error(
				'invalid_shell_ownership',
				\sprintf( 'pageLayout must be one of: %s', \implode( ', ', self::SHELL_LAYOUTS ) ),
				[ 'status' => 400 ]
			);
		}
		if ( ! \in_array( $owner, self::SHELL_OWNERS, true ) ) {
			return new WP_Error(
				'invalid_shell_ownership',
				\sprintf( 'owner must be one of: %s', \implode( ', ', self::SHELL_OWNERS ) ),
				[ 'status' => 400 ]
			);
		}
		if ( ! \in_array( $background_owner, self::SHELL_OWNERS, true ) ) {
			return new WP_Error(
				'invalid_shell_ownership',
				\sprintf( 'backgroundOwner must be one of: %s', \implode( ', ', self::SHELL_OWNERS ) ),
				[ 'status' => 400 ]
			);
		}

		if ( $background_color !== null ) {
			if ( ! \is_string( $background_color ) || ! self::is_valid_css_color( $background_color ) ) {
				return new WP_Error(
					'invalid_shell_ownership',
					'backgroundColor must be a valid hex, rgb/rgba, hsl/hsla, or CSS var() color.',
					[ 'status' => 400 ]
				);
			}
		}

		$wp_template = $page_layout === 'theme' ? 'default' : $page_layout;
		\update_post_meta( $page_id, '_wp_page_template', $wp_template );

		$page_settings = \get_post_meta( $page_id, '_elementor_page_settings', true );
		$page_settings = \is_array( $page_settings ) ? $page_settings : [];

		if ( $background_color !== null && $background_color !== '' ) {
			if ( $background_owner === 'page' ) {
				$page_settings['background_background'] = 'classic';
				$page_settings['background_color']      = $background_color;
				\update_post_meta( $page_id, '_elementor_page_settings', $page_settings );
			}
		}

		$normalized = [
			'pageLayout'       => $page_layout,
			'owner'            => $owner,
			'backgroundOwner'  => $background_owner,
			'cssResetRequired' => $css_reset !== null
				? (bool) $css_reset
				: ( $page_layout === 'elementor_canvas' || $background_owner === 'page' ),
		];
		if ( $background_color !== null && $background_color !== '' ) {
			$normalized['backgroundColor'] = $background_color;
		}

		\update_post_meta( $page_id, '_elementeer_shell_ownership', $normalized );

		if ( \class_exists( '\\Elementor\\Plugin' ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}

		return $normalized;
	}

	// ------------------------------------------------------------------ //
	// 4. Normalized Theme Builder status + NativeDeliverySpec builder
	// ------------------------------------------------------------------ //

	public function get_theme_builder_status( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = $this->auth->authorize( $request, 'theme-structure:read' );
		if ( \is_wp_error( $auth ) ) {
			return $auth;
		}

		return new WP_REST_Response( ThemeBuilder::get_normalized_status(), 200 );
	}

	public function get_page_native_spec( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = $this->auth->authorize( $request, 'content-structure:read' );
		if ( \is_wp_error( $auth ) ) {
			return $auth;
		}

		$id   = (int) $request->get_param( 'id' );
		$spec = self::build_native_delivery_spec( $id, [
			'mode'        => \sanitize_text_field( (string) ( $request->get_param( 'mode' ) ?? 'native-elementor' ) ),
			'environment' => \sanitize_text_field( (string) ( $request->get_param( 'environment' ) ?? 'production' ) ),
		] );

		if ( \is_wp_error( $spec ) ) {
			return $spec;
		}

		return new WP_REST_Response( $spec, 200 );
	}

	/**
	 * Build a contract-compliant NativeDeliverySpec (`elementeer-native-delivery/v1`)
	 * payload from Elementeer Core's introspection, Theme Builder, and shell ownership state.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function build_native_delivery_spec( int $page_id, array $options = [] ): array|WP_Error {
		$shell = self::read_shell_ownership( $page_id );
		if ( \is_wp_error( $shell ) ) {
			return $shell;
		}

		$doc      = ElementorDocument::load( $page_id );
		$elements = $doc->toArray();
		$hash     = $doc->contentHash();
		$kit_id   = (int) \get_option( 'elementor_active_kit', 0 ) ?: 1;

		$total_widgets     = 0;
		$native_widgets    = 0;
		$html_widgets      = 0;
		$shortcode_widgets = 0;
		$max_html_bytes    = 0;
		$typed_controls    = [];
		$fallbacks         = [];
		$first_settings    = [];

		$stack   = PluginStackContext::collect_stack_versions();
		$catalog = self::get_widget_catalog( $stack );

		$doc->traverse( function ( array $el ) use (
			&$total_widgets,
			&$native_widgets,
			&$html_widgets,
			&$shortcode_widgets,
			&$max_html_bytes,
			&$typed_controls,
			&$fallbacks,
			&$first_settings,
			$catalog,
			$page_id,
			$hash
		): void {
			$el_type     = (string) ( $el['elType'] ?? '' );
			$widget_type = (string) ( $el['widgetType'] ?? '' );
			$settings    = \is_array( $el['settings'] ?? null ) ? $el['settings'] : [];
			$el_id       = (string) ( $el['id'] ?? '' );

			if ( empty( $first_settings ) && ! empty( $settings ) ) {
				$first_settings = $settings;
			}

			if ( $el_type !== 'widget' || $widget_type === '' ) {
				return;
			}

			$total_widgets++;

			if ( $widget_type === 'html' ) {
				$html_widgets++;
				$raw_html = (string) ( $settings['html'] ?? '' );
				$bytes    = \max( 1, \strlen( $raw_html ) );
				if ( $bytes > $max_html_bytes ) {
					$max_html_bytes = $bytes;
				}
				$fallbacks[] = [
					'schemaVersion' => 'elementeer-fallback-debt/v1',
					'fallbackId'    => 'fb-' . $page_id . '-' . ( $el_id ?: (string) $html_widgets ),
					'kind'          => 'html_widget',
					'scope'         => 'widget-js-hook',
					'owner'         => 'elementeer-core-introspection',
					'reason'        => 'Bounded HTML widget detected during page introspection',
					'bytes'         => $bytes,
					'maxBytes'      => 2048,
					'pageId'        => $page_id,
					'elementId'     => $el_id ?: 'html-' . $html_widgets,
					'contentHash'   => $hash,
					'withinBudget'  => $bytes <= 2048,
				];
			} elseif ( $widget_type === 'shortcode' ) {
				$shortcode_widgets++;
				$native_widgets = $native_widgets; // no-op
			} else {
				$native_widgets++;
			}

			if ( isset( $catalog[ $widget_type ] ) ) {
				$ctrl_defs = $catalog[ $widget_type ]['controls'] ?? [];
				foreach ( $settings as $k => $v ) {
					$key = (string) $k;
					if ( \in_array( $key, self::UNIVERSAL_CONTROL_KEYS, true ) ) {
						continue;
					}
					if ( \str_ends_with( $key, '_tablet' ) || \str_ends_with( $key, '_mobile' ) ) {
						continue;
					}
					if ( isset( $ctrl_defs[ $key ] ) ) {
						$cdef  = $ctrl_defs[ $key ];
						$entry = [
							'widgetType'   => $widget_type,
							'controlName'  => $cdef['controlName'],
							'controlType'  => $cdef['controlType'],
							'defaultValue' => $cdef['defaultValue'],
							'responsive'   => (bool) $cdef['responsive'],
							'value'        => $v,
						];
						if ( ! empty( $cdef['options'] ) ) {
							$entry['options'] = $cdef['options'];
						}
						if ( ! empty( $cdef['responsive'] ) ) {
							$entry['responsiveValues'] = [
								'desktop' => $v,
								'tablet'  => $settings[ $key . '_tablet' ] ?? $v,
								'mobile'  => $settings[ $key . '_mobile' ] ?? $v,
							];
						}
						$typed_controls[] = $entry;
					}
				}
			}
		} );

		$share       = $total_widgets > 0 ? \round( $native_widgets / $total_widgets, 4 ) : 1.0;
		$is_monolith = $total_widgets > 0 && $native_widgets === 0 && ( $html_widgets > 0 || $shortcode_widgets > 0 );

		$theme_builder = $options['themeBuilder'] ?? ThemeBuilder::get_normalized_status();

		return [
			'schemaVersion'       => 'elementeer-native-delivery/v1',
			'mode'                => $options['mode'] ?? 'native-elementor',
			'environment'         => $options['environment'] ?? 'production',
			'pageId'              => $page_id,
			'contentHash'         => $hash,
			'kitId'               => $kit_id,
			'widgetSummary'       => [
				'totalWidgets'       => $total_widgets,
				'nativeWidgets'      => $native_widgets,
				'htmlWidgets'        => $html_widgets,
				'shortcodeWidgets'   => $shortcode_widgets,
				'nativeWidgetShare'  => $share,
				'isFullPageMonolith' => $is_monolith,
				'maxHtmlBytesOnPage' => $max_html_bytes,
			],
			'responsiveControls'  => self::build_responsive_controls_snapshot( $first_settings ),
			'typedWidgetControls' => $typed_controls,
			'themeBuilder'        => $theme_builder,
			'shellOwnership'      => $shell,
			'fallbacks'           => $fallbacks,
		];
	}

	// ------------------------------------------------------------------ //
	// Internal helpers
	// ------------------------------------------------------------------ //

	private static function typography_controls(): array {
		$px_default = [ 'unit' => 'px', 'size' => 16 ];
		$em_default = [ 'unit' => 'em', 'size' => 1.5 ];
		$ls_default = [ 'unit' => 'px', 'size' => 0 ];

		return [
			'typography_font_family' => self::make_control( 'fontFamily', 'typography_font_family', 'font', 'Inter', [], false ),
			'typography_font_size'   => self::make_control( 'fontSize', 'typography_font_size', 'slider', $px_default, [], true ),
			'typography_line_height' => self::make_control( 'lineHeight', 'typography_line_height', 'slider', $em_default, [], true ),
			'typography_letter_spacing' => self::make_control( 'letterSpacing', 'typography_letter_spacing', 'slider', $ls_default, [], true ),
			'typography_font_weight' => self::make_control( 'fontWeight', 'typography_font_weight', 'select', '400', [ '100', '200', '300', '400', '500', '600', '700', '800', '900', 'normal', 'bold' ], true ),
		];
	}

	private static function spacing_controls(): array {
		$box_default = [ 'unit' => 'px', 'top' => 0, 'right' => 0, 'bottom' => 0, 'left' => 0, 'isLinked' => true ];
		$gap_default = [ 'unit' => 'px', 'size' => 16 ];

		return [
			'flex_gap' => self::make_control( 'gap', 'flex_gap', 'gaps', $gap_default, [], true ),
			'padding'  => self::make_control( 'padding', 'padding', 'dimensions', $box_default, [], true ),
			'margin'   => self::make_control( 'margin', 'margin', 'dimensions', $box_default, [], true ),
		];
	}

	private static function sizing_controls(): array {
		return [
			'width'      => self::make_control( 'width', 'width', 'slider', [ 'unit' => '%', 'size' => 100 ], [], true ),
			'max_width'  => self::make_control( 'maxWidth', 'max_width', 'slider', [ 'unit' => 'px', 'size' => 1200 ], [], true ),
			'min_height' => self::make_control( 'minHeight', 'min_height', 'slider', [ 'unit' => 'px', 'size' => 0 ], [], true ),
		];
	}

	private static function make_control(
		string $control_name,
		string $elementor_key,
		string $control_type,
		mixed $default_value,
		array $options,
		bool $responsive,
		array $min_versions = [],
		array $max_versions = []
	): array {
		$variants = [];
		if ( $responsive ) {
			foreach ( self::BREAKPOINTS as $bp ) {
				$variants[ $bp ] = [
					'elementorKey' => $bp === 'desktop' ? $elementor_key : $elementor_key . '_' . $bp,
					'defaultValue' => $default_value,
				];
			}
		}

		$control = [
			'controlName'  => $control_name,
			'elementorKey' => $elementor_key,
			'controlType'  => $control_type,
			'defaultValue' => $default_value,
			'options'      => $options,
			'responsive'   => $responsive,
			'breakpoints'  => $responsive ? self::BREAKPOINTS : [ 'desktop' ],
		];

		if ( $responsive ) {
			$control['responsiveVariants'] = $variants;
		}
		if ( ! empty( $min_versions ) ) {
			$control['minVersions'] = $min_versions;
		}
		if ( ! empty( $max_versions ) ) {
			$control['maxVersions'] = $max_versions;
		}

		return $control;
	}

	private static function index_controls_by_key( array $controls ): array {
		$indexed = [];
		foreach ( $controls as $k => $ctrl ) {
			$indexed[ (string) $k ] = $ctrl;
			if ( isset( $ctrl['controlName'] ) ) {
				$indexed[ (string) $ctrl['controlName'] ] = $ctrl;
			}
			if ( isset( $ctrl['elementorKey'] ) ) {
				$indexed[ (string) $ctrl['elementorKey'] ] = $ctrl;
			}
		}
		return $indexed;
	}

	private static function check_version_constraints(
		string $widget_type,
		?string $control_name,
		array $min_versions,
		array $stack,
		array $max_versions = []
	): bool|WP_Error {
		foreach ( $min_versions as $dep => $required ) {
			$installed = self::resolve_dependency_version( (string) $dep, $stack );
			if ( $installed === null || $installed === '' ) {
				return new WP_Error(
					'INCOMPATIBLE_WIDGET_CONTROL',
					\sprintf(
						'%s requires "%s" >= %s, which is not active in the current stack.',
						$control_name !== null ? \sprintf( 'Control "%s" on widget "%s"', $control_name, $widget_type ) : \sprintf( 'Widget "%s"', $widget_type ),
						$dep,
						$required
					),
					[
						'status'           => 422,
						'widgetType'       => $widget_type,
						'controlName'      => $control_name,
						'dependency'       => $dep,
						'requiredVersion'  => $required,
						'installedVersion' => $installed,
					]
				);
			}
			if ( \version_compare( $installed, (string) $required, '<' ) ) {
				return new WP_Error(
					'INCOMPATIBLE_WIDGET_CONTROL',
					\sprintf(
						'%s requires "%s" >= %s (installed: %s).',
						$control_name !== null ? \sprintf( 'Control "%s" on widget "%s"', $control_name, $widget_type ) : \sprintf( 'Widget "%s"', $widget_type ),
						$dep,
						$required,
						$installed
					),
					[
						'status'           => 422,
						'widgetType'       => $widget_type,
						'controlName'      => $control_name,
						'dependency'       => $dep,
						'requiredVersion'  => $required,
						'installedVersion' => $installed,
					]
				);
			}
		}

		foreach ( $max_versions as $dep => $max_allowed ) {
			$installed = self::resolve_dependency_version( (string) $dep, $stack );
			if ( $installed !== null && $installed !== '' && \version_compare( $installed, (string) $max_allowed, '>' ) ) {
				return new WP_Error(
					'INCOMPATIBLE_WIDGET_CONTROL',
					\sprintf(
						'%s supports "%s" <= %s (installed: %s).',
						$control_name !== null ? \sprintf( 'Control "%s" on widget "%s"', $control_name, $widget_type ) : \sprintf( 'Widget "%s"', $widget_type ),
						$dep,
						$max_allowed,
						$installed
					),
					[
						'status'           => 422,
						'widgetType'       => $widget_type,
						'controlName'      => $control_name,
						'dependency'       => $dep,
						'maxVersion'       => $max_allowed,
						'installedVersion' => $installed,
					]
				);
			}
		}

		return true;
	}

	private static function resolve_dependency_version( string $dep, array $stack ): ?string {
		if ( isset( $stack[ $dep ] ) && \is_array( $stack[ $dep ] ) ) {
			if ( array_key_exists( 'active', $stack[ $dep ] ) && ! $stack[ $dep ]['active'] ) {
				return null;
			}
			$ver = $stack[ $dep ]['version'] ?? null;
			return $ver !== null ? (string) $ver : null;
		}

		foreach ( $stack['addons'] ?? [] as $addon ) {
			if ( \is_array( $addon ) && ( $addon['slug'] ?? '' ) === $dep && ! empty( $addon['active'] ) ) {
				return (string) ( $addon['version'] ?? '' );
			}
		}

		return null;
	}

	private static function get_available_menu_slugs(): array {
		if ( ! \function_exists( 'wp_get_nav_menus' ) ) {
			return [];
		}
		$menus = \wp_get_nav_menus();
		if ( ! \is_array( $menus ) ) {
			return [];
		}
		$slugs = [];
		foreach ( $menus as $menu ) {
			if ( \is_object( $menu ) && isset( $menu->slug ) ) {
				$slugs[] = (string) $menu->slug;
			} elseif ( \is_array( $menu ) && isset( $menu['slug'] ) ) {
				$slugs[] = (string) $menu['slug'];
			}
		}
		return $slugs;
	}

	private static function infer_addon_from_widget_name( string $name ): ?string {
		$prefixes = [
			'tp-'         => 'the-plus-addons',
			'ts-'         => 'voxel',
			'eael-'       => 'essential-addons',
			'elementskit' => 'elementskit',
			'ekit-'       => 'elementskit',
			'pp-'         => 'powerpack',
			'premium-'    => 'premium-addons',
			'happy-'      => 'happy-addons',
			'uael-'       => 'ultimate-addons',
		];

		foreach ( $prefixes as $prefix => $slug ) {
			if ( \str_starts_with( $name, $prefix ) ) {
				return $slug;
			}
		}
		return null;
	}

	private static function normalize_page_layout( string $wp_template ): string {
		if ( $wp_template === '' || $wp_template === 'default' ) {
			return 'default';
		}
		if ( \in_array( $wp_template, [ 'elementor_canvas', 'elementor_header_footer', 'theme' ], true ) ) {
			return $wp_template;
		}
		return 'theme';
	}

	private static function valid_shell_owner( string $value ): ?string {
		return \in_array( $value, self::SHELL_OWNERS, true ) ? $value : null;
	}

	private static function is_valid_css_color( string $color ): bool {
		$trimmed = \trim( $color );
		if ( $trimmed === '' ) {
			return false;
		}
		if ( \preg_match( '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $trimmed ) ) {
			return true;
		}
		if ( \preg_match( '/^(?:rgb|rgba|hsl|hsla)\([^()]+\)$/i', $trimmed ) ) {
			return true;
		}
		if ( \preg_match( '/^var\(--[a-zA-Z0-9_-]+\)$/', $trimmed ) ) {
			return true;
		}
		return false;
	}

	private static function extract_responsive_measure( array $settings, string $key, array $default ): array {
		$desktop = \is_array( $settings[ $key ] ?? null ) ? $settings[ $key ] : $default;
		$tablet  = \is_array( $settings[ $key . '_tablet' ] ?? null ) ? $settings[ $key . '_tablet' ] : $desktop;
		$mobile  = \is_array( $settings[ $key . '_mobile' ] ?? null ) ? $settings[ $key . '_mobile' ] : $tablet;

		return [
			'desktop' => [
				'unit' => (string) ( $desktop['unit'] ?? $default['unit'] ),
				'size' => $desktop['size'] ?? $default['size'],
			],
			'tablet'  => [
				'unit' => (string) ( $tablet['unit'] ?? $desktop['unit'] ?? $default['unit'] ),
				'size' => $tablet['size'] ?? $desktop['size'] ?? $default['size'],
			],
			'mobile'  => [
				'unit' => (string) ( $mobile['unit'] ?? $tablet['unit'] ?? $default['unit'] ),
				'size' => $mobile['size'] ?? $tablet['size'] ?? $default['size'],
			],
		];
	}

	private static function extract_responsive_box( array $settings, string $key, array $default ): array {
		$desktop = \is_array( $settings[ $key ] ?? null ) ? $settings[ $key ] : $default;
		$tablet  = \is_array( $settings[ $key . '_tablet' ] ?? null ) ? $settings[ $key . '_tablet' ] : $desktop;
		$mobile  = \is_array( $settings[ $key . '_mobile' ] ?? null ) ? $settings[ $key . '_mobile' ] : $tablet;

		$norm = static fn ( array $box, array $fallback ): array => [
			'unit'     => (string) ( $box['unit'] ?? $fallback['unit'] ),
			'top'      => $box['top'] ?? $fallback['top'],
			'right'    => $box['right'] ?? $fallback['right'],
			'bottom'   => $box['bottom'] ?? $fallback['bottom'],
			'left'     => $box['left'] ?? $fallback['left'],
			'isLinked' => (bool) ( $box['isLinked'] ?? $fallback['isLinked'] ),
		];

		return [
			'desktop' => $norm( $desktop, $default ),
			'tablet'  => $norm( $tablet, $desktop ),
			'mobile'  => $norm( $mobile, $tablet ),
		];
	}

	private static function extract_responsive_scalar( array $settings, string $key, mixed $default ): array {
		$desktop = $settings[ $key ] ?? $default;
		$tablet  = $settings[ $key . '_tablet' ] ?? $desktop;
		$mobile  = $settings[ $key . '_mobile' ] ?? $tablet;

		return [
			'desktop' => $desktop,
			'tablet'  => $tablet,
			'mobile'  => $mobile,
		];
	}
}
