<?php
declare(strict_types=1);
namespace Elementeer\MCP\Api;
use WP_REST_Request; use WP_REST_Response; use WP_Error;
use Elementeer\MCP\Auth\Manager as Auth;

/**
 * REST controller for creating Elementor Theme Builder templates.
 *
 * POST /theme-builder/templates
 * Body: { title, type, elementor_data?, conditions }
 *
 * Creates an elementor_library post with the correct type meta and
 * _elementor_conditions so Elementor knows where to display it.
 */
final class ThemeBuilder {
    private const VALID_TYPES = ['header','footer','single','single-post','single-page','archive','search','error-404','popup'];
    private const CONDITIONS_MAP = [
        'all'        => ['include/general'],
        'front_page' => ['include/singular/page/front_page'],
        'singular'   => ['include/singular'],
        'archive'    => ['include/archive'],
        'posts'      => ['include/archive/post'],
    ];
    private Auth $auth;
    public function __construct() { $this->auth = Auth::get_instance(); }

    public function create_template(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $auth = $this->auth->authorize($request, 'theme-structure:write');
        if (is_wp_error($auth)) return $auth;

        $body  = $request->get_json_params() ?: [];
        $title = sanitize_text_field($body['title'] ?? '');
        $type  = sanitize_text_field($body['type'] ?? '');

        if (empty($title)) return new WP_Error('missing_title', 'title is required.', ['status' => 400]);
        if (!in_array($type, self::VALID_TYPES, true)) {
            return new WP_Error('invalid_type', sprintf('type must be one of: %s', implode(', ', self::VALID_TYPES)), ['status' => 400]);
        }

        $conditions_input = $body['conditions'] ?? 'all';
        if (is_string($conditions_input)) {
            $conditions_key = sanitize_key($conditions_input);
            $conditions     = self::CONDITIONS_MAP[$conditions_key] ?? self::CONDITIONS_MAP['all'];
        } elseif (is_array($conditions_input)) {
            $conditions = self::build_structured_conditions($conditions_input);
        } else {
            $conditions = self::CONDITIONS_MAP['all'];
        }

        $status     = sanitize_key($body['status'] ?? 'publish');
        $resolution = $body['resolution'] ?? ($body['conflict_resolution'] ?? ($body['conflictResolution'] ?? null));

        $conflict_check = self::validate_condition_write(0, $type, $conditions, $status, $resolution);
        if (is_wp_error($conflict_check)) {
            return $conflict_check;
        }

        $post_id = wp_insert_post([
            'post_title'  => $title,
            'post_type'   => 'elementor_library',
            'post_status' => $status,
        ], true);

        if (is_wp_error($post_id)) {
            return new WP_Error('insert_failed', $post_id->get_error_message(), ['status' => 500]);
        }

        update_post_meta($post_id, '_elementor_template_type', $type);
        update_post_meta($post_id, '_elementor_conditions', $conditions);
        update_post_meta($post_id, '_elementor_edit_mode', 'builder');

        if (!empty($body['elementor_data']) && is_array($body['elementor_data'])) {
            $encoded = wp_json_encode($body['elementor_data']);
            update_post_meta($post_id, '_elementor_data', wp_slash($encoded));
        }

        if ($resolution !== null) {
            self::apply_conflict_resolution((int) $post_id, $type, $conditions, $resolution);
        }

        if (class_exists('\Elementor\Plugin')) {
            \Elementor\Plugin::$instance->files_manager->clear_cache();
        }

        $response_data = [
            'id'         => $post_id,
            'title'      => $title,
            'type'       => $type,
            'status'     => get_post_status($post_id),
            'conditions' => $conditions,
        ];
        if ($resolution !== null) {
            $response_data['conflict_resolution'] = $resolution;
        }

        return new WP_REST_Response($response_data, 201);
    }

    public function list_templates(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $auth = $this->auth->authorize($request, 'theme-structure:read');
        if (is_wp_error($auth)) return $auth;

        $type   = sanitize_text_field($request->get_param('type') ?? '');
        $status = sanitize_text_field($request->get_param('status') ?? 'publish');

        $args = [
            'post_type'      => 'elementor_library',
            'post_status'    => $status,
            'posts_per_page' => 50,
            'meta_key'       => '_elementor_template_type',
            'orderby'        => 'title',
            'order'          => 'ASC',
        ];

        if (!empty($type) && in_array($type, self::VALID_TYPES, true)) {
            $args['meta_value'] = $type;
        }

        $query = new \WP_Query($args);
        $templates = [];

        foreach ($query->posts as $post) {
            $templates[] = $this->format_template_item($post);
        }

        return new WP_REST_Response($templates);
    }

