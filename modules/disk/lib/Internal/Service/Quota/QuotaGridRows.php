<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Quota;

use Bitrix\Disk\Internal\Enum\UsageStatus;
use Bitrix\Disk\Internal\Service\UserProfilePathTemplate;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Text\HtmlFilter;
use Bitrix\Main\Web\Json;

/**
 * Turns the rows of {@see QuotaListProvider} into the rows of main.ui.grid.
 *
 * The grid prints the cells as they are, so every value of a cell is escaped here. The attributes of
 * a row are escaped by the grid itself, and the whole item travels in one of them for the section.
 */
final class QuotaGridRows
{
	public const COLUMN_EMPLOYEE = 'EMPLOYEE';
	public const COLUMN_DEPARTMENT = 'DEPARTMENT';
	public const COLUMN_QUOTA = 'QUOTA';
	public const COLUMN_USED = 'USED';
	public const COLUMN_USAGE = 'USAGE';

	public const ROW_ACTION_EVENT = 'BX.Disk.RestrictionsSettings:quotaRowAction';
	public const ACTION_EDIT = 'edit';
	public const ACTION_REMOVE = 'remove';

	private const CELL_CLASS = 'disk-restrictions-settings-quota-cell';
	private const ROW_TEST_ID = 'disk-restrictions-quota-row';
	private const BAR_TEST_ID = 'disk-restrictions-quota-bar';

	private const FULL_PERCENT = 100.0;

	private const FILL_ICONS = [
		QuotaListCriteria::FILL_WITHIN => 'o-circle-check',
		QuotaListCriteria::FILL_REACHED => 'o-alert',
		QuotaListCriteria::FILL_EXCEEDED => 'o-alert-accent',
	];

	public function __construct(
		private readonly QuotaSizeFormatter $sizes,
		private readonly string $profilePathTemplate,
	)
	{
	}

	/**
	 * @param array[] $items Rows of {@see QuotaListProvider::getPage()}.
	 * @param int $total Number of employees found behind the page.
	 * @return array[] Rows in the format of main.ui.grid.
	 */
	public function build(array $items, int $total): array
	{
		return array_map(fn(array $item): array => $this->buildRow($item, $total), $items);
	}

	private function buildRow(array $item, int $total): array
	{
		$userId = (int)$item['userId'];
		$editScript = $this->buildActionScript(self::ACTION_EDIT, $userId);

		return [
			'id' => $userId,
			'columns' => [
				self::COLUMN_EMPLOYEE => $this->renderEmployee($item),
				self::COLUMN_DEPARTMENT => $this->renderDepartment($item),
				self::COLUMN_QUOTA => $this->renderQuota($item),
				self::COLUMN_USED => $this->renderUsed($item),
				self::COLUMN_USAGE => $this->renderUsage($item),
			],
			'actions' => [
				[
					'text' => Loc::getMessage('DISK_QUOTA_GRID_ROWS_ACTION_EDIT'),
					'onclick' => $editScript,
				],
				[
					'text' => Loc::getMessage('DISK_QUOTA_GRID_ROWS_ACTION_REMOVE'),
					'onclick' => $this->buildActionScript(self::ACTION_REMOVE, $userId),
				],
			],
			// The grid titles the whole row with a double click and names the row checkbox after the same title.
			'default_action' => [
				'title' => (string)$item['userName'],
				'onclick' => $editScript,
			],
			'attrs' => [
				'data-quota-row' => Json::encode($item),
				'data-quota-total' => (string)$total,
				'data-testid' => self::ROW_TEST_ID . '-' . $userId,
			],
		];
	}

	private function buildActionScript(string $action, int $userId): string
	{
		return sprintf(
			"BX.Event.EventEmitter.emit('%s', new BX.Event.BaseEvent({ data: { action: '%s', userId: %d } }))",
			self::ROW_ACTION_EVENT,
			$action,
			$userId,
		);
	}

