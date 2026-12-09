<?php

namespace Bitrix\Landing\PublicAction;

use Bitrix\Landing\AI\SiteBuilder\Tailwind\TailwindRuntimeInitService;
use Bitrix\Landing\AI\SiteBuilder\Tailwind\TailwindRuntimeEligibilityService;
use Bitrix\Landing\AI\SiteBuilder\Tailwind\TailwindRuntimeStateService;
use Bitrix\Landing;
use Bitrix\Landing\History\Action\AddBlockAction;
use Bitrix\Landing\History\Action\RemoveBlockAction;
use Bitrix\Landing\PublicActionResult;
use Bitrix\Landing\Rights;
use Bitrix\Landing\Template;
use Bitrix\Landing\TemplateRef;
use Bitrix\Main\Diag\ExceptionHandlerFormatter;
use Bitrix\Main\Localization\Loc;

/**
 * Work with history
 */
class History
{
	/**
	 * Event log type for Tailwind runtime failures after history commands.
	 */
	private const LOG_TYPE_TAILWIND_RUNTIME_ERROR = 'LANDING_TAILWIND_RUNTIME_ERROR';

	/**
	 * The only actions the designer pushes. The others carry a block id in their params and would be
	 * executed by undo on that block, whichever block the step was pushed for.
	 */
	private const DESIGNER_BLOCK_PUSH_ACTIONS = ['ADD_NODE', 'REMOVE_NODE'];

	public static function getForLanding(int $lid): PublicActionResult
	{
		$denied = self::getDeniedResult(Landing\History::ENTITY_TYPE_LANDING, $lid, Rights::ACCESS_TYPES['read']);
		if ($denied)
		{
			return $denied;
		}

		$result = new PublicActionResult();
		$histories = [];

		$historyMain = new Landing\History($lid, Landing\History::ENTITY_TYPE_LANDING);
		$histories[$lid] = [
			'stack' => $historyMain->getJsStack(),
			'step' => $historyMain->getStep(),
		];

		$isMultiArea = false;

		if (!TemplateRef::landingIsArea($lid))
		{
			$landing = Landing\Landing::createInstance($lid);
			$template = Template::getList([
				'select' => [
					'AREA_COUNT'
				],
				'filter' => [
					'ID' => $landing->getTplId()
				]
			])->fetch();
			if ($template && $template['AREA_COUNT'] > 0)
			{
				foreach ($landing->getAreas() as $areaLid)
				{
					if (count($histories) > $template['AREA_COUNT'])
					{
						break;
					}

					$isMultiArea = true;
					$historyArea = new Landing\History($areaLid, Landing\History::ENTITY_TYPE_LANDING);

					$histories[$areaLid] = [
						'stack' => $historyArea->getJsStack(),
						'step' => $historyArea->getStep(),
					];
				}
			}
		}

		if ($isMultiArea)
		{
			// Find max step of all areas
			$maxStepId = 0;
			foreach ($histories as $history)
			{
				foreach ($history['stack'] as $item)
				{
					if ($item['current'])
					{
						if ($item['id'] > $maxStepId)
						{
							$maxStepId = $item['id'];
						}
					}
				}
			}

			// Make and sort complex multi area stack.
			$multiAreaStack = [];
			$multiAreaStep = 0;
			foreach ($histories as $history)
			{
				foreach ($history['stack'] as $item)
				{
					$multiAreaStack[$item['id']] = $item;

					// math new step
					if ($item['id'] <= $maxStepId)
					{
						$multiAreaStep++;
					}
				}
			}
			ksort($multiAreaStack);

			$result->setResult([
				'stack' => array_values($multiAreaStack),
				'step' => $multiAreaStep,
			]);
		}

		// Just single landing history
		else
		{
			$result->setResult($histories[$lid]);
		}

		return $result;
	}

	public static function getForDesignerBlock(int $blockId): PublicActionResult
	{
		$denied = self::getDeniedResult(
			Landing\History::ENTITY_TYPE_DESIGNER_BLOCK,
			$blockId,
			Rights::ACCESS_TYPES['read']
		);
		if ($denied)
		{
			return $denied;
		}

		$result = new PublicActionResult();
		$history = new Landing\History($blockId, Landing\History::ENTITY_TYPE_DESIGNER_BLOCK);

		$result->setResult([
			'stack' => $history->getJsStack(),
			'step' => $history->getStep(),
		]);

		return $result;
	}

	public static function undoLanding(int $lid): PublicActionResult
	{
		return self::undoForEntity(Landing\History::ENTITY_TYPE_LANDING, $lid);
	}

	public static function redoLanding(int $lid): PublicActionResult
	{
		return self::redoForEntity(Landing\History::ENTITY_TYPE_LANDING, $lid);
	}

	public static function undoDesignerBlock(int $blockId): PublicActionResult
	{
		return self::undoForEntity(Landing\History::ENTITY_TYPE_DESIGNER_BLOCK, $blockId);
	}

