<?php

declare(strict_types=1);

namespace Elementeer\MCP\Api;

use WP_Error;

/**
 * Validates, normalizes, and stores addon tool descriptors (schema v1).
 *
 * Every descriptor must stay strictly under `/wp-json/elementeer/v1/<addon-slug>/`.
 * Rejected descriptors return a named WP_Error without mutating other addons.
 */
final class AddonToolDescriptors {

	public const SCHEMA_VERSION = 'v1';
	public const SCHEMA_FILE    = 'addon-tool-descriptor-v1.schema.json';

	public const MAX_TOOLS_PER_ADDON         = 50;
	public const MAX_NAME_LENGTH             = 64;
	public const MAX_DESCRIPTION_LENGTH      = 512;
	public const MAX_ROUTE_LENGTH            = 256;
	public const MAX_INPUT_SCHEMA_BYTES      = 4096;
	public const MAX_INPUT_SCHEMA_PROPERTIES = 32;
	public const MAX_INPUT_SCHEMA_DEPTH      = 5;
	public const MAX_INPUT_SCHEMA_ROOT_KEYS  = 16;

	public const ALLOWED_METHODS     = [ 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ];
	public const ALLOWED_RISK_LEVELS = [ 'L1', 'L2', 'L3' ];

	public const ROUTE_NAMESPACE_PREFIX = '/wp-json/elementeer/v1/';

	public const ERROR_INVALID_DESCRIPTOR  = 'invalid_tool_descriptor';
	public const ERROR_ROUTE_OUT_OF_SCOPE  = 'addon_tool_route_out_of_scope';

	private const REQUIRED_FIELDS = [
		'name',
		'description',
		'method',
		'route',
		'risk_level',
		'read_only',
	];

	private const ALLOWED_FIELDS = [
		'name',
		'description',
		'method',
		'route',
		'risk_level',
		'read_only',
		'input_schema',
	];

	/** @var array<string, list<array<string, mixed>>> */
	private static array $descriptors = [];

	/**
	 * Absolute filesystem path to the versioned v1 JSON Schema file.
	 */
	public static function schema_path(): string {
		return __DIR__ . '/' . self::SCHEMA_FILE;
	}

	/**
	 * Load and decode the v1 JSON Schema definition.
	 *
	 * @return array<string, mixed>
	 */
	public static function load_schema(): array {
		$path = self::schema_path();
		$raw  = \is_readable( $path ) ? \file_get_contents( $path ) : false;
		if ( ! \is_string( $raw ) ) {
			throw new \RuntimeException( 'Unable to read addon tool descriptor schema.' );
		}

		$decoded = \json_decode( $raw, true );
		if ( ! \is_array( $decoded ) ) {
			throw new \RuntimeException( 'Invalid JSON in addon tool descriptor schema.' );
		}

		return $decoded;
	}