	private function renderEmployee(array $item): string
	{
		$position = '';
		if ($item['userPosition'] !== null)
		{
			$position =
				'<div class="' . self::CELL_CLASS . '__position"'
				. $this->rowTestId('position') . '>'
				. HtmlFilter::encode($item['userPosition'])
				. '</div>'
			;
		}

		return
			'<div class="' . self::CELL_CLASS . '__employee"' . $this->rowTestId('employee') . '>'
			. $this->renderAvatar($item['userAvatar'], (string)$item['userName'])
			. '<div class="' . self::CELL_CLASS . '__identity">'
			. '<a class="' . self::CELL_CLASS . '__profile" data-quota-profile-link'
			. ' href="' . HtmlFilter::encode($this->buildProfileUrl((int)$item['userId'])) . '"'
			. $this->rowTestId('profile-link') . '>'
			. '<span class="' . self::CELL_CLASS . '__name"' . $this->rowTestId('name') . '>'
			. HtmlFilter::encode($item['userName'])
			. '</span></a>'
			. $position
			. '</div></div>'
		;
	}

	/**
	 * Without a photo the client draws the initials of the name into the empty avatar, as the
	 * selector of employees does, so the name travels with it.
	 */
	private function renderAvatar(?string $avatar, string $userName): string
	{
		if ($avatar === null || $avatar === '')
		{
			return
				'<span class="' . self::CELL_CLASS . '__avatar --empty" aria-hidden="true"'
				. ' data-quota-avatar-name="' . HtmlFilter::encode($userName) . '"'
				. $this->rowTestId('avatar') . '></span>'
			;
		}

		return
			'<img class="' . self::CELL_CLASS . '__avatar" src="' . HtmlFilter::encode($avatar) . '"'
			. ' alt="" aria-hidden="true"' . $this->rowTestId('avatar') . '>'
		;
	}

	private function buildProfileUrl(int $userId): string
	{
		return str_ireplace(UserProfilePathTemplate::USER_ID_PLACEHOLDER, (string)$userId, $this->profilePathTemplate);
	}

	private function renderDepartment(array $item): string
	{
		$names = array_column($item['departments'] ?? [], 'name');

		return
			'<div class="' . self::CELL_CLASS . '__department"' . $this->rowTestId('department') . '>'
			. HtmlFilter::encode(implode(', ', $names))
			. '</div>'
		;
	}

	private function renderQuota(array $item): string
	{
		return
			'<div class="' . self::CELL_CLASS . '__limit"' . $this->rowTestId('limit') . '>'
			. HtmlFilter::encode($this->sizes->format((int)$item['quotaSize']))
			. '</div>'
		;
	}

	private function renderUsed(array $item): string
	{
		if ($this->isUsageUnknown($item))
		{
			return
				'<div class="' . self::CELL_CLASS . '__used --calculating"' . $this->rowTestId('used') . '>'
				. '<span class="' . self::CELL_CLASS . '__spinner"' . $this->rowTestId('spinner')
				. ' aria-hidden="true"></span>'
				. HtmlFilter::encode(Loc::getMessage('DISK_QUOTA_GRID_ROWS_CALCULATING'))
				. '</div>'
			;
		}

		$modifier = $item['fillStatus'] === QuotaListCriteria::FILL_EXCEEDED ? ' --over' : '';

		return
			'<div class="' . self::CELL_CLASS . '__used' . $modifier . '"' . $this->rowTestId('used') . '>'
			. HtmlFilter::encode($this->sizes->format((int)$item['usedSize']))
			. '</div>'
		;
	}

	private function renderUsage(array $item): string
	{
		$fillStatus = (string)$item['fillStatus'];
		$bar = $this->isUsageUnknown($item) || !isset(self::FILL_ICONS[$fillStatus])
			? $this->renderUnknownBar()
			: $this->renderKnownBar($item, $fillStatus)
		;

		return
			'<div class="' . self::CELL_CLASS . '__fill"' . $this->rowTestId('fill') . '>'
			. '<div class="' . self::CELL_CLASS . '__bar"' . $this->barTestId('box') . '>'
			. $bar
			. '</div></div>'
		;
	}

	private function renderUnknownBar(): string
	{
		return
			'<div class="' . self::CELL_CLASS . '__skeleton"' . $this->barTestId('skeleton') . '></div>'
			. '<visually-hidden' . $this->barTestId('share') . '>'
			. HtmlFilter::encode(Loc::getMessage('DISK_QUOTA_GRID_ROWS_FILL_CALCULATING_ARIA'))
			. '</visually-hidden>'
		;
	}

