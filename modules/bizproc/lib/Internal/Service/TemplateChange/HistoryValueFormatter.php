<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateChange;

use Bitrix\Bizproc\Activity\ExpressionLabelDictionaryBuilder;
use Bitrix\Bizproc\Activity\ReadableExpressionResolver;
use Bitrix\Bizproc\BaseType\Value;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Service\DocumentField\FieldValueFormatter;
use Bitrix\Main\Context;
use Bitrix\Main\Context\Culture;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;

/**
 * The text a line of the history tells a value of a setting by: names of users, labels of options and fields
 * instead of the codes the template stores. A list stays one text, a structure gives a text per its key.
 */
final class HistoryValueFormatter
{
	private const SUBKEY_SEPARATOR = '.';
	private const OPTION_FIELD_SEPARATOR = ':';
	private const LIST_SEPARATOR = ', ';
	private const USER_PATTERN = '/^user_(\d+)$/';
	private const INT_PATTERN = '/^-?\d+$/';
	private const DOUBLE_PATTERN = '/^-?\d+(?:\.\d+)?$/';

	private ?ReadableExpressionResolver $expressions = null;

	/** @var array<string, array>|null */
	private ?array $fieldTypes = null;

	/** @var array{users: array<int, string>, options: array<string, string>} */
	private array $usedLabels = ['users' => [], 'options' => []];

	private ?self $previous = null;

	/** @var array<string, self> */
	private array $byDocumentType = [];

	/** @var array<string, string> */
	private array $liveUserNames = [];

	private ?array $usersToPrefetch = null;

	/**
	 * A label of an option is kept under its field and its code: two fields may give one code different labels.
	 *
	 * @param array{users?: array<int, string>, options?: array<string, string>}|null $labels labels kept with a
	 *     snapshot; they win over the ones the portal tells now
	 * @param array{users?: array<int, string>, options?: array<string, string>}|null $previousLabels labels of
	 *     the previous side of a comparison when it was published apart from the next one, see {@see previous()}
	 * @param Culture|null $culture dates and numbers are told by it; the culture of the hit by default
	 */
	public function __construct(
		private readonly array $documentType,
		private readonly ?array $labels = null,
		private readonly ?array $previousLabels = null,
		private ?Culture $culture = null,
	)
	{
		$this->culture ??= Context::getCurrent()?->getCulture();
	}

	/**
	 * The formatter of the values of the previous side of a comparison: each side is told by the labels of the
	 * moment it was published.
	 */
	public function previous(): self
	{
		if ($this->previousLabels === null)
		{
			return $this;
		}

		if ($this->previous === null)
		{
			$this->previous = new self($this->documentType, $this->previousLabels, culture: $this->culture);
			$this->previous->usersToPrefetch = $this->usersToPrefetch;
		}

		return $this->previous;
	}

	/**
	 * The formatter of the values a node keeps on a document type of its own, with the labels of this one: an
	 * expression of a field is resolved by the document the node runs on, not by the one of the template.
	 */
	public function forDocumentType(array $documentType): self
	{
		if ($documentType === $this->documentType)
		{
			return $this;
		}

		$key = serialize($documentType);
		if (!isset($this->byDocumentType[$key]))
		{
			$formatter = new self($documentType, $this->labels, $this->previousLabels, $this->culture);
			$formatter->usersToPrefetch = $this->usersToPrefetch;
			$this->byDocumentType[$key] = $formatter;
		}

		return $this->byDocumentType[$key];
	}

	/**
	 * The users of the values are read by one query when the first name is not found in the labels.
	 */
	public function prefetchUsersOnDemand(array $values): void
	{
		$this->usersToPrefetch = $values;
	}

	/**
	 * @param array{type?: mixed, options?: mixed, field?: string}|null $descriptor passport of the setting
	 * @return array<string, string> text by the key of a part of the value, '' for the value as a whole
	 */
	public function format(mixed $value, ?array $descriptor): array
	{
		if ($value === null)
		{
			return [];
		}

		if (!is_array($value) || array_is_list($value))
		{
			return ['' => $this->formatList($value, $descriptor)];
		}

		$texts = [];
		foreach ($value as $key => $part)
		{
			foreach ($this->format($part, $descriptor) as $subkey => $text)
			{
				$texts[$subkey === '' ? (string)$key : $key . self::SUBKEY_SEPARATOR . $subkey] = $text;
			}
		}

		return $texts;
	}

	/**
	 * The name the document of the template gives a type of a field; a type it does not know keeps its code.
	 */
	public function typeName(string $type): string
	{
		$name = $this->fieldTypes()[$type]['Name'] ?? null;

		return is_string($name) && !\CBPHelper::isEmptyValue($name) ? $name : $type;
	}

	/**
	 * A text the editor keeps as BBCode, read the way a person sees it.
	 */
	public static function plainText(?string $text): ?string
	{
		return $text === null ? null : trim(\CTextParser::clearAllTags($text));
	}

	/**
	 * @return array{users: array<int, string>, options: array<string, string>}
	 */
	public function getUsedLabels(): array
	{
		$labels = $this->usedLabels;
		foreach ($this->byDocumentType as $formatter)
		{
			$used = $formatter->getUsedLabels();
			$labels['users'] += $used['users'];
			$labels['options'] += $used['options'];
		}

		return $labels;
	}

