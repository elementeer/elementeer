<?php

declare(strict_types=1);

namespace Elementeer\MCP\Api;

use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use Elementeer\MCP\Auth\Manager as Auth;
use Elementeer\MCP\Addons\Registry;

final class Addons {

	private Auth $auth;

	public function __construct() {
		$this->auth = Auth::get_instance();
	}

	public function list_addons( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = $this->auth->authorize( $request, 'addon-analysis:read' );
		if ( \is_wp_error( $auth ) ) {
			return $auth;
		}

		$registry = Registry::get_instance();
		$addons   = $registry->get_addons();

		$response = [];
		foreach ( $addons as $slug => $data ) {
			$response[] = [
				'slug'         => $slug,
				'label'        => $data['label'],
				'version'      => $data['version'],
				'capabilities' => $data['capabilities'],
			];
		}

		return new WP_REST_Response( [
			'addons' => $response,
			'total'  => count( $response ),
		] );
	}

	public function list_detailed( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = $this->auth->authorize( $request, 'addon-analysis:read' );
		if ( \is_wp_error( $auth ) ) {
			return $auth;
		}

		$registry = Registry::get_instance();
		$addons   = $registry->get_addons();

		$response = [];
		foreach ( $addons as $slug => $data ) {
			$slugStr    = (string) $slug;
			$addonData  = \is_array( $data ) ? $data : [];
			$plugin     = $this->get_plugin_info( $slugStr );
			$toolErrors = [];
			$tools      = $this->resolve_addon_tools( $slugStr, $addonData, $toolErrors );

			$routePrefix = \array_key_exists( 'route_prefix', $addonData )
				? ( \is_string( $addonData['route_prefix'] ) ? $addonData['route_prefix'] : null )
				: $slugStr;

			$response[] = [
				'slug'          => $slugStr,
				'label'         => $addonData['label'] ?? $slugStr,
				'version'       => $addonData['version'] ?? '0.0.0',
				'capabilities'  => $addonData['capabilities'] ?? [],
				'registered_at' => $addonData['registered_at'] ?? '',
				'plugin'        => $plugin,
				'widgets'       => $this->detect_widgets( $slugStr ),
				'route_prefix'  => $routePrefix,
				'tools'         => $tools,
				'tool_errors'   => $toolErrors,
			];
		}

		return new WP_REST_Response( [
			'addons' => $response,
			'total'  => count( $response ),
		] );
	}

	/**
	 * Register an addon together with optional validated tool descriptors.
	 *
	 * Validates route_prefix and all descriptors before touching Registry or
	 * AddonToolDescriptors so a rejected descriptor never mutates other addons.
	 *
	 * @param string               $slug   Addon registry slug.
	 * @param array<string, mixed> $config Addon metadata and optional 'route_prefix'/'tools' config.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function register_addon( string $slug, array $config ): array|WP_Error {
		if ( ! AddonToolDescriptors::is_valid_slug( $slug ) ) {
			return new WP_Error(
				AddonToolDescriptors::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Invalid addon slug "%s".', $slug ),
				[ 'status' => 400, 'addon' => $slug, 'field' => 'slug' ]
			);
		}

		$registry   = Registry::get_instance();
		$isNewAddon = null === $registry->get_addon( $slug );

		$routePrefix = AddonToolDescriptors::resolve_and_validate_route_prefix(
			$slug,
			$config,
			$registry->get_addons()
		);
		if ( \is_wp_error( $routePrefix ) ) {
			return $routePrefix;
		}

		$hasTools = \array_key_exists( 'tools', $config );
		$tools    = [];
		if ( $hasTools ) {
			$validated = AddonToolDescriptors::validate_descriptors( $slug, $config['tools'], $routePrefix );
			if ( \is_wp_error( $validated ) ) {
				return $validated;
			}
			$tools = $validated;
		}

		$registry->register( $slug, $config );

		if ( $isNewAddon && $hasTools ) {
			AddonToolDescriptors::register( $slug, $tools, $routePrefix );
		}

		$storedAddon = $registry->get_addon( $slug ) ?? [];

		return \array_merge(
			[ 'slug' => $slug ],
			$storedAddon,
			[ 'tools' => AddonToolDescriptors::get_for_addon( $slug ) ]
		);
	}

	/**
	 * Validate and register tool descriptors for an addon slug.
	 *
	 * @return list<array<string, mixed>>|WP_Error
	 */
	public static function register_tools( string $slug, mixed $tools ): array|WP_Error {
		$addon = Registry::get_instance()->get_addon( $slug );
		if ( \is_array( $addon ) && \array_key_exists( 'route_prefix', $addon ) ) {
			if ( ! \is_string( $addon['route_prefix'] ) || '' === $addon['route_prefix'] ) {
				return new WP_Error(
					AddonToolDescriptors::ERROR_INVALID_ROUTE_PREFIX,
					\sprintf( 'Addon "%s" does not have a valid route_prefix.', $slug ),
					[ 'status' => 400, 'addon' => $slug, 'field' => 'route_prefix' ]
				);
			}

			return AddonToolDescriptors::register( $slug, $tools, $addon['route_prefix'] );
		}

		return AddonToolDescriptors::register( $slug, $tools );
	}

