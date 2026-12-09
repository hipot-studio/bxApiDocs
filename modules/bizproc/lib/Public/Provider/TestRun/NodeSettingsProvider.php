<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\TestRun;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Internal\Service\TestRun\ActivityDecisionApplicator;
use Bitrix\Bizproc\Internal\Service\TestRun\Dto\ActivityDecision;
use Bitrix\Bizproc\Internal\Service\TestRun\NodeDecisionBuilder;
use Bitrix\Bizproc\Internal\Service\TestRun\SafetyPolicy;
use Bitrix\Bizproc\Public\Feature\Debugger\TestRunPinFlag;
use Bitrix\Bizproc\Public\Feature\Debugger\TestRunSideEffectsFlag;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\NodeSettingsForm;
use Bitrix\Bizproc\Public\Service\TestRun\SavedRunStorage;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Web\Json;

final class NodeSettingsProvider
{
	private const MODE_SKIP = 'skip';

	private readonly \Closure $describeNode;
	private readonly SafetyPolicy $safetyPolicy;

	public function __construct(
		?\Closure $describeNode = null,
		private readonly SavedRunStorage $storage = new SavedRunStorage(),
	)
	{
		$this->describeNode = $describeNode
			?? static fn(string $code): ?array => \CBPRuntime::getRuntime()->getActivityDescription($code);
		$this->safetyPolicy = new SafetyPolicy();
	}

	public function getForm(
		int $userId,
		int $templateId,
		string $blockId,
		?string $activityName = null,
	): ?NodeSettingsForm
	{
		$documentType = $this->documentTypeOf($templateId);
		$draft = $documentType === null
			? null
			: WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId)
		;
		$found = $draft === null ? null : $this->findActivity($draft, $blockId, $activityName);
		if ($found === null)
		{
			return null;
		}

		[$path, $node] = $found;
		$type = (string)($node['Type'] ?? '');
		$description = ($this->describeNode)($type);
		$declaration = $this->validDeclarationOf($description);
		$schema = $this->safetyPolicy->settingsSchemaOf($type, $description['SIDE_EFFECT'] ?? null);
		$stored = $this->storage->findNodeSettings($userId, $templateId, $path);
		$isStoredCurrent = $stored !== null && $stored['type'] === $type && $stored['schema'] === $schema;
		$callbacks = $this->taskCallbacks();
		$builder = new NodeDecisionBuilder($this->describeNode);
		$isPinEnabled = is_array($description) && self::isPinEnabled();
		$ports = $isPinEnabled ? $builder->portsOf($node) : null;
		$pinAvailable = $ports !== null
			&& ($this->safetyPolicy->canSkip($type) || $this->safetyPolicy->canRunTask($callbacks, $documentType))
		;
		$allowedModes = $this->allowedModesOf($type, $description, $declaration);
		$outputs = $isPinEnabled ? $builder->outputsOf($node) : [];
		$settings = $isStoredCurrent ? $stored['settings'] : null;

