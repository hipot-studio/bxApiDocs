<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Repository;

use Bitrix\AiAssistant\RequestTemplate\Access\VisibilityScope;
use Bitrix\AiAssistant\RequestTemplate\Dto\TemplateDto;
use Bitrix\AiAssistant\RequestTemplate\Enum\TemplateType;
use Bitrix\AiAssistant\RequestTemplate\Model\RequestTemplateClusterTable;
use Bitrix\AiAssistant\RequestTemplate\Model\RequestTemplateTable;
use Bitrix\AiAssistant\RequestTemplate\Model\RequestTemplateTextTable;
use Bitrix\AiAssistant\RequestTemplate\Service\CatalogPresenter;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Web\Json;

/**
 * Reading of the catalog. Every query here is built on {@see VisibilityScope}, so a caller cannot
 * reach a record it is not allowed to see by forgetting a condition.
 *
 * A record is returned together with one text, chosen by the order the caller passes in: a system
 * record answers in the language of the interface, a personal one in the language it was written
 * in, which is what the contract asks for (PRD D-017).
 *
 * Only the texts of the languages the caller passes are read, and a list reads no whole instruction:
 * the head the database cuts off is enough for the preview. The whole text is read by findByKey().
 */
final class TemplateRepository
{
	/**
	 * Characters of an instruction a list reads. Well over the preview, so the whitespace the preview
	 * collapses rarely leaves the head short of it; when it does, that one text is read whole.
	 */
	private const LIST_HEAD_LENGTH = 4 * CatalogPresenter::PREVIEW_LENGTH;

	private const RECORD_FIELDS = [
		'ID',
		'TEMPLATE_KEY',
		'TYPE',
		'VERSION',
		'CLUSTER_CODE',
		'SORT',
		'IS_NEW',
		'IS_RECOMMENDED',
	];

	private readonly VisibilityScope $visibilityScope;

	public function __construct(?VisibilityScope $visibilityScope = null)
	{
		$this->visibilityScope = $visibilityScope ?? new VisibilityScope();
	}

	/**
	 * The records of a list. The instruction of a returned record may be only its head - enough for
	 * {@see CatalogPresenter::item()}, not for {@see CatalogPresenter::full()}.
	 *
	 * @param string[] $languages
	 * @param array<string, mixed> $filter field -> value, an array value meaning "one of"
	 * @return TemplateDto[]
	 */
	public function findVisible(int $userId, array $languages, array $filter = [], ?int $limit = null): array
	{
		return array_column($this->find($userId, $languages, $filter, $limit, false), 'template');
	}

	/**
	 * The record with its whole instruction.
	 *
	 * @param string[] $languages
	 */
	public function findByKey(int $userId, string $key, array $languages): ?TemplateDto
	{
		if ($key === '')
		{
			return null;
		}

		return $this->find($userId, $languages, ['TEMPLATE_KEY' => $key], 1, true)[0]['template'] ?? null;
	}

	/**
	 * A record is found by the very text it shows and by no other: the query narrows the set down
	 * to the rows of the languages the record may answer in and remembers which rows matched; a
	 * record is returned only when the row chosen for its output is one of them.
	 *
	 * @param string[] $languages
	 * @return TemplateDto[]
	 */
	public function searchVisible(int $userId, array $languages, string $query): array
	{
		$needle = trim($query);
		if ($needle === '' || $languages === [])
		{
			return [];
		}

		$pattern = '%' . $this->escapeLikeWildcards($needle) . '%';
		$rows = RequestTemplateTable::query()
			->setSelect(['ID', 'MATCHED_LANGUAGE' => 'TEXTS.LANGUAGE_ID'])
			->where($this->visibilityScope->buildCondition($userId))
			->where(
				Query::filter()
					->logic(ConditionTree::LOGIC_OR)
					// A personal record keeps its text in the language it was written in, which is
					// not the language of the interface and still the text it is shown by.
					->where('TYPE', TemplateType::Personal->value)
					->whereIn('TEXTS.LANGUAGE_ID', $languages)
			)
			->where(
				Query::filter()
					->logic(ConditionTree::LOGIC_OR)
					->whereLike('TEXTS.TITLE', $pattern)
					->whereLike('TEXTS.INSTRUCTION', $pattern)
			)
			->fetchAll()
		;

		$matchedLanguages = [];
		foreach ($rows as $row)
		{
			$matchedLanguages[(int)$row['ID']][(string)$row['MATCHED_LANGUAGE']] = true;
		}
		if ($matchedLanguages === [])
		{
			return [];
		}

		$found = $this->find($userId, $languages, ['ID' => array_keys($matchedLanguages)], null, false);
		$matched = array_filter(
			$found,
			static fn(array $record): bool => isset($matchedLanguages[$record['id']][$record['language']]),
		);

		return array_values(array_column($matched, 'template'));
	}

