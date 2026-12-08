<?php

declare(strict_types=1);

namespace FluxImporter\Agent;

use FluxImporter\Settings\SettingsStore;

/**
 * Whether AI agents may use the import tools as Abilities API abilities (Task 19 fix round 1, Ruling 64): EmDash's
 * "Agent access" switch. Off by default and after an upgrade. An administrator turns it on in Settings, which stores
 * the hash of the tools they were shown (`ToolCatalog::hash()`); when a release changes the tools, the hash no longer
 * matches and access is off until they turn it on again (EmDash spec F3). The `flux-importer/agent/enabled` filter
 * decides last.
 *
 * Only the abilities are gated, as EmDash's switch gates only its MCP tools: the REST route `flux-importer/v1/agent`
 * and `wp flux-importer agent` stay open to administrators, who can drive the admin's own job routes anyway.
 */
final class AgentAccess
{
    /** The option holding the hash of the tools an administrator opted in to. */
    public const OPTION = 'flux_importer_agent_tools';

    public const FILTER = 'flux-importer/agent/enabled';

    public const OFF = 'off';
    public const ON = 'on';
    /** Turned on for other tools: an update changed them, so access is off until it is turned on again. */
    public const TOOLS_CHANGED = 'tools_changed';

    public function __construct(private readonly SettingsStore $settings)
    {
    }

    /**
     * `on`, `off`, or `tools_changed`, before the filter.
     */
    public function state(): string
    {
        if (true !== ($this->settings->all()['agent']['enabled'] ?? false)) {
            return self::OFF;
        }

        return ToolCatalog::hash() === get_option(self::OPTION) ? self::ON : self::TOOLS_CHANGED;
    }

    /**
     * Whether the abilities are registered: the state, then the filter.
     */
    public function enabled(): bool
    {
        return (bool) apply_filters(self::FILTER, self::ON === $this->state());
    }

    /**
     * What the filter sets, when a filter is hooked; null otherwise.
     */
    public function forced(): ?bool
    {
        return false === has_filter(self::FILTER) ? null : $this->enabled();
    }

    /**
     * The administrator turned access on: the opt-in names the tools as they are now.
     */
    public function consent(): void
    {
        update_option(self::OPTION, ToolCatalog::hash(), false);
    }

    public function revoke(): void
    {
        delete_option(self::OPTION);
    }

    /**
     * What the Settings screen shows: the state, what is in effect, whether a filter decides, whether this WordPress
     * has the Abilities API, and the tools an administrator opts in to.
     *
     * @return array{state: string, enabled: bool, forced: ?bool, available: bool,
     *     tools: list<array{name: string, ability: string, label: string}>}
     */
    public function view(): array
    {
        $tools = [];
        foreach (ToolCatalog::tools() as $name => $tool) {
            $tools[] = ['name' => $name, 'ability' => $tool['ability'], 'label' => ToolCatalog::label($name)];
        }

        return [
            'state' => $this->state(),
            'enabled' => $this->enabled(),
            'forced' => $this->forced(),
            'available' => function_exists('wp_register_ability'),
            'tools' => $tools,
        ];
    }
}
