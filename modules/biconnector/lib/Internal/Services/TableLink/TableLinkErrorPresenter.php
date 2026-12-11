<?php

namespace Bitrix\BIConnector\Internal\Services\TableLink;

use Bitrix\BIConnector\Superset\Error\UserFacingError;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;

/**
 * Turns an error of a link between table rows into a phrase the interface shows as is.
 *
 * The code stays as it was, so the interface can still tell the errors apart. The data of the error points at the
 * child table of the change and at the side of the link the error is about: the table itself or its parent.
 */
final class TableLinkErrorPresenter
{
	public const SIDE_TABLE = 'table';
	public const SIDE_PARENT = 'parent';

	private const PHRASE_PREFIX = 'BICONNECTOR_TABLE_LINK_ERROR_';
	private const PHRASE_UNKNOWN = 'BICONNECTOR_TABLE_LINK_ERROR_UNKNOWN';
	private const PHRASE_SOURCE_NOT_SUPPORTED_PARENT = 'BICONNECTOR_TABLE_LINK_ERROR_SOURCE_NOT_SUPPORTED_PARENT';
	private const PHRASE_TYPE_PREFIX = 'BICONNECTOR_TABLE_LINK_TYPE_';
	private const PHRASE_TYPE_OTHER = 'BICONNECTOR_TABLE_LINK_TYPE_OTHER';

	/** Codes that are reasons why a table or a field is not offered rather than errors of a change. */
	private const REASON_PHRASES = [
		TableLinkError::FIELD_TYPE => 'BICONNECTOR_TABLE_LINK_REASON_FIELD_TYPE',
		TableLinkError::PARENT_HAS_CHILDREN => 'BICONNECTOR_TABLE_LINK_REASON_PARENT_HAS_CHILDREN',
	];

	/** Codes about the request as a whole: they point at no side of a link. */
	private const REQUEST_CODES = [
		TableLinkError::FEATURE_DISABLED,
		TableLinkError::ACCESS_DENIED,
	];

	private const TYPES = ['int', 'double', 'string', 'date', 'datetime'];

	/** Keys of the data of an error that the interface gets as they are. */
	private const PASSED_KEYS = ['fieldCode', 'source', 'limit'];

	private readonly TableTitleReader $titleReader;

	/** @var array<string, string>|null */
	private ?array $titles = null;

	public function __construct(?TableTitleReader $titleReader = null)
	{
		$this->titleReader = $titleReader ?? new TableTitleReader();
	}

	/**
	 * @param Error $error An error of the link service or of the change.
	 * @param string|null $tableCode The child table of the change.
	 * @param string|null $parentTableCode The parent table of the change: an error about it gets side 'parent'.
	 */
	public function present(Error $error, ?string $tableCode = null, ?string $parentTableCode = null): UserFacingError
	{
		$code = (string)$error->getCode();

		return new UserFacingError(
			$this->getMessage($error, $parentTableCode, $tableCode),
			$code,
			$this->buildCustomData($error, $tableCode, $parentTableCode),
		);
	}

	/**
	 * A reason why a table or a field is not offered.
	 *
	 * @return array{code: string, message: string, side: string}
	 */
	public function reason(Error $error, ?string $parentTableCode = null): array
	{
		return [
			'code' => (string)$error->getCode(),
			'message' => $this->getMessage($error, $parentTableCode),
			'side' => $this->getSide($error, $parentTableCode),
		];
	}

	/**
	 * @param string $type FIELD_TYPE or FIELD_TYPE_EX of a field.
	 */
	public function typeName(string $type): string
	{
		$phraseId = in_array($type, self::TYPES, true)
			? self::PHRASE_TYPE_PREFIX . mb_strtoupper($type)
			: self::PHRASE_TYPE_OTHER
		;

		return (string)Loc::getMessage($phraseId);
	}

	private function getMessage(Error $error, ?string $parentTableCode, ?string $tableCode = null): string
	{
		$data = $this->getErrorData($error);
		$sideTableCode = isset($data['tableCode']) ? (string)$data['tableCode'] : $tableCode;

		$message = Loc::getMessage(
			$this->getPhraseId($error, $parentTableCode),
			[
				'#TABLE#' => $sideTableCode === null ? '' : $this->getTableTitle($sideTableCode),
				'#FIELD#' => (string)($data['fieldCode'] ?? ''),
				'#LIMIT#' => (string)($data['limit'] ?? ''),
			],
		);

		return (string)($message ?? Loc::getMessage(self::PHRASE_UNKNOWN));
	}

	private function getPhraseId(Error $error, ?string $parentTableCode): string
	{
		$code = (string)$error->getCode();
		if (!in_array($code, TableLinkError::getCodes(), true))
		{
			return self::PHRASE_UNKNOWN;
		}

		if (isset(self::REASON_PHRASES[$code]))
		{
			return self::REASON_PHRASES[$code];
		}

		if (
			$code === TableLinkError::SOURCE_NOT_SUPPORTED
			&& $this->getSide($error, $parentTableCode) === self::SIDE_PARENT
		)
		{
			return self::PHRASE_SOURCE_NOT_SUPPORTED_PARENT;
		}

		return self::PHRASE_PREFIX . mb_substr($code, mb_strlen('TABLE_LINK_'));
	}

	private function buildCustomData(Error $error, ?string $tableCode, ?string $parentTableCode): ?array
	{
		$code = (string)$error->getCode();
		if (in_array($code, self::REQUEST_CODES, true))
		{
			return null;
		}

		$data = $this->getErrorData($error);
		$tableCode ??= isset($data['tableCode']) ? (string)$data['tableCode'] : null;

		if ($code === TableLinkError::PAYLOAD_INVALID)
		{
			return $tableCode === null ? null : ['tableCode' => $tableCode];
		}

		if ($code === TableLinkError::TOO_MANY_TABLES)
		{
			return isset($data['limit']) ? ['limit' => $data['limit']] : null;
		}

		$customData = [
			'tableCode' => $tableCode,
			'side' => $this->getSide($error, $parentTableCode),
		];
		foreach (self::PASSED_KEYS as $key)
		{
			if (isset($data[$key]))
			{
				$customData[$key] = $data[$key];
			}
		}

		return $customData;
	}

	private function getSide(Error $error, ?string $parentTableCode): string
	{
		$errorTableCode = $this->getErrorData($error)['tableCode'] ?? null;

		return $parentTableCode !== null && $errorTableCode === $parentTableCode
			? self::SIDE_PARENT
			: self::SIDE_TABLE
		;
	}

	private function getErrorData(Error $error): array
	{
		$data = $error->getCustomData();

		return is_array($data) ? $data : [];
	}

	private function getTableTitle(string $tableCode): string
	{
		$this->titles ??= $this->titleReader->getTitles();

		return $this->titles[$tableCode] ?? $tableCode;
	}
}