	private function formatList(mixed $value, ?array $descriptor): string
	{
		if (!is_array($value))
		{
			return $this->formatScalar($value, $descriptor);
		}

		$texts = [];
		foreach ($value as $part)
		{
			$texts[] = $this->formatList($part, $descriptor);
		}

		return implode(self::LIST_SEPARATOR, $texts);
	}

	private function formatScalar(mixed $value, ?array $descriptor): string
	{
		if (is_bool($value))
		{
			return $this->yesNo($value);
		}

		if (!is_scalar($value))
		{
			return '';
		}

		$text = (string)$value;
		$text = match ($descriptor['type'] ?? null)
		{
			FieldType::BOOL => in_array($text, ['Y', 'N'], true) ? $this->yesNo($text === 'Y') : $text,
			FieldType::SELECT, FieldType::INTERNALSELECT => $this->optionLabel($text, $descriptor),
			FieldType::USER => $this->userName($text),
			default => $text,
		};

		if (str_contains($text, '{'))
		{
			return $this->expressions()->resolve($text)->text;
		}

		return match ($descriptor['type'] ?? null)
		{
			FieldType::DATE => $this->formatDate($text, false),
			FieldType::DATETIME => $this->formatDate($text, true),
			FieldType::INT => preg_match(self::INT_PATTERN, $text) === 1 ? $this->formatNumber($text) : $text,
			FieldType::DOUBLE => preg_match(self::DOUBLE_PATTERN, $text) === 1 ? $this->formatNumber($text) : $text,
			default => $text,
		};
	}

	/**
	 * The wall-clock time of the value, as the setting itself shows it.
	 */
	private function formatDate(string $text, bool $withTime): string
	{
		if ($this->culture === null || $text === '')
		{
			return $text;
		}

		$date = $withTime ? new Value\DateTime($text) : new Value\Date($text);
		if ($date->getTimestamp() === null)
		{
			return $text;
		}

		$format = $withTime ? DateTime::getFormat($this->culture) : Date::getFormat($this->culture);

		return date($format, $date->getTimestamp() + $date->getOffset());
	}

	/**
	 * The digits are kept as written, a float would lose them: a rounded value could hide a change.
	 */
	private function formatNumber(string $number): string
	{
		if ($this->culture === null)
		{
			return $number;
		}

		[$integer, $fraction] = array_pad(explode('.', $number, 2), 2, null);
		$sign = str_starts_with($integer, '-') ? '-' : '';
		$digits = ltrim(substr($integer, strlen($sign)), '0');
		$thousandsSeparator = (string)$this->culture->getNumberThousandsSeparator();
		$grouped = strrev(implode(strrev($thousandsSeparator), str_split(strrev($digits === '' ? '0' : $digits), 3)));

		if ($fraction === null)
		{
			return $sign . $grouped;
		}

		return $sign . $grouped . $this->culture->getNumberDecimalSeparator() . $fraction;
	}

	private function yesNo(bool $value): string
	{
		return Loc::getMessage($value ? 'MAIN_YES' : 'MAIN_NO') ?? ($value ? 'Y' : 'N');
	}

	private function optionLabel(string $code, array $descriptor): string
	{
		$field = $descriptor['field'] ?? null;
		$key = is_string($field) ? $field . self::OPTION_FIELD_SEPARATOR . $code : $code;
		$options = $descriptor['options'] ?? null;

		$label = $this->labels['options'][$key] ?? (is_array($options) ? ($options[$code] ?? null) : null);
		if (!is_scalar($label) || \CBPHelper::isEmptyValue($label))
		{
			return $code;
		}

		$this->usedLabels['options'][$key] = (string)$label;

		return (string)$label;
	}

	private function userName(string $user): string
	{
		if (preg_match(self::USER_PATTERN, $user, $matches) !== 1)
		{
			return $this->liveUserName($user);
		}

		$userId = (int)$matches[1];
		$name = $this->labels['users'][$userId] ?? $this->liveUserName($user);
		$this->usedLabels['users'][$userId] = $name;

		return $name;
	}

	private function liveUserName(string $user): string
	{
		if ($this->usersToPrefetch !== null)
		{
			FieldValueFormatter::prefetchUsers($this->usersToPrefetch);
			$this->usersToPrefetch = null;
		}

		return $this->liveUserNames[$user]
			??= (string)\CBPHelper::usersArrayToString($user, null, $this->documentType, false)
		;
	}

	/**
	 * A document type that cannot be resolved still names the base types.
	 */
	private function fieldTypes(): array
	{
		if ($this->fieldTypes !== null)
		{
			return $this->fieldTypes;
		}

		try
		{
			$types = \CBPRuntime::getRuntime()->getDocumentService()->getDocumentFieldTypes($this->documentType);
		}
		catch (\Throwable)
		{
			$types = null;
		}

		return $this->fieldTypes = is_array($types) ? $types : \CBPHelper::getDocumentFieldTypes();
	}

	private function expressions(): ReadableExpressionResolver
	{
		return $this->expressions ??= new ReadableExpressionResolver(
			$this->documentType,
			ExpressionLabelDictionaryBuilder::build([], []),
		);
	}
}