	public static function redoDesignerBlock(int $blockId): PublicActionResult
	{
		return self::redoForEntity(Landing\History::ENTITY_TYPE_DESIGNER_BLOCK, $blockId);
	}

	public static function pushDesignerBlock(int $blockId, string $action, array $data): PublicActionResult
	{
		if (!in_array(strtoupper($action), self::DESIGNER_BLOCK_PUSH_ACTIONS, true))
		{
			return self::createDeniedResult();
		}

		return self::pushForEntity(Landing\History::ENTITY_TYPE_DESIGNER_BLOCK, $blockId, $action, $data);
	}

	public static function clearDesignerBlock(int $blockId): PublicActionResult
	{
		return self::clearForEntity(Landing\History::ENTITY_TYPE_DESIGNER_BLOCK, $blockId);
	}

	public static function clearFutureForLanding(int $landingId): PublicActionResult
	{
		return self::clearFutureForEntity(Landing\History::ENTITY_TYPE_LANDING, $landingId);
	}

	protected static function undoForEntity(string $entityType, int $entityId): PublicActionResult
	{
		$denied = self::getDeniedResult($entityType, $entityId, Rights::ACCESS_TYPES['edit']);
		if ($denied)
		{
			return $denied;
		}

		$result = new PublicActionResult();
		$error = new \Bitrix\Landing\Error;

		Landing\Landing::setEditMode(true);

		if (in_array($entityType, Landing\History::AVAILABLE_TYPES))
		{
			$history = new Landing\History($entityId, $entityType);
			$command = $history->getJsCommand();
			if ($history->undo())
			{
				$result->setResult(self::prepareCommandAfterHistory($command, $entityType, $entityId));
			}
			else
			{
				$error->addError(
					'HISTORY_UNDO_ERROR',
					"History operation Undo fail for entity {$entityType}_{$entityId}"
				);
				$result->setError($error);
			}
		}
		else
		{
			$error->addError(
				'HISTORY_WRONG_TYPE',
				'Wrong history entity type'
			);
			$result->setError($error);
		}

		return $result;
	}

	protected static function redoForEntity(string $entityType, int $entityId): PublicActionResult
	{
		$denied = self::getDeniedResult($entityType, $entityId, Rights::ACCESS_TYPES['edit']);
		if ($denied)
		{
			return $denied;
		}

		$result = new PublicActionResult();
		$error = new \Bitrix\Landing\Error;

		Landing\Landing::setEditMode(true);

		if (in_array($entityType, Landing\History::AVAILABLE_TYPES))
		{
			$history = new Landing\History($entityId, $entityType);
			$command = $history->getJsCommand(false);
			if ($history->redo())
			{
				$result->setResult(self::prepareCommandAfterHistory($command, $entityType, $entityId));
			}
			else
			{
				$error->addError(
					'HISTORY_REDO_ERROR',
					"History operation Redo fail for entity {$entityType}_{$entityId}"
				);
				$result->setError($error);
			}
		}
		else
		{
			$error->addError(
				'HISTORY_WRONG_TYPE',
				'Wrong history entity type'
			);
			$result->setError($error);
		}

		return $result;
	}

	/**
	 * The gateway checks only the access to the module, the object is up to the action. Runs before
	 * the edit mode is on, so a denied call does not reach the object at all.
	 * @param string $entityType History entity type.
	 * @param int $entityId Landing or designer block id.
	 * @param string $accessType One of Rights::ACCESS_TYPES.
	 * @return PublicActionResult|null Null if access is allowed.
	 */
	private static function getDeniedResult(string $entityType, int $entityId, string $accessType): ?PublicActionResult
	{
		$landingId = $entityType === Landing\History::ENTITY_TYPE_DESIGNER_BLOCK
			? (int)Landing\Block::getLandingIdByBlockId($entityId)
			: $entityId
		;

		return Rights::hasAccessForLanding($landingId, $accessType) ? null : self::createDeniedResult();
	}

	private static function createDeniedResult(): PublicActionResult
	{
		$error = new \Bitrix\Landing\Error;
		$error->addError(
			'ACCESS_DENIED',
			Loc::getMessage('LANDING_ACCESS_DENIED2')
		);

		$result = new PublicActionResult();
		$result->setError($error);

		return $result;
	}

	private static function prepareCommandAfterHistory(array $command, string $entityType, int $entityId): array
	{
		if (self::isCommandOfPassedBlockStep($command, $entityType, $entityId))
		{
			// the step of a block moved to another page was passed: the editor has nothing to apply
			$command = [
				'command' => '',
				'params' => [],
			];
		}

		$tailwindRuntime = self::prepareTailwindRuntimeAfterLandingHistory($entityType, $entityId);
		if ($tailwindRuntime !== [])
		{
			$command['tailwindRuntime'] = $tailwindRuntime;
		}

		return $command;
	}

	private static function isCommandOfPassedBlockStep(array $command, string $entityType, int $entityId): bool
	{
		return
			$entityType === Landing\History::ENTITY_TYPE_LANDING
			&& in_array(
				$command['command'] ?? '',
				[AddBlockAction::getJsCommandName(), RemoveBlockAction::getJsCommandName()],
				true
			)
			&& AddBlockAction::isBlockOfAnotherPage((int)($command['params']['block'] ?? 0), $entityId)
		;
	}

