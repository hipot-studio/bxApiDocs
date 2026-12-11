<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile;

use Bitrix\Crm\Integration\UI\RichTextFile\Disk\AttachmentContext;
use Bitrix\Crm\Integration\UI\RichTextFile\Disk\Capability;
use Bitrix\Crm\Integration\UI\RichTextFile\Disk\Connector;
use Bitrix\Crm\Integration\UI\RichTextFile\Disk\DiskValueParser;
use Bitrix\Crm\Integration\UI\RichTextFile\Disk\UploadScope;
use Bitrix\Crm\Service\Factory;
use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\Uf\Integration\DiskUploaderController;
use Bitrix\Main\Loader;
use Bitrix\Main\UI\Extension;
use Bitrix\Main\Web\Json;
use Closure;
use Throwable;

final class FieldConfigurator
{
	public const ADDITIONAL_PARAMETER = 'richTextFileConfig';
	private const UPLOAD_SCOPE_LIFETIME = 86400;
	private readonly Closure $prepareFieldConfig;
	private readonly Closure $loadFrontend;
	private readonly Closure $loadSavedFileInfo;

	/** Preserve numeric file metadata through the legacy CRM AJAX response conversion. */
	public static function collectConfiguredFieldInfosJson(array $fields): string
	{
		$result = [];
		foreach ($fields as $field)
		{
			$fieldInfo = $field['data']['fieldInfo'] ?? null;
			if (
				!is_array($fieldInfo)
				|| ($fieldInfo['USER_TYPE_ID'] ?? null) !== 'rich_text'
				|| !is_array($fieldInfo['ADDITIONAL'][self::ADDITIONAL_PARAMETER] ?? null)
			)
			{
				continue;
			}

			$fieldName = (string)($fieldInfo['FIELD'] ?? $field['name'] ?? '');
			if ($fieldName !== '')
			{
				$result[$fieldName] = $fieldInfo;
			}
		}

		return Json::encode($result);
	}

	public function __construct(
		private readonly AccessResolver $accessResolver = new AccessResolver(),
		?Closure $prepareFieldConfig = null,
		?Closure $loadFrontend = null,
		private readonly Capability $capability = new Capability(),
		private readonly UploadScope $uploadScope = new UploadScope(),
		?Closure $loadSavedFileInfo = null,
	)
	{
		$this->prepareFieldConfig = $prepareFieldConfig ?? $this->produceFieldConfig(...);
		$this->loadFrontend = $loadFrontend
			?? static fn() => Extension::load('crm.integration.ui.rich-text-disk');
		$this->loadSavedFileInfo = $loadSavedFileInfo ?? $this->loadAuthorizedFileInfo(...);
	}

	public function configure(
		array $context,
		array $userFields,
		array $fieldInfos,
		array $savedValues,
	): array
	{
		$richTextFields = array_filter(
			$userFields,
			static fn(mixed $field): bool => is_array($field) && ($field['USER_TYPE_ID'] ?? null) === 'rich_text',
		);
		if ($richTextFields === [])
		{
			return $fieldInfos;
		}

		$access = $this->accessResolver->resolve($context, $richTextFields);
		if (!$access->isSuccess())
		{
			return $fieldInfos;
		}

		$data = $access->getData();
		$fieldIdentity = $data['fieldIdentity'] ?? null;
		$visibleFields = $data['visibleUserFields'] ?? null;
		$readOnly = $data['readOnly'] ?? null;
		if (!is_array($fieldIdentity) || !is_array($visibleFields) || !is_bool($readOnly))
		{
			return $fieldInfos;
		}

		$requiresFrontend = false;
		foreach ($visibleFields as $userField)
		{
			if (!is_array($userField) || ($userField['USER_TYPE_ID'] ?? null) !== 'rich_text')
			{
				continue;
			}

			$fieldName = (string)($userField['FIELD_NAME'] ?? '');
			$values = $this->normalizeValues($savedValues[$fieldName] ?? null);
			if ($fieldName === '' || $values === null || !isset($fieldInfos[$fieldName]))
			{
				continue;
			}

			$identity = $fieldIdentity;
			$identity['ufId'] = (int)($userField['ID'] ?? 0);
			$identity['fieldName'] = $fieldName;
			$identity['itemId'] = (int)($fieldIdentity['entityId'] ?? 0) ?: null;
			$userField['ENTITY_VALUE_ID'] = (string)($fieldIdentity['entityId'] ?? $fieldIdentity['formIdentity'] ?? '');
			try
			{
				$config = ($this->prepareFieldConfig)([
					'userField' => $userField,
					'fieldIdentity' => $identity,
					'savedValuesFromServer' => $values,
					'readOnly' => $readOnly,
					'userId' => (int)($context['userId'] ?? 0),
					'formIdentity' => (string)($context['formIdentity'] ?? ''),
				]);
			}
			catch (Throwable)
			{
				$this->protectSavedFileField($fieldInfos, $fieldName, $values);
				continue;
			}
			if (!is_array($config) || ($config['version'] ?? null) !== 1)
			{
				$this->protectSavedFileField($fieldInfos, $fieldName, $values);
				continue;
			}
			if (!in_array($config['mode'] ?? null, ['upload', 'maintenance'], true))
			{
				$this->protectSavedFileField($fieldInfos, $fieldName, $values);
				continue;
			}

			$configData = $this->prepareTransportData($config);
			if ($configData === null)
			{
				$this->protectSavedFileField($fieldInfos, $fieldName, $values);
				continue;
			}

			$additional = $fieldInfos[$fieldName]['data']['fieldInfo']['ADDITIONAL'] ?? [];
			if (!is_array($additional))
			{
				$additional = [];
			}
			$additional[self::ADDITIONAL_PARAMETER] = $configData;
			$fieldInfos[$fieldName]['data']['fieldInfo']['ADDITIONAL'] = $additional;
			$requiresFrontend = true;
		}
		if ($requiresFrontend)
		{
			($this->loadFrontend)();
		}

		return $fieldInfos;
	}

