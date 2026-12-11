<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\Template;

use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Request\ListRequest;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\SelectStructure;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\DiskFileDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\DiskFileDtoMapper;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template\CheckListItemDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\UserDto;
use Bitrix\Tasks\V2\Internal\Entity\Attachment;
use Bitrix\Tasks\V2\Internal\Entity\AttachmentCollection;
use Bitrix\Tasks\V2\Internal\Entity\CheckList;
use Bitrix\Tasks\V2\Internal\Entity\CheckList\CheckListItem;
use Bitrix\Tasks\V2\Internal\Entity\UserCollection;
use Bitrix\Tasks\V2\Internal\Integration\Disk\Entity\DiskFile;
use Bitrix\Tasks\V2\Internal\Integration\Disk\Entity\DiskFileCollection;

class CheckListItemDtoMapper
{
	private readonly DiskFileDtoMapper $diskFileDtoMapper;

	public function __construct(?DiskFileDtoMapper $diskFileDtoMapper = null)
	{
		$this->diskFileDtoMapper = $diskFileDtoMapper ?? new DiskFileDtoMapper();
	}

	public function mapToDtoCollection(
		CheckList $checkList,
		?Request $request = null,
		?DiskFileCollection $files = null,
	): DtoCollection
	{
		$collection = new DtoCollection(CheckListItemDto::class);
		$filesById = $this->indexFiles($files);
		$attachmentRequest = $this->buildAttachmentRequest($request);

		/** @var CheckListItem $item */
		foreach ($checkList as $item)
		{
			$collection->add($this->mapItemToDto($item, $request, $filesById, $attachmentRequest));
		}

		return $collection;
	}

	public function mapToDto(
		CheckListItem $item,
		?Request $request = null,
		?DiskFileCollection $files = null,
	): CheckListItemDto
	{
		return $this->mapItemToDto(
			$item,
			$request,
			$this->indexFiles($files),
			$this->buildAttachmentRequest($request),
		);
	}

	/**
	 * @param array<int, DiskFile> $filesById
	 */
	private function mapItemToDto(
		CheckListItem $item,
		?Request $request,
		array $filesById,
		?ListRequest $attachmentRequest,
	): CheckListItemDto
	{
		$dto = new CheckListItemDto();
		$select = $this->getSelectedFields($request);

		if ($this->isSelected($select, 'id'))
		{
			$dto->id = $item->id;
		}

		if ($this->isSelected($select, 'parentId'))
		{
			$dto->parentId = $item->parentId !== 0 ? $item->parentId : null;
		}

		if ($this->isSelected($select, 'sortIndex'))
		{
			$dto->sortIndex = $item->sortIndex;
		}

		if ($this->isSelected($select, 'title'))
		{
			$dto->title = $item->title;
		}

		if ($this->isSelected($select, 'isComplete'))
		{
			$dto->isComplete = $item->isComplete;
		}

		if ($this->isSelected($select, 'isImportant'))
		{
			$dto->isImportant = $item->isImportant;
		}

		if ($this->isSelected($select, 'creatorId'))
		{
			$dto->creatorId = $item->creator?->id;
		}

		if ($this->isSelected($select, 'toggledById'))
		{
			$dto->toggledById = $item->toggledBy?->id;
		}

		if ($this->isSelected($select, 'toggledDate'))
		{
			$dto->toggledDate = $item->toggledDate;
		}

		if ($this->isSelected($select, 'accomplices'))
		{
			$dto->accomplices = $this->mapUsers(
				$item->accomplices,
				$this->buildNestedRequest($request, 'accomplices', UserDto::class),
			);
		}

		if ($this->isSelected($select, 'auditors'))
		{
			$dto->auditors = $this->mapUsers(
				$item->auditors,
				$this->buildNestedRequest($request, 'auditors', UserDto::class),
			);
		}

		if ($this->isSelected($select, 'attachments'))
		{
			$dto->attachments = $this->mapAttachments($item->attachments, $filesById, $attachmentRequest);
		}

		if ($this->isSelected($select, 'collapsed'))
		{
			$dto->collapsed = $item->collapsed;
		}

		return $dto;
	}

