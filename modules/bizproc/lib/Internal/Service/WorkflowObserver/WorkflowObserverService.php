<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\WorkflowObserver;

use Bitrix\Bizproc\Api\Request\WorkflowAccessService\CanEditObserversRequest;
use Bitrix\Bizproc\Api\Service\WorkflowAccessService;
use Bitrix\Bizproc\Error;
use Bitrix\Bizproc\Internal\Config\WorkflowObserversFeature;
use Bitrix\Bizproc\Public\Command\WorkflowObserver\WorkflowObserversResult;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

/**
 * The changing operations of the observers of a process (ADR § 3): the checks in the order of the BRIEF, the
 * resolution of the codes and the writing through the storage. The storage and the right are taken from the
 * service locator by their keys.
 *
 * @internal
 */
final class WorkflowObserverService
{
	public const ACCESS_SERVICE_ID = 'bizproc.workflow.observer.access';

	private const MESSAGE_PREFIX = 'BIZPROC_WORKFLOW_OBSERVER_ERROR_';

	private readonly ObserverStorage $storage;
	private readonly WorkflowAccessService $accessService;

	public function __construct()
	{
		$serviceLocator = ServiceLocator::getInstance();
		$this->storage = $serviceLocator->get(ObserverStorage::SERVICE_ID);
		$this->accessService = $serviceLocator->get(self::ACCESS_SERVICE_ID);
	}

	/**
	 * Makes the users of the codes observers; the users already observing are kept as they are.
	 *
	 * @param list<mixed> $codes
	 * @param int $userId the acting user, the author of the new rows out of the system mode
	 * @param bool $asSystem the right is not checked and the rows are written with no author
	 */
	public function add(string $workflowId, array $codes, int $userId, bool $asSystem): WorkflowObserversResult
	{
		$process = $this->checkRequest($workflowId, $userId, $asSystem);
		if ($process instanceof WorkflowObserversResult)
		{
			return $process;
		}

		$resolution = $this->resolveCodes($codes, $process);
		if ($resolution instanceof WorkflowObserversResult)
		{
			return $resolution;
		}

		$observerIds = $this->storage->getUserIds($workflowId);
		$userIds = $this->filterResolution($resolution, $observerIds);
		if ($userIds instanceof WorkflowObserversResult)
		{
			return $userIds;
		}

		$error = $this->checkLimit($userIds) ?? self::checkEmptyResolution($userIds);
		if ($error !== null)
		{
			return self::fail($error);
		}

		$addUserIds = array_diff($userIds, $observerIds);

		return $this->write($workflowId, [], $addUserIds, self::getAddedBy($userId, $asSystem));
	}

	/**
	 * Removes the users of the codes from the observers, inactive and deleted ones too; a user who is no observer
	 * is no error.
	 *
	 * @param list<mixed> $codes
	 * @param int $userId the acting user
	 * @param bool $asSystem the right is not checked
	 */
	public function delete(string $workflowId, array $codes, int $userId, bool $asSystem): WorkflowObserversResult
	{
		$process = $this->checkRequest($workflowId, $userId, $asSystem);
		if ($process instanceof WorkflowObserversResult)
		{
			return $process;
		}

		$resolution = $this->resolveCodes($codes, $process);
		if ($resolution instanceof WorkflowObserversResult)
		{
			return $resolution;
		}

		$userIds = array_keys($resolution);
		$error = $this->checkLimit($userIds);
		if ($error !== null)
		{
			return self::fail($error);
		}

		if ($userIds === [])
		{
			return new WorkflowObserversResult();
		}

		$removeUserIds = array_intersect($this->storage->getUserIds($workflowId), $userIds);

		return $this->write($workflowId, $removeUserIds, [], 0);
	}

	/**
	 * Makes the observers equal to the users of the codes: the extra observers are removed without the activity
	 * check, the missing ones are added, the common ones are kept as they are. An empty list of codes removes all.
	 *
	 * @param list<mixed> $codes
	 * @param int $userId the acting user, the author of the new rows out of the system mode
	 * @param bool $asSystem the right is not checked and the rows are written with no author
	 */
	public function set(string $workflowId, array $codes, int $userId, bool $asSystem): WorkflowObserversResult
	{
		$process = $this->checkRequest($workflowId, $userId, $asSystem);
		if ($process instanceof WorkflowObserversResult)
		{
			return $process;
		}

		$addedBy = self::getAddedBy($userId, $asSystem);
		if ($codes === [])
		{
			return $this->write($workflowId, $this->storage->getUserIds($workflowId), [], $addedBy);
		}

		$resolution = $this->resolveCodes($codes, $process);
		if ($resolution instanceof WorkflowObserversResult)
		{
			return $resolution;
		}

		$observerIds = $this->storage->getUserIds($workflowId);
		$userIds = $this->filterResolution($resolution, $observerIds);
		if ($userIds instanceof WorkflowObserversResult)
		{
			return $userIds;
		}

		$error = $this->checkLimit($userIds) ?? self::checkEmptyResolution($userIds);
		if ($error !== null)
		{
			return self::fail($error);
		}

		return $this->write(
			$workflowId,
			array_diff($observerIds, $userIds),
			array_diff($userIds, $observerIds),
			$addedBy,
		);
	}

