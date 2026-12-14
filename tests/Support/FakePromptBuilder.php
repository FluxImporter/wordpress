<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use Throwable;

/**
 * A stand-in for WordPress's AI Client prompt builder (`WP_AI_Client_Prompt_Builder`): it keeps every call, says
 * whether a provider supports the prompt, and answers a generating call with a set result. No network call.
 */
final class FakePromptBuilder
{
    /** @var list<mixed> The prompts it was made for. */
    public array $prompts = [];

    /** @var list<array{0: string, 1: list<mixed>}> */
    public array $calls = [];

    /** @var mixed What a generating method returns (a string, a `WP_Error`, a result object), or a throwable it throws. */
    public mixed $result = '';

    /** @var list<mixed> Results for the next generating calls, in order, before `$result`. */
    public array $results = [];

    /** @var list<array{user: mixed, system: mixed}> What each generating call asked: its prompt and instruction. */
    public array $generated = [];

    /** The default request timeout the builder read as it was made (the `wp_ai_client_default_request_timeout` filter). */
    public ?float $timeout = null;

    public function __construct(public bool $supported = true)
    {
    }

    /**
     * The builder for the next prompts, as `wp_ai_client_prompt()` makes it.
     */
    public static function install(self $builder): self
    {
        $GLOBALS['wp_test_ai_prompt'] = $builder;

        return $builder;
    }

    /**
     * The names of the calls made, in order.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_column($this->calls, 0);
    }

    /**
     * The arguments of the first call named `$name`, or null.
     *
     * @return list<mixed>|null
     */
    public function args(string $name): ?array
    {
        foreach ($this->calls as [$called, $args]) {
            if ($called === $name) {
                return $args;
            }
        }

        return null;
    }

    /**
     * @param list<mixed> $args
     */
    public function __call(string $name, array $args): mixed
    {
        $this->calls[] = [$name, $args];
        if (str_starts_with($name, 'is_supported')) {
            return $this->supported;
        }
        if (str_starts_with($name, 'generate_')) {
            $system = null;
            foreach ($this->calls as [$called, $passed]) {
                if ('using_system_instruction' === $called) {
                    $system = $passed[0] ?? null;
                }
            }
            $this->generated[] = ['user' => end($this->prompts), 'system' => $system];
            $result = [] !== $this->results ? array_shift($this->results) : $this->result;
            if ($result instanceof Throwable) {
                throw $result;
            }

            return $result;
        }

        return $this;
    }
}
