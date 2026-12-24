<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\TestRun;

use Bitrix\Bizproc\Internal\Service\TestRun\FieldLiteralConverter;
use Bitrix\Bizproc\Internal\Service\TestRun\NodeDecisionBuilder;
use Bitrix\Bizproc\Internal\Service\TestRun\SafetyPolicy;
use Bitrix\Bizproc\Public\Provider\TestRun\NodeSettingsProvider;
use Bitrix\Bizproc\Public\Service\TestRun\Dto\NodeSettingsForm;
use Bitrix\Bizproc\Public\Service\TestRun\ErrorCode;
use Bitrix\Bizproc\Public\Service\TestRun\SavedRunStorage;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Command\AbstractCommand;
use Bitrix\Main\Result;

final class SaveNodeSettingsCommand extends AbstractCommand
{
	/**
	 * @param array{
	 *     mode: string,
	 *     targets?: array<string, mixed>,
	 *     pin?: array{values?: array, portId?: ?string},
	 * }|null $settings
	 */
	public function __construct(
		public readonly int $userId,
		public readonly int $templateId,
		public readonly string $blockId,
		public readonly ?string $activityName,
		public readonly int $draftId,
		public readonly int $draftRevision,
		public readonly int $expectedSettingsRevision,
		public readonly ?array $settings,
	)
	{
	}

	protected function execute(): Result
	{
		$provider = new NodeSettingsProvider();
		$form = $provider->getForm($this->userId, $this->templateId, $this->blockId, $this->activityName);
		if ($form === null)
		{
			return (new Result())->addError(ErrorCode::InvalidValues->createError());
		}

		if ($form->draftId !== $this->draftId || $form->draftRevision !== $this->draftRevision)
		{
			return (new Result())->addError(ErrorCode::DraftChanged->createError());
		}

		$settings = $this->settings === null ? null : $this->normalize($this->settings, $form);
		if ($this->settings !== null && $settings === null)
		{
			return (new Result())->addError(ErrorCode::InvalidValues->createError());
		}

		if (($settings['mode'] ?? null) === NodeDecisionBuilder::MODE_PIN)
		{
			$valuesResult = $this->convertPinValues($settings['pin']['values'], $form, $provider);
			if (!$valuesResult->isSuccess())
			{
				return $valuesResult;
			}

			$settings['pin']['values'] = $valuesResult->getData()['values'];
		}

		$saveResult = (new SavedRunStorage())->saveNodeSettings(
			$this->userId,
			$this->templateId,
			$form->activityPath,
			$this->expectedSettingsRevision,
			$form->activityType,
			$form->schema,
			$settings,
		);
		if (!$saveResult->isSuccess())
		{
			return $saveResult;
		}

		$pinnedPaths = $provider->findPinnedActivityPaths($this->userId, $this->templateId);

		return (new Result())->setData([
			'form' => $provider->getForm($this->userId, $this->templateId, $this->blockId, $this->activityName),
			...($pinnedPaths === null ? [] : ['settingsPinnedActivities' => $pinnedPaths]),
		]);
	}

	private function normalize(array $settings, NodeSettingsForm $form): ?array
	{
		$targets = [];
		foreach ($form->targets as $target)
		{
			$targets[$target['id']] = [
				'source' => $target['source'],
				'emptyValue' => $target['defaultValue'],
				'valueType' => $target['valueType'],
			];
		}

		$hasPin = array_key_exists('pin', $settings);
		$pin = $settings['pin'] ?? null;
		unset($settings['pin']);
		if (!(new SafetyPolicy())->isValidSettingsOf($settings, $form->allowedModes, $targets))
		{
			return null;
		}

		$normalized = ['mode' => $settings['mode'], 'targets' => $settings['targets'] ?? []];
		if ($settings['mode'] !== NodeDecisionBuilder::MODE_PIN)
		{
			return $hasPin ? null : $normalized;
		}

		$pin = $this->normalizePin($pin, $form);

		return $pin === null ? null : [...$normalized, 'pin' => $pin];
	}

	/** @return array{values: array, portId: ?string}|null */
	private function normalizePin(mixed $pin, NodeSettingsForm $form): ?array
	{
		$values = $pin['values'] ?? [];
		if (
			!is_array($pin)
			|| array_diff(array_keys($pin), ['values', 'portId']) !== []
			|| !is_array($values)
			|| array_diff(array_map('strval', array_keys($values)), array_column($form->outputs, 'Id')) !== []
		)
		{
			return null;
		}

		try
		{
			$port = (new NodeDecisionBuilder())->chosenPortOf($form->ports, $pin['portId'] ?? null);
		}
		catch (ArgumentException)
		{
			return null;
		}

		return ['values' => $values, 'portId' => $port['id'] ?? null];
	}

	private function convertPinValues(array $values, NodeSettingsForm $form, NodeSettingsProvider $provider): Result
	{
		$documentType = $provider->documentTypeOf($this->templateId);
		if ($documentType === null)
		{
			return (new Result())->addError(ErrorCode::InvalidValues->createError());
		}

		return (new FieldLiteralConverter())->convert($documentType, array_column($form->outputs, null, 'Id'), $values);
	}
}
