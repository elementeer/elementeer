<?php
require_once __DIR__ . '/../vendor/autoload.php';

define( 'ELEMENTEER_DIR', dirname( __DIR__ ) . '/' );
define( 'ELEMENTEER_OPTION_KEYS', 'elementeer_api_keys' );
define( 'ELEMENTEER_OPTION_GOVERNANCE', 'elementeer_governance' );
define( 'ELEMENTEER_OPTION_ACTIVATION_MODE', 'elementeer_activation_mode' );

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private string $code;
        private string $message;
        private array $data;

        public function __construct( string $code = '', string $message = '', array $data = [] ) {
            $this->code    = $code;
            $this->message = $message;
            $this->data    = $data;
        }

        public function get_error_code(): string {
            return $this->code;
        }

        public function get_error_message(): string {
            return $this->message;
        }

        public function get_error_data(): array {
            return $this->data;
        }
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $thing ): bool {
        return $thing instanceof \WP_Error;
    }
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
    class WP_REST_Request {
        private array $params = [];
        private array $json_params = [];
        private array $headers = [];

        public function __construct( string $method = 'GET', string $route = '' ) {}

        public function set_param( string $key, $value ): void {
            $this->params[ $key ] = $value;
        }

        public function get_param( string $key ) {
            return $this->params[ $key ] ?? ( $this->json_params[ $key ] ?? null );
        }

        public function get_params(): array {
            return array_merge( $this->json_params, $this->params );
        }

        public function set_json_params( array $params ): void {
            $this->json_params = $params;
        }

        public function get_json_params(): array {
            return $this->json_params;
        }

        public function set_header( string $key, string $value ): void {
            $this->headers[ strtolower( $key ) ] = $value;
        }

        public function get_header( string $key ): string {
            return $this->headers[ strtolower( $key ) ] ?? '';
        }
    }
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
    class WP_REST_Response {
        public $data;
        public int $status;

        public function __construct( $data = null, int $status = 200 ) {
            $this->data   = $data;
            $this->status = $status;
        }

        public function get_data() {
            return $this->data;
        }

        public function get_status(): int {
            return $this->status;
        }
    }
}

if ( ! class_exists( 'WP_REST_Server' ) ) {
    class WP_REST_Server {
        public const READABLE   = 'GET';
        public const CREATABLE  = 'POST';
        public const EDITABLE   = 'POST, PUT, PATCH';
        public const DELETABLE  = 'DELETE';
        public const ALLMETHODS = 'GET, POST, PUT, PATCH, DELETE';
    }
}

if ( ! class_exists( 'WP_Post' ) ) {
    class WP_Post {
        public int $ID = 0;
        public string $post_title = '';
        public string $post_type = 'post';
        public string $post_status = 'publish';
        public string $post_name = '';
        public string $post_modified = '';

        public function __construct( array $data = [] ) {
            foreach ( $data as $k => $v ) {
                $this->$k = $v;
            }
        }
    }
}

