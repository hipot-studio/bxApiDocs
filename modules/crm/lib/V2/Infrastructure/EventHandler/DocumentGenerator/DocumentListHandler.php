<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\EventHandler\DocumentGenerator;

use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Integration\DocumentGenerator\DataProvider\CrmEntityDataProvider;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\DocumentGenerator\Model\DocumentTable;
use Bitrix\Main\Engine\Action;
use Bitrix\Main\Engine\Response\Converter;
use Bitrix\Main\Engine\Response\DataType\Page;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Errorable;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Loader;

/**
 * The list of the documents of the module of the documents (`documentgenerator.api.document.list`) gives the
 * values typed into a document. A document of a record whose client is closed to the reader is closed to him, and
 * its values may tell that client: its row stays, the values do not - the way the list of CRM gives it
 * ({@see \Bitrix\Crm\Controller\DocumentGenerator\Document::listAction()}, which cuts its rows here too).
 *
 * The events are the ones the platform sends before and after every action of a controller; only the list is read
 * here. Before the list, a reader who may have something closed is refused a list that names anything but the own
 * fields of a document by their plain names, and a condition or an order by the values ({@see self::refusalOf()}).
 *
 * @internal
 */
final class DocumentListHandler
{
	public const EVENT_TYPE = 'Bitrix\DocumentGenerator\Controller\Document::onAfterAction';
	public const EVENT_TYPE_BEFORE = 'Bitrix\DocumentGenerator\Controller\Document::onBeforeAction';

	private const ACTION_LIST = 'list';
	private const FIELD_VALUES = 'values';
	private const FIELD_LOGIC = 'LOGIC';
	/** The own fields of a document the list gives (`DocumentTable`, as the module names them to the ORM). */
	private const LISTED_FIELDS = [
		'ID', 'TITLE', 'NUMBER', 'TEMPLATE_ID', 'PROVIDER', 'VALUE', 'FILE_ID', 'IMAGE_ID', 'PDF_ID',
		'CREATE_TIME', 'UPDATE_TIME', 'CREATED_BY', 'UPDATED_BY',
	];
	private const LISTED_VALUES = 'VALUES';
	private const SELECT_ALL = '*';

	public static function onBeforeAction(Event $event): ?EventResult
	{
		$action = $event->getParameter('action');
		if (!$action instanceof Action || mb_strtolower($action->getName()) !== self::ACTION_LIST)
		{
			return null;
		}

		$arguments = $action->getArguments();
		$refusal = self::refusalOf($arguments);
		if ($refusal === null || !self::mayCloseAnythingTo(self::readerId()))
		{
			return null;
		}

		$errors = new class(new Error(
			$refusal,
			ErrorCode::INVALID_ARG_VALUE,
		)) implements Errorable {
			private ErrorCollection $errors;

			public function __construct(Error $error)
			{
				$this->errors = new ErrorCollection([$error]);
			}

			public function getErrors(): array
			{
				return $this->errors->toArray();
			}

			public function getErrorByCode($code): ?Error
			{
				return $this->errors->getErrorByCode($code);
			}
		};

		return new EventResult(EventResult::ERROR, null, 'crm', $errors);
	}

	public static function onAfterAction(Event $event): void
	{
		$action = $event->getParameter('action');
		$page = $event->getParameter('result');
		if (
			!$action instanceof Action
			|| mb_strtolower($action->getName()) !== self::ACTION_LIST
			|| !$page instanceof Page
		)
		{
			return;
		}

		$items = [];
		foreach ($page->getItems() as $key => $document)
		{
			$items[$key] = $document;
		}
		foreach (self::withoutClosedValues($items, self::readerId()) as $key => $document)
		{
			$page->offsetSet($key, $document);
		}
	}

	/**
	 * The rows of a list of the documents (as the module of the documents gives them: `id`, `provider`, `value`,
	 * `values`) whose values are closed to the reader, with no values. A row carries only the fields the list was
	 * asked for: the record of a row with no `provider` and `value` is read by its `id` - one query for the page; a row
	 * with neither tells no record, and its values are given to nobody who may have something closed.
	 *
	 * @param array<int|string, mixed> $rows
	 * @return array<int|string, array> the rows to replace, by their keys
	 */
	public static function withoutClosedValues(array $rows, int $readerId): array
	{
		$withValues = array_filter($rows, static fn ($row): bool => is_array($row) && !empty($row[self::FIELD_VALUES]));
		if ($withValues === [] || !self::mayCloseAnythingTo($readerId))
		{
			return [];
		}

		$sources = [];
		$idsToRead = [];
		foreach ($withValues as $key => $row)
		{
			if (!empty($row['provider']) && !empty($row['value']))
			{
				$sources[$key] = [(string)$row['provider'], $row['value']];
			}
			elseif ((int)($row['id'] ?? 0) > 0)
			{
				$idsToRead[$key] = (int)$row['id'];
			}
		}
		$sources += self::sourcesOf($idsToRead);
		self::readPipelinesOfRecords($sources, $readerId);

		$closed = [];
		$cut = [];
		foreach ($withValues as $key => $row)
		{
			$source = $sources[$key] ?? null;
			$sourceKey = $source === null ? null : $source[0] . '|' . $source[1];
			$isClosed = $source === null
				|| ($closed[$sourceKey] ??= self::isSourceClosedTo($source[0], $source[1], $readerId))
			;
			if ($isClosed)
			{
				$row[self::FIELD_VALUES] = [];
				$cut[$key] = $row;
			}
		}

		return $cut;
	}