    public function get_template(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $auth = $this->auth->authorize($request, 'theme-structure:read');
        if (is_wp_error($auth)) return $auth;

        $id   = (int) $request->get_param('id');
        $post = get_post($id);

        if (!$post || $post->post_type !== 'elementor_library') {
            return new WP_Error('not_found', 'Template not found', ['status' => 404]);
        }

        return new WP_REST_Response($this->format_template_item($post));
    }

    public function update_template(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $auth = $this->auth->authorize($request, 'theme-structure:write');
        if (is_wp_error($auth)) return $auth;

        $id   = (int) $request->get_param('id');
        $post = get_post($id);

        if (!$post || $post->post_type !== 'elementor_library') {
            return new WP_Error('not_found', 'Template not found', ['status' => 404]);
        }

        $protect = SiteMemory::refuseIfProtected($id);
        if (is_wp_error($protect)) return $protect;

        $body = $request->get_json_params() ?: [];

        $target_type = (isset($body['type']) && in_array($body['type'], self::VALID_TYPES, true))
            ? sanitize_text_field($body['type'])
            : (string) get_post_meta($id, '_elementor_template_type', true);

        $target_status = isset($body['status']) ? sanitize_key($body['status']) : (string) $post->post_status;

        $target_conditions = get_post_meta($id, '_elementor_conditions', true);
        $target_conditions = is_array($target_conditions) ? $target_conditions : [];
        if (isset($body['conditions'])) {
            $conditions_input = $body['conditions'];
            if (is_string($conditions_input)) {
                $conditions_key    = sanitize_key($conditions_input);
                $mapped            = self::CONDITIONS_MAP[$conditions_key] ?? null;
                if ($mapped !== null) {
                    $target_conditions = $mapped;
                }
            } elseif (is_array($conditions_input)) {
                $target_conditions = self::build_structured_conditions($conditions_input);
            }
        }

        $resolution = $body['resolution'] ?? ($body['conflict_resolution'] ?? ($body['conflictResolution'] ?? null));
        if (isset($body['conditions']) || isset($body['status']) || isset($body['type'])) {
            $conflict_check = self::validate_condition_write($id, $target_type, $target_conditions, $target_status, $resolution);
            if (is_wp_error($conflict_check)) {
                return $conflict_check;
            }
        }

        if (isset($body['title'])) {
            wp_update_post(['ID' => $id, 'post_title' => sanitize_text_field($body['title'])]);
        }

        if (isset($body['status'])) {
            wp_update_post(['ID' => $id, 'post_status' => $target_status]);
        }

        if (isset($body['conditions'])) {
            update_post_meta($id, '_elementor_conditions', $target_conditions);
        }

        if (isset($body['type']) && in_array($body['type'], self::VALID_TYPES, true)) {
            update_post_meta($id, '_elementor_template_type', $target_type);
        }

        if ($resolution !== null) {
            self::apply_conflict_resolution($id, $target_type, $target_conditions, $resolution);
        }

        $item = $this->format_template_item(get_post($id));
        if ($resolution !== null) {
            $item['conflict_resolution'] = $resolution;
        }

        return new WP_REST_Response($item);
    }

    public function get_conditions(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $auth = $this->auth->authorize($request, 'theme-structure:read');
        if (is_wp_error($auth)) return $auth;

        $id   = (int) $request->get_param('id');
        $post = get_post($id);

        if (!$post || $post->post_type !== 'elementor_library') {
            return new WP_Error('not_found', 'Template not found', ['status' => 404]);
        }

        $conditions     = get_post_meta($id, '_elementor_conditions', true);
        $template_type  = get_post_meta($id, '_elementor_template_type', true);

        return new WP_REST_Response([
            'id'                    => $id,
            'title'                 => $post->post_title,
            'type'                  => $template_type,
            'location'              => self::normalize_location((string) $template_type),
            'status'                => $post->post_status,
            'conditions'            => $conditions ?: [],
            'normalized_conditions' => self::normalize_conditions($conditions ?: []),
            'conditions_map'        => self::CONDITIONS_MAP,
        ]);
    }

