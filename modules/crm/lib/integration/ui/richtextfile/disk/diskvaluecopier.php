<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Factory;
use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\File;
use Bitrix\Main\Loader;
use RuntimeException;
use Throwable;

final class DiskValueCopier
{
	/** @param array<string, array{name: string, id: int}> $sourceFieldsByTarget */
	public function prepare(
		Item $source,
		Item $target,
		Factory $factory,
		int $userId,
		array $sourceFieldsByTarget = [],
	): DiskCopyPlan
	{
		return Connector::withReadBatch(
			fn(): DiskCopyPlan => $this->prepareCopy($source, $target, $factory, $userId, $sourceFieldsByTarget),
		);
	}

	private function prepareCopy(
		Item $source,
		Item $target,
		Factory $factory,
		int $userId,
		array $sourceFieldsByTarget,
	): DiskCopyPlan
	{
		$entityTypeId = $target->getEntityTypeId();
		if (!$this->hasRichTextDiskMarkup($target, $factory))
		{
			return new DiskCopyPlan($userId, $entityTypeId, [], []);
		}
		if ($source->getId() < 1 || $userId < 0 || !Loader::includeModule('disk'))
		{
			throw new RuntimeException('CRM Disk copy requires an existing source and an identified actor.');
		}

		$folder = null;
		$created = [];
		$fields = [];
		try
		{
			foreach ($factory->getUserFields() as $definition)
			{
				$fieldName = $definition['FIELD_NAME'] ?? null;
				$ufId = (int)($definition['ID'] ?? 0);
				if (
					($definition['USER_TYPE_ID'] ?? null) !== 'rich_text'
					|| !is_string($fieldName)
					|| !$target->hasField($fieldName)
					|| $ufId < 1
				)
				{
					continue;
				}

				$raw = $target->get($fieldName);
				if ($sourceFieldsByTarget !== [] && !isset($sourceFieldsByTarget[$fieldName]))
				{
					continue;
				}
				$sourceField = $sourceFieldsByTarget[$fieldName] ?? ['name' => $fieldName, 'id' => $ufId];
				$sourceName = $sourceField['name'];
				if (!$source->hasField($sourceName) || $sourceField['id'] < 1)
				{
					continue;
				}
				$sourceIds = [];
				$sourceRaw = $source->get($sourceName);
				foreach ((is_array($sourceRaw) ? $sourceRaw : [$sourceRaw]) as $sourceValue)
				{
					if (is_string($sourceValue))
					{
						$sourceIds += array_fill_keys(DiskValueParser::parseCached($sourceValue)->uniqueFileIds, true);
					}
				}
				$values = is_array($raw) ? array_values($raw) : [$raw];
				$attachments = [];
				$requestedIds = [];
				foreach ($values as $value)
				{
					if (!is_string($value))
					{
						continue;
					}
					foreach (DiskValueParser::parseCached($value)->uniqueFileIds as $id)
					{
						if (isset($sourceIds[$id]) && preg_match('/^[1-9][0-9]*$/D', $id) === 1)
						{
							$requestedIds[$id] = (int)$id;
						}
					}
				}
				foreach (array_chunk(array_values($requestedIds), 500) as $chunk)
				{
					foreach (AttachedObject::loadBatchById($chunk, ['OBJECT']) as $attachment)
					{
						$attachments[(int)$attachment->getId()] = $attachment;
					}
				}
				$map = [];
				$activeIds = [];
				$rewritten = [];
				$hasNodes = false;
				foreach ($values as $value)
				{
					if (!is_string($value) || stripos($value, '[disk') === false)
					{
						$rewritten[] = is_string($value) ? $value : '';

						continue;
					}
					$parsed = DiskValueParser::parseCached($value);
					$hasNodes = $hasNodes || $parsed->nodes !== [];
					foreach ($parsed->uniqueFileIds as $id)
					{
						if (isset($map[$id]) || !isset($sourceIds[$id]) || preg_match('/^[1-9][0-9]*$/D', $id) !== 1)
						{
							continue;
						}
						$attached = $attachments[(int)$id] ?? null;
						if (!$this->canCopy(
							$attached, $source->getEntityTypeId(), $sourceField['id'], (int)$source->getId(), $userId,
						))
						{
							continue;
						}
						$folder ??= (new PrivateStorage())->getOrCreateMonthFolder();
						if ($folder === null)
						{
							throw new RuntimeException('CRM Disk copy storage is unavailable.');
						}
						$copy = $attached->getObject()->copyTo($folder, $userId, true);
						if (!$copy instanceof File)
						{
							throw new RuntimeException('Could not copy CRM Disk content.');
						}
						$created[] = (int)$copy->getId();
						$map[$id] = 'n' . $copy->getId();
						$activeIds[$map[$id]] = true;
					}
					$rewritten[] = $this->rewrite($parsed, $map);
				}

				if ($hasNodes)
				{
					$target->set($fieldName, $definition['MULTIPLE'] === 'Y' ? $rewritten : $rewritten[0]);
					if ($map !== [])
					{
						$fields[$ufId] = ['values' => $rewritten, 'objectIds' => array_keys($activeIds)];
					}
				}
			}

			return new DiskCopyPlan($userId, $entityTypeId, $fields, $created);
		}
		catch (Throwable $exception)
		{
			(new DiskCopyPlan($userId, $entityTypeId, [], $created))->cleanup();
			throw $exception;
		}
	}

