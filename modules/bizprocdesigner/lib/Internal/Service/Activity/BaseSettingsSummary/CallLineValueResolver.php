<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity\BaseSettingsSummary;

use Bitrix\BizprocDesigner\Internal\Integration\Voximplant\CallLineProvider;
use Bitrix\Main\Engine\CurrentUser;

/**
 * Caption of the line of a call trigger (`LINE_NUMBER`). The form loads the lines only with voximplant and for
 * someone who may create automation on the document type, and so does the summary, in the view mode too.
 *
 * Only a line with a name of its own is named: a SIP connection and a REST application. The caption of a rented,
 * a linked, an external SIP line and of a number of a REST application is a phone number, and a number is never
 * shown: such a line, as an unknown one, gives no item.
 *
 * Not final: the rights check is a seam a test replaces ({@see self::canCreateAutomation()}).
 */
class CallLineValueResolver implements ValueResolver
{
	private const FIELD = 'LINE_NUMBER';
	private const LABEL_CODE = 'CALL_LINE';
	private const TYPE_SIP = 'SIP';
	private const TYPE_REST = 'REST';
	private const REST_APP_PREFIX = 'REST_APP:';

	private ?bool $canCreateAutomation = null;
	private ?string $rightsKey = null;

	public function __construct(
		private readonly ?int $userId = null,
		private readonly CallLineProvider $provider = new CallLineProvider(),
		private readonly SummaryCatalog $catalog = new SummaryCatalog(),
	) {}

	public function resolve(array $property, array $values, array $documentType, array $map = []): ?SummaryItem
	{
		$lineNumber = $values[self::FIELD] ?? null;
		if (!is_scalar($lineNumber) || trim((string)$lineNumber) === '')
		{
			return null;
		}

		$lineNumber = trim((string)$lineNumber);
		$label = $this->catalog->getLabel(self::LABEL_CODE) ?? (string)($property['Name'] ?? '');
		if (\CBPActivity::isExpression($lineNumber))
		{
			return new SummaryItem($label, '', SummaryItemState::Runtime);
		}

		if (!$this->provider->isAvailable() || !$this->checkRights($documentType))
		{
			return null;
		}

		$line = $this->provider->getLines()[$lineNumber] ?? null;
		$caption = is_array($line) ? $this->findOwnName($line, $lineNumber) : null;

		return $caption === null ? null : new SummaryItem($label, $caption, SummaryItemState::Value);
	}

	/** Whether the user may create automation on the type, as the loader of the lines of the form checks. */
	protected function canCreateAutomation(int $userId, array $documentType): bool
	{
		if (count($documentType) < 3)
		{
			return false;
		}

		return (bool)\CBPDocument::CanUserOperateDocumentType(
			\CBPCanUserOperateOperation::CreateAutomation,
			$userId,
			array_slice(array_values($documentType), 0, 3),
			['DocumentCategoryId' => $documentType[3] ?? 0],
		);
	}

	private function checkRights(array $documentType): bool
	{
		$userId = $this->userId ?? (int)CurrentUser::get()->getId();
		if ($userId <= 0)
		{
			return false;
		}

		$key = $userId . '|' . implode('|', array_map('strval', $documentType));
		if ($this->rightsKey !== $key)
		{
			$this->rightsKey = $key;
			$this->canCreateAutomation = $this->canCreateAutomation($userId, $documentType);
		}

		return (bool)$this->canCreateAutomation;
	}

	private function findOwnName(array $line, string $lineNumber): ?string
	{
		$type = (string)($line['TYPE'] ?? '');
		$isSipConnection = $type === self::TYPE_SIP && empty($line['PARENT_ID']);
		$isRestApplication = $type === self::TYPE_REST && str_starts_with($lineNumber, self::REST_APP_PREFIX);
		if (!$isSipConnection && !$isRestApplication)
		{
			return null;
		}

		$name = trim((string)($line['SHORT_NAME'] ?? ''));

		return $name === '' || $name === $lineNumber ? null : $name;
	}
}