    public function update_conditions(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $auth = $this->auth->authorize($request, 'theme-structure:write');
        if (is_wp_error($auth)) return $auth;

        $id   = (int) $request->get_param('id');
        $post = get_post($id);

        if (!$post || $post->post_type !== 'elementor_library') {
            return new WP_Error('not_found', 'Template not found', ['status' => 404]);
        }

        $body = $request->get_json_params() ?: [];
        $conditions = [];

        if (!empty($body['conditions'])) {
            if (is_array($body['conditions'])) {
                if (isset($body['conditions']['include']) || isset($body['conditions']['exclude'])) {
                    $conditions = self::build_structured_conditions($body['conditions']);
                } else {
                    $conditions = array_map('sanitize_text_field', $body['conditions']);
                }
            } elseif (is_string($body['conditions'])) {
                $conditions_key = sanitize_key($body['conditions']);
                $conditions     = self::CONDITIONS_MAP[$conditions_key] ?? [];
            }
        } elseif (!empty($body['conditions_key'])) {
            $conditions_key = sanitize_key($body['conditions_key']);
            $conditions     = self::CONDITIONS_MAP[$conditions_key] ?? [];
        }

        $template_type  = (string) get_post_meta($id, '_elementor_template_type', true);
        $resolution     = $body['resolution'] ?? ($body['conflict_resolution'] ?? ($body['conflictResolution'] ?? null));
        $conflict_check = self::validate_condition_write($id, $template_type, $conditions, (string) $post->post_status, $resolution);
        if (is_wp_error($conflict_check)) {
            return $conflict_check;
        }

        update_post_meta($id, '_elementor_conditions', $conditions);

        if ($resolution !== null) {
            self::apply_conflict_resolution($id, $template_type, $conditions, $resolution);
        }

        $response_data = [
            'id'         => $id,
            'title'      => $post->post_title,
            'conditions' => $conditions,
        ];
        if ($resolution !== null) {
            $response_data['conflict_resolution'] = $resolution;
        }

        return new WP_REST_Response($response_data);
    }

    /**
     * Normalized fallback reader for Theme Builder templates, active conditions,
     * overlap conflicts, and rendered location proof (`ThemeBuilderStatus`).
     *
     * Uses `elementor_pro_theme_builder_conditions` when available and falls back
     * directly to `elementor_library` posts + `_elementor_template_type` / `_elementor_conditions`.
     *
     * @param array|null $templates_override Optional preloaded templates list for testing/simulation.
     * @return array{activeTemplates: array, hasConflict: bool, conflicts: array, renderedLocationProof: array}
     */
    public static function get_normalized_status(?array $templates_override = null): array {
        $templates = $templates_override ?? self::collect_theme_builder_templates();

        $active_templates = [];
        foreach ($templates as $tpl) {
            $location   = self::normalize_location((string) ($tpl['type'] ?? $tpl['location'] ?? ''));
            $conditions = self::normalize_conditions($tpl['conditions'] ?? []);
            $status     = (($tpl['status'] ?? '') === 'publish' || ($tpl['status'] ?? '') === 'active')
                ? 'active'
                : 'inactive';

            $active_templates[] = [
                'templateId' => (int) ($tpl['id'] ?? $tpl['templateId'] ?? 0),
                'title'      => (string) ($tpl['title'] ?? ''),
                'location'   => $location,
                'conditions' => $conditions,
                'status'     => $status,
            ];
        }

        $conflicts = self::detect_condition_conflicts($active_templates);

        $proof_locations = ['header', 'footer', 'single'];
        $rendered_proof  = [];
        foreach ($proof_locations as $loc) {
            $matching = array_values(array_filter(
                $active_templates,
                static fn(array $t): bool => $t['status'] === 'active'
                    && $t['location'] === $loc
                    && self::has_include_condition($t['conditions'])
            ));
            $count = count($matching);
            $rendered_proof[$loc] = [
                'templateId'  => $count > 0 ? $matching[0]['templateId'] : null,
                'activeCount' => $count,
                'rendered'    => $count > 0,
            ];
        }

        return [
            'activeTemplates'       => $active_templates,
            'hasConflict'           => !empty($conflicts),
            'conflicts'             => $conflicts,
            'renderedLocationProof' => $rendered_proof,
        ];
    }