	/**
	 * Resolve and validate tool descriptors for a single addon entry, collecting
	 * sanitized validation and filter errors additively into $toolErrors.
	 *
	 * @param array<string, mixed>                      $data
	 * @param list<array{code: string, message: string}> $toolErrors
	 * @return list<array<string, mixed>>
	 */
	private function resolve_addon_tools( string $slug, array $data, array &$toolErrors = [] ): array {
		$toolErrors = $this->extract_stored_tool_errors( $data );

		$hasPrefixKey = \array_key_exists( 'route_prefix', $data );
		$routePrefix  = $hasPrefixKey
			? ( \is_string( $data['route_prefix'] ) && '' !== $data['route_prefix'] ? $data['route_prefix'] : null )
			: $slug;

		$tools = $this->resolve_registered_tools( $slug, $data, $routePrefix, $toolErrors );

		if ( ! \function_exists( 'apply_filters' ) ) {
			return $tools;
		}

		try {
			$filtered = \apply_filters( 'elementeer_addon_tool_descriptors', $tools, $slug, $data );
		} catch ( \Throwable $e ) {
			$this->record_sanitized_tool_error(
				$toolErrors,
				'Filter failed',
				$slug,
				'addon_tool_filter_error',
				AddonToolDescriptors::sanitize_throwable( $e )
			);
			return $tools;
		}

		if ( $filtered === $tools ) {
			return $tools;
		}

		if ( null === $routePrefix ) {
			$this->record_sanitized_tool_error(
				$toolErrors,
				'Rejected filtered tool descriptors',
				$slug,
				AddonToolDescriptors::ERROR_INVALID_ROUTE_PREFIX,
				\sprintf( 'Cannot accept filtered tools for "%s" without a valid route_prefix.', $slug )
			);
			return $tools;
		}

		$validated = AddonToolDescriptors::validate_descriptors( $slug, $filtered, $routePrefix );
		if ( ! \is_wp_error( $validated ) ) {
			return $validated;
		}

		$this->record_sanitized_tool_error(
			$toolErrors,
			'Rejected filtered tool descriptors',
			$slug,
			(string) $validated->get_error_code(),
			$validated->get_error_message()
		);

		return $tools;
	}

	/**
	 * @param array<string, mixed> $data
	 * @return list<array{code: string, message: string}>
	 */
	private function extract_stored_tool_errors( array $data ): array {
		$errors = [];
		if ( ! \is_array( $data['tool_errors'] ?? null ) ) {
			return $errors;
		}

		foreach ( $data['tool_errors'] as $entry ) {
			if ( \is_array( $entry ) && isset( $entry['code'], $entry['message'] ) ) {
				$errors[] = [
					'code'    => (string) $entry['code'],
					'message' => AddonToolDescriptors::sanitize_error_message( (string) $entry['message'] ),
				];
			}
		}

		return $errors;
	}

