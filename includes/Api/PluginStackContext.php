<?php

declare(strict_types=1);

namespace Elementeer\MCP\Api;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Elementeer\MCP\Auth\Manager as Auth;

final class PluginStackContext {

	private Auth $auth;

	public function __construct() {
		$this->auth = Auth::get_instance();
	}

	public function get_context( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = $this->auth->authorize( $request, 'plugin-stack-context:read' );
		if ( \is_wp_error( $auth ) ) {
			return $auth;
		}

		return new WP_REST_Response( $this->build_context() );
	}

	/**
	 * Refresh plugin stack context data.
	 *
	 * Rescans active plugins, Elementor status, and WordPress environment,
	 * returning updated context identical in structure to get_context().
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function refresh( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = Auth::get_instance()->authorize( $request, 'plugin-stack-context:prepare' );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}

		return new WP_REST_Response( $this->build_context(), 200 );
	}

	public function build_context(): array {
		$all_plugins = \function_exists( 'get_plugins' ) ? \get_plugins() : [];
		$active      = (array) \get_option( 'active_plugins', [] );

		$plugins = [];
		foreach ( $all_plugins as $file => $data ) {
			$plugins[] = [
				'slug'        => \dirname( $file ),
				'name'        => $data['Name'] ?? \dirname( $file ),
				'version'     => $data['Version'] ?? '',
				'author'      => $data['Author'] ?? '',
				'active'      => \in_array( $file, $active, true ),
				'plugin_uri'  => $data['PluginURI'] ?? '',
			];
		}

		return [
			'plugins'        => $plugins,
			'active_count'   => \count( $active ),
			'total_count'    => \count( $all_plugins ),
			'php_version'    => PHP_VERSION,
			'wp_version'     => \get_bloginfo( 'version' ),
			'elementor'      => \defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : null,
			'elementor_pro'  => \defined( 'ELEMENTOR_PRO_VERSION' ) ? ELEMENTOR_PRO_VERSION : null,
			'stack_versions' => self::collect_stack_versions(),
		];
	}

	/**
	 * Collect normalized installed versions for WordPress, Elementor, Elementor Pro,
	 * Elementeer Core, Elementeer Pro, active theme, and active Elementor addons.
	 *
	 * @return array<string, mixed>
	 */
	public static function collect_stack_versions(): array {
		$all_plugins = \function_exists( 'get_plugins' ) ? (array) \get_plugins() : [];
		$active      = (array) \get_option( 'active_plugins', [] );

		$active_by_slug = [];
		foreach ( $all_plugins as $file => $data ) {
			if ( \in_array( $file, $active, true ) ) {
				$slug = \dirname( $file );
				if ( $slug === '.' ) {
					$slug = \basename( $file, '.php' );
				}
				$active_by_slug[ $slug ] = [
					'file'    => $file,
					'name'    => (string) ( $data['Name'] ?? $slug ),
					'version' => (string) ( $data['Version'] ?? '' ),
				];
			}
		}

		$wp_version = \function_exists( 'get_bloginfo' ) ? (string) \get_bloginfo( 'version' ) : '';

		$el_version     = \defined( 'ELEMENTOR_VERSION' ) ? (string) ELEMENTOR_VERSION : null;
		$el_pro_version = \defined( 'ELEMENTOR_PRO_VERSION' ) ? (string) ELEMENTOR_PRO_VERSION : null;

		$core_version = \defined( 'ELEMENTEER_VERSION' ) ? (string) ELEMENTEER_VERSION : '2.4.1';

		$pro_version = \defined( 'ELEMENTEER_PRO_VERSION' ) ? (string) ELEMENTEER_PRO_VERSION : null;
		if ( $pro_version === null && isset( $active_by_slug['elementeer-pro'] ) ) {
			$pro_version = $active_by_slug['elementeer-pro']['version'] ?: null;
		}
		$pro_active = $pro_version !== null || \class_exists( '\\Elementeer\\Pro\\Plugin' );

		$theme = self::collect_theme_version();
		$addons = self::collect_active_addons( $active_by_slug, $theme );

		return [
			'wordpress'      => [
				'version' => $wp_version,
				'php'     => PHP_VERSION,
			],
			'elementor'      => [
				'active'  => $el_version !== null,
				'version' => $el_version,
			],
			'elementor_pro'  => [
				'active'  => $el_pro_version !== null,
				'version' => $el_pro_version,
			],
			'elementeer'     => [
				'active'  => true,
				'version' => $core_version,
			],
			'elementeer_pro' => [
				'active'  => $pro_active,
				'version' => $pro_version,
			],
			'theme'          => $theme,
			'addons'         => $addons,
		];
	}

	private static function collect_theme_version(): array {
		if ( ! \function_exists( 'wp_get_theme' ) ) {
			return [
				'slug'     => '',
				'name'     => '',
				'version'  => '',
				'template' => '',
				'is_child' => false,
			];
		}

		$theme = \wp_get_theme();
		if ( \is_array( $theme ) ) {
			$slug     = (string) ( $theme['slug'] ?? $theme['stylesheet'] ?? '' );
			$template = (string) ( $theme['template'] ?? $slug );
			return [
				'slug'     => $slug,
				'name'     => (string) ( $theme['name'] ?? $slug ),
				'version'  => (string) ( $theme['version'] ?? '' ),
				'template' => $template,
				'is_child' => $slug !== '' && $template !== '' && $slug !== $template,
			];
		}

		if ( \is_object( $theme ) && \method_exists( $theme, 'get_stylesheet' ) ) {
			$slug     = (string) $theme->get_stylesheet();
			$template = \method_exists( $theme, 'get_template' ) ? (string) $theme->get_template() : $slug;
			return [
				'slug'     => $slug,
				'name'     => \method_exists( $theme, 'get' ) ? (string) $theme->get( 'Name' ) : $slug,
				'version'  => \method_exists( $theme, 'get' ) ? (string) $theme->get( 'Version' ) : '',
				'template' => $template,
				'is_child' => $slug !== '' && $template !== '' && $slug !== $template,
			];
		}

		return [
			'slug'     => '',
			'name'     => '',
			'version'  => '',
			'template' => '',
			'is_child' => false,
		];
	}

