<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service;

use Bitrix\AI\Tokenizer\GPT;
use Bitrix\AI\Tokenizer\TokenizerInterface;

class TokenBudgetCounter
{
	private readonly TokenizerInterface $tokenizer;

	public function __construct(?TokenizerInterface $tokenizer = null)
	{
		$this->tokenizer = $tokenizer ?? new GPT();
	}

	public function count(string $text): int
	{
		return $this->tokenizer->count($text);
	}

	/**
	 * Trims a list of items so that the total token count of their text fields fits into $tokenLimit.
	 * Strategy: keep newest, drop oldest. Order of the input is preserved.
	 *
	 * @param array $items List of associative arrays.
	 * @param int $tokenLimit Maximum total token count.
	 * @param bool $newestIsLast When true, walk from the tail backward and drop from the head.
	 *                          When false, walk from the head forward and drop from the tail.
	 * @param string $contentKey Key under which the textual payload lives in each item.
	 */
	public function trimToBudget(
		array $items,
		int $tokenLimit,
		bool $newestIsLast = true,
		string $contentKey = 'content',
	): array
	{
		if ($items === [] || $tokenLimit <= 0)
		{
			return [];
		}

		// the newest user item must always survive so that the derived userMessage
		// (end(chat_history)) stays intact even when its own size exceeds the budget.
		$newestUserIndex = null;
		$orderedKeys = $newestIsLast ? array_reverse(array_keys($items)) : array_keys($items);
		foreach ($orderedKeys as $idx)
		{
			if (($items[$idx]['role'] ?? null) === 'user')
			{
				$newestUserIndex = $idx;
				break;
			}
		}

		if ($newestUserIndex === null)
		{
			return $this->trimToBudgetLegacy($items, $tokenLimit, $newestIsLast, $contentKey);
		}

		$currentText = is_string($items[$newestUserIndex][$contentKey] ?? null)
			? $items[$newestUserIndex][$contentKey]
			: '';
		$currentTokens = $this->tokenizer->count($currentText);

		// Soft budget: if the newest user item alone meets/exceeds the budget, deliver only it.
		if ($currentTokens >= $tokenLimit)
		{
			return [$items[$newestUserIndex]];
		}

		// Reserve budget for the newest user item, trim the rest into what remains.
		$historicalItems = $items;
		unset($historicalItems[$newestUserIndex]);
		$trimmedHistorical = $this->trimToBudgetLegacy(
			array_values($historicalItems),
			$tokenLimit - $currentTokens,
			$newestIsLast,
			$contentKey,
		);

		return $newestIsLast
			? [...$trimmedHistorical, $items[$newestUserIndex]]
			: [$items[$newestUserIndex], ...$trimmedHistorical];
	}

	/**
	 * Original keep-newest/drop-oldest algorithm. Preserves input order.
	 */
	private function trimToBudgetLegacy(
		array $items,
		int $tokenLimit,
		bool $newestIsLast = true,
		string $contentKey = 'content',
	): array
	{
		if ($items === [] || $tokenLimit <= 0)
		{
			return [];
		}

		$total = 0;
		$count = count($items);
		$indexes = $newestIsLast ? range($count - 1, 0) : range(0, $count - 1);
		$kept = 0;

		foreach ($indexes as $i)
		{
			$text = is_string($items[$i][$contentKey] ?? null) ? $items[$i][$contentKey] : '';
			$tokens = $this->tokenizer->count($text);

			if ($total + $tokens > $tokenLimit)
			{
				break;
			}

			$total += $tokens;
			$kept++;
		}

		if ($kept === $count)
		{
			return $items;
		}

		if ($kept === 0)
		{
			return [];
		}

		return $newestIsLast
			? array_slice($items, $count - $kept)
			: array_slice($items, 0, $kept);
	}
}