	/**
	 * Steps 0–4: the feature flag, the process, the acting user and the right. The flag goes first, so a disabled
	 * API reads neither the process nor the storage nor the right.
	 *
	 * @return WorkflowObserversResult|array{documentId: array, documentType: array} the failure or the process
	 */
	private function checkRequest(string $workflowId, int $userId, bool $asSystem): WorkflowObserversResult|array
	{
		if (!WorkflowObserversFeature::isEnabled())
		{
			return self::fail(self::createError(WorkflowObserversResult::ERROR_FEATURE_DISABLED));
		}

		if (trim($workflowId) === '')
		{
			return self::fail(self::createError(WorkflowObserversResult::ERROR_WORKFLOW_ID_EMPTY));
		}

		$state = WorkflowStateTable::query()
			->setSelect(['MODULE_ID', 'ENTITY', 'DOCUMENT_ID', 'TEMPLATE_DOCUMENT_TYPE' => 'TEMPLATE.DOCUMENT_TYPE'])
			->where('ID', $workflowId)
			->setLimit(1)
			->fetch()
		;
		if (!$state)
		{
			return self::fail(self::createError(WorkflowObserversResult::ERROR_WORKFLOW_NOT_FOUND));
		}

		if (!$asSystem)
		{
			if ($userId <= 0)
			{
				return self::fail(self::createError(WorkflowObserversResult::ERROR_USER_ID_EMPTY));
			}

			$access = $this->accessService->canEditObservers(new CanEditObserversRequest($workflowId, $userId));
			if (!$access->isSuccess())
			{
				return (new WorkflowObserversResult())->addErrors($access->getErrors());
			}
		}

		return [
			'documentId' => [(string)$state['MODULE_ID'], (string)$state['ENTITY'], (string)$state['DOCUMENT_ID']],
			'documentType' => [
				(string)$state['MODULE_ID'],
				(string)$state['ENTITY'],
				(string)$state['TEMPLATE_DOCUMENT_TYPE'],
			],
		];
	}

	/**
	 * Steps 5–6: the codes are parsed strictly and resolved with the document of the process.
	 *
	 * @param list<mixed> $codes
	 * @param array{documentId: array, documentType: array} $process
	 * @return WorkflowObserversResult|array<int, bool> the failure or user id => whether an explicit code gave it
	 */
	private function resolveCodes(array $codes, array $process): WorkflowObserversResult|array
	{
		['codes' => $parsed, 'invalid' => $invalid] = (new ObserverCodeParser())->parse(
			$codes,
			$process['documentType'],
		);
		if ($invalid !== [])
		{
			return self::fail(self::createError(WorkflowObserversResult::ERROR_INVALID_CODE, ['codes' => $invalid]));
		}

		return (new ObserverCodeResolver())->resolve($parsed, $process['documentId']);
	}

	/**
	 * Step 7: the users to add must be active; an inactive one given by a group only is dropped silently, an
	 * explicit one fails the request. The users already observing are not checked.
	 *
	 * @param array<int, bool> $resolution
	 * @param list<int> $observerIds
	 * @return WorkflowObserversResult|list<int> the failure or the resolution after the filter, ascending
	 */
	private function filterResolution(array $resolution, array $observerIds): WorkflowObserversResult|array
	{
		$observers = array_fill_keys($observerIds, true);
		$candidates = array_keys(array_diff_key($resolution, $observers));
		$active = array_fill_keys((new ObserverCodeResolver())->filterActive($candidates), true);

		$userIds = [];
		$missingUserIds = [];
		foreach ($resolution as $userId => $isExplicit)
		{
			if (isset($observers[$userId]) || isset($active[$userId]))
			{
				$userIds[] = $userId;
			}
			elseif ($isExplicit)
			{
				$missingUserIds[] = $userId;
			}
		}

		if ($missingUserIds !== [])
		{
			sort($missingUserIds);

			return self::fail(
				self::createError(WorkflowObserversResult::ERROR_USER_NOT_FOUND, ['userIds' => $missingUserIds]),
			);
		}

		sort($userIds);

		return $userIds;
	}

