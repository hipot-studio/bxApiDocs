<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Grid\McpToken\Row\Assembler;

use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Assembler\Field\ConnectedByFieldAssembler;
use Bitrix\AiAssistant\Service\McpTokenIssueService;
use Bitrix\Main\Grid\Row\RowAssembler;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Text\HtmlFilter;
use Bitrix\Main\Type\Date;

Loc::loadMessages(__FILE__);

final class McpTokenRowAssembler extends RowAssembler
{
	private const VISIBLE_SCOPES = 2;

	/**
	 * The same glyph per scope the issue form already shows, so a chip in the grid and a chip in the
	 * form of the same access read as the same thing. An access the form does not know keeps the
	 * form's own fallback.
	 */
	private const SCOPE_GLYPHS = [
		'mcp.tasks' => '--o-task',
		'mcp.crm' => '--o-crm',
		'mcp.users_chat' => '--o-chats',
		'mcp.hr' => '--o-structure-vertical',
		'mcp.invitations' => '--o-add-person',
		'mcp.mail' => '--o-mail',
		'mcp.bi' => '--o-graphs-diagram',
	];
	private const DEFAULT_SCOPE_GLYPH = '--o-department';

	/**
	 * A term ending within a week is counted down instead of being named by its date.
	 */
	private const EXPIRES_SOON_DAYS = 7;

	private ?array $scopeTitles = null;
	private ?\Bitrix\Main\Type\DateTime $now;

	/**
	 * @param \Bitrix\Main\Type\DateTime|null $now The moment every row is read against; the current
	 *                                            one unless a caller pins it.
	 */
	public function __construct(array $visibleColumnIds, ?\Bitrix\Main\Type\DateTime $now = null)
	{
		parent::__construct($visibleColumnIds);
		$this->now = $now === null ? null : $this->inUserTime($now);
	}

	protected function prepareFieldAssemblers(): array
	{
		return [];
	}

	public function prepareRows(array $rowsList): array
	{
		foreach ($rowsList as $index => $row)
		{
			$data = $row['data'];
			foreach ($this->getVisibleColumnIds() as $id)
			{
				$row['columns'][$id] = match ($id)
				{
					'TITLE' => HtmlFilter::encode((string)$data['TITLE']),
					'SCOPES' => $this->formatScopes($data['SCOPES']),
					'USER_ID' => $this->formatOwner($data),
					'CREATED_AT' => HtmlFilter::encode($this->formatDay($data['CREATED_AT'])),
					'LAST_ACTIVITY_AT' => $data['LAST_ACTIVITY_AT'] === null
						? '<span class="mcp-token-muted">'
							. HtmlFilter::encode((string)Loc::getMessage('AIASSISTANT_MCP_TOKEN_GRID_NO_ACTIVITY'))
							. '</span>'
						: HtmlFilter::encode($this->formatMoment($data['LAST_ACTIVITY_AT'])),
					'EXPIRES_AT' => $this->formatExpiration($data),
					default => '',
				};
			}
			$rowsList[$index] = $row;
		}

		return $rowsList;
	}

	private function formatScopes(array $scopes): string
	{
		if ($scopes === [])
		{
			// An empty list is an absence of access on a box and an issue without limits in the cloud.
			$message = PortalDetails::isBox()
				? 'AIASSISTANT_MCP_TOKEN_GRID_NO_SCOPES'
				: 'AIASSISTANT_MCP_TOKEN_GRID_UNRESTRICTED'
			;

			return HtmlFilter::encode((string)Loc::getMessage($message));
		}

		if ($this->scopeTitles === null)
		{
			// Display recorded scopes even when issuing them is no longer available.
			$catalog = (new McpTokenIssueService(biAvailabilityCheck: static fn(): bool => true))->getAvailableScopes();
			$this->scopeTitles = array_column($catalog, 'title', 'code');
		}

		$chips = [];
		foreach ($scopes as $scope)
		{
			$title = $this->scopeTitles[$scope] ?? $scope;
			$glyph = self::SCOPE_GLYPHS[$scope] ?? self::DEFAULT_SCOPE_GLYPH;
			$encodedTitle = HtmlFilter::encode($title);
			$chips[] = '<span class="mcp-server-access mcp-server-access--disabled mcp-token-chip">'
				. '<span class="mcp-server-access-icon"><i class="ui-icon-set ' . $glyph . '"></i></span>'
				// The chip clips a long caption, so the full one stays reachable on the element itself.
				. '<span class="mcp-server-access-text" title="' . $encodedTitle . '">'
				. $encodedTitle
				. '</span></span>'
			;
		}

		$html = '<span class="mcp-server-access-group">'
			. implode('', array_slice($chips, 0, self::VISIBLE_SCOPES))
			. '</span>'
		;
		if (count($chips) > self::VISIBLE_SCOPES)
		{
			$more = Loc::getMessage('AIASSISTANT_MCP_TOKEN_GRID_MORE_SCOPES');
			$html .= '<details class="mcp-token-more">'
				. '<summary data-testid="aiassistant-mcp-token-scopes-more">'
				. HtmlFilter::encode((string)$more)
				. '</summary>'
				. '<span class="mcp-server-access-group">'
				. implode('', array_slice($chips, self::VISIBLE_SCOPES))
				. '</span></details>'
			;
		}

		return $html;
	}

