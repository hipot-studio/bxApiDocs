<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\SetupTemplate;

use Bitrix\Bizproc\Activity\BaseTrigger;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateSection;
use Bitrix\Bizproc\Public\Service\Activity\ActivityLinkService;
use Bitrix\Bizproc\Workflow\Template\Converter\NodesToTemplate;
use Bitrix\Main\Localization\Loc;

/**
 * The setup form opens only for the run of an AI agent: it is carried by a push the grid of agents listens to,
 * and it is filled through the access rules of agents. So in a scheme of the new designer the setup step may be
 * entered by the triggers of the section of AI agents alone. A step entered by anything else waits for a form
 * nobody is shown, and the process hangs on it.
 *
 * A link from a block the scheme no longer has is left out: the editor keeps such links after a deletion, and
 * a scheme of an agent shipped with one must keep publishing.
 *
 * A running step asks only what started the run ({@see self::isRunStartedByAiAgentTrigger()}): a copy of an
 * agent is written without the validation of its links, and an agent published before the rule with a link
 * back into the step must keep opening the form when the agent starts it.
 */
final class SetupTemplateInputRule
{
	public const ERROR_CODE = 'SetupTemplateInputNotAiAgentTrigger';
	private const SETUP_ACTIVITY_TYPE = 'SetupTemplateActivity';

	/** @var array<string, bool> lower-case activity type => whether it is a trigger of AI agents */
	private array $aiAgentTriggerTypes = [];

	public static function getErrorMessage(): string
	{
		return (string)Loc::getMessage('BIZPROC_SETUP_TEMPLATE_INPUT_RULE_NOT_AI_AGENT_TRIGGER');
	}

	/**
	 * @param array $template the TEMPLATE field of a scheme, as it is saved
	 * @return list<array> errors in the shape the validation of the tree collects, one per misplaced step
	 */
	public function collectTemplateErrors(array $template): array
	{
		$root = $template[0] ?? null;
		if (!is_array($root) || ($root['Type'] ?? null) !== NodesToTemplate::ROOT_NODE_TYPE)
		{
			return [];
		}

		$typesByName = [];
		$setupNames = [];
		$this->collectNodes($root, $typesByName, $setupNames);
		if (!$setupNames)
		{
			return [];
		}

		$links = $root['Properties'][NodesToTemplate::PROPERTY_LINKS] ?? [];
		$links = is_array($links) ? $links : [];

		$errors = [];
		foreach ($setupNames as $setupName)
		{
			if (!$this->isSatisfied($setupName, $links, $typesByName))
			{
				$errors[] = [
					'code' => self::ERROR_CODE,
					'message' => self::getErrorMessage(),
					'activityName' => $setupName,
				];
			}
		}

		return $errors;
	}

	/**
	 * @param \CBPActivity $root root of a running process of the new designer
	 */
	public function isRunStartedByAiAgentTrigger(\CBPActivity $root): bool
	{
		$startNodeName = $root->getRawPropertyValue(\CBPDocument::PARAM_TRIGGER_EVENT);
		if (!is_string($startNodeName) || $startNodeName === '')
		{
			return false;
		}

		foreach ($root->collectNestedActivities() ?? [] as $activity)
		{
			if ($activity->getName() === $startNodeName)
			{
				return $this->isAiAgentTrigger($activity->getType());
			}
		}

		return false;
	}

	/**
	 * @param string $setupName name of the setup step
	 * @param array $links links of the root of the scheme
	 * @param array<string, string> $typesByName activity type of every block of the scheme by its name
	 */
	private function isSatisfied(string $setupName, array $links, array $typesByName): bool
	{
		$isEntered = false;
		foreach ($links as $link)
		{
			if (!is_array($link) || !is_string($link[0] ?? null) || !is_string($link[1] ?? null))
			{
				continue;
			}

			[$targetName] = ActivityLinkService::parseLink($link[1]);
			if ($targetName !== $setupName)
			{
				continue;
			}

			[$sourceName] = ActivityLinkService::parseLink($link[0]);
			$sourceType = $typesByName[$sourceName] ?? null;
			if ($sourceType === null)
			{
				continue;
			}

			if (!$this->isAiAgentTrigger($sourceType))
			{
				return false;
			}

			$isEntered = true;
		}

		return $isEntered;
	}

	/**
	 * Only the blocks of the scheme itself, where the triggers and the links of the root are: a step inside
	 * a template block is entered from the inner scheme of the block and never by a trigger, and its name is
	 * the inner one the editor does not place. Such a step is left to the check of the running step.
	 *
	 * @param array<string, string> $typesByName
	 * @param list<string> $setupNames active setup steps
	 */
	private function collectNodes(array $root, array &$typesByName, array &$setupNames): void
	{
		foreach (($root['Children'] ?? []) as $node)
		{
			$name = is_array($node) ? ($node['Name'] ?? null) : null;
			$type = is_array($node) ? ($node['Type'] ?? null) : null;
			if (!is_string($name) || !is_string($type))
			{
				continue;
			}

			$typesByName[$name] = $type;
			if (strcasecmp($type, self::SETUP_ACTIVITY_TYPE) === 0 && ($node['Activated'] ?? 'Y') !== 'N')
			{
				$setupNames[] = $name;
			}
		}
	}

	private function isAiAgentTrigger(string $type): bool
	{
		$key = strtolower($type);
		if (!array_key_exists($key, $this->aiAgentTriggerTypes))
		{
			$this->aiAgentTriggerTypes[$key] = $this->resolveAiAgentTrigger($type);
		}

		return $this->aiAgentTriggerTypes[$key];
	}

	private function resolveAiAgentTrigger(string $type): bool
	{
		if (preg_match('/[^a-zA-Z0-9_]/', $type) || !\CBPActivity::includeActivityFile($type))
		{
			return false;
		}

		$className = 'CBP' . $type;
		if (!class_exists($className) || !is_subclass_of($className, BaseTrigger::class))
		{
			return false;
		}

		try
		{
			// the section is declared by an instance; the trigger of agents lives in the module ai
			$sections = (new $className($type))->getTriggerSections();
		}
		catch (\Throwable)
		{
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