	/**
	 * @param string[] $codes
	 * @param string[] $languages
	 * @return array<string, array{code: string, title: string, sort: int}> code -> cluster
	 */
	public function findClusters(array $codes, array $languages): array
	{
		$codes = array_values(array_unique(array_filter(
			$codes,
			static fn($code): bool => is_string($code) && $code !== '',
		)));
		if ($codes === [])
		{
			return [];
		}

		$clusters = [];
		$rows = RequestTemplateClusterTable::query()
			->setSelect(['CODE', 'SORT', 'TITLES'])
			->whereIn('CODE', $codes)
			->setOrder(['SORT' => 'ASC', 'CODE' => 'ASC'])
			->fetchAll()
		;

		foreach ($rows as $row)
		{
			$code = (string)$row['CODE'];
			$clusters[$code] = [
				'code' => $code,
				'title' => $this->clusterTitle((string)($row['TITLES'] ?? ''), $languages),
				'sort' => (int)$row['SORT'],
			];
		}

		return $clusters;
	}

	/**
	 * @param string[] $languages
	 * @param array<string, mixed> $filter
	 * @return list<array{id: int, language: string, template: TemplateDto}>
	 */
	private function find(int $userId, array $languages, array $filter, ?int $limit, bool $wholeText): array
	{
		if ($this->hasEmptySet($filter))
		{
			return [];
		}

		$query = RequestTemplateTable::query()
			->setSelect(self::RECORD_FIELDS)
			->where($this->visibilityScope->buildCondition($userId))
			->setOrder(['SORT' => 'ASC', 'ID' => 'ASC'])
		;
		$this->applyFilter($query, $filter);

		if ($limit !== null && $limit > 0)
		{
			$query->setLimit($limit);
		}

		return $this->hydrate($query->fetchAll(), $languages, $wholeText);
	}

	/**
	 * @param array<int, array<string, mixed>> $rows
	 * @param string[] $languages
	 * @return list<array{id: int, language: string, template: TemplateDto}>
	 */
	private function hydrate(array $rows, array $languages, bool $wholeText): array
	{
		if ($rows === [])
		{
			return [];
		}

		$texts = $this->loadTexts($rows, $languages, $wholeText);

		$templates = [];
		foreach ($rows as $row)
		{
			$id = (int)$row['ID'];
			$type = TemplateType::tryFrom((string)$row['TYPE']) ?? TemplateType::System;
			$language = $this->chooseLanguage($texts[$id] ?? [], $languages, $type);
			if ($language === null)
			{
				// No text in either language of the caller, and there is no third step to take.
				continue;
			}

			$text = $texts[$id][$language];
			$template = new TemplateDto(
				key: (string)$row['TEMPLATE_KEY'],
				type: $type,
				version: (int)$row['VERSION'],
				title: (string)($text['TITLE'] ?? ''),
				instruction: (string)($text['INSTRUCTION'] ?? ''),
				clusterCode: $row['CLUSTER_CODE'] === null ? null : (string)$row['CLUSTER_CODE'],
				sort: (int)$row['SORT'],
				isNew: $this->toBool('IS_NEW', $row['IS_NEW']),
				isRecommended: $this->toBool('IS_RECOMMENDED', $row['IS_RECOMMENDED']),
			);
			$templates[] = ['id' => $id, 'language' => $language, 'template' => $template];
		}

		return $templates;
	}

	/**
	 * A fetched row carries the stored 'Y'/'N', which a plain cast would turn into true either way.
	 */
	private function toBool(string $fieldName, mixed $value): bool
	{
		/** @var BooleanField $field */
		$field = RequestTemplateTable::getEntity()->getField($fieldName);

		return $field->booleanizeValue($value);
	}