	private static function prepareTailwindRuntimeAfterLandingHistory(string $entityType, int $entityId): array
	{
		if ($entityType !== Landing\History::ENTITY_TYPE_LANDING || $entityId <= 0)
		{
			return [];
		}
		if (!(new TailwindRuntimeEligibilityService())->isLandingSupported($entityId))
		{
			return [];
		}

		$stateService = new TailwindRuntimeStateService();
		$currentState = $stateService->getLandingState($entityId);
		$currentStage = trim((string)($currentState['stage'] ?? ''));
		if (!in_array($currentStage, [
			TailwindRuntimeStateService::STAGE_RUNTIME_INITIALIZED,
			TailwindRuntimeStateService::STAGE_CSS_SAVED,
		], true))
		{
			return [];
		}

		try
		{
			$runtimeState = (new TailwindRuntimeInitService($stateService))->initializeLanding($entityId, true);
		}
		catch (\Throwable $exception)
		{
			Landing\Debug::log(
				'History::tailwindRuntimeInit',
				ExceptionHandlerFormatter::format($exception),
				self::LOG_TYPE_TAILWIND_RUNTIME_ERROR
			);

			return [
				'rebuildRequired' => false,
				'landingId' => $entityId,
				'success' => false,
				'error' => 'tailwind_runtime_init_failed',
			];
		}

		$runtimeStage = trim((string)($runtimeState['stage'] ?? ''));
		$success = !empty($runtimeState['success']) || in_array($runtimeStage, [
			TailwindRuntimeStateService::STAGE_RUNTIME_INITIALIZED,
			TailwindRuntimeStateService::STAGE_CSS_SAVED,
		], true);

		return [
			'rebuildRequired' => $success,
			'landingId' => $entityId,
			'success' => $success,
			'state' => $runtimeState,
		];
	}

	protected static function pushForEntity(
		string $entityType,
		int $entityId,
		string $action,
		array $data
	): PublicActionResult
	{
		$denied = self::getDeniedResult($entityType, $entityId, Rights::ACCESS_TYPES['edit']);
		if ($denied)
		{
			return $denied;
		}

		$result = new PublicActionResult();
		$error = new \Bitrix\Landing\Error;

		Landing\Landing::setEditMode(true);

		if (in_array($entityType, Landing\History::AVAILABLE_TYPES))
		{
			$history = new Landing\History($entityId, $entityType);
			if ($history->push($action, $data))
			{
				$result->setResult(true);
			}
			else
			{
				$error->addError(
					'HISTORY_PUSH_ERROR',
					"History operation Push fail for entity {$entityType}_{$entityId}"
				);
				$result->setError($error);
			}
		}
		else
		{
			$error->addError(
				'HISTORY_WRONG_TYPE',
				'Wrong history entity type'
			);
			$result->setError($error);
		}

		return $result;
	}

	protected static function clearForEntity(string $entityType, int $entityId): PublicActionResult
	{
		$denied = self::getDeniedResult($entityType, $entityId, Rights::ACCESS_TYPES['edit']);
		if ($denied)
		{
			return $denied;
		}

		$result = new PublicActionResult();
		$error = new \Bitrix\Landing\Error;

		Landing\Landing::setEditMode(true);

		if (in_array($entityType, Landing\History::AVAILABLE_TYPES))
		{
			$history = new Landing\History($entityId, $entityType);
			if ($history->clear())
			{
				$result->setResult(true);
			}
			else
			{
				$error->addError(
					'HISTORY_CLEAR_ERROR',
					"History operation Clear fail for entity {$entityType}_{$entityId}"
				);
				$result->setError($error);
			}
		}
		else
		{
			$error->addError(
				'HISTORY_WRONG_TYPE',
				'Wrong history entity type'
			);
			$result->setError($error);
		}

		return $result;
	}

	protected static function clearFutureForEntity(string $entityType, int $entityId): PublicActionResult
	{
		$denied = self::getDeniedResult($entityType, $entityId, Rights::ACCESS_TYPES['edit']);
		if ($denied)
		{
			return $denied;
		}

		$result = new PublicActionResult();
		$error = new \Bitrix\Landing\Error;

		Landing\Landing::setEditMode(true);

		if (in_array($entityType, Landing\History::AVAILABLE_TYPES))
		{
			$history = new Landing\History($entityId, $entityType);
			if ($history->clearFuture())
			{
				$result->setResult(true);
			}
			else
			{
				$error->addError(
					'HISTORY_CLEAR_FUTURE_ERROR',
					"History operation Clear future fail for entity {$entityType}_{$entityId}"
				);
				$result->setError($error);
			}
		}
		else
		{
			$error->addError(
				'HISTORY_WRONG_TYPE',
				'Wrong history entity type'
			);
			$result->setError($error);
		}

		return $result;
	}
}
