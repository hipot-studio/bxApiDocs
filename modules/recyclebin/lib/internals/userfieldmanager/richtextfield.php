<?php

declare(strict_types=1);

namespace Bitrix\Recyclebin\Internals\UserFieldManager;

use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\UI\UserField\RichText\File\Lifecycle;
use Closure;
use Throwable;

class RichTextField extends BaseField
{
	public const SNAPSHOT_KEY = 'RECYCLEBIN_RICH_TEXT';

	private const ERROR_UI_UNAVAILABLE = 'RECYCLEBIN_RTF_UI_UNAVAILABLE';
	private const ERROR_SNAPSHOT_INVALID = 'RECYCLEBIN_RTF_SNAPSHOT_INVALID';
	private const ERROR_FINALIZE_FAILED = 'RECYCLEBIN_RTF_RESTORE_FINALIZE_FAILED';

	public function __construct(
		array $userField,
		private readonly ?Closure $lifecycleFactory = null,
	)
	{
		parent::__construct($userField);
	}

	public function prepareSnapshot(mixed $value, string $targetValueIdentity): Result
	{
		$lifecycle = $this->getLifecycle();
		if ($lifecycle === null)
		{
			return $this->error(self::ERROR_UI_UNAVAILABLE);
		}

		$isMultiple = ($this->userField['MULTIPLE'] ?? 'N') === 'Y';
		$values = $isMultiple ? $value : [$value];
		if (
			$targetValueIdentity === ''
			|| !is_array($values)
			|| count(array_filter($values, 'is_string')) !== count($values)
		)
		{
			return $this->error(self::ERROR_SNAPSHOT_INVALID);
		}

		$data = [
			'version' => RichTextSnapshot::VERSION,
			'field' => [
				'id' => (int)($this->userField['ID'] ?? 0),
				'entityId' => (string)($this->userField['ENTITY_ID'] ?? ''),
				'fieldName' => (string)($this->userField['FIELD_NAME'] ?? ''),
				'multiple' => $isMultiple,
			],
			'values' => [],
		];
		$resolver = $this->fileIdsResolver($lifecycle);
		$createdFileIds = [];
		$cleanupValues = [];
		foreach (array_values($values) as $index => $sourceValue)
		{
			$result = $lifecycle->cloneValues(
				['sourceField' => $this->userField, 'targetField' => $this->userField],
				[$sourceValue],
				$targetValueIdentity . ':' . $index,
			);
			if (!$result instanceof Result || !$result->isSuccess())
			{
				$failure = (new Result())->setData([
					'createdFileIds' => $createdFileIds,
					'cleanupValues' => $cleanupValues,
				]);

				return $result instanceof Result
					? $failure->addErrors($result->getErrors())
					: $failure->addError(new Error('Rich text snapshot is invalid.', self::ERROR_SNAPSHOT_INVALID));
			}

			$cloneData = $result->getData();
			if (
				!isset($cloneData['values'], $cloneData['createdFileIds'])
				|| !is_array($cloneData['values'])
				|| count($cloneData['values']) !== 1
				|| !is_string($cloneData['values'][0])
				|| !is_array($cloneData['createdFileIds'])
			)
			{
				return $this->error(self::ERROR_SNAPSHOT_INVALID, $createdFileIds, $cleanupValues);
			}

			$bbcode = $cloneData['values'][0];
			$fileIds = $resolver($data['field'], $index, $bbcode);
			$data['values'][] = [
				'valueIndex' => $index,
				'bbcode' => $bbcode,
				'fileIds' => $fileIds,
			];
			$cleanupValues[] = $bbcode;
			array_push($createdFileIds, ...$cloneData['createdFileIds']);
		}

		$snapshot = RichTextSnapshot::fromArray($data, $resolver);
		$snapshotFileIds = $snapshot === null ? null : array_merge(...array_column($data['values'], 'fileIds'));
		if ($snapshot === null || $snapshotFileIds !== $createdFileIds)
		{
			return $this->error(self::ERROR_SNAPSHOT_INVALID, $createdFileIds, $cleanupValues);
		}

		return (new Result())->setData([
			'snapshot' => $snapshot,
			'value' => $snapshot->getValue(),
			self::SNAPSHOT_KEY => $snapshot->toArray(),
			'VALUE' => $snapshot->getValue(),
			'createdFileIds' => $createdFileIds,
			'cleanupValues' => $cleanupValues,
		]);
	}

