<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Workflow;

use Bitrix\Bizproc\Activity\BaseTrigger;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateSection;
use Throwable;

/**
 * What the runtime events of the product analytics tell about the template of a process: whether it is an AI
 * agent, and the editor it was created in when that is known apart from the type of its graph.
 *
 * It is taken from the row the loader reads anyway and from the tree built of it, so it costs a process no
 * query, and it lives on the root activity to come back with the instance after a pause.
 */
final class TemplateContext
{
	public function __construct(
		public readonly bool $isAgent,
		public readonly ?string $createdIn = null,
	)
	{
	}

	/**
	 * Returns the context of a template loaded for a run. An agent is an activated copy (ACTIVATED_AT), a system
	 * template (SYSTEM_CODE) or a template with a trigger of the section of AI agents among the children of the
	 * root - the very sections the template is listed under. The trigger of that section lives in the module ai,
	 * so it is told by its section and not by its class. A row without the keys - a draft, a pilot version,
	 * a scheme built in memory - is told by the tree alone.
	 *
	 * @param array $row the row of the template
	 * @param \CBPCompositeActivity $root the root activity built of the row
	 * @return self
	 */
	public static function of(array $row, \CBPCompositeActivity $root): self
	{
		if (!empty($row['ACTIVATED_AT']) || !empty($row['SYSTEM_CODE']))
		{
			return new self(true);
		}

		return new self(self::hasAiAgentTrigger($root));
	}

	private static function hasAiAgentTrigger(\CBPCompositeActivity $root): bool
	{
		foreach ($root->collectNestedActivities() ?? [] as $child)
		{
			if ($child instanceof BaseTrigger && self::belongsToAiAgents($child))
			{
				return true;
			}
		}

		return false;
	}

	private static function belongsToAiAgents(BaseTrigger $trigger): bool
	{
		try
		{
			$sections = $trigger->getTriggerSections();
		}
		catch (Throwable)
		{
			// the template is being loaded for a start, which a trigger unable to tell its sections must not stop
			return false;
		}

		foreach ($sections as $section)
		{
			if ($section->id === WorkflowTemplateSection::AiAgent->value)
			{
				return true;
			}
		}

		return false;
	}
}
