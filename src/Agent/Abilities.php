<?php

declare(strict_types=1);

namespace FluxImporter\Agent;

use Closure;
use FluxImporter\Api\BaseEndpoint;
use WP_Error;

/**
 * The agent tools as Abilities API abilities (parity slice 14, spec D2): WordPress 6.9 and later, where
 * `wp_register_ability()` exists, and only while `AgentAccess` is on (Task 19 fix round 1, Ruling 64). Before 6.9
 * the hooks never fire and nothing is registered; the REST routes and WP-CLI commands serve agents there.
 */
final class Abilities
{
    public const CATEGORY = ToolCatalog::NAMESPACE;

    /** @var (Closure(string, array<string, mixed>): mixed)|null */
    private ?Closure $registerAbility;

    /** @var (Closure(string, array<string, mixed>): mixed)|null */
    private ?Closure $registerCategory;

    /**
     * @param Closure(): AgentTools                               $tools            Built on first use.
     * @param AgentAccess                                         $access           Whether agents may use them.
     * @param (Closure(string, array<string, mixed>): mixed)|null $registerAbility  `wp_register_ability` by default.
     * @param (Closure(string, array<string, mixed>): mixed)|null $registerCategory `wp_register_ability_category`.
     */
    public function __construct(
        private readonly Closure $tools,
        private readonly AgentAccess $access,
        ?Closure $registerAbility = null,
        ?Closure $registerCategory = null
    ) {
        $this->registerAbility = $registerAbility
            ?? (function_exists('wp_register_ability') ? Closure::fromCallable('wp_register_ability') : null);
        $this->registerCategory = $registerCategory ?? (function_exists('wp_register_ability_category')
            ? Closure::fromCallable('wp_register_ability_category')
            : null);
    }

    /**
     * Hooks the registrations; harmless where the Abilities API doesn't exist.
     */
    public function hook(): void
    {
        add_action('wp_abilities_api_categories_init', [$this, 'registerCategory']);
        add_action('wp_abilities_api_init', [$this, 'registerAbilities']);
    }

    public function registerCategory(): void
    {
        $register = $this->registerCategory;
        if (null === $register || ! $this->access->enabled()) {
            return;
        }
        $register(self::CATEGORY, [
            'label' => __('Flux Importer', 'flux-importer'),
            // phpcs:ignore Generic.Files.LineLength.TooLong -- one translatable string
            'description' => __('Plan and run imports from saved templates, a dry run first. Each ability is a Flux Importer agent tool: flux-importer/dry-run is dry_run, and so on. Run the read-only ones with GET on wp-abilities/v1, the input in the input query parameter.', 'flux-importer'),
        ]);
    }

    public function registerAbilities(): void
    {
        $register = $this->registerAbility;
        if (null === $register || ! $this->access->enabled()) {
            return;
        }
        foreach (ToolCatalog::tools() as $tool => $spec) {
            $annotations = ['readonly' => $spec['readonly'], 'destructive' => $spec['destructive']];
            if (null !== $spec['idempotent']) {
                $annotations['idempotent'] = $spec['idempotent'];
            }
            $register($spec['ability'], [
                'label' => ToolCatalog::label($tool),
                'description' => $spec['description'],
                'category' => self::CATEGORY,
                'input_schema' => $spec['input'],
                'execute_callback' => fn (mixed $input = null): array|WP_Error => $this->execute($tool, $input),
                'permission_callback' => static fn (): bool => BaseEndpoint::canManageOptions(),
                'meta' => [
                    'annotations' => $annotations,
                    'public' => true,
                    'show_in_rest' => true,
                    // The MCP adapter's default server lists an ability only with this (W4).
                    'mcp' => ['public' => true],
                ],
            ]);
        }
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function execute(string $tool, mixed $input): array|WP_Error
    {
        try {
            return ($this->tools)()->call($tool, $input);
        } catch (AgentError $e) {
            return $e->toWpError();
        }
    }
}
