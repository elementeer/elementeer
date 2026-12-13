#!/usr/bin/env bash
set -eo pipefail

export PATH="/opt/homebrew/bin:$PATH"

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"
VALIDATOR="/Users/andrelange/Documents/repositories/forgejo/elementeer/.worktrees/elementeer-specs/elm25-contract-review/scripts/validate-fixtures.mjs"

RED_FIXTURE=false
if [[ "${1:-}" == "--red-fixture" ]]; then
  RED_FIXTURE=true
fi

if [[ ! -f "${VALIDATOR}" ]]; then
  echo "ERROR: Contract validator not found at ${VALIDATOR}" >&2
  exit 2
fi

cd "${REPO_ROOT}"

TMP_JSON="$(mktemp -t elm25-core-001.XXXXXX.json)"
cleanup() {
  rm -f "${TMP_JSON}"
}
trap cleanup EXIT

if [[ "${RED_FIXTURE}" == "true" ]]; then
  echo "==> Running ELM25-CORE-001 red-fixture checks..."
  php -r '
    require_once "'"${REPO_ROOT}"'/tests/bootstrap.php";

    use Elementeer\MCP\Api\NativeBuilderIntrospection;
    use Elementeer\MCP\Api\ThemeBuilder;

    $stack = [
        "elementor"     => [ "active" => true, "version" => "3.25.0" ],
        "elementor_pro" => [ "active" => false, "version" => null ],
        "addons"        => [],
    ];

    $errors = [];

    $unknown = NativeBuilderIntrospection::validate_widget_controls("heading", [
        "nonexistent_control_xyz" => "bad",
    ], $stack);
    if ($unknown instanceof WP_Error) {
        $errors[] = $unknown->get_error_code();
    }

    $incompat = NativeBuilderIntrospection::validate_widget_controls("nav-menu", [
        "layout" => "horizontal",
    ], $stack);
    if ($incompat instanceof WP_Error) {
        $errors[] = $incompat->get_error_code();
    }

    $tbConflict = ThemeBuilder::validate_condition_write(
        2,
        "header",
        ["include/general"],
        "publish",
        null,
        [
            [
                "id"         => 1,
                "title"      => "Existing Global Header",
                "type"       => "header",
                "status"     => "publish",
                "conditions" => ["include/general"],
            ],
        ]
    );
    if ($tbConflict instanceof WP_Error) {
        $errors[] = $tbConflict->get_error_code();
    }

    fwrite(STDERR, "Detected Core rejection codes: " . implode(", ", $errors) . "\n");
    if (
        in_array("UNKNOWN_WIDGET_CONTROL", $errors, true)
        && in_array("INCOMPATIBLE_WIDGET_CONTROL", $errors, true)
        && in_array("THEME_BUILDER_CONDITION_CONFLICT", $errors, true)
    ) {
        exit(1);
    }
    fwrite(STDERR, "ERROR: Expected red-fixture rejections did not trigger!\n");
    exit(0);
  '
  exit $?
fi

echo "==> Step 1: Running PHPUnit test suite..."
vendor/bin/phpunit

echo "==> Step 2: Emitting NativeDeliverySpec JSON from Core introspection..."
php -r '
  require_once "'"${REPO_ROOT}"'/tests/bootstrap.php";

  use Brain\Monkey;
  use Brain\Monkey\Functions;
  use Elementeer\MCP\Api\NativeBuilderIntrospection;

  Monkey\setUp();

  $pageId = 13471;
  $posts = [
      $pageId => new WP_Post([
          "ID"          => $pageId,
          "post_title"  => "Elementeer Core Introspection Sample",
          "post_type"   => "page",
          "post_status" => "publish",
      ]),
      10 => new WP_Post([
          "ID"          => 10,
          "post_title"  => "Global Header",
          "post_type"   => "elementor_library",
          "post_status" => "publish",
      ]),
      11 => new WP_Post([
          "ID"          => 11,
          "post_title"  => "Global Footer",
          "post_type"   => "elementor_library",
          "post_status" => "publish",
      ]),
  ];

  $docData = [
      [
          "id"       => "sec001",
          "elType"   => "container",
          "settings" => [
              "typography_font_family"    => "Sora",
              "typography_font_size"      => [ "unit" => "px", "size" => 48 ],
              "typography_font_size_tablet" => [ "unit" => "px", "size" => 36 ],
              "typography_font_size_mobile" => [ "unit" => "px", "size" => 28 ],
              "padding" => [ "unit" => "px", "top" => 64, "right" => 20, "bottom" => 64, "left" => 20, "isLinked" => false ],
          ],
          "elements" => [
              [
                  "id"         => "hd001",
                  "elType"     => "widget",
                  "widgetType" => "heading",
                  "settings"   => [
                      "title"       => "Native Delivery",
                      "header_size" => "h1",
                  ],
                  "elements"   => [],
              ],
              [
                  "id"         => "btn001",
                  "elType"     => "widget",
                  "widgetType" => "button",
                  "settings"   => [
                      "text" => "Get Started",
                      "size" => "md",
                  ],
                  "elements"   => [],
              ],
          ],
      ],
  ];

  $meta = [
      $pageId => [
          "_elementor_edit_mode"     => "builder",
          "_wp_page_template"        => "elementor_canvas",
          "_elementor_data"          => json_encode($docData),
          "_elementor_page_settings" => [
              "background_background" => "classic",
              "background_color"      => "#0B1020",
          ],
          "_elementeer_shell_ownership" => [
              "pageLayout"       => "elementor_canvas",
              "owner"            => "page",
              "backgroundOwner"  => "page",
              "backgroundColor"  => "#0B1020",
              "cssResetRequired" => true,
          ],
      ],
      10 => [
          "_elementor_template_type" => "header",
          "_elementor_conditions"    => [ "include/general" ],
      ],
      11 => [
          "_elementor_template_type" => "footer",
          "_elementor_conditions"    => [ "include/general" ],
      ],
  ];

  Functions\when("wp_json_encode")->alias("json_encode");
  Functions\when("apply_filters")->returnArg(2);
  Functions\when("get_bloginfo")->alias(fn ($k = "") => $k === "version" ? "6.7.1" : "Elementeer");
  Functions\when("get_option")->alias(fn ($k, $d = false) => match ($k) {
      "elementor_active_kit" => 6,
      "active_plugins"       => [],
      default                => $d,
  });
  Functions\when("get_post")->alias(fn (int $id) => $posts[$id] ?? null);
  Functions\when("get_posts")->alias(fn ($args = []) => [ $posts[10], $posts[11] ]);
  Functions\when("get_post_meta")->alias(fn (int $id, string $k, bool $single = false) => $meta[$id][$k] ?? ($single ? "" : []));
  Functions\when("get_plugins")->justReturn([]);
  Functions\when("wp_get_theme")->justReturn([ "slug" => "hello-elementor", "name" => "Hello Elementor", "version" => "3.1.1", "template" => "hello-elementor" ]);
  Functions\when("wp_get_nav_menus")->justReturn([]);

  $spec = NativeBuilderIntrospection::build_native_delivery_spec($pageId);
  Monkey\tearDown();

  if ($spec instanceof WP_Error) {
      fwrite(STDERR, $spec->get_error_message() . "\n");
      exit(1);
  }

  file_put_contents("'"${TMP_JSON}"'", json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
'

echo "==> Step 3: Validating emitted NativeDeliverySpec against elementeer-specs..."
node "${VALIDATOR}" --file "${TMP_JSON}"

echo "==> ELM25-CORE-001 verification PASSED"