	public function deleteCreatedFiles(array $values): Result
	{
		$lifecycle = $this->getLifecycle();

		return $lifecycle === null
			? $this->error(self::ERROR_UI_UNAVAILABLE)
			: $lifecycle->deleteValuesFiles($this->userField, $values);
	}

	public function prepareRestore(mixed $snapshotData, mixed $actualUserField): Result
	{
		$lifecycle = $this->getLifecycle();
		if ($lifecycle === null)
		{
			return $this->restoreError(self::ERROR_UI_UNAVAILABLE);
		}

		$snapshot = RichTextSnapshot::fromArray($snapshotData, $this->fileIdsResolver($lifecycle));
		if ($snapshot === null)
		{
			return $this->restoreError(self::ERROR_SNAPSHOT_INVALID);
		}

		$data = $snapshot->toArray();
		$fileIds = array_merge(...array_column($data['values'], 'fileIds'));
		if (!$this->matchesActualField($data['field'], $actualUserField))
		{
			return (new Result())->setData(['plan' => RichTextRestorePlan::skip($fileIds)]);
		}

		$prepared = $lifecycle->prepareRestoredValues(
			[
				'sourceField' => $this->snapshotField($data['field']),
				'targetField' => $actualUserField,
			],
			array_column($data['values'], 'bbcode'),
		);
		$preparedData = $prepared instanceof Result ? $prepared->getData() : [];
		if (
			!$prepared instanceof Result
			|| !$prepared->isSuccess()
			|| !$this->isPreparedRestoreValid($preparedData, $fileIds, count($data['values']))
		)
		{
			return $prepared instanceof Result && !$prepared->isSuccess()
				? (new Result())->addErrors($prepared->getErrors())
				: $this->restoreError(self::ERROR_SNAPSHOT_INVALID);
		}

		$value = $data['field']['multiple'] ? $preparedData['values'] : $preparedData['values'][0];

		return (new Result())->setData([
			'plan' => RichTextRestorePlan::restore($value, $preparedData['registeredFileIds']),
		]);
	}

	public function applyPreparedValue(RichTextRestorePlan $plan, array $storedField): ?array
	{
		if ($plan->action === RichTextRestorePlan::ACTION_SKIP)
		{
			return null;
		}

		unset($storedField[self::SNAPSHOT_KEY]);
		$storedField['VALUE'] = $plan->workingValue;

		return $storedField;
	}

	public function commitRestore(RichTextRestorePlan $plan): Result
	{
		if ($plan->cleanupFileIds === [])
		{
			return new Result();
		}

		return $this->deleteSnapshotFileIds($this->userField[self::SNAPSHOT_KEY] ?? null, $plan->cleanupFileIds);
	}

	public function rollbackRestore(RichTextRestorePlan $plan): Result
	{
		return new Result();
	}

	public function eraseSnapshot(mixed $snapshotData): Result
	{
		return $this->deleteSnapshotFileIds($snapshotData);
	}

	private function fileIdsResolver(object $lifecycle): Closure
	{
		return static function(array $field, int $index, string $bbcode) use ($lifecycle): ?array {
			$fieldData = [
				'ID' => $field['id'],
				'ENTITY_ID' => $field['entityId'],
				'FIELD_NAME' => $field['fieldName'],
				'MULTIPLE' => $field['multiple'] ? 'Y' : 'N',
			];
			$result = $lifecycle->createAuthorizedSavedValue(
				$fieldData,
				['ID' => 'recyclebin-snapshot', $field['fieldName'] => $bbcode],
				0,
			);
			$value = $result instanceof Result && $result->isSuccess()
				? ($result->getData()['value'] ?? null)
				: null;

			return is_object($value) && is_array($value->fileIds ?? null) ? $value->fileIds : null;
		};
	}

	private function snapshotField(array $field): array
	{
		return [
			'ID' => $field['id'] ?? null,
			'ENTITY_ID' => $field['entityId'] ?? null,
			'FIELD_NAME' => $field['fieldName'] ?? null,
			'MULTIPLE' => ($field['multiple'] ?? false) ? 'Y' : 'N',
		];
	}