	private function renderKnownBar(array $item, string $fillStatus): string
	{
		$isAlert = $fillStatus !== QuotaListCriteria::FILL_WITHIN;
		$alertModifier = $isAlert ? ' --alert' : '';
		$limitWidth = $this->calculateLimitZoneWidth((int)$item['usedSize'], (int)$item['quotaSize']);
		$reserveWidth = $fillStatus === QuotaListCriteria::FILL_EXCEEDED ? (int)self::FULL_PERCENT : 0;
		$statusText = $this->getFillStatusText($item, $fillStatus);

		$track =
			'<div class="' . self::CELL_CLASS . '__track" aria-hidden="true"' . $this->barTestId('track') . '>'
			. '<div class="' . self::CELL_CLASS . '__zone --limit"' . $this->barTestId('limit-zone') . '>'
			. '<div class="' . self::CELL_CLASS . '__zone-fill' . $alertModifier . '"'
			. ' style="width:' . $limitWidth . '%"></div>'
			. '</div>'
			. '<div class="' . self::CELL_CLASS . '__zone --reserve"' . $this->barTestId('reserve-zone') . '>'
			. '<div class="' . self::CELL_CLASS . '__zone-fill --alert" style="width:' . $reserveWidth . '%"></div>'
			. '</div>'
			. '<div class="' . self::CELL_CLASS . '__limit-line"' . $this->barTestId('limit-line') . '></div>'
			. '</div>'
		;

		$status =
			'<div class="' . self::CELL_CLASS . '__status' . $alertModifier . '" aria-hidden="true"'
			. $this->barTestId('status') . '>'
			. '<span class="' . self::CELL_CLASS . '__status-icon ui-icon-set --' . self::FILL_ICONS[$fillStatus] . '"'
			. $this->barTestId('status-icon') . '></span>'
			. HtmlFilter::encode($statusText)
			. '</div>'
		;

		$statusForReading = Loc::getMessage('DISK_QUOTA_GRID_ROWS_FILL_STATUS_ARIA', ['#STATUS#' => $statusText]);
		$shareForReading = Loc::getMessage(
			'DISK_QUOTA_GRID_ROWS_FILL_PERCENT_ARIA',
			['#PERCENT#' => (string)(int)($item['usagePercent'] ?? 0)],
		);

		return
			$track
			. $status
			. '<visually-hidden' . $this->barTestId('status-text') . '>'
			. HtmlFilter::encode($statusForReading)
			. '</visually-hidden>'
			. '<visually-hidden' . $this->barTestId('share') . '>'
			. HtmlFilter::encode($shareForReading)
			. '</visually-hidden>'
		;
	}

	private function getFillStatusText(array $item, string $fillStatus): string
	{
		if ($fillStatus === QuotaListCriteria::FILL_EXCEEDED)
		{
			return (string)Loc::getMessage(
				'DISK_QUOTA_GRID_ROWS_FILL_EXCEEDED',
				['#SIZE#' => $this->sizes->format((int)$item['usedSize'] - (int)$item['quotaSize'])],
			);
		}

		return (string)Loc::getMessage(
			$fillStatus === QuotaListCriteria::FILL_REACHED
				? 'DISK_QUOTA_GRID_ROWS_FILL_REACHED'
				: 'DISK_QUOTA_GRID_ROWS_FILL_WITHIN'
		);
	}

	private function calculateLimitZoneWidth(int $usedSize, int $quotaSize): float
	{
		if ($quotaSize <= 0)
		{
			return 0.0;
		}

		return min(round($usedSize * self::FULL_PERCENT / $quotaSize, 2), self::FULL_PERCENT);
	}

	private function isUsageUnknown(array $item): bool
	{
		return $item['usedSize'] === null || $item['usageStatus'] === UsageStatus::Calculating->value;
	}

	private function rowTestId(string $part): string
	{
		return ' data-testid="' . self::ROW_TEST_ID . '-' . $part . '"';
	}

	private function barTestId(string $part): string
	{
		return ' data-testid="' . self::BAR_TEST_ID . '-' . $part . '"';
	}
}
