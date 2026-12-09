<?php

namespace Bitrix\Landing\History\Action;

use Bitrix\Landing\Block;
use Bitrix\Landing\Internals\BlockTable;
use Bitrix\Landing\Landing;

class AddBlockAction extends BaseAction
{
	protected const JS_COMMAND = 'addBlock';

	protected function doExecute(bool $undo = true): bool
	{
		if ($this->isBlockMovedAway())
		{
			return true;
		}

		$blockId = (int)$this->params['block'];
		$landing = Landing::createInstance($this->params['lid']);
		// a cut block was not removed: there is nothing to restore, the step only gives its place back
		$stayed = $landing->exist() && isset($landing->getBlocks()[$blockId]);
		if (
			$landing->exist()
			&& ($stayed || $landing->markDeletedBlock($blockId, false))
		)
		{
			$blocks = $landing->getBlocks();
			if (isset($blocks[$blockId]))
			{
				// the step keeps the place of the block: its own sort is stale after a cut block was pasted
				$previousId = (int)($this->params['currentBlock'] ?? 0);
				if ($previousId !== $blockId && isset($blocks[$previousId]))
				{
					$blocks[$blockId]->setSort($blocks[$previousId]->getSort() + 1);
				}
				elseif ($previousId === 0 && array_key_exists('currentBlock', $this->params))
				{
					$blocks[$blockId]->setSort(-1);
				}
				elseif (!$stayed)
				{
					$blocks[$blockId]->setSort($blocks[$blockId]->getSort() - 1);
				}
			}

			$landing->resortBlocks();

			return true;
		}

		return false;
	}

	/**
	 * A cut block pasted on another page no longer belongs to the page of this step:
	 * the step is passed without changes, so the steps before it stay reachable.
	 */
	protected function isBlockMovedAway(): bool
	{
		return self::isBlockOfAnotherPage((int)($this->params['block'] ?? 0), (int)($this->params['lid'] ?? 0));
	}

	/**
	 * Whether the block exists and belongs to a page other than the given one.
	 * @param int $blockId Block id.
	 * @param int $landingId Page of the history step.
	 * @return bool
	 */
	public static function isBlockOfAnotherPage(int $blockId, int $landingId): bool
	{
		$block = BlockTable::query()
			->setSelect(['LID'])
			->where('ID', $blockId)
			->fetch()
		;

		return $block && (int)$block['LID'] !== $landingId;
	}

	public static function enrichParams(array $params): array
	{
		/**
		 * @var $block Block
		 */
		$block = $params['block'];
		$blockSort = $block->getSort();
		$code = $block->getCode();
		$landing = Landing::createInstance($block->getLandingId());
		$previousId = 0;
		$previousSort = 0;
		foreach ($landing->getBlocks() as $bid => $b)
		{
			$currentSort = $b->getSort();
			if ($currentSort >= $previousSort && $currentSort < $blockSort)
			{
				$previousSort = $currentSort;
				$previousId = $bid;
			}
		}

		return [
			'block' => $block->getId(),
			'selector' => '#' . Block::getAnchor($block->getId()),
			'lid' => $block->getLandingId(),
			'code' => $code,
			'currentBlock' => $previousId,
			'insertBefore' => false,
		];
	}
}