	public function mapToEntity(CheckListItemDto $dto): CheckListItem
	{
		$fields = $dto->toArray(true);

		return new CheckListItem(
			id: $fields['id'] ?? null,
			title: $fields['title'] ?? null,
			isComplete: $fields['isComplete'] ?? null,
			isImportant: $fields['isImportant'] ?? null,
			parentId: array_key_exists('parentId', $fields) ? ($fields['parentId'] ?? 0) : null,
			sortIndex: $fields['sortIndex'] ?? null,
			accomplices: $this->mapToUserCollection($fields, 'accomplices'),
			auditors: $this->mapToUserCollection($fields, 'auditors'),
		);
	}

	private function mapToUserCollection(array $fields, string $field): ?UserCollection
	{
		if (!array_key_exists($field, $fields) || $fields[$field] === null)
		{
			return null;
		}

		$users = $fields[$field];
		if ($users instanceof DtoCollection)
		{
			$users = $users->toArray();
		}

		return UserCollection::mapFromArray($users);
	}

	private function mapUsers(?UserCollection $users, ?Request $request = null): DtoCollection
	{
		$collection = new DtoCollection(UserDto::class);

		foreach ($users ?? [] as $user)
		{
			$userDto = UserDto::fromEntity($user, $request);

			if ($userDto !== null)
			{
				$collection->add($userDto);
			}
		}

		return $collection;
	}

	/**
	 * @param array<int, DiskFile> $filesById
	 */
	private function mapAttachments(
		?AttachmentCollection $attachments,
		array $filesById,
		?Request $attachmentRequest,
	): DtoCollection
	{
		$collection = new DtoCollection(DiskFileDto::class);

		/** @var Attachment $attachment */
		foreach ($attachments ?? [] as $attachment)
		{
			$file = $filesById[(int)$attachment->id] ?? new DiskFile(
				id: $attachment->id,
				customData: [
					'objectId' => is_numeric($attachment->fileId) ? (int)$attachment->fileId : null,
				],
			);

			$collection->add($this->diskFileDtoMapper->mapToDto($file, $attachmentRequest));
		}

		return $collection;
	}

	/**
	 * @return array<int, DiskFile>
	 */
	private function indexFiles(?DiskFileCollection $files): array
	{
		$filesById = [];
		foreach ($files ?? [] as $file)
		{
			if (is_numeric($file->id))
			{
				$filesById[(int)$file->id] = $file;
			}
		}

		return $filesById;
	}

	private function buildAttachmentRequest(?Request $request): ?ListRequest
	{
		return $this->buildNestedRequest($request, 'attachments', DiskFileDto::class);
	}

	private function buildNestedRequest(?Request $request, string $field, string $dtoClass): ?ListRequest
	{
		$select = $request?->select;
		if (!$select instanceof SelectStructure)
		{
			return null;
		}

		$structured = $select->getStructuredList();
		$nestedFields = $structured[$field] ?? null;
		if (!is_array($nestedFields) || $nestedFields === [])
		{
			return null;
		}

		$nestedRequest = new ListRequest($dtoClass, ['scope' => null]);
		$nestedRequest->select = SelectStructure::create(
			array_values($nestedFields),
			$dtoClass,
			$nestedRequest,
		);

		return $nestedRequest;
	}

	/**
	 * The collections of an item are not storage relations, so the flat select list does not contain them. Each
	 * collection lives in the structured select under its own key.
	 *
	 * @return string[]
	 */
	private function getSelectedFields(?Request $request): array
	{
		$select = $request?->select;
		if (!$select instanceof SelectStructure)
		{
			return [];
		}

		$fields = [];
		foreach ($select->getStructuredList() as $field => $value)
		{
			$name = is_string($field) ? $field : $value;
			if (is_string($name))
			{
				$fields[] = $name;
			}
		}

		return $fields;
	}

	private function isSelected(array $select, string $field): bool
	{
		return $select === [] || in_array($field, $select, true);
	}

	public function isFieldSelected(?Request $request, string $field): bool
	{
		return $this->isSelected($this->getSelectedFields($request), $field);
	}
}