	public function configureForDetails(
		array $context,
		array $userFields,
		array $fieldInfos,
		?Factory $factory,
		string $formIdentity,
	): array
	{
		if (($context['entityId'] ?? 0) <= 0)
		{
			if ($factory === null || $formIdentity === '')
			{
				return $fieldInfos;
			}

			$item = $factory->createItem();
			if (isset($context['categoryId']))
			{
				$item->setCategoryId((int)$context['categoryId']);
			}
			$context['item'] = $item;
			$context['formIdentity'] = $formIdentity;
		}

		$savedValues = [];
		foreach ($userFields as $userField)
		{
			if (($userField['USER_TYPE_ID'] ?? null) !== 'rich_text')
			{
				continue;
			}

			$fieldName = (string)($userField['FIELD_NAME'] ?? '');
			if ($fieldName !== '')
			{
				$savedValues[$fieldName] = $userField['VALUE'] ?? '';
			}
		}

		return $this->configure($context, $userFields, $fieldInfos, $savedValues);
	}

	private function protectSavedFileField(array &$fieldInfos, string $fieldName, array $values): void
	{
		$parser = new DiskValueParser();
		foreach ($values as $value)
		{
			if ($parser->parse($value)->uniqueFileIds === [])
			{
				continue;
			}

			$additional = $fieldInfos[$fieldName]['data']['fieldInfo']['ADDITIONAL'] ?? [];
			if (!is_array($additional))
			{
				$additional = [];
			}
			$additional[self::ADDITIONAL_PARAMETER] = [
				'version' => 1,
				'mode' => 'unavailable',
				'presentations' => [['valueIndex' => 0, 'files' => []]],
			];
			$fieldInfos[$fieldName]['data']['fieldInfo']['ADDITIONAL'] = $additional;

			return;
		}
	}

