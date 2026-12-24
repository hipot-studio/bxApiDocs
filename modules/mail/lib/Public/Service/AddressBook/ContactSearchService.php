<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service\AddressBook;

use Bitrix\Mail\Internals\MailContactTable;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Fields\ExpressionField;

/**
 * Searches the personal address book by words for the selectors of other modules, applying the visibility rule.
 */
final class ContactSearchService
{
	private const WORDS_LIMIT = 10;
	private const LIKE_ESCAPE_CHAR = '!';

	/**
	 * A contact matches any of the words; contacts matching by name rank above those matching by address only.
	 *
	 * @param string[] $words
	 * @return array<int, array{ID: int|string, NAME: string, EMAIL: string, ICON: mixed}>
	 */
	public function search(int $userId, array $words, int $limit): array
	{
		$words = $this->prepareWords($words);
		if ($userId <= 0 || $limit <= 0 || empty($words))
		{
			return [];
		}

		$wordsFilter = ['LOGIC' => 'OR'];
		foreach ($words as $word)
		{
			$wordsFilter[] = ContactVisibility::searchFilter($word);
		}

		$rows = MailContactTable::getList([
			'order' => [
				'SORT_WEIGHT' => 'DESC',
				'NAME' => 'ASC',
			],
			'filter' => [
				'=USER_ID' => $userId,
				$wordsFilter,
			],
			'select' => ['ID', 'NAME', 'EMAIL', 'ICON', $this->createSortWeightField($words)],
			'limit' => $limit,
		])->fetchAll();

		$result = [];
		foreach ($rows as $row)
		{
			unset($row['SORT_WEIGHT']);
			$result[] = $row;
		}

		return $result;
	}

	/**
	 * @return string[]
	 */
	private function prepareWords(array $words): array
	{
		$prepared = [];
		foreach ($words as $word)
		{
			$word = is_string($word) ? trim($word) : '';
			if ($word !== '')
			{
				$prepared[$word] = $word;
			}
		}

		return array_slice(array_values($prepared), 0, self::WORDS_LIMIT);
	}

	/**
	 * The words are passed to the expression as arguments, not as a part of its format: a percent sign typed
	 * by the user stays a literal character both for the format and for the LIKE.
	 *
	 * @param string[] $words
	 */
	private function createSortWeightField(array $words): ExpressionField
	{
		$sortExpression = '0';
		$buildFrom = ['NAME', 'EMAIL'];

		foreach ($words as $word)
		{
			$buildFrom[] = static fn(): SqlExpression => new SqlExpression('?s', '%' . self::escapeLike($word) . '%');
			$like = 'LIKE %' . count($buildFrom) . '$s ESCAPE \'' . self::LIKE_ESCAPE_CHAR . '\'';
			$sortExpression .= '+(CASE WHEN %1$s ' . $like . ' THEN 2 WHEN %2$s ' . $like . ' THEN 1 ELSE 0 END)';
		}

		return new ExpressionField('SORT_WEIGHT', $sortExpression, $buildFrom);
	}

	private static function escapeLike(string $value): string
	{
		$char = self::LIKE_ESCAPE_CHAR;

		return str_replace([$char, '_', '%'], [$char . $char, $char . '_', $char . '%'], $value);
	}
}
