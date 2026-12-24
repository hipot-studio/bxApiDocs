<?php

namespace Bitrix\Bizproc\Api\Enum\Template;

/**
 * Entry point a template change came through: editor autosave, an AI tool, an external REST agent,
 * a write past the editor or a path without user context. Values must fit REQUEST_SOURCE (20 chars).
 * Used to resolve the author type of a change record.
 */
enum TemplateChangeRequestSource: string
{
	case Editor = 'editor';
	case Marta = 'marta';
	case ExternalAgent = 'external_agent';
	case System = 'system';
	case StartParameters = 'start_parameters';
	case Wizard = 'wizard';
	case Pilot = 'pilot';
	case AiAgentLaunch = 'ai_agent_launch';
	case Import = 'import';
	case Migration = 'migration';
}