	/**
	 * @param array<int|string, int> $idsToRead
	 * @return array<int|string, array{0: string, 1: mixed}>
	 */
	private static function sourcesOf(array $idsToRead): array
	{
		if ($idsToRead === [])
		{
			return [];
		}

		$byId = [];
		$rows = DocumentTable::getList([
			'select' => ['ID', 'PROVIDER', 'VALUE'],
			'filter' => ['@ID' => array_values(array_unique($idsToRead))],
		]);
		while ($row = $rows->fetch())
		{
			if (!empty($row['PROVIDER']) && !empty($row['VALUE']))
			{
				$byId[(int)$row['ID']] = [(string)$row['PROVIDER'], $row['VALUE']];
			}
		}

		$sources = [];
		foreach ($idsToRead as $key => $id)
		{
			if (isset($byId[$id]))
			{
				$sources[$key] = $byId[$id];
			}
		}

		return $sources;
	}

	private static function isSourceClosedTo(string $providerClassName, mixed $value, int $readerId): bool
	{
		return is_a($providerClassName, CrmEntityDataProvider::class, true)
			&& CrmEntityDataProvider::isSourceClosedTo($providerClassName, $value, $readerId)
		;
	}

	/**
	 * The pipelines of the records of the documents of a page, read at once: the records of the rows may be many.
	 *
	 * @param array<int|string, array{0: string, 1: mixed}> $sources
	 */
	private static function readPipelinesOfRecords(array $sources, int $readerId): void
	{
		$ofCrm = [];
		foreach ($sources as [$providerClassName, $value])
		{
			if (is_a($providerClassName, CrmEntityDataProvider::class, true))
			{
				$ofCrm[$providerClassName . '|' . (is_scalar($value) ? $value : '')] = [$providerClassName, $value];
			}
		}
		CrmEntityDataProvider::readPipelinesOfSources(array_values($ofCrm), $readerId);
	}

	/**
	 * Why the list is refused to a reader who may have something closed, or null. Such a reader names in the list the
	 * own fields of a document alone, each by its plain name: an alias of the select or a chain of the ORM (through the
	 * template back to the documents) would put the values of a closed document under a name the cut of the answer
	 * does not know, or let a row tell a record that is not its own. A condition or an order by the values would tell
	 * them by the rows it picks or by their order; the values themselves may be selected - the answer cuts them.
	 *
	 * @param array<string, mixed> $arguments
	 */
	private static function refusalOf(array $arguments): ?string
	{
		$select = is_array($arguments['select'] ?? null) ? $arguments['select'] : [];
		foreach ($select as $key => $name)
		{
			if (!is_int($key))
			{
				return 'Invalid select: aliases are not allowed in select';
			}
			if (!is_string($name) || ($name !== self::SELECT_ALL && self::fieldOf($name) === null))
			{
				return 'Invalid select: field \'' . (is_string($name) ? $name : '') . '\' is not allowed in select';
			}
		}

		$filter = is_array($arguments['filter'] ?? null) ? $arguments['filter'] : [];
		$order = is_array($arguments['order'] ?? null) ? $arguments['order'] : [];

		return self::refusalOfConditions('filter', $filter) ?? self::refusalOfConditions('order', $order);
	}

	/**
	 * @param 'filter'|'order' $part
	 */
	private static function refusalOfConditions(string $part, array $conditions): ?string
	{
		foreach ($conditions as $key => $condition)
		{
			if (is_int($key))
			{
				if ($part === 'filter' && is_array($condition))
				{
					// A group of conditions.
					$refusal = self::refusalOfConditions($part, $condition);
					if ($refusal !== null)
					{
						return $refusal;
					}
				}
				// An order may name its fields by the values of a list: ['values'].
				if ($part === 'order')
				{
					$refusal = self::refusalOfName($part, is_string($condition) ? $condition : '');
					if ($refusal !== null)
					{
						return $refusal;
					}
				}

				continue;
			}
			if ($part === 'filter' && mb_strtoupper($key) === self::FIELD_LOGIC)
			{
				continue;
			}
			$refusal = self::refusalOfName($part, $part === 'filter' ? ltrim($key, '!=%<>@?*~') : $key);
			if ($refusal !== null)
			{
				return $refusal;
			}
		}

		return null;
	}

	private static function refusalOfName(string $part, string $name): ?string
	{
		$field = self::fieldOf($name);
		if ($field === self::LISTED_VALUES || mb_strtolower(str_replace('_', '', $name)) === self::FIELD_VALUES)
		{
			return "Invalid {$part}: field '" . self::FIELD_VALUES . "' is not allowed in {$part}";
		}

		return $field === null ? "Invalid {$part}: field '{$name}' is not allowed in {$part}" : null;
	}

	/**
	 * The own field of a document a name of the list stands for, or null. The module hands the ORM a name as it is or
	 * converted to the snake case (it converts the top level alone), so both are read.
	 */
	private static function fieldOf(string $name): ?string
	{
		$converted = (new Converter(Converter::TO_UPPER | Converter::TO_SNAKE))->process($name);
		foreach ([mb_strtoupper($name), is_string($converted) ? $converted : ''] as $field)
		{
			if ($field === self::LISTED_VALUES || in_array($field, self::LISTED_FIELDS, true))
			{
				return $field;
			}
		}

		return null;
	}

	private static function readerId(): int
	{
		return (int)Container::getInstance()->getContext()->getUserId();
	}

	/**
	 * Whether the settings of the portal may close anything to the reader: an administrator, a switch that is off and a
	 * portal with no rules are answered with no query.
	 */
	public static function mayCloseAnythingTo(int $readerId): bool
	{
		return $readerId > 0
			&& Loader::includeModule('documentgenerator')
			&& (new LegacyHistoryGuard())->mayCloseAnythingTo($readerId)
		;
	}
}