	/**
	 * @param array<string, array{file: string, name: string, version: string}> $active_by_slug
	 * @param array{slug: string, name: string, version: string, template: string, is_child: bool} $theme
	 * @return array<int, array{slug: string, name: string, version: string, active: bool, source: string}>
	 */
	private static function collect_active_addons( array $active_by_slug, array $theme ): array {
		$addons_map = [];

		// 1. Registered Elementeer add-ons via Registry
		$registry = \Elementeer\MCP\Addons\Registry::get_instance();
		foreach ( $registry->get_addons() as $slug => $data ) {
			$addons_map[ $slug ] = [
				'slug'    => (string) $slug,
				'name'    => (string) ( $data['label'] ?? $slug ),
				'version' => (string) ( $data['version'] ?? '0.0.0' ),
				'active'  => true,
				'source'  => 'registry',
			];
		}

		// 2. Known Elementor addon plugins (active_plugins)
		$known_plugins = [
			'the-plus-addons' => [
				'label'     => 'The Plus Addons for Elementor',
				'dirs'      => [ 'the-plus-addons-for-elementor-page-builder', 'the-plus-addons-for-elementor-page-builder-pro' ],
				'constants' => [ 'THEPLUS_PRO_VERSION', 'THEPLUS_VERSION' ],
			],
			'voxel' => [
				'label'     => 'Voxel',
				'dirs'      => [ 'voxel', 'elementeer-addon-voxel' ],
				'constants' => [ 'VOXEL_VERSION' ],
			],
			'essential-addons' => [
				'label'     => 'Essential Addons for Elementor',
				'dirs'      => [ 'essential-addons-for-elementor-lite', 'essential-addons-elementor' ],
				'constants' => [ 'EAEL_PLUGIN_VERSION' ],
			],
			'elementskit' => [
				'label'     => 'ElementsKit',
				'dirs'      => [ 'elementskit-lite', 'elementskit' ],
				'constants' => [ 'ELEMENTSKIT_VERSION', 'ELEMENTS_KIT_VERSION' ],
			],
			'powerpack' => [
				'label'     => 'PowerPack Addons for Elementor',
				'dirs'      => [ 'powerpack-lite-for-elementor', 'powerpack-elements' ],
				'constants' => [ 'POWERPACK_ELEMENTS_VER' ],
			],
			'premium-addons' => [
				'label'     => 'Premium Addons for Elementor',
				'dirs'      => [ 'premium-addons-for-elementor' ],
				'constants' => [ 'PREMIUM_ADDONS_VERSION' ],
			],
			'happy-addons' => [
				'label'     => 'Happy Elementor Addons',
				'dirs'      => [ 'happy-elementor-addons', 'happy-elementor-addons-pro' ],
				'constants' => [ 'HAPPY_ADDONS_VERSION' ],
			],
			'ultimate-addons' => [
				'label'     => 'Ultimate Addons for Elementor',
				'dirs'      => [ 'ultimate-elementor' ],
				'constants' => [ 'UAEL_VER' ],
			],
		];

		foreach ( $known_plugins as $canonical_slug => $spec ) {
			foreach ( $spec['dirs'] as $dir ) {
				if ( isset( $active_by_slug[ $dir ] ) ) {
					$info = $active_by_slug[ $dir ];
					if ( ! isset( $addons_map[ $canonical_slug ] ) || empty( $addons_map[ $canonical_slug ]['version'] ) ) {
						$addons_map[ $canonical_slug ] = [
							'slug'    => $canonical_slug,
							'name'    => $info['name'] ?: $spec['label'],
							'version' => $info['version'],
							'active'  => true,
							'source'  => 'plugin',
						];
					}
					break;
				}
			}

			if ( ! isset( $addons_map[ $canonical_slug ] ) ) {
				foreach ( $spec['constants'] as $const ) {
					if ( \defined( $const ) ) {
						$addons_map[ $canonical_slug ] = [
							'slug'    => $canonical_slug,
							'name'    => $spec['label'],
							'version' => (string) \constant( $const ),
							'active'  => true,
							'source'  => 'constant',
						];
						break;
					}
				}
			}
		}

		// Voxel is commonly installed as an active WordPress theme or parent theme
		if ( ! isset( $addons_map['voxel'] ) && ( \strtolower( $theme['slug'] ) === 'voxel' || \strtolower( $theme['template'] ) === 'voxel' ) ) {
			$addons_map['voxel'] = [
				'slug'    => 'voxel',
				'name'    => $theme['name'] ?: 'Voxel',
				'version' => $theme['version'],
				'active'  => true,
				'source'  => 'theme',
			];
		}

		return \array_values( $addons_map );
	}
}