	private function getLifecycle(): ?object
	{
		if ($this->lifecycleFactory !== null)
		{
			$lifecycle = ($this->lifecycleFactory)();

			return $this->supportsLifecycle($lifecycle) ? $lifecycle : null;
		}

		if (!Loader::includeModule('ui') || !class_exists(Lifecycle::class))
		{
			return null;
		}

		$lifecycle = new Lifecycle();

		return $this->supportsLifecycle($lifecycle) ? $lifecycle : null;
	}

	private function supportsLifecycle(mixed $lifecycle): bool
	{
		return is_callable([$lifecycle, 'cloneValues'])
			&& is_callable([$lifecycle, 'isFieldTrusted'])
			&& is_callable([$lifecycle, 'createAuthorizedSavedValue'])
			&& is_callable([$lifecycle, 'prepareRestoredValues'])
			&& is_callable([$lifecycle, 'deleteValuesFiles']);
	}

	private function matchesActualField(array $field, mixed $actual): bool
	{
		return is_array($actual)
			&& (int)($actual['ID'] ?? 0) === $field['id']
			&& (string)($actual['ENTITY_ID'] ?? '') === $field['entityId']
			&& (string)($actual['FIELD_NAME'] ?? '') === $field['fieldName']
			&& ($actual['USER_TYPE_ID'] ?? null) === 'rich_text'
			&& ($actual['MULTIPLE'] ?? null) === ($field['multiple'] ? 'Y' : 'N');
	}

	private function isPreparedRestoreValid(array $data, array $fileIds, int $valueCount): bool
	{
		if (
			!isset($data['values'], $data['registeredFileIds'], $data['missingFileIds'])
			|| !is_array($data['values'])
			|| !array_is_list($data['values'])
			|| count($data['values']) !== $valueCount
			|| count(array_filter($data['values'], 'is_string')) !== $valueCount
			|| !is_array($data['registeredFileIds'])
			|| !is_array($data['missingFileIds'])
			|| !array_is_list($data['registeredFileIds'])
			|| !array_is_list($data['missingFileIds'])
			|| count(array_filter($data['registeredFileIds'], 'is_int')) !== count($data['registeredFileIds'])
			|| count(array_filter($data['missingFileIds'], 'is_int')) !== count($data['missingFileIds'])
			|| count($data['registeredFileIds']) + count($data['missingFileIds']) !== count($fileIds)
		)
		{
			return false;
		}

		$registered = array_flip($data['registeredFileIds']);
		$missing = array_flip($data['missingFileIds']);
		$classified = array_merge($data['registeredFileIds'], $data['missingFileIds']);
		$expected = $fileIds;
		sort($classified);
		sort($expected);

		return $classified === $expected
			&& $data['registeredFileIds'] === array_values(array_filter($fileIds, fn(int $id): bool => isset($registered[$id])))
			&& $data['missingFileIds'] === array_values(array_filter($fileIds, fn(int $id): bool => isset($missing[$id])));
	}

	private function deleteSnapshotFileIds(mixed $snapshotData, ?array $fileIds = null): Result
	{
		try
		{
			$lifecycle = $this->getLifecycle();
			if ($lifecycle === null)
			{
				return $this->restoreError(self::ERROR_UI_UNAVAILABLE);
			}
			$snapshot = RichTextSnapshot::fromArray($snapshotData, $this->fileIdsResolver($lifecycle));
			if ($snapshot === null)
			{
				return $this->restoreError(self::ERROR_SNAPSHOT_INVALID);
			}
			$data = $snapshot->toArray();
			$fileIds ??= array_merge(...array_column($data['values'], 'fileIds'));
			$field = [
				'ID' => $data['field']['id'],
				'ENTITY_ID' => $data['field']['entityId'],
				'FIELD_NAME' => $data['field']['fieldName'],
			];

			return $lifecycle->deleteValuesFiles(
				$field,
				array_map(static fn(int $id): string => "[file id={$id}]", $fileIds),
			);
		}
		catch (Throwable)
		{
			return $this->restoreError(self::ERROR_FINALIZE_FAILED);
		}
	}

	private function restoreError(string $code): Result
	{
		return (new Result())->addError(new Error('Rich text restore operation failed.', $code));
	}

	private function error(string $code, array $createdFileIds = [], array $cleanupValues = []): Result
	{
		return (new Result())
			->setData([
				'createdFileIds' => $createdFileIds,
				'cleanupValues' => $cleanupValues,
			])
			->addError(new Error('Rich text snapshot operation failed.', $code))
		;
	}
}
