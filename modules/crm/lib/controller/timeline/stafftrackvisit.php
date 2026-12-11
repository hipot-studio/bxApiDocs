<?php

declare(strict_types=1);

namespace Bitrix\Crm\Controller\Timeline;

use Bitrix\Crm\Activity\Provider\StaffTrack\Visit;
use Bitrix\Crm\Activity\Provider\StaffTrack\VisitWriteScope;
use Bitrix\Crm\Controller\Base;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Controller\Timeline\Trait\ActivityComplete;
use Bitrix\Crm\Format\TextHelper;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Timeline\LogMessageType;
use Bitrix\Crm\Timeline\StaffTrack\VisitController;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use CCrmActivity;
use CCrmOwnerType;

/**
 * The actions of the card of the activity «Visit» in the timeline of a deal (contract CRM-CARD-ACTIONS).
 *
 * The buttons of the result only complete the activity of an issued visit and write the entry of the history about
 * it (record №9): the visit and its status at the logistician stay as they are (AC-033, Р38, Р60). The date and the
 * comment of a visit not issued are edited in place through the module of visits (stafftrack), which keeps the visit
 * and sends its copy back to the activity.
 */
class StaffTrackVisit extends Base
{
	use ActivityComplete;

	public const ACTION_NAME_COMPLETE_WITH_RESULT = 'crm.timeline.stafftrackvisit.completeWithResult';
	public const ACTION_NAME_UPDATE = 'crm.timeline.stafftrackvisit.update';

	public const RESULT_SUCCESS = 'success';
	public const RESULT_FAILED = 'failed';

	public const FIELD_DATE = 'date';
	public const FIELD_COMMENT = 'comment';

	public const ERROR_NOT_VISIT = 'STAFFTRACK_VISIT_NOT_VISIT_ACTIVITY';
	public const ERROR_NOT_ISSUED = 'STAFFTRACK_VISIT_NOT_ISSUED';
	public const ERROR_UNAVAILABLE = 'STAFFTRACK_VISIT_UNAVAILABLE';

	private const STAFFTRACK_VISIT_PROVIDER_CLASS = '\\Bitrix\\StaffTrack\\Public\\Provider\\Delivery\\VisitProvider';
	private const STAFFTRACK_UPDATE_VISIT_CLASS = '\\Bitrix\\StaffTrack\\Public\\Command\\Delivery\\Visit\\UpdateVisit';

	/**
	 * Completes the activity of an issued visit with the result of the manager and writes the entry of the history
	 * about it; the visit is not changed.
	 */
	public function completeWithResultAction(int $activityId, int $ownerTypeId, int $ownerId, string $result): bool
	{
		if (!in_array($result, [self::RESULT_SUCCESS, self::RESULT_FAILED], true))
		{
			$this->addError(new Error('Unknown result of the visit', ErrorCode::INVALID_ARG_VALUE));

			return false;
		}

		$activity = $this->loadVisitActivity($activityId, $ownerTypeId, $ownerId);
		if ($activity === null)
		{
			return false;
		}

		if (($activity['COMPLETED'] ?? 'N') === 'Y')
		{
			$this->addError(new Error('The activity is already completed', ErrorCode::INVALID_ARG_VALUE));

			return false;
		}

		$visitId = (int)$activity['ASSOCIATED_ENTITY_ID'];
		if (!$this->isVisitIssued($visitId))
		{
			$this->addError(new Error('The visit is not issued', self::ERROR_NOT_ISSUED));

			return false;
		}

		// The hooks of the activity stay silent: the result of the manager does not change the visit (Р38).
		$isCompleted = VisitWriteScope::run(
			fn (): bool => $this->completeActivity($activityId, $ownerTypeId, $ownerId),
		);
		if (!$isCompleted)
		{
			if (empty($this->getErrors()))
			{
				$this->addError(new Error('Error while trying to complete activity'));
			}

			return false;
		}

		$settings = is_array($activity['SETTINGS'] ?? null) ? $activity['SETTINGS'] : [];
		$snapshot = is_array($settings[Visit::SETTINGS_SNAPSHOT] ?? null) ? $settings[Visit::SETTINGS_SNAPSHOT] : [];
		$entryId = VisitController::getInstance()->onVisitEvent(
			new ItemIdentifier($ownerTypeId, $ownerId),
			LogMessageType::STAFFTRACK_VISIT_COMPLETED,
			$this->currentUserId(),
			$visitId,
			0,
			['result' => $result],
			$snapshot,
		);
		if ($entryId === null)
		{
			$this->addError(new Error('Error while trying to write the entry of the history'));

			return false;
		}

		return true;
	}

