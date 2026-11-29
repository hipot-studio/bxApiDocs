<?php

namespace Bitrix\Landing\Markup\Editor;

use Bitrix\Landing\Block;
use Bitrix\Landing\Markup\Delivery\FileLinkSigner;
use Bitrix\Main\Type\Date;

/**
 * The term of the signed links of the editor view of a page: the expiry the links are issued with.
 *
 * The editor derives the version of a page from its whole text, links included, and refuses a save
 * whose base is not the version of a fresh read. So the links of the view are not issued by the current
 * window of the signer: their term is a fixed one counted from the creation of the carrier block, which
 * no save moves, and the view of an unchanged page keeps its links, and so its version, at any moment
 * whatever is saved meanwhile. A block without a date of creation falls back to the term counted from
 * now, aligned to the day window of the signer.
 */
final class EditorLinkTerm
{
	private FileLinkSigner $signer;
	private ?int $anchorAt;

	/**
	 * @param int|null $anchorAt The moment the term is counted from; null for the day window.
	 */
	public function __construct(?int $anchorAt, ?FileLinkSigner $signer = null)
	{
		$this->anchorAt = $anchorAt;
		$this->signer = $signer ?? new FileLinkSigner();
	}

	public static function ofBlock(Block $block, ?FileLinkSigner $signer = null): self
	{
		return new self(self::getBlockAnchorAt($block), $signer);
	}

	/**
	 * The moment the term of the links of a block is counted from: its creation; null without it.
	 */
	public static function getBlockAnchorAt(Block $block): ?int
	{
		$createdAt = $block->getMeta()['DATE_CREATE'] ?? null;

		return $createdAt instanceof Date ? $createdAt->getTimestamp() : null;
	}

	public function getAnchorAt(): ?int
	{
		return $this->anchorAt;
	}

	/**
	 * Expiry of the links of the view.
	 */
	public function getExpiresAt(): int
	{
		return $this->signer->getEditorExpiresAt($this->anchorAt);
	}
}