	/**
	 * The texts a record may answer in: a system record only in the languages of the caller, a
	 * personal one in any. A list gets the head of an instruction, see {@see self::LIST_HEAD_LENGTH}.
	 *
	 * @param array<int, array<string, mixed>> $records
	 * @param string[] $languages
	 * @return array<int, array<string, array{TITLE: ?string, INSTRUCTION: ?string}>> template id -> language -> text
	 */
	private function loadTexts(array $records, array $languages, bool $wholeText): array
	{
		$systemIds = [];
		$personalIds = [];
		foreach ($records as $record)
		{
			if ((string)$record['TYPE'] === TemplateType::Personal->value)
			{
				$personalIds[] = (int)$record['ID'];
			}
			else
			{
				$systemIds[] = (int)$record['ID'];
			}
		}

		$scope = Query::filter()->logic(ConditionTree::LOGIC_OR);
		if ($systemIds !== [] && $languages !== [])
		{
			$scope->where(Query::filter()->whereIn('TEMPLATE_ID', $systemIds)->whereIn('LANGUAGE_ID', $languages));
		}
		if ($personalIds !== [])
		{
			$scope->whereIn('TEMPLATE_ID', $personalIds);
		}
		if (!$scope->hasConditions())
		{
			return [];
		}

		$query = RequestTemplateTextTable::query()
			->setSelect(['ID', 'TEMPLATE_ID', 'LANGUAGE_ID', 'TITLE'])
			->where($scope)
			->setOrder(['ID' => 'ASC'])
		;
		if ($wholeText)
		{
			$query->addSelect('INSTRUCTION');
		}
		else
		{
			$query->addSelect(new ExpressionField(
				'INSTRUCTION_HEAD',
				'SUBSTRING(%s, 1, ' . self::LIST_HEAD_LENGTH . ')',
				['INSTRUCTION'],
			));
		}

		$texts = [];
		$shortHeads = [];
		foreach ($query->fetchAll() as $row)
		{
			$instruction = $wholeText ? $row['INSTRUCTION'] : $row['INSTRUCTION_HEAD'];
			if (!$wholeText && $instruction !== null && $this->isHeadShortOfPreview((string)$instruction))
			{
				$shortHeads[(int)$row['ID']] = [(int)$row['TEMPLATE_ID'], (string)$row['LANGUAGE_ID']];
			}

			$texts[(int)$row['TEMPLATE_ID']][(string)$row['LANGUAGE_ID']] = [
				'TITLE' => $row['TITLE'],
				'INSTRUCTION' => $instruction,
			];
		}

		foreach ($this->loadWholeInstructions(array_keys($shortHeads)) as $textId => $instruction)
		{
			[$templateId, $language] = $shortHeads[$textId];
			$texts[$templateId][$language]['INSTRUCTION'] = $instruction;
		}

		return $texts;
	}

	/**
	 * The preview is taken from the instruction with its whitespace collapsed, so a cut head is
	 * enough while it still has more than the preview after the same collapse: then its preview and
	 * the one of the whole text are one string.
	 */
	private function isHeadShortOfPreview(string $head): bool
	{
		return mb_strlen($head) >= self::LIST_HEAD_LENGTH
			&& mb_strlen(trim((string)preg_replace('/\s+/u', ' ', $head))) <= CatalogPresenter::PREVIEW_LENGTH
		;
	}

	/**
	 * @param int[] $textIds
	 * @return array<int, ?string> text id -> instruction
	 */
	private function loadWholeInstructions(array $textIds): array
	{
		if ($textIds === [])
		{
			return [];
		}

		$rows = RequestTemplateTextTable::query()
			->setSelect(['ID', 'INSTRUCTION'])
			->whereIn('ID', $textIds)
			->fetchAll()
		;

		return array_column($rows, 'INSTRUCTION', 'ID');
	}

	/**
	 * @param array<string, array<string, mixed>> $byLanguage
	 * @param string[] $languages
	 */
	private function chooseLanguage(array $byLanguage, array $languages, TemplateType $type): ?string
	{
		foreach ($languages as $language)
		{
			if (isset($byLanguage[$language]))
			{
				return $language;
			}
		}

		// The language a personal record was written in is not applied on output (PRD D-017): its
		// single row is the text, whichever language it happens to be marked with.
		if ($type === TemplateType::Personal && $byLanguage !== [])
		{
			return (string)array_key_first($byLanguage);
		}

		return null;
	}

	/** @param string[] $languages */
	private function clusterTitle(string $titles, array $languages): string
	{
		if ($titles === '')
		{
			return '';
		}

		try
		{
			$decoded = Json::decode($titles);
		}
		catch (ArgumentException)
		{
			return '';
		}

		if (!is_array($decoded))
		{
			return '';
		}

		foreach ($languages as $language)
		{
			if (isset($decoded[$language]) && is_string($decoded[$language]))
			{
				return $decoded[$language];
			}
		}

		// A cluster whose records are visible has to be named somehow: a section with no heading
		// is worse than a heading in a neighbouring language.
		foreach ($decoded as $title)
		{
			if (is_string($title) && $title !== '')
			{
				return $title;
			}
		}

		return '';
	}

	/** @param array<string, mixed> $filter */
	private function applyFilter(Query $query, array $filter): void
	{
		foreach ($filter as $field => $value)
		{
			if (is_array($value))
			{
				$query->whereIn($field, $value);

				continue;
			}

			$query->where($field, $value instanceof TemplateType ? $value->value : $value);
		}
	}

	/**
	 * An "one of nothing" filter matches nothing, while the ORM would build an empty IN () for it.
	 *
	 * @param array<string, mixed> $filter
	 */
	private function hasEmptySet(array $filter): bool
	{
		foreach ($filter as $value)
		{
			if (is_array($value) && $value === [])
			{
				return true;
			}
		}

		return false;
	}

	private function escapeLikeWildcards(string $value): string
	{
		return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
	}
}