	private function produceFieldConfig(array $request): ?array
	{
		$field = $request['userField'];
		$identity = $request['fieldIdentity'];
		$userId = $request['userId'];
		$ufId = (int)($field['ID'] ?? 0);
		$entityTypeId = (int)($identity['entityTypeId'] ?? 0);
		$itemId = $identity['itemId'] ?? null;
		$categoryId = $itemId === null ? ($identity['categoryId'] ?? null) : null;
		if ($ufId < 1 || $entityTypeId < 1 || $userId < 1)
		{
			return null;
		}

		$values = $request['savedValuesFromServer'];
		$parser = new DiskValueParser();
		$ids = [];
		$idsByValue = [];
		foreach ($values as $index => $value)
		{
			$parsed = $parser->parse($value);
			$idsByValue[$index] = [];
			foreach ($parsed->uniqueFileIds as $id)
			{
				if (!str_starts_with($id, 'n'))
				{
					$ids[$id] = true;
					$idsByValue[$index][] = $id;
				}
			}
		}

		$mode = $this->capability->resolveMode($ids !== [], $request['readOnly']);
		if ($mode === Capability::MODE_LEGACY)
		{
			return null;
		}

		$filesById = [];
		if ($ids !== [])
		{
			if ($itemId === null || !Loader::includeModule('disk'))
			{
				return null;
			}
			$filesById = ($this->loadSavedFileInfo)(
				array_keys($ids),
				$userId,
				$entityTypeId,
				$ufId,
				$itemId,
			);
			if (!is_array($filesById) || count($filesById) !== count($ids))
			{
				return null;
			}
		}
		$presentations = [];
		foreach ($idsByValue as $index => $valueIds)
		{
			$files = [];
			foreach ($valueIds as $id)
			{
				if (isset($filesById[$id]))
				{
					$files[] = $filesById[$id];
				}
			}
			$presentations[] = ['valueIndex' => $index, 'files' => $files];
		}

		$config = [
			'version' => 1,
			'mode' => $mode,
			'fieldIdentity' => [
				'entityTypeId' => $entityTypeId,
				'ufId' => $ufId,
				'fieldName' => $identity['fieldName'],
				'itemId' => $itemId,
			],
			'presentations' => $presentations,
			'maxFileCount' => 50,
			'fileSettings' => [
				'maxAllowedSize' => max(0, (int)($field['SETTINGS']['MAX_ALLOWED_SIZE'] ?? 0)),
				'extensions' => $field['SETTINGS']['EXTENSIONS'] ?? [],
			],
		];
		if ($mode === Capability::MODE_UPLOAD)
		{
			$config['proofFields'] = [
				'scope' => 'CRM_RTF_DISK_SCOPE',
				'proofs' => 'CRM_RTF_DISK_PROOFS',
			];
			$formIdentity = $request['formIdentity'];
			$nonce = $formIdentity !== ''
				? hash('sha256', $formIdentity)
				: bin2hex(random_bytes(32));
			$signature = $this->uploadScope->sign(
				$userId,
				$entityTypeId,
				$ufId,
				$itemId,
				$nonce,
				time() + self::UPLOAD_SCOPE_LIFETIME,
				$categoryId,
			);
			$config['uploader'] = [
				'controller' => 'ui.richTextDisk.uploader',
				'controllerOptions' => ['signedScope' => $signature],
			];
			$config['selection'] = [
				'action' => 'ui.controller.richTextDisk.selection.confirm',
				'signedScope' => $signature,
			];
		}

		return $config;
	}

	private function loadAuthorizedFileInfo(
		array $ids,
		int $userId,
		int $entityTypeId,
		int $ufId,
		int $itemId,
	): array
	{
		return Connector::withReadBatch(
			fn(): array => $this->loadAuthorizedFileInfoInBatch($ids, $userId, $entityTypeId, $ufId, $itemId),
		);
	}

	private function loadAuthorizedFileInfoInBatch(
		array $ids,
		int $userId,
		int $entityTypeId,
		int $ufId,
		int $itemId,
	): array
	{
		$authorizedIds = [];
		$requestedIds = array_fill_keys($ids, true);
		foreach (AttachedObject::getModelList([
			'with' => ['OBJECT'],
			'filter' => ['ID' => array_map('intval', $ids)],
		]) as $attached)
		{
			try
			{
				if (!$attached instanceof AttachedObject)
				{
					continue;
				}
				$id = (string)$attached->getId();
				if (!isset($requestedIds[$id]))
				{
					continue;
				}
				$context = AttachmentContext::fromOwnerParameters($attached->getOwnerParameters());
				if (
					$context !== null
					&& $context->matches($entityTypeId, $ufId)
					&& $attached->getModuleId() === 'crm'
					&& $attached->getEntityType() === \Bitrix\Crm\Integration\UI\RichTextFile\Disk\Connector::class
					&& (int)$attached->getEntityId() === $itemId
					&& !$attached->getVersionId()
					&& $attached->canRead($userId)
				)
				{
					$authorizedIds[] = $id;
				}
			}
			catch (Throwable)
			{
				continue;
			}
		}

		$files = [];
		foreach ($authorizedIds === [] ? [] : DiskUploaderController::getFileInfo($authorizedIds) as $file)
		{
			$id = (string)($file['serverFileId'] ?? '');
			if (in_array($id, $authorizedIds, true))
			{
				$files[$id] = $file;
			}
		}

		return $files;
	}

	private function normalizeValues(mixed $value): ?array
	{
		if ($value === null || $value === false)
		{
			return [''];
		}
		if (is_string($value))
		{
			return [$value];
		}
		if (!is_array($value))
		{
			return null;
		}

		$values = array_values($value);

		return count(array_filter($values, 'is_string')) === count($values) ? $values : null;
	}

	private function prepareTransportData(array $config): ?array
	{
		try
		{
			return $this->normalizeTransportValue($config);
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function normalizeTransportValue(mixed $value): mixed
	{
		if ($value instanceof \JsonSerializable)
		{
			return $this->normalizeTransportValue($value->jsonSerialize());
		}
		if (is_array($value))
		{
			foreach ($value as $key => $item)
			{
				$value[$key] = $this->normalizeTransportValue($item);
			}

			return $value;
		}
		if ($value !== null && !is_scalar($value))
		{
			throw new \UnexpectedValueException('Field config contains a non-serializable value.');
		}

		return $value;
	}
}