	/**
	 * Changes the date or the comment of a visit not issued from its card, through the module of visits.
	 *
	 * @param string $field {@see self::FIELD_DATE} or {@see self::FIELD_COMMENT}
	 * @param string $value the new value: the date in the format of the site, the comment as BBCode of the editor
	 * @param string $expected the value the manager saw: the date as 'Y-m-d', the text of the comment
	 */
	public function updateAction(
		int $activityId,
		int $ownerTypeId,
		int $ownerId,
		string $field,
		string $value = '',
		string $expected = '',
	): bool
	{
		if (!in_array($field, [self::FIELD_DATE, self::FIELD_COMMENT], true))
		{
			$this->addError(new Error('Unknown field of the visit', ErrorCode::INVALID_ARG_VALUE));

			return false;
		}

		$activity = $this->loadVisitActivity($activityId, $ownerTypeId, $ownerId);
		if ($activity === null)
		{
			return false;
		}

		if (!$this->isSectionAvailable($ownerId))
		{
			$this->addError(new Error('The section of visits is not available', self::ERROR_UNAVAILABLE));

			return false;
		}

		if ($field === self::FIELD_DATE)
		{
			$value = $this->dateOfSite($value);
			if ($value === null)
			{
				$this->addError(new Error('The date of the visit is not valid', ErrorCode::INVALID_ARG_VALUE));

				return false;
			}
		}
		else
		{
			$value = $this->plainTextOf($value);
		}

		$updated = $this->updateVisit(
			(int)$activity['ASSOCIATED_ENTITY_ID'],
			[$field => $value],
			[$field => $expected],
		);
		if (!$updated->isSuccess())
		{
			$this->addErrors($updated->getErrors());

			return false;
		}

		return true;
	}

	/**
	 * Whether the visit is issued, by the module of visits: only then the activity has the buttons of the result.
	 */
	protected function isVisitIssued(int $visitId): bool
	{
		if ($visitId <= 0 || !Visit::isAvailable())
		{
			return false;
		}

		$class = self::STAFFTRACK_VISIT_PROVIDER_CLASS;

		return (bool)(new $class($this->currentUserId()))->isIssued($visitId);
	}

	/**
	 * Whether the section of visits is on for the deal and allowed by the tariff, as the item «Visit» of its menu.
	 */
	protected function isSectionAvailable(int $dealId): bool
	{
		if (!Visit::isAvailable())
		{
			return false;
		}

		$class = self::STAFFTRACK_VISIT_PROVIDER_CLASS;
		$state = (new $class($this->currentUserId()))->menuState($dealId);

		return ($state['isAvailable'] ?? false) === true && ($state['isTariffRestricted'] ?? true) === false;
	}

	/**
	 * The public command of the module of visits that edits a visit; it checks no rights, the action has checked them.
	 */
	protected function updateVisit(int $visitId, array $changes, array $expected): Result
	{
		$class = self::STAFFTRACK_UPDATE_VISIT_CLASS;
		if (!class_exists($class))
		{
			return (new Result())->addError(
				new Error('The section of visits is not available', self::ERROR_UNAVAILABLE),
			);
		}

		return (new $class($this->currentUserId()))->execute($visitId, $changes, $expected);
	}

	/**
	 * The activity «Visit» of the deal, if the user may change the deal.
	 */
	private function loadVisitActivity(int $activityId, int $ownerTypeId, int $ownerId): ?array
	{
		if ($ownerTypeId !== CCrmOwnerType::Deal)
		{
			$this->addError(ErrorCode::getOwnerNotFoundError());

			return null;
		}

		if (!Container::getInstance()->getUserPermissions()->item()->canUpdate($ownerTypeId, $ownerId))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		if ($this->loadActivity($activityId, $ownerTypeId, $ownerId) === null)
		{
			return null;
		}

		$activity = CCrmActivity::GetByID($activityId, false);
		if (!is_array($activity) || ($activity['PROVIDER_ID'] ?? null) !== Visit::PROVIDER_ID)
		{
			$this->addError(new Error('The activity is not a visit', self::ERROR_NOT_VISIT));

			return null;
		}

		return $activity;
	}

	/**
	 * @return string|null the date in the format of the site as 'Y-m-d'
	 */
	private function dateOfSite(string $value): ?string
	{
		$value = trim($value);
		if ($value === '')
		{
			return null;
		}

		try
		{
			return (new Date($value))->format('Y-m-d');
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/**
	 * The comment of a visit is plain text for the executor: the editor of the card sends BBCode, its paragraphs
	 * become line breaks and its tags are dropped.
	 */
	private function plainTextOf(string $bbcode): string
	{
		$text = TextHelper::removeParagraphs(str_replace("\r\n", "\n", $bbcode));
		$text = TextHelper::sanitizeBbCode($text, TextHelper::SANITIZE_BB_CODE_WHITE_LIST);

		return trim(str_replace(['&#91;', '&#93;'], ['[', ']'], $text));
	}

	private function currentUserId(): int
	{
		return Container::getInstance()->getContext()->getUserId();
	}
}
