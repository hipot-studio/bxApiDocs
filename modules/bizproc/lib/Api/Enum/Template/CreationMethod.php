<?php

namespace Bitrix\Bizproc\Api\Enum\Template;

/**
 * The way a template came into being, as the product analytics tells it. The server stores the first three in the
 * settings of a template when it creates the row {@see \CBPWorkflowTemplateLoader::add()}; the other two are only
 * told apart when the origin of a template is read.
 */
enum CreationMethod: string // values are stored in b_bp_workflow_template_settings and sent to the analytics
{
	case Scratch = 'scratch';
	case Import = 'import';
	case Copy = 'copy';
	case SystemAgent = 'system-agent';
	case Scenario = 'scenario';

	/**
	 * Returns whether the method is the one stored with the template rather than told by its other columns.
	 *
	 * @return bool
	 */
	public function isStored(): bool
	{
		return match ($this)
		{
			self::Scratch, self::Import, self::Copy => true,
			self::SystemAgent, self::Scenario => false,
		};
	}
}
