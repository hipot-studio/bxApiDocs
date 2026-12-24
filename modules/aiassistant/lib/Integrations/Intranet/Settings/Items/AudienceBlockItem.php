<?php

namespace Bitrix\AiAssistant\Integrations\Intranet\Settings\Items;

use Bitrix\AI\Tuning\Item;
use Bitrix\AI\Tuning\OnSave;
use Bitrix\AI\Tuning\Type;
use Bitrix\AiAssistant\Integrations\HumanResources\DepartmentService;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\AiAssistant\RemoteMcp\Repository\FileRepository;
use Bitrix\AiAssistant\RemoteMcp\Repository\UserRepository;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Web\Json;

/**
 * Audience setting stored as either 'all' or a JSON list of {id, entityId} entries
 * with users and departments. The `managersType` / `managersEntities` keys of toArray()
 * are the contract of the shared frontend control, so every audience item speaks them.
 */
abstract class AudienceBlockItem extends Item
{
	private string $optionValue;

	public function __construct(
		private readonly UserRepository $userRepository,
		private readonly FileRepository $fileRepository,
		string $optionName,
		string $title,
	)
	{
		parent::__construct(
			$optionName,
			$title,
			Type::BLOCK,
			null,
		);

		$this->optionValue = Option::get('aiassistant', $optionName, RemoteMcpFeature::AUDIENCE_ALL);

		$this->setOnSave(new OnSave(
			fn() => Option::set(
				'aiassistant',
				$optionName,
				$this->optionValue,
			),
		));
	}

	public function setValue(mixed $value): void
	{
		if (!is_string($value))
		{
			return;
		}

		if ($value === RemoteMcpFeature::AUDIENCE_ALL)
		{
			$this->optionValue = RemoteMcpFeature::AUDIENCE_ALL;

			return;
		}

		try
		{
			$decoded = Json::decode($value);
		}
		catch (\Bitrix\Main\ArgumentException)
		{
			return;
		}

		if (!is_array($decoded))
		{
			return;
		}

		$entities = [];
		foreach ($decoded as $item)
		{
			if (!is_array($item) || !isset($item['id'], $item['entityId']))
			{
				continue;
			}

			$entityId = (string)$item['entityId'];
			$id = $item['id'];

			if ($entityId === 'user')
			{
				$intId = (int)$id;
				if ($intId > 0)
				{
					$entities[] = ['id' => $intId, 'entityId' => 'user'];
				}
			}
			elseif ($entityId === 'department')
			{
				$intId = (int)$id;
				if ($intId > 0)
				{
					$entities[] = ['id' => $intId, 'entityId' => 'department'];
				}
			}
		}

		if (empty($entities))
		{
			$this->optionValue = '[]';

			return;
		}

		$this->optionValue = Json::encode(array_values($entities));
	}

	public function getValue(): mixed
	{
		return $this->optionValue;
	}

	public function toArray(): array
	{
		$data = parent::toArray();

		$audience = $this->optionValue;
		$data['managersType'] = ($audience === RemoteMcpFeature::AUDIENCE_ALL)
			? RemoteMcpFeature::AUDIENCE_ALL
			: 'specific'
		;
		$data['managersEntities'] = [];

		if ($audience !== RemoteMcpFeature::AUDIENCE_ALL)
		{
			try
			{
				$entities = Json::decode($audience);
			}
			catch (\Bitrix\Main\ArgumentException)
			{
				$entities = [];
			}

			if (!empty($entities))
			{
				$data['managersEntities'] = $this->loadEntitiesData($entities);
			}
		}

		return $data;
	}

	private function loadEntitiesData(array $entities): array
	{
		$userIds = [];
		$departmentIds = [];

		foreach ($entities as $entity)
		{
			if (!is_array($entity) || !isset($entity['id'], $entity['entityId']))
			{
				continue;
			}

			if ($entity['entityId'] === 'user')
			{
				$userIds[] = (int)$entity['id'];
			}
			elseif ($entity['entityId'] === 'department')
			{
				$departmentIds[] = (int)$entity['id'];
			}
		}

		$result = [];

		if (!empty($userIds))
		{
			$result = array_merge($result, $this->loadUsersData($userIds));
		}

		if (!empty($departmentIds))
		{
			$result = array_merge($result, $this->loadDepartmentsData($departmentIds));
		}

		return $result;
	}

	private function loadUsersData(array $userIds): array
	{
		$rows = $this->userRepository->getUsersByIds($userIds);

		$fileIds = [];
		foreach ($rows as $row)
		{
			$photoId = (int)$row['PERSONAL_PHOTO'];
			if ($photoId > 0)
			{
				$fileIds[] = $photoId;
			}
		}

		$avatarMap = $this->fileRepository->getFileSourceMap($fileIds);

		$users = [];
		foreach ($rows as $row)
		{
			$photoId = (int)$row['PERSONAL_PHOTO'];
			$users[] = [
				'id' => (int)$row['ID'],
				'entityId' => 'user',
				'name' => trim($row['NAME'] . ' ' . $row['LAST_NAME']),
				'avatar' => $avatarMap[$photoId] ?? '',
			];
		}

		return $users;
	}

	private function loadDepartmentsData(array $departmentIds): array
	{
		$departments = [];
		$departmentService = ServiceLocator::getInstance()->get(DepartmentService::class);
		$departmentNames = $departmentService->getDepartmentNames($departmentIds);

		foreach ($departmentIds as $departmentId)
		{
			$name = $departmentNames[$departmentId] ?? null;
			if ($name !== null)
			{
				$departments[] = [
					'id' => $departmentId,
					'entityId' => 'department',
					'name' => $name,
				];
			}
		}

		return $departments;
	}
}