    /**
     * Validate whether writing a Theme Builder template/conditions creates an
     * unresolved condition overlap on the same location.
     *
     * Returns `true` when safe (or explicitly resolved) or `WP_Error('THEME_BUILDER_CONDITION_CONFLICT', ...)`.
     *
     * @param int        $template_id       Template ID (0 for new template).
     * @param string     $type              Raw template type or normalized location.
     * @param array      $conditions        Raw or structured conditions.
     * @param string     $status            Post status ('publish'|'draft'|...).
     * @param mixed      $resolution        Explicit resolution string/array if provided.
     * @param array|null $existing_override Optional preloaded templates for testing/simulation.
     */
    public static function validate_condition_write(
        int $template_id,
        string $type,
        array $conditions,
        string $status = 'publish',
        mixed $resolution = null,
        ?array $existing_override = null
    ): bool|WP_Error {
        if ($status !== 'publish' && $status !== 'active') {
            return true;
        }

        $location = self::normalize_location($type);
        $norm_conds = self::normalize_conditions($conditions);
        if (!self::has_include_condition($norm_conds)) {
            return true;
        }

        $existing = $existing_override ?? self::collect_theme_builder_templates();
        $candidate = [
            'templateId' => $template_id,
            'title'      => 'candidate',
            'location'   => $location,
            'conditions' => $norm_conds,
            'status'     => 'active',
        ];

        $pool = [];
        $replaced = false;
        foreach ($existing as $tpl) {
            $tid = (int) ($tpl['id'] ?? $tpl['templateId'] ?? 0);
            if ($template_id > 0 && $tid === $template_id) {
                $pool[]   = $candidate;
                $replaced = true;
                continue;
            }
            $pool[] = [
                'templateId' => $tid,
                'title'      => (string) ($tpl['title'] ?? ''),
                'location'   => self::normalize_location((string) ($tpl['type'] ?? $tpl['location'] ?? '')),
                'conditions' => self::normalize_conditions($tpl['conditions'] ?? []),
                'status'     => (($tpl['status'] ?? '') === 'publish' || ($tpl['status'] ?? '') === 'active') ? 'active' : 'inactive',
            ];
        }
        if (!$replaced) {
            $pool[] = $candidate;
        }

        $all_conflicts = self::detect_condition_conflicts($pool);
        $relevant = array_values(array_filter(
            $all_conflicts,
            static fn(array $c): bool => in_array($template_id, $c['templateIds'], true)
        ));

        if (empty($relevant)) {
            return true;
        }

        if (self::is_valid_resolution($resolution)) {
            return true;
        }

        return new WP_Error(
            'THEME_BUILDER_CONDITION_CONFLICT',
            sprintf(
                'Theme Builder condition overlap detected at location "%s" (%s). Pass an explicit resolution to override or deactivate conflicting templates.',
                $location,
                $relevant[0]['condition']
            ),
            [
                'status'    => 409,
                'location'  => $location,
                'conflicts' => $relevant,
            ]
        );
    }

    public static function normalize_location(string $template_type): string {
        $type = strtolower(trim($template_type));
        return match ($type) {
            'header' => 'header',
            'footer' => 'footer',
            'single', 'single-post', 'single-page' => 'single',
            'archive', 'search', 'error-404' => 'archive',
            'popup' => 'popup',
            default => 'single',
        };
    }

