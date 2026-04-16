<?php

declare(strict_types=1);

if (! class_exists('WP_Error')) {
    class WP_Error
    {
        public array $errors = [];
        public array $error_data = [];

        public function __construct(string $code = '', string $message = '', mixed $data = null)
        {
            if ('' !== $code) {
                $this->errors[$code][] = $message;
                if (null !== $data) {
                    $this->error_data[$code] = $data;
                }
            }
        }

        public function get_error_code(): string
        {
            return array_key_first($this->errors) ?? '';
        }

        public function get_error_message(): string
        {
            $code = $this->get_error_code();
            return $code ? ($this->errors[$code][0] ?? '') : '';
        }

        public function get_error_data(string $code = ''): mixed
        {
            if ('' === $code) {
                $code = $this->get_error_code();
            }
            return $this->error_data[$code] ?? null;
        }
    }
}

if (! class_exists('WP_REST_Response')) {
    class WP_REST_Response
    {
        public mixed $data;
        public int $status;
        public array $headers;

        public function __construct(mixed $data = null, int $status = 200, array $headers = [])
        {
            $this->data = $data;
            $this->status = $status;
            $this->headers = $headers;
        }

        public function get_data(): mixed
        {
            return $this->data;
        }

        public function get_status(): int
        {
            return $this->status;
        }
    }
}

if (! class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        private array $params = [];

        public function __construct(string $method = 'GET', string $route = '')
        {
        }

        public function set_param(string $key, mixed $value): void
        {
            $this->params[$key] = $value;
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }

        public function get_params(): array
        {
            return $this->params;
        }
    }
}