	/**
	 * @param array<string, mixed>                       $data
	 * @param list<array{code: string, message: string}> $toolErrors
	 * @return list<array<string, mixed>>
	 */
	private function resolve_registered_tools( string $slug, array $data, ?string $routePrefix, array &$toolErrors ): array {
		if ( null === $routePrefix ) {
			return [];
		}

		$tools = AddonToolDescriptors::get_for_addon( $slug );
		if ( [] !== $tools || ! \array_key_exists( 'tools', $data ) ) {
			return $tools;
		}

		if ( \array_key_exists( 'tool_errors', $data ) && ( empty( $data['tools'] ) || ! \is_array( $data['tools'] ) ) ) {
			return [];
		}

		$validated = AddonToolDescriptors::validate_descriptors( $slug, $data['tools'], $routePrefix );
		if ( ! \is_wp_error( $validated ) ) {
			return $validated;
		}

		if ( ! \array_key_exists( 'tool_errors', $data ) ) {
			$this->record_sanitized_tool_error(
				$toolErrors,
				'Rejected tool descriptors',
				$slug,
				(string) $validated->get_error_code(),
				$validated->get_error_message()
			);
		}

		return [];
	}

	/**
	 * @param list<array{code: string, message: string}> $toolErrors
	 */
	private function record_sanitized_tool_error(
		array &$toolErrors,
		string $logPrefix,
		string $slug,
		string $code,
		string $rawMessage
	): void {
		$sanitized = AddonToolDescriptors::sanitize_error_message( $rawMessage );
		\error_log( \sprintf(
			'[Elementeer Addons] %s for "%s": %s',
			$logPrefix,
			$slug,
			$sanitized
		) );
		$toolErrors[] = [
			'code'    => $code,
			'message' => $sanitized,
		];
	}

	private function get_plugin_info( string $slug ): ?array {
		$plugin_slugs = [
			'voxel'                     => 'voxel/voxel.php',
			'essential-addons'          => 'essential-addons-for-elementor-lite/essential_adons_elementor.php',
			'elementskit'               => 'elementskit-lite/elementskit.php',
			'powerpack'                 => 'powerpack-lite-for-elementor/powerpack-lite-elementor.php',
			'premium-addons'            => 'premium-addons-for-elementor/premium-addons-for-elementor.php',
			'happy-addons'              => 'happy-elementor-addons/happy-elementor-addons.php',
			'the-plus-addons'           => 'the-plus-addons-for-elementor-page-builder/theplus_elementor_addon.php',
			'ultimate-addons'           => 'ultimate-elementor/ultimate-elementor.php',
		];

		$plugin_file = $plugin_slugs[ $slug ] ?? null;
		if ( ! $plugin_file ) {
			return null;
		}

		if ( ! \defined( 'WP_PLUGIN_DIR' ) ) {
			return null;
		}

		if ( ! \function_exists( 'get_plugin_data' ) ) {
			if ( ! \defined( 'ABSPATH' ) ) {
				return null;
			}
			$pluginPhp = ABSPATH . 'wp-admin/includes/plugin.php';
			if ( ! \is_file( $pluginPhp ) ) {
				return null;
			}
			require_once $pluginPhp;
		}

		$plugin_path = WP_PLUGIN_DIR . '/' . $plugin_file;
		if ( ! file_exists( $plugin_path ) ) {
			return [
				'installed' => false,
				'active'    => false,
				'name'      => null,
				'version'   => null,
			];
		}

		$data = \get_plugin_data( $plugin_path, false, false );

		return [
			'installed' => true,
			'active'    => \function_exists( 'is_plugin_active' ) ? \is_plugin_active( $plugin_file ) : false,
			'name'      => $data['Name'],
			'version'   => $data['Version'],
		];
	}

	private function detect_widgets( string $slug ): array {
		$prefixes = [
			'essential-addons' => 'eael',
			'elementskit'      => 'ekit',
			'powerpack'        => 'pp',
			'premium-addons'   => 'premium',
			'happy-addons'     => 'happy',
			'the-plus-addons'  => 'tp',
			'ultimate-addons'  => 'uael',
		];

		$prefix = $prefixes[ $slug ] ?? null;
		if ( ! $prefix ) {
			return [];
		}

		$widgets = [];
		$base_class = '\\Elementor\\Widget_Base';

		foreach ( \get_declared_classes() as $class ) {
			if ( \is_subclass_of( $class, $base_class ) ) {
				$short_name = ( new \ReflectionClass( $class ) )->getShortName();
				if ( \stripos( $short_name, $prefix ) === 0 ) {
					$widgets[] = $short_name;
				}
			}
		}

		return $widgets;
	}
}
