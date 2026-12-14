<?php

declare(strict_types=1);

namespace Elementeer\MCP\Api;

use WP_Error;

/**
 * Validates, normalizes, and stores addon tool descriptors (schema v1).
 *
 * Every descriptor must stay strictly under `/wp-json/elementeer/v1/<route_prefix>/`
 * (accepted in absolute or namespace-relative `/<route_prefix>/...` form and
 * normalized to the absolute form). Rejected descriptors return a named WP_Error
 * without mutating other addons.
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
	public const MAX_ERROR_MESSAGE_LENGTH    = 160;

	public const ALLOWED_METHODS     = [ 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ];
	public const ALLOWED_RISK_LEVELS = [ 'L1', 'L2', 'L3' ];

	public const ROUTE_NAMESPACE_PREFIX = '/wp-json/elementeer/v1/';

	public const ERROR_INVALID_DESCRIPTOR     = 'invalid_tool_descriptor';
	public const ERROR_ROUTE_OUT_OF_SCOPE     = 'addon_tool_route_out_of_scope';
	public const ERROR_INVALID_ROUTE_PREFIX   = 'invalid_route_prefix';
	public const ERROR_RESERVED_ROUTE_PREFIX  = 'reserved_route_prefix';
	public const ERROR_ROUTE_PREFIX_COLLISION = 'route_prefix_collision';

	private const CONTROLLER_REST_PREFIX_PATTERN = '#^/wp-json/elementeer/v1/([a-z0-9][a-z0-9_-]{0,63})/(?:\*)?\z#';

	/**
	 * Core first-segments defined by Router.php (and WordPress/Elementeer root segments)
	 * that addons cannot claim as a route_prefix. 'voxel' is permitted only when it
	 * matches the official 'voxel' addon slug.
	 */
	private const RESERVED_ROUTE_PREFIXES = [
		'templates',
		'addons',
		'theme-builder',
		'pages',
		'translation',
		'ally',
		'lms',
		'charity',
		'booking',
		'site',
		'menus',
		'menu-items',
		'menu-locations',
		'posts',
		'taxonomies',
		'terms',
		'post-types',
		'media',
		'stack-bootstrap',
		'diagnostics',
		'plugin-stack-context',
		'changes',
		'native-builder',
		'wp-json',
		'elementeer',
	];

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
	 * Check whether an addon slug or route_prefix is safe for use in a REST route prefix.
	 */
	public static function is_valid_slug( string $slug ): bool {
		return 1 === \preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}\z/', $slug );
	}

	/**
	 * Return the required REST route prefix for an addon slug or route_prefix.
	 */
	public static function route_prefix_for_addon( string $slug ): string {
		return self::ROUTE_NAMESPACE_PREFIX . $slug . '/';
	}

	/**
	 * Resolve and validate an addon's declared route_prefix.
	 *
	 * Precedence:
	 * 1. Explicit 'route_prefix' key in $config (strictly validated; never silently ignored).
	 * 2. Segment extracted from $config['controllers']['rest'] matching
	 *    ^/wp-json/elementeer/v1/([a-z0-9][a-z0-9_-]{0,63})/(?:\*)?$
	 * 3. Default to $slug.
	 *
	 * @param string               $slug           Addon registry slug.
	 * @param array<string, mixed> $config         Addon registration config.
	 * @param array<string, mixed> $existingAddons Already-registered addons keyed by slug.
	 * @return string|WP_Error
	 */
	public static function resolve_and_validate_route_prefix(
		string $slug,
		array $config,
		array $existingAddons = []
	): string|WP_Error {
		$source = 'slug';

		if ( \array_key_exists( 'route_prefix', $config ) ) {
			$candidate = $config['route_prefix'];
			$source    = 'route_prefix';
		} elseif (
			\is_array( $config['controllers'] ?? null )
			&& \is_string( $config['controllers']['rest'] ?? null )
			&& 1 === \preg_match( self::CONTROLLER_REST_PREFIX_PATTERN, $config['controllers']['rest'], $matches )
		) {
			$candidate = $matches[1];
			$source    = 'controllers.rest';
		} else {
			$candidate = $slug;
		}

		if ( ! \is_string( $candidate ) || ! self::is_valid_slug( $candidate ) ) {
			return self::error(
				self::ERROR_INVALID_ROUTE_PREFIX,
				\sprintf( 'Addon "%s" declares an invalid route_prefix.', $slug ),
				[ 'addon' => $slug, 'field' => $source ]
			);
		}

		$validation = self::validate_route_prefix( $slug, $candidate, $existingAddons );
		if ( \is_wp_error( $validation ) ) {
			return $validation;
		}

		return $candidate;
	}

	/**
	 * Validate a candidate route_prefix against slug safety, core route reservations,
	 * and collisions with already-registered addons' slugs or route prefixes.
	 *
	 * @param array<string, mixed> $existingAddons
	 */
	public static function validate_route_prefix(
		string $slug,
		string $prefix,
		array $existingAddons = []
	): true|WP_Error {
		if ( ! self::is_valid_slug( $prefix ) ) {
			return self::error(
				self::ERROR_INVALID_ROUTE_PREFIX,
				\sprintf( 'Addon "%s" route_prefix "%s" must be slug-safe.', $slug, $prefix ),
				[ 'addon' => $slug, 'field' => 'route_prefix' ]
			);
		}

		if ( \in_array( $prefix, self::RESERVED_ROUTE_PREFIXES, true ) || ( 'voxel' === $prefix && $prefix !== $slug ) ) {
			return self::error(
				self::ERROR_RESERVED_ROUTE_PREFIX,
				\sprintf( 'Addon "%s" cannot use reserved core route_prefix "%s".', $slug, $prefix ),
				[ 'addon' => $slug, 'field' => 'route_prefix' ]
			);
		}

		foreach ( $existingAddons as $existingSlug => $existingData ) {
			$otherSlug = (string) $existingSlug;
			if ( $otherSlug === $slug ) {
				continue;
			}

			if ( \is_array( $existingData ) && \array_key_exists( 'route_prefix', $existingData ) ) {
				$otherPrefix = \is_string( $existingData['route_prefix'] ) ? $existingData['route_prefix'] : null;
			} else {
				$otherPrefix = $otherSlug;
			}

			if ( $prefix === $otherSlug || ( null !== $otherPrefix && $prefix === $otherPrefix ) ) {
				return self::error(
					self::ERROR_ROUTE_PREFIX_COLLISION,
					\sprintf( 'Addon "%s" route_prefix "%s" collides with addon "%s".', $slug, $prefix, $otherSlug ),
					[ 'addon' => $slug, 'field' => 'route_prefix', 'conflicts_with' => $otherSlug ]
				);
			}

			if ( null !== $otherPrefix && $slug === $otherPrefix ) {
				return self::error(
					self::ERROR_ROUTE_PREFIX_COLLISION,
					\sprintf( 'Addon "%s" slug collides with route_prefix of addon "%s".', $slug, $otherSlug ),
					[ 'addon' => $slug, 'field' => 'slug', 'conflicts_with' => $otherSlug ]
				);
			}
		}

		return true;
	}

	/**
	 * Sanitize an error message into a short (<= 160 chars), single-line string
	 * free of stack traces and filesystem paths.
	 */
	public static function sanitize_error_message( string $message ): string {
		$raw = (string) \preg_replace( '/\bStack trace:.*$/is', '', $message );
		$raw = (string) \preg_replace( '/^\s*#\d+\s+.*$/m', '', $raw );

		$lines = \preg_split( '/\r\n|\r|\n/', $raw ) ?: [];
		$clean = '';
		foreach ( $lines as $line ) {
			$trimmed = \trim( $line );
			if ( '' !== $trimmed ) {
				$clean = $trimmed;
				break;
			}
		}

		$clean = (string) \preg_replace( '/\s*#\d+\s+.*$/', '', $clean );

		foreach ( [ 'ABSPATH', 'WP_CONTENT_DIR', 'WP_PLUGIN_DIR', 'ELEMENTEER_DIR' ] as $const ) {
			if ( \defined( $const ) ) {
				$val = \rtrim( (string) \constant( $const ), '/\\' );
				if ( '' !== $val ) {
					$clean = \str_replace( [ $val . '/', $val . '\\', $val ], '[path]/', $clean );
				}
			}
		}

		$clean = (string) \preg_replace( '/\s*\(include_path=[^)]*\)/i', '', $clean );
		$clean = (string) \preg_replace(
			'/\s+in\s+(?:[A-Za-z]:)?[\\\\\/][^\s\'":]+(?:\s+on\s+line\s+\d+|:\d+)?/i',
			'',
			$clean
		);

		$clean = (string) \preg_replace( '/[A-Za-z]:[\\\\\/][^\s\'")>,;]+/', '[path]', $clean );
		$clean = (string) \preg_replace( '/[A-Za-z0-9._\/-]*\\\\[^\s\'")>,;]+/', '[path]', $clean );
		$clean = (string) \preg_replace(
			'/(?<![A-Za-z0-9._-])\/(?!wp-json\/elementeer\/v1\/(?![^\s"\']*?(?:\.\.|\.php)))(?:[A-Za-z0-9._-]+\/)+[A-Za-z0-9._-]*/i',
			'[path]',
			$clean
		);
		$clean = (string) \preg_replace( '/\[path\](?:[\\\\\/][^\s\'")>,;]+)*/', '[path]', $clean );
		$clean = (string) \preg_replace( '/(?:wp-content|wp-includes|wp-admin)[\\\\\/][^\s\'")>,;]+/i', '[path]', $clean );
		$clean = (string) \preg_replace( '/[A-Za-z0-9._\/\\\\-]+\.php(?:\(\d+\)|:\d+)?/i', '[path]', $clean );

		$clean = (string) \preg_replace( '/[\x00-\x1f\x7f]+/', ' ', $clean );
		$clean = \trim( (string) \preg_replace( '/\s+/', ' ', $clean ) );

		if ( '' === $clean ) {
			$clean = 'Tool descriptor validation failed.';
		}

		if ( \strlen( $clean ) > self::MAX_ERROR_MESSAGE_LENGTH ) {
			$cut   = \function_exists( 'mb_strcut' )
				? \mb_strcut( $clean, 0, self::MAX_ERROR_MESSAGE_LENGTH - 3, 'UTF-8' )
				: \substr( $clean, 0, self::MAX_ERROR_MESSAGE_LENGTH - 3 );
			$clean = \rtrim( $cut ) . '...';
		}

		return $clean;
	}

	/**
	 * Produce a short, single-line sanitized error summary for a Throwable.
	 */
	public static function sanitize_throwable( \Throwable $e ): string {
		$parts = \explode( '\\', \get_class( $e ) );
		$short = (string) \end( $parts );
		$msg   = self::sanitize_error_message( (string) $e->getMessage() );

		if ( '' !== $short && ! \str_starts_with( $msg, $short . ':' ) ) {
			return self::sanitize_error_message( $short . ': ' . $msg );
		}

		return $msg;
	}

	/**
	 * Validate and store all tool descriptors for a single addon atomically.
	 *
	 * @param string      $slug        Addon registry slug.
	 * @param mixed       $tools       Candidate list of tool descriptors.
	 * @param string|null $routePrefix Optional declared route prefix (defaults to $slug).
	 * @return list<array<string, mixed>>|WP_Error
	 */
	public static function register( string $slug, mixed $tools, ?string $routePrefix = null ): array|WP_Error {
		$validated = self::validate_descriptors( $slug, $tools, $routePrefix );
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
	public static function validate_descriptors( string $slug, mixed $descriptors, ?string $routePrefix = null ): array|WP_Error {
		if ( ! self::is_valid_slug( $slug ) ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Invalid addon slug "%s" for tool descriptor registration.', $slug ),
				[ 'addon' => $slug, 'field' => 'slug' ]
			);
		}

		if ( null !== $routePrefix && ! self::is_valid_slug( $routePrefix ) ) {
			return self::error(
				self::ERROR_INVALID_ROUTE_PREFIX,
				\sprintf( 'Addon "%s" declares an invalid route_prefix.', $slug ),
				[ 'addon' => $slug, 'field' => 'route_prefix' ]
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
			$normalized = self::validate_descriptor( $slug, $descriptor, (int) $index, $routePrefix );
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
	public static function validate_descriptor( string $slug, mixed $descriptor, int $index = 0, ?string $routePrefix = null ): array|WP_Error {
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

		$normalizedRoute = self::normalize_route( $slug, $descriptor['route'], $index, $name, $routePrefix );
		if ( \is_wp_error( $normalizedRoute ) ) {
			return $normalizedRoute;
		}
		$route = $normalizedRoute;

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
	 * Enforce that a tool route strictly stays inside `/wp-json/elementeer/v1/<prefix>/`
	 * or namespace-relative `/<prefix>/`.
	 */
	public static function validate_route( string $slug, mixed $route, int $index = 0, string $toolName = '', ?string $routePrefix = null ): true|WP_Error {
		$normalized = self::normalize_route( $slug, $route, $index, $toolName, $routePrefix );
		return \is_wp_error( $normalized ) ? $normalized : true;
	}

	/**
	 * Validate and normalize a tool route to `/wp-json/elementeer/v1/<prefix>/<subpath>`.
	 */
	public static function normalize_route( string $slug, mixed $route, int $index = 0, string $toolName = '', ?string $routePrefix = null ): string|WP_Error {
		$effectivePrefix = $routePrefix ?? $slug;
		$context         = [
			'addon' => $slug,
			'index' => $index,
			'field' => 'route',
		];
		if ( '' !== $toolName ) {
			$context['tool'] = $toolName;
		}

		if ( ! self::is_valid_slug( $slug ) || ! self::is_valid_slug( $effectivePrefix ) ) {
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

		$absolutePrefix = self::route_prefix_for_addon( $effectivePrefix );
		$relativePrefix = '/' . $effectivePrefix . '/';

		if ( \str_starts_with( $route, $absolutePrefix ) ) {
			$subpath = \substr( $route, \strlen( $absolutePrefix ) );
		} elseif ( \str_starts_with( $route, $relativePrefix ) ) {
			$subpath = \substr( $route, \strlen( $relativePrefix ) );
		} else {
			return self::error(
				self::ERROR_ROUTE_OUT_OF_SCOPE,
				\sprintf( 'Tool route "%s" must lie under "%s".', $route, $absolutePrefix ),
				$context
			);
		}

		if ( '' === $subpath || \str_contains( $subpath, '..' ) ) {
			return self::error(
				self::ERROR_ROUTE_OUT_OF_SCOPE,
				\sprintf( 'Tool route "%s" must have a valid relative path under "%s".', $route, $absolutePrefix ),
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

			$isPlaceholder = 1 === \preg_match( '/^\{[a-zA-Z_][a-zA-Z0-9_-]*\}\z/', $segment );
			$isStatic      = 1 === \preg_match( '/^[a-zA-Z0-9_.:-]+\z/', $segment );
			if ( ! $isPlaceholder && ! $isStatic ) {
				return self::error(
					self::ERROR_ROUTE_OUT_OF_SCOPE,
					\sprintf( 'Tool route "%s" contains an invalid path segment "%s".', $route, $segment ),
					$context
				);
			}
		}

		$normalized = $absolutePrefix . $subpath;
		if ( \strlen( $normalized ) > self::MAX_ROUTE_LENGTH ) {
			return self::error(
				self::ERROR_INVALID_DESCRIPTOR,
				\sprintf( 'Tool route exceeds maximum length of %d characters.', self::MAX_ROUTE_LENGTH ),
				$context
			);
		}

		return $normalized;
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
