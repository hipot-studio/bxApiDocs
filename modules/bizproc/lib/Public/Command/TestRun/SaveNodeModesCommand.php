<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\TestRun;

use Bitrix\Bizproc\Internal\Service\TestRun\Dto\ActivityDecision;
use Bitrix\Bizproc\Internal\Service\TestRun\NodeSettingsFormat;
use Bitrix\Bizproc\Internal\Service\TestRun\NodeSettingsValidator;
use Bitrix\Bizproc\Public\Provider\TestRun\NodeModesProvider;
use Bitrix\Bizproc\Public\Provider\TestRun\NodeSettingsProvider;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\NodeModesDraft;
use Bitrix\Bizproc\Public\Service\TestRun\ErrorCode;
use Bitrix\Bizproc\Public\Service\TestRun\SavedRunStorage;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;

/**
 * Saves the modes chosen in the window for several nodes at once: all of them or none.
 */
final class SaveNodeModesCommand extends AbstractCommand
{
	/**
	 * @param list<array{
	 *     activityPath: list<string>,
	 *     expectedSettingsRevision: int,
	 *     settings: array{mode: string, overrides?: array, pin?: array{values?: array, portId?: ?string}}|null,
	 * }> $items null settings remove the choice of the node
	 * @param NodeModesDraft|null $draft the draft the caller has already read, {@see NodeModesProvider::findDraft()}
	 * @param \Closure|null $expressionReaderOf for the rows of the answer, {@see NodeModesProvider::__construct()}
	 */
	public function __construct(
		public readonly int $userId,
		public readonly int $templateId,
		public readonly int $draftId,
		public readonly int $draftRevision,
		public readonly array $items,
		public readonly ?NodeModesDraft $draft = null,
		private readonly ?\Closure $expressionReaderOf = null,
	)
	{
	}

	protected function execute(): Result
	{
		$provider = new NodeModesProvider(expressionReaderOf: $this->expressionReaderOf);
		$draft = $this->draft ?? $provider->findDraft($this->templateId);
		if ($draft === null || $draft->templateId !== $this->templateId)
		{
			return (new Result())->addError(ErrorCode::DraftNotFound->createError());
		}

		if ($draft->draftId !== $this->draftId || $draft->revision !== $this->draftRevision)
		{
			return (new Result())->addError(ErrorCode::DraftChanged->createError());
		}

		if (!array_is_list($this->items) || in_array(false, array_map(self::isWellFormed(...), $this->items), true))
		{
			return (new Result())->addError(ErrorCode::InvalidValues->createError());
		}

		$nodes = $draft->getNodes();
		$provider->prefetchUsersOf($draft);
		$validator = new NodeSettingsValidator();
		$pinEnabled = NodeSettingsProvider::isPinEnabled();
		$changes = [];
		$invalidItems = [];
		foreach ($this->items as $item)
		{
			$path = $item['activityPath'];
			$entry = $nodes[ActivityDecision::key($path)] ?? null;
			$checked = $entry === null
				? null
				: $validator->validate(
					$entry['node'],
					$entry['description'],
					$item['settings'],
					$draft->getDocumentType(),
					$pinEnabled,
					$this->userId,
				)
			;
			if ($checked === null || !$checked->isSuccess())
			{
				$error = $checked?->getErrors()[0];
				$fields = $error?->getCustomData()['fields'] ?? null;
				$invalidItems[] = [
					'activityPath' => $path,
					'code' => (string)($error?->getCode() ?? NodeSettingsValidator::ERROR_MODE_UNAVAILABLE),
					...($fields === null ? [] : ['fields' => $fields]),
				];

				continue;
			}

			$type = (string)($entry['node']['Type'] ?? '');
			$changes[] = [
				'path' => $path,
				'type' => $type,
				'schema' => NodeSettingsFormat::schemaOf($type),
				'settings' => $checked->getData()['settings'],
				'expectedRevision' => $item['expectedSettingsRevision'],
			];
		}

		if ($invalidItems !== [])
		{
			return (new Result())->addError(ErrorCode::InvalidValues->createError(['items' => $invalidItems]));
		}

		$saved = (new SavedRunStorage())->saveNodeSettingsBatch($this->userId, $this->templateId, $changes);
		if (!$saved->isSuccess())
		{
			return $saved;
		}

		$pinnedPaths = (new NodeSettingsProvider())
			->findPinnedActivityPaths($this->userId, $this->templateId, $draft)
		;

		return (new Result())->setData([
			'rows' => $provider->getRowsOfDraft($this->userId, $draft)['rows'],
			...($pinnedPaths === null ? [] : ['settingsPinnedActivities' => $pinnedPaths]),
		]);
	}

	private static function isWellFormed(mixed $item): bool
	{
		$path = $item['activityPath'] ?? null;

		return is_array($path)
			&& $path !== []
			&& array_is_list($path)
			&& array_filter($path, static fn(mixed $name): bool => !is_string($name) || $name === '') === []
			&& is_int($item['expectedSettingsRevision'] ?? null)
			&& array_key_exists('settings', $item)
			&& ($item['settings'] === null || is_array($item['settings']))
		;
	}
}