    public static function normalize_conditions(mixed $raw_conditions): array {
        if (!is_array($raw_conditions)) {
            return [];
        }

        $normalized = [];
        foreach ($raw_conditions as $item) {
            if (is_array($item) && isset($item['type'], $item['group'])) {
                $entry = [
                    'type'  => $item['type'] === 'exclude' ? 'exclude' : 'include',
                    'group' => (string) $item['group'],
                ];
                if (!empty($item['subName'])) {
                    $entry['subName'] = (string) $item['subName'];
                }
                if (isset($item['subId']) && $item['subId'] !== '') {
                    $entry['subId'] = $item['subId'];
                }
                $normalized[] = $entry;
                continue;
            }

            if (is_string($item) && $item !== '') {
                $parts = array_values(array_filter(explode('/', trim($item, '/')), static fn(string $p): bool => $p !== ''));
                if (empty($parts)) {
                    continue;
                }
                $type  = ($parts[0] === 'exclude') ? 'exclude' : 'include';
                $group = $parts[1] ?? 'general';
                $entry = [
                    'type'  => $type,
                    'group' => $group,
                ];
                if (isset($parts[2])) {
                    $entry['subName'] = $parts[2];
                }
                if (isset($parts[3])) {
                    $entry['subId'] = ctype_digit($parts[3]) ? (int) $parts[3] : $parts[3];
                }
                $normalized[] = $entry;
            }
        }

        return $normalized;
    }