	private function hasRichTextDiskMarkup(Item $target, Factory $factory): bool
	{
		foreach ($factory->getUserFields() as $definition)
		{
			$name = $definition['FIELD_NAME'] ?? null;
			if (($definition['USER_TYPE_ID'] ?? null) !== 'rich_text' || !is_string($name) || !$target->hasField($name))
			{
				continue;
			}
			$raw = $target->get($name);
			$values = is_array($raw) ? $raw : [$raw];
			foreach ($values as $value)
			{
				if (is_string($value) && stripos($value, '[disk') !== false)
				{
					return true;
				}
			}
		}

		return false;
	}

	private function canCopy(
		mixed $attached,
		int $entityTypeId,
		int $ufId,
		int $sourceId,
		int $userId,
	): bool
	{
		$context = $attached instanceof AttachedObject
			? AttachmentContext::fromOwnerParameters($attached->getOwnerParameters())
			: null;
		if (!($attached instanceof AttachedObject
			&& $attached->getModuleId() === 'crm'
			&& $attached->getEntityType() === Connector::class
			&& (int)$attached->getEntityId() === $sourceId
			&& $context?->matches($entityTypeId, $ufId)
			&& $attached->getObject() instanceof File
			&& (!$attached->getObject()->isDeleted() || $context->origin === 'selected')))
		{
			return false;
		}
		try
		{
			return $userId === 0 || ($attached->canRead($userId) && $attached->canDownload($userId));
		}
		catch (Throwable)
		{
			return false;
		}
	}

	private function rewrite(DiskValueParseResult $parsed, array $map): string
	{
		$output = '';
		$offset = 0;
		foreach ($parsed->nodes as $node)
		{
			$output .= substr($parsed->value, $offset, $node->offset - $offset);
			if (isset($map[$node->fileId]))
			{
				[$idOffset, $idLength] = $node->getFileIdRange();
				$output .= substr($parsed->value, $node->offset, $idOffset - $node->offset);
				$output .= $map[$node->fileId];
				$output .= substr($parsed->value, $idOffset + $idLength, $node->offset + $node->length - $idOffset - $idLength);
			}
			elseif (str_starts_with($node->fileId, 'n'))
			{
				$output .= substr($parsed->value, $node->offset, $node->length);
			}
			$offset = $node->offset + $node->length;
		}

		return $output . substr($parsed->value, $offset);
	}
}
