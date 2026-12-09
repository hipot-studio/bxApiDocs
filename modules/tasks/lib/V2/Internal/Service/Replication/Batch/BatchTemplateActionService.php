<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Replication\Batch;

use Bitrix\Main\Localization\Loc;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\V2\Internal\Access\Service\TemplateAccessService;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Entity\UserCollection;
use Bitrix\Tasks\V2\Internal\Service\CacheService;
use Bitrix\Tasks\V2\Internal\Service\DeleteTemplateService;
use Bitrix\Tasks\V2\Internal\Service\Replication\Schedule\ScheduleProjectionService;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Delete\Config\DeleteConfig;
use Bitrix\Tasks\V2\Internal\Service\Template\Action\Update\Config\UpdateConfig;
use Bitrix\Tasks\V2\Internal\Service\Template\Author\AuthorAssignmentSubject;
use Bitrix\Tasks\V2\Internal\Service\UpdateTemplateService;
use Throwable;

/**
 * Batch member / move / delete над шаблонами (API-S7, P4.T2).
 *
 * Тонкая обёртка над существующими per-item операциями: смена участников/постановщика
 * и перенос в проект — через {@see UpdateTemplateService::update()}; удаление — через
 * {@see DeleteTemplateService::delete()}. Логику per-item сервисов не дублирует — только
 * цикл + пакетная проверка прав по каждому шаблону (AC-S-065) + агрегация результата.
 *
 * Изменения влияют только на будущие постановки; созданные экземпляры не трогаются
 * (AC-S-041). Удаление снимает шаблон и прекращает будущие постановки, экземпляры
 * остаются (AC-S-042). Раздел нового флоу создания не вводит (Q-5).
 */
class BatchTemplateActionService
{
	public const ACTION_CHANGE_RESPONSIBLE = 'changeResponsible';
	public const ACTION_CHANGE_ORIGINATOR = 'changeOriginator';
	public const ACTION_CHANGE_AUDITORS = 'changeAuditors';
	public const ACTION_CHANGE_ACCOMPLICES = 'changeAccomplices';
	public const ACTION_MOVE_TO_PROJECT = 'moveToProject';
	public const ACTION_DELETE = 'delete';

	public function __construct(
		private readonly UpdateTemplateService $updateTemplateService,
		private readonly DeleteTemplateService $deleteTemplateService,
		private readonly TemplateAccessService $templateAccessService,
		private readonly CacheService $cacheService,
	)
	{
	}

	/**
	 * @param int[] $templateIds
	 * @param array<string, mixed> $payload
	 * @return array<int, array{id:int, status:string, message?:string}>
	 */
	public function run(
		array $templateIds,
		string $action,
		array $payload,
		int $userId,
		?AuthorAssignmentSubject $authorSubject = null,
	): array
	{
		if (!$this->isSupported($action))
		{
			return array_map(
				static fn (int $id): array => [
					'id' => $id,
					'status' => 'error',
					'message' => (string)Loc::getMessage('TASKS_V2_REPLICATION_BATCH_UNSUPPORTED_ACTION'),
				],
				$this->normalizeIds($templateIds),
			);
		}

		$templateIds = $this->normalizeIds($templateIds);
		$entities = $this->buildUpdateEntities($templateIds, $action, $payload);

		// Rights come in one batch: a save check reads the stored members of a template, and a per-template
		// call would spend that read again for every row of the batch (AC-S-065).
		$allowed = $action === self::ACTION_DELETE
			? $this->templateAccessService->canRemoveBatch($userId, $templateIds)
			: $this->templateAccessService->canSaveBatch($userId, $entities)
		;

		$results = [];
		foreach ($templateIds as $templateId)
		{
			if (!($allowed[$templateId] ?? false))
			{
				$results[] = ['id' => $templateId, 'status' => 'denied'];

				continue;
			}

			$results[] = $action === self::ACTION_DELETE
				? $this->deleteOne($templateId, $userId)
				: $this->updateOne($entities[$templateId], $userId, $authorSubject)
			;
		}

		return $results;
	}