	/**
	 * Check whether an addon slug is safe for use in a REST route prefix.
	 */
	public static function is_valid_slug( string $slug ): bool {
		return 1 === \preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $slug );
	}

	/**
	 * Return the required REST route prefix for an addon slug.
	 */
	public static function route_prefix_for_addon( string $slug ): string {
		return self::ROUTE_NAMESPACE_PREFIX . $slug . '/';
	}

	/**
	 * Validate and store all tool descriptors for a single addon atomically.
	 *
	 * @param string $slug  Addon registry slug.
	 * @param mixed  $tools Candidate list of tool descriptors.
	 * @return list<array<string, mixed>>|WP_Error
	 */
	public static function register( string $slug, mixed $tools ): array|WP_Error {
		$validated = self::validate_descriptors( $slug, $tools );
		if ( \is_wp_error( $validated ) ) {
			return $validated;
		}

		self::$descriptors[ $slug ] = $validated;

		return $validated;
	}

	/**
	 * Return validated descriptors stored for an addon slug.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function get_for_addon( string $slug ): array {
		return self::$descriptors[ $slug ] ?? [];
	}

	/**
	 * Return all stored validated descriptors indexed by addon slug.
	 *
	 * @return array<string, list<array<string, mixed>>>
	 */
	public static function all(): array {
		return self::$descriptors;
	}

	/**
	 * Remove stored descriptors for a single addon slug.
	 */
	public static function clear_for_addon( string $slug ): void {
		unset( self::$descriptors[ $slug ] );
	}

	/**
	 * Clear all stored descriptors (primarily for test isolation).
	 */
	public static function reset(): void {
		self::$descriptors = [];
	}

	/**
	 * Validate and normalize an addon's tool descriptor list.
	 *
	 * @return list<array<string, mixed>>|WP_Error
	 */
	public static function validate_descriptors( string $slug, mixed $descriptors ): array|WP_Error {
		if ( ! self::is_valid_slug( $slug ) ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Invalid addon slug "%s" for tool descriptor registration.', $slug ),
				[ 'addon' => $slug, 'field' => 'slug' ]
			);
		}

		if ( ! \is_array( $descriptors ) || ! self::is_list_array( $descriptors ) ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Addon "%s" tools must be provided as a list.', $slug ),
				[ 'addon' => $slug, 'field' => 'tools' ]
			);
		}

		if ( \count( $descriptors ) > self::MAX_TOOLS_PER_ADDON ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf(
					'Addon "%s" exceeds the maximum of %d tool descriptors.',
					$slug,
					self::MAX_TOOLS_PER_ADDON
				),
				[ 'addon' => $slug, 'field' => 'tools', 'limit' => self::MAX_TOOLS_PER_ADDON ]
			);
		}

		$validated = [];
		$seenNames = [];

		foreach ( $descriptors as $index => $descriptor ) {
			$normalized = self::validate_descriptor( $slug, $descriptor, (int) $index );
			if ( \is_wp_error( $normalized ) ) {
				return $normalized;
			}

			$toolName = $normalized['name'];
			if ( isset( $seenNames[ $toolName ] ) ) {
				return self::error(
					self::ERROR_INVALID_DESCRIPTOR,
					\sprintf( 'Duplicate tool descriptor name "%s" for addon "%s".', $toolName, $slug ),
					[ 'addon' => $slug, 'index' => (int) $index, 'tool' => $toolName, 'field' => 'name' ]
				);
			}

			$seenNames[ $toolName ] = true;
			$validated[]            = $normalized;
		}

		return $validated;
	}

	/**
	 * Validate and normalize a single tool descriptor for the given addon slug.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function validate_descriptor( string $slug, mixed $descriptor, int $index = 0 ): array|WP_Error {
		if ( ! self::is_valid_slug( $slug ) ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Invalid addon slug "%s".', $slug ),
				[ 'addon' => $slug, 'index' => $index, 'field' => 'slug' ]
			);
		}

		if ( ! \is_array( $descriptor ) || ( [] !== $descriptor && self::is_list_array( $descriptor ) ) ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Tool descriptor at index %d for addon "%s" must be an object.', $index, $slug ),
				[ 'addon' => $slug, 'index' => $index ]
			);
		}

		$unknownKeys = \array_diff( \array_keys( $descriptor ), self::ALLOWED_FIELDS );
		if ( [] !== $unknownKeys ) {
			$firstUnknown = (string) \reset( $unknownKeys );
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Unknown field "%s" in tool descriptor at index %d for addon "%s".', $firstUnknown, $index, $slug ),
				[ 'addon' => $slug, 'index' => $index, 'field' => $firstUnknown ]
			);
		}

		foreach ( self::REQUIRED_FIELDS as $required ) {
			if ( ! \array_key_exists( $required, $descriptor ) ) {
				return self::error(
					self::ERROR_INVALID_DESCRIPTOR,
					\sprintf( 'Missing required field "%s" in tool descriptor at index %d for addon "%s".', $required, $index, $slug ),
					[ 'addon' => $slug, 'index' => $index, 'field' => $required ]
				);
			}
		}

		$name = $descriptor['name'];
		if ( ! \is_string( $name ) ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				'Tool descriptor field "name" must be a string.',
				[ 'addon' => $slug, 'index' => $index, 'field' => 'name' ]
			);
		}
		$name = \trim( $name );
		if ( '' === $name || \strlen( $name ) > self::MAX_NAME_LENGTH || 1 !== \preg_match( '/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/', $name ) ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Tool name "%s" is invalid or exceeds %d characters.', $name, self::MAX_NAME_LENGTH ),
				[ 'addon' => $slug, 'index' => $index, 'field' => 'name' ]
			);
		}

		$description = $descriptor['description'];
		if ( ! \is_string( $description ) ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				'Tool descriptor field "description" must be a string.',
				[ 'addon' => $slug, 'index' => $index, 'tool' => $name, 'field' => 'description' ]
			);
		}
		$description = \trim( $description );
		if ( '' === $description || self::string_length( $description ) > self::MAX_DESCRIPTION_LENGTH ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf(
					'Tool description for "%s" must be 1-%d characters.',
					$name,
					self::MAX_DESCRIPTION_LENGTH
				),
				[ 'addon' => $slug, 'index' => $index, 'tool' => $name, 'field' => 'description' ]
			);
		}

		$method = $descriptor['method'];
		if ( ! \is_string( $method ) ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				'Tool descriptor field "method" must be a string.',
				[ 'addon' => $slug, 'index' => $index, 'tool' => $name, 'field' => 'method' ]
			);
		}
		$method = \strtoupper( \trim( $method ) );
		if ( ! \in_array( $method, self::ALLOWED_METHODS, true ) ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Tool "%s" declares unsupported HTTP method "%s".', $name, $method ),
				[ 'addon' => $slug, 'index' => $index, 'tool' => $name, 'field' => 'method' ]
			);
		}

		$routeCheck = self::validate_route( $slug, $descriptor['route'], $index, $name );
		if ( \is_wp_error( $routeCheck ) ) {
			return $routeCheck;
		}
		$route = (string) $descriptor['route'];

		$riskLevel = $descriptor['risk_level'];
		if ( ! \is_string( $riskLevel ) || ! \in_array( $riskLevel, self::ALLOWED_RISK_LEVELS, true ) ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Tool "%s" must declare risk_level as one of L1, L2, or L3.', $name ),
				[ 'addon' => $slug, 'index' => $index, 'tool' => $name, 'field' => 'risk_level' ]
			);
		}

		$readOnly = $descriptor['read_only'];
		if ( ! \is_bool( $readOnly ) ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Tool "%s" field "read_only" must be a boolean.', $name ),
				[ 'addon' => $slug, 'index' => $index, 'tool' => $name, 'field' => 'read_only' ]
			);
		}

		$normalized = [
			'name'        => $name,
			'description' => $description,
			'method'      => $method,
			'route'       => $route,
			'risk_level'  => $riskLevel,
			'read_only'   => $readOnly,
		];

		if ( \array_key_exists( 'input_schema', $descriptor ) && null !== $descriptor['input_schema'] ) {
			$validatedSchema = self::validate_input_schema( $descriptor['input_schema'], $slug, $index, $name );
			if ( \is_wp_error( $validatedSchema ) ) {
				return $validatedSchema;
			}
			$normalized['input_schema'] = $validatedSchema;
		}

		return $normalized;
	}

	/**
	 * Enforce that a tool route strictly stays inside `/wp-json/elementeer/v1/<slug>/`.
	 */
	public static function validate_route( string $slug, mixed $route, int $index = 0, string $toolName = '' ): true|WP_Error {
		$context = [
			'addon' => $slug,
			'index' => $index,
			'field' => 'route',
		];
		if ( '' !== $toolName ) {
			$context['tool'] = $toolName;
		}

		if ( ! self::is_valid_slug( $slug ) ) {
			return self::error(
				self::ERROR_ROUTE_OUT_OF_SCOPE,
				\sprintf( 'Addon slug "%s" cannot form a scoped route prefix.', $slug ),
				$context
			);
		}

		if ( ! \is_string( $route ) || '' === $route ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				'Tool descriptor field "route" must be a non-empty string.',
				$context
			);
		}

		if ( \strlen( $route ) > self::MAX_ROUTE_LENGTH ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Tool route exceeds maximum length of %d characters.', self::MAX_ROUTE_LENGTH ),
				$context
			);
		}

		if ( self::has_smuggling_or_control_chars( $route ) ) {
			return self::error(
				self::ERROR_ROUTE_OUT_OF_SCOPE,
				\sprintf( 'Tool route "%s" contains disallowed characters or smuggling tokens.', $route ),
				$context
			);
		}

		$prefix = self::route_prefix_for_addon( $slug );
		if ( ! \str_starts_with( $route, $prefix ) ) {
			return self::error(
				self::ERROR_ROUTE_OUT_OF_SCOPE,
				\sprintf( 'Tool route "%s" must lie under "%s".', $route, $prefix ),
				$context
			);
		}

		$subpath = \substr( $route, \strlen( $prefix ) );
		if ( '' === $subpath || \str_contains( $subpath, '..' ) ) {
			return self::error(
				self::ERROR_ROUTE_OUT_OF_SCOPE,
				\sprintf( 'Tool route "%s" must have a valid relative path under "%s".', $route, $prefix ),
				$context
			);
		}

		foreach ( \explode( '/', $subpath ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return self::error(
					self::ERROR_ROUTE_OUT_OF_SCOPE,
					\sprintf( 'Tool route "%s" contains an empty or traversal path segment.', $route ),
					$context
				);
			}

			$isPlaceholder = 1 === \preg_match( '/^\{[a-zA-Z_][a-zA-Z0-9_-]*\}$/', $segment );
			$isStatic      = 1 === \preg_match( '/^[a-zA-Z0-9_.:-]+$/', $segment );
			if ( ! $isPlaceholder && ! $isStatic ) {
				return self::error(
					self::ERROR_ROUTE_OUT_OF_SCOPE,
					\sprintf( 'Tool route "%s" contains an invalid path segment "%s".', $route, $segment ),
					$context
				);
			}
		}

		return true;
	}

	private static function has_smuggling_or_control_chars( string $route ): bool {
		if ( 1 === \preg_match( '/[\x00-\x1f\x7f\s]/', $route ) ) {
			return true;
		}

		foreach ( [ '\\', '?', '#', '%', '@', '://', '//' ] as $forbidden ) {
			if ( \str_contains( $route, $forbidden ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Validate an optional compact JSON Schema object for tool input parameters.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private static function validate_input_schema( mixed $schema, string $slug, int $index, string $toolName ): array|WP_Error {
		$context = [
			'addon' => $slug,
			'index' => $index,
			'tool'  => $toolName,
			'field' => 'input_schema',
		];

		if ( ! \is_array( $schema ) || ( [] !== $schema && self::is_list_array( $schema ) ) ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Tool "%s" field "input_schema" must be a JSON Schema object.', $toolName ),
				$context
			);
		}

		if ( \count( $schema ) > self::MAX_INPUT_SCHEMA_ROOT_KEYS ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Tool "%s" input_schema exceeds %d top-level keys.', $toolName, self::MAX_INPUT_SCHEMA_ROOT_KEYS ),
				$context
			);
		}

		if ( \array_key_exists( 'type', $schema ) && 'object' !== $schema['type'] ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Tool "%s" input_schema type must be "object".', $toolName ),
				$context
			);
		}

		if ( \array_key_exists( 'properties', $schema ) ) {
			$props = $schema['properties'];
			if ( ! \is_array( $props ) || ( [] !== $props && self::is_list_array( $props ) ) ) {
				return self::error(
					self::ERROR_INVALID_DESCRIPTOR,
					\sprintf( 'Tool "%s" input_schema.properties must be an object.', $toolName ),
					$context
				);
			}
			if ( \count( $props ) > self::MAX_INPUT_SCHEMA_PROPERTIES ) {
				return self::error(
					self::ERROR_INVALID_DESCRIPTOR,
					\sprintf(
						'Tool "%s" input_schema.properties exceeds %d properties.',
						$toolName,
						self::MAX_INPUT_SCHEMA_PROPERTIES
					),
					$context
				);
			}
			foreach ( $props as $propName => $propSchema ) {
				if ( ! \is_string( $propName ) || '' === $propName || \strlen( $propName ) > self::MAX_NAME_LENGTH || ! \is_array( $propSchema ) ) {
					return self::error(
						self::ERROR_INVALID_DESCRIPTOR,
						\sprintf( 'Tool "%s" input_schema.properties contains an invalid property definition.', $toolName ),
						$context
					);
				}
			}
		}

		if ( \array_key_exists( 'required', $schema ) ) {
			$required = $schema['required'];
			if ( ! \is_array( $required ) || ! self::is_list_array( $required ) || \count( $required ) > self::MAX_INPUT_SCHEMA_PROPERTIES ) {
				return self::error(
					self::ERROR_INVALID_DESCRIPTOR,
					\sprintf( 'Tool "%s" input_schema.required must be a list of property names.', $toolName ),
					$context
				);
			}
			foreach ( $required as $reqName ) {
				if ( ! \is_string( $reqName ) || '' === $reqName || \strlen( $reqName ) > self::MAX_NAME_LENGTH ) {
					return self::error(
						self::ERROR_INVALID_DESCRIPTOR,
						\sprintf( 'Tool "%s" input_schema.required contains an invalid property name.', $toolName ),
						$context
					);
				}
			}
		}

		if ( \array_key_exists( 'additionalProperties', $schema ) && ! \is_bool( $schema['additionalProperties'] ) ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Tool "%s" input_schema.additionalProperties must be a boolean.', $toolName ),
				$context
			);
		}

		if ( self::measure_depth( $schema ) > self::MAX_INPUT_SCHEMA_DEPTH ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Tool "%s" input_schema exceeds maximum nesting depth of %d.', $toolName, self::MAX_INPUT_SCHEMA_DEPTH ),
				$context
			);
		}

		$encoded = \json_encode( $schema );
		if ( false === $encoded || \strlen( $encoded ) > self::MAX_INPUT_SCHEMA_BYTES ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Tool "%s" input_schema exceeds %d JSON bytes.', $toolName, self::MAX_INPUT_SCHEMA_BYTES ),
				$context
			);
		}

		return $schema;
	}

	/**
	 * @param array<string, mixed> $context
	 */
	private static function error( string $code, string $message, array $context = [] ): WP_Error {
		return new WP_Error(
			$code,
			$message,
			\array_merge( [ 'status' => 400 ], $context )
		);
	}

	private static function is_list_array( array $value ): bool {
		if ( \function_exists( 'array_is_list' ) ) {
			return \array_is_list( $value );
		}

		return [] === $value || \array_keys( $value ) === \range( 0, \count( $value ) - 1 );
	}

	private static function string_length( string $value ): int {
		return \function_exists( 'mb_strlen' ) ? \mb_strlen( $value, 'UTF-8' ) : \strlen( $value );
	}

	private static function measure_depth( array $value, int $depth = 1 ): int {
		$max = $depth;
		foreach ( $value as $child ) {
			if ( \is_array( $child ) && [] !== $child ) {
				$max = \max( $max, self::measure_depth( $child, $depth + 1 ) );
			}
		}

		return $max;
	}
}
