<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Provider\TestRun;

use Bitrix\Bizproc\Internal\Service\TestRun\Dto\ActivityDecision;
use Bitrix\Bizproc\Internal\Service\TestRun\NodeDecisionBuilder;
use Bitrix\Bizproc\Internal\Service\TestRun\NodeModePolicy;
use Bitrix\Bizproc\Internal\Service\TestRun\NodeSettingsValidator;
use Bitrix\Bizproc\Internal\Service\TestRun\TemplateValueText;
use Bitrix\Bizproc\Internal\Service\User\UserValuePrinter;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\NodeModesDraft;
use Bitrix\Bizproc\Public\Service\TestRun\SavedRunStorage;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\Main\Localization\Loc;

/**
 * The rows of the window of the test run modes: one by an action of the draft the author may choose a mode of,
 * {@see NodeModePolicy::rowKindOf()}.
 */
final class NodeModesProvider
{
	private readonly \Closure $describeNode;

	/**
	 * @param \Closure(array, array): (\Closure(string): ?string)|null $expressionReaderOf by the schema of the draft
	 *        and its document type, the readable form of an expression as the settings of the node show it
	 */
	public function __construct(
		?\Closure $describeNode = null,
		private readonly SavedRunStorage $storage = new SavedRunStorage(),
		private readonly ?\Closure $expressionReaderOf = null,
		private readonly UserValuePrinter $userValuePrinter = new UserValuePrinter(),
	)
	{
		$this->describeNode = $describeNode
			?? static fn(string $code): ?array => \CBPRuntime::getRuntime()->getActivityDescription($code);
	}

	/** @return array{draftId: int, draftRevision: int, rows: list<array>}|null null where there is no draft */
	public function getRows(int $userId, int $templateId): ?array
	{
		$draft = $this->findDraft($templateId);

		return $draft === null ? null : $this->getRowsOfDraft($userId, $draft);
	}

	/** @return array{draftId: int, draftRevision: int, rows: list<array>} */
	public function getRowsOfDraft(int $userId, NodeModesDraft $draft): array
	{
		$templateId = $draft->templateId;
		$documentType = $draft->getDocumentType();
		$templateValueText = new TemplateValueText(
			$this->expressionReaderOf === null
				? null
				: ($this->expressionReaderOf)($draft->getTemplateData(), $documentType)
			,
			$this->userValuePrinter,
		);
		$settingsProvider = new NodeSettingsProvider($this->describeNode, $this->storage);
		$validator = new NodeSettingsValidator(new NodeDecisionBuilder($this->describeNode));
		$stored = $this->storage->findAllNodeSettings($userId, $templateId);
		$this->prefetchUsersOf($draft);
		$lastOutputs = null;
		$rows = [];
		foreach ($draft->getNodes() as $key => ['path' => $path, 'node' => $node, 'description' => $description])
		{
			$item = $stored[$key] ?? null;
			$row = $this->rowOf($userId, $node, $description, $item, $documentType, $validator);
			$isPinAvailable = in_array(NodeModePolicy::MODE_PIN, $row['modes'], true);
			if ($isPinAvailable)
			{
				$lastOutputs ??= $this->storage->findAllLastOutputs($userId, $templateId);
			}

			$rows[] = [
				'activityPath' => $path,
				...$row,
				'prefillValues' => $isPinAvailable
					? $settingsProvider->prefillValuesOf(
						$userId,
						$templateId,
						$path,
						$row['type'],
						$description,
						$row['settings'],
						$row['outputs'],
						$lastOutputs,
					)
					: null
				,
				'settingsRevision' => (int)($item['revision'] ?? 0),
			];
		}

		return [
			'draftId' => $draft->draftId,
			'draftRevision' => $draft->revision,
			'rows' => $this->withTemplateTexts($rows, $documentType, $templateValueText),
		];
	}

	public function prefetchUsersOf(NodeModesDraft $draft): void
	{
		NodeSettingsValidator::prefetchUsersOf(array_column($draft->getNodes(), 'node'));
	}

	public function findDraft(int $templateId): ?NodeModesDraft
	{
		$documentType = (new NodeSettingsProvider($this->describeNode, $this->storage))->documentTypeOf($templateId);
		$draft = $documentType === null
			? null
			: WorkflowTemplateDraftTable::getLatestDraftWithDataByTemplateId($templateId)
		;
		if ($draft === null)
		{
			return null;
		}

		$templateData = is_array($draft['TEMPLATE_DATA'] ?? null) ? $draft['TEMPLATE_DATA'] : [];
		$template = $templateData['TEMPLATE'] ?? null;
		$nodes = [];
		foreach (is_array($template) && array_is_list($template) ? $template : [$template] as $root)
		{
			$this->addNodes(is_array($root) ? $root : [], [], $nodes);
		}

		return new NodeModesDraft(
			$templateId,
			(int)$draft['ID'],
			(int)$draft['REVISION'],
			$documentType,
			$templateData,
			$nodes,
		);
	}