		return new NodeSettingsForm(
			activityPath: $path,
			draftId: (int)$draft['ID'],
			draftRevision: (int)$draft['REVISION'],
			settingsRevision: (int)($stored['revision'] ?? 0),
			allowedModes: $pinAvailable ? [...$allowedModes, NodeDecisionBuilder::MODE_PIN] : $allowedModes,
			testAvailable: $this->isTestAvailable($builder, $node, $userId, $callbacks, $documentType),
			targets: $declaration === null ? [] : $this->targetsOf($declaration, $userId),
			settings: $settings,
			activityType: $type,
			schema: $schema,
			pinAvailable: $pinAvailable,
			outputs: $outputs,
			ports: $ports ?? [],
			prefillValues: $pinAvailable
				? $this->prefillValuesOf($userId, $templateId, $path, $type, $description, $settings, $outputs)
				: null
			,
		);
	}

	/** The saved pin first, then what the last completed run of the owner returned there. */
	private function prefillValuesOf(
		int $userId,
		int $templateId,
		array $path,
		string $type,
		array $description,
		?array $settings,
		array $outputs,
	): ?array
	{
		$values = ($settings['mode'] ?? null) === NodeDecisionBuilder::MODE_PIN
			? $settings['pin']['values'] ?? null
			: null
		;
		if ($values === null)
		{
			$last = $this->storage->findLastOutputs($userId, $templateId, $path);
			$isLastCurrent = $last !== null
				&& $last['type'] === strtolower($type)
				&& $last['schema'] === ActivityDecisionApplicator::outputsSchemaOf($type, $description)
			;
			$values = $isLastCurrent ? $last['values'] : null;
		}

		return is_array($values) ? array_intersect_key($values, array_flip(array_column($outputs, 'Id'))) : null;
	}

	/**
	 * The activities the owner has pinned on the current draft, by their paths: a pin of a removed or changed
	 * activity is not applied ({@see NodeDecisionBuilder::build()}), so it is not listed either.
	 *
	 * @return list<list<string>>|null null where pin is off
	 */
	public function findPinnedActivityPaths(int $userId, int $templateId): ?array
	{
		if (!self::isPinEnabled())
		{
			return null;
		}

		$pinned = array_filter(
			$this->storage->findAllNodeSettings($userId, $templateId),
			static fn(array $item): bool => ($item['settings']['mode'] ?? null) === NodeDecisionBuilder::MODE_PIN,
		);
		if ($pinned === [])
		{
			return [];
		}

		$draft = $this->documentTypeOf($templateId) === null
			? null
			: WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId)
		;
		$paths = [];
		foreach ($draft === null ? [] : $pinned as $key => $item)
		{
			$path = self::pathOf($key);
			$found = $path === null
				? null
				: $this->findActivity($draft, $path[0], count($path) > 1 ? $path[array_key_last($path)] : null)
			;
			$type = (string)($found[1]['Type'] ?? '');
			if (
				$found !== null
				&& $found[0] === $path
				&& $item['type'] === $type
				&& $item['schema'] === $this->safetyPolicy->settingsSchemaOf(
					$type,
					($this->describeNode)($type)['SIDE_EFFECT'] ?? null,
				)
			)
			{
				$paths[] = $path;
			}
		}

		return $paths;
	}

	/** @return list<string>|null */
	private static function pathOf(string|int $key): ?array
	{
		try
		{
			$path = Json::decode((string)$key);
		}
		catch (ArgumentException)
		{
			return null;
		}

		return is_array($path) && $path !== [] && array_is_list($path) && !in_array(false, array_map(
			static fn(mixed $name): bool => is_string($name) && $name !== '',
			$path,
		), true)
			? $path
			: null
		;
	}

	public static function isPinEnabled(): bool
	{
		return Feature::isEnabled(TestRunSideEffectsFlag::class) && Feature::isEnabled(TestRunPinFlag::class);
	}

	private function taskCallbacks(): array
	{
		$callbacks = [];
		foreach (SafetyPolicy::TASK_EVENTS as $event)
		{
			$callbacks[$event] = GetModuleEvents('bizproc', $event, true);
		}

		return $callbacks;
	}

	public function documentTypeOf(int $templateId): ?array
	{
		$template = WorkflowTemplateTable::getByPrimary(
			$templateId,
			['select' => ['TYPE', 'MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE']],
		)->fetchObject();

		return $template?->getType() === WorkflowTemplateType::Nodes->value
			? $template->getDocumentComplexType()
			: null
		;
	}

	/** @return array{0: list<string>, 1: array}|null */
	private function findActivity(array $draft, string $blockId, ?string $activityName): ?array
	{
		$template = $draft['TEMPLATE_DATA']['TEMPLATE'] ?? null;
		$roots = is_array($template) && array_is_list($template) ? $template : [$template];
		foreach ($roots as $root)
		{
			$block = $this->findChild(is_array($root) ? $root : [], $blockId);
			if ($block === null)
			{
				continue;
			}

			if ($activityName === null)
			{
				return [[$blockId], $block];
			}

			return $this->findDescendant($block, $activityName, [$blockId]);
		}

		return null;
	}

	private function findChild(array $parent, string $name): ?array
	{
		foreach ((array)($parent['Children'] ?? []) as $child)
		{
			if (is_array($child) && ($child['Name'] ?? null) === $name)
			{
				return $child;
			}
		}

		return null;
	}

	/** @return array{0: list<string>, 1: array}|null */
	private function findDescendant(array $parent, string $name, array $parentPath): ?array
	{
		foreach ((array)($parent['Children'] ?? []) as $child)
		{
			$childName = is_array($child) ? (string)($child['Name'] ?? '') : '';
			if ($childName === '')
			{
				continue;
			}

			$path = [...$parentPath, $childName];
			if ($childName === $name)
			{
				return [$path, $child];
			}

			$found = $this->findDescendant($child, $name, $path);
			if ($found !== null)
			{
				return $found;
			}
		}

		return null;
	}

	private function validDeclarationOf(?array $description): ?array
	{
		$declaration = $description['SIDE_EFFECT'] ?? null;

		return is_array($declaration) && $this->safetyPolicy->isValidDeclaration($declaration) ? $declaration : null;
	}

	/** @return list<string> */
	private function allowedModesOf(string $type, ?array $description, ?array $declaration): array
	{
		if (is_array($description) && !array_key_exists('SIDE_EFFECT', $description))
		{
			return [];
		}

		return $declaration === null ? [self::MODE_SKIP] : $this->safetyPolicy->allowedModesOf($type, $declaration);
	}

	private function isTestAvailable(
		NodeDecisionBuilder $builder,
		array $node,
		int $userId,
		array $callbacks,
		array $documentType,
	): bool
	{
		try
		{
			$decisions = $builder->build(
				['Children' => [['Children' => []] + $node]],
				$userId,
				$callbacks,
				$documentType,
			);
		}
		catch (ArgumentException)
		{
			return false;
		}

		$decision = $decisions[ActivityDecision::key([(string)$node['Name']])] ?? null;

		return $decision?->action === ActivityDecision::ACTION_SUBSTITUTE;
	}

	/** @return list<array{id: string, field: string, defaultValue: mixed, source: ?string, valueType: ?string}> */
	private function targetsOf(array $declaration, int $userId): array
	{
		$targets = [];
		foreach ($declaration['targets'] as $target)
		{
			if (array_key_exists('sameAs', $target))
			{
				continue;
			}

			$source = $target['source'] ?? null;
			$targets[] = [
				'id' => $target['id'],
				'field' => $target['field'],
				'defaultValue' => $source === 'owner' ? ['user_' . $userId] : $target['emptyValue'],
				'source' => $source,
				'valueType' => $target['valueType'] ?? null,
			];
		}

		return $targets;
	}
}
