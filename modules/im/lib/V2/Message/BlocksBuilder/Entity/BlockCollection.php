<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Message\BlocksBuilder\Entity;

use Bitrix\Im\V2\Message\BlocksBuilder\Entity\Blocks\AbstractBlock;
use Bitrix\Im\V2\Message\BlocksBuilder\Entity\Blocks\Text;
use Bitrix\Im\V2\Registry;

/**
 * @implements \IteratorAggregate<int,AbstractBlock>
 * @method AbstractBlock offsetGet($key)
 */
class BlockCollection extends Registry implements \JsonSerializable
{
	public function jsonSerialize(): array
	{
		$result = [];

		foreach ($this as $block)
		{
			$result[] = self::addSharedFields($block, $block->jsonSerialize());
		}

		return $result;
	}

	public function toArray(): array
	{
		$result = [];

		foreach ($this as $block)
		{
			$result[] = self::addSharedFields($block, $block->toArray());
		}

		return $result;
	}

	/**
	 * Serialization of a block sent on its own, outside a collection - a pull event of a single element.
	 * The flag has to reach the client through that channel too: an element returned back to
	 * Element.update replaces the stored one, and the same element must not mean two different things
	 * depending on the channel it came from.
	 */
	public static function serializeBlock(?AbstractBlock $block): ?array
	{
		if ($block === null)
		{
			return null;
		}

		return self::addSharedFields($block, $block->jsonSerialize());
	}

	public function getPayloadText(): string
	{
		$result = '';
		foreach ($this as $block)
		{
			if ($block->isService())
			{
				continue;
			}

			$text = $block->getPayloadText();
			if (!empty($text))
			{
				$result .= $text . PHP_EOL;
			}
		}

		return $this->filterPayloadText(trim($result));
	}

	/**
	 * Unlike the payload text, a source label is dropped too: a label like www.example.com
	 * would otherwise be taken for a link of the message.
	 */
	public function getTextWithoutSources(): string
	{
		return trim(preg_replace('/\[SOURCE=(\d+)](.*?)\[\/SOURCE]/is', '', $this->joinNonServiceTexts()) ?? '');
	}

	/**
	 * @return string[]
	 */
	public function getSourceUrls(): array
	{
		$urls = [];
		foreach ($this as $block)
		{
			if ($block instanceof Text && !$block->isService())
			{
				$urls[] = $block->getSourceUrls();
			}
		}

		return array_merge(...$urls);
	}

	/**
	 * @param array<int, string> $namesById
	 */
	public function fillFileNames(array $namesById): void
	{
		foreach ($this as $block)
		{
			$block->fillFileNames($namesById);
		}
	}

	/**
	 * Fields that belong to every block type are merged here instead of being repeated in each block
	 * serialization. Blocks without them keep their payload untouched.
	 */
	protected static function addSharedFields(AbstractBlock $block, array $blockPayload): array
	{
		return self::addFooter($block, self::addServiceFlag($block, $blockPayload));
	}

	/**
	 * The gap rides along with the footer and only with it: a step named on a block that draws no
	 * footer has nothing to space apart, and keeping it in the payload would leave the clients
	 * holding a value they can do nothing with.
	 */
	protected static function addFooter(AbstractBlock $block, array $blockPayload): array
	{
		$footer = $block->getFooter()->toArray();
		if ($footer === null)
		{
			return $blockPayload;
		}

		$blockPayload[Field::Footer->value] = $footer;

		$spacing = $block->getFooterSpacing();
		if ($spacing !== null)
		{
			$blockPayload[Field::FooterSpacing->value] = $spacing;
		}

		return $blockPayload;
	}

	protected static function addServiceFlag(AbstractBlock $block, array $blockPayload): array
	{
		if ($block->isService())
		{
			$blockPayload[Field::IsService->value] = true;
		}

		return $blockPayload;
	}

	private function joinNonServiceTexts(): string
	{
		$result = '';
		foreach ($this as $block)
		{
			if ($block->isService())
			{
				continue;
			}

			$text = $block->getPayloadText();
			if (!empty($text))
			{
				$result .= $text . PHP_EOL;
			}
		}

		return trim($result);
	}

	protected function filterPayloadText(string $text): string
	{
		return preg_replace("/\[SOURCE=(\d+)](.*?)\[\/SOURCE]/is", "\$2", $text);
	}

	public function getLastBlock(): ?AbstractBlock
	{
		$result = null;

		foreach ($this as $block)
		{
			$result = $block;
		}

		return $result;
	}

	public function getById(string $id): ?AbstractBlock
	{
		foreach ($this as $block)
		{
			if ($block->getId() === $id)
			{
				return $block;
			}
		}

		return null;
	}

	public function getFiles(): array
	{
		$files = [];
		foreach ($this as $block)
		{
			$files[] = $block->getFiles();
		}

		return array_merge(...$files);
	}

	/**
	 * @return int[]
	 */
	public function getFilesOfType(BlockType $type): array
	{
		$files = [];
		foreach ($this as $block)
		{
			if ($block::getType() === $type)
			{
				$files[] = $block->getFiles();
			}
		}

		return array_merge(...$files);
	}
}