	private function formatOwner(array $data): string
	{
		if (!$data['OWNER_EXISTS'])
		{
			$name = Loc::getMessage('AIASSISTANT_MCP_TOKEN_GRID_OWNER_UNAVAILABLE', ['#ID#' => $data['USER_ID']]);
		}
		elseif (!$data['OWNER_ACTIVE'])
		{
			$name = Loc::getMessage('AIASSISTANT_MCP_TOKEN_GRID_OWNER_INACTIVE', ['#NAME#' => $data['OWNER_NAME']]);
		}
		else
		{
			$name = $data['OWNER_NAME'];
		}

		$rows = (new ConnectedByFieldAssembler(['connectedBy']))->prepareRows([
			['data' => ['authorization' => [
				'userId' => $data['OWNER_EXISTS'] ? $data['USER_ID'] : 0,
				'connectedBy' => (string)$name,
				'avatarId' => $data['OWNER_EXISTS'] ? ($data['OWNER_AVATAR_ID'] ?? null) : null,
				'avatarSrc' => $data['OWNER_EXISTS'] ? ($data['OWNER_AVATAR_SRC'] ?? null) : null,
			]]],
		]);

		return $rows[0]['data']['connectedBy'];
	}

	/**
	 * The kernel decides how a moment reads next to the current day, so the day boundary is its
	 * calendar logic and not an arithmetic of our own. Both the moment and the current day are taken
	 * in the reader's own time, and each of them is shifted exactly once.
	 */
	private function formatMoment(\Bitrix\Main\Type\DateTime $moment): string
	{
		$moment = $this->inUserTime($moment);

		return (string)FormatDate(
			[
				'today' => 'today, H:i',
				'yesterday' => 'yesterday, H:i',
				'tomorrow' => 'tomorrow, H:i',
				'' => $this->dayFormat($moment) . ', H:i',
			],
			$moment->getTimestamp(),
			$this->now()->getTimestamp(),
		);
	}

	/**
	 * A connection issued without a term has no date to read, an expired term is named as expired, a
	 * term about to end is counted down, and an ordinary one stays an ordinary date.
	 */
	private function formatExpiration(array $data): string
	{
		if ($data['EXPIRES_AT'] === null)
		{
			return HtmlFilter::encode((string)Loc::getMessage('AIASSISTANT_MCP_TOKEN_GRID_NEVER_EXPIRES'));
		}

		if ($data['IS_EXPIRED'])
		{
			return '<span class="mcp-token-expired">'
				. HtmlFilter::encode((string)Loc::getMessage('AIASSISTANT_MCP_TOKEN_GRID_EXPIRED', [
					'#DATE#' => $this->formatDay($data['EXPIRES_AT']),
				]))
				. '</span>'
			;
		}

		$daysLeft = $this->daysUntil($data['EXPIRES_AT']);
		if ($daysLeft > self::EXPIRES_SOON_DAYS)
		{
			return HtmlFilter::encode($this->formatDay($data['EXPIRES_AT']));
		}

		$text = $daysLeft === 0
			? Loc::getMessage('AIASSISTANT_MCP_TOKEN_GRID_EXPIRES_TODAY')
			: Loc::getMessagePlural('AIASSISTANT_MCP_TOKEN_GRID_EXPIRES_IN', $daysLeft, ['#COUNT#' => $daysLeft])
		;

		return '<span class="mcp-token-soon">' . HtmlFilter::encode((string)$text) . '</span>';
	}

	/**
	 * Whole days to the term, counted between calendar days of the reader's own time so an evening
	 * term does not read as a day less than it is.
	 */
	private function daysUntil(\Bitrix\Main\Type\DateTime $moment): int
	{
		$today = Date::createFromTimestamp($this->now()->getTimestamp());
		$diff = $today->getDiff(Date::createFromTimestamp($this->inUserTime($moment)->getTimestamp()));

		return $diff->invert === 1 ? 0 : (int)$diff->days;
	}

	private function formatDay(\Bitrix\Main\Type\DateTime $day): string
	{
		$day = $this->inUserTime($day);

		return (string)FormatDate($this->dayFormat($day), $day->getTimestamp(), $this->now()->getTimestamp());
	}

	/**
	 * The year is only worth reading when it is not the current one. Expects a moment already taken
	 * in the reader's time, so the turn of the year is theirs and not the server's.
	 */
	private function dayFormat(\Bitrix\Main\Type\DateTime $day): string
	{
		return $day->format('Y') === $this->now()->format('Y') ? 'j F' : 'j F Y';
	}

	/**
	 * The kernel's own shift into the reader's time, the same one `DateTime::toString()` applies; it
	 * mutates, so it always works on a copy.
	 */
	private function inUserTime(\Bitrix\Main\Type\DateTime $moment): \Bitrix\Main\Type\DateTime
	{
		if (!\CTimeZone::Enabled())
		{
			return $moment;
		}

		return (clone $moment)->toUserTime();
	}

	/**
	 * One moment for the whole assembled page, in the same time as every row of it.
	 */
	private function now(): \Bitrix\Main\Type\DateTime
	{
		return $this->now ??= $this->inUserTime(new \Bitrix\Main\Type\DateTime());
	}
}