	private function addNodes(array $parent, array $parentPath, array &$nodes): void
	{
		$policy = new NodeModePolicy();
		foreach ((array)($parent['Children'] ?? []) as $node)
		{
			$name = is_array($node) ? (string)($node['Name'] ?? '') : '';
			if ($name === '')
			{
				continue;
			}

			$path = [...$parentPath, $name];
			$description = ($this->describeNode)((string)($node['Type'] ?? ''));
			if (is_array($description) && $policy->rowKindOf($node, $description) === NodeModePolicy::ROW_ROW)
			{
				$nodes[ActivityDecision::key($path)] = [
					'path' => $path,
					'node' => $node,
					'description' => $description,
				];
			}

			$this->addNodes($node, $path, $nodes);
		}
	}

	/** The texts of the template values of all the rows at once: their users cost one query. */
	private function withTemplateTexts(array $rows, array $documentType, TemplateValueText $templateValueText): array
	{
		$fields = [];
		$places = [];
		foreach ($rows as $rowIndex => $row)
		{
			foreach ($row['fields'] as $fieldIndex => $field)
			{
				$fields[] = ['property' => $field['property'], 'value' => $field['value']];
				$places[] = [$rowIndex, $fieldIndex];
			}
		}

		$texts = $templateValueText->textsOf($documentType, $fields);
		foreach ($places as $index => [$rowIndex, $fieldIndex])
		{
			$rows[$rowIndex]['fields'][$fieldIndex]['templateText'] = $texts[$index];
		}

		return $rows;
	}

	private function rowOf(
		int $userId,
		array $node,
		array $description,
		?array $item,
		array $documentType,
		NodeSettingsValidator $validator,
	): array
	{
		$pinEnabled = NodeSettingsProvider::isPinEnabled();
		[$fields, $modes] = $validator->fieldsAndModesOf($node, $description, $documentType, $pinEnabled);
		$stored = $validator->validateStored($node, $description, $item, $documentType, $pinEnabled, $userId);
		$settings = $stored->isSuccess() ? $stored->getData()['settings'] : null;
		$isPinAvailable = in_array(NodeModePolicy::MODE_PIN, $modes['modes'], true);

		return [
			'type' => (string)($node['Type'] ?? ''),
			'title' => (string)($node['Properties']['Title'] ?? ''),
			'icon' => (string)($description['NODE_ICON'] ?? ''),
			'modes' => $modes['modes'],
			'unavailable' => array_map(
				static fn(string $code): string => Loc::getMessage(
					'BIZPROC_TEST_RUN_MODE_UNAVAILABLE_' . mb_strtoupper($code),
				) ?? '',
				$modes['unavailable'],
			),
			'pinPorts' => $modes['pinPorts'] ?? [],
			'fields' => $fields,
			'outputs' => $isPinAvailable ? (new NodeDecisionBuilder($this->describeNode))->outputsOf($node) : [],
			'settings' => $settings,
			'isNew' => $stored->isSuccess() && $stored->getData()['isNew'],
			'notMigrated' => $stored->isSuccess() && $stored->getData()['notMigrated'],
			'warnings' => $stored->isSuccess()
				? $this->warningsOf($settings, $fields, $stored->getData()['notMigrated'])
				: [self::warning('SETTINGS_OUTDATED')]
			,
			'modeWarnings' => $this->modeWarningsOf($description, $modes['modes']),
		];
	}

	/**
	 * What the author is to know before choosing a mode, whatever the saved settings: an action with side effects
	 * runs for real in the test mode, its records and messages are real.
	 *
	 * @param list<string> $modes
	 * @return array<string, list<array{code: string, message: string}>>
	 */
	private function modeWarningsOf(array $description, array $modes): array
	{
		if (!in_array(NodeModePolicy::MODE_TEST, $modes, true) || !is_array($description['SIDE_EFFECT'] ?? null))
		{
			return [];
		}

		return [
			NodeModePolicy::MODE_TEST => [[
				'code' => 'SIDE_EFFECT',
				'message' => Loc::getMessage('BIZPROC_TEST_RUN_MODE_WARNING_TEST_SIDE_EFFECT') ?? '',
			]],
		];
	}

	/** @return list<array{code: string, message: string, fields?: list<string>}> */
	private function warningsOf(?array $settings, array $fields, bool $notMigrated): array
	{
		$warnings = [];
		if ($notMigrated)
		{
			$warnings[] = [
				'code' => 'NOT_MIGRATED',
				'message' => Loc::getMessage('BIZPROC_TEST_RUN_NOT_MIGRATED') ?? '',
			];
		}

		$mode = $settings['mode'] ?? null;
		$fieldsLeft = array_values(array_diff(
			array_column($fields, 'name'),
			array_keys((array)($settings['overrides'] ?? [])),
		));
		if ($mode === NodeModePolicy::MODE_TEST && $fieldsLeft !== [])
		{
			$warnings[] = [...self::warning('TEMPLATE_FIELDS_LEFT'), 'fields' => $fieldsLeft];
		}

		$pinValues = array_filter(
			(array)($settings['pin']['values'] ?? []),
			static fn(mixed $value): bool => !\CBPHelper::isEmptyValue($value),
		);
		if ($mode === NodeModePolicy::MODE_PIN && $pinValues !== [])
		{
			$warnings[] = self::warning('PIN_UNCHECKED');
		}

		return $warnings;
	}

	/** @return array{code: string, message: string} */
	private static function warning(string $code): array
	{
		return ['code' => $code, 'message' => Loc::getMessage('BIZPROC_TEST_RUN_WARNING_' . $code) ?? ''];
	}
}