	/**
	 * @param int[] $templateIds
	 * @param array<string, mixed> $payload
	 * @return array<int, Entity\Template>
	 */
	private function buildUpdateEntities(array $templateIds, string $action, array $payload): array
	{
		if ($action === self::ACTION_DELETE)
		{
			return [];
		}

		$entities = [];
		foreach ($templateIds as $templateId)
		{
			$entities[$templateId] = $this->buildUpdateEntity($templateId, $action, $payload);
		}

		return $entities;
	}

	/**
	 * @return array{id:int, status:string, message?:string}
	 */
	private function deleteOne(int $templateId, int $userId): array
	{
		return $this->apply(
			$templateId,
			fn () => $this->deleteTemplateService->delete($templateId, new DeleteConfig(userId: $userId)),
		);
	}

	/**
	 * @return array{id:int, status:string, message?:string}
	 */
	private function updateOne(
		Entity\Template $entity,
		int $userId,
		?AuthorAssignmentSubject $authorSubject,
	): array
	{
		return $this->apply(
			(int)$entity->getId(),
			fn () => $this->updateTemplateService->update(
				$entity,
				new UpdateConfig(userId: $userId, authorSubject: $authorSubject),
			),
		);
	}

	/**
	 * @return array{id:int, status:string, message?:string}
	 */
	private function apply(int $templateId, callable $operation): array
	{
		try
		{
			$operation();

			$this->cacheService->clearByTagMulti(ScheduleProjectionService::CACHE_TAG_PREFIX, [$templateId]);

			return ['id' => $templateId, 'status' => 'ok'];
		}
		catch (Throwable $e)
		{
			LogFacade::logThrowable($e);

			return [
				'id' => $templateId,
				'status' => 'error',
				'message' => (string)Loc::getMessage('TASKS_V2_REPLICATION_BATCH_UPDATE_ERROR'),
			];
		}
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function buildUpdateEntity(int $templateId, string $action, array $payload): Entity\Template
	{
		return Entity\Template::mapFromArray([
			'id' => $templateId,
			...$this->buildUpdateProps($action, $payload),
		]);
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function buildUpdateProps(string $action, array $payload): array
	{
		return match ($action)
		{
			self::ACTION_CHANGE_RESPONSIBLE => [
				'responsibleCollection' => UserCollection::mapFromIds($this->userIds($payload)),
			],
			self::ACTION_CHANGE_ORIGINATOR => [
				'creator' => new Entity\User(id: (int)($payload['userId'] ?? 0)),
			],
			self::ACTION_CHANGE_AUDITORS => [
				'auditors' => UserCollection::mapFromIds($this->userIds($payload)),
			],
			self::ACTION_CHANGE_ACCOMPLICES => [
				'accomplices' => UserCollection::mapFromIds($this->userIds($payload)),
			],
			self::ACTION_MOVE_TO_PROJECT => [
				'group' => new Entity\Group(id: (int)($payload['groupId'] ?? 0)),
			],
			default => [],
		};
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return int[]
	 */
	private function userIds(array $payload): array
	{
		$ids = $payload['userIds'] ?? ($payload['userId'] ?? []);
		if (!is_array($ids))
		{
			$ids = [$ids];
		}

		return array_values(array_filter(array_map('intval', $ids)));
	}

	private function isSupported(string $action): bool
	{
		return in_array($action, [
			self::ACTION_CHANGE_RESPONSIBLE,
			self::ACTION_CHANGE_ORIGINATOR,
			self::ACTION_CHANGE_AUDITORS,
			self::ACTION_CHANGE_ACCOMPLICES,
			self::ACTION_MOVE_TO_PROJECT,
			self::ACTION_DELETE,
		], true);
	}

	/**
	 * @param int[] $templateIds
	 * @return int[]
	 */
	private function normalizeIds(array $templateIds): array
	{
		return array_values(array_filter(array_unique(array_map('intval', $templateIds))));
	}
}