    public static function detect_condition_conflicts(array $normalized_templates): array {
        $by_location = [];
        foreach ($normalized_templates as $tpl) {
            if (($tpl['status'] ?? '') !== 'active') {
                continue;
            }
            $loc = (string) ($tpl['location'] ?? 'unknown');
            if ($loc === 'popup') {
                continue;
            }
            $by_location[$loc][] = $tpl;
        }

        $conflicts = [];
        foreach ($by_location as $loc => $group) {
            $count = count($group);
            if ($count < 2) {
                continue;
            }
            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $overlap = self::find_condition_overlap($group[$i]['conditions'], $group[$j]['conditions']);
                    if ($overlap !== null) {
                        $conflicts[] = [
                            'templateIds' => [$group[$i]['templateId'], $group[$j]['templateId']],
                            'location'    => $loc,
                            'condition'   => $overlap,
                            'severity'    => 'error',
                        ];
                    }
                }
            }
        }

        return $conflicts;
    }

    private static function collect_theme_builder_templates(): array {
        $templates_by_id = [];

        // Primary WordPress post store for Elementor Library templates
        if (function_exists('get_posts')) {
            $tb_posts = get_posts([
                'post_type'      => 'elementor_library',
                'post_status'    => ['publish', 'draft'],
                'posts_per_page' => 200,
                'meta_query'     => [
                    [
                        'key'     => '_elementor_template_type',
                        'value'   => self::VALID_TYPES,
                        'compare' => 'IN',
                    ],
                ],
            ]);

            if (is_array($tb_posts)) {
                foreach ($tb_posts as $post) {
                    if (!is_object($post) || !isset($post->ID)) {
                        continue;
                    }
                    $pid   = (int) $post->ID;
                    $type  = (string) get_post_meta($pid, '_elementor_template_type', true);
                    $conds = get_post_meta($pid, '_elementor_conditions', true);
                    $templates_by_id[$pid] = [
                        'id'         => $pid,
                        'title'      => (string) ($post->post_title ?? ''),
                        'type'       => $type,
                        'status'     => (string) ($post->post_status ?? 'draft'),
                        'conditions' => is_array($conds) ? $conds : [],
                    ];
                }
            }
        }

        // Fallback/supplement from Elementor Pro conditions option if available
        if (function_exists('get_option')) {
            $pro_conditions = get_option('elementor_pro_theme_builder_conditions', []);
            if (is_array($pro_conditions)) {
                foreach ($pro_conditions as $location => $entries) {
                    if (!is_array($entries)) {
                        continue;
                    }
                    foreach ($entries as $tpl_id => $cond_list) {
                        $tid = (int) $tpl_id;
                        if ($tid <= 0 || !is_array($cond_list)) {
                            continue;
                        }
                        if (!isset($templates_by_id[$tid])) {
                            $post = function_exists('get_post') ? get_post($tid) : null;
                            $templates_by_id[$tid] = [
                                'id'         => $tid,
                                'title'      => is_object($post) ? (string) ($post->post_title ?? '') : ('Template #' . $tid),
                                'type'       => (string) $location,
                                'status'     => is_object($post) ? (string) ($post->post_status ?? 'publish') : 'publish',
                                'conditions' => $cond_list,
                            ];
                        } elseif (empty($templates_by_id[$tid]['conditions'])) {
                            $templates_by_id[$tid]['conditions'] = $cond_list;
                        }
                    }
                }
            }
        }

        return array_values($templates_by_id);
    }

    private static function find_condition_overlap(array $conds_a, array $conds_b): ?string {
        $inc_a = array_values(array_filter($conds_a, static fn(array $c): bool => ($c['type'] ?? '') === 'include'));
        $inc_b = array_values(array_filter($conds_b, static fn(array $c): bool => ($c['type'] ?? '') === 'include'));
        $exc_a = array_map([self::class, 'condition_to_key'], array_filter($conds_a, static fn(array $c): bool => ($c['type'] ?? '') === 'exclude'));
        $exc_b = array_map([self::class, 'condition_to_key'], array_filter($conds_b, static fn(array $c): bool => ($c['type'] ?? '') === 'exclude'));

        foreach ($inc_a as $ca) {
            $ka = self::condition_to_key($ca);
            foreach ($inc_b as $cb) {
                $kb = self::condition_to_key($cb);
                if ($ka === $kb) {
                    return $ka;
                }
                if ($ca['group'] === 'general' && !in_array('exclude/' . substr($kb, 8), $exc_a, true)) {
                    return $ka;
                }
                if ($cb['group'] === 'general' && !in_array('exclude/' . substr($ka, 8), $exc_b, true)) {
                    return $kb;
                }
                if ($ca['group'] === $cb['group'] && (empty($ca['subName']) || empty($cb['subName']))) {
                    return empty($ca['subName']) ? $ka : $kb;
                }
            }
        }

        return null;
    }

    private static function condition_to_key(array $cond): string {
        $parts = [$cond['type'] ?? 'include', $cond['group'] ?? 'general'];
        if (!empty($cond['subName'])) {
            $parts[] = (string) $cond['subName'];
        }
        if (isset($cond['subId']) && $cond['subId'] !== '') {
            $parts[] = (string) $cond['subId'];
        }
        return implode('/', $parts);
    }

    private static function has_include_condition(array $conditions): bool {
        foreach ($conditions as $cond) {
            if (($cond['type'] ?? '') === 'include') {
                return true;
            }
        }
        return false;
    }

    private static function is_valid_resolution(mixed $resolution): bool {
        if (is_string($resolution) && trim($resolution) !== '') {
            return true;
        }
        if (is_array($resolution) && (!empty($resolution['strategy']) || !empty($resolution['action']))) {
            return true;
        }
        return false;
    }

    private static function apply_conflict_resolution(int $winning_id, string $type, array $conditions, mixed $resolution): void {
        $strategy = is_array($resolution)
            ? (string) ($resolution['strategy'] ?? $resolution['action'] ?? '')
            : (string) $resolution;

        if (!in_array($strategy, ['deactivate_conflicting', 'replace_existing'], true)) {
            return;
        }

        $status = self::get_normalized_status();
        foreach ($status['conflicts'] as $conflict) {
            if (!in_array($winning_id, $conflict['templateIds'], true)) {
                continue;
            }
            foreach ($conflict['templateIds'] as $tid) {
                if ($tid !== $winning_id && function_exists('wp_update_post')) {
                    wp_update_post(['ID' => $tid, 'post_status' => 'draft']);
                }
            }
        }
    }

    private static function build_structured_conditions(array $input): array {
        $conditions = [];

        if (!empty($input['include']) && is_array($input['include'])) {
            foreach ($input['include'] as $item) {
                $conditions[] = 'include/' . ltrim(sanitize_key($item), '/');
            }
        }

        if (!empty($input['exclude']) && is_array($input['exclude'])) {
            foreach ($input['exclude'] as $item) {
                $key = sanitize_key($item);
                $key = ($key === 'error-404') ? '404' : $key;
                $conditions[] = 'exclude/' . $key;
            }
        }

        return !empty($conditions) ? $conditions : self::CONDITIONS_MAP['all'];
    }

    private function format_template_item(\WP_Post $post): array {
        return [
            'id'                => $post->ID,
            'title'             => $post->post_title,
            'type'              => get_post_meta($post->ID, '_elementor_template_type', true),
            'status'            => $post->post_status,
            'conditions'        => get_post_meta($post->ID, '_elementor_conditions', true) ?: [],
            'has_elementor_data' => !empty(get_post_meta($post->ID, '_elementor_data', true)),
        ];
    }
}
