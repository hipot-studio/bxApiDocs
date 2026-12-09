<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval;

use Bitrix\Bizproc\Public\Feature\Approval\AutoApprovalAiFlag;
use Bitrix\Bizproc\Public\Feature\Approval\AutoApprovalFlag;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\DB\SqlExpression;
use CUserOptions;

/**
 * Whether automatic approval works here and for whom. Every entry point of the feature - the task
 * listener, the queue receiver, the controller, the grid marker - asks this service first, and only a
 * portal with the feature flag on gets past it.
 *
 * Two personal switches, both belonging to the employee rather than to a set of rules: one stops the
 * automation for their tasks, the other silences the message about what the automation decided. They are
 * independent, and both default to on, so an employee who never opened the settings is covered by their
 * own rules and learns about every decision.
 */
class AvailabilityService
{
	private const OPTION_CATEGORY = 'bizproc';
	private const AUTO_OPTION_NAME = 'approval_auto';
	private const NOTIFY_OPTION_NAME = 'approval_auto_notify';

	private const OPTION_TABLE = 'b_user_option';

	/** The row the portal wrote for everybody belongs to this employee, {@see \CUserOptions::setOption()}. */
	private const COMMON_USER_ID = 0;

	private const SWITCH_OFF = 'N';
	private const SWITCH_ON = 'Y';

	/** @var array<int, bool>|null the switches of a group read at once, {@see self::rememberUserSwitches()} */
	private ?array $rememberedSwitches = null;

	/** @var array<int, true> the employees {@see self::$rememberedSwitches} was read about */
	private array $rememberedUserIds = [];

	/** The automation switch of an employee who never changed it: the one the portal wrote for everybody. */
	private bool $commonSwitch = true;

	public function isEnabledForPortal(): bool
	{
		return Feature::isEnabled(AutoApprovalFlag::class);
	}

	/**
	 * Whether the AI condition may be evaluated and offered at all: its own flag on top of the feature
	 * flag, so a portal without the feature never reaches the model.
	 */
	public function isAiEnabled(): bool
	{
		return $this->isEnabledForPortal() && Feature::isEnabled(AutoApprovalAiFlag::class);
	}

	public function isEnabledForUser(int $userId): bool
	{
		if (!$this->isEnabledForPortal())
		{
			return false;
		}

		// the slice answers for the employees it was read about and for nobody else: one outside it has
		// no row there whether they changed the switch or not, and only their own read tells the two apart
		if ($this->rememberedSwitches === null || !isset($this->rememberedUserIds[$userId]))
		{
			return $this->isSwitchOn(self::AUTO_OPTION_NAME, $userId);
		}

		return $this->rememberedSwitches[$userId] ?? $this->commonSwitch;
	}

	/**
	 * Reads the automation switch of a group of employees by one statement and remembers it for the
	 * reads that follow. The caller holding the group is the analysis of one task: it walks the
	 * executors of that task, their number is bounded by nothing, and the switch otherwise costs a read
	 * of the options per person.
	 *
	 * The statement is bounded by the employees it is given, so what it costs is their number and not
	 * the number of people on the portal who ever touched the switch.
	 *
	 * A single employee is left to the ordinary read: the caches of the platform answer it, and a
	 * statement of our own would be the more expensive of the two.
	 *
	 * @param int[] $userIds
	 */
	public function rememberUserSwitches(array $userIds): void
	{
		if ($this->rememberedSwitches !== null || count($userIds) < 2)
		{
			return;
		}

		$this->rememberedUserIds = array_fill_keys($userIds, true);
		$this->rememberedSwitches = $this->readUserSwitches(array_keys($this->rememberedUserIds));
	}

	/**
	 * Whether the employee is told what the automation decided for them. Unlike the automation itself
	 * this does not depend on the portal flag: the caller is the sending side, which only runs when the
	 * automation already produced an outcome.
	 */
	public function isNotifyEnabled(int $userId): bool
	{
		return $this->isSwitchOn(self::NOTIFY_OPTION_NAME, $userId);
	}

	public function setUserSwitch(int $userId, bool $on): void
	{
		$this->setSwitch(self::AUTO_OPTION_NAME, $userId, $on);
	}

	public function setNotifySwitch(int $userId, bool $on): void
	{
		$this->setSwitch(self::NOTIFY_OPTION_NAME, $userId, $on);
	}

	private function isSwitchOn(string $optionName, int $userId): bool
	{
		$value = CUserOptions::getOption(self::OPTION_CATEGORY, $optionName, self::SWITCH_ON, $userId);

		return $value !== self::SWITCH_OFF;
	}

	private function setSwitch(string $optionName, int $userId, bool $on): void
	{
		CUserOptions::setOption(
			self::OPTION_CATEGORY,
			$optionName,
			$on ? self::SWITCH_ON : self::SWITCH_OFF,
			false,
			$userId,
		);

		$this->rememberedSwitches = null;
		$this->rememberedUserIds = [];
	}

	/**
	 * The automation switch of every one of the given employees who has a row of their own, by employee;
	 * the value the portal wrote for everybody is kept apart, as {@see \CUserOptions::getOption()} keeps
	 * it - a personal row covers it, and an employee without one takes it.
	 *
	 * The statement is written here rather than taken from \CUserOptions, which is the whole API over
	 * this table and has no ORM entity behind it: its filter selects by a single employee and by no list
	 * of them, so reading a group through it means either a read per employee or a selection over the
	 * whole portal. The list of the employees keeps the selection on the leading column of the unique
	 * index of the table over (USER_ID, CATEGORY, NAME), and the row the portal wrote for everybody
	 * joins the same list as the row of employee 0.
	 *
	 * @param int[] $userIds a non-empty list
	 * @return array<int, bool>
	 */
	private function readUserSwitches(array $userIds): array
	{
		$this->commonSwitch = true;
		$switches = [];

		$sql = (new SqlExpression(
			'SELECT ?#, ?#, ?# FROM ?# WHERE ?# IN (?@) AND ?# = ?s AND ?# = ?s',
			'USER_ID',
			'VALUE',
			'COMMON',
			self::OPTION_TABLE,
			'USER_ID',
			array_merge([self::COMMON_USER_ID], $userIds),
			'CATEGORY',
			self::OPTION_CATEGORY,
			'NAME',
			self::AUTO_OPTION_NAME,
		))->compile();

		$rows = Application::getConnection()->query($sql);

		while ($row = $rows->fetch())
		{
			$userId = (int)$row['USER_ID'];
			if ($userId > 0)
			{
				$switches[$userId] = $this->isStoredSwitchOn($row['VALUE']);
			}
			elseif ($row['COMMON'] === self::SWITCH_ON)
			{
				$this->commonSwitch = $this->isStoredSwitchOn($row['VALUE']);
			}
		}

		return $switches;
	}

	/** A value of the options is stored serialized, so it is read back the way the platform reads it. */
	private function isStoredSwitchOn(mixed $stored): bool
	{
		return unserialize((string)$stored, ['allowed_classes' => false]) !== self::SWITCH_OFF;
	}
}
