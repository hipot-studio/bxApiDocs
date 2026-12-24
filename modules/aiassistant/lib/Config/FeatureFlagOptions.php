<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Config;

/**
 * Exact names of module options that are not feature flags.
 *
 * Selection for release analytics goes by exclusions, so every option of the module is watched
 * unless its name is listed here. Only names that can actually hold `'Y'` belong here: addresses,
 * secrets, limits, numbers, structures, dates and traces are cut off by the `'Y'` rule at runtime,
 * and listing them would suggest they would otherwise reach the metric.
 *
 * Classification goes by the behaviour of the option, never by the shape of its name - a rule by
 * name shape is what broke the developer flag page. An option shipped enabled (default `'Y'`,
 * the option works as a switch) stays out; an option with default `'N'` stays out when its role
 * is an engineering mode, debugging, a connection step or a service marker, and is watched when
 * its role is to open functionality.
 *
 * Personal options (`launch_banner_shown`, `mcp_hint_shown_<authId>` and the like) are not listed:
 * they go through `CUserOptions`, and the write event carries `Option::set` only.
 *
 * Taking a name out of this list requires seeding that name in the updater of the same release.
 * A name that leaves the list has no marker, so on a portal where the option has held `'Y'` for
 * ages the first rewrite would report it as released today - the very defect the seeding exists
 * to prevent. Adding a name here needs nothing: an excluded option is never reported.
 *
 * @see \Bitrix\AI\Analytics\FeatureReleaseTracker
 */
final class FeatureFlagOptions
{
	private const EXCLUDED_OPTIONS = [
		// Features shipped enabled: the option is an explicit opt-out, not a rollout gate, so a
		// write of 'Y' means "switched back on after an outage", not "released".
		'agent_user_mentions_enabled',
		'chat_history_boundary_marker',
		// Rollback of the regional availability matrix of remote MCP: a write of 'Y' means "the
		// matrix is back on", not "released".
		'remote_mcp_regional_matrix_enabled',
		// Second level of the tooltip hierarchy: the channel is open out of the box
		// (TooltipGate::OPTION_DEFAULTS), so a write of 'Y' switches it back on. The default lives
		// in code, the option has no row of its own, and the seeding would not cover it either.
		'enable_tooltip_triggers',
		// Operational and debugging modes.
		'should_use_log',
		'should_use_cache',
		'use_option_service_url',
		'timeman_unlimited_notifications',
		'bp_aiassistant_agent_activity_disabled',
		'benchmarks_enabled',
		'left_menu_mcp',
		// Marker of a foreign one-shot seeding, written as 'Y'.
		'allowed_skills_seeded',
		// Service marker of the box profile, written as 'Y' by the installer and the updaters.
		'box_profile_installed',
		// Steps of connecting the Marta bot, not an opening of functionality.
		'marta_is_activate',
		'marta_registration_enabled',
		'marta_registration_for_new_crm_portal',
		// Switches an administrator of the portal operates.
		'enable_bitrix_internal_mcp_server',
		'remote_mcp_server_active',
		'remote_mcp_server_sharing_only',
		'bitrix_remote_mcp_enabled',
		'box_mcp_server_enabled',
		// Retired gates of the box MCP: the installation and the administrator switch above are the
		// whole hierarchy now, and a write of 'Y' from an outdated copy of the module is not a
		// release of anything.
		'box_mcp_rollout_enabled',
		'enable_box_mcp_connections',
		// Retired MCP token rollouts, replaced by the flags and deleted by the updater: a write
		// of 'Y' there is not a release - the flags report their own.
		'enable_mcp_token_scopes',
		'enable_mcp_token_management',
		// Option of the im module: the developer page used to write it under aiassistant, and such
		// a phantom write would pass the module filter. Kept as a guard against a manual write.
		'bitrixgpt_stop_generation_available',
		// The role of a feature flag moved to AiNodeFlag, which reports the release under its own id.
		// The 'Y' still arrives here from crm, and a watched write would report that release twice.
		'node_enabled',
		'native_markdown_enabled',
	];

	/**
	 * @return string[]
	 */
	public static function getExcludedOptions(): array
	{
		return self::EXCLUDED_OPTIONS;
	}
}