	/**
	 * Step 8: the unique users of one request.
	 *
	 * @param list<int> $userIds
	 */
	private function checkLimit(array $userIds): ?Error
	{
		$count = count($userIds);
		if ($count <= WorkflowObserversResult::LIMIT)
		{
			return null;
		}

		return self::createError(
			WorkflowObserversResult::ERROR_LIMIT_EXCEEDED,
			['limit' => WorkflowObserversResult::LIMIT, 'count' => $count],
			['#COUNT#' => self::formatNumber($count), '#LIMIT#' => WorkflowObserversResult::LIMIT],
		);
	}

	/**
	 * Formats an integer for the message text by the culture of the current context; without a culture (CLI,
	 * agent) the number stays as it is.
	 */
	private static function formatNumber(int $number): string
	{
		$culture = Application::getInstance()->getContext()?->getCulture();
		if ($culture === null)
		{
			return (string)$number;
		}

		return number_format(
			$number,
			0,
			(string)$culture->getNumberDecimalSeparator(),
			(string)$culture->getNumberThousandsSeparator(),
		);
	}

	/**
	 * Step 9: nobody to observe after the filter.
	 *
	 * @param list<int> $userIds
	 */
	private static function checkEmptyResolution(array $userIds): ?Error
	{
		return $userIds === [] ? self::createError(WorkflowObserversResult::ERROR_EMPTY_RESOLUTION) : null;
	}

	/**
	 * Step 10: all the removals, then all the additions, each in ascending order. The first failed call stops the
	 * writing; what was written stays. The user of the failed call goes to the list of the change the stored
	 * observers show, or to the uncertain list when they cannot be read.
	 *
	 * @param list<int> $removeUserIds
	 * @param list<int> $addUserIds
	 */
	private function write(
		string $workflowId,
		array $removeUserIds,
		array $addUserIds,
		int $addedBy,
	): WorkflowObserversResult
	{
		sort($removeUserIds);
		sort($addUserIds);

		$removed = [];
		$added = [];
		foreach ($removeUserIds as $userId)
		{
			if (!$this->isWritten(fn(): Result => $this->storage->removeObserver($workflowId, $userId)))
			{
				$isObserver = $this->isActuallyObserver($workflowId, $userId);
				if ($isObserver === false)
				{
					$removed[] = $userId;
				}

				return self::failWriting($added, $removed, $isObserver === null ? [$userId] : []);
			}
			$removed[] = $userId;
		}

		foreach ($addUserIds as $userId)
		{
			if (!$this->isWritten(fn(): Result => $this->storage->addObserver($workflowId, $userId, $addedBy)))
			{
				$isObserver = $this->isActuallyObserver($workflowId, $userId);
				if ($isObserver === true)
				{
					$added[] = $userId;
				}

				return self::failWriting($added, $removed, $isObserver === null ? [$userId] : []);
			}
			$added[] = $userId;
		}

		return new WorkflowObserversResult($added, $removed);
	}

	private function isWritten(callable $write): bool
	{
		try
		{
			return $write()->isSuccess();
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return false;
		}
	}

	/**
	 * The failed call may have written the row before failing on the synchronization or the push, so the stored
	 * observers tell what was actually changed. Null when they cannot be read.
	 */
	private function isActuallyObserver(string $workflowId, int $userId): ?bool
	{
		try
		{
			return in_array($userId, $this->storage->getUserIds($workflowId), true);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return null;
		}
	}

	/**
	 * @param list<int> $added
	 * @param list<int> $removed
	 * @param list<int> $uncertain the user of the failed call when the stored observers could not be read
	 */
	private static function failWriting(array $added, array $removed, array $uncertain): WorkflowObserversResult
	{
		return (new WorkflowObserversResult($added, $removed, $uncertain))->addError(self::createError(
			WorkflowObserversResult::ERROR_STORAGE_FAILURE,
			['addedUserIds' => $added, 'removedUserIds' => $removed, 'uncertainUserIds' => $uncertain],
		));
	}

	private static function getAddedBy(int $userId, bool $asSystem): int
	{
		return $asSystem ? 0 : $userId;
	}

	private static function fail(Error $error): WorkflowObserversResult
	{
		return (new WorkflowObserversResult())->addError($error);
	}

	private static function createError(string $code, ?array $customData = null, array $replace = []): Error
	{
		return new Error((string)Loc::getMessage(self::MESSAGE_PREFIX . $code, $replace), $code, $customData);
	}
}
